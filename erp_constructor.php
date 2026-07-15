<?php
/**
 * ERP Конструктор Техкарт v3.0 (HTML5 + Zoom/Pan + AJAX-Импорт)
 */

$storageDir = __DIR__ . '/db_json';
$itemsFile = $storageDir . '/items.json';
$routingsFile = $storageDir . '/routings.json';

// Обработка AJAX-запроса на сохранение данных
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'save_structure') {
    header('Content-Type: application/json');
    
    $jsonData = file_get_contents('php://input');
    $data = json_decode($jsonData, true);

    if (!$data || !isset($data['items']) || !isset($data['routings'])) {
        echo json_encode(['status' => 'error', 'message' => 'Неверный формат данных']);
        exit;
    }

    try {
        if (!is_dir($storageDir)) {
            mkdir($storageDir, 0777, true);
        }

        // 1. Сохраняем номенклатуру (items.json)
        $itemsData = [];
        foreach ($data['items'] as $item) {
            $itemsData[$item['id']] = [
                'id' => $item['id'],
                'name' => $item['name'],
                'type' => $item['type'],
                'updated_at' => date('Y-m-d H:i:s')
            ];
        }
        file_put_contents($itemsFile, json_encode($itemsData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // 2. Сохраняем технологические карты (routings.json)
        $routingsData = [];
        foreach ($data['routings'] as $route) {
            $routingsData[$route['product_id']] = [
                'product_id' => $route['product_id'],
                'workshop' => $route['workshop'],
                'operation' => $route['operation'],
                'output_ratio' => (float)$route['output_ratio'],
                'input_items' => array_map(function($input) {
                    return [
                        'item_id' => $input['item_id'],
                        'qty_per_unit' => (float)$input['qty_per_unit']
                    ];
                }, $route['input_items'])
            ];
        }
        file_put_contents($routingsFile, json_encode($routingsData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        echo json_encode(['status' => 'success', 'message' => 'Структура успешно записана в файлы!']);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>ERP Конструктор Техкарт v3.0 (С выбором типа)</title>
    <style>
        * { box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { margin: 0; background: #141419; color: #f5f5f5; display: flex; flex-direction: column; height: 100vh; overflow: hidden; }
        
        /* Панель управления */
        header { background: #0b0b0e; padding: 15px 20px; display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #2a2a35; z-index: 100; }
        header h1 { margin: 0; font-size: 1.1rem; color: #4caf50; }
        .controls { display: flex; gap: 10px; align-items: center; }
        
        button { background: #4caf50; color: white; border: none; padding: 8px 16px; border-radius: 4px; cursor: pointer; font-weight: bold; transition: 0.2s; }
        button:hover { background: #45a049; }
        button.save-btn { background: #2196f3; }
        button.save-btn:hover { background: #1e88e5; }
        button.secondary { background: #22222a; border: 1px solid #444; }
        button.secondary:hover { background: #2e2e3a; }
        button.danger { background: #f44336; }
        button.danger:hover { background: #da190b; }

        /* Внешний контейнер-окно для холста */
        #viewport {
            flex: 1;
            position: relative;
            overflow: hidden;
            cursor: grab;
            background-image: radial-gradient(#22222c 1px, transparent 1px);
            background-size: 30px 30px;
        }
        #viewport:active { cursor: grabbing; }

        /* Бесконечный холст, который мы будем сдвигать и зумить */
        #workspace {
            position: absolute;
            width: 5000px;
            height: 4000px;
            top: 0;
            left: 0;
            transform-origin: 0 0; /* Масштабирование относительно левого верхнего угла */
        }
        
        /* SVG подложка */
        #svg-canvas {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            pointer-events: none;
            z-index: 1;
        }

        /* Индикатор масштаба */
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
            pointer-events: none;
        }

        /* Стили блоков */
        .node {
            position: absolute;
            width: 250px;
            background: #1e1e26;
            border: 2px solid #3e3e4f;
            border-radius: 8px;
            padding: 12px;
            cursor: move;
            z-index: 10;
            box-shadow: 0 4px 15px rgba(0,0,0,0.5);
        }
        .node:hover { border-color: #4caf50; }
        .node.selected { border-color: #2196f3; box-shadow: 0 4px 20px rgba(33, 150, 243, 0.4); }
        
        .node-header { font-weight: bold; margin-bottom: 8px; border-bottom: 1px solid #3e3e4f; padding-bottom: 6px; display: flex; justify-content: space-between; font-size: 0.85rem; color: #e0e0e0; }
        .node-body label { display: block; font-size: 0.7rem; color: #9e9eb0; margin-top: 8px; text-transform: uppercase; }
        .node-body input, .node-body select { width: 100%; background: #111115; border: 1px solid #3e3e4f; color: white; padding: 5px 8px; border-radius: 4px; font-size: 0.8rem; margin-top: 3px; outline: none; }
        
        /* Разъемы */
        .connector-dot {
            width: 14px;
            height: 14px;
            background: #4caf50;
            border-radius: 50%;
            position: absolute;
            right: -7px;
            top: 50%;
            transform: translateY(-50%);
            cursor: pointer;
            border: 3px solid #141419;
            z-index: 11;
        }
        .connector-dot.input-dot { left: -7px; right: auto; background: #2196f3; }
        .connector-dot:hover { transform: translateY(-50%) scale(1.4); }
    </style>
</head>
<body>

    <header>
        <h1>🔨 ERP Конструктор технологических карт</h1>
        <div class="controls">
            <button onclick="loadDefaultTemplate()">📦 Загрузить структуру упаковки</button>
            <button onclick="addBlock()">➕ Добавить Блок</button>
            <button class="save-btn" onclick="saveToServer()">💾 Сохранить структуру</button>
            <button class="danger" onclick="clearWorkspace()">🧹 Очистить</button>
        </div>
    </header>

    <div id="viewport">
        <div id="workspace">
            <svg id="svg-canvas">
                <defs>
                    <marker id="arrow" viewBox="0 0 10 10" refX="6" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
                        <path d="M 0 1 L 10 5 L 0 9 z" fill="#4caf50" />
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

        let blockCount = 0;
        let connections = [];
        let activeConnectionSource = null;

        // Переменные зума и панорамирования холста
        let scale = 1.0;
        let panX = 0;
        let panY = 0;
        let isPanning = false;
        let startX, startY;

        // ==========================================
        // ЛОГИКА ZOOM & PAN (Камера)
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
                scale = Math.min(scale + zoomSpeed, 2.5);
            } else {
                scale = Math.max(scale - zoomSpeed, 0.2);
            }

            panX = mouseX - canvasX * scale;
            panY = mouseY - canvasY * scale;

            updateTransform();
        });

        viewport.addEventListener('mousedown', (e) => {
            if (e.target === viewport || e.target === workspace || e.target === svgCanvas || e.button === 1) {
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

        window.addEventListener('mouseup', () => {
            isPanning = false;
        });

        function updateTransform() {
            workspace.style.transform = `translate(${panX}px, ${panY}px) scale(${scale})`;
            zoomBadge.textContent = `Масштаб: ${Math.round(scale * 100)}%`;
        }


        // ==========================================
        // УПРАВЛЕНИЕ БЛОКАМИ И СВЯЗЯМИ
        // ==========================================
        function addBlock(x = 100, y = 100, data = null) {
            blockCount++;
            const id = data ? data.id : `node_${blockCount}`;
            const node = document.createElement('div');
            node.className = 'node';
            node.id = id;
            node.style.left = `${x}px`;
            node.style.top = `${y}px`;

            const nameVal = data ? data.name : `Деталь ${blockCount}`;
            const workshopVal = data ? data.workshop : 'Laser';
            const opVal = data ? data.operation : 'Резка лазером';
            const typeVal = data ? data.type : 'semi'; // По умолчанию полуфабрикат

            node.innerHTML = `
                <div class="node-header">
                    <span>ID: ${id}</span>
                    <span style="color: #f44336; cursor: pointer;" onclick="deleteBlock('${id}')">✕</span>
                </div>
                <div class="node-body">
                    <label>Название детали/узла</label>
                    <input type="text" class="node-name" value="${nameVal}">
                    
                    <label>Тип номенклатуры</label>
                    <select class="node-type">
                        <option value="raw" ${typeVal === 'raw' ? 'selected' : ''}>Сырье (raw)</option>
                        <option value="semi" ${typeVal === 'semi' ? 'selected' : ''}>Полуфабрикат (semi)</option>
                        <option value="finished" ${typeVal === 'finished' ? 'selected' : ''}>Готовая продукция (finished)</option>
                    </select>

                    <label>Цех обработки</label>
                    <select class="node-workshop">
                        <option value="Laser" ${workshopVal === 'Laser' ? 'selected' : ''}>Лазерный цех</option>
                        <option value="Assembly" ${workshopVal === 'Assembly' ? 'selected' : ''}>Сборочный цех</option>
                        <option value="Warehouse" ${workshopVal === 'Warehouse' ? 'selected' : ''}>Склад (Сырье)</option>
                    </select>

                    <label>Операция</label>
                    <input type="text" class="node-op" value="${opVal}">
                </div>
                <div class="connector-dot output-dot" onclick="handleConnectClick('${id}', 'out')"></div>
                <div class="connector-dot input-dot" onclick="handleConnectClick('${id}', 'in')"></div>
            `;

            workspace.appendChild(node);
            makeDraggable(node);
            drawConnections();
        }

        function makeDraggable(el) {
            let startDragX = 0, startDragY = 0;
            
            el.onmousedown = (e) => {
                if (e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT' || e.target.classList.contains('connector-dot')) return;
                e.preventDefault();
                
                startDragX = e.clientX;
                startDragY = e.clientY;

                document.onmousemove = (ev) => {
                    ev.preventDefault();
                    const dx = (ev.clientX - startDragX) / scale;
                    const dy = (ev.clientY - startDragY) / scale;

                    el.style.left = (el.offsetLeft + dx) + "px";
                    el.style.top = (el.offsetTop + dy) + "px";

                    startDragX = ev.clientX;
                    startDragY = ev.clientY;
                    
                    drawConnections();
                };

                document.onmouseup = () => {
                    document.onmousemove = null;
                    document.onmouseup = null;
                };
            };
        }

        function handleConnectClick(nodeId, type) {
            if (type === 'out') {
                activeConnectionSource = nodeId;
                document.getElementById(nodeId).style.borderColor = '#4caf50';
            } else if (type === 'in' && activeConnectionSource) {
                if (activeConnectionSource !== nodeId) {
                    const exists = connections.some(c => c.from === activeConnectionSource && c.to === nodeId);
                    if (!exists) {
                        connections.push({ from: activeConnectionSource, to: nodeId });
                        drawConnections();
                    }
                }
                document.getElementById(activeConnectionSource).style.borderColor = '';
                activeConnectionSource = null;
            }
        }

        function drawConnections() {
            const paths = svgCanvas.querySelectorAll('path');
            paths.forEach(p => p.remove());

            connections.forEach(conn => {
                const fromEl = document.getElementById(conn.from);
                const toEl = document.getElementById(conn.to);
                if (!fromEl || !toEl) return;

                const fromX = fromEl.offsetLeft + fromEl.offsetWidth;
                const fromY = fromEl.offsetTop + (fromEl.offsetHeight / 2);

                const toX = toEl.offsetLeft;
                const toY = toEl.offsetTop + (toEl.offsetHeight / 2);

                const controlDist = Math.abs(toX - fromX) * 0.5;
                const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                path.setAttribute('d', `M ${fromX} ${fromY} C ${fromX + controlDist} ${fromY}, ${toX - controlDist} ${toY}, ${toX} ${toY}`);
                path.setAttribute('stroke', '#4caf50');
                path.setAttribute('stroke-width', '3');
                path.setAttribute('fill', 'none');
                path.setAttribute('marker-end', 'url(#arrow)');
                
                path.style.cursor = 'pointer';
                path.style.pointerEvents = 'stroke';
                path.onclick = () => {
                    connections = connections.filter(c => !(c.from === conn.from && c.to === conn.to));
                    drawConnections();
                };

                svgCanvas.appendChild(path);
            });
        }

        function deleteBlock(id) {
            document.getElementById(id).remove();
            connections = connections.filter(c => c.from !== id && c.to !== id);
            drawConnections();
        }

        function clearWorkspace() {
            document.querySelectorAll('.node').forEach(n => n.remove());
            connections = [];
            blockCount = 0;
            drawConnections();
        }

        // ==========================================
        // AJAX ИМПОРТ И СОХРАНЕНИЕ В БАЗУ ERP
        // ==========================================
        function saveToServer() {
            const payload = {
                items: [],
                routings: []
            };

            const nodes = document.querySelectorAll('.node');
            if (nodes.length === 0) {
                alert("Холст пуст! Нечего сохранять.");
                return;
            }

            nodes.forEach(n => {
                const id = n.id;
                const name = n.querySelector('.node-name').value;
                const itemType = n.querySelector('.node-type').value; // Берем тип прямо из нового селектора
                const workshop = n.querySelector('.node-workshop').value;
                const operation = n.querySelector('.node-op').value;

                // Запись в номенклатуру (items)
                payload.items.push({
                    id: id,
                    name: name,
                    type: itemType
                });

                // Если это производственная операция, то пишем её в техкарты (routings)
                if (workshop !== 'Warehouse') {
                    const incomingLinks = connections.filter(c => c.to === id).map(c => c.from);
                    payload.routings.push({
                        product_id: id,
                        workshop: workshop,
                        operation: operation,
                        output_ratio: 1.0,
                        input_items: incomingLinks.map(sourceId => ({
                            item_id: sourceId,
                            qty_per_unit: 1.0
                        }))
                    });
                }
            });

            fetch('?action=save_structure', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    alert('🎉 Данные успешно сохранены в db_json/items.json и db_json/routings.json!');
                } else {
                    alert('❌ Ошибка сервера: ' + data.message);
                }
            })
            .catch(err => {
                alert('❌ Сетевая ошибка при сохранении: ' + err);
            });
        }

        // Заготовка структуры упаковки из ТЗ с явными типами
        function loadDefaultTemplate() {
            clearWorkspace();

            const col1 = 100;
            const col2 = 450;
            const col3 = 800;
            const col4 = 1200;

            addBlock(col1, 50, { id: 'raw_penoplast_1', name: 'Пенопласт 20мм (сырой)', workshop: 'Warehouse', operation: 'Выдача со склада', type: 'raw' });
            addBlock(col2, 50, { id: 'laser_penopl1', name: 'PSPENOPL1 (Лазерная резка)', workshop: 'Laser', operation: 'Резка лазером', type: 'semi' });
            addBlock(col3, 50, { id: 'assembly_penopl1', name: 'PSPENOPL1_нарезанный (Сборка)', workshop: 'Assembly', operation: 'Сборка и выемка', type: 'semi' });

            addBlock(col1, 230, { id: 'raw_penoplast_2', name: 'Пенопласт 20мм (сырой)', workshop: 'Warehouse', operation: 'Выдача со склада', type: 'raw' });
            addBlock(col2, 230, { id: 'laser_penopl2', name: 'PSPENOPL2 (Лазерная резка)', workshop: 'Laser', operation: 'Резка лазером', type: 'semi' });
            addBlock(col3, 230, { id: 'assembly_penopl2', name: 'PSPENOPL2_нарезанный (Сборка)', workshop: 'Assembly', operation: 'Сборка и выемка', type: 'semi' });

            addBlock(col1, 410, { id: 'raw_penoplast_3', name: 'Пенопласт 20мм (сырой)', workshop: 'Warehouse', operation: 'Выдача со склада', type: 'raw' });
            addBlock(col2, 410, { id: 'laser_penopl3', name: 'PSPENOPL3 (Лазерная резка)', workshop: 'Laser', operation: 'Резка лазером', type: 'semi' });
            addBlock(col3, 410, { id: 'assembly_penopl3', name: 'PSPENOPL3_нарезанный (Сборка)', workshop: 'Assembly', operation: 'Сборка и выемка', type: 'semi' });

            addBlock(col1, 590, { id: 'raw_carton_3mm', name: 'Картон 3мм (сырой)', workshop: 'Warehouse', operation: 'Выдача со склада', type: 'raw' });
            addBlock(col2, 590, { id: 'laser_handle', name: 'PSHANDLE (Лазерная резка)', workshop: 'Laser', operation: 'Резка лазером', type: 'semi' });
            addBlock(col3, 590, { id: 'assembly_handle', name: 'PSHANDLE_нарезанный (Сборка)', workshop: 'Assembly', operation: 'Сборка и выемка', type: 'semi' });

            addBlock(col1, 770, { id: 'raw_pirate_box', name: 'Коробка “Пиратский Корабль” (сырой)', workshop: 'Warehouse', operation: 'Выдача со склада', type: 'raw' });
            addBlock(col3, 770, { id: 'assembly_pirate_box', name: 'Коробка “Пиратский Корабль”_собранная', workshop: 'Assembly', operation: 'Фальцовка и подготовка', type: 'semi' });

            addBlock(col4, 410, { id: 'transport_package', name: 'Транспортная упаковка', workshop: 'Assembly', operation: 'Финальная укладка', type: 'finished' });

            connections = [
                { from: 'raw_penoplast_1', to: 'laser_penopl1' },
                { from: 'laser_penopl1', to: 'assembly_penopl1' },
                { from: 'assembly_penopl1', to: 'transport_package' },

                { from: 'raw_penoplast_2', to: 'laser_penopl2' },
                { from: 'laser_penopl2', to: 'assembly_penopl2' },
                { from: 'assembly_penopl2', to: 'transport_package' },

                { from: 'raw_penoplast_3', to: 'laser_penopl3' },
                { from: 'laser_penopl3', to: 'assembly_penopl3' },
                { from: 'assembly_penopl3', to: 'transport_package' },

                { from: 'raw_carton_3mm', to: 'laser_handle' },
                { from: 'laser_handle', to: 'assembly_handle' },
                { from: 'assembly_handle', to: 'transport_package' },

                { from: 'raw_pirate_box', to: 'assembly_pirate_box' },
                { from: 'assembly_pirate_box', to: 'transport_package' }
            ];

            drawConnections();
        }
    </script>
</body>
</html>
