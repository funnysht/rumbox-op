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

// ==========================================
// ОБРАБОТКА ДЕЙСТВИЙ ИЗ ORDERS_VIEW (ДО ВЫВОДА HTML)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $dbJsonDir = __DIR__ . '/db_json';


    // 4. Сброс прогресса операции из модалки
    if (isset($_POST['action_reset_task'])) {
        $folder = $_POST['folder'] ?? '';
        $order_id = $_POST['order_id'] ?? '';
        $task_id = $_POST['task_id'] ?? '';

        if ($folder && $order_id && $task_id) {
            try {
                $core = new ProductionCore($dbJsonDir . '/' . $folder);
                $core->resetTaskStatus($order_id, $task_id);
                header("Location: " . $_SERVER['PHP_SELF']);
                exit;
            } catch (Exception $e) {
                $_SESSION['order_error'] = $e->getMessage();
            }
        }
    }
}

// ==========================================
// ПЕРЕХВАТ AJAX-ЗАПРОСА КОНСТРУКТОРА
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'save_structure') {
    header('Content-Type: application/json');
    
    $storageDir = dirname(getWritableStoragePath(__DIR__ . '/db_json/.placeholder'));
    $targetFolder = isset($_GET['folder']) ? trim($_GET['folder']) : '';
    
    if (empty($targetFolder)) {
        echo json_encode(['status' => 'error', 'message' => 'Не указано имя папки для сохранения']);
        exit;
    }

    $currentProjectDir = $storageDir . '/' . $targetFolder;
    $jsonData = file_get_contents('php://input');
    $data = json_decode($jsonData, true);

    if (!$data || !isset($data['items']) || !isset($data['routings']) || !isset($data['layout'])) {
        echo json_encode(['status' => 'error', 'message' => 'Неверный формат данных или отсутствует разметка']);
        exit;
    }

    try {
        if (!is_dir($currentProjectDir)) {
            if (!@mkdir($currentProjectDir, 0777, true) && !is_dir($currentProjectDir)) {
                throw new Exception('Не удалось создать папку для структуры. Проверьте права доступа к каталогу db_json.');
            }
        }

        // 1. Сохраняем номенклатуру (items.json) в подпапку
        $itemsData = [];
        foreach ($data['items'] as $item) {
            $itemsData[$item['id']] = [
                'id' => $item['id'],
                'name' => $item['name'],
                'type' => $item['type'],
                'updated_at' => date('Y-m-d H:i:s')
            ];
        }
        json_update_locked($currentProjectDir . '/items.json', function(array &$current) use ($itemsData) {
            return $itemsData; // конструктор всегда сохраняет полный снимок номенклатуры целиком
        });

        // 2. Сохраняем технологические карты (routings.json) в подпапку
        $routingsData = [];
        $droppedDanglingInputs = []; // для сообщения пользователю, если что-то отфильтровали
        foreach ($data['routings'] as $route) {
            $cleanInputs = [];
            foreach ($route['input_items'] as $input) {
                // Страховка от "призрачных" связей из конструктора (например, если узел
                // переименовали, а ссылка на старый ID где-то не обновилась): ссылка на
                // несуществующую деталь молча теряется, а не портит граф заказа при расчёте.
                if (!isset($itemsData[$input['item_id']])) {
                    $droppedDanglingInputs[] = $input['item_id'] . ' -> ' . $route['product_id'];
                    continue;
                }
                $cleanInputs[] = [
                    'item_id' => $input['item_id'],
                    'qty_per_unit' => (float)$input['qty_per_unit']
                ];
            }
            $routingsData[$route['product_id']] = [
                'product_id' => $route['product_id'],
                'workshop' => $route['workshop'],
                'operation' => $route['operation'],
                'output_ratio' => (float)$route['output_ratio'],
                'execution_time' => (float)($route['execution_time'] ?? 0),
                'input_items' => $cleanInputs
            ];
        }
        json_update_locked($currentProjectDir . '/routings.json', function(array &$current) use ($routingsData) {
            return $routingsData;
        });

        // 3. Сохраняем визуальное расположение (layout.json) в подпапку
        json_update_locked($currentProjectDir . '/layout.json', function(array &$current) use ($data) {
            return $data['layout'];
        });

        // 4. Инициализируем пустой orders.json, если его еще нет (атомарно, без гонки создания)
        $ordersFile = $currentProjectDir . '/orders.json';
        if (!file_exists($ordersFile)) {
            $fp = @fopen($ordersFile, 'x');
            if ($fp !== false) {
                fwrite($fp, json_encode([], JSON_PRETTY_PRINT));
                fclose($fp);
            }
        }

        // 5. Заводим узлы графа на складах их цехов и на общих складах
        // Идентификаторы складов — те же константы, что использует ProductionCore
        // при списании/приёмке (processWarehouseTransfer), чтобы не разъезжались
        $rawWorkshopId = ProductionCore::RAW_WAREHOUSE_ID;
        $fgWorkshopId = ProductionCore::FG_WAREHOUSE_ID;

        // 5.1. Сначала распределяем сырье (raw) и готовую продукцию (finished) по путям из базы
        foreach ($itemsData as $itemId => $item) {
            $type = $item['type'] ?? 'semi';
            $itemName = $item['name'] ?? $itemId;

            $warehouseFile = null;
            if ($type === 'raw' && isset($WORKSHOPS_DB[$rawWorkshopId]['db'])) {
                $warehouseFile = __DIR__ . '/' . ltrim($WORKSHOPS_DB[$rawWorkshopId]['db'], '/');
            } elseif ($type === 'finished' && isset($WORKSHOPS_DB[$fgWorkshopId]['db'])) {
                $warehouseFile = __DIR__ . '/' . ltrim($WORKSHOPS_DB[$fgWorkshopId]['db'], '/');
            }

            if ($warehouseFile !== null) {
                json_update_locked($warehouseFile, function(array &$stock) use ($itemId, $itemName) {
                    foreach ($stock as $node) {
                        if (($node['id'] ?? null) === $itemId) {
                            return; // такая позиция уже есть на складе — не трогаем
                        }
                    }
                    $stock[] = ['id' => $itemId, 'name' => $itemName, 'qty' => 0, 'qty_free' => 0];
                });
            }
        }

        // 5.2. Затем распределяем полуфабрикаты (semi) И СЫРЬЁ (raw) по складам их
        // производственных цехов. Для raw это важно ОТДЕЛЬНО от 5.1: 5.1 заводит
        // позицию на ЦЕНТРАЛЬНОМ складе приёмки (откуда её физически забирают),
        // а здесь — в цехе, КУДА её забирают операцией "Взять со склада" (именно
        // туда processWarehouseTransfer теперь кладёт материал при сдаче этой
        // задачи, а следующая операция потом списывает его уже отсюда, а не
        // напрямую с центрального склада).
        foreach ($routingsData as $route) {
            $productId = $route['product_id'];
            $itemType = $itemsData[$productId]['type'] ?? 'semi';

            if ($itemType === 'semi' || $itemType === 'raw') {
                $workshopId = (int)$route['workshop'];
                if (!isset($WORKSHOPS_DB[$workshopId]['db'])) {
                    continue; // цех не найден в справочнике — пропускаем, ничего не ломаем
                }
                
                $warehouseFile = __DIR__ . '/' . ltrim($WORKSHOPS_DB[$workshopId]['db'], '/');
                $itemName = $itemsData[$productId]['name'] ?? $productId;

                json_update_locked($warehouseFile, function(array &$stock) use ($productId, $itemName) {
                    foreach ($stock as $node) {
                        if (($node['id'] ?? null) === $productId) {
                            return; // такая позиция уже есть на складе — не трогаем
                        }
                    }
                    $stock[] = ['id' => $productId, 'name' => $itemName, 'qty' => 0, 'qty_free' => 0];
                });
            }
        }

        $message = 'Структура успешно изолирована и сохранена!';
        if (!empty($droppedDanglingInputs)) {
            $message .= ' Внимание: отброшены битые связи на несуществующие детали (' . implode(', ', $droppedDanglingInputs) . ') — перепроверьте эти узлы в конструкторе.';
        }
        echo json_encode(['status' => 'success', 'message' => $message]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// ==========================================
// ПЕРЕХВАТ AJAX-ЗАПРОСА НА ЗАГРУЗКУ СТРУКТУРЫ (API ДЛЯ КОНСТРУКТОРА)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action']) && $_GET['action'] === 'get_structure') {
    header('Content-Type: application/json');
    
    $storageDir = dirname(getWritableStoragePath(__DIR__ . '/db_json/.placeholder'));
    $targetFolder = isset($_GET['folder']) ? trim($_GET['folder']) : '';
    
    // Защита от выхода за пределы папки (Directory Traversal)
    $targetFolder = preg_replace('/[\/\\?%*:|"<>\s]/', '_', $targetFolder);
    
    if (empty($targetFolder)) {
        echo json_encode(['status' => 'error', 'message' => 'Не указано имя папки для загрузки']);
        exit;
    }

    $currentProjectDir = $storageDir . '/' . $targetFolder;

    if (!is_dir($currentProjectDir)) {
        echo json_encode(['status' => 'error', 'message' => 'Указанная папка со структурой не найдена']);
        exit;
    }

    $itemsFile = $currentProjectDir . '/items.json';
    $routingsFile = $currentProjectDir . '/routings.json';
    $layoutFile = $currentProjectDir . '/layout.json';

    try {
        // Читаем файлы. Так как мы сохраняли их как ассоциативные массивы (ключ = ID), 
        // для JS-конструктора сбрасываем ключи через array_values, чтобы получился чистый массив [ {}, {} ]
        $itemsData = array_values(json_read_locked($itemsFile, []));
        $routingsData = array_values(json_read_locked($routingsFile, []));
        $layoutData = file_exists($layoutFile) ? json_read_locked($layoutFile, (object)[]) : (object)[];

        echo json_encode([
            'status' => 'success',
            'items' => $itemsData,
            'routings' => $routingsData,
            'layout' => $layoutData
        ], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => 'Ошибка при чтении файлов структуры: ' . $e->getMessage()]);
    }
    exit;
}
// ==========================================
// ОБРАБОТЧИК ВЫХОДА (LOGOUT)
// ==========================================
if (isset($_GET['logout']) && $_GET['logout'] == 1) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $_SESSION = array(); // Очищаем все переменные сессии
    if (ini_get("session_use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy(); // Уничтожаем сессию
    header("Location: index.php"); // Перенаправляем на чистый URL
    exit;
}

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

            $currentUserId = $_SESSION['user']['id'];
            json_update_locked(USERS_FILE, function(array &$users) use ($currentUserId, $new_ws) {
                foreach ($users as &$u) {
                    if ($u['id'] === $currentUserId) {
                        $u['current_workshop'] = $new_ws;
                        break;
                    }
                }
            });
        }
        header("Location: index.php");
        exit;
    }

    // Загрузка глобального состояния склада
    $db_data = load_json(STOCKS_FILE);
    $all_items = $db_data['items'] ?? [];
    $critical_limit = 15;

    // Готовим список цехов для JS-конструктора. Берем его напрямую из системной базы данных $WORKSHOPS_DB
    $workshops = [];
    if (isset($WORKSHOPS_DB) && is_array($WORKSHOPS_DB)) {
        foreach ($WORKSHOPS_DB as $wId => $wData) {
            $workshops[] = [
                'id' => $wId,
                'name' => $wData['name']
            ];
        }
    }
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <title>Учёт Производства Румбоксов</title>
    <link rel="stylesheet" href="css/style.css">
	<script>
        window.APP_CONFIG = { apiUrl: '<?php echo API_URL; ?>' };
    </script>
    <script src="js/script.js"></script>
</head>
<body>
    <main class="container">

        <!-- Вкладка: РАБОЧАЯ СМЕНА -->
        <section id="work-shift" class="tab-content" style="display: block;">         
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
  		<section id="stocks-tab" class="tab-content" style="display: none;">
      		<?php include 'components/stocks.php'; ?>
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
			<!-- Вставляем секцию нашего нового интерактивного монитора -->
            <section id="production-monitor" class="tab-content" style="display: none;">
                <?php include 'components/monitor.php'; ?>
            </section>
            <section id="admin" class="tab-content" style="display: none;">
                <?php include 'components/admin.php'; ?>
            </section>
            <section id="acquisition" class="tab-content" style="display: none;">
                <?php include 'components/acquisition.php'; ?>
            </section>
            <!-- ТУТ ПОДКЛЮЧАЕТСЯ НАШ ОБНОВЛЕННЫЙ КОМПОНЕНТ КОНСТРУКТОРА -->
            <section id="constructor" class="tab-content" style="display: none;">
                <?php include 'components/constructor.php'; ?>
            </section>
        <?php endif; ?>

        <section id="profile-settings" class="tab-content" style="display: none;">
            <?php include 'components/profile_settings.php'; ?>
        </section>

    </main>
    <!-- НИЖНИЙ НАВИГАТОР -->
        <nav class="bottom-nav" id="bottom-nav">
            <?php if ($user_role === 'admin' || $_SESSION['user']['name'] === 'admin'): ?>
                
                <!-- 1. Админ (меню вверх) -->
                <div class="nav-item" onclick="toggleUpMenu(event, 'admin-up-menu')">
                    <div class="icon-wrapper">
                        <span class="icon">⚙️</span>
                    </div>
                    <span class="text">Админ</span>
                    <div class="up-menu" id="admin-up-menu">
                        <button class="up-menu-btn" onclick="openTab(event, 'history-tab')">📜 Логи</button>
                        <button class="up-menu-btn" onclick="openTab(event, 'orders-tab')">📋 Заказы</button>
                        <button class="up-menu-btn" onclick="openTab(event, 'admin')">🗄️ База</button>
                        <button class="up-menu-btn" onclick="openTab(event, 'acquisition')">📥 Приёмка</button>
                    </div>
                </div>
    
                <!-- 2. Структура (меню вверх) -->
                <div class="nav-item" onclick="toggleUpMenu(event, 'struct-up-menu')">
                    <div class="icon-wrapper">
                        <span class="icon">🏗️</span>
                    </div>
                    <span class="text">Структура</span>
                    <div class="up-menu" id="struct-up-menu">
                        <button class="up-menu-btn" onclick="openTab(event, 'production-monitor')">📊 Монитор</button>
                        <button class="up-menu-btn" onclick="openTab(event, 'constructor')">🛠️ Конструктор</button>
                    </div>
                </div>
    
                <!-- 3. Смена (Главная кнопка) -->
                <div class="nav-item main-action active" onclick="openTab(event, 'work-shift')">
                    <div class="icon-bg">
                        <span class="icon">▶</span>
                    </div>
                    <span class="text">Смена</span>
                </div>
    
                <!-- 4. Склад -->
                <div class="nav-item" onclick="openTab(event, 'stocks-tab')">
                    <div class="icon-wrapper">
                        <span class="icon">📦</span>
                    </div>
                    <span class="text">Склад</span>
                </div>
    
                <!-- 5. Профиль -->
                <div class="nav-item" onclick="toggleProfileMenu(event)">
                    <div class="user-profile-container">
                        <div class="avatar-circle-small" id="header-avatar">
                            <?php echo htmlspecialchars($_SESSION['user']['avatar'] ?? '👤'); ?>
                        </div>
                        <div id="profile-dropdown" class="profile-menu">
                            <div class="profile-menu-header">
                                <b><?php echo htmlspecialchars($_SESSION['user']['name'] ?? 'Пользователь'); ?></b>
                            </div>
                            <button class="up-menu-btn" onclick="openTab(event, 'profile-settings')">⚙️ Настройки</button>
                            <button class="up-menu-btn text-red" onclick="window.location.href='index.php?logout=1'">🚪 Выйти</button>
                        </div>
                    </div>
                    <span class="text">Профиль</span>
                </div>
    
            <?php else: ?>
                <!-- ДЛЯ ОСТАЛЬНЫХ ПОЛЬЗОВАТЕЛЕЙ (3 кнопки) -->
                
                <!-- 1. Логи -->
                <div class="nav-item" onclick="openTab(event, 'history-tab')">
                    <div class="icon-wrapper">
                        <span class="icon">📝</span>
                    </div>
                    <span class="text">Логи</span>
                </div>
                
                <!-- 2. Смена (Главная кнопка) -->
                <div class="nav-item main-action active" onclick="openTab(event, 'work-shift')">
                    <div class="icon-bg">
                        <span class="icon">▶</span>
                    </div>
                    <span class="text">Смена</span>
                </div>
                
                <!-- 3. Профиль -->
                <div class="nav-item" onclick="toggleProfileMenu(event)">
                    <div class="user-profile-container">
                        <div class="avatar-circle-small" id="header-avatar">
                            <?php echo htmlspecialchars($_SESSION['user']['avatar'] ?? '👤'); ?>
                        </div>
                        <div id="profile-dropdown" class="profile-menu">
                            <div class="profile-menu-header">
                                <b><?php echo htmlspecialchars($_SESSION['user']['name'] ?? 'Пользователь'); ?></b>
                            </div>
                            <button class="up-menu-btn" onclick="openTab(event, 'profile-settings')">⚙️ Настройки</button>
                            <button class="up-menu-btn text-red" onclick="window.location.href='index.php?logout=1'">🚪 Выйти</button>
                        </div>
                    </div>
                    <span class="text">Профиль</span>
                </div>
            <?php endif; ?>
        </nav>
	<script>
		// =========================================
		// УМНЫЙ МЕНЕДЖЕР ЗАКРЫТИЯ ВСПЛЫВАЮЩИХ МЕНЮ
		// =========================================
		
		document.addEventListener('click', (e) => {
		    const target = e.target;
		
		    // Вспомогательная функция закрытия всех меню
		    const closeAll = () => {
		        document.querySelectorAll('.up-menu.show, .profile-menu.show, #profile-dropdown.show').forEach(m => {
		            m.classList.remove('show');
		        });
		    };
		
		    // 1. Клик по ЛЮБОЙ кнопке/ссылке внутри всплывающего меню -> закрываем всё
		    const clickedInsideMenuItem = target.closest('.up-menu button, .up-menu a, .up-menu-btn, .profile-menu button, .profile-menu a');
		    if (clickedInsideMenuItem) {
		        closeAll();
		        return;
		    }
		
		    // 2. Клик по иконке в нижней панели (переключение между кнопками)
		    const navItem = target.closest('.nav-item');
		    if (navItem) {
		        // Находим меню, привязанное к ЭТОЙ конкретной кнопке
		        const thisMenu = navItem.querySelector('.up-menu, .profile-menu, #profile-dropdown') ||
		                         (navItem.dataset.target ? document.querySelector('#' + navItem.dataset.target) : null);
		
		        // Закрываем ВСЕ ДРУГИЕ меню, чтобы не висело 2 штуки одновременно
		        document.querySelectorAll('.up-menu.show, .profile-menu.show, #profile-dropdown.show').forEach(m => {
		            if (m !== thisMenu) {
		                m.classList.remove('show');
		            }
		        });
		        return;
		    }
		
		    // 3. Клик вне нижней панели — закрываем всё
		    if (!target.closest('.bottom-nav')) {
		        closeAll();
		    }
		});
	</script>
</body>
</html>
<?php endif; ?>
