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
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (empty($runtimeState['onboardingCompleted']) || !Addon::canDispatch($runtimeState)) {
            $this->deleteJob($job);

            return true;
        }
        if (Addon::snapshot()->wasPublishedRecently($runtimeState)) {
            $this->deleteJob($job);

            return true;
        }

        Addon::snapshot()->publishSnapshot($runtimeState);
        $this->deleteJob($job);

        return true;
    }

    public function handle(): void
    {
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (Addon::canDispatch($runtimeState)) {
            Addon::snapshot()->publishSnapshot($runtimeState);
        }
    }

    private function deleteJob(mixed $job): void
    {
        if (is_object($job) && method_exists($job, 'delete')) {
            $job->delete();
        }
    }
}
