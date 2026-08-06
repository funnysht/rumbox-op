<?php
// components/orders_view.php
require_once 'erp_core.php';

$dbJsonDir = __DIR__ . '/../db_json';

// Сканируем папки проектов исключительно для селектора панели управления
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

if (isset($_POST['select_project_folder'])) {
    $_SESSION['active_project_folder'] = trim($_POST['select_project_folder']);
}
$activeFolder = $_SESSION['active_project_folder'] ?? ($savedProjects[0] ?? '');

$finished_items = [];
if (!empty($activeFolder)) {
    $itemsFile = $dbJsonDir . '/' . $activeFolder . '/items.json';
    $items = json_read_locked($itemsFile, []);
    $finished_items = array_filter($items, fn($i) => ($i['type'] ?? '') === 'finished');
}
?>

<!-- Мобильные и общие стили для контекстного меню заказа и дедлайнов -->
<style>
    .order-card {
        transition: all 0.3s ease;
    }
    .order-deadline-badge {
        display: inline-flex;
        align-items: center;
        background-color: #fef2f2;
        color: #ef4444;
        border: 1px solid #fee2e2;
        padding: 4px 10px;
        border-radius: 20px;
        font-size: 13px;
        font-weight: 600;
        margin-top: 5px;
    }
    .order-dropdown-wrapper {
        position: relative;
    }
    .btn-order-kebab {
        background: transparent;
        border: none;
        color: #a1a1aa;
        cursor: pointer;
        font-size: 24px;
        padding: 4px 12px;
        line-height: 1;
        border-radius: 6px;
    }
    .btn-order-kebab:active {
        background: #27272a;
    }
    .order-context-menu {
        display: none;
        position: absolute;
        right: 0;
        top: 36px;
        background: #1e1e24;
        border: 1px solid #3f3f46;
        border-radius: 8px;
        box-shadow: 0 10px 25px rgba(0,0,0,0.4);
        z-index: 99;
        min-width: 170px;
        overflow: hidden;
    }
    .order-context-menu.show {
        display: block;
    }
    .order-context-menu button {
        display: block;
        width: 100%;
        text-align: left;
        background: transparent;
        border: none;
        color: #e4e4e7;
        padding: 12px 16px;
        font-size: 14px;
        cursor: pointer;
        border-bottom: 1px solid #27272a;
    }
    .order-context-menu button:last-child {
        border-bottom: none;
    }
    .order-context-menu button:active {
        background: #27272a;
    }
    .order-context-menu button.menu-delete-btn {
        color: #f87171;
        font-weight: bold;
    }

    .launch-panel-flex {
        display: flex; 
        gap: 15px; 
        flex-wrap: wrap; 
        align-items: flex-start;
    }
    .launch-panel-flex .form-group-item {
        flex: 1;
        min-width: 140px;
    }
    .launch-panel-flex .form-group-product {
        flex: 2;
        min-width: 200px;
    }
    .launch-panel-flex select, 
    .launch-panel-flex input[type="number"], 
    .launch-panel-flex input[type="date"] {
        padding: 10px; 
        border-radius: 6px; 
        background: #1c1c1f; 
        color: #fff; 
        width: 100%; 
        border: 1px solid #444; 
        font-size: 14px;
        box-sizing: border-box;
        height: 42px;
    }
    .launch-panel-flex button.btn-submit-order {
        padding: 0 20px; 
        font-weight: bold; 
        height: 42px; 
        box-sizing: border-box; 
        white-space: nowrap;
        flex-shrink: 0;
    }

    @media (max-width: 768px) {
        .launch-panel-flex {
            flex-direction: column;
            align-items: stretch;
        }
        .launch-panel-flex .form-group-item,
        .launch-panel-flex .form-group-product {
            width: 100%;
        }
        .launch-panel-flex button.btn-submit-order {
            width: 100%;
        }
        .order-header-flex {
            flex-direction: column;
            align-items: stretch !important;
        }
        .order-dropdown-wrapper {
            position: absolute;
            top: 15px;
            right: 15px;
        }
    }
</style>

<div class="orders-container card">
    <h2>🎯 Диспетчер производства (Параллельный Граф)</h2>

    <!-- ВЕРХНЯЯ ЧАСТЬ: Настройка и Запуск нового производства -->
    <div style="background: #111115; padding: 20px; border-radius: 8px; border: 1px solid var(--border-color); margin-bottom: 30px;">
        <h3 style="margin-top: 0; color: #ff9800; font-size: 1.1rem; margin-bottom: 15px;">🚀 Панель запуска новых заказов</h3>
        
        <div class="launch-panel-flex">
            <div class="form-group-item">
                <label style="font-weight: bold; display: block; margin-bottom: 5px; font-size: 13px;">1. Структура проекта:</label>
                <select id="target_folder" onchange="changeProjectFolderAjax(this.value)">
                    <?php if (empty($savedProjects)): ?>
                        <option value="" disabled selected>Папки не найдены</option>
                    <?php else: ?>
                        <?php foreach ($savedProjects as $folder): ?>
                            <option value="<?php echo htmlspecialchars($folder); ?>" <?php echo $folder === $activeFolder ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($folder); ?>
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>

            <div class="form-group-product">
                <label style="font-weight: bold; display: block; margin-bottom: 5px; font-size: 13px;">2. Выберите готовое изделие:</label>
                <select id="product_id" required>
                    <?php if (empty($finished_items)): ?>
                        <option value="" disabled id="empty-product-option">В этой папке нет изделий "finished"</option>
                    <?php else: ?>
                        <?php foreach ($finished_items as $item): ?>
                            <option value="<?php echo $item['id']; ?>"><?php echo htmlspecialchars($item['name']); ?></option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>

            <div style="width: 80px;" class="form-group-item">
                <label style="font-weight: bold; display: block; margin-bottom: 5px; font-size: 13px;">Кол-во:</label>
                <input type="number" id="quantity" value="10" min="1" required style="text-align: center;">
            </div>

            <div class="form-group-item" style="min-width: 160px;">
                <label style="font-weight: bold; display: block; margin-bottom: 5px; font-size: 13px;">📅 Дедлайн:</label>
                <input type="date" id="deadline">
            </div>

            <button type="button" id="btn-submit-order-el" class="btn btn-success btn-submit-order" onclick="submitNewOrderAjax()" <?php echo empty($finished_items) ? 'disabled' : ''; ?>>
                Запустить в работу
            </button>
        </div>
    </div>

    <!-- НИЖНЯЯ ЧАСТЬ: Глобальный список всех активных заказов -->
    <div style="border-top: 2px solid var(--border-color); padding-top: 20px;">
        <h3 style="margin-top: 0; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center;">
            <span>📋 Активные технологические цепочки (Все проекты)</span>
            <span style="font-size: 13px; background: #27272a; padding: 4px 10px; border-radius: 20px; color: #a1a1aa; font-weight: normal;">
                Всего заказов в системе: <strong id="global-orders-count">0</strong>
            </span>
        </h3>

        <!-- Контейнер заполняется полностью на клиенте через loadGlobalOrders() -->
        <div id="orders-list-wrapper"></div>
    </div>
</div>

<!-- Модальное окно управления конкретной операцией детали -->
<div id="task-context-modal" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 1000; justify-content: center; align-items: center;">
    <div style="background: #1e1e24; border: 1px solid #3f3f46; padding: 25px; border-radius: 10px; width: 100%; max-width: 400px; box-shadow: 0 10px 25px rgba(0,0,0,0.5);">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3 style="margin: 0; font-size: 1.1rem; color: #f3f4f6;">⚙️ Управление операцией детали</h3>
            <button onclick="closeTaskModal()" style="background: none; border: none; color: #a1a1aa; font-size: 1.5rem; cursor: pointer; line-height: 1;">&times;</button>
        </div>

        <div style="margin-bottom: 20px; font-size: 13px; color: #a1a1aa; line-height: 1.5; background: #141417; padding: 12px; border-radius: 6px;">
            <div>Папка проекта: <strong id="modal-info-folder" style="color: #ff9800;">-</strong></div>
            <div>Заказ: <strong id="modal-info-order" style="color: #fff;">-</strong></div>
            <div>ID Задачи: <strong id="modal-info-task" style="color: #fff;">-</strong></div>
        </div>

        <div style="margin-bottom: 20px;">
            <label style="display: block; font-size: 13px; font-weight: bold; margin-bottom: 8px; color: #e4e4e7;">
                Изменить количество (Сдано):
            </label>
            <div style="display: flex; gap: 10px;">
                <input type="number" id="modal-qty-input" step="any" min="0" required
                       style="flex: 1; padding: 8px; border-radius: 6px; background: #0f172a; color: #fff; border: 1px solid #4f46e5; text-align: center;">
                <button type="button" onclick="saveTaskQtyAjax()" style="background: #4f46e5; color: white; padding: 8px 15px; border-radius: 6px; font-weight: bold; border:none; cursor: pointer;">
                    Применить
                </button>
            </div>
        </div>

        <hr style="border-color: #3f3f46; margin-bottom: 15px;">

        <button type="button" onclick="resetTaskStatusAjax()" class="btn" style="width: 100%; padding: 10px; background:#4338ca; color:#fff; font-weight: bold; display: block; border:none; border-radius:6px; cursor:pointer;">
            🔄 Вернуть операцию в очередь (Сброс прогресса)
        </button>
    </div>
</div>

<script>
document.addEventListener("DOMContentLoaded", function() {
    const dateInput = document.getElementById('deadline');
    if(dateInput && !dateInput.value) {
        const today = new Date().toISOString().split('T')[0];
        dateInput.value = today;
    }
    // SPA-Загрузка всех данных при первом открытии
    loadGlobalOrders();
});

document.addEventListener('click', function(e) {
    if (!e.target.matches('.btn-order-kebab')) {
        document.querySelectorAll('.order-context-menu').forEach(menu => {
            menu.classList.remove('show');
        });
    }
});

function toggleOrderDropdown(event, orderId) {
    event.stopPropagation();
    document.querySelectorAll('.order-context-menu').forEach(menu => {
        if (menu.id !== 'dropdown-' + orderId) {
            menu.classList.remove('show');
        }
    });
    const currentMenu = document.getElementById('dropdown-' + orderId);
    if (currentMenu) {
        currentMenu.classList.toggle('show');
    }
}

function editOrderTrigger(folder, orderId) {
    alert('Редактирование параметров заказа ' + orderId + ' (Папка: ' + folder + ')');
}

function completeOrderPlaceholder(folder, orderId) {
    alert('Заказ ' + orderId + ' принудительно завершен.');
}

let currentModalFolder = '';
let currentModalOrderId = '';
let currentModalTaskId = '';

function openTaskModal(event, folder, orderId, taskId, planQty, currentQty) {
    event.stopPropagation();
    currentModalFolder = folder;
    currentModalOrderId = orderId;
    currentModalTaskId = taskId;
    
    document.getElementById('modal-info-folder').innerText = folder;
    document.getElementById('modal-info-order').innerText = orderId;
    document.getElementById('modal-info-task').innerText = taskId;
    
    const qtyInput = document.getElementById('modal-qty-input');
    qtyInput.value = currentQty;
    qtyInput.setAttribute('max', planQty);

    document.getElementById('task-context-modal').style.display = 'flex';
}

function closeTaskModal() {
    document.getElementById('task-context-modal').style.display = 'none';
}

// --- НОВОЕ: Клиентский рендеринг всей базы заказов (SPA Ядро) ---
function loadGlobalOrders() {
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_all_orders' })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            const wrapper = document.getElementById('orders-list-wrapper');
            const countBadge = document.getElementById('global-orders-count');
            
            if(!wrapper) return;
            wrapper.innerHTML = '';
            
            countBadge.innerText = data.orders.length;
            
            if(data.orders.length === 0) {
                wrapper.innerHTML = `
                    <p id="no-orders-empty-state" style="color: var(--text-muted); font-style: italic; text-align: center; padding: 40px; background: #111115; border-radius: 8px; border: 1px dashed var(--border-color);">
                        В системе пока нет ни одного активного заказа. Выберите проект в верхней панели и запустите производство!
                    </p>`;
                return;
            }

            data.orders.forEach(order => {
                wrapper.innerHTML += renderOrderCardJS(order, data.workshops);
                __ordersSnapshot[order.order_id] = JSON.stringify(order);
            });
        }
    }).catch(e => console.error("Ошибка SPA-загрузки графа:", e));
}

// ==========================================
// ЖИВОЕ ОБНОВЛЕНИЕ: точечный патч карточек заказов без полной перерисовки
// (вызывается общим поллингом из script.js, когда сервер сообщил, что что-то поменялось)
// ==========================================
let __ordersSnapshot = {};

function pollGlobalOrders() {
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_all_orders' })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) return;

        const wrapper = document.getElementById('orders-list-wrapper');
        if (!wrapper) return;

        const countBadge = document.getElementById('global-orders-count');
        if (countBadge) countBadge.innerText = data.orders.length;

        const incomingIds = new Set();

        data.orders.forEach(order => {
            incomingIds.add(order.order_id);

            const signature = JSON.stringify(order);
            if (__ordersSnapshot[order.order_id] === signature) {
                return; // для этого заказа ничего не поменялось — не трогаем DOM
            }

            const existingCard = wrapper.querySelector(`.order-card[data-order-id="${order.order_id}"]`);

            if (!existingCard) {
                // Новый заказ, запущенный другим пользователем — добавляем карточку
                const noOrdersEl = document.getElementById('no-orders-empty-state');
                if (noOrdersEl) noOrdersEl.remove();
                wrapper.insertAdjacentHTML('afterbegin', renderOrderCardJS(order, data.workshops));
                __ordersSnapshot[order.order_id] = signature;
                return;
            }

            // Не перерисовываем карточку, если пользователь прямо сейчас с ней взаимодействует
            // (открыто контекстное меню или он печатает количество для сдачи) — попробуем на следующем тике
            const menuOpen = existingCard.querySelector('.order-context-menu.show');
            const activeEl = document.activeElement;
            const isTypingHere = activeEl && existingCard.contains(activeEl) && activeEl.tagName === 'INPUT';
            if (menuOpen || isTypingHere) {
                return;
            }

            existingCard.outerHTML = renderOrderCardJS(order, data.workshops);
            __ordersSnapshot[order.order_id] = signature;
        });

        // Удаляем карточки заказов, которых больше нет (удалены другим пользователем)
        Object.keys(__ordersSnapshot).forEach(orderId => {
            if (!incomingIds.has(orderId)) {
                delete __ordersSnapshot[orderId];
                const staleCard = wrapper.querySelector(`.order-card[data-order-id="${orderId}"]`);
                if (staleCard) staleCard.remove();
            }
        });

        if (data.orders.length === 0 && !document.getElementById('no-orders-empty-state')) {
            wrapper.innerHTML = `
                <p id="no-orders-empty-state" style="color: var(--text-muted); font-style: italic; text-align: center; padding: 40px; background: #111115; border-radius: 8px; border: 1px dashed var(--border-color);">
                    В системе пока нет ни одного активного заказа. Выберите проект в верхней панели и запустите производство!
                </p>`;
        }
    })
    .catch(e => console.log("Фоновый поллинг заказов: ", e));
}

// Функция форматирования оставшегося времени
function formatRemainingTime(minutes) {
    if (!minutes || minutes <= 0) return "0 минут";
    const days = Math.floor(minutes / (24 * 60));
    const hours = Math.floor((minutes % (24 * 60)) / 60);
    const mins = Math.floor(minutes % 60);

    const pluralize = (n, forms) => {
        let n10 = n % 10, n100 = n % 100;
        if (n100 > 10 && n100 < 20) return forms[2];
        if (n10 > 1 && n10 < 5) return forms[1];
        if (n10 === 1) return forms[0];
        return forms[2];
    };

    let res = [];
    if (days > 0) res.push(`${days} ${pluralize(days, ['день', 'дня', 'дней'])}`);
    if (hours > 0) res.push(`${hours} ${pluralize(hours, ['час', 'часа', 'часов'])}`);
    if (mins > 0 || res.length === 0) res.push(`${mins} ${pluralize(mins, ['минута', 'минуты', 'минут'])}`);

    return res.join(' ');
}

function renderOrderCardJS(order, workshopsMap) {
    // --- НОВЫЙ БЛОК: Расчет времени и статуса дедлайна ---
    let remainingMinutes = (order.time_metrics && order.time_metrics.remaining_time) ? parseFloat(order.time_metrics.remaining_time) : 0;
    let formattedTimeString = formatRemainingTime(remainingMinutes);
    
    let deadlineBadge = '';
    if (order.deadline) {
        const now = new Date();
        // Прибавляем оставшиеся минуты к текущему времени
        const estimatedCompletionTime = new Date(now.getTime() + remainingMinutes * 60000);
        
        // Берем дедлайн и ставим ему конец дня (23:59:59), чтобы не показывало опоздание утром в день сдачи
        const targetDeadline = new Date(order.deadline);
        targetDeadline.setHours(23, 59, 59, 999); 

        let statusHtml = '';
        if (estimatedCompletionTime <= targetDeadline) {
            statusHtml = `<span style="background-color: #064e3b; color: #4ade80; border: 1px solid #059669; padding: 2px 8px; border-radius: 12px; font-size: 11px; margin-left: 10px; font-weight: bold; vertical-align: middle;">✅ Успеваем</span>`;
        } else {
            statusHtml = `<span style="background-color: #7f1d1d; color: #f87171; border: 1px solid #991b1b; padding: 2px 8px; border-radius: 12px; font-size: 11px; margin-left: 10px; font-weight: bold; vertical-align: middle;">⚠️ Опоздание</span>`;
        }

        deadlineBadge = `
            <br class="mobile-break" style="display:none;">
            <span class="order-deadline-badge" style="vertical-align: middle;">⏳ Дедлайн: ${escapeHtml(order.deadline)}</span>
            ${statusHtml}
            <div style="font-size: 12px; color: #a1a1aa; margin-top: 8px;">
                Остаток трудоемкости: <strong style="color: #fbbf24;">${formattedTimeString}</strong>
            </div>`;
    } else {
        deadlineBadge = `
            <div style="font-size: 12px; color: #a1a1aa; margin-top: 8px;">
                Остаток трудоемкости: <strong style="color: #fbbf24;">${formattedTimeString}</strong>
            </div>`;
    }
    // --- КОНЕЦ НОВОГО БЛОКА ---
    
    let tasksHtml = '';
    // Поддержка как ассоциативных массивов, так и списков тасок
    let tasksList = Array.isArray(order.tasks) ? order.tasks : Object.values(order.tasks);
    
    tasksList.forEach(task => {
        let statusColor = '#18181b'; 
        let statusText = 'В очереди';
        let borderColor = '#27272a';
        if (task.status === 'READY') {
            statusColor = '#064e3b';
            statusText = 'В работе';
            borderColor = '#059669';
        } else if (task.status === 'COMPLETED') {
            statusColor = '#1e1b4b';
            statusText = 'Выполнено';
            borderColor = '#4338ca';
        }

        let workshopDisplayName = workshopsMap[task.workshop] ? workshopsMap[task.workshop] : 'Цех ' + task.workshop;
        let itemName = task.output_item_name ? task.output_item_name : (task.output_item_id ? task.output_item_id : 'Неизвестная деталь');
        let qtyProduced = task.qty_produced ?? 0;
        let execTime = parseFloat(task.execution_time) || 0;

        let quickAction = '';
        if (task.status === 'READY') {
            // available_qty приходит с сервера и учитывает общий буфер родителя на всех
            // параллельных потребителей — используем его вместо "своего" остатка по плану.
            // "Взято" отдельным полем не вводится — это и есть available_qty по умолчанию,
            // а если сдают меньше него, разница сама уходит в проверку на брак.
            let remain = (task.available_qty !== undefined && task.available_qty !== null) ? task.available_qty : (task.qty_to_produce - qtyProduced);
            let remainDisplay = Math.round(remain * 10000) / 10000;
            quickAction = `
                <div style="display: flex; gap: 6px; margin: 5px 0 0 0; align-items: flex-end;">
                    <div style="flex: 1;">
                        <label style="font-size: 9px; color: #94a3b8; display: block; margin-bottom: 2px;">Сдаю (остаток: ${remainDisplay})</label>
                        <input type="number" id="quick-qty-${task.task_id}" data-remain="${remain}" value="${remainDisplay}" min="0" step="any" required style="width: 100%; padding: 5px; border-radius: 4px; background: #0f172a; color: #fff; border: 1px solid #475569; font-size: 13px; text-align: center; box-sizing: border-box;" title="Можно ввести больше, если материал физически неделим — остаток уйдёт на склад цеха.">
                    </div>
                    <button type="button" class="btn btn-success" style="padding: 5px 12px; font-size: 12px; font-weight: bold;" onclick="submitTaskQuick('${escapeHtml(order.project_folder)}', '${escapeHtml(order.order_id)}', '${escapeHtml(task.task_id)}')">Сдать</button>
                </div>`;
        }

        tasksHtml += `
            <div class="task-card" data-card-task-id="${escapeHtml(task.task_id)}" style="background: ${statusColor}; padding: 15px; border-radius: 8px; border: 1px solid ${borderColor}; position: relative; display: flex; flex-direction: column; justify-content: space-between; min-height: 180px;">
                <div style="position: absolute; top: 10px; right: 10px;">
                    <button onclick="openTaskModal(event, '${escapeHtml(order.project_folder)}', '${escapeHtml(order.order_id)}', '${escapeHtml(task.task_id)}', ${parseFloat(task.qty_to_produce)}, ${parseFloat(qtyProduced)})" style="background: none; border: none; color: #a1a1aa; cursor: pointer; font-size: 1.3rem; padding: 0 5px; line-height: 1;">⚙️</button>
                </div>
                <div>
                    <div style="display: flex; justify-content: space-between; gap: 20px; padding-right: 15px; margin-bottom: 8px;">
                        <strong style="color: #38bdf8; font-size: 13px;">[${escapeHtml(workshopDisplayName)}]</strong>
                        <span class="task-status-badge" style="font-size: 10px; text-transform: uppercase; font-weight: bold; color: #cbd5e1;">${statusText}</span>
                    </div>
                    <div style="font-weight: bold; font-size: 15px; color: #f3f4f6; border-bottom: 1px dashed #3f3f46; padding-bottom: 6px; margin-bottom: 8px;">🛠️ ${escapeHtml(itemName)}</div>
                    <div style="font-size: 13px; color: #cbd5e1;"><strong>Операция:</strong> ${escapeHtml(task.operation)}</div>
                    <div style="font-size: 12px; color: #fbbf24; margin-top: 4px;"><strong>⏱ Норма:</strong> ${execTime} мин</div>
                </div>
                <div class="task-progress-block" style="margin-top: 15px; background: rgba(0,0,0,0.3); padding: 10px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.05);">
                    <div style="font-size: 12px; color: #cbd5e1; display: flex; justify-content: space-between; margin-bottom: 5px;">
                        <span>План: <strong>${task.qty_to_produce} шт.</strong></span>
                        <span>Сдано: <strong class="produced-qty-text" style="color: #4ade80;">${qtyProduced} шт.</strong></span>
                    </div>
                    <div class="quick-action-container">${quickAction}</div>
                </div>
            </div>`;
    });

    return `
        <div class="order-card" data-order-id="${escapeHtml(order.order_id)}" data-project-folder="${escapeHtml(order.project_folder)}" style="border: 1px solid #27272a; background: #141417; padding: 20px; border-radius: 10px; margin-bottom: 25px; position: relative;">
            <div class="order-header-flex" style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 15px; border-bottom: 1px solid #27272a; padding-bottom: 10px; flex-wrap: wrap; gap: 10px;">
                <div>
                    <span style="font-size: 11px; background: #eab308; color: #000; padding: 2px 8px; border-radius: 4px; font-weight: bold; text-transform: uppercase; margin-right: 10px; vertical-align: middle;">📁 Проект: ${escapeHtml(order.project_folder)}</span>
                    <h4 style="display: inline-block; margin: 0; font-size: 1.1rem; vertical-align: middle;">Заказ: <span style="color: #4ade80;">${escapeHtml(order.order_id)}</span></h4>
                    ${deadlineBadge}
                </div>
                <div class="order-dropdown-wrapper">
                    <button type="button" class="btn-order-kebab" onclick="toggleOrderDropdown(event, '${escapeHtml(order.order_id)}')">⋮</button>
                    <div class="order-context-menu" id="dropdown-${escapeHtml(order.order_id)}">
                        <button type="button" onclick="editOrderTrigger('${escapeHtml(order.project_folder)}', '${escapeHtml(order.order_id)}')">✏️ Изменить</button>
                        <button type="button" onclick="completeOrderPlaceholder('${escapeHtml(order.project_folder)}', '${escapeHtml(order.order_id)}')">✅ Завершить</button>
                        <button type="button" class="menu-delete-btn" onclick="deleteOrderTopAjax('${escapeHtml(order.project_folder)}', '${escapeHtml(order.order_id)}')">🗑️ Удалить заказ</button>
                    </div>
                </div>
            </div>
            <p style="margin: 0 0 15px 0; font-size: 14px;"><strong>Целевой продукт:</strong> ${escapeHtml(order.product_name)} <span style="color: #ff9800; font-weight: bold; margin-left: 5px;">${order.target_qty} шт.</span></p>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 15px;">${tasksHtml}</div>
        </div>`;
}

function escapeHtml(string) {
    return String(string).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

function updateTaskDOM(orderId, taskId, newQty, status) {
    const orderCard = document.querySelector(`.order-card[data-order-id="${orderId}"]`);
    if (!orderCard) return;

    const taskCard = orderCard.querySelector(`.task-card[data-card-task-id="${taskId}"]`);
    if (!taskCard) return;

    const textNode = taskCard.querySelector('.produced-qty-text');
    if (textNode) textNode.innerText = newQty + ' шт.';

    const badge = taskCard.querySelector('.task-status-badge');
    const quickContainer = taskCard.querySelector('.quick-action-container');

    if (status === 'COMPLETED') {
        taskCard.style.background = '#1e1b4b';
        taskCard.style.borderColor = '#4338ca';
        if (badge) badge.innerText = 'Выполнено';
        if (quickContainer) quickContainer.innerHTML = '';
    } else if (status === 'READY') {
        taskCard.style.background = '#064e3b';
        taskCard.style.borderColor = '#059669';
        if (badge) badge.innerText = 'В работе';
    } else {
        taskCard.style.background = '#18181b';
        taskCard.style.borderColor = '#27272a';
        if (badge) badge.innerText = 'В очереди';
        if (quickContainer) quickContainer.innerHTML = '';
    }
}

function changeProjectFolderAjax(folderName) {
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'change_active_folder', folder: folderName })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            const productSelect = document.getElementById('product_id');
            const submitBtn = document.getElementById('btn-submit-order-el');
            productSelect.innerHTML = '';

            if (data.items && data.items.length > 0) {
                data.items.forEach(item => {
                    const opt = document.createElement('option');
                    opt.value = item.id;
                    opt.textContent = item.name;
                    productSelect.appendChild(opt);
                });
                submitBtn.disabled = false;
            } else {
                const opt = document.createElement('option');
                opt.value = "";
                opt.disabled = true;
                opt.selected = true;
                opt.textContent = 'В этой папке нет изделий "finished"';
                productSelect.appendChild(opt);
                submitBtn.disabled = true;
            }
        } else {
            alert('Ошибка смены папки: ' + data.error);
        }
    }).catch(e => console.error(e));
}

// Переписано под SPA: после создания перерисовываем глобальный граф
function submitNewOrderAjax() {
    const folder = document.getElementById('target_folder').value;
    const productId = document.getElementById('product_id').value;
    const qty = document.getElementById('quantity').value;
    const deadline = document.getElementById('deadline').value;

    if(!productId) {
        alert('Выберите готовое изделие!');
        return;
    }

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'create_order',
            folder: folder,
            product_id: productId,
            quantity: qty,
            deadline: deadline
        })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            loadGlobalOrders(); // Запрашиваем актуальный отсортированный массив
            document.getElementById('quantity').value = 10;
        } else {
            alert('Ошибка создания заказа: ' + (data.error || 'Неизвестная ошибка'));
        }
    }).catch(e => console.error("Ошибка при отправке заказа:", e));
}

function submitTaskQuick(folder, orderId, taskId) {
    const qtyInput = document.getElementById('quick-qty-' + taskId);
    const qtyGood = parseFloat(qtyInput.value);
    const qtyTaken = parseFloat(qtyInput.dataset.remain || qtyInput.max || 0);

    if (isNaN(qtyGood) || qtyGood < 0 || isNaN(qtyTaken) || qtyTaken <= 0) {
        alert('Укажите корректное количество.');
        return;
    }

    checkQtyMismatchAndSubmit({
        folder, orderId, taskId, qtyGood, qtyTaken,
        onNormalSubmit: (finalQtyGood) => performOrdersQuickSubmit(folder, orderId, taskId, finalQtyGood),
        refresh: () => { if (typeof pollGlobalOrders === 'function') pollGlobalOrders(); }
    });
}

function performOrdersQuickSubmit(folder, orderId, taskId, qty) {
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'complete_task', folder: folder, order_id: orderId, task_id: taskId, qty: qty })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            updateTaskDOM(orderId, taskId, data.updated_produced, data.status);
            refreshOrderChainStructure(folder, orderId);
        } else {
            alert('Ошибка: ' + data.error);
        }
    });
}

function saveTaskQtyAjax() {
    const qty = parseFloat(document.getElementById('modal-qty-input').value);
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'update_task_qty',
            folder: currentModalFolder,
            order_id: currentModalOrderId,
            task_id: currentModalTaskId,
            qty: qty
        })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            closeTaskModal();
            updateTaskDOM(currentModalOrderId, currentModalTaskId, qty, data.status || 'READY');
            refreshOrderChainStructure(currentModalFolder, currentModalOrderId);
        } else {
            alert('Ошибка изменения: ' + data.error);
        }
    });
}

function resetTaskStatusAjax() {
    if(!confirm('Вы уверены, что хотите сбросить прогресс операции?')) return;
    
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'reset_task',
            folder: currentModalFolder,
            order_id: currentModalOrderId,
            task_id: currentModalTaskId
        })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            closeTaskModal();
            updateTaskDOM(currentModalOrderId, currentModalTaskId, 0, 'READY');
            refreshOrderChainStructure(currentModalFolder, currentModalOrderId);
        } else {
            alert('Ошибка сброса: ' + data.error);
        }
    });
}

// Переписано под SPA: после удаления обновляем всю сетку
function deleteOrderTopAjax(folder, orderId) {
    if(!confirm('ВНИМАНИЕ! Вы действительно хотите безвозвратно УДАЛИТЬ весь заказ ' + orderId + ' из системы?')) return;
    
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'delete_order',
            folder: folder,
            order_id: orderId
        })
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            const targetCard = document.querySelector(`.order-card[data-order-id="${orderId}"]`);
            if (targetCard) {
                targetCard.style.transform = 'scale(0.95)';
                targetCard.style.opacity = '0';
                setTimeout(() => {
                    loadGlobalOrders();
                }, 300);
            }
        } else {
            alert('Ошибка при удалении заказа: ' + data.error);
        }
    });
}

function refreshOrderChainStructure(folder, orderId) {
    fetch(`api.php?get_order_status=1&folder=${encodeURIComponent(folder)}&order_id=${encodeURIComponent(orderId)}`)
    .then(res => res.json())
    .then(data => {
        if (data.success && data.order && data.order.tasks) {
            Object.keys(data.order.tasks).forEach(taskId => {
                const t = data.order.tasks[taskId];
                updateTaskDOM(orderId, taskId, t.qty_produced || 0, t.status);
                
                const taskCard = document.querySelector(`.order-card[data-order-id="${orderId}"] .task-card[data-card-task-id="${taskId}"]`);
                if(taskCard) {
                    const quickContainer = taskCard.querySelector('.quick-action-container');
                    if(quickContainer && t.status === 'READY' && !quickContainer.querySelector('input')) {
                        const rem = (t.available_qty !== undefined && t.available_qty !== null) ? t.available_qty : (t.qty_to_produce - (t.qty_produced || 0));
                        const remDisplay = Math.round(rem * 10000) / 10000;
                        quickContainer.innerHTML = `
                            <div style="display: flex; gap: 6px; margin: 5px 0 0 0; align-items: flex-end;">
                                <div style="flex: 1;">
                                    <label style="font-size: 9px; color: #94a3b8; display: block; margin-bottom: 2px;">Сдаю (остаток: ${remDisplay})</label>
                                    <input type="number" id="quick-qty-${taskId}" data-remain="${rem}" value="${remDisplay}" min="0" step="any" required style="width: 100%; padding: 5px; border-radius: 4px; background: #0f172a; color: #fff; border: 1px solid #475569; font-size: 13px; text-align: center; box-sizing: border-box;" title="Можно ввести больше, если материал физически неделим — остаток уйдёт на склад цеха.">
                                </div>
                                <button type="button" class="btn btn-success" style="padding: 5px 12px; font-size: 12px; font-weight: bold;" onclick="submitTaskQuick('${folder}', '${orderId}', '${taskId}')">Сдать</button>
                            </div>`;
                    }
                }
            });
        }
    }).catch(e => console.log("Фоновое обновление графа: ", e));
}

window.onclick = function(event) {
    const modal = document.getElementById('task-context-modal');
    if (event.target === modal) {
        closeTaskModal();
    }
}
</script>
