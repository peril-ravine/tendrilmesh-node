<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use GuzzleHttp\Client;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Security\FieldEncryptor;
use TendrilMesh\Node\Stripe\StripeApiException;
use TendrilMesh\Node\Stripe\StripeClient;

/**
 * Stripe integration admin surface (I.9 S1 groundwork).
 *
 * The restricted read-only key lives in node_kv encrypted via
 * FieldEncryptor — never plaintext KV, never site-def. Sync jobs
 * (S2–S4) will resolve it through secretKey()/client() the same way.
 *
 * Routes (all under /api/admin/stripe, admin only):
 *   GET    /          connection status (configured, mode, hint, last test)
 *   PUT    /key       {key} — store rk_live_/rk_test_/sk_* secret
 *   DELETE /key       clear the stored key
 *   POST   /test      live connection test (customers?limit=1)
 *   POST   /sync/subscribers  mirror Stripe customers → studio_subscribers
 *                             ({dry_run?}) — read-only on Stripe's side
 *   POST   /sync/ledger       succeeded charges → studio_ledger income
 *                             ({dry_run?, from?, to?}) — idempotent via
 *                             external_ref 'ch_{id}'
 *   GET    /ledger-categories category substring map for ledger sync
 *   PUT    /ledger-categories {map: {"substring": "category"}}
 *   POST   /sync/catalog       Stripe products/prices → catalog_items
 *                             ({dry_run?}) — catalog only; stock,
 *                             price books, and vendors stay TendrilMesh-side
 */
final class StripeApi
{
    use ApiResponses;

    private const KV_KEY = 'stripe.secret_key';

    private const KV_TEST = 'stripe.test_result';

    private const SUBSCRIBERS = 'studio_subscribers';

    private const LEDGER = 'studio_ledger';

    private const KV_LEDGER_CATEGORIES = 'stripe.ledger_categories';

    /** Lifecycle status StudioApi stamps on subscriber rows. */
    private const ITEM_STATUS = 'private';

    /** Subscription statuses that still entitle the subscriber. */
    private const LIVE_SUB_STATUSES = ['active', 'trialing', 'past_due'];

    /** Key prefixes we accept — restricted keys preferred (read-only). */
    private const KEY_PREFIXES = ['rk_live_', 'rk_test_', 'sk_live_', 'sk_test_'];

    /** @var \Closure(): StripeClient */
    private \Closure $clientFactory;

    /**
     * @param  \Closure(): StripeClient|null  $clientFactory  test hook —
     *                                                        production builds a real StripeClient around a Guzzle client
     */
    public function __construct(
        private readonly ContentStore $store,
        private readonly FieldEncryptor $encryptor,
        ?\Closure $clientFactory = null,
    ) {
        $this->clientFactory = $clientFactory
            ?? fn (): StripeClient => new StripeClient(new Client, $this->secretKey() ?? '');
    }

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $rest = substr($path, strlen('/api/admin/stripe'));
        $rest = $rest === '' ? '/' : $rest;

        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }

        return match (true) {
            $rest === '/' && $method === 'GET' => $this->status(),
            $rest === '/key' && $method === 'PUT' => $this->putKey($input),
            $rest === '/key' && $method === 'DELETE' => $this->clearKey(),
            $rest === '/test' && $method === 'POST' => $this->test(),
            $rest === '/sync/subscribers' && $method === 'POST' => $this->syncSubscribers($query, $input, $actor),
            $rest === '/sync/ledger' && $method === 'POST' => $this->syncLedger($query, $input, $actor),
            $rest === '/ledger-categories' && $method === 'GET' => $this->ledgerCategories(),
            $rest === '/ledger-categories' && $method === 'PUT' => $this->putLedgerCategories($input),
            $rest === '/sync/catalog' && $method === 'POST' => $this->syncCatalog($query, $input, $actor),
            default => $this->error('Not found.', 404),
        };
    }

    // ---------- status / key management ----------

    private function status(): array
    {
        $key = $this->secretKey();
        $lastTest = $this->lastTest();

        return $this->ok([
            'configured' => $key !== null,
            'mode' => $key === null ? null : (str_contains($key, '_live_') ? 'live' : 'test'),
            'restricted' => $key !== null && str_starts_with($key, 'rk_'),
            'key_hint' => $key === null ? null : '…'.substr($key, -4),
            'last_test' => $lastTest,
        ]);
    }

    private function putKey(array $input): array
    {
        $key = trim((string) ($input['key'] ?? ''));
        $valid = false;
        foreach (self::KEY_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                $valid = true;
                break;
            }
        }
        if (! $valid) {
            return $this->error(
                'Key must start with rk_live_, rk_test_, sk_live_, or sk_test_.', 422);
        }
        $this->store->kvSet(self::KV_KEY, (string) $this->encryptor->encrypt($key));
        // A new key invalidates the previous test result.
        $this->store->kvSet(self::KV_TEST, '');

        return $this->status();
    }

    private function clearKey(): array
    {
        $this->store->kvSet(self::KV_KEY, '');
        $this->store->kvSet(self::KV_TEST, '');

        return $this->status();
    }

    // ---------- connection test ----------

    private function test(): array
    {
        $key = $this->secretKey();
        if ($key === null) {
            return $this->error('No Stripe key configured.', 422);
        }
        $started = microtime(true);
        try {
            // Restricted keys are scoped to specific reads — customers
            // is the narrowest guaranteed permission in the S1 spec.
            $page = $this->client()->list('customers', ['limit' => 1]);
            $result = [
                'ok' => true,
                'latency_ms' => (int) round((microtime(true) - $started) * 1000),
                'sample_count' => count($page['data']),
                'has_more' => $page['has_more'],
                'tested_at' => gmdate('c'),
            ];
        } catch (StripeApiException $e) {
            $result = [
                'ok' => false,
                'latency_ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => $e->getMessage(),
                'http_status' => $e->httpStatus,
                'tested_at' => gmdate('c'),
            ];
        }
        $this->store->kvSet(self::KV_TEST, (string) json_encode($result));

        return $this->ok(['test' => $result]);
    }

    // ---------- subscriber sync (I.9 S2, read-only mirror) ----------

    /**
     * Mirror Stripe customers into studio_subscribers. Idempotent:
     * rows are keyed by stripe_customer_id, falling back to a
     * deterministic slug and then an email match for pre-sync rows.
     *
     * {"dry_run": true} reports what would change without writing.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $actor
     * @return array{status: int, body: mixed}
     */
    private function syncSubscribers(array $query, array $input, ?array $actor): array
    {
        $dryRun = filter_var($input['dry_run'] ?? $query['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);

        try {
            $client = $this->client();
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        try {
            // Group subscriptions by customer up front — one paginated
            // scan beats a per-customer lookup for every customer.
            $subsByCustomer = [];
            foreach ($client->all('subscriptions', ['status' => 'all']) as $sub) {
                $cus = (string) ($sub['customer'] ?? '');
                if ($cus === '') {
                    continue;
                }
                $subsByCustomer[$cus][] = $sub;
            }

            $existing = $this->store->all(self::SUBSCRIBERS);
            $byStripeId = [];
            $byEmail = [];
            foreach ($existing as $item) {
                $stripeId = trim((string) ($item->stripe_customer_id ?? ''));
                if ($stripeId !== '') {
                    $byStripeId[$stripeId] = $item;
                } else {
                    $email = mb_strtolower(trim((string) ($item->email ?? '')));
                    if ($email !== '' && ! isset($byEmail[$email])) {
                        $byEmail[$email] = $item;
                    }
                }
            }

            $created = 0;
            $updated = 0;
            $skipped = 0;
            $seen = [];
            $uid = (int) ($actor['user_id'] ?? 0);
            $actorName = (string) ($actor['name'] ?? '');

            foreach ($client->all('customers') as $customer) {
                $cusId = (string) ($customer['id'] ?? '');
                if ($cusId === '' || isset($seen[$cusId])) {
                    continue;
                }
                $seen[$cusId] = true;

                $existingRow = $byStripeId[$cusId]
                    ?? $this->store->find(self::SUBSCRIBERS, 'sub-stripe-'.$cusId)
                    ?? $byEmail[mb_strtolower(trim((string) ($customer['email'] ?? '')))]
                    ?? null;

                $item = $this->mapCustomer($customer, $subsByCustomer[$cusId] ?? [], $existingRow, $uid, $actorName);
                if ($item === null) {
                    $skipped++;

                    continue;
                }

                if ($dryRun) {
                    $existingRow === null ? $created++ : $updated++;

                    continue;
                }

                // Deterministic slug keeps re-syncs idempotent; an
                // email-matched pre-sync row keeps its original slug.
                $slug = $existingRow !== null && trim((string) ($existingRow->slug ?? '')) !== ''
                    ? (string) $existingRow->slug
                    : 'sub-stripe-'.$cusId;
                $this->store->upsert(self::SUBSCRIBERS, $item, $slug);
                $existingRow === null ? $created++ : $updated++;
            }
        } catch (StripeApiException $e) {
            return $this->error('Stripe sync failed: '.$e->getMessage(), 502);
        }

        return $this->ok([
            'dry_run' => $dryRun,
            'customers' => count($seen),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Build the studio_subscribers payload for one Stripe customer.
     * Merges over an existing row so user-entered fields (note,
     * created_by) survive re-syncs.
     *
     * @param  array<string, mixed>  $customer
     * @param  array<int, array<string, mixed>>  $subs
     * @param  array<string, mixed>|null  $existingRow
     * @return array<string, mixed>|null null when the customer has no usable email or name
     */
    private function mapCustomer(array $customer, array $subs, ?object $existingRow, int $uid, string $actorName): ?array
    {
        $email = mb_substr(trim((string) ($customer['email'] ?? '')), 0, 160);
        $name = mb_substr(trim((string) ($customer['name'] ?? '')), 0, 120);
        if ($name === '') {
            $local = strstr($email, '@', true);
            $name = $local !== false && $local !== '' ? ucfirst($local) : '';
        }
        if ($name === '' && $email === '') {
            return null;
        }

        // Prefer the best live subscription; fall back to the most
        // recent period end so expires still reflects billing.
        $bestLive = null;
        $bestAny = null;
        foreach ($subs as $sub) {
            $end = $this->subscriptionPeriodEnd($sub);
            $status = (string) ($sub['status'] ?? '');
            if ($bestAny === null || ($end !== null && $end > ($bestAny['end'] ?? ''))) {
                $bestAny = ['end' => $end, 'status' => $status];
            }
            if (in_array($status, self::LIVE_SUB_STATUSES, true)
                && ($bestLive === null || ($end !== null && $end > ($bestLive['end'] ?? '')))) {
                $bestLive = ['end' => $end, 'status' => $status];
            }
        }

        $hasSubs = $subs !== [];
        $subStatus = $bestLive !== null ? 'active'
            : ($hasSubs ? 'lapsed'
            : (string) ($existingRow->sub_status ?? 'active'));

        $address = $customer['shipping']['address'] ?? $customer['address'] ?? null;
        $address = is_array($address) ? $address : [];

        $item = [
            'name' => $name !== '' ? $name : $email,
            'email' => $email,
            'addr1' => mb_substr(trim((string) ($address['line1'] ?? '')), 0, 160),
            'addr2' => mb_substr(trim((string) ($address['line2'] ?? '')), 0, 160),
            'city' => mb_substr(trim((string) ($address['city'] ?? '')), 0, 80),
            'state' => mb_substr(trim((string) ($address['state'] ?? '')), 0, 40),
            'zip' => mb_substr(trim((string) ($address['postal_code'] ?? '')), 0, 20),
            'sub_status' => $subStatus,
            'stripe_customer_id' => (string) ($customer['id'] ?? ''),
            'stripe_sub_status' => $bestAny['status'] ?? '',
            'stripe_synced_at' => gmdate('c'),
            'status' => self::ITEM_STATUS,
        ];

        $periodEnd = $bestLive['end'] ?? $bestAny['end'] ?? null;
        if ($periodEnd !== null) {
            $item['expires'] = $periodEnd;
        } elseif ($existingRow !== null) {
            $item['expires'] = (string) ($existingRow->expires ?? '');
        }
        $created = (int) ($customer['created'] ?? 0);
        if ($created > 0) {
            $item['since'] = gmdate('Y-m-d', $created);
        } elseif ($existingRow !== null) {
            $item['since'] = (string) ($existingRow->since ?? '');
        }

        // Preserve fields the sync doesn't own.
        if ($existingRow !== null) {
            foreach (['note', 'last_payment'] as $key) {
                $value = trim((string) ($existingRow->{$key} ?? ''));
                if ($value !== '') {
                    $item[$key] = $value;
                }
            }
            $item['created_by'] = (int) ($existingRow->created_by ?? 0);
            $item['created_by_name'] = (string) ($existingRow->created_by_name ?? '');
            if (isset($existingRow->created_at)) {
                $item['created_at'] = (string) $existingRow->created_at;
            }
        } else {
            $item['created_by'] = $uid;
            $item['created_by_name'] = $actorName;
            $item['note'] = 'Synced from Stripe';
        }

        return $item;
    }

    /**
     * current_period_end moved onto subscription items in the basil
     * API version — check both locations defensively.
     */
    private function subscriptionPeriodEnd(array $sub): ?string
    {
        $ts = $sub['current_period_end']
            ?? $sub['items']['data'][0]['current_period_end']
            ?? null;
        if (! is_int($ts) && ! is_numeric($ts)) {
            return null;
        }

        return gmdate('Y-m-d', (int) $ts);
    }

    // ---------- ledger sync (I.9 S3, read-only mirror) ----------

    /**
     * Mirror succeeded Stripe charges into studio_ledger as income.
     * Charges are canonical — every paid invoice produces one, so
     * syncing invoices too would double-count. Idempotent: each entry
     * carries external_ref 'ch_{id}' and a deterministic slug, so
     * re-syncs update flags (refund/dispute) instead of duplicating.
     *
     * {"dry_run": true, "from": "YYYY-MM-DD", "to": "YYYY-MM-DD"}
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $actor
     * @return array{status: int, body: mixed}
     */
    private function syncLedger(array $query, array $input, ?array $actor): array
    {
        $dryRun = filter_var($input['dry_run'] ?? $query['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $params = ['status' => 'succeeded'];
        $from = trim((string) ($input['from'] ?? $query['from'] ?? ''));
        $to = trim((string) ($input['to'] ?? $query['to'] ?? ''));
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
            $params['created[gte]'] = strtotime($from.' 00:00:00 UTC');
        }
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1) {
            $params['created[lte]'] = strtotime($to.' 23:59:59 UTC');
        }

        try {
            $client = $this->client();
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        try {
            // subscriber slug by Stripe customer id for auto-linking
            $subByCustomer = [];
            foreach ($this->store->all(self::SUBSCRIBERS) as $sub) {
                $cid = trim((string) ($sub->stripe_customer_id ?? ''));
                if ($cid !== '') {
                    $subByCustomer[$cid] = (string) ($sub->slug ?? '');
                }
            }
            $categoryMap = $this->ledgerCategoryMap();
            $uid = (int) ($actor['user_id'] ?? 0);
            $actorName = (string) ($actor['name'] ?? '');

            $created = 0;
            $updated = 0;
            $skipped = 0;
            $seen = [];

            foreach ($client->all('charges', $params) as $charge) {
                $chargeId = (string) ($charge['id'] ?? '');
                if ($chargeId === '' || isset($seen[$chargeId])) {
                    continue;
                }
                $seen[$chargeId] = true;

                $amount = (int) ($charge['amount'] ?? 0);
                if ($amount <= 0) {
                    $skipped++;

                    continue;
                }

                $slug = 'led-stripe-'.$chargeId;
                $existing = $this->store->find(self::LEDGER, $slug);
                $item = $this->mapCharge($charge, $subByCustomer, $categoryMap, $existing, $uid, $actorName);

                if ($dryRun) {
                    $existing === null ? $created++ : $updated++;

                    continue;
                }
                $this->store->upsert(self::LEDGER, $item, $slug);
                $this->touchSubscriberFromCharge($item);
                $existing === null ? $created++ : $updated++;
            }
        } catch (StripeApiException $e) {
            return $this->error('Stripe sync failed: '.$e->getMessage(), 502);
        }

        return $this->ok([
            'dry_run' => $dryRun,
            'charges' => count($seen),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Build the studio_ledger payload for one succeeded charge.
     *
     * @param  array<string, mixed>  $charge
     * @param  array<string, string>  $subByCustomer  stripe customer id → subscriber slug
     * @param  array<string, string>  $categoryMap  lowercase substring → category
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     */
    private function mapCharge(array $charge, array $subByCustomer, array $categoryMap, ?object $existing, int $uid, string $actorName): array
    {
        $chargeId = (string) $charge['id'];
        $description = trim((string) ($charge['description'] ?? ''));
        $haystack = mb_strtolower($description.' '.(string) ($charge['statement_descriptor'] ?? ''));

        $category = 'stripe';
        foreach ($categoryMap as $needle => $cat) {
            if ($needle !== '' && str_contains($haystack, mb_strtolower($needle))) {
                $category = $cat;
                break;
            }
        }

        $flag = ! empty($charge['disputed']) ? 'disputed'
            : (! empty($charge['refunded']) ? 'refunded' : '');

        $customerRef = $charge['customer'] ?? null;
        $customerId = is_array($customerRef) ? (string) ($customerRef['id'] ?? '') : (string) ($customerRef ?? '');

        $currency = strtoupper((string) ($charge['currency'] ?? 'usd'));
        $note = $description !== '' ? $description : 'Stripe charge';
        if ($currency !== 'USD') {
            $note .= ' ('.$currency.')';
        }

        $created = (int) ($charge['created'] ?? 0);

        $item = [
            'kind' => 'income',
            'category' => $category,
            'amount_cents' => (int) ($charge['amount'] ?? 0),
            'qty' => null,
            'item' => '',
            'unit' => '',
            'note' => mb_substr($note, 0, 500),
            'entry_date' => $created > 0 ? gmdate('Y-m-d', $created) : date('Y-m-d'),
            'flag' => $flag,
            'subscriber' => $subByCustomer[$customerId] ?? '',
            'external_ref' => 'ch_'.$chargeId,
            'status' => self::ITEM_STATUS,
        ];

        if ($existing !== null) {
            $item['created_by'] = (int) ($existing->created_by ?? 0);
            $item['created_by_name'] = (string) ($existing->created_by_name ?? '');
            if (isset($existing->created_at)) {
                $item['created_at'] = (string) $existing->created_at;
            }
        } else {
            $item['created_by'] = $uid;
            $item['created_by_name'] = $actorName;
        }

        return $item;
    }

    /**
     * Mirror StudioApi::touchSubscriberFromEntry for synced income:
     * clean income marks the linked subscriber active + last_payment;
     * flagged entries mark them lapsed.
     *
     * @param  array<string, mixed>  $item
     */
    private function touchSubscriberFromCharge(array $item): void
    {
        $subSlug = trim((string) ($item['subscriber'] ?? ''));
        if ($subSlug === '') {
            return;
        }
        $sub = $this->store->find(self::SUBSCRIBERS, $subSlug);
        if ($sub === null) {
            return;
        }
        $data = get_object_vars($sub);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        if (($item['flag'] ?? '') === '') {
            $data['sub_status'] = 'active';
            $data['last_payment'] = (string) ($item['entry_date'] ?? '');
        } else {
            $data['sub_status'] = 'lapsed';
        }
        $data['status'] = self::ITEM_STATUS;
        $this->store->upsert(self::SUBSCRIBERS, $data, $subSlug);
    }

    // ---------- ledger category map ----------

    /** @return array<string, string> */
    private function ledgerCategoryMap(): array
    {
        $raw = $this->store->kvGet(self::KV_LEDGER_CATEGORIES);
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_map('strval', $decoded) : [];
    }

    private function ledgerCategories(): array
    {
        return $this->ok(['map' => $this->ledgerCategoryMap()]);
    }

    private function putLedgerCategories(array $input): array
    {
        $map = $input['map'] ?? null;
        if (! is_array($map)) {
            return $this->error('map must be an object of {"substring": "category"}', 422);
        }
        $clean = [];
        foreach ($map as $needle => $category) {
            $needle = mb_substr(trim((string) $needle), 0, 80);
            $category = mb_substr(trim((string) $category), 0, 60);
            if ($needle !== '' && $category !== '') {
                $clean[$needle] = $category;
            }
        }
        $this->store->kvSet(self::KV_LEDGER_CATEGORIES, (string) json_encode($clean));

        return $this->ledgerCategories();
    }

    // ---------- catalog sync (I.9 S4, read-only mirror) ----------

    /**
     * Mirror Stripe products + their first active price into
     * catalog_items. SKU is deterministic ('stripe_{product_id}', or
     * product.metadata.sku when set) so re-syncs update in place.
     * TendrilMesh-owned fields — stock, vendor_id, price_book_id — are
     * preserved on update; quantities never come from Stripe.
     *
     * {"dry_run": true}
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $actor
     * @return array{status: int, body: mixed}
     */
    private function syncCatalog(array $query, array $input, ?array $actor): array
    {
        $dryRun = filter_var($input['dry_run'] ?? $query['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);

        try {
            $client = $this->client();
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        }

        try {
            $created = 0;
            $updated = 0;
            $skipped = 0;
            $products = 0;

            foreach ($client->all('products', ['active' => 'true', 'limit' => 100]) as $product) {
                $products++;
                $productId = (string) ($product['id'] ?? '');
                if ($productId === '') {
                    $skipped++;

                    continue;
                }

                // First active price wins — BMH's catalog is one
                // price per product; multi-price products need a
                // variant model TendrilMesh doesn't have yet.
                $price = null;
                foreach ($client->all('prices', [
                    'product' => $productId, 'active' => 'true', 'limit' => 10,
                ]) as $p) {
                    if (isset($p['unit_amount']) || isset($p['unit_amount_decimal'])) {
                        $price = $p;
                        break;
                    }
                }
                if ($price === null) {
                    $skipped++;

                    continue;
                }

                $sku = $this->catalogSku($product, $productId);
                $existing = $this->store->findCatalogItemBySku($sku);
                $item = $this->mapCatalogProduct($product, $price, $existing);

                if ($dryRun) {
                    $existing === null ? $created++ : $updated++;

                    continue;
                }
                $this->store->upsertCatalogItem($item);
                $existing === null ? $created++ : $updated++;
            }
        } catch (StripeApiException $e) {
            return $this->error('Stripe sync failed: '.$e->getMessage(), 502);
        }

        return $this->ok([
            'dry_run' => $dryRun,
            'products' => $products,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ]);
    }

    /** Deterministic SKU: product.metadata.sku wins, else stripe_{id}. */
    private function catalogSku(array $product, string $productId): string
    {
        $metaSku = trim((string) ($product['metadata']['sku'] ?? ''));

        return $metaSku !== '' ? mb_substr($metaSku, 0, 80) : 'stripe_'.$productId;
    }

    /**
     * @param  array<string, mixed>  $product
     * @param  array<string, mixed>  $price
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     */
    private function mapCatalogProduct(array $product, array $price, ?array $existing): array
    {
        $productId = (string) ($product['id'] ?? '');
        $amount = $price['unit_amount'] ?? null;
        if ($amount === null && isset($price['unit_amount_decimal'])) {
            $amount = (int) round(((float) $price['unit_amount_decimal']) * 100);
        }

        return [
            'sku' => $this->catalogSku($product, $productId),
            'name' => mb_substr(trim((string) ($product['name'] ?? 'Item')), 0, 200),
            'description' => isset($product['description'])
                ? mb_substr((string) $product['description'], 0, 2000) : null,
            'kind' => 'good',
            'price_cents' => max(0, (int) ($amount ?? 0)),
            'currency' => strtoupper((string) ($price['currency'] ?? 'usd')),
            // TendrilMesh-owned fields survive re-syncs.
            'price_book_id' => $existing['price_book_id'] ?? null,
            'vendor_id' => $existing['vendor_id'] ?? null,
            'stock' => $existing['stock'] ?? null,
            'kind_meta' => [
                'stripe_product_id' => $productId,
                'stripe_price_id' => (string) ($price['id'] ?? ''),
                'stripe_synced_at' => gmdate('c'),
            ],
            'active' => ! empty($product['active']),
        ];
    }

    // ---------- secret resolution (shared with future sync jobs) ----------

    /** Decrypted Stripe secret key, or null when unset/blank. */
    public function secretKey(): ?string
    {
        $stored = $this->store->kvGet(self::KV_KEY);
        if ($stored === null || $stored === '') {
            return null;
        }
        $plain = $this->encryptor->decrypt($stored);

        return $plain === null || $plain === '' ? null : $plain;
    }

    /** True when a usable key is stored. */
    public function isConfigured(): bool
    {
        return $this->secretKey() !== null;
    }

    /** Stripe client bound to the stored key. */
    public function client(): StripeClient
    {
        $key = $this->secretKey();
        if ($key === null) {
            throw new \RuntimeException('Stripe is not configured.');
        }

        return ($this->clientFactory)();
    }

    /** @return array<string, mixed>|null */
    private function lastTest(): ?array
    {
        $raw = $this->store->kvGet(self::KV_TEST);
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }
}
