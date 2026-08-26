<?php
$state = is_array($state ?? null) ? $state : [];
$stats = is_array($stats ?? null) ? $stats : ['pending' => 0, 'retrying' => 0, 'sent' => 0, 'failed' => 0];
$contractRows = is_array($contractRows ?? null) ? $contractRows : [];
$contractSyncMeta = is_array($contractSyncMeta ?? null) ? $contractSyncMeta : [];
$backfillState = is_array($backfillState ?? null) ? $backfillState : [];
$backfillPresets = is_array($backfillPresets ?? null) ? $backfillPresets : [];
$availableBackfillSources = is_array($availableBackfillSources ?? null) ? $availableBackfillSources : [];
$backfillSources = is_array($backfillSources ?? null) ? $backfillSources : $availableBackfillSources;
$integrationNames = is_array($integrationNames ?? null) ? $integrationNames : [];
$projectUrl = trim((string) ($projectUrl ?? ''));
$projectName = trim((string) ($state['burrowProject']['name'] ?? ''));
$projectId = trim((string) ($state['projectId'] ?? ''));
$outboxPendingTotal = (int) ($stats['pending'] ?? 0) + (int) ($stats['retrying'] ?? 0);
$outboxRetentionDays = (int) ($outboxRetentionDays ?? 30);
$backfillStatusRaw = trim((string) ($backfillState['status'] ?? 'idle'));
$backfillStatus = $backfillStatusRaw === 'complete' ? 'completed' : ($backfillStatusRaw !== '' ? $backfillStatusRaw : 'idle');
$selectedPreset = (string) ($backfillState['windowPreset'] ?? 'last_730_days');
$csrf = (string) ($csrf_token ?? (defined('CSRF_TOKEN') ? CSRF_TOKEN : ''));
$setupUrl = ee('CP/URL')->make('addons/settings/burrow/wizard')->compile();
$outboxUrl = ee('CP/URL')->make('addons/settings/burrow/outbox')->compile();
$dashboardUrl = ee('CP/URL')->make('addons/settings/burrow')->compile();
$canDispatch = !empty($connected);
?>
<div class="burrow-cp burrow-dashboard">
    <div class="app-notice-wrap"><?= ee('CP/Alert')->getAllInlines() ?></div>

    <div class="burrow-grid">
        <div class="burrow-card">
            <div class="burrow-card-label"><?= htmlspecialchars(lang('burrow_project'), ENT_QUOTES, 'UTF-8') ?></div>
            <?php if ($projectName !== ''): ?>
                <div class="burrow-card-value burrow-card-value--title"><?= htmlspecialchars($projectName, ENT_QUOTES, 'UTF-8') ?></div>
            <?php elseif ($projectId !== ''): ?>
                <div class="burrow-card-value burrow-card-value--mono"><?= htmlspecialchars($projectId, ENT_QUOTES, 'UTF-8') ?></div>
            <?php else: ?>
                <div class="burrow-card-value">&mdash;</div>
                <div class="burrow-card-detail"><?= htmlspecialchars(lang('burrow_not_linked'), ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if ($projectUrl !== ''): ?>
                <div class="burrow-card-detail burrow-card-detail--row">
                    <?php if ($projectId !== '' && $projectName !== ''): ?>
                        <code class="burrow-code-chip"><?= htmlspecialchars($projectId, ENT_QUOTES, 'UTF-8') ?></code>
                    <?php endif; ?>
                    <a href="<?= htmlspecialchars($projectUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars(lang('burrow_view_in_burrow'), ENT_QUOTES, 'UTF-8') ?></a>
                </div>
            <?php endif; ?>
        </div>

        <div class="burrow-card">
            <div class="burrow-card-label"><?= htmlspecialchars(lang('burrow_integrations'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="burrow-card-value"><?= count($integrationNames) ?></div>
            <div class="burrow-card-detail"><?= htmlspecialchars($integrationNames !== [] ? implode(', ', $integrationNames) : lang('burrow_none_selected'), ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="burrow-card">
            <div class="burrow-card-label"><?= htmlspecialchars(lang('burrow_nav_outbox'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="burrow-card-value"><?= $outboxPendingTotal ?></div>
            <div class="burrow-card-detail">
                <?php if ((int) ($stats['failed'] ?? 0) > 0): ?>
                    <span class="burrow-text-fail"><?= (int) $stats['failed'] ?> <?= htmlspecialchars(lang('burrow_outbox_failed'), ENT_QUOTES, 'UTF-8') ?></span>
                    &middot;
                <?php endif; ?>
                <?= (int) ($stats['sent'] ?? 0) ?> <?= htmlspecialchars(lang('burrow_outbox_sent'), ENT_QUOTES, 'UTF-8') ?>
            </div>
        </div>
    </div>

    <div class="burrow-dashboard-actions">
        <a class="button button--secondary" href="<?= htmlspecialchars($setupUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(lang('burrow_nav_setup'), ENT_QUOTES, 'UTF-8') ?></a>
        <a class="button button--secondary" href="<?= htmlspecialchars($outboxUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(lang('burrow_view_outbox'), ENT_QUOTES, 'UTF-8') ?></a>
        <?php if ((int) ($stats['failed'] ?? 0) > 0): ?>
            <?php if ($canDispatch): ?>
                <form method="post" action="<?= htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') ?>" class="burrow-inline-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <button class="button button--primary" type="submit" name="action" value="retry_failed">
                        <?= htmlspecialchars(sprintf(lang('burrow_retry_failed_count'), (int) $stats['failed']), ENT_QUOTES, 'UTF-8') ?>
                    </button>
                </form>
            <?php else: ?>
                <span class="burrow-card-detail"><?= htmlspecialchars(lang('burrow_configure_to_retry'), ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if (!empty($contractSyncMeta['syncedAt'])): ?>
        <p class="burrow-card-detail burrow-dashboard-sync">
            <?= htmlspecialchars(lang('burrow_last_synced_to_burrow'), ENT_QUOTES, 'UTF-8') ?>:
            <?= htmlspecialchars((string) $contractSyncMeta['syncedAt'], ENT_QUOTES, 'UTF-8') ?>
            <?php if (!empty($contractSyncMeta['version'])): ?>
                (<?= htmlspecialchars(lang('burrow_version'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) $contractSyncMeta['version'], ENT_QUOTES, 'UTF-8') ?>)
            <?php endif; ?>
        </p>
    <?php endif; ?>

    <h2><?= htmlspecialchars(lang('burrow_form_contracts'), ENT_QUOTES, 'UTF-8') ?></h2>
    <div class="burrow-table-wrap">
        <table class="burrow-review-table">
            <thead>
            <tr>
                <th><?= htmlspecialchars(lang('burrow_provider'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_form_col'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_form_id'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_mode'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_fields'), ENT_QUOTES, 'UTF-8') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php if ($contractRows === []): ?>
                <tr><td colspan="6"><?= htmlspecialchars(lang('burrow_no_active_contracts'), ENT_QUOTES, 'UTF-8') ?></td></tr>
            <?php else: ?>
                <?php foreach ($contractRows as $row): ?>
                    <tr>
                        <td><?= htmlspecialchars((string) ($row['provider'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars((string) ($row['formName'] ?? '') ?: '—', ENT_QUOTES, 'UTF-8') ?></td>
                        <td><code><?= htmlspecialchars((string) ($row['externalFormId'] ?? '') ?: '—', ENT_QUOTES, 'UTF-8') ?></code></td>
                        <td><?= htmlspecialchars((string) ($row['mode'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= (int) ($row['mappingCount'] ?? 0) ?></td>
                        <td>
                            <?php if (!empty($row['editUrl'])): ?>
                                <a href="<?= htmlspecialchars((string) $row['editUrl'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(lang('burrow_edit'), ENT_QUOTES, 'UTF-8') ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="burrow-section" id="data-backfill">
        <h2><?= htmlspecialchars(lang('burrow_data_backfill'), ENT_QUOTES, 'UTF-8') ?></h2>
        <p>
            <?php
            $badgeClass = 'burrow-status-idle';
            $badgeLabel = lang('burrow_backfill_status_idle');
            if ($backfillStatus === 'completed') {
                $badgeClass = 'burrow-status-completed';
                $badgeLabel = lang('burrow_backfill_status_completed');
            } elseif ($backfillStatus === 'failed') {
                $badgeClass = 'burrow-status-failed';
                $badgeLabel = lang('burrow_backfill_status_failed');
            } elseif ($backfillStatus === 'running') {
                $badgeClass = 'burrow-status-running';
                $badgeLabel = lang('burrow_backfill_status_running');
            } elseif ($backfillStatus === 'queued') {
                $badgeClass = 'burrow-status-queued';
                $badgeLabel = lang('burrow_backfill_status_queued');
            }
            ?>
            <span class="burrow-status-badge <?= $badgeClass ?>"><?= htmlspecialchars($badgeLabel, ENT_QUOTES, 'UTF-8') ?></span>
            <?php if ($backfillState !== []): ?>
                <span class="burrow-card-detail burrow-status-meta">
                    <?= (int) ($backfillState['accepted'] ?? 0) ?> <?= htmlspecialchars(lang('burrow_accepted'), ENT_QUOTES, 'UTF-8') ?>,
                    <?= (int) ($backfillState['rejected'] ?? 0) ?> <?= htmlspecialchars(lang('burrow_rejected'), ENT_QUOTES, 'UTF-8') ?>
                </span>
            <?php endif; ?>
        </p>

        <form method="post" action="<?= htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') ?>" class="burrow-finish-backfill-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <div class="burrow-finish-backfill-controls">
                <div class="select">
                    <select name="backfillWindowPreset" aria-label="<?= htmlspecialchars(lang('burrow_backfill_window'), ENT_QUOTES, 'UTF-8') ?>">
                        <?php foreach ($backfillPresets as $preset => $label): ?>
                            <option value="<?= htmlspecialchars((string) $preset, ENT_QUOTES, 'UTF-8') ?>"<?= $preset === $selectedPreset ? ' selected' : '' ?>>
                                <?= htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <span><?= htmlspecialchars(lang('burrow_backfill_sources'), ENT_QUOTES, 'UTF-8') ?></span>
                <?php if ($availableBackfillSources === []): ?>
                    <span class="burrow-card-detail"><?= htmlspecialchars(lang('burrow_backfill_no_sources_short'), ENT_QUOTES, 'UTF-8') ?></span>
                <?php else: ?>
                    <?php foreach ($availableBackfillSources as $source): ?>
                        <label>
                            <input type="checkbox" name="backfillSources[]" value="<?= htmlspecialchars((string) $source, ENT_QUOTES, 'UTF-8') ?>"<?= in_array($source, $backfillSources, true) ? ' checked' : '' ?>>
                            <?= htmlspecialchars($source === 'ecommerce' ? lang('burrow_backfill_source_ecommerce') : lang('burrow_backfill_source_forms'), ENT_QUOTES, 'UTF-8') ?>
                        </label>
                    <?php endforeach; ?>
                <?php endif; ?>
                <button
                    class="button button--primary"
                    type="submit"
                    name="action"
                    value="start_backfill"
                    <?= ($availableBackfillSources === [] || in_array($backfillStatus, ['queued', 'running'], true)) ? 'disabled' : '' ?>
                >
                    <?= htmlspecialchars(lang('burrow_start_backfill'), ENT_QUOTES, 'UTF-8') ?>
                </button>
                <button class="button button--secondary" type="submit" name="action" value="refresh_snapshot">
                    <?= htmlspecialchars(lang('burrow_refresh_snapshot'), ENT_QUOTES, 'UTF-8') ?>
                </button>
                <button class="button button--secondary" type="submit" name="action" value="sync_contracts">
                    <?= htmlspecialchars(lang('burrow_sync_contracts'), ENT_QUOTES, 'UTF-8') ?>
                </button>
            </div>
        </form>

        <?php if ($backfillState !== [] && (!empty($backfillState['completedAt']) || !empty($backfillState['startedAt']))): ?>
            <p class="burrow-card-detail burrow-backfill-last-run">
                <?= htmlspecialchars(lang('burrow_last_run'), ENT_QUOTES, 'UTF-8') ?>:
                <?= htmlspecialchars((string) ($backfillState['completedAt'] ?? $backfillState['startedAt']), ENT_QUOTES, 'UTF-8') ?>
                &middot;
                <?= (int) ($backfillState['requested'] ?? 0) ?> <?= htmlspecialchars(lang('burrow_requested'), ENT_QUOTES, 'UTF-8') ?>,
                <?= (int) ($backfillState['accepted'] ?? 0) ?> <?= htmlspecialchars(lang('burrow_accepted'), ENT_QUOTES, 'UTF-8') ?>,
                <?= (int) ($backfillState['rejected'] ?? 0) ?> <?= htmlspecialchars(lang('burrow_rejected'), ENT_QUOTES, 'UTF-8') ?>
                <?php if (!empty($backfillState['error'])): ?>
                    &middot; <?= htmlspecialchars(lang('burrow_error'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) $backfillState['error'], ENT_QUOTES, 'UTF-8') ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <form method="post" action="<?= htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') ?>" class="burrow-retention-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save_operations">
            <label for="burrow-outbox-retention-days"><strong><?= htmlspecialchars(lang('burrow_outbox_retention'), ENT_QUOTES, 'UTF-8') ?></strong></label>
            <div class="burrow-retention-controls">
                <input id="burrow-outbox-retention-days" class="text" type="number" name="outboxRetentionDays" min="0" max="365" step="1" value="<?= $outboxRetentionDays ?>" style="width: 90px;">
                <span class="burrow-card-detail"><?= htmlspecialchars(lang('burrow_days'), ENT_QUOTES, 'UTF-8') ?></span>
                <button class="button button--secondary" type="submit"><?= htmlspecialchars(lang('burrow_save'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
            <p class="burrow-card-detail"><?= htmlspecialchars(lang('burrow_outbox_retention_hint'), ENT_QUOTES, 'UTF-8') ?></p>
        </form>
    </div>
</div>
