<?php
// api.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

if (!isset($_SESSION['user'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Доступ ограничен. Авторизуйтесь.']);
    exit;
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/erp_core.php';

// Функция-хелпер для получения карты цехов
function getWorkshopsMap() {
    $workshopsMap = [];
    $workshopsFile = __DIR__ . '/data/workshops.json';
    $workshopsData = json_read_locked($workshopsFile, []);
    foreach ($workshopsData as $ws) {
        if (isset($ws['id']) && isset($ws['name'])) {
            $workshopsMap[$ws['id']] = $ws['name'];
        }
    }
    return $workshopsMap;
}

// Пишет одну строку в журнал "Логи" (вкладка История) — одна запись на одно
// действие пользователя (клик "Сдать" / ручная корректировка), а не на каждое
// внутреннее складское движение внутри processWarehouseTransfer.
function append_history_log(string $type, $workshopId, string $orderId, string $itemName, float $qty): void {
    update_json_locked(HISTORY_FILE, function(array &$logs) use ($type, $workshopId, $orderId, $itemName, $qty) {
        $logs[] = [
            'time' => date('Y-m-d H:i:s'),
            'user' => $_SESSION['user']['name'] ?? 'Система',
            'workshop' => $workshopId,
            'order_id' => $orderId,
            'item' => $itemName,
            'qty' => $qty,
            'type' => $type
        ];
    });
}

// --- ЗАГРУЗКА ФОТО К СТРОКЕ БРАКА (multipart/form-data, отдельная ветка ДО JSON-гейта) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_defect_photo') {
    try {
        if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception("Файл фото не получен.");
        }
        $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'heic'];
        $origName = $_FILES['photo']['name'];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            throw new Exception("Недопустимый формат файла. Разрешены: " . implode(', ', $allowedExt));
        }
        // 10 МБ — разумный потолок для фото с телефона
        if ($_FILES['photo']['size'] > 10 * 1024 * 1024) {
            throw new Exception("Файл слишком большой (максимум 10 МБ).");
        }

        $uploadDir = __DIR__ . '/uploads/defects';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }

        $safeName = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        $destPath = $uploadDir . '/' . $safeName;

        if (!move_uploaded_file($_FILES['photo']['tmp_name'], $destPath)) {
            throw new Exception("Не удалось сохранить файл на сервере.");
        }

        echo json_encode(['success' => true, 'photo_path' => 'uploads/defects/' . $safeName]);
        exit;
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// --- ОБРАБОТКА GET-ЗАПРОСОВ ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['get_order_status'])) {
    try {
        if (empty($_GET['order_id']) || empty($_GET['folder'])) {
            throw new Exception("Недостаточно параметров для получения статуса.");
        }
        $projectDir = __DIR__ . '/db_json/' . preg_replace('/[\/\\?%*:|"<>\s]/', '_', $_GET['folder']);
        $ordersFile = $projectDir . '/orders.json';
        if (!file_exists($ordersFile)) {
            throw new Exception("Файл заказов проекта не найден.");
        }
        $orders = json_read_locked($ordersFile, []);
        if (!isset($orders[$_GET['order_id']])) {
            throw new Exception("Заказ не найден.");
        }
        $order = $orders[$_GET['order_id']];
        foreach (($order['tasks'] ?? []) as $tid => $t) {
            $order['tasks'][$tid]['available_qty'] = ProductionCore::getEffectiveAvailableQty($order, $t);
        }
        // НОВОЕ: Считаем суммарное время для одиночного запроса статуса
        $order['time_metrics'] = ProductionCore::calculateOrderTimes($order);
        echo json_encode(['success' => true, 'order' => $order]);
        exit;
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

// --- ОБРАБОТКА POST-ЗАПРОСОВ ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    try {
        $json = file_get_contents('php://input');
        $data = json_decode($json, true);

        $action = $data['action'] ?? '';

        // НОВОЕ: Запрос всех заказов системы (SPA-сборка)
        if ($action === 'get_all_orders') {
            $dbJsonDir = __DIR__ . '/db_json';
            $savedProjects = [];
            if (is_dir($dbJsonDir)) {
                $dirs = scandir($dbJsonDir);
                foreach ($dirs as $dir) {
                    if ($dir !== '.' && $dir !== '..' && is_dir($dbJsonDir . '/' . $dir)) {
                        $savedProjects[] = $dir;
                    }
                }
            }

            $allOrders = [];
            foreach ($savedProjects as $projectFolder) {
                $ordersFile = $dbJsonDir . '/' . $projectFolder . '/orders.json';
                if (file_exists($ordersFile)) {
                    $projectOrders = json_read_locked($ordersFile, []);
                    foreach ($projectOrders as $o) {
                        $o['project_folder'] = $projectFolder;
                        // Дописываем реально доступное к сдаче количество в каждую задачу —
                        // с учётом общего буфера родителя на всех параллельных потребителей
                        foreach (($o['tasks'] ?? []) as $tid => $t) {
                            $o['tasks'][$tid]['available_qty'] = ProductionCore::getEffectiveAvailableQty($o, $t);
                        }
                        // НОВОЕ: Считаем суммарное время графа и добавляем в объект заказа
                        $o['time_metrics'] = ProductionCore::calculateOrderTimes($o);
                        $allOrders[] = $o;
                    }
                }
            }

            usort($allOrders, function($a, $b) {
                return strcmp($b['created_at'] ?? '', $a['created_at'] ?? '');
            });

            echo json_encode([
                'success' => true,
                'orders' => $allOrders,
                'workshops' => getWorkshopsMap()
            ]);
            exit;
        }

        // ЖИВОЕ ОБНОВЛЕНИЕ: лёгкий "пульс" — просто mtime всех orders.json (плюс
        // журналов истории/брака — от них тоже зависит вкладка "Логи"), без
        // парсинга JSON. Фронтенд дёргает это часто (раз в 3 сек), поэтому тут
        // не должно быть ничего тяжелее stat().
        if ($action === 'check_updates') {
            $dbJsonDir = __DIR__ . '/db_json';
            $version = 0;
            if (is_dir($dbJsonDir)) {
                foreach (scandir($dbJsonDir) as $dir) {
                    if ($dir === '.' || $dir === '..' || !is_dir($dbJsonDir . '/' . $dir)) continue;
                    $ordersFile = $dbJsonDir . '/' . $dir . '/orders.json';
                    if (file_exists($ordersFile)) {
                        $mtime = filemtime($ordersFile);
                        if ($mtime > $version) $version = $mtime;
                    }
                }
            }
            foreach ([HISTORY_FILE, DEFECTS_FILE] as $logFile) {
                if (file_exists($logFile)) {
                    $mtime = filemtime($logFile);
                    if ($mtime > $version) $version = $mtime;
                }
            }
            echo json_encode(['success' => true, 'version' => $version]);
            exit;
        }

        // ЖИВОЕ ОБНОВЛЕНИЕ: вкладка "Логи" — та же логика объединения двух
        // источников (HISTORY_FILE + DEFECTS_FILE), что и в components/history.php
        // при первой отрисовке, но в виде JSON для поллинга.
        if ($action === 'get_history_logs') {
            $production_logs = load_json(HISTORY_FILE);
            $defect_logs = load_json(DEFECTS_FILE);

            $logs = [];
            foreach ($production_logs as $log) {
                $wsId = $log['workshop'] ?? '';
                $logs[] = [
                    'time' => $log['time'] ?? '',
                    'user' => $log['user'] ?? 'Система',
                    'workshop_name' => is_numeric($wsId) && $wsId !== '' ? ($WORKSHOPS_DB[(int)$wsId]['name'] ?? "Цех #$wsId") : (!empty($wsId) ? $wsId : 'Не указан'),
                    'order_id' => $log['order_id'] ?? '',
                    'item' => $log['item'] ?? '',
                    'qty' => (float)($log['qty'] ?? 0),
                    'type' => $log['type'] ?? 'production'
                ];
            }
            foreach ($defect_logs as $log) {
                $itemLabel = $log['item_name'] ?? '';
                if (!empty($log['reason'])) {
                    $itemLabel .= ' — ' . $log['reason'];
                }
                $wsId = $log['reported_by_workshop'] ?? '';
                $logs[] = [
                    'time' => $log['created_at'] ?? '',
                    'user' => $log['reported_by_name'] ?? 'Система',
                    'workshop_name' => is_numeric($wsId) && $wsId !== '' ? ($WORKSHOPS_DB[(int)$wsId]['name'] ?? "Цех #$wsId") : (!empty($wsId) ? $wsId : 'Не указан'),
                    'order_id' => $log['order_id'] ?? '',
                    'item' => $itemLabel,
                    'qty' => -1 * (float)($log['qty'] ?? 0),
                    'type' => 'defect'
                ];
            }

            usort($logs, function($a, $b) {
                return strtotime($b['time'] ?? '') - strtotime($a['time'] ?? '');
            });

            echo json_encode(['success' => true, 'logs' => $logs]);
            exit;
        }

        if ($action === 'get_reception_logs') {
            $logs = json_read_locked(RECEPTION_LOG_FILE, []);
            echo json_encode(['success' => true, 'logs' => array_values($logs)]);
            exit;
        }

        if ($action === 'update_reception_log') {
            $entryId = trim((string)($data['entry_id'] ?? ''));
            if ($entryId === '') {
                throw new Exception('Не указан идентификатор записи.');
            }
            $updatedEntry = null;
            json_update_locked(RECEPTION_LOG_FILE, function(array &$logs) use ($entryId, $data, &$updatedEntry) {
                foreach ($logs as &$log) {
                    if (($log['id'] ?? '') === $entryId) {
                        if (isset($data['item'])) {
                            $log['item'] = trim((string)$data['item']);
                        }
                        if (isset($data['item_id'])) {
                            $log['item_id'] = trim((string)$data['item_id']);
                        }
                        if (isset($data['manufacturer'])) {
                            $log['manufacturer'] = trim((string)$data['manufacturer']);
                        }
                        if (isset($data['qty'])) {
                            $log['qty'] = (float)$data['qty'];
                        }
                        if (isset($data['user'])) {
                            $log['user'] = trim((string)$data['user']);
                        }
                        if (isset($data['time'])) {
                            $log['time'] = trim((string)$data['time']);
                        }
                        $updatedEntry = $log;
                        break;
                    }
                }
                return $logs;
            });
            echo json_encode(['success' => true, 'entry' => $updatedEntry]);
            exit;
        }

        if ($action === 'delete_reception_log') {
            $entryId = trim((string)($data['entry_id'] ?? ''));
            if ($entryId === '') {
                throw new Exception('Не указан идентификатор записи.');
            }
            $deleted = false;
            json_update_locked(RECEPTION_LOG_FILE, function(array &$logs) use ($entryId, &$deleted) {
                foreach ($logs as $index => $log) {
                    if (($log['id'] ?? '') === $entryId) {
                        array_splice($logs, $index, 1);
                        $deleted = true;
                        break;
                    }
                }
                return $logs;
            });
            if (!$deleted) {
                throw new Exception('Запись не найдена.');
            }
            echo json_encode(['success' => true]);
            exit;
        }

        // ЖИВОЕ ОБНОВЛЕНИЕ: список активных задач текущего пользователя (для вкладки "Смена"),
        // тот же алгоритм, что и в components/shift.php при первой отрисовке, но в виде JSON.
        if ($action === 'get_my_tasks') {
            $userWs = (int)($_SESSION['user']['current_workshop'] ?? 0);
            $dbJsonDir = __DIR__ . '/db_json';
            $myTasks = [];

            // Остаток склада текущего цеха — читаем один раз (все задачи ниже относятся
            // к одному и тому же $userWs), дальше просто ищем по item_id для каждой задачи.
            // "Свободный" остаток — это буквально поле qty_free: processWarehouseTransfer
            // уже кладёт туда только настоящий излишек (цеховой перевыпуск, сдача больше
            // нормы, свободное производство), поэтому никакого дополнительного сканирования
            // заказов тут больше не нужно — раньше это было дорогой операцией на каждый
            // запрос (а get_my_tasks дёргается поллингом каждые ~3 сек).
            $workshopsMapForStock = ProductionCore::loadWorkshopsRegistryStatic();
            $currentWorkshopStock = isset($workshopsMapForStock[$userWs]['db'])
                ? json_read_locked(__DIR__ . '/' . $workshopsMapForStock[$userWs]['db'], [])
                : [];
            $findWorkshopFreeQty = function($itemId) use ($currentWorkshopStock) {
                foreach ($currentWorkshopStock as $node) {
                    if (($node['id'] ?? null) === $itemId) {
                        return (float)($node['qty_free'] ?? 0);
                    }
                }
                return 0.0;
            };

            if (is_dir($dbJsonDir)) {
                foreach (scandir($dbJsonDir) as $dir) {
                    if ($dir === '.' || $dir === '..' || !is_dir($dbJsonDir . '/' . $dir)) continue;
                    $ordersFile = $dbJsonDir . '/' . $dir . '/orders.json';
                    if (!file_exists($ordersFile)) continue;

                    $orders = json_read_locked($ordersFile, []);
                    foreach ($orders as $orderId => $order) {
                        $tasks = $order['tasks'] ?? [];
                        foreach ($tasks as $taskId => $task) {
                            if ((int)($task['workshop'] ?? 0) === $userWs && $task['status'] !== 'COMPLETED') {
                                $warehouseStock = (float)$findWorkshopFreeQty($task['output_item_id'] ?? '');
                                $myTasks[] = array_merge($task, [
                                    'order_id' => $orderId,
                                    'folder' => $dir,
                                    'product_name' => $order['product_name'] ?? $order['product_id'],
                                    // Реально доступное к сдаче количество (с учётом общего
                                    // буфера родителя на всех параллельных потребителей),
                                    // а не просто "сколько осталось по собственному плану"
                                    'available_qty' => ProductionCore::getEffectiveAvailableQty($order, $task),
                                    // Свободный остаток этой же детали на складе цеха (qty_free) —
                                    // с прошлых партий, где output_ratio > 1 дал больше, чем нужно
                                    // было заказу, или сдали больше нормы
                                    'warehouse_stock' => $warehouseStock,
                                    'can_pickup_from_warehouse' => $warehouseStock > 0.0001
                                ]);
                            }
                        }
                    }
                }
            }
            $myTasks = array_reverse($myTasks);

            echo json_encode(['success' => true, 'tasks' => $myTasks]);
            exit;
        }

        // "Забрать со склада": засчитать в задачу уже готовый остаток вместо
        // реального производства — родителей это не трогает вообще.
        if ($action === 'pickup_from_warehouse') {
            if (empty($data['folder']) || empty($data['order_id']) || empty($data['task_id']) || !isset($data['qty'])) {
                throw new Exception("Недостаточно параметров.");
            }
            $projectDir = __DIR__ . '/db_json/' . preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $core = new ProductionCore($projectDir);
            $result = $core->pickupFromWarehouse($data['order_id'], $data['task_id'], (float)$data['qty']);

            try {
                append_history_log('warehouse_pickup', $result['workshop'], $data['order_id'], $result['item_name'], $result['amount']);
            } catch (Exception $e) {
                error_log('append_history_log (pickup_from_warehouse) failed: ' . $e->getMessage());
            }

            echo json_encode(['success' => true, 'amount' => $result['amount'], 'status' => $result['status']]);
            exit;
        }

        // ==========================================
        // СВОБОДНОЕ ПРОИЗВОДСТВО (вне заказа) — вкладка "Смена", режим 2
        // ==========================================

        // Список деталей, которые можно произвести в цехе текущего пользователя:
        // пробегаем ВСЕ папки проектов, берём только не-"raw" позиции, у которых
        // есть техкарта (routing) с workshop === цех пользователя.
        if ($action === 'get_producible_items') {
            $userWs = (int)($_SESSION['user']['current_workshop'] ?? 0);
            $dbJsonDir = __DIR__ . '/db_json';
            $producible = [];

            if (is_dir($dbJsonDir)) {
                foreach (scandir($dbJsonDir) as $dir) {
                    if ($dir === '.' || $dir === '..' || !is_dir($dbJsonDir . '/' . $dir)) continue;

                    $itemsFile = $dbJsonDir . '/' . $dir . '/items.json';
                    $routingsFile = $dbJsonDir . '/' . $dir . '/routings.json';
                    if (!file_exists($itemsFile) || !file_exists($routingsFile)) continue;

                    $projectItems = json_read_locked($itemsFile, []);
                    $projectRoutings = json_read_locked($routingsFile, []);

                    foreach ($projectItems as $itemId => $item) {
                        if (($item['type'] ?? '') === 'raw') continue;       // сырьё нельзя "произвести"
                        if (!isset($projectRoutings[$itemId])) continue;      // нет техкарты — нечем производить

                        $route = $projectRoutings[$itemId];
                        if ((int)($route['workshop'] ?? -1) !== $userWs) continue; // не наш цех

                        $producible[] = [
                            'folder' => $dir,
                            'item_id' => $itemId,
                            'name' => $item['name'] ?? $itemId,
                            'type' => $item['type'] ?? 'semi'
                        ];
                    }
                }
            }

            usort($producible, function($a, $b) {
                return strcmp($a['name'], $b['name']);
            });

            echo json_encode(['success' => true, 'items' => $producible]);
            exit;
        }

        // Краткая информация о выбранной детали: проект, текущий остаток на складе
        // цеха, родительские материалы (техкарта) с нормой расхода на 1 ед.
        if ($action === 'get_item_production_info') {
            if (empty($data['folder']) || empty($data['item_id'])) {
                throw new Exception("Не указаны параметры позиции.");
            }
            $userWs = (int)($_SESSION['user']['current_workshop'] ?? 0);
            $folder = preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $itemId = $data['item_id'];

            $itemsFile = __DIR__ . '/db_json/' . $folder . '/items.json';
            $routingsFile = __DIR__ . '/db_json/' . $folder . '/routings.json';
            $projectItems = json_read_locked($itemsFile, []);
            $projectRoutings = json_read_locked($routingsFile, []);

            if (!isset($projectItems[$itemId]) || !isset($projectRoutings[$itemId])) {
                throw new Exception("Позиция не найдена.");
            }
            $route = $projectRoutings[$itemId];
            if ((int)($route['workshop'] ?? -1) !== $userWs) {
                throw new Exception("Эта позиция не относится к вашему цеху.");
            }

            $workshopsMap = ProductionCore::loadWorkshopsRegistryStatic();
            $stock = isset($workshopsMap[$userWs]['db']) ? json_read_locked(__DIR__ . '/' . $workshopsMap[$userWs]['db'], []) : [];

            $findFreeQty = function($id) use ($stock) {
                foreach ($stock as $node) {
                    if (($node['id'] ?? null) === $id) {
                        return (float)($node['qty_free'] ?? 0);
                    }
                }
                return 0.0;
            };

            $parentMaterials = [];
            foreach (($route['input_items'] ?? []) as $input) {
                $parentMaterials[] = [
                    'item_id' => $input['item_id'],
                    'name' => $projectItems[$input['item_id']]['name'] ?? $input['item_id'],
                    'qty_per_unit' => (float)$input['qty_per_unit'],
                    'current_stock' => $findFreeQty($input['item_id'])
                ];
            }

            echo json_encode([
                'success' => true,
                'project_name' => $folder,
                'item_name' => $projectItems[$itemId]['name'] ?? $itemId,
                'current_qty' => $findFreeQty($itemId),
                'output_ratio' => (float)($route['output_ratio'] ?? 1),
                'parent_materials' => $parentMaterials
            ]);
            exit;
        }

        // Список элементов со склада приёмки, доступных для ручного перемещения
        // в текущий цеховой склад.
        if ($action === 'get_raw_warehouse_items') {
            $workshopsMap = ProductionCore::loadWorkshopsRegistryStatic();
            $rawDb = $workshopsMap[ProductionCore::RAW_WAREHOUSE_ID]['db'] ?? null;
            if ($rawDb === null) {
                throw new Exception("Склад приёмки не настроен.");
            }

            $rawItems = json_read_locked(__DIR__ . '/' . ltrim($rawDb, '/'), []);
            $items = [];
            foreach ($rawItems as $node) {
                $itemId = $node['id'] ?? null;
                if ($itemId === null) continue;
                $items[] = [
                    'item_id' => $itemId,
                    'name' => $node['name'] ?? $itemId,
                    'available_qty' => (float)($node['qty'] ?? 0)
                ];
            }

            usort($items, function($a, $b) {
                return strcmp($a['name'], $b['name']);
            });

            echo json_encode(['success' => true, 'items' => $items]);
            exit;
        }

        // Приёмка материала на склад приёмки: создаёт новую позицию или увеличивает существующую.
        if ($action === 'receive_raw_item') {
            if (empty($data['name']) || !isset($data['qty'])) {
                throw new Exception("Не указаны обязательные параметры приёмки.");
            }
            $name = trim((string)$data['name']);
            $itemIdInput = isset($data['item_id']) ? trim((string)$data['item_id']) : '';
            $qty = (float)$data['qty'];
            $manufacturer = isset($data['manufacturer']) ? trim((string)$data['manufacturer']) : '';
            if ($qty <= 0) {
                throw new Exception("Количество должно быть больше нуля.");
            }

            $workshopsMap = ProductionCore::loadWorkshopsRegistryStatic();
            $rawDb = $workshopsMap[ProductionCore::RAW_WAREHOUSE_ID]['db'] ?? null;
            if ($rawDb === null) {
                throw new Exception("Склад приёмки не настроен.");
            }

            $rawFile = __DIR__ . '/' . ltrim($rawDb, '/');
            $newItemId = null;
            $newQty = null;

            // Атомарно обновляем файл склада приёмки
            $updated = update_json_locked($rawFile, function(array &$stock) use ($name, $itemIdInput, $qty, $manufacturer, &$newItemId, &$newQty) {
                // Поиск по идентификатору или по имени (регистронезависимо)
                $foundIndex = null;
                foreach ($stock as $i => $node) {
                    $nodeId = (string)($node['id'] ?? '');
                    $nodeName = (string)($node['name'] ?? '');
                    $matchById = $itemIdInput !== '' && mb_strtolower($nodeId) === mb_strtolower($itemIdInput);
                    $matchByName = mb_strtolower($nodeName) === mb_strtolower($name) || mb_strtolower($nodeId) === mb_strtolower($name);
                    if ($matchById || $matchByName) {
                        $foundIndex = $i;
                        break;
                    }
                }

                if ($foundIndex !== null) {
                    $stock[$foundIndex]['qty'] = (float)($stock[$foundIndex]['qty'] ?? 0) + $qty;
                    $stock[$foundIndex]['name'] = $name;
                    $newItemId = $stock[$foundIndex]['id'];
                    $newQty = $stock[$foundIndex]['qty'];
                    return $stock;
                }

                // Создаём новый уникальный ID на основе переданного ID или названия
                $candidate = $itemIdInput !== '' ? $itemIdInput : 'raw_' . preg_replace('/[^a-z0-9_]/', '_', mb_strtolower($name));
                $base = $candidate;
                $suffix = 1;
                $exists = function($id) use (&$stock) {
                    foreach ($stock as $n) { if (($n['id'] ?? '') === $id) return true; } return false;
                };
                while ($exists($candidate)) {
                    $candidate = $base . '_' . $suffix; $suffix++;
                }

                $entry = ['id' => $candidate, 'name' => $name, 'qty' => $qty, 'qty_free' => 0];
                $stock[] = $entry;
                $newItemId = $candidate;
                $newQty = $qty;
                return $stock;
            });

            // Добавляем отдельную запись в журнал приёмки
            $receptionEntry = null;
            update_json_locked(RECEPTION_LOG_FILE, function(array &$logs) use ($name, $itemIdInput, $newItemId, $qty, $manufacturer, &$receptionEntry) {
                $receptionEntry = [
                    'id' => uniqid('reception_', true),
                    'time' => date('Y-m-d H:i:s'),
                    'user' => $_SESSION['user']['name'] ?? 'Система',
                    'workshop' => $_SESSION['user']['current_workshop'] ?? 0,
                    'item' => $name,
                    'item_id' => $newItemId,
                    'qty' => $qty,
                    'manufacturer' => $manufacturer,
                    'type' => 'приёмка'
                ];
                $logs[] = $receptionEntry;
                return $logs;
            });

            echo json_encode(['success' => true, 'item_id' => $newItemId, 'qty' => $newQty, 'log' => $receptionEntry]);
            exit;
        }

        // Ручное перемещение позиции со склада приёмки в склад текущего цеха.
        if ($action === 'transfer_to_workshop') {
            if (empty($data['item_id']) || !isset($data['qty'])) {
                throw new Exception("Не указаны параметры перемещения.");
            }

            $userWs = (int)($_SESSION['user']['current_workshop'] ?? 0);
            $workshopsMap = ProductionCore::loadWorkshopsRegistryStatic();
            if (!isset($workshopsMap[$userWs]['db'])) {
                throw new Exception("Для вашего цеха не настроен склад.");
            }

            $rawDb = $workshopsMap[ProductionCore::RAW_WAREHOUSE_ID]['db'] ?? null;
            $workshopDb = $workshopsMap[$userWs]['db'] ?? null;
            if ($rawDb === null || $workshopDb === null) {
                throw new Exception("Склады не настроены.");
            }

            $itemId = $data['item_id'];
            $qty = (float)$data['qty'];
            if ($qty <= 0) {
                throw new Exception("Количество должно быть больше нуля.");
            }

            $rawStock = json_read_locked(__DIR__ . '/' . ltrim($rawDb, '/'), []);
            $itemName = $itemId;
            $availableQty = 0.0;
            foreach ($rawStock as $node) {
                if (($node['id'] ?? null) === $itemId) {
                    $itemName = $node['name'] ?? $itemId;
                    $availableQty = (float)($node['qty'] ?? 0);
                    break;
                }
            }

            if ($availableQty < $qty - 0.0001) {
                throw new Exception("На складе приёмки недостаточно остатков: доступно " . round($availableQty, 2) . ".");
            }

            ProductionCore::transferRawItemToWorkshopStock($rawDb, $workshopDb, $itemId, $qty, $itemName);

            echo json_encode(['success' => true, 'item_name' => $itemName, 'qty' => $qty]);
            exit;
        }

        // Сама операция производства: пересчитываем норму расхода на введённое
        // количество и атомарно списываем/приходуем на складе цеха (см.
        // ProductionCore::produceFreeform).
        if ($action === 'produce_item') {
            if (empty($data['folder']) || empty($data['item_id']) || !isset($data['qty'])) {
                throw new Exception("Не указаны параметры производства.");
            }
            $userWs = (int)($_SESSION['user']['current_workshop'] ?? 0);
            $folder = preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $itemId = $data['item_id'];
            $qty = (float)$data['qty'];

            if ($qty <= 0) {
                throw new Exception("Количество должно быть больше нуля.");
            }

            $itemsFile = __DIR__ . '/db_json/' . $folder . '/items.json';
            $routingsFile = __DIR__ . '/db_json/' . $folder . '/routings.json';
            $projectItems = json_read_locked($itemsFile, []);
            $projectRoutings = json_read_locked($routingsFile, []);

            if (!isset($projectItems[$itemId]) || !isset($projectRoutings[$itemId])) {
                throw new Exception("Позиция не найдена.");
            }
            if (($projectItems[$itemId]['type'] ?? '') === 'raw') {
                throw new Exception("Сырьё нельзя произвести — оно только поступает со склада.");
            }

            $route = $projectRoutings[$itemId];
            if ((int)($route['workshop'] ?? -1) !== $userWs) {
                throw new Exception("Эта позиция не относится к вашему цеху.");
            }

            $operationsCount = $qty / (float)($route['output_ratio'] ?? 1);
            $requiredInputs = [];
            foreach (($route['input_items'] ?? []) as $input) {
                $requiredInputs[] = [
                    'item_id' => $input['item_id'],
                    'name' => $projectItems[$input['item_id']]['name'] ?? $input['item_id'],
                    'qty' => $operationsCount * (float)$input['qty_per_unit']
                ];
            }

            $workshopsMap = ProductionCore::loadWorkshopsRegistryStatic();
            if (!isset($workshopsMap[$userWs]['db'])) {
                throw new Exception("Для вашего цеха не настроен склад.");
            }

            $itemName = $projectItems[$itemId]['name'] ?? $itemId;
            ProductionCore::produceFreeform($workshopsMap[$userWs]['db'], $itemId, $itemName, $qty, $requiredInputs);

            try {
                append_history_log('manual', $userWs, '', $itemName, $qty);
            } catch (Exception $e) {
                error_log('append_history_log (produce_item) failed: ' . $e->getMessage());
            }

            echo json_encode(['success' => true]);
            exit;
        }

        // Асинхронная смена активной папки проекта в сессии и отдача её изделий
        if ($action === 'change_active_folder') {
            if (empty($data['folder'])) {
                throw new Exception("Не указана папка проекта.");
            }
            $folderName = preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $_SESSION['active_project_folder'] = $folderName;

            $itemsFile = __DIR__ . '/db_json/' . $folderName . '/items.json';
            $finished = [];
            $items = json_read_locked($itemsFile, []);
            foreach ($items as $item) {
                if (($item['type'] ?? '') === 'finished') {
                    $finished[] = [
                        'id' => $item['id'],
                        'name' => $item['name']
                    ];
                }
            }
            echo json_encode(['success' => true, 'items' => $finished]);
            exit;
        }

        // 1. Сдача задачи
        if ($action === 'complete_task') {
            if (empty($data['order_id']) || empty($data['task_id']) || !isset($data['qty']) || empty($data['folder'])) {
                throw new Exception("Не переданы обязательные параметры.");
            }
            $projectDir = __DIR__ . '/db_json/' . preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $core = new ProductionCore($projectDir); 

            $updatedOrder = $core->completeTask($data['order_id'], $data['task_id'], (float)$data['qty']);
            $currentTask = $updatedOrder['tasks'][$data['task_id']];

            // Автоматическое списание/приёмка по складам цехов. Best-effort: граф заказа
            // уже сохранён к этому моменту, поэтому сбой склада не должен рушить всю сдачу.
            try {
                $core->processWarehouseTransfer($currentTask, (float)$data['qty'], 0.0);
            } catch (Exception $e) {
                error_log('processWarehouseTransfer (complete_task) failed: ' . $e->getMessage());
            }

            // Запись в журнал "Логи" — тоже best-effort, сбой логирования не должен рушить сдачу
            try {
                append_history_log('production', $currentTask['workshop'], $data['order_id'], $currentTask['output_item_name'] ?? $currentTask['output_item_id'], (float)$data['qty']);
            } catch (Exception $e) {
                error_log('append_history_log (complete_task) failed: ' . $e->getMessage());
            }

            echo json_encode([
                'success' => true,
                'updated_produced' => $currentTask['qty_produced'],
                'status' => $currentTask['status']
            ]);
            exit;
        }

        // 1б. Сдача с браком: часть "взятого" не превратилась в годное — учитываем и откатываем граф
        if ($action === 'complete_task_with_defects') {
            if (empty($data['order_id']) || empty($data['task_id']) || empty($data['folder']) || !isset($data['qty_good']) || empty($data['defects']) || !is_array($data['defects'])) {
                throw new Exception("Не переданы обязательные параметры для оформления брака.");
            }

            $folder = preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $projectDir = __DIR__ . '/db_json/' . $folder;
            $orderId = $data['order_id'];
            $taskId = $data['task_id'];
            $qtyGood = (float)$data['qty_good'];

            $defectLines = [];
            $totalDefectQty = 0.0;
            foreach ($data['defects'] as $line) {
                $lineQty = (float)($line['qty'] ?? 0);
                $reason = trim((string)($line['reason'] ?? ''));
                if ($lineQty <= 0 || $reason === '') {
                    throw new Exception("У каждой строки брака должны быть количество и причина.");
                }
                $defectLines[] = [
                    'qty' => $lineQty,
                    'reason' => $reason,
                    'photo' => !empty($line['photo']) ? (string)$line['photo'] : null
                ];
                $totalDefectQty += $lineQty;
            }

            $core = new ProductionCore($projectDir);
            $updatedOrder = $core->submitTaskWithDefects($orderId, $taskId, $qtyGood, $totalDefectQty);
            $currentTask = $updatedOrder['tasks'][$taskId];

            // То же самое движение по складам: годное — дальше по графу, брак — в изолятор
            try {
                $core->processWarehouseTransfer($currentTask, $qtyGood, $totalDefectQty);
            } catch (Exception $e) {
                error_log('processWarehouseTransfer (complete_task_with_defects) failed: ' . $e->getMessage());
            }

            // Записи в журнал брака — отдельный файл, отдельная блокировка, одной операцией на все строки
            $reporter = [
                'name' => $_SESSION['user']['name'] ?? 'Неизвестный',
                'workshop' => (int)($_SESSION['user']['current_workshop'] ?? 0)
            ];
            update_json_locked(DEFECTS_FILE, function(array &$defects) use ($defectLines, $folder, $orderId, $taskId, $currentTask, $reporter) {
                foreach ($defectLines as $line) {
                    $defects[] = [
                        'id' => 'DEF-' . strtoupper(uniqid()),
                        'folder' => $folder,
                        'order_id' => $orderId,
                        'task_id' => $taskId,
                        'item_name' => $currentTask['output_item_name'] ?? ($currentTask['output_item_id'] ?? ''),
                        'qty' => $line['qty'],
                        'reason' => $line['reason'],
                        'photo' => $line['photo'],
                        'reported_by_name' => $reporter['name'],
                        'reported_by_workshop' => $reporter['workshop'],
                        'created_at' => date('Y-m-d H:i:s')
                    ];
                }
            });

            // Годную часть тоже логируем в общий журнал (брак уже записан выше, в DEFECTS_FILE)
            if ($qtyGood > 0.0001) {
                try {
                    append_history_log('production', $currentTask['workshop'], $orderId, $currentTask['output_item_name'] ?? $currentTask['output_item_id'], $qtyGood);
                } catch (Exception $e) {
                    error_log('append_history_log (complete_task_with_defects) failed: ' . $e->getMessage());
                }
            }

            echo json_encode([
                'success' => true,
                'updated_produced' => $currentTask['qty_produced'],
                'status' => $currentTask['status']
            ]);
            exit;
        }

        // 1в. Список уже использованных причин брака — для datalist-автодополнения на клиенте
        if ($action === 'get_defect_reasons') {
            $defects = json_read_locked(DEFECTS_FILE, []);
            $reasons = [];
            foreach ($defects as $d) {
                if (!empty($d['reason']) && !in_array($d['reason'], $reasons, true)) {
                    $reasons[] = $d['reason'];
                }
            }
            echo json_encode(['success' => true, 'reasons' => $reasons]);
            exit;
        }

        // Настройки профиля (вкладка "Настройки") — цех, аватар, пароль.
        // Раньше это была связка load_json()+save_json() с окном гонки между ними —
        // теперь одна блокировка на весь цикл "прочитать → изменить → записать",
        // как и везде в проекте.
        if ($action === 'update_profile') {
            $newWorkshop = (int)($data['workshop'] ?? 0);
            $newAvatar = trim((string)($data['avatar'] ?? '👤'));
            $newPassword = trim((string)($data['password'] ?? ''));

            if (!array_key_exists($newWorkshop, $WORKSHOPS_DB)) {
                throw new Exception("Выбран неверный цех.");
            }

            $userId = $_SESSION['user']['id'];
            $found = false;
            update_json_locked(USERS_FILE, function(array &$users) use ($userId, $newWorkshop, $newAvatar, $newPassword, &$found) {
                foreach ($users as &$u) {
                    if ($u['id'] == $userId) {
                        $u['current_workshop'] = $newWorkshop;
                        $u['avatar'] = $newAvatar;
                        if ($newPassword !== '') {
                            $u['password'] = $newPassword;
                        }
                        $found = true;
                        break;
                    }
                }
            });

            if (!$found) {
                throw new Exception("Пользователь не найден в базе данных.");
            }

            // Сессию обновляем сразу же — иначе следующий же AJAX-запрос (например,
            // поллинг "Смены") ещё увидит старый цех до конца текущего запроса
            $_SESSION['user']['current_workshop'] = $newWorkshop;
            $_SESSION['user']['avatar'] = $newAvatar;
            if ($newPassword !== '') {
                $_SESSION['user']['password'] = $newPassword;
            }

            echo json_encode([
                'success' => true,
                'workshop_id' => $newWorkshop,
                'workshop_name' => $WORKSHOPS_DB[$newWorkshop]['name'] ?? '',
                'avatar' => $newAvatar
            ]);
            exit;
        }

        // 2. Создание нового заказа
        if ($action === 'create_order') {
            if (empty($data['folder']) || empty($data['product_id']) || empty($data['quantity'])) {
                throw new Exception("Заполните обязательные поля.");
            }
            $projectFolder = preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $projectDir = __DIR__ . '/db_json/' . $projectFolder;
            $core = new ProductionCore($projectDir);

            $order_id = 'ORD-' . strtoupper(uniqid());
            $order = $core->createProductionOrder($order_id, $data['product_id'], (float)$data['quantity']);
            
            $deadline = !empty($data['deadline']) ? trim($data['deadline']) : '';
            if (!empty($deadline)) {
                $ordersFile = $projectDir . '/orders.json';
                json_update_locked($ordersFile, function(array &$orders) use ($order_id, $deadline) {
                    if (isset($orders[$order_id])) {
                        $orders[$order_id]['deadline'] = $deadline;
                    }
                });
                $order['deadline'] = $deadline;
            }
            $order['project_folder'] = $projectFolder;

            $workshopsMap = getWorkshopsMap();

            // Рендерим HTML карточки заказа в буфер, чтобы отдать фронтенду
            ob_start();
            ?>
            <div class="order-card" data-order-id="<?php echo htmlspecialchars($order['order_id']); ?>" data-project-folder="<?php echo htmlspecialchars($order['project_folder']); ?>" style="border: 1px solid #27272a; background: #141417; padding: 20px; border-radius: 10px; margin-bottom: 25px; position: relative; opacity: 0; transform: scale(0.95); transition: all 0.3s ease;">
                
                <div class="order-header-flex" style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 15px; border-bottom: 1px solid #27272a; padding-bottom: 10px; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <span style="font-size: 11px; background: #eab308; color: #000; padding: 2px 8px; border-radius: 4px; font-weight: bold; text-transform: uppercase; margin-right: 10px; vertical-align: middle;">
                            📁 Проект: <?php echo htmlspecialchars($order['project_folder']); ?>
                        </span>
                        <h4 style="display: inline-block; margin: 0; font-size: 1.1rem; vertical-align: middle;">
                            Заказ: <span style="color: #4ade80;"><?php echo htmlspecialchars($order['order_id']); ?></span>
                        </h4>
                        <?php if(!empty($order['deadline'])): ?>
                            <br class="mobile-break" style="display:none;">
                            <span class="order-deadline-badge">
                                ⏳ Дедлайн: <?php echo htmlspecialchars($order['deadline']); ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    
                    <div class="order-dropdown-wrapper">
                        <button type="button" class="btn-order-kebab" onclick="toggleOrderDropdown(event, '<?php echo htmlspecialchars($order['order_id']); ?>')">⋮</button>
                        <div class="order-context-menu" id="dropdown-<?php echo htmlspecialchars($order['order_id']); ?>">
                            <button type="button" onclick="editOrderTrigger('<?php echo htmlspecialchars($order['project_folder']); ?>', '<?php echo htmlspecialchars($order['order_id']); ?>')">✏️ Изменить</button>
                            <button type="button" onclick="completeOrderPlaceholder('<?php echo htmlspecialchars($order['project_folder']); ?>', '<?php echo htmlspecialchars($order['order_id']); ?>')">✅ Завершить</button>
                            <button type="button" class="menu-delete-btn" onclick="deleteOrderTopAjax('<?php echo htmlspecialchars($order['project_folder']); ?>', '<?php echo htmlspecialchars($order['order_id']); ?>')">🗑️ Удалить заказ</button>
                        </div>
                    </div>
                </div>

                <p style="margin: 0 0 15px 0; font-size: 14px;">
                    <strong>Целевой продукт:</strong> <?php echo htmlspecialchars($order['product_name']); ?> 
                    <span style="color: #ff9800; font-weight: bold; margin-left: 5px;"><?php echo $order['target_qty']; ?> шт.</span>
                </p>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 15px;">
                    <?php foreach ($order['tasks'] as $task): ?>
                        <?php 
                            $status_color = '#18181b'; 
                            $status_text = 'В очереди';
                            $border_color = '#27272a';
                            if ($task['status'] === 'READY') {
                                $status_color = '#064e3b';
                                $status_text = 'В работе';
                                $border_color = '#059669';
                            } elseif ($task['status'] === 'COMPLETED') {
                                $status_color = '#1e1b4b';
                                $status_text = 'Выполнено';
                                $border_color = '#4338ca';
                            }
                        ?>
                        <div class="task-card" data-card-task-id="<?php echo htmlspecialchars($task['task_id']); ?>" style="background: <?php echo $status_color; ?>; padding: 15px; border-radius: 8px; border: 1px solid <?php echo $border_color; ?>; position: relative; display: flex; flex-direction: column; justify-content: space-between; min-height: 180px;">
                            
                            <div style="position: absolute; top: 10px; right: 10px;">
                                <button onclick="openTaskModal(event, '<?php echo htmlspecialchars($order['project_folder'], ENT_QUOTES, 'UTF-8'); ?>', '<?php echo htmlspecialchars($order['order_id'], ENT_QUOTES, 'UTF-8'); ?>', '<?php echo htmlspecialchars($task['task_id'], ENT_QUOTES, 'UTF-8'); ?>', <?php echo (float)$task['qty_to_produce']; ?>, <?php echo (float)($task['qty_produced'] ?? 0); ?>)" 
                                        style="background: none; border: none; color: #a1a1aa; cursor: pointer; font-size: 1.3rem; padding: 0 5px; line-height: 1;">
                                    ⚙️
                                </button>
                            </div>

                            <div>
                                <div style="display: flex; justify-content: space-between; gap: 20px; padding-right: 15px; margin-bottom: 8px;">
                                    <?php 
                                        $workshopId = $task['workshop'];
                                        $workshopDisplayName = isset($workshopsMap[$workshopId]) ? $workshopsMap[$workshopId] : 'Цех ' . $workshopId;
                                    ?>
                                    <strong style="color: #38bdf8; font-size: 13px;">[<?php echo htmlspecialchars($workshopDisplayName); ?>]</strong>
                                    <span class="task-status-badge" style="font-size: 10px; text-transform: uppercase; font-weight: bold; color: #cbd5e1;"><?php echo $status_text; ?></span>
                                </div>
                                
                                <div style="font-weight: bold; font-size: 15px; color: #f3f4f6; border-bottom: 1px dashed #3f3f46; padding-bottom: 6px; margin-bottom: 8px;">
                                    🛠️ <?php echo htmlspecialchars($task['output_item_name'] ?? $task['output_item_id'] ?? 'Неизвестная деталь'); ?>
                                </div>

                                <div style="font-size: 13px; color: #cbd5e1;">
                                    <strong>Операция:</strong> <?php echo htmlspecialchars($task['operation']); ?>
                                </div>
                            </div>

                            <div class="task-progress-block" style="margin-top: 15px; background: rgba(0,0,0,0.3); padding: 10px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.05);">
                                <div style="font-size: 12px; color: #cbd5e1; display: flex; justify-content: space-between; margin-bottom: 5px;">
                                    <span>Plan: <strong><?php echo $task['qty_to_produce']; ?> шт.</strong></span>
                                    <span>Сдано: <strong class="produced-qty-text" style="color: #4ade80;"><?php echo $task['qty_produced'] ?? 0; ?> шт.</strong></span>
                                </div>

                                <div class="quick-action-container">
                                    <?php $remainQty = $task['qty_to_produce'] - ($task['qty_produced'] ?? 0); $remainQtyDisplay = round($remainQty, 4); ?>
                                    <?php if ($task['status'] === 'READY'): ?>
                                        <div style="display: flex; gap: 6px; margin: 5px 0 0 0; align-items: flex-end;">
                                            <div style="flex: 1;">
                                                <label style="font-size: 9px; color: #94a3b8; display: block; margin-bottom: 2px;">Сдаю (остаток: <?php echo $remainQtyDisplay; ?>)</label>
                                                <input type="number" id="quick-qty-<?php echo $task['task_id']; ?>" 
                                                       data-remain="<?php echo $remainQty; ?>"
                                                       value="<?php echo $remainQtyDisplay; ?>" 
                                                       min="0" step="any" required 
                                                       style="width: 100%; padding: 5px; border-radius: 4px; background: #0f172a; color: #fff; border: 1px solid #475569; font-size: 13px; text-align: center; box-sizing: border-box;">
                                            </div>
                                           <?php
                                           $isReady = ($task['status'] === 'READY');
                                           $btnDisabled = $isReady ? '' : 'disabled';
                                           $btnClass = $isReady ? 'btn btn-success' : 'btn btn-secondary';
                                           $opacityStyle = $isReady ? '' : 'opacity: 0.6; cursor: not-allowed;';
                                           ?>
                                           <button type="button" class="<?php echo $btnClass; ?>" style="padding: 5px 12px; font-size: 12px; font-weight: bold; <?php echo $opacityStyle; ?>" 
                                           			onclick="submitTaskQuick('<?php echo htmlspecialchars($order['project_folder']); ?>', '<?php echo htmlspecialchars($order['order_id']); ?>', '<?php echo htmlspecialchars($task['task_id']); ?>')" <?php echo $btnDisabled; ?>>
                                           		Сдать
                                           </button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php
            $htmlCard = ob_get_clean();

            echo json_encode([
                'success' => true, 
                'order_id' => $order_id, 
                'html' => $htmlCard
            ]);
            exit;
        }

        // 3. Изменение сданного количества из модалки
        if ($action === 'update_task_qty') {
            if (empty($data['order_id']) || empty($data['task_id']) || !isset($data['qty']) || empty($data['folder'])) {
                throw new Exception("Недостаточно параметров.");
            }
            $projectDir = __DIR__ . '/db_json/' . preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);

            // Запоминаем значение ДО правки, чтобы залогировать не абсолютное число,
            // а именно дельту — так колонка "Кол-во" в логах остаётся единообразной
            // (со знаком, как и обычная сдача)
            $ordersFileForLog = $projectDir . '/orders.json';
            $ordersBefore = json_read_locked($ordersFileForLog, []);
            $qtyBefore = (float)($ordersBefore[$data['order_id']]['tasks'][$data['task_id']]['qty_produced'] ?? 0);

            $core = new ProductionCore($projectDir);
            $updatedOrder = $core->updateTaskProgress($data['order_id'], $data['task_id'], (float)$data['qty']);
            $currentTask = $updatedOrder['tasks'][$data['task_id']];
            $status = $currentTask['status'] ?? 'READY';

            $delta = (float)$currentTask['qty_produced'] - $qtyBefore;
            if (abs($delta) > 0.0001) {
                try {
                    append_history_log('correction', $currentTask['workshop'], $data['order_id'], $currentTask['output_item_name'] ?? $currentTask['output_item_id'], $delta);
                } catch (Exception $e) {
                    error_log('append_history_log (update_task_qty) failed: ' . $e->getMessage());
                }
            }

            echo json_encode(['success' => true, 'status' => $status]);
            exit;
        }

        // 4. Сброс операции
        if ($action === 'reset_task') {
            if (empty($data['order_id']) || empty($data['task_id']) || empty($data['folder'])) {
                throw new Exception("Недостаточно параметров.");
            }
            $projectDir = __DIR__ . '/db_json/' . preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $core = new ProductionCore($projectDir);
            $core->resetTaskStatus($data['order_id'], $data['task_id']);
            echo json_encode(['success' => true, 'status' => 'READY']);
            exit;
        }

        // 5. Полное удаление всего заказа
        if ($action === 'delete_order') {
            if (empty($data['order_id']) || empty($data['folder'])) {
                throw new Exception("Не указан ID заказа.");
            }
            $projectDir = __DIR__ . '/db_json/' . preg_replace('/[\/\\?%*:|"<>\s]/', '_', $data['folder']);
            $ordersFile = $projectDir . '/orders.json';

            if (!file_exists($ordersFile)) {
                throw new Exception("Заказ не найден.");
            }

            $orderIdToDelete = $data['order_id'];
            $found = false;
            json_update_locked($ordersFile, function(array &$orders) use ($orderIdToDelete, &$found) {
                if (isset($orders[$orderIdToDelete])) {
                    unset($orders[$orderIdToDelete]);
                    $found = true;
                }
            });

            if (!$found) {
                throw new Exception("Заказ не найден.");
            }
            echo json_encode(['success' => true]);
            exit;
        }

        throw new Exception("Неизвестное действие.");
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

http_response_code(405);
echo json_encode(['success' => false, 'error' => 'Метод не поддерживается.']);
