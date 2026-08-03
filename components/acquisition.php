<?php
// components/acquisition.php — Приёмка материалов на склад raw_warehouse
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user']) || ($_SESSION['user']['role'] !== 'admin' && $_SESSION['user']['name'] !== 'admin')) {
    echo "<div class='alert-card danger'>Доступ запрещен.</div>";
    exit;
}

$userName = $_SESSION['user']['name'] ?? 'Система';

$workshopsMap = [];
if (function_exists('json_read_locked')) {
    $raw = json_read_locked(__DIR__ . '/../data/workshops.json', []);
    foreach ($raw as $ws) {
        if (isset($ws['id'])) $workshopsMap[$ws['id']] = $ws['name'] ?? '';
    }
}

?>

<style>
/* Переиспользуем стили автокомплита из shift.php */
.custom-autocomplete-wrapper { position: relative; width: 100%; overflow: visible; z-index: 10; }
.custom-autocomplete-dropdown { position: absolute; height: fit-content; top: calc(100% + 6px); left: 0; right: 0; z-index: 99999; width: 100%; min-width: 0; background: #1c1c1f; border: 1px solid #3f3f46; border-radius: 8px; box-shadow: 0 10px 24px rgba(0,0,0,0.35); display: none; max-height: 260px; overflow-y: auto; overflow-x: hidden; padding: 4px 0; }
.custom-autocomplete-option { width: 100%; padding: 10px 12px; text-align: left; background: #1c1c1f; color: #fff; border: none; border-bottom: 1px solid #2a2a35; font-size: 0.92rem; line-height: 1.3; }
.custom-autocomplete-option:last-child { border-bottom: none; }
.custom-autocomplete-option:active, .custom-autocomplete-option:hover { background: #2a3f52; }
.custom-autocomplete-option-title { font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.custom-autocomplete-option-subtitle { font-size: 0.75rem; color: #9e9eb0; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.acq-grid { display:flex; gap:16px; flex-wrap:wrap; }
.acq-card { background:#111; border:1px solid #222; padding:14px; border-radius:10px; flex:1; min-width:320px; overflow: visible; }
    .modal-overlay { display:none; position:fixed; inset:0; z-index:99999; background:rgba(0,0,0,0.72); justify-content:center; align-items:center; padding:20px; }
    .modal-window { position:relative; width:100%; max-width:560px; background:#111; border:1px solid #2a2a35; border-radius:18px; box-shadow:0 20px 60px rgba(0,0,0,0.45); padding:22px; color:#f8fafc; }
    .modal-close { position:absolute; top:14px; right:14px; width:34px; height:34px; border:none; border-radius:50%; background:rgba(255,255,255,0.08); color:#fff; font-size:22px; cursor:pointer; }
    .modal-row { display:grid; gap:8px; margin-bottom:12px; }
    .modal-row label { font-size:0.85rem; color:#94a3b8; }
    .modal-row input { width:100%; min-height:40px; padding:10px 12px; border-radius:10px; border:1px solid #2a2a35; background:#0f172a; color:#f8fafc; }
    .modal-row textarea { width:100%; min-height:80px; padding:10px 12px; border-radius:10px; border:1px solid #2a2a35; background:#0f172a; color:#f8fafc; resize:vertical; }
    .modal-actions { display:flex; justify-content:flex-end; gap:10px; margin-top:16px; flex-wrap:wrap; }
    .modal-actions .btn { min-width:110px; }
    .context-menu-wrapper { position:relative; display:inline-block; }
    .context-trigger { width:34px; height:34px; border:none; border-radius:999px; background:#23232a; color:#fff; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; font-size:16px; }
    .context-trigger:hover { background:#2f3b4b; }
    .acq-context-menu-list { display:none; position:fixed; min-width:140px; background:#18181b; border:1px solid #2a2a35; border-radius:10px; box-shadow:0 10px 24px rgba(0,0,0,0.35); z-index:2147483647; overflow:hidden; }
    .acq-context-menu-list button { display:block; width:100%; text-align:left; padding:10px 12px; border:none; background:transparent; color:#f8fafc; cursor:pointer; font-size:0.92rem; }
    .acq-context-menu-list button:hover { background:#23232b; }
    .acq-context-menu-list .delete-action { color:#f87171; }
</style>
<div class="card acq-card" style="margin-bottom:15px;">
    <h3>📥 Приёмка материалов на склад приёмки</h3>

    <div class="mobile-form-group">
        <label>Название материала:</label>
        <div class="custom-autocomplete-wrapper">
            <input id="acq-item-input" class="mobile-select" autocomplete="off" placeholder="Введите или выберите материал" style="width:100%; box-sizing:border-box;">
            <div id="acq-item-dropdown" class="custom-autocomplete-dropdown"></div>
        </div>
    </div>

    <div id="acq-item-info" style="display:none; background:#101014; border:1px solid #2a2a35; border-radius:8px; padding:12px; margin-bottom:12px; font-size:0.9rem;">
    </div>

    <div class="mobile-form-group">
        <label>Идентификатор (ID):</label>
        <input type="text" id="acq-item-id" autocomplete="off" placeholder="Введите ID вручную или он подставится автоматически" style="width:100%; padding:10px;">
    </div>

    <div class="mobile-form-group">
        <label>Производитель:</label>
        <input type="text" id="acq-manufacturer" style="width:100%; padding:10px;" placeholder="">
    </div>

    <div class="mobile-form-group">
        <label>Количество (шт):</label>
        <input type="number" id="acq-qty" min="0.0001" step="any" value="1" style="width:100%; padding:10px;">
    </div>

    <div style="display:flex; gap:10px; margin-top:10px;">
        <button class="btn btn-success" id="acq-submit-btn">💾 Приём</button>
        <button class="btn" id="acq-reset-btn" onclick="resetAcqForm()">Отмена</button>
    </div>

    <div style="margin-top:12px; color:#9e9eb0; font-size:0.9rem;">Если материал не найден — приём создаст новую позицию на складе приёмки с префиксом <strong>raw_</strong>.</div>
</div>

<div class="card" style="margin-top:12px;">
    <h3>📜 Лог приёмки</h3>
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap:10px; margin-bottom:10px;">
        <div>
            <label style="font-size:0.8rem;">Пользователь</label>
            <input type="text" id="acq-log-user-filter" placeholder="Фильтр" style="margin-bottom:0; padding:8px; font-size:0.95rem;">
        </div>
        <div>
            <label style="font-size:0.8rem;">Дата</label>
            <input type="text" id="acq-log-date-filter" placeholder="YYYY-MM-DD" style="margin-bottom:0; padding:8px; font-size:0.95rem;">
        </div>
        <div>
            <label style="font-size:0.8rem;">Материал</label>
            <input type="text" id="acq-log-item-filter" placeholder="Фильтр" style="margin-bottom:0; padding:8px; font-size:0.95rem;">
        </div>
        <div>
            <label style="font-size:0.8rem;">Производитель</label>
            <input type="text" id="acq-log-manufacturer-filter" placeholder="Фильтр" style="margin-bottom:0; padding:8px; font-size:0.95rem;">
        </div>
    </div>
    <div id="acq-log" style="overflow:auto; font-size:0.9rem;"></div>
</div>

<div class="modal-overlay" id="acq-edit-modal" onclick="closeAcqModals()">
    <div class="modal-window" onclick="event.stopPropagation();">
        <button class="modal-close" type="button" onclick="closeAcqModals()">&times;</button>
        <h3 style="margin-bottom:16px;">✏️ Редактирование записи приёмки</h3>
        <div class="modal-row">
            <label for="acq-edit-item">Материал</label>
            <input type="text" id="acq-edit-item" placeholder="Название материала">
        </div>
        <div class="modal-row">
            <label for="acq-edit-item-id">ID</label>
            <input type="text" id="acq-edit-item-id" placeholder="Идентификатор материала">
        </div>
        <div class="modal-row">
            <label for="acq-edit-manufacturer">Производитель</label>
            <input type="text" id="acq-edit-manufacturer" placeholder="Производитель">
        </div>
        <div class="modal-row">
            <label for="acq-edit-qty">Количество</label>
            <input type="number" id="acq-edit-qty" step="any" min="0" placeholder="Количество">
        </div>
        <div class="modal-row">
            <label for="acq-edit-user">Пользователь</label>
            <input type="text" id="acq-edit-user" placeholder="Имя пользователя">
        </div>
        <div class="modal-row">
            <label for="acq-edit-time">Дата и время</label>
            <input type="text" id="acq-edit-time" placeholder="YYYY-MM-DD HH:MM:SS">
        </div>
        <div class="modal-actions">
            <button class="btn" type="button" onclick="closeAcqModals()">Отмена</button>
            <button class="btn btn-success" type="button" id="acq-save-edit-btn">Сохранить</button>
        </div>
    </div>
</div>

<div class="modal-overlay" id="acq-delete-modal" onclick="closeAcqModals()">
    <div class="modal-window" onclick="event.stopPropagation();">
        <button class="modal-close" type="button" onclick="closeAcqModals()">&times;</button>
        <h3 style="margin-bottom:16px;">❌ Удалить запись приёмки?</h3>
        <p id="acq-delete-message" style="margin-bottom:18px; color:#cbd5e1;">Вы уверены, что хотите удалить эту запись?</p>
        <div class="modal-actions">
            <button class="btn" type="button" onclick="closeAcqModals()">Отмена</button>
            <button class="btn btn-danger" type="button" id="acq-confirm-delete-btn">Удалить</button>
        </div>
    </div>
</div>

<script>
let __acqItems = [];

function normalizeAcqValue(value) {
    return String(value || '').trim().toLowerCase();
}

function setAcqInfo(found) {
    const info = document.getElementById('acq-item-info');
    if (!info) return;
    if (!found) {
        info.style.display = 'none';
        info.innerHTML = '';
        return;
    }
    info.style.display = 'block';
    info.innerHTML = `<div><strong>Позиция:</strong> ${escapeHtml(found.name)} [${escapeHtml(found.item_id)}]</div><div><strong>Доступно:</strong> ${Number(found.available_qty)}</div>`;
}

function applyAcqSelection(found, options = {}) {
    const nameInput = document.getElementById('acq-item-input');
    const idInput = document.getElementById('acq-item-id');
    if (nameInput && options.name !== undefined) {
        nameInput.value = options.name;
    } else if (nameInput && found) {
        nameInput.value = found.name;
    }
    if (idInput && options.itemId !== undefined) {
        idInput.value = options.itemId;
    } else if (idInput && found) {
        idInput.value = found.item_id;
    }
    setAcqInfo(found);
}

function loadAcqItems() {
    const dropdown = document.getElementById('acq-item-dropdown');
    if (!dropdown) return Promise.resolve();
    dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Загрузка...</span></button>';
    dropdown.style.display = 'none';

    return fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'get_raw_warehouse_items' }) })
    .then(r => r.json())
    .then(data => {
        if (!data.success) { dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Не удалось загрузить список</span></button>'; return; }
        __acqItems = data.items || [];
        __acqItems.sort((a,b) => a.name.localeCompare(b.name));
        dropdown.innerHTML = '';
        __acqItems.forEach(item => {
            const btn = document.createElement('button'); btn.type='button'; btn.className='custom-autocomplete-option';
            btn.dataset.itemId = item.item_id; btn.dataset.name = item.name; btn.innerHTML = `<span class="custom-autocomplete-option-title">${escapeHtml(item.name)}</span><div class="custom-autocomplete-option-subtitle">${escapeHtml(item.item_id)} · доступно: ${Number(item.available_qty)}</div>`;
            dropdown.appendChild(btn);
        });
    }).catch(e => { dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Ошибка загрузки</span></button>'; console.log(e); });
}

function renderAcqDropdown(query, showAll = false) {
    const dropdown = document.getElementById('acq-item-dropdown');
    const input = document.getElementById('acq-item-input');
    if (!dropdown || !input) return;
    const normalized = String(query || '').trim().toLowerCase();
    let filtered;
    if (!normalized && showAll) {
        filtered = __acqItems.slice();
    } else if (!normalized) {
        dropdown.style.display = 'none';
        return;
    } else {
        filtered = __acqItems.filter(i => (`${i.name} ${i.item_id}`).toLowerCase().includes(normalized));
    }
    if (filtered.length === 0) {
        dropdown.innerHTML = '<button type="button" class="custom-autocomplete-option"><span class="custom-autocomplete-option-title">Ничего не найдено</span></button>';
        dropdown.style.display = 'block';
        return;
    }
    dropdown.innerHTML = '';
    filtered.forEach(item => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'custom-autocomplete-option';
        btn.dataset.itemId = item.item_id;
        btn.dataset.name = item.name;
        btn.innerHTML = `<span class="custom-autocomplete-option-title">${escapeHtml(item.name)}</span><div class="custom-autocomplete-option-subtitle">${escapeHtml(item.item_id)} · доступно: ${Number(item.available_qty)}</div>`;
        dropdown.appendChild(btn);
    });
    dropdown.style.display = 'block';
}

function onAcqInput(e) {
    const value = e.target.value;
    renderAcqDropdown(value);
    const normalized = normalizeAcqValue(value);
    if (!normalized) return;
    const exactFound = __acqItems.find(item => normalizeAcqValue(item.name) === normalized || normalizeAcqValue(item.item_id) === normalized);
    if (exactFound) {
        applyAcqSelection(exactFound, { name: exactFound.name, itemId: exactFound.item_id });
    }
}

function onAcqIdInput(e) {
    const value = String(e.target.value || '').trim();
    if (!value) {
        setAcqInfo(null);
        return;
    }
    const found = __acqItems.find(item => normalizeAcqValue(item.item_id) === normalizeAcqValue(value));
    if (found) {
        applyAcqSelection(found, { name: found.name, itemId: found.item_id });
    } else {
        const info = document.getElementById('acq-item-info');
        if (info) {
            info.style.display = 'block';
            info.innerHTML = '<div><strong>Новая позиция:</strong> будет создана с указанным ID.</div>';
        }
    }
}

function onAcqClick(e) {
    const input = document.getElementById('acq-item-input');
    const dropdown = document.getElementById('acq-item-dropdown');
    if (!input || !dropdown) return;
    e.stopPropagation();
    dropdown.style.display = 'block';
    if (__acqItems.length === 0) {
        loadAcqItems().then(() => { renderAcqDropdown(input.value, true); });
    } else {
        renderAcqDropdown(input.value, true);
    }
}

document.addEventListener('click', (e)=>{
    const option = e.target.closest('.custom-autocomplete-option');
    const isInput = e.target.closest('#acq-item-input');
    const isIdInput = e.target.closest('#acq-item-id');
    const isDropdown = e.target.closest('#acq-item-dropdown');
    if (!option && !isInput && !isIdInput && !isDropdown) {
        document.querySelectorAll('#acq-item-dropdown').forEach(d=>d.style.display='none');
        return;
    }
    if (!option) return;
    const itemId = option.dataset.itemId; const name = option.dataset.name;
    document.getElementById('acq-item-input').value = name;
    document.getElementById('acq-item-id').value = itemId;
    document.getElementById('acq-item-dropdown').style.display='none';
    const found = __acqItems.find(i=>i.item_id===itemId);
    if (found) {
        setAcqInfo(found);
    }
});

function escapeHtml(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

document.getElementById('acq-item-input').addEventListener('input', onAcqInput);
document.getElementById('acq-item-input').addEventListener('click', onAcqClick);
document.getElementById('acq-item-id').addEventListener('input', onAcqIdInput);

function resetAcqForm(){ document.getElementById('acq-item-input').value=''; document.getElementById('acq-item-id').value=''; document.getElementById('acq-manufacturer').value=''; document.getElementById('acq-qty').value='1'; document.getElementById('acq-item-info').style.display='none'; }

document.getElementById('acq-submit-btn').addEventListener('click', ()=>{
    const name = document.getElementById('acq-item-input').value.trim();
    const manufacturer = document.getElementById('acq-manufacturer').value.trim();
    const qty = parseFloat(document.getElementById('acq-qty').value);
    if (!name) { alert('Укажите название материала.'); return; }
    if (isNaN(qty) || qty<=0) { alert('Укажите корректное количество.'); return; }

    const itemId = document.getElementById('acq-item-id').value.trim();
    const body = { action: 'receive_raw_item', name: name, item_id: itemId, qty: qty, manufacturer: manufacturer };
    const btn = document.getElementById('acq-submit-btn'); btn.disabled=true; const native=btn.innerText; btn.innerText='⏳ Сохраняем...';

    fetch('api.php', { method:'POST', headers:{ 'Content-Type':'application/json' }, body: JSON.stringify(body) })
    .then(r=>r.json()).then(data=>{
        if (!data.success) throw new Error(data.error || 'Ошибка сервера');
        btn.innerText='✓ Готово';
        loadAcqItems(); loadAcqLog(); resetAcqForm();
        setTimeout(()=>{ btn.disabled=false; btn.innerText=native; },1200);
    }).catch(e=>{ alert(e.message||e); btn.disabled=false; btn.innerText=native; });
});

document.getElementById('acq-save-edit-btn').addEventListener('click', saveAcqLogEdit);
document.getElementById('acq-confirm-delete-btn').addEventListener('click', confirmAcqDelete);

let __acqLogRows = [];
let __acqLogSort = { field: 'time', direction: 'desc' };

function setAcqLogSort(field) {
    if (__acqLogSort.field === field) {
        __acqLogSort.direction = __acqLogSort.direction === 'desc' ? 'asc' : 'desc';
    } else {
        __acqLogSort.field = field;
        __acqLogSort.direction = 'asc';
    }
    renderAcqLog();
}

function getSortArrow(field) {
    if (__acqLogSort.field !== field) return '';
    return __acqLogSort.direction === 'asc' ? ' ▲' : ' ▼';
}

function toggleAcqContextMenu(e, id) {
    e.stopPropagation();
    document.querySelectorAll('.acq-context-menu-list').forEach(el => {
        if (el.id !== 'acq-context-' + id) el.style.display = 'none';
    });
    const menu = document.getElementById('acq-context-' + id);
    if (!menu) return;
    if (menu.style.display === 'block') {
        menu.style.display = 'none';
        return;
    }
    menu.style.left = `${e.clientX || 0}px`;
    menu.style.top = `${e.clientY || 0}px`;
    menu.style.display = 'block';
}

document.addEventListener('click', () => {
    document.querySelectorAll('.acq-context-menu-list').forEach(el => el.style.display = 'none');
});

let __acqEditEntryId = null;
let __acqDeleteEntryId = null;

function editAcqLogEntry(entryId) {
    const entry = __acqLogRows.find(log => log.id === entryId);
    if (!entry) return alert('Запись не найдена.');
    __acqEditEntryId = entryId;
    document.getElementById('acq-edit-item').value = entry.item || '';
    document.getElementById('acq-edit-item-id').value = entry.item_id || '';
    document.getElementById('acq-edit-manufacturer').value = entry.manufacturer || '';
    document.getElementById('acq-edit-qty').value = entry.qty || '';
    document.getElementById('acq-edit-user').value = entry.user || '';
    document.getElementById('acq-edit-time').value = entry.time || '';
    document.getElementById('acq-edit-modal').style.display = 'flex';
}

function deleteAcqLogEntry(entryId) {
    const entry = __acqLogRows.find(log => log.id === entryId);
    if (!entry) return alert('Запись не найдена.');
    __acqDeleteEntryId = entryId;
    const message = `Удалить запись «${entry.item || 'без названия'}» от ${entry.time || 'неизвестно'}?`;
    document.getElementById('acq-delete-message').innerText = message;
    document.getElementById('acq-delete-modal').style.display = 'flex';
}

function closeAcqModals() {
    document.getElementById('acq-edit-modal').style.display = 'none';
    document.getElementById('acq-delete-modal').style.display = 'none';
    __acqEditEntryId = null;
    __acqDeleteEntryId = null;
}

function saveAcqLogEdit() {
    if (!__acqEditEntryId) return;
    const item = document.getElementById('acq-edit-item').value.trim();
    const itemId = document.getElementById('acq-edit-item-id').value.trim();
    const manufacturer = document.getElementById('acq-edit-manufacturer').value.trim();
    const qty = parseFloat(document.getElementById('acq-edit-qty').value);
    const user = document.getElementById('acq-edit-user').value.trim();
    const time = document.getElementById('acq-edit-time').value.trim();

    if (!item) { alert('Укажите материал.'); return; }
    if (isNaN(qty) || qty < 0) { alert('Укажите корректное количество.'); return; }

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'update_reception_log',
            entry_id: __acqEditEntryId,
            item: item,
            item_id: itemId,
            manufacturer: manufacturer,
            qty: qty,
            user: user,
            time: time
        })
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) throw new Error(data.error || 'Ошибка обновления записи');
        closeAcqModals();
        loadAcqLog();
    })
    .catch(e => alert(e.message || e));
}

function confirmAcqDelete() {
    if (!__acqDeleteEntryId) return;
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete_reception_log', entry_id: __acqDeleteEntryId })
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) throw new Error(data.error || 'Ошибка удаления записи');
        closeAcqModals();
        loadAcqLog();
    })
    .catch(e => alert(e.message || e));
}

function renderAcqLog() {
    const container = document.getElementById('acq-log');
    if (!container) return;
    const userFilter = document.getElementById('acq-log-user-filter').value.trim().toLowerCase();
    const dateFilter = document.getElementById('acq-log-date-filter').value.trim().toLowerCase();
    const itemFilter = document.getElementById('acq-log-item-filter').value.trim().toLowerCase();
    const manufacturerFilter = document.getElementById('acq-log-manufacturer-filter').value.trim().toLowerCase();

    const filtered = __acqLogRows.filter(log => {
        const user = String(log.user || '').toLowerCase();
        const item = String(log.item || '').toLowerCase();
        const manufacturer = String(log.manufacturer || '').toLowerCase();
        const date = String(log.time || '').slice(0, 10).toLowerCase();
        return (!userFilter || user.includes(userFilter))
            && (!dateFilter || date.includes(dateFilter))
            && (!itemFilter || item.includes(itemFilter))
            && (!manufacturerFilter || manufacturer.includes(manufacturerFilter));
    });

    filtered.sort((a, b) => {
        const field = __acqLogSort.field;
        const aValue = String(a[field] ?? '').toLowerCase();
        const bValue = String(b[field] ?? '').toLowerCase();
        if (aValue === bValue) return 0;
        const order = aValue > bValue ? 1 : -1;
        return __acqLogSort.direction === 'asc' ? order : -order;
    });

    if (filtered.length === 0) {
        container.innerHTML = '<div style="padding:10px 0; color:#9e9eb0;">Нет записей</div>';
        return;
    }

    container.innerHTML = `
        <div style="overflow-x:auto;">
            <table style="width:100%; border-collapse:collapse; min-width:860px;">
                <thead>
                    <tr style="background:#17171a; color:#9e9eb0; text-align:left;">
                        <th style="padding:8px 10px; border-bottom:1px solid #2a2a35; cursor:pointer;" onclick="setAcqLogSort('time')">Дата${getSortArrow('time')}</th>
                        <th style="padding:8px 10px; border-bottom:1px solid #2a2a35; cursor:pointer;" onclick="setAcqLogSort('user')">Пользователь${getSortArrow('user')}</th>
                        <th style="padding:8px 10px; border-bottom:1px solid #2a2a35; cursor:pointer;" onclick="setAcqLogSort('item')">Материал${getSortArrow('item')}</th>
                        <th style="padding:8px 10px; border-bottom:1px solid #2a2a35;">ID</th>
                        <th style="padding:8px 10px; border-bottom:1px solid #2a2a35; cursor:pointer;" onclick="setAcqLogSort('manufacturer')">Производитель${getSortArrow('manufacturer')}</th>
                        <th style="padding:8px 10px; border-bottom:1px solid #2a2a35;">Количество</th>
                        <th style="padding:8px 10px; border-bottom:1px solid #2a2a35;">Действия</th>
                    </tr>
                </thead>
                <tbody>
                    ${filtered.map(log => `
                        <tr style="border-bottom:1px solid #222;">
                            <td style="padding:8px 10px;">${escapeHtml(log.time || '')}</td>
                            <td style="padding:8px 10px;">${escapeHtml(log.user || '')}</td>
                            <td style="padding:8px 10px;">${escapeHtml(log.item || '')}</td>
                            <td style="padding:8px 10px; color:#9e9eb0;">${escapeHtml(log.item_id || '')}</td>
                            <td style="padding:8px 10px;">${escapeHtml(log.manufacturer || '')}</td>
                            <td style="padding:8px 10px;">${escapeHtml(String(log.qty ?? ''))}</td>
                            <td style="padding:8px 10px;">
                                <div class="context-menu-wrapper">
                                    <button type="button" class="context-trigger" onclick="toggleAcqContextMenu(event, '${escapeHtml(log.id)}')">⋮</button>
                                    <div class="acq-context-menu-list" id="acq-context-${escapeHtml(log.id)}">
                                        <button type="button" onclick="editAcqLogEntry('${escapeHtml(log.id)}')">✏️ Изменить</button>
                                        <button type="button" class="delete-action" onclick="deleteAcqLogEntry('${escapeHtml(log.id)}')">🗑️ Удалить</button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    `).join('')}
                </tbody>
            </table>
        </div>
    `;
}

function loadAcqLog(){
    fetch('api.php', { method:'POST', headers:{ 'Content-Type':'application/json' }, body: JSON.stringify({ action: 'get_reception_logs' }) })
    .then(r=>r.json()).then(data=>{
        if (!data.success) return;
        __acqLogRows = data.logs || [];
        renderAcqLog();
    }).catch(e=>console.log(e));
}

['acq-log-user-filter','acq-log-date-filter','acq-log-item-filter','acq-log-manufacturer-filter'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('input', renderAcqLog);
});

// Инициализация
loadAcqItems(); loadAcqLog();
</script>
