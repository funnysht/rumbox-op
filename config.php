<?php
// config.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Пути к файлам данных
define('STOCKS_FILE', __DIR__ . '/data/stocks.json');
define('HISTORY_FILE', __DIR__ . '/data/history.json');
define('USERS_FILE', __DIR__ . '/data/users.json');

// Константы для ядра ERP
define('ERP_DIR', __DIR__ . '/db_json');

// Справочник цехов (ID => Название)
$WORKSHOPS_DB = [
    1 => ['name' => 'Лазерный цех (Laser)', 'db' => 'data/laser.json'], // Для обратной совместимости, если нужно
    2 => ['name' => 'УФ-Печать (UV_Print)', 'db' => 'data/uv.json'],
    3 => ['name' => 'Сборочный цех (Assembly)', 'db' => 'data/assembly.json'],
    4 => ['name' => 'Упаковка (Pack_Zone)', 'db' => 'data/pack.json']
];

// Вспомогательные функции для JSON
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
