<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;

/**
 * Generic quote engine — priced estimates from named rate cards.
 *
 * Rate cards (admin-managed) declare a `kind` and `config`:
 *   fare:     {base_cents, per_km_cents, per_min_cents?, min_cents?, surge?}
 *   flat:     {amount_cents}
 *   unit:     {per_unit_cents, unit?}   — per hour/day/guest/etc.
 *
 * POST /api/quotes is public (ride-hail "3-tap" flow, price-before-book
 * everywhere). Distance is haversine between from/to lat,lng; time is an
 * optional caller-supplied minutes estimate (live ETA stays client-side).
 *
 * Routes:
 *   GET  /api/quotes/rate-cards            public list (active only)
 *   POST /api/quotes                       {rate_card, from?, to?, minutes?, units?}
 *   Admin: /api/admin/quotes/rate-cards    GET/POST (upsert by key)
 */
final class QuotesApi
{
    public function __construct(
        private readonly ContentStore $store,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        if ($path === '/api/quotes' || str_starts_with($path, '/api/quotes/')) {
            return $this->route($method, $path, $input, $actor, false);
        }
        if ($path === '/api/admin/quotes/rate-cards' || str_starts_with($path, '/api/admin/quotes/')) {
            return $this->route($method, str_replace('/api/admin/quotes', '/api/quotes', $path), $input, $actor, true);
        }

        return $this->error('Not found.', 404);
    }

    /** @return array{status: int, body: mixed} */
    private function route(string $method, string $path, array $input, ?array $actor, bool $admin): array
    {
        $isAdmin = $actor !== null && in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);

        if ($path === '/api/quotes/rate-cards' && $method === 'GET') {
            $cards = $admin
                ? $this->store->rateCards(false)
                : $this->store->rateCards(true);

            return $this->ok(['rate_cards' => array_map($this->presentCard(...), $cards)]);
        }
        if ($path === '/api/quotes' && $method === 'POST') {
            return $this->quote($input);
        }
        if ($path === '/api/quotes/rate-cards' && $method === 'POST') {
            if (! $isAdmin) {
                return $this->error('Admin role required.', 403);
            }

            return $this->saveCard($input);
        }

        return $this->error('Not found.', 404);
    }

    private function quote(array $input): array
    {
        $key = trim((string) ($input['rate_card'] ?? ''));
        $card = $key === '' ? null : $this->store->findRateCardByKey($key);
        if ($card === null || empty($card['active'])) {
            return $this->error('Unknown or inactive rate card.', 404);
        }
        $config = json_decode((string) $card['config'], true) ?: [];

        $cents = 0;
        $breakdown = ['rate_card' => $card['key'], 'kind' => $card['kind']];

        switch ($card['kind']) {
            case 'flat':
                $cents = (int) ($config['amount_cents'] ?? 0);
                $breakdown['flat_cents'] = $cents;
                break;

            case 'unit':
                $units = (float) ($input['units'] ?? $config['default_units'] ?? 1);
                if ($units <= 0) {
                    return $this->error('units must be positive.', 422);
                }
                $cents = (int) round($units * (float) ($config['per_unit_cents'] ?? 0));
                $breakdown += ['units' => $units, 'per_unit_cents' => $config['per_unit_cents'] ?? 0];
                break;

            case 'fare':
            default:
                $distanceKm = $this->distanceKm($input);
                $minutes = isset($input['minutes']) ? (float) $input['minutes'] : null;
                $base = (int) ($config['base_cents'] ?? 0);
                $distanceCents = $distanceKm === null ? 0
                    : (int) round($distanceKm * (float) ($config['per_km_cents'] ?? 0));
                $timeCents = ($minutes === null) ? 0
                    : (int) round($minutes * (float) ($config['per_min_cents'] ?? 0));
                $surge = (float) ($input['surge_multiplier'] ?? $config['surge'] ?? 1.0);
                $surge = max(0.5, min(5.0, $surge));
                $cents = (int) round(($base + $distanceCents + $timeCents) * $surge);
                $min = (int) ($config['min_cents'] ?? 0);
                if ($cents < $min) {
                    $cents = $min;
                }
                $breakdown += [
                    'base_cents' => $base,
                    'distance_km' => $distanceKm === null ? null : round($distanceKm, 3),
                    'distance_cents' => $distanceCents,
                    'minutes' => $minutes,
                    'time_cents' => $timeCents,
                    'surge_multiplier' => $surge,
                ];
                break;
        }

        $breakdown['total_cents'] = $cents;

        return $this->ok([
            'quote' => [
                'rate_card' => $card['key'],
                'name' => $card['name'],
                'cents' => $cents,
                'currency' => 'CAD',
                'breakdown' => $breakdown,
                'quoted_at' => gmdate('c'),
            ],
        ]);
    }

    /** Haversine km between from/to {lat,lng} pairs, or null if absent. */
    private function distanceKm(array $input): ?float
    {
        $from = $input['from'] ?? null;
        $to = $input['to'] ?? null;
        if (! is_array($from) || ! is_array($to)) {
            return null;
        }
        $lat1 = (float) ($from['lat'] ?? 0);
        $lng1 = (float) ($from['lng'] ?? 0);
        $lat2 = (float) ($to['lat'] ?? 0);
        $lng2 = (float) ($to['lng'] ?? 0);
        if ($lat1 === 0.0 && $lng1 === 0.0) {
            return null;
        }
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return round($r * 2 * atan2(sqrt($a), sqrt(1 - $a)), 3);
    }

    private function saveCard(array $input): array
    {
        $key = trim((string) ($input['key'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        if ($key === '' || $name === '') {
            return $this->error('key and name are required.', 422);
        }
        $kind = (string) ($input['kind'] ?? 'fare');
        if (! in_array($kind, ['fare', 'flat', 'unit'], true)) {
            return $this->error('kind must be fare, flat, or unit.', 422);
        }
        $config = is_array($input['config'] ?? null) ? $input['config'] : [];
        $this->store->upsertRateCard([
            'key' => $key, 'name' => $name, 'kind' => $kind,
            'config' => $config, 'active' => array_key_exists('active', $input) ? (int) (bool) $input['active'] : 1,
        ]);

        return $this->ok(['rate_card' => $this->store->findRateCardByKey($key)], 201);
    }

    private function presentCard(array $card): array
    {
        $card['config'] = json_decode((string) $card['config'], true) ?: [];

        return $card;
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: mixed} */
    private function error(string $message, int $status): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
