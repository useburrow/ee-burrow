<?php

namespace Burrow\Addons\Burrow\Queue\Jobs;

use Burrow\Addons\Burrow\Services\Addon;

class DetectAbandonedCartsJob
{
    /**
     * @param mixed $job
     * @param string|array<string,mixed> $payload
     */
    public function fire($job, string|array $payload = []): bool
    {
        $this->detectAndPublish();
        $this->deleteJob($job);

        return true;
    }

    public function handle(): void
    {
        $this->detectAndPublish();
    }

    private function detectAndPublish(): void
    {
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        $installState = Addon::state()->getState();
        $settings = (array) ($installState['integrationSettings']['cartthrob'] ?? []);
        if (
            !Addon::integrations()->isCartthrobTrackingEnabled($installState)
            || empty($settings['ecommerceFunnel'])
            || !Addon::canDispatch($runtimeState)
        ) {
            return;
        }

        $cartThreshold = max(30, (int) ($settings['cartAbandonmentThresholdMinutes'] ?? 120));
        $checkoutThreshold = max(30, (int) ($settings['checkoutAbandonmentThresholdMinutes'] ?? 60));
        $now = time();
        $emitted = $this->loadEmittedKeys($runtimeState);

        if (!ee()->db->table_exists('cartthrob_cart') || !ee()->db->table_exists('cartthrob_sessions')) {
            $this->touchLastRun($runtimeState);

            return;
        }

        $query = ee()->db
            ->select('c.id AS cart_id, c.cart, c.timestamp, s.member_id, s.expires')
            ->from('cartthrob_cart c')
            ->join('cartthrob_sessions s', 's.cart_id = c.id', 'inner')
            ->where('c.timestamp <', $now - ($cartThreshold * 60))
            ->limit(50)
            ->get();

        foreach ($query->result_array() as $row) {
            $cartId = (string) ($row['cart_id'] ?? '');
            if ($cartId === '') {
                continue;
            }

            $parsed = $this->parseCartPayload((string) ($row['cart'] ?? ''));
            $itemCount = (int) ($parsed['itemCount'] ?? 0);
            if ($itemCount < 1) {
                continue;
            }

            $externalEntityId = 'ee_cart_' . $cartId;
            $minutesIdle = (int) max(0, floor(($now - (int) ($row['timestamp'] ?? $now)) / 60));
            $checkoutStartedAt = (int) ($parsed['checkoutStartedAt'] ?? 0);
            $currency = (string) ($parsed['currency'] ?? 'USD');
            $cartTotal = (float) ($parsed['cartTotal'] ?? 0);
            $customerToken = $this->customerToken((int) ($row['member_id'] ?? 0));

            if ($checkoutStartedAt > 0 && ($now - $checkoutStartedAt) >= ($checkoutThreshold * 60)) {
                $eventKey = 'abandoned_checkout_' . $cartId;
                if (!isset($emitted[$eventKey])) {
                    $envelope = Addon::api()->buildEcommerceCheckoutAbandonedEvent($runtimeState, [
                        'cartTotal' => $cartTotal,
                        'cartItemCount' => $itemCount,
                        'currency' => $currency,
                        'minutesSinceCheckout' => (int) max(0, floor(($now - $checkoutStartedAt) / 60)),
                        'externalEntityId' => $externalEntityId,
                        'timestamp' => gmdate('c'),
                        'tags' => array_filter([
                            'provider' => 'cartthrob',
                            'currency' => $currency,
                            'customerToken' => $customerToken,
                        ]),
                    ]);
                    $this->publishLifecycle($envelope, $runtimeState, $eventKey, $emitted);
                }
                continue;
            }

            $eventKey = 'abandoned_cart_' . $cartId;
            if (isset($emitted[$eventKey])) {
                continue;
            }

            $envelope = Addon::api()->buildEcommerceCartAbandonedEvent($runtimeState, [
                'cartTotal' => $cartTotal,
                'cartItemCount' => $itemCount,
                'currency' => $currency,
                'minutesSinceLastActivity' => $minutesIdle,
                'externalEntityId' => $externalEntityId,
                'timestamp' => gmdate('c'),
                'tags' => array_filter([
                    'provider' => 'cartthrob',
                    'currency' => $currency,
                    'customerToken' => $customerToken,
                ]),
            ]);
            $this->publishLifecycle($envelope, $runtimeState, $eventKey, $emitted);
        }

        $this->saveEmittedKeys($runtimeState, $emitted);
        $this->touchLastRun($runtimeState);
    }

    /**
     * @param array<string,mixed> $envelope
     * @param array<string,mixed> $runtimeState
     * @param array<string,bool> $emitted
     */
    private function publishLifecycle(array $envelope, array $runtimeState, string $eventKey, array &$emitted): void
    {
        if ($envelope === []) {
            return;
        }

        $envelope['_burrowSiteId'] = Addon::currentSiteId();
        $envelope['_burrowProjectId'] = (string) ($runtimeState['projectId'] ?? '');
        $dedupe = 'rt_' . hash('sha256', $eventKey);
        if (Addon::queue()->wasSent($dedupe)) {
            $emitted[$eventKey] = true;

            return;
        }

        $channel = trim((string) ($envelope['channel'] ?? 'ecommerce'));
        $eventName = trim((string) ($envelope['event'] ?? ''));
        $result = Addon::api()->publishEvents(
            Addon::baseUrl($runtimeState),
            Addon::apiKey($runtimeState),
            $runtimeState,
            [$envelope]
        );
        if (!empty($result['ok'])) {
            Addon::queue()->markSent($dedupe, $envelope, $channel, $eventName);
        } else {
            Addon::queue()->markFailed(
                $dedupe,
                $envelope,
                (string) ($result['error'] ?? 'publish failed'),
                $channel,
                $eventName,
                true
            );
        }
        $emitted[$eventKey] = true;
    }

    /**
     * @return array{itemCount:int,cartTotal:float,currency:string,checkoutStartedAt:int}
     */
    private function parseCartPayload(string $raw): array
    {
        $defaults = [
            'itemCount' => 0,
            'cartTotal' => 0.0,
            'currency' => 'USD',
            'checkoutStartedAt' => 0,
        ];
        if ($raw === '') {
            return $defaults;
        }

        $decoded = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($decoded)) {
            $json = json_decode($raw, true);
            $decoded = is_array($json) ? $json : [];
        }

        $items = $decoded['items'] ?? $decoded['cart_items'] ?? [];
        $itemCount = is_array($items) ? count($items) : 0;
        $checkoutStartedAt = 0;
        if (!empty($decoded['checkout_started_at'])) {
            $checkoutStartedAt = (int) $decoded['checkout_started_at'];
        } elseif (!empty($decoded['customer_info']) && is_array($decoded['customer_info'])) {
            // Presence of customer info is a weak signal checkout started.
            $checkoutStartedAt = (int) ($decoded['timestamp'] ?? 0);
        }

        return [
            'itemCount' => $itemCount,
            'cartTotal' => (float) ($decoded['total'] ?? $decoded['cart_total'] ?? 0),
            'currency' => (string) ($decoded['currency_code'] ?? $decoded['currency'] ?? 'USD'),
            'checkoutStartedAt' => $checkoutStartedAt,
        ];
    }

    private function customerToken(int $memberId): string
    {
        return $memberId > 0 ? 'ee_cust_' . $memberId : '';
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @return array<string,bool>
     */
    private function loadEmittedKeys(array $runtimeState): array
    {
        $settings = (array) ($runtimeState['integrationSettings']['cartthrob'] ?? []);
        $keys = (array) ($settings['abandonedEmittedKeys'] ?? []);
        $out = [];
        foreach ($keys as $key => $value) {
            if (is_int($key)) {
                $out[(string) $value] = true;
            } else {
                $out[(string) $key] = true;
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,bool> $emitted
     */
    private function saveEmittedKeys(array $runtimeState, array $emitted): void
    {
        $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null) ? $runtimeState['integrationSettings'] : [];
        $cartthrob = is_array($integrationSettings['cartthrob'] ?? null) ? $integrationSettings['cartthrob'] : [];
        // Cap stored keys to avoid unbounded growth.
        $cartthrob['abandonedEmittedKeys'] = array_slice(array_keys($emitted), -500);
        $integrationSettings['cartthrob'] = $cartthrob;
        Addon::state()->saveSiteState(Addon::currentSiteId(), ['integrationSettings' => $integrationSettings]);
    }

    /**
     * @param array<string,mixed> $runtimeState
     */
    private function touchLastRun(array $runtimeState): void
    {
        $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null) ? $runtimeState['integrationSettings'] : [];
        $systemJobs = is_array($integrationSettings['systemJobs'] ?? null) ? $integrationSettings['systemJobs'] : [];
        $systemJobs['abandonedCartLastRunAt'] = gmdate('c');
        $integrationSettings['systemJobs'] = $systemJobs;
        Addon::state()->saveSiteState(Addon::currentSiteId(), ['integrationSettings' => $integrationSettings]);
    }

    private function deleteJob(mixed $job): void
    {
        if (is_object($job) && method_exists($job, 'delete')) {
            $job->delete();
        }
    }
}
