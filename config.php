<?php
// config.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. Вспомогательные функции для JSON (перенесли вверх, чтобы использовать при загрузке цехов)
function load_json(string $filename): array {
    if (!file_exists($filename)) {
        return [];
    }
    $content = file_get_contents($filename);
    return json_decode($content, true) ?: [];
}

function save_json(string $filename, array $data): void {
    $dir = dirname($filename);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($filename, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

// 2. Пути к файлам данных
define('STOCKS_FILE', __DIR__ . '/data/stocks.json');
define('HISTORY_FILE', __DIR__ . '/data/history.json');
define('USERS_FILE', '/var/www/data/users.json');
define('WORKSHOPS_FILE', __DIR__ . '/data/workshops.json'); // Добавили путь к списку цехов
define('ROOT_PATH', __DIR__); 
define('API_PATH', ROOT_PATH . '/api.php');
define('API_URL', '/api.php');
// Константы для ядра ERP
define('ERP_DIR', __DIR__ .'/db_json');

// 3. Динамическая загрузка справочника цехов из JSON
$WORKSHOPS_DB = [];
$raw_workshops = load_json(WORKSHOPS_FILE);

foreach ($raw_workshops as $ws) {
    if (isset($ws['id'])) {
        // Приводим ID к числу (int), чтобы сохранить совместимость с остальным кодом системы
        $id = (int)$ws['id']; 
        $WORKSHOPS_DB[$id] = [
            'name' => $ws['name'] ?? 'Неизвестный цех',
            'db'   => $ws['db'] ?? 'data/unknown.json'
        ];
    }
}
