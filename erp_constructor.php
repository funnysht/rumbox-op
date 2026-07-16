<?php
/**
 * ERP Конструктор Техкарт v3.1 (С динамическими цехами и сохранением layout.json)
 */

$dataDir = __DIR__ . '/data';
$storageDir = __DIR__ . '/db_json';
$workshopsFile = $dataDir . '/workshops.json'; // Твоя база цехов

// Функция безопасного чтения JSON
function load_json_db($file) {
    if (!file_exists($file)) return [];
    $content = file_get_contents($file);
    return json_decode($content, true) ?: [];
}

// Загружаем цеха для передачи в JS
$workshops = load_json_db($workshopsFile);

// Обработка AJAX-запроса на сохранение данных
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'save_structure') {
    header('Content-Type: application/json');
    
    // Проверяем, передано ли имя подпапки
    $targetFolder = isset($_GET['folder']) ? trim($_GET['folder']) : '';
    if (empty($targetFolder)) {
        echo json_encode(['status' => 'error', 'message' => 'Не указано имя папки для сохранения']);
        exit;
    }

    // Динамический путь к целевой папке структуры
    $currentProjectDir = $storageDir . '/' . $targetFolder;

    $jsonData = file_get_contents('php://input');
    $data = json_decode($jsonData, true);

    if (!$data || !isset($data['items']) || !isset($data['routings']) || !isset($data['layout'])) {
        echo json_encode(['status' => 'error', 'message' => 'Неверный формат данных или отсутствует разметка']);
        exit;
    }

    try {
        // Создаем дерево директорий, включая подпапку структуры
        if (!is_dir($currentProjectDir)) {
            mkdir($currentProjectDir, 0777, true);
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
        file_put_contents($currentProjectDir . '/items.json', json_encode($itemsData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // 2. Сохраняем технологические карты (routings.json) в подпапку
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
        file_put_contents($currentProjectDir . '/routings.json', json_encode($routingsData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // 3. Сохраняем визуальное расположение (layout.json) в подпапку
        file_put_contents($currentProjectDir . '/layout.json', json_encode($data['layout'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // 4. Инициализируем пустой orders.json, если его еще нет в этой папке
        $ordersFile = $currentProjectDir . '/orders.json';
        if (!file_exists($ordersFile)) {
            file_put_contents($ordersFile, json_encode([], JSON_PRETTY_PRINT));
        }

        echo json_encode(['status' => 'success', 'message' => 'Структура успешно изолирована и сохранена!']);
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
    <title>ERP Конструктор Техкарт v3.1</title>
    <style>
        * { box-sizing: border-box; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        body { margin: 0; background: #141419; color: #f5f5f5; display: flex; flex-direction: column; height: 100vh; overflow: hidden; }
        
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

        #viewport { flex: 1; position: relative; overflow: hidden; cursor: grab; background-image: radial-gradient(#22222c 1px, transparent 1px); background-size: 30px 30px; }
        #viewport:active { cursor: grabbing; }
        #workspace { position: absolute; width: 5000px; height: 4000px; top: 0; left: 0; transform-origin: 0 0; }
        #svg-canvas { position: absolute; top: 0; left: 0; width: 100%; height: 100%; pointer-events: none; z-index: 1; }

        #zoom-badge { position: absolute; bottom: 20px; right: 20px; background: rgba(0,0,0,0.8); padding: 6px 12px; border-radius: 15px; font-size: 0.85rem; border: 1px solid #444; z-index: 99; pointer-events: none; }

        .node { position: absolute; width: 250px; background: #1e1e26; border: 2px solid #3e3e4f; border-radius: 8px; padding: 12px; cursor: move; z-index: 10; box-shadow: 0 4px 15px rgba(0,0,0,0.5); }
        .node:hover { border-color: #4caf50; }
        
        .node-header { font-weight: bold; margin-bottom: 8px; border-bottom: 1px solid #3e3e4f; padding-bottom: 6px; display: flex; justify-content: space-between; font-size: 0.85rem; color: #e0e0e0; }
        .node-body label { display: block; font-size: 0.7rem; color: #9e9eb0; margin-top: 8px; text-transform: uppercase; }
        .node-body input, .node-body select { width: 100%; background: #111115; border: 1px solid #3e3e4f; color: white; padding: 5px 8px; border-radius: 4px; font-size: 0.8rem; margin-top: 3px; outline: none; }
        
        .connector-dot { width: 14px; height: 14px; background: #4caf50; border-radius: 50%; position: absolute; right: -7px; top: 50%; transform: translateY(-50%); cursor: pointer; border: 3px solid #141419; z-index: 11; }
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

        let scale = 1.0;
        let panX = 0;
        let panY = 0;
        let isPanning = false;
        let startX, startY;

        // Передаем динамический список цехов из PHP в JavaScript
        const workshopsDb = <?php echo json_encode($workshops); ?>;

        // ==========================================
        // ЛОГИКА ZOOM & PAN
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
        // ДИНАМИЧЕСКИЕ ЦЕХА И БЛОКИ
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
            const workshopVal = data ? data.workshop : ''; 
            const opVal = data ? data.operation : 'Операция';
            const typeVal = data ? data.type : 'semi';
            // Новое: коэффициент выхода (дефолт 1.0)
            const outRatioVal = data && data.output_ratio !== undefined ? data.output_ratio : 1.0;
        
            let workshopOptions = '';
            if (Array.isArray(workshopsDb)) {
                workshopsDb.forEach(ws => {
                    const isSelected = (workshopVal === ws.name || workshopVal === ws.id) ? 'selected' : '';
                    workshopOptions += `<option value="${ws.name}" ${isSelected}>${ws.name}</option>`;
                });
            }
        
            node.innerHTML = `
                <div class="node-header">
                    <div style="display: flex; align-items: center; gap: 5px;">
                        <span style="font-size: 0.7rem; color: #9e9eb0;">ID:</span>
                        <input type="text" class="node-id-input" value="${id}" 
                               style="width: 120px; background: #111115; border: 1px solid #444; color: #4caf50; padding: 2px 5px; border-radius: 3px; font-size: 0.8rem; font-weight: bold;"
                               onchange="updateNodeId('${id}', this.value)">
                    </div>
                    <span style="color: #f44336; cursor: pointer; padding-left: 5px;" onclick="deleteBlock('${id}')">✕</span>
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
                        ${workshopOptions}
                    </select>
        
                    <label>Операция</label>
                    <input type="text" class="node-op" value="${opVal}">
        
                    <!-- НОВОЕ: Нормативы количества -->
                    <div style="margin-top: 8px; padding-top: 8px; border-top: 1px dashed #444;">
                        <label style="color: #ffb74d;">Выход за 1 цикл (шт):</label>
                        <input type="number" step="any" class="node-out-ratio" value="${outRatioVal}" style="width: 100%; box-sizing: border-box;">
                    </div>
        
                    <!-- Контейнер для динамического расхода входящих материалов -->
                    <div class="inputs-qty-container" style="margin-top: 5px;"></div>
                </div>
                <div class="connector-dot output-dot" onclick="handleConnectClick(this.closest('.node').id, 'out')"></div>
                <div class="connector-dot input-dot" onclick="handleConnectClick(this.closest('.node').id, 'in')"></div>
            `;
        
            workspace.appendChild(node);
            makeDraggable(node);
            
            // Если мы загрузили данные из файла, сразу отрисуем сохраненные нормы расхода
            if (data && data.input_items) {
                renderInputQtyFields(node, data.input_items);
            }
        
            drawConnections();
        }

		function renderInputQtyFields(node, savedInputs = null) {
		    const container = node.querySelector('.inputs-qty-container');
		    const nodeId = node.id;
		    
		    // Находим все ID блоков, от которых идут стрелки в текущий блок
		    const incomingLinks = connections.filter(c => c.to === nodeId).map(c => c.from);
		    
		    if (incomingLinks.length === 0) {
		        container.innerHTML = '';
		        return;
		    }
		
		    let html = '<label style="color: #4fc3f7; margin-top: 5px; display:block;">Расход на 1 ед. выхода:</label>';
		    
		    incomingLinks.forEach(sourceId => {
		        // Проверяем, было ли уже сохранено значение для этого ресурса
		        let qty = 1.0;
		        if (savedInputs) {
		            const found = savedInputs.find(i => i.item_id === sourceId);
		            if (found) qty = found.qty_per_unit;
		        } else {
		            // Если функция вызвана интерактивно после создания стрелки, поищем старое введенное значение в DOM
		            const oldInput = container.querySelector(`[data-source-id="${sourceId}"]`);
		            if (oldInput) qty = oldInput.value;
		        }
		
		        html += `
		            <div style="display: flex; align-items: center; gap: 5px; margin-bottom: 3px;">
		                <span style="font-size: 0.75rem; color: #aaa; text-overflow: ellipsis; overflow: hidden; white-space: nowrap; width: 80px;" title="${sourceId}">${sourceId}:</span>
		                <input type="number" step="any" data-source-id="${sourceId}" class="node-input-qty" value="${qty}" 
		                       style="flex: 1; background: #1a1a24; border: 1px solid #555; color: #fff; padding: 2px 5px; font-size: 0.75rem; border-radius: 3px;">
		            </div>
		        `;
		    });
		
		    container.innerHTML = html;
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
                document.onmouseup = () => { document.onmousemove = null; document.onmouseup = null; };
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
            document.querySelectorAll('.node').forEach(node => {
                renderInputQtyFields(node);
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
        // ИМПОРТ И СОХРАНЕНИЕ СТРУКТУРЫ + LAYOUT
        // ==========================================
        function saveToServer() {
            const nodes = document.querySelectorAll('.node');
            if (nodes.length === 0) {
                alert("Холст пуст! Нечего сохранять.");
                return;
            }
        
            let folderName = prompt("Введите название папки для сохранения этой структуры:");
            if (folderName === null) return;
            folderName = folderName.trim().replace(/[\/\\?%*:|"<>\s]/g, '_');
        
            if (!folderName) {
                alert("Имя папки не может быть пустым!");
                return;
            }
        
            const payload = {
                items: [],
                routings: [],
                layout: {} 
            };
        
            const warehouseWorkshops = ["Склад приёмки", "Склад Готовой Продукции"];
        
            nodes.forEach(n => {
                const id = n.id;
                const name = n.querySelector('.node-name').value;
                const itemType = n.querySelector('.node-type').value;
                const workshop = n.querySelector('.node-workshop').value;
                const operation = n.querySelector('.node-op').value;
                
                // Читаем новые коэффициенты
                const outputRatio = parseFloat(n.querySelector('.node-out-ratio').value) || 1.0;
        
                payload.items.push({ id: id, name: name, type: itemType });
        
                payload.layout[id] = {
                    x: parseInt(n.style.left) || 0,
                    y: parseInt(n.style.top) || 0
                };
        
                if (!warehouseWorkshops.includes(workshop)) {
                    // Собираем все заполненные нормы расхода сырья для этого блока
                    const inputItems = [];
                    n.querySelectorAll('.node-input-qty').forEach(input => {
                        inputItems.push({
                            item_id: input.getAttribute('data-source-id'),
                            qty_per_unit: parseFloat(input.value) || 1.0
                        });
                    });
        
                    payload.routings.push({
                        product_id: id,
                        workshop: workshop,
                        operation: operation,
                        output_ratio: outputRatio, // Улетает на сервер
                        input_items: inputItems    // Улетает на сервер со своими коэффициентами
                    });
                }
            });
        
            fetch(`?action=save_structure&folder=${encodeURIComponent(folderName)}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    alert(`🎉 Структура успешно сохранена в db_json/${folderName}/`);
                } else {
                    alert('❌ Ошибка: ' + data.message);
                }
            })
            .catch(err => alert('❌ Сетевая ошибка: ' + err));
        }
        // Шаблон адаптирован под новые названия цехов
        function loadDefaultTemplate() {
            clearWorkspace();
            const col1 = 100, col2 = 450, col3 = 800, col4 = 1200;

            addBlock(col1, 50, { id: 'raw_penoplast_1', name: 'Пенопласт 20мм (сырой)', workshop: 'Склад приёмки', operation: 'Выдача со склада', type: 'raw' });
            addBlock(col2, 50, { id: 'laser_penopl1', name: 'PSPENOPL1 (Резка)', workshop: 'Лазерная резка', operation: 'Резка лазером', type: 'semi' });
            addBlock(col3, 50, { id: 'assembly_penopl1', name: 'PSPENOPL1 (Сборка)', workshop: 'Сборка', operation: 'Сборка и выемка', type: 'semi' });

            addBlock(col1, 230, { id: 'raw_penoplast_2', name: 'Пенопласт 20мм (сырой)', workshop: 'Склад приёмки', operation: 'Выдача со склада', type: 'raw' });
            addBlock(col2, 230, { id: 'laser_penopl2', name: 'PSPENOPL2 (Резка)', workshop: 'Лазерная резка', operation: 'Резка лазером', type: 'semi' });
            addBlock(col3, 230, { id: 'assembly_penopl2', name: 'PSPENOPL2 (Сборка)', workshop: 'Сборка', operation: 'Сборка и выемка', type: 'semi' });

            addBlock(col4, 230, { id: 'transport_package', name: 'Транспортная упаковка', workshop: 'Склад Готовой Продукции', operation: 'Финальная укладка', type: 'finished' });

            connections = [
                { from: 'raw_penoplast_1', to: 'laser_penopl1' },
                { from: 'laser_penopl1', to: 'assembly_penopl1' },
                { from: 'assembly_penopl1', to: 'transport_package' },
                { from: 'raw_penoplast_2', to: 'laser_penopl2' },
                { from: 'laser_penopl2', to: 'assembly_penopl2' },
                { from: 'assembly_penopl2', to: 'transport_package' }
            ];
            drawConnections();
        }
        
        //Обновление связей и ссылок при замене id
        function updateNodeId(oldId, newId) {
            newId = newId.trim().replace(/\s+/g, '_'); // Убираем пробелы, чтобы не ломать селекторы
            
            if (!newId) {
                alert("ID не может быть пустым!");
                document.getElementById(oldId).querySelector('.node-id-input').value = oldId;
                return;
            }
            
            if (document.getElementById(newId) && oldId !== newId) {
                alert("Блок с таким ID уже существует!");
                document.getElementById(oldId).querySelector('.node-id-input').value = oldId;
                return;
            }
        
            const node = document.getElementById(oldId);
            if (!node) return;
        
            // Меняем ID самого DOM-элемента
            node.id = newId;
        
            // Обновляем input, чтобы там было красивое отформатированное значение
            const input = node.querySelector('.node-id-input');
            input.value = newId;
            input.setAttribute('onchange', `updateNodeId('${newId}', this.value)`);
        
            // Обновляем кнопку удаления, передавая новый ID
            node.querySelector('.node-header span[onclick]').setAttribute('onclick', `deleteBlock('${newId}')`);
        
            // Перезаписываем связи, где участвовал этот блок
            connections.forEach(conn => {
                if (conn.from === oldId) conn.from = newId;
                if (conn.to === oldId) conn.to = newId;
            });
        
            // Перерисовываем стрелки
            drawConnections();
        }
    </script>
</body>
</html>
