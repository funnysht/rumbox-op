<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config.php';

// Какую базу сейчас редактируем?
$current_db_id = isset($_GET['db']) ? (int)$_GET['db'] : 1;
if (!array_key_exists($current_db_id, $WORKSHOPS_DB)) {
    $current_db_id = 1;
}

$db_file = $WORKSHOPS_DB[$current_db_id]['db'];
$db_items = load_json($db_file);

$admin_error = '';
$admin_success = '';

// Обработка действий (Добавление, Изменение, Удаление)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_action'])) {
    $action = $_POST['admin_action'];
    
    if ($action === 'add_or_update') {
        $item_name = trim($_POST['item_name'] ?? '');
        $item_count = (int)($_POST['item_count'] ?? 0);
        
        if (!empty($item_name)) {
            $db_items[$item_name] = $item_count;
            save_json($db_file, $db_items);
            $admin_success = "Позиция «{$item_name}» сохранена.";
        } else {
            $admin_error = "Название детали не может быть пустым.";
        }
    }
    
    if ($action === 'delete') {
        $item_name = $_POST['item_name'] ?? '';
        if (isset($db_items[$item_name])) {
            unset($db_items[$item_name]);
            save_json($db_file, $db_items);
            $admin_success = "Позиция «{$item_name}» удалена.";
        }
    }
}
?>

<div class="admin-wrapper">
    <h2>🗄️ Управление базами данных</h2>
    
    <?php if (!empty($admin_error)): ?>
        <div class="alert-card danger" style="padding:10px; margin-bottom:15px;"><?php echo htmlspecialchars($admin_error); ?></div>
    <?php endif; ?>
    <?php if (!empty($admin_success)): ?>
        <div class="alert-card good" style="padding:10px; margin-bottom:15px;"><?php echo htmlspecialchars($admin_success); ?></div>
    <?php endif; ?>

    <div class="db-selector-container card">
        <label for="db-select">Редактируемая база:</label>
        <select id="db-select" style="margin-bottom:0;" onchange="location.href='index.php?db=' + this.value;">
            <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                <option value="<?php echo $id; ?>" <?php echo $current_db_id === $id ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($info['name']); ?> (<?php echo count(load_json($info['db'])); ?> поз.)
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="admin-grid-layout">
        <div class="card">
            <h3>➕ Добавить / Изменить деталь</h3>
            <form method="POST" action="index.php?db=<?php echo $current_db_id; ?>">
                <input type="hidden" name="admin_action" value="add_or_update">
                
                <label>Название детали/материала:</label>
                <input type="text" name="item_name" required placeholder="Например: Фанера 4мм А4">
                
                <label>Количество на складе (шт):</label>
                <input type="number" name="item_count" required value="0" min="0">
                
                <button type="submit" class="btn btn-success" style="width:100%;">Сохранить в базу</button>
            </form>
        </div>

        <div class="card">
            <h3>📋 Текущее содержимое базы</h3>
            <div class="mobile-table-scroll" style="max-height: 400px; overflow-y: auto;">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Название детали</th>
                            <th>Остаток</th>
                            <th style="text-align:right;">Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($db_items)): ?>
                            <?php foreach ($db_items as $name => $count): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($name); ?></strong></td>
                                    <td><span class="count-highlight"><?php echo $count; ?> шт.</span></td>
                                    <td style="text-align:right;">
                                        <div class="actions-flex" style="justify-content: flex-end;">
                                            <button class="btn-mini btn-edit" title="Редактировать" 
                                                    onclick="document.getElementsByName('item_name')[0].value='<?php echo addslashes($name); ?>'; document.getElementsByName('item_count')[0].value='<?php echo $count; ?>'; window.scrollTo(0,0);">✏️</button>
                                            <form method="POST" action="index.php?db=<?php echo $current_db_id; ?>" style="margin:0;" onsubmit="return confirm('Удалить позицию «<?php echo htmlspecialchars($name); ?>»?');">
                                                <input type="hidden" name="admin_action" value="delete">
                                                <input type="hidden" name="item_name" value="<?php echo htmlspecialchars($name); ?>">
                                                <button type="submit" class="btn-mini btn-delete" title="Удалить">❌</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="3" style="text-align:center; color:var(--text-muted);">В этой базе пока нет элементов.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
