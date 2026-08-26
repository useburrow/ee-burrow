<?php

namespace Burrow\Addons\Burrow\Queue\Jobs;

use Burrow\Addons\Burrow\Services\Addon;

class CleanupOutboxRetentionJob
{
    /**
     * @param mixed $job
     * @param string|array<string,mixed> $payload
     */
    public function fire($job, string|array $payload = []): bool
    {
        $data = is_array($payload) ? $payload : [];
        $days = (int) ($data['days'] ?? 30);
        Addon::queue()->cleanupSentAndFailed($days);
        $this->deleteJob($job);

        return true;
    }

    public function handle(int $days = 30): void
    {
        Addon::queue()->cleanupSentAndFailed($days);
    }

    private function deleteJob(mixed $job): void
    {
        if (is_object($job) && method_exists($job, 'delete')) {
            $job->delete();
        }
    }
}
