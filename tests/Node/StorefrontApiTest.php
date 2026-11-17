<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Trellis\Node\Api\BookingApi;
use Trellis\Node\Api\ClaimsApi;
use Trellis\Node\Api\CommerceApi;
use Trellis\Node\Api\CommunityApi;
use Trellis\Node\Api\DashboardApi;
use Trellis\Node\Api\DiagnosticsApi;
use Trellis\Node\Api\DigitalCommonsApi;
use Trellis\Node\Api\EventsApi;
use Trellis\Node\Api\MessagingApi;
use Trellis\Node\Api\MusicApi;
use Trellis\Node\Api\ObservabilityApi;
use Trellis\Node\Api\ReputationApi;
use Trellis\Node\Api\SchedulingApi;
use Trellis\Node\Api\SeriesApi;
use Trellis\Node\Api\SiteAdminApi;
use Trellis\Node\Api\SocialApi;
use Trellis\Node\Api\StorefrontApi;
use Trellis\Node\Api\VillageApi;
use Trellis\Node\Api\WorkflowsApi;
use Trellis\Node\Assets\AssetServer;
use Trellis\Node\Auth\ApiAuth;
use Trellis\Node\Auth\AuthService;
use Trellis\Node\Config\NodeConfig;
use Trellis\Node\Content\ContentMerger;
use Trellis\Node\Content\ContentStore;
use Trellis\Node\Gossip\GossipClient;
use Trellis\Node\Http\Kernel;
use Trellis\Node\Site\SiteConfigStore;

function storeKernel(): array
{
    @unlink(sys_get_temp_dir().'/trellis-node-store-test-'.getmypid().'.sqlite');
    $config = new NodeConfig(
        controlUrl: 'http://control.test',
        publicKey: 'test-pubkey',
        displayName: 'store-node',
        signingKey: 'shared-signing-key',
        address: 'http://sched.test:3000',
        port: 3000,
        region: 'us-east',
        storagePath: sys_get_temp_dir().'/trellis-node-store-site-'.getmypid(),
    );
    $store = new ContentStore(sys_get_temp_dir().'/trellis-node-store-test-'.getmypid().'.sqlite');
    $logger = new Logger('test', [new NullHandler]);
    $auth = new ApiAuth($store);
    $sites = new SiteConfigStore($config);

    $kernel = new Kernel(
        $config,
        new AssetServer($config),
        new GossipClient($config, new Client, $logger),
        $logger,
        $sites,
        new ContentMerger($store),
        $store,
        $auth,
        new AuthService($store),
        new DashboardApi($store, $config),
        new ObservabilityApi($store, $config),
        new SiteAdminApi($sites, $store),
        new ReputationApi($store, $config),
        new DigitalCommonsApi($store, $config),
        new CommunityApi($store),
        new SeriesApi($store),
        new EventsApi($store),
        new MusicApi($store),
        new MessagingApi($store),
        new CommerceApi($store),
        null, // timeline
        null, // realtime
        new DiagnosticsApi($store, $config, new AssetServer($config), $sites),
        null, // control
        new VillageApi($store, $config, null, null),
        new BookingApi($store, $sites),
        new SocialApi($store),
        null, // templates
        new WorkflowsApi($store),
        new SchedulingApi($store),
        new ClaimsApi($store),
        new StorefrontApi($store),
    );

    return [$kernel, $store];
}

function storeRegister(Kernel $kernel, string $email): array
{
    $response = $kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => ucfirst(explode('@', $email)[0]), 'email' => $email, 'password' => 'password123']),
        'store.dev');

    return json_decode($response->body, true);
}

function storeToken(Kernel $kernel, string $email): string
{
    $login = $kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']), 'store.dev');

    return 'Bearer '.json_decode($login->body, true)['token'];
}

function storeBody($response): array
{
    return json_decode($response->body, true) ?? [];
}

test('catalog → cart → checkout → payment → escrow payout flow', function () {
    [$kernel] = storeKernel();
    $admin = storeRegister($kernel, 'boss@store.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/users',
        '{"name":"Buyer","email":"buyer@store.dev","password":"password123","role":"user"}',
        'store.dev', [], null, $adminToken);
    $buyerToken = storeToken($kernel, 'buyer@store.dev');

    // Admin seeds catalog
    $item = $kernel->handle('POST', '/api/admin/store/catalog',
        json_encode(['sku' => 'MUG-1', 'name' => 'Ceramic Mug', 'kind' => 'good', 'price_cents' => 2500, 'stock' => 10, 'vendor_id' => 7]),
        'store.dev', [], null, $adminToken);
    expect($item->status)->toBe(201);
    $skuItem = $kernel->handle('POST', '/api/admin/store/catalog',
        json_encode(['sku' => 'PLAN-M', 'name' => 'Maker Plan', 'kind' => 'subscription', 'price_cents' => 1500]),
        'store.dev', [], null, $adminToken);
    expect($skuItem->status)->toBe(201);

    // Public catalog browse (no auth needed for GET /catalog)
    $catalog = storeBody($kernel->handle('GET', '/api/store/catalog', '', 'store.dev'));
    expect(collect($catalog['items'])->where('sku', 'MUG-1')->isNotEmpty())->toBeTrue();

    // Non-admin cannot write catalog
    expect($kernel->handle('POST', '/api/admin/store/catalog',
        '{"sku":"X","name":"X"}', 'store.dev', [], null, $buyerToken)->status)->toBe(403);

    // Buyer adds to cart by sku, checks out
    $add = storeBody($kernel->handle('POST', '/api/store/cart/items',
        '{"sku":"MUG-1","qty":2}', 'store.dev', [], null, $buyerToken));
    expect($add['subtotal_cents'])->toBe(5000);
    $cartItemId = $add['items'][0]['id'];

    $checkout = storeBody($kernel->handle('POST', '/api/store/checkout',
        json_encode(['tax_cents' => 500, 'shipping_cents' => 1200]), 'store.dev', [], null, $buyerToken));
    expect($checkout['order']['total_cents'])->toBe(6700)
        ->and($checkout['order']['status'])->toBe('pending');
    $orderId = $checkout['order']['id'];

    // Stock decremented
    $mug = collect(storeBody($kernel->handle('GET', '/api/store/catalog', '', 'store.dev'))['items'])->firstWhere('sku', 'MUG-1');
    expect($mug['stock'])->toBe(8);

    // Buyer pays with escrow + vendor payee → payment held
    $pay = storeBody($kernel->handle('POST', "/api/store/orders/{$orderId}/pay",
        json_encode(['milestone' => 'deposit', 'status' => 'held_escrow', 'payee' => 'vendor-7', 'amount_cents' => 3350]),
        'store.dev', [], null, $buyerToken));
    expect($pay['payment']['status'])->toBe('held_escrow');
    $pid = $pay['payment']['id'];

    // No payout yet
    $payouts = storeBody($kernel->handle('GET', '/api/admin/store/payouts', '', 'store.dev', [], null, $adminToken));
    expect($payouts['payouts'])->toBeEmpty();

    // Admin releases escrow → payout created for payee
    $rel = $kernel->handle('PUT', "/api/admin/store/payments/{$pid}/status",
        '{"status":"released"}', 'store.dev', [], null, $adminToken);
    expect($rel->status)->toBe(200);
    $payouts2 = storeBody($kernel->handle('GET', '/api/admin/store/payouts', '', 'store.dev', [], null, $adminToken));
    expect($payouts2['payouts'])->toHaveCount(1)
        ->and($payouts2['payouts'][0]['payee'])->toBe('vendor-7')
        ->and($payouts2['payouts'][0]['amount_cents'])->toBe(3350);
    $payoutId = $payouts2['payouts'][0]['id'];
    $kernel->handle('PUT', "/api/admin/store/payouts/{$payoutId}/paid", '', 'store.dev', [], null, $adminToken);

    // Orders list for admin
    $orders = storeBody($kernel->handle('GET', '/api/admin/store/orders', '', 'store.dev', ['status' => 'paid'], null, $adminToken));
    expect(collect($orders['orders'])->where('id', $orderId)->isNotEmpty())->toBeTrue();
});

test('subscriptions and auctions with anti-sniping', function () {
    [$kernel] = storeKernel();
    $admin = storeRegister($kernel, 'boss@store.dev');
    $adminToken = 'Bearer '.$admin['token'];
    $kernel->handle('POST', '/api/users',
        '{"name":"Fan","email":"fan@store.dev","password":"password123","role":"user"}',
        'store.dev', [], null, $adminToken);
    $fanToken = storeToken($kernel, 'fan@store.dev');

    // Subscription item + subscribe
    $plan = $kernel->handle('POST', '/api/admin/store/catalog',
        json_encode(['sku' => 'SUB-1', 'name' => 'Supporter', 'kind' => 'subscription', 'price_cents' => 500]),
        'store.dev', [], null, $adminToken);
    $planId = json_decode($plan->body, true)['id'];
    $sub = storeBody($kernel->handle('POST', '/api/store/subscriptions',
        json_encode(['catalog_item_id' => $planId, 'months' => 3]), 'store.dev', [], null, $fanToken));
    expect($sub['subscription']['status'])->toBe('active');
    $mine = storeBody($kernel->handle('GET', '/api/store/subscriptions/mine', '', 'store.dev', [], null, $fanToken));
    expect($mine['subscriptions'])->toHaveCount(1);
    $kernel->handle('DELETE', "/api/store/subscriptions/{$sub['subscription']['id']}", '', 'store.dev', [], null, $fanToken);

    // Auction: open now, ends in 10 min, extend window 120s
    $now = time();
    $auc = $kernel->handle('POST', '/api/admin/store/auctions',
        json_encode([
            'catalog_item_id' => 1, 'title' => 'Rare Print',
            'starts_at' => gmdate('Y-m-d H:i:s', $now - 60),
            'ends_at' => gmdate('Y-m-d H:i:s', $now + 600),
            'start_price_cents' => 1000, 'min_increment_cents' => 500, 'extend_window_sec' => 120,
            'status' => 'open',
        ]), 'store.dev', [], null, $adminToken);
    $auctionId = json_decode($auc->body, true)['id'];

    // Below minimum rejected
    $low = $kernel->handle('POST', "/api/store/auctions/{$auctionId}/bid",
        '{"amount_cents":500}', 'store.dev', [], null, $fanToken);
    expect($low->status)->toBe(409);

    // Valid bid
    $bid = storeBody($kernel->handle('POST', "/api/store/auctions/{$auctionId}/bid",
        '{"amount_cents":1500}', 'store.dev', [], null, $fanToken));
    expect($bid['bid_id'] ?? null)->not->toBeNull();

    // Second bidder must exceed high + increment
    $kernel->handle('POST', '/api/users',
        '{"name":"Rival","email":"rival@store.dev","password":"password123","role":"user"}',
        'store.dev', [], null, $adminToken);
    $rivalToken = storeToken($kernel, 'rival@store.dev');
    $under = $kernel->handle('POST', "/api/store/auctions/{$auctionId}/bid",
        '{"amount_cents":1800}', 'store.dev', [], null, $rivalToken);
    expect($under->status)->toBe(409);
    $ok = storeBody($kernel->handle('POST', "/api/store/auctions/{$auctionId}/bid",
        '{"amount_cents":2000}', 'store.dev', [], null, $rivalToken));
    expect($ok['bid_id'] ?? null)->not->toBeNull();

    // Close → winner recorded
    $closed = storeBody($kernel->handle('POST', "/api/admin/store/auctions/{$auctionId}/close", '', 'store.dev', [], null, $adminToken));
    expect($closed['auction']['status'])->toBe('closed')
        ->and($closed['auction']['winning_bid_id'])->not->toBeNull();
});
