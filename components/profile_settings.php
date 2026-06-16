<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../config.php';

$profile_error = '';
$profile_success = '';

// Вычисляем текущий ID цеха для корректного select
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $new_workshop = (int)($_POST['user_workshop'] ?? 1);
    $new_avatar = trim($_POST['user_avatar'] ?? '👤');
    $new_password = trim($_POST['user_password'] ?? '');
    
    if (array_key_exists($new_workshop, $WORKSHOPS_DB)) {
        $users = load_json(USERS_FILE);
        $user_id = $_SESSION['user']['id'];
        $updated = false;
        
        foreach ($users as &$u) {
            if ($u['id'] == $user_id) {
                // Обновляем цех и аватар
                $u['current_workshop'] = $new_workshop;
                $u['avatar'] = $new_avatar;
                
                $_SESSION['user']['current_workshop'] = $new_workshop;
                $_SESSION['user']['avatar'] = $new_avatar;
                
                // Если введен новый пароль — обновляем и его
                if (!empty($new_password)) {
                    $u['password'] = $new_password;
                    $_SESSION['user']['password'] = $new_password;
                }
                
                $updated = true;
                break;
            }
        }
        
        if ($updated) {
            save_json(USERS_FILE, $users);
            $profile_success = "Профиль успешно обновлён!";
            $current_ws_id = $new_workshop;
        } else {
            $profile_error = "Пользователь не найден в базе данных.";
        }
    } else {
        $profile_error = "Выбран неверный цех.";
    }
}
?>

<div class="profile-settings-wrapper">
    <h2>⚙️ Настройки профиля сотрудника</h2>
    
    <?php if (!empty($profile_error)): ?>
        <div class="alert-card danger" style="padding:10px; margin-bottom:15px;"><?php echo htmlspecialchars($profile_error); ?></div>
    <?php endif; ?>
    <?php if (!empty($profile_success)): ?>
        <div class="alert-card good" style="padding:10px; margin-bottom:15px;"><?php echo htmlspecialchars($profile_success); ?></div>
    <?php endif; ?>

    <div class="card">
        <form method="POST" action="<?php echo htmlspecialchars($_SERVER['REQUEST_URI']); ?>">
            <input type="hidden" name="update_profile" value="1">
            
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
            
            <button type="submit" class="btn btn-success" style="width: 100%; margin-top: 15px;">Сохранить изменения</button>
        </form>
    </div>
</div>
