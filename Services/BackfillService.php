<?php

namespace Burrow\Addons\Burrow\Services;

use Burrow\Addons\Burrow\Integrations\Forms\FreeformNextAdapter;

class BackfillService
{
    private const QUERY_BATCH = 200;
    private const SUBMIT_CHUNK = 100;

    /**
     * @param array<int,string> $sources
     * @return array<string,mixed>|null
     */
    public function createInitialCheckpoint(array $runtimeState, string $windowPreset, array $sources): ?array
    {
        $sources = array_values(array_filter(array_map('strval', $sources)));
        if ($sources === []) {
            return null;
        }

        return [
            'phase' => in_array('forms', $sources, true) ? 'forms' : 'ecommerce',
            'cursor' => 0,
            'windowStart' => $this->windowStartForPreset($windowPreset),
            'windowEnd' => gmdate('c'),
            'windowPreset' => trim($windowPreset),
            'sources' => $sources,
            'requested' => 0,
            'accepted' => 0,
            'rejected' => 0,
            'skippedDuplicates' => 0,
        ];
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $checkpoint
     * @return array{ok:bool,error:string,done:bool,checkpoint:array<string,mixed>}
     */
    public function runBackfillChunk(array $runtimeState, array $checkpoint): array
    {
        $phase = (string) ($checkpoint['phase'] ?? 'complete');
        if ($phase === 'complete') {
            return ['ok' => true, 'error' => '', 'done' => true, 'checkpoint' => $checkpoint];
        }

        $cursor = (int) ($checkpoint['cursor'] ?? 0);
        $windowStart = (string) ($checkpoint['windowStart'] ?? '');
        $windowEnd = (string) ($checkpoint['windowEnd'] ?? '');
        $page = $phase === 'forms'
            ? $this->fetchFormsPage($runtimeState, $cursor, $windowStart)
            : $this->fetchOrdersPage($runtimeState, $cursor, $windowStart);
        $events = $page['events'];
        $scanned = (int) $page['scanned'];

        if ($scanned === 0) {
            $nextPhase = $phase === 'forms' && in_array('ecommerce', (array) ($checkpoint['sources'] ?? []), true) ? 'ecommerce' : 'complete';
            $checkpoint['phase'] = $nextPhase;
            $checkpoint['cursor'] = 0;

            return ['ok' => true, 'error' => '', 'done' => $nextPhase === 'complete', 'checkpoint' => $checkpoint];
        }

        if ($events === []) {
            // Page had rows but none produced events (untracked forms, empty envelopes). Advance.
            $checkpoint['cursor'] = $cursor + self::QUERY_BATCH;

            return ['ok' => true, 'error' => '', 'done' => false, 'checkpoint' => $checkpoint];
        }

        $pending = [];
        $keys = [];
        $sentKeys = Addon::queue()->sentKeysAmong(array_map(fn (array $event): string => $this->buildBackfillEventKey($event), $events));
        foreach ($events as $event) {
            $key = $this->buildBackfillEventKey($event);
            if (isset($sentKeys[$key])) {
                $checkpoint['skippedDuplicates'] = (int) ($checkpoint['skippedDuplicates'] ?? 0) + 1;
                continue;
            }
            $keys[] = $key;
            $pending[] = $event;
            if (count($pending) >= self::SUBMIT_CHUNK) {
                break;
            }
        }

        if ($pending === []) {
            $checkpoint['cursor'] = $cursor + self::QUERY_BATCH;

            return ['ok' => true, 'error' => '', 'done' => false, 'checkpoint' => $checkpoint];
        }

        $result = Addon::api()->submitBackfillEvents(
            Addon::baseUrl($runtimeState),
            Addon::apiKey($runtimeState),
            $runtimeState,
            $pending,
            $windowStart,
            $windowEnd
        );

        if (!$result['ok']) {
            return [
                'ok' => false,
                'error' => (string) ($result['error'] ?? 'Backfill submit failed.'),
                'done' => false,
                'checkpoint' => $checkpoint,
            ];
        }

        $acceptedCount = (int) ($result['acceptedCount'] ?? 0);
        $rejectedCount = (int) ($result['rejectedCount'] ?? 0) + (int) ($result['validationRejectedCount'] ?? 0);
        if ($acceptedCount === 0 && $rejectedCount > 0) {
            $rejectSummary = $this->summarizeBackfillRejections(
                is_array($result['rejected'] ?? null) ? $result['rejected'] : []
            );
            foreach ($pending as $index => $event) {
                Addon::queue()->markFailed(
                    (string) ($keys[$index] ?? $this->buildBackfillEventKey($event)),
                    $event,
                    $rejectSummary,
                    (string) ($event['channel'] ?? ''),
                    (string) ($event['event'] ?? ''),
                    false
                );
            }

            return [
                'ok' => false,
                'error' => $rejectSummary !== '' ? $rejectSummary : 'Burrow rejected all backfill events.',
                'done' => false,
                'checkpoint' => $checkpoint,
            ];
        }

        // Only mark accepted events as sent so rejected ones can be retried.
        $acceptedIndexes = $this->resolveAcceptedIndexes($pending, $result);
        foreach ($pending as $index => $event) {
            if ($acceptedIndexes !== [] && !in_array($index, $acceptedIndexes, true)) {
                continue;
            }
            if ($acceptedCount === 0) {
                continue;
            }
            Addon::queue()->markSent(
                (string) ($keys[$index] ?? $this->buildBackfillEventKey($event)),
                $event,
                (string) ($event['channel'] ?? ''),
                (string) ($event['event'] ?? '')
            );
        }

        $checkpoint['requested'] = (int) ($checkpoint['requested'] ?? 0) + (int) ($result['requestedCount'] ?? count($pending));
        $checkpoint['accepted'] = (int) ($checkpoint['accepted'] ?? 0) + $acceptedCount;
        $checkpoint['rejected'] = (int) ($checkpoint['rejected'] ?? 0) + $rejectedCount;
        $checkpoint['cursor'] = $cursor + self::QUERY_BATCH;

        return ['ok' => true, 'error' => '', 'done' => false, 'checkpoint' => $checkpoint];
    }

    /**
     * @return array<string,string>
     */
    public function presetOptions(): array
    {
        return [
            'last_7_days' => 'Last 7 days',
            'last_30_days' => 'Last 30 days',
            'last_90_days' => 'Last 90 days',
            'year_to_date' => 'Year to date',
            'last_365_days' => 'Past year',
            'last_730_days' => 'Two years',
            'all_time' => 'All time',
        ];
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @return list<string>
     */
    public function availableSources(array $runtimeState): array
    {
        $selected = array_values(array_filter(array_map('strval', (array) ($runtimeState['selectedIntegrations'] ?? []))));
        $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null) ? $runtimeState['integrationSettings'] : [];
        $available = [];

        if (in_array('freeform', $selected, true) && $this->hasConfiguredFormsBackfill($integrationSettings)) {
            $available[] = 'forms';
        }

        $cartthrob = is_array($integrationSettings['cartthrob'] ?? null) ? $integrationSettings['cartthrob'] : [];
        if (in_array('cartthrob', $selected, true) && (string) ($cartthrob['mode'] ?? 'off') === 'track') {
            $available[] = 'ecommerce';
        }

        return $available;
    }

    public function startBackfill(string $windowPreset = 'last_730_days', array $sources = []): array
    {
        $ensure = Addon::integrations()->ensureSourceIds([]);
        if (empty($ensure['ok'])) {
            return ['ok' => false, 'error' => (string) ($ensure['error'] ?? 'Missing projectSourceId.'), 'done' => false, 'checkpoint' => []];
        }
        $runtimeState = $ensure['runtimeState'];
        if (!Addon::canDispatch($runtimeState)) {
            return ['ok' => false, 'error' => 'Burrow is not connected.', 'done' => false, 'checkpoint' => []];
        }

        $available = $this->availableSources($runtimeState);
        if ($sources === []) {
            $sources = $available;
        } else {
            $sources = array_values(array_intersect(
                array_values(array_filter(array_map('strval', $sources))),
                $available
            ));
        }

        $checkpoint = $this->createInitialCheckpoint($runtimeState, $windowPreset, $sources);
        if ($checkpoint === null) {
            return ['ok' => false, 'error' => 'No backfill sources selected.', 'done' => false, 'checkpoint' => []];
        }

        // Always clear local bf_ dedupe keys at start so retries aren't blocked by
        // earlier runs that marked events sent after 0 accepts. Burrow still dedupes server-side.
        $this->clearAllBackfillSentKeys();

        $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null) ? $runtimeState['integrationSettings'] : [];
        $backfillState = [
            'status' => 'running',
            'windowPreset' => (string) ($checkpoint['windowPreset'] ?? $windowPreset),
            'windowStart' => (string) ($checkpoint['windowStart'] ?? ''),
            'windowEnd' => (string) ($checkpoint['windowEnd'] ?? ''),
            'sources' => (array) ($checkpoint['sources'] ?? []),
            'requested' => 0,
            'accepted' => 0,
            'rejected' => 0,
            'skippedDuplicates' => 0,
            'startedAt' => gmdate('c'),
            'completedAt' => '',
            'error' => '',
            'checkpoint' => $checkpoint,
        ];
        $integrationSettings['backfill'] = $backfillState;
        Addon::state()->saveSiteState(Addon::currentSiteId(), [], ['integrationSettings' => $integrationSettings]);

        // EE has no Craft-style queue worker for this yet — drain chunks in-request.
        $maxChunks = 50;
        $result = ['ok' => true, 'error' => '', 'done' => false, 'checkpoint' => $checkpoint];
        for ($i = 0; $i < $maxChunks; $i++) {
            $result = $this->runBackfillChunk($runtimeState, $result['checkpoint']);
            $backfillState['checkpoint'] = $result['checkpoint'];
            $backfillState['requested'] = (int) ($result['checkpoint']['requested'] ?? 0);
            $backfillState['accepted'] = (int) ($result['checkpoint']['accepted'] ?? 0);
            $backfillState['rejected'] = (int) ($result['checkpoint']['rejected'] ?? 0);
            $backfillState['skippedDuplicates'] = (int) ($result['checkpoint']['skippedDuplicates'] ?? 0);
            $backfillState['error'] = (string) ($result['error'] ?? '');

            if (empty($result['ok'])) {
                $backfillState['status'] = 'failed';
                $backfillState['completedAt'] = gmdate('c');
                $integrationSettings['backfill'] = $backfillState;
                Addon::state()->saveSiteState(Addon::currentSiteId(), [], ['integrationSettings' => $integrationSettings]);
                Addon::logs()->log('error', 'Backfill failed: ' . $backfillState['error'], 'backfill', 'system', null, $backfillState);

                return [
                    'ok' => false,
                    'error' => $result['error'],
                    'done' => false,
                    'checkpoint' => $result['checkpoint'],
                    'requested' => $backfillState['requested'],
                    'accepted' => $backfillState['accepted'],
                    'rejected' => $backfillState['rejected'],
                    'skippedDuplicates' => $backfillState['skippedDuplicates'],
                ];
            }

            if (!empty($result['done'])) {
                $backfillState['status'] = 'complete';
                $backfillState['completedAt'] = gmdate('c');
                $integrationSettings['backfill'] = $backfillState;
                Addon::state()->saveSiteState(Addon::currentSiteId(), [], ['integrationSettings' => $integrationSettings]);

                $summary = sprintf(
                    'Backfill complete: requested=%d accepted=%d rejected=%d skippedDuplicates=%d',
                    $backfillState['requested'],
                    $backfillState['accepted'],
                    $backfillState['rejected'],
                    $backfillState['skippedDuplicates']
                );
                Addon::logs()->log('info', $summary, 'backfill', 'system', null, $backfillState);

                $ok = $backfillState['accepted'] > 0
                    || $backfillState['skippedDuplicates'] > 0
                    || $backfillState['requested'] === 0;
                $error = '';
                if ($backfillState['accepted'] === 0 && $backfillState['skippedDuplicates'] === 0 && $backfillState['requested'] === 0) {
                    $error = 'No historical events found for the selected sources/window.';
                } elseif ($backfillState['accepted'] === 0 && $backfillState['skippedDuplicates'] > 0) {
                    $error = '';
                    // Already in Burrow — treat as success with informative message.
                }

                return [
                    'ok' => true,
                    'error' => $error,
                    'done' => true,
                    'checkpoint' => $result['checkpoint'],
                    'requested' => $backfillState['requested'],
                    'accepted' => $backfillState['accepted'],
                    'rejected' => $backfillState['rejected'],
                    'skippedDuplicates' => $backfillState['skippedDuplicates'],
                    'message' => $summary,
                ];
            }

            // Persist progress between chunks.
            $backfillState['status'] = 'running';
            $integrationSettings['backfill'] = $backfillState;
            Addon::state()->saveSiteState(Addon::currentSiteId(), [], ['integrationSettings' => $integrationSettings]);
        }

        $backfillState['status'] = 'running';
        $backfillState['error'] = 'Backfill paused after ' . $maxChunks . ' chunks; run again to continue.';
        $integrationSettings['backfill'] = $backfillState;
        Addon::state()->saveSiteState(Addon::currentSiteId(), [], ['integrationSettings' => $integrationSettings]);

        return [
            'ok' => true,
            'error' => $backfillState['error'],
            'done' => false,
            'checkpoint' => $result['checkpoint'],
            'requested' => $backfillState['requested'],
            'accepted' => $backfillState['accepted'],
            'rejected' => $backfillState['rejected'],
            'skippedDuplicates' => $backfillState['skippedDuplicates'],
        ];
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @return array{events:array<int,array<string,mixed>>,scanned:int}
     */
    private function fetchFormsPage(array $runtimeState, int $cursor, string $windowStart = ''): array
    {
        if (!Addon::integrations()->isFreeformInstalled() || !ee()->db->table_exists('freeform_next_submissions')) {
            return ['events' => [], 'scanned' => 0];
        }

        $adapter = new FreeformNextAdapter();
        $configs = $adapter->trackingConfigsByFormId($runtimeState);
        if ($configs === []) {
            return ['events' => [], 'scanned' => 0];
        }

        $windowTs = $windowStart !== '' ? strtotime($windowStart) : false;
        $since = $windowTs !== false
            ? gmdate('Y-m-d H:i:s', $windowTs)
            : gmdate('Y-m-d H:i:s', strtotime('-2 years'));

        $rows = ee()->db
            ->select('id, formId, dateCreated')
            ->where('dateCreated >=', $since)
            ->order_by('id', 'ASC')
            ->limit(self::QUERY_BATCH, $cursor)
            ->get('freeform_next_submissions')
            ->result_array();

        $events = [];
        foreach ($rows as $row) {
            $formId = (int) ($row['formId'] ?? 0);
            if (!isset($configs[$formId])) {
                continue;
            }
            $submission = (object) [
                'id' => (int) $row['id'],
                'formId' => $formId,
                'dateCreated' => (string) ($row['dateCreated'] ?? gmdate('c')),
            ];
            $envelope = $adapter->buildSubmissionEnvelope($submission, (object) ['id' => $formId], $configs[$formId], $runtimeState);
            if ($envelope !== []) {
                $events[] = $envelope;
            }
        }

        return ['events' => $events, 'scanned' => count($rows)];
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @return array{events:array<int,array<string,mixed>>,scanned:int}
     */
    private function fetchOrdersPage(array $runtimeState, int $cursor, string $windowStart = ''): array
    {
        if (!Addon::integrations()->isCartthrobInstalled()) {
            return ['events' => [], 'scanned' => 0];
        }

        $ordersChannelId = $this->cartthrobOrdersChannelId();
        if ($ordersChannelId <= 0 || !ee()->db->table_exists('channel_titles')) {
            return ['events' => [], 'scanned' => 0];
        }

        $query = ee()->db
            ->select('entry_id, title, status, entry_date')
            ->where('channel_id', $ordersChannelId)
            ->order_by('entry_id', 'ASC')
            ->limit(self::QUERY_BATCH, $cursor);

        $windowTs = $windowStart !== '' ? strtotime($windowStart) : false;
        if ($windowTs !== false) {
            $query->where('entry_date >=', $windowTs);
        }

        $rows = $query->get('channel_titles')->result_array();
        $fieldMap = $this->cartthrobOrderFieldMap();

        $events = [];
        foreach ($rows as $row) {
            $orderId = (string) ($row['entry_id'] ?? '');
            if ($orderId === '') {
                continue;
            }
            $entryDate = (int) ($row['entry_date'] ?? 0);
            $submittedAt = $entryDate > 0 ? gmdate('c', $entryDate) : gmdate('c');
            $totals = $this->readCartthrobOrderTotals((int) $orderId, $fieldMap);
            $built = Addon::api()->buildEcommerceOrderAndItemEvents($runtimeState, [
                'orderId' => $orderId,
                'orderTotal' => (float) ($totals['total'] ?? 0),
                'currency' => 'USD',
                'itemCount' => 0,
                'submittedAt' => $submittedAt,
                'timestamp' => $submittedAt,
                'subtotal' => (float) ($totals['subtotal'] ?? 0),
                'tax' => (float) ($totals['tax'] ?? 0),
                'shippingTotal' => (float) ($totals['shipping'] ?? 0),
                'externalEntityId' => 'ee_order_' . $orderId,
                'tags' => [
                    'provider' => 'cartthrob',
                    'orderStatus' => (string) ($row['status'] ?? ''),
                    'orderTitle' => (string) ($row['title'] ?? ''),
                ],
                'items' => [],
            ]);
            foreach ($built as $event) {
                if ($event !== []) {
                    $events[] = $event;
                }
            }
        }

        return ['events' => $events, 'scanned' => count($rows)];
    }

    private function cartthrobOrdersChannelId(): int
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

    /**
     * @return array{total:int,subtotal:int,tax:int,shipping:int}
     */
    private function cartthrobOrderFieldMap(): array
    {
        $map = ['total' => 0, 'subtotal' => 0, 'tax' => 0, 'shipping' => 0];
        if (!ee()->db->table_exists('cartthrob_settings')) {
            return $map;
        }
        $keys = [
            'total' => 'orders_total_field',
            'subtotal' => 'orders_subtotal_field',
            'tax' => 'orders_tax_field',
            'shipping' => 'orders_shipping_field',
        ];
        foreach ($keys as $alias => $settingKey) {
            $row = ee()->db
                ->select('value')
                ->where('`key`', $settingKey)
                ->limit(1)
                ->get('cartthrob_settings')
                ->row_array();
            $map[$alias] = (int) ($row['value'] ?? 0);
        }

        return $map;
    }

    /**
     * @param array{total:int,subtotal:int,tax:int,shipping:int} $fieldMap
     * @return array{total:float,subtotal:float,tax:float,shipping:float}
     */
    private function readCartthrobOrderTotals(int $entryId, array $fieldMap): array
    {
        $out = ['total' => 0.0, 'subtotal' => 0.0, 'tax' => 0.0, 'shipping' => 0.0];
        foreach ($fieldMap as $alias => $fieldId) {
            if ($fieldId <= 0) {
                continue;
            }
            $table = 'channel_data_field_' . $fieldId;
            if (!ee()->db->table_exists($table)) {
                continue;
            }
            $col = 'field_id_' . $fieldId;
            $row = ee()->db
                ->select($col)
                ->where('entry_id', $entryId)
                ->limit(1)
                ->get($table)
                ->row_array();
            if (is_array($row) && array_key_exists($col, $row)) {
                $out[$alias] = (float) $row[$col];
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $integrationSettings
     */
    private function hasConfiguredFormsBackfill(array $integrationSettings): bool
    {
        $freeform = is_array($integrationSettings['freeform'] ?? null) ? $integrationSettings['freeform'] : [];
        $forms = is_array($freeform['forms'] ?? null) ? $freeform['forms'] : [];
        foreach ($forms as $config) {
            if (!is_array($config)) {
                continue;
            }
            $mode = trim((string) ($config['mode'] ?? ''));
            if (in_array($mode, ['count_only', 'custom_fields'], true)) {
                return true;
            }
        }

        return false;
    }

    private function windowStartForPreset(string $preset): string
    {
        $preset = trim($preset);

        return match ($preset) {
            'last_7_days', '7d' => gmdate('c', strtotime('-7 days')),
            'last_30_days', '30d' => gmdate('c', strtotime('-30 days')),
            'last_90_days', '90d' => gmdate('c', strtotime('-90 days')),
            'year_to_date' => gmdate('Y') . '-01-01T00:00:00+00:00',
            'last_365_days', '1y' => gmdate('c', strtotime('-365 days')),
            'last_730_days', '2y' => gmdate('c', strtotime('-730 days')),
            'all_time' => '1970-01-01T00:00:00Z',
            default => gmdate('c', strtotime('-30 days')),
        };
    }

    /**
     * @param array<string,mixed> $event
     */
    private function buildBackfillEventKey(array $event): string
    {
        return 'bf_' . hash('sha256', json_encode([
            'channel' => $event['channel'] ?? '',
            'event' => $event['event'] ?? '',
            'externalEventId' => $event['externalEventId'] ?? '',
            'timestamp' => $event['timestamp'] ?? '',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<int,array<string,mixed>> $events
     * @param array<string,mixed> $result
     * @return list<int>
     */
    private function resolveAcceptedIndexes(array $events, array $result): array
    {
        $acceptedRows = is_array($result['accepted'] ?? null) ? $result['accepted'] : [];
        $indexes = [];
        foreach ($acceptedRows as $row) {
            if (!is_array($row) || !array_key_exists('index', $row)) {
                continue;
            }
            $indexes[] = (int) $row['index'];
        }
        $indexes = array_values(array_unique($indexes));
        $acceptedCount = (int) ($result['acceptedCount'] ?? 0);
        $rejectedCount = (int) ($result['rejectedCount'] ?? 0) + (int) ($result['validationRejectedCount'] ?? 0);
        if ($indexes === [] && $acceptedCount > 0 && $rejectedCount === 0 && count($events) > 0) {
            return range(0, count($events) - 1);
        }

        return $indexes;
    }

    /**
     * @param array<int,array<string,mixed>> $rejectedRows
     */
    private function summarizeBackfillRejections(array $rejectedRows): string
    {
        foreach ($rejectedRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $message = trim((string) ($row['message'] ?? $row['reason'] ?? ''));
            if ($message !== '') {
                return $message;
            }
        }

        return 'Burrow rejected all backfill events.';
    }

    private function clearAllBackfillSentKeys(): void
    {
        try {
            if (!ee()->db->table_exists('burrow_outbox_sent')) {
                return;
            }
            ee()->db->like('event_key', 'bf_', 'after')->delete('burrow_outbox_sent');
        } catch (\Throwable) {
        }
    }
}
