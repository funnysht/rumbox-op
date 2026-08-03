<?php
// config.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ==========================================
// 1. JSON-ХЕЛПЕРЫ С БЛОКИРОВКОЙ (flock)
// ==========================================
// Та же логика, что и json_read_locked()/json_update_locked() в erp_core.php:
// load_json() читает под разделяемой блокировкой (LOCK_SH) — не прочитает файл
// в момент, когда его кто-то дописывает; save_json() пишет под эксклюзивной
// (LOCK_EX) — атомарно относительно других читателей/писателей.
//
// ВАЖНО: связка "load_json() ... поменяли массив в PHP ... save_json()" — это
// ДВА отдельных обращения к файлу, между ними лежит окно гонки: другой запрос
// может успеть прочитать и записать между вашими load_json() и save_json(),
// и его изменения будут потеряны. Если между чтением и записью есть логика
// изменения данных (приход/списание на складе, смена цеха и т.п.) — используйте
// вместо этой связки update_json_locked() ниже: она держит ОДНУ блокировку
// на весь цикл "прочитать → изменить → записать".

function load_json(string $filename): array {
    if (!file_exists($filename)) {
        return [];
    }
    $fp = @fopen($filename, 'r');
    if ($fp === false) {
        return [];
    }
    if (!flock($fp, LOCK_SH)) {
        fclose($fp);
        return [];
    }
    try {
        $content = stream_get_contents($fp);
        $trimmed = trim($content);
        if ($trimmed === '') {
            return [];
        }
        $data = json_decode($content, true);
        if ($data === null && $trimmed !== 'null') {
            // Повреждённый/недописанный JSON — не отдаём мусор наверх
            return [];
        }
        return $data ?: [];
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function save_json(string $filename, array $data): void {
    $dir = dirname($filename);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    if (!file_exists($filename)) {
        $createFp = @fopen($filename, 'x');
        if ($createFp !== false) {
            fwrite($createFp, json_encode([]));
            fclose($createFp);
        }
    }
    $fp = fopen($filename, 'c+');
    if ($fp === false) {
        return;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return;
    }
    try {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        fflush($fp);
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/**
 * Атомарное "прочитать → изменить → записать" под ОДНОЙ эксклюзивной блокировкой.
 * Используйте это везде, где текущая логика делает load_json(...), меняет
 * массив (остатки на складе, приход/списание/перемещение между цехами,
 * пользователей и т.п.) и потом save_json(...) — иначе два одновременных
 * запроса могут затереть изменения друг друга.
 *
 * $mutator принимает текущие данные ПО ССЫЛКЕ (array &$data) и меняет их на
 * месте; если сам что-то вернёт (не null) — это станет новым содержимым файла.
 *
 * Пример:
 *   update_json_locked(STOCKS_FILE, function(array &$db) use ($itemId, $qty) {
 *       foreach ($db['items'] as &$item) {
 *           if ($item['id'] === $itemId) {
 *               $item['qty'] = (float)($item['qty'] ?? 0) + $qty;
 *               break;
 *           }
 *       }
 *   });
 *
 * @throws Exception при ошибке блокировки, повреждённом JSON или ошибке внутри $mutator
 */
function update_json_locked(string $filename, callable $mutator): array {
    $dir = dirname($filename);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    if (!file_exists($filename)) {
        $createFp = @fopen($filename, 'x');
        if ($createFp !== false) {
            fwrite($createFp, json_encode([]));
            fclose($createFp);
        }
    }

    $fp = fopen($filename, 'c+');
    if ($fp === false) {
        throw new Exception("Не удалось открыть файл для блокировки: " . basename($filename));
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        throw new Exception("Не удалось получить эксклюзивную блокировку файла: " . basename($filename));
    }

    try {
        $raw = stream_get_contents($fp);
        $trimmed = trim($raw);
        if ($trimmed === '') {
            $current = [];
        } else {
            $current = json_decode($raw, true);
            if ($current === null && $trimmed !== 'null') {
                throw new Exception("Файл повреждён (невалидный JSON): " . basename($filename));
            }
            if ($current === null) {
                $current = [];
            }
        }

        $result = $mutator($current);
        $newData = ($result !== null) ? $result : $current;

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($newData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        fflush($fp);

        return $newData;
    } finally {
        // Блокировка снимается ВСЕГДА — и при успехе, и при исключении внутри $mutator
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

// 2. Пути к файлам данных
define('STOCKS_FILE', __DIR__ . '/data/stocks.json');
define('HISTORY_FILE', __DIR__ . '/data/history.json');
define('RECEPTION_LOG_FILE', __DIR__ . '/data/reception_log.json');
define('USERS_FILE', '/var/www/data/users.json');
define('WORKSHOPS_FILE', __DIR__ . '/data/workshops.json'); // Добавили путь к списку цехов
define('DEFECTS_FILE', __DIR__ . '/data/defects.json'); // Журнал брака (учёт брака по операциям)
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
