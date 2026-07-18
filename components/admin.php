<?php
// components/admin.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user']) || ($_SESSION['user']['role'] !== 'admin' && $_SESSION['user']['name'] !== 'admin')) {
    echo "<div class='alert-card danger'>Доступ запрещен.</div>";
    exit;
}

// Константа соли должна совпадать с auth.php
if (!defined('QR_SALT')) {
    define('QR_SALT', 'perfect_world_erp_secure_salt_2026');
}

$users = load_json(USERS_FILE);
$db_data = load_json(STOCKS_FILE);
$all_items = $db_data['items'] ?? [];

$current_db_id = isset($_GET['db']) ? (int)$_GET['db'] : 1;
if (!array_key_exists($current_db_id, $WORKSHOPS_DB)) {
    $current_db_id = 1;
}

$admin_error = '';
$admin_success = '';

// === ОБРАБОТЧИК ДЕЙСТВИЙ НАД ПОЛЬЗОВАТЕЛЯМИ ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['user_management_action'])) {
    $action = $_POST['user_management_action'];
    
    // Добавление или изменение пользователя
    if ($action === 'save_user') {
        $u_id = (int)($_POST['user_id'] ?? 0);
        $u_name = trim($_POST['user_name'] ?? '');
        $u_pass = trim($_POST['user_password'] ?? '');
        $u_role = trim($_POST['user_role'] ?? 'worker');
        $u_workshop = (int)($_POST['user_workshop'] ?? 1);
        $u_avatar = trim($_POST['user_avatar'] ?? '👤');

        if (!empty($u_name) && !empty($u_pass)) {
            if ($u_id > 0) {
                // Редактирование существующего
                foreach ($users as &$u) {
                    if ((int)$u['id'] === $u_id) {
                        $u['name'] = $u_name;
                        $u['password'] = $u_pass;
                        $u['role'] = $u_role;
                        $u['current_workshop'] = $u_workshop;
                        $u['avatar'] = $u_avatar;
                        break;
                    }
                }
                $admin_success = "Данные сотрудника «{$u_name}» обновлены.";
            } else {
                // Создание нового
                $max_id = 0;
                foreach ($users as $u) {
                    if ((int)$u['id'] > $max_id) $max_id = (int)$u['id'];
                }
                $users[] = [
                    "id" => $max_id + 1,
                    "name" => $u_name,
                    "password" => $u_pass,
                    "current_workshop" => $u_workshop,
                    "avatar" => $u_avatar,
                    "role" => $u_role
                ];
                $admin_success = "Сотрудник «{$u_name}» успешно добавлен в базу.";
            }
            save_json(USERS_FILE, $users);
        } else {
            $admin_error = "Имя и пароль сотрудника обязательны для заполнения.";
        }
    }
    
    // Удаление пользователя
    if ($action === 'delete_user') {
        $target_u_id = (int)($_POST['target_user_id'] ?? 0);
        if ($target_u_id === (int)$_SESSION['user']['id']) {
            $admin_error = "Вы не можете удалить сами себя!";
        } else {
            $filtered_users = array_filter($users, function($u) use ($target_u_id) {
                return (int)$u['id'] !== $target_u_id;
            });
            save_json(USERS_FILE, array_values($filtered_users));
            $admin_success = "Сотрудник удален из базы.";
            $users = array_values($filtered_users);
        }
    }
}

// === СТАРЫЙ ОБРАБОТЧИК (ORDERS & STOCKS) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_orders_json'])) {
    $raw_json = $_POST['orders_json_content'] ?? '';
    $decoded = json_decode($raw_json, true);
    if (json_last_error() === JSON_ERROR_NONE) {
        save_json(ERP_DIR . '/orders.json', $decoded);
        $admin_success = "✅ Файл orders.json успешно перезаписан!";
    } else { $admin_error = "🚨 Ошибка JSON: " . json_last_error_msg(); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_action'])) {
    $action = $_POST['admin_action'];
    if ($action === 'add_or_update') {
        $item_name = trim($_POST['item_name'] ?? '');
        $item_count = (int)($_POST['item_count'] ?? 0);
        $edit_id = isset($_POST['edit_item_id']) ? (int)$_POST['edit_item_id'] : 0;
        if (!empty($item_name)) {
            if ($edit_id > 0) {
                foreach ($all_items as &$item) {
                    if ((int)$item['id'] === $edit_id) { $item['name'] = $item_name; $item['qty'] = $item_count; break; }
                }
            } else {
                $max_id = 0; foreach ($all_items as $item) { if ((int)$item['id'] > $max_id) $max_id = (int)$item['id']; }
                $all_items[] = ["id" => $max_id + 1, "name" => $item_name, "workshop_id" => $current_db_id, "qty" => $item_count];
            }
            $db_data['items'] = array_values($all_items); save_json(STOCKS_FILE, $db_data);
            $admin_success = "Складские изменения сохранены.";
        }
    }
    if ($action === 'delete') {
        $target_id = (int)($_POST['item_id'] ?? 0);
        $all_items = array_filter($all_items, function($i) use ($target_id) { return (int)$i['id'] !== $target_id; });
        $db_data['items'] = array_values($all_items); save_json(STOCKS_FILE, $db_data);
    }
}

$orders_raw = file_get_contents(ERP_DIR . '/orders.json') ?: '[]';
$filtered_admin_items = array_filter($all_items, function($item) use ($current_db_id) {
    return (int)($item['workshop_id'] ?? 0) === $current_db_id;
});

// Вычисление текущего 9-часового токена для генерации QR на клиенте
$time_block = floor(time() / 32400);
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
<script src="js/qrcode.min.js"></script>

<style>
    /* Стили для контекстного меню действий */
    .context-menu-wrapper { position: relative; display: inline-block; }
    .context-trigger { background: none; border: none; color: var(--text-muted); cursor: pointer; padding: 5px 10px; font-size: 16px; border-radius: 4px; }
    .context-trigger:hover { background: #27272a; color: #fff; }
    .context-menu-list { display: none; position: absolute; right: 0; top: 100%; background: #1c1c1f; border: 1px solid #2d2d30; border-radius: 6px; z-index: 100; min-width: 120px; box-shadow: 0 4px 12px rgba(0,0,0,0.5); padding: 4px 0; }
    .context-menu-list button, .context-menu-list form button { width: 100%; text-align: left; background: none; border: none; padding: 8px 12px; color: #e4e4e7; font-size: 13px; cursor: pointer; display: block; }
    .context-menu-list button:hover { background: #2d2d30; color: #4ade80; }
    .context-menu-list .delete-btn:hover { color: #f87171; }
    
    /* Стили окон */
    .modal-overlay { display: none; position: fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.8); z-index:200; justify-content:center; align-items:center; }
    .modal-window { background:#1c1c1f; border: 1px solid #2d2d30; border-radius:12px; padding:20px; max-width:450px; width:90%; position:relative; box-shadow: 0 10px 25px rgba(0,0,0,0.5); }
    .modal-close { position:absolute; top:12px; right:12px; background:none; border:none; color:var(--text-muted); font-size:20px; cursor:pointer; }
    #qr-fullscreen-container { display:flex; flex-direction:column; align-items:center; justify-content:center; }
    #qr-canvas { background:#fff; padding:15px; border-radius:8px; margin-top:15px; }
</style>

<div class="admin-wrapper">
    <h2>🗄️ Администрирование системы</h2>
    
    <?php if (!empty($admin_error)): ?>
        <div class="alert-card danger" style="padding:10px; margin-bottom:15px;"><?php echo htmlspecialchars($admin_error); ?></div>
    <?php endif; ?>
    <?php if (!empty($admin_success)): ?>
        <div class="alert-card good" style="padding:10px; margin-bottom:15px;"><?php echo htmlspecialchars($admin_success); ?></div>
    <?php endif; ?>

    <!-- ТАБЛИЦА СУЩЕСТВУЮЩИХ ПОЛЬЗОВАТЕЛЕЙ (БАЗА) -->
    <div class="card" style="margin-bottom: 25px;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
            <h3>👥 Управление доступом сотрудников (База)</h3>
            <button class="btn btn-success" onclick="openUserModal(0)">➕ Новый сотрудник</button>
        </div>
        <div class="mobile-table-scroll">
            <table class="table">
                <thead>
                    <tr>
                        <th style="width:40px;">Аватар</th>
                        <th>Имя</th>
                        <th>Роль</th>
                        <th>Текущий цех</th>
                        <th style="text-align:right; width:60px;">Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                    <tr>
                        <td style="font-size: 1.3rem;"><?php echo htmlspecialchars($u['avatar'] ?? '👤'); ?></td>
                        <td><strong><?php echo htmlspecialchars($u['name']); ?></strong> <span style="font-size:11px; color:var(--text-muted);">(Pass: <?php echo htmlspecialchars($u['password']); ?>)</span></td>
                        <td>
                            <span class="badge <?php echo ($u['role'] ?? 'worker') === 'admin' ? 'danger' : 'good'; ?>">
                                <?php echo ($u['role'] ?? 'worker') === 'admin' ? 'Администратор' : 'Рабочий'; ?>
                            </span>
                        </td>
                        <td><?php echo htmlspecialchars($WORKSHOPS_DB[$u['current_workshop']]['name'] ?? 'Не назначен'); ?></td>
                        <td style="text-align:right;">
                            <div class="context-menu-wrapper">
                                <button class="context-trigger" onclick="toggleContextMenu(event, <?php echo $u['id']; ?>)">
                                    <i class="fa-solid fa-ellipsis-vertical"></i>
                                </button>
                                <div class="context-menu-list" id="context-<?php echo $u['id']; ?>">
                                    <button onclick="openUserModal(<?php echo htmlspecialchars(json_encode($u)); ?>)">✏️ Изменить</button>
                                    <button onclick="showUserQR(<?php echo $u['id']; ?>, '<?php echo $u['name']; ?>')">🔲 Показать QR</button>
                                    <form method="POST" action="" onsubmit="return confirm('Удалить сотрудника «<?php echo htmlspecialchars($u['name']); ?>»?');" style="margin:0;">
                                        <input type="hidden" name="user_management_action" value="delete_user">
                                        <input type="hidden" name="target_user_id" value="<?php echo $u['id']; ?>">
                                        <button type="submit" class="delete-btn" style="color:#f87171;">❌ Удалить</button>
                                    </form>
                                </div>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- РЕДАКТОР ORDERS.JSON И НОМЕНКЛАТУРА ЦЕХОВ -->
    <div class="card" style="margin-bottom: 25px;">
        <h3>📋 Редактирование ордеров (orders.json)</h3>
        <form method="POST" action="">
            <textarea name="orders_json_content" style="width: 100%; height: 150px; font-family: monospace; background: #1c1c1f; color: #4ade80; border: 1px solid var(--border-color); padding: 12px; border-radius: 8px; font-size: 13px;"><?php echo htmlspecialchars($orders_raw); ?></textarea>
            <button type="submit" name="save_orders_json" class="btn btn-success" style="margin-top: 10px;">💾 Сохранить изменения</button>
        </form>
    </div>

    <div class="db-selector-container card">
        <label for="db-select">Редактирование ресурсов:</label>
        <select id="db-select" style="margin-bottom:0;" onchange="location.href='index.php?db=' + this.value;">
            <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                <option value="<?php echo $id; ?>" <?php echo $current_db_id === $id ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($info['name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="admin-grid-layout" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px;">
        <div class="card">
            <h3 id="form-title">➕ Добавить деталь</h3>
            <form method="POST" action="index.php?db=<?php echo $current_db_id; ?>" id="admin-editor-form">
                <input type="hidden" name="admin_action" value="add_or_update">
                <input type="hidden" name="edit_item_id" id="edit_item_id" value="0">
                <label>Название детали:</label>
                <input type="text" name="item_name" id="form_item_name" required>
                <label>Количество (шт):</label>
                <input type="number" name="item_count" id="form_item_count" required value="0">
                <div style="display:flex; gap:10px; margin-top: 10px;">
                    <button type="submit" class="btn btn-success" style="flex:1;">Сохранить</button>
                    <button type="button" class="btn" id="reset-form-btn" style="display:none; background:#232326;" onclick="resetAdminForm()">Отмена</button>
                </div>
            </form>
        </div>

        <div class="card">
            <h3>📋 Номенклатура</h3>
            <div class="mobile-table-scroll" style="max-height: 300px; overflow-y: auto;">
                <table class="table">
                    <tbody>
                        <?php foreach ($filtered_admin_items as $item): $id = (int)$item['id']; ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($item['name']); ?></strong></td>
                                <td><?php echo (int)$item['qty']; ?> шт.</td>
                                <td style="text-align:right;">
                                    <button class="btn-mini btn-edit" onclick="prepareEdit('<?php echo $id; ?>', '<?php echo addslashes($item['name']); ?>', '<?php echo (int)$item['qty']; ?>')">✏️</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- МОДАЛЬНОЕ ОКНО: ДОБАВЛЕНИЕ/ИЗМЕНЕНИЕ СОТРУДНИКА -->
<div class="modal-overlay" id="user-modal">
    <div class="modal-window">
        <button class="modal-close" onclick="closeModals()">&times;</button>
        <h3 id="modal-user-title">👤 Данные сотрудника</h3>
        <form method="POST" action="">
            <input type="hidden" name="user_management_action" value="save_user">
            <input type="hidden" name="user_id" id="modal_user_id" value="0">
            
            <label>Имя сотрудника:</label>
            <input type="text" name="user_name" id="modal_user_name" required placeholder="Например: Иван">
            
            <label>Пароль (для админа / справочно для сотрудников):</label>
            <input type="text" name="user_password" id="modal_user_password" required placeholder="Введите пароль...">
            
            <label>Роль в системе:</label>
            <select name="user_role" id="modal_user_role">
                <option value="worker">Рабочий (Вход только по QR)</option>
                <option value="admin">Администратор (Доступен вход по паролю)</option>
            </select>
            
            <label>Закрепленный цех:</label>
            <select name="user_workshop" id="modal_user_workshop">
                <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
                    <option value="<?php echo $id; ?>"><?php echo htmlspecialchars($info['name']); ?></option>
                <?php endforeach; ?>
            </select>
            
            <label>Иконка / Аватар (эмодзи):</label>
            <input type="text" name="user_avatar" id="modal_user_avatar" value="👤" maxlength="4">
            
            <button type="submit" class="btn btn-success" style="width:100%; margin-top:15px;">💾 Сохранить сотрудника</button>
        </form>
    </div>
</div>

<!-- МОДАЛЬНОЕ ОКНО: ОТОБРАЖЕНИЕ QR-КОДА НА ВЕСЬ ЭКРАН -->
<div class="modal-overlay" id="qr-modal">
    <div class="modal-window" style="text-align:center;">
        <button class="modal-close" onclick="closeModals()">&times;</button>
        <h3>🔲 Временный пропуск сотрудника</h3>
        <h4 id="qr-employee-name" style="color:var(--text-muted); margin-bottom:5px;"></h4>
        <div id="qr-fullscreen-container">
            <div id="qr-canvas"></div>
        </div>
        <p style="font-size:12px; color:var(--text-muted); margin-top:15px; line-height:1.4;">
            Этот код обновляется автоматически каждые 9 часов.<br>Сотрудник может отсканировать его прямо с экрана вашего устройства.
        </p>
    </div>
</div>

<script>
// Передача соли и таймблока из PHP в JS для динамической склейки хэша
const qrSalt = "<?php echo QR_SALT; ?>";
const timeBlock = <?php echo $time_block; ?>;


// Контекстное меню
function toggleContextMenu(e, id) {
    e.stopPropagation();
    document.querySelectorAll('.context-menu-list').forEach(el => {
        if(el.id !== 'context-'+id) el.style.display = 'none';
    });
    const menu = document.getElementById('context-' + id);
    menu.style.display = (menu.style.display === 'block') ? 'none' : 'block';
}

document.addEventListener('click', () => {
    document.querySelectorAll('.context-menu-list').forEach(el => el.style.display = 'none');
});

// Работа с окнами сотрудников
function openUserModal(userData = 0) {
    if (userData === 0) {
        document.getElementById('modal-user-title').innerText = '➕ Добавить сотрудника';
        document.getElementById('modal_user_id').value = 0;
        document.getElementById('modal_user_name').value = '';
        document.getElementById('modal_user_password').value = '123';
        document.getElementById('modal_user_role').value = 'worker';
        document.getElementById('modal_user_workshop').value = 1;
        document.getElementById('modal_user_avatar').value = '👤';
    } else {
        document.getElementById('modal-user-title').innerText = '✏️ Изменить сотрудника ID ' + userData.id;
        document.getElementById('modal_user_id').value = userData.id;
        document.getElementById('modal_user_name').value = userData.name;
        document.getElementById('modal_user_password').value = userData.password;
        document.getElementById('modal_user_role').value = userData.role || 'worker';
        document.getElementById('modal_user_workshop').value = userData.current_workshop || 1;
        document.getElementById('modal_user_avatar').value = userData.avatar || '👤';
    }
    document.getElementById('user-modal').style.display = 'flex';
}

// Чистая JS-реализация SHA-256 без использования crypto.subtle (работает без HTTPS)
function generateSha256(ascii) {
    function rotateRight(n, x) { return (x >>> n) | (x << (32 - n)); }
    var mathPow = Math.pow, maxWord = mathPow(2, 32), result = '';
    var words = [], asciiLength = ascii.length;
    var hash = generateSha256.h = generateSha256.h || [];
    var k = generateSha256.k = generateSha256.k || [];
    var primeCounter = k.length, isPrime = {}, i, j;

    for (i = 2; primeCounter < 64; i++) {
        if (!isPrime[i]) {
            for (j = i << 1; j < 311; j += i) { isPrime[j] = true; }
            hash[primeCounter] = (mathPow(i, .5) * maxWord) | 0;
            k[primeCounter++] = (mathPow(i, 1 / 3) * maxWord) | 0;
        }
    }
    ascii += '\x80';
    while (ascii.length % 64 - 56) ascii += '\x00';
    for (i = 0; i < ascii.length; i++) {
        j = ascii.charCodeAt(i);
        if (j >> 8) return;
        words[i >> 2] |= j << ((3 - i % 4) * 8);
    }
    words[words.length] = ((asciiLength * 8) / maxWord) | 0;
    words[words.length] = (asciiLength * 8) | 0;
    for (j = 0; j < words.length;) {
        var w = words.slice(j, j += 16), oldHash = hash.slice(0);
        for (i = 0; i < 64; i++) {
            var w16 = w[i - 16], w15 = w[i - 15], w7 = w[i - 7], w2 = w[i - 2];
            var a = hash[0], e = hash[4];
            var temp1 = hash[7] + (rotateRight(6, e) ^ rotateRight(11, e) ^ rotateRight(25, e)) + ((e & hash[5]) ^ (~e & hash[6])) + k[i] + (w[i] = (i < 16 ? w[i] : (w[i - 16] + (rotateRight(7, w15) ^ rotateRight(18, w15) ^ (w15 >>> 3)) + w[i - 7] + (rotateRight(17, w2) ^ rotateRight(19, w2) ^ (w2 >>> 10))) | 0));
            var temp2 = (rotateRight(2, a) ^ rotateRight(13, a) ^ rotateRight(22, a)) + ((a & hash[1]) ^ (a & hash[2]) ^ (hash[1] & hash[2]));
            hash = [(temp1 + temp2) | 0].concat(hash);
            hash[4] = (hash[4] + temp1) | 0;
        }
        for (i = 0; i < 8; i++) { hash[i] = (hash[i] + oldHash[i]) | 0; }
    }
    for (i = 0; i < 8; i++) {
        var s = hash[i] >>> 0;
        result += ((s >> 24) & 0xff).toString(16).padStart(2, '0') + ((s >> 16) & 0xff).toString(16).padStart(2, '0') + ((s >> 8) & 0xff).toString(16).padStart(2, '0') + (s & 0xff).toString(16).padStart(2, '0');
    }
    return result;
}

// Измененная функция генерации QR (убран await, теперь она синхронная)
function showUserQR(userId, userName) {
    document.getElementById('qr-employee-name').innerText = userName;
    const canvas = document.getElementById('qr-canvas');
    canvas.innerHTML = ''; 
    
    // 1. Генерируем хэш токена (больше не требует await)[cite: 1]
    const secretMessage = userId + "_" + timeBlock + "_" + qrSalt;
    const finalToken = generateSha256(secretMessage);

    // 2. Автоматически собираем базовый URL[cite: 1]
    const baseUri = window.location.protocol + "//" + window.location.host + window.location.pathname;
    
    // 3. Формируем итоговую прямую ссылку для входа[cite: 1]
    const loginLink = baseUri + "?login_qr=" + finalToken;

    // 4. Зашиваем ссылку прямо в QR-код[cite: 1]
    new QRCode(canvas, {
        text: loginLink,
        width: 200,
        height: 200,
        colorDark : "#111111",
        colorLight : "#ffffff",
        correctLevel : QRCode.CorrectLevel.H
    });
    
    // Добавляем текстовую ссылку под кодом[cite: 1]
    let textKeyHolder = document.getElementById('qr-text-token-field');
    if (!textKeyHolder) {
        textKeyHolder = document.createElement('input');
        textKeyHolder.id = 'qr-text-token-field';
        textKeyHolder.type = 'text';
        textKeyHolder.readOnly = true;
        textKeyHolder.style = 'width:100%; max-width:230px; margin-top:10px; text-align:center; font-family:monospace; font-size:11px; padding:4px; background:#27272a; color:#4ade80; border:1px solid #3f3f46; border-radius:4px;';
        canvas.parentNode.appendChild(textKeyHolder);
    }
    textKeyHolder.value = loginLink;
    
    document.getElementById('qr-modal').style.display = 'flex';
}

function closeModals() {
    document.getElementById('user-modal').style.display = 'none';
    document.getElementById('qr-modal').style.display = 'none';
}

function prepareEdit(id, name, qty) {
    document.getElementById('form-title').innerText = '✏️ Редактировать деталь ID ' + id;
    document.getElementById('edit_item_id').value = id;
    document.getElementById('form_item_name').value = name;
    document.getElementById('form_item_count').value = qty;
    document.getElementById('reset-form-btn').style.display = 'inline-block';
}
function resetAdminForm() {
    document.getElementById('form-title').innerText = '➕ Добавить деталь';
    document.getElementById('edit_item_id').value = '0';
    document.getElementById('admin-editor-form').reset();
    document.getElementById('reset-form-btn').style.display = 'none';
}
</script>
