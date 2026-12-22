<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Content\ContentStore;

/**
 * Commerce API — light model ported from PerilRavine's merch/donation
 * system. No payment processing: merch items are content_items whose
 * payload carries price/platform/checkout_url; checkout records a
 * pending merch_sales row and hands back the external payment link.
 * Donations work the same way against payment_settings platforms.
 *
 * Public surface:
 *   GET  /api/payment-settings          — active platforms (public config)
 *   POST /api/commerce/checkout         — {slug, quantity, customer{...}}
 *   POST /api/donations                 — {amount, donor{name,email}, message?}
 *
 * Admin surface (role admin|superAdmin):
 *   GET    /api/admin/merch-sales[?status&fulfillment_status&merch_slug]
 *   PUT    /api/admin/merch-sales/{id}
 *   GET    /api/admin/donations[?status&acknowledged]
 *   PUT    /api/admin/donations/{id}
 *   GET    /api/admin/payment-settings
 *   PUT    /api/admin/payment-settings  {platform, config, is_active}
 */
final class CommerceApi
{
    use ApiResponses;

    private const SALE_STATUSES = ['pending', 'paid', 'refunded', 'cancelled'];

    private const FULFILLMENT_STATUSES = ['unfulfilled', 'fulfilled', 'shipped'];

    // 'completed' is the status the legacy importer writes for
    // already-settled sales; live transitions only reach 'paid'.
    private const SALE_SETTLED = ['paid', 'completed'];

    private const DONATION_SETTLED = ['paid', 'completed'];

    public function __construct(
        private readonly ContentStore $store,
        private readonly StudioApi $studio,
    ) {}

    // ------------------------------------------------------------------
    // Public endpoints
    // ------------------------------------------------------------------

    public function paymentSettings(): array
    {
        $settings = array_map(
            fn (array $s) => $this->publicSetting($s),
            $this->store->paymentSettings(activeOnly: true)
        );

        return $this->ok(['data' => $settings]);
    }

    /** @param array<string, mixed> $input */
    public function checkout(array $input): array
    {
        $slug = trim((string) ($input['slug'] ?? ''));
        $quantity = max(1, min(100, (int) ($input['quantity'] ?? 1)));
        if ($slug === '') {
            return $this->error('slug is required', 422);
        }

        $item = $this->store->find('merch', $slug);
        $payload = $item === null ? null : json_decode(json_encode($item), true);
        if (! is_array($payload)) {
            return $this->error('Product not found', 404);
        }
        if (($payload['is_active'] ?? true) === false || ($payload['is_active'] ?? true) === 0) {
            return $this->error('Product is not available', 422);
        }

        // Price may be numeric or a display string like "$32" / "32.00 USD".
        $price = $this->parsePrice($payload['price'] ?? $payload['metadata']['price'] ?? null);
        if ($price <= 0) {
            return $this->error('Product has no price — cannot check out', 422);
        }

        $customer = is_array($input['customer'] ?? null) ? $input['customer'] : [];
        $name = trim((string) ($customer['name'] ?? $input['name'] ?? ''));
        $email = strtolower(trim((string) ($customer['email'] ?? $input['email'] ?? '')));
        if ($name === '' || $email === ''
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->error('customer name and valid email are required', 422);
        }

        $checkoutUrl = $payload['checkout_url'] ?? $payload['external_url'] ?? null;
        $platform = $payload['platform'] ?? null;

        $sale = $this->store->createMerchSale([
            'merch_slug' => $slug,
            'quantity' => $quantity,
            'total' => round($price * $quantity, 2),
            'platform' => is_string($platform) ? $platform : null,
            'customer_info' => ['name' => $name, 'email' => $email] + $customer,
            'status' => 'pending',
        ]);

        return $this->ok([
            'ok' => true,
            'sale' => $this->publicSale($sale),
            'checkout_url' => is_string($checkoutUrl) ? $checkoutUrl : null,
        ], 201);
    }

    /** @param array<string, mixed> $input */
    public function donate(array $input): array
    {
        $amount = (float) ($input['amount'] ?? 0);
        if ($amount <= 0) {
            return $this->error('amount must be greater than zero', 422);
        }
        if ($amount > 100000) {
            return $this->error('amount is too large', 422);
        }

        $donor = is_array($input['donor'] ?? null) ? $input['donor'] : [];
        $name = trim((string) ($donor['name'] ?? $input['name'] ?? 'Anonymous'));
        $email = strtolower(trim((string) ($donor['email'] ?? $input['email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->error('Invalid email address', 422);
        }

        // Resolve the donation checkout link from an active payment
        // setting (donations platform first, then any active platform).
        $checkoutUrl = $this->donationCheckoutUrl($input['payment_method'] ?? null);

        $donation = $this->store->createDonation([
            'amount' => round($amount, 2),
            'donor_info' => ['name' => $name, 'email' => $email !== '' ? $email : null],
            'message' => $input['message'] ?? null,
            'payment_method' => $input['payment_method'] ?? null,
            'status' => 'pending',
        ]);

        return $this->ok([
            'ok' => true,
            'donation' => $this->publicDonation($donation),
            'checkout_url' => $checkoutUrl,
        ], 201);
    }

    // ------------------------------------------------------------------
    // Admin endpoints
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: mixed}|null
     */
    public function admin(string $method, string $path, array $query, array $input, array $actor): ?array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin access required', 403);
        }

        return match (true) {
            // Admin lists return normalized public rows (decoded JSON,
            // bools, display labels) — templates can't do either.
            $method === 'GET' && $path === '/api/admin/merch-sales' => $this->merchSalesAdmin($query),
            $method === 'PUT' && preg_match('#^/api/admin/merch-sales/(\d+)$#', $path, $m) === 1 => $this->updateSale((int) $m[1], $input),
            $method === 'GET' && $path === '/api/admin/donations' => $this->donationsAdmin($query),
            $method === 'PUT' && preg_match('#^/api/admin/donations/(\d+)$#', $path, $m) === 1 => $this->updateDonation((int) $m[1], $input),
            $method === 'GET' && $path === '/api/admin/payment-settings' => $this->ok(['data' => array_map(
                fn (array $s) => $this->publicSetting($s, includeInactive: true),
                $this->store->paymentSettings()
            )]),
            $method === 'PUT' && $path === '/api/admin/payment-settings' => $this->updateSetting($input),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Parse a price that may be numeric or a display string
     * ("$32", "32.00 USD", "Free").
     */
    private function parsePrice(mixed $raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        if (! is_string($raw)) {
            return 0.0;
        }
        if (preg_match('/(\d+(?:\.\d+)?)/', $raw, $m) === 1) {
            return (float) $m[1];
        }

        return 0.0;
    }

    /**
     * Find an active payment setting's checkout URL. `payment_method`
     * on the donation input can name a platform directly.
     */
    private function donationCheckoutUrl(mixed $paymentMethod): ?string
    {
        $candidates = [];
        if (is_string($paymentMethod) && $paymentMethod !== '') {
            $candidates[] = $paymentMethod;
        }
        $candidates[] = 'donations';
        $candidates[] = 'paypal';

        foreach ($candidates as $platform) {
            $setting = $this->store->findPaymentSetting($platform);
            if ($setting === null || empty($setting['is_active'])) {
                continue;
            }
            $config = json_decode((string) ($setting['config'] ?? ''), true);
            $url = $config['checkout_url'] ?? $config['url'] ?? $config['link'] ?? null;
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        // Fall back to any active platform with a checkout URL.
        foreach ($this->store->paymentSettings(activeOnly: true) as $setting) {
            $config = json_decode((string) ($setting['config'] ?? ''), true);
            $url = $config['checkout_url'] ?? $config['url'] ?? $config['link'] ?? null;
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $query */
    private function merchSalesAdmin(array $query): array
    {
        $page = $this->store->merchSalesPage($query);

        return $this->ok([
            'data' => array_map($this->publicSale(...), $page['data']),
            'total' => $page['total'],
        ]);
    }

    /** @param array<string, mixed> $query */
    private function donationsAdmin(array $query): array
    {
        $page = $this->store->donationsPage($query);

        return $this->ok([
            'data' => array_map($this->publicDonation(...), $page['data']),
            'total' => $page['total'],
        ]);
    }

    /** @param array<string, mixed> $input */
    private function updateSale(int $id, array $input): array
    {
        $before = $this->store->findMerchSale($id);
        if ($before === null) {
            return $this->error('Sale not found', 404);
        }
        if (isset($input['status']) && ! in_array($input['status'], self::SALE_STATUSES, true)) {
            return $this->error('status must be one of: '.implode(', ', self::SALE_STATUSES), 422);
        }
        if (isset($input['fulfillment_status'])
            && ! in_array($input['fulfillment_status'], self::FULFILLMENT_STATUSES, true)) {
            return $this->error('fulfillment_status must be one of: '.implode(', ', self::FULFILLMENT_STATUSES), 422);
        }
        $this->store->updateMerchSale($id, $input);
        $after = $this->store->findMerchSale($id);
        if ($after !== null) {
            $this->syncSaleLedger($before, $after);
        }

        return $this->ok(['ok' => true, 'sale' => $this->publicSale($this->store->findMerchSale($id))]);
    }

    /**
     * Mirror a merch sale into the studio ledger when it crosses into
     * or out of a settled status: income entry plus an inventory_out
     * for physical stock (digital downloads carry downloadUrl and
     * have no units to decrement). Reversals delete the site entries.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function syncSaleLedger(array $before, array $after): void
    {
        $wasSettled = in_array((string) ($before['status'] ?? ''), self::SALE_SETTLED, true);
        $isSettled = in_array((string) ($after['status'] ?? ''), self::SALE_SETTLED, true);
        if ($wasSettled === $isSettled) {
            return;
        }

        $ref = 'merch_sale:'.(int) $after['id'];
        if (! $isSettled) {
            $this->studio->deleteSiteLedgerEntry($ref);
            $this->studio->deleteSiteLedgerEntry($ref.':stock');

            return;
        }

        $id = (int) $after['id'];
        $slug = (string) ($after['merch_slug'] ?? '');
        $qty = max(1, (int) ($after['quantity'] ?? 1));
        $amountCents = (int) round(((float) ($after['total'] ?? 0)) * 100);
        $date = $this->commerceDate($after['sale_date'] ?? $after['created_at'] ?? null);
        $platform = trim((string) ($after['platform'] ?? ''));

        if ($amountCents > 0) {
            $this->studio->recordSiteLedgerEntry([
                'kind' => 'income',
                'category' => 'merch',
                'amount_cents' => $amountCents,
                'note' => "Merch sale #{$id} — {$slug}"
                    .($qty > 1 ? " ×{$qty}" : '')
                    .($platform !== '' ? " ({$platform})" : ''),
                'entry_date' => $date,
                'external_ref' => $ref,
            ]);
        }

        // Stock decrement only for physical items — resolve the merch
        // record to check for a downloadUrl (digital goods).
        $merch = $slug !== '' ? $this->store->find('merch', $slug) : null;
        if ($merch !== null && ($merch->downloadUrl ?? '') === '') {
            $this->studio->recordSiteLedgerEntry([
                'kind' => 'inventory_out',
                'category' => 'merch',
                'qty' => $qty,
                'item' => $slug,
                'unit' => 'unit',
                'note' => "Merch sale #{$id} stock",
                'entry_date' => $date,
                'external_ref' => $ref.':stock',
            ]);
        }
    }

    /** @param array<string, mixed> $input */
    private function updateDonation(int $id, array $input): array
    {
        $before = $this->store->findDonation($id);
        if ($before === null) {
            return $this->error('Donation not found', 404);
        }
        // Convenience: {"acknowledge": true} marks acknowledged now.
        if (array_key_exists('acknowledge', $input)) {
            $input['acknowledged'] = ! empty($input['acknowledge']) ? 1 : 0;
            $input['acknowledged_at'] = ! empty($input['acknowledge']) ? date('Y-m-d H:i:s') : null;
        }
        $this->store->updateDonation($id, $input);
        $after = $this->store->findDonation($id);
        if ($after !== null) {
            $this->syncDonationLedger($before, $after);
        }

        return $this->ok(['ok' => true, 'donation' => $this->publicDonation($this->store->findDonation($id))]);
    }

    /**
     * Mirror a donation into the studio ledger on settled-status
     * transitions. Donor identity stays out of the books — the note
     * carries only the donation id.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function syncDonationLedger(array $before, array $after): void
    {
        $wasSettled = in_array((string) ($before['status'] ?? ''), self::DONATION_SETTLED, true);
        $isSettled = in_array((string) ($after['status'] ?? ''), self::DONATION_SETTLED, true);
        if ($wasSettled === $isSettled) {
            return;
        }

        $ref = 'donation:'.(int) $after['id'];
        if (! $isSettled) {
            $this->studio->deleteSiteLedgerEntry($ref);

            return;
        }

        $amountCents = (int) round(((float) ($after['amount'] ?? 0)) * 100);
        if ($amountCents <= 0) {
            return;
        }
        $this->studio->recordSiteLedgerEntry([
            'kind' => 'income',
            'category' => 'donations',
            'amount_cents' => $amountCents,
            'note' => 'Site donation #'.(int) $after['id'],
            'entry_date' => $this->commerceDate($after['donation_date'] ?? $after['created_at'] ?? null),
            'external_ref' => $ref,
        ]);
    }

    private function commerceDate(mixed $value): string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? date('Y-m-d') : substr($value, 0, 10);
    }

    /** @param array<string, mixed> $input */
    private function updateSetting(array $input): array
    {
        $platform = trim((string) ($input['platform'] ?? ''));
        if ($platform === '') {
            return $this->error('platform is required', 422);
        }
        // Collected form bodies are flat — accept checkout_url/url at the
        // top level and fold them into config.checkout_url.
        if (! isset($input['config']) && (isset($input['checkout_url']) || isset($input['url']))) {
            $input['config'] = ['checkout_url' => $input['checkout_url'] ?? $input['url']];
        }
        $setting = $this->store->upsertPaymentSetting($input);

        return $this->ok(['ok' => true, 'setting' => $this->publicSetting($setting, includeInactive: true)]);
    }

    /** @param array<string, mixed> $s */
    private function publicSetting(array $s, bool $includeInactive = false): array
    {
        $out = [
            'platform' => $s['platform'],
            'is_active' => (bool) $s['is_active'],
        ];
        if ($includeInactive) {
            $out['config'] = json_decode((string) ($s['config'] ?? ''), true);
        } else {
            // Public view: only expose link fields — config may hold
            // credentials that must never leave the admin surface.
            $config = json_decode((string) ($s['config'] ?? ''), true);
            $public = array_intersect_key((array) $config, array_flip(
                ['checkout_url', 'url', 'link', 'label', 'description']
            ));
            if ($public !== []) {
                $out['config'] = $public;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $s */
    private function publicSale(array $s): array
    {
        return [
            'id' => (int) $s['id'],
            'merch_slug' => $s['merch_slug'],
            'quantity' => (int) $s['quantity'],
            'total' => (float) $s['total'],
            'tax_amount' => $s['tax_amount'] !== null ? (float) $s['tax_amount'] : null,
            'platform' => $s['platform'],
            'external_order_id' => $s['external_order_id'],
            'customer_info' => isset($s['customer_info']) ? json_decode((string) $s['customer_info'], true) : null,
            'status' => $s['status'],
            'fulfillment_status' => $s['fulfillment_status'],
            'shipping_tracking' => $s['shipping_tracking'],
            'sale_date' => $s['sale_date'],
            // Display-ready money for templates — WASM has no formatter.
            'total_label' => '$'.number_format((float) $s['total'], 2),
        ];
    }

    /** @param array<string, mixed> $d */
    private function publicDonation(array $d): array
    {
        return [
            'id' => (int) $d['id'],
            'amount' => (float) $d['amount'],
            'donor_info' => isset($d['donor_info']) ? json_decode((string) $d['donor_info'], true) : null,
            'message' => $d['message'],
            'payment_method' => $d['payment_method'],
            'transaction_id' => $d['transaction_id'],
            'status' => $d['status'],
            'acknowledged' => (bool) $d['acknowledged'],
            'acknowledged_at' => $d['acknowledged_at'],
            'donation_date' => $d['donation_date'],
            'amount_label' => '$'.number_format((float) $d['amount'], 2),
        ];
    }
}
