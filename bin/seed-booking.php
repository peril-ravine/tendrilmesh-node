#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Seed a booking provider, services, and weekly availability on a node.
 *
 * Canonical home: tendrilmesh-node package. Nodes reach it through the
 * vendor symlink — run from the node root:
 *
 *   php vendor/bramblebushlabs/tendrilmesh-node/bin/seed-booking.php \
 *       --spec=booking-seed.json [--user-email=EMAIL | --user-id=ID]
 *
 * Or from anywhere with an explicit node dir:
 *
 *   php /path/to/tendrilmesh-node/bin/seed-booking.php --node-dir=/path/to/node \
 *       --spec=booking-seed.json
 *
 * Spec JSON shape:
 *   {
 *     "provider": {"name": "...", "timezone": "America/Vancouver"},
 *     "services": [{"name": "...", "description": "...", "duration_min": 60}],
 *     "availability": {"kind": "open", "weekdays": [2,3,4,5,6],
 *                      "start_min": 480, "end_min": 1080}
 *   }
 *
 * Idempotent: skips the provider if one with the same name exists, and
 * only creates services/blocks that are missing. Pass --user-* to attach
 * the provider to a registered account so they can manage it via
 * /api/booking/admin/*.
 */

use Dotenv\Dotenv;
use TendrilMesh\Node\Bootstrap;

$options = getopt('', [
    'node-dir:', 'spec:', 'user-email:', 'user-id:', 'help',
]);
if (isset($options['help'])) {
    echo "Usage: php seed-booking.php [--node-dir=DIR] --spec=FILE.json [--user-email=EMAIL | --user-id=ID]\n";
    exit(0);
}

$nodeDir = rtrim((string) ($options['node-dir'] ?? getcwd()), '/');
if (! is_dir($nodeDir.'/vendor')) {
    fwrite(STDERR, "No vendor/ under {$nodeDir} — pass --node-dir or run from the node root.\n");
    exit(1);
}
require $nodeDir.'/vendor/autoload.php';
if (is_file($nodeDir.'/.env')) {
    Dotenv::createImmutable($nodeDir)->safeLoad();
}

$specFile = (string) ($options['spec'] ?? '');
if ($specFile === '' || ! is_file($specFile)) {
    fwrite(STDERR, "Missing or unreadable --spec file.\n");
    exit(1);
}
$spec = json_decode((string) file_get_contents($specFile), true);
if (! is_array($spec)) {
    fwrite(STDERR, "Spec file is not valid JSON.\n");
    exit(1);
}

$app = new Bootstrap;
$store = $app->content;

$userId = null;
if (isset($options['user-id'])) {
    $userId = (int) $options['user-id'];
} elseif (isset($options['user-email'])) {
    $user = $store->findUserByEmail(strtolower(trim((string) $options['user-email'])));
    if ($user === null) {
        fwrite(STDERR, "No user found for that email — register first via /api/auth/register.\n");
        exit(1);
    }
    $userId = (int) $user['id'];
}

// --- Provider -------------------------------------------------------------
$providerSpec = $spec['provider'] ?? [];
$providerName = (string) ($providerSpec['name'] ?? '');
if ($providerName === '') {
    fwrite(STDERR, "Spec must define provider.name.\n");
    exit(1);
}
$provider = null;
foreach ($store->bookingProviders() as $p) {
    if (strcasecmp((string) $p['name'], $providerName) === 0) {
        $provider = $p;
        break;
    }
}
if ($provider === null) {
    $provider = $store->createBookingProvider([
        'user_id' => $userId,
        'name' => $providerName,
        'timezone' => (string) ($providerSpec['timezone'] ?? 'UTC'),
        'active' => 1,
    ]);
    echo "Created provider #{$provider['id']} ({$providerName})\n";
} else {
    if ($userId !== null && (int) ($provider['user_id'] ?? 0) !== $userId) {
        $store->updateBookingProvider((int) $provider['id'], ['user_id' => $userId]);
        echo "Provider #{$provider['id']} linked to user #{$userId}\n";
    }
    echo "Provider #{$provider['id']} already exists — skipping\n";
}
$providerId = (int) $provider['id'];

// --- Services ---------------------------------------------------------------
$services = $spec['services'] ?? [];
$existing = [];
foreach ($store->bookingServices($providerId) as $s) {
    $existing[strtolower((string) $s['name'])] = $s;
}
$serviceIds = [];
foreach ($services as $svc) {
    $name = (string) ($svc['name'] ?? '');
    if ($name === '') {
        continue;
    }
    $key = strtolower($name);
    if (isset($existing[$key])) {
        $serviceIds[$name] = (int) $existing[$key]['id'];
        echo "Service '{$name}' already exists (#{$serviceIds[$name]})\n";

        continue;
    }
    $created = $store->createBookingService([
        'name' => $name,
        'description' => (string) ($svc['description'] ?? ''),
        'duration_min' => (int) ($svc['duration_min'] ?? 60),
        'provider_id' => $providerId,
    ]);
    $serviceIds[$name] = (int) $created['id'];
    echo "Created service '{$name}' (#{$created['id']})\n";
}

// --- Weekly availability -----------------------------------------------------
// weekday uses PHP convention: 0=Sunday..6=Saturday.
$avail = $spec['availability'] ?? null;
if (is_array($avail)) {
    $kind = (string) ($avail['kind'] ?? 'open');
    $weekdays = $avail['weekdays'] ?? [2, 3, 4, 5, 6];
    $startMin = (int) ($avail['start_min'] ?? 480);   // 08:00
    $endMin = (int) ($avail['end_min'] ?? 1080);     // 18:00
    $existingBlocks = $store->bookingBlocks($providerId, $kind);
    $have = [];
    foreach ($existingBlocks as $b) {
        $have[$b['weekday'].'|'.$b['start_min'].'|'.$b['end_min']] = true;
    }
    foreach ($weekdays as $dow) {
        $key = $dow.'|'.$startMin.'|'.$endMin;
        if (isset($have[$key])) {
            echo "Block {$kind} weekday={$dow} already exists\n";

            continue;
        }
        $block = $store->createBookingBlock([
            'provider_id' => $providerId,
            'kind' => $kind,
            'weekday' => (int) $dow,
            'start_min' => $startMin,
            'end_min' => $endMin,
        ]);
        echo "Created {$kind} block #{$block['id']} weekday={$dow}\n";
    }
}

echo "Done. Provider #{$providerId}, ".count($serviceIds)." service(s).\n";
