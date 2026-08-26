<?php
$rows = is_array($rows ?? null) ? $rows : [];
$stats = is_array($stats ?? null) ? $stats : ['pending' => 0, 'retrying' => 0, 'sent' => 0, 'failed' => 0];
$statusFilter = trim((string) ($statusFilter ?? 'all'));
$total = (int) ($total ?? count($rows));
$csrf = (string) ($csrf_token ?? (defined('CSRF_TOKEN') ? CSRF_TOKEN : ''));
$outboxUrl = ee('CP/URL')->make('addons/settings/burrow/outbox')->compile();
$dashboardUrl = ee('CP/URL')->make('addons/settings/burrow')->compile();
$filters = [
    'all' => lang('burrow_outbox_filter_all') . ' (' . ((int) ($stats['pending'] ?? 0) + (int) ($stats['retrying'] ?? 0) + (int) ($stats['sent'] ?? 0) + (int) ($stats['failed'] ?? 0)) . ')',
    'pending' => lang('burrow_outbox_pending') . ' (' . (int) ($stats['pending'] ?? 0) . ')',
    'retrying' => lang('burrow_outbox_retrying') . ' (' . (int) ($stats['retrying'] ?? 0) . ')',
    'sent' => lang('burrow_outbox_sent') . ' (' . (int) ($stats['sent'] ?? 0) . ')',
    'failed' => lang('burrow_outbox_failed') . ' (' . (int) ($stats['failed'] ?? 0) . ')',
];
?>
<div class="burrow-cp burrow-outbox">
    <div class="app-notice-wrap"><?= ee('CP/Alert')->getAllInlines() ?></div>

    <div class="burrow-dashboard-actions">
        <a class="button button--secondary" href="<?= htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(lang('burrow_nav_dashboard'), ENT_QUOTES, 'UTF-8') ?></a>
        <?php if ((int) ($stats['failed'] ?? 0) > 0 && !empty($connected)): ?>
            <form method="post" action="<?= htmlspecialchars($outboxUrl, ENT_QUOTES, 'UTF-8') ?>" class="burrow-inline-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') ?>">
                <button class="button button--primary" type="submit" name="action" value="retry_failed">
                    <?= htmlspecialchars(sprintf(lang('burrow_retry_all_failed'), (int) $stats['failed']), ENT_QUOTES, 'UTF-8') ?>
                </button>
            </form>
        <?php endif; ?>
    </div>

    <div class="burrow-outbox-filters">
        <?php foreach ($filters as $key => $label): ?>
            <?php
            $url = ee('CP/URL')->make('addons/settings/burrow/outbox', ['status' => $key])->compile();
            $class = 'button button--' . ($statusFilter === $key ? 'primary' : 'secondary');
            ?>
            <a class="<?= $class ?>" href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></a>
        <?php endforeach; ?>
    </div>

    <p class="burrow-card-detail"><?= htmlspecialchars(sprintf(lang('burrow_outbox_showing'), count($rows), $total), ENT_QUOTES, 'UTF-8') ?></p>

    <div class="burrow-table-wrap">
        <table class="burrow-review-table">
            <thead>
            <tr>
                <th><?= htmlspecialchars(lang('burrow_status'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_channel'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_event'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_event_key'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_attempts'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_updated'), ENT_QUOTES, 'UTF-8') ?></th>
                <th><?= htmlspecialchars(lang('burrow_error'), ENT_QUOTES, 'UTF-8') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php if ($rows === []): ?>
                <tr><td colspan="8"><?= htmlspecialchars(lang('burrow_outbox_empty'), ENT_QUOTES, 'UTF-8') ?></td></tr>
            <?php else: ?>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $status = trim((string) ($row['status'] ?? ''));
                    $chip = 'burrow-status-chip burrow-status-chip-off';
                    if ($status === 'sent') {
                        $chip = 'burrow-status-chip burrow-status-chip-ready';
                    } elseif ($status === 'failed') {
                        $chip = 'burrow-status-chip burrow-status-chip-attention';
                    } elseif (in_array($status, ['pending', 'retrying'], true)) {
                        $chip = 'burrow-status-chip burrow-status-chip-attention';
                    }
                    ?>
                    <tr>
                        <td><span class="<?= $chip ?>"><?= htmlspecialchars($status !== '' ? $status : '—', ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td><?= htmlspecialchars((string) ($row['channel'] ?? '') ?: '—', ENT_QUOTES, 'UTF-8') ?></td>
                        <td><code><?= htmlspecialchars((string) ($row['event_name'] ?? '') ?: '—', ENT_QUOTES, 'UTF-8') ?></code></td>
                        <td><code class="burrow-event-key"><?= htmlspecialchars((string) ($row['event_key'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code></td>
                        <td><?= (int) ($row['attempt_count'] ?? 0) ?> / <?= (int) ($row['max_attempts'] ?? 0) ?></td>
                        <td><?= htmlspecialchars((string) ($row['updated_at'] ?? $row['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="burrow-outbox-error"><?= htmlspecialchars((string) ($row['last_error'] ?? '') ?: '—', ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="burrow-outbox-row-actions">
                            <?php if (in_array($status, ['failed', 'pending', 'retrying'], true)): ?>
                                <form method="post" action="<?= htmlspecialchars($outboxUrl, ENT_QUOTES, 'UTF-8') ?>" class="burrow-inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="outbox_id" value="<?= htmlspecialchars((string) ($row['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                    <button class="button button--secondary" type="submit" name="action" value="retry_one"><?= htmlspecialchars(lang('burrow_retry'), ENT_QUOTES, 'UTF-8') ?></button>
                                </form>
                            <?php endif; ?>
                            <form method="post" action="<?= htmlspecialchars($outboxUrl, ENT_QUOTES, 'UTF-8') ?>" class="burrow-inline-form" onsubmit="return confirm('<?= htmlspecialchars(lang('burrow_confirm_delete_outbox'), ENT_QUOTES, 'UTF-8') ?>');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="outbox_id" value="<?= htmlspecialchars((string) ($row['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <button class="button button--secondary" type="submit" name="action" value="delete_one"><?= htmlspecialchars(lang('burrow_delete'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
