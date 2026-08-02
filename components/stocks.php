<?php
// components/stocks.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user'])) {
    echo "<div class='alert-card danger'>Доступ ограничен. Авторизуйтесь.</div>";
    exit;
}

// 1. Загружаем список цехов из data/workshops.json
$workshopsFile = __DIR__ . '/../data/workshops.json';
$workshops = [];
if (file_exists($workshopsFile)) {
    $workshops = json_decode(file_get_contents($workshopsFile), true) ?: [];
}

// 2. Собираем все остатки со всех цехов
$allStockItems = [];

foreach ($workshops as $ws) {
    $wsId = (string)($ws['id'] ?? '');
    $wsName = $ws['name'] ?? 'Неизвестный цех';
    $dbPathRel = $ws['db'] ?? ''; 

    if (empty($dbPathRel)) continue;

    $fullDbPath = __DIR__ . '/../' . ltrim($dbPathRel, '/');

    if (file_exists($fullDbPath)) {
        $items = json_decode(file_get_contents($fullDbPath), true) ?: [];
        foreach ($items as $item) {
            $allStockItems[] = [
                'id'           => $item['id'] ?? '',
                'name'         => $item['name'] ?? 'Без названия',
                'qty'          => (float)($item['qty'] ?? 0),
                'qty_free'     => (float)($item['qty_free'] ?? 0),
                'workshop_id'  => $wsId,
                'workshop_name'=> $wsName,
            ];
        }
    }
}
?>

<style>
    /* Базовые стили контейнера */
    .stocks-container {
        padding: 15px; 
        color: #f8fafc;
        font-family: system-ui, -apple-system, sans-serif;
    }

    /* Фильтры */
    .filters-container {
        display: flex; 
        gap: 12px; 
        flex-wrap: wrap; 
        margin-bottom: 30px; 
        align-items: center; 
        background: #1e293b; 
        padding: 12px; 
        border-radius: 8px;
        box-shadow: inset 0 2px 4px rgba(0,0,0,0.2);
    }
    .filters-container label {
        font-size: 12px; color: #94a3b8; display: block; margin-bottom: 4px;
    }
    .filters-container select, .filters-container input {
        width: 100%; padding: 10px; border-radius: 6px; background: #0f172a; color: #fff; border: 1px solid #475569; font-size: 14px; box-sizing: border-box;
    }

    /* Стили для секций цехов */
    .workshop-section {
        margin-bottom: 40px;
    }
    .workshop-title {
        color: #38bdf8;
        font-size: 15px;
        font-weight: 700;
        text-transform: uppercase;
        margin-bottom: 12px;
        letter-spacing: 0.5px;
        text-shadow: 0 2px 4px rgba(0,0,0,0.5);
    }
    .workshop-divider {
        height: 1px;
        background: linear-gradient(90deg, #38bdf8 0%, #1e293b 100%);
        margin-bottom: 16px;
        opacity: 0.5;
    }

    /* Сетка карточек */
    .cards-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
        gap: 14px;
    }

    /* Карточка товара с ОБЪЕМОМ (3D эффект) */
    .stock-card {
        background: linear-gradient(180deg, #1e293b 0%, #0f172a 100%);
        border: 1px solid #334155;
        border-top-color: #475569;
        border-radius: 10px;
        padding: 14px;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        min-height: 130px;
        box-shadow: 
            0 4px 6px -1px rgba(0, 0, 0, 0.3),
            0 10px 15px -3px rgba(0, 0, 0, 0.4),
            inset 0 1px 0 rgba(255, 255, 255, 0.05); 
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }
    
    .stock-card:hover {
        transform: translateY(-3px);
        box-shadow: 
            0 6px 8px -1px rgba(0, 0, 0, 0.4),
            0 15px 25px -3px rgba(0, 0, 0, 0.6),
            inset 0 1px 0 rgba(255, 255, 255, 0.1);
    }

    /* Красная карточка для малого остатка */
    .stock-card.low-stock {
        background: linear-gradient(180deg, #2a1114 0%, #17080a 100%);
        border-color: #471a1f;
        border-top-color: #5e242a;
    }
    
    .stock-name {
        color: #f1f5f9;
        font-size: 13.5px;
        font-weight: 600;
        line-height: 1.3;
        margin-bottom: 10px;
        word-wrap: break-word;
        text-shadow: 0 1px 2px rgba(0,0,0,0.6);
    }
    
    /* Вдавленный блок для ID и Резерва */
    .stock-meta-container {
        display: flex;
        flex-direction: column;
        gap: 6px;
        margin-bottom: 12px;
        background: rgba(0, 0, 0, 0.25);
        padding: 8px;
        border-radius: 6px;
        border: 1px solid rgba(255, 255, 255, 0.02);
        box-shadow: inset 0 2px 4px rgba(0,0,0,0.25);
    }
    .stock-meta-item {
        display: flex;
        justify-content: space-between;
        align-items: flex-start; /* Изменено с center, чтобы при переносе текста строка выравнивалась по верхнему краю */
        gap: 8px; /* Гарантированный отступ между лейблом и значением */
        font-size: 11px;
    }
    .stock-meta-item .meta-label {
        color: #64748b;
        flex-shrink: 0; /* Запрещаем сжимать название поля (ID:, Резерв:) */
    }
    .stock-meta-item .meta-value {
        color: #cbd5e1;
        font-family: ui-monospace, monospace;
        text-align: right;
        word-break: break-word; /* Позволяет длинному ID переноситься на новые строки */
        overflow-wrap: anywhere; /* Современное свойство для жесткого переноса длинных строк без пробелов */
    }

    .stock-qty-wrapper {
        margin-top: auto;
    }
    
    .stock-qty {
        color: #ffffff;
        font-size: 22px;
        font-weight: 800;
        line-height: 1;
        text-shadow: 0 2px 4px rgba(0,0,0,0.5);
    }
    .stock-card.low-stock .stock-qty {
        color: #fca5a5;
    }
    
    .stock-qty-unit {
        font-size: 13px;
        font-weight: 500;
        color: #94a3b8;
    }
    .stock-card.low-stock .stock-qty-unit {
        color: #f87171;
    }

    .stock-warning {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        color: #f59e0b;
        font-size: 11px;
        margin-top: 10px;
        font-weight: 600;
        background: rgba(245, 158, 11, 0.1);
        padding: 5px 8px;
        border-radius: 4px;
        border: 1px solid rgba(245, 158, 11, 0.2);
        box-shadow: 0 2px 4px rgba(0,0,0,0.2);
    }

    /* Адаптивность для смартфонов */
    @media (max-width: 768px) {
        .filters-container { flex-direction: column; }
        .filters-container > div { width: 100%; }
        .cards-grid { grid-template-columns: repeat(auto-fill, minmax(45%, 1fr)); }
    }
</style>

<div class="stocks-container">
    <h2>📦 Складские остатки</h2>

    <div class="filters-container">
        <div style="flex: 1; min-width: 180px;">
            <label>Цех / Склад:</label>
            <select id="stock-workshop-filter" onchange="filterAndSortStocks()">
                <option value="all">🌐 Все цеха</option>
                <?php foreach ($workshops as $ws): ?>
                    <option value="<?= htmlspecialchars((string)$ws['id']) ?>">
                        <?= htmlspecialchars($ws['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div style="flex: 2; min-width: 220px;">
            <label>Поиск по наименованию / ID:</label>
            <input type="text" id="stock-search-input" oninput="filterAndSortStocks()" placeholder="Введите название или ID...">
        </div>

        <div style="flex: 1; min-width: 180px;">
            <label>Сортировка (внутри цеха):</label>
            <select id="stock-sort-select" onchange="filterAndSortStocks()">
                <option value="name_asc">Имя (А - Я)</option>
                <option value="name_desc">Имя (Я - А)</option>
                <option value="qty_desc">Остаток (сначала большие)</option>
                <option value="qty_asc">Остаток (сначала меньшие)</option>
            </select>
        </div>
    </div>

    <div id="stocks-grid-container"></div>
    
    <div id="stock-empty-msg" style="display: none; padding: 20px; text-align: center; color: #94a3b8; background: #1e293b; border-radius: 8px; box-shadow: inset 0 2px 4px rgba(0,0,0,0.2);">
        Ничего не найдено по вашему запросу.
    </div>
</div>

<script>
const rawStockData = <?= json_encode($allStockItems, JSON_UNESCAPED_UNICODE) ?>;

function filterAndSortStocks() {
    const selectedWs = document.getElementById('stock-workshop-filter').value;
    const searchQuery = document.getElementById('stock-search-input').value.trim().toLowerCase();
    const sortMode = document.getElementById('stock-sort-select').value;

    let filtered = rawStockData.filter(item => {
        if (selectedWs !== 'all' && item.workshop_id !== selectedWs) return false;
        
        if (searchQuery !== '') {
            const nameMatch = item.name.toLowerCase().includes(searchQuery);
            const idMatch = item.id.toLowerCase().includes(searchQuery);
            if (!nameMatch && !idMatch) return false;
        }
        return true;
    });

    const container = document.getElementById('stocks-grid-container');
    const emptyMsg = document.getElementById('stock-empty-msg');
    container.innerHTML = '';

    if (filtered.length === 0) {
        emptyMsg.style.display = 'block';
        return;
    }
    emptyMsg.style.display = 'none';

    const groups = {};
    filtered.forEach(item => {
        if (!groups[item.workshop_name]) {
            groups[item.workshop_name] = [];
        }
        groups[item.workshop_name].push(item);
    });

    const sortedWsNames = Object.keys(groups).sort((a, b) => a.localeCompare(b, 'ru'));

    sortedWsNames.forEach(wsName => {
        groups[wsName].sort((a, b) => {
            if (sortMode === 'name_asc') return a.name.localeCompare(b.name, 'ru');
            if (sortMode === 'name_desc') return b.name.localeCompare(a.name, 'ru');
            if (sortMode === 'qty_desc') return b.qty_free - a.qty_free;
            if (sortMode === 'qty_asc') return a.qty_free - b.qty_free;
            return 0;
        });

        const section = document.createElement('div');
        section.className = 'workshop-section';

        section.innerHTML = `
            <div class="workshop-title">${escapeHtml(wsName)}</div>
            <div class="workshop-divider"></div>
        `;

        const grid = document.createElement('div');
        grid.className = 'cards-grid';

        groups[wsName].forEach(item => {
            const isLow = item.qty_free <= 0;
            const card = document.createElement('div');
            card.className = `stock-card ${isLow ? 'low-stock' : ''}`;

            let warningHtml = '';
            if (isLow) {
                warningHtml = `
                    <div class="stock-warning">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="#f59e0b" xmlns="http://www.w3.org/2000/svg">
                            <path d="M12 2L1 21H23L12 2ZM11 16V18H13V16H11ZM11 10V14H13V10H11Z"/>
                        </svg>
                        Осталось мало
                    </div>`;
            }

            card.innerHTML = `
                <div class="stock-name">${escapeHtml(item.name)}</div>
                
                <div class="stock-meta-container">
                    <div class="stock-meta-item">
                        <span class="meta-label">ID:</span>
                        <span class="meta-value">${escapeHtml(item.id)}</span>
                    </div>
                    <div class="stock-meta-item">
                        <span class="meta-label">Резерв:</span>
                        <span class="meta-value">${item.qty} шт.</span>
                    </div>
                </div>

                <div class="stock-qty-wrapper">
                    <div class="stock-qty">${item.qty_free} <span class="stock-qty-unit">шт.</span></div>
                    ${warningHtml}
                </div>
            `;
            grid.appendChild(card);
        });

        section.appendChild(grid);
        container.appendChild(section);
    });
}

function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, function(m) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m];
    });
}

document.addEventListener('DOMContentLoaded', () => {
    filterAndSortStocks();
});
</script>
