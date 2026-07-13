<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user'])) {
    exit('Доступ запрещен');
}

$user_role = $_SESSION['user']['role'] ?? 'worker';
$user_name = $_SESSION['user']['name'] ?? '';

if ($user_role !== 'admin' && $user_name !== 'admin') {
    exit('Доступ разрешен только администраторам');
}

// Загружаем список цехов для формы добавления блоков
global $WORKSHOPS_DB;
?>

<div class="constructor-layout">
    <!-- ЛЕВАЯ ПАНЕЛЬ УПРАВЛЕНИЯ -->
    <div class="constructor-sidebar">
        
        <!-- ПЕРЕКЛЮЧАТЕЛЬ РЕЖИМА -->
        <div class="mode-switch-container">
            <button id="btn-mode-editor" class="mode-switch-btn active" onclick="setConstructorMode('editor')">🛠️ Конструктор</button>
            <button id="btn-mode-monitor" class="mode-switch-btn" onclick="setConstructorMode('monitor')">📈 Монитор</button>
        </div>

        <!-- КАРТОЧКА: СПИСОК ПРОЕКТОВ -->
        <div class="card" style="margin-bottom: 0;">
            <h3>Проекты румбоксов</h3>
            <div id="roombox-list" style="max-height: 200px; overflow-y: auto; margin-bottom: 15px;">
                <!-- Заполняется динамически -->
                <p style="color: var(--text-muted); font-size: 0.85rem; text-align: center;">Загрузка проектов...</p>
            </div>
            
            <div style="display: flex; gap: 8px;">
                <button class="btn btn-success" style="flex: 1; padding: 10px; font-size: 0.85rem;" onclick="createNewRoomboxPrompt()">➕ Новый проект</button>
            </div>
        </div>

        <!-- КАРТОЧКА: РЕДАКТИРОВАНИЕ ПРОЕКТА (Только в режиме редактора) -->
        <div id="card-editor-settings" class="card" style="display: block;">
            <h3>Настройки проекта</h3>
            <div id="project-meta-form" style="display: none;">
                <label for="project-name-input">Название румбокса:</label>
                <input type="text" id="project-name-input" placeholder="Например: Румбокс Кофейня" oninput="updateActiveRoomboxName(this.value)">
                
                <div style="display: flex; gap: 8px; margin-top: 10px;">
                    <button class="btn btn-success" style="flex: 1; padding: 10px;" onclick="saveActiveRoombox()">💾 Сохранить</button>
                    <button class="btn btn-secondary" style="background-color: var(--danger); color: #fff; padding: 10px;" onclick="deleteActiveRoombox()" title="Удалить румбокс">❌ Удалить</button>
                </div>
                
                <hr style="border:0; border-top:1px solid var(--border-color); margin: 15px 0;">
                
                <!-- ДОБАВЛЕНИЕ БЛОКА -->
                <h4>Добавить элемент</h4>
                <form id="add-block-form" onsubmit="event.preventDefault(); addNewBlock();">
                    <label for="block-name-input">Название детали/материала:</label>
                    <input type="text" id="block-name-input" required placeholder="Например: Картон А4" autocomplete="off" list="all-db-items-list">
                    
                    <label for="block-workshop-select">Ответственный цех:</label>
                    <select id="block-workshop-select" required>
                        <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                            <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($info['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    
                    <button type="submit" class="btn btn-secondary" style="width: 100%; margin-top: 5px;">➕ Добавить блок</button>
                </form>
            </div>
            <div id="project-meta-empty" style="color: var(--text-muted); font-size: 0.85rem; text-align: center;">
                Выберите или создайте проект, чтобы начать проектирование.
            </div>
        </div>

        <!-- КАРТОЧКА: НАСТРОЙКИ ВЫБРАННОГО БЛОКА (В режиме редактора) -->
        <div id="card-block-settings" class="card" style="display: none;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                <h3>Параметры блока</h3>
                <button style="background:none; border:none; color:var(--text-muted); cursor:pointer; font-size: 16px;" onclick="deselectBlock()">✕</button>
            </div>
            <label for="edit-block-name">Название детали:</label>
            <input type="text" id="edit-block-name" oninput="updateSelectedBlockName(this.value)">

            <label for="edit-block-workshop">Цех / Участок:</label>
            <select id="edit-block-workshop" onchange="updateSelectedBlockWorkshop(this.value)">
                <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                    <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($info['name']); ?></option>
                <?php endforeach; ?>
            </select>

            <button class="btn" style="width:100%; background-color: var(--danger); color: #fff; margin-top: 10px;" onclick="deleteSelectedBlock()">❌ Удалить блок</button>
        </div>

        <!-- КАРТОЧКА: ИНСТРУКЦИЯ -->
        <div class="card">
            <h3>💡 Справка по управлению</h3>
            <div id="help-text-editor" style="font-size: 0.8rem; color: var(--text-muted); line-height: 1.5;">
                <ul style="padding-left: 15px; margin: 0;">
                    <li>Перетаскивайте блоки мышкой для изменения схемы.</li>
                    <li>Нажмите на <b>синий кружок</b> справа на блоке и потяните стрелку к другому блоку, чтобы связать их.</li>
                    <li>Кликните по блоку, чтобы отредактировать его параметры в панели.</li>
                    <li>Дважды кликните по <b>стрелке</b>, чтобы удалить связь.</li>
                </ul>
            </div>
            <div id="help-text-monitor" style="display: none; font-size: 0.8rem; color: var(--text-muted); line-height: 1.5;">
                <ul style="padding-left: 15px; margin: 0;">
                    <li>Интерактивная схема производства румбокса.</li>
                    <li>Внутри блоков отображается <b>текущий остаток</b> в цеху.</li>
                    <li>Нажмите на любой блок, чтобы увидеть подробный отчет по детали и быстро перейти к редактированию в базе.</li>
                </ul>
            </div>
        </div>

    </div>

    <!-- ПРАВАЯ ЧАСТЬ: ИНТЕРАКТИВНЫЙ SVG ХОЛСТ -->
    <div class="constructor-canvas-container">
        
        <svg id="constructor-svg" class="constructor-svg">
            <defs>
                <!-- Сетка фона -->
                <pattern id="grid-pattern" width="30" height="30" patternUnits="userSpaceOnUse">
                    <circle class="grid-dot" cx="1.5" cy="1.5" r="1.5" />
                </pattern>
                
                <!-- Маркеры стрелок -->
                <marker id="arrowhead" viewBox="0 0 10 10" refX="17" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
                    <path d="M 0 1 L 10 5 L 0 9 z" fill="#64748b" />
                </marker>
                <marker id="arrowhead-hover" viewBox="0 0 10 10" refX="17" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
                    <path d="M 0 1 L 10 5 L 0 9 z" fill="#3b82f6" />
                </marker>
            </defs>
            
            <!-- Задний фон-сетка (Добавлен явный ID) -->
            <rect id="constructor-grid-bg" width="100%" height="100%" fill="url(#grid-pattern)" />
            
            <!-- Группы элементов (Исправлен ID wievport -> viewport) -->
			<g id="viewport">
            	<g id="svg-connections"></g>
            	<g id="svg-blocks"></g>
            
            	<!-- Временная линия связи при рисовании -->
            	<path id="svg-temp-line" class="floating-link-line" d="" style="display: none;" />
			</g>
        </svg>

        <!-- ВСПЛЫВАЮЩИЙ ПОПОВЕР ДЛЯ МОНИТОРА -->
        <div id="monitor-popover" class="constructor-popover">
            <button class="popover-close" onclick="closePopover()">✕</button>
            <div id="popover-workshop-badge" class="popover-header"></div>
            <div id="popover-item-name" class="popover-title">Название детали</div>
            <div class="popover-qty-row">
                <span>Баланс склада:</span>
                <strong id="popover-qty-val" class="count-highlight" style="font-size: 13px;">0 шт.</strong>
            </div>
            <div style="margin-top: 12px; display: flex; gap: 8px;">
                <button class="btn btn-secondary" style="width: 100%; padding: 8px; font-size: 0.8rem;" id="popover-edit-db-btn">✏️ Редактировать в базе</button>
            </div>
        </div>

    </div>
</div>

<!-- Браузерный автокомплит для имен деталей -->
<datalist id="all-db-items-list"></datalist>

<script>
// ЦВЕТА ЦЕХОВ ДЛЯ SVG РЕНДЕРИНГА
const WORKSHOP_THEMES = {
    1: { color: '#f59e0b', name: 'Участок сборки' },      // Янтарный
    2: { color: '#3b82f6', name: 'Склад комплектующих' }, // Синий
    3: { color: '#ef4444', name: 'Лазерная резка' },      // Красный
    4: { color: '#a855f7', name: 'УФ печать' },          // Фиолетовый
    5: { color: '#10b981', name: '3D печать' }            // Зеленый
};

// СОСТОЯНИЕ КОНСТРУКТОРА
let constructorState = {
    mode: 'editor', // 'editor' | 'monitor'
    roomboxes: [],
    activeRoomboxId: null,
    blocks: [],
    connections: [],
    stocks: {}, // { workshop_id: { item_name: count } }
    
    // Вспомогательные переменные для Drag-and-Drop
    draggedBlockId: null,
    dragOffset: { x: 0, y: 0 },
    
    // Вспомогательные переменные для связывания
    linkingSourceBlockId: null,
    
    // Выбранный блок в редакторе
    selectedBlockId: null,
    
    // МАСШТАБ И СДВИГ КАРТЫ
    zoom: 1,
    pan: { x: 0, y: 0 },
    isPanDragging: false,
    panStart: { x: 0, y: 0 }
};

// Инициализация при загрузке компонента
document.addEventListener('DOMContentLoaded', () => {
    initConstructor();
});

if (document.readyState === 'interactive' || document.readyState === 'complete') {
    initConstructor();
}

function initConstructor() {
    if (window.constructorInitialized) return;
    window.constructorInitialized = true;
    
    loadRoomboxesList();
    loadStocks();
    
    const svg = document.getElementById('constructor-svg');
    
    svg.addEventListener('mousemove', handleSvgMouseMove);
    svg.addEventListener('mouseup', handleSvgMouseUp);
    svg.addEventListener('mouseleave', handleSvgMouseLeave);
    
    // Фикс: Клик по фону теперь работает корректно, так как у rect появился нужный ID
    const gridBg = document.getElementById('constructor-grid-bg');
    if (gridBg) {
        gridBg.addEventListener('click', (e) => {
            closePopover();
            deselectBlock();
        });
    }

    // МАСШТАБИРОВАНИЕ КОЛЕСИКОМ
    svg.addEventListener('wheel', (e) => {
        e.preventDefault();
        
        const zoomSpeed = 0.05;
        const oldZoom = constructorState.zoom;
        
        if (e.deltaY < 0) {
            constructorState.zoom = Math.min(2, constructorState.zoom + zoomSpeed);
        } else {
            constructorState.zoom = Math.max(0.2, constructorState.zoom - zoomSpeed);
        }
        
        const rect = svg.getBoundingClientRect();
        const mouseX = e.clientX - rect.left;
        const mouseY = e.clientY - rect.top;
        
        constructorState.pan.x = mouseX - (mouseX - constructorState.pan.x) * (constructorState.zoom / oldZoom);
        constructorState.pan.y = mouseY - (mouseY - constructorState.pan.y) * (constructorState.zoom / oldZoom);
        
        applyViewportTransform();
    });

    // ПАНОРАМИРОВАНИЕ (Средняя кнопка или левая кнопка по фону)
    svg.addEventListener('mousedown', (e) => {
        if (e.button === 1 || (e.button === 0 && e.target.id === 'constructor-grid-bg')) {
            constructorState.isPanDragging = true;
            constructorState.panStart.x = e.clientX - constructorState.pan.x;
            constructorState.panStart.y = e.clientY - constructorState.pan.y;
            svg.style.cursor = 'grabbing';
            e.preventDefault();
        }
    });
}

function applyViewportTransform() {
    const viewport = document.getElementById('viewport'); // Фикс: теперь совпадает с HTML
    if (viewport) {
        viewport.setAttribute('transform', `translate(${constructorState.pan.x}, ${constructorState.pan.y}) scale(${constructorState.zoom})`);
    }
    
    const gridPattern = document.getElementById('grid-pattern');
    if (gridPattern) {
        gridPattern.setAttribute('patternTransform', `translate(${constructorState.pan.x}, ${constructorState.pan.y}) scale(${constructorState.zoom})`);
    }
}

function getLocalCoords(clientX, clientY) {
    const svg = document.getElementById('constructor-svg');
    const rect = svg.getBoundingClientRect();
    return {
        x: (clientX - rect.left - constructorState.pan.x) / constructorState.zoom,
        y: (clientY - rect.top - constructorState.pan.y) / constructorState.zoom
    };
}

// Загрузить список румбоксов
function loadRoomboxesList() {
    fetch('index.php?constructor_api=get_roomboxes')
        .then(res => res.json())
        .then(data => {
            constructorState.roomboxes = Array.isArray(data) ? data : [];
            renderRoomboxList();
            if (constructorState.roomboxes.length > 0 && !constructorState.activeRoomboxId) {
                selectRoombox(constructorState.roomboxes[0].id);
            }
        })
        .catch(err => console.error("Ошибка загрузки румбоксов:", err));
}

// Загрузить запасы со складов
function loadStocks() {
    fetch('index.php?constructor_api=get_stocks')
        .then(res => res.json())
        .then(data => {
            constructorState.stocks = data || {};
            populateDatalist();
            if (constructorState.activeRoomboxId) {
                drawDiagram();
            }
        })
        .catch(err => console.error("Ошибка загрузки остатков:", err));
}

function populateDatalist() {
    const list = document.getElementById('all-db-items-list');
    if (!list) return;
    list.innerHTML = '';
    const uniqueItems = new Set();
    
    Object.values(constructorState.stocks).forEach(wsDb => {
        Object.keys(wsDb).forEach(itemName => {
            uniqueItems.add(itemName);
        });
    });
    
    uniqueItems.forEach(item => {
        const option = document.createElement('option');
        option.value = item;
        list.appendChild(option);
    });
}

function renderRoomboxList() {
    const container = document.getElementById('roombox-list');
    if (!container) return;
    
    if (constructorState.roomboxes.length === 0) {
        container.innerHTML = '<p style="color: var(--text-muted); font-size: 0.85rem; text-align: center; padding: 10px;">Проектов пока нет</p>';
        return;
    }
    
    container.innerHTML = '';
    constructorState.roomboxes.forEach(rb => {
        const row = document.createElement('div');
        row.className = `roombox-list-row ${constructorState.activeRoomboxId === rb.id ? 'active' : ''}`;
        row.onclick = () => selectRoombox(rb.id);
        
        row.innerHTML = `
            <span style="font-weight: 600; font-size: 0.9rem;">📦 ${escapeHtml(rb.name)}</span>
            <span style="color: var(--text-muted); font-size: 0.75rem;">${rb.blocks ? rb.blocks.length : 0} бл.</span>
        `;
        container.appendChild(row);
    });
}

function setConstructorMode(mode) {
    constructorState.mode = mode;
    
    document.getElementById('btn-mode-editor').classList.toggle('active', mode === 'editor');
    document.getElementById('btn-mode-monitor').classList.toggle('active', mode === 'monitor');
    
    document.getElementById('card-editor-settings').style.display = (mode === 'editor') ? 'block' : 'none';
    if (mode === 'monitor') {
        document.getElementById('card-block-settings').style.display = 'none';
        loadStocks();
    }
    
    document.getElementById('help-text-editor').style.display = (mode === 'editor') ? 'block' : 'none';
    document.getElementById('help-text-monitor').style.display = (mode === 'monitor') ? 'block' : 'none';
    
    closePopover();
    deselectBlock();
    drawDiagram();
}

function selectRoombox(id) {
    constructorState.activeRoomboxId = id;
    const rb = constructorState.roomboxes.find(x => x.id === id);
    
    if (rb) {
        constructorState.blocks = JSON.parse(JSON.stringify(rb.blocks || []));
        constructorState.connections = JSON.parse(JSON.stringify(rb.connections || []));
        
        document.getElementById('project-meta-form').style.display = 'block';
        document.getElementById('project-meta-empty').style.display = 'none';
        document.getElementById('project-name-input').value = rb.name;
    } else {
        constructorState.blocks = [];
        constructorState.connections = [];
        document.getElementById('project-meta-form').style.display = 'none';
        document.getElementById('project-meta-empty').style.display = 'block';
    }
    
    deselectBlock();
    closePopover();
    renderRoomboxList();
    drawDiagram();
}

function createNewRoomboxPrompt() {
    const name = prompt("Введите название нового румбокса:");
    if (!name || name.trim() === '') return;
    
    const newRb = {
        name: name.trim(),
        blocks: [],
        connections: []
    };
    
    fetch('index.php?constructor_api=save_roombox', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(newRb)
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            newRb.id = data.id;
            constructorState.roomboxes.push(newRb);
            selectRoombox(data.id);
        } else {
            alert("Ошибка сохранения: " + data.error);
        }
    })
    .catch(err => alert("Ошибка при создании румбокса"));
}

function saveActiveRoombox() {
    if (!constructorState.activeRoomboxId) return;
    
    const rb = constructorState.roomboxes.find(x => x.id === constructorState.activeRoomboxId);
    if (!rb) return;
    
    rb.blocks = constructorState.blocks;
    rb.connections = constructorState.connections;
    
    fetch('index.php?constructor_api=save_roombox', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(rb)
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert("Проект румбокса успешно сохранен! Новые элементы добавлены по базам.");
            loadRoomboxesList();
            loadStocks();
        } else {
            alert("Ошибка сохранения: " + data.error);
        }
    })
    .catch(err => alert("Ошибка при отправке запроса"));
}

function deleteActiveRoombox() {
    if (!constructorState.activeRoomboxId) return;
    if (!confirm("Вы действительно хотите удалить весь этот проект румбокса?")) return;
    
    fetch('index.php?constructor_api=delete_roombox', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: constructorState.activeRoomboxId })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            constructorState.roomboxes = constructorState.roomboxes.filter(x => x.id !== constructorState.activeRoomboxId);
            constructorState.activeRoomboxId = null;
            if (constructorState.roomboxes.length > 0) {
                selectRoombox(constructorState.roomboxes[0].id);
            } else {
                selectRoombox(null);
            }
        } else {
            alert("Ошибка удаления: " + data.error);
        }
    })
    .catch(err => alert("Ошибка при удалении"));
}

function updateActiveRoomboxName(name) {
    if (!constructorState.activeRoomboxId) return;
    const rb = constructorState.roomboxes.find(x => x.id === constructorState.activeRoomboxId);
    if (rb) {
        rb.name = name;
        renderRoomboxList();
    }
}

function addNewBlock() {
    if (!constructorState.activeRoomboxId) return;
    
    const nameInput = document.getElementById('block-name-input');
    const wsSelect = document.getElementById('block-workshop-select');
    
    const name = nameInput.value.trim();
    const workshop = parseInt(wsSelect.value);
    
    if (name === '') return;
    
    const blockId = 'b_' + Date.now() + '_' + Math.floor(Math.random()*1000);
    
    const x = 100 + Math.random() * 80;
    const y = 150 + Math.random() * 80;
    
    const newBlock = {
        id: blockId,
        name: name,
        workshop: workshop,
        x: Math.round(x / 10) * 10,
        y: Math.round(y / 10) * 10
    };
    
    constructorState.blocks.push(newBlock);
    nameInput.value = '';
    drawDiagram();
}

function deleteConnection(fromId, toId) {
    if (constructorState.mode !== 'editor') return;
    if (confirm("Удалить эту связь?")) {
        constructorState.connections = constructorState.connections.filter(c => !(c.from === fromId && c.to === toId));
        drawDiagram();
    }
}

// ОТРИСОВКА СХЕМЫ
function drawDiagram() {
    const svg = document.getElementById('constructor-svg');
    const blocksGroup = document.getElementById('svg-blocks');
    const connGroup = document.getElementById('svg-connections');
    
    if (!svg || !blocksGroup || !connGroup) return;
    
    blocksGroup.innerHTML = '';
    connGroup.innerHTML = '';
    
    if (!constructorState.activeRoomboxId) return;
    
    const blockWidth = 170;
    const blockHeight = 70;
    
    // 1. Рисуем связи
    constructorState.connections.forEach(conn => {
        const fromBlock = constructorState.blocks.find(b => b.id === conn.from);
        const toBlock = constructorState.blocks.find(b => b.id === conn.to);
        
        if (fromBlock && toBlock) {
            const x1 = fromBlock.x + blockWidth;
            const y1 = fromBlock.y + (blockHeight / 2);
            const x2 = toBlock.x;
            const y2 = toBlock.y + (blockHeight / 2);
            
            const cp1x = x1 + 60;
            const cp1y = y1;
            const cp2x = x2 - 60;
            const cp2y = y2;
            const dPath = `M ${x1} ${y1} C ${cp1x} ${cp1y}, ${cp2x} ${cp2y}, ${x2} ${y2}`;
            
            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', dPath);
            path.setAttribute('class', 'svg-arrow-line');
            path.setAttribute('marker-end', 'url(#arrowhead)');
            
            if (constructorState.mode === 'editor') {
                path.setAttribute('title', 'Дважды кликните для удаления связи');
                path.addEventListener('dblclick', (e) => {
                    e.stopPropagation();
                    deleteConnection(conn.from, conn.to);
                });
                
                path.addEventListener('mouseenter', () => {
                    path.setAttribute('marker-end', 'url(#arrowhead-hover)');
                });
                path.addEventListener('mouseleave', () => {
                    path.setAttribute('marker-end', 'url(#arrowhead)');
                });
            }
            connGroup.appendChild(path);
        }
    });
    
    // 2. Рисуем блоки
    constructorState.blocks.forEach(block => {
        const theme = WORKSHOP_THEMES[block.workshop] || { color: '#64748b', name: 'Склад' };
        
        const group = document.createElementNS('http://www.w3.org/2000/svg', 'g');
        group.setAttribute('class', 'svg-block-group');
        if (block.id === constructorState.selectedBlockId) {
            group.classList.add('active-block');
        }
        group.setAttribute('transform', `translate(${block.x}, ${block.y})`);
        
        // Фикс: Объединенная и исправленная под Zoom логика mousedown
        if (constructorState.mode === 'editor') {
            group.addEventListener('mousedown', (e) => {
                if (e.button !== 0) return;
                e.stopPropagation();
                
                selectBlock(block.id);
                constructorState.draggedBlockId = block.id;
                
                const localMouse = getLocalCoords(e.clientX, e.clientY);
                constructorState.dragOffset.x = localMouse.x - block.x;
                constructorState.dragOffset.y = localMouse.y - block.y;
            });
        } else {
            group.addEventListener('click', (e) => {
                e.stopPropagation();
                showPopoverForBlock(block, e.clientX, e.clientY);
            });
        }
        
        // Фоновая плашка
        const rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
        rect.setAttribute('x', '0');
        rect.setAttribute('y', '6');
        rect.setAttribute('width', blockWidth.toString());
        rect.setAttribute('height', (blockHeight - 6).toString());
        rect.setAttribute('class', 'svg-block-rect');
        group.appendChild(rect);
        
        // Цветной топ-бар
        const topBar = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
        topBar.setAttribute('x', '0');
        topBar.setAttribute('y', '0');
        topBar.setAttribute('width', blockWidth.toString());
        topBar.setAttribute('height', '6');
        topBar.setAttribute('fill', theme.color);
        topBar.setAttribute('rx', '3');
        topBar.setAttribute('ry', '3');
        group.appendChild(topBar);
        
        // Текст заголовка
        const headerText = document.createElementNS('http://www.w3.org/2000/svg', 'text');
        headerText.setAttribute('x', '12');
        headerText.setAttribute('y', '24');
        headerText.setAttribute('class', 'svg-block-header');
        headerText.textContent = getWorkshopShortName(block.workshop);
        group.appendChild(headerText);
        
        // Текст названия
        const titleText = document.createElementNS('http://www.w3.org/2000/svg', 'text');
        titleText.setAttribute('x', '12');
        titleText.setAttribute('y', '46');
        titleText.setAttribute('class', 'svg-block-title');
        titleText.textContent = truncateString(block.name, 19);
        group.appendChild(titleText);
        
        // Бейдж для Монитора
        if (constructorState.mode === 'monitor') {
            const qty = getStockCount(block.workshop, block.name);
            const badgeColor = qty < 15 ? '#ef4444' : '#10b981';
            
            const badge = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
            badge.setAttribute('x', '112');
            badge.setAttribute('y', '14');
            badge.setAttribute('width', '46');
            badge.setAttribute('height', '18');
            badge.setAttribute('fill', badgeColor);
            badge.setAttribute('class', 'svg-block-qty-badge');
            group.appendChild(badge);
            
            const badgeText = document.createElementNS('http://www.w3.org/2000/svg', 'text');
            badgeText.setAttribute('x', '135');
            badgeText.setAttribute('y', '27');
            badgeText.setAttribute('class', 'svg-block-qty-text');
            badgeText.textContent = `${qty} шт`;
            group.appendChild(badgeText);
        }
        
// Точка связи для Редактора (Исправлено)
        if (constructorState.mode === 'editor') {
            const anchor = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
            anchor.setAttribute('cx', blockWidth.toString());
            anchor.setAttribute('cy', (blockHeight / 2).toString());
            anchor.setAttribute('r', '7');
            anchor.setAttribute('class', 'svg-block-link-anchor');
            
            // Запуск связывания деталей
            anchor.addEventListener('mousedown', (e) => {
                if (e.button !== 0) return;
                e.stopPropagation();
                e.preventDefault();
                
                // Переводим в глобальный статус связывания
                constructorState.linkingSourceBlockId = block.id;
            });
            
            group.appendChild(anchor);
        }        
        blocksGroup.appendChild(group);
    });
}

function getWorkshopShortName(id) {
    switch(id) {
        case 1: return '🛠️ Сборка';
        case 2: return '📦 Склад';
        case 3: return '🔥 Лазер';
        case 4: return '🎨 Печать УФ';
        case 5: return '🤖 3D Печать';
        default: return '⚙️ Цех';
    }
}

function getStockCount(workshopId, itemName) {
    const wsDb = constructorState.stocks[workshopId];
    if (!wsDb) return 0;
    return parseInt(wsDb[itemName] || 0);
}

function truncateString(str, num) {
    if (str.length <= num) return str;
    return str.slice(0, num) + '...';
}

// ==========================================
// DRAG AND DROP / PAN / ZOOM / LINKING
// ==========================================
function handleSvgMouseMove(e) {
    // А. Панорамирование фона
    if (constructorState.isPanDragging) {
        constructorState.pan.x = e.clientX - constructorState.panStart.x;
        constructorState.pan.y = e.clientY - constructorState.panStart.y;
        applyViewportTransform();
        return;
    }

    // Б. Перетаскивание блоков с учётом Zoom и Pan
    if (constructorState.draggedBlockId) {
        const block = constructorState.blocks.find(b => b.id === constructorState.draggedBlockId);
        if (block) {
            const localMouse = getLocalCoords(e.clientX, e.clientY);
            let newX = localMouse.x - constructorState.dragOffset.x;
            let newY = localMouse.y - constructorState.dragOffset.y;
            
            newX = Math.round(newX / 10) * 10;
            newY = Math.round(newY / 10) * 10;
            
            block.x = newX;
            block.y = newY;
            drawDiagram();
        }
        return; // Важно прервать, чтобы не мешать другим режимам
    }
    
    // В. Линия связывания элементов (Исправлено под чистые локальные координаты холста)
    if (constructorState.linkingSourceBlockId) {
        const sourceBlock = constructorState.blocks.find(b => b.id === constructorState.linkingSourceBlockId);
        if (sourceBlock) {
            const localMouse = getLocalCoords(e.clientX, e.clientY);
            const startX = sourceBlock.x + 170; // Конец блока по X
            const startY = sourceBlock.y + 35;  // Центр блока по Y
            
            const tempLine = document.getElementById('svg-temp-line');
            const cp1x = startX + 50;
            const cp1y = startY;
            const cp2x = localMouse.x - 50;
            const cp2y = localMouse.y;
            
            tempLine.setAttribute('d', `M ${startX} ${startY} C ${cp1x} ${cp1y}, ${cp2x} ${cp2y}, ${localMouse.x} ${localMouse.y}`);
            tempLine.style.display = 'block';
        }
    }
}

function handleSvgMouseUp(e) {
    const svg = document.getElementById('constructor-svg');
    
    // Сброс панорамирования
    if (constructorState.isPanDragging) {
        constructorState.isPanDragging = false;
        svg.style.cursor = 'default';
    }

    // Сброс драга блока
    constructorState.draggedBlockId = null;
    
    // Логика успешного создания связи при отпускании мыши
    if (constructorState.linkingSourceBlockId) {
        document.getElementById('svg-temp-line').style.display = 'none';
        
        // Определяем, над каким блоком отпустили мышь (в локальных координатах)
        const localMouse = getLocalCoords(e.clientX, e.clientY);
        const targetBlockId = getBlockAtLocalPosition(localMouse.x, localMouse.y);
        
        // Проверяем: блок найден, и это не тот же самый блок, откуда начали
        if (targetBlockId && targetBlockId !== constructorState.linkingSourceBlockId) {
            const exists = constructorState.connections.some(c => c.from === constructorState.linkingSourceBlockId && c.to === targetBlockId);
            if (!exists) {
                constructorState.connections.push({
                    from: constructorState.linkingSourceBlockId,
                    to: targetBlockId
                });
            }
        }
        
        constructorState.linkingSourceBlockId = null;
        drawDiagram();
    }
}

function handleSvgMouseLeave(e) {
    constructorState.draggedBlockId = null;
    if (constructorState.linkingSourceBlockId) {
        document.getElementById('svg-temp-line').style.display = 'none';
        constructorState.linkingSourceBlockId = null;
        drawDiagram();
    }
}

function getBlockAtLocalPosition(localX, localY) {
    for (let i = constructorState.blocks.length - 1; i >= 0; i--) {
        const b = constructorState.blocks[i];
        if (localX >= b.x && localX <= b.x + 170 && localY >= b.y && localY <= b.y + 70) {
            return b.id;
        }
    }
    return null;
}

function selectBlock(blockId) {
    constructorState.selectedBlockId = blockId;
    const block = constructorState.blocks.find(b => b.id === blockId);
    
    if (block && constructorState.mode === 'editor') {
        document.getElementById('card-block-settings').style.display = 'block';
        document.getElementById('edit-block-name').value = block.name;
        document.getElementById('edit-block-workshop').value = block.workshop;
    } else {
        deselectBlock();
    }
    drawDiagram();
}

function deselectBlock() {
    constructorState.selectedBlockId = null;
    const settingsCard = document.getElementById('card-block-settings');
    if (settingsCard) {
        settingsCard.style.display = 'none';
    }
    document.querySelectorAll('.svg-block-group').forEach(el => el.classList.remove('active-block'));
}

function updateSelectedBlockName(val) {
    if (!constructorState.selectedBlockId) return;
    const block = constructorState.blocks.find(b => b.id === constructorState.selectedBlockId);
    if (block) {
        block.name = val;
        drawDiagram();
    }
}

function updateSelectedBlockWorkshop(val) {
    if (!constructorState.selectedBlockId) return;
    const block = constructorState.blocks.find(b => b.id === constructorState.selectedBlockId);
    if (block) {
        block.workshop = parseInt(val);
        drawDiagram();
    }
}

function deleteSelectedBlock() {
    if (!constructorState.selectedBlockId) return;
    if (confirm("Вы уверены, что хотите удалить этот элемент из схемы?")) {
        const blockId = constructorState.selectedBlockId;
        constructorState.blocks = constructorState.blocks.filter(b => b.id !== blockId);
        constructorState.connections = constructorState.connections.filter(c => c.from !== blockId && c.to !== blockId);
        deselectBlock();
        drawDiagram();
    }
}

function showPopoverForBlock(block, clickX, clickY) {
    const popover = document.getElementById('monitor-popover');
    if (!popover) return;
    
    const theme = WORKSHOP_THEMES[block.workshop] || { color: '#64748b', name: 'Неизвестно' };
    const qty = getStockCount(block.workshop, block.name);
    
    const badge = document.getElementById('popover-workshop-badge');
    badge.textContent = theme.name;
    badge.style.backgroundColor = theme.color;
    
    document.getElementById('popover-item-name').textContent = block.name;
    
    const qtyVal = document.getElementById('popover-qty-val');
    qtyVal.textContent = `${qty} шт.`;
    
    if (qty < 15) {
        qtyVal.style.color = '#ef4444';
        qtyVal.style.background = '#2a1414';
    } else {
        qtyVal.style.color = '#10b981';
        qtyVal.style.background = '#142d24';
    }
    
    const editBtn = document.getElementById('popover-edit-db-btn');
    editBtn.onclick = () => {
        closePopover();
        window.location.href = `index.php?db=${block.workshop}`;
    };
    
    const canvasContainer = document.querySelector('.constructor-canvas-container');
    const containerRect = canvasContainer.getBoundingClientRect();
    
    let leftPos = clickX - containerRect.left - 125;
    let topPos = clickY - containerRect.top - 150;
    
    leftPos = Math.max(10, Math.min(leftPos, containerRect.width - 260));
    topPos = Math.max(10, Math.min(topPos, containerRect.height - 180));
    
    popover.style.left = `${leftPos}px`;
    popover.style.top = `${topPos}px`;
    popover.classList.add('show');
}

function closePopover() {
    const popover = document.getElementById('monitor-popover');
    if (popover) {
        popover.classList.remove('show');
    }
}

function escapeHtml(text) {
    if (!text) return '';
    return text
        .toString()
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}
</script>
