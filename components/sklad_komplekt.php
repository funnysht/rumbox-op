<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user'])) {
    exit('Доступ запрещен');
}

$user_name = $_SESSION['user']['name'];
$user_ws = (int)$_SESSION['user']['current_workshop'];

// ==========================================
// ОБРАБОТЧИК КНОПОК ТЕКУЩЕЙ СМЕНЫ
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // 1. НАЖАЛИ КНОПКУ "ДОБАВИТЬ В БАЗУ" (ПРОИЗВОДСТВО)
    if (isset($_POST['production_action'])) {
        $item_name = trim($_POST['item_name'] ?? '');
        $qty = (int)($_POST['qty'] ?? 0);
        
        if (!empty($item_name) && $qty > 0) {
            $my_db_file = $WORKSHOPS_DB[$user_ws]['db'];
            $my_items = load_json($my_db_file);
            
            if (isset($my_items[$item_name])) {
                $my_items[$item_name] += $qty;
            } else {
                $my_items[$item_name] = $qty;
            }
            save_json($my_db_file, $my_items);
            
            // Логируем операцию со знаком "+"[cite: 15]
            $logs = load_json(HISTORY_FILE);
            $logs[] = [
                'time' => date('Y-m-d H:i:s'),
                'user' => $user_name,
                'workshop' => $user_ws,
                'item' => "Производство: " . $item_name,
                'qty' => $qty
            ];
            save_json(HISTORY_FILE, $logs);
            
            $_SESSION['shift_success'] = "Успешно добавлено: {$item_name} (+{$qty} шт.)";
            echo "<script>window.location.href='index.php';</script>";
            exit;
        }
    }
    
    // 2. НАЖАЛИ КНОПКУ "ПЕРЕМЕСТИТЬ ДЕТАЛЬ" (ПЕРЕМЕЩЕНИЕ)
    if (isset($_POST['transfer_action'])) {
        $item_name = trim($_POST['item_name'] ?? '');
        $target_ws_id = (int)($_POST['target_workshop'] ?? 0);
        $qty = (int)($_POST['qty'] ?? 0);
        
        if (!empty($item_name) && $qty > 0 && array_key_exists($target_ws_id, $WORKSHOPS_DB)) {
            $my_db_file = $WORKSHOPS_DB[$user_ws]['db'];
            $my_items = load_json($my_db_file);
            
            $current_stock = (int)($my_items[$item_name] ?? 0);
            
            if ($current_stock >= $qty) {
                // Списываем детали у себя
                $my_items[$item_name] -= $qty;
                if ($my_items[$item_name] <= 0) {
                    unset($my_items[$item_name]);
                }
                save_json($my_db_file, $my_items);
                
                // Начисляем детали принимающему цеху
                $target_db_file = $WORKSHOPS_DB[$target_ws_id]['db'];
                $target_items = load_json($target_db_file);
                
                if (isset($target_items[$item_name])) {
                    $target_items[$item_name] += $qty;
                } else {
                    $target_items[$item_name] = $qty;
                }
                save_json($target_db_file, $target_items);
                
                // Пишем в логи расходную операцию со знаком "-"[cite: 15]
                $target_ws_name = $WORKSHOPS_DB[$target_ws_id]['name'];
                $logs = load_json(HISTORY_FILE);
                $logs[] = [
                    'time' => date('Y-m-d H:i:s'),
                    'user' => $user_name,
                    'workshop' => $user_ws,
                    'item' => "Перемещение в «{$target_ws_name}»: " . $item_name,
                    'qty' => -$qty
                ];
                save_json(HISTORY_FILE, $logs);
                
                $_SESSION['shift_success'] = "Перемещено: {$item_name} ({$qty} шт.) -> {$target_ws_name}";
                echo "<script>window.location.href='index.php';</script>";
                exit;
            } else {
                $_SESSION['shift_error'] = "Ошибка: Мало остатков детали «{$item_name}»! (Доступно: {$current_stock} шт.)";
                echo "<script>window.location.href='index.php';</script>";
                exit;
            }
        }
    }
}

// Подгружаем актуальные данные для отображения списков остатков
$my_items = load_json($WORKSHOPS_DB[$user_ws]['db']);
?>

<div class="admin-grid-layout" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px; width: 100%;">
    
    <!-- ФОРМА 1: ВЫПУСК/ПРОИЗВОДСТВО -->
    <div class="card">
        <h3>➕ 1. Выпуск продукции / Оприходование товаров</h3>
        <p style="color: var(--text-muted); font-size: 0.85rem; margin-bottom: 12px;">
            Отметьте объем выполненной работы на участке для добавления деталей на баланс склада.
        </p>
        <form method="POST" action="index.php">
            <input type="hidden" name="production_action" value="1">
            
            <label for="prod_item_name">Название детали/изделия:</label>
            <input type="text" id="prod_item_name" name="item_name" required list="my-components-list" placeholder="Например: Готовый Сундук (Сборка)" autocomplete="off">
            
            <label for="prod_qty">Количество (шт):</label>
            <input type="number" id="prod_qty" name="qty" required value="1" min="1">
            
            <button type="submit" class="btn btn-success" style="width:100%; margin-top: 10px;">➕ Добавить в базу</button>
        </form>
    </div>

    <!-- ФОРМА 2: ПЕРЕМЕЩЕНИЕ В ДРУГОЙ ЦЕХ -->
    <div class="card">
        <h3>📦 2. Перемещение полуфабрикатов / комплектующих</h3>
        <p style="color: var(--text-muted); font-size: 0.85rem; margin-bottom: 12px;">
            Передача заготовок на следующий этап или отправка готовой продукции на склад.
        </p>
        <form method="POST" action="index.php">
            <input type="hidden" name="transfer_action" value="1">
            
            <label for="trans_item_name">Что перемещаем:</label>
            <input type="text" id="trans_item_name" name="item_name" required list="my-components-list" placeholder="Начните писать или выберите в списке..." autocomplete="off" oninput="filterTransferItems(this.value)">
            
            <!-- Интерактивный список быстрого клика -->
            <div id="transfer-fast-select" style="max-height: 120px; overflow-y: auto; margin: 5px 0 15px 0; border: 1px solid var(--border-color); border-radius: 4px; background: #1c1c1f;">
                <?php if (!empty($my_items)): ?>
                    <?php foreach ($my_items as $name => $count): ?>
                        <div class="fast-select-row" style="padding: 8px 12px; cursor: pointer; border-bottom: 1px solid #252529; font-size: 0.85rem; display: flex; justify-content: space-between;" 
                             onclick="selectTransferItem('<?php echo addslashes($name); ?>')">
                            <span>📄 <?php echo htmlspecialchars($name); ?></span>
                            <span style="color: var(--text-muted);"><?php echo $count; ?> шт.</span>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div style="padding: 8px 12px; color: var(--text-muted); font-size: 0.85rem;">Остатков нет</div>
                <?php endif; ?>
            </div>

            <label for="target_workshop">Куда передаём:</label>
            <select name="target_workshop" id="target_workshop" required>
                <option value="" disabled selected>-- Выберите получателя --</option>
                <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                    <?php if ($id !== $user_ws): ?>
                        <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($info['name']); ?></option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select>
            
            <label for="trans_qty">Количество (шт):</label>
            <input type="number" id="trans_qty" name="qty" required value="1" min="1">
            
            <button type="submit" class="btn btn-edit" style="width:100%; margin-top: 10px; background-color: var(--accent-color); color:#fff;">🚀 Переместить деталь</button>
        </form>
    </div>
</div>

<!-- Браузерный datalist автокомплита -->
<datalist id="my-components-list">
    <?php if (!empty($my_items)): ?>
        <?php foreach ($my_items as $name => $count): ?>
            <option value="<?php echo htmlspecialchars($name); ?>">Доступно: <?php echo $count; ?> шт.</option>
        <?php endforeach; ?>
    <?php endif; ?>
</datalist>

<!-- Нижняя информационная карточка остатков -->
<div class="card" style="margin-top: 20px; width: 100%;">
    <h3>📋 Баланс остатков текущего участка:</h3>
    <div style="max-height: 200px; overflow-y: auto; font-size: 0.9rem;">
        <?php if (!empty($my_items)): ?>
            <ul style="list-style: none; padding: 0; margin: 0;">
                <?php foreach ($my_items as $name => $count): ?>
                    <li style="padding: 6px 0; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between;">
                        <span>🔹 <strong><?php echo htmlspecialchars($name); ?></strong></span>
                        <span class="count-highlight" style="background: var(--bg-body); padding: 2px 8px; border-radius: 4px;"><?php echo $count; ?> шт.</span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p style="color: var(--text-muted); margin: 0;">На балансе вашего цеха пока пусто.</p>
        <?php endif; ?>
    </div>
</div>

<script>
function filterTransferItems(query) {
    query = query.toLowerCase();
    const rows = document.querySelectorAll('#transfer-fast-select .fast-select-row');
    rows.forEach(row => {
        const text = row.textContent.toLowerCase();
        if (text.includes(query)) {
            row.style.display = 'flex';
        } else {
            row.style.display = 'none';
        }
    });
}

function selectTransferItem(name) {
    document.getElementById('trans_item_name').value = name;
    filterTransferItems('');
}
</script>
