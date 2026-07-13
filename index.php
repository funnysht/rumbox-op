<?php
// Принудительно включаем отображение ошибок для отладки в WSL
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Перехватчик критических падений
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

// === ОБРАБОТЧИК API ДЛЯ КОНСТРУКТОРА ===
if (isset($_GET['constructor_api'])) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $role = $_SESSION['user']['role'] ?? 'worker';
    $username = $_SESSION['user']['name'] ?? '';
    if ($role !== 'admin' && $username !== 'admin') {
        header('HTTP/1.1 403 Forbidden');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Доступ запрещен']);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    $api_action = $_GET['constructor_api'];

    if ($api_action === 'get_roomboxes') {
        $roomboxes = load_json('data/roomboxes.json');
        echo json_encode($roomboxes);
        exit;
    }

    if ($api_action === 'save_roombox') {
        $raw_data = file_get_contents('php://input');
        $payload = json_decode($raw_data, true);
        if (!$payload || empty($payload['name'])) {
            echo json_encode(['success' => false, 'error' => 'Неверное имя или формат данных']);
            exit;
        }

        $roomboxes = load_json('data/roomboxes.json');
        $id = $payload['id'] ?? '';
        if (empty($id)) {
            $id = 'rb_' . uniqid();
            $payload['id'] = $id;
        }

        // Обновляем или добавляем румбокс
        $found = false;
        foreach ($roomboxes as &$rb) {
            if ($rb['id'] === $id) {
                $rb = $payload;
                $found = true;
                break;
            }
        }
        if (!$found) {
            $roomboxes[] = $payload;
        }
        save_json('data/roomboxes.json', $roomboxes);

        // Распространяем (propagate) новые элементы по всем базам данных цехов
        $updated_databases = [];
        if (!empty($payload['blocks'])) {
            foreach ($payload['blocks'] as $block) {
                $item_name = trim($block['name'] ?? '');
                $workshop_id = (int)($block['workshop'] ?? 0);
                if (!empty($item_name) && array_key_exists($workshop_id, $WORKSHOPS_DB)) {
                    $db_file = $WORKSHOPS_DB[$workshop_id]['db'];
                    if (!isset($updated_databases[$workshop_id])) {
                        $updated_databases[$workshop_id] = load_json($db_file);
                    }
                    if (!isset($updated_databases[$workshop_id][$item_name])) {
                        $updated_databases[$workshop_id][$item_name] = 0; // Инициализируем с 0
                    }
                }
            }
        }

        foreach ($updated_databases as $ws_id => $data) {
            $db_file = $WORKSHOPS_DB[$ws_id]['db'];
            save_json($db_file, $data);
        }

        echo json_encode(['success' => true, 'id' => $id]);
        exit;
    }

    if ($api_action === 'delete_roombox') {
        $raw_data = file_get_contents('php://input');
        $payload = json_decode($raw_data, true);
        $id = $payload['id'] ?? '';
        if (empty($id)) {
            echo json_encode(['success' => false, 'error' => 'ID румбокса не передан']);
            exit;
        }

        $roomboxes = load_json('data/roomboxes.json');
        $new_roomboxes = [];
        foreach ($roomboxes as $rb) {
            if ($rb['id'] !== $id) {
                $new_roomboxes[] = $rb;
            }
        }
        save_json('data/roomboxes.json', $new_roomboxes);
        echo json_encode(['success' => true]);
        exit;
    }

    if ($api_action === 'get_stocks') {
        $stocks = [];
        foreach ($WORKSHOPS_DB as $ws_id => $ws_info) {
            $stocks[$ws_id] = load_json($ws_info['db']);
        }
        echo json_encode($stocks);
        exit;
    }

    header('HTTP/1.1 400 Bad Request');
    echo json_encode(['error' => 'Неизвестный экшен API']);
    exit;
}

$critical_limit = 15;
$is_db = isset($_GET['db']);

// === ОБРАБОТЧИК ВЫХОДА ИЗ СИСТЕМЫ ===
if (isset($_GET['logout']) && $_GET['logout'] == 1) {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy();
    header("Location: index.php");
    exit;
}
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

<?php if (!isset($_SESSION['user'])): ?>
    <?php include 'components/auth.php'; ?>
<?php else: ?>

    <?php 
    $user_ws = (int)($_SESSION['user']['current_workshop'] ?? 1);
    $user_role = $_SESSION['user']['role'] ?? 'worker'; // Получаем роль (по умолчанию worker)
    ?>

    <header>
        <div class="user-profile-container">
            <div class="avatar-circle" onclick="toggleProfileMenu(event)">
                <?php echo htmlspecialchars($_SESSION['user']['avatar'] ?? '👤'); ?>
            </div>
            <div id="profile-dropdown" class="profile-menu">
                <div class="menu-user-info">
                    <strong><?php echo htmlspecialchars($_SESSION['user']['name']); ?></strong>
                    <span class="menu-workshop-badge">
                        <?php echo htmlspecialchars($WORKSHOPS_DB[$user_ws]['name'] ?? 'Не привязан'); ?>
                    </span>
                </div>
                <hr>
                <button class="menu-item-btn" onclick="openTab(event, 'profile-settings')">Настройки</button>
                <a href="index.php?logout=1" class="menu-item-btn logout-link">Выход</a>
            </div>
        </div>
        <nav>
            <button class="tab-btn <?php echo !$is_db ? 'active' : ''; ?>" onclick="openTab(event, 'work-shift')">Смена</button>
            <button class="tab-btn" onclick="openTab(event, 'monitor')">Склад</button>
            <button class="tab-btn" onclick="openTab(event, 'history-tab')">Логи</button>
            
            <!-- Доступ к вкладке управления базами только для admin -->
            <?php if ($user_role === 'admin' || $_SESSION['user']['name'] === 'admin'): ?>
                <button class="tab-btn <?php echo $is_db ? 'active' : ''; ?>" onclick="openTab(event, 'admin')">Base</button>
                <button class="tab-btn" onclick="openTab(event, 'constructor')">Конструктор</button>
            <?php endif; ?>
        </nav>
    </header>

    <main class="container">

        <!-- Вкладка: РАБОЧАЯ СМЕНА -->
        <section id="work-shift" class="tab-content" style="display: <?php echo !$is_db ? 'block' : 'none'; ?>;">
            <?php $ws_name = $WORKSHOPS_DB[$user_ws]['name'] ?? 'Неизвестный цех'; ?>
            <h2>Текущая смена: <?php echo htmlspecialchars($ws_name); ?></h2>
            
            <!-- Вывод FLASH-уведомлений об операциях -->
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

            <?php 
            // Динамическое и модульное подключение активных файлов-компонентов
            if ($user_ws === 1) {
                include 'components/assembly.php';
            } elseif ($user_ws === 2) {
                include 'components/sklad_komplekt.php';
            } elseif ($user_ws === 3) {
                include 'components/laser.php';
            } elseif ($user_ws === 4) {
                include 'components/uv.php';
            } elseif ($user_ws === 5) {
                include 'components/print3d.php';
            } else {
                echo "<div class='card'><h3>⚠️ Ошибка</h3><p style='color: var(--danger);'>К вашему профилю не привязан действующий цех.</p></div>";
            }
            ?>
        </section>

        <!-- Вкладка: МОНИТОР СКЛАДА -->
        <section id="monitor" class="tab-content" style="display: none;">
            <div class="search-container">
                <input type="text" id="warehouse-search" placeholder="🔍 Начните писать название детали..." oninput="filterWarehouseItems()">
            </div>

            <div id="warehouse-lists">
                <?php foreach ($WORKSHOPS_DB as $ws_id => $ws_info): ?>
                    <?php $items = load_json($ws_info['db']); ?>
                    <div class="workshop-section-group">
                        <div class="workshop-divider-title"><?php echo htmlspecialchars($ws_info['name']); ?></div>
                        <div class="alert-zone">
                            <?php if(!empty($items) && is_array($items)): ?>
                                <?php foreach ($items as $key => $row): ?>
                                    <?php 
                                    if (!is_array($row)) {
                                        $item_name = $key;
                                        $count = (int)$row;
                                    } else {
                                        $item_name = $row['name'] ?? 'Неизвестная деталь';
                                        $count = (int)($row['count'] ?? 0);
                                    }
                                    ?>
                                    <div class="alert-card <?php echo ($count < $critical_limit) ? 'danger' : 'good'; ?>" data-name="<?php echo htmlspecialchars($item_name); ?>">
                                        <h4><?php echo htmlspecialchars($item_name); ?></h4>
                                        <span class="count"><?php echo $count; ?> шт.</span>
                                        <?php if ($count < $critical_limit): ?>
                                            <div class="warning-text">⚠️ Осталось мало</div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="empty-notify-text">В этом цеху пока нет сохранённых позиций.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Вкладка: ИСТОРИЯ ОПЕРАЦИЙ (ЛОГИ) -->
        <section id="history-tab" class="tab-content" style="display: none;">
            <?php include 'components/history.php'; ?>
        </section>

        <!-- Вкладка: УПРАВЛЕНИЕ БАЗОЙ (ДОСТУПНА ТОЛЬКО АДМИНУ) -->
        <?php if ($user_role === 'admin' || $_SESSION['user']['name'] === 'admin'): ?>
            <section id="admin" class="tab-content" style="display: <?php echo $is_db ? 'block' : 'none'; ?>;">
                <?php include 'components/admin.php'; ?>
            </section>
        <?php endif; ?>

        <!-- Вкладка: КОНСТРУКТОР И МОНИТОР РУМБОКСОВ (ДОСТУПНА ТОЛЬКО АДМИНУ) -->
        <?php if ($user_role === 'admin' || $_SESSION['user']['name'] === 'admin'): ?>
            <section id="constructor" class="tab-content" style="display: none;">
                <?php include 'components/constructor.php'; ?>
            </section>
        <?php endif; ?>

        <!-- Вкладка: НАСТРОЙКИ ПРОФИЛЯ -->
        <section id="profile-settings" class="tab-content" style="display: none;">
            <?php include 'components/profile_settings.php'; ?>
        </section>

    </main>

<?php endif; ?>

</body>
</html>
