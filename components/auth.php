<?php
// Так как этот файл инклудится в index.php, где config.php УЖЕ подключен,
// дополнительные require_once здесь не требуются.

$auth_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login_user'])) {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (!empty($username) && !empty($password)) {
        $users = load_json(USERS_FILE);
        $found = false;

        foreach ($users as $u) {
            // Прямое сравнение строк без mb_strtolower, чтобы не зависеть от модулей Ubuntu
            if ($u['name'] === $username && (string)$u['password'] === (string)$password) {
                $_SESSION['user'] = [
                    'id'               => $u['id'],
                    'name'             => $u['name'],
                    'current_workshop' => (int)$u['current_workshop'],
                    'avatar'           => $u['avatar'] ?? '👤',
                    'role'             => $u['role'] ?? 'worker' // Передаем роль в сессию (по умолчанию worker)
                ];
                $found = true;
                break;
            }
        }

        if ($found) {
            header("Location: index.php");
            exit;
        } else {
            $auth_error = 'Неверное имя пользователя или пароль';
        }
    } else {
        $auth_error = 'Заполните все поля';
    }
}
?>

<div class="auth-container" style="max-width: 400px; margin: 100px auto; padding: 20px;">
    <div class="card">
        <h2 style="text-align: center; margin-bottom: 20px;">🔑 Вход в систему</h2>
        
        <?php if (!empty($auth_error)): ?>
            <div class="alert-card danger" style="padding: 10px; margin-bottom: 15px;">
                <?php echo htmlspecialchars($auth_error); ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="index.php">
            <input type="hidden" name="login_user" value="1">
            
            <label for="username">Имя сотрудника:</label>
            <input type="text" name="username" id="username" required placeholder="Введите ваше имя..." style="width: 100%; margin-bottom: 15px; padding: 10px;">
            
            <label for="password">Пароль:</label>
            <input type="password" name="password" id="password" required placeholder="Введите пароль..." style="width: 100%; margin-bottom: 20px; padding: 10px;">
            
            <button type="submit" class="btn btn-success" style="width: 100%; padding: 12px;">Войти в смену</button>
        </form>
    </div>
</div>
