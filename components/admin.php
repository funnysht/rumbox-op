<?php
// components/admin.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user']) || ($_SESSION['user']['role'] !== 'admin' && $_SESSION['user']['name'] !== 'admin')) {
    echo "<div class='alert-card danger'>Доступ запрещен.</div>";
    exit;
}

$db_data = load_json(STOCKS_FILE);
$all_items = $db_data['items'] ?? [];

$current_db_id = isset($_GET['db']) ? (int)$_GET['db'] : 1;
if (!array_key_exists($current_db_id, $WORKSHOPS_DB)) {
    $current_db_id = 1;
}

$admin_error = '';
$admin_success = '';

// === ОБРАБОТЧИК КОРРЕКТИРОВКИ ОРДЕРОВ (orders.json) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_orders_json'])) {
    $raw_json = $_POST['orders_json_content'] ?? '';
    $decoded = json_decode($raw_json, true);
    
    if (json_last_error() === JSON_ERROR_NONE) {
        save_json(ERP_DIR . '/orders.json', $decoded);
        $admin_success = "✅ Файл orders.json успешно перезаписан!";
    } else {
        $admin_error = "🚨 Ошибка валидации JSON: " . json_last_error_msg();
    }
}

// === ОБРАБОТЧИК СКЛАДСКИХ ДЕЙСТВИЙ ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_action'])) {
    $action = $_POST['admin_action'];
    
    if ($action === 'add_or_update') {
        $item_name = trim($_POST['item_name'] ?? '');
        $item_count = (int)($_POST['item_count'] ?? 0);
        $edit_id = isset($_POST['edit_item_id']) ? (int)$_POST['edit_item_id'] : 0;
        
        if (!empty($item_name)) {
            if ($edit_id > 0) {
                foreach ($all_items as &$item) {
                    if ((int)$item['id'] === $edit_id) {
                        $item['name'] = $item_name;
                        $item['qty'] = $item_count;
                        break;
                    }
                }
                $admin_success = "Позиция обновлена.";
            } else {
                $max_id = 0;
                foreach ($all_items as $item) {
                    if ((int)$item['id'] > $max_id) $max_id = (int)$item['id'];
                }
                $all_items[] = [
                    "id" => $max_id + 1,
                    "name" => $item_name,
                    "workshop_id" => $current_db_id,
                    "qty" => $item_count
                ];
                $admin_success = "Позиция «{$item_name}» добавлена на склад.";
            }
            
            $db_data['items'] = array_values($all_items);
            save_json(STOCKS_FILE, $db_data);
        } else {
            $admin_error = "Название детали не может быть пустым.";
        }
    }
    
    if ($action === 'delete') {
        $target_id = (int)($_POST['item_id'] ?? 0);
        $filtered_items = array_filter($all_items, function($item) use ($target_id) {
            return (int)$item['id'] !== $target_id;
        });
        
        if (count($all_items) !== count($filtered_items)) {
            $db_data['items'] = array_values($filtered_items);
            save_json(STOCKS_FILE, $db_data);
            $admin_success = "Позиция удалена из базы.";
            $all_items = $filtered_items;
        }
    }
}

// Загружаем текущий orders.json для текстового редактора в админке
$orders_raw = file_get_contents(ERP_DIR . '/orders.json') ?: '[]';
$filtered_admin_items = array_filter($all_items, function($item) use ($current_db_id) {
    return (int)($item['workshop_id'] ?? 0) === $current_db_id;
});
?>

<div class="admin-wrapper">
    <h2>🗄️ Администрирование системы</h2>
    
    <?php if (!empty($admin_error)): ?>
        <div class="alert-card danger" style="padding:10px; margin-bottom:15px;"><?php echo htmlspecialchars($admin_error); ?></div>
    <?php endif; ?>
    <?php if (!empty($admin_success)): ?>
        <div class="alert-card good" style="padding:10px; margin-bottom:15px;"><?php echo htmlspecialchars($admin_success); ?></div>
    <?php endif; ?>

    <!-- РЕДАКТОР ORDERS.JSON -->
    <div class="card" style="margin-bottom: 25px;">
        <h3>📋 Редактирование ордеров (orders.json)</h3>
        <form method="POST" action="">
            <textarea name="orders_json_content" style="width: 100%; height: 250px; font-family: monospace; background: #1c1c1f; color: #4ade80; border: 1px solid var(--border-color); padding: 12px; border-radius: 8px; font-size: 13px;"><?php echo htmlspecialchars($orders_raw); ?></textarea>
            <button type="submit" name="save_orders_json" class="btn btn-success" style="margin-top: 10px;">💾 Сохранить изменения в orders.json</button>
        </form>
    </div>

    <!-- УПРАВЛЕНИЕ НОМЕНКЛАТУРОЙ ЦЕХОВ -->
    <div class="db-selector-container card">
        <label for="db-select">Выбранный цех для редактирования:</label>
        <select id="db-select" style="margin-bottom:0;" onchange="location.href='index.php?db=' + this.value;">
            <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                <?php
                $count_in_ws = count(array_filter($all_items, function($i) use ($id) {
                    return (int)($i['workshop_id'] ?? 0) === $id;
                }));
                ?>
                <option value="<?php echo $id; ?>" <?php echo $current_db_id === $id ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($info['name']); ?> (<?php echo $count_in_ws; ?> поз.)
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="admin-grid-layout" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px;">
        <div class="card">
            <h3 id="form-title">➕ Добавить деталь</h3>
            <form method="POST" action="index.php?db=<?php echo $current_db_id; ?>" id="admin-editor-form">
                <input type="hidden" name="admin_action" value="add_or_update">
                <input type="hidden" name="edit_item_id" id="edit_item_id" value="0">
                
                <label>Название детали/материала:</label>
                <input type="text" name="item_name" id="form_item_name" required placeholder="Например: Фанера 4мм А4">
                
                <label>Количество на складе (шт):</label>
                <input type="number" name="item_count" id="form_item_count" required value="0" min="0">
                
                <div style="display:flex; gap:10px; margin-top: 10px;">
                    <button type="submit" class="btn btn-success" style="flex:1;">Сохранить</button>
                    <button type="button" class="btn" id="reset-form-btn" style="display:none; background:#232326;" onclick="resetAdminForm()">Отмена</button>
                </div>
            </form>
        </div>

        <div class="card">
            <h3>📋 Содержимое цеха: <?php echo htmlspecialchars($WORKSHOPS_DB[$current_db_id]['name']); ?></h3>
            <div class="mobile-table-scroll" style="max-height: 400px; overflow-y: auto;">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width:50px;">ID</th>
                            <th>Название</th>
                            <th>Остаток</th>
                            <th style="text-align:right;">Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($filtered_admin_items)): ?>
                            <?php foreach ($filtered_admin_items as $item): $id = (int)$item['id']; ?>
                                <tr>
                                    <td style="color:var(--text-muted); font-size:0.8rem;"><?php echo $id; ?></td>
                                    <td><strong><?php echo htmlspecialchars($item['name']); ?></strong></td>
                                    <td><span class="count-highlight"><?php echo (int)$item['qty']; ?> шт.</span></td>
                                    <td style="text-align:right;">
                                        <div class="actions-flex" style="display: flex; justify-content: flex-end; gap:5px;">
                                            <button class="btn-mini btn-edit" title="Редактировать" 
                                                    onclick="prepareEdit('<?php echo $id; ?>', '<?php echo addslashes($item['name']); ?>', '<?php echo (int)$item['qty']; ?>')">✏️</button>
                                            
                                            <form method="POST" action="index.php?db=<?php echo $current_db_id; ?>" style="margin:0;" onsubmit="return confirm('Удалить позицию «<?php echo htmlspecialchars($item['name']); ?>» безвозвратно?');">
                                                <input type="hidden" name="admin_action" value="delete">
                                                <input type="hidden" name="item_id" value="<?php echo $id; ?>">
                                                <button type="submit" class="btn-mini btn-delete" title="Удалить">❌</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" style="text-align:center; color:var(--text-muted); font-style:italic;">В этой локации пока нет элементов.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function prepareEdit(id, name, qty) {
    document.getElementById('form-title').innerText = '✏️ Редактировать деталь ID ' + id;
    document.getElementById('edit_item_id').value = id;
    document.getElementById('form_item_name').value = name;
    document.getElementById('form_item_count').value = qty;
    document.getElementById('reset-form-btn').style.display = 'inline-block';
    window.scrollTo({top: 0, behavior: 'smooth'});
}

function resetAdminForm() {
    document.getElementById('form-title').innerText = '➕ Добавить деталь';
    document.getElementById('edit_item_id').value = '0';
    document.getElementById('admin-editor-form').reset();
    document.getElementById('reset-form-btn').style.display = 'none';
}
</script>
