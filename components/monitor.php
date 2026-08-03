<?php
// components/monitor.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Защита прав доступа (доступно только админу)
$user_role = $_SESSION['user']['role'] ?? 'worker';
$user_name = $_SESSION['user']['name'] ?? '';
if ($user_role !== 'admin' && $user_name !== 'admin') {
    echo "<div style='padding: 20px; color: #f44336;'>Доступ запрещен. Требуются права администратора.</div>";
    exit;
}

$dbJsonDir = __DIR__ . '/../db_json';
$activeOrders = [];

// Сбор всех существующих заказов из изолированных папок проектов
if (is_dir($dbJsonDir)) {
    $dirs = scandir($dbJsonDir);
    foreach ($dirs as $dir) {
        if ($dir !== '.' && $dir !== '..' && is_dir($dbJsonDir . '/' . $dir)) {
            $ordersFile = $dbJsonDir . '/' . $dir . '/orders.json';
            if (file_exists($ordersFile)) {
                $orders = json_decode(file_get_contents($ordersFile), true) ?: [];
                foreach ($orders as $orderId => $order) {
                    $activeOrders[] = [
                        'order_id' => $orderId,
                        'product_name' => $order['product_name'] ?? $order['product_id'],
                        'target_qty' => $order['target_qty'],
                        'folder' => $dir,
                        'created_at' => $order['created_at'] ?? '',
                        'tasks' => $order['tasks'] ?? []
                    ];
                }
            }
        }
    }
}
?>

<style>
    .monitor-container {
        display: flex;
        height: 78vh;
        background: #141419;
        border: 1px solid #2a2a35;
        border-radius: 8px;
        overflow: hidden;
        color: #f5f5f5;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }

    /* Левая боковая панель информации */
    .monitor-sidebar {
        width: 320px;
        background: #0f0f13;
        border-right: 2px solid #2a2a35;
        display: flex;
        flex-direction: column;
        z-index: 15;
    }
    .sidebar-header {
        padding: 15px;
        background: #0b0b0e;
        border-bottom: 1px solid #2a2a35;
        font-weight: bold;
        font-size: 0.95rem;
        color: #ff9800;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }
    .sidebar-content {
        padding: 15px;
        overflow-y: auto;
        flex: 1;
    }
    .info-group {
        margin-bottom: 15px;
        border-bottom: 1px solid #1e1e26;
        padding-bottom: 10px;
    }
    .info-label {
        font-size: 0.75rem;
        color: #9e9eb0;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }
    .info-value {
        font-size: 0.9rem;
        color: #ffffff;
        margin-top: 4px;
        font-weight: 500;
    }
    .sidebar-placeholder {
        display: flex;
        height: 100%;
        align-items: center;
        justify-content: center;
        color: #6e6e80;
        font-size: 0.85rem;
        text-align: center;
        padding: 20px;
    }

    /* Основная область холста */
    .monitor-main-area {
        flex: 1;
        display: flex;
        flex-direction: column;
        position: relative;
    }
    
    .monitor-header {
        background: #0b0b0e;
        padding: 12px 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 2px solid #2a2a35;
        z-index: 10;
    }
    .monitor-header-left { display: flex; align-items: center; gap: 15px; width: 100%; }
    .monitor-header h3 { margin: 0; font-size: 1rem; color: #ff9800; white-space: nowrap; }
    
    .order-selector {
        background: #181822;
        border: 1px solid #3e3e4f;
        color: white;
        padding: 6px 12px;
        border-radius: 4px;
        font-size: 0.85rem;
        outline: none;
        width: 100%;
        max-width: 450px;
        cursor: pointer;
    }

    #m-viewport { flex: 1; position: relative; overflow: hidden; cursor: grab; background-image: radial-gradient(#22222c 1px, transparent 1px); background-size: 30px 30px; }
    #m-viewport:active { cursor: grabbing; }
    #m-workspace { position: absolute; overflow: visible; width: 5000px; height: 4000px; top: 0; left: 0; transform-origin: 0 0; }
    #m-svg-canvas { position: absolute; top: 0; left: 0; width: 10000px; height: 10000px; overflow: visible; pointer-events: none; z-index: 10; }

    #m-zoom-badge { position: absolute; bottom: 15px; right: 15px; background: rgba(0,0,0,0.8); padding: 5px 10px; border-radius: 15px; font-size: 0.8rem; border: 1px solid #444; z-index: 9; pointer-events: none; }

    /* Динамические блоки на холсте с поддержкой градиентного заполнения */
    .m-node { 
        position: absolute; 
        width: 190px; 
        background: #1e1e26; 
        border: 2px solid #3e3e4f; 
        border-radius: 6px; 
        padding: 10px; 
        cursor: pointer; 
        z-index: 10; 
        box-shadow: 0 4px 10px rgba(0,0,0,0.4);
        transition: border-color 0.15s, box-shadow 0.15s;
    }
    .m-node:hover { border-color: #ff9800; }
    .m-node.active-selected {
        border-color: #ff9800 !important;
        box-shadow: 0 0 12px rgba(255, 152, 0, 0.6);
    }
    
    .m-node-title {
        font-weight: bold;
        font-size: 0.75rem;
        color: #9e9eb0;
        text-align: center;
        word-break: break-all;
    }
    .m-node-name {
        font-weight: bold;
        font-size: 0.85rem;
        color: #fff;
        text-align: center;
        margin-top: 2px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .m-node-progress-text {
        font-size: 0.7rem;
        color: #8a8a9a;
        text-align: center;
        margin-top: 6px;
        background: rgba(0,0,0,0.3);
        padding: 2px;
        border-radius: 3px;
    }

    /* Статусные бейджи для боковой панели */
    .m-badge { display: inline-block; padding: 2px 6px; border-radius: 4px; font-size: 0.75rem; font-weight: bold; }
    .m-badge.waiting { background: #27272a; color: #a1a1aa; }
    .m-badge.ready { background: #1e3a8a; color: #60a5fa; }
    .m-badge.progressing { background: #7c2d12; color: #fb923c; }
    .m-badge.completed { background: #064e3b; color: #34d399; }
/* Адаптация для мобильных устройств (Монитор) */
@media (max-width: 768px) {
    .monitor-container {
        flex-direction: column;
        height: 90vh; /* Увеличиваем высоту на телефоне */
    }
    .monitor-sidebar {
        width: 100%;
        border-right: none;
        border-top: 2px solid #2a2a35;
        order: 2; /* Опускаем панель свойств вниз */
        flex: 0 0 40%; /* Панель занимает 40% экрана */
    }
    .monitor-main-area {
        order: 1; /* Холст поднимаем наверх */
        flex: 0 0 60%; /* Холст занимает 60% экрана */
    }
    .monitor-header {
        flex-direction: column;
        align-items: stretch;
        gap: 10px;
        padding: 10px;
    }
    .monitor-header-left {
        flex-direction: column;
        align-items: stretch;
        gap: 10px;
    }
    .order-selector {
        max-width: 100%;
    }
}
</style>

<div class="monitor-container">
    <!-- Левая панель свойств выбранного блока (Только чтение) -->
    <div class="monitor-sidebar">
        <div class="sidebar-header">
            <span>📊 Информация о шаге</span>
            <span id="m-sidebar-close-btn" style="cursor: pointer; display: none; color: #f44336;" onclick="deselectAllMonitorNodes()">✕</span>
        </div>
        <div class="sidebar-content" id="m-sidebar-content">
            <div class="sidebar-placeholder">
                Выберите блок на схеме активного заказа, чтобы просмотреть текущий статус и ход выполнения
            </div>
        </div>
    </div>

    <!-- Основная область интерактивного графа -->
    <div class="monitor-main-area">
        <div class="monitor-header">
            <div class="monitor-header-left">
                <h3>🖥️ Монитор производства:</h3>
                <select class="order-selector" id="order-monitor-select" onchange="loadOrderStructure(this.value)">
                    <option value="" disabled selected>-- Выберите активный производственный заказ --</option>
                    <?php foreach ($activeOrders as $ord): ?>
                        <option value="<?php echo htmlspecialchars($ord['order_id']); ?>" data-folder="<?php echo htmlspecialchars($ord['folder']); ?>">
                            <?php echo htmlspecialchars($ord['order_id'] . " — [" . $ord['product_name'] . " x " . $ord['target_qty'] . " шт.] (" . $ord['folder'] . ")"); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div id="m-viewport">
            <div id="m-workspace">
                <svg id="m-svg-canvas">
                    <defs>
                        <marker id="m-arrow" viewBox="0 0 10 10" refX="6" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
                            <path d="M 0 1 L 10 5 L 0 9 z" fill="#52525b" />
                        </marker>
                    </defs>
                </svg>
            </div>
        </div>

        <div id="m-zoom-badge">Масштаб: 100%</div>
    </div>
</div>

<script>
(function() {
    const viewport = document.getElementById('m-viewport');
    const workspace = document.getElementById('m-workspace');
    const svgCanvas = document.getElementById('m-svg-canvas');
    const zoomBadge = document.getElementById('m-zoom-badge');
    const sidebarContent = document.getElementById('m-sidebar-content');
    const sidebarCloseBtn = document.getElementById('m-sidebar-close-btn');

    // База заказов и связей
    const activeOrdersRegistry = <?php echo json_encode($activeOrders); ?>;
    let currentOrderTasks = {};
    let currentConnections = [];
    let selectedNodeId = null;

    let scale = 1.0;
    let panX = 0, panY = 0;
    let isPanning = false;
    let startX, startY;

    // ==========================================
    // НАВИГАЦИЯ НА ХОЛСТЕ (ZOOM & PAN)
    // ==========================================
    viewport.addEventListener('wheel', (e) => {
        e.preventDefault();
        const zoomSpeed = 0.08;
        const rect = viewport.getBoundingClientRect();
        const mouseX = e.clientX - rect.left;
        const mouseY = e.clientY - rect.top;
        const canvasX = (mouseX - panX) / scale;
        const canvasY = (mouseY - panY) / scale;

        if (e.deltaY < 0) scale = Math.min(scale + zoomSpeed, 2.5);
        else scale = Math.max(scale - zoomSpeed, 0.2);

        panX = mouseX - canvasX * scale;
        panY = mouseY - canvasY * scale;
        updateTransform();
    });

    viewport.addEventListener('mousedown', (e) => {
        if (e.target === viewport || e.target === workspace || e.target === svgCanvas) {
            isPanning = true;
            startX = e.clientX - panX;
            startY = e.clientY - panY;
            deselectAllMonitorNodes();
        }
    });

    window.addEventListener('mousemove', (e) => {
        if (!isPanning) return;
        panX = e.clientX - startX;
        panY = e.clientY - startY;
        updateTransform();
    });

    window.addEventListener('mouseup', () => { isPanning = false; });

    function updateTransform() {
        workspace.style.transform = `translate(${panX}px, ${panY}px) scale(${scale})`;
        zoomBadge.textContent = `Масштаб: ${Math.round(scale * 100)}%`;
    }

    // ==========================================
    // ЛОГИКА ОТРИСОВКИ СТРУКТУРЫ И ЦВЕТОВЫХ СТАТУСОВ
    // ==========================================
    window.loadOrderStructure = function(orderId) {
        if (!orderId) return;
        
        const orderData = activeOrdersRegistry.find(o => o.order_id === orderId);
        if (!orderData) return;

        const selectEl = document.getElementById('order-monitor-select');
        const folder = selectEl.options[selectEl.selectedIndex].getAttribute('data-folder');

        // Запрашиваем layout.json структуры через встроенный API конструктора
        fetch(`?action=get_structure&folder=${encodeURIComponent(folder)}`)
        .then(res => res.json())
        .then(structure => {
            // Очищаем старые элементы
            document.querySelectorAll('.m-node').forEach(n => n.remove());
            currentConnections = [];
            deselectAllMonitorNodes();

            currentOrderTasks = orderData.tasks;
            const layout = structure.layout || {};
            const routings = structure.routings || [];

            // Отрисовка блоков
            Object.keys(currentOrderTasks).forEach(taskId => {
                const task = currentOrderTasks[taskId];
                const itemId = task.output_item_id;
                
                // Извлекаем координаты из раскладки конструктора
                const coords = layout[itemId] || { x: 150, y: 150 };

                // Расчет прогресса для заполнения цветом
                const produced = parseFloat(task.qty_produced) || 0;
                const total = parseFloat(task.qty_to_produce) || 1;
                let pct = Math.min(Math.round((produced / total) * 100), 100);

                // Определение стилей цвета блока на основе требований
                let backgroundStyle = '#1e1e26'; // По умолчанию темный (WAITING / READY без прогресса)
                let borderStyle = '#3e3e4f';

                if (task.status === 'COMPLETED') {
                    backgroundStyle = '#4caf50'; // Выполненный блок зеленого цвета
                    borderStyle = '#4caf50';
                } else if (produced > 0 && produced < total) {
                    // В процессе: динамически заполняется оранжевым горизонтально, слева направо
                    backgroundStyle = `linear-gradient(to right, #ff9800 ${pct}%, #1e1e26 ${pct}%)`;
                    borderStyle = '#ff9800';
                } else if (task.status === 'READY') {
                    borderStyle = '#2196f3'; // Подсветим границу готового к сдаче, но еще не начатого блока
                }

                const node = document.createElement('div');
                node.className = 'm-node';
                node.id = `m-node-${taskId}`;
                node.style.left = `${coords.x}px`;
                node.style.top = `${coords.y}px`;
                node.style.background = backgroundStyle;
                node.style.borderColor = borderStyle;

                const execTime = parseFloat(task.execution_time) || 0;
                node.innerHTML = `
                    <div class="m-node-title">${itemId}</div>
                    <div class="m-node-name">${task.output_item_name}</div>
                    <div class="m-node-progress-text">${produced} / ${total} шт. (${pct}%)</div>
                    <div class="m-node-progress-text" style="color:#fbbf24; margin-top: 2px;">⏱ ${execTime} мин</div>
                `;

                node.addEventListener('click', (e) => {
                    e.stopPropagation();
                    selectMonitorNode(taskId);
                });

                workspace.appendChild(node);
            });

            // Формируем связи на основе depends_on графа задач
            Object.keys(currentOrderTasks).forEach(taskId => {
                const task = currentOrderTasks[taskId];
                if (task.depends_on && Array.isArray(task.depends_on)) {
                    task.depends_on.forEach(depTaskId => {
                        currentConnections.push({ from: depTaskId, to: taskId });
                    });
                }
            });

            drawMonitorConnections();
            
            // Центрируем камеру на стартовые координаты схемы
            scale = 1.0; panX = 30; panY = 30;
            updateTransform();
        })
        .catch(err => alert('Ошибка при загрузке карты мониторинга: ' + err));
    };

    window.drawMonitorConnections = function() {
        const paths = svgCanvas.querySelectorAll('path');
        paths.forEach(p => p.remove());

        currentConnections.forEach(conn => {
            const fromEl = document.getElementById(`m-node-${conn.from}`);
            const toEl = document.getElementById(`m-node-${conn.to}`);
            if (!fromEl || !toEl) return;

            const fromX = fromEl.offsetLeft + fromEl.offsetWidth;
            const fromY = fromEl.offsetTop + (fromEl.offsetHeight / 2);
            const toX = toEl.offsetLeft;
            const toY = toEl.offsetTop + (toEl.offsetHeight / 2);

            const dx = toX - fromX;
            let controlDist = Math.min(Math.max(dx * 0.5, 40), 150);
            if (dx < 0) controlDist = Math.min(Math.max(Math.abs(dx) * 0.5, 80), 200);

            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', `M ${fromX} ${fromY} C ${fromX + controlDist} ${fromY}, ${toX - controlDist} ${toY}, ${toX} ${toY}`);
            
            // Если предыдущий блок выполнен, подсветим стрелочку зеленым, иначе нейтральным серым
            const sourceTask = currentOrderTasks[conn.from];
            const strokeColor = (sourceTask && sourceTask.status === 'COMPLETED') ? '#4caf50' : '#52525b';

            path.setAttribute('stroke', strokeColor);
            path.setAttribute('stroke-width', '2.5');
            path.setAttribute('fill', 'none');
            path.setAttribute('marker-end', 'url(#m-arrow)');
            
            svgCanvas.appendChild(path);
        });
    };

    // ==========================================
    // ИНФОРМАЦИОННАЯ СТРАНИЦА БЛОКА (БОКОВАЯ ПАНЕЛЬ)
    // ==========================================
    window.selectMonitorNode = function(taskId) {
        deselectAllMonitorNodes();
        selectedNodeId = taskId;

        const nodeEl = document.getElementById(`m-node-${taskId}`);
        if (nodeEl) nodeEl.classList.add('active-selected');

        sidebarCloseBtn.style.display = 'block';
        renderMonitorSidebar(taskId);
    };

    window.deselectAllMonitorNodes = function() {
        document.querySelectorAll('.m-node').forEach(n => n.classList.remove('active-selected'));
        selectedNodeId = null;
        sidebarCloseBtn.style.display = 'none';
        sidebarContent.innerHTML = `
            <div class="sidebar-placeholder">
                Выберите блок на схеме активного заказа, чтобы просмотреть текущий статус и ход выполнения
            </div>
        `;
    };

    function renderMonitorSidebar(taskId) {
        const task = currentOrderTasks[taskId];
        if (!task) return;

        let statusBadge = '';
        const produced = parseFloat(task.qty_produced) || 0;
        const total = parseFloat(task.qty_to_produce) || 1;

        if (task.status === 'COMPLETED') {
            statusBadge = '<span class="m-badge completed">ВЫПОЛНЕНО</span>';
        } else if (produced > 0) {
            statusBadge = '<span class="m-badge progressing">В ПРОЦЕССЕ</span>';
        } else if (task.status === 'READY') {
            statusBadge = '<span class="m-badge ready">ГОТОВО К РАБОТЕ</span>';
        } else {
            statusBadge = '<span class="m-badge waiting">ОЖИДАНИЕ</span>';
        }

        // Рендерим состав входящих ресурсов
        let inputsHtml = '';
        if (task.inputs && task.inputs.length > 0) {
            inputsHtml = '<h4 style="color:#ff9800; font-size:0.85rem; margin-top:20px; border-top:1px solid #2d2d3d; padding-top:15px;">📋 Потребляемые материалы:</h4>';
            task.inputs.forEach(input => {
                inputsHtml += `
                    <div style="background: #181822; padding: 8px; border-radius: 4px; margin-top: 5px; font-size: 0.8rem;">
                        <div style="color: #9e9eb0;">${input.item_id}</div>
                        <div style="font-weight: bold; margin-top: 2px;">${input.name}</div>
                        <div style="color: #4ade80; margin-top: 2px; font-size: 0.75rem;">Необходимо: ${parseFloat(input.total_qty).toFixed(2)} шт.</div>
                    </div>
                `;
            });
        }

        sidebarContent.innerHTML = `
            <div class="info-group">
                <div class="info-label">ID Операции графа</div>
                <div class="info-value" style="font-family: monospace; color:#ff9800;">${task.task_id}</div>
            </div>

            <div class="info-group">
                <div class="info-label">Цех-исполнитель</div>
                <div class="info-value">🏭 Цех № ${task.workshop}</div>
            </div>

            <div class="info-group">
                <div class="info-label">Выполняемая операция</div>
                <div class="info-value" style="color: #4caf50;">${task.operation}</div>
            </div>

            <div class="info-group">
                <div class="info-label">Норма времени</div>
                <div class="info-value" style="color: #fbbf24;">⏱ ${(parseFloat(task.execution_time) || 0)} мин</div>
            </div>

            <div class="info-group">
                <div class="info-label">Выходной компонент</div>
                <div class="info-value"><strong>[${task.output_item_id}]</strong> ${task.output_item_name}</div>
            </div>

            <div class="info-group">
                <div class="info-label">Текущий статус</div>
                <div class="info-value" style="margin-top: 6px;">${statusBadge}</div>
            </div>

            <div class="info-group" style="background: rgba(0,0,0,0.2); padding: 10px; border-radius: 6px;">
                <div class="info-label">Прогресс выполнения</div>
                <div class="info-value" style="font-size: 1.1rem; color: #fb923c;">
                    ${produced} <span style="color:#6e6e80; font-size:0.85rem;">/ ${total} шт.</span>
                </div>
                <div style="width: 100%; background: #27272a; height: 6px; border-radius: 3px; margin-top: 8px; overflow: hidden;">
                    <div style="background: #ff9800; width: ${(produced/total)*100}%; height: 100%;"></div>
                </div>
            </div>

            ${inputsHtml}
        `;
    }
})();
// ==========================================
// ОБНОВЛЕННЫЙ МОДУЛЬ СОВМЕСТИМОСТИ СО СМАРТФОНАМИ
// Поддержка касаний (перетаскивание) и щипка (масштабирование)
// ==========================================
function enableTouchConversion(elementId) {
    const el = document.getElementById(elementId);
    if (!el) return;
    
    let initialPinchDistance = null;

    const touch2Mouse = (e) => {
        // 1. ЕСЛИ ДВА ПАЛЬЦА - ОБРАБАТЫВАЕМ КАК МАСШТАБИРОВАНИЕ (КОЛЕСИКО МЫШИ)
        if (e.touches && e.touches.length === 2) {
            if (e.cancelable) e.preventDefault(); // Блокируем стандартный зум браузера
            
            const touch1 = e.touches[0];
            const touch2 = e.touches[1];
            
            // Вычисляем расстояние между двумя пальцами
            const currentDistance = Math.hypot(
                touch1.clientX - touch2.clientX,
                touch1.clientY - touch2.clientY
            );

            if (e.type === 'touchstart') {
                initialPinchDistance = currentDistance;
            } else if (e.type === 'touchmove') {
                if (initialPinchDistance) {
                    // Разница расстояний: если пальцы сдвигаются - отдаляем, раздвигаются - приближаем
                    const delta = initialPinchDistance - currentDistance;
                    
                    // Центр между двумя пальцами (чтобы зум происходил туда, где держим пальцы)
                    const centerX = (touch1.clientX + touch2.clientX) / 2;
                    const centerY = (touch1.clientY + touch2.clientY) / 2;
                    
                    // Генерируем фейковое событие колесика мыши
                    const wheelEvent = new WheelEvent('wheel', {
                        bubbles: true,
                        cancelable: true,
                        clientX: centerX,
                        clientY: centerY,
                        deltaY: delta * 2 // умножаем на 2 для скорости (можно изменить чувствительность)
                    });
                    
                    e.target.dispatchEvent(wheelEvent);
                    
                    // Обновляем дистанцию для следующего шага свайпа
                    initialPinchDistance = currentDistance; 
                }
            }
            return; // Прерываемся, чтобы это не считалось перетаскиванием
        }

        // Сброс, если пальцев больше не 2
        if (e.touches && e.touches.length < 2) {
            initialPinchDistance = null;
        }

        // 2. ЕСЛИ ОДИН ПАЛЕЦ - СТАНДАРТНОЕ ПЕРЕТАСКИВАНИЕ (ИМИТАЦИЯ КЛИКОВ МЫШИ)
        if (e.touches && e.touches.length === 1 || e.type === 'touchend' || e.type === 'touchcancel') {
            const touch = e.changedTouches[0];
            const type = e.type === 'touchstart' ? 'mousedown' : 
                         e.type === 'touchmove' ? 'mousemove' : 'mouseup';
            
            const mouseEvent = new MouseEvent(type, {
                bubbles: true, cancelable: true,
                clientX: touch.clientX, clientY: touch.clientY
            });
            
            touch.target.dispatchEvent(mouseEvent);
            if (e.cancelable) e.preventDefault(); 
        }
    };

    // Добавляем слушатели событий
    el.addEventListener('touchstart', touch2Mouse, {passive: false});
    el.addEventListener('touchmove', touch2Mouse, {passive: false});
    el.addEventListener('touchend', touch2Mouse, {passive: false});
    el.addEventListener('touchcancel', touch2Mouse, {passive: false});
}

// Запускаем
enableTouchConversion('m-viewport'); // Для файла monitor.php
</script>
