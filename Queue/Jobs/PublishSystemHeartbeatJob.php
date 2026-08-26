<?php

namespace Burrow\Addons\Burrow\Queue\Jobs;

use Burrow\Addons\Burrow\Services\Addon;

class PublishSystemHeartbeatJob
{
    /**
     * @param mixed $job
     * @param string|array<string,mixed> $payload
     */
    public function fire($job, string|array $payload = []): bool
    {
        $this->publish();
        $this->deleteJob($job);

        return true;
    }

    public function handle(): void
    {
        $this->publish();
    }

    /**
     * @return array{ok:bool,error:string}
     */
    private function publish(): array
    {
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null)
            ? $runtimeState['integrationSettings']
            : [];
        $systemJobs = is_array($integrationSettings['systemJobs'] ?? null)
            ? $integrationSettings['systemJobs']
            : [];

        $systemJobs['heartbeatQueuedAt'] = '';
        $systemJobs['heartbeatLastAttemptAt'] = gmdate('c');

        if (!Addon::canDispatch($runtimeState)) {
            $systemJobs['heartbeatLastError'] = 'Missing Burrow connection/routing context.';
            $this->persistSystemJobs($integrationSettings, $systemJobs);
            Addon::logs()->log('warning', 'Scheduled heartbeat publish failed', 'system', 'system', null, [
                'error' => $systemJobs['heartbeatLastError'],
            ]);

            return ['ok' => false, 'error' => $systemJobs['heartbeatLastError']];
        }

        $started = microtime(true);
        $result = Addon::api()->publishSystemHeartbeat(
            Addon::baseUrl($runtimeState),
            Addon::apiKey($runtimeState),
            $runtimeState,
            (microtime(true) - $started) * 1000
        );

        if (!empty($result['ok'])) {
            $systemJobs['heartbeatLastRunAt'] = gmdate('c');
            $systemJobs['heartbeatLastError'] = '';
            $this->persistSystemJobs($integrationSettings, $systemJobs);
            Addon::logs()->log('info', 'Scheduled heartbeat published', 'system', 'system');

            return ['ok' => true, 'error' => ''];
        }

        $error = trim((string) ($result['error'] ?? ''));
        $systemJobs['heartbeatLastError'] = $error !== '' ? $error : 'Heartbeat publish failed.';
        $this->persistSystemJobs($integrationSettings, $systemJobs);
        Addon::logs()->log('warning', 'Scheduled heartbeat publish failed', 'system', 'system', null, [
            'error' => $systemJobs['heartbeatLastError'],
        ]);

        return ['ok' => false, 'error' => $systemJobs['heartbeatLastError']];
    }

    /**
     * @param array<string,mixed> $integrationSettings
     * @param array<string,mixed> $systemJobs
     */
    private function persistSystemJobs(array $integrationSettings, array $systemJobs): void
    {
        // Reload so we do not overwrite fresher install/site fields with a stale snapshot.
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        $settings = is_array($runtimeState['integrationSettings'] ?? null)
            ? $runtimeState['integrationSettings']
            : $integrationSettings;
        $settings['systemJobs'] = $systemJobs;
        Addon::state()->saveSiteState(Addon::currentSiteId(), [
            'integrationSettings' => $settings,
        ]);
    }

    private function deleteJob(mixed $job): void
    {
        if (is_object($job) && method_exists($job, 'delete')) {
            $job->delete();
        }
    }
}
