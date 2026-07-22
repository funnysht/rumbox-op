function openTab(evt, tabId) {
    if (evt && typeof evt.preventDefault === 'function') {
        evt.preventDefault();
    }

    // 1. Получаем абсолютно все секции вкладок на странице
    const contents = document.querySelectorAll('.tab-content');
    
    // 2. Принудительно гасим их видимость в обход любых CSS файлов
    for (var i = 0; i < contents.length; i++) {
        contents[i].style.display = 'none';
        contents[i].classList.remove('active-content');
    }
    
    // 3. Активируем нужную нам вкладку
    const targetTab = document.getElementById(tabId);
    if (targetTab) {
        targetTab.style.display = 'block';
        targetTab.classList.add('active-content');
    } else {
        console.error("Вкладка с id='" + tabId + "' не найдена в файле index.php");
        return;
    }
    
    // 4. Сбрасываем подсветку со всех кнопок навигации в меню
    const buttons = document.querySelectorAll('.tab-btn');
    for (var j = 0; j < buttons.length; j++) {
        buttons[j].classList.remove('active');
    }
    
    // 5. Подсвечиваем активную кнопку
    if (evt && evt.currentTarget) {
        evt.currentTarget.classList.add('active');
    } else {
        for (var k = 0; k < buttons.length; k++) {
            var attr = buttons[k].getAttribute('onclick') || '';
            if (attr.indexOf("'" + tabId + "'") !== -1) {
                buttons[k].classList.add('active');
            }
        }
    }

    // Закрываем шторку меню профиля
    const dropdown = document.getElementById('profile-dropdown');
    if (dropdown) {
        dropdown.classList.remove('show');
    }

    // Очищаем адресную строку браузера (кроме вкладки admin, где важен параметр ?db)
    if (tabId !== 'admin') {
        try {
            window.history.replaceState({}, document.title, window.location.pathname);
        } catch (e) {}
    }
}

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
            }
        })
        .catch(() => { /* сетевые сбои поллинга не показываем пользователю */ })
        .finally(() => { pollInFlight = false; });
    }

    document.addEventListener('DOMContentLoaded', checkForUpdates);
    setInterval(checkForUpdates, POLL_INTERVAL_MS);
})();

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
