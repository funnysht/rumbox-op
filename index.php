<?php
require_once 'config.php';
$critical_limit = 15; 
$is_db = isset($_GET['db']); 
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <title>Учёт Производства Румбоксов</title>
    <link rel="stylesheet" href="css/style.css">
    <script src="js/script.js"></script>
</head>
<body>

<?php if (!isset($_SESSION['user'])): ?>
    <?php include 'components/auth.php'; ?>
<?php else: ?>

    <?php 
    // Получаем ID цеха текущего пользователя сразу после успешного входа
    $user_ws = (int)($_SESSION['user']['current_workshop'] ?? 1); 
    ?>

    <header>
        <div class="user-profile-container">
            <div class="avatar-circle" onclick="toggleProfileMenu(event)">
                <?php echo htmlspecialchars($_SESSION['user']['avatar'] ?? '👤'); ?>
            </div>
            <div id="profile-dropdown" class="profile-menu">
                <div class="menu-user-info">
                    <strong><?php echo htmlspecialchars($_SESSION['user']['name']); ?></strong>
                    <span class="menu-workshop-badge">
                        <?php 
                        echo htmlspecialchars($WORKSHOPS_DB[$user_ws]['name'] ?? 'Не привязан'); 
                        ?>
                    </span>
                </div>
                <hr>
                <button class="menu-item-btn" onclick="openTab(event, 'profile-settings')">Настройки</button>
                <a href="index.php?logout=1" class="menu-item-btn logout-link">Выход</a>
            </div>
        </div>
        <nav>
            <button class="tab-btn <?php echo !$is_db ? 'active' : ''; ?>" onclick="openTab(event, 'work-shift')">Смена</button>
            <button class="tab-btn" onclick="openTab(event, 'monitor')">Склад</button>
            <button class="tab-btn" onclick="openTab(event, 'history-tab')">Логи</button>
            <button class="tab-btn <?php echo $is_db ? 'active' : ''; ?>" onclick="openTab(event, 'admin')">База</button>
        </nav>
    </header>

    <main class="container">

        <section id="work-shift" class="tab-content" style="display: <?php echo !$is_db ? 'block' : 'none'; ?>;">
            <?php 
            $ws_name = $WORKSHOPS_DB[$user_ws]['name'] ?? 'Неизвестный цех';
            ?>
            <h2>Текущая смена: <?php echo htmlspecialchars($ws_name); ?></h2>
            
            <div class="card">
                <?php if ($user_ws === 1): ?>
                    <h3>🛠️ Интерфейс: Участок сборки</h3>
                    <p style="color: var(--text-muted);">Здесь будет добавление готовых румбоксов и списание полуфабрикатов.</p>
                <?php elseif ($user_ws === 2): ?>
                    <h3>📦 Интерфейс: Склад комплектующих</h3>
                    <p style="color: var(--text-muted);">Здесь будет приёмка сырья, фурнитуры и выдача материалов.</p>
                <?php elseif ($user_ws === 3): ?>
                    <h3>🔥 Интерфейс: Лазерная резка</h3>
                    <p style="color: var(--text-muted);">Здесь будет учёт нарезанных листов фанеры/акрила.</p>
                <?php elseif ($user_ws === 4): ?>
                    <h3>🎨 Интерфейс: УФ печать</h3>
                    <p style="color: var(--text-muted);">Здесь будет отмечаться объём запечатанных элементов.</p>
                <?php elseif ($user_ws === 5): ?>
                    <h3>🤖 Интерфейс: 3D печать</h3>
                    <p style="color: var(--text-muted);">Здесь будет запуск принтеров в работу и сбор готовых фигурок.</p>
                <?php else: ?>
                    <h3>⚠️ Ошибка</h3>
                    <p style="color: var(--danger);">К вашему профилю не привязан действующий цех. Измените его в настройках.</p>
                <?php endif; ?>
                
                <hr style="border: 0; border-top: 1px solid var(--border-color); margin: 15px 0;">
                <button class="btn btn-secondary" onclick="openTab(event, 'profile-settings')" style="width: 100%;">Сменить рабочий цех</button>
            </div>
        </section>

        <section id="monitor" class="tab-content" style="display: none;">
            <div class="search-container">
                <input type="text" id="warehouse-search" placeholder="🔍 Начните писать название детали..." oninput="filterWarehouseItems()">
            </div>

            <div id="warehouse-lists">
                <?php foreach ($WORKSHOPS_DB as $ws_id => $ws_info): ?>
                    <?php $items = load_json($ws_info['db']); ?>
                    <div class="workshop-section-group">
                        <div class="workshop-divider-title"><?php echo htmlspecialchars($ws_info['name']); ?></div>
                        <div class="alert-zone">
                            <?php if(!empty($items) && is_array($items)): ?>
                                <?php foreach ($items as $row): ?>
                                    <?php 
                                    $item_name = $row['name'] ?? 'Неизвестная деталь';
                                    $count = (int)($row['count'] ?? 0);
                                    ?>
                                    <div class="alert-card <?php echo ($count < $critical_limit) ? 'danger' : 'good'; ?>" data-name="<?php echo mb_strtolower($item_name); ?>">
                                        <h4><?php echo htmlspecialchars($item_name); ?></h4>
                                        <span class="count"><?php echo $count; ?> шт.</span>
                                        <?php if ($count < $critical_limit): ?>
                                            <div class="warning-text">⚠️ Осталось мало</div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="empty-notify-text">В этом цеху пока нет сохранённых позиций.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <section id="history-tab" class="tab-content" style="display: none;">
            <?php include 'components/history.php'; ?>
        </section>

        <section id="admin" class="tab-content" style="display: <?php echo $is_db ? 'block' : 'none'; ?>;">
            <?php include 'components/admin.php'; ?>
        </section>

        <section id="profile-settings" class="tab-content" style="display: none;">
            <?php include 'components/profile_settings.php'; ?>
        </section>

    </main>

<?php endif; ?>

</body>
</html>
