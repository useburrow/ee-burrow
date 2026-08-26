<?php

namespace Burrow\Addons\Burrow\Services;

class EventLogService
{
    private const TABLE = 'burrow_event_logs';

    /**
     * @param array<string,mixed> $context
     */
    public function log(string $type, string $message, string $provider = '', string $channel = '', ?string $eventKey = null, array $context = []): void
    {
        try {
            ee()->db->insert(self::TABLE, [
                'type' => $type !== '' ? $type : 'info',
                'provider' => $provider !== '' ? $provider : null,
                'channel' => $channel !== '' ? $channel : null,
                'eventKey' => $eventKey,
                'message' => $message,
                'context' => json_encode($context, JSON_THROW_ON_ERROR),
                'dateCreated' => gmdate('Y-m-d H:i:s'),
                'dateUpdated' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Logging must never break ingestion.
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function recent(int $limit = 50): array
    {
        $rows = ee()->db
            ->order_by('dateCreated', 'DESC')
            ->limit(max(1, $limit))
            ->get(self::TABLE)
            ->result_array();

        return is_array($rows) ? $rows : [];
    }
}
