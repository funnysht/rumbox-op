<?php
// auth.php
$auth_error = '';
// Запоминаем режим, чтобы после перезагрузки страницы показать правильное окно
$current_mode = 'qr'; 

if (!defined('QR_SALT')) {
    define('QR_SALT', 'perfect_world_erp_secure_salt_2026');
}

function getValidTokens($user_id) {
    $time_block = floor(time() / 32400); 
    $salt = QR_SALT;
    return [
        hash('sha256', $user_id . '_' . $time_block . '_' . $salt),
        hash('sha256', $user_id . '_' . ($time_block - 1) . '_' . $salt)
    ];
}

// 1. МГНОВЕННЫЙ ВХОД: Через внешний сканер (GET)
if (isset($_GET['login_qr'])) {
    $qr_token = trim($_GET['login_qr']);
    $users = load_json(USERS_FILE);
    $found_user = null;

    foreach ($users as $u) {
        if (in_array($qr_token, getValidTokens($u['id']), true)) {
            $found_user = $u;
            break;
        }
    }

    if ($found_user) {
        $_SESSION['user'] = [
            'id'               => $found_user['id'],
            'name'             => $found_user['name'],
            'current_workshop' => (int)$found_user['current_workshop'],
            'avatar'           => $found_user['avatar'] ?? '👤',
            'role'             => $found_user['role'] ?? 'worker'
        ];
        header("Location: index.php");
        exit;
    } else {
        $auth_error = 'Срок действия QR-кода истек или код неверен.';
        $current_mode = 'qr';
    }
}

// 2. ОБРАБОТКА POST-ЗАПРОСОВ
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $users = load_json(USERS_FILE);
    $found_user = null;

    if (isset($_POST['qr_token'])) {
        $qr_token = trim($_POST['qr_token']);
        if (strpos($qr_token, 'login_qr=') !== false) {
            $parts = explode('login_qr=', $qr_token);
            $qr_token = end($parts);
        }

        foreach ($users as $u) {
            if (in_array($qr_token, getValidTokens($u['id']), true)) {
                $found_user = $u;
                break;
            }
        }
        if (!$found_user) {
            $auth_error = 'Невалидный токен или срок действия QR-кода истек.';
            $current_mode = 'qr';
        }
    } 
    elseif (isset($_POST['login_user'])) {
        $current_mode = 'password'; // Переключаем режим на пароли, чтобы при ошибке не сбрасывало на камеру
        $username = trim($_POST['username'] ?? '');
        $password = trim($_POST['password'] ?? '');

        if (!empty($username) && !empty($password)) {
            foreach ($users as $u) {
                if ($u['name'] === $username && (string)$u['password'] === (string)$password) {
                    if (($u['role'] ?? 'worker') === 'admin') {
                        $found_user = $u;
                    } else {
                        $auth_error = 'Вход по паролю разрешен только администраторам';
                    }
                    break;
                }
            }
            if (!$found_user && empty($auth_error)) {
                $auth_error = 'Неверное имя пользователя или пароль';
            }
        } else {
            $auth_error = 'Заполните все поля';
        }
    }

    if ($found_user) {
        $_SESSION['user'] = [
            'id'               => $found_user['id'],
            'name'             => $found_user['name'],
            'current_workshop' => (int)$found_user['current_workshop'],
            'avatar'           => $found_user['avatar'] ?? '👤',
            'role'             => $found_user['role'] ?? 'worker'
        ];
        header("Location: index.php");
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Авторизация в ERP</title>
    <link rel="stylesheet" href="css/style.css">
    <script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js"></script>
    <style>
        .auth-container-fixed { display: flex; justify-content: center; align-items: center; min-height: 100vh; background: #09090b; padding: 20px; }
        .camera-wrapper { width: 100%; max-width: 320px; margin: 0 auto 15px; border-radius: 12px; overflow: hidden; border: 2px solid #2d2d30; background: #000; position: relative; aspect-ratio: 4/3; }
        #webcam-video { width: 100%; height: 100%; object-fit: cover; }
        .camera-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; border: 4px solid transparent; box-sizing: border-box; pointer-events: none; }
        .scanning .camera-overlay { border-image: linear-gradient(to bottom, #3b82f6, #1d4ed8) 1; animation: blink 1.5s infinite; }
        @keyframes blink { 0%, 100% { opacity: 0.6; } 50% { opacity: 0.2; } }
        .switch-btn-container { margin-top: 20px; text-align: center; border-top: 1px solid #2d2d30; padding-top: 15px; }
        .hidden { display: none !important; }
    </style>
</head>
<body>

<div class="auth-container-fixed">
    <div class="auth-card" style="width: 100%; max-width: 400px;">
        <h2 id="auth-title" style="text-align:center; margin-bottom:20px;">
            <?php echo ($current_mode === 'password') ? '🔒 Вход администратора' : '📸 Сканирование QR-кода'; ?>
        </h2>
        
        <?php if (!empty($auth_error)): ?>
            <div class="alert-card danger" style="margin-bottom: 15px; padding: 10px;">
                <span style="font-size: 13px; font-weight: 500;"><?php echo htmlspecialchars($auth_error); ?></span>
            </div>
        <?php endif; ?>

        <form id="hidden-qr-form" method="POST" action="" class="hidden">
            <input type="hidden" name="qr_token" id="hidden-qr-token">
        </form>

        <!-- РЕЖИМ 1: Камера -->
        <div id="qr-auth-section" class="<?php echo ($current_mode === 'password') ? 'hidden' : ''; ?>">
            <div class="camera-wrapper scanning">
                <video id="webcam-video" autoplay playsinline muted></video>
                <div class="camera-overlay"></div>
                <canvas id="qr-buffer-canvas" class="hidden"></canvas>
            </div>
            <p style="text-align:center; color:var(--text-muted); font-size:13px; margin-top:5px;">
                Покажите QR-код в камеру или отсканируйте его стандартным приложением телефона.
            </p>
            <div class="switch-btn-container">
                <button type="button" class="btn btn-secondary" style="width:100%;" onclick="toggleAuthMode('password')">Вход по паролю (Для админов)</button>
            </div>
        </div>

        <!-- РЕЖИМ 2: Пароль -->
        <div id="password-auth-section" class="<?php echo ($current_mode === 'qr') ? 'hidden' : ''; ?>">
            <form method="POST" action="">
                <input type="hidden" name="login_user" value="1">
                <div style="margin-bottom: 12px;">
                    <label for="username" style="display:block; margin-bottom:5px;">Логин администратора</label>
                    <input type="text" name="username" id="username" placeholder="Администратор..." style="width:100%;">
                </div>
                <div style="margin-bottom: 15px;">
                    <label for="password" style="display:block; margin-bottom:5px;">Пароль</label>
                    <input type="password" name="password" id="password" placeholder="••••••••" style="width:100%;">
                </div>
                <button type="submit" class="btn btn-success" style="width:100%;">Войти в панель</button>
            </form>
            <div class="switch-btn-container">
                <button type="button" class="btn btn-secondary" style="width:100%;" onclick="toggleAuthMode('qr')">Включить камеру обратно</button>
            </div>
        </div>
    </div>
</div>

<script>
let videoStream = null;
let animationFrameId = null;
// Подгружаем исходное состояние из PHP
let currentMode = "<?php echo $current_mode; ?>";

const video = document.getElementById('webcam-video');
const canvas = document.getElementById('qr-buffer-canvas');
const ctx = canvas.getContext('2d', { willReadFrequently: true });

async function startCamera() {
    if (currentMode !== 'qr') return;
    try {
        videoStream = await navigator.mediaDevices.getUserMedia({ 
            video: { facingMode: "environment", width: { ideal: 640 }, height: { ideal: 480 } } 
        });
        video.srcObject = videoStream;
        video.setAttribute("playsinline", true);
        video.play();
        animationFrameId = requestAnimationFrame(tick);
    } catch (err) {
        console.error("Ошибка доступа к камере: ", err);
    }
}

function stopCamera() {
    if (videoStream) {
        videoStream.getTracks().forEach(track => track.stop());
        videoStream = null;
    }
    if (animationFrameId) {
        cancelAnimationFrame(animationFrameId);
        animationFrameId = null;
    }
}

function tick() {
    if (currentMode !== 'qr') return;
    if (video.readyState === video.HAVE_ENOUGH_DATA) {
        canvas.height = video.videoHeight;
        canvas.width = video.videoWidth;
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        
        const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
        const code = jsQR(imageData.data, imageData.width, imageData.height, {
            inversionAttempts: "dontInvert",
        });

        if (code) {
            document.getElementById('hidden-qr-token').value = code.data;
            stopCamera();
            document.getElementById('hidden-qr-form').submit();
            return;
        }
    }
    animationFrameId = requestAnimationFrame(tick);
}

function toggleAuthMode(mode) {
    currentMode = mode;
    const qrSection = document.getElementById('qr-auth-section');
    const passSection = document.getElementById('password-auth-section');
    const titleEl = document.getElementById('auth-title');

    if (mode === 'password') {
        stopCamera();
        qrSection.classList.add('hidden');
        passSection.classList.remove('hidden');
        titleEl.innerText = '🔒 Вход администратора';
    } else {
        passSection.classList.add('hidden');
        qrSection.classList.remove('hidden');
        titleEl.innerText = '📸 Сканирование QR-кода';
        startCamera();
    }
}

window.addEventListener('DOMContentLoaded', () => {
    if (currentMode === 'qr') {
        startCamera();
    }
});
</script>

</body>
</html>
