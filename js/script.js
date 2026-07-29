// Функция открытия вкладок и подсветки активной кнопки меню
function openTab(evt, tabId) {
    if (evt && typeof evt.preventDefault === 'function') {
        evt.preventDefault();
    }

    const contents = document.querySelectorAll('.tab-content');
    for (var i = 0; i < contents.length; i++) {
        contents[i].style.display = 'none';
        contents[i].classList.remove('active-content');
    }
    
    const targetTab = document.getElementById(tabId);
    if (targetTab) {
        targetTab.style.display = 'block';
        targetTab.classList.add('active-content');
    }

    // Сбрасываем подсветку в нижнем меню
    const bottomNavItems = document.querySelectorAll('#bottom-nav .nav-item');
    bottomNavItems.forEach(item => item.classList.remove('active'));
    
    // Подсвечиваем ту кнопку (или её родителя), по которой кликнули
    if (evt && evt.currentTarget) {
        // Если клик был внутри up-menu, ищем родительский nav-item и светим его
        const parentNavItem = evt.currentTarget.closest('.nav-item');
        if (parentNavItem) {
            parentNavItem.classList.add('active');
        } else {
            evt.currentTarget.classList.add('active');
        }
    }

    // Закрываем меню профиля
    const dropdown = document.getElementById('profile-dropdown');
    if (dropdown) dropdown.classList.remove('show');

    // Скрываем все развернутые подменю навигатора
    document.querySelectorAll('.up-menu').forEach(menu => {
        menu.classList.remove('show');
    });

    if (tabId !== 'admin') {
        try { window.history.replaceState({}, document.title, window.location.pathname); } catch (e) {}
    }
}

// Открытие подменю (Админ, Структура)
function toggleUpMenu(evt, menuId) {
    if (evt) evt.stopPropagation();
    
    // Закрываем остальные открытые
    document.querySelectorAll('.up-menu').forEach(menu => {
        if (menu.id !== menuId) {
            menu.classList.remove('show');
        }
    });
    
    const menu = document.getElementById(menuId);
    if (menu) {
        menu.classList.toggle('show');
    }
}

// Добавляем к глобальному слушателю закрытие подменю при клике в пустоту
document.addEventListener('click', function(e) {
    // Закрытие профиля
    const container = document.querySelector('.user-profile-container');
    if (container && !container.contains(e.target)) {
        const dropdown = document.getElementById('profile-dropdown');
        if (dropdown) dropdown.classList.remove('show');
    }

    // Закрытие нижних всплывающих меню
    const isClickInsideNav = e.target.closest('#bottom-nav');
    if (!isClickInsideNav) {
        document.querySelectorAll('.up-menu').forEach(menu => {
            menu.classList.remove('show');
        });
    }
});

function toggleProfileMenu(event) {
    if (event && typeof event.stopPropagation === 'function') {
        event.stopPropagation();
    }
    const dropdown = document.getElementById('profile-dropdown');
    if (dropdown) {
        dropdown.classList.toggle('show');
    }
}

function filterWarehouseItems() {
    const searchInput = document.getElementById('warehouse-search');
    if (!searchInput) return;

    const searchVal = searchInput.value.toLowerCase().trim();
    const sections = document.querySelectorAll('.workshop-section-group');

    sections.forEach(function(section) {
        const cards = section.querySelectorAll('.alert-card');
        let visibleCardsCount = 0;

        cards.forEach(function(card) {
            const itemName = card.getAttribute('data-name').toLowerCase();
            if (itemName && itemName.indexOf(searchVal) !== -1) {
                card.style.display = 'flex';
                visibleCardsCount++;
            } else {
                card.style.display = 'none';
            }
        });

        if (visibleCardsCount === 0 && searchVal !== '') {
            section.style.display = 'none';
        } else {
            section.style.display = 'block';
        }
    });
}

document.addEventListener('click', function(e) {
    const container = document.querySelector('.user-profile-container');
    if (container && !container.contains(e.target)) {
        const dropdown = document.getElementById('profile-dropdown');
        if (dropdown) {
            dropdown.classList.remove('show');
        }
    }
});

function toggleLogMenu(event, button) {
    if (event) event.stopPropagation();
    
    document.querySelectorAll('.log-context-menu').forEach(menu => {
        if (menu !== button.nextElementSibling) {
            menu.classList.remove('show-context');
        }
    });

    const contextMenu = button.nextElementSibling;
    if (contextMenu) {
        contextMenu.classList.toggle('show-context');
    }
}

function openEditLogModal(time, itemName, qty) {
    const modal = document.getElementById('edit-log-modal');
    if (!modal) return;

    document.getElementById('modal-log-time').value = time;
    document.getElementById('modal-item-name').innerText = itemName;
    document.getElementById('modal-log-qty').value = qty;

    modal.style.display = 'flex';
    
    document.querySelectorAll('.log-context-menu').forEach(menu => {
        menu.classList.remove('show-context');
    });
}

function closeEditLogModal() {
    const modal = document.getElementById('edit-log-modal');
    if (modal) {
        modal.style.display = 'none';
    }
}

document.addEventListener('click', function() {
    document.querySelectorAll('.log-context-menu').forEach(menu => {
        menu.classList.remove('show-context');
    });
});

// ==========================================
// ЖИВОЕ ОБНОВЛЕНИЕ ЭКРАНА (POLLING) — общее для вкладок "Заказы" и "Смена"
// ==========================================
// Идея: раз в несколько секунд спрашиваем сервер только "что-нибудь поменялось?"
// (дешёвая проверка filemtime), и только если версия реально изменилась —
// запрашиваем актуальные данные и точечно патчим DOM. Так почти всё время
// поллинг не нагружает сервер и не мешает пользователю (не сбрасывает
// открытые меню/поля ввода на других вкладках других пользователей).
(function() {
    let lastKnownVersion = null;
    const POLL_INTERVAL_MS = 3000;
    let pollInFlight = false;

    function checkForUpdates() {
        // Не дёргаем сервер, если вкладка браузера сейчас неактивна/свёрнута
        if (document.hidden || pollInFlight) return;
        pollInFlight = true;

        fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'check_updates' })
        })
        .then(res => res.json())
        .then(data => {
            if (!data.success) return;

            if (lastKnownVersion === null) {
                // Первая проверка после загрузки страницы — просто запоминаем версию.
                // Перерисовывать нечего: контент и так свежий после серверного рендера.
                lastKnownVersion = data.version;
                return;
            }

            if (data.version !== lastKnownVersion) {
                lastKnownVersion = data.version;
                // Эти функции определены на конкретных вкладках (orders_view.php / shift.php).
                // Если вкладки нет на странице — функции просто не существует, и мы её пропускаем.
                if (typeof pollGlobalOrders === 'function') pollGlobalOrders();
                if (typeof pollMyTasks === 'function') pollMyTasks();
                if (typeof pollHistoryLogs === 'function') pollHistoryLogs();
            }
        })
        .catch(() => { /* сетевые сбои поллинга не показываем пользователю */ })
        .finally(() => { pollInFlight = false; });
    }

    document.addEventListener('DOMContentLoaded', checkForUpdates);
    setInterval(checkForUpdates, POLL_INTERVAL_MS);
})();

// ==========================================
// БРАК: "взято в работу" vs "сдано годных" — модалка несовпадения и оформление брака
// ==========================================
// Единая точка входа для обеих вкладок (shift.php и orders_view.php).
// ctx = {
//   folder, orderId, taskId, qtyGood, qtyTaken,
//   onNormalSubmit(qtyGood) — обычная сдача (как было раньше, без брака),
//   refresh() — вызывается после успешного оформления брака, чтобы подтянуть
//               актуальное состояние графа (он мог измениться в нескольких цехах сразу)
// }
let __defectCtx = null;
let __defectRowSeq = 0;
let __defectReasonsCache = null;

function checkQtyMismatchAndSubmit(ctx) {
    const delta = ctx.qtyTaken - ctx.qtyGood;
    if (!(delta > 0.0001)) {
        ctx.onNormalSubmit(ctx.qtyGood);
        return;
    }
    __defectCtx = Object.assign({}, ctx, { delta, rows: [] });
    renderMismatchModal();
}

function ensureDefectModalRoot() {
    let root = document.getElementById('defect-modal-root');
    if (!root) {
        root = document.createElement('div');
        root.id = 'defect-modal-root';
        document.body.appendChild(root);
    }
    return root;
}

function closeDefectModal() {
    const root = document.getElementById('defect-modal-root');
    if (root) root.innerHTML = '';
    __defectCtx = null;
}

function defectModalShell(innerHtml) {
    return `
        <div style="display:flex; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.75); z-index:2000; justify-content:center; align-items:center; padding: 15px; box-sizing: border-box;">
            <div class="defect-modal-box" style="background:#1e1e24; border:1px solid #3f3f46; padding:25px; border-radius:10px; width:100%; max-width:440px; max-height: 90vh; overflow-y:auto; box-shadow:0 10px 25px rgba(0,0,0,0.5);">
                ${innerHtml}
            </div>
        </div>`;
}

function renderMismatchModal() {
    const root = ensureDefectModalRoot();
    const delta = __defectCtx.delta;
    root.innerHTML = defectModalShell(`
        <h3 style="margin-top:0; color:#f87171;">⚠️ Несовпадение количества!</h3>
        <p style="color:#e4e4e7; font-size:0.95rem; line-height:1.6;">
            Взято в работу: <strong>${__defectCtx.qtyTaken}</strong> шт.<br>
            Сдано годных: <strong>${__defectCtx.qtyGood}</strong> шт.<br>
            Разница не учтена: <strong style="color:#f87171;">${delta}</strong> шт.
        </p>
        <div style="display:flex; flex-direction:column; gap:10px; margin-top:15px;">
            <button type="button" style="background:#374151; color:#fff; padding:12px; border-radius:8px; border:none; font-weight:bold; cursor:pointer;" onclick="resolveMismatchAsInProgress()">🕒 Остальное в процессе</button>
            <button type="button" style="background:#b91c1c; color:#fff; padding:12px; border-radius:8px; border:none; font-weight:bold; cursor:pointer;" onclick="switchToDefectEntryModal()">🚫 Брак</button>
            <button type="button" style="background:transparent; color:#a1a1aa; padding:10px; border-radius:8px; border:1px solid #3f3f46; font-weight:bold; cursor:pointer;" onclick="closeDefectModal()">Отмена</button>
        </div>
    `);
}

function resolveMismatchAsInProgress() {
    const ctx = __defectCtx;
    closeDefectModal();
    if (ctx && typeof ctx.onNormalSubmit === 'function') {
        ctx.onNormalSubmit(ctx.qtyGood);
    }
}

function switchToDefectEntryModal() {
    if (__defectReasonsCache) {
        addDefectRow();
        return;
    }
    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_defect_reasons' })
    })
    .then(res => res.json())
    .then(data => {
        __defectReasonsCache = (data.success && data.reasons) ? data.reasons : [];
        addDefectRow();
    })
    .catch(() => { __defectReasonsCache = []; addDefectRow(); });
}

function renderDefectEntryModal() {
    const root = ensureDefectModalRoot();
    const datalistOptions = (__defectReasonsCache || []).map(r => `<option value="${escapeHtmlDefect(r)}">`).join('');

    const rowsHtml = __defectCtx.rows.map(row => `
        <div class="defect-row" data-row-id="${row.id}" style="background:#18181b; border:1px solid #3f3f46; border-radius:8px; padding:12px; margin-bottom:10px;">
            <div style="display:flex; gap:8px; margin-bottom:8px;">
                <input type="number" min="0.01" step="any" placeholder="Кол-во" value="${row.qty ?? ''}"
                       style="width:90px; padding:8px; border-radius:6px; background:#0f172a; color:#fff; border:1px solid #475569;"
                       oninput="updateDefectRowField('${row.id}', 'qty', this.value)">
                <input type="text" list="defect-reasons-datalist" placeholder="Причина брака" value="${escapeHtmlDefect(row.reason || '')}"
                       style="flex:1; padding:8px; border-radius:6px; background:#0f172a; color:#fff; border:1px solid #475569;"
                       oninput="updateDefectRowField('${row.id}', 'reason', this.value)">
            </div>
            <div style="display:flex; gap:8px; align-items:center;">
                <label style="flex:1; display:flex; align-items:center; gap:6px; font-size:12px; color:#a1a1aa; cursor:pointer; border:1px dashed #3f3f46; border-radius:6px; padding:6px 10px;">
                    📷 ${row.photoName ? escapeHtmlDefect(row.photoName) : 'Приложить фото (необязательно)'}
                    <input type="file" accept="image/*" style="display:none;" onchange="handleDefectPhotoSelected('${row.id}', this)">
                </label>
                ${__defectCtx.rows.length > 1 ? `<button type="button" onclick="removeDefectRow('${row.id}')" title="Удалить строку" style="background:transparent; border:none; color:#f87171; cursor:pointer; font-size:1.1rem;">✕</button>` : ''}
            </div>
        </div>
    `).join('');

    const sum = __defectCtx.rows.reduce((s, r) => s + (parseFloat(r.qty) || 0), 0);
    const remaining = __defectCtx.delta - sum;
    const remainingColor = Math.abs(remaining) < 0.0001 ? '#4ade80' : '#f87171';

    root.innerHTML = defectModalShell(`
        <datalist id="defect-reasons-datalist">${datalistOptions}</datalist>
        <h3 style="margin-top:0; color:#f87171;">🚫 Оформление брака</h3>
        <p id="defect-remaining-hint" style="color:#a1a1aa; font-size:0.85rem; margin-bottom:15px;">
            Нужно распределить <strong style="color:#fff;">${__defectCtx.delta}</strong> шт. по причинам.
            Осталось распределить: <strong style="color:${remainingColor};">${remaining.toFixed(2)}</strong> шт.
        </p>
        <div id="defect-rows-container">${rowsHtml}</div>
        <button type="button" onclick="addDefectRow()" style="width:100%; padding:10px; background:#27272a; color:#fff; border:1px dashed #52525b; border-radius:8px; cursor:pointer; margin-bottom:15px;">✓ Добавить ещё причину</button>
        <div style="display:flex; gap:10px;">
            <button type="button" id="defect-submit-btn" onclick="submitDefectRows()" style="flex:1; padding:12px; background:#b91c1c; color:#fff; border:none; border-radius:8px; font-weight:bold; cursor:pointer;">Подтвердить брак</button>
            <button type="button" onclick="closeDefectModal()" style="padding:12px 20px; background:transparent; color:#a1a1aa; border:1px solid #3f3f46; border-radius:8px; cursor:pointer;">Отмена</button>
        </div>
    `);
}

function addDefectRow() {
    __defectRowSeq++;
    __defectCtx.rows.push({ id: 'drow_' + __defectRowSeq, qty: '', reason: '', photo: null, photoName: null, photoFile: null });
    renderDefectEntryModal();
}

function removeDefectRow(rowId) {
    __defectCtx.rows = __defectCtx.rows.filter(r => r.id !== rowId);
    renderDefectEntryModal();
}

function updateDefectRowField(rowId, field, value) {
    const row = __defectCtx.rows.find(r => r.id === rowId);
    if (!row) return;
    row[field] = value;

    // Точечно обновляем только подсказку "осталось распределить", не перерисовывая
    // всю форму целиком — иначе поле теряет фокус на каждое нажатие клавиши
    const sum = __defectCtx.rows.reduce((s, r) => s + (parseFloat(r.qty) || 0), 0);
    const remaining = __defectCtx.delta - sum;
    const hint = document.getElementById('defect-remaining-hint');
    if (hint) {
        const remainingColor = Math.abs(remaining) < 0.0001 ? '#4ade80' : '#f87171';
        hint.innerHTML = `Нужно распределить <strong style="color:#fff;">${__defectCtx.delta}</strong> шт. по причинам.
            Осталось распределить: <strong style="color:${remainingColor};">${remaining.toFixed(2)}</strong> шт.`;
    }
}

function handleDefectPhotoSelected(rowId, inputEl) {
    const row = __defectCtx.rows.find(r => r.id === rowId);
    if (!row || !inputEl.files || !inputEl.files[0]) return;
    row.photoFile = inputEl.files[0];
    row.photoName = inputEl.files[0].name;
    renderDefectEntryModal();
}

function escapeHtmlDefect(string) {
    return String(string).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

async function submitDefectRows() {
    const ctx = __defectCtx;
    const rows = ctx.rows;

    const sum = rows.reduce((s, r) => s + (parseFloat(r.qty) || 0), 0);
    if (Math.abs(sum - ctx.delta) > 0.01) {
        alert('Сумма количеств по причинам (' + sum.toFixed(2) + ') должна совпадать с разницей (' + ctx.delta + ' шт.).');
        return;
    }
    for (const r of rows) {
        if (!(parseFloat(r.qty) > 0) || !r.reason || !r.reason.trim()) {
            alert('У каждой строки должны быть указаны количество и причина.');
            return;
        }
    }

    const submitBtn = document.getElementById('defect-submit-btn');
    if (submitBtn) { submitBtn.disabled = true; submitBtn.innerText = '⏳ Сохранение...'; }

    try {
        // Сначала загружаем фото построчно (если приложены)
        for (const r of rows) {
            if (r.photoFile && !r.photo) {
                const fd = new FormData();
                fd.append('action', 'upload_defect_photo');
                fd.append('photo', r.photoFile);
                const uploadRes = await fetch('api.php', { method: 'POST', body: fd });
                const uploadResult = await uploadRes.json();
                if (uploadResult.success) {
                    r.photo = uploadResult.photo_path;
                }
                // Если загрузка фото не удалась — не блокируем оформление брака,
                // просто строка останется без фото
            }
        }

        const payload = {
            action: 'complete_task_with_defects',
            folder: ctx.folder,
            order_id: ctx.orderId,
            task_id: ctx.taskId,
            qty_good: ctx.qtyGood,
            defects: rows.map(r => ({ qty: parseFloat(r.qty), reason: r.reason.trim(), photo: r.photo || null }))
        };

        const response = await fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        const result = await response.json();

        if (!result.success) {
            throw new Error(result.error || 'Не удалось сохранить брак.');
        }

        closeDefectModal();
        if (typeof ctx.refresh === 'function') {
            ctx.refresh();
        }
    } catch (err) {
        alert(err.message);
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerText = 'Подтвердить брак'; }
    }
}

function deleteLogEntry(time) {
    if (confirm("Вы уверены, что хотите удалить эту запись? Это действие отменит операцию и вернет количество деталей на склад.")) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = '';
        
        const actionInput = document.createElement('input');
        actionInput.type = 'hidden';
        actionInput.name = 'action';
        actionInput.value = 'delete_log';
        form.appendChild(actionInput);
        
        const timeInput = document.createElement('input');
        timeInput.type = 'hidden';
        timeInput.name = 'log_time';
        timeInput.value = time;
        form.appendChild(timeInput);
        
        document.body.appendChild(form);
        form.submit();
    }
}
