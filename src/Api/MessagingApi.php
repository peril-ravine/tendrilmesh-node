<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

/**
 * Messaging & notifications API — ported from PerilRavine's
 * Conversation/Message/Notification/NotificationPreference models.
 *
 * User surface (authenticated, actor user_id required):
 *   GET  /api/conversations[?status]
 *   POST /api/conversations              {type?, subject?, participant_ids?[]}
 *   GET  /api/conversations/{id}
 *   PUT  /api/conversations/{id}        {subject} — rename (participant)
 *   POST /api/conversations/{id}/messages {body, message_type?}
 *   POST /api/conversations/{id}/read
 *   GET  /api/notifications[?unread=1]
 *   GET  /api/notifications/unread-count
 *   POST /api/notifications/{id}/read
 *   POST /api/notifications/read-all
 *   GET  /api/members                    minimal directory (id, name, role)
 *   GET  /api/notification-preferences
 *   PUT  /api/notification-preferences
 *
 * Admin surface (role admin|superAdmin):
 *   GET  /api/admin/conversations[?status&type&per_page]
 *   POST /api/admin/conversations/{id}/messages {body}
 */
final class MessagingApi
{
    use ApiResponses;

    private const CONVERSATION_TYPES = ['direct', 'support', 'group', 'org'];

    private const MESSAGE_TYPES = ['text', 'audio', 'video', 'system', 'image', 'poll'];

    /** Quick-react emoji set — the only values the react endpoint accepts. */
    private const REACTION_EMOJIS = ['👍', '❤️', '😂', '🎉', '😮', '🙏'];

    /** Seconds of last_activity that count as "online". */
    private const ONLINE_WINDOW = 120;

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?NodeConfig $config = null,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}|null
     */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): ?array
    {
        if (str_starts_with($path, '/api/admin/conversations')) {
            return $this->admin($method, $path, $query, $input, $actor);
        }

        $userId = $actor['user_id'] ?? null;
        if ($userId === null) {
            return str_starts_with($path, '/api/conversations')
                || str_starts_with($path, '/api/notifications')
                || str_starts_with($path, '/api/notification-preferences')
                || str_starts_with($path, '/api/members')
                || str_starts_with($path, '/api/e2ee')
                || str_starts_with($path, '/api/presence')
                ? $this->error('Unauthenticated', 401)
                : null;
        }
        $userId = (int) $userId;

        return match (true) {
            $method === 'GET' && $path === '/api/conversations' => $this->conversationList($userId, $query),
            $method === 'POST' && $path === '/api/conversations' => $this->conversationCreate($input, $userId),
            $method === 'GET' && preg_match('#^/api/conversations/(\d+)$#', $path, $m) === 1 => $this->conversationDetail((int) $m[1], $userId),
            $method === 'PUT' && preg_match('#^/api/conversations/(\d+)$#', $path, $m) === 1 => $this->conversationUpdate((int) $m[1], $input, $userId),
            $method === 'PUT' && preg_match('#^/api/conversations/(\d+)/key-envelopes$#', $path, $m) === 1 => $this->keyEnvelopesPut((int) $m[1], $input, $userId),
            $method === 'POST' && preg_match('#^/api/conversations/(\d+)/messages$#', $path, $m) === 1 => $this->messageCreate((int) $m[1], $input, $userId, $path),
            $method === 'POST' && preg_match('#^/api/conversations/(\d+)/messages/(\d+)/vote$#', $path, $m) === 1 => $this->pollVote((int) $m[1], (int) $m[2], $input, $userId),
            $method === 'POST' && preg_match('#^/api/conversations/(\d+)/messages/(\d+)/react$#', $path, $m) === 1 => $this->reactionToggle((int) $m[1], (int) $m[2], $input, $userId),
            $method === 'POST' && $path === '/api/presence/ping' => $this->presencePing($userId),
            $method === 'POST' && preg_match('#^/api/conversations/(\d+)/read$#', $path, $m) === 1 => $this->conversationRead((int) $m[1], $userId),
            $method === 'GET' && $path === '/api/notifications' => $this->notificationList($userId, $query),
            $method === 'GET' && $path === '/api/notifications/unread-count' => $this->ok([
                'unread' => $this->store->unreadNotificationCount($userId),
            ]),
            $method === 'POST' && $path === '/api/notifications/read-all' => $this->ok([
                'marked' => $this->store->markAllNotificationsRead($userId),
            ]),
            $method === 'POST' && preg_match('#^/api/notifications/(\d+)/read$#', $path, $m) === 1 => $this->notificationRead((int) $m[1], $userId),
            $method === 'GET' && $path === '/api/members' => $this->ok(['data' => $this->memberDirectory()]),
            $method === 'PUT' && $path === '/api/e2ee/key' => $this->e2eeKeyPut($input, $userId),
            $method === 'GET' && $path === '/api/e2ee/keys' => $this->e2eeKeys($query),
            $method === 'GET' && $path === '/api/notification-preferences' => $this->ok([
                'preferences' => $this->publicPreferences($this->store->notificationPreferences($userId)),
            ]),
            $method === 'PUT' && $path === '/api/notification-preferences' => $this->ok([
                'preferences' => $this->publicPreferences(
                    $this->store->upsertNotificationPreferences($userId, $input)
                ),
            ]),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // E2EE identity keys
    // ------------------------------------------------------------------

    /**
     * PUT /api/e2ee/key — register this device's public key.
     * The node stores public keys only; private keys never leave the
     * client. Re-registering rotates the key for that device.
     *
     * Algorithm agility (X.10): bare base64url stays the canonical
     * 32-byte X25519 form; `scheme:base64url` carries any other KEM
     * suite's public key (e.g. a future ML-KEM key ~1-2KB). The node
     * treats the payload as opaque — clients pick the wrap suite from
     * the tag.
     *
     * @param  array<string, mixed>  $input
     */
    private function e2eeKeyPut(array $input, int $userId): array
    {
        $deviceId = trim((string) ($input['device_id'] ?? ''));
        $publicKey = trim((string) ($input['public_key'] ?? ''));
        if ($deviceId === '' || strlen($deviceId) > 64
            || preg_match('/^[A-Za-z0-9_-]+$/', $deviceId) !== 1) {
            return $this->error('device_id is required (1-64 chars, [A-Za-z0-9_-]).', 422);
        }
        // Optional `scheme:` prefix selects the KEM suite; untagged is x25519.
        $scheme = 'x25519';
        $keyMaterial = $publicKey;
        if (preg_match('/^([a-z0-9][a-z0-9-]{1,31}):(.+)$/', $publicKey, $km) === 1) {
            $scheme = $km[1];
            $keyMaterial = $km[2];
        }
        $raw = base64_decode(strtr($keyMaterial, '-_', '+/'), true);
        $maxBytes = $scheme === 'x25519' ? 32 : 8192;
        if ($raw === false || strlen($raw) < 1 || strlen($raw) > $maxBytes
            || ($scheme === 'x25519' && strlen($raw) !== 32)) {
            return $this->error(
                'public_key must be a base64url-encoded 32-byte X25519 key '
                .'or a scheme-tagged key (scheme:base64url, ≤8KB).', 422);
        }
        $canonical = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        // x25519 keys canonicalize to the bare form even when tagged;
        // other schemes keep their prefix.
        $stored = $scheme === 'x25519' ? $canonical : $scheme.':'.$canonical;
        $this->store->upsertE2eeKey($userId, $deviceId, $stored);

        return $this->ok(['ok' => true, 'device_id' => $deviceId]);
    }

    /**
     * GET /api/e2ee/keys?user_ids=1,2,3 — public keys for the given
     * users (all their devices). Public keys are not secret; clients
     * need them to wrap conversation keys for every participant device.
     *
     * @param  array<string, mixed>  $query
     */
    private function e2eeKeys(array $query): array
    {
        $ids = [];
        foreach (preg_split('/[\s,]+/', (string) ($query['user_ids'] ?? '')) ?: [] as $piece) {
            if ($piece !== '' && ctype_digit($piece)) {
                $ids[] = (int) $piece;
            }
        }
        $ids = array_slice(array_unique($ids), 0, 100);
        if ($ids === []) {
            return $this->error('user_ids is required.', 422);
        }

        return $this->ok([
            'keys' => array_map(
                fn (array $k) => [
                    'user_id' => (int) $k['user_id'],
                    'device_id' => (string) $k['device_id'],
                    'public_key' => (string) $k['public_key'],
                ],
                $this->store->e2eeKeysForUsers($ids)
            ),
        ]);
    }

    // ------------------------------------------------------------------
    // Conversations
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $query */
    private function conversationList(int $userId, array $query): array
    {
        $status = isset($query['status']) ? (string) $query['status'] : 'active';
        $rows = $this->store->conversationsForUser($userId, $status === 'all' ? null : $status);

        $out = [];
        foreach ($rows as $c) {
            $pub = $this->publicConversation($c);
            // Direct threads title themselves by the other participant.
            if (($c['type'] ?? '') === 'direct') {
                foreach ($this->store->conversationParticipants((int) $c['id']) as $p) {
                    if ((int) $p['user_id'] !== $userId) {
                        $pub['peer_name'] = $this->displayName((string) ($p['name'] ?? ''), $p['preferences'] ?? null);
                        $pub['peer_id'] = (int) $p['user_id'];
                        $pub['peer_avatar'] = $p['avatar_path'] ?? null;
                        $pub['peer_online'] = $this->isOnline($p['last_activity'] ?? null);
                        break;
                    }
                }
            } else {
                // Group/support threads carry a member roster so list
                // UIs can show who's in the room without a detail fetch.
                $pub['members'] = array_map(
                    fn (array $p) => [
                        'user_id' => (int) $p['user_id'],
                        'name' => $this->displayName((string) ($p['name'] ?? ''), $p['preferences'] ?? null),
                        'avatar_url' => $p['avatar_path'] ?? null,
                        'is_online' => $this->isOnline($p['last_activity'] ?? null),
                    ],
                    $this->store->conversationParticipants((int) $c['id']));
            }
            $out[] = $pub;
        }

        return $this->ok(['data' => $out]);
    }

    /** @param array<string, mixed> $input */
    private function conversationCreate(array $input, int $userId): array
    {
        $type = (string) ($input['type'] ?? 'direct');
        if (! in_array($type, self::CONVERSATION_TYPES, true)) {
            return $this->error('type must be one of: '.implode(', ', self::CONVERSATION_TYPES), 422);
        }
        // Org channels are roster-synced and created exclusively via
        // POST /api/orgs/{slug}/channel — a bare type=org row here
        // would have no roster and no lifecycle owner.
        if ($type === 'org') {
            return $this->error('Org channels are created via /api/orgs/{slug}/channel', 422);
        }

        $participantIds = array_values(array_unique(array_map('intval', (array) ($input['participant_ids'] ?? []))));
        $participantIds = array_values(array_filter($participantIds, fn (int $id) => $id !== $userId && $id > 0));
        if ($type !== 'support' && $participantIds === []) {
            return $this->error('participant_ids is required', 422);
        }

        // E2EE: the client generates the conversation key and wraps it
        // per participant device; the node only ever sees ciphertext.
        // key_envelopes maps "{user_id}:{device_id}" => base64url blob.
        // Optional at create — envelopes can also be uploaded after the
        // fact via PUT /api/conversations/{id}/key-envelopes (the wrap
        // AAD binds the conversation id, which doesn't exist yet).
        $e2ee = ! empty($input['e2ee']);
        $envelopes = $input['key_envelopes'] ?? null;
        if ($e2ee && $envelopes !== null && ! is_array($envelopes)) {
            return $this->error('key_envelopes must be an object', 422);
        }
        $allMemberIds = array_merge([$userId], $participantIds);
        if ($e2ee && is_array($envelopes)) {
            foreach ($envelopes as $target => $blob) {
                if (! is_string($target) || ! preg_match('/^(\d+):(.{1,64})$/', $target, $tm)
                    || ! in_array((int) $tm[1], $allMemberIds, true)
                    || ! is_string($blob) || $blob === '' || strlen($blob) > 16384) {
                    return $this->error('Invalid key_envelope entry.', 422);
                }
            }
        }

        $conversation = $this->store->createConversation([
            'subject' => $input['subject'] ?? null,
            'type' => $type,
            'created_by' => $userId,
            'e2ee' => $e2ee,
        ]);
        $id = (int) $conversation['id'];
        $this->store->addParticipant($id, $userId);
        foreach ($participantIds as $pid) {
            if ($this->store->findUser($pid) !== null) {
                $this->store->addParticipant($id, $pid);
            }
        }

        if ($e2ee && is_array($envelopes)) {
            $wrappingDevice = isset($input['e2ee_device_id'])
                ? substr((string) $input['e2ee_device_id'], 0, 64) : null;
            foreach ($envelopes as $target => $blob) {
                [$tuid, $tdid] = explode(':', (string) $target, 2);
                $this->store->putConversationKeyEnvelope(
                    $id, (int) $tuid, $tdid, $userId, $wrappingDevice, (string) $blob
                );
            }
        }

        return $this->ok(['ok' => true, 'conversation' => $this->publicConversationDetail($id, $userId)], 201);
    }

    private function conversationDetail(int $id, int $userId): array
    {
        $conversation = $this->store->findConversation($id);
        if ($conversation === null || ! $this->store->isParticipant($id, $userId)) {
            return $this->error('Conversation not found', 404);
        }

        return $this->ok($this->publicConversationDetail($id, $userId));
    }

    /**
     * PUT /api/conversations/{id} — {subject}. Any participant may
     * rename the conversation; empty string clears the subject back
     * to the member-derived title.
     *
     * @param  array<string, mixed>  $input
     */
    private function conversationUpdate(int $id, array $input, int $userId): array
    {
        $conversation = $this->store->findConversation($id);
        if ($conversation === null || ! $this->store->isParticipant($id, $userId)) {
            return $this->error('Conversation not found', 404);
        }
        if (! array_key_exists('subject', $input)) {
            return $this->error('subject is required', 422);
        }
        $subject = mb_substr(trim((string) $input['subject']), 0, 120);
        $this->store->updateConversation($id, ['subject' => $subject === '' ? null : $subject]);

        return $this->ok(['ok' => true, 'conversation' => $this->publicConversationDetail($id, $userId)]);
    }

    /** @param array<string, mixed> $input */
    private function messageCreate(int $conversationId, array $input, int $userId, string $path): array
    {
        $conversation = $this->store->findConversation($conversationId);
        if ($conversation === null || ! $this->store->isParticipant($conversationId, $userId)) {
            return $this->error('Conversation not found', 404);
        }
        if (($conversation['status'] ?? 'active') !== 'active') {
            return $this->error('Conversation is closed', 422);
        }
        if ($this->store->countRequestsSince('POST', $path, null, '-1 hour') >= 300) {
            return $this->error('Too many messages — please try again later', 429);
        }

        $e2ee = (int) ($conversation['e2ee'] ?? 0) === 1;
        $body = trim((string) ($input['body'] ?? ''));
        $type = (string) ($input['message_type'] ?? 'text');
        if (! in_array($type, self::MESSAGE_TYPES, true)) {
            return $this->error('message_type must be one of: '.implode(', ', self::MESSAGE_TYPES), 422);
        }
        // E2EE bodies are opaque 'e2ee:' ciphertext blobs — accept them
        // only in e2ee conversations, and sanity-check the envelope so
        // the column can't be used as an arbitrary blob store.
        $isEncBody = str_starts_with($body, 'e2ee:');
        if ($isEncBody && ! $e2ee) {
            return $this->error('Encrypted bodies require an e2ee conversation', 422);
        }
        if ($isEncBody) {
            $blob = substr($body, 5);
            if (strlen($blob) > 40000
                || preg_match('/^[A-Za-z0-9_-]+$/', $blob) !== 1) {
                return $this->error('Malformed encrypted body', 422);
            }
        }

        // Reply target must be a message in this same conversation.
        $replyToId = null;
        if (isset($input['reply_to_id']) && (int) $input['reply_to_id'] > 0) {
            $reply = $this->store->findConversationMessage((int) $input['reply_to_id']);
            if ($reply === null || (int) $reply['conversation_id'] !== $conversationId) {
                return $this->error('reply_to_id must reference a message in this conversation', 422);
            }
            $replyToId = (int) $reply['id'];
        }

        // Media attachment: only files uploaded through the user-assets
        // pipeline may be attached (prevents hotlinking arbitrary URLs).
        $attachmentUrl = null;
        $attachmentType = null;
        $attUrl = trim((string) ($input['attachment_url'] ?? ''));
        if ($attUrl !== '') {
            if (! str_starts_with($attUrl, '/wasm/user-assets/')) {
                return $this->error('attachment_url must be an uploaded user asset', 422);
            }
            $attachmentUrl = $attUrl;
            $attachmentType = in_array($type, ['image', 'video'], true) ? $type : 'image';
        }

        // Poll options (message_type 'poll'): 2–10 short labels. In
        // e2ee conversations labels arrive as 'e2ee:' ciphertext —
        // stored opaquely, decrypted client-side.
        $pollOptions = [];
        if ($type === 'poll') {
            foreach ((array) ($input['poll_options'] ?? []) as $label) {
                $label = trim((string) $label);
                if ($label === '') {
                    continue;
                }
                $pollOptions[] = str_starts_with($label, 'e2ee:')
                    ? mb_substr($label, 0, 4000)
                    : mb_substr($label, 0, 200);
            }
            $pollOptions = array_values(array_unique($pollOptions));
            if (count($pollOptions) < 2) {
                return $this->error('poll needs at least 2 options', 422);
            }
        }

        // Body rules per type: system/polls need text; attachments may
        // ride on an optional caption; plain media needs the attachment.
        $needsBody = $type !== 'system' && $type !== 'image' && $type !== 'video';
        if ($needsBody && $body === '') {
            return $this->error('body is required', 422);
        }
        if (in_array($type, ['image', 'video'], true) && $attachmentUrl === null) {
            return $this->error('image/video messages need attachment_url', 422);
        }
        if (mb_strlen($body) > ($e2ee ? 40000 : 10000)) {
            return $this->error('Message is too long', 422);
        }

        $message = $this->store->createConversationMessage([
            'conversation_id' => $conversationId,
            'sender_id' => $userId,
            'body' => $body !== '' ? $body : null,
            'message_type' => $type,
            'media_id' => $input['media_id'] ?? null,
            'reply_to_id' => $replyToId,
            'attachment_url' => $attachmentUrl,
            'attachment_type' => $attachmentType,
            'poll_options' => $pollOptions,
        ]);
        // Re-fetch enriched so reply_to/poll serialize in the response.
        $message = $this->store->findConversationMessage((int) $message['id']) ?? $message;

        $this->notifyParticipants($conversationId, $userId, $body, $e2ee);
        $this->broadcastMessage($conversationId);

        return $this->ok(['ok' => true, 'message' => $this->publicMessage($message, $userId, [])], 201);
    }

    /**
     * Poll vote: {option_id} to vote/change, {option_id: null} to
     * retract. One vote per member; changing replaces it.
     *
     * @param  array<string, mixed>  $input
     */
    private function pollVote(int $conversationId, int $messageId, array $input, int $userId): array
    {
        $conversation = $this->store->findConversation($conversationId);
        if ($conversation === null || ! $this->store->isParticipant($conversationId, $userId)) {
            return $this->error('Conversation not found', 404);
        }
        $message = $this->store->findConversationMessage($messageId);
        if ($message === null || (int) $message['conversation_id'] !== $conversationId) {
            return $this->error('Message not found', 404);
        }
        if (($message['message_type'] ?? '') !== 'poll') {
            return $this->error('Message is not a poll', 422);
        }

        $optionId = isset($input['option_id']) && $input['option_id'] !== null
            ? (int) $input['option_id']
            : null;
        if (! $this->store->castPollVote($messageId, $userId, $optionId)) {
            return $this->error('Poll option not found', 422);
        }

        $this->broadcastMessage($conversationId);

        return $this->ok([
            'ok' => true,
            'poll' => $this->publicPoll($messageId, $userId),
        ]);
    }

    /**
     * Emoji reaction toggle: {emoji} adds it, repeating removes it.
     * One user may hold several different emoji on the same message.
     *
     * @param  array<string, mixed>  $input
     */
    private function reactionToggle(int $conversationId, int $messageId, array $input, int $userId): array
    {
        $conversation = $this->store->findConversation($conversationId);
        if ($conversation === null || ! $this->store->isParticipant($conversationId, $userId)) {
            return $this->error('Conversation not found', 404);
        }
        $message = $this->store->findConversationMessage($messageId);
        if ($message === null || (int) $message['conversation_id'] !== $conversationId) {
            return $this->error('Message not found', 404);
        }

        $emoji = trim((string) ($input['emoji'] ?? ''));
        if (! in_array($emoji, self::REACTION_EMOJIS, true)) {
            return $this->error('emoji must be one of: '.implode(' ', self::REACTION_EMOJIS), 422);
        }

        $added = $this->store->toggleReaction($messageId, $userId, $emoji);
        $this->broadcastMessage($conversationId);

        $rows = $this->store->reactionsForMessages([$messageId])[$messageId] ?? [];

        return $this->ok([
            'ok' => true,
            'reacted' => $added,
            'message' => $this->publicMessage($message, $userId, $rows),
        ]);
    }

    /** Presence heartbeat — the chat tab pings every ~45s while open. */
    private function presencePing(int $userId): array
    {
        $this->store->touchUserActivity($userId);

        return $this->ok(['ok' => true, 'server_time' => date('c')]);
    }

    private function conversationRead(int $conversationId, int $userId): array
    {
        if (! $this->store->isParticipant($conversationId, $userId)) {
            return $this->error('Conversation not found', 404);
        }
        $this->store->markConversationRead($conversationId, $userId);

        return $this->ok(['ok' => true]);
    }

    /**
     * Minimal member directory for starting conversations — id, name,
     * and role only (no emails or other PII).
     *
     * @return array<int, array<string, mixed>>
     */
    private function memberDirectory(): array
    {
        $page = $this->store->usersPage(null, null, 100, 1);
        $presence = $this->store->memberPresence(array_map(
            fn (array $u) => (int) $u['id'], $page['data']
        ));

        return array_map(function (array $u) use ($presence) {
            $p = $presence[(int) $u['id']] ?? [];

            return [
                'id' => (int) $u['id'],
                'name' => $this->displayName((string) ($u['name'] ?? ''), $p['preferences'] ?? null),
                'real_name' => (string) ($u['name'] ?? ''),
                'role' => (string) ($u['role'] ?? 'user'),
                'avatar_url' => $p['avatar_path'] ?? null,
                'is_online' => $this->isOnline($p['last_activity'] ?? null),
                'last_seen' => $p['last_activity'] ?? null,
            ];
        }, $page['data']);
    }

    // ------------------------------------------------------------------
    // Notifications & preferences
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $query */
    private function notificationList(int $userId, array $query): array
    {
        $unreadOnly = ! empty($query['unread']);
        $rows = $this->store->notificationsForUser($userId, $unreadOnly);

        return $this->ok([
            'data' => array_map(fn (array $n) => $this->publicNotification($n), $rows),
            'unread' => $this->store->unreadNotificationCount($userId),
        ]);
    }

    private function notificationRead(int $id, int $userId): array
    {
        if (! $this->store->markNotificationRead($id, $userId)) {
            return $this->error('Notification not found', 404);
        }

        return $this->ok(['ok' => true]);
    }

    // ------------------------------------------------------------------
    // Admin
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}|null
     */
    private function admin(string $method, string $path, array $query, array $input, ?array $actor): ?array
    {
        if ($actor === null || ! $this->isAdmin($actor)) {
            return $this->error('Admin access required', 403);
        }

        if ($method === 'GET' && $path === '/api/admin/conversations') {
            return $this->ok($this->store->conversationsPage($query));
        }

        if ($method === 'POST' && preg_match('#^/api/admin/conversations/(\d+)/messages$#', $path, $m) === 1) {
            return $this->adminMessage((int) $m[1], $input, $actor);
        }

        return null;
    }

    /** @param array<string, mixed> $input */
    private function adminMessage(int $conversationId, array $input, array $actor): array
    {
        $conversation = $this->store->findConversation($conversationId);
        if ($conversation === null) {
            return $this->error('Conversation not found', 404);
        }
        $body = trim((string) ($input['body'] ?? ''));
        if ($body === '') {
            return $this->error('body is required', 422);
        }

        // Admin replies use the admin's user_id when they have one;
        // env-token admins post as system (sender_id 0).
        $senderId = (int) ($actor['user_id'] ?? 0);
        $message = $this->store->createConversationMessage([
            'conversation_id' => $conversationId,
            'sender_id' => $senderId,
            'body' => $body,
            'message_type' => 'text',
        ]);
        $this->notifyParticipants(
            $conversationId, $senderId, $body,
            (int) ($conversation['e2ee'] ?? 0) === 1
        );

        return $this->ok(['ok' => true, 'message' => $this->publicMessage($message)], 201);
    }

    /**
     * Notify conversation participants (except the sender) about a new
     * message, respecting their notification preferences.
     */
    private function notifyParticipants(int $conversationId, int $senderId, string $body, bool $e2ee = false): void
    {
        $sender = $senderId > 0 ? $this->store->findUser($senderId) : null;
        foreach ($this->store->conversationParticipants($conversationId) as $p) {
            $pid = (int) $p['user_id'];
            if ($pid === $senderId) {
                continue;
            }
            $prefs = $this->store->notificationPreferences($pid);
            if (empty($prefs['in_app_enabled']) || empty($prefs['messages_enabled'])) {
                continue;
            }
            $this->store->createNotification($pid, 'message.new', [
                'conversation_id' => $conversationId,
                'sender_name' => $sender['name'] ?? 'The team',
                // E2EE bodies are ciphertext — never leak even a
                // prefix into notification stores.
                'preview' => $e2ee ? null : mb_substr($body, 0, 140),
            ]);
        }
    }

    /**
     * Push a lightweight ping so open chat surfaces refresh without
     * waiting for their poll. The payload is deliberately thin —
     * clients refetch the conversation rather than trusting pushed
     * message bodies.
     */
    private function broadcastMessage(int $conversationId): void
    {
        if ($this->realtime === null) {
            return;
        }
        $domain = (string) ($this->config?->defaultSite ?? 'social');
        $this->realtime->broadcast('message.new',
            ["social-updates.{$domain}"],
            ['conversation_id' => $conversationId]);
    }

    // ------------------------------------------------------------------
    // Serialization
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $c */
    private function publicConversation(array $c): array
    {
        return [
            'id' => (int) $c['id'],
            'subject' => $c['subject'],
            'type' => $c['type'],
            'status' => $c['status'],
            'created_by' => (int) $c['created_by'],
            'last_message' => $c['last_message'] ?? null,
            'last_message_at' => $c['last_message_at'] ?? null,
            'unread_count' => isset($c['unread_count']) ? (int) $c['unread_count'] : null,
            'participant_count' => isset($c['participant_count']) ? (int) $c['participant_count'] : null,
            'e2ee' => (int) ($c['e2ee'] ?? 0) === 1,
            'created_at' => $c['created_at'],
        ];
    }

    private function publicConversationDetail(int $id, ?int $userId = null): array
    {
        $conversation = $this->store->findConversation($id);
        $detail = $this->publicConversation($conversation);
        // E2EE: hand the requester only THEIR wrapped key envelopes —
        // the blobs are per-device ciphertext anyway, but scoping the
        // read keeps the surface minimal.
        if ($detail['e2ee'] && $userId !== null) {
            $detail['key_envelopes'] = array_map(
                fn (array $e) => [
                    'device_id' => (string) $e['target_device_id'],
                    'wrapped_by_user_id' => (int) $e['wrapped_by_user_id'],
                    'wrapped_by_device_id' => $e['wrapped_by_device_id'],
                    'wrapped_key' => (string) $e['wrapped_key'],
                    'created_at' => $e['created_at'],
                    'epoch' => (int) ($e['epoch'] ?? 0),
                ],
                $this->store->keyEnvelopesForUser($id, $userId)
            );
        }
        $detail['participants'] = array_map(
            fn (array $p) => [
                'user_id' => (int) $p['user_id'],
                'name' => $this->displayName((string) ($p['name'] ?? ''), $p['preferences'] ?? null),
                'real_name' => (string) ($p['name'] ?? ''),
                'avatar_url' => $p['avatar_path'] ?? null,
                'is_online' => $this->isOnline($p['last_activity'] ?? null),
                'last_seen' => $p['last_activity'] ?? null,
                'joined_at' => $p['joined_at'],
                'last_read_at' => $p['last_read_at'],
            ],
            $this->store->conversationParticipants($id)
        );
        $messages = $this->store->messagesForConversation($id);
        $reactionMap = $this->store->reactionsForMessages(
            array_map(fn (array $m) => (int) $m['id'], $messages)
        );
        $detail['messages'] = array_map(
            fn (array $m) => $this->publicMessage(
                $m, $userId, $reactionMap[(int) $m['id']] ?? []
            ),
            $messages
        );

        return $detail;
    }

    /**
     * PUT /api/conversations/{id}/key-envelopes — upload wrapped
     * conversation keys after creation (the wrap AAD binds the conv id,
     * which doesn't exist until the conversation is created).
     *
     * Authorization: the creator may write envelopes for anyone; other
     * participants may only write envelopes addressed to themselves
     * (e.g. registering a new device later).
     *
     * @param  array<string, mixed>  $input
     */
    private function keyEnvelopesPut(int $id, array $input, int $userId): array
    {
        $conversation = $this->store->findConversation($id);
        if ($conversation === null || ! $this->store->isParticipant($id, $userId)) {
            return $this->error('Conversation not found', 404);
        }
        if ((int) ($conversation['e2ee'] ?? 0) !== 1) {
            return $this->error('Conversation is not e2ee', 422);
        }
        $envelopes = $input['key_envelopes'] ?? null;
        if (! is_array($envelopes) || $envelopes === []) {
            return $this->error('key_envelopes must be a non-empty object', 422);
        }
        $isCreator = (int) ($conversation['created_by'] ?? 0) === $userId;
        $wrappingDevice = isset($input['e2ee_device_id'])
            ? substr((string) $input['e2ee_device_id'], 0, 64) : null;
        $epoch = max(0, min(1000000, (int) ($input['epoch'] ?? 0)));
        // Epochs advance sequentially (creator rotates +1 at a time) —
        // reject jumps so the table can't be bloated with arbitrary
        // epoch rows by a self-targeted writer.
        if ($epoch > $this->store->maxConversationKeyEnvelopeEpoch($id) + 1) {
            return $this->error('epoch may not exceed the current epoch + 1', 422);
        }

        $memberIds = array_map(
            fn (array $p) => (int) $p['user_id'],
            $this->store->conversationParticipants($id)
        );
        foreach ($envelopes as $target => $blob) {
            if (! is_string($target)
                || ! preg_match('/^(\d+):(.{1,64})$/', $target, $tm)
                || ! in_array((int) $tm[1], $memberIds, true)
                || ! is_string($blob) || $blob === '' || strlen($blob) > 16384) {
                return $this->error('Invalid key_envelope entry.', 422);
            }
            if (! $isCreator && (int) $tm[1] !== $userId) {
                return $this->error(
                    'Participants may only write envelopes addressed to themselves.', 403);
            }
        }
        foreach ($envelopes as $target => $blob) {
            [$tuid, $tdid] = explode(':', (string) $target, 2);
            $this->store->putConversationKeyEnvelope(
                $id, (int) $tuid, $tdid, $userId, $wrappingDevice, (string) $blob, $epoch
            );
        }

        return $this->ok(['ok' => true, 'stored' => count($envelopes)]);
    }

    /**
     * Chat display name: preferences.chat_name wins over the account
     * name so members can pick a nickname without changing their login.
     */
    private function displayName(string $name, mixed $prefsJson): string
    {
        $prefs = is_string($prefsJson) && $prefsJson !== ''
            ? json_decode($prefsJson, true)
            : (is_array($prefsJson) ? $prefsJson : null);
        $chat = is_array($prefs) ? trim((string) ($prefs['chat_name'] ?? '')) : '';

        return $chat !== '' ? $chat : $name;
    }

    /** last_activity within ONLINE_WINDOW seconds → online. */
    private function isOnline(mixed $lastActivity): bool
    {
        if (! is_string($lastActivity) || $lastActivity === '') {
            return false;
        }
        $ts = strtotime($lastActivity.' UTC');

        return $ts !== false && $ts >= time() - self::ONLINE_WINDOW;
    }

    /** Poll block for one message: options, tallies, voted_by_me. */
    private function publicPoll(int $messageId, int $userId): array
    {
        $data = $this->store->pollDataForMessages([$messageId])[$messageId]
            ?? ['options' => [], 'votes' => []];

        $options = [];
        foreach ($data['options'] as $o) {
            $oid = (int) $o['id'];
            $count = count(array_filter(
                $data['votes'], fn (int $v) => $v === $oid
            ));
            $options[] = [
                'id' => $oid,
                'label' => (string) $o['label'],
                'votes' => $count,
                'voted_by_me' => ($data['votes'][$userId] ?? null) === $oid,
            ];
        }

        return ['options' => $options];
    }

    /**
     * Reaction summary for one message: one entry per emoji present,
     * in the quick-react display order, with per-user flags.
     *
     * @param  array<int, array{user_id: int, emoji: string}>  $rows
     * @return array<int, array{emoji: string, count: int, reacted_by_me: bool}>
     */
    private function publicReactions(array $rows, int $userId): array
    {
        $byEmoji = [];
        foreach ($rows as $r) {
            $byEmoji[$r['emoji']][] = $r;
        }
        $out = [];
        foreach (self::REACTION_EMOJIS as $emoji) {
            $list = $byEmoji[$emoji] ?? null;
            if ($list === null) {
                continue;
            }
            $out[] = [
                'emoji' => $emoji,
                'count' => count($list),
                'reacted_by_me' => $userId > 0 && array_any(
                    $list, fn (array $r) => (int) $r['user_id'] === $userId
                ),
            ];
        }

        return $out;
    }

    /**
     * @param  array<int, array{user_id: int, emoji: string}>|null  $reactionRows
     *                                                                             null = reactions not loaded (omitted); [] = loaded, none.
     */
    private function publicMessage(array $m, ?int $userId = null, ?array $reactionRows = null): array
    {
        $out = [
            'id' => (int) $m['id'],
            'conversation_id' => (int) $m['conversation_id'],
            'sender_id' => (int) $m['sender_id'],
            'sender_name' => $this->displayName(
                (string) ($m['sender_name'] ?? ''), $m['sender_preferences'] ?? null
            ),
            'sender_avatar' => $m['sender_avatar'] ?? null,
            'body' => $m['body'],
            'message_type' => $m['message_type'],
            'media_id' => $m['media_id'] !== null ? (int) $m['media_id'] : null,
            'attachment_url' => $m['attachment_url'] ?? null,
            'attachment_type' => $m['attachment_type'] ?? null,
            'created_at' => $m['created_at'],
        ];

        if (! empty($m['reply_to_id'])) {
            $out['reply_to'] = [
                'id' => (int) $m['reply_to_id'],
                'sender_id' => (int) ($m['reply_sender_id'] ?? 0),
                'sender_name' => $this->displayName(
                    (string) ($m['reply_sender_name'] ?? ''),
                    $m['reply_sender_preferences'] ?? null
                ),
                'body' => isset($m['reply_body']) && $m['reply_body'] !== null
                    ? mb_substr((string) $m['reply_body'], 0, 140)
                    : '',
            ];
        }

        if (($m['message_type'] ?? '') === 'poll') {
            $out['poll'] = $this->publicPoll((int) $m['id'], $userId ?? 0);
        }

        if ($reactionRows !== null) {
            $out['reactions'] = $this->publicReactions($reactionRows, $userId ?? 0);
        }

        return $out;
    }

    /** @param array<string, mixed> $n */
    private function publicNotification(array $n): array
    {
        return [
            'id' => (int) $n['id'],
            'type' => $n['type'],
            'data' => isset($n['data']) ? json_decode((string) $n['data'], true) : null,
            'read_at' => $n['read_at'],
            'created_at' => $n['created_at'],
        ];
    }

    /** @param array<string, mixed> $p */
    private function publicPreferences(array $p): array
    {
        return [
            'in_app_enabled' => (bool) ($p['in_app_enabled'] ?? true),
            'email_enabled' => (bool) ($p['email_enabled'] ?? true),
            'push_enabled' => (bool) ($p['push_enabled'] ?? false),
            'comments_enabled' => (bool) ($p['comments_enabled'] ?? true),
            'contacts_enabled' => (bool) ($p['contacts_enabled'] ?? true),
            'messages_enabled' => (bool) ($p['messages_enabled'] ?? true),
            'booking_enabled' => (bool) ($p['booking_enabled'] ?? true),
            'booking_reminders_enabled' => (bool) ($p['booking_reminders_enabled'] ?? true),
        ];
    }
}
