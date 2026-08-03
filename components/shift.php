<?php
// components/shift.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user'])) {
    echo "<div class='alert-card danger'>Доступ ограничен.</div>";
    exit;
}

$user_ws = (int)($_SESSION['user']['current_workshop'] ?? 1);
$ws_info = $WORKSHOPS_DB[$user_ws] ?? null;
$username = $_SESSION['user']['name'] ?? 'Рабочий';

// ==========================================
// СБОР АКТИВНЫХ ЗАДАЧ ПО ЗАКАЗАМ И СПИСКА ОРДЕРОВ
// ==========================================
$dbJsonDir = __DIR__ . '/../db_json';
$my_active_tasks = [];
$available_orders = []; // Для фильтра: [id => ['name' => ..., 'count' => ...]]

// Остатки склада ТЕКУЩЕГО цеха — читаем один раз (все задачи ниже относятся к
// одному и тому же $user_ws), дальше просто ищем по item_id для каждой задачи.
// "Свободный" остаток — это буквально поле qty_free: processWarehouseTransfer
// уже кладёт туда только настоящий излишек (цеховой перевыпуск партии сверх
// output_ratio > 1, сдача больше нормы, свободное производство), поэтому
// никакого дополнительного сканирования заказов тут больше не нужно.
$currentWorkshopStock = [];
if (isset($WORKSHOPS_DB[$user_ws]['db'])) {
    $currentWorkshopStock = json_read_locked(__DIR__ . '/' . ltrim($WORKSHOPS_DB[$user_ws]['db'], '/'), []);
}
$findWorkshopFreeQty = function($itemId) use ($currentWorkshopStock) {
    foreach ($currentWorkshopStock as $node) {
        if (($node['id'] ?? null) === $itemId) {
            return (float)($node['qty_free'] ?? 0);
        }
    }
    return 0.0;
};

if (is_dir($dbJsonDir)) {
    $dirs = scandir($dbJsonDir);
    foreach ($dirs as $dir) {
        if ($dir !== '.' && $dir !== '..' && is_dir($dbJsonDir . '/' . $dir)) {
            $ordersFile = $dbJsonDir . '/' . $dir . '/orders.json';
            if (file_exists($ordersFile)) {
                $orders = json_read_locked($ordersFile, []);
                foreach ($orders as $orderId => $order) {
                    $tasks = $order['tasks'] ?? [];
                    foreach ($tasks as $taskId => $task) {
                        // Фильтруем: только наш цех И только невыполненные задачи
                        if ((int)($task['workshop'] ?? 0) === $user_ws && $task['status'] !== 'COMPLETED') {
                            $productLabel = $order['product_name'] ?? $order['product_id'];
                            $warehouseStock = (float)$findWorkshopFreeQty($task['output_item_id'] ?? '');

                            $my_active_tasks[] = array_merge($task, [
                                'order_id' => $orderId,
                                'folder' => $dir,
                                'product_name' => $productLabel,
                                // Реально доступное к сдаче количество (учитывает общий буфер
                                // родителя на всех параллельных потребителей, не только план задачи)
                                'available_qty' => ProductionCore::getEffectiveAvailableQty($order, $task),
                                // Свободный остаток этой же детали на складе цеха (qty_free) —
                                // с прошлых партий, где output_ratio > 1 дал больше, чем нужно
                                // было заказу, или сдали больше нормы
                                'warehouse_stock' => $warehouseStock,
                                'can_pickup_from_warehouse' => $warehouseStock > 0.0001
                            ]);

                            // Собираем статистику для фильтра
                            if (!isset($available_orders[$orderId])) {
                                $available_orders[$orderId] = [
                                    'name' => $productLabel,
                                    'count' => 0
                                ];
                            }
                            $available_orders[$orderId]['count']++;
                        }
                    }
                }
            }
        }
    }
}
$my_active_tasks = array_reverse($my_active_tasks);
?>

<style>
    /* Мобильная адаптация и UI под ТСД */
    :root {
        --mobile-padding: 12px;
    }
 
    /* Тумблер режимов — более компактный на мобильных */
    .toggle-switch-container {
        display: flex;
        align-items: center;
        justify-content: space-between;
        background: #1c1c1f;
        padding: 10px var(--mobile-padding);
        border-radius: 10px;
        border: 1px solid var(--border-color);
        margin-bottom: 15px;
    }
    .toggle-label-text {
        font-weight: 600;
        font-size: 0.85rem;
        color: #ff9800;
        max-width: 75%;
    }
    .ios-switch {
        position: relative;
        display: inline-block;
        width: 46px;
        height: 26px;
        flex-shrink: 0;
    }
    .ios-switch input { opacity: 0; width: 0; height: 0; }
    .ios-slider {
        position: absolute;
        cursor: pointer;
        top: 0; left: 0; right: 0; bottom: 0;
        background-color: #3f3f46;
        transition: .2s;
        border-radius: 30px;
    }
    .ios-slider:before {
        position: absolute;
        content: "";
        height: 20px;
        width: 20px;
        left: 3px;
        bottom: 3px;
        background-color: white;
        transition: .2s;
        border-radius: 50%;
    }
    input:checked + .ios-slider { background-color: #3b82f6; }
    input:checked + .ios-slider:before { transform: translateX(20px); }
 
    /* Блок быстрой фильтрации для ТСД */
    .mobile-filter-box {
        background: #141416;
        padding: 12px;
        border-radius: 10px;
        border: 1px solid #2a2a35;
        margin-bottom: 15px;
    }
    .mobile-filter-box label {
        display: block;
        font-size: 0.8rem;
        color: #a1a1aa;
        margin-bottom: 6px;
        font-weight: bold;
        text-transform: uppercase;
    }
    .mobile-select {
        width: 100%;
        padding: 12px; /* Крупная зона тапа */
        background: #1c1c1f;
        color: #fff;
        border: 1px solid #3f3f46;
        border-radius: 8px;
        font-size: 0.95rem;
        font-weight: 600;
        outline: none;
    }
 
    /* Мобильные карточки задач */
    .task-order-card {
        background: #181822;
        border: 1px solid #2a2a35;
        border-radius: 10px;
        padding: var(--mobile-padding);
        margin-bottom: 12px;
        display: flex;
        flex-direction: column; /* Исключительно вертикальный стек на ТСД */
        gap: 12px;
    }
    .task-meta {
        width: 100%;
    }
    .task-header-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 8px;
    }
    .task-status-pill {
        padding: 3px 6px;
        border-radius: 4px;
        font-size: 0.7rem;
        font-weight: 800;
        text-transform: uppercase;
    }
    .task-status-pill.ready { background: #1e3a8a; color: #60a5fa; }
    .task-status-pill.waiting { background: #27272a; color: #a1a1aa; }
    .task-status-pill.progressing { background: #7c2d12; color: #fb923c; }
 
    /* Оптимизация формы ввода для пальцев */
    .quick-submit-form {
        display: grid;
        grid-template-columns: 1fr 1fr; /* Крупные кнопки в ряд */
        gap: 10px;
        background: #101014;
        padding: 10px;
        border-radius: 8px;
        border: 1px solid #2a2a35;
        align-items: center;
    }
    .input-qty-wrapper {
        display: flex;
        flex-direction: column;
        gap: 4px;
    }
    .input-qty-wrapper span {
        font-size: 0.7rem;
        color: #9e9eb0;
    }
    .quick-submit-form input[type="number"] {
        width: 100%;
        padding: 12px 8px; /* Крупный инпут для ТСД */
        background: #1c1c1f;
        border: 1px solid #3f3f46;
        color: white;
        border-radius: 6px;
        font-size: 1.1rem;
        font-weight: bold;
        text-align: center;
        margin: 0;
    }

    /* Ряд из двух карточек-половинок: слева "Сдать", справа "Забрать со склада" */
    .shift-actions-row {
        display: flex;
        gap: 10px;
        align-items: stretch;
    }
    .shift-actions-row .quick-submit-form {
        flex: 1;
        grid-template-columns: 1fr; /* теперь это уже половина строки — колонка одна */
    }
    .pickup-warehouse-block {
        flex: 1;
        display: flex;
        flex-direction: column;
        gap: 10px;
        background: #101014;
        padding: 10px;
        border-radius: 8px;
        border: 1px solid #2a3f52;
    }
    .pickup-warehouse-block input[type="number"] {
        width: 100%;
        padding: 12px 8px;
        background: #1c1c1f;
        border: 1px solid #3f3f46;
        color: white;
        border-radius: 6px;
        font-size: 1.1rem;
        font-weight: bold;
        text-align: center;
        margin: 0;
        box-sizing: border-box;
    }
    .btn-mobile-submit {
        width: 100%;
        padding: 12px var(--mobile-padding);
        font-size: 1rem;
        font-weight: bold;
        border-radius: 6px;
        height: 100%;
        display: flex;
        align-items: center;
        justify-content: center;
        border: none;
        cursor: pointer;
        transition: background-color 0.2s;
    }
 
    /* Мобильная адаптация старого режима */
    .manual-grid {
        display: flex;
        flex-direction: column;
        gap: 15px;
    }
    .mobile-form-group {
        margin-bottom: 12px;
    }
    .mobile-form-group label {
        display: block;
        font-size: 0.8rem;
        margin-bottom: 4px;
        font-weight: bold;
    }

    .custom-autocomplete-wrapper {
        position: relative;
        width: 100%;
    }
    .custom-autocomplete-dropdown {
        position: absolute;
        left: 0;
        right: 0;
        bottom: calc(100% + 6px);
        z-index: 1200;
        background: #1c1c1f;
        border: 1px solid #3f3f46;
        border-radius: 8px;
        overflow: hidden;
        box-shadow: 0 10px 24px rgba(0,0,0,0.35);
        display: none;
        max-height: 220px;
        overflow-y: auto;
    }
    .custom-autocomplete-option {
        width: 100%;
        padding: 10px 12px;
        text-align: left;
        background: #1c1c1f;
        color: #fff;
        border: none;
        border-bottom: 1px solid #2a2a35;
        font-size: 0.92rem;
        line-height: 1.3;
    }
    .custom-autocomplete-option:last-child {
        border-bottom: none;
    }
    .custom-autocomplete-option:active,
    .custom-autocomplete-option:hover {
        background: #2a3f52;
    }
    .custom-autocomplete-option-title {
        font-weight: 700;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .custom-autocomplete-option-subtitle {
        font-size: 0.75rem;
        color: #9e9eb0;
        margin-top: 2px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
</style>


<!-- Переключатель режимов работы смены -->
<div class="toggle-switch-container">
    <div class="toggle-label-text" id="shift-mode-title">📋 Режим: Заказы производства</div>
    <label class="ios-switch">
        <input type="checkbox" id="mode-toggle-checkbox" onchange="toggleShiftMode(this.checked)">
        <span class="ios-slider"></span>
    </label>
</div>

<!-- ========================================== -->
<!-- РЕЖИМ 1: РАБОТА ПО ЗАКАЗАМ (ПО УМОЛЧАНИЮ)  -->
<!-- ========================================== -->
<div id="mode-orders-block" style="display: block;">
    
    <!-- Мобильный фильтр по ордерам -->
    <div class="mobile-filter-box">
        <label for="order-filter-select">🎯 Фильтр по производственному заказу:</label>
        <select id="order-filter-select" class="mobile-select" onchange="filterTasksByOrder(this.value)">
            <option value="all">-- Все активные заказы (<?php echo count($my_active_tasks); ?>) --</option>
            <?php foreach ($available_orders as $id => $info): ?>
                <option value="<?php echo htmlspecialchars($id); ?>">
                    📦 <?php echo htmlspecialchars($id); ?> — <?php echo htmlspecialchars($info['name']); ?> [<?php echo $info['count']; ?>]
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="card" style="padding: var(--mobile-padding);">
        <h3 style="font-size: 1.1rem; margin-bottom: 10px;">📋 Задачи цеха: <?php echo htmlspecialchars($ws_info['name'] ?? ''); ?></h3>

        <div id="tasks-container">
            <?php if (!empty($my_active_tasks)): ?>
                <?php foreach ($my_active_tasks as $task): 
                    $produced = (float)($task['qty_produced'] ?? 0);
                    $total = (float)($task['qty_to_produce'] ?? 1);
                    $remains = $total - $produced;
                    // Реально доступное к сдаче количество — может быть МЕНЬШЕ $remains,
                    // если родитель делится на несколько параллельных потребителей и часть
                    // задела уже забрали соседние задачи. Именно эту величину показываем
                    // как "остаток" в форме сдачи, а $remains — только в инфо-строке "из Y".
                    $submittable = (float)($task['available_qty'] ?? $remains);
                    $status_class = strtolower($task['status']);
                    
                    if ($task['status'] === 'READY') {
                        $status_ru = 'Можно делать';
                    } elseif ($task['status'] === 'WAITING') {
                        $status_ru = 'Ожидает задел';
                    } else {
                        $status_ru = 'В процессе';
                    }
                ?>
                    <div class="task-order-card" id="task-card-<?php echo htmlspecialchars($task['task_id']); ?>" data-order-id="<?php echo htmlspecialchars($task['order_id']); ?>">
                        <div class="task-meta">
                            <div class="task-header-row">
                                <span class="task-status-pill <?php echo $status_class; ?>" id="status-pill-<?php echo htmlspecialchars($task['task_id']); ?>">
                                    <?php echo $status_ru; ?>
                                </span>
                                <strong style="color: #ff9800; font-family: monospace; font-size: 1rem;"><?php echo htmlspecialchars($task['order_id']); ?></strong>
                            </div>
                            
                            <div style="font-size: 0.95rem; font-weight: bold; margin-bottom: 6px;">
                                <span style="color: #8a8a9a; font-weight: normal;">Оп:</span> <span style="color: #4caf50;"><?php echo htmlspecialchars($task['operation']); ?></span>
                            </div>
                            
                            <div style="font-size: 0.85rem; color: #e4e4e7; margin-bottom: 6px; line-height: 1.3;">
                                Выпуск: <strong>[<?php echo htmlspecialchars($task['output_item_id']); ?>]</strong> <?php echo htmlspecialchars($task['output_item_name']); ?>
                            </div>
                            
                            <div style="font-size: 0.8rem; color: #a1a1aa; background: #202026; padding: 6px; border-radius: 4px; text-align: center;">
                                Сделано: <strong style="color:#fff;" id="produced-text-<?php echo htmlspecialchars($task['task_id']); ?>"><?php echo $produced; ?></strong> из <strong><?php echo $total; ?></strong> | Осталось: <strong style="color:#4ade80;" id="remains-text-<?php echo htmlspecialchars($task['task_id']); ?>"><?php echo $remains; ?></strong>
                                <?php $warehouseStock = round((float)($task['warehouse_stock'] ?? 0), 4); ?>
                                <?php $canPickupFromWarehouse = $warehouseStock > 0.0001; ?>
                                <?php if ($canPickupFromWarehouse): ?>
                                    | На складе: <strong style="color:#38bdf8;" id="warehouse-stock-text-<?php echo htmlspecialchars($task['task_id']); ?>"><?php echo $warehouseStock; ?></strong>
                                <?php endif; ?>
                            </div>
                        </div>

						<div class="shift-actions-row">
							<!-- Асинхронная форма -->
							<?php $isReady = ($task['status'] === 'READY'); $submittableDisplay = round($submittable, 4); ?>
							<form class="quick-submit-form quick-ajax-form" 
     							data-folder="<?php echo htmlspecialchars($task['folder']); ?>" 
      							data-order-id="<?php echo htmlspecialchars($task['order_id']); ?>" 
      							data-task-id="<?php echo htmlspecialchars($task['task_id']); ?>"
      							data-total-qty="<?php echo $total; ?>"
      							data-remains="<?php echo $submittable; ?>">
    
    							<div class="input-qty-wrapper">
        							<span>Сдаю годных (остаток: <?php echo $submittableDisplay; ?>)</span>
        							<input type="number" class="qty-input" min="0" step="any" value="<?php echo $submittableDisplay; ?>" required style="font-size: 1.2rem; padding: 14px;" <?php echo $isReady ? '' : 'disabled'; ?>>
        							<small style="color: #71717a; font-size: 0.7rem; display: block; margin-top: 4px;">Можно ввести больше, если материал физически неделим — остаток уйдёт на склад цеха.</small>
    							</div>
    							<button type="submit" class="btn btn-success btn-mobile-submit submit-btn" style="<?php echo $isReady ? '' : 'opacity: 0.5; cursor: not-allowed;'; ?>" <?php echo $isReady ? '' : 'disabled title="Задача ещё не готова к сдаче"'; ?>>🔨 Сдать</button>
							</form>

							<?php if ($warehouseStock > 0.0001): ?>
								<?php $pickupDefault = round(min($warehouseStock, $submittable > 0 ? $submittable : $warehouseStock), 4); ?>
								<div class="pickup-warehouse-block">
									<div class="input-qty-wrapper">
										<span>Забрать со склада (доступно: <?php echo $warehouseStock; ?>)</span>
										<input type="number" class="pickup-qty-input" id="pickup-qty-<?php echo htmlspecialchars($task['task_id']); ?>" min="0" max="<?php echo $warehouseStock; ?>" step="any" value="<?php echo $pickupDefault; ?>">
										<small style="color: #71717a; font-size: 0.7rem; display: block; margin-top: 4px;">Готовая деталь с прошлой партии — родителей это не трогает.</small>
									</div>
									<button type="button" class="btn btn-secondary pickup-warehouse-btn" 
											id="pickup-btn-<?php echo htmlspecialchars($task['task_id']); ?>"
											data-folder="<?php echo htmlspecialchars($task['folder']); ?>"
											data-order-id="<?php echo htmlspecialchars($task['order_id']); ?>"
											data-task-id="<?php echo htmlspecialchars($task['task_id']); ?>"
											style="background: #1e3a5f; color: #7dd3fc; border: 1px solid #38bdf8;"
											onclick="pickupFromWarehouse(this)">
										📦 Забрать
									</button>
								</div>
							<?php endif; ?>
						</div>
                    </div>
                <?php endforeach; ?>

            <?php else: ?>
                <div id="no-tasks-alert" style="padding: 20px; text-align: center; color: #6e6e80; background: #101014; border-radius: 6px; border: 1px dashed #2a2a35; font-size: 0.9rem;">
                    📭 Нет активных задач для вашего цеха.
                </div>
            <?php endif; ?>
            
            <div id="filter-empty-alert" style="display: none; padding: 20px; text-align: center; color: #6e6e80; background: #101014; border-radius: 6px; border: 1px dashed #2a2a35; font-size: 0.9rem;">
                🔍 В выбранном заказе нет доступных задач для вашего цеха.
            </div>
        </div>
    </div>
</div>

<!-- ========================================== -->
<!-- РЕЖИМ 2: СВОБОДНОЕ ПРОИЗВОДСТВО (ВНЕ ЗАКАЗА) -->
<!-- ========================================== -->
<div id="mode-manual-block" style="display: none;">
    <div class="card" style="padding: var(--mobile-padding);">
        <h3 style="font-size: 1rem; margin-top: 0;">🏭 Свободное производство</h3>
        <p style="font-size: 0.8rem; color: #a1a1aa; margin-top: -6px; margin-bottom: 14px;">
            Произвести деталь вашего цеха вне заказа — необходимые материалы спишутся со склада цеха автоматически.
        </p>

        <div class="mobile-form-group">
            <label>Режим:</label>
            <select id="freeform-mode-select" class="mobile-select" onchange="onFreeformModeChanged(this.value)">
                <option value="produce" selected>Произвести</option>
                <option value="transfer">Перемещение</option>
            </select>
        </div>

        <div id="freeform-produce-block">
            <div class="mobile-form-group">
                <label>Деталь:</label>
                <div class="custom-autocomplete-wrapper">
                    <input id="freeform-item-input" class="mobile-select" autocomplete="off" placeholder="Введите или выберите деталь" oninput="onFreeformItemSelected(this.value)" onfocus="onFreeformInputFocus()" style="width: 100%; box-sizing: border-box;">
                    <div id="freeform-item-dropdown" class="custom-autocomplete-dropdown"></div>
                </div>
            </div>

            <div id="freeform-item-info" style="display: none; background: #101014; border: 1px solid #2a2a35; border-radius: 8px; padding: 12px; margin-bottom: 14px; font-size: 0.85rem; line-height: 1.5;"></div>

            <div class="mobile-form-group">
                <label>Количество к производству:</label>
                <input type="number" id="freeform-qty-input" min="0.01" step="any" value="1" required style="width: 100%; padding: 10px;" disabled>
            </div>

            <button type="button" id="freeform-produce-btn" class="btn btn-success" style="width: 100%; padding: 12px; font-weight: bold;" onclick="submitFreeformProduce()" disabled>🔨 Произвести</button>
        </div>

        <div id="freeform-transfer-block" style="display: none;">
            <div class="mobile-form-group">
                <label>Элемент со склада приёмки:</label>
                <div class="custom-autocomplete-wrapper">
                    <input id="freeform-transfer-item-input" class="mobile-select" autocomplete="off" placeholder="Введите или выберите элемент" oninput="onTransferItemSelected(this.value)" onfocus="onTransferInputFocus()" style="width: 100%; box-sizing: border-box;">
                    <div id="freeform-transfer-item-dropdown" class="custom-autocomplete-dropdown"></div>
                </div>
            </div>

            <div id="freeform-transfer-info" style="display: none; background: #101014; border: 1px solid #2a2a35; border-radius: 8px; padding: 12px; margin-bottom: 14px; font-size: 0.85rem; line-height: 1.5;"></div>

            <div class="mobile-form-group">
                <label>Количество к перемещению:</label>
                <input type="number" id="freeform-transfer-qty-input" min="0.01" step="any" value="1" required style="width: 100%; padding: 10px;" disabled>
            </div>

            <button type="button" id="freeform-transfer-btn" class="btn btn-secondary" style="width: 100%; padding: 12px; font-weight: bold;" onclick="submitFreeformTransfer()" disabled>📦 Переместить</button>
        </div>
    </div>
</div>

<script>
// Снимок текущих задач для живого поллинга (см. pollMyTasks ниже).
// Заполняем данными первого серверного рендера, чтобы первый же тик поллинга
// не считал все карточки "изменившимися" и не перерисовывал их зря.
let __tasksSnapshot = {};
<?php $__jsonFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT; ?>
<?php foreach ($my_active_tasks as $__t): ?>
__tasksSnapshot[<?php echo json_encode($__t['task_id'], $__jsonFlags); ?>] = JSON.stringify(<?php echo json_encode($__t, $__jsonFlags); ?>);
<?php endforeach; ?>

// Делегирование событий: слушаем submit на всём документе, а не на конкретных формах.
// Это критично для живого обновления — карточки, добавленные poll'ингом динамически,
// не имеют собственных обработчиков, но submit из них всё равно всплывёт сюда.
document.addEventListener('submit', async (e) => {
    const form = e.target.closest('.quick-ajax-form');
    if (!form) return;
    e.preventDefault();

    const qtyInput = form.querySelector('.qty-input');
    const orderId = form.dataset.orderId;
    const taskId = form.dataset.taskId;
    const folder = form.dataset.folder;
    const remains = parseFloat(form.dataset.remains || qtyInput.max || 0);
    const qtyGood = parseFloat(qtyInput.value);

    if (!folder) {
        console.error("Атрибут data-folder отсутствует на форме!");
        alert("Ошибка: Не удалось определить папку проекта.");
        return;
    }

    if (isNaN(qtyGood) || qtyGood < 0) {
        alert('Укажите корректное количество.');
        return;
    }

    // Сдать БОЛЬШЕ, чем "положено по расчёту" (remains), — это нормально и намеренно
    // разрешено: например, для сырья остаток может быть дробным (0.2857 листа), а
    // физически берут целую единицу. Лишнее просто останется на складе цеха — вниз
    // по графу заказа оно не протечёт (дочерние задачи всё равно капаются по своему
    // собственному плану через getEffectiveAvailableQty на сервере). Поэтому здесь
    // НЕТ блокирующей проверки qtyGood > remains — сразу передаём дальше, в проверку
    // на брак (там качественное соответствие "правда" ли ввели лишнее)

    // Передаем расчетные параметры в функцию проверки несовпадений/брака
    // (qtyTaken здесь эквивалентен доступному остатку / плану на итерацию)
    checkQtyMismatchAndSubmit({
        folder, 
        orderId, 
        taskId, 
        qtyGood, 
        qtyTaken: remains, // Базовый объем для вычисления дельты брака
        onNormalSubmit: (finalQtyGood) => performShiftSubmit(form, finalQtyGood),
        refresh: () => { if (typeof pollMyTasks === 'function') pollMyTasks(); }
    });
});

async function performShiftSubmit(form, qty) {
    const submitBtn = form.querySelector('.submit-btn');
    const qtyInput = form.querySelector('.qty-input');
    const qtyTakenInput = form.querySelector('.qty-taken-input');
    const orderId = form.dataset.orderId;
    const taskId = form.dataset.taskId;
    const totalQty = parseFloat(form.dataset.totalQty || 0);
    const folder = form.dataset.folder;

    submitBtn.disabled = true;
    const nativeText = submitBtn.innerText;
    submitBtn.innerText = '⏳ Сохранение...';

    try {
        const response = await fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'complete_task', // Роутер действия внутри API
                folder: folder,
                order_id: orderId,
                task_id: taskId,
                qty: qty
            })
        });

        // Если сервер ответил ошибкой (например, 400), вытаскиваем текст для алерта
        if (!response.ok) {
            const errData = await response.json().catch(() => ({ error: 'Критическая ошибка сервера.' }));
            throw new Error(errData.error || `Ошибка сервера (Код: ${response.status})`);
        }

        const result = await response.json();

        if (!result.success) {
            throw new Error(result.error || 'Ошибка записи данных.');
        }

        // Визуальная анимация успеха
        submitBtn.style.backgroundColor = '#2e7d32'; 
        submitBtn.innerText = '✓ Сдано!';

        const producedVal = parseFloat(result.updated_produced || 0);
        const remainsVal = totalQty - producedVal;

        const producedTextEl = document.getElementById(`produced-text-${taskId}`);
        const remainsTextEl = document.getElementById(`remains-text-${taskId}`);
        
        if (producedTextEl) producedTextEl.innerText = producedVal;
        if (remainsTextEl) remainsTextEl.innerText = remainsVal > 0 ? remainsVal : 0;

		// Своё же изменение отражаем в снимке сразу, чтобы фоновый поллинг
        // не перерисовал эту карточку зря на следующем тике
        // ФИКС БАГА: не удаляем снимок целиком, чтобы не потерять warehouse_stock
        if (__tasksSnapshot[taskId]) {
            try {
                let cachedTask = JSON.parse(__tasksSnapshot[taskId]);
                cachedTask.qty_produced = producedVal;
                if (result.status) cachedTask.status = result.status;
                __tasksSnapshot[taskId] = JSON.stringify(cachedTask);
            } catch(e) {
                delete __tasksSnapshot[taskId];
            }
        }        

        // Если задача закрыта на 100%
        if (result.status === 'COMPLETED') {
            setTimeout(() => {
                const card = document.getElementById(`task-card-${taskId}`);
                if (card) card.remove(); 
                
                const activeCards = document.querySelectorAll('.task-order-card');
                if (activeCards.length === 0) {
                    const container = document.getElementById('tasks-container');
                    if (container) {
                        container.innerHTML = `<div id="no-tasks-alert" style="padding: 20px; text-align: center; color: #6e6e80; background: #101014; border-radius: 6px; border: 1px dashed #2a2a35; font-size: 0.9rem;">📭 Нет активных задач для вашего цеха.</div>`;
                    }
                }
            }, 1000);
		} else {
            // Возвращаем кнопку в исходное положение для до-сдачи
            setTimeout(() => {
                form.dataset.remains = remainsVal; // обновляем дата-атрибут остатка
                qtyInput.max = remainsVal;
                qtyInput.value = remainsVal;
                const wrapperSpan = qtyInput.previousElementSibling;
                if (wrapperSpan) wrapperSpan.innerText = `Сдаю годных (остаток: ${remainsVal})`;
                
                submitBtn.disabled = false;
                submitBtn.style.backgroundColor = '';
                submitBtn.innerText = nativeText;
            }, 1500);
        }

    } catch (err) {
        alert(err.message);
        submitBtn.disabled = false;
        submitBtn.style.backgroundColor = '';
        submitBtn.innerText = nativeText;
    }
}

// ==========================================
// ЖИВОЕ ОБНОВЛЕНИЕ: рендер карточки задачи на клиенте (для новых/изменившихся задач)
// ==========================================
function renderTaskCardJS(task) {
    const produced = parseFloat(task.qty_produced || 0);
    const total = parseFloat(task.qty_to_produce || 1);
    const remains = total - produced;
    // Реально доступное к сдаче количество приходит с сервера (учитывает общий буфер
    // родителя на всех параллельных потребителей) — используем его, а не $remains,
    // для того, что реально предлагаем ввести пользователю
    const submittable = (task.available_qty !== undefined && task.available_qty !== null) ? parseFloat(task.available_qty) : remains;
    const statusClass = String(task.status || '').toLowerCase();

    let statusRu = 'В процессе';
    if (task.status === 'READY') statusRu = 'Можно делать';
    else if (task.status === 'WAITING') statusRu = 'Ожидает задел';

    const isReady = task.status === 'READY';
    const disabledAttr = isReady ? '' : 'disabled';
    const btnDisabledStyle = isReady ? '' : 'opacity: 0.5; cursor: not-allowed;';
    const submittableDisplay = Math.round(submittable * 10000) / 10000;
    const warehouseStock = (task.warehouse_stock !== undefined && task.warehouse_stock !== null) ? Math.round(parseFloat(task.warehouse_stock) * 10000) / 10000 : 0;
    const canPickupFromWarehouse = (task.can_pickup_from_warehouse !== undefined && task.can_pickup_from_warehouse !== null)
        ? Boolean(task.can_pickup_from_warehouse)
        : warehouseStock > 0.0001;

    return `
        <div class="task-order-card" id="task-card-${task.task_id}" data-order-id="${task.order_id}">
            <div class="task-meta">
                <div class="task-header-row">
                    <span class="task-status-pill ${statusClass}" id="status-pill-${task.task_id}">${statusRu}</span>
                    <strong style="color: #ff9800; font-family: monospace; font-size: 1rem;">${escapeHtmlShift(task.order_id)}</strong>
                </div>
                <div style="font-size: 0.95rem; font-weight: bold; margin-bottom: 6px;">
                    <span style="color: #8a8a9a; font-weight: normal;">Оп:</span> <span style="color: #4caf50;">${escapeHtmlShift(task.operation)}</span>
                </div>
                <div style="font-size: 0.85rem; color: #e4e4e7; margin-bottom: 6px; line-height: 1.3;">
                    Выпуск: <strong>[${escapeHtmlShift(task.output_item_id)}]</strong> ${escapeHtmlShift(task.output_item_name)}
                </div>
                <div style="font-size: 0.8rem; color: #a1a1aa; background: #202026; padding: 6px; border-radius: 4px; text-align: center;">
                    Сделано: <strong style="color:#fff;" id="produced-text-${task.task_id}">${produced}</strong> из <strong>${total}</strong> | Осталось: <strong style="color:#4ade80;" id="remains-text-${task.task_id}">${remains}</strong>
                    ${warehouseStock > 0.0001 ? ` | На складе: <strong style="color:#38bdf8;" id="warehouse-stock-text-${task.task_id}">${warehouseStock}</strong>` : ''}
                </div>
            </div>

            <div class="shift-actions-row">
                <form class="quick-submit-form quick-ajax-form"
                      data-folder="${escapeHtmlShift(task.folder)}"
                      data-order-id="${escapeHtmlShift(task.order_id)}"
                      data-task-id="${escapeHtmlShift(task.task_id)}"
                      data-total-qty="${total}"
                      data-remains="${submittable}">
                    <div class="input-qty-wrapper">
                        <span>Сдаю годных (остаток: ${submittableDisplay})</span>
                        <input type="number" class="qty-input" min="0" step="any" value="${submittableDisplay}" required style="font-size: 1.2rem; padding: 14px;" ${disabledAttr}>
                        <small style="color: #71717a; font-size: 0.7rem; display: block; margin-top: 4px;">Можно ввести больше, если материал физически неделим — остаток уйдёт на склад цеха.</small>
                    </div>
                    <button type="submit" class="btn btn-success btn-mobile-submit submit-btn" style="${btnDisabledStyle}" ${disabledAttr} ${isReady ? '' : 'title="Задача ещё не готова к сдаче"'}>🔨 Сдать</button>
                </form>
                ${canPickupFromWarehouse ? `
                <div class="pickup-warehouse-block">
                    <div class="input-qty-wrapper">
                        <span>Забрать со склада (доступно: ${warehouseStock})</span>
                        <input type="number" class="pickup-qty-input" id="pickup-qty-${task.task_id}" min="0" max="${warehouseStock}" step="any" value="${Math.round(Math.min(warehouseStock, submittable > 0 ? submittable : warehouseStock) * 10000) / 10000}">
                        <small style="color: #71717a; font-size: 0.7rem; display: block; margin-top: 4px;">Готовая деталь с прошлой партии — родителей это не трогает.</small>
                    </div>
                    <button type="button" class="btn btn-secondary pickup-warehouse-btn"
                            id="pickup-btn-${task.task_id}"
                            data-folder="${escapeHtmlShift(task.folder)}"
                            data-order-id="${escapeHtmlShift(task.order_id)}"
                            data-task-id="${escapeHtmlShift(task.task_id)}"
                            style="background: #1e3a5f; color: #7dd3fc; border: 1px solid #38bdf8;"
                            onclick="pickupFromWarehouse(this)">
                        📦 Забрать
                    </button>
                </div>` : ''}
            </div>
        </div>`;
}

function escapeHtmlShift(string) {
    return String(string).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

// ==========================================
// "ЗАБРАТЬ СО СКЛАДА": использовать уже готовый остаток детали (например,
// станок за раз печатает 35 наклеек, заказу нужно 10 — 25 оседают на складе
// цеха и доступны следующим заказам без повторного производства). Родителей
// это не трогает вообще — материал под них был списан ещё тогда, когда этот
// остаток создавался.
// ==========================================
function pickupFromWarehouse(btn) {
    const folder = btn.dataset.folder;
    const orderId = btn.dataset.orderId;
    const taskId = btn.dataset.taskId;

    const qtyInput = document.getElementById('pickup-qty-' + taskId);
    const qty = qtyInput ? parseFloat(qtyInput.value) : NaN;

    if (isNaN(qty) || qty <= 0) {
        alert('Укажите корректное количество для забора со склада.');
        return;
    }

    const nativeText = btn.innerText;
    btn.disabled = true;
    btn.innerText = '⏳ Забираем...';

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'pickup_from_warehouse', folder: folder, order_id: orderId, task_id: taskId, qty: qty })
    })
    .then(res => res.json())
    .then(result => {
        if (!result.success) {
            throw new Error(result.error || 'Не удалось забрать со склада.');
        }
        
        // ФИКС БАГА: Обновляем кэш вместо его удаления
        if (__tasksSnapshot[taskId]) {
            try {
                let cachedTask = JSON.parse(__tasksSnapshot[taskId]);
                cachedTask.warehouse_stock = Math.max(0, (cachedTask.warehouse_stock || 0) - qty);
                cachedTask.can_pickup_from_warehouse = (cachedTask.warehouse_stock || 0) > 0.0001;
                __tasksSnapshot[taskId] = JSON.stringify(cachedTask);
            } catch(e) {
                delete __tasksSnapshot[taskId];
            }
        }
        
        if (typeof pollMyTasks === 'function') pollMyTasks();
    })
    .catch(err => {
        alert(err.message);
        btn.disabled = false;
        btn.innerText = nativeText;
    });
}

// ==========================================
// ЖИВОЕ ОБНОВЛЕНИЕ: точечный патч списка задач цеха
// ==========================================
function pollMyTasks() {
    const container = document.getElementById('tasks-container');
    if (!container) return;

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_my_tasks' })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) return;

        const incomingIds = new Set();
        const availableOrders = {}; 

        data.tasks.forEach(task => {
            incomingIds.add(task.task_id);

            // ФИКС БАГА: ВОССТАНОВЛЕНИЕ WAREHOUSE_STOCK
            // Если бэкенд не прислал warehouse_stock для WAITING-задач,
            // берём последнее известное значение из локального кэша, 
            // чтобы блок "Взять со склада" не исчезал с экрана.
            if (task.warehouse_stock === undefined && __tasksSnapshot[task.task_id]) {
                try {
                    const cachedTask = JSON.parse(__tasksSnapshot[task.task_id]);
                    if (cachedTask.warehouse_stock !== undefined) {
                        task.warehouse_stock = cachedTask.warehouse_stock;
                    }
                    if (cachedTask.can_pickup_from_warehouse !== undefined) {
                        task.can_pickup_from_warehouse = cachedTask.can_pickup_from_warehouse;
                    }
                } catch(e) {}
            }

            if (task.can_pickup_from_warehouse === undefined && task.warehouse_stock !== undefined) {
                task.can_pickup_from_warehouse = parseFloat(task.warehouse_stock) > 0.0001;
            }

            if (!availableOrders[task.order_id]) {
                availableOrders[task.order_id] = { name: task.product_name, count: 0 };
            }
            availableOrders[task.order_id].count++;

            const signature = JSON.stringify(task);
            if (__tasksSnapshot[task.task_id] === signature) {
                return; // для этой задачи ничего не поменялось
            }

            const existingCard = document.getElementById('task-card-' + task.task_id);

            if (!existingCard) {
                const noTasksAlert = document.getElementById('no-tasks-alert');
                if (noTasksAlert) noTasksAlert.remove();
                container.insertAdjacentHTML('afterbegin', renderTaskCardJS(task));
                __tasksSnapshot[task.task_id] = signature;
                return;
            }

            const activeEl = document.activeElement;
            if (activeEl && existingCard.contains(activeEl)) {
                return;
            }

            existingCard.outerHTML = renderTaskCardJS(task);
            __tasksSnapshot[task.task_id] = signature;
        });

        // Убираем задачи, которых больше нет
        Object.keys(__tasksSnapshot).forEach(taskId => {
            if (!incomingIds.has(taskId)) {
                delete __tasksSnapshot[taskId];
                const staleCard = document.getElementById('task-card-' + taskId);
                if (staleCard) staleCard.remove();
            }
        });

        if (data.tasks.length === 0 && !document.getElementById('no-tasks-alert')) {
            container.innerHTML = `<div id="no-tasks-alert" style="padding: 20px; text-align: center; color: #6e6e80; background: #101014; border-radius: 6px; border: 1px dashed #2a2a35; font-size: 0.9rem;">📭 Нет активных задач для вашего цеха.</div>`;
        }

        // Обновляем фильтр по заказам, сохраняя текущий выбор пользователя
        const filterSelect = document.getElementById('order-filter-select');
        if (filterSelect) {
            const currentValue = filterSelect.value;
            let optionsHtml = `<option value="all">-- Все активные заказы (${data.tasks.length}) --</option>`;
            Object.keys(availableOrders).forEach(orderId => {
                const info = availableOrders[orderId];
                optionsHtml += `<option value="${orderId}">📦 ${orderId} — ${escapeHtmlShift(info.name)} [${info.count}]</option>`;
            });
            filterSelect.innerHTML = optionsHtml;

            const stillExists = Array.from(filterSelect.options).some(o => o.value === currentValue);
            filterSelect.value = stillExists ? currentValue : 'all';
            filterTasksByOrder(filterSelect.value);
        }
    })
    .catch(e => console.log("Фоновый поллинг задач смены: ", e));
}

// Фильтрация
function filterTasksByOrder(selectedOrderId) {
    const cards = document.querySelectorAll('.task-order-card');
    const emptyAlert = document.getElementById('filter-empty-alert');
    const globalNoTasks = document.getElementById('no-tasks-alert');
    
    if (globalNoTasks) return;

    let visibleCount = 0;

    cards.forEach(card => {
        const cardOrderId = card.getAttribute('data-order-id');
        if (selectedOrderId === 'all' || cardOrderId === selectedOrderId) {
            card.style.display = 'flex';
            visibleCount++;
        } else {
            card.style.display = 'none';
        }
    });

    if (visibleCount === 0) {
        emptyAlert.style.display = 'block';
    } else {
        emptyAlert.style.display = 'none';
    }
}

// Тумблер режимов
function toggleShiftMode(isManualMode) {
    const titleEl = document.getElementById('shift-mode-title');
    const ordersBlock = document.getElementById('mode-orders-block');
    const manualBlock = document.getElementById('mode-manual-block');

    if (isManualMode) {
        titleEl.textContent = '🏭 Режим: Свободное производство';
        ordersBlock.style.display = 'none';
        manualBlock.style.display = 'block';
        onFreeformModeChanged(document.getElementById('freeform-mode-select')?.value || 'produce');
    } else {
        titleEl.textContent = '📋 Режим: Заказы производства';
        ordersBlock.style.display = 'block';
        manualBlock.style.display = 'none';
    }
}

// ==========================================
// СВОБОДНОЕ ПРОИЗВОДСТВО (режим 2) — деталь вне заказа: выбрали, посмотрели
// рецепт/остаток, ввели количество, "Произвести" списывает материалы со
// склада цеха и приходует туда же готовую деталь (одна атомарная операция
// на сервере — см. ProductionCore::produceFreeform в erp_core.php).
// ==========================================
let __freeformSelected = null; // { folder, item_id }
let __freeformTransferSelected = null; // { item_id }
let __freeformItemsLoaded = false;
let __freeformTransferItemsLoaded = false;
let __freeformItems = [];
let __freeformTransferItems = [];

function onFreeformModeChanged(mode) {
    const produceBlock = document.getElementById('freeform-produce-block');
    const transferBlock = document.getElementById('freeform-transfer-block');

    if (mode === 'transfer') {
        produceBlock.style.display = 'none';
        transferBlock.style.display = 'block';
        loadFreeformTransferItems();
    } else {
        produceBlock.style.display = 'block';
        transferBlock.style.display = 'none';
        loadFreeformItems();
    }
}

function loadFreeformItems() {
    const dropdown = document.getElementById('freeform-item-dropdown');
    if (!dropdown) return Promise.resolve();
    if (__freeformItemsLoaded) return Promise.resolve();

    dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Загрузка...</span></button>';
    dropdown.style.display = 'none';

    return fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_producible_items' })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Не удалось загрузить список</span></button>';
            return;
        }
        __freeformItemsLoaded = true;
        __freeformItems = data.items || [];

        if (__freeformItems.length === 0) {
            dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Для вашего цеха нет доступных деталей</span></button>';
            return;
        }

        dropdown.innerHTML = '';
        __freeformItems.forEach(item => {
            const option = document.createElement('button');
            option.type = 'button';
            option.className = 'custom-autocomplete-option';
            option.dataset.type = 'produce';
            option.dataset.itemId = item.item_id;
            option.dataset.folder = item.folder;
            option.dataset.name = item.name;
            option.innerHTML = `<span class="custom-autocomplete-option-title">${escapeHtmlShift(item.name)}</span><div class="custom-autocomplete-option-subtitle">${escapeHtmlShift(item.folder)}</div>`;
            dropdown.appendChild(option);
        });
        dropdown.style.display = 'none';
    })
    .catch(e => {
        dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Ошибка загрузки</span></button>';
        console.log('Не удалось загрузить список деталей: ', e);
    });
}

function loadFreeformTransferItems() {
    const dropdown = document.getElementById('freeform-transfer-item-dropdown');
    if (!dropdown) return Promise.resolve();
    if (__freeformTransferItemsLoaded) return Promise.resolve();

    dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Загрузка...</span></button>';
    dropdown.style.display = 'none';

    return fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_raw_warehouse_items' })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Не удалось загрузить список</span></button>';
            return;
        }
        __freeformTransferItemsLoaded = true;
        __freeformTransferItems = data.items || [];

        if (__freeformTransferItems.length === 0) {
            dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">На складе приёмки нет доступных элементов</span></button>';
            return;
        }

        dropdown.innerHTML = '';
        __freeformTransferItems.forEach(item => {
            const option = document.createElement('button');
            option.type = 'button';
            option.className = 'custom-autocomplete-option';
            option.dataset.type = 'transfer';
            option.dataset.itemId = item.item_id;
            option.dataset.name = item.name;
            option.innerHTML = `<span class="custom-autocomplete-option-title">${escapeHtmlShift(item.name)}</span><div class="custom-autocomplete-option-subtitle">${escapeHtmlShift(item.item_id)} · доступно: ${escapeHtmlShift(Number(item.available_qty || 0))}</div>`;
            dropdown.appendChild(option);
        });
        dropdown.style.display = 'none';
    })
    .catch(e => {
        dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Ошибка загрузки</span></button>';
        console.log('Не удалось загрузить элементы склада приёмки: ', e);
    });
}

function normalizeAutocompleteValue(value) {
    return String(value || '').trim().toLowerCase();
}

function renderAutocompleteDropdown(type, query, showAll = false) {
    const dropdown = type === 'produce'
        ? document.getElementById('freeform-item-dropdown')
        : document.getElementById('freeform-transfer-item-dropdown');
    if (!dropdown) return;

    const items = type === 'produce' ? __freeformItems : __freeformTransferItems;
    const normalizedQuery = normalizeAutocompleteValue(query);

    if (!normalizedQuery && !showAll) {
        dropdown.style.display = 'none';
        return;
    }

    const filtered = (!normalizedQuery && showAll)
        ? items.slice()
        : items.filter(item => {
            const haystack = `${item.name || ''} ${item.folder || ''} ${item.item_id || ''}`.toLowerCase();
            return haystack.includes(normalizedQuery);
        });

    if (filtered.length === 0) {
        dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Ничего не найдено</span></button>';
        dropdown.style.display = 'block';
        return;
    }

    dropdown.innerHTML = '';
    filtered.forEach(item => {
        const option = document.createElement('button');
        option.type = 'button';
        option.className = 'custom-autocomplete-option';
        option.dataset.type = type;
        option.dataset.itemId = item.item_id;
        option.dataset.folder = item.folder || '';
        option.dataset.name = item.name || '';
        option.innerHTML = type === 'produce'
            ? `<span class="custom-autocomplete-option-title">${escapeHtmlShift(item.name)}</span><div class="custom-autocomplete-option-subtitle">${escapeHtmlShift(item.folder)}</div>`
            : `<span class="custom-autocomplete-option-title">${escapeHtmlShift(item.name)}</span><div class="custom-autocomplete-option-subtitle">${escapeHtmlShift(item.item_id)} · доступно: ${escapeHtmlShift(Number(item.available_qty || 0))}</div>`;
        dropdown.appendChild(option);
    });
    dropdown.style.display = 'block';
}

function onFreeformInputFocus() {
    const input = document.getElementById('freeform-item-input');
    const dropdown = document.getElementById('freeform-item-dropdown');
    if (!input || !dropdown) return;

    if (__freeformItemsLoaded) {
        renderAutocompleteDropdown('produce', input.value, true);
        return;
    }

    dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Загрузка...</span></button>';
    dropdown.style.display = 'block';
    loadFreeformItems().then(() => renderAutocompleteDropdown('produce', input.value, true)).catch(() => {
        dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Ошибка загрузки</span></button>';
    });
}

function onTransferInputFocus() {
    const input = document.getElementById('freeform-transfer-item-input');
    const dropdown = document.getElementById('freeform-transfer-item-dropdown');
    if (!input || !dropdown) return;

    if (__freeformTransferItemsLoaded) {
        renderAutocompleteDropdown('transfer', input.value, true);
        return;
    }

    dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Загрузка...</span></button>';
    dropdown.style.display = 'block';
    loadFreeformTransferItems().then(() => renderAutocompleteDropdown('transfer', input.value, true)).catch(() => {
        dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Ошибка загрузки</span></button>';
    });
}

function selectAutocompleteItem(type, item) {
    const input = type === 'produce'
        ? document.getElementById('freeform-item-input')
        : document.getElementById('freeform-transfer-item-input');
    const dropdown = type === 'produce'
        ? document.getElementById('freeform-item-dropdown')
        : document.getElementById('freeform-transfer-item-dropdown');

    if (!input || !dropdown) return;

    if (type === 'produce') {
        __freeformSelected = { folder: item.folder, item_id: item.item_id };
        input.value = item.name;
        onFreeformItemSelected(item.name);
    } else {
        __freeformTransferSelected = { item_id: item.item_id };
        input.value = item.name;
        onTransferItemSelected(item.name);
    }

    dropdown.style.display = 'none';
}

function onFreeformItemSelected(value) {
    const infoBox = document.getElementById('freeform-item-info');
    const qtyInput = document.getElementById('freeform-qty-input');
    const produceBtn = document.getElementById('freeform-produce-btn');
    const dropdown = document.getElementById('freeform-item-dropdown');

    if (!value) {
        infoBox.style.display = 'none';
        qtyInput.disabled = true;
        produceBtn.disabled = true;
        __freeformSelected = null;
        if (dropdown) dropdown.style.display = 'none';
        return;
    }

    renderAutocompleteDropdown('produce', value);

    const exactMatch = (__freeformItems || []).find(item => {
        const normalized = normalizeAutocompleteValue(value);
        return normalizeAutocompleteValue(item.name) === normalized
            || normalizeAutocompleteValue(`${item.name} (${item.folder})`) === normalized
            || normalizeAutocompleteValue(`${item.folder}::${item.item_id}`) === normalized;
    });

    if (!exactMatch) {
        infoBox.style.display = 'none';
        qtyInput.disabled = true;
        produceBtn.disabled = true;
        __freeformSelected = null;
        return;
    }

    __freeformSelected = { folder: exactMatch.folder, item_id: exactMatch.item_id };

    infoBox.style.display = 'block';
    infoBox.innerHTML = '⏳ Загрузка информации...';
    qtyInput.disabled = true;
    produceBtn.disabled = true;

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_item_production_info', folder: exactMatch.folder, item_id: exactMatch.item_id })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            infoBox.innerHTML = `<span style="color:#f87171;">${escapeHtmlShift(data.error || 'Ошибка загрузки.')}</span>`;
            return;
        }

        const materialsHtml = data.parent_materials.length
            ? data.parent_materials.map(m => {
                const short = m.current_stock < m.qty_per_unit;
                return `<li>${escapeHtmlShift(m.name)} — ${m.qty_per_unit} шт. на 1 ед. <span style="color:${short ? '#f87171' : '#4ade80'};">(на складе: ${m.current_stock})</span></li>`;
            }).join('')
            : '<li style="color:#a1a1aa;">Не требует материалов</li>';

        infoBox.innerHTML = `
            <div style="margin-bottom:6px;"><strong>Проект:</strong> ${escapeHtmlShift(data.project_name)}</div>
            <div style="margin-bottom:6px;"><strong>На складе цеха сейчас:</strong> <span id="freeform-current-qty">${data.current_qty}</span> шт.</div>
            <div><strong>Требуется на 1 ед.:</strong></div>
            <ul style="margin:6px 0 0 18px; padding:0;">${materialsHtml}</ul>
        `;

        qtyInput.disabled = false;
        produceBtn.disabled = false;
    })
    .catch(e => {
        infoBox.innerHTML = `<span style="color:#f87171;">Не удалось загрузить информацию.</span>`;
        console.log(e);
    });
}

function onTransferItemSelected(value) {
    const infoBox = document.getElementById('freeform-transfer-info');
    const qtyInput = document.getElementById('freeform-transfer-qty-input');
    const transferBtn = document.getElementById('freeform-transfer-btn');
    const dropdown = document.getElementById('freeform-transfer-item-dropdown');

    if (!value) {
        infoBox.style.display = 'none';
        qtyInput.disabled = true;
        transferBtn.disabled = true;
        __freeformTransferSelected = null;
        if (dropdown) dropdown.style.display = 'none';
        return;
    }

    renderAutocompleteDropdown('transfer', value);

    const selectedItem = (__freeformTransferItems || []).find(item => {
        const normalizedValue = normalizeAutocompleteValue(value);
        return normalizeAutocompleteValue(item.name) === normalizedValue || normalizeAutocompleteValue(item.item_id) === normalizedValue;
    });

    if (!selectedItem) {
        infoBox.style.display = 'none';
        qtyInput.disabled = true;
        transferBtn.disabled = true;
        __freeformTransferSelected = null;
        return;
    }

    __freeformTransferSelected = { item_id: selectedItem.item_id };
    infoBox.style.display = 'block';
    infoBox.innerHTML = '⏳ Загрузка информации...';
    qtyInput.disabled = true;
    transferBtn.disabled = true;

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_raw_warehouse_items' })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            infoBox.innerHTML = `<span style="color:#f87171;">${escapeHtmlShift(data.error || 'Ошибка загрузки.')}</span>`;
            return;
        }

        const refreshedItem = (data.items || []).find(item => item.item_id === selectedItem.item_id);
        if (!refreshedItem) {
            infoBox.innerHTML = '<span style="color:#f87171;">Элемент не найден.</span>';
            return;
        }

        infoBox.innerHTML = `
            <div style="margin-bottom:6px;"><strong>Элемент:</strong> ${escapeHtmlShift(refreshedItem.name)}</div>
            <div><strong>Доступно на складе приёмки:</strong> ${refreshedItem.available_qty} шт.</div>
        `;

        qtyInput.disabled = false;
        transferBtn.disabled = false;
    })
    .catch(e => {
        infoBox.innerHTML = `<span style="color:#f87171;">Не удалось загрузить информацию.</span>`;
        console.log(e);
    });
}

function submitFreeformProduce() {
    if (!__freeformSelected) return;

    const qtyInput = document.getElementById('freeform-qty-input');
    const qty = parseFloat(qtyInput.value);

    if (isNaN(qty) || qty <= 0) {
        alert('Укажите корректное количество.');
        return;
    }

    const produceBtn = document.getElementById('freeform-produce-btn');
    produceBtn.disabled = true;
    const nativeText = produceBtn.innerText;
    produceBtn.innerText = '⏳ Производим...';

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'produce_item',
            folder: __freeformSelected.folder,
            item_id: __freeformSelected.item_id,
            qty: qty
        })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            throw new Error(data.error || 'Не удалось выполнить производство.');
        }
        produceBtn.style.backgroundColor = '#2e7d32';
        produceBtn.innerText = '✓ Произведено!';

        // Обновляем инфоблок — остаток на складе изменился
        onFreeformItemSelected(__freeformSelected.folder + '::' + __freeformSelected.item_id);

        setTimeout(() => {
            produceBtn.disabled = false;
            produceBtn.style.backgroundColor = '';
            produceBtn.innerText = nativeText;
        }, 1500);
    })
    .catch(err => {
        alert(err.message);
        produceBtn.disabled = false;
        produceBtn.innerText = nativeText;
    });
}

function submitFreeformTransfer() {
    if (!__freeformTransferSelected) return;

    const qtyInput = document.getElementById('freeform-transfer-qty-input');
    const qty = parseFloat(qtyInput.value);

    if (isNaN(qty) || qty <= 0) {
        alert('Укажите корректное количество.');
        return;
    }

    const transferBtn = document.getElementById('freeform-transfer-btn');
    transferBtn.disabled = true;
    const nativeText = transferBtn.innerText;
    transferBtn.innerText = '⏳ Перемещение...';

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'transfer_to_workshop',
            item_id: __freeformTransferSelected.item_id,
            qty: qty
        })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) {
            throw new Error(data.error || 'Не удалось выполнить перемещение.');
        }
        transferBtn.style.backgroundColor = '#2563eb';
        transferBtn.innerText = '✓ Перемещено!';

        onTransferItemSelected(__freeformTransferSelected.item_id);

        setTimeout(() => {
            transferBtn.disabled = false;
            transferBtn.style.backgroundColor = '';
            transferBtn.innerText = nativeText;
        }, 1500);
    })
    .catch(err => {
        alert(err.message);
        transferBtn.disabled = false;
        transferBtn.innerText = nativeText;
    });
}
document.addEventListener('mousedown', (e) => {
    const option = e.target.closest('.custom-autocomplete-option');
    if (option) {
        e.preventDefault();
    }
});

document.addEventListener('click', (e) => {
    const option = e.target.closest('.custom-autocomplete-option');
    const isInputClick = e.target.closest('#freeform-item-input, #freeform-transfer-item-input');
    const isDropdownClick = e.target.closest('.custom-autocomplete-dropdown');

    if (!option && !isInputClick && !isDropdownClick) {
        document.querySelectorAll('.custom-autocomplete-dropdown').forEach(dropdown => {
            dropdown.style.display = 'none';
        });
        return;
    }

    if (!option) {
        return;
    }

    const type = option.dataset.type;
    const itemId = option.dataset.itemId;
    const name = option.dataset.name;
    const folder = option.dataset.folder || '';

    if (type === 'produce') {
        const selectedItem = (__freeformItems || []).find(item => item.item_id === itemId && item.folder === folder);
        if (selectedItem) {
            selectAutocompleteItem('produce', selectedItem);
        }
    } else {
        const selectedItem = (__freeformTransferItems || []).find(item => item.item_id === itemId);
        if (selectedItem) {
            selectAutocompleteItem('transfer', selectedItem);
        }
    }
});
</script>
