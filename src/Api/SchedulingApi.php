<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

/**
 * Serialized asset scheduling + shift rosters (H.3 primitive 5).
 *
 * Complements BookingApi (provider appointments) with bookable shared
 * resources — machines, rooms, vehicles — where two jobs can never
 * overlap, plus staff shift rosters.
 *
 * Routes (all under /api/schedule):
 *   GET    /assets                     list assets (?all=1 includes inactive)
 *   POST   /assets                     upsert {key,name,kind?,buffer_min?,capacity?,meta?,active?}
 *   GET    /bookings                   list (?asset_id&holder_user_id&status&from&to)
 *   POST   /bookings                   book {asset_id|asset,starts_at,ends_at,...}
 *   PATCH  /bookings/{id}              update {starts_at?,ends_at?,status?,note?,holder_label?}
 *   DELETE /bookings/{id}              cancel (status=cancelled)
 *   GET    /availability               free windows ?asset_id&from&to
 *   GET    /shifts                     roster ?user_id&from&to
 *   POST   /shifts                     add shift {user_id?,label?,role?,starts_at,ends_at,note?}
 *   DELETE /shifts/{id}                remove shift
 *
 * Conflict rule: an asset's buffer_min pads every booking, so back-to-
 * back jobs keep turnaround time. Creation uses BEGIN IMMEDIATE + a
 * recheck so concurrent claims serialize instead of double-booking.
 * Asset administration requires admin or the `scheduler` permission;
 * anyone authenticated may book and view their own bookings.
 */
final class SchedulingApi
{
    use ApiResponses;

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?NodeConfig $config = null,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/schedule'));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }

        if ($rest === '/assets' && $method === 'GET') {
            return $this->ok(['assets' => $this->store->scheduleAssets(! isset($query['all']))]);
        }
        if ($rest === '/assets' && $method === 'POST') {
            return $this->saveAsset($actor, $input);
        }
        if ($rest === '/bookings' && $method === 'GET') {
            return $this->ok(['bookings' => $this->store->scheduleBookings($query)]);
        }
        if ($rest === '/bookings' && $method === 'POST') {
            return $this->book($actor, $input);
        }
        if (preg_match('#^/bookings/(\d+)$#', $rest, $m) === 1 && $method === 'PATCH') {
            return $this->updateBooking($actor, (int) $m[1], $input);
        }
        if (preg_match('#^/bookings/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->updateBooking($actor, (int) $m[1], ['status' => 'cancelled']);
        }
        if ($rest === '/availability' && $method === 'GET') {
            return $this->availability($query);
        }
        if ($rest === '/solve' && $method === 'POST') {
            return $this->solve($input);
        }
        if ($rest === '/shifts' && $method === 'GET') {
            return $this->ok(['shifts' => $this->store->scheduleShifts($query)]);
        }
        if ($rest === '/shifts' && $method === 'POST') {
            return $this->addShift($actor, $input);
        }
        if (preg_match('#^/shifts/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE') {
            return $this->deleteShift($actor, (int) $m[1]);
        }

        return $this->error('Not found.', 404);
    }

    private function canAdminAssets(array $actor): bool
    {
        if ($this->isAdmin($actor)) {
            return true;
        }
        $uid = $actor['user_id'] ?? null;

        return $uid !== null && in_array('scheduler', $this->store->userPermissions((int) $uid), true);
    }

    private function saveAsset(array $actor, array $input): array
    {
        if (! $this->canAdminAssets($actor)) {
            return $this->error('Admin or scheduler permission required.', 403);
        }
        $key = trim((string) ($input['key'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        if ($key === '' || $name === '') {
            return $this->error('key and name are required.', 422);
        }

        $id = $this->store->upsertScheduleAsset($input);

        return $this->ok(['id' => $id['id'], 'key' => $key]);
    }

    /** Resolve asset by id or key. @return array<string, mixed>|null */
    private function resolveAsset(array $input): ?array
    {
        if (isset($input['asset_id'])) {
            return $this->store->findScheduleAsset((int) $input['asset_id']);
        }
        $key = trim((string) ($input['asset'] ?? ''));

        return $key === '' ? null : $this->store->findScheduleAssetByKey($key);
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function book(array $actor, array $input): array
    {
        $multi = $input['assets'] ?? $input['asset_ids'] ?? null;
        if (is_array($multi) && $multi !== []) {
            return $this->bookGroup($actor, $multi, $input);
        }
        $asset = $this->resolveAsset($input);
        if ($asset === null) {
            return $this->error('Unknown asset.', 404);
        }
        if (empty($asset['active'])) {
            return $this->error('Asset is inactive.', 409);
        }
        [$start, $end] = $this->parseRange($input);
        if ($start === null) {
            return $this->error('Valid starts_at and ends_at (ISO 8601) are required.', 422);
        }

        $status = (string) ($input['status'] ?? 'confirmed');
        if (! in_array($status, ['held', 'confirmed'], true)) {
            $status = 'confirmed';
        }

        // Serialized lock: hold the write lock while checking + inserting
        // so two simultaneous claims can't both pass the conflict check.
        $id = $this->store->transaction(function () use ($asset, $start, $end, $input, $actor, $status) {
            $conflicts = $this->store->scheduleConflicts((int) $asset['id'], $start, $end);
            if ($conflicts !== []) {
                return ['conflict' => $conflicts[0]];
            }

            return ['id' => $this->store->createScheduleBooking([
                'asset_id' => (int) $asset['id'],
                'starts_at' => $start,
                'ends_at' => $end,
                'holder_user_id' => $actor['user_id'] ?? ($input['holder_user_id'] ?? null),
                'holder_label' => $input['holder_label'] ?? ($actor['name'] ?? null),
                'ref_type' => $input['ref_type'] ?? null,
                'ref_id' => isset($input['ref_id']) ? (string) $input['ref_id'] : null,
                'status' => $status,
                'note' => $input['note'] ?? null,
                'created_by' => $actor['user_id'] ?? null,
            ])];
        });

        if (isset($id['conflict'])) {
            $c = $id['conflict'];

            return $this->error(
                "Asset '{$asset['name']}' is already booked {$c['starts_at']} → {$c['ends_at']}.",
                409,
                ['conflict' => $c]
            );
        }

        $booking = $this->store->findScheduleBooking($id['id']);
        $this->realtime?->broadcast('schedule.booking.created', ['schedule.'.$asset['key'].'.'.$this->channelDomain()], [
            'booking' => $booking, 'at' => gmdate('c'),
        ]);

        return $this->ok(['id' => $id['id'], 'asset' => $asset['key'], 'starts_at' => $start, 'ends_at' => $end]);
    }

    /**
     * Atomic multi-asset booking — the generic constraint lock. Every
     * listed asset (key or id) must be free for the same window; if any
     * conflicts, nothing is booked. One booking row per asset, linked
     * by booking_groups.id. Covers triple-lock patterns (room +
     * provider + equipment) and any N-resource claim.
     *
     * @param  array<int, mixed>  $refs
     * @param  array<string, mixed>  $input
     */
    /**
     * Constraint solver (X.2): find ONE valid assignment of distinct
     * assets across requirement pools for a window. Each requirement is
     * {any_of: [asset keys|ids], count: n, label?} — e.g. "1 cabin from
     * cabins 1-20 + 1 guide from guides + 2 heli seats". Assets already
     * booked (incl. buffer) are excluded; no asset may satisfy two
     * requirements. Backtracking search, smallest pool first.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}
     */
    private function solve(array $input): array
    {
        [$start, $end] = $this->parseRange($input);
        if ($start === null) {
            return $this->error('Valid starts_at and ends_at (ISO 8601) are required.', 422);
        }
        $reqs = $input['requirements'] ?? null;
        if (! is_array($reqs) || $reqs === []) {
            return $this->error('requirements[] is required.', 422);
        }

        // Expand each requirement into its free candidate assets.
        $pools = [];
        foreach ($reqs as $i => $req) {
            $refs = $req['any_of'] ?? $req['assets'] ?? null;
            if (! is_array($refs) || $refs === []) {
                return $this->error("requirements[{$i}].any_of[] is required.", 422);
            }
            $need = max(1, (int) ($req['count'] ?? 1));
            $candidates = [];
            foreach ($refs as $ref) {
                $asset = is_int($ref) || ctype_digit((string) $ref)
                    ? $this->store->findScheduleAsset((int) $ref)
                    : $this->store->findScheduleAssetByKey(trim((string) $ref));
                if ($asset === null || empty($asset['active'])) {
                    continue;
                }
                if ($this->store->scheduleConflicts((int) $asset['id'], $start, $end) !== []) {
                    continue;
                }
                $candidates[] = $asset;
            }
            if (count($candidates) < $need) {
                return $this->error("No valid assignment: requirement '".($req['label'] ?? $i)."' needs {$need}, only ".count($candidates).' free.', 422);
            }
            $pools[] = ['label' => (string) ($req['label'] ?? 'req'.$i), 'need' => $need, 'candidates' => $candidates];
        }
        // Smallest pools first for efficient backtracking.
        usort($pools, fn ($a, $b) => count($a['candidates']) <=> count($b['candidates']));

        $used = [];
        $assignment = [];
        $solveReq = function (int $idx) use (&$solveReq, &$used, &$assignment, $pools): bool {
            if ($idx >= count($pools)) {
                return true;
            }
            $pool = $pools[$idx];
            $picked = [];
            $try = function (int $ci, int $left) use (&$try, &$picked, $pool, &$used, &$solveReq, $idx, &$assignment): bool {
                if ($left === 0) {
                    foreach ($picked as $a) {
                        $used[(int) $a['id']] = true;
                    }
                    $assignment[$pool['label']] = array_map(fn ($a) => $a['key'], $picked);
                    if ($solveReq($idx + 1)) {
                        return true;
                    }
                    unset($assignment[$pool['label']]);
                    foreach ($picked as $a) {
                        unset($used[(int) $a['id']]);
                    }

                    return false;
                }
                for ($j = $ci; $j <= count($pool['candidates']) - $left; $j++) {
                    $a = $pool['candidates'][$j];
                    if (isset($used[(int) $a['id']])) {
                        continue;
                    }
                    $picked[] = $a;
                    if ($try($j + 1, $left - 1)) {
                        return true;
                    }
                    array_pop($picked);
                }

                return false;
            };

            return $try(0, $pool['need']);
        };

        if (! $solveReq(0)) {
            return $this->error('No valid combination satisfies all requirements.', 422);
        }

        return $this->ok([
            'starts_at' => $start,
            'ends_at' => $end,
            'assignment' => $assignment,
        ]);
    }

    private function bookGroup(array $actor, array $refs, array $input): array
    {
        [$start, $end] = $this->parseRange($input);
        if ($start === null) {
            return $this->error('Valid starts_at and ends_at (ISO 8601) are required.', 422);
        }

        $assets = [];
        foreach ($refs as $ref) {
            $asset = is_int($ref) || ctype_digit((string) $ref)
                ? $this->store->findScheduleAsset((int) $ref)
                : $this->store->findScheduleAssetByKey(trim((string) $ref));
            if ($asset === null) {
                return $this->error('Unknown asset: '.(string) $ref, 404);
            }
            if (empty($asset['active'])) {
                return $this->error("Asset '{$asset['name']}' is inactive.", 409);
            }
            $assets[] = $asset;
        }
        // De-dupe by asset id
        $assets = array_values(array_unique($assets, SORT_REGULAR));

        $status = (string) ($input['status'] ?? 'confirmed');
        if (! in_array($status, ['held', 'confirmed'], true)) {
            $status = 'confirmed';
        }

        $result = $this->store->transaction(function () use ($assets, $start, $end, $input, $actor, $status) {
            foreach ($assets as $asset) {
                $conflicts = $this->store->scheduleConflicts((int) $asset['id'], $start, $end);
                if ($conflicts !== []) {
                    return ['conflict' => ['asset' => $asset, 'booking' => $conflicts[0]]];
                }
            }
            $groupId = $this->store->createBookingGroup(
                $input['note'] ?? null, $actor['user_id'] ?? null
            );
            $ids = [];
            foreach ($assets as $asset) {
                $ids[] = $this->store->createScheduleBooking([
                    'asset_id' => (int) $asset['id'],
                    'starts_at' => $start,
                    'ends_at' => $end,
                    'holder_user_id' => $actor['user_id'] ?? ($input['holder_user_id'] ?? null),
                    'holder_label' => $input['holder_label'] ?? ($actor['name'] ?? null),
                    'ref_type' => $input['ref_type'] ?? null,
                    'ref_id' => isset($input['ref_id']) ? (string) $input['ref_id'] : null,
                    'status' => $status,
                    'note' => $input['note'] ?? null,
                    'created_by' => $actor['user_id'] ?? null,
                    'group_id' => $groupId,
                ]);
            }

            return ['group_id' => $groupId, 'ids' => $ids];
        });

        if (isset($result['conflict'])) {
            $c = $result['conflict'];

            return $this->error(
                "Asset '{$c['asset']['name']}' is already booked {$c['booking']['starts_at']} → {$c['booking']['ends_at']}.",
                409,
                ['conflict' => $c['booking'], 'asset' => $c['asset']['key']]
            );
        }

        $bookings = $this->store->bookingGroupBookings($result['group_id']);
        foreach ($assets as $asset) {
            $this->realtime?->broadcast('schedule.booking.created', ['schedule.'.$asset['key'].'.'.$this->channelDomain()], [
                'booking' => null, 'group_id' => $result['group_id'], 'at' => gmdate('c'),
            ]);
        }

        return $this->ok([
            'group_id' => $result['group_id'],
            'bookings' => $bookings,
            'starts_at' => $start,
            'ends_at' => $end,
        ], 201);
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function updateBooking(array $actor, int $id, array $input): array
    {
        $booking = $this->store->findScheduleBooking($id);
        if ($booking === null) {
            return $this->error('Booking not found.', 404);
        }
        $isAdmin = $this->isAdmin($actor) || $this->canAdminAssets($actor);
        $isHolder = ($actor['user_id'] ?? null) !== null
            && (int) $booking['holder_user_id'] === (int) $actor['user_id'];
        if (! $isAdmin && ! $isHolder) {
            return $this->error('Not your booking.', 403);
        }

        $patch = [];
        foreach (['status', 'note', 'holder_label'] as $k) {
            if (array_key_exists($k, $input)) {
                $patch[$k] = $input[$k];
            }
        }
        if (isset($input['starts_at']) || isset($input['ends_at'])) {
            $start = isset($input['starts_at']) ? $this->normalizeTs((string) $input['starts_at']) : $booking['starts_at'];
            $end = isset($input['ends_at']) ? $this->normalizeTs((string) $input['ends_at']) : $booking['ends_at'];
            if ($start === null || $end === null || strtotime($end) <= strtotime($start)) {
                return $this->error('Invalid time range.', 422);
            }
            $patch['starts_at'] = $start;
            $patch['ends_at'] = $end;
        }
        if ($patch === []) {
            return $this->error('Nothing to update.', 422);
        }

        $newStatus = (string) ($patch['status'] ?? $booking['status']);
        if (in_array($newStatus, ['held', 'confirmed'], true)
            && (($patch['starts_at'] ?? null) !== null || ($patch['ends_at'] ?? null) !== null)) {
            $result = $this->store->transaction(function () use ($booking, $patch, $id) {
                $conflicts = $this->store->scheduleConflicts(
                    (int) $booking['asset_id'],
                    (string) ($patch['starts_at'] ?? $booking['starts_at']),
                    (string) ($patch['ends_at'] ?? $booking['ends_at']),
                    $id
                );
                if ($conflicts !== []) {
                    return ['conflict' => $conflicts[0]];
                }
                $this->store->updateScheduleBooking($id, $patch);

                return ['ok' => true];
            });
            if (isset($result['conflict'])) {
                return $this->error('New time conflicts with an existing booking.', 409, ['conflict' => $result['conflict']]);
            }
        } else {
            $this->store->updateScheduleBooking($id, $patch);
        }

        $fresh = $this->store->findScheduleBooking($id);
        $asset = $this->store->findScheduleAsset((int) $booking['asset_id']);
        if ($asset !== null) {
            $this->realtime?->broadcast('schedule.booking.updated', ['schedule.'.$asset['key'].'.'.$this->channelDomain()], [
                'booking' => $fresh, 'at' => gmdate('c'),
            ]);
        }

        return $this->ok(['id' => $id, 'status' => $newStatus]);
    }

    /** Free windows inside [from,to] for an asset, minus padded bookings. */
    private function availability(array $query): array
    {
        $assetId = (int) ($query['asset_id'] ?? 0);
        $asset = $this->store->findScheduleAsset($assetId);
        if ($asset === null) {
            return $this->error('Unknown asset.', 404);
        }
        $from = $this->normalizeTs((string) ($query['from'] ?? ''));
        $to = $this->normalizeTs((string) ($query['to'] ?? ''));
        if ($from === null || $to === null || strtotime($to) <= strtotime($from)) {
            return $this->error('Valid from and to (ISO 8601) are required.', 422);
        }

        $busy = $this->store->scheduleBookings([
            'asset_id' => $assetId,
            'from' => $from,
            'to' => $to,
            'status' => 'confirmed',
        ]);
        // Held bookings also block.
        foreach ($this->store->scheduleBookings(['asset_id' => $assetId, 'from' => $from, 'to' => $to, 'status' => 'held']) as $h) {
            $busy[] = $h;
        }
        usort($busy, fn ($a, $b) => strcmp((string) $a['starts_at'], (string) $b['starts_at']));

        $bufferSec = ((int) $asset['buffer_min']) * 60;
        $free = [];
        $cursor = strtotime($from);
        $endTs = strtotime($to);
        foreach ($busy as $b) {
            $bs = strtotime((string) $b['starts_at']) - $bufferSec;
            $be = strtotime((string) $b['ends_at']) + $bufferSec;
            if ($bs > $cursor) {
                $free[] = ['from' => gmdate('c', $cursor), 'to' => gmdate('c', min($bs, $endTs))];
            }
            $cursor = max($cursor, $be);
        }
        if ($cursor < $endTs) {
            $free[] = ['from' => gmdate('c', $cursor), 'to' => gmdate('c', $endTs)];
        }

        return $this->ok([
            'asset' => $asset['key'],
            'buffer_min' => (int) $asset['buffer_min'],
            'free' => $free,
        ]);
    }

    /** @param  array<string, mixed>  $actor  @param  array<string, mixed>  $input */
    private function addShift(array $actor, array $input): array
    {
        $start = $this->normalizeTs((string) ($input['starts_at'] ?? ''));
        $end = $this->normalizeTs((string) ($input['ends_at'] ?? ''));
        if ($start === null || $end === null || strtotime($end) <= strtotime($start)) {
            return $this->error('Valid starts_at and ends_at are required.', 422);
        }
        // Non-admins may only roster themselves.
        $userId = $input['user_id'] ?? null;
        if (! $this->isAdmin($actor) && $userId !== null && (int) $userId !== (int) ($actor['user_id'] ?? 0)) {
            return $this->error('Cannot roster other users.', 403);
        }
        if ($userId === null) {
            $userId = $actor['user_id'] ?? null;
        }

        $id = $this->store->createScheduleShift([
            'user_id' => $userId !== null ? (int) $userId : null,
            'label' => $input['label'] ?? null,
            'role' => $input['role'] ?? null,
            'starts_at' => $start,
            'ends_at' => $end,
            'note' => $input['note'] ?? null,
        ]);

        return $this->ok(['id' => $id]);
    }

    /** @param  array<string, mixed>  $actor */
    private function deleteShift(array $actor, int $id): array
    {
        $found = $this->store->findScheduleShift($id);
        if ($found === null) {
            return $this->error('Shift not found.', 404);
        }
        $isAdmin = $this->isAdmin($actor) || $this->canAdminAssets($actor);
        $isSelf = ($actor['user_id'] ?? null) !== null
            && (int) ($found['user_id'] ?? 0) === (int) $actor['user_id'];
        if (! $isAdmin && ! $isSelf) {
            return $this->error('Not your shift.', 403);
        }
        $this->store->deleteScheduleShift($id);

        return $this->ok(['deleted' => $id]);
    }

    /** @param  array<string, mixed>  $input @return array{0: string|null, 1: string|null} */
    private function parseRange(array $input): array
    {
        $start = isset($input['starts_at']) ? $this->normalizeTs((string) $input['starts_at']) : null;
        $end = isset($input['ends_at']) ? $this->normalizeTs((string) $input['ends_at']) : null;
        if ($start === null || $end === null) {
            return [null, null];
        }

        return [gmdate('Y-m-d H:i:s', (int) strtotime($start)), gmdate('Y-m-d H:i:s', (int) strtotime($end))];
    }

    private function normalizeTs(string $value): ?string
    {
        $ts = strtotime($value);

        return $ts === false ? null : gmdate('Y-m-d H:i:s', $ts);
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    /** @param  array<string, mixed>|null  $extra */
    private function error(string $message, int $status = 400, ?array $extra = null): array
    {
        return ['status' => $status, 'body' => ['error' => $message] + ($extra ?? [])];
    }

    /** Channel domain suffix — matches the node's site domain so
     *  fan-out Reverb endpoints can't cross-deliver between nodes. */
    private function channelDomain(): string
    {
        return (string) ($this->config?->defaultSite ?? 'local');
    }
}
