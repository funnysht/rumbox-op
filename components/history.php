<?php
// components/history.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$current_username = $_SESSION['user']['name'] ?? '';

// === ОБРАБОТЧИК КОРРЕКТИРОВКИ ЛОГА ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_log') {
    $log_time = $_POST['log_time'] ?? '';
    $new_qty = (int)($_POST['new_qty'] ?? 0);
    
    $all_logs = load_json(HISTORY_FILE);
    $updated = false;

    foreach ($all_logs as &$log) {
        if (($log['time'] ?? '') === $log_time) {
            if (($log['user'] ?? '') !== $current_username) {
                $_SESSION['shift_error'] = "🚨 Ошибка безопасности: Вы не можете редактировать чужие записи!";
                echo "<script>window.location.href='index.php';</script>";
                exit;
            }

            $old_qty = (int)($log['qty'] ?? 0);
            $qty_diff = $new_qty - $old_qty;

            $log['qty'] = $new_qty;
            
            // Корректируем остаток в stocks.json
            $stocks = load_json(STOCKS_FILE);
            $item_name = $log['item'] ?? '';
            $ws_id = (int)($log['workshop'] ?? 0);

            foreach ($stocks['items'] as &$item) {
                if ($item['name'] === $item_name && (int)$item['workshop_id'] === $ws_id) {
                    $item['qty'] = (int)$item['qty'] + $qty_diff;
                    break;
                }
            }
            save_json(STOCKS_FILE, $stocks);

            $updated = true;
            break;
        }
    }

    if ($updated) {
        save_json(HISTORY_FILE, $all_logs);
        $_SESSION['shift_success'] = "✅ Запись в истории успешно скорректирована!";
    } else {
        $_SESSION['shift_error'] = "⚠️ Не удалось найти запись для редактирования.";
    }

    echo "<script>window.location.href='index.php';</script>";
    exit;
}

// === ОБРАБОТЧИК УДАЛЕНИЯ ЛОГА ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_log') {
    $log_time = $_POST['log_time'] ?? '';
    
    $all_logs = load_json(HISTORY_FILE);
    $deleted = false;
    $log_to_delete_index = -1;

    foreach ($all_logs as $index => $log) {
        if (($log['time'] ?? '') === $log_time) {
            if (($log['user'] ?? '') !== $current_username) {
                $_SESSION['shift_error'] = "🚨 Ошибка безопасности: Вы не можете удалять чужие записи!";
                echo "<script>window.location.href='index.php';</script>";
                exit;
            }

            $log_to_delete_index = $index;
            break;
        }
    }

    if ($log_to_delete_index !== -1) {
        $log = $all_logs[$log_to_delete_index];
        $old_qty = (int)($log['qty'] ?? 0);
        $qty_diff = -$old_qty;

        $stocks = load_json(STOCKS_FILE);
        $item_name = $log['item'] ?? '';
        $ws_id = (int)($log['workshop'] ?? 0);

        foreach ($stocks['items'] as &$item) {
            if ($item['name'] === $item_name && (int)$item['workshop_id'] === $ws_id) {
                $item['qty'] = (int)$item['qty'] + $qty_diff;
                break;
            }
        }
        save_json(STOCKS_FILE, $stocks);

        array_splice($all_logs, $log_to_delete_index, 1);
        save_json(HISTORY_FILE, $all_logs);
        
        $_SESSION['shift_success'] = "🗑️ Запись успешно удалена!";
        $deleted = true;
    } else {
        $_SESSION['shift_error'] = "⚠️ Не удалось найти запись для удаления.";
    }

    echo "<script>window.location.href='index.php';</script>";
    exit;
}

$logs = load_json(HISTORY_FILE);
usort($logs, function($a, $b) {
    return strtotime($b['time'] ?? '') - strtotime($a['time'] ?? '');
});
?>
<div class="history-wrapper">
    <h2>📋 История операций (Логи)</h2>
    
    <div class="mobile-table-scroll">
        <table class="table" style="width: 100%; border-collapse: collapse;">
            <thead>
                <tr>
                    <th>Время</th>
                    <th>Сотрудник</th>
                    <th>Цех / Участок</th>
                    <th>Деталь / Операция</th>
                    <th>Кол-во</th>
                    <th style="width: 40px;"></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($logs)): ?>
                    <?php foreach ($logs as $log): ?>
                        <?php 
                        $ws_id = $log['workshop'] ?? '';
                        if (is_numeric($ws_id)) {
                            $ws_name = $WORKSHOPS_DB[(int)$ws_id]['name'] ?? "Цех #$ws_id";
                        } else {
                            $ws_name = !empty($ws_id) ? $ws_id : 'Не указан';
                        }
                        
                        $log_user = $log['user'] ?? 'Система';
                        $is_owner = ($log_user === $current_username);
                        ?>
                        <tr class="log-row">
                            <td class="log-time"><?php echo htmlspecialchars($log['time'] ?? ''); ?></td>
                            <td><strong><?php echo htmlspecialchars($log_user); ?></strong></td>
                            <td><span class="badge"><?php echo htmlspecialchars($ws_name); ?></span></td>
                            <td><?php echo htmlspecialchars($log['item'] ?? ''); ?></td>
                            <td class="log-qty" style="color: <?php echo (($log['qty'] ?? 0) < 0) ? '#f87171' : '#4ade80'; ?>;">
                                <?php echo ($log['qty'] ?? 0) > 0 ? '+' . $log['qty'] : $log['qty']; ?> шт.
                            </td>
                            <td>
                                <?php if ($is_owner && !empty($log['time'])): ?>
                                    <div class="log-actions-dropdown">
                                        <button class="log-dots-btn" onclick="toggleLogMenu(event, this)">⋮</button>
                                        <div class="log-context-menu">
                                            <button type="button" class="log-menu-item" 
                                                    onclick="openEditLogModal('<?php echo htmlspecialchars($log['time']); ?>', '<?php echo htmlspecialchars($log['item'] ?? ''); ?>', '<?php echo (int)($log['qty'] ?? 0); ?>')">
                                                ✏️ Изменить
                                            </button>
                                            <button type="button" class="log-menu-item delete" 
                                                    onclick="deleteLogEntry('<?php echo htmlspecialchars($log['time']); ?>')">
                                                🗑️ Удалить
                                            </button>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" style="text-align:center; color:var(--text-muted);">История операций пока пуста.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- МОДАЛЬНОЕ ОКНО РЕДАКТИРОВАНИЯ -->
<div id="edit-log-modal" class="modal-overlay" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.6); z-index: 10000; align-items: center; justify-content: center;">
    <div class="modal-card">
        <h3 style="margin-top: 0; margin-bottom: 8px;">✏️ Исправить запись</h3>
        <p style="font-size: 14px; color: var(--text-muted); margin-bottom: 16px;">Позиция: <strong id="modal-item-name" style="color: var(--text-color);">-</strong></p>
        
        <form method="POST" action="">
            <input type="hidden" name="action" value="edit_log">
            <input type="hidden" name="log_time" id="modal-log-time">
            
            <div class="form-group" style="margin-bottom: 20px;">
                <label for="modal-log-qty" style="display: block; font-weight: bold; margin-bottom: 6px; font-size: 14px;">Новое количество (шт):</label>
                <input type="number" name="new_qty" id="modal-log-qty" required style="margin-bottom: 0;">
                <small style="color: var(--text-muted); font-size: 11px; display: block; margin-top: 4px;">Указывайте со знаком минус (-), если это было списание.</small>
            </div>
            
            <div class="modal-actions" style="display: flex; gap: 10px; justify-content: flex-end;">
                <button type="button" class="btn btn-secondary" onclick="closeEditLogModal()" style="padding: 10px 16px; font-size: 14px;">Отмена</button>
                <button type="submit" class="btn btn-success" style="padding: 10px 16px; font-size: 14px;">Сохранить</button>
            </div>
        </form>
    </div>
</div>
