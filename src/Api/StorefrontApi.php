<?php

declare(strict_types=1);

namespace TendrilMesh\Node\Api;

use TendrilMesh\Node\Config\NodeConfig;
use TendrilMesh\Node\Content\ContentStore;
use TendrilMesh\Node\Realtime\ReverbBroadcaster;

/**
 * Generic commerce ledger (H.3 primitive 6).
 *
 * Catalog + price books → carts → orders → payments → payouts, with
 * subscriptions, auctions (anti-sniping), milestone billing, escrow
 * states, and vendor split ledgers. Payment capture is manual/mock —
 * a PaymentProvider driver can replace the status transitions later.
 *
 * Routes:
 *   /api/store/catalog[?kind&vendor_id]        GET  browse
 *   /api/store/catalog/{id}                    GET  detail
 *   /api/store/cart                            GET  cart + items
 *   /api/store/cart/items                      POST add {item_id|sku,qty}
 *   /api/store/cart/items/{rowId}              PATCH qty / DELETE remove
 *   /api/store/checkout                        POST create order from cart
 *   /api/store/orders/mine                     GET  own orders
 *   /api/store/orders/{id}                     GET  order detail
 *   /api/store/orders/{id}/pay                 POST record payment {milestone?,method?,payee?,status?}
 *   /api/store/subscriptions/mine              GET
 *   /api/store/subscriptions                   POST {catalog_item_id}
 *   /api/store/subscriptions/{id}              DELETE cancel
 *   /api/store/auctions[?status]               GET
 *   /api/store/auctions/{id}                   GET
 *   /api/store/auctions/{id}/bid               POST {amount_cents}
 *
 *   /api/admin/store/catalog                   POST upsert item
 *   /api/admin/store/price-books               POST {name,rules?}
 *   /api/admin/store/orders                    GET  ?status&user_id
 *   /api/admin/store/orders/{id}/status        PUT  {status}
 *   /api/admin/store/payments                  GET  ?status&order_id
 *   /api/admin/store/payments/{id}/status      PUT  {status} (released→payout)
 *   /api/admin/store/payouts                   GET  ?payee
 *   /api/admin/store/payouts/{id}/paid         PUT
 *   /api/admin/store/auctions                  POST upsert
 *   /api/admin/store/auctions/{id}/close       POST
 *
 * Session: cart keyed by `session` param or the authenticated user id.
 */
final class StorefrontApi
{
    use ApiResponses;

    private const ORDER_STATUSES = ['pending', 'paid', 'fulfilled', 'refunded', 'cancelled'];

    private const PAYMENT_STATUSES = ['pending', 'authorized', 'captured', 'held_escrow', 'released', 'refunded', 'failed'];

    /** Studio simple-books collection mirrored on payment capture —
     *  the office Ledger tab is where the board reads income. */
    private const STUDIO_LEDGER = 'studio_ledger';

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?ReverbBroadcaster $realtime = null,
        private readonly ?WebhooksApi $webhooks = null,
        private readonly ?NodeConfig $config = null,
    ) {}

    /** @return array{status: int, body: mixed} */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor): array
    {
        $isAdminPath = str_starts_with($path, '/api/admin/store');
        $prefix = $isAdminPath ? '/api/admin/store' : '/api/store';
        if (! str_starts_with($path, $prefix)) {
            return $this->error('Not found.', 404);
        }
        $rest = substr($path, strlen($prefix));
        $rest = $rest === '' ? '/' : $rest;

        if ($isAdminPath) {
            return $this->admin($method, $rest, $query, $input, $actor);
        }

        if ($actor === null && ! in_array($rest, ['/catalog', '/auctions', '/group-buys'], true)
            && ! preg_match('#^/(catalog|auctions|group-buys)/\d+$#', $rest)) {
            return $this->error('Authentication required.', 401);
        }

        return match (true) {
            $rest === '/catalog' && $method === 'GET' => $this->catalog($query),
            preg_match('#^/catalog/(\d+)$#', $rest, $m) === 1 && $method === 'GET' => $this->catalogItem((int) $m[1]),
            $rest === '/cart' && $method === 'GET' => $this->cart($query, $actor),
            $rest === '/cart/items' && $method === 'POST' => $this->addToCart($query, $input, $actor),
            preg_match('#^/cart/items/(\d+)$#', $rest, $m) === 1 && $method === 'PATCH' => $this->updateCartItem($query, (int) $m[1], $input, $actor),
            preg_match('#^/cart/items/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->removeCartItem($query, (int) $m[1], $actor),
            $rest === '/checkout' && $method === 'POST' => $this->checkout($query, $input, $actor),
            $rest === '/orders/mine' && $method === 'GET' => $this->myOrders($actor),
            preg_match('#^/orders/(\d+)/pay$#', $rest, $m) === 1 && $method === 'POST' => $this->pay($actor, (int) $m[1], $input),
            preg_match('#^/orders/(\d+)$#', $rest, $m) === 1 && $method === 'GET' => $this->orderDetail($actor, (int) $m[1]),
            $rest === '/terms/mine' && $method === 'GET' => $this->myTerms($actor),
            $rest === '/subscriptions/mine' && $method === 'GET' => $this->mySubscriptions($actor),
            $rest === '/subscriptions' && $method === 'POST' => $this->subscribe($actor, $input),
            preg_match('#^/subscriptions/(\d+)$#', $rest, $m) === 1 && $method === 'DELETE' => $this->unsubscribe($actor, (int) $m[1]),
            $rest === '/group-buys' && $method === 'GET' => $this->ok(['group_buys' => $this->store->groupBuys($query['status'] ?? null)]),
            preg_match('#^/group-buys/(\d+)$#', $rest, $m) === 1 && $method === 'GET' => $this->groupBuyDetail((int) $m[1]),
            preg_match('#^/group-buys/(\d+)/join$#', $rest, $m) === 1 && $method === 'POST' => $this->joinGroupBuy($actor, (int) $m[1], $input),
            $rest === '/auctions' && $method === 'GET' => $this->auctions($query),
            preg_match('#^/auctions/(\d+)/bid$#', $rest, $m) === 1 && $method === 'POST' => $this->bid($actor, (int) $m[1], $input),
            preg_match('#^/auctions/(\d+)$#', $rest, $m) === 1 && $method === 'GET' => $this->auctionDetail((int) $m[1]),
            default => $this->error('Not found.', 404),
        };
    }

    // ------------------------------------------------------------------
    // Storefront
    // ------------------------------------------------------------------

    private function catalog(array $query): array
    {
        $items = $this->store->catalogItems([
            'kind' => $query['kind'] ?? null,
            'vendor_id' => isset($query['vendor_id']) ? (int) $query['vendor_id'] : null,
        ]);

        return $this->ok(['items' => $items]);
    }

    private function catalogItem(int $id): array
    {
        $item = $this->store->findCatalogItem($id);
        if ($item === null || empty($item['active'])) {
            return $this->error('Item not found.', 404);
        }

        return $this->ok(['item' => $item]);
    }

    private function cart(array $query, ?array $actor): array
    {
        [$cart, $lines] = $this->resolveCart($query, $actor);

        return $this->ok(['cart' => $cart, 'items' => $lines, 'subtotal_cents' => array_sum(array_column($lines, 'line_total_cents'))]);
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    private function resolveCart(array $query, ?array $actor): array
    {
        $session = (string) ($query['session'] ?? $actor['user_id'] ?? 'anon');
        $cart = $this->store->cartFor($session, $actor['user_id'] ?? null);
        $items = $this->store->cartItems((int) $cart['id']);

        return [$cart, $items];
    }

    private function addToCart(array $query, array $input, ?array $actor): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $item = null;
        if (isset($input['item_id'])) {
            $item = $this->store->findCatalogItem((int) $input['item_id']);
        } elseif (isset($input['sku'])) {
            $item = $this->store->findCatalogItemBySku((string) $input['sku']);
        }
        if ($item === null || empty($item['active'])) {
            return $this->error('Item not found.', 404);
        }
        $qty = max(1, (int) ($input['qty'] ?? 1));
        if ($item['stock'] !== null && $qty > (int) $item['stock']) {
            return $this->error('Insufficient stock.', 409);
        }
        [$cart] = $this->resolveCart($query, $actor);
        $this->store->addCartItem((int) $cart['id'], (int) $item['id'], $qty, (int) $item['price_cents']);

        return $this->cart($query, $actor);
    }

    private function updateCartItem(array $query, int $rowId, array $input, ?array $actor): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        [, $items] = $this->resolveCart($query, $actor);
        foreach ($items as $line) {
            if ((int) $line['id'] === $rowId) {
                $this->store->setCartItemQty($rowId, (int) ($input['qty'] ?? 0));

                return $this->cart($query, $actor);
            }
        }

        return $this->error('Cart item not found.', 404);
    }

    private function removeCartItem(array $query, int $rowId, ?array $actor): array
    {
        return $this->updateCartItem($query, $rowId, ['qty' => 0], $actor);
    }

    private function checkout(array $query, array $input, ?array $actor): array
    {
        [$cart, $items] = $this->resolveCart($query, $actor);
        $lines = array_map(fn ($l) => ['item_id' => (int) $l['catalog_item_id'], 'qty' => (int) $l['qty']], $items);
        if ($lines === []) {
            return $this->error('Cart is empty.', 422);
        }
        // Rate engine: when tax/shipping rates are configured, the server
        // computes both from the order subtotal + destination. Client-
        // supplied cents are only honored when no rates exist.
        $subtotalCents = 0;
        foreach ($items as $l) {
            $subtotalCents += (int) ($l['unit_price_cents'] ?? 0) * (int) $l['qty'];
        }
        $taxCents = (int) ($input['tax_cents'] ?? 0);
        $shipCents = (int) ($input['shipping_cents'] ?? 0);
        if ($this->store->taxRates() !== [] || $this->store->shippingRates() !== []) {
            $dest = is_array($input['destination'] ?? null) ? $input['destination'] : [];
            $region = isset($dest['region']) ? (string) $dest['region'] : null;
            $method = isset($dest['method']) ? (string) $dest['method'] : null;
            $weightKg = (float) ($dest['weight_kg'] ?? 0);

            $shipRate = $this->store->shippingRateFor($region, $method);
            $shipCents = 0;
            if ($shipRate !== null) {
                $shipCents = (int) $shipRate['base_cents']
                    + (int) round($weightKg * (int) $shipRate['per_kg_cents']);
                if ($shipRate['free_over_cents'] !== null
                    && $subtotalCents >= (int) $shipRate['free_over_cents']) {
                    $shipCents = 0;
                }
            }
            // Tax rates stack: region match + defaults (GST + PST).
            $combinedRate = 0.0;
            foreach ($this->store->taxRatesFor($region) as $taxRate) {
                $combinedRate += (float) $taxRate['rate_percent'];
            }
            $taxCents = (int) round($subtotalCents * $combinedRate / 100);
        }

        // B2B terms: an active customer_terms record is authoritative.
        $uid = $actor['user_id'] ?? null;
        $termsRow = $uid !== null ? $this->store->customerTerms((int) $uid) : null;
        $paymentTerms = $termsRow !== null
            ? (string) $termsRow['terms']
            : (string) ($input['payment_terms'] ?? 'prepaid');
        if (! in_array($paymentTerms, ['prepaid', 'net30', 'net60'], true)) {
            return $this->error('Invalid payment terms.', 422);
        }
        $poNumber = isset($input['po_number']) ? (string) $input['po_number'] : null;
        if ($termsRow !== null && (int) $termsRow['po_required'] === 1 && ($poNumber === null || $poNumber === '')) {
            return $this->error('A PO number is required for this account.', 422);
        }
        // Estimate order total for the credit check (tax/ship applied after).
        $estCents = 0;
        foreach ($items as $l) {
            $estCents += (int) ($l['unit_price_cents'] ?? 0) * (int) $l['qty'];
        }
        $estCents += $taxCents + $shipCents;
        if ($termsRow !== null && $termsRow['credit_limit_cents'] !== null) {
            $exposure = $this->store->customerOpenExposureCents((int) $uid);
            if ($exposure + $estCents > (int) $termsRow['credit_limit_cents']) {
                return $this->error('Order would exceed your credit limit.', 422);
            }
        }

        $orderId = $this->store->createOrder(
            $uid,
            $input['guest_email'] ?? null,
            $lines,
            $paymentTerms,
            $poNumber,
            $taxCents,
            $shipCents,
            $input['meta'] ?? null,
        );
        if ($orderId === 0) {
            return $this->error('No valid items in cart.', 422);
        }
        $this->store->setCartStatus((int) $cart['id'], 'checked_out');
        $this->realtime?->broadcast('store.order.created', ['store.orders.'.$this->channelDomain()], [
            'order_id' => $orderId, 'at' => gmdate('c'),
        ]);
        $this->notifyAdmins('store.order.created', ['order_id' => $orderId]);

        return $this->ok(['order' => $this->store->findOrder($orderId)], 201);
    }

    private function myOrders(?array $actor): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }

        return $this->ok(['orders' => $this->store->orders(['user_id' => (int) $actor['user_id']])]);
    }

    private function orderDetail(?array $actor, int $id): array
    {
        $order = $this->store->findOrder($id);
        if ($order === null) {
            return $this->error('Order not found.', 404);
        }
        $isAdmin = $this->isAdmin($actor);
        $isOwner = $actor !== null && (int) ($order['user_id'] ?? 0) === (int) $actor['user_id'];
        if (! $isAdmin && ! $isOwner) {
            return $this->error('Not your order.', 403);
        }

        return $this->ok(['order' => $order]);
    }

    /** Record a (manual/mock) payment against an order. */
    private function pay(?array $actor, int $orderId, array $input): array
    {
        $order = $this->store->findOrder($orderId);
        if ($order === null) {
            return $this->error('Order not found.', 404);
        }
        $isAdmin = $this->isAdmin($actor);
        $isOwner = $actor !== null && (int) ($order['user_id'] ?? 0) === (int) $actor['user_id'];
        if (! $isAdmin && ! $isOwner) {
            return $this->error('Not your order.', 403);
        }
        $amount = (int) ($input['amount_cents'] ?? $order['total_cents']);
        if ($amount <= 0) {
            return $this->error('amount_cents must be positive.', 422);
        }
        $status = (string) ($input['status'] ?? 'captured');
        if (! in_array($status, self::PAYMENT_STATUSES, true)) {
            return $this->error('Invalid payment status.', 422);
        }
        $pid = $this->store->createPayment($orderId, $amount, [
            'milestone' => $input['milestone'] ?? null,
            'method' => $input['method'] ?? 'manual',
            'status' => $status,
            'payee' => $input['payee'] ?? null,
            'escrow_until' => $input['escrow_until'] ?? null,
            'reference' => $input['reference'] ?? null,
        ]);
        if (in_array($status, ['captured', 'released'], true)) {
            $this->store->updateOrderStatus($orderId, 'paid');
            $this->emitInvoicePaid($orderId, $pid, $amount, $status);
            $this->syncLedgerForPayment($pid, $actor);
        }

        return $this->ok(['payment' => $this->store->findPayment($pid)], 201);
    }

    /**
     * Mirror a captured/released payment into studio_ledger as income
     * so the office Ledger tab reflects store sales without manual
     * entry. Idempotent: slug led-store-pay-{id} + external_ref
     * store-pay-{id}; re-capture updates in place, later refund/failed
     * transitions only move the flag (flagLedgerForPayment).
     */
    private function syncLedgerForPayment(int $paymentId, ?array $actor): void
    {
        $payment = $this->store->findPayment($paymentId);
        if ($payment === null || (int) ($payment['amount_cents'] ?? 0) <= 0) {
            return;
        }
        $orderId = (int) ($payment['order_id'] ?? 0);
        $order = $this->store->findOrder($orderId);
        $buyer = '';
        if ($order !== null) {
            $buyerId = (int) ($order['user_id'] ?? 0);
            if ($buyerId > 0) {
                $buyer = trim((string) ($this->store->findUser($buyerId)['name'] ?? ''));
            }
        }
        $method = trim((string) ($payment['method'] ?? ''));
        $note = 'Store order #'.$orderId.($method !== '' ? ' · '.$method : '')
            .($buyer !== '' ? ' · '.$buyer : '');

        $slug = 'led-store-pay-'.$paymentId;
        $existing = $this->store->find(self::STUDIO_LEDGER, $slug);
        $status = (string) ($payment['status'] ?? '');
        $flag = match ($status) {
            'refunded' => 'refunded',
            'failed' => 'failed',
            default => '',
        };

        $item = [
            'kind' => 'income',
            'category' => 'store',
            'amount_cents' => (int) $payment['amount_cents'],
            'qty' => null,
            'item' => '',
            'unit' => '',
            'note' => mb_substr($note, 0, 500),
            'entry_date' => date('Y-m-d'),
            'flag' => $flag,
            'subscriber' => '',
            'external_ref' => 'store-pay-'.$paymentId,
            'status' => 'private',
        ];
        if ($existing !== null) {
            $item['created_by'] = (int) ($existing->created_by ?? 0);
            $item['created_by_name'] = (string) ($existing->created_by_name ?? '');
            if (isset($existing->created_at)) {
                $item['created_at'] = (string) $existing->created_at;
            }
        } else {
            $item['created_by'] = (int) ($actor['user_id'] ?? 0);
            $item['created_by_name'] = (string) ($actor['name'] ?? 'store');
        }
        $this->store->upsert(self::STUDIO_LEDGER, $item, $slug);
    }

    /** Move the reconciliation flag on a payment's ledger entry when
     *  the payment is refunded or fails after capture. No-op when no
     *  entry exists (payment was never captured). */
    private function flagLedgerForPayment(int $paymentId, string $status): void
    {
        $slug = 'led-store-pay-'.$paymentId;
        $existing = $this->store->find(self::STUDIO_LEDGER, $slug);
        if ($existing === null) {
            return;
        }
        $data = get_object_vars($existing);
        unset($data['status'], $data['position'], $data['updated_at'], $data['created_at']);
        $data['flag'] = $status === 'refunded' ? 'refunded' : 'failed';
        $data['status'] = 'private';
        $this->store->upsert(self::STUDIO_LEDGER, $data, $slug);
    }

    private function emitInvoicePaid(int $orderId, int $paymentId, int $amountCents, string $status): void
    {
        if ($this->webhooks === null) {
            return;
        }
        $this->webhooks->emit('invoice.paid', [
            'order_id' => $orderId,
            'payment_id' => $paymentId,
            'amount_cents' => $amountCents,
            'status' => $status,
        ]);
    }

    private function adminUpsertTaxRate(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        $rate = (float) ($input['rate_percent'] ?? -1);
        if ($name === '' || $rate < 0 || $rate > 100) {
            return $this->error('name and rate_percent (0-100) are required.', 422);
        }
        $id = $this->store->upsertTaxRate(
            $name,
            isset($input['region']) ? (string) $input['region'] : null,
            $rate,
        );

        return $this->ok(['id' => $id], 201);
    }

    private function adminUpsertShippingRate(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            return $this->error('name is required.', 422);
        }
        $id = $this->store->upsertShippingRate(
            $name,
            isset($input['region']) ? (string) $input['region'] : null,
            isset($input['method']) ? (string) $input['method'] : null,
            max(0, (int) ($input['base_cents'] ?? 0)),
            max(0, (int) ($input['per_kg_cents'] ?? 0)),
            isset($input['free_over_cents']) ? max(0, (int) $input['free_over_cents']) : null,
        );

        return $this->ok(['id' => $id], 201);
    }

    private function myTerms(?array $actor): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $terms = $this->store->customerTerms((int) $actor['user_id']);

        return $this->ok(['terms' => $terms]);
    }

    private function adminUpsertTerms(array $input): array
    {
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $terms = (string) ($input['terms'] ?? 'prepaid');
        if ($email === '' || ! in_array($terms, ['prepaid', 'net30', 'net60'], true)) {
            return $this->error('email and valid terms (prepaid|net30|net60) are required.', 422);
        }
        $user = $this->store->findUserByEmail($email);
        if ($user === null) {
            return $this->error('User not found.', 404);
        }
        $limit = isset($input['credit_limit_cents']) ? max(0, (int) $input['credit_limit_cents']) : null;
        $this->store->upsertCustomerTerms(
            (int) $user['id'], $terms, $limit, (bool) ($input['po_required'] ?? false)
        );

        return $this->ok(['terms' => $this->store->customerTerms((int) $user['id'])], 201);
    }

    private function mySubscriptions(?array $actor): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }

        return $this->ok(['subscriptions' => $this->store->subscriptionsFor((int) $actor['user_id'])]);
    }

    private function subscribe(?array $actor, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $itemId = (int) ($input['catalog_item_id'] ?? 0);
        $item = $this->store->findCatalogItem($itemId);
        if ($item === null || ($item['kind'] ?? '') !== 'subscription') {
            return $this->error('Not a subscription item.', 404);
        }
        $months = max(1, (int) ($input['months'] ?? 1));
        $periodEnd = gmdate('Y-m-d', strtotime("+{$months} months"));
        $id = $this->store->upsertSubscription((int) $actor['user_id'], $itemId, $periodEnd);

        return $this->ok(['subscription' => $this->store->findSubscription($id)], 201);
    }

    private function unsubscribe(?array $actor, int $id): array
    {
        $sub = $this->store->findSubscription($id);
        if ($sub === null) {
            return $this->error('Subscription not found.', 404);
        }
        $isAdmin = $this->isAdmin($actor);
        $isOwner = $actor !== null && (int) $sub['user_id'] === (int) $actor['user_id'];
        if (! $isAdmin && ! $isOwner) {
            return $this->error('Not your subscription.', 403);
        }
        $this->store->cancelSubscription($id);

        return $this->ok(['cancelled' => $id]);
    }

    private function groupBuyDetail(int $id): array
    {
        $gb = $this->store->findGroupBuy($id);
        if ($gb === null) {
            return $this->error('Group buy not found.', 404);
        }

        return $this->ok(['group_buy' => $gb]);
    }

    private function joinGroupBuy(?array $actor, int $id, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $qty = max(1, (int) ($input['qty'] ?? 1));
        $result = $this->store->joinGroupBuy($id, (int) $actor['user_id'], $qty);
        if (isset($result['error'])) {
            return $this->error($result['error'], $result['status']);
        }
        $gb = $result['group_buy'];
        $this->realtime?->broadcast('store.groupbuy.updated', ['store.groupbuys.'.$this->channelDomain()], [
            'group_buy_id' => $id, 'status' => $gb['status'], 'committed_qty' => $gb['committed_qty'],
        ]);

        return $this->ok(['group_buy' => $gb]);
    }

    private function auctions(array $query): array
    {
        $list = $this->store->auctions(['status' => $query['status'] ?? null]);
        foreach ($list as &$a) {
            $a['high_bid'] = $this->store->auctionBids((int) $a['id'])[0]['amount_cents'] ?? null;
        }

        return $this->ok(['auctions' => $list]);
    }

    private function auctionDetail(int $id): array
    {
        $auction = $this->store->findAuction($id);
        if ($auction === null) {
            return $this->error('Auction not found.', 404);
        }

        return $this->ok(['auction' => $auction]);
    }

    private function bid(?array $actor, int $auctionId, array $input): array
    {
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $amount = (int) ($input['amount_cents'] ?? 0);
        $result = $this->store->placeAuctionBid(
            $auctionId, $amount,
            $actor['user_id'] ?? null,
            $actor['name'] ?? null
        );
        if (! ($result['ok'] ?? false)) {
            return $this->error((string) ($result['error'] ?? 'Bid rejected.'), 409);
        }
        $this->realtime?->broadcast('store.auction.bid', ['store.auctions.'.$auctionId.'.'.$this->channelDomain()], [
            'auction_id' => $auctionId, 'bid_id' => $result['bid_id'],
            'amount_cents' => $amount, 'ends_at' => $result['ends_at'], 'at' => gmdate('c'),
        ]);

        return $this->ok(['bid_id' => $result['bid_id'], 'ends_at' => $result['ends_at']], 201);
    }

    // ------------------------------------------------------------------
    // Admin
    // ------------------------------------------------------------------

    private function admin(string $method, string $rest, array $query, array $input, ?array $actor): array
    {
        if (! $this->isAdmin($actor)) {
            return $this->error('Admin role required.', 403);
        }

        return match (true) {
            $rest === '/catalog' && $method === 'POST' => $this->adminUpsertItem($input),
            $rest === '/price-books' && $method === 'POST' => $this->adminUpsertPriceBook($input),
            $rest === '/orders' && $method === 'GET' => $this->ok(['orders' => $this->store->orders($query)]),
            preg_match('#^/orders/(\d+)/status$#', $rest, $m) === 1 && $method === 'PUT' => $this->adminOrderStatus((int) $m[1], $input),
            $rest === '/payments' && $method === 'GET' => $this->ok(['payments' => $this->store->payments($query)]),
            preg_match('#^/payments/(\d+)/status$#', $rest, $m) === 1 && $method === 'PUT' => $this->adminPaymentStatus((int) $m[1], $input, $actor),
            $rest === '/payouts' && $method === 'GET' => $this->ok(['payouts' => $this->store->payouts($query['payee'] ?? null)]),
            preg_match('#^/payouts/(\d+)/paid$#', $rest, $m) === 1 && $method === 'PUT' => $this->adminPayoutPaid((int) $m[1]),
            $rest === '/terms' && $method === 'GET' => $this->ok(['terms' => $this->store->customerTermsAll()]),
            $rest === '/terms' && $method === 'POST' => $this->adminUpsertTerms($input),
            $rest === '/tax-rates' && $method === 'GET' => $this->ok(['tax_rates' => $this->store->taxRates()]),
            $rest === '/tax-rates' && $method === 'POST' => $this->adminUpsertTaxRate($input),
            $rest === '/shipping-rates' && $method === 'GET' => $this->ok(['shipping_rates' => $this->store->shippingRates()]),
            $rest === '/shipping-rates' && $method === 'POST' => $this->adminUpsertShippingRate($input),
            $rest === '/group-buys' && $method === 'GET' => $this->ok(['group_buys' => $this->store->groupBuys($query['status'] ?? null)]),
            $rest === '/group-buys' && $method === 'POST' => $this->adminUpsertGroupBuy($input),
            preg_match('#^/group-buys/(\d+)/status$#', $rest, $m) === 1 && $method === 'PUT' => $this->adminGroupBuyStatus((int) $m[1], $input),
            $rest === '/auctions' && $method === 'POST' => $this->adminUpsertAuction($input),
            preg_match('#^/auctions/(\d+)/close$#', $rest, $m) === 1 && $method === 'POST' => $this->adminCloseAuction((int) $m[1]),
            default => $this->error('Not found.', 404),
        };
    }

    private function adminUpsertItem(array $input): array
    {
        if (($input['sku'] ?? '') === '' || ($input['name'] ?? '') === '') {
            return $this->error('sku and name are required.', 422);
        }
        $id = $this->store->upsertCatalogItem($input);

        return $this->ok(['id' => $id], 201);
    }

    private function adminUpsertPriceBook(array $input): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            return $this->error('name is required.', 422);
        }
        $id = $this->store->upsertPriceBook($name, $input['rules'] ?? null);

        return $this->ok(['id' => $id], 201);
    }

    private function adminOrderStatus(int $id, array $input): array
    {
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, self::ORDER_STATUSES, true)) {
            return $this->error('Invalid status.', 422);
        }
        $this->store->updateOrderStatus($id, $status);

        return $this->ok(['id' => $id, 'status' => $status]);
    }

    private function adminPaymentStatus(int $id, array $input, ?array $actor): array
    {
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, self::PAYMENT_STATUSES, true)) {
            return $this->error('Invalid status.', 422);
        }
        if (! $this->store->setPaymentStatus($id, $status)) {
            return $this->error('Payment not found.', 404);
        }
        if (in_array($status, ['captured', 'released'], true)) {
            $payment = $this->store->findPayment($id);
            if ($payment !== null) {
                $this->store->updateOrderStatus((int) $payment['order_id'], 'paid');
                $this->emitInvoicePaid((int) $payment['order_id'], $id, (int) $payment['amount_cents'], $status);
                $this->syncLedgerForPayment($id, $actor);
            }
        } elseif (in_array($status, ['refunded', 'failed'], true)) {
            $this->flagLedgerForPayment($id, $status);
        }

        return $this->ok(['id' => $id, 'status' => $status]);
    }

    private function adminPayoutPaid(int $id): array
    {
        $this->store->markPayoutPaid($id);

        return $this->ok(['id' => $id, 'status' => 'paid']);
    }

    private function adminUpsertGroupBuy(array $input): array
    {
        $itemId = (int) ($input['catalog_item_id'] ?? 0);
        $title = trim((string) ($input['title'] ?? ''));
        $target = (int) ($input['target_qty'] ?? 0);
        $price = (int) ($input['price_cents'] ?? -1);
        if ($itemId <= 0 || $title === '' || $target <= 0 || $price < 0) {
            return $this->error('catalog_item_id, title, target_qty, price_cents are required.', 422);
        }
        $id = $this->store->createGroupBuy(
            $itemId, $title, $target, $price,
            isset($input['deadline']) ? (string) $input['deadline'] : null,
            null
        );

        return $this->ok(['id' => $id], 201);
    }

    private function adminGroupBuyStatus(int $id, array $input): array
    {
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, ['open', 'filled', 'cancelled', 'expired'], true)) {
            return $this->error('Invalid status.', 422);
        }
        if ($this->store->findGroupBuy($id) === null) {
            return $this->error('Group buy not found.', 404);
        }
        $this->store->setGroupBuyStatus($id, $status);

        return $this->ok(['id' => $id, 'status' => $status]);
    }

    private function adminUpsertAuction(array $input): array
    {
        foreach (['catalog_item_id', 'title', 'starts_at', 'ends_at'] as $f) {
            if (! isset($input[$f])) {
                return $this->error("{$f} is required.", 422);
            }
        }
        $id = $this->store->upsertAuction($input);

        return $this->ok(['id' => $id], 201);
    }

    private function adminCloseAuction(int $id): array
    {
        $result = $this->store->closeAuction($id);
        if (! ($result['ok'] ?? false)) {
            return $this->error((string) ($result['error'] ?? 'Close failed.'), 409);
        }

        return $this->ok(['auction' => $this->store->findAuction($id)]);
    }

    /** Channel domain suffix — matches the node's site domain so
     *  fan-out Reverb endpoints can't cross-deliver between nodes. */
    private function channelDomain(): string
    {
        return (string) ($this->config?->defaultSite ?? 'local');
    }
}
