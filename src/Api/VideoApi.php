<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

/**
 * Video room signaling for WebRTC mesh calls.
 *
 * The node is a signaling relay only — media flows peer-to-peer
 * between clients. Rooms are persisted so late joiners can fetch the
 * roster; the room slug doubles as an unguessable channel capability
 * (`video.room.{slug}`) since the WASM client has no private-channel
 * auth flow yet.
 *
 * Routes (all under /api/video, all auth-required):
 *   GET    /video/rooms                     list rooms + member counts
 *   POST   /video/rooms                     {name?, ref?} → create room
 *                                          (ref makes creation idempotent:
 *                                          an open room with the same ref
 *                                          is returned instead)
 *   GET    /video/rooms/{slug}              room + members + channel
 *   POST   /video/rooms/{slug}/join         join (idempotent, max 8)
 *   POST   /video/rooms/{slug}/leave        leave
 *   DELETE /video/rooms/{slug}              close room (admin or creator)
 *   POST   /video/rooms/{slug}/signal       relay {type,to?,data} to channel
 *                                          and append to the room's signal
 *                                          inbox (transport-agnostic fallback)
 *   GET    /video/rooms/{slug}/signals?after=N  poll inbox for seq > N
 *
 * Every join/leave/signal broadcasts on the room channel so clients
 * can keep roster and peer state live without polling.
 */
final class VideoApi
{
    use ApiResponses;

    private const ROOMS = 'video_rooms';

    private const MAX_MEMBERS = 8;

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?NodeConfig $config = null,
    ) {}

    /** @return array{status: int, body: mixed}|null */
    public function handle(
        string $method,
        string $path,
        array $query,
        array $input,
        ?array $actor,
    ): ?array {
        $rest = substr($path, strlen('/api/video'));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null) {
            return in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], true) && $rest !== '/'
                ? ['status' => 401, 'body' => ['error' => 'Authentication required.']]
                : null;
        }

        return match (true) {
            $rest === '/rooms' && $method === 'GET' => $this->rooms($actor),
            $rest === '/rooms' && $method === 'POST' => $this->createRoom($input, $actor),
            preg_match('#^/rooms/([a-z0-9]{6,32})$#', $rest, $m) === 1 && $method === 'GET' => $this->room($m[1], $actor),
            preg_match('#^/rooms/([a-z0-9]{6,32})/join$#', $rest, $m) === 1 && $method === 'POST' => $this->join($m[1], $actor),
            preg_match('#^/rooms/([a-z0-9]{6,32})/leave$#', $rest, $m) === 1 && $method === 'POST' => $this->leave($m[1], $actor),
            preg_match('#^/rooms/([a-z0-9]{6,32})/ring$#', $rest, $m) === 1 && $method === 'POST' => $this->ring($m[1], $input, $actor),
            preg_match('#^/rooms/([a-z0-9]{6,32})/end$#', $rest, $m) === 1 && $method === 'POST' => $this->endRing($m[1], $actor),
            preg_match('#^/rooms/([a-z0-9]{6,32})/signal$#', $rest, $m) === 1 && $method === 'POST' => $this->signal($m[1], $input, $actor),
            preg_match('#^/rooms/([a-z0-9]{6,32})/signals$#', $rest, $m) === 1 && $method === 'GET' => $this->signals($m[1], $query, $actor),
            preg_match('#^/rooms/([a-z0-9]{6,32})$#', $rest, $m) === 1 && $method === 'DELETE' => $this->deleteRoom($m[1], $actor),
            default => null,
        };
    }

    private function channel(string $slug): string
    {
        // Domain-suffixed like every other channel — with fan-out
        // Reverb endpoints, bare slugs could collide across nodes.
        $domain = (string) ($this->config?->defaultSite ?? 'local');

        return "video.room.{$slug}.{$domain}";
    }

    /** @return array<int, array<string, mixed>> */
    private function membersOf(object $room): array
    {
        $members = json_decode(json_encode($room->members ?? []), true);

        return is_array($members) ? $members : [];
    }

    private function memberIndex(array $members, int $userId): ?int
    {
        foreach ($members as $i => $m) {
            if ((int) ($m['user_id'] ?? 0) === $userId) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Rooms created from a chat thread carry ref `conv-{id}`. Those are
     * private to the conversation's participants — everyone else must
     * not see them in listings, read their roster, or join.
     */
    private function convIdFromRef(mixed $ref): ?int
    {
        if (is_string($ref) && preg_match('/^conv-(\d+)$/', $ref, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * Access gate for room reads/joins: admins, room members, and — for
     * conv-linked rooms — participants of the backing conversation.
     * Rooms without a conv- ref stay open (public/board calls).
     */
    private function canAccessRoom(object $room, array $actor): bool
    {
        if ($this->isAdmin($actor)) {
            return true;
        }
        $convId = $this->convIdFromRef($room->ref ?? null);
        if ($convId === null) {
            return true;
        }
        $uid = (int) ($actor['user_id'] ?? 0);

        return $uid > 0 && $this->store->isParticipant($convId, $uid);
    }

    /** @param array<string, mixed> $actor */
    private function rooms(array $actor): array
    {
        $userId = (int) ($actor['user_id'] ?? 0);
        $rooms = [];
        foreach ($this->store->all(self::ROOMS) as $room) {
            // Hide conv-linked rooms from non-participants entirely.
            if (! $this->canAccessRoom($room, $actor)) {
                continue;
            }
            $members = $this->membersOf($room);
            $rooms[] = [
                'slug' => $room->slug ?? '',
                'name' => $room->name ?? 'Call',
                'status' => $room->status ?? 'open',
                'member_count' => count($members),
                'created_by' => $room->created_by ?? '',
                'created_by_id' => (int) ($room->created_by_id ?? 0),
                'is_member' => $this->memberIndex($members, $userId) !== null,
                'created_at' => $room->created_at ?? '',
            ];
        }
        usort($rooms, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return $this->ok(['rooms' => $rooms]);
    }

    private function createRoom(array $input, array $actor): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $ref = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($input['ref'] ?? ''));
        $ref = $ref !== '' ? substr($ref, 0, 64) : null;

        // Idempotent by ref: reuse an open room with the same ref —
        // but only when the caller may access it (conv-linked rooms
        // would otherwise leak their roster to anyone guessing conv-N).
        if ($ref !== null) {
            foreach ($this->store->all(self::ROOMS) as $existing) {
                if (($existing->ref ?? null) === $ref && ($existing->status ?? 'open') === 'open') {
                    if (! $this->canAccessRoom($existing, $actor)) {
                        return $this->err('Room not found.', 404);
                    }

                    return $this->ok(['room' => $this->roomPayload($existing)]);
                }
            }
        }

        $slug = 'v'.bin2hex(random_bytes(5));

        $item = [
            'slug' => $slug,
            'name' => $name !== '' ? $name : 'Call',
            'status' => 'open',
            'members' => [],
            'ref' => $ref,
            'created_by' => (string) ($actor['name'] ?? ''),
            'created_by_id' => (int) ($actor['user_id'] ?? 0),
            'created_at' => gmdate('c'),
        ];

        $this->store->upsert(self::ROOMS, $item, $slug);

        return $this->ok(['room' => $this->roomPayload($this->store->find(self::ROOMS, $slug))], 201);
    }

    private function room(string $slug, array $actor): array
    {
        $room = $this->store->find(self::ROOMS, $slug);
        if ($room === null || ! $this->canAccessRoom($room, $actor)) {
            return $this->err('Room not found.', 404);
        }

        return $this->ok(['room' => $this->roomPayload($room)]);
    }

    /** @return array<string, mixed> */
    private function roomPayload(object $room): array
    {
        $slug = (string) ($room->slug ?? '');

        return [
            'slug' => $slug,
            'name' => $room->name ?? 'Call',
            'status' => $room->status ?? 'open',
            'channel' => $this->channel($slug),
            'members' => $this->membersOf($room),
            'signal_seq' => (int) ($room->signal_seq ?? 0),
            'ref' => $room->ref ?? null,
            'created_by' => $room->created_by ?? '',
            'created_at' => $room->created_at ?? '',
        ];
    }

    private function join(string $slug, array $actor): array
    {
        $room = $this->store->find(self::ROOMS, $slug);
        if ($room === null) {
            return $this->err('Room not found.', 404);
        }
        if (($room->status ?? 'open') !== 'open') {
            return $this->err('Room is closed.', 410);
        }
        if (! $this->canAccessRoom($room, $actor)) {
            return $this->err('Room not found.', 404);
        }

        $data = json_decode(json_encode($room), true);
        $members = is_array($data['members'] ?? null) ? $data['members'] : [];
        $userId = (int) ($actor['user_id'] ?? 0);

        if (($idx = $this->memberIndex($members, $userId)) !== null) {
            // Refresh presence on re-join.
            $members[$idx]['name'] = (string) ($actor['name'] ?? $members[$idx]['name'] ?? '');
            $members[$idx]['joined_at'] = gmdate('c');
        } else {
            if (count($members) >= self::MAX_MEMBERS) {
                return $this->err('Room is full.', 409);
            }
            $members[] = [
                'user_id' => $userId,
                'name' => (string) ($actor['name'] ?? ''),
                'joined_at' => gmdate('c'),
            ];
        }
        $data['members'] = $members;

        $this->store->upsert(self::ROOMS, $data, $slug);
        $this->broadcastPresence($slug, 'member-joined', $actor);

        return $this->ok(['room' => $this->roomPayload($this->store->find(self::ROOMS, $slug))]);
    }

    private function leave(string $slug, array $actor): array
    {
        $room = $this->store->find(self::ROOMS, $slug);
        if ($room === null) {
            return $this->err('Room not found.', 404);
        }

        $data = json_decode(json_encode($room), true);
        $members = is_array($data['members'] ?? null) ? $data['members'] : [];
        $userId = (int) ($actor['user_id'] ?? 0);
        $idx = $this->memberIndex($members, $userId);

        if ($idx !== null) {
            array_splice($members, $idx, 1);
            $data['members'] = $members;
            $this->store->upsert(self::ROOMS, $data, $slug);
            $this->broadcastPresence($slug, 'member-left', $actor);
        }

        return $this->ok(['left' => true]);
    }

    private function signal(string $slug, array $input, array $actor): array
    {
        $room = $this->store->find(self::ROOMS, $slug);
        if ($room === null) {
            return $this->err('Room not found.', 404);
        }

        $members = $this->membersOf($room);
        $userId = (int) ($actor['user_id'] ?? 0);
        if ($this->memberIndex($members, $userId) === null) {
            return $this->err('Join the room before signaling.', 403);
        }

        $type = (string) ($input['type'] ?? '');
        if (! in_array($type, ['offer', 'answer', 'ice', 'bye'], true)) {
            return $this->err('Unknown signal type.', 422);
        }

        $to = isset($input['to']) ? (string) $input['to'] : null;
        $data = [
            'type' => $type,
            'to' => $to,
            'data' => $input['data'] ?? null,
        ];

        // Inbox entry — the polling fallback for clients without a
        // WebSocket (Flutter, degraded networks). Capped so rooms
        // don't grow unboundedly.
        $log = $this->signalLog($room);
        $seq = (int) ($room->signal_seq ?? 0) + 1;
        $log[] = [
            'seq' => $seq,
            'from' => ['user_id' => $userId, 'name' => (string) ($actor['name'] ?? '')],
            'to' => $to,
            'type' => $type,
            'data' => $input['data'] ?? null,
            'at' => gmdate('c'),
        ];
        if (count($log) > 300) {
            $log = array_slice($log, -300);
        }
        $roomData = json_decode(json_encode($room), true);
        $roomData['signals'] = $log;
        $roomData['signal_seq'] = $seq;
        $this->store->upsert(self::ROOMS, $roomData, $slug);

        // The Reverb channel is public — anyone who learns the slug can
        // subscribe and read every SDP/ICE payload (IP addresses, call
        // MITM material). Signal payloads therefore travel ONLY through
        // the member-gated, `to`-filtered REST inbox the clients poll
        // every second. This event is a seq hint; clients ignore it
        // (no `from`/`type`) and pick the payload up on the next poll.
        $this->realtime?->broadcast('video-signal', [$this->channel($slug)], [
            'seq' => $seq,
            'at' => gmdate('c'),
        ]);

        return $this->ok(['relayed' => $this->realtime !== null, 'seq' => $seq] + $data);
    }

    /** @return array<int, array<string, mixed>> */
    private function signalLog(object $room): array
    {
        $decoded = json_decode(json_encode($room->signals ?? []), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Poll the room's signal inbox. Members only; returns entries with
     * seq greater than `after` (default 0 = full recent window).
     */
    private function signals(string $slug, array $query, array $actor): array
    {
        $room = $this->store->find(self::ROOMS, $slug);
        if ($room === null) {
            return $this->err('Room not found.', 404);
        }

        $members = $this->membersOf($room);
        $userId = (int) ($actor['user_id'] ?? 0);
        if ($this->memberIndex($members, $userId) === null) {
            return $this->err('Join the room before reading signals.', 403);
        }
        if (! $this->canAccessRoom($room, $actor)) {
            return $this->err('Room not found.', 404);
        }

        $after = max(0, (int) ($query['after'] ?? 0));
        $log = $this->signalLog($room);
        $fresh = array_values(array_filter($log, fn ($s) => (int) ($s['seq'] ?? 0) > $after));

        // Don't echo a member's own signals back to them.
        $fresh = array_values(array_filter(
            $fresh,
            fn ($s) => (int) ($s['from']['user_id'] ?? 0) !== $userId
        ));

        // `to` is a routing hint, not a confidentiality boundary — the
        // inbox is shared, so filter server-side: only signals addressed
        // to everyone or to this member are returned. Without this every
        // member harvests every peer's SDP/ICE (IP addresses).
        $addressedTo = 'u'.$userId;
        $fresh = array_values(array_filter(
            $fresh,
            function ($s) use ($addressedTo) {
                $to = $s['to'] ?? null;

                return $to === null || $to === '' || $to === $addressedTo;
            }
        ));

        return $this->ok([
            'signals' => $fresh,
            'latest' => (int) ($room->signal_seq ?? 0),
        ]);
    }

    private function deleteRoom(string $slug, array $actor): array
    {
        $room = $this->store->find(self::ROOMS, $slug);
        if ($room === null) {
            return $this->err('Room not found.', 404);
        }

        $creator = (int) ($room->created_by_id ?? 0);
        if (! $this->isAdmin($actor) && $creator !== (int) ($actor['user_id'] ?? 0)) {
            return $this->err('Only the room creator or an admin can close it.', 403);
        }

        $data = json_decode(json_encode($room), true);
        $data['status'] = 'closed';
        $this->store->upsert(self::ROOMS, $data, $slug);
        $this->broadcastPresence($slug, 'room-closed', $actor);

        return $this->ok(['closed' => true]);
    }

    /**
     * Ring the room on the social-updates channel so every signed-in
     * client (chat apps, office) can pop an incoming-call prompt —
     * the room channel alone only reaches people already inside.
     */
    private function ring(string $slug, array $input, array $actor): array
    {
        $room = $this->store->find(self::ROOMS, $slug);
        if ($room === null) {
            return $this->err('Room not found.', 404);
        }
        if (($room->status ?? 'open') !== 'open') {
            return $this->err('Room is closed.', 410);
        }
        // Only room members may ring — otherwise any authenticated user
        // who learns a slug can spam incoming-call prompts node-wide.
        // Callers always join before ringing (_joinAndRing contract).
        if ($this->memberIndex($this->membersOf($room), (int) ($actor['user_id'] ?? 0)) === null) {
            return $this->err('Join the room before ringing.', 403);
        }

        $this->broadcastCall('call.incoming', $slug, $actor, [
            'room_name' => (string) ($room->name ?? ''),
            'conversation_id' => isset($input['conversation_id'])
                ? (int) $input['conversation_id'] : null,
            'ring_id' => (int) (microtime(true) * 1000),
        ]);

        return $this->ok(['ringing' => true]);
    }

    /** Dismiss outstanding rings — caller hung up before anyone joined. */
    private function endRing(string $slug, array $actor): array
    {
        if ($this->store->find(self::ROOMS, $slug) === null) {
            return $this->err('Room not found.', 404);
        }
        $this->broadcastCall('call.ended', $slug, $actor, []);

        return $this->ok(['ended' => true]);
    }

    /** @param array<string, mixed> $extra */
    private function broadcastCall(string $event, string $slug, array $actor, array $extra): void
    {
        $domain = (string) ($this->config?->defaultSite ?? 'social');
        $this->realtime?->broadcast($event, ["social-updates.{$domain}"], [
            'room' => $slug,
            'user' => [
                'user_id' => (int) ($actor['user_id'] ?? 0),
                'name' => (string) ($actor['name'] ?? ''),
            ],
            'at' => gmdate('c'),
        ] + $extra);
    }

    private function broadcastPresence(string $slug, string $event, array $actor): void
    {
        $this->realtime?->broadcast($event, [$this->channel($slug)], [
            'user' => ['user_id' => (int) ($actor['user_id'] ?? 0), 'name' => (string) ($actor['name'] ?? '')],
            'at' => gmdate('c'),
        ]);
    }
}
