<?php
// components/orders_view.php
require_once 'erp_core.php';

// Путь к хранилищу структур
$dbJsonDir = __DIR__ . '/../db_json';

// 1. Сканируем папки проектов для селектора
$savedProjects = [];
if (is_dir($dbJsonDir)) {
    $dirs = scandir($dbJsonDir);
    foreach ($dirs as $dir) {
        if ($dir !== '.' && $dir !== '..' && is_dir($dbJsonDir . '/' . $dir)) {
            $savedProjects[] = $dir;
        }
    }
}

// 2. Определяем активный проект (сохраняем в сессию, чтобы при AJAX/POST действиях не терять контекст)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (isset($_POST['select_project_folder'])) {
    $_SESSION['active_project_folder'] = trim($_POST['select_project_folder']);
    echo "<script>window.location.href='index.php';</script>";
    exit;
}

$activeFolder = $_SESSION['active_project_folder'] ?? ($savedProjects[0] ?? '');

// Инициализируем ядро под конкретную выбранную папку
$core = null;
$finished_items = [];
$orders = [];

if (!empty($activeFolder)) {
    $projectPath = $dbJsonDir . '/' . $activeFolder;
    $core = new ProductionCore($projectPath);

    // Загружаем готовые изделия для селектора запуска производства из выбранной папки
    $itemsFile = $projectPath . '/items.json';
    if (file_exists($itemsFile)) {
        $items = json_decode(file_get_contents($itemsFile), true) ?: [];
        $finished_items = array_filter($items, fn($i) => ($i['type'] ?? '') === 'finished');
    }

    // Загружаем заказы из этой же папки
    $ordersFile = $projectPath . '/orders.json';
    if (file_exists($ordersFile)) {
        $orders = json_decode(file_get_contents($ordersFile), true) ?: [];
    }
}

// Инициализация нового заказа при отправке формы
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_new_order'])) {
    $order_id = 'ORD-' . strtoupper(uniqid());
    $product_id = $_POST['product_id'] ?? '';
    $quantity = (float)($_POST['quantity'] ?? 1);

    try {
        if (!$core) {
            throw new Exception("Не выбрана папка проекта для запуска производства.");
        }
        $core->createProductionOrder($order_id, $product_id, $quantity);
        echo "<script>window.location.href='index.php';</script>";
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Завершение конкретной задачи в графе
if (isset($_GET['complete_task_id']) && isset($_GET['order_id'])) {
    try {
        if (!$core) {
            throw new Exception("Не выбрана папка проекта.");
        }
        $core->completeTask($_GET['order_id'], $_GET['complete_task_id']);
        echo "<script>window.location.href='index.php';</script>";
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}
?>

<div class="orders-container card">
    <h2>🎯 Управление заказами на производстве (Параллельный Граф)</h2>

    <?php if (isset($error)): ?>
        <div class="alert-card danger"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <!-- Шапка управления проектом / структурой -->
    <div style="background: #111115; padding: 15px; border-radius: 8px; border: 1px solid var(--border-color); margin-bottom: 25px;">
        <form method="POST" action="" style="display: flex; gap: 15px; align-items: flex-end; flex-wrap: wrap;">
            <div style="flex: 1; min-width: 250px;">
                <label style="font-weight: bold; color: #ff9800; display: block; margin-bottom: 5px;">📂 Текущая структура (папка проекта):</label>
                <select name="select_project_folder" onchange="this.form.submit()" style="padding: 8px; border-radius: 6px; background: #1c1c1f; color: #fff; width: 100%; border: 1px solid #444;">
                    <?php if (empty($savedProjects)): ?>
                        <option value="" disabled selected>Папки в db_json не найдены</option>
                    <?php else: ?>
                        <?php foreach ($savedProjects as $folder): ?>
                            <option value="<?php echo htmlspecialchars($folder); ?>" <?php echo $folder === $activeFolder ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($folder); ?>
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
            <div style="color: var(--text-muted); font-size: 0.85rem; padding-bottom: 10px;">
                Все заказы, номенклатура и техкарты изолированы внутри этой папки.
            </div>
        </form>
    </div>

    <?php if (!empty($activeFolder)): ?>
        <!-- Форма создания нового заказа -->
        <form method="POST" action="" style="display: flex; gap: 15px; margin-bottom: 30px; align-items: flex-end; flex-wrap: wrap;">
            <div>
                <label style="font-weight: bold;">Что производим:</label>
                <select name="product_id" required style="padding: 8px; border-radius: 6px; background: #1c1c1f; color: #fff; min-width: 200px;">
                    <?php if (empty($finished_items)): ?>
                        <option value="" disabled>Нет готовой продукции (finished)</option>
                    <?php else: ?>
                        <?php foreach ($finished_items as $item): ?>
                            <option value="<?php echo $item['id']; ?>"><?php echo htmlspecialchars($item['name']); ?></option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
            <div>
                <label style="font-weight: bold;">Количество (шт):</label>
                <input type="number" name="quantity" value="10" min="1" required style="padding: 8px; width: 100px; border-radius: 6px; background: #1c1c1f; color: #fff; border: 1px solid #444;">
            </div>
            <button type="submit" name="create_new_order" class="btn btn-success" style="padding: 10px 20px;" <?php echo empty($finished_items) ? 'disabled' : ''; ?>>🚀 Запустить в производство</button>
        </form>

        <hr style="border-color: var(--border-color); margin-bottom: 25px;">

        <!-- Список активных заказов -->
        <h3>Активные технологические цепочки в проекте: <span style="color: #ff9800;"><?php echo htmlspecialchars($activeFolder); ?></span></h3>
        <?php if (!empty($orders)): ?>
            <?php foreach ($orders as $order): ?>
                <div class="order-card" style="border: 1px solid var(--border-color); background: #18181c; padding: 20px; border-radius: 10px; margin-bottom: 20px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                        <h4>📦 Заказ: <span style="color: #4ade80;"><?php echo htmlspecialchars($order['order_id']); ?></span></h4>
                        <span style="font-size: 0.9rem; color: var(--text-muted);">Создан: <?php echo $order['created_at']; ?></span>
                    </div>
                    <p><strong>Целевой продукт:</strong> <?php echo htmlspecialchars($order['product_name']); ?> (<?php echo $order['target_qty']; ?> шт)</p>

                    <!-- Задачи графа внутри заказа -->
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 15px; margin-top: 15px;">
                        <?php foreach ($order['tasks'] as $task): ?>
                            <?php 
                                $status_color = '#1e293b'; 
                                $status_text = 'Ожидание';
                                $btn_html = '';

                                if ($task['status'] === 'READY') {
                                    $status_color = '#15803d';
                                    $status_text = 'Готово к работе';
                                    $btn_html = "<a href='index.php?complete_task_id={$task['task_id']}&order_id={$order['order_id']}' class='btn btn-success' style='display:block; text-align:center; margin-top: 10px; font-size: 13px; padding: 6px;'>✅ Завершить операцию</a>";
                                } elseif ($task['status'] === 'COMPLETED') {
                                    $status_color = '#1e1b4b';
                                    $status_text = 'Выполнено';
                                }
                            ?>
                            <div style="background: <?php echo $status_color; ?>; padding: 15px; border-radius: 8px; border: 1px solid #334155;">
                                <div style="display: flex; justify-content: space-between; gap: 10px;">
                                    <strong style="color: #60a5fa;">[Цех <?php echo htmlspecialchars($task['workshop']); ?>]</strong>
                                    <span style="font-size: 11px; text-transform: uppercase; font-weight: bold;"><?php echo $status_text; ?></span>
                                </div>
                                
                                <!-- ВЫВОД НАЗВАНИЯ ДЕТАЛИ -->
                                <div style="margin-top: 10px; font-weight: bold; font-size: 15px; color: #f3f4f6; border-bottom: 1px dashed #475569; padding-bottom: 5px;">
                                    🛠️ <?php echo htmlspecialchars($task['output_item_name'] ?? $task['output_item_id'] ?? 'Неизвестная деталь'); ?>
                                </div>

                                <div style="margin-top: 8px; font-size: 13px; color: #cbd5e1;">
                                    <strong>Операция:</strong> <?php echo htmlspecialchars($task['operation']); ?>
                                </div>
                                <div style="font-size: 12px; color: #94a3b8; margin-top: 4px;">
                                    Нужно выпустить: <strong><?php echo $task['qty_to_produce']; ?> шт.</strong>
                                </div>
                                <?php echo $btn_html; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p style="color: var(--text-muted); font-style: italic;">В этой структуре пока нет запущенных заказов.</p>
        <?php endif; ?>
    <?php else: ?>
        <p style="color: #f44336; font-style: italic;">Пожалуйста, создайте или выберите папку со структурой в конструкторе, чтобы начать работу с заказами.</p>
    <?php endif; ?>
</div>
