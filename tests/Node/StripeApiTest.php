<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Stripe\StripeClient;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function stripeKernel(?MockHandler $mock = null): array
{
    $factory = $mock === null ? null : function () use ($mock): StripeClient {
        return new StripeClient(new Client(['handler' => $mock]), 'rk_test_mock');
    };
    [$kernel, $store] = KernelFactory::make('stripe'.($mock === null ? '' : bin2hex(random_bytes(3))), $factory);

    return [$kernel, $store];
}

function stripeAdmin(Kernel $kernel): string
{
    $reg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Bookkeeper","email":"books@stripe.dev","password":"password123"}', 'stripe.dev');

    return 'Bearer '.json_decode($reg->body, true)['token'];
}

function stripeBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('stripe admin requires auth and admin role', function () {
    [$kernel] = stripeKernel();
    $admin = stripeAdmin($kernel);
    $userReg = $kernel->handle('POST', '/api/auth/register',
        '{"name":"Member","email":"member@stripe.dev","password":"password123"}', 'stripe.dev');
    $userToken = 'Bearer '.json_decode($userReg->body, true)['token'];

    expect($kernel->handle('GET', '/api/admin/stripe', '', 'stripe.dev')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/admin/stripe', '', 'stripe.dev', [], null, $userToken)->status)->toBe(403)
        ->and($kernel->handle('GET', '/api/admin/stripe', '', 'stripe.dev', [], null, $admin)->status)->toBe(200);
});

test('stripe key lifecycle: status, store encrypted, hint only, clear', function () {
    [$kernel, $store] = stripeKernel();
    $admin = stripeAdmin($kernel);

    $status = stripeBody($kernel->handle('GET', '/api/admin/stripe', '', 'stripe.dev', [], null, $admin));
    expect($status['configured'])->toBeFalse()
        ->and($status['mode'])->toBeNull();

    // Invalid prefix rejected
    $bad = $kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"not-a-key"}', 'stripe.dev', [], null, $admin);
    expect($bad->status)->toBe(422);

    $put = stripeBody($kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"rk_test_4eC39HqLyjWDarjtT1zdp7dc"}', 'stripe.dev', [], null, $admin));
    expect($put['configured'])->toBeTrue()
        ->and($put['mode'])->toBe('test')
        ->and($put['restricted'])->toBeTrue()
        ->and($put['key_hint'])->toBe('…p7dc')
        ->and($put['key'] ?? null)->toBeNull(); // key never echoed

    // Stored ciphertext, not plaintext
    $stored = (string) $store->kvGet('stripe.secret_key');
    expect($stored)->toStartWith('enc:v1:')
        ->and($stored)->not->toContain('rk_test_');

    // Live key reports live mode, unrestricted flag flips for sk_
    $live = stripeBody($kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"sk_live_51AbCdEfGhIjKlMn"}', 'stripe.dev', [], null, $admin));
    expect($live['mode'])->toBe('live')
        ->and($live['restricted'])->toBeFalse();

    $del = stripeBody($kernel->handle('DELETE', '/api/admin/stripe/key', '', 'stripe.dev', [], null, $admin));
    expect($del['configured'])->toBeFalse();
});

test('stripe test endpoint: unconfigured 422, success and failure paths', function () {
    // Success: customers list returns one page
    $mock = new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'],
            json_encode(['object' => 'list', 'data' => [['id' => 'cus_1']], 'has_more' => false])),
    ]);
    [$kernel] = stripeKernel($mock);
    $admin = stripeAdmin($kernel);

    expect($kernel->handle('POST', '/api/admin/stripe/test', '{}', 'stripe.dev', [], null, $admin)->status)->toBe(422);

    $kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"rk_test_4eC39HqLyjWDarjtT1zdp7dc"}', 'stripe.dev', [], null, $admin);

    $ok = stripeBody($kernel->handle('POST', '/api/admin/stripe/test', '{}', 'stripe.dev', [], null, $admin));
    expect($ok['test']['ok'])->toBeTrue()
        ->and($ok['test']['sample_count'])->toBe(1)
        ->and($ok['test']['tested_at'])->not->toBeEmpty();

    // Failure: Stripe error surfaces, result persisted
    $mockErr = new MockHandler([
        new Response(401, ['Content-Type' => 'application/json'],
            json_encode(['error' => ['message' => 'Invalid API Key provided']])),
    ]);
    [$kernel2] = stripeKernel($mockErr);
    $admin2 = stripeAdmin($kernel2);
    $kernel2->handle('PUT', '/api/admin/stripe/key',
        '{"key":"rk_test_bad"}', 'stripe.dev', [], null, $admin2);

    $fail = stripeBody($kernel2->handle('POST', '/api/admin/stripe/test', '{}', 'stripe.dev', [], null, $admin2));
    expect($fail['test']['ok'])->toBeFalse()
        ->and($fail['test']['error'])->toContain('Invalid API Key')
        ->and($fail['test']['http_status'])->toBe(401);

    // Status now reports the failed test
    $status = stripeBody($kernel2->handle('GET', '/api/admin/stripe', '', 'stripe.dev', [], null, $admin2));
    expect($status['last_test']['ok'])->toBeFalse();
});

/** Queued Stripe pages: subscriptions list then customers list. */
function stripeSyncPages(array $subs, array $customers): array
{
    return [
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list', 'data' => $subs, 'has_more' => false,
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list', 'data' => $customers, 'has_more' => false,
        ])),
    ];
}

test('stripe subscriber sync mirrors customers into studio_subscribers', function () {
    $subs = [
        ['id' => 'sub_1', 'customer' => 'cus_1', 'status' => 'active',
            'items' => ['data' => [['current_period_end' => 1767225600]]]],
        ['id' => 'sub_2', 'customer' => 'cus_2', 'status' => 'canceled',
            'current_period_end' => 1735689600],
    ];
    $customers = [
        ['id' => 'cus_1', 'email' => 'ada@example.com', 'name' => 'Ada Lovelace',
            'created' => 1700000000,
            'address' => ['line1' => '1 Main St', 'city' => 'Boulder', 'state' => 'CO', 'postal_code' => '80301']],
        ['id' => 'cus_2', 'email' => 'bob@example.com', 'name' => '',
            'shipping' => ['address' => ['line1' => '2 Oak Ave', 'line2' => 'Apt 4', 'city' => 'Denver', 'state' => 'CO', 'postal_code' => '80202']]],
        ['id' => 'cus_3'], // no email, no name → skipped
    ];
    // Dry run + real sync → two pairs of pages
    $mock = new MockHandler([
        ...stripeSyncPages($subs, $customers),
        ...stripeSyncPages($subs, $customers),
    ]);
    [$kernel, $store] = stripeKernel($mock);
    $admin = stripeAdmin($kernel);
    $kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"rk_test_4eC39HqLyjWDarjtT1zdp7dc"}', 'stripe.dev', [], null, $admin);

    // Dry run reports but writes nothing
    $dry = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/subscribers',
        '{"dry_run":true}', 'stripe.dev', [], null, $admin));
    expect($dry['dry_run'])->toBeTrue()
        ->and($dry['customers'])->toBe(3)
        ->and($dry['created'])->toBe(2)
        ->and($dry['skipped'])->toBe(1)
        ->and(count($store->all('studio_subscribers')))->toBe(0);

    $sync = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/subscribers', '{}', 'stripe.dev', [], null, $admin));
    expect($sync['created'])->toBe(2)
        ->and($sync['updated'])->toBe(0)
        ->and($sync['skipped'])->toBe(1);

    $items = $store->all('studio_subscribers');
    expect(count($items))->toBe(2);

    $ada = null;
    $bob = null;
    foreach ($items as $i) {
        if (($i->stripe_customer_id ?? '') === 'cus_1') {
            $ada = $i;
        }
        if (($i->stripe_customer_id ?? '') === 'cus_2') {
            $bob = $i;
        }
    }
    expect($ada)->not->toBeNull()
        ->and($ada->name)->toBe('Ada Lovelace')
        ->and($ada->sub_status)->toBe('active')
        ->and($ada->expires)->toBe('2026-01-01')
        ->and($ada->addr1)->toBe('1 Main St')
        ->and($ada->city)->toBe('Boulder')
        ->and($ada->status)->toBe('private')
        ->and($bob)->not->toBeNull()
        ->and($bob->name)->toBe('Bob')           // name falls back to email local-part
        ->and($bob->sub_status)->toBe('lapsed')   // only a canceled sub
        ->and($bob->addr2)->toBe('Apt 4')         // shipping.address preferred
        ->and($bob->expires)->toBe('2025-01-01');
});

test('stripe subscriber sync is idempotent and merges pre-sync rows by email', function () {
    $subs = [
        ['id' => 'sub_1', 'customer' => 'cus_1', 'status' => 'active',
            'current_period_end' => 1767225600],
    ];
    $customers = [
        ['id' => 'cus_1', 'email' => 'pre@example.com', 'name' => 'Pre Existing', 'created' => 1700000000],
    ];
    // Two sync runs → two pairs of pages
    $mock = new MockHandler([
        ...stripeSyncPages($subs, $customers),
        ...stripeSyncPages($subs, $customers),
    ]);
    [$kernel, $store] = stripeKernel($mock);
    $admin = stripeAdmin($kernel);
    $kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"rk_test_4eC39HqLyjWDarjtT1zdp7dc"}', 'stripe.dev', [], null, $admin);

    // Pre-sync subscriber with the same email, hand-entered note
    $kernel->handle('POST', '/api/studio/subscribers',
        '{"name":"Pre Existing","email":"pre@example.com","note":"don\'t lose me"}',
        'stripe.dev', [], null, $admin);
    expect(count($store->all('studio_subscribers')))->toBe(1);

    $first = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/subscribers', '{}', 'stripe.dev', [], null, $admin));
    expect($first['created'])->toBe(0)
        ->and($first['updated'])->toBe(1);

    $items = $store->all('studio_subscribers');
    expect(count($items))->toBe(1); // merged, not duplicated
    $row = $items[0];
    expect($row->stripe_customer_id)->toBe('cus_1')
        ->and($row->note)->toBe("don't lose me")
        ->and($row->sub_status)->toBe('active');

    $second = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/subscribers', '{}', 'stripe.dev', [], null, $admin));
    expect($second['created'])->toBe(0)
        ->and($second['updated'])->toBe(1)
        ->and(count($store->all('studio_subscribers')))->toBe(1);
});

test('stripe ledger sync mirrors succeeded charges into studio_ledger', function () {
    $chargesPage = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'object' => 'list',
        'data' => [
            ['id' => 'ch_1', 'amount' => 2500, 'currency' => 'usd',
                'description' => 'Monthly membership', 'customer' => 'cus_1',
                'created' => 1767225600, 'refunded' => false, 'disputed' => false],
            ['id' => 'ch_2', 'amount' => 5000, 'currency' => 'usd',
                'description' => 'Donation', 'customer' => null,
                'created' => 1735689600, 'refunded' => true, 'disputed' => false],
            ['id' => 'ch_3', 'amount' => 0, 'currency' => 'usd',
                'description' => 'Zero auth', 'customer' => null,
                'created' => 1735689600, 'refunded' => false, 'disputed' => false],
        ],
        'has_more' => false,
    ]));
    // Two sync runs → two pages
    $mock = new MockHandler([$chargesPage, $chargesPage]);
    [$kernel, $store] = stripeKernel($mock);
    $admin = stripeAdmin($kernel);
    $kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"rk_test_4eC39HqLyjWDarjtT1zdp7dc"}', 'stripe.dev', [], null, $admin);

    // Category map roundtrip
    $kernel->handle('PUT', '/api/admin/stripe/ledger-categories',
        '{"map":{"membership":"dues","donation":"gifts"}}', 'stripe.dev', [], null, $admin);
    $cats = stripeBody($kernel->handle('GET', '/api/admin/stripe/ledger-categories', '', 'stripe.dev', [], null, $admin));
    expect($cats['map']['membership'])->toBe('dues');

    // Subscriber synced earlier, currently lapsed
    $store->upsert('studio_subscribers', [
        'name' => 'Ada', 'email' => 'ada@example.com', 'sub_status' => 'lapsed',
        'stripe_customer_id' => 'cus_1', 'status' => 'private',
        'created_by' => 1, 'created_by_name' => 'sys',
    ], 'sub-1-abc');

    $sync = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/ledger', '{}', 'stripe.dev', [], null, $admin));
    expect($sync['charges'])->toBe(3)
        ->and($sync['created'])->toBe(2)
        ->and($sync['skipped'])->toBe(1); // zero-amount charge

    $entries = $store->all('studio_ledger');
    expect(count($entries))->toBe(2);
    $byRef = [];
    foreach ($entries as $e) {
        $byRef[(string) $e->external_ref] = $e;
    }
    $ch1 = $byRef['ch_ch_1'];
    expect($ch1->kind)->toBe('income')
        ->and($ch1->amount_cents)->toBe(2500)
        ->and($ch1->category)->toBe('dues')
        ->and($ch1->entry_date)->toBe('2026-01-01')
        ->and($ch1->subscriber)->toBe('sub-1-abc')
        ->and($ch1->flag)->toBe('')
        ->and($ch1->status)->toBe('private');
    $ch2 = $byRef['ch_ch_2'];
    expect($ch2->category)->toBe('gifts')
        ->and($ch2->flag)->toBe('refunded')
        ->and($ch2->subscriber)->toBe('');

    // Linked subscriber touched: clean income → active + last_payment
    $sub = $store->find('studio_subscribers', 'sub-1-abc');
    expect($sub->sub_status)->toBe('active')
        ->and($sub->last_payment)->toBe('2026-01-01');

    // Re-sync: updates in place, no duplicates
    $again = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/ledger', '{}', 'stripe.dev', [], null, $admin));
    expect($again['created'])->toBe(0)
        ->and($again['updated'])->toBe(2)
        ->and(count($store->all('studio_ledger')))->toBe(2);
});

test('stripe ledger sync dry_run writes nothing and date range passes through', function () {
    $mock = new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'object' => 'list', 'data' => [], 'has_more' => false,
        ])),
    ]);
    [$kernel, $store] = stripeKernel($mock);
    $admin = stripeAdmin($kernel);
    $kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"rk_test_4eC39HqLyjWDarjtT1zdp7dc"}', 'stripe.dev', [], null, $admin);

    $dry = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/ledger',
        '{"dry_run":true,"from":"2026-01-01","to":"2026-01-31"}', 'stripe.dev', [], null, $admin));
    expect($dry['dry_run'])->toBeTrue()
        ->and($dry['charges'])->toBe(0)
        ->and(count($store->all('studio_ledger')))->toBe(0);
});

/** One catalog-sync run's worth of pages: products, then prices per product. */
function stripeCatalogPages(): array
{
    $page = fn (array $data): Response => new Response(200, ['Content-Type' => 'application/json'],
        json_encode(['object' => 'list', 'data' => $data, 'has_more' => false]));

    return [
        $page([
            ['id' => 'prod_1', 'name' => 'BMH Tee', 'active' => true,
                'description' => 'Heavyweight tee', 'metadata' => ['sku' => 'TEE-1']],
            ['id' => 'prod_2', 'name' => 'Trail Cap', 'active' => true],
            ['id' => 'prod_3', 'name' => 'Unpriced Thing', 'active' => true],
        ]),
        $page([['id' => 'price_1', 'unit_amount' => 1999, 'currency' => 'usd']]),
        $page([['id' => 'price_2', 'unit_amount_decimal' => '15.50', 'currency' => 'cad']]),
        $page([]), // prod_3 has no priced price → skipped
    ];
}

test('stripe catalog sync mirrors products into catalog_items', function () {
    $mock = new MockHandler([...stripeCatalogPages(), ...stripeCatalogPages()]);
    [$kernel, $store] = stripeKernel($mock);
    $admin = stripeAdmin($kernel);
    $kernel->handle('PUT', '/api/admin/stripe/key',
        '{"key":"rk_test_4eC39HqLyjWDarjtT1zdp7dc"}', 'stripe.dev', [], null, $admin);

    // Pre-existing TendrilMesh stock must survive the sync
    $store->upsertCatalogItem(['sku' => 'TEE-1', 'name' => 'Old Tee', 'price_cents' => 100, 'stock' => 7]);

    $sync = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/catalog', '{}', 'stripe.dev', [], null, $admin));
    expect($sync['products'])->toBe(3)
        ->and($sync['created'])->toBe(1)   // TEE-1 updated, prod_2 created
        ->and($sync['updated'])->toBe(1)
        ->and($sync['skipped'])->toBe(1);  // prod_3 unpriced

    $tee = $store->findCatalogItemBySku('TEE-1');
    expect($tee['name'])->toBe('BMH Tee')
        ->and($tee['price_cents'])->toBe(1999)
        ->and($tee['currency'])->toBe('USD')
        ->and($tee['stock'])->toBe(7)                    // TendrilMesh-side preserved
        ->and($tee['kind_meta']['stripe_product_id'])->toBe('prod_1');

    $cap = $store->findCatalogItemBySku('stripe_prod_2');
    expect($cap['name'])->toBe('Trail Cap')
        ->and($cap['price_cents'])->toBe(1550)          // decimal → cents
        ->and($cap['currency'])->toBe('CAD');

    expect($store->findCatalogItemBySku('stripe_prod_3'))->toBeNull();

    $again = stripeBody($kernel->handle('POST', '/api/admin/stripe/sync/catalog', '{}', 'stripe.dev', [], null, $admin));
    expect($again['created'])->toBe(0)
        ->and($again['updated'])->toBe(2);
});
