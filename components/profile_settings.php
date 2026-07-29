<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Вычисляем текущий ID цеха для корректного select при первой отрисовке.
// Сама отправка формы теперь идёт через AJAX (см. скрипт в конце файла) — без
// перезагрузки страницы, без POST-обработчика тут: логика сохранения
// переехала в api.php (action=update_profile), с атомарной блокировкой
// USERS_FILE вместо старой связки load_json()+save_json().
$current_raw = $_SESSION['user']['current_workshop'] ?? 1;
$current_ws_id = 1;
if (is_numeric($current_raw)) {
    $current_ws_id = (int)$current_raw;
} else {
    foreach ($WORKSHOPS_DB as $id => $info) {
        if ($info['name'] === $current_raw) {
            $current_ws_id = $id;
            break;
        }
    }
}
?>

<div class="profile-settings-wrapper">
    <h2>⚙️ Настройки профиля сотрудника</h2>

    <div id="profile-settings-message" style="display: none; padding: 10px; margin-bottom: 15px; border-radius: 6px;"></div>

    <div class="card">
        <form id="profile-settings-form">
            <label>Ваше имя:</label>
            <input type="text" value="<?php echo htmlspecialchars($_SESSION['user']['name']); ?>" disabled style="opacity: 0.6; background-color: #252529;">

            <label for="user_workshop">Рабочий цех / Участок:</label>
            <select name="user_workshop" id="user_workshop" required>
                <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                    <option value="<?php echo $id; ?>" <?php echo $current_ws_id === $id ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($info['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="user_avatar">Выберите ваш аватар (эмоджи):</label>
            <select name="user_avatar" id="user_avatar" required>
                <?php
                $avatars = ['👤', '👨‍💻', '👩‍💻', '🦊', '🐻', '🐱', '🦁', '🦉', '🛠️', '🎨', '🚀', '⚡'];
                $current_avatar = $_SESSION['user']['avatar'] ?? '👤';
                foreach ($avatars as $av) {
                    $selected = ($current_avatar === $av) ? 'selected' : '';
                    echo "<option value=\"{$av}\" {$selected}>{$av}</option>";
                }
                ?>
            </select>

            <label for="user_password">Новый пароль (оставьте пустым, если не хотите менять):</label>
            <input type="password" name="user_password" id="user_password" placeholder="Введите новый пароль...">

            <button type="submit" id="profile-settings-submit-btn" class="btn btn-success" style="width: 100%; margin-top: 15px;">Сохранить изменения</button>
        </form>
    </div>
</div>

<script>
document.getElementById('profile-settings-form').addEventListener('submit', async (e) => {
    e.preventDefault();

    const submitBtn = document.getElementById('profile-settings-submit-btn');
    const messageEl = document.getElementById('profile-settings-message');
    const passwordInput = document.getElementById('user_password');

    const workshop = document.getElementById('user_workshop').value;
    const avatar = document.getElementById('user_avatar').value;
    const password = passwordInput.value.trim();

    const nativeText = submitBtn.innerText;
    submitBtn.disabled = true;
    submitBtn.innerText = 'Сохранение...';
    messageEl.style.display = 'none';

    try {
        const response = await fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'update_profile',
                workshop: workshop,
                avatar: avatar,
                password: password
            })
        });
		const result = await response.json();
 
        if (!result.success) {
            throw new Error(result.error || 'Не удалось сохранить профиль.');
        }
 
        // 1. Обновляем аватар в шапке
        const headerAvatar = document.getElementById('header-avatar');
        if (headerAvatar) {
            headerAvatar.innerText = avatar;
        }

        // 2. Получаем текстовое название выбранного цеха
        const workshopSelect = document.getElementById('user_workshop');
        const selectedWorkshopName = workshopSelect.options[workshopSelect.selectedIndex].text;

        // 3. Подменяем заголовок во вкладке "Смена"
        const shiftHeader = document.querySelector('#mode-orders-block h3');
        if (shiftHeader) {
            shiftHeader.innerText = '📋 Задачи цеха: ' + selectedWorkshopName;
        }

        // 4. Сбрасываем слепок старых задач, чтобы поллинг отрендерил новые
        if (typeof __tasksSnapshot !== 'undefined') {
            __tasksSnapshot = {}; 
        }
        
        // 5. Очищаем контейнер задач и показываем лоадер
        const tasksContainer = document.getElementById('tasks-container');
        if (tasksContainer) {
            tasksContainer.innerHTML = '<div style="padding: 20px; text-align: center; color: #a1a1aa;">⏳ Обновление данных цеха...</div>';
        }

        // 6. Сбрасываем флаг загрузки деталей для режима свободного производства
        if (typeof __freeformItemsLoaded !== 'undefined') {
            __freeformItemsLoaded = false;
        }

        // 7. Очищаем поле ввода пароля (сообщение об успехе убрано, т.к. происходит редирект)
        passwordInput.value = '';

        // 8. Инициируем переход на вкладку "Смена" (укажите актуальный ID вкладки, если он отличается от 'shift')
        if (typeof openTab === 'function') {
            openTab(null, 'work-shift'); 
        }

        // 9. Принудительно запрашиваем новые данные сервера без ожидания таймера 3-х секунд
        if (typeof pollMyTasks === 'function') pollMyTasks();
        if (typeof loadFreeformItems === 'function') loadFreeformItems();

    } catch (err) {
        // ... (оставляем старый блок catch без изменений)

        messageEl.className = 'alert-card danger';
        messageEl.style.display = 'block';
        messageEl.innerText = err.message;
    } finally {
        submitBtn.disabled = false;
        submitBtn.innerText = nativeText;
    }
});
</script>
