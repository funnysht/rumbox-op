<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ОПРЕДЕЛЕНИЕ ПУТЕЙ К ФАЙЛАМ ДАННЫХ
// Используем __DIR__, чтобы пути корректно разрешались и в корневом index.php, 
// и при подключении компонентов из папки components/ внутри WSL.
define('USERS_FILE', 'data/users.json');
define('HISTORY_FILE', 'data/history.json');

// ГЛОБАЛЬНАЯ КОНФИГУРАЦИЯ ЦЕХОВ И ИХ БАЗ ДАННЫХ
$WORKSHOPS_DB = [
    1 => [
        'name' => 'Участок сборки',
        'db'   => 'data/sklad.json' // База по умолчанию или общая
    ],
    2 => [
        'name' => 'Склад комплектующих',
        'db'   => 'data/sklad.json'
    ],
    3 => [
        'name' => 'Лазерная резка',
        'db'   => 'data/laser.json'
    ],
    4 => [
        'name' => 'УФ печать',
        'db'   => 'data/uv.json'
    ],
    5 => [
        'name' => '3D печать',
        'db'   => 'data/3d_print.json'
    ]
];

/**
 * Безопасная загрузка данных из JSON-файла с автоматическим определением абсолютного пути.
 * * @param string $filename Относительный путь к файлу (например, 'data/users.json')
 * @return array Массив с данными или пустой массив в случае неудачи
 */
function load_json($filename) {
    // Автоматически строим абсолютный путь внутри файловой системы Ubuntu Linux
    $path = __DIR__ . '/' . $filename;
    
    if (!file_exists($path)) {
        // Если файла физически нет, пытаемся создать пустой JSON-массив, чтобы не было ошибок записи
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, json_encode([], JSON_UNESCAPED_UNICODE));
        return [];
    }
    
    $content = file_get_contents($path);
    $data = json_decode($content, true);
    
    return is_array($data) ? $data : [];
}

/**
 * Безопасное сохранение данных в JSON-файл с автоматическим определением абсолютного пути.
 * * @param string $filename Относительный путь к файлу
 * @param array $data Массив данных для сохранения
 * @return bool|int Результат выполнения функции file_put_contents
 */
function save_json($filename, $data) {
    $path = __DIR__ . '/' . $filename;
    
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    
    return file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}
