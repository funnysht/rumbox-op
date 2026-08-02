<?php
/**
 * ERP Конструктор Техкарт v4.0 (С боковой панелью свойств, datalist и execution_time)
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
    .constructor-container {
        display: flex;
        height: 78vh;
        background: #141419;
        border: 1px solid #2a2a35;
        border-radius: 8px;
        overflow: hidden;
        color: #f5f5f5;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }

    /* Боковая панель свойств (Левая сторона) */
    .const-sidebar {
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
    .sidebar-content label {
        display: block;
        font-size: 0.75rem;
        color: #9e9eb0;
        margin-top: 12px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }
    .sidebar-content input, .sidebar-content select {
        width: 100%;
        background: #181822;
        border: 1px solid #3e3e4f;
        color: white;
        padding: 8px 10px;
        border-radius: 4px;
        font-size: 0.85rem;
        margin-top: 5px;
        outline: none;
        box-sizing: border-box;
        transition: border-color 0.2s;
    }
    .sidebar-content input:focus, .sidebar-content select:focus {
        border-color: #4caf50;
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

    /* Основная область конструктора (Правая сторона) */
    .const-main-area {
        flex: 1;
        display: flex;
        flex-direction: column;
        position: relative;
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

    #viewport { flex: 1; position: relative; overflow: hidden; cursor: grab; background-image: radial-gradient(#22222c 1px, transparent 1px); background-size: 30px 30px; }
    #viewport:active { cursor: grabbing; }
    #workspace { position: absolute;overflow: visible; width: 20000px; height: 20000px; top: 0; Left: 0; transform-origin: 0 0;}
    #svg-canvas { position: absolute; top: 0; left: 0; width: 20000px; height: 20000px; min-width: 20000px; min-height: 20000px; overflow:visible; pointer-events: none; z-index: 10; }

    #zoom-badge { position: absolute; bottom: 15px; right: 15px; background: rgba(0,0,0,0.8); padding: 5px 10px; border-radius: 15px; font-size: 0.8rem; border: 1px solid #444; z-index: 9; pointer-events: none; }

    /* Компактные блоки деталей на холсте */
    .node { 
        position: absolute; 
        width: 180px; 
        background: #1e1e26; 
        border: 2px solid #3e3e4f; 
        border-radius: 6px; 
        padding: 10px; 
        cursor: move; 
        z-index: 10; 
        box-shadow: 0 4px 10px rgba(0,0,0,0.4);
        transition: border-color 0.15s, box-shadow 0.15s;
    }
    .node:hover { border-color: #4caf50; }
    .node.active-selected {
        border-color: #ff9800 !important;
        box-shadow: 0 0 12px rgba(255, 152, 0, 0.4);
    }
    
    .node-title {
        font-weight: bold;
        font-size: 0.8rem;
        color: #4caf50;
        text-align: center;
        word-break: break-all;
        user-select: none;
    }
    .node-subtext {
        font-size: 0.7rem;
        color: #8a8a9a;
        text-align: center;
        margin-top: 4px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    
    .connector-dot { width: 12px; height: 12px; background: #4caf50; border-radius: 50%; position: absolute; right: -6px; top: 50%; transform: translateY(-50%); cursor: pointer; border: 2.5px solid #141419; z-index: 11; }
    .connector-dot.input-dot { left: -6px; right: auto; background: #2196f3; }
    .connector-dot:hover { transform: translateY(-50%) scale(1.4); }

    /* Стиль для модального окна загрузки */
    .const-modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 1000; justify-content: center; align-items: center; }
    .const-modal { background: #1e1e26; border: 2px solid #3e3e4f; border-radius: 8px; padding: 20px; width: 400px; box-shadow: 0 5px 25px rgba(0,0,0,0.8); color: #fff; }
    .const-modal h4 { margin-top: 0; margin-bottom: 15px; color: #ff9800; font-size: 1.1rem; }
    .const-modal select { width: 100%; background: #111115; border: 1px solid #444; color: white; padding: 8px; border-radius: 4px; font-size: 0.9rem; margin-bottom: 20px; outline: none; }
    .const-modal-actions { display: flex; justify-content: flex-end; gap: 10px; }
/* Адаптация для мобильных устройств (Конструктор) */
@media (max-width: 768px) {
    .constructor-container {
        flex-direction: column;
        height: 90vh;
    }
    .const-sidebar {
        width: 100%;
        border-right: none;
        border-top: 2px solid #2a2a35;
        order: 2; /* Опускаем свойства вниз */
        flex: 0 0 45%; 
    }
    .const-main-area {
        order: 1; /* Холст наверх */
        flex: 0 0 55%; 
    }
    .const-header {
        flex-direction: column;
        align-items: stretch;
        gap: 10px;
        padding: 10px;
    }
    .const-header-left {
        flex-direction: column;
        align-items: stretch;
    }
    .const-controls {
        flex-wrap: wrap;
        justify-content: space-between;
        gap: 5px;
    }
    .const-btn {
        flex: 1 1 45%; /* Кнопки в два столбца */
        font-size: 0.75rem;
        padding: 8px 4px;
    }
    .const-modal {
        width: 95%;
    }
}
</style>

<!-- Динамические списки автоподстановки (datalist) -->
<datalist id="datalist-node-id"></datalist>
<datalist id="datalist-node-name"></datalist>
<datalist id="datalist-node-op"></datalist>

<div class="constructor-container">
    <!-- Левая панель свойств выбранного блока -->
    <div class="const-sidebar" id="sidebar">
        <div class="sidebar-header">
            <span>⚙️ Параметры блока</span>
            <span id="sidebar-close-btn" style="cursor: pointer; display: none; color: #f44336;" onclick="deselectAllNodes()">✕</span>
        </div>
        <div class="sidebar-content" id="sidebar-content">
            <div class="sidebar-placeholder">
                Выберите деталь на холсте, чтобы настроить её свойства
            </div>
        </div>
    </div>

    <!-- Основная правая область с холстом и кнопками -->
    <div class="const-main-area">
        <div class="const-header">
            <div class="const-header-left">
                <h3>🔨 Конструктор техкарт v4.0</h3>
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
    const sidebarContent = document.getElementById('sidebar-content');
    const sidebarCloseBtn = document.getElementById('sidebar-close-btn');

    let blockCount = 0;
    let connections = [];
    let activeConnectionSource = null;
    let selectedNodeId = null;

    let scale = 1.0;
    let panX = 0;
    let panY = 0;
    let isPanning = false;
    let startX, startY;

    // Хранилище оперативных данных блоков для легкого рендеринга и работы сайдбара
    let blocksRegistry = {};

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
            deselectAllNodes();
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
    // УПРАВЛЕНИЕ DATALISTS (Автоподстановка)
    // ==========================================
    function rebuildDatalists() {
        const ids = new Set();
        const names = new Set();
        const ops = new Set();

        Object.values(blocksRegistry).forEach(block => {
            if (block.id) ids.add(block.id);
            if (block.name) names.add(block.name);
            if (block.operation) ops.add(block.operation);
        });

        // Заполняем datalist для ID деталей
        const dlId = document.getElementById('datalist-node-id');
        dlId.innerHTML = Array.from(ids).map(val => `<option value="${val}">`).join('');

        // Заполняем datalist для названий деталей
        const dlName = document.getElementById('datalist-node-name');
        dlName.innerHTML = Array.from(names).map(val => `<option value="${val}">`).join('');

        // Заполняем datalist для наименований операций
        const dlOp = document.getElementById('datalist-node-op');
        dlOp.innerHTML = Array.from(ops).map(val => `<option value="${val}">`).join('');
    }

    // ==========================================
    // СОЗДАНИЕ И УПРАВЛЕНИЕ БЛОКАМИ
    // ==========================================
    window.addBlock = function(x = 100, y = 100, data = null) {
        blockCount++;
        const id = data ? data.id : `node_${blockCount}`;
        
        // Регистрируем свойства нового блока в памяти.
        // ВАЖНО: если блок создаётся с нуля (data === null) — все поля, КРОМЕ id,
        // остаются пустыми, а не с "удобными" дефолтами. Так пользователь гарантированно
        // заполнит их сам, а не унесёт в сохранённую структуру незамеченный дефолт
        // (например, output_ratio=1 или operation="Операция", которые никто не менял).
        blocksRegistry[id] = {
            id: id,
            name: data ? data.name : '',
            type: data ? data.type : '',
            workshop: data ? data.workshop : '',
            operation: data ? data.operation : '',
            output_ratio: data && data.output_ratio !== undefined ? data.output_ratio : '',
            execution_time: data && data.execution_time !== undefined ? data.execution_time : '',
            input_items: data ? data.input_items : []
        };

        const node = document.createElement('div');
        node.className = 'node';
        node.id = id;
        node.style.left = `${x}px`;
        node.style.top = `${y}px`;
    
        node.innerHTML = `
            <div class="node-title">${id}</div>
            <div class="node-subtext" id="subtext-${id}">${blocksRegistry[id].name || '(без имени)'}</div>
            <div class="connector-dot output-dot" onclick="event.stopPropagation(); handleConnectClick('${id}', 'out')"></div>
            <div class="connector-dot input-dot" onclick="event.stopPropagation(); handleConnectClick('${id}', 'in')"></div>
        `;
    
        workspace.appendChild(node);
        makeDraggable(node);
        
        // Клик по блоку открывает его параметры в сайдбаре
        node.addEventListener('click', (e) => {
            e.stopPropagation();
            selectNode(id);
        });

        rebuildDatalists();
        drawConnections();
        
        // Сразу выделяем только что созданный блок
        selectNode(id);
    };

    // Выделение блока на холсте
    window.selectNode = function(id) {
        deselectAllNodes();
        selectedNodeId = id;
        
        const nodeEl = document.getElementById(id);
        if (nodeEl) {
            nodeEl.classList.add('active-selected');
        }
        
        sidebarCloseBtn.style.display = 'block';
        renderSidebar();
    };

    // Снятие выделения со всех блоков
    window.deselectAllNodes = function() {
        document.querySelectorAll('.node').forEach(node => {
            node.classList.remove('active-selected');
        });
        selectedNodeId = null;
        sidebarCloseBtn.style.display = 'none';
        sidebarContent.innerHTML = `
            <div class="sidebar-placeholder">
                Выберите деталь на холсте, чтобы настроить её свойства
            </div>
        `;
    };

    // Рендеринг интерфейса в боковой панели
    function renderSidebar() {
        if (!selectedNodeId || !blocksRegistry[selectedNodeId]) return;

        const block = blocksRegistry[selectedNodeId];

		let workshopOptions = '';
		        if (Array.isArray(workshopsDb) && workshopsDb.length > 0) {
		            
		            // 1. Проверяем, пустое ли сейчас значение цеха (учитываем и '' и ' ' и null)
		            const isNoneSelected = (!block.workshop || block.workshop.trim() === '') ? 'selected' : '';
		            
		            // 2. ДОБАВЛЯЕМ ПУСТУЮ ОПЦИЮ В САМОЕ НАЧАЛО
		            workshopOptions += `<option value=" " disabled ${isNoneSelected}>-- Выберите цех --</option>`;
		
		            workshopsDb.forEach(ws => {
		                const isSelected = (block.workshop == ws.id || block.workshop === ws.name) ? 'selected' : '';
		                workshopOptions += `<option value="${ws.id}" ${isSelected}>${ws.name}</option>`;
		            });
		        } else {
		            workshopOptions = `<option value=" " disabled selected>Нет доступных цехов</option>`;
		        }

        // Поиск входящих связей для отображения расходов сырья
        const incomingLinks = connections.filter(c => c.to === selectedNodeId).map(c => c.from);
        let inputsHtml = '';
        
        if (incomingLinks.length > 0) {
            inputsHtml += '<label style="color: #4fc3f7; margin-top: 15px;">Расход входящих деталей (на 1 ед.):</label>';
            incomingLinks.forEach(sourceId => {
                let qty = 1.0;
                const found = block.input_items ? block.input_items.find(i => i.item_id === sourceId) : null;
                if (found) qty = found.qty_per_unit;

                inputsHtml += `
                    <div style="display: flex; align-items: center; gap: 8px; margin-top: 5px;">
                        <span style="font-size: 0.8rem; color: #aaa; text-overflow: ellipsis; overflow: hidden; white-space: nowrap; width: 110px;" title="${sourceId}">${sourceId}:</span>
                        <input type="number" step="any" class="sidebar-input-qty" data-source-id="${sourceId}" value="${qty}" 
                               style="flex: 1; padding: 4px 6px;" oninput="updateBlockInputs()">
                    </div>
                `;
            });
        }

        sidebarContent.innerHTML = `
            <div>
                <label>ID детали (системный код)</label>
                <input type="text" id="sb-id" value="${block.id}" list="datalist-node-id" onchange="updateBlockId(this.value)">

                <label>Название детали/узла</label>
                <input type="text" id="sb-name" value="${block.name}" list="datalist-node-name" oninput="updateBlockField('name', this.value)">
                
                <label>Тип номенклатуры</label>
                <select id="sb-type" onchange="updateBlockField('type', this.value)">
                    <option value="raw" ${block.type === 'raw' ? 'selected' : ''}>Сырье (raw)</option>
                    <option value="semi" ${block.type === 'semi' ? 'selected' : ''}>Полуфабрикат (semi)</option>
                    <option value="finished" ${block.type === 'finished' ? 'selected' : ''}>Готовая продукция (finished)</option>
                </select>
    
                <label>Цех обработки</label>
                <select id="sb-workshop" onchange="updateBlockField('workshop', this.value)">
                    ${workshopOptions}
                </select>
    
                <label>Технологическая операция</label>
                <input type="text" id="sb-op" value="${block.operation}" list="datalist-node-op" oninput="updateBlockField('operation', this.value)">
                
                <label>Выход за 1 рабочий цикл (шт)</label>
                <input type="number" step="any" id="sb-out-ratio" value="${block.output_ratio}" oninput="updateBlockField('output_ratio', parseFloat(this.value) || 1.0)">

                <label style="color: #ffb74d;">Норма времени на ед.</label>
                <input type="number" step="1" id="sb-exec-time" value="${block.execution_time}" placeholder="Например: 90" oninput="updateBlockField('execution_time', parseInt(this.value) || 0)">

                <div id="sidebar-inputs-qty-container">
                    ${inputsHtml}
                </div>

                <div style="margin-top: 25px; border-top: 1px solid #2a2a35; padding-top: 15px;">
                    <button class="const-btn danger" style="width: 100%;" onclick="deleteBlock('${block.id}')">🗑️ Удалить этот блок</button>
                </div>
            </div>
        `;
    }

    // Универсальное обновление полей в реестре
    window.updateBlockField = function(field, value) {
        if (!selectedNodeId || !blocksRegistry[selectedNodeId]) return;
        blocksRegistry[selectedNodeId][field] = value;

        // Если поменялось имя, визуально обновляем подпись на самом блоке
        if (field === 'name') {
            const subtextEl = document.getElementById(`subtext-${selectedNodeId}`);
            if (subtextEl) subtextEl.textContent = value;
        }

        rebuildDatalists();
    };

    // Обновление количественных расходов на входящие детали
    window.updateBlockInputs = function() {
        if (!selectedNodeId || !blocksRegistry[selectedNodeId]) return;
        
        const block = blocksRegistry[selectedNodeId];
        block.input_items = [];

        document.querySelectorAll('.sidebar-input-qty').forEach(input => {
            block.input_items.push({
                item_id: input.getAttribute('data-source-id'),
                qty_per_unit: parseFloat(input.value) || 1.0
            });
        });
    };

    // Отдельная обработка изменения ID для синхронизации связей на лету
    window.updateBlockId = function(newId) {
        if (!selectedNodeId) return;
        newId = newId.trim().replace(/\s+/g, '_');

        if (!newId) {
            alert("ID не может быть пустым!");
            document.getElementById('sb-id').value = selectedNodeId;
            return;
        }

        // Если ID совпадает с ДРУГИМ уже существующим блоком (например, выбран
        // прямо из подсказки datalist) — это не повод ни блокировать переименование
        // алертом, ни переключать редактирование на тот, другой блок. Мы остаёмся
        // на ТЕКУЩЕМ блоке (фокус/выделение не трогаем) и просто автоматически
        // делаем ID уникальным, дописывая "*" в конец, пока коллизия не исчезнет.
        while (blocksRegistry[newId] && selectedNodeId !== newId) {
            newId = newId + '*';
        }

        const oldId = selectedNodeId;
        
        // Обновляем DOM узел на холсте
        const node = document.getElementById(oldId);
        if (node) {
            node.id = newId;
            node.querySelector('.node-title').textContent = newId;
            const subtext = node.querySelector('.node-subtext');
            subtext.id = `subtext-${newId}`;
            
            // Перепривязываем событие клика по деталям
            node.setAttribute('onclick', `event.stopPropagation(); selectNode('${newId}')`);
            node.querySelector('.output-dot').setAttribute('onclick', `event.stopPropagation(); handleConnectClick('${newId}', 'out')`);
            node.querySelector('.input-dot').setAttribute('onclick', `event.stopPropagation(); handleConnectClick('${newId}', 'in')`);
        }

        // Обновляем структуру в реестре
        blocksRegistry[newId] = { ...blocksRegistry[oldId], id: newId };
        delete blocksRegistry[oldId];

        // Обновляем связи в массиве связей
        connections.forEach(conn => {
            if (conn.from === oldId) conn.from = newId;
            if (conn.to === oldId) conn.to = newId;
        });

        // КРИТИЧЕСКИ ВАЖНО: связь "кто чей вход" хранится ДВАЖДЫ — в массиве
        // connections (только для отрисовки стрелок) и внутри input_items КАЖДОГО
        // блока-потребителя (это то, что реально уходит на сервер при сохранении).
        // Без этого шага переименование узла оставляет в input_items соседних
        // блоков "призрачную" ссылку на старый ID — она не рисуется на холсте
        // (узла со старым ID больше нет), но при следующем сохранении молча
        // уезжает в routings.json как отдельный, ничем не связанный вход.
        Object.values(blocksRegistry).forEach(block => {
            if (block.input_items) {
                block.input_items.forEach(input => {
                    if (input.item_id === oldId) {
                        input.item_id = newId;
                    }
                });
            }
        });

        selectedNodeId = newId;
        rebuildDatalists();
        drawConnections();
        selectNode(newId);
    };
    
    function makeDraggable(el) {
        let startDragX = 0, startDragY = 0;
        el.onmousedown = (e) => {
            if (e.target.classList.contains('connector-dot')) return;
            e.preventDefault();
            startDragX = e.clientX;
            startDragY = e.clientY;

            // При переносе сразу делаем блок активным
            selectNode(el.id);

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
                    
                    // Обновляем input_items в реестре для синхронизации при первом связывании
                    const targetBlock = blocksRegistry[nodeId];
                    if (targetBlock) {
                        if (!targetBlock.input_items) targetBlock.input_items = [];
                        const inputExists = targetBlock.input_items.some(i => i.item_id === activeConnectionSource);
                        if (!inputExists) {
                            targetBlock.input_items.push({ item_id: activeConnectionSource, qty_per_unit: 1.0 });
                        }
                    }
                    
                    drawConnections();
                }
            }
            document.getElementById(activeConnectionSource).style.borderColor = '';
            activeConnectionSource = null;
        }
    };

window.drawConnections = function() {
        // 1. Динамически подстраиваем размер SVG под реальный размер контента в workspace
        const workspace = document.getElementById('workspace');
        if (workspace && svgCanvas) {
            // Берем максимум между видимой частью и реальным размером скролла (куда уехали блоки)
            const scrollW = Math.max(workspace.clientWidth, workspace.scrollWidth);
            const scrollH = Math.max(workspace.clientHeight, workspace.scrollHeight);
            
            // Задаем SVG точные размеры всей рабочей области в пикселях
            svgCanvas.setAttribute('width', scrollW);
            svgCanvas.setAttribute('height', scrollH);
            
            // Также на всякий случай синхронизируем CSS-свойства
            svgCanvas.style.width = scrollW + 'px';
            svgCanvas.style.height = scrollH + 'px';
        }

        // 2. Очищаем старые пути
        const paths = svgCanvas.querySelectorAll('path');
        paths.forEach(p => p.remove());

        // 3. Отрисовываем связи
        connections.forEach(conn => {
            const fromEl = document.getElementById(conn.from);
            const toEl = document.getElementById(conn.to);
            if (!fromEl || !toEl) return;

			const fromX = fromEl.offsetLeft + fromEl.offsetWidth + 6;
            const fromY = fromEl.offsetTop + (fromEl.offsetHeight / 2);

            const toX = toEl.offsetLeft - 6;
            const toY = toEl.offsetTop + (toEl.offsetHeight / 2);

            // --- УМНЫЙ РАСЧЕТ КОНТРОЛЬНЫХ ТОЧЕК ---
            // Базовое расстояние по горизонтали
            const dx = toX - fromX; 
            
            // Если целевой блок правее стартового (нормальный ход схемы)
            // Ограничиваем изгиб минимум 40px и максимум 150px, чтобы линии не превращались в петли
            let controlDist = Math.min(Math.max(dx * 0.5, 40), 150);
            
            // Если целевой блок оказался ЛЕВЕЕ стартового (обратная связь или блоки перепутаны местами)
            if (dx < 0) {
                // Делаем S-образный мягкий обход, направляя контрольные точки в правильные стороны коннекторов
                controlDist = Math.min(Math.max(Math.abs(dx) * 0.5, 80), 200);
            }

            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', `M ${fromX} ${fromY} C ${fromX + controlDist} ${fromY}, ${toX - controlDist} ${toY}, ${toX} ${toY}`);
            // --------------------------------------
            path.setAttribute('stroke', '#4caf50');
            path.setAttribute('stroke-width', '3');
            path.setAttribute('fill', 'none');
            path.setAttribute('marker-end', 'url(#arrow)');
            
            path.style.cursor = 'pointer';
            path.style.pointerEvents = 'stroke'; 
            
            path.onclick = (e) => {
                e.stopPropagation();
                connections = connections.filter(c => !(c.from === conn.from && c.to === conn.to));
                
                const targetBlock = blocksRegistry[conn.to];
                if (targetBlock && targetBlock.input_items) {
                    targetBlock.input_items = targetBlock.input_items.filter(i => i.item_id !== conn.from);
                }
                
                drawConnections();
                if (selectedNodeId === conn.to) renderSidebar();
            };
            svgCanvas.appendChild(path);
        });

        if (selectedNodeId) {
            renderSidebar();
        }
    };

    window.deleteBlock = function(id) {
        const node = document.getElementById(id);
        if (node) node.remove();
        
        delete blocksRegistry[id];
        connections = connections.filter(c => c.from !== id && c.to !== id);
        
        // Прочищаем input_items у других деталей
        Object.values(blocksRegistry).forEach(block => {
            if (block.input_items) {
                block.input_items = block.input_items.filter(i => i.item_id !== id);
            }
        });

        if (selectedNodeId === id) {
            deselectAllNodes();
        }
        
        rebuildDatalists();
        drawConnections();
    };

    window.clearWorkspace = function() {
        document.querySelectorAll('.node').forEach(n => n.remove());
        connections = [];
        blocksRegistry = {};
        blockCount = 0;
        deselectAllNodes();
        rebuildDatalists();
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
            const blockData = blocksRegistry[id];
            if (!blockData) return;

            payload.items.push({ 
                id: id, 
                name: blockData.name, 
                type: blockData.type, 
                workshop_id: blockData.workshop 
            });
            
            payload.layout[id] = { 
                x: parseInt(n.style.left) || 0, 
                y: parseInt(n.style.top) || 0 
            };
    
            payload.routings.push({
                product_id: id,
                workshop: blockData.workshop,
                operation: blockData.operation,
                output_ratio: blockData.output_ratio,
                execution_time: blockData.execution_time, // Внедренное время выполнения (сек)
                input_items: blockData.input_items || []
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
                alert('🎉 ' + (data.message || `Структура успешно сохранена в db_json/${folderName}/`));
                // --- ДИНАМИЧЕСКОЕ ОБНОВЛЕНИЕ СПИСКА ЗАГРУЗКИ ---
                                const select = document.getElementById('structureFolderSelect');
                                if (select) {
                                    // Проверяем, нет ли уже такой папки в списке
                                    let exists = false;
                                    for (let i = 0; i < select.options.length; i++) {
                                        if (select.options[i].value === folderName) {
                                            exists = true;
                                            break;
                                        }
                                    }
                                    // Если папка новая — добавляем её в выпадающий список
                                    if (!exists) {
                                        // Если до этого список был пуст и висела заглушка "Нет сохраненных структур"
                                        if (select.options.length === 1 && select.options[0].disabled && select.options[0].value === "") {
                                            select.innerHTML = '<option value="" disabled>-- Выберите папку --</option>';
                                        }
                                        const option = document.createElement('option');
                                        option.value = folderName;
                                        option.textContent = folderName;
                                        select.appendChild(option);
                                    }
                                    // Сразу ставим её выбранной по умолчанию для удобства следующей загрузки
                                    select.value = folderName;
                                }
                                // -----------------------------------------------
            } else {
                alert('❌ Ошибка: ' + data.message);
            }
        })
        .catch(err => alert('❌ Сетевая ошибка: ' + err));
    };

    // ==========================================
    // ЗАГРУЗКА СТРУКТУРЫ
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
                    execution_time: route.execution_time !== undefined ? route.execution_time : 0, // Загрузка времени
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

            // Перерисовываем связи и автоподстановку
            rebuildDatalists();
            drawConnections();
            closeLoadModal();
            deselectAllNodes();
            
            // Сброс скролла
            scale = 1.0; panX = 0; panY = 0;
            updateTransform();
            
            alert(`📂 Структура "${folder}" успешно загружена!`);
        })
        .catch(err => alert('❌ Ошибка сети при загрузке: ' + err));
    };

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
enableTouchConversion('viewport');   // Для файла constructor.php
</script>
