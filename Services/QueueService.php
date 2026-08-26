<?php

namespace Burrow\Addons\Burrow\Services;

use Burrow\Addons\Burrow\Queue\Jobs\DeliverOutboxRowJob;

class QueueService
{
    public const DEFAULT_MAX_ATTEMPTS = 6;

    private const OUTBOX_TABLE = 'burrow_outbox';
    private const SENT_TABLE = 'burrow_outbox_sent';

    /**
     * @param array<string,mixed> $payload
     */
    public function enqueue(string $eventKey, array $payload, string $channel = '', string $eventName = '', int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS): bool
    {
        try {
            $routing = $this->routingFromPayload($payload);
            $id = bin2hex(random_bytes(16));
            ee()->db->insert(self::OUTBOX_TABLE, [
                'id' => $id,
                'event_key' => $eventKey,
                'channel' => $channel !== '' ? $channel : null,
                'event_name' => $eventName !== '' ? $eventName : null,
                'status' => 'pending',
                'attempt_count' => 0,
                'max_attempts' => max(1, $maxAttempts),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'project_id' => $routing['projectId'],
                'site_id' => $routing['siteId'],
                'last_error' => null,
                'next_attempt_at' => null,
                'sent_at' => null,
                'created_at' => gmdate('Y-m-d H:i:s'),
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<string,int>
     */
    public function stats(): array
    {
        $stats = ['pending' => 0, 'retrying' => 0, 'sent' => 0, 'failed' => 0];
        foreach (array_keys($stats) as $status) {
            $stats[$status] = (int) ee()->db->where('status', $status)->count_all_results(self::OUTBOX_TABLE);
        }

        return $stats;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function listRows(?string $status = null, int $limit = 50, int $offset = 0): array
    {
        ee()->db->select('id, event_key, channel, event_name, status, attempt_count, max_attempts, last_error, project_id, site_id, sent_at, created_at, updated_at');
        $status = $status !== null ? trim($status) : '';
        if ($status !== '' && $status !== 'all') {
            ee()->db->where('status', $status);
        }

        return ee()->db
            ->order_by('created_at', 'DESC')
            ->limit(max(1, $limit), max(0, $offset))
            ->get(self::OUTBOX_TABLE)
            ->result_array();
    }

    public function countRows(?string $status = null): int
    {
        $status = $status !== null ? trim($status) : '';
        if ($status !== '' && $status !== 'all') {
            ee()->db->where('status', $status);
        }

        return (int) ee()->db->count_all_results(self::OUTBOX_TABLE);
    }

    public function deleteRow(string $id): bool
    {
        $id = trim($id);
        if ($id === '') {
            return false;
        }

        return (bool) ee()->db->where('id', $id)->delete(self::OUTBOX_TABLE);
    }

    public function wasSent(string $eventKey): bool
    {
        $eventKey = trim($eventKey);
        if ($eventKey === '') {
            return false;
        }

        return (int) ee()->db->where('event_key', $eventKey)->count_all_results(self::SENT_TABLE) > 0;
    }

    /**
     * @param array<int,string> $eventKeys
     * @return array<string,true>
     */
    public function sentKeysAmong(array $eventKeys): array
    {
        $keys = array_values(array_filter(array_map('strval', $eventKeys)));
        if ($keys === []) {
            return [];
        }

        $rows = ee()->db->select('event_key')->where_in('event_key', $keys)->get(self::SENT_TABLE)->result_array();
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row['event_key']] = true;
        }

        return $found;
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function markSent(string $eventKey, array $payload, string $channel = '', string $eventName = ''): bool
    {
        $ok = $this->upsertDeliveryRecord($eventKey, $payload, $channel, $eventName, 'sent', null, gmdate('Y-m-d H:i:s'), false);
        if (!$ok) {
            return false;
        }

        try {
            $now = gmdate('Y-m-d H:i:s');
            $existing = ee()->db->where('event_key', $eventKey)->count_all_results(self::SENT_TABLE);
            if ($existing > 0) {
                ee()->db->where('event_key', $eventKey)->update(self::SENT_TABLE, ['sent_at' => $now]);
            } else {
                ee()->db->insert(self::SENT_TABLE, ['event_key' => $eventKey, 'sent_at' => $now]);
            }
        } catch (\Throwable) {
        }

        return true;
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function markFailed(string $eventKey, array $payload, string $error, string $channel = '', string $eventName = '', bool $scheduleAutoRetry = true): bool
    {
        return $this->upsertDeliveryRecord($eventKey, $payload, $channel, $eventName, 'failed', $error, null, $scheduleAutoRetry);
    }

    public function retryNow(string $id): bool
    {
        $ok = (bool) ee()->db->where('id', $id)->update(self::OUTBOX_TABLE, [
            'status' => 'pending',
            'attempt_count' => 0,
            'last_error' => null,
            'next_attempt_at' => null,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        if ($ok && Addon::canDispatch()) {
            $this->dispatchDeliveryJob($id, 0);
        }

        return $ok;
    }

    public function retryAllFailed(): int
    {
        $rows = ee()->db->select('id')->where('status', 'failed')->get(self::OUTBOX_TABLE)->result_array();
        $count = 0;
        foreach ($rows as $row) {
            if ($this->retryNow((string) $row['id'])) {
                $count++;
            }
        }

        return $count;
    }

    public function deliverOutboxRow(string $outboxId): bool
    {
        $row = ee()->db->where('id', $outboxId)->get(self::OUTBOX_TABLE)->row_array();
        if (!is_array($row)) {
            return false;
        }

        $status = trim((string) ($row['status'] ?? ''));
        if (!in_array($status, ['pending', 'retrying'], true)) {
            return false;
        }

        $payload = json_decode((string) ($row['payload'] ?? ''), true);
        if (!is_array($payload) || empty($payload['event']) || empty($payload['channel'])) {
            return false;
        }

        $eventKey = trim((string) ($row['event_key'] ?? ''));
        if ($eventKey === '') {
            return false;
        }

        $projectId = trim((string) ($row['project_id'] ?? ''));
        $siteId = isset($row['site_id']) ? (int) $row['site_id'] : null;
        $runtimeState = Addon::state()->resolveRuntimeStateForDelivery($projectId !== '' ? $projectId : null, $siteId > 0 ? $siteId : null);
        if (!Addon::canDispatch($runtimeState)) {
            $this->markFailed($eventKey, $payload, 'Missing Burrow connection or credentials.', (string) ($row['channel'] ?? ''), (string) ($row['event_name'] ?? ''), false);

            return false;
        }

        $result = Addon::api()->publishEvents(Addon::baseUrl($runtimeState), Addon::apiKey($runtimeState), $runtimeState, [$payload]);
        $channel = trim((string) ($row['channel'] ?? ''));
        $eventName = trim((string) ($row['event_name'] ?? ''));
        if ($result['ok']) {
            $this->markSent($eventKey, $payload, $channel, $eventName);

            return true;
        }

        $this->markFailed($eventKey, $payload, trim((string) ($result['error'] ?? 'Outbox publish failed.')), $channel, $eventName);

        return false;
    }

    public function processDueRows(int $limit = 25): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $rows = ee()->db
            ->group_start()
            ->where('status', 'pending')
            ->or_group_start()
            ->where('status', 'retrying')
            ->where('next_attempt_at <=', $now)
            ->group_end()
            ->group_end()
            ->order_by('created_at', 'ASC')
            ->limit(max(1, $limit))
            ->get(self::OUTBOX_TABLE)
            ->result_array();

        $processed = 0;
        foreach ($rows as $row) {
            if ($this->deliverOutboxRow((string) $row['id'])) {
                $processed++;
            }
        }

        return $processed;
    }

    public function cleanupSentAndFailed(int $days): int
    {
        if ($days === 0) {
            $deleted = (int) ee()->db->where_in('status', ['sent', 'failed'])->count_all_results(self::OUTBOX_TABLE);
            ee()->db->where_in('status', ['sent', 'failed'])->delete(self::OUTBOX_TABLE);
            ee()->db->truncate(self::SENT_TABLE);

            return $deleted;
        }

        $days = max(1, $days);
        $cutoff = gmdate('Y-m-d H:i:s', strtotime('-' . $days . ' days'));
        ee()->db->where_in('status', ['sent', 'failed'])->where('updated_at <', $cutoff)->delete(self::OUTBOX_TABLE);
        ee()->db->where('sent_at <', $cutoff)->delete(self::SENT_TABLE);

        return (int) ee()->db->affected_rows();
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function upsertDeliveryRecord(
        string $eventKey,
        array $payload,
        string $channel,
        string $eventName,
        string $status,
        ?string $lastError,
        ?string $sentAt,
        bool $scheduleAutoRetry
    ): bool {
        $eventKey = trim($eventKey);
        if ($eventKey === '') {
            return false;
        }

        $row = ee()->db->where('event_key', $eventKey)->get(self::OUTBOX_TABLE)->row_array();
        $now = gmdate('Y-m-d H:i:s');
        $routing = $this->routingFromPayload($payload);

        if (!is_array($row)) {
            $id = bin2hex(random_bytes(16));
            $attemptCount = 1;
            $newStatus = $status === 'sent' ? 'sent' : (($scheduleAutoRetry && Addon::canDispatch() && $attemptCount < self::DEFAULT_MAX_ATTEMPTS) ? 'retrying' : 'failed');
            ee()->db->insert(self::OUTBOX_TABLE, [
                'id' => $id,
                'event_key' => $eventKey,
                'channel' => $channel !== '' ? $channel : null,
                'event_name' => $eventName !== '' ? $eventName : null,
                'status' => $newStatus,
                'attempt_count' => $attemptCount,
                'max_attempts' => self::DEFAULT_MAX_ATTEMPTS,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'project_id' => $routing['projectId'],
                'site_id' => $routing['siteId'],
                'last_error' => $lastError,
                'next_attempt_at' => null,
                'sent_at' => $sentAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if ($status !== 'sent' && $newStatus === 'retrying') {
                $this->dispatchDeliveryJob($id, $attemptCount);
            }

            return true;
        }

        $id = (string) $row['id'];
        $prevAttempts = (int) ($row['attempt_count'] ?? 0);
        $attemptCount = $status === 'sent' ? max(1, $prevAttempts) : $prevAttempts + 1;
        $storedMax = max((int) ($row['max_attempts'] ?? 1), self::DEFAULT_MAX_ATTEMPTS);

        if ($status === 'sent') {
            $newStatus = 'sent';
        } elseif (!$scheduleAutoRetry || !Addon::canDispatch() || $attemptCount >= $storedMax) {
            $newStatus = 'failed';
        } else {
            $newStatus = 'retrying';
        }

        ee()->db->where('id', $id)->update(self::OUTBOX_TABLE, [
            'channel' => $channel !== '' ? $channel : null,
            'event_name' => $eventName !== '' ? $eventName : null,
            'status' => $newStatus,
            'attempt_count' => $attemptCount,
            'max_attempts' => $storedMax,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'project_id' => $routing['projectId'] ?? ($row['project_id'] ?? null),
            'site_id' => $routing['siteId'] ?? ($row['site_id'] ?? null),
            'last_error' => $status === 'sent' ? null : $lastError,
            'next_attempt_at' => $newStatus === 'retrying' ? gmdate('Y-m-d H:i:s', time() + min(600, 30 * max(1, $attemptCount))) : null,
            'sent_at' => $sentAt,
            'updated_at' => $now,
        ]);

        if ($newStatus === 'retrying') {
            $this->dispatchDeliveryJob($id, $attemptCount);
        }

        return true;
    }

    private function dispatchDeliveryJob(string $outboxId, int $attemptCountAfterFailure): void
    {
        $delay = min(600, 30 * max(1, $attemptCountAfterFailure));
        if (Addon::queueBridge()->push(DeliverOutboxRowJob::class, ['outboxId' => $outboxId], $delay)) {
            return;
        }
        // Fallback: next CP hit or cron action will process due rows.
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{projectId:?string,siteId:?int}
     */
    private function routingFromPayload(array $payload): array
    {
        $projectId = trim((string) ($payload['projectId'] ?? $payload['_burrowProjectId'] ?? ''));
        $siteId = (int) ($payload['_burrowSiteId'] ?? 0);

        return [
            'projectId' => $projectId !== '' ? $projectId : null,
            'siteId' => $siteId > 0 ? $siteId : null,
        ];
    }
}
