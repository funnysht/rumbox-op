<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ОПРЕДЕЛЕНИЕ ПУТЕЙ К ФАЙЛАМ ДАННЫХ
define('USERS_FILE', 'data/users.json');
define('HISTORY_FILE', 'data/history.json');
define('STOCK_FILE', 'data/stock.json'); // Наша новая единая база данных

// ГЛОБАЛЬНАЯ КОНФИГУРАЦИЯ ЦЕХОВ
// Больше никаких отдельных json-файлов для каждого цеха! Только имена.
$WORKSHOPS_DB = [
    1 => [
        'name' => 'Участок сборки'
    ],
    2 => [
        'name' => 'Склад комплектующих'
    ],
    3 => [
        'name' => 'Лазерная резка'
    ],
    4 => [
        'name' => 'УФ печать'
    ],
    5 => [
        'name' => '3D печать'
    ]
];

/**
 * Безопасная загрузка данных конкретного цеха из единой базы stock.json
 */
function load_workshop_data($workshop_id) {
    $path = __DIR__ . '/' . STOCK_FILE;
    
    if (!file_exists($path)) {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, json_encode(['items' => []], JSON_UNESCAPED_UNICODE));
        return [];
    }
    
    $content = file_get_contents($path);
    $data = json_decode($content, true);
    $all_items = $data['items'] ?? [];
    
    // Отдаем цеху только ЕГО элементы
    $workshop_items = array_filter($all_items, function($item) use ($workshop_id) {
        return (int)($item['workshop_id'] ?? 0) === (int)$workshop_id;
    });
    
    // Сбрасываем ключи массива, чтобы они шли по порядку: 0, 1, 2...
    return array_values($workshop_items);
}

/**
 * Безопасное сохранение данных конкретного цеха в единую базу stock.json
 */
function save_workshop_data($workshop_id, $updated_items) {
    $path = __DIR__ . '/' . STOCK_FILE;
    
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    
    $data = file_exists($path) ? json_decode(file_get_contents($path), true) : ['items' => []];
    $all_items = $data['items'] ?? [];
    
    // 1. Удаляем старые записи ЭТОГО цеха из общего списка
    $all_items = array_filter($all_items, function($item) use ($workshop_id) {
        return (int)($item['workshop_id'] ?? 0) !== (int)$workshop_id;
    });
    
    // 2. Проверяем новые элементы и жестко привязываем их к workshop_id
    foreach ($updated_items as &$item) {
        $item['workshop_id'] = (int)$workshop_id;
        // Если у элемента почему-то нет id, генерируем уникальный на базе времени
        if (!isset($item['id']) || empty($item['id'])) {
            $item['id'] = time() . rand(100, 999);
        }
    }
    unset($item);
    
    // 3. Соединяем чужие элементы с обновленными элементами нашего цеха
    $data['items'] = array_values(array_merge($all_items, $updated_items));
    
    // 4. Записываем файл обратно с флагом LOCK_EX (блокировка от одновременной записи)
    return file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

/**
 * Базовые функции для пользователей и истории
 */
function load_json($filename) {
    $path = __DIR__ . '/' . $filename;
    if (!file_exists($path)) {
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

function save_json($filename, $data) {
    $path = __DIR__ . '/' . $filename;
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    return file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}
