<?php
// components/orders_view.php
require_once 'erp_core.php';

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

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Запоминаем выбранную в селекторе папку для формы запуска
if (isset($_POST['select_project_folder'])) {
    $_SESSION['active_project_folder'] = trim($_POST['select_project_folder']);
}
$activeFolder = $_SESSION['active_project_folder'] ?? ($savedProjects[0] ?? '');

// Загружаем готовую продукцию только для выбранной вверху папки (для формы запуска)
$finished_items = [];
if (!empty($activeFolder)) {
    $itemsFile = $dbJsonDir . '/' . $activeFolder . '/items.json';
    if (file_exists($itemsFile)) {
        $items = json_decode(file_get_contents($itemsFile), true) ?: [];
        $finished_items = array_filter($items, fn($i) => ($i['type'] ?? '') === 'finished');
    }
}

// Забираем ошибку из сессии, если она там есть, и сразу удаляем её
$error = $_SESSION['order_error'] ?? null;
unset($_SESSION['order_error']);


// --- СБОР ВСЕХ ЗАКАЗОВ ИЗ ВСЕХ ПАПОК ---
$allOrders = [];
foreach ($savedProjects as $projectFolder) {
    $ordersFile = $dbJsonDir . '/' . $projectFolder . '/orders.json';
    if (file_exists($ordersFile)) {
        $projectOrders = json_decode(file_get_contents($ordersFile), true) ?: [];
        foreach ($projectOrders as $o) {
            // Привязываем имя папки к заказу, чтобы знать откуда он
            $o['project_folder'] = $projectFolder;
            $allOrders[] = $o;
        }
    }
}

// Сортируем заказы по дате создания (новые вверху)
usort($allOrders, function($a, $b) {
    return strcmp($b['created_at'] ?? '', $a['created_at'] ?? '');
});
?>

<div class="orders-container card">
    <h2>🎯 Диспетчер производства (Параллельный Граф)</h2>

    <?php if (isset($error)): ?>
        <div class="alert-card danger" style="background: #7f1d1d; color: #fecaca; padding: 12px; border-radius: 6px; margin-bottom: 20px;">
            ⚠️ <?php echo htmlspecialchars($error); ?>
        </div>
    <?php endif; ?>

    <!-- ВЕРХНЯЯ ЧАСТЬ: Настройка и Запуск нового производства -->
    <div style="background: #111115; padding: 20px; border-radius: 8px; border: 1px solid var(--border-color); margin-bottom: 30px;">
        <h3 style="margin-top: 0; color: #ff9800; font-size: 1.1rem; margin-bottom: 15px;">🚀 Панель запуска новых заказов</h3>
        
        <div style="display: flex; gap: 20px; flex-wrap: wrap; align-items: flex-end;">
            <!-- Шаг 1: Выбор папки -->
            <form method="POST" action="" style="flex: 1; min-width: 250px; margin: 0;">
                <label style="font-weight: bold; display: block; margin-bottom: 5px; font-size: 13px;">1. Выберите структуру проекта:</label>
                <select name="select_project_folder" onchange="this.form.submit()" style="padding: 10px; border-radius: 6px; background: #1c1c1f; color: #fff; width: 100%; border: 1px solid #444; font-size: 14px;">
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
            </form>

            <!-- Шаг 2: Выбор изделия и запуск -->
            <form method="POST" action="" style="flex: 2; min-width: 300px; display: flex; gap: 15px; align-items: flex-end; margin: 0;">
                <input type="hidden" name="target_folder" value="<?php echo htmlspecialchars($activeFolder); ?>">
                
                <div style="flex: 2;">
                    <label style="font-weight: bold; display: block; margin-bottom: 5px; font-size: 13px;">2. Выберите готовое изделие:</label>
                    <select name="product_id" required style="padding: 10px; border-radius: 6px; background: #1c1c1f; color: #fff; width: 100%; border: 1px solid #444; font-size: 14px;">
                        <?php if (empty($finished_items)): ?>
                            <option value="" disabled>В этой папке нет изделий с типом "finished"</option>
                        <?php else: ?>
                            <?php foreach ($finished_items as $item): ?>
                                <option value="<?php echo $item['id']; ?>"><?php echo htmlspecialchars($item['name']); ?></option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>

                <div style="width: 100px;">
                    <label style="font-weight: bold; display: block; margin-bottom: 5px; font-size: 13px;">Кол-во:</label>
                    <input type="number" name="quantity" value="10" min="1" required style="padding: 10px; width: 100%; border-radius: 6px; background: #1c1c1f; color: #fff; border: 1px solid #444; font-size: 14px; text-align: center;">
                </div>

                <button type="submit" name="create_new_order" class="btn btn-success" style="padding: 11px 20px; font-weight: bold;" <?php echo empty($finished_items) ? 'disabled' : ''; ?>>
                    Запустить в работу
                </button>
            </form>
        </div>
    </div>

    <!-- НИЖНЯЯ ЧАСТЬ: Глобальный список всех активных заказов -->
    <div style="border-top: 2px solid var(--border-color); padding-top: 20px;">
        <h3 style="margin-top: 0; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
            <span>📋 Активные технологические цепочки (Все проекты)</span>
            <span style="font-size: 13px; background: #27272a; padding: 4px 10px; border-radius: 20px; color: #a1a1aa; font-weight: normal;">
                Всего заказов в системе: <strong><?php echo count($allOrders); ?></strong>
            </span>
        </h3>

        <?php if (!empty($allOrders)): ?>
            <?php foreach ($allOrders as $order): ?>
                <div class="order-card" style="border: 1px solid #27272a; background: #141417; padding: 20px; border-radius: 10px; margin-bottom: 25px; position: relative;">
                    
                    <!-- Информационная шапка заказа -->
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 15px; border-bottom: 1px solid #27272a; padding-bottom: 10px; flex-wrap: wrap; gap: 10px;">
                        <div>
                            <span style="font-size: 11px; background: #eab308; color: #000; padding: 2px 8px; border-radius: 4px; font-weight: bold; text-transform: uppercase; margin-right: 10px; vertical-align: middle;">
                                📁 Проект: <?php echo htmlspecialchars($order['project_folder']); ?>
                            </span>
                            <h4 style="display: inline-block; margin: 0; font-size: 1.1rem; vertical-align: middle;">
                                Заказ: <span style="color: #4ade80;"><?php echo htmlspecialchars($order['order_id']); ?></span>
                            </h4>
                        </div>
                        <span style="font-size: 0.85rem; color: var(--text-muted);">Запущен: <?php echo $order['created_at']; ?></span>
                    </div>

                    <p style="margin: 0 0 15px 0; font-size: 14px;">
                        <strong>Целевой продукт:</strong> <?php echo htmlspecialchars($order['product_name']); ?> 
                        <span style="color: #ff9800; font-weight: bold; margin-left: 5px;"><?php echo $order['target_qty']; ?> шт.</span>
                    </p>

                    <!-- Сетка технологических операций (Задач) -->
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
                            <div class="task-card" style="background: <?php echo $status_color; ?>; padding: 15px; border-radius: 8px; border: 1px solid <?php echo $border_color; ?>; position: relative; display: flex; flex-direction: column; justify-content: space-between; min-height: 180px;">
                                
                                <!-- Кнопка контекстного меню (Три вертикальные точки) -->
                                <div style="position: absolute; top: 10px; right: 10px;">
                                    <button onclick="openTaskModal(event, '<?php echo htmlspecialchars($order['project_folder']); ?>', '<?php echo htmlspecialchars($order['order_id']); ?>', '<?php echo htmlspecialchars($task['task_id']); ?>', <?php echo (float)$task['qty_to_produce']; ?>, <?php echo (float)($task['qty_produced'] ?? 0); ?>)" 
                                            style="background: none; border: none; color: #a1a1aa; cursor: pointer; font-size: 1.3rem; padding: 0 5px; line-height: 1;">
                                        ⋮
                                    </button>
                                </div>

                                <div>
                                    <div style="display: flex; justify-content: space-between; gap: 20px; padding-right: 15px; margin-bottom: 8px;">
                                        <strong style="color: #38bdf8; font-size: 13px;">[Цех <?php echo htmlspecialchars($task['workshop']); ?>]</strong>
                                        <span style="font-size: 10px; text-transform: uppercase; font-weight: bold; color: #cbd5e1;"><?php echo $status_text; ?></span>
                                    </div>
                                    
                                    <!-- Деталь/Узел -->
                                    <div style="font-weight: bold; font-size: 15px; color: #f3f4f6; border-bottom: 1px dashed #3f3f46; padding-bottom: 6px; margin-bottom: 8px;">
                                        🛠️ <?php echo htmlspecialchars($task['output_item_name'] ?? $task['output_item_id'] ?? 'Неизвестная деталь'); ?>
                                    </div>

                                    <div style="font-size: 13px; color: #cbd5e1;">
                                        <strong>Операция:</strong> <?php echo htmlspecialchars($task['operation']); ?>
                                    </div>
                                </div>

                                <!-- Сдача количества / Прогресс -->
                                <div style="margin-top: 15px; background: rgba(0,0,0,0.3); padding: 10px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.05);">
                                    <div style="font-size: 12px; color: #cbd5e1; display: flex; justify-content: space-between; margin-bottom: 5px;">
                                        <span>План: <strong><?php echo $task['qty_to_produce']; ?> шт.</strong></span>
                                        <span>Сдано: <strong style="color: #4ade80;"><?php echo $task['qty_produced'] ?? 0; ?> шт.</strong></span>
                                    </div>

                                    <?php if ($task['status'] === 'READY'): ?>
                                        <form method="POST" action="" style="display: flex; gap: 8px; margin: 5px 0 0 0;">
                                            <input type="hidden" name="folder" value="<?php echo htmlspecialchars($order['project_folder']); ?>">
                                            <input type="hidden" name="order_id" value="<?php echo htmlspecialchars($order['order_id']); ?>">
                                            <input type="hidden" name="task_id" value="<?php echo htmlspecialchars($task['task_id']); ?>">
                                            
                                            <input type="number" name="qty" 
                                                   value="<?php echo $task['qty_to_produce'] - ($task['qty_produced'] ?? 0); ?>" 
                                                   min="0.1" step="any" required 
                                                   style="flex: 1; padding: 5px; border-radius: 4px; background: #0f172a; color: #fff; border: 1px solid #475569; font-size: 13px; text-align: center;">
                                            <button type="submit" name="action_complete_task" class="btn btn-success" style="padding: 5px 12px; font-size: 12px; font-weight: bold;">
                                                Сдать
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p style="color: var(--text-muted); font-style: italic; text-align: center; padding: 40px; background: #111115; border-radius: 8px; border: 1px dashed var(--border-color);">
                В системе пока нет ни одного активного заказа. Выберите проект в верхней панели и запустите производство!
            </p>
        <?php endif; ?>
    </div>
</div>

<!-- Модальное окно корректировки и отмены параметров операции -->
<div id="task-context-modal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 1000; justify-content: center; align-items: center;">
    <div style="background: #1e1e24; border: 1px solid #3f3f46; padding: 25px; border-radius: 10px; width: 100%; max-width: 400px; box-shadow: 0 10px 25px rgba(0,0,0,0.5);">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3 style="margin: 0; font-size: 1.1rem; color: #f3f4f6;">⚙️ Параметры операции</h3>
            <button onclick="closeTaskModal()" style="background: none; border: none; color: #a1a1aa; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>

        <div style="margin-bottom: 20px; font-size: 13px; color: #a1a1aa; line-height: 1.5; background: #141417; padding: 12px; border-radius: 6px;">
            <div>Папка проекта: <strong id="modal-info-folder" style="color: #ff9800;">-</strong></div>
            <div>Заказ: <strong id="modal-info-order" style="color: #fff;">-</strong></div>
            <div>ID Задачи: <strong id="modal-info-task" style="color: #fff;">-</strong></div>
        </div>

        <!-- Форма 1: Корректировка количества сданного -->
        <form method="POST" action="" style="margin-bottom: 20px;">
            <input type="hidden" name="folder" id="modal-form-folder-1">
            <input type="hidden" name="order_id" id="modal-form-order-1">
            <input type="hidden" name="task_id" id="modal-form-task-1">

            <label style="display: block; font-size: 13px; font-weight: bold; margin-bottom: 8px; color: #e4e4e7;">
                Изменить сданное количество (Факт):
            </label>
            <div style="display: flex; gap: 10px;">
                <input type="number" name="qty" id="modal-qty-input" step="any" min="0" required
                       style="flex: 1; padding: 8px; border-radius: 6px; background: #0f172a; color: #fff; border: 1px solid #4f46e5; text-align: center;">
                <button type="submit" name="action_update_qty" class="btn" style="background: #4f46e5; color: white; padding: 8px 15px; border-radius: 6px; font-weight: bold; cursor: pointer;">
                    Сохранить
                </button>
            </div>
        </form>

        <hr style="border-color: #3f3f46; margin-bottom: 20px;">

        <!-- Форма 2: Полный сброс статуса и прогресса -->
        <form method="POST" action="" onsubmit="return confirm('Вы уверены, что хотите сбросить прогресс операции и вернуть её в статус Ожидания?')">
            <input type="hidden" name="folder" id="modal-form-folder-2">
            <input type="hidden" name="order_id" id="modal-form-order-2">
            <input type="hidden" name="task_id" id="modal-form-task-2">

            <button type="submit" name="action_reset_task" class="btn btn-danger" style="width: 100%; padding: 10px; font-weight: bold; text-align: center; display: block;">
                🔄 Сбросить операцию (В ожидание)
            </button>
        </form>
    </div>
</div>

<!-- Логика модального окна -->
<script>
function openTaskModal(event, folder, orderId, taskId, planQty, currentQty) {
    event.stopPropagation();
    
    // Заполняем текстовую информацию в модалке
    document.getElementById('modal-info-folder').innerText = folder;
    document.getElementById('modal-info-order').innerText = orderId;
    document.getElementById('modal-info-task').innerText = taskId;
    
    // Передаем значения в скрытые поля формы 1 (корректировка)
    document.getElementById('modal-form-folder-1').value = folder;
    document.getElementById('modal-form-order-1').value = orderId;
    document.getElementById('modal-form-task-1').value = taskId;
    
    // Передаем значения в скрытые поля формы 2 (сброс)
    document.getElementById('modal-form-folder-2').value = folder;
    document.getElementById('modal-form-order-2').value = orderId;
    document.getElementById('modal-form-task-2').value = taskId;

    // Настраиваем инпут ввода количества
    const qtyInput = document.getElementById('modal-qty-input');
    qtyInput.value = currentQty;
    qtyInput.setAttribute('max', planQty);

    // Отображаем модалку
    document.getElementById('task-context-modal').style.display = 'flex';
}

function closeTaskModal() {
    document.getElementById('task-context-modal').style.display = 'none';
}

// Закрытие модального окна по клику в серую зону вокруг
window.onclick = function(event) {
    const modal = document.getElementById('task-context-modal');
    if (event.target === modal) {
        closeTaskModal();
    }
}
</script>
