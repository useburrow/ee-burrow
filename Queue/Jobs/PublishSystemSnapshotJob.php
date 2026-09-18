<?php

namespace Burrow\Addons\Burrow\Queue\Jobs;

use Burrow\Addons\Burrow\Services\Addon;

class PublishSystemSnapshotJob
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

        $systemJobs['snapshotQueuedAt'] = '';
        $systemJobs['snapshotLastAttemptAt'] = gmdate('c');

        if (empty($runtimeState['onboardingCompleted']) || !Addon::canDispatch($runtimeState)) {
            $systemJobs['snapshotLastError'] = 'Missing Burrow connection/routing context.';
            $this->persistSystemJobs($integrationSettings, $systemJobs);
            Addon::logs()->log('warning', 'Scheduled snapshot publish failed', 'system', 'system', null, [
                'error' => $systemJobs['snapshotLastError'],
            ]);

            return ['ok' => false, 'error' => $systemJobs['snapshotLastError']];
        }

        if (Addon::snapshot()->wasPublishedRecently($runtimeState)) {
            $systemJobs['snapshotLastError'] = '';
            $this->persistSystemJobs($integrationSettings, $systemJobs);

            return ['ok' => true, 'error' => ''];
        }

        $result = Addon::snapshot()->publishSnapshot($runtimeState);
        if (!empty($result['ok'])) {
            // publishSnapshot already stamps snapshotLastRunAt; clear queue marker + error.
            $fresh = Addon::state()->getSiteState(Addon::currentSiteId());
            $settings = is_array($fresh['integrationSettings'] ?? null) ? $fresh['integrationSettings'] : $integrationSettings;
            $jobs = is_array($settings['systemJobs'] ?? null) ? $settings['systemJobs'] : $systemJobs;
            $jobs['snapshotQueuedAt'] = '';
            $jobs['snapshotLastError'] = '';
            if (trim((string) ($jobs['snapshotLastRunAt'] ?? '')) === '') {
                $jobs['snapshotLastRunAt'] = gmdate('c');
            }
            $this->persistSystemJobs($settings, $jobs);
            Addon::logs()->log('info', 'Scheduled snapshot published', 'system', 'system');

            return ['ok' => true, 'error' => ''];
        }

        $error = trim((string) ($result['error'] ?? ''));
        $systemJobs['snapshotLastError'] = $error !== '' ? $error : 'Snapshot publish failed.';
        $this->persistSystemJobs($integrationSettings, $systemJobs);
        Addon::logs()->log('warning', 'Scheduled snapshot publish failed', 'system', 'system', null, [
            'error' => $systemJobs['snapshotLastError'],
        ]);

        return ['ok' => false, 'error' => $systemJobs['snapshotLastError']];
    }

    /**
     * @param array<string,mixed> $integrationSettings
     * @param array<string,mixed> $systemJobs
     */
    private function persistSystemJobs(array $integrationSettings, array $systemJobs): void
    {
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
