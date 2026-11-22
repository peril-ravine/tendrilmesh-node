<?php

declare(strict_types=1);

namespace Trellis\Node\Security;

use Trellis\Node\Content\ContentStore;

/**
 * Fixed-window rate limiter backed by node_kv.
 *
 * The node kernel is rebuilt per request under php -S, so counters must
 * persist in SQLite. Each bucket is `{prefix}:{subject}` holding
 * `{"w": <window-start>, "c": <count>}`; a new window resets the count.
 * Subjects are typically client IPs, optionally combined with a route
 * bucket so limits are per-endpoint.
 */
final class RateLimiter
{
    public function __construct(private readonly ContentStore $store) {}

    /**
     * Record a hit against $bucket for $subject. Returns true while the
     * subject is within $max hits per $windowSeconds; false once exceeded.
     */
    public function hit(string $bucket, string $subject, int $max, int $windowSeconds): bool
    {
        $key = 'rl:'.md5($bucket.'|'.$subject);
        $now = time();
        $windowStart = $now - ($now % $windowSeconds);

        $raw = $this->store->kvGet($key);
        $state = $raw !== null ? json_decode($raw, true) : null;
        if (! is_array($state) || (int) ($state['w'] ?? 0) !== $windowStart) {
            $state = ['w' => $windowStart, 'c' => 0];
        }

        $count = (int) $state['c'] + 1;
        $this->store->kvSet($key, json_encode(['w' => $windowStart, 'c' => $count]));

        return $count <= $max;
    }

    /**
     * Endpoint rules evaluated in order — first match wins.
     * Each rule: [method, path-regex, bucket, max, window-seconds].
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: int, 4: int}>
     */
    public static function rules(): array
    {
        return [
            // Auth — credential stuffing / spam account creation.
            ['POST', '#^/api/auth/(register|login|magic-link|refresh|password-reset)$#', 'auth', 20, 300],
            // Booking — the highest-value write path.
            ['POST', '#^/api/booking/appointments#', 'booking', 10, 300],
            ['POST', '#^/api/booking/intake#', 'booking-intake', 20, 300],
            // Village writes — posts, referrals, market listings.
            ['POST', '#^/api/village/(posts|referrals|market|events|news)$#', 'village-write', 30, 300],
            // Commons uploads are the heaviest write.
            ['POST', '#^/api/digital-commons/resources#', 'commons-write', 20, 300],
            // Public forms — contact, newsletter.
            ['POST', '#^/api/(contact|newsletter)#', 'public-form', 10, 300],
        ];
    }

    /**
     * Check the request against the rules. Returns a 429 Response body
     * descriptor when limited, null when allowed.
     *
     * @return array{retry_after: int}|null
     */
    public function check(string $method, string $path, ?string $ip): ?array
    {
        if ($ip === null || $ip === '') {
            return null; // no client identity — don't limit blindly
        }
        foreach (self::rules() as [$m, $pattern, $bucket, $max, $window]) {
            if ($m === $method && preg_match($pattern, $path) === 1) {
                if (! $this->hit($bucket, $ip, $max, $window)) {
                    return ['retry_after' => $window];
                }

                return null;
            }
        }

        return null;
    }
}
