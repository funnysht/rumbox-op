<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config.php';

$logs = load_json(HISTORY_FILE);
// Сортируем логи: новые сверху
usort($logs, function($a, $b) {
    return strtotime($b['time'] ?? '') - strtotime($a['time'] ?? '');
});
?>
<div class="history-wrapper">
    <h2>📋 История операций (Логи)</h2>
    <div class="mobile-table-scroll">
        <table class="table">
            <thead>
                <tr>
                    <th>Время</th>
                    <th>Сотрудник</th>
                    <th>Цех / Участок</th>
                    <th>Деталь / Операция</th>
                    <th>Кол-во</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($logs)): ?>
                    <?php foreach ($logs as $log): ?>
                        <?php 
                        // Безопасное определение названия цеха (число или старая строка)
                        $ws_id = $log['workshop'] ?? '';
                        if (is_numeric($ws_id)) {
                            $ws_name = $WORKSHOPS_DB[(int)$ws_id]['name'] ?? "Цех #$ws_id";
                        } else {
                            $ws_name = !empty($ws_id) ? $ws_id : 'Не указан';
                        }
                        ?>
                        <tr>
                            <td class="log-time"><?php echo htmlspecialchars($log['time'] ?? ''); ?></td>
                            <td><strong><?php echo htmlspecialchars($log['user'] ?? 'Система'); ?></strong></td>
                            <td><span class="badge"><?php echo htmlspecialchars($ws_name); ?></span></td>
                            <td><?php echo htmlspecialchars($log['item'] ?? ''); ?></td>
                            <td class="log-qty" style="color: <?php echo (($log['qty'] ?? 0) < 0) ? 'var(--danger)' : 'var(--success)'; ?>;">
                                <?php echo ($log['qty'] ?? 0) > 0 ? '+' . $log['qty'] : $log['qty']; ?> шт.
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" style="text-align:center; color:var(--text-muted);">История операций пока пуста.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
