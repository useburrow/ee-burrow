#!/usr/bin/env php
<?php
/**
 * Static contract QA for EE Burrow vs Craft-parity acceptance checklist.
 *
 *   php scripts/qa_static_contract.php
 *
 * Exit 0 = no FAIL; exit 1 = FAIL present.
 * Does not call Burrow SaaS or exercise the EE CP (those stay manual).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$fail = 0;
$pass = 0;

function check(string $id, bool $ok, string $detail = ''): void
{
    global $fail, $pass;
    if ($ok) {
        $pass++;
        echo "PASS  {$id}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
        return;
    }
    $fail++;
    echo "FAIL  {$id}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
}

function read(string $path): string
{
    return is_readable($path) ? (string) file_get_contents($path) : '';
}

$composer = json_decode(read($root . '/composer.json'), true) ?: [];
$lock = json_decode(read($root . '/composer.lock'), true) ?: [];
$sdk = $lock['packages'][0] ?? [];

check('1.php_floor', ($composer['require']['php'] ?? '') === '^8.2', (string) ($composer['require']['php'] ?? 'missing'));
check('1.sdk_require', isset($composer['require']['useburrow/sdk-php']), (string) ($composer['require']['useburrow/sdk-php'] ?? ''));
check('1.no_path_repo', empty($composer['repositories']), 'Packagist-only');
check('1.sdk_dist_not_path', ($sdk['name'] ?? '') === 'useburrow/sdk-php' && ($sdk['dist']['type'] ?? '') !== 'path', (string) ($sdk['version'] ?? '') . '/' . (string) ($sdk['dist']['type'] ?? ''));
check('1.addon_files', is_readable($root . '/addon.setup.php') && is_readable($root . '/upd.burrow.php') && is_readable($root . '/ext.burrow.php'));

$addonPhp = read($root . '/Services/Addon.php');
$config = read($root . '/config.php');
check('2.env_BURROW_BASE_URL', str_contains($addonPhp, 'BURROW_BASE_URL'), 'Addon::baseUrl must honor env');
check('2.env_BURROW_API_KEY', str_contains($addonPhp, 'BURROW_API_KEY'), 'Addon::apiKey must honor env');
check('2.event_source', str_contains($config, 'expressionengine-plugin'));

$snap = read($root . '/Services/SystemSnapshotService.php');
$ext = read($root . '/ext.burrow.php');
check('3.cms_name', str_contains($snap, "'expressionengine'"));
check('3.heartbeat_job', is_readable($root . '/Queue/Jobs/PublishSystemHeartbeatJob.php'));
check('3.snapshot_job', is_readable($root . '/Queue/Jobs/PublishSystemSnapshotJob.php'));
check('3.heartbeat_queuedAt_gate', (bool) preg_match('/shouldQueueSystemJob\([^\)]*heartbeatLastRunAt[^\)]*heartbeatQueuedAt/', $ext));
check('3.snapshot_queuedAt_gate', (bool) preg_match('/shouldQueueSystemJob\([^\)]*snapshotLastRunAt[^\)]*snapshotQueuedAt/', $ext), 'prevents flood when worker idle');
check('3.snapshot_weekly', (bool) preg_match('/7\s*\*\s*24\s*\*\s*3600|604800/', $ext), 'Craft weekly cadence');

$formTrack = read($root . '/Services/FormTrackingService.php');
$adapter = read($root . '/Integrations/Forms/FreeformNextAdapter.php');
$api = read($root . '/Services/BurrowApiService.php');
check('4.modes', str_contains($adapter, 'count_only') && str_contains($adapter, 'custom_fields'));
check('4.spam_or_invalid_gate', (bool) preg_match('/spam|hasErrors|isMarkedAsSpam/i', $formTrack . $adapter));
check('4.after_submit_hook', str_contains($ext, 'freeform_next_form_after_submit'));
check('4.externalEventId_pattern', str_contains($api, '_sub_'));

$backfill = read($root . '/Services/BackfillService.php');
check('5.cartthrob_hooks', str_contains($ext, 'cartthrob_on_authorize') && str_contains($ext, 'cartthrob_order_created'));
check('5.expresso_store_adapter', false, 'Expresso Store not implemented (expected FAIL until added)');
check('5.order_backfill_paid_filter', (bool) preg_match('/isPaid|payment_status|order_total|paid/i', substr($backfill, (int) strpos($backfill, 'function fetchOrdersPage'), 1200)));

check('6.content_events', (bool) preg_match('/content\.|entry\.published|entry\.updated|entry\.deleted/', $ext . $api), 'EE content channel not implemented');

$queue = read($root . '/Services/QueueService.php');
check('7.max_attempts_6', str_contains($queue, 'DEFAULT_MAX_ATTEMPTS = 6'));
check('7.retry_api', str_contains($queue, 'function retryNow') && str_contains($queue, 'function retryAllFailed'));
check('7.retention', str_contains($queue, 'function cleanupSentAndFailed'));
check('7.statuses', str_contains($queue, "'pending'") && str_contains($queue, "'retrying'") && str_contains($queue, "'failed'") && str_contains($queue, "'sent'"));
check('7.sdk_207', str_contains(read($root . '/vendor/useburrow/sdk-php/src/Transport/HttpResponse.php'), '207'));

check('8.presets', str_contains($backfill, 'last_7_days') && str_contains($backfill, 'last_730_days') && str_contains($backfill, 'all_time'));
$startFn = substr($backfill, (int) strpos($backfill, 'function startBackfill'), 900);
check(
    '8.overlap_guard',
    (bool) preg_match('/if\s*\(.*(?:backfill|status).*(?:running|queued)/i', $startFn)
        || (bool) preg_match('/already.*(?:running|queued)|overlap/i', $startFn),
    'must refuse when status is queued/running'
);
$doneReturn = substr($backfill, (int) strpos($backfill, "status'] = 'complete'"), 900);
check('8.zero_accept_uses_ok', str_contains($doneReturn, "'ok' => \$ok") || str_contains($doneReturn, '"ok" => $ok'), 'computed $ok must be returned');

$mcp = read($root . '/mcp.burrow.php');
check('9.dashboard', is_readable($root . '/views/dashboard.php'));
check('9.outbox_view', is_readable($root . '/views/outbox.php'));
check('9.settings_surface', (bool) preg_match('/function settings\b|burrow:settings/', $mcp), 'post-onboard Settings (not wizard-only)');

check('10.credential_crypto', is_readable($root . '/Helpers/CredentialCrypto.php'));

$state = read($root . '/Services/StateService.php');
$wizard = read($root . '/views/wizard.php');
check('11.siteStates_storage', str_contains($state, 'siteStates') && str_contains($state, 'getSiteState'));
check('11.msm_site_picker_ui', (bool) preg_match('/selectedSites|MSM|linkSites|site picker/i', $wizard . $mcp));

echo PHP_EOL . "Summary: pass={$pass} fail={$fail}" . PHP_EOL;
exit($fail > 0 ? 1 : 0);
