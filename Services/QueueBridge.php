<?php

namespace Burrow\Addons\Burrow\Services;

final class QueueBridge
{
    public function isAvailable(): bool
    {
        try {
            $addon = ee('Addon')->get('queue');

            return $addon && method_exists($addon, 'isInstalled') && $addon->isInstalled();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param class-string $jobClass
     * @param array<string,mixed> $payload
     */
    public function push(string $jobClass, array $payload, int $delaySeconds = 0): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        try {
            if ($delaySeconds > 0 && method_exists(ee('queue:QueueManager'), 'later')) {
                ee('queue:QueueManager')->later($delaySeconds, $jobClass, $payload);
            } else {
                ee('queue:QueueManager')->push($jobClass, $payload);
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
