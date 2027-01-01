<?php

declare(strict_types=1);

use TendrilMesh\Node\Http\Kernel;
use TendrilMesh\Node\Tests\Support\KernelFactory;

function dmKernel(): Kernel
{
    // Village enabled so the village-standing bind key resolves —
    // Workstream J made the runtime opt-in per site-def.
    [$kernel] = KernelFactory::make('domicile', null, [], ['village' => true]);

    return $kernel;
}

/** Register a user and return the bearer header. */
function dmUser(Kernel $kernel, string $email, string $name = 'Member'): string
{
    $reg = json_decode($kernel->handle('POST', '/api/auth/register',
        json_encode(['name' => $name, 'email' => $email, 'password' => 'password123']),
        'domicile.test')->body, true);

    return 'Bearer '.$reg['token'];
}

/** Login an existing user, returning a distinct bearer header. */
function dmLogin(Kernel $kernel, string $email): string
{
    $login = json_decode($kernel->handle('POST', '/api/auth/login',
        json_encode(['email' => $email, 'password' => 'password123']),
        'domicile.test')->body, true);

    return 'Bearer '.$login['token'];
}

function dmJson($response): array
{
    return json_decode($response->body, true) ?? [];
}

function dmBind(Kernel $kernel, string $bearer, string $keys): array
{
    $response = $kernel->handle('GET', '/api/domicile/bind',
        '', 'domicile.test', ['keys' => $keys], null, $bearer);

    return dmJson($response)['bind_data'] ?? [];
}

test('domicile requires authentication', function () {
    $kernel = dmKernel();

    expect($kernel->handle('GET', '/api/domicile/bind?keys=profile', '', 'domicile.test')->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/domicile/sessions', '', 'domicile.test')->status)->toBe(401)
        ->and($kernel->handle('DELETE', '/api/domicile/sessions/1', '', 'domicile.test')->status)->toBe(401);
});

test('bind resolves core keys and nulls absent surfaces', function () {
    $kernel = dmKernel();
    $admin = dmUser($kernel, 'first@dm.test', 'First Admin'); // first registrant becomes admin
    $bearer = dmUser($kernel, 'member@dm.test', 'Member One');

    // Fresh nodes default to hosting their dormant village (upgrade
    // compat) — flip it off so this node genuinely lacks the surface.
    $kernel->handle('POST', '/api/village/host',
        json_encode(['hosted' => false]), 'domicile.test', [], null, $admin);

    $data = dmBind($kernel, $bearer,
        'profile,sessions,notifications,messages,apps,appointments,orders,village_standing,site_status');

    // Profile — shaped by DashboardApi::profile
    expect($data['profile']['name'])->toBe('Member One')
        ->and($data['profile']['email'])->toBe('member@dm.test')
        ->and($data['profile']['role'])->toBe('user');

    // Sessions — at least the bearer's own access token, flagged current
    $sessions = $data['sessions']['sessions'];
    expect($sessions)->not->toBeEmpty()
        ->and(array_sum(array_map(fn ($s) => $s['current'] ? 1 : 0, $sessions)))->toBe(1)
        ->and(array_sum(array_map(fn ($s) => $s['kind'] === 'access' ? 1 : 0, $sessions)))->toBeGreaterThanOrEqual(1);

    // Notifications — empty but well-formed
    expect($data['notifications'])->toHaveKeys(['data', 'unread']);

    // Messages — empty summary, not null (messaging is node-core)
    expect($data['messages']['conversations'])->toBe([])
        ->and($data['messages']['total'])->toBe(0);

    // Apps — office + site always; dashboard not for a plain member
    // on a site-def without a dashboard block
    expect($data['apps']['office']['available'])->toBeTrue()
        ->and($data['apps']['site']['available'])->toBeTrue()
        ->and($data['apps']['dashboard']['available'])->toBeFalse();

    // Absent surfaces resolve to null, never errors
    expect($data['appointments'])->toBeNull()   // no bookable services
        ->and($data['orders'])->toBeNull()      // no store catalog
        ->and($data['village_standing'])->toBeNull(); // village not hosted

    // Site status — node-local, control reported not linked
    expect($data['site_status']['requests'])->toBe([])
        ->and($data['site_status']['control'])->toBe('not_linked');
});

test('bind rejects missing keys and unknown keys resolve null', function () {
    $kernel = dmKernel();
    $bearer = dmUser($kernel, 'keys@dm.test');

    expect($kernel->handle('GET', '/api/domicile/bind', '', 'domicile.test', [], null, $bearer)->status)->toBe(422);

    $data = dmBind($kernel, $bearer, 'profile,nonsense');
    expect($data['nonsense'])->toBeNull()
        ->and($data['profile']['email'])->toBe('keys@dm.test');
});

test('sessions: revoke kills the targeted session only', function () {
    $kernel = dmKernel();
    $first = dmUser($kernel, 'sessions@dm.test', 'Session Holder');
    $second = dmLogin($kernel, 'sessions@dm.test');

    // Two logins = at least two access tokens; the second is current.
    $sessions = dmBind($kernel, $second, 'sessions')['sessions']['sessions'];
    $other = null;
    foreach ($sessions as $session) {
        if ($session['kind'] === 'access' && ! $session['current']) {
            $other = (int) $session['id'];

            break;
        }
    }
    expect($other)->not->toBeNull();

    $revoked = $kernel->handle('DELETE', "/api/domicile/sessions/{$other}",
        '', 'domicile.test', [], null, $second);
    expect($revoked->status)->toBe(200);

    // The revoked session is gone; the current one still works, and
    // the revoked token can no longer authenticate.
    expect($kernel->handle('GET', '/api/auth/me', '', 'domicile.test', [], null, $first)->status)->toBe(401)
        ->and($kernel->handle('GET', '/api/auth/me', '', 'domicile.test', [], null, $second)->status)->toBe(200);

    // Revoking an id that is not one of the member's sessions 404s.
    expect($kernel->handle('DELETE', '/api/domicile/sessions/999999',
        '', 'domicile.test', [], null, $second)->status)->toBe(404);
});

test('apps: dashboard link appears for an admin on a dashboard site', function () {
    [$kernel, $store, $sites, $config] = KernelFactory::make('domicile');

    // Site-def with a dashboard block for the test host.
    file_put_contents(
        $config->storagePath.'/site-definitions/domicile.test.json',
        json_encode([
            'site' => [
                'title' => 'Domicile Site',
                'dashboard' => ['route' => '/dashboard', 'opa' => ['default' => 'overview']],
            ],
            'pages' => [['id' => 'home', 'title' => 'Home']],
        ]));

    // First registrant becomes the node admin.
    $admin = dmUser($kernel, 'admin@dm.test', 'Node Admin');
    $plain = dmUser($kernel, 'plain@dm.test', 'Plain Member');

    $adminApps = dmBind($kernel, $admin, 'apps')['apps'];
    expect($adminApps['dashboard']['available'])->toBeTrue()
        ->and($adminApps['office']['available'])->toBeTrue();

    $plainApps = dmBind($kernel, $plain, 'apps')['apps'];
    expect($plainApps['dashboard']['available'])->toBeFalse()
        ->and($plainApps['office']['available'])->toBeTrue();
});

test('site_status reflects node-local website requests', function () {
    [$kernel, $store] = KernelFactory::make('domicile');
    $bearer = dmUser($kernel, 'builder@dm.test', 'Site Builder');

    $store->createWebsiteRequest([
        'contact_name' => 'Site Builder',
        'contact_email' => 'builder@dm.test',
        'business_name' => 'Builder Studio',
        'website_type' => 'business',
        'requested_config' => [],
    ]);

    $status = dmBind($kernel, $bearer, 'site_status')['site_status'];
    expect($status['requests'])->toHaveCount(1)
        ->and($status['requests'][0]['business_name'])->toBe('Builder Studio')
        ->and($status['control'])->toBe('not_linked');
});

test('village standing resolves only while the node hosts a village', function () {
    $kernel = dmKernel();
    $admin = dmUser($kernel, 'mayor@dm.test', 'Village Admin');

    // Fresh nodes default to hosted (upgrade compat), so flip it off
    // first — an unhosted village must null the standing key.
    $kernel->handle('POST', '/api/village/host',
        json_encode(['hosted' => false]), 'domicile.test', [], null, $admin);
    expect(dmBind($kernel, $admin, 'village_standing')['village_standing'])->toBeNull();

    // Host the village (admin action), then standing resolves.
    $kernel->handle('POST', '/api/village/host',
        json_encode(['hosted' => true]), 'domicile.test', [], null, $admin);

    $standing = dmBind($kernel, $admin, 'village_standing')['village_standing'];
    expect($standing)->not->toBeNull()
        ->and($standing['role_rank'])->toBeGreaterThanOrEqual(4);
});

test('site-config carries the default domicile block', function () {
    [$kernel] = KernelFactory::make('domicile');

    $config = dmJson($kernel->handle('GET', '/api/site-config', '', 'domicile.test'));

    expect($config['domicile']['home'])->toBeTrue()
        ->and($config['domicile']['views'])->toContain('overview')
        ->and($config['domicile']['views'])->toContain('site');

    $views = $config['domicile']['views'];
    $village = null;
    foreach ($views as $view) {
        if (is_array($view) && ($view['id'] ?? '') === 'village') {
            $village = $view;
        }
    }
    expect($village)->not->toBeNull()
        ->and($village['requires']['endpoint'])->toBe('/village/info')
        ->and($village['requires']['path'])->toBe('hosted')
        ->and($village['requires']['expect'])->toBe(true);
});

test('a site-curated domicile block is the allowlist, not merged', function () {
    [$kernel, $store, $sites, $config] = KernelFactory::make('domicile');

    file_put_contents(
        $config->storagePath.'/site-definitions/domicile.test.json',
        json_encode([
            'site' => ['title' => 'Curated Site'],
            'domicile' => ['home' => false, 'views' => ['overview', 'account']],
            'pages' => [['id' => 'home', 'title' => 'Home']],
        ]));

    $merged = dmJson($kernel->handle('GET', '/api/site-config', '', 'domicile.test'));

    expect($merged['domicile']['home'])->toBeFalse()
        ->and($merged['domicile']['views'])->toBe(['overview', 'account']);
});
