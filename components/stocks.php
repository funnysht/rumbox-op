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
    $dbPathRel = $ws['db'] ?? ''; // Например "data/assembly.json"

    if (empty($dbPathRel)) continue;

    $fullDbPath = __DIR__ . '/../' . ltrim($dbPathRel, '/');

    if (file_exists($fullDbPath)) {
        $items = json_decode(file_get_contents($fullDbPath), true) ?: [];
        foreach ($items as $item) {
            $allStockItems[] = [
                'id'           => $item['id'] ?? '',
                'name'         => $item['name'] ?? 'Без названия',
                'qty'          => (float)($item['qty'] ?? 0),
                'workshop_id'  => $wsId,
                'workshop_name'=> $wsName,
            ];
        }
    }
}
?>

<div class="stocks-container" style="padding: 15px; color: #f8fafc;">
    <h2>📦 Складские остатки цехов</h2>

    <div style="display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; align-items: center; background: #1e293b; padding: 12px; border-radius: 8px;">
        <div style="flex: 1; min-width: 180px;">
            <label style="font-size: 12px; color: #94a3b8; display: block; margin-bottom: 4px;">Цех / Склад:</label>
            <select id="stock-workshop-filter" onchange="filterAndSortStocks()" style="width: 100%; padding: 8px; border-radius: 6px; background: #0f172a; color: #fff; border: 1px solid #475569;">
                <option value="all">🌐 Все цеха</option>
                <?php foreach ($workshops as $ws): ?>
                    <option value="<?= htmlspecialchars((string)$ws['id']) ?>">
                        <?= htmlspecialchars($ws['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div style="flex: 2; min-width: 220px;">
            <label style="font-size: 12px; color: #94a3b8; display: block; margin-bottom: 4px;">Поиск по наименованию / ID:</label>
            <input type="text" id="stock-search-input" oninput="filterAndSortStocks()" placeholder="Введите название или ID..." style="width: 100%; padding: 8px; border-radius: 6px; background: #0f172a; color: #fff; border: 1px solid #475569; box-sizing: border-box;">
        </div>

        <div style="flex: 1; min-width: 180px;">
            <label style="font-size: 12px; color: #94a3b8; display: block; margin-bottom: 4px;">Сортировка:</label>
            <select id="stock-sort-select" onchange="filterAndSortStocks()" style="width: 100%; padding: 8px; border-radius: 6px; background: #0f172a; color: #fff; border: 1px solid #475569;">
                <option value="name_asc">Имя (А - Я)</option>
                <option value="name_desc">Имя (Я - А)</option>
                <option value="qty_desc">Количество (сначала большие)</option>
                <option value="qty_asc">Количество (сначала меньшие)</option>
            </select>
        </div>
    </div>

    <div style="overflow-x: auto; background: #1e293b; border-radius: 8px; border: 1px solid #334155;">
        <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 14px;">
            <thead>
                <tr style="background: #0f172a; border-bottom: 1px solid #334155; color: #94a3b8;">
                    <th style="padding: 12px;">ID</th>
                    <th style="padding: 12px;">Наименование</th>
                    <th style="padding: 12px;">Цех</th>
                    <th style="padding: 12px; text-align: right;">Остаток</th>
                </tr>
            </thead>
            <tbody id="stock-table-body">
                </tbody>
        </table>
        <div id="stock-empty-msg" style="display: none; padding: 20px; text-align: center; color: #94a3b8;">
            Ничего не найдено
        </div>
    </div>
</div>

<script>
// Передаем PHP-массив с номенклатурой всех цехов в JS
const rawStockData = <?= json_encode($allStockItems, JSON_UNESCAPED_UNICODE) ?>;

function filterAndSortStocks() {
    const selectedWs = document.getElementById('stock-workshop-filter').value;
    const searchQuery = document.getElementById('stock-search-input').value.trim().toLowerCase();
    const sortMode = document.getElementById('stock-sort-select').value;

    // 1. Фильтрация
    let filtered = rawStockData.filter(item => {
        // Фильтр по цеху
        if (selectedWs !== 'all' && item.workshop_id !== selectedWs) {
            return false;
        }
        // Фильтр по поисковому запросу
        if (searchQuery !== '') {
            const nameMatch = item.name.toLowerCase().includes(searchQuery);
            const idMatch = item.id.toLowerCase().includes(searchQuery);
            if (!nameMatch && !idMatch) return false;
        }
        return true;
    });

    // 2. Сортировка
    filtered.sort((a, b) => {
        if (sortMode === 'name_asc') {
            return a.name.localeCompare(b.name, 'ru');
        } else if (sortMode === 'name_desc') {
            return b.name.localeCompare(a.name, 'ru');
        } else if (sortMode === 'qty_desc') {
            return b.qty - a.qty;
        } else if (sortMode === 'qty_asc') {
            return a.qty - b.qty;
        }
        return 0;
    });

    // 3. Отрисовка
    const tbody = document.getElementById('stock-table-body');
    const emptyMsg = document.getElementById('stock-empty-msg');
    tbody.innerHTML = '';

    if (filtered.length === 0) {
        emptyMsg.style.display = 'block';
        return;
    }

    emptyMsg.style.display = 'none';

    filtered.forEach(item => {
        const tr = document.createElement('tr');
        tr.style.borderBottom = '1px solid #334155';

        // Цвет подсвечивания низкого остатка
        const qtyColor = item.qty <= 0 ? '#ef4444' : (item.qty < 5 ? '#f59e0b' : '#10b981');

        tr.innerHTML = `
            <td style="padding: 10px 12px; color: #64748b; font-family: monospace;">${escapeHtml(item.id)}</td>
            <td style="padding: 10px 12px; font-weight: 500;">${escapeHtml(item.name)}</td>
            <td style="padding: 10px 12px; color: #38bdf8;">${escapeHtml(item.workshop_name)}</td>
            <td style="padding: 10px 12px; text-align: right; font-weight: bold; color: ${qtyColor};">
                ${item.qty}
            </td>
        `;
        tbody.appendChild(tr);
    });
}

function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, function(m) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m];
    });
}

// Инициализация при загрузке страницы
document.addEventListener('DOMContentLoaded', () => {
    filterAndSortStocks();
});
</script>
