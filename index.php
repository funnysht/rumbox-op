<?php
// index.php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

register_shutdown_function(function() {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE])) {
        echo "<div style='background:#721c24; color:#f8d7da; padding:20px; font-family:monospace; position:fixed; top:0; left:0; width:100%; z-index:99999; border-bottom:3px solid #f5c6cb;'>";
        echo "<h2>💥 ОШИБКА НА СТРАНИЦЕ:</h2>";
        echo "<strong>Текст:</strong> " . $error['message'] . "<br><br>";
        echo "<strong>Файл:</strong> " . $error['file'] . "<br>";
        echo "<strong>Строка:</strong> " . $error['line'] . "<br>";
        echo "</div>";
    }
});

require_once 'config.php';
require_once 'erp_core.php'; // Наше ядро ERP/MRP

if (!isset($_SESSION['user'])): ?>
    <?php include 'components/auth.php'; ?>
<?php else: 
    $user_ws = (int)($_SESSION['user']['current_workshop'] ?? 1);
    $user_role = $_SESSION['user']['role'] ?? 'worker';

    // Обработчик смены цеха пользователем
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_workshop_runtime'])) {
        $new_ws = (int)$_POST['new_workshop_id'];
        if (isset($WORKSHOPS_DB[$new_ws])) {
            $_SESSION['user']['current_workshop'] = $new_ws;
            
            $users = load_json(USERS_FILE);
            foreach ($users as &$u) {
                if ($u['id'] === $_SESSION['user']['id']) {
                    $u['current_workshop'] = $new_ws;
                    break;
                }
            }
            save_json(USERS_FILE, $users);
        }
        header("Location: index.php");
        exit;
    }

    // Загрузка глобального состояния склада
    $db_data = load_json(STOCKS_FILE);
    $all_items = $db_data['items'] ?? [];
    $critical_limit = 15;
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <title>Учёт Производства Румбоксов</title>
    <link rel="stylesheet" href="css/style.css">
    <script src="js/script.js"></script>
</head>
<body>

    <header style="display: flex; align-items: center; justify-content: space-between; gap: 15px; flex-wrap: wrap;">
        <div style="display: flex; align-items: center; gap: 15px;">
            <div class="user-profile-container">
                <div class="avatar-circle" onclick="toggleProfileMenu(event)">
                    <?php echo htmlspecialchars($_SESSION['user']['avatar'] ?? '👤'); ?>
                </div>
                <div id="profile-dropdown" class="profile-menu">
                    <div class="menu-user-info">
                        <strong><?php echo htmlspecialchars($_SESSION['user']['name']); ?></strong>
                    </div>
                    <hr>
                    <button class="menu-item-btn" onclick="openTab(event, 'profile-settings')">Настройки</button>
                    <a href="index.php?logout=1" class="menu-item-btn logout-link">Выход</a>
                </div>
            </div>

            <!-- ИНТЕРАКТИВНЫЙ ПЕРЕКЛЮЧАТЕЛЬ ЦЕХА -->
            <form method="POST" action="" style="margin: 0;">
                <select name="new_workshop_id" onchange="this.form.submit()" style="padding: 6px 12px; background: #1c1c1f; color: #fff; border: 1px solid var(--border-color); border-radius: 20px; font-weight: bold; cursor: pointer;">
                    <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                        <option value="<?php echo $id; ?>" <?php echo $id === $user_ws ? 'selected' : ''; ?>>
                            🏭 <?php echo htmlspecialchars($info['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="change_workshop_runtime" value="1">
            </form>
        </div>

        <nav>
            <button class="tab-btn active" onclick="openTab(event, 'work-shift')">Смена</button>
            <button class="tab-btn" onclick="openTab(event, 'monitor')">Склад</button>
            <button class="tab-btn" onclick="openTab(event, 'orders-tab')">Заказы (ERP)</button>
            <button class="tab-btn" onclick="openTab(event, 'history-tab')">Логи</button>
            <?php if ($user_role === 'admin' || $_SESSION['user']['name'] === 'admin'): ?>
                <button class="tab-btn" onclick="openTab(event, 'admin')">Base</button>
                <button class="tab-btn" onclick="openTab(event, 'constructor')">Конструктор</button>
            <?php endif; ?>
        </nav>
    </header>

    <main class="container">

        <!-- Вкладка: РАБОЧАЯ СМЕНА -->
        <section id="work-shift" class="tab-content" style="display: block;">
            <h2>Текущая локация: <?php echo htmlspecialchars($WORKSHOPS_DB[$user_ws]['name'] ?? 'Неизвестный цех'); ?></h2>
            
            <?php if (isset($_SESSION['shift_success'])): ?>
                <div class="alert-card good" style="padding:12px; margin-bottom:15px; font-weight:bold;">
                    <?php echo htmlspecialchars($_SESSION['shift_success']); unset($_SESSION['shift_success']); ?>
                </div>
            <?php endif; ?>
            <?php if (isset($_SESSION['shift_error'])): ?>
                <div class="alert-card danger" style="padding:12px; margin-bottom:15px; font-weight:bold;">
                    <?php echo htmlspecialchars($_SESSION['shift_error']); unset($_SESSION['shift_error']); ?>
                </div>
            <?php endif; ?>

            <?php include 'components/shift.php'; ?>
        </section>

        <!-- ВКЛАДКА: ОБЩИЙ МОНИТОР СКЛАДА -->
        <section id="monitor" class="tab-content" style="display: none;">
            <div class="search-container">
                <input type="text" id="warehouse-search" placeholder="🔍 Начните писать название детали для фильтрации..." oninput="filterWarehouseItems()">
            </div>

            <div id="warehouse-lists">
                <?php foreach ($WORKSHOPS_DB as $ws_id => $info): ?>
                    <div class="workshop-section-group">
                        <div class="workshop-divider-title"><?php echo htmlspecialchars($info['name']); ?></div>
                        <div class="alert-zone">
                            <?php 
                            $ws_items = array_filter($all_items, function($item) use ($ws_id) {
                                return (int)($item['workshop_id'] ?? 0) === (int)$ws_id;
                            });

                            if (!empty($ws_items)): 
                                foreach ($ws_items as $item): 
                                    $count = (int)$item['qty'];
                                    $is_low = ($count < $critical_limit);
                            ?>
                                    <div class="alert-card <?php echo $is_low ? 'danger' : 'good'; ?>" data-name="<?php echo htmlspecialchars(mb_strtolower($item['name'])); ?>">
                                        <h4><?php echo htmlspecialchars($item['name']); ?></h4>
                                        <span class="count"><?php echo $count; ?> шт.</span>
                                        <?php if ($is_low): ?>
                                            <div class="warning-text">⚠️ Осталось мало</div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p style="color: var(--text-muted); font-style: italic; margin-left: 5px;">Нет позиций в этом цеху</p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- ВКЛАДКА: ЖИЗНЕННЫЙ ЦИКЛ ЗАКАЗОВ (ERP) -->
        <section id="orders-tab" class="tab-content" style="display: none;">
            <?php include 'components/orders_view.php'; ?>
        </section>

        <!-- Вкладка: ИСТОРИЯ ОПЕРАЦИЙ -->
        <section id="history-tab" class="tab-content" style="display: none;">
            <?php include 'components/history.php'; ?>
        </section>

        <!-- АДМИН ПАНЕЛИ -->
        <?php if ($user_role === 'admin' || $_SESSION['user']['name'] === 'admin'): ?>
            <section id="admin" class="tab-content" style="display: none;">
                <?php include 'components/admin.php'; ?>
            </section>
            <section id="constructor" class="tab-content" style="display: none;">
                <?php include 'components/constructor.php'; ?>
            </section>
        <?php endif; ?>

        <section id="profile-settings" class="tab-content" style="display: none;">
            <?php include 'components/profile_settings.php'; ?>
        </section>

    </main>
</body>
</html>
<?php endif; ?>
