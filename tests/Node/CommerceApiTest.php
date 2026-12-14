<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function commerceKernel(): array
{
    [$kernel, $store] = KernelFactory::make('commerce');

    return [$kernel, $store];
}
function commerceCall(Kernel $kernel, string $method, string $path, ?string $body, ?string $token, array $query = []): object
{
    return $kernel->handle($method, $path, $body ?? '', 'commerce.dev', $query, null, $token);
}

function commerceAdmin(Kernel $kernel): string
{
    $response = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Root","email":"root@commerce.dev","password":"password123"}', 'commerce.dev');

    return 'Bearer '.json_decode($response->body, true)['token'];
}

test('merch checkout records pending sale and returns external link', function () {
    [$kernel, $store] = commerceKernel();
    $token = commerceAdmin($kernel);

    // Seed a merch product with price + external checkout
    $store->upsert('merch', [
        'title' => 'Ravine Tee',
        'slug' => 'ravine-tee',
        'price' => 28.00,
        'platform' => 'bandcamp',
        'checkout_url' => 'https://bandcamp.com/checkout/ravine-tee',
    ]);
    $store->upsert('merch', [
        'title' => 'No Price Item',
        'slug' => 'no-price',
    ]);
    $store->upsert('merch', [
        'title' => 'Inactive',
        'slug' => 'inactive-item',
        'price' => 10,
        'is_active' => false,
    ]);

    // Validation
    expect(commerceCall($kernel, 'POST', '/api/commerce/checkout', '{}', null)->status)->toBe(422);
    expect(commerceCall($kernel, 'POST', '/api/commerce/checkout',
        '{"slug":"missing","customer":{"name":"A","email":"a@b.co"}}', null)->status)->toBe(404);
    expect(commerceCall($kernel, 'POST', '/api/commerce/checkout',
        '{"slug":"ravine-tee","customer":{"name":"A"}}', null)->status)->toBe(422);
    expect(commerceCall($kernel, 'POST', '/api/commerce/checkout',
        '{"slug":"no-price","customer":{"name":"A","email":"a@b.co"}}', null)->status)->toBe(422);
    expect(commerceCall($kernel, 'POST', '/api/commerce/checkout',
        '{"slug":"inactive-item","customer":{"name":"A","email":"a@b.co"}}', null)->status)->toBe(422);

    // Successful checkout
    $checkout = commerceCall($kernel, 'POST', '/api/commerce/checkout',
        '{"slug":"ravine-tee","quantity":2,"customer":{"name":"Fan","email":"fan@example.com"}}', null);
    expect($checkout->status)->toBe(201);
    $body = json_decode($checkout->body, true);
    expect($body['checkout_url'])->toBe('https://bandcamp.com/checkout/ravine-tee')
        ->and($body['sale']['total'])->toEqual(56.0)
        ->and($body['sale']['status'])->toBe('pending')
        ->and($body['sale']['quantity'])->toBe(2)
        ->and($body['sale']['customer_info']['email'])->toBe('fan@example.com');

    // Admin sees the sale and marks it paid + fulfilled
    $sales = json_decode(commerceCall($kernel, 'GET', '/api/admin/merch-sales', null, $token)->body, true);
    expect($sales['total'])->toBe(1);
    $saleId = $sales['data'][0]['id'];
    $update = commerceCall($kernel, 'PUT', "/api/admin/merch-sales/{$saleId}",
        '{"status":"paid","fulfillment_status":"shipped","shipping_tracking":"1Z999"}', $token);
    expect($update->status)->toBe(200);
    $sale = json_decode($update->body, true)['sale'];
    expect($sale['status'])->toBe('paid')
        ->and($sale['fulfillment_status'])->toBe('shipped')
        ->and($sale['shipping_tracking'])->toBe('1Z999');
    expect(commerceCall($kernel, 'PUT', "/api/admin/merch-sales/{$saleId}", '{"status":"bogus"}', $token)->status)->toBe(422);
});

test('donations and payment settings', function () {
    [$kernel, $store] = commerceKernel();
    $token = commerceAdmin($kernel);

    // No payment settings → donation still records, no checkout URL
    $donate = commerceCall($kernel, 'POST', '/api/donations',
        '{"amount":25,"donor":{"name":"Pat","email":"pat@example.com"},"message":"Keep it up"}', null);
    expect($donate->status)->toBe(201);
    $body = json_decode($donate->body, true);
    expect($body['checkout_url'])->toBeNull()
        ->and($body['donation']['amount'])->toEqual(25.0)
        ->and($body['donation']['status'])->toBe('pending');
    expect(commerceCall($kernel, 'POST', '/api/donations', '{"amount":0}', null)->status)->toBe(422);
    expect(commerceCall($kernel, 'POST', '/api/donations', '{"amount":5,"donor":{"email":"bad"}}', null)->status)->toBe(422);

    // Configure a paypal payment setting → donation resolves its URL
    $setting = commerceCall($kernel, 'PUT', '/api/admin/payment-settings',
        '{"platform":"paypal","is_active":true,"config":{"checkout_url":"https://paypal.me/perilravine","api_secret":"shh"}}', $token);
    expect($setting->status)->toBe(200);

    // Public settings expose only link fields, not secrets
    $public = json_decode(commerceCall($kernel, 'GET', '/api/payment-settings', null, null)->body, true);
    expect($public['data'])->toHaveCount(1)
        ->and($public['data'][0]['config']['checkout_url'])->toBe('https://paypal.me/perilravine')
        ->and($public['data'][0]['config'])->not->toHaveKey('api_secret');

    $donate2 = json_decode(commerceCall($kernel, 'POST', '/api/donations',
        '{"amount":10,"payment_method":"paypal"}', null)->body, true);
    expect($donate2['checkout_url'])->toBe('https://paypal.me/perilravine');

    // Admin acknowledges the donation
    $donations = json_decode(commerceCall($kernel, 'GET', '/api/admin/donations', null, $token)->body, true);
    expect($donations['total'])->toBe(2);
    $donationId = $donations['data'][0]['id'];
    $ack = commerceCall($kernel, 'PUT', "/api/admin/donations/{$donationId}", '{"acknowledge":true}', $token);
    expect($ack->status)->toBe(200);
    $d = json_decode($ack->body, true)['donation'];
    expect($d['acknowledged'])->toBeTrue()->and($d['acknowledged_at'])->not->toBeNull();

    // Admin gates
    commerceCall($kernel, 'POST', '/api/auth/register',
        '{"name":"Fan","email":"fan@commerce.dev","password":"password123"}', 'commerce.dev');
    $fanLogin = commerceCall($kernel, 'POST', '/api/auth/login',
        '{"email":"fan@commerce.dev","password":"password123"}', null);
    $fanToken = 'Bearer '.json_decode($fanLogin->body, true)['token'];
    expect(commerceCall($kernel, 'GET', '/api/admin/merch-sales', null, $fanToken)->status)->toBe(403);
    expect(commerceCall($kernel, 'GET', '/api/admin/payment-settings', null, $fanToken)->status)->toBe(403);
});
