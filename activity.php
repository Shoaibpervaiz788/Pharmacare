<?php
require_once __DIR__ . '/includes/functions.php';
require_role(['Manager']);

$logs = $pdo->query(
    'SELECT activity.action, activity.entity_type, activity.entity_id,
            activity.details, activity.created_at, user.name AS staff_name
     FROM activity_logs AS activity
     LEFT JOIN users AS user ON user.id = activity.user_id
     ORDER BY activity.id DESC
     LIMIT 100'
)->fetchAll();

$pageTitle = 'Activity log';
require __DIR__ . '/includes/header.php';
?>
<div class="page-heading">
    <div><span class="eyebrow">Audit trail</span><h1>Activity log</h1><p class="page-subtitle">A record of recent changes and business actions by staff.</p></div>
</div>
<section class="panel">
    <div class="table-scroll"><table>
        <thead><tr><th>Date and time</th><th>Staff member</th><th>Action</th><th>Record</th><th>Details</th></tr></thead>
        <tbody><?php foreach ($logs as $log): ?>
            <tr>
                <td><?= e($log['created_at']) ?></td>
                <td><?= e($log['staff_name'] ?: 'Former staff member') ?></td>
                <td><?= e(str_replace('_', ' ', ucfirst($log['action']))) ?></td>
                <td><?= e(ucfirst($log['entity_type'])) ?><?= $log['entity_id'] ? ' #' . (int) $log['entity_id'] : '' ?></td>
                <td><?= e($log['details'] ?: '—') ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$logs): ?><tr><td colspan="5" class="muted">No activity recorded yet.</td></tr><?php endif; ?></tbody>
    </table></div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
