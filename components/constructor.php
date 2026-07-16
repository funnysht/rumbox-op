<?php
/**
 * ERP Конструктор Техкарт v3.3 (С добавлением загрузки структур)
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Защита прямого доступа
$user_role = $_SESSION['user']['role'] ?? 'worker';
$user_name = $_SESSION['user']['name'] ?? '';
if ($user_role !== 'admin' && $user_name !== 'admin') {
    echo "<div style='padding: 20px; color: #f44336;'>Доступ запрещен. Требуются права администратора.</div>";
    exit;
}

$dataDir = __DIR__ . '/../data';
$workshopsFile = $dataDir . '/workshops.json';
$dbJsonDir = __DIR__ . '/../db_json'; // Путь к сохраненным структурам

// Безопасное чтение реальной базы цехов
$workshops = [];
if (file_exists($workshopsFile)) {
    $content = file_get_contents($workshopsFile);
    $workshops = json_decode($content, true) ?: [];
}

// Сканируем директорию db_json на наличие сохраненных папок для модалки
$savedStructures = [];
if (is_dir($dbJsonDir)) {
    $dirs = scandir($dbJsonDir);
    foreach ($dirs as $dir) {
        if ($dir !== '.' && $dir !== '..' && is_dir($dbJsonDir . '/' . $dir)) {
            $savedStructures[] = $dir;
        }
    }
}
?>

<style>
    .constructor-wrapper {
        display: flex;
        flex-direction: column;
        height: 75vh;
        position: relative;
        overflow: hidden;
        background: #141419;
        color: #f5f5f5;
        border: 1px solid #2a2a35;
        border-radius: 8px;
    }
    
    .const-header {
        background: #0b0b0e;
        padding: 12px 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 2px solid #2a2a35;
        z-index: 10;
    }
    .const-header-left { display: flex; align-items: center; gap: 15px; }
    .const-header h3 { margin: 0; font-size: 1rem; color: #4caf50; }
    .const-controls { display: flex; gap: 10px; align-items: center; }
    
    .const-btn { background: #4caf50; color: white; border: none; padding: 6px 12px; border-radius: 4px; cursor: pointer; font-weight: bold; transition: 0.2s; font-size: 0.85rem; }
    .const-btn:hover { background: #45a049; }
    .const-btn.load-btn { background: #ff9800; }
    .const-btn.load-btn:hover { background: #e68a00; }
    .const-btn.save-btn { background: #2196f3; }
    .const-btn.save-btn:hover { background: #1e88e5; }
    .const-btn.danger { background: #f44336; }
    .const-btn.danger:hover { background: #da190b; }

    #viewport { flex: 1; position: relative; overflow: hidden; cursor: grab; background-image: radial-gradient(#22222c 1px, transparent 1px); background-size: 30px 30px; min-height: 450px; }
    #viewport:active { cursor: grabbing; }
    #workspace { position: absolute; width: 5000px; height: 4000px; top: 0; left: 0; transform-origin: 0 0; }
    #svg-canvas { position: absolute; top: 0; left: 0; width: 100%; height: 100%; pointer-events: none; z-index: 1; }

    #zoom-badge { position: absolute; bottom: 15px; right: 15px; background: rgba(0,0,0,0.8); padding: 5px 10px; border-radius: 15px; font-size: 0.8rem; border: 1px solid #444; z-index: 9; pointer-events: none; }

    .node { position: absolute; width: 260px; background: #1e1e26; border: 2px solid #3e3e4f; border-radius: 8px; padding: 12px; cursor: move; z-index: 10; box-shadow: 0 4px 15px rgba(0,0,0,0.5); }
    .node:hover { border-color: #4caf50; }
    
    .node-header { font-weight: bold; margin-bottom: 8px; border-bottom: 1px solid #3e3e4f; padding-bottom: 6px; display: flex; justify-content: space-between; font-size: 0.85rem; color: #e0e0e0; }
    .node-body label { display: block; font-size: 0.7rem; color: #9e9eb0; margin-top: 8px; text-transform: uppercase; }
    .node-body input, .node-body select { width: 100%; background: #111115; border: 1px solid #3e3e4f; color: white; padding: 5px 8px; border-radius: 4px; font-size: 0.8rem; margin-top: 3px; outline: none; }
    
    .connector-dot { width: 14px; height: 14px; background: #4caf50; border-radius: 50%; position: absolute; right: -7px; top: 50%; transform: translateY(-50%); cursor: pointer; border: 3px solid #141419; z-index: 11; }
    .connector-dot.input-dot { left: -7px; right: auto; background: #2196f3; }
    .connector-dot:hover { transform: translateY(-50%) scale(1.4); }

    /* Стиль для модального окна загрузки */
    .const-modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 1000; justify-content: center; align-items: center; }
    .const-modal { background: #1e1e26; border: 2px solid #3e3e4f; border-radius: 8px; padding: 20px; width: 400px; box-shadow: 0 5px 25px rgba(0,0,0,0.8); color: #fff; }
    .const-modal h4 { margin-top: 0; margin-bottom: 15px; color: #ff9800; font-size: 1.1rem; }
    .const-modal select { width: 100%; background: #111115; border: 1px solid #444; color: white; padding: 8px; border-radius: 4px; font-size: 0.9rem; margin-bottom: 20px; outline: none; }
    .const-modal-actions { display: flex; justify-content: flex-end; gap: 10px; }
</style>

<div class="constructor-wrapper">
    <div class="const-header">
        <div class="const-header-left">
            <h3>🔨 Конструктор технологических карт</h3>
            <button class="const-btn load-btn" onclick="openLoadModal()">📂 Загрузить структуру</button>
        </div>
        <div class="const-controls">
            <button class="const-btn" onclick="addBlock()">➕ Добавить Блок</button>
            <button class="const-btn save-btn" onclick="saveStructureToServer()">💾 Сохранить структуру</button>
            <button class="const-btn danger" onclick="clearWorkspace()">🧹 Очистить</button>
        </div>
    </div>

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
</div>

<!-- Модальное окно для выбора папки -->
<div id="loadStructureModal" class="const-modal-overlay" onclick="closeLoadModal(event)">
    <div class="const-modal" onclick="event.stopPropagation()">
        <h4>📂 Выберите структуру для загрузки</h4>
        <select id="structureFolderSelect">
            <?php if (empty($savedStructures)): ?>
                <option value="" disabled selected>Нет сохраненных структур в db_json/</option>
            <?php else: ?>
                <option value="" disabled selected>-- Выберите папку --</option>
                <?php foreach ($savedStructures as $folder): ?>
                    <option value="<?php echo htmlspecialchars($folder); ?>"><?php echo htmlspecialchars($folder); ?></option>
                <?php endforeach; ?>
            <?php endif; ?>  
        </select>
        <div class="const-modal-actions">
            <button class="const-btn danger" onclick="closeLoadModal()">Отмена</button>
            <button class="const-btn load-btn" onclick="loadStructureFromServer()">Загрузить</button>
        </div>
    </div>
</div>

<script>
(function() {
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

    // Передаем реальную базу цехов из PHP
    const workshopsDb = <?php echo json_encode($workshops); ?>;

    // Модальное окно управление
    window.openLoadModal = function() {
        document.getElementById('loadStructureModal').style.display = 'flex';
    };

    window.closeLoadModal = function(e) {
        document.getElementById('loadStructureModal').style.display = 'none';
    };

    // ==========================================
    // ZOOM & PAN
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
    // СОЗДАНИЕ И УПРАВЛЕНИЕ БЛОКАМИ
    // ==========================================
    window.addBlock = function(x = 100, y = 100, data = null) {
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
        const outRatioVal = data && data.output_ratio !== undefined ? data.output_ratio : 1.0;
    
        let workshopOptions = '';
        if (Array.isArray(workshopsDb) && workshopsDb.length > 0) {
            workshopsDb.forEach(ws => {
                const isSelected = (workshopVal == ws.id || workshopVal === ws.name) ? 'selected' : '';
                workshopOptions += `<option value="${ws.id}" ${isSelected}>${ws.name}</option>`;
            });
        } else {
            workshopOptions = `<option value="" disabled selected>НИХУЯ ЦЕХОВ НЕТУ</option>`;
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
    
                <div style="margin-top: 8px; padding-top: 8px; border-top: 1px dashed #444;">
                    <label style="color: #ffb74d;">Выход за 1 цикл (шт):</label>
                    <input type="number" step="any" class="node-out-ratio" value="${outRatioVal}" style="width: 100%; box-sizing: border-box;">
                </div>
    
                <div class="inputs-qty-container" style="margin-top: 5px;"></div>
            </div>
            <div class="connector-dot output-dot" onclick="handleConnectClick('${id}', 'out')"></div>
            <div class="connector-dot input-dot" onclick="handleConnectClick('${id}', 'in')"></div>
        `;
    
        workspace.appendChild(node);
        makeDraggable(node);
        
        if (data && data.input_items) {
            renderInputQtyFields(node, data.input_items);
        }
    
        drawConnections();
    };

    function renderInputQtyFields(node, savedInputs = null) {
        const container = node.querySelector('.inputs-qty-container');
        const nodeId = node.id;
        
        const incomingLinks = connections.filter(c => c.to === nodeId).map(c => c.from);
        
        if (incomingLinks.length === 0) {
            container.innerHTML = '';
            return;
        }
    
        let html = '<label style="color: #4fc3f7; margin-top: 5px; display:block;">Расход на 1 ед. выхода:</label>';
        
        incomingLinks.forEach(sourceId => {
            let qty = 1.0;
            if (savedInputs) {
                const found = savedInputs.find(i => i.item_id === sourceId);
                if (found) qty = found.qty_per_unit;
            } else {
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

    window.handleConnectClick = function(nodeId, type) {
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
    };

    window.drawConnections = function() {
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
    };

    window.deleteBlock = function(id) {
        const node = document.getElementById(id);
        if (node) node.remove();
        connections = connections.filter(c => c.from !== id && c.to !== id);
        drawConnections();
    };

    window.clearWorkspace = function() {
        document.querySelectorAll('.node').forEach(n => n.remove());
        connections = [];
        blockCount = 0;
        drawConnections();
    };

    window.updateNodeId = function(oldId, newId) {
        newId = newId.trim().replace(/\s+/g, '_');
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
        node.id = newId;
        const input = node.querySelector('.node-id-input');
        input.value = newId;
        input.setAttribute('onchange', `updateNodeId('${newId}', this.value)`);
        node.querySelector('.node-header span[onclick]').setAttribute('onclick', `deleteBlock('${newId}')`);
        connections.forEach(conn => {
            if (conn.from === oldId) conn.from = newId;
            if (conn.to === oldId) conn.to = newId;
        });
        drawConnections();
    };

    // ==========================================
    // СОХРАНЕНИЕ СТРУКТУРЫ
    // ==========================================
    window.saveStructureToServer = function() {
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
    
        const payload = { items: [], routings: [], layout: {} };
    
        nodes.forEach(n => {
            const id = n.id;
            const name = n.querySelector('.node-name').value;
            const itemType = n.querySelector('.node-type').value;
            const workshopId = n.querySelector('.node-workshop').value;
            const operation = n.querySelector('.node-op').value;
            const outputRatio = parseFloat(n.querySelector('.node-out-ratio').value) || 1.0;
    
            payload.items.push({ id: id, name: name, type: itemType, workshop_id: workshopId });
            payload.layout[id] = { x: parseInt(n.style.left) || 0, y: parseInt(n.style.top) || 0 };
    
            const inputItems = [];
            n.querySelectorAll('.node-input-qty').forEach(input => {
                inputItems.push({
                    item_id: input.getAttribute('data-source-id'),
                    qty_per_unit: parseFloat(input.value) || 1.0
                });
            });
    
            payload.routings.push({
                product_id: id,
                workshop: workshopId,
                operation: operation,
                output_ratio: outputRatio,
                input_items: inputItems
            });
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
                location.reload(); // Перезагрузим, чтобы папка появилась в списке загрузки
            } else {
                alert('❌ Ошибка: ' + data.message);
            }
        })
        .catch(err => alert('❌ Сетевая ошибка: ' + err));
    };

    // ==========================================
    // ЗАГРУЗКА СТРУКТУРЫ (НОВОЕ)
    // ==========================================
    window.loadStructureFromServer = function() {
        const folder = document.getElementById('structureFolderSelect').value;
        if (!folder) {
            alert("Выберите папку для загрузки!");
            return;
        }

        fetch(`?action=get_structure&folder=${encodeURIComponent(folder)}`)
        .then(res => res.json())
        .then(data => {
            if (data.status === 'error') {
                alert('❌ Ошибка загрузки: ' + data.message);
                return;
            }

            // Полностью очищаем старый холст перед рендером
            clearWorkspace();

            const items = data.items || [];
            const routings = data.routings || [];
            const layout = data.layout || {};

            // 1. Восстанавливаем блоки
            items.forEach(item => {
                const coords = layout[item.id] || { x: 100, y: 100 };
                const route = routings.find(r => r.product_id === item.id) || {};

                const blockData = {
                    id: item.id,
                    name: item.name,
                    type: item.type,
                    workshop: item.workshop_id || route.workshop || '', 
                    operation: route.operation || '',
                    output_ratio: route.output_ratio !== undefined ? route.output_ratio : 1.0,
                    input_items: route.input_items || []
                };

                // Прокидываем максимальный счетчик, чтобы ID новых блоков не пересекались
                const numericId = parseInt(item.id.replace('node_', ''));
                if (!isNaN(numericId) && numericId > blockCount) {
                    blockCount = numericId;
                }

                addBlock(coords.x, coords.y, blockData);
            });

            // 2. Восстанавливаем связи (connections)
            routings.forEach(route => {
                const toNodeId = route.product_id;
                if (route.input_items && Array.isArray(route.input_items)) {
                    route.input_items.forEach(input => {
                        connections.push({
                            from: input.item_id,
                            to: toNodeId
                        });
                    });
                }
            });

            // Перерисовываем связи и инпуты количеств
            drawConnections();
            closeLoadModal();
            
            // Центрируем рабочую область на дефолтные значения (сброс скролла)
            scale = 1.0; panX = 0; panY = 0;
            updateTransform();
            
            alert(`📂 Структура "${folder}" успешно загружена!`);
        })
        .catch(err => alert('❌ Ошибка сети при загрузке: ' + err));
    };

})();
</script>
