<?php

namespace Burrow\Addons\Burrow\Queue\Jobs;

use Burrow\Addons\Burrow\Services\Addon;

class DeliverOutboxRowJob
{
    public string $outboxId = '';

    /**
     * @param mixed $job
     * @param string|array<string,mixed> $payload
     */
    public function fire($job, string|array $payload): bool
    {
        $data = is_array($payload) ? $payload : [];
        $outboxId = trim((string) ($data['outboxId'] ?? $this->outboxId ?? ''));
        if ($outboxId === '') {
            if (is_object($job) && method_exists($job, 'delete')) {
                $job->delete();
            }

            return true;
        }

        Addon::queue()->deliverOutboxRow($outboxId);
        if (is_object($job) && method_exists($job, 'delete')) {
            $job->delete();
        }

        return true;
    }

    public function handle(string $outboxId = ''): void
    {
        $id = trim($outboxId !== '' ? $outboxId : $this->outboxId);
        if ($id !== '') {
            Addon::queue()->deliverOutboxRow($id);
        }
    }
}
