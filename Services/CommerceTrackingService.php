<?php

namespace Burrow\Addons\Burrow\Services;

class CommerceTrackingService
{
    /** @var array<string,bool> */
    private array $ordersWithRemovalInFlight = [];

    public function handleAddToCartEnd(mixed $item = null): void
    {
        if (!$this->isFunnelEnabled()) {
            return;
        }
        $cart = $this->cart();
        if ($cart === null) {
            return;
        }
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (!Addon::canDispatch($runtimeState)) {
            return;
        }

        $itemData = is_array($item) ? $item : (is_object($item) ? (array) $item : []);
        $productId = (string) ($itemData['product_id'] ?? $itemData['entry_id'] ?? $itemData['id'] ?? '');
        $envelope = Addon::api()->buildEcommerceCartItemAddedEvent($runtimeState, [
            'productId' => $productId,
            'productName' => (string) ($itemData['title'] ?? $itemData['product_name'] ?? 'Item'),
            'variantName' => (string) ($itemData['title'] ?? 'Item'),
            'quantity' => (float) ($itemData['quantity'] ?? $itemData['qty'] ?? 1),
            'unitPrice' => (float) ($itemData['price'] ?? 0),
            'lineTotal' => (float) ($itemData['subtotal'] ?? $itemData['price'] ?? 0),
            'currency' => $this->currency($cart),
            'cartTotal' => (float) ($cart->total() ?? 0),
            'cartItemCount' => count((array) ($cart->items() ?? [])),
            'timestamp' => gmdate('c'),
            'tags' => ['provider' => 'cartthrob'],
        ]);
        if ($envelope !== []) {
            $this->publishAndTrack($envelope, $runtimeState, ['type' => 'cart_added', 'productId' => $productId]);
        }
    }

    public function handleDeleteFromCartEnd(): void
    {
        if (!$this->isFunnelEnabled()) {
            return;
        }
        $cart = $this->cart();
        if ($cart === null) {
            return;
        }
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (!Addon::canDispatch($runtimeState)) {
            return;
        }

        $envelope = Addon::api()->buildEcommerceCartItemRemovedEvent($runtimeState, [
            'productId' => 'unknown',
            'productName' => 'Item',
            'variantName' => 'Item',
            'quantity' => 1,
            'unitPrice' => 0,
            'lineTotal' => 0,
            'currency' => $this->currency($cart),
            'cartTotal' => (float) ($cart->total() ?? 0),
            'cartItemCount' => count((array) ($cart->items() ?? [])),
            'timestamp' => gmdate('c'),
            'tags' => ['provider' => 'cartthrob'],
        ]);
        if ($envelope !== []) {
            $this->publishAndTrack($envelope, $runtimeState, ['type' => 'cart_removed']);
        }
    }

    public function handleCheckoutActionStart(): void
    {
        if (!$this->isFunnelEnabled()) {
            return;
        }
        $cart = $this->cart();
        if ($cart === null) {
            return;
        }
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (!Addon::canDispatch($runtimeState)) {
            return;
        }

        $envelope = Addon::api()->buildEcommerceCheckoutStartedEvent($runtimeState, [
            'cartTotal' => (float) ($cart->total() ?? 0),
            'cartItemCount' => count((array) ($cart->items() ?? [])),
            'currency' => $this->currency($cart),
            'timestamp' => gmdate('c'),
            'tags' => ['provider' => 'cartthrob'],
        ]);
        if ($envelope !== []) {
            $this->publishAndTrack($envelope, $runtimeState, ['type' => 'checkout_started']);
        }
    }

    public function handleSaveCustomerInfoEnd(): void
    {
        // No PII emitted; hook reserved for future funnel enrichment.
    }

    public function handleOnAuthorize(): void
    {
        $this->handleCompletedOrderFromCart();
    }

    public function handleOrderCreated(mixed $order = null, mixed $cartmeta = null): void
    {
        $this->handleCompletedOrder($order);
    }

    public function handleOnDecline(): void
    {
        $this->handlePaymentFailed('declined');
    }

    public function handleOnFail(): void
    {
        $this->handlePaymentFailed('failed');
    }

    public function handlePostRefundAttempt(mixed $result = null, mixed $transactionId = null, mixed $amount = null): void
    {
        if (!$this->isCommerceEnabled()) {
            return;
        }
        $success = is_bool($result) ? $result : (is_array($result) ? !empty($result['success']) : false);
        if (!$success) {
            return;
        }

        $cart = $this->cart();
        $orderId = $this->extractOrderId($cart?->order() ?? []);
        if ($orderId === '') {
            return;
        }

        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (!Addon::canDispatch($runtimeState)) {
            return;
        }

        $envelope = Addon::api()->buildEcommerceOrderLifecycleEvent($runtimeState, [
            'lifecycleState' => 'refunded',
            'orderId' => $orderId,
            'orderTotal' => (float) $amount,
            'currency' => $this->currency($cart),
            'timestamp' => gmdate('c'),
            'externalEntityId' => 'ee_order_' . $orderId,
            'tags' => ['provider' => 'cartthrob'],
        ]);
        if ($envelope !== []) {
            $this->publishAndTrack($envelope, $runtimeState, ['type' => 'refunded', 'orderId' => $orderId]);
        }
    }

    private function handleCompletedOrderFromCart(): void
    {
        $cart = $this->cart();
        if ($cart === null) {
            return;
        }
        $this->handleCompletedOrder($cart->order());
    }

    private function handleCompletedOrder(mixed $order): void
    {
        if (!$this->isCommerceEnabled()) {
            return;
        }
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (!Addon::canDispatch($runtimeState)) {
            return;
        }

        $orderData = is_array($order) ? $order : (is_object($order) ? (array) $order : []);
        $orderId = $this->extractOrderId($orderData);
        if ($orderId === '') {
            return;
        }

        $items = $this->extractLineItems($orderData);
        $submittedAt = gmdate('c');
        $currency = (string) ($orderData['currency_code'] ?? $orderData['currency'] ?? 'USD');
        $customerToken = $this->customerToken($orderData);
        $tags = [
            'provider' => 'cartthrob',
            'currency' => $currency,
        ];
        if ($customerToken !== '') {
            $tags['customerToken'] = $customerToken;
        }
        if (!empty($orderData['is_guest_order'])) {
            $tags['isGuest'] = 'true';
        }

        $events = Addon::api()->buildEcommerceOrderAndItemEvents($runtimeState, [
            'orderId' => $orderId,
            'orderTotal' => (float) ($orderData['order_total'] ?? $orderData['total'] ?? 0),
            'currency' => $currency,
            'itemCount' => count($items),
            'submittedAt' => $submittedAt,
            'timestamp' => $submittedAt,
            'subtotal' => (float) ($orderData['subtotal'] ?? 0),
            'tax' => (float) ($orderData['tax'] ?? 0),
            'shippingTotal' => (float) ($orderData['shipping'] ?? 0),
            'externalEntityId' => 'ee_order_' . $orderId,
            'tags' => $tags,
            'items' => $items,
        ]);

        foreach ($events as $event) {
            if ($event === []) {
                continue;
            }
            $event['_burrowSiteId'] = Addon::currentSiteId();
            $event['_burrowProjectId'] = (string) ($runtimeState['projectId'] ?? '');
            $this->publishAndTrack($event, $runtimeState, ['type' => 'order', 'orderId' => $orderId]);
        }

        $this->maybeEmitCartRecovered($runtimeState, $orderId, $orderData, $currency);
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $orderData
     */
    private function maybeEmitCartRecovered(array $runtimeState, string $orderId, array $orderData, string $currency): void
    {
        if (!$this->isFunnelEnabled()) {
            return;
        }

        $settings = (array) ($runtimeState['integrationSettings']['cartthrob'] ?? []);
        $emitted = array_map('strval', (array) ($settings['abandonedEmittedKeys'] ?? []));
        $cartId = (string) ($orderData['cart_id'] ?? $orderData['session_id'] ?? '');
        if ($cartId === '') {
            return;
        }

        $abandonedKey = 'abandoned_cart_' . $cartId;
        $checkoutKey = 'abandoned_checkout_' . $cartId;
        if (!in_array($abandonedKey, $emitted, true) && !in_array($checkoutKey, $emitted, true)) {
            return;
        }

        $envelope = Addon::api()->buildEcommerceCartRecoveredEvent($runtimeState, [
            'orderId' => $orderId,
            'orderTotal' => (float) ($orderData['order_total'] ?? $orderData['total'] ?? 0),
            'originalCartTotal' => (float) ($orderData['order_total'] ?? $orderData['total'] ?? 0),
            'currency' => $currency,
            'minutesSinceAbandonment' => 0,
            'timestamp' => gmdate('c'),
            'tags' => [
                'provider' => 'cartthrob',
                'currency' => $currency,
                'customerToken' => $this->customerToken($orderData),
            ],
        ]);
        if ($envelope !== []) {
            $envelope['_burrowSiteId'] = Addon::currentSiteId();
            $envelope['_burrowProjectId'] = (string) ($runtimeState['projectId'] ?? '');
            $this->publishAndTrack($envelope, $runtimeState, ['type' => 'cart_recovered', 'orderId' => $orderId]);
        }
    }

    private function handlePaymentFailed(string $reason): void
    {
        if (!$this->isCommerceEnabled()) {
            return;
        }
        $cart = $this->cart();
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (!Addon::canDispatch($runtimeState)) {
            return;
        }

        $envelope = Addon::api()->buildEcommercePaymentFailedEvent($runtimeState, [
            'orderId' => $this->extractOrderId($cart?->order() ?? []),
            'cartTotal' => (float) ($cart?->total() ?? 0),
            'currency' => $this->currency($cart),
            'failureReason' => $reason,
            'timestamp' => gmdate('c'),
            'tags' => ['provider' => 'cartthrob'],
        ]);
        if ($envelope !== []) {
            $this->publishAndTrack($envelope, $runtimeState, ['type' => 'payment_failed', 'reason' => $reason]);
        }
    }

    /**
     * @param array<string,mixed> $orderData
     * @return array<int,array<string,mixed>>
     */
    private function extractLineItems(array $orderData): array
    {
        $items = [];
        $rawItems = $orderData['items'] ?? $orderData['order_items'] ?? [];
        if (!is_array($rawItems)) {
            return $items;
        }
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'productId' => (string) ($item['product_id'] ?? $item['entry_id'] ?? $item['id'] ?? ''),
                'productName' => (string) ($item['title'] ?? $item['product_name'] ?? 'Item'),
                'quantity' => (float) ($item['quantity'] ?? $item['qty'] ?? 1),
                'unitPrice' => (float) ($item['price'] ?? 0),
                'lineTotal' => (float) ($item['subtotal'] ?? $item['price'] ?? 0),
            ];
        }

        return $items;
    }

    /**
     * @param array<string,mixed> $orderData
     */
    private function extractOrderId(array $orderData): string
    {
        foreach (['order_id', 'id', 'order_number'] as $key) {
            if (!empty($orderData[$key])) {
                return (string) $orderData[$key];
            }
        }

        return '';
    }

    /**
     * @param array<string,mixed> $orderData
     */
    private function customerToken(array $orderData): string
    {
        if (!empty($orderData['member_id'])) {
            return 'ee_cust_' . (string) $orderData['member_id'];
        }

        $email = strtolower(trim((string) ($orderData['email_address'] ?? $orderData['email'] ?? $orderData['billing_email'] ?? '')));
        if ($email !== '') {
            return 'ee_guest_' . substr(hash('sha256', $email), 0, 12);
        }

        if (!empty($orderData['is_guest_order'])) {
            return 'ee_guest_' . substr(hash('sha256', (string) ($orderData['order_id'] ?? uniqid('', true))), 0, 12);
        }

        return '';
    }

    private function isCommerceEnabled(): bool
    {
        $state = Addon::state()->getState();

        return Addon::integrations()->isCartthrobTrackingEnabled($state);
    }

    private function isFunnelEnabled(): bool
    {
        if (!$this->isCommerceEnabled()) {
            return false;
        }
        $settings = (array) (Addon::state()->getState()['integrationSettings']['cartthrob'] ?? []);

        return !empty($settings['ecommerceFunnel']);
    }

    /**
     * Emit fulfilled / refunded / cancelled when an orders-channel entry status changes.
     *
     * @param object $entry
     * @param array<string,mixed> $values
     * @param mixed $modified
     */
    public function handleOrderEntryStatusChange(object $entry, array $values = [], mixed $modified = null): void
    {
        if (!$this->isCommerceEnabled()) {
            return;
        }

        $ordersChannelId = $this->ordersChannelId();
        $channelId = (int) ($entry->channel_id ?? $values['channel_id'] ?? 0);
        if ($ordersChannelId <= 0 || $channelId !== $ordersChannelId) {
            return;
        }

        $newStatus = trim((string) ($entry->status ?? $values['status'] ?? ''));
        if ($newStatus === '') {
            return;
        }

        // Only react when status actually changed (avoid noise on unrelated entry saves).
        if (is_array($modified) && !array_key_exists('status', $modified)) {
            return;
        }

        $lifecycleState = $this->resolveLifecycleStateFromStatus($newStatus);
        if ($lifecycleState === null) {
            return;
        }

        $orderId = (string) ($entry->entry_id ?? $values['entry_id'] ?? '');
        if ($orderId === '') {
            return;
        }

        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        $runtimeState['integrationSettings'] = (array) (Addon::state()->getState()['integrationSettings'] ?? []);
        if (!Addon::canDispatch($runtimeState)) {
            return;
        }

        $envelope = Addon::api()->buildEcommerceOrderLifecycleEvent($runtimeState, [
            'lifecycleState' => $lifecycleState,
            'orderId' => $orderId,
            'orderTotal' => (float) ($values['order_total'] ?? $values['total'] ?? 0),
            'currency' => 'USD',
            'timestamp' => gmdate('c'),
            'externalEntityId' => 'ee_order_' . $orderId,
            'externalEventId' => 'ee_order_' . $orderId . '_' . $lifecycleState,
            'tags' => ['provider' => 'cartthrob'],
        ]);
        if ($envelope !== []) {
            $this->publishAndTrack($envelope, $runtimeState, [
                'type' => 'lifecycle_' . $lifecycleState,
                'orderId' => $orderId,
                'status' => $newStatus,
            ]);
        }
    }

    private function ordersChannelId(): int
    {
        if (!ee()->db->table_exists('cartthrob_settings')) {
            return 0;
        }
        $row = ee()->db
            ->select('value')
            ->where('`key`', 'orders_channel')
            ->limit(1)
            ->get('cartthrob_settings')
            ->row_array();

        return (int) ($row['value'] ?? 0);
    }

    private function resolveLifecycleStateFromStatus(string $status): ?string
    {
        $settings = (array) (Addon::state()->getState()['integrationSettings']['cartthrob'] ?? []);
        $map = is_array($settings['orderStatusMap'] ?? null) ? $settings['orderStatusMap'] : [];
        $needle = strtolower(trim($status));
        foreach (['fulfilled', 'refunded', 'cancelled'] as $lifecycleState) {
            $handles = is_array($map[$lifecycleState] ?? null) ? $map[$lifecycleState] : [];
            foreach ($handles as $handle) {
                if (strtolower(trim((string) $handle)) === $needle) {
                    return $lifecycleState;
                }
            }
        }

        return null;
    }

    private function cart(): ?object
    {
        try {
            if (isset(ee()->cartthrob) && isset(ee()->cartthrob->cart)) {
                return ee()->cartthrob->cart;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function currency(?object $cart): string
    {
        try {
            if ($cart !== null && method_exists($cart, 'currency_code')) {
                $code = (string) $cart->currency_code();
                if ($code !== '') {
                    return $code;
                }
            }
        } catch (\Throwable) {
        }

        return 'USD';
    }

    /**
     * @param array<string,mixed> $eventEnvelope
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $identity
     */
    private function publishAndTrack(array $eventEnvelope, array $runtimeState, array $identity): void
    {
        $eventKey = 'rt_' . hash('sha256', json_encode([
            'provider' => 'cartthrob',
            'event' => $eventEnvelope['event'] ?? '',
            'timestamp' => $eventEnvelope['timestamp'] ?? '',
            'identity' => $identity,
        ], JSON_THROW_ON_ERROR));

        if (Addon::queue()->wasSent($eventKey)) {
            return;
        }

        $result = Addon::api()->publishEvents(
            Addon::baseUrl($runtimeState),
            Addon::apiKey($runtimeState),
            $runtimeState,
            [$eventEnvelope]
        );
        $channel = trim((string) ($eventEnvelope['channel'] ?? ''));
        $eventName = trim((string) ($eventEnvelope['event'] ?? ''));
        if ($result['ok']) {
            Addon::queue()->markSent($eventKey, $eventEnvelope, $channel, $eventName);

            return;
        }

        Addon::queue()->markFailed(
            $eventKey,
            $eventEnvelope,
            trim((string) ($result['error'] ?? 'Realtime publish failed.')),
            $channel,
            $eventName
        );
    }
}
