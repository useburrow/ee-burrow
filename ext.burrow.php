<?php

require PATH_THIRD . 'burrow/config.php';

use Burrow\Addons\Burrow\Queue\Jobs\CleanupOutboxRetentionJob;
use Burrow\Addons\Burrow\Queue\Jobs\DetectAbandonedCartsJob;
use Burrow\Addons\Burrow\Queue\Jobs\PublishSystemHeartbeatJob;
use Burrow\Addons\Burrow\Queue\Jobs\PublishSystemSnapshotJob;
use Burrow\Addons\Burrow\Services\Addon;
use ExpressionEngine\Service\Addon\Installer;

class Burrow_ext extends Installer
{
    public $name = BURROW_NAME;
    public $version = BURROW_VERSION;
    public $description = BURROW_DESC;

    /** @var array<int,array<string,mixed>> */
    public $methods = [];

    public function __construct($settings = [])
    {
        parent::__construct($settings);
        $this->methods = [
            ['class' => __CLASS__, 'method' => 'freeform_next_form_after_submit', 'hook' => 'freeform_next_form_after_submit', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'freeform_next_submission_after_save', 'hook' => 'freeform_next_submission_after_save', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_add_to_cart_end', 'hook' => 'cartthrob_add_to_cart_end', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_delete_from_cart_end', 'hook' => 'cartthrob_delete_from_cart_end', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_checkout_action_start', 'hook' => 'cartthrob_checkout_action_start', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_save_customer_info_end', 'hook' => 'cartthrob_save_customer_info_end', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_on_authorize', 'hook' => 'cartthrob_on_authorize', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_on_decline', 'hook' => 'cartthrob_on_decline', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_on_fail', 'hook' => 'cartthrob_on_fail', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_order_created', 'hook' => 'cartthrob_order_created', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'cartthrob_on_post_refund_attempt', 'hook' => 'cartthrob_on_post_refund_attempt', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'after_channel_entry_update', 'hook' => 'after_channel_entry_update', 'priority' => 10, 'version' => BURROW_VERSION, 'enabled' => 'y'],
            ['class' => __CLASS__, 'method' => 'sessions_end', 'hook' => 'sessions_end', 'priority' => 5, 'version' => BURROW_VERSION, 'enabled' => 'y'],
        ];
    }

    public function activate_extension(): void
    {
        parent::activate_extension();
    }

    public function freeform_next_form_after_submit(mixed $form = null, mixed $submission = null): void
    {
        try {
            Addon::forms()->handleFormAfterSubmit($form, $submission);
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'freeform_next', 'forms');
        }
    }

    public function freeform_next_submission_after_save(mixed $submission = null, mixed $isNew = null): void
    {
        try {
            Addon::forms()->handleSubmissionAfterSave($submission, $isNew);
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'freeform_next', 'forms');
        }
    }

    public function cartthrob_add_to_cart_end(mixed $item = null): void
    {
        try {
            Addon::commerce()->handleAddToCartEnd($item);
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function cartthrob_delete_from_cart_end(): void
    {
        try {
            Addon::commerce()->handleDeleteFromCartEnd();
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function cartthrob_checkout_action_start(): void
    {
        try {
            Addon::commerce()->handleCheckoutActionStart();
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function cartthrob_save_customer_info_end(): void
    {
        try {
            Addon::commerce()->handleSaveCustomerInfoEnd();
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function cartthrob_on_authorize(): void
    {
        try {
            Addon::commerce()->handleOnAuthorize();
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function cartthrob_on_decline(): void
    {
        try {
            Addon::commerce()->handleOnDecline();
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function cartthrob_on_fail(): void
    {
        try {
            Addon::commerce()->handleOnFail();
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function cartthrob_order_created(mixed $order = null, mixed $cartmeta = null): void
    {
        try {
            Addon::commerce()->handleOrderCreated($order, $cartmeta);
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function cartthrob_on_post_refund_attempt(mixed $result = null, mixed $transactionId = null, mixed $amount = null): void
    {
        try {
            Addon::commerce()->handlePostRefundAttempt($result, $transactionId, $amount);
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function after_channel_entry_update(mixed $entry = null, mixed $values = null, mixed $modified = null): void
    {
        try {
            if (!is_object($entry)) {
                return;
            }
            Addon::commerce()->handleOrderEntryStatusChange(
                $entry,
                is_array($values) ? $values : [],
                $modified
            );
        } catch (\Throwable $e) {
            Addon::logs()->log('warning', $e->getMessage(), 'cartthrob', 'ecommerce');
        }
    }

    public function sessions_end(): void
    {
        try {
            $this->maybeScheduleSystemJobs();
            Addon::queue()->processDueRows(10);
        } catch (\Throwable) {
        }
    }

    public function update_extension($current = ''): bool
    {
        if ($current === '' || $current === $this->version) {
            return false;
        }

        // Re-register hooks so new methods (e.g. after_channel_entry_update) are installed.
        ee()->db->where('class', __CLASS__)->delete('extensions');
        $this->activate_extension();

        return true;
    }

    public function disable_extension(): void
    {
        parent::disable_extension();
    }

    private function maybeScheduleSystemJobs(): void
    {
        $runtimeState = Addon::state()->getSiteState(Addon::currentSiteId());
        if (empty($runtimeState['onboardingCompleted']) || !Addon::canDispatch($runtimeState)) {
            return;
        }

        $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null) ? $runtimeState['integrationSettings'] : [];
        $systemJobs = is_array($integrationSettings['systemJobs'] ?? null) ? $integrationSettings['systemJobs'] : [];
        $now = time();
        $bridge = Addon::queueBridge();

        // Craft-parity: weekly snapshot. Stamp queuedAt when enqueued; lastRunAt only after publish succeeds.
        // queuedAt gate prevents flooding BoldMinded Queue when the worker has not drained yet.
        if ($this->shouldQueueSystemJob($systemJobs, 'snapshotLastRunAt', 'snapshotQueuedAt', 7 * 24 * 3600, 1800)) {
            if ($bridge->push(PublishSystemSnapshotJob::class, [])) {
                $systemJobs['snapshotQueuedAt'] = gmdate('c', $now);
            } elseif (!Addon::snapshot()->wasPublishedRecently($runtimeState)) {
                Addon::snapshot()->publishSnapshot($runtimeState);
                $systemJobs = $this->reloadSystemJobs($systemJobs);
            }
        }

        // Craft-parity: hourly heartbeat. Stamp queuedAt when enqueued; lastRunAt only after publish succeeds.
        if ($this->shouldQueueSystemJob($systemJobs, 'heartbeatLastRunAt', 'heartbeatQueuedAt', 3600, 900)) {
            if ($bridge->push(PublishSystemHeartbeatJob::class, [])) {
                $systemJobs['heartbeatQueuedAt'] = gmdate('c', $now);
            } else {
                (new PublishSystemHeartbeatJob())->handle();
                $systemJobs = $this->reloadSystemJobs($systemJobs);
            }
        }

        if ($this->shouldRunJob($systemJobs, 'abandonedCartLastRunAt', 1800)) {
            if ($bridge->push(DetectAbandonedCartsJob::class, [])) {
                $systemJobs['abandonedCartLastRunAt'] = gmdate('c', $now);
            } else {
                (new DetectAbandonedCartsJob())->handle();
                $systemJobs['abandonedCartLastRunAt'] = gmdate('c', $now);
            }
        }

        if ($this->shouldRunJob($systemJobs, 'outboxCleanupLastRunAt', 86400)) {
            if ($bridge->push(CleanupOutboxRetentionJob::class, ['days' => 30])) {
                $systemJobs['outboxCleanupLastRunAt'] = gmdate('c', $now);
            } else {
                Addon::queue()->cleanupSentAndFailed(30);
                $systemJobs['outboxCleanupLastRunAt'] = gmdate('c', $now);
            }
        }

        $integrationSettings['systemJobs'] = $systemJobs;
        Addon::state()->saveSiteState(Addon::currentSiteId(), ['integrationSettings' => $integrationSettings]);
    }

    /**
     * @param array<string,mixed> $systemJobs
     */
    private function shouldRunJob(array $systemJobs, string $key, int $intervalSeconds): bool
    {
        $last = trim((string) ($systemJobs[$key] ?? ''));
        if ($last === '') {
            return true;
        }
        $timestamp = strtotime($last);

        return $timestamp === false || (time() - $timestamp) >= $intervalSeconds;
    }

    /**
     * Queue when last successful run is due AND any in-flight queued marker is stale.
     *
     * @param array<string,mixed> $systemJobs
     */
    private function shouldQueueSystemJob(
        array $systemJobs,
        string $lastRunKey,
        string $queuedKey,
        int $intervalSeconds,
        int $queuedStaleSeconds
    ): bool {
        $now = time();
        $lastRun = $this->timestampFromState((string) ($systemJobs[$lastRunKey] ?? ''));
        $queued = $this->timestampFromState((string) ($systemJobs[$queuedKey] ?? ''));

        $due = $lastRun === 0 || ($now - $lastRun) >= $intervalSeconds;
        $notInFlight = $queued === 0 || ($now - $queued) > $queuedStaleSeconds;

        return $due && $notInFlight;
    }

    /**
     * @param array<string,mixed> $fallback
     * @return array<string,mixed>
     */
    private function reloadSystemJobs(array $fallback): array
    {
        $state = Addon::state()->getSiteState(Addon::currentSiteId());
        $settings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];
        $jobs = is_array($settings['systemJobs'] ?? null) ? $settings['systemJobs'] : [];

        return $jobs !== [] ? $jobs : $fallback;
    }

    private function timestampFromState(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? 0 : $timestamp;
    }
}
