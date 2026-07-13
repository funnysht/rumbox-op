<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Защита: файл должен подключаться только внутри index.php
if (!isset($_SESSION['user']) || (int)($_SESSION['user']['current_workshop'] ?? 0) !== 3) {
    echo "<div class='alert-card danger'>Доступ ограничен: только для сотрудников лазерного цеха.</div>";
    exit;
}

$ws_id = 3; // ID Лазерного цеха
$db_file = $WORKSHOPS_DB[$ws_id]['db'];
$laser_items = load_json($db_file);

// === ОБРАБОТЧИК ДЕЙСТВИЙ (ПОСТ-ЗАПРОСЫ) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['laser_action'])) {
    $action = $_POST['laser_action'];
    $item_name = trim($_POST['item_name'] ?? '');
    $qty = (int)($_POST['qty'] ?? 0);
    $username = $_SESSION['user']['name'] ?? 'Рабочий Лазера';

    if (empty($item_name) || $qty <= 0) {
        $_SESSION['shift_error'] = "⚠️ Укажите корректное название детали и количество.";
        header("Location: index.php");
        exit;
    }

    // Вспомогательная функция для безопасного получения текущего остатка
    $get_current_stock = function($items, $name) {
        if (!isset($items[$name])) return 0;
        return is_array($items[$name]) ? (int)($items[$name]['count'] ?? 0) : (int)$items[$name];
    };

    // Вспомогательная функция для обновления баланса с сохранением исходной структуры (plain или array)
    $update_stock = function(&$items, $name, $change) {
        if (isset($items[$name]) && is_array($items[$name])) {
            $items[$name]['count'] = (int)($items[$name]['count'] ?? 0) + $change;
        } else {
            // Если старый формат или позиции не было — сохраняем как plain int для совместимости
            $current = isset($items[$name]) ? (int)$items[$name] : 0;
            $items[$name] = $current + $change;
        }
    };

    // 1. ОПЕРАЦИЯ: ПРОИЗВОДСТВО
    if ($action === 'produce') {
        $update_stock($laser_items, $item_name, $qty);
        save_json($db_file, $laser_items);

        // Пишем лог производства
        $new_log = [
            "time" => date("Y-m-d H:i:s"),
            "user" => $username,
            "workshop" => $ws_id,
            "item" => "Производство: " . $item_name,
            "qty" => $qty
        ];
        $all_logs = load_json(HISTORY_FILE);
        $all_logs[] = $new_log;
        save_json(HISTORY_FILE, $all_logs);

        $_SESSION['shift_success'] = "✅ Успешно произведено: {$item_name} ({$qty} шт.)";
    }

    // 2. ОПЕРАЦИЯ: ПЕРЕМЕЩЕНИЕ В УЧАСТОК СБОРКИ (ЦЕХ #1)
    if ($action === 'transfer') {
        $current_stock = $get_current_stock($laser_items, $item_name);

        // Жесткая валидация остатков (Защита от ухода в минус)
        if ($qty > $current_stock) {
            $_SESSION['shift_error'] = "🚨 Ошибка списания! На складе лазера всего {$current_stock} шт. детали «{$item_name}», а вы пытаетесь переместить {$qty} шт.";
            header("Location: index.php");
            exit;
        }

        // Списываем из лазерного цеха
        $update_stock($laser_items, $item_name, -$qty);
        save_json($db_file, $laser_items);

        // Начисляем в целевой цех (Участок сборки — ID: 1)
        $target_ws = 1;
        $target_db_file = $WORKSHOPS_DB[$target_ws]['db'];
        $target_items = load_json($target_db_file);
        $update_stock($target_items, $item_name, $qty);
        save_json($target_db_file, $target_items);

        // Пишем лог перемещения (qty с минусом для текущего цеха)
        $new_log = [
            "time" => date("Y-m-d H:i:s"),
            "user" => $username,
            "workshop" => $ws_id,
            "item" => "Перемещение в «" . $WORKSHOPS_DB[$target_ws]['name'] . "»: " . $item_name,
            "qty" => -$qty
        ];
        $all_logs = load_json(HISTORY_FILE);
        $all_logs[] = $new_log;
        save_json(HISTORY_FILE, $all_logs);

        $_SESSION['shift_success'] = "🚀 Детали перемещены в сборку: {$item_name} ({$qty} шт.)";
    }

    header("Location: index.php");
    exit;
}
?>

<!-- ИНТЕРФЕЙС СМЕНЫ ЛАЗЕРНОГО ЦЕХА -->
<div class="card" style="margin-bottom: 25px;">
    <h3>🛠️ Быстрые действия: Изготовление и Отправка</h3>
    <p style="color: var(--text-muted); font-size: 0.85rem; margin-bottom: 15px;">
        Выберите деталь из списка вашей базы, укажите количество и выберите нужную операцию.
    </p>

    <form method="POST" action="" style="display: flex; flex-wrap: wrap; gap: 15px; align-items: flex-end;">
        <div class="form-group" style="flex: 1; min-width: 200px; margin-bottom: 0;">
            <label style="font-weight: bold; margin-bottom: 5px; display: block; font-size: 0.85rem;">Деталь / Заготовка:</label>
            <select name="item_name" required style="width: 100%; padding: 10px; background: #1c1c1f; border: 1px solid var(--border-color); color: #fff; border-radius: 6px;">
                <option value="" disabled selected>-- Выберите деталь --</option>
                <?php if (!empty($laser_items)): ?>
                    <?php foreach ($laser_items as $key => $row): ?>
                        <?php 
                        $name = is_array($row) ? ($row['name'] ?? $key) : $key; 
                        $count = is_array($row) ? (int)($row['count'] ?? 0) : (int)$row;
                        ?>
                        <option value="<?php echo htmlspecialchars($name); ?>">
                            <?php echo htmlspecialchars($name); ?> (в наличии: <?php echo $count; ?> шт)
                        </option>
                    <?php endforeach; ?>
                <?php else: ?>
                    <option value="" disabled>Номенклатура пуста (добавьте через Конструктор)</option>
                <?php endif; ?>
            </select>
        </div>

        <div class="form-group" style="width: 130px; margin-bottom: 0;">
            <label style="font-weight: bold; margin-bottom: 5px; display: block; font-size: 0.85rem;">Количество:</label>
            <input type="number" name="qty" min="1" value="1" required style="width: 100%; padding: 9px; margin-bottom: 0;">
        </div>

        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
            <button type="submit" name="laser_action" value="produce" class="btn btn-success" style="padding: 11px 20px;">
                🔨 Произвести
            </button>
            <button type="submit" name="laser_action" value="transfer" class="btn" style="padding: 11px 20px; background: #3b82f6; color: white;">
                🚀 Отправить в сборку
            </button>
        </div>
    </form>
</div>

<!-- ТЕКУЩИЕ ОСТАТКИ ДАННОГО ЦЕХА -->
<div class="card">
    <h3>📦 Склад заготовок лазерного участка</h3>
    <div style="margin-top: 15px;">
        <?php if (!empty($laser_items)): ?>
            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 15px;">
                <?php foreach ($laser_items as $key => $row): ?>
                    <?php 
                    $name = is_array($row) ? ($row['name'] ?? $key) : $key; 
                    $count = is_array($row) ? (int)($row['count'] ?? 0) : (int)$row;
                    $is_low = ($count < 15); // Твой лимит critical_limit из index.php
                    ?>
                    <div style="background: #1c1c1f; border: 1px solid <?php echo $is_low ? '#f87171' : 'var(--border-color)'; ?>; padding: 12px; border-radius: 8px; display: flex; justify-content: space-between; align-items: center;">
                        <div>
                            <div style="font-weight: bold; font-size: 0.9rem;"><?php echo htmlspecialchars($name); ?></div>
                            <?php if ($is_low): ?>
                                <small style="color: #f87171; display: block; font-size: 0.75rem; margin-top: 2px;">⚠️ Мало на складе</small>
                            <?php endif; ?>
                        </div>
                        <span style="font-size: 1.1rem; font-weight: bold; color: <?php echo $is_low ? '#f87171' : '#4ade80'; ?>;">
                            <?php echo $count; ?> <span style="font-size: 0.75rem; color: var(--text-muted);">шт</span>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p style="color: var(--text-muted); font-style: italic;">База пуста. Добавьте новые блоки в Конструкторе румбоксов, привязав их к Лазерному цеху.</p>
        <?php endif; ?>
    </div>
</div>
