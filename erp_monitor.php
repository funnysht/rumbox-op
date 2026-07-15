<?php
/**
 * ERP Монитор Производства v2.0 (Парсинг реального orders.json)
 */

$storageDir = __DIR__ . '/db_json';
$itemsFile = $storageDir . '/items.json';
$routingsFile = $storageDir . '/routings.json';
$ordersFile = $storageDir . '/orders.json';

// Функция безопасного чтения JSON
function load_erp_json($file) {
    if (!file_exists($file)) return [];
    $content = file_get_contents($file);
    return json_decode($content, true) ?: [];
}

// Получаем реальные данные
$items = load_erp_json($itemsFile);
$routings = load_erp_json($routingsFile);
$orders = load_erp_json($ordersFile);

// Обработка AJAX-запроса на получение статусов по реальному заказу
if (isset($_GET['action']) && $_GET['action'] === 'get_order_status' && isset($_GET['order_id'])) {
    header('Content-Type: application/json');
    $orderId = $_GET['order_id'];
    
    if (!isset($orders[$orderId])) {
        echo json_encode(['status' => 'error', 'message' => 'Заказ не найден']);
        exit;
    }

    $order = $orders[$orderId];
    $tasks = isset($order['tasks']) ? $order['tasks'] : []; //[cite: 16]
    $calculatedStatuses = [];

    // 1. Сначала рассчитываем статусы для производимых позиций (semi и finished)
    foreach ($items as $itemId => $item) {
        if ($item['type'] !== 'raw') {
            // Ищем задачу, выпускающую этот элемент
            $taskForItem = null;
            foreach ($tasks as $task) { //[cite: 16]
                if ($task['output_item_id'] === $itemId) { //[cite: 16]
                    $taskForItem = $task;
                    break;
                }
            }

            if ($taskForItem) {
                $status = $taskForItem['status']; //[cite: 16]
                if ($status === 'COMPLETED') { //[cite: 16]
                    $calculatedStatuses[$itemId] = 'completed';
                } elseif ($status === 'READY') { //[cite: 16]
                    $calculatedStatuses[$itemId] = 'in_progress';
                } else {
                    $calculatedStatuses[$itemId] = 'pending';
                }
            } else {
                $calculatedStatuses[$itemId] = 'pending';
            }
        }
    }

    // 2. Рассчитываем статусы для сырья (raw) на основе задач, где оно используется на входе
    foreach ($items as $itemId => $item) {
        if ($item['type'] === 'raw') {
            $isUsedAndReady = false;
            $hasAnyTask = false;

            foreach ($tasks as $task) { //[cite: 16]
                foreach ($task['inputs'] as $input) { //[cite: 16]
                    if ($input['item_id'] === $itemId) { //[cite: 16]
                        $hasAnyTask = true;
                        // Если задача уже в работе или выполнена, значит сырье точно было выдано со склада
                        if (in_array($task['status'], ['READY', 'COMPLETED'])) { //[cite: 16]
                            $isUsedAndReady = true;
                        }
                    }
                }
            }

            if ($hasAnyTask && $isUsedAndReady) {
                $calculatedStatuses[$itemId] = 'completed';
            } elseif ($hasAnyTask) {
                $calculatedStatuses[$itemId] = 'in_progress';
            } else {
                $calculatedStatuses[$itemId] = 'pending';
            }
        }
    }

    echo json_encode(['status' => 'success', 'statuses' => $calculatedStatuses]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>ERP Монитор Стадий Производства</title>
    <style>
        * { box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { margin: 0; background: #141419; color: #f5f5f5; display: flex; flex-direction: column; height: 100vh; overflow: hidden; }
        
        /* Панель управления */
        header { background: #0b0b0e; padding: 15px 20px; display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #2a2a35; z-index: 100; }
        header h1 { margin: 0; font-size: 1.1rem; color: #00bcd4; display: flex; align-items: center; gap: 8px; }
        .controls { display: flex; gap: 15px; align-items: center; }
        
        select { background: #111115; border: 1px solid #3e3e4f; color: white; padding: 8px 12px; border-radius: 4px; font-size: 0.9rem; outline: none; cursor: pointer; }
        
        /* Легенда */
        .legend { display: flex; gap: 15px; font-size: 0.8rem; background: #1e1e26; padding: 6px 12px; border-radius: 6px; border: 1px solid #2a2a35; }
        .legend-item { display: flex; align-items: center; gap: 6px; }
        .dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }
        .dot.pending { background: #3e3e4f; }
        .dot.in-progress { background: #ffd54f; box-shadow: 0 0 8px #ffd54f; animation: pulse 1.5s infinite; }
        .dot.completed { background: #4caf50; box-shadow: 0 0 8px #4caf50; }

        @keyframes pulse {
            0% { opacity: 0.6; }
            50% { opacity: 1; }
            100% { opacity: 0.6; }
        }

        /* Контейнер холста */
        #viewport {
            flex: 1;
            position: relative;
            overflow: hidden;
            cursor: grab;
            background-image: radial-gradient(#22222c 1px, transparent 1px);
            background-size: 30px 30px;
        }
        #viewport:active { cursor: grabbing; }
        #workspace { position: absolute; width: 5000px; height: 4000px; top: 0; left: 0; transform-origin: 0 0; }
        #svg-canvas { position: absolute; top: 0; left: 0; width: 100%; height: 100%; pointer-events: none; z-index: 1; }

        #zoom-badge {
            position: absolute;
            bottom: 20px;
            right: 20px;
            background: rgba(0,0,0,0.8);
            padding: 6px 12px;
            border-radius: 15px;
            font-size: 0.85rem;
            border: 1px solid #444;
            z-index: 99;
        }

        /* Стили интерактивных блоков-стадий */
        .node {
            position: absolute;
            width: 250px;
            background: #1e1e26;
            border: 2px solid #3e3e4f;
            border-radius: 8px;
            padding: 12px;
            z-index: 10;
            box-shadow: 0 4px 15px rgba(0,0,0,0.5);
            transition: border-color 0.3s, box-shadow 0.3s, background 0.3s;
        }
        
        /* Статусные состояния блоков */
        .node.state-pending {
            border-color: #3e3e4f;
            opacity: 0.6;
        }
        .node.state-in_progress {
            border-color: #ffd54f;
            box-shadow: 0 0 15px rgba(255, 213, 79, 0.3);
            background: #27251e;
            animation: pulse-border 2s infinite;
        }
        .node.state-completed {
            border-color: #4caf50;
            box-shadow: 0 0 15px rgba(76, 175, 80, 0.2);
            background: #172219;
        }

        @keyframes pulse-border {
            0% { border-color: rgba(255, 213, 79, 0.4); }
            50% { border-color: rgba(255, 213, 79, 1); }
            100% { border-color: rgba(255, 213, 79, 0.4); }
        }
        
        .node-header { font-weight: bold; margin-bottom: 6px; border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 6px; display: flex; justify-content: space-between; font-size: 0.8rem; color: #9e9eb0; }
        .node-name { font-size: 0.9rem; font-weight: bold; margin-bottom: 4px; color: #fff; }
        .node-meta { font-size: 0.75rem; color: #a0a0b0; display: flex; flex-direction: column; gap: 2px; }
        .node-meta span b { color: #fff; }
        
        .badge {
            font-size: 0.65rem;
            padding: 2px 6px;
            border-radius: 3px;
            text-transform: uppercase;
            font-weight: bold;
        }
        .badge.raw { background: #3f51b5; color: #fff; }
        .badge.semi { background: #00bcd4; color: #fff; }
        .badge.finished { background: #e91e63; color: #fff; }
    </style>
</head>
<body>

    <header>
        <h1>🖥️ ERP Монитор прохождения технологического процесса</h1>
        <div class="controls">
            <div class="legend">
                <div class="legend-item"><span class="dot pending"></span> Ожидание</div>
                <div class="legend-item"><span class="dot in-progress"></span> В работе</div>
                <div class="legend-item"><span class="dot completed"></span> Завершено</div>
            </div>
            
            <select id="order-selector" onchange="loadOrderStatus()">
                <option value="">-- Выберите заказ для мониторинга --</option>
                <?php foreach ($orders as $id => $order): ?>
                    <option value="<?php echo htmlspecialchars($id); ?>">
                        <?php echo htmlspecialchars($id . ': ' . $order['product_name'] . ' (' . $order['target_qty'] . ' шт)'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    </header>

    <div id="viewport">
        <div id="workspace">
            <svg id="svg-canvas">
                <defs>
                    <marker id="arrow" viewBox="0 0 10 10" refX="6" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
                        <path d="M 0 1 L 10 5 L 0 9 z" fill="#555" />
                    </marker>
                </defs>
            </svg>
        </div>
    </div>

    <div id="zoom-badge">Масштаб: 100%</div>

    <script>
        const viewport = document.getElementById('viewport');
        const workspace = document.getElementById('workspace');
        const svgCanvas = document.getElementById('svg-canvas');
        const zoomBadge = document.getElementById('zoom-badge');

        const erpItems = <?php echo json_encode(array_values($items)); ?>;
        const erpRoutings = <?php echo json_encode(array_values($routings)); ?>;

        let scale = 1.0;
        let panX = 100;
        let panY = 50;
        let isPanning = false;
        let startX, startY;

        window.onload = () => {
            renderProcessGraph();
            loadOrderStatus();
            updateTransform();
        };

        // ==========================================
        // ЛОГИКА КАМЕРЫ (ZOOM & PAN)
        // ==========================================
        viewport.addEventListener('wheel', (e) => {
            e.preventDefault();
            const zoomSpeed = 0.08;
            const rect = viewport.getBoundingClientRect();
            const mouseX = e.clientX - rect.left;
            const mouseY = e.clientY - rect.top;

            const canvasX = (mouseX - panX) / scale;
            const canvasY = (mouseY - panY) / scale;

            if (e.deltaY < 0) {
                scale = Math.min(scale + zoomSpeed, 2.0);
            } else {
                scale = Math.max(scale - zoomSpeed, 0.4);
            }

            panX = mouseX - canvasX * scale;
            panY = mouseY - canvasY * scale;
            updateTransform();
        });

        viewport.addEventListener('mousedown', (e) => {
            if (e.target === viewport || e.target === workspace || e.target === svgCanvas) {
                isPanning = true;
                startX = e.clientX - panX;
                startY = e.clientY - panY;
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
        // ОТРИСОВКА СХЕМЫ ПРОЦЕССА
        // ==========================================
        function renderProcessGraph() {
            workspace.querySelectorAll('.node').forEach(n => n.remove());
            
            const coords = {
                'raw_penoplast_1': {x: 100, y: 50},
                'laser_penopl1': {x: 450, y: 50},
                'assembly_penopl1': {x: 800, y: 50},

                'raw_penoplast_2': {x: 100, y: 240},
                'laser_penopl2': {x: 450, y: 240},
                'assembly_penopl2': {x: 800, y: 240},

                'raw_penoplast_3': {x: 100, y: 430},
                'laser_penopl3': {x: 450, y: 430},
                'assembly_penopl3': {x: 800, y: 430},

                'raw_carton_3mm': {x: 100, y: 620},
                'laser_handle': {x: 450, y: 620},
                'assembly_handle': {x: 800, y: 620},

                'raw_pirate_box': {x: 100, y: 810},
                'assembly_pirate_box': {x: 800, y: 810},

                'transport_package': {x: 1150, y: 430}
            };

            erpItems.forEach(item => {
                const node = document.createElement('div');
                node.className = 'node state-pending';
                node.id = item.id;
                
                const pos = coords[item.id] || {x: 400, y: 300};
                node.style.left = `${pos.x}px`;
                node.style.top = `${pos.y}px`;

                const route = erpRoutings.find(r => r.product_id === item.id);
                const workshopName = route ? route.workshop : 'Склад';
                const operationName = route ? route.operation : 'Хранение сырья';

                node.innerHTML = `
                    <div class="node-header">
                        <span>ID: ${item.id}</span>
                        <span class="badge ${item.type}">${item.type}</span>
                    </div>
                    <div class="node-name">${item.name}</div>
                    <div class="node-meta">
                        <span>Цех: <b>${workshopName}</b></span>
                        <span>Операция: <b>${operationName}</b></span>
                    </div>
                `;
                workspace.appendChild(node);
            });

            drawRoutes();
        }

        function drawRoutes() {
            const paths = svgCanvas.querySelectorAll('path');
            paths.forEach(p => p.remove());

            erpRoutings.forEach(route => {
                const targetId = route.product_id;
                const toEl = document.getElementById(targetId);
                if (!toEl) return;

                route.input_items.forEach(input => {
                    const sourceId = input.item_id;
                    const fromEl = document.getElementById(sourceId);
                    if (!fromEl) return;

                    const fromX = fromEl.offsetLeft + fromEl.offsetWidth;
                    const fromY = fromEl.offsetTop + (fromEl.offsetHeight / 2);

                    const toX = toEl.offsetLeft;
                    const toY = toEl.offsetTop + (toEl.offsetHeight / 2);

                    const controlDist = Math.abs(toX - fromX) * 0.5;
                    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                    
                    path.setAttribute('d', `M ${fromX} ${fromY} C ${fromX + controlDist} ${fromY}, ${toX - controlDist} ${toY}, ${toX} ${toY}`);
                    path.setAttribute('stroke', '#3e3e4f');
                    path.setAttribute('stroke-width', '2');
                    path.setAttribute('fill', 'none');
                    path.setAttribute('marker-end', 'url(#arrow)');
                    
                    path.dataset.from = sourceId;
                    path.dataset.to = targetId;

                    svgCanvas.appendChild(path);
                });
            });
        }

        // ==========================================
        // ИНТЕГРАЦИЯ ДАННЫХ И ПОЛУЧЕНИЕ СТАТУСА ЗАКАЗА
        // ==========================================
        function loadOrderStatus() {
            const orderId = document.getElementById('order-selector').value;
            if (!orderId) {
                document.querySelectorAll('.node').forEach(node => {
                    node.className = 'node state-pending';
                });
                return;
            }

            fetch(`?action=get_order_status&order_id=${orderId}`)
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'success') {
                        applyStatuses(data.statuses);
                    }
                })
                .catch(err => console.error("Ошибка обновления статусов:", err));
        }

        function applyStatuses(statuses) {
            // 1. Красим блоки в соответствии со статусом
            Object.keys(statuses).forEach(nodeId => {
                const node = document.getElementById(nodeId);
                if (!node) return;

                const status = statuses[nodeId]; // 'pending', 'in_progress', 'completed'
                node.className = `node state-${status}`;
            });

            // 2. Интерактивно подсвечиваем связи
            const paths = svgCanvas.querySelectorAll('path');
            paths.forEach(path => {
                const fromId = path.dataset.from;
                const toId = path.dataset.to;

                const fromStatus = statuses[fromId];
                const toStatus = statuses[toId];

                if (fromStatus === 'completed' && (toStatus === 'completed' || toStatus === 'in_progress')) {
                    path.setAttribute('stroke', '#4caf50');
                    path.setAttribute('stroke-width', '3');
                } else if (fromStatus === 'completed' && toStatus === 'pending') {
                    path.setAttribute('stroke', '#ffd54f');
                    path.setAttribute('stroke-width', '2');
                } else {
                    path.setAttribute('stroke', '#3e3e4f');
                    path.setAttribute('stroke-width', '2');
                }
            });
        }
    </script>
</body>
</html>
