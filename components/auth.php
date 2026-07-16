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
            if ($u['name'] === $username && (string)$u['password'] === (string)$password) {
                $_SESSION['user'] = [
                    'id'               => $u['id'],
                    'name'             => $u['name'],
                    'current_workshop' => (int)$u['current_workshop'],
                    'avatar'           => $u['avatar'] ?? '👤',
                    'role'             => $u['role'] ?? 'worker'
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

// ======================
// Если это страница авторизации (нет полной HTML-структуры)
// ======================
if (!isset($user_role) && !isset($_SESSION['user'])) {  // Проверяем, что мы на странице логина
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <title>Вход в систему</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
<?php } ?>

<div class="auth-wrapper">
    <div class="auth-card">
        <h2>🔑 Вход в систему</h2>
        
        <?php if (!empty($auth_error)): ?>
            <div class="alert-card danger" style="margin-bottom: 15px; min-height: auto;">
                <span style="font-size: 13px; font-weight: 500;"><?php echo htmlspecialchars($auth_error); ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" action="index.php">
            <input type="hidden" name="login_user" value="1">
            
            <label for="username">Имя сотрудника</label>
            <input type="text" name="username" id="username" required placeholder="Введите ваше имя...">
            
            <label for="password">Пароль</label>
            <input type="password" name="password" id="password" required placeholder="Введите пароль...">
            
            <button type="submit" class="btn btn-success">Войти в смену</button>
        </form>
    </div>
</div>

<?php 
// Закрываем body и html только если мы на странице логина
if (!isset($user_role) && !isset($_SESSION['user'])) { 
?>
</body>
</html>
<?php } ?>
