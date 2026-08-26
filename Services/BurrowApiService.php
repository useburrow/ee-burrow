<?php

namespace Burrow\Addons\Burrow\Services;

use Burrow\Sdk\Client\BackfillOptions;
use Burrow\Sdk\Client\BurrowClient;
use Burrow\Sdk\Client\BurrowClientState;
use Burrow\Sdk\Contracts\BackfillEventsRequest;
use Burrow\Sdk\Contracts\BackfillWindow;
use Burrow\Sdk\Contracts\FormsContractSubmissionRequest;
use Burrow\Sdk\Contracts\OnboardingDiscoveryRequest;
use Burrow\Sdk\Contracts\OnboardingLinkRequest;
use Burrow\Sdk\Events\CanonicalEnvelopeBuilders;
use Burrow\Sdk\Events\ChannelRoutingResolver;
use Burrow\Sdk\Events\ChannelRoutingState;
use Burrow\Sdk\Transport\CurlHttpTransport;

class BurrowApiService
{
    private const PUBLISH_TIMEOUT_SECONDS = 3;

    public function isSdkAvailable(): bool
    {
        return class_exists(BurrowClient::class);
    }

    /**
     * @param array<string,mixed> $capabilities
     * @return array{ok:bool,error:string,projects:array<int,array<string,mixed>>,raw:array<string,mixed>}
     */
    public function discover(string $baseUrl, string $apiKey, array $capabilities = [], ?string $siteUrl = null): array
    {
        try {
            $client = $this->createClient($baseUrl, $apiKey, [], [], false, true, null);
            $request = new OnboardingDiscoveryRequest(
                site: $this->buildSitePayload($siteUrl),
                capabilities: $capabilities
            );
            $response = $client->discover($request);
            $body = is_array($response->body) ? $response->body : [];

            return [
                'ok' => $response->status >= 200 && $response->status < 300,
                'error' => '',
                'projects' => $this->extractProjects($body),
                'raw' => $body,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'projects' => [],
                'raw' => [],
            ];
        }
    }

    /**
     * @param array<string,string> $selection
     * @param array<string,mixed> $capabilities
     * @param array<string,mixed> $runtimeState
     * @return array{ok:bool,error:string,code:string,routing:array<string,mixed>,project:array<string,mixed>,ingestionKey:array<string,mixed>,capabilities:array<string,mixed>,sdkState:array<string,mixed>}
     */
    public function link(
        string $baseUrl,
        string $apiKey,
        array $selection,
        array $capabilities = [],
        array $runtimeState = [],
        ?string $siteUrl = null,
        bool $confirmSiteChange = false
    ): array {
        try {
            $client = $this->createClient($baseUrl, $apiKey, $runtimeState['sdkState'] ?? [], $runtimeState['ingestionKey'] ?? [], false, true, null);
            $request = new OnboardingLinkRequest(
                site: $this->buildSitePayload($siteUrl),
                selection: $selection,
                platform: 'expressionengine',
                capabilities: $capabilities
            );
            $response = $client->link($request);
            $project = $response->project;
            $ingestion = $response->ingestionKey;
            $echoedCapabilities = is_array($response->capabilities ?? null) ? $response->capabilities : [];

            return [
                'ok' => true,
                'error' => '',
                'code' => '',
                'routing' => is_array($response->routing) ? $response->routing : [],
                'project' => [
                    'id' => $project?->id ?? '',
                    'name' => $project?->name ?? '',
                    'slug' => $project?->slug ?? '',
                    'burrowProjectPath' => $project?->burrowProjectPath ?? '',
                    'burrowProjectUrl' => $project?->burrowProjectUrl ?? '',
                ],
                'ingestionKey' => [
                    'key' => $ingestion?->key ?? '',
                    'projectId' => $ingestion?->projectId ?? '',
                    'keyPrefix' => $ingestion?->keyPrefix ?? '',
                ],
                'capabilities' => $echoedCapabilities,
                'sdkState' => $client->getState()->toArray(),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'code' => $this->extractLinkErrorCode($e),
                'routing' => [],
                'project' => [],
                'ingestionKey' => [],
                'capabilities' => [],
                'sdkState' => [],
            ];
        }
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $linkResult
     * @return array<string,mixed>
     */
    public function applyLinkResult(array $runtimeState, array $linkResult): array
    {
        $routing = is_array($linkResult['routing'] ?? null) ? $linkResult['routing'] : [];
        $project = is_array($linkResult['project'] ?? null) ? $linkResult['project'] : [];
        $ingestionKey = is_array($linkResult['ingestionKey'] ?? null) ? $linkResult['ingestionKey'] : [];
        $sdkState = is_array($linkResult['sdkState'] ?? null) ? $linkResult['sdkState'] : [];

        if ($sdkState !== []) {
            $runtimeState['sdkState'] = $sdkState;
        }
        foreach (['organizationId', 'clientId', 'projectId', 'projectSourceId'] as $key) {
            if (!empty($routing[$key])) {
                $runtimeState[$key] = (string) $routing[$key];
            }
        }
        if (!empty($routing['sourceIds']) && is_array($routing['sourceIds'])) {
            $runtimeState['sourceIds'] = array_merge(
                is_array($runtimeState['sourceIds'] ?? null) ? $runtimeState['sourceIds'] : [],
                $routing['sourceIds']
            );
        }

        $sourceIds = is_array($runtimeState['sourceIds'] ?? null) ? $runtimeState['sourceIds'] : [];
        $fallback = trim((string) ($runtimeState['projectSourceId'] ?? $sourceIds['forms'] ?? ''));
        if ($fallback !== '') {
            foreach (['forms', 'ecommerce', 'system'] as $channel) {
                if (trim((string) ($sourceIds[$channel] ?? '')) === '') {
                    $sourceIds[$channel] = (string) ($sourceIds['forms'] ?? $fallback);
                }
            }
            $runtimeState['sourceIds'] = $sourceIds;
        }

        $runtimeState['ingestionKey'] = $this->resolveIngestionKeyPayload($runtimeState, $ingestionKey, $sdkState);
        $runtimeState['burrowProject'] = [
            'name' => (string) ($project['name'] ?? ''),
            'path' => (string) ($project['burrowProjectPath'] ?? ''),
            'url' => (string) ($project['burrowProjectUrl'] ?? ''),
        ];
        $runtimeState['linked'] = true;
        $runtimeState['enabled'] = true;

        $echoedCapabilities = is_array($linkResult['capabilities'] ?? null) ? $linkResult['capabilities'] : [];
        if (array_key_exists('ecommerce_funnel', $echoedCapabilities)) {
            $stored = is_array($runtimeState['capabilities'] ?? null) ? $runtimeState['capabilities'] : [];
            $stored['ecommerce_funnel'] = (bool) $echoedCapabilities['ecommerce_funnel'];
            $runtimeState['capabilities'] = $stored;
        }

        return $runtimeState;
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $snapshot
     * @return array{ok:bool,error:string}
     */
    public function publishSystemSnapshot(string $baseUrl, string $apiKey, array $runtimeState, array $snapshot): array
    {
        try {
            $client = $this->createClient(
                $baseUrl,
                $apiKey,
                $runtimeState['sdkState'] ?? [],
                Addon::resolveIngestionKey($runtimeState),
                true,
                false,
                $runtimeState
            );
            $resolver = $this->buildRoutingResolver($runtimeState);
            $event = CanonicalEnvelopeBuilders::buildSystemStackSnapshotEvent([
                'organizationId' => (string) ($runtimeState['organizationId'] ?? ''),
                'cms' => (array) ($snapshot['cms'] ?? []),
                'runtime' => (array) ($snapshot['runtime'] ?? []),
                'plugins' => (array) ($snapshot['plugins'] ?? []),
                'updatesAvailable' => (int) ($snapshot['updatesAvailable'] ?? 0),
                'totalPlugins' => (int) ($snapshot['totalPlugins'] ?? 0),
                'tags' => [
                    'provider' => 'expressionengine-plugin',
                    'cmsVersion' => (string) ($snapshot['cms']['version'] ?? ''),
                ],
            ], $resolver);
            $event['source'] = BURROW_EVENT_SOURCE;
            $client->publishEvent($event);

            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @return array{ok:bool,error:string}
     */
    public function publishSystemHeartbeat(string $baseUrl, string $apiKey, array $runtimeState, float $responseMs = 0.0): array
    {
        try {
            $client = $this->createClient(
                $baseUrl,
                $apiKey,
                $runtimeState['sdkState'] ?? [],
                Addon::resolveIngestionKey($runtimeState),
                true,
                false,
                $runtimeState
            );
            $resolver = $this->buildRoutingResolver($runtimeState);
            $event = CanonicalEnvelopeBuilders::buildSystemHeartbeatEvent([
                'organizationId' => (string) ($runtimeState['organizationId'] ?? ''),
                'responseMs' => max(0.0, $responseMs),
                'tags' => ['provider' => 'expressionengine-plugin'],
            ], $resolver);
            $event['source'] = BURROW_EVENT_SOURCE;
            $client->publishEvent($event);

            return ['ok' => true, 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @param array<int,array<string,mixed>> $formsContracts
     * @return array{ok:bool,error:string,projectSourceId:string,contractsVersion:string,contractMappings:array<int,array<string,mixed>>,formsContracts:array<int,array<string,mixed>>,sdkState:array<string,mixed>}
     */
    public function submitFormsContracts(string $baseUrl, string $apiKey, array $runtimeState, array $formsContracts): array
    {
        try {
            $client = $this->createClient(
                $baseUrl,
                $apiKey,
                $runtimeState['sdkState'] ?? [],
                Addon::resolveIngestionKey($runtimeState),
                true,
                false,
                $runtimeState
            );
            $request = new FormsContractSubmissionRequest($this->buildFormsContractPayload($runtimeState, $formsContracts));
            $response = $client->submitFormsContract($request);
            $contractMappings = [];
            foreach ((array) $response->contractMappings as $mapping) {
                if (is_object($mapping) && method_exists($mapping, 'toArray')) {
                    $contractMappings[] = (array) $mapping->toArray();
                }
            }

            return [
                'ok' => true,
                'error' => '',
                'projectSourceId' => trim((string) ($response->projectSourceId ?? '')),
                'contractsVersion' => trim((string) ($response->contractsVersion ?? '')),
                'contractMappings' => $contractMappings,
                'formsContracts' => is_array($response->formsContracts) ? $response->formsContracts : [],
                'sdkState' => $client->getState()->toArray(),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'projectSourceId' => '',
                'contractsVersion' => '',
                'contractMappings' => [],
                'formsContracts' => [],
                'sdkState' => [],
            ];
        }
    }

    /**
     * @param array<int,array<string,mixed>> $events
     * @return array{ok:bool,error:string,requestedCount:int,publishedCount:int,failedCount:int}
     */
    public function publishEvents(string $baseUrl, string $apiKey, array $runtimeState, array $events): array
    {
        $requested = count($events);
        if ($requested === 0) {
            return ['ok' => true, 'error' => '', 'requestedCount' => 0, 'publishedCount' => 0, 'failedCount' => 0];
        }

        try {
            $client = $this->createClient(
                $baseUrl,
                $apiKey,
                $runtimeState['sdkState'] ?? [],
                Addon::resolveIngestionKey($runtimeState),
                true,
                false,
                $runtimeState,
                self::PUBLISH_TIMEOUT_SECONDS
            );

            $published = 0;
            $lastError = '';
            foreach ($events as $event) {
                if (!is_array($event) || empty($event['event']) || empty($event['channel'])) {
                    continue;
                }
                unset($event['_burrowSiteId'], $event['_burrowProjectId']);
                try {
                    $client->publishEvent($event);
                    $published++;
                } catch (\Throwable $e) {
                    $lastError = $e->getMessage();
                }
            }

            return [
                'ok' => $published > 0,
                'error' => $published > 0 ? '' : ($lastError !== '' ? $lastError : 'All event publishes failed.'),
                'requestedCount' => $requested,
                'publishedCount' => $published,
                'failedCount' => max(0, $requested - $published),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'requestedCount' => $requested,
                'publishedCount' => 0,
                'failedCount' => $requested,
            ];
        }
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildFormsSubmissionEvent(array $runtimeState, array $payload): array
    {
        $organizationId = trim((string) ($runtimeState['organizationId'] ?? ''));
        $clientId = $this->resolveClientId($runtimeState);
        $projectId = trim((string) ($runtimeState['projectId'] ?? ''));
        $projectSourceId = $this->resolveChannelSourceId($runtimeState, 'forms');
        $timestamp = trim((string) ($payload['timestamp'] ?? $payload['submittedAt'] ?? ''));
        if ($organizationId === '' || $clientId === '' || $projectId === '' || $projectSourceId === '' || $timestamp === '') {
            return [];
        }

        $tags = is_array($payload['tags'] ?? null) ? $payload['tags'] : [];
        $properties = is_array($payload['properties'] ?? null) ? $payload['properties'] : [];
        $envelope = [
            'organizationId' => $organizationId,
            'clientId' => $clientId,
            'projectId' => $projectId,
            'projectSourceId' => $projectSourceId,
            'channel' => 'forms',
            'event' => 'forms.submission.received',
            'timestamp' => $timestamp,
            'source' => trim((string) ($payload['source'] ?? BURROW_EVENT_SOURCE)),
            'tags' => $tags,
            'properties' => $properties,
        ];
        $submissionId = trim((string) ($properties['submissionId'] ?? ''));
        $formIdTag = trim((string) ($tags['formId'] ?? ''));
        if ($submissionId !== '' && $formIdTag !== '') {
            $envelope['externalEventId'] = $formIdTag . '_sub_' . $submissionId;
        }

        return $envelope;
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<int,array<string,mixed>>
     */
    public function buildEcommerceOrderAndItemEvents(array $runtimeState, array $payload): array
    {
        $projectId = trim((string) ($runtimeState['projectId'] ?? ''));
        $ecommerceSourceId = $this->resolveChannelSourceId($runtimeState, 'ecommerce');
        $organizationId = trim((string) ($runtimeState['organizationId'] ?? ''));
        $clientId = $this->resolveClientId($runtimeState);
        if ($projectId === '' || $ecommerceSourceId === '' || $organizationId === '' || $clientId === '') {
            return [];
        }

        $orderId = trim((string) ($payload['orderId'] ?? ''));
        $submittedAt = trim((string) ($payload['submittedAt'] ?? $payload['timestamp'] ?? ''));
        if ($orderId === '' || $submittedAt === '') {
            return [];
        }

        $routing = $this->buildRoutingResolver($runtimeState);
        $currency = trim((string) ($payload['currency'] ?? '')) ?: 'USD';
        $tags = is_array($payload['tags'] ?? null) ? $payload['tags'] : [];
        if (!isset($tags['currency']) || trim((string) $tags['currency']) === '') {
            $tags['currency'] = $currency;
        }

        $events = [];
        $externalEntityId = trim((string) ($payload['externalEntityId'] ?? ('ee_order_' . $orderId)));

        try {
            $orderPlaced = CanonicalEnvelopeBuilders::buildEcommerceOrderPlacedEvent([
                'organizationId' => $organizationId,
                'clientId' => $clientId,
                'orderId' => $orderId,
                'orderTotal' => (float) ($payload['orderTotal'] ?? 0),
                'total' => (float) ($payload['orderTotal'] ?? 0),
                'currency' => $currency,
                'itemCount' => (int) ($payload['itemCount'] ?? 0),
                'submittedAt' => $submittedAt,
                'subtotal' => (float) ($payload['subtotal'] ?? 0),
                'tax' => (float) ($payload['tax'] ?? 0),
                'shippingTotal' => (float) ($payload['shippingTotal'] ?? $payload['shipping'] ?? 0),
                'timestamp' => trim((string) ($payload['timestamp'] ?? $submittedAt)),
                'externalEntityId' => $externalEntityId,
                'externalEventId' => trim((string) ($payload['externalEventId'] ?? ($externalEntityId . '_placed'))),
                'tags' => $tags,
            ], $routing);
            $events[] = $this->withPluginSource($orderPlaced);
        } catch (\Throwable) {
            return [];
        }

        foreach ((array) ($payload['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            try {
                $events[] = $this->withPluginSource(CanonicalEnvelopeBuilders::buildEcommerceItemPurchasedEvent([
                    'organizationId' => $organizationId,
                    'clientId' => $clientId,
                    'orderId' => $orderId,
                    'productId' => trim((string) ($item['productId'] ?? '')),
                    'productName' => trim((string) ($item['productName'] ?? 'Item')),
                    'quantity' => (float) ($item['quantity'] ?? 1),
                    'unitPrice' => (float) ($item['unitPrice'] ?? 0),
                    'lineTotal' => (float) ($item['lineTotal'] ?? 0),
                    'currency' => $currency,
                    'submittedAt' => $submittedAt,
                    'timestamp' => trim((string) ($payload['timestamp'] ?? $submittedAt)),
                    'tags' => $tags,
                ], $routing));
            } catch (\Throwable) {
                continue;
            }
        }

        return $events;
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildEcommerceCartItemAddedEvent(array $runtimeState, array $payload): array
    {
        return $this->buildCartLifecycleEvent($runtimeState, $payload, 'buildEcommerceCartItemAddedEvent', 'ecommerce.cart.added');
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildEcommerceCartItemRemovedEvent(array $runtimeState, array $payload): array
    {
        return $this->buildCartLifecycleEvent($runtimeState, $payload, 'buildEcommerceCartItemRemovedEvent', 'ecommerce.cart.removed');
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildEcommerceCheckoutStartedEvent(array $runtimeState, array $payload): array
    {
        return $this->buildCartLifecycleEvent($runtimeState, $payload, 'buildEcommerceCheckoutStartedEvent', 'ecommerce.checkout.started');
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildEcommerceCartAbandonedEvent(array $runtimeState, array $payload): array
    {
        return $this->buildCartLifecycleEvent($runtimeState, $payload, 'buildEcommerceCartAbandonedEvent', 'ecommerce.cart.abandoned');
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildEcommerceCheckoutAbandonedEvent(array $runtimeState, array $payload): array
    {
        return $this->buildCartLifecycleEvent($runtimeState, $payload, 'buildEcommerceCheckoutAbandonedEvent', 'ecommerce.checkout.abandoned');
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildEcommerceCartRecoveredEvent(array $runtimeState, array $payload): array
    {
        return $this->buildCartLifecycleEvent($runtimeState, $payload, 'buildEcommerceCartRecoveredEvent', 'ecommerce.cart.recovered');
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildEcommercePaymentFailedEvent(array $runtimeState, array $payload): array
    {
        $projectId = trim((string) ($runtimeState['projectId'] ?? ''));
        $ecommerceSourceId = $this->resolveChannelSourceId($runtimeState, 'ecommerce');
        if ($projectId === '' || $ecommerceSourceId === '') {
            return [];
        }

        $routing = $this->buildRoutingResolver($runtimeState);
        $timestamp = trim((string) ($payload['timestamp'] ?? gmdate('c')));
        $tags = is_array($payload['tags'] ?? null) ? $payload['tags'] : [];

        if (method_exists(CanonicalEnvelopeBuilders::class, 'buildEcommercePaymentFailedEvent')) {
            try {
                return $this->withPluginSource(CanonicalEnvelopeBuilders::buildEcommercePaymentFailedEvent(array_merge($payload, [
                    'organizationId' => trim((string) ($runtimeState['organizationId'] ?? '')),
                    'clientId' => $this->resolveClientId($runtimeState),
                    'timestamp' => $timestamp,
                ]), $routing));
            } catch (\Throwable) {
            }
        }

        return [
            'projectId' => $projectId,
            'projectSourceId' => $ecommerceSourceId,
            'channel' => 'ecommerce',
            'event' => 'ecommerce.payment.failed',
            'timestamp' => $timestamp,
            'source' => BURROW_EVENT_SOURCE,
            'tags' => $tags,
            'properties' => [
                'orderId' => $payload['orderId'] ?? '',
                'cartTotal' => $payload['cartTotal'] ?? 0,
                'currency' => $payload['currency'] ?? '',
                'failureReason' => $payload['failureReason'] ?? 'processing_error',
                'paymentMethod' => $payload['paymentMethod'] ?? '',
            ],
        ];
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function buildEcommerceOrderLifecycleEvent(array $runtimeState, array $payload): array
    {
        $lifecycleState = trim((string) ($payload['lifecycleState'] ?? ''));
        $builderMap = [
            'fulfilled' => 'buildEcommerceOrderFulfilledEvent',
            'refunded' => 'buildEcommerceOrderRefundedEvent',
            'cancelled' => 'buildEcommerceOrderCancelledEvent',
        ];
        if (!isset($builderMap[$lifecycleState])) {
            return [];
        }

        $projectId = trim((string) ($runtimeState['projectId'] ?? ''));
        $ecommerceSourceId = $this->resolveChannelSourceId($runtimeState, 'ecommerce');
        if ($projectId === '' || $ecommerceSourceId === '') {
            return [];
        }

        $routing = $this->buildRoutingResolver($runtimeState);
        $timestamp = trim((string) ($payload['timestamp'] ?? gmdate('c')));
        $tags = is_array($payload['tags'] ?? null) ? $payload['tags'] : [];
        $method = $builderMap[$lifecycleState];

        if (method_exists(CanonicalEnvelopeBuilders::class, $method)) {
            try {
                return $this->withPluginSource(CanonicalEnvelopeBuilders::{$method}(array_merge($payload, [
                    'organizationId' => trim((string) ($runtimeState['organizationId'] ?? '')),
                    'clientId' => $this->resolveClientId($runtimeState),
                    'timestamp' => $timestamp,
                ]), $routing));
            } catch (\Throwable) {
            }
        }

        $externalEntityId = trim((string) ($payload['externalEntityId'] ?? ''));

        return [
            'projectId' => $projectId,
            'projectSourceId' => $ecommerceSourceId,
            'channel' => 'ecommerce',
            'event' => 'ecommerce.order.' . $lifecycleState,
            'timestamp' => $timestamp,
            'source' => BURROW_EVENT_SOURCE,
            'isLifecycle' => true,
            'entityType' => 'order',
            'state' => $lifecycleState,
            'externalEntityId' => $externalEntityId,
            'externalEventId' => trim((string) ($payload['externalEventId'] ?? ($externalEntityId !== '' ? $externalEntityId . '_' . $lifecycleState : ''))),
            'tags' => $tags,
            'properties' => [
                'orderId' => $payload['orderId'] ?? '',
                'orderTotal' => $payload['orderTotal'] ?? 0,
                'currency' => $payload['currency'] ?? '',
            ],
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $events
     * @return array{ok:bool,error:string,requestedCount:int,acceptedCount:int,rejectedCount:int,validationRejectedCount:int,latestCursor:string,accepted:list<array<string,mixed>>,rejected:list<array<string,mixed>>}
     */
    public function submitBackfillEvents(string $baseUrl, string $apiKey, array $runtimeState, array $events, string $windowStart, string $windowEnd): array
    {
        try {
            $client = $this->createClient(
                $baseUrl,
                $apiKey,
                $runtimeState['sdkState'] ?? [],
                Addon::resolveIngestionKey($runtimeState),
                true,
                false,
                $runtimeState,
                120
            );

            $channel = $this->inferBackfillRequestChannel($events);
            $request = new BackfillEventsRequest(
                events: array_values($events),
                backfill: new BackfillWindow(
                    windowStart: $windowStart,
                    cursor: null,
                    windowEnd: $windowEnd,
                    source: BURROW_EVENT_SOURCE
                ),
                channel: $channel,
                source: BURROW_EVENT_SOURCE,
                routing: $channel === 'forms' ? [] : $this->buildBackfillRequestRouting($runtimeState, $channel)
            );
            $result = $client->backfillEvents($request, new BackfillOptions(batchSize: 100, concurrency: 1, maxAttempts: 3));

            $acceptedCount = (int) $result->acceptedCount;
            $rejectedCount = (int) $result->rejectedCount + (int) $result->validationRejectedCount;
            $ok = !($acceptedCount === 0 && $rejectedCount > 0);
            $error = '';
            if (!$ok) {
                foreach ((array) $result->rejected as $row) {
                    if (is_array($row)) {
                        $error = trim((string) ($row['message'] ?? $row['reason'] ?? ''));
                        if ($error !== '') {
                            break;
                        }
                    }
                }
                if ($error === '') {
                    $error = 'Burrow rejected all backfill events.';
                }
            }

            return [
                'ok' => $ok,
                'error' => $error,
                'requestedCount' => (int) $result->requestedCount,
                'acceptedCount' => $acceptedCount,
                'rejectedCount' => (int) $result->rejectedCount,
                'validationRejectedCount' => (int) $result->validationRejectedCount,
                'latestCursor' => trim((string) ($result->latestCursor ?? '')),
                'accepted' => array_values(array_filter($result->accepted, static fn (mixed $row): bool => is_array($row))),
                'rejected' => array_values(array_filter($result->rejected, static fn (mixed $row): bool => is_array($row))),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'requestedCount' => count($events),
                'acceptedCount' => 0,
                'rejectedCount' => 0,
                'validationRejectedCount' => 0,
                'latestCursor' => '',
                'accepted' => [],
                'rejected' => [],
            ];
        }
    }

    /**
     * @return array<string,mixed>
     */
    public function buildSitePayload(?string $siteUrl = null): array
    {
        $url = trim((string) $siteUrl);
        if ($url === '') {
            $url = Addon::siteUrl();
        }

        return [
            'url' => $url,
            'cms' => 'expressionengine',
            'cmsVersion' => defined('APP_VER') ? APP_VER : BURROW_VERSION,
            'phpVersion' => PHP_VERSION,
        ];
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<int,array<string,mixed>> $formsContracts
     * @return array<string,mixed>
     */
    private function buildFormsContractPayload(array $runtimeState, array $formsContracts): array
    {
        $sdk = BurrowClientState::fromArray(is_array($runtimeState['sdkState'] ?? null) ? $runtimeState['sdkState'] : []);

        return [
            'platform' => 'expressionengine',
            'pluginVersion' => BURROW_VERSION,
            'site' => [
                'url' => (string) ($runtimeState['siteUrl'] ?? Addon::siteUrl()),
                'cmsVersion' => defined('APP_VER') ? APP_VER : BURROW_VERSION,
            ],
            'routing' => [
                'organizationId' => (string) ($runtimeState['organizationId'] ?? ''),
                'clientId' => (string) ($sdk->clientId ?? $runtimeState['clientId'] ?? ''),
                'projectId' => (string) ($sdk->projectId ?? $runtimeState['projectId'] ?? ''),
                'projectSourceId' => (string) ($sdk->formsProjectSourceId ?? $runtimeState['projectSourceId'] ?? ''),
            ],
            'formsContracts' => array_values($formsContracts),
        ];
    }

    /**
     * @param array<string,mixed> $envelope
     * @return array<string,mixed>
     */
    private function withPluginSource(array $envelope): array
    {
        $envelope['source'] = BURROW_EVENT_SOURCE;

        return $envelope;
    }

    /**
     * @param array<string,mixed> $runtimeState
     */
    private function buildRoutingResolver(array $runtimeState): ChannelRoutingResolver
    {
        $channelSources = [];
        foreach (['forms', 'ecommerce', 'system'] as $channel) {
            $channelSources[$channel] = $this->resolveChannelSourceId($runtimeState, $channel);
        }

        return new ChannelRoutingResolver(new ChannelRoutingState(
            projectId: (string) ($runtimeState['projectId'] ?? ''),
            projectSourceIds: $channelSources,
            clientId: $this->resolveClientId($runtimeState)
        ));
    }

    /**
     * @param array<string,mixed> $runtimeState
     */
    private function resolveClientId(array $runtimeState): string
    {
        $runtimeClientId = trim((string) ($runtimeState['clientId'] ?? ''));
        if ($runtimeClientId !== '') {
            return $runtimeClientId;
        }
        $sdk = BurrowClientState::fromArray(is_array($runtimeState['sdkState'] ?? null) ? $runtimeState['sdkState'] : []);

        return trim((string) ($sdk->clientId ?? ''));
    }

    /**
     * @param array<string,mixed> $runtimeState
     */
    private function resolveChannelSourceId(array $runtimeState, string $channel): string
    {
        $sourceIds = is_array($runtimeState['sourceIds'] ?? null) ? $runtimeState['sourceIds'] : [];
        $value = trim((string) ($sourceIds[$channel] ?? ''));
        if ($value !== '') {
            return $value;
        }
        if ($channel !== 'forms') {
            $formsFallback = trim((string) ($sourceIds['forms'] ?? ''));
            if ($formsFallback !== '') {
                return $formsFallback;
            }
        }

        return trim((string) ($runtimeState['projectSourceId'] ?? ''));
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $linkIngestionKey
     * @param array<string,mixed> $sdkState
     * @return array{key:string,projectId:string,keyPrefix:string}
     */
    private function resolveIngestionKeyPayload(array $runtimeState, array $linkIngestionKey, array $sdkState): array
    {
        $existing = is_array($runtimeState['ingestionKey'] ?? null) ? $runtimeState['ingestionKey'] : [];
        $resolvedKey = trim((string) ($linkIngestionKey['key'] ?? ''));
        if ($resolvedKey === '' && $sdkState !== []) {
            $resolvedKey = trim((string) ($sdkState['ingestionKey'] ?? ''));
        }
        $existingKey = trim((string) ($existing['key'] ?? ''));
        if ($resolvedKey === '' && $existingKey !== '') {
            return [
                'key' => $existingKey,
                'projectId' => trim((string) ($existing['projectId'] ?? $runtimeState['projectId'] ?? '')),
                'keyPrefix' => (string) ($existing['keyPrefix'] ?? ''),
            ];
        }

        $projectId = trim((string) ($linkIngestionKey['projectId'] ?? $existing['projectId'] ?? $runtimeState['projectId'] ?? ''));
        $keyPrefix = trim((string) ($linkIngestionKey['keyPrefix'] ?? $existing['keyPrefix'] ?? ''));

        return ['key' => $resolvedKey, 'projectId' => $projectId, 'keyPrefix' => $keyPrefix];
    }

    /**
     * @param array<string,mixed> $sdkState
     * @param array<string,mixed> $runtimeState
     * @return array<string,mixed>
     */
    private function overlayRuntimeScopeOnSdkState(array $sdkState, array $runtimeState): array
    {
        $merged = $sdkState;
        foreach (['projectId', 'clientId'] as $key) {
            $value = trim((string) ($runtimeState[$key] ?? ''));
            if ($value !== '') {
                $merged[$key] = $value;
            }
        }
        $ingestion = Addon::resolveIngestionKey($runtimeState)['key'];
        if ($ingestion !== '') {
            $merged['ingestionKey'] = $ingestion;
        }
        $formsSourceId = $this->resolveChannelSourceId($runtimeState, 'forms');
        if ($formsSourceId !== '') {
            $merged['formsProjectSourceId'] = $formsSourceId;
        }

        return $merged;
    }

    /**
     * @param array<string,mixed> $body
     * @return array<int,array<string,mixed>>
     */
    private function extractProjects(array $body): array
    {
        $projects = $body['projects'] ?? $body['data']['projects'] ?? [];
        if (!is_array($projects)) {
            return [];
        }

        $result = [];
        foreach ($projects as $project) {
            if (!is_array($project)) {
                continue;
            }
            $client = is_array($project['client'] ?? null) ? $project['client'] : [];
            $result[] = [
                'organizationId' => (string) ($project['organizationId'] ?? $project['orgId'] ?? ''),
                'clientId' => (string) ($project['clientId'] ?? $client['id'] ?? ''),
                'clientName' => (string) ($project['clientName'] ?? $client['name'] ?? ''),
                'projectId' => (string) ($project['projectId'] ?? $project['id'] ?? ''),
                'projectName' => (string) ($project['projectName'] ?? $project['name'] ?? ''),
                'matchScore' => isset($project['matchScore']) ? (float) $project['matchScore'] : null,
                'isExactHostMatch' => array_key_exists('isExactHostMatch', $project) ? (bool) $project['isExactHostMatch'] : null,
            ];
        }

        return $result;
    }

    /**
     * @param array<int,array<string,mixed>> $events
     */
    private function inferBackfillRequestChannel(array $events): ?string
    {
        $channels = [];
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $channel = strtolower(trim((string) ($event['channel'] ?? '')));
            if ($channel !== '') {
                $channels[$channel] = true;
            }
        }

        return count($channels) === 1 && isset($channels['forms']) ? 'forms' : null;
    }

    /**
     * @return array<string,string>
     */
    private function buildBackfillRequestRouting(array $runtimeState, ?string $channel): array
    {
        $routingChannel = $channel ?? 'ecommerce';
        if ($routingChannel === 'forms') {
            $routingChannel = 'ecommerce';
        }

        return array_filter([
            'projectId' => trim((string) ($runtimeState['projectId'] ?? '')),
            'projectSourceId' => $this->resolveChannelSourceId($runtimeState, $routingChannel),
            'clientId' => $this->resolveClientId($runtimeState),
        ], static fn (string $value): bool => trim($value) !== '');
    }

    private function extractLinkErrorCode(\Throwable $e): string
    {
        $message = strtolower($e->getMessage());
        if (str_contains($message, 'project_site_mismatch') || str_contains($message, 'site_mismatch')) {
            return 'project_site_mismatch';
        }

        return '';
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $payload
     */
    private function buildCartLifecycleEvent(array $runtimeState, array $payload, string $builderMethod, string $fallbackEvent): array
    {
        $projectId = trim((string) ($runtimeState['projectId'] ?? ''));
        $ecommerceSourceId = $this->resolveChannelSourceId($runtimeState, 'ecommerce');
        if ($projectId === '' || $ecommerceSourceId === '') {
            return [];
        }

        $routing = $this->buildRoutingResolver($runtimeState);
        $currency = trim((string) ($payload['currency'] ?? '')) ?: 'USD';
        $tags = is_array($payload['tags'] ?? null) ? $payload['tags'] : [];
        if (!isset($tags['currency']) || trim((string) $tags['currency']) === '') {
            $tags['currency'] = $currency;
        }

        if (method_exists(CanonicalEnvelopeBuilders::class, $builderMethod)) {
            try {
                return $this->withPluginSource(CanonicalEnvelopeBuilders::{$builderMethod}(array_merge($payload, [
                    'organizationId' => trim((string) ($runtimeState['organizationId'] ?? '')),
                    'clientId' => $this->resolveClientId($runtimeState),
                    'timestamp' => trim((string) ($payload['timestamp'] ?? gmdate('c'))),
                ]), $routing));
            } catch (\Throwable) {
            }
        }

        return [
            'projectId' => $projectId,
            'projectSourceId' => $ecommerceSourceId,
            'channel' => 'ecommerce',
            'event' => $fallbackEvent,
            'timestamp' => trim((string) ($payload['timestamp'] ?? gmdate('c'))),
            'source' => BURROW_EVENT_SOURCE,
            'tags' => $tags,
            'properties' => $payload,
        ];
    }

    /**
     * @param array<string,mixed> $sdkState
     * @param array<string,mixed> $ingestionKey
     */
    private function createClient(
        string $baseUrl,
        string $apiKey,
        array $sdkState = [],
        array $ingestionKey = [],
        bool $dispatchClient = false,
        bool $ignoreSdkStateIngestion = false,
        ?array $runtimeScopeOverlay = null,
        int $httpTimeoutSeconds = 8
    ): BurrowClient {
        if (!$this->isSdkAvailable()) {
            throw new \RuntimeException('Burrow SDK not found. Run composer install in the burrow add-on directory.');
        }

        $state = $sdkState;
        if ($ignoreSdkStateIngestion) {
            $state['ingestionKey'] = '';
        }
        if (is_array($runtimeScopeOverlay) && $runtimeScopeOverlay !== []) {
            $state = $this->overlayRuntimeScopeOnSdkState($state, $runtimeScopeOverlay);
        }

        $ingestionAuthKey = trim((string) ($ingestionKey['key'] ?? ''));
        $primaryApiKey = trim($apiKey);
        $authKey = $dispatchClient ? ($ingestionAuthKey !== '' ? $ingestionAuthKey : $primaryApiKey) : $primaryApiKey;

        return new BurrowClient(
            baseUrl: rtrim($baseUrl, '/'),
            apiKey: $authKey,
            transport: new CurlHttpTransport(max(1, $httpTimeoutSeconds)),
            state: BurrowClientState::fromArray($state)
        );
    }
}
