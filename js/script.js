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

    // Очищаем адресную строку браузера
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
