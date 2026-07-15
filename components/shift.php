<?php
// components/shift.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user'])) {
    echo "<div class='alert-card danger'>Доступ ограничен.</div>";
    exit;
}

$db_data = load_json(STOCKS_FILE);
$all_items = $db_data['items'] ?? [];

$user_ws = (int)($_SESSION['user']['current_workshop'] ?? 1);
$ws_info = $WORKSHOPS_DB[$user_ws] ?? null;
$username = $_SESSION['user']['name'] ?? 'Рабочий';

// Фильтруем номенклатуру ТОЛЬКО текущего цеха пользователя
$my_items = array_filter($all_items, function($item) use ($user_ws) {
    return (int)($item['workshop_id'] ?? 0) === $user_ws;
});

// === ОБРАБОТЧИК ДЕЙСТВИЙ СМЕНЫ ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['shift_action'])) {
    $action = $_POST['shift_action'];

    // --- ЛОГИКА: ПРОИЗВОДСТВО ---
    if ($action === 'produce') {
        $raw_id = (int)($_POST['raw_item_id'] ?? 0);   // Что потратили
        $raw_qty = (int)($_POST['raw_qty'] ?? 0);       // Сколько потратили
        $prod_id = (int)($_POST['prod_item_id'] ?? 0); // Что получили
        $prod_qty = (int)($_POST['prod_qty'] ?? 0);     // Сколько получили

        if ($raw_id <= 0 || $raw_qty <= 0 || $prod_id <= 0 || $prod_qty <= 0) {
            header("Location: index.php");
            exit;
        }

        // Ищем индексы в глобальном массиве
        $raw_idx = null; $prod_idx = null;
        foreach ($all_items as $idx => $item) {
            if ((int)$item['id'] === $raw_id) $raw_idx = $idx;
            if ((int)$item['id'] === $prod_id) $prod_idx = $idx;
        }

        if ($raw_idx === null || $prod_idx === null) {
            $_SESSION['shift_error'] = "🚨 Ошибка: Компоненты не найдены в базе.";
            header("Location: index.php");
            exit;
        }

        // Проверяем, хватает ли сырья
        if ((int)$all_items[$raw_idx]['qty'] < $raw_qty) {
            $_SESSION['shift_error'] = "🚨 Недостаточно сырья «{$all_items[$raw_idx]['name']}»! В наличии: {$all_items[$raw_idx]['qty']} шт.";
            header("Location: index.php");
            exit;
        }

        // Списываем сырье и начисляем продукцию
        $all_items[$raw_idx]['qty'] -= $raw_qty;
        $all_items[$prod_idx]['qty'] += $prod_qty;

        $db_data['items'] = $all_items;
        save_json(STOCKS_FILE, $db_data);

        // Пишем лог
        $all_logs = load_json(HISTORY_FILE);
        $all_logs[] = [
            "time" => date("Y-m-d H:i:s"),
            "user" => $username,
            "workshop" => $user_ws,
            "item" => "Произведено: {$all_items[$prod_idx]['name']} (+{$prod_qty}), списано: {$all_items[$raw_idx]['name']} (-{$raw_qty})",
            "qty" => $prod_qty
        ];
        save_json(HISTORY_FILE, $all_logs);

        $_SESSION['shift_success'] = "🔨 Задание выполнено! Произведено {$prod_qty} шт., сырье списано.";
    }

    // --- ЛОГИКА: ПЕРЕМЕЩЕНИЕ ---
    if ($action === 'transfer') {
        $transfer_id = (int)($_POST['transfer_item_id'] ?? 0);
        $qty = (int)($_POST['qty'] ?? 0);
        $target_ws = (int)($_POST['target_workshop'] ?? 0);

        if ($transfer_id <= 0 || $qty <= 0 || $target_ws <= 0 || $target_ws === $user_ws) {
            header("Location: index.php");
            exit;
        }

        $source_idx = null;
        foreach ($all_items as $idx => $item) {
            if ((int)$item['id'] === $transfer_id) { $source_idx = $idx; break; }
        }

        if ($source_idx === null) {
            $_SESSION['shift_error'] = "🚨 Ошибка: Деталь не найдена.";
            header("Location: index.php");
            exit;
        }

        if ((int)$all_items[$source_idx]['qty'] < $qty) {
            $_SESSION['shift_error'] = "🚨 Нельзя переместить {$qty} шт. В наличии только: {$all_items[$source_idx]['qty']} шт.";
            header("Location: index.php");
            exit;
        }

        $item_name = $all_items[$source_idx]['name'];

        // Списываем у себя
        $all_items[$source_idx]['qty'] -= $qty;

        // Ищем такую же деталь в цеху-получателе
        $target_idx = null;
        foreach ($all_items as $idx => $item) {
            if ($item['name'] === $item_name && (int)$item['workshop_id'] === $target_ws) {
                $target_idx = $idx;
                break;
            }
        }

        // Если у получателя такой позиции еще не было — создаем запись с новым ID
        if ($target_idx === null) {
            $max_id = 0;
            foreach ($all_items as $item) { 
                if ((int)$item['id'] > $max_id) $max_id = (int)$item['id']; 
            }
            $all_items[] = [
                "id" => $max_id + 1,
                "name" => $item_name,
                "workshop_id" => $target_ws,
                "qty" => $qty
            ];
        } else {
            $all_items[$target_idx]['qty'] += $qty;
        }

        $db_data['items'] = $all_items;
        save_json(STOCKS_FILE, $db_data);

        // Лог
        $all_logs = load_json(HISTORY_FILE);
        $all_logs[] = [
            "time" => date("Y-m-d H:i:s"),
            "user" => $username,
            "workshop" => $user_ws,
            "item" => "Перемещение в «" . $WORKSHOPS_DB[$target_ws]['name'] . "»: " . $item_name,
            "qty" => -$qty
        ];
        save_json(HISTORY_FILE, $all_logs);

        $_SESSION['shift_success'] = "🚀 Успешно перемещено {$qty} шт. в цех «{$WORKSHOPS_DB[$target_ws]['name']}»";
    }

    header("Location: index.php");
    exit;
}
?>

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(350px, 1fr)); gap: 20px; margin-bottom: 25px;">
    
    <!-- ФОРМА ПРОИЗВОДСТВА -->
    <div class="card">
        <h3>🔨 Производство продукции</h3>
        <form method="POST" action="" style="margin-top: 15px;">
            <input type="hidden" name="shift_action" value="produce">
            
            <label style="font-size: 0.85rem; font-weight: bold;">1. Что тратим (Сырьё):</label>
            <select name="raw_item_id" required style="width:100%; padding:8px; margin-bottom:10px; background:#1c1c1f; color:#fff; border:1px solid var(--border-color); border-radius:6px;">
                <option value="" disabled selected>-- Выберите сырьё --</option>
                <?php foreach ($my_items as $item): ?>
                    <option value="<?php echo $item['id']; ?>"><?php echo htmlspecialchars($item['name']); ?> (остаток: <?php echo $item['qty']; ?>)</option>
                <?php endforeach; ?>
            </select>

            <label style="font-size: 0.85rem; font-weight: bold;">Сколько тратим (кол-во):</label>
            <input type="number" name="raw_qty" min="1" value="1" required style="width:100%; margin-bottom:15px;">

            <label style="font-size: 0.85rem; font-weight: bold;">2. Что получаем (Продукт):</label>
            <select name="prod_item_id" required style="width:100%; padding:8px; margin-bottom:10px; background:#1c1c1f; color:#fff; border:1px solid var(--border-color); border-radius:6px;">
                <option value="" disabled selected>-- Выберите результат --</option>
                <?php foreach ($my_items as $item): ?>
                    <option value="<?php echo $item['id']; ?>"><?php echo htmlspecialchars($item['name']); ?></option>
                <?php endforeach; ?>
            </select>

            <label style="font-size: 0.85rem; font-weight: bold;">Сколько выпустили (кол-во):</label>
            <input type="number" name="prod_qty" min="1" value="1" required style="width:100%; margin-bottom:15px;">

            <button type="submit" class="btn btn-success" style="width: 100%; padding: 10px;">🔨 Зафиксировать выпуск</button>
        </form>
    </div>

    <!-- ФОРМА ПЕРЕМЕЩЕНИЯ -->
    <div class="card">
        <h3>🚀 Перемещение в другой цех</h3>
        <form method="POST" action="" style="margin-top: 15px;">
            <input type="hidden" name="shift_action" value="transfer">

            <label style="font-size: 0.85rem; font-weight: bold;">Что перемещаем:</label>
            <select name="transfer_item_id" required style="width:100%; padding:8px; margin-bottom:10px; background:#1c1c1f; color:#fff; border:1px solid var(--border-color); border-radius:6px;">
                <option value="" disabled selected>-- Выберите деталь --</option>
                <?php foreach ($my_items as $item): ?>
                    <option value="<?php echo $item['id']; ?>"><?php echo htmlspecialchars($item['name']); ?> (доступно: <?php echo $item['qty']; ?>)</option>
                <?php endforeach; ?>
            </select>

            <label style="font-size: 0.85rem; font-weight: bold;">Количество:</label>
            <input type="number" name="qty" min="1" value="1" required style="width:100%; margin-bottom:10px;">

            <label style="font-size: 0.85rem; font-weight: bold;">Куда передаём (Цех-получатель):</label>
            <select name="target_workshop" required style="width:100%; padding:8px; margin-bottom:15px; background:#1c1c1f; color:#fff; border:1px solid var(--border-color); border-radius:6px;">
                <option value="" disabled selected>-- Выберите цех --</option>
                <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                    <?php if ((int)$id !== $user_ws): ?>
                        <option value="<?php echo $id; ?>">🏭 <?php echo htmlspecialchars($info['name']); ?></option>
                    <?php endif; ?>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="btn" style="width: 100%; padding: 10px; background: #3b82f6; color: white;">🚀 Отправить на следующий этап</button>
        </form>
    </div>
</div>

<!-- ТЕКУЩИЕ ОСТАТКИ ЦЕХА -->
<div class="card">
    <h3>📦 Актуальные остатки участка: <?php echo htmlspecialchars($ws_info['name'] ?? ''); ?></h3>
    <div style="margin-top: 15px; display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 15px;">
        <?php if (!empty($my_items)): ?>
            <?php foreach ($my_items as $item): ?>
                <?php $is_low = ((int)$item['qty'] < 15); ?>
                <div style="background: #1c1c1f; border: 1px solid <?php echo $is_low ? '#f87171' : 'var(--border-color)'; ?>; padding: 12px; border-radius: 8px; display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <div style="font-weight: bold; font-size: 0.9rem;"><?php echo htmlspecialchars($item['name']); ?></div>
                    </div>
                    <span style="font-size: 1.1rem; font-weight: bold; color: <?php echo $is_low ? '#f87171' : '#4ade80'; ?>;"><?php echo $item['qty']; ?> шт</span>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p style="color: var(--text-muted); font-style: italic;">Номенклатура для этого цеха не заведена.</p>
        <?php endif; ?>
    </div>
</div>
