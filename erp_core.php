<?php
/**
 * ERP/MRP Производственное Ядро v2.1 (Параллельный Граф)
 * Разработано специально под структуру из множества параллельных цехов и узлов сборки.
 */

// ==========================================
// БЛОКИРОВКА ФАЙЛОВ (flock) — ОБЩИЕ ХЕЛПЕРЫ ДЛЯ ВСЕГО ПРОЕКТА
// ==========================================
// Проблема, которую это решает: два одновременных запроса читают JSON-файл,
// оба меняют свою копию в памяти и оба пишут обратно — второй "затирает"
// изменения первого (lost update). Простой flock() вокруг записи эту гонку
// НЕ решает, так как чтение происходит ДО захвата блокировки.
//
// Поэтому:
//  - json_read_locked()   — читает файл под разделяемой блокировкой (LOCK_SH).
//                            Несколько читателей не мешают друг другу, но ждут,
//                            если в этот момент кто-то пишет — так мы никогда
//                            не прочитаем "недописанный" JSON.
//  - json_update_locked() — держит ОДНУ эксклюзивную блокировку (LOCK_EX) на
//                            всё время "прочитать → изменить → записать".
//                            Второй параллельный вызов на этот же файл просто
//                            подождёт (flock блокирующий), а не прочитает
//                            устаревшие данные. Это и есть настоящая защита
//                            от гонок и потерянных перезаписей.

function getWritableStoragePath(string $file): string {
    if ($file === '') {
        return $file;
    }

    if (file_exists($file)) {
        return $file;
    }

    $projectRoot = __DIR__;
    $relativePath = ltrim(substr($file, strlen($projectRoot) + 1), '/');
    $fallbackPath = '/tmp/rumbox-op-data/' . $relativePath;

    $dir = dirname($file);
    if (is_dir($dir) && is_writable($dir)) {
        return $file;
    }

    $fallbackDir = dirname($fallbackPath);
    if (!is_dir($fallbackDir) && !@mkdir($fallbackDir, 0777, true) && !is_dir($fallbackDir)) {
        return $file;
    }

    return $fallbackPath;
}

/**
 * Безопасное чтение JSON-файла под разделяемой блокировкой.
 */
function json_read_locked(string $file, $default = []) {
    $resolvedFile = getWritableStoragePath($file);
    if (!file_exists($resolvedFile)) {
        return $default;
    }
    $fp = @fopen($resolvedFile, 'r');
    if ($fp === false) {
        return $default;
    }
    if (!flock($fp, LOCK_SH)) {
        fclose($fp);
        return $default;
    }
    try {
        $raw = stream_get_contents($fp);
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return $default;
        }
        $data = json_decode($raw, true);
        if ($data === null && $trimmed !== 'null') {
            // Повреждённый/незавершённый JSON — не отдаём мусор наверх
            return $default;
        }
        return $data === null ? $default : $data;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/**
 * Атомарное "прочитать → изменить → записать" под ОДНОЙ эксклюзивной блокировкой.
 * $mutator принимает текущие данные ПО ССЫЛКЕ (array &$data) и меняет их на месте.
 * Если $mutator сам что-то вернёт (не null) — это станет новыми данными файла.
 * Если $mutator выбросит Exception — блокировка всё равно корректно снимется,
 * а файл останется НЕТРОНУТЫМ (запись происходит только при успешном завершении).
 *
 * @throws Exception при ошибке блокировки, повреждённом JSON или ошибке внутри $mutator
 */
function json_update_locked(string $file, callable $mutator) {
    $resolvedFile = getWritableStoragePath($file);
    $dir = dirname($resolvedFile);
    if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new Exception("Не удалось создать директорию для файла: " . basename($dir));
    }
    if (!file_exists($resolvedFile)) {
        // Атомарное создание "если не существует" — исключает гонку при самом первом обращении
        $createFp = @fopen($resolvedFile, 'x');
        if ($createFp !== false) {
            $createResult = @fwrite($createFp, json_encode([], JSON_UNESCAPED_UNICODE));
            @fclose($createFp);
            if ($createResult === false) {
                throw new Exception("Не удалось создать файл: " . basename($resolvedFile));
            }
        }
        // Если fopen('x') не удался — файл уже создан параллельным запросом, это ожидаемо
    }

    $fp = @fopen($resolvedFile, 'c+');
    if ($fp === false) {
        throw new Exception("Не удалось открыть файл для блокировки: " . basename($resolvedFile));
    }
    if (!@flock($fp, LOCK_EX)) {
        @fclose($fp);
        throw new Exception("Не удалось получить эксклюзивную блокировку файла: " . basename($file));
    }

    try {
        $raw = @stream_get_contents($fp);
        $trimmed = trim((string)$raw);
        if ($trimmed === '') {
            $current = [];
        } else {
            $current = json_decode($raw, true);
            if ($current === null && $trimmed !== 'null') {
                throw new Exception("Файл повреждён (невалидный JSON): " . basename($resolvedFile));
            }
            if ($current === null) {
                $current = [];
            }
        }

        $result = $mutator($current);
        $newData = ($result !== null) ? $result : $current;

        if (@ftruncate($fp, 0) === false || @rewind($fp) === false || @fwrite($fp, json_encode($newData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false || @fflush($fp) === false) {
            throw new Exception("Не удалось записать файл: " . basename($resolvedFile));
        }

        return $newData;
    } finally {
        // Блокировка снимается ВСЕГДА — и при успехе, и при исключении внутри $mutator
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

class ProductionCore {
    private string $storageDir;
    private string $itemsFile;
    private string $routingsFile;
    private string $ordersFile;

    private array $items = [];
    private array $routings = [];
    private array $orders = [];

    public function __construct(string $storageDir = __DIR__ . '/db_json') {
        $this->storageDir = $storageDir;
        $this->itemsFile = $storageDir . '/items.json';
        $this->routingsFile = $storageDir . '/routings.json';
        $this->ordersFile = $storageDir . '/orders.json';

        $this->initStorage();
        $this->loadData();
    }

    private function initStorage(): void {
        if (!is_dir($this->storageDir)) {
            mkdir($this->storageDir, 0777, true);
        }
        foreach ([$this->itemsFile, $this->routingsFile, $this->ordersFile] as $file) {
            if (!file_exists($file)) {
                // Атомарное создание "если не существует" (fopen 'x') — без гонки между
                // параллельными первыми обращениями к ещё не существующему проекту
                $fp = @fopen($file, 'x');
                if ($fp !== false) {
                    fwrite($fp, json_encode([]));
                    fclose($fp);
                }
            }
        }
    }

    private function loadData(): void {
        // Разделяемая блокировка на чтение — гарантирует, что мы не прочитаем
        // файл в момент, когда другой процесс его как раз дописывает
        $this->items = json_read_locked($this->itemsFile, []);
        $this->routings = json_read_locked($this->routingsFile, []);
        $this->orders = json_read_locked($this->ordersFile, []);
    }

    // ==========================================
    // 1. КОНСТРУКТОР НОМЕНКЛАТУРЫ
    // ==========================================
    public function setItem(string $id, string $name, string $type): void {
        $newItem = [
            'id' => $id,
            'name' => $name,
            'type' => $type, // 'raw', 'semi', 'finished'
            'updated_at' => date('Y-m-d H:i:s')
        ];
        json_update_locked($this->itemsFile, function(array &$items) use ($id, $newItem) {
            $items[$id] = $newItem;
        });
        $this->items[$id] = $newItem; // держим локальный кэш экземпляра согласованным
    }

    // ==========================================
    // 2. КОНСТРУКТОР ТЕХКАРТ (БЛОКИ И СТРЕЛКИ)
    // ==========================================
    public function createRouting(string $productId, string $workshop, string $operation, float $outputRatio = 1.0): void {
        $newRouting = [
            'product_id' => $productId,
            'workshop' => $workshop,
            'operation' => $operation,
            'output_ratio' => $outputRatio,
            'execution_time' => 0,
            'input_items' => []
        ];
        json_update_locked($this->routingsFile, function(array &$routings) use ($productId, $newRouting) {
            $routings[$productId] = $newRouting;
        });
        $this->routings[$productId] = $newRouting;
    }

    public function addInputToRouting(string $productId, string $inputItemId, float $qtyPerUnit): void {
        $updatedRoutings = json_update_locked($this->routingsFile, function(array &$routings) use ($productId, $inputItemId, $qtyPerUnit) {
            // Проверяем существование техкарты по СВЕЖИМ данным под блокировкой,
            // а не по локальному кэшу, который мог устареть
            if (!isset($routings[$productId])) {
                throw new Exception("Сначала создайте базовую техкарту для: $productId");
            }
            $routings[$productId]['input_items'] = array_filter(
                $routings[$productId]['input_items'],
                fn($item) => $item['item_id'] !== $inputItemId
            );
            $routings[$productId]['input_items'][] = [
                'item_id' => $inputItemId,
                'qty_per_unit' => $qtyPerUnit
            ];
            $routings[$productId]['input_items'] = array_values($routings[$productId]['input_items']);
        });
        $this->routings = $updatedRoutings;
    }

    // ==========================================
    // 3. ГЕНЕРАТОР ПАРАЛЛЕЛЬНОГО ГРАФА ЗАКАЗА
    // ==========================================
    
    /**
     * Строит плоский список задач со связями depends_on
     */
    /**
     * ==========================================
     * ПОСТРОЕНИЕ ГРАФА ЗАКАЗА (с корректным суммированием общего спроса)
     * ==========================================
     * Раньше это был один проход: задача на компонент создавалась (и её
     * qty_to_produce фиксировалась) при ПЕРВОМ обращении к этому компоненту,
     * а memo-кэш по task_id просто отдавал уже готовый task_id всем следующим
     * обращениям — БЕЗ пересчёта количества. Из-за этого если один и тот же
     * узел (например, сырьё) требовался НЕСКОЛЬКИМ разным потребителям (3
     * разные детали режутся из одного и того же материала), в план попадала
     * только заявка ПЕРВОГО потребителя — остальные две молча терялись.
     *
     * Теперь это два прохода:
     *   1) accumulateDemand() обходит дерево от корня и СКЛАДЫВАЕТ потребность
     *      в каждый item_id, сколько бы разных родителей его ни запрашивали;
     *   2) materializeGraph() строит сами задачи графа, используя уже готовую,
     *      окончательную суммарную потребность из шага 1 — как и раньше, ровно
     *      одна задача на компонент, но с правильным qty_to_produce.
     * Математически порядок "сначала сложить, потом умножить на коэффициенты"
     * и "умножить на коэффициенты, потом сложить" даёт одинаковый результат
     * (вся цепочка расчёта линейна), поэтому повторный обход поддерева на
     * каждом обращении в шаге 1 — не ошибка, а осознанное упрощение.
     */
    private function buildParallelGraph(string $rootItemId, float $neededQty, array &$tasks): string {
        $demand = [];
        $this->accumulateDemand($rootItemId, $neededQty, $demand);
        return $this->materializeGraph($rootItemId, $demand, $tasks);
    }

    private function accumulateDemand(string $itemId, float $qty, array &$demand): void {
        $demand[$itemId] = ($demand[$itemId] ?? 0.0) + $qty;

        if (!isset($this->routings[$itemId])) {
            return; // сырьё со склада — раскрывать дальше нечего
        }

        $route = $this->routings[$itemId];
        $operationsCount = $qty / $route['output_ratio'];

        foreach ($route['input_items'] as $input) {
            $subQty = $operationsCount * $input['qty_per_unit'];
            $this->accumulateDemand($input['item_id'], $subQty, $demand);
        }
    }

    private function materializeGraph(string $itemId, array &$demand, array &$tasks): string {
        // Если у элемента нет техкарты — это сырье со склада. Возвращаем null (нет родительской задачи)
        if (!isset($this->routings[$itemId])) {
            return 'RAW_MATERIAL';
        }

        $route = $this->routings[$itemId];
        $itemMeta = $this->items[$itemId] ?? null;

        // Генерируем уникальный ID для этой конкретной задачи в графе
        // Формат: ТАСК_имяКомпонента_цех
        $taskId = "TASK_" . strtoupper($itemId) . "_" . strtoupper($route['workshop']);

        // Если такая задача для этого компонента уже построена — она уже построена
        // с ПРАВИЛЬНЫМ (суммарным по всем потребителям) количеством из $demand,
        // просто возвращаем её ID для связывания в depends_on родителя
        if (isset($tasks[$taskId])) {
            return $taskId;
        }

        // Берём ОКОНЧАТЕЛЬНУЮ суммарную потребность на этот компонент (по всем
        // потребителям сразу), а не количество от того потребителя, который
        // первым дошёл до этого узла при обходе
        $neededQty = $demand[$itemId] ?? 0.0;
        $operationsCount = $neededQty / $route['output_ratio'];

        // Заготовка под задачу
        $tasks[$taskId] = [
            'task_id' => $taskId,
            'workshop' => $route['workshop'],
            'operation' => $route['operation'],
            'output_item_id' => $itemId,
            'output_item_name' => $itemMeta ? $itemMeta['name'] : $itemId,
            'qty_to_produce' => $neededQty,
            'qty_produced' => 0.0, // Инициализируем прогресс нулем, чтобы UI не ругался на отсутствие ключа
            'output_ratio' => $route['output_ratio'] ?? 1.0, // На будущее: сколько выходных единиц даёт 1 операция
            'execution_time' => (float)($route['execution_time'] ?? 0),
            'depends_on' => [], // Сюда сложим ID задач, которые должны выполниться ДО этой
            'inputs' => []
        ];

        // Пробегаем по входящим стрелочкам
        foreach ($route['input_items'] as $input) {
            $subQty = $operationsCount * $input['qty_per_unit'];
            $inputMeta = $this->items[$input['item_id']] ?? null;

            $tasks[$taskId]['inputs'][] = [
                'item_id' => $input['item_id'],
                'name' => $inputMeta ? $inputMeta['name'] : $input['item_id'],
                'total_qty' => $subQty
            ];

            // Рекурсивно идем вглубь по стрелке и получаем ID дочерней задачи
            $childTaskId = $this->materializeGraph($input['item_id'], $demand, $tasks);

            // Если там реальная производственная задача, а не складское сырье — пишем в зависимости
            if ($childTaskId !== 'RAW_MATERIAL') {
                $tasks[$taskId]['depends_on'][] = $childTaskId;
            }
        }

        return $taskId;
    }

    /**
     * Создает новый заказ с расчетом параллельных статусов (READY / WAITING)
     */
    public function createProductionOrder(string $orderId, string $productId, float $quantity): array {
        if (!isset($this->items[$productId])) {
            throw new Exception("Продукт [$productId] не найден в базе.");
        }

        $tasks = [];
        $this->buildParallelGraph($productId, $quantity, $tasks);

        // Проставляем начальные статусы задач на основе их зависимостей
        foreach ($tasks as &$task) {
            // Если зависимостей нет (блок подключен сразу к складу сырья) — задача СРАЗУ готова к работе
            if (empty($task['depends_on'])) {
                $task['status'] = 'READY';
            } else {
                $task['status'] = 'WAITING';
            }
        }
        unset($task);

        $newOrder = [
            'order_id' => $orderId,
            'product_id' => $productId,
            'product_name' => $this->items[$productId]['name'],
            'target_qty' => $quantity,
            'created_at' => date('Y-m-d H:i:s'),
            'tasks' => $tasks
        ];

        // orderId генерируется через uniqid() на вызывающей стороне, коллизии практически исключены,
        // но пишем всё равно строго под блокировкой — так же, как и все остальные операции с этим файлом
        json_update_locked($this->ordersFile, function(array &$orders) use ($orderId, $newOrder) {
            $orders[$orderId] = $newOrder;
        });

        $this->orders[$orderId] = $newOrder;
        return $newOrder;
    }

// ==========================================
    // ДВИЖОК ДИНАМИЧЕСКИХ ТРИГГЕРОВ (ПОТОКОВЫЙ РАСЧЕТ)
    // ==========================================

    /**
     * Сдача количества (потоковая, с учетом задела предыдущих шагов).
     * Вся логика — от проверки задела до записи — выполняется под ОДНОЙ
     * эксклюзивной блокировкой файла заказов, поэтому два одновременных
     * "Сдать" по одной и той же или связанным задачам больше не могут
     * затереть прогресс друг друга: второй запрос просто дождётся своей
     * очереди и увидит уже обновлённые (первым запросом) данные.
     */
    public function completeTask(string $orderId, string $taskId, float $qty): array {
        $updatedOrder = null;

        json_update_locked($this->ordersFile, function(array &$orders) use ($orderId, $taskId, $qty, &$updatedOrder) {
            if (!isset($orders[$orderId])) {
                throw new Exception("Заказ $orderId не найден.");
            }

            $order = &$orders[$orderId];

            if (!isset($order['tasks'][$taskId])) {
                throw new Exception("Задача $taskId не существует в этом заказе.");
            }

            $task = &$order['tasks'][$taskId];

            if ($task['status'] !== 'READY') {
                throw new Exception("Нельзя сдать задачу со статусом " . $task['status']);
            }

            // Проверяем, сколько полуфабрикатов реально доступно с предыдущих шагов
            // (читаем это из $orders, то есть из самых свежих данных под блокировкой)
            if (!empty($task['depends_on'])) {
                foreach ($task['depends_on'] as $depId) {
                    $availableBuffer = $this->computeAvailableBufferFromParent($order, $task, $depId);

                    if ($qty > ($availableBuffer + 0.0001)) { // Небольшой допуск на float
                        throw new Exception("Ошибка: Нельзя взять в работу $qty шт. Предыдущий шаг выдал задел только на " . round($availableBuffer, 2) . " шт.");
                    }
                }
            }

            // Накапливаем прогресс сданного
            $currentProduced = (float)($task['qty_produced'] ?? 0);
            $task['qty_produced'] = $currentProduced + $qty;

            // Если план закрыт полностью — переводим в COMPLETED
            if ($task['qty_produced'] >= $task['qty_to_produce'] - 0.0001) {
                $task['status'] = 'COMPLETED';
            }

            // Пересчитываем статусы для следующих шагов, открывая им возможность частичной сдачи
            $this->recalculateGraphStatuses($order);

            $updatedOrder = $order;
        });

        $this->orders[$orderId] = $updatedOrder; // держим локальный кэш экземпляра согласованным
        return $updatedOrder;
    }

    /**
     * ==========================================
     * УЧЁТ БРАКА
     * ==========================================
     * Сдача с учётом брака: работник сообщает "взято в работу" (qtyGood + totalDefectQty)
     * и "сдано годных" (qtyGood). Годное количество засчитывается в задачу как обычно.
     * Браковое количество НЕ засчитывается в прогресс текущей задачи и рекурсивно
     * откатывается вверх по всей цепочке зависимостей: у родительских задач (и их
     * родителей — до самого верха графа) уменьшается qty_produced на пропорциональную
     * величину, статусы пересчитываются заново — по сути, недостающее "возвращается"
     * в те цеха, чтобы они увидели непокрытый план и переделали материал.
     *
     * Сама запись о причинах брака (текст, фото, кто ввёл) в этот метод не входит —
     * это ответственность api.php (файл defects.json ведётся отдельно от orders.json,
     * своей собственной блокировкой). Здесь только правится граф заказа.
     */
    public function submitTaskWithDefects(string $orderId, string $taskId, float $qtyGood, float $totalDefectQty): array {
        $updatedOrder = null;

        json_update_locked($this->ordersFile, function(array &$orders) use ($orderId, $taskId, $qtyGood, $totalDefectQty, &$updatedOrder) {
            if (!isset($orders[$orderId])) {
                throw new Exception("Заказ $orderId не найден.");
            }
            $order = &$orders[$orderId];
            if (!isset($order['tasks'][$taskId])) {
                throw new Exception("Задача $taskId не существует в этом заказе.");
            }
            $task = &$order['tasks'][$taskId];
            if ($task['status'] !== 'READY') {
                throw new Exception("Нельзя сдать задачу со статусом " . $task['status']);
            }

            $totalTaken = $qtyGood + $totalDefectQty;

            // Проверяем задел у родителей на ПОЛНОЕ взятое количество (годное + брак) —
            // брак тоже реально потребляет материал предыдущего шага, а не только годное
            if (!empty($task['depends_on'])) {
                foreach ($task['depends_on'] as $depId) {
                    $availableBuffer = $this->computeAvailableBufferFromParent($order, $task, $depId);

                    if ($totalTaken > ($availableBuffer + 0.0001)) {
                        throw new Exception("Ошибка: Нельзя взять в работу $totalTaken шт. Предыдущий шаг выдал задел только на " . round($availableBuffer, 2) . " шт.");
                    }
                }
            }

            // Годное — засчитываем в прогресс задачи, как в обычной сдаче
            $currentProduced = (float)($task['qty_produced'] ?? 0);
            $task['qty_produced'] = $currentProduced + $qtyGood;
            if ($task['qty_produced'] >= $task['qty_to_produce'] - 0.0001) {
                $task['status'] = 'COMPLETED';
            }

            // Брак — откатываем наверх по цепочке зависимостей
            if ($totalDefectQty > 0.0001) {
                $this->rollbackUpstream($order, $taskId, $totalDefectQty);
            }

            $this->recalculateGraphStatuses($order);
            $updatedOrder = $order;
        });

        $this->orders[$orderId] = $updatedOrder;
        return $updatedOrder;
    }

    /**
     * Рекурсивно откатывает qty_produced у родительских задач (и их родителей — вверх по
     * всей цепочке) на величину, пропорциональную браку текущей задачи. На каждом уровне
     * количество пересчитывается через те же qty_per_unit-коэффициенты, что используются
     * везде в графе (buildParallelGraph / completeTask), так что откат симметричен тому,
     * как считается доступный задел.
     */
    private function rollbackUpstream(array &$order, string $taskId, float $qty): void {
        $task = $order['tasks'][$taskId];
        if (empty($task['depends_on'])) {
            return;
        }
        foreach ($task['depends_on'] as $depId) {
            if (!isset($order['tasks'][$depId])) {
                continue;
            }

            $qtyPerUnit = 1.0;
            foreach ($task['inputs'] as $input) {
                if ($input['item_id'] === $order['tasks'][$depId]['output_item_id']) {
                    $qtyPerUnit = $input['total_qty'] / $task['qty_to_produce'];
                    break;
                }
            }

            $depQty = $qty * $qtyPerUnit;
            $order['tasks'][$depId]['qty_produced'] = max(0.0, (float)($order['tasks'][$depId]['qty_produced'] ?? 0) - $depQty);

            // Поднимаемся ещё на уровень выше — тем же количеством, но уже в единицах родительской задачи
            $this->rollbackUpstream($order, $depId, $depQty);
        }
    }

    /**
     * ==========================================
     * АВТОМАТИЧЕСКОЕ СПИСАНИЕ / ПРИЁМКА ПО СКЛАДАМ ЦЕХОВ
     * ==========================================
     * При сдаче задачи физически перемещаем деталь между складами цехов
     * (файлы по адресам из workshops.json):
     *   1) списываем ВСЁ взятое (годное + брак) со склада ТЕКУЩЕГО цеха
     *      (там, где шла операция) — позиция по id детали, которую сдают;
     *   2) годное количество приходуем на склад(ы) СЛЕДУЮЩЕГО цеха по графу
     *      (ищем в routings.json, кто использует эту деталь как input);
     *   3) браковое количество (если есть) приходуем не дальше по графу,
     *      а на склад "Изолятора брака" (id = self::DEFECT_ISOLATOR_WORKSHOP_ID).
     *
     * Намеренно best-effort: если склад какого-то цеха не найден в реестре —
     * просто пропускаем этот шаг, не роняя всю сдачу задачи (граф заказа уже
     * сохранён к моменту вызова этого метода).
     */
    private const DEFECT_ISOLATOR_WORKSHOP_ID = 8;
	public const RAW_WAREHOUSE_ID = 5;         // Склад приёмки
    public const FG_WAREHOUSE_ID = 7;          // Склад Готовой Продукции
 	/**
      * ==========================================
      * АВТОМАТИЧЕСКОЕ СПИСАНИЕ / ПРИЁМКА ПО СКЛАДАМ — с делением "занято/свободно"
      * ==========================================
      * Ключевой принцип движения: деталь нельзя ПЕРЕМЕСТИТЬ ("списать здесь,
      * приходовать там") раньше, чем она вообще появилась на исходном складе.
      * Для сырья (тип "raw") она уже физически лежит на центральном складе
      * приёмки. А для полуфабриката ("semi") это неправда — он производится
      * ПРЯМО СЕЙЧАС, значит сначала его нужно СОЗДАТЬ, и только потом двигать
      * дальше по графу.
      *
      * ВТОРОЙ принцип, из-за которого у каждой позиции склада теперь два поля
      * (qty и qty_free): сколько бы ни сдали за один раз, заказу реально нужно
      * не больше, чем (план - уже сдано). Всё, что СВЕРХ этого — цеховой
      * перевыпуск партии (output_ratio > 1), сдача больше нормы (физически
      * неделимый материал) — это ИЗЛИШЕК, который не адресован ничьему
      * конкретному потреблению. Раньше такой излишек просто клали в общий qty
      * вместе с "нужной" частью, и другая активная задача (даже эта же самая,
      * при промежуточной сдаче) видела его как "свободный остаток" и предлагала
      * забрать — хотя часть qty была на самом деле уже кому-то обещана. Теперь:
      *   - "нужная" часть (не больше остатка плана задачи) идёт в обычный qty
      *     и едет по графу как раньше;
      *   - "излишек" сразу уходит в qty_free — отдельное поле, которое НИКТО,
      *     кроме "Забрать со склада" и свободного производства, не трогает.
      *
      * excess считается на КАЖДОЙ сдаче отдельно: excess = min(qtyGood,
      * max(0, qty_produced_ПОСЛЕ_этой_сдачи - qty_to_produce)). При нескольких
      * частичных сдачах подряд это корректно: излишек засчитывается только на
      * той сдаче, которая реально перекрыла план, а не задним числом.
      *
      *   1) 'raw'      — перемещение: с центрального склада приёмки → в цех
      *                   операции "Взять со склада". Нужная часть — в обычный
      *                   qty цеха, излишек — сразу в qty_free цеха.
      *   2) инпуты     — списание из ТЕКУЩЕГО цеха (куда их положил либо шаг 1
      *                   выше, либо своя "создание+перемещение" ветка semi-
      *                   задачи) — списываются ТОЛЬКО из обычного qty. Отсюда
      *                   же видно, что для родителя-задачи не важно, откуда
      *                   взялся его qty — свежепроизведён он или "Забран со
      *                   склада" (тот тоже уходит в qty получателя, см.
      *                   pickupFromWarehouse) — оба варианта одинаково
      *                   потребляемы следующим шагом.
      *   3) 'finished' — создание сразу на складе готовой продукции: нужная
      *                   часть — в qty, излишек — в qty_free.
      *   4) 'semi'     — СНАЧАЛА создание нужной части в обычном qty текущего
      *                   цеха, ПОТОМ перемещение годного — на склад(ы)
      *                   следующего цеха по графу; излишек — сразу в qty_free
      *                   текущего цеха, никуда не движется. Брак — как и
      *                   раньше, в "Изолятор брака" (без деления на free —
      *                   резервировать в изоляторе нечего).
      *
      * Намеренно best-effort: если склад какого-то цеха не найден в реестре —
      * просто пропускаем этот шаг, не роняя всю сдачу задачи (граф заказа уже
      * сохранён к моменту вызова этого метода).
      */
	public function processWarehouseTransfer(array $task, float $qtyGood, float $qtyDefect = 0.0): void {
    $totalQty = $qtyGood + $qtyDefect;
    if ($totalQty <= 0.0001) {
        return;
    }

    $outputItemId = $task['output_item_id'] ?? null;
    if ($outputItemId === null) {
        return;
    }
    
    $outputItemName = $task['output_item_name'] ?? $outputItemId;
    $outputItemType = $this->items[$outputItemId]['type'] ?? 'semi';
    $currentWorkshopId = (int)($task['workshop'] ?? 0);
    $workshopsMap = $this->loadWorkshopsRegistry();
    $currentDb = $workshopsMap[$currentWorkshopId]['db'] ?? null;
    $isolatorDb = $workshopsMap[self::DEFECT_ISOLATOR_WORKSHOP_ID]['db'] ?? null;

    // Сколько из ГОДНОЙ части этой сдачи реально нужно заказу (neededGoodQty),
    // а сколько уже сверх его плана (excessQty). qty_produced в $task — это
    // значение ПОСЛЕ текущей сдачи (так приходит из completeTask/
    // submitTaskWithDefects), поэтому excess = ровно то, чем ЭТА сдача
    // перекрыла план — задним числом ничего не пересчитывается.
    $qtyProducedAfter = (float)($task['qty_produced'] ?? 0);
    $qtyToProduce = (float)($task['qty_to_produce'] ?? 0);
    $excessQty = min($qtyGood, max(0.0, $qtyProducedAfter - $qtyToProduce));
    $neededGoodQty = $qtyGood - $excessQty;

    // 1. СЫРЬЁ ('raw'): не производство, а ПЕРЕМЕЩЕНИЕ — материал уже физически
    // лежит на центральном складе приёмки, эта операция просто везёт его в цех.
    // Нужная часть — в обычный qty цеха, излишек (взяли больше, чем нужно —
    // например, целый лист вместо доли листа) — сразу в qty_free цеха.
    // Брак на этом шаге (испортили прямо при выдаче) — сразу в изолятор, минуя цех.
    if ($outputItemType === 'raw') {
        $rawDb = $workshopsMap[self::RAW_WAREHOUSE_ID]['db'] ?? null;
        if ($rawDb !== null && $currentDb !== null) {
            if ($neededGoodQty > 0.0001) {
                self::moveStockQty($rawDb, [$currentDb], $outputItemId, $neededGoodQty, $outputItemName);
            }
            if ($excessQty > 0.0001) {
                self::moveToFreeStockQty($rawDb, $currentDb, $outputItemId, $excessQty, $outputItemName);
            }
        }
        if ($qtyDefect > 0.0001 && $rawDb !== null && $isolatorDb !== null) {
            self::moveStockQty($rawDb, [$isolatorDb], $outputItemId, $qtyDefect, $outputItemName);
        }
        return; // у "raw"-задачи нет собственных инпутов и дальнейшей логики — на этом всё
    }

    // 2. СПИСАНИЕ ВСЕХ ИНПУТОВ ЭТОЙ ЗАДАЧИ из ТЕКУЩЕГО цеха — и сырья, и
    // полуфабрикатов, списываются ТОЛЬКО из обычного qty (qty_free инпутов эта
    // задача не трогает — это не её материал, пока его явно не "Заберут").
    foreach ($task['inputs'] as $input) {
        $inputId = $input['item_id'];

        if ($currentDb !== null) {
            $qtyPerUnit = $input['total_qty'] / $task['qty_to_produce'];
            $consumedQty = $qtyPerUnit * $totalQty;
            $inputName = $input['name'] ?? $inputId;
            self::adjustWarehouseQtyStatic($currentDb, $inputId, -$consumedQty, $inputName, 'qty');
        }
    }

    // 3. ГОТОВАЯ ПРОДУКЦИЯ ('finished') — создаём сразу на складе ГП: нужная
    // часть — в qty, излишек — в qty_free. Брак — в изолятор, обычным qty.
    if ($outputItemType === 'finished') {
        if (isset($workshopsMap[self::FG_WAREHOUSE_ID]['db'])) {
            $fgDb = $workshopsMap[self::FG_WAREHOUSE_ID]['db'];
            if ($neededGoodQty > 0.0001) {
                self::createStockQty($fgDb, $outputItemId, $neededGoodQty, $outputItemName);
            }
            if ($excessQty > 0.0001) {
                self::createFreeStockQty($fgDb, $outputItemId, $excessQty, $outputItemName);
            }
        }
        if ($qtyDefect > 0.0001 && $isolatorDb !== null) {
            self::createStockQty($isolatorDb, $outputItemId, $qtyDefect, $outputItemName);
        }
    }

    // 4. ПОЛУФАБРИКАТЫ ('semi') — СНАЧАЛА создание нужной части в обычном qty
    // текущего цеха, ПОТОМ перемещение дальше по графу; излишек — сразу в
    // qty_free текущего цеха, никуда не движется (ничей конкретно не заказ).
    if ($outputItemType === 'semi' && $currentDb !== null) {
        if ($neededGoodQty > 0.0001) {
            self::createStockQty($currentDb, $outputItemId, $neededGoodQty, $outputItemName);

            $nextDbs = [];
            foreach ($this->findDownstreamWorkshops($outputItemId) as $nextWsId) {
                if (isset($workshopsMap[$nextWsId]['db'])) {
                    $nextDbs[] = $workshopsMap[$nextWsId]['db'];
                }
            }
            if (!empty($nextDbs)) {
                self::moveStockQty($currentDb, $nextDbs, $outputItemId, $neededGoodQty, $outputItemName);
            }
        }

        if ($excessQty > 0.0001) {
            self::createFreeStockQty($currentDb, $outputItemId, $excessQty, $outputItemName);
        }

        if ($qtyDefect > 0.0001 && $isolatorDb !== null) {
            self::createStockQty($currentDb, $outputItemId, $qtyDefect, $outputItemName);
            self::moveStockQty($currentDb, [$isolatorDb], $outputItemId, $qtyDefect, $outputItemName);
        }
    }
}
    /**
     * ==========================================
     * "ЗАБРАТЬ СО СКЛАДА" — использовать уже готовый остаток вместо производства
     * ==========================================
     * Партии с output_ratio > 1 иногда дают больше, чем нужно текущему заказу
     * (например, станок режет сразу 35 наклеек, а нужно 10 — 25 остаются лежать
     * на складе цеха, см. processWarehouseTransfer). Этот метод позволяет задаче
     * ДРУГОГО заказа (или той же самой) взять этот остаток напрямую со склада
     * цеха, минуя реальное производство:
     *   - родительские задачи (depends_on) вообще не участвуют и не проверяются —
     *     их материал был списан ещё ТОГДА, когда этот остаток создавался, второй
     *     раз его списывать нельзя;
     *   - списываем СТРОГО из qty_free ("свободно") — это ровно то поле, куда
     *     processWarehouseTransfer кладёт излишек сверх плана заказа, поэтому
     *     никакого отдельного сканирования "кому что уже нужно" тут больше не
     *     требуется: если это в qty_free, значит уже проверено, что это лишнее;
     *   - засчитывается ровно min(запрошено, qty_free, сколько ещё нужно задаче);
     *   - взятое количество уходит дальше по графу как обычная годная сдача —
     *     то есть в обычный qty следующего цеха (теперь оно снова адресовано
     *     конкретному заказу).
     * Работает независимо от текущего статуса задачи (READY/WAITING) — раз есть
     * готовый свободный остаток, ждать буфера от родителей не нужно.
     */
    public function pickupFromWarehouse(string $orderId, string $taskId, float $requestedQty): array {
        if ($requestedQty <= 0.0001) {
            throw new Exception("Введите количество больше нуля.");
        }

        $workshopsMap = self::loadWorkshopsRegistryStatic();

        // Сначала смотрим, что это за задача и сколько ей ещё нужно — читаем
        // под разделяемой блокировкой, чтобы не работать с совсем устаревшими данными
        $peekOrders = json_read_locked($this->ordersFile, []);
        if (!isset($peekOrders[$orderId]['tasks'][$taskId])) {
            throw new Exception("Задача не найдена.");
        }
        $peekTask = $peekOrders[$orderId]['tasks'][$taskId];
        $outputItemId = $peekTask['output_item_id'];
        $outputItemName = $peekTask['output_item_name'] ?? $outputItemId;
        $currentWorkshopId = (int)($peekTask['workshop'] ?? 0);
        $remainingNeeded = (float)$peekTask['qty_to_produce'] - (float)($peekTask['qty_produced'] ?? 0);

        if ($remainingNeeded <= 0.0001) {
            throw new Exception("По этой задаче уже всё сдано.");
        }

        $workshopDb = $workshopsMap[$currentWorkshopId]['db'] ?? null;
        if ($workshopDb === null) {
            throw new Exception("Склад цеха не найден в справочнике.");
        }
        $absWorkshopPath = __DIR__ . '/' . ltrim($workshopDb, '/');

        // Атомарно проверяем, что в qty_free реально есть запрошенное количество,
        // и списываем оттуда ровно min(запрошенное, сколько ещё нужно задаче) —
        // если человек попросил больше, чем задаче реально нужно, лишнее из
        // qty_free не тратим, оно останется доступным для других заказов
        $amount = 0.0;
        json_update_locked($absWorkshopPath, function(array &$stock) use ($outputItemId, $requestedQty, $remainingNeeded, &$amount) {
            foreach ($stock as &$node) {
                if (($node['id'] ?? null) === $outputItemId) {
                    $freeAvailable = (float)($node['qty_free'] ?? 0);
                    if ($requestedQty > $freeAvailable + 0.0001) {
                        throw new Exception("На складе цеха нет столько свободного остатка — доступно " . round($freeAvailable, 4) . ".");
                    }
                    $amount = min($requestedQty, $remainingNeeded);
                    $node['qty_free'] = $freeAvailable - $amount;
                    break;
                }
            }
            unset($node);
        });

        if ($amount <= 0.0001) {
            throw new Exception("На складе цеха нет свободного остатка этой детали.");
        }

        // Засчитываем взятое количество в прогресс задачи — БЕЗ проверки буфера
        // родителей (computeAvailableBufferFromParent тут намеренно не вызывается)
        $updatedOrder = null;
        json_update_locked($this->ordersFile, function(array &$orders) use ($orderId, $taskId, $amount, &$updatedOrder) {
            if (!isset($orders[$orderId]['tasks'][$taskId])) {
                throw new Exception("Задача не найдена.");
            }
            $order = &$orders[$orderId];
            $task = &$order['tasks'][$taskId];

            $task['qty_produced'] = (float)($task['qty_produced'] ?? 0) + $amount;
            if ($task['qty_produced'] >= $task['qty_to_produce'] - 0.0001) {
                $task['status'] = 'COMPLETED';
            }

            $this->recalculateGraphStatuses($order);
            $updatedOrder = $order;
        });
        $this->orders[$orderId] = $updatedOrder;

        // Перемещаем взятое количество дальше по графу — в склад(ы) следующего цеха.
        // Списывать со склада текущего цеха второй раз не нужно — это уже сделано выше.
        foreach ($this->findDownstreamWorkshops($outputItemId) as $nextWsId) {
            if (isset($workshopsMap[$nextWsId]['db'])) {
                self::createStockQty($workshopsMap[$nextWsId]['db'], $outputItemId, $amount, $outputItemName);
            }
        }

        return [
            'amount' => $amount,
            'item_name' => $outputItemName,
            'workshop' => $currentWorkshopId,
            'status' => $updatedOrder['tasks'][$taskId]['status'] ?? 'READY'
        ];
    }

    /**
     * Находит id всех цехов, чьи техкарты (routings) используют указанную деталь
     * как входящий материал — это и есть "следующий цех по графу" для этой ветки.
     * Может вернуть несколько id, если одна и та же деталь идёт в несколько операций.
     */
    private function findDownstreamWorkshops(string $itemId): array {
        $ids = [];
        foreach ($this->routings as $route) {
            foreach (($route['input_items'] ?? []) as $input) {
                if (($input['item_id'] ?? null) === $itemId) {
                    $ids[(int)$route['workshop']] = true;
                    break;
                }
            }
        }
        return array_keys($ids);
    }

    /**
     * Читает справочник цехов (data/workshops.json) — общий для всех проектов файл,
     * лежит в том же корне сайта, что и сам erp_core.php.
     */
    private function loadWorkshopsRegistry(): array {
        return self::loadWorkshopsRegistryStatic();
    }

    public static function loadWorkshopsRegistryStatic(): array {
        $file = __DIR__ . '/data/workshops.json';
        $raw = json_read_locked($file, []);
        $map = [];
        foreach ($raw as $ws) {
            if (isset($ws['id'])) {
                $map[(int)$ws['id']] = [
                    'name' => $ws['name'] ?? '',
                    'db' => $ws['db'] ?? null
                ];
            }
        }
        return $map;
    }

    /**
     * Атомарно меняет значение конкретного ПОЛЯ (qty или qty_free) у позиции на
     * складе цеха. Если позиции там ещё нет — создаёт её на лету, с ОБОИМИ
     * полями сразу (для консистентности схемы — чтобы любой код, читающий файл
     * склада, всегда мог рассчитывать на присутствие обоих полей).
     *
     *   - qty      — "занято": физически едет/лежит по графу конкретного
     *                заказа, кем-то уже востребовано, потребится естественным
     *                образом на следующем шаге. НЕ предлагается как остаток
     *                для "Забрать со склада" и не трогается свободным
     *                производством.
     *   - qty_free — "свободно": никому конкретно не принадлежит прямо
     *                сейчас — цеховой перевыпуск сверх плана заказа, выпуск
     *                свободного производства, излишек от сдачи больше нормы.
     *                Именно это поле показывается в UI и списывается при
     *                "Забрать со склада" / свободном производстве.
     */
    private function adjustWarehouseQty(string $relativeDbPath, string $itemId, float $delta, string $itemName = '', string $field = 'qty'): void {
        self::adjustWarehouseQtyStatic($relativeDbPath, $itemId, $delta, $itemName, $field);
    }

    public static function adjustWarehouseQtyStatic(string $relativeDbPath, string $itemId, float $delta, string $itemName = '', string $field = 'qty'): void {
        $absPath = __DIR__ . '/' . ltrim($relativeDbPath, '/');
        json_update_locked($absPath, function(array &$stock) use ($itemId, $delta, $itemName, $field) {
            foreach ($stock as &$node) {
                if (($node['id'] ?? null) === $itemId) {
                    $node[$field] = (float)($node[$field] ?? 0) + $delta;
                    // Гарантируем присутствие ОБОИХ полей в записи, даже если раньше
                    // (до этой правки) файл создавался только с одним из них
                    if (!array_key_exists('qty', $node)) $node['qty'] = 0.0;
                    if (!array_key_exists('qty_free', $node)) $node['qty_free'] = 0.0;
                    return;
                }
            }
            unset($node);
            $newNode = [
                'id' => $itemId,
                'name' => $itemName !== '' ? $itemName : $itemId,
                'qty' => 0.0,
                'qty_free' => 0.0
            ];
            $newNode[$field] = $delta;
            $stock[] = $newNode;
        });
    }

    /**
     * ==========================================
     * ПЕРЕИСПОЛЬЗУЕМЫЕ ПРИМИТИВЫ СКЛАДА: "СОЗДАНИЕ" И "ПЕРЕМЕЩЕНИЕ"
     * ==========================================
     * Осознанно разделены на два разных действия, а не одно "списать-приходовать":
     *   - createStockQty()     — деталь СОЗДАЁТСЯ в обычном qty ("занято",
     *     адресовано конкретному заказу).
     *   - createFreeStockQty() — деталь СОЗДАЁТСЯ сразу в qty_free ("свободно",
     *     никому не адресовано — излишек / свободное производство).
     *   - moveStockQty()       — деталь УЖЕ ЕСТЬ в чьём-то обычном qty и
     *     физически переезжает в обычный qty другого склада (или сразу
     *     нескольких — при ветвлении графа).
     *   - moveToFreeStockQty() — деталь УЖЕ ЕСТЬ в чьём-то обычном qty (внешнем,
     *     например RAW_WAREHOUSE) и переезжает, но уже как qty_free получателя —
     *     используется, когда физическое перемещение (сырьё со склада в цех)
     *     превышает то, что реально нужно текущему заказу.
     * Все — public static, не требуют создания ProductionCore и НЕ завязаны на
     * заказы/задачи — ими можно пользоваться и для ручных операций (приёмка,
     * инвентаризация, перемещение остатков между цехами вручную и т.п.).
     */
    public static function createStockQty(string $relativeDbPath, string $itemId, float $qty, string $itemName = ''): void {
        if ($qty <= 0.0001) {
            return;
        }
        self::adjustWarehouseQtyStatic($relativeDbPath, $itemId, $qty, $itemName, 'qty');
    }

    public static function createFreeStockQty(string $relativeDbPath, string $itemId, float $qty, string $itemName = ''): void {
        if ($qty <= 0.0001) {
            return;
        }
        self::adjustWarehouseQtyStatic($relativeDbPath, $itemId, $qty, $itemName, 'qty_free');
    }

    /**
     * @param string|array $toRelativeDbPaths Один путь или массив путей — если деталь
     *        должна приходоваться сразу в несколько цехов (ветвление графа).
     */
    public static function moveStockQty(string $fromRelativeDbPath, $toRelativeDbPaths, string $itemId, float $qty, string $itemName = ''): void {
        if ($qty <= 0.0001) {
            return;
        }
        if (is_string($toRelativeDbPaths)) {
            $toRelativeDbPaths = [$toRelativeDbPaths];
        }
        self::adjustWarehouseQtyStatic($fromRelativeDbPath, $itemId, -$qty, $itemName, 'qty');
        foreach ($toRelativeDbPaths as $toPath) {
            self::adjustWarehouseQtyStatic($toPath, $itemId, $qty, $itemName, 'qty');
        }
    }

    public static function moveToFreeStockQty(string $fromRelativeDbPath, string $toRelativeDbPath, string $itemId, float $qty, string $itemName = ''): void {
        if ($qty <= 0.0001) {
            return;
        }
        self::adjustWarehouseQtyStatic($fromRelativeDbPath, $itemId, -$qty, $itemName, 'qty');
        self::adjustWarehouseQtyStatic($toRelativeDbPath, $itemId, $qty, $itemName, 'qty_free');
    }

    public static function transferRawItemToWorkshopStock(string $rawWarehouseDbPath, string $workshopDbPath, string $itemId, float $qty, string $itemName = ''): void {
        if ($qty <= 0.0001) {
            return;
        }

        $absRawPath = __DIR__ . '/' . ltrim($rawWarehouseDbPath, '/');
        $availableQty = 0.0;
        $rawStock = json_read_locked($absRawPath, []);
        foreach ($rawStock as $node) {
            if (($node['id'] ?? null) === $itemId) {
                $availableQty = (float)($node['qty'] ?? 0);
                break;
            }
        }

        if ($availableQty < $qty - 0.0001) {
            throw new Exception("Недостаточно остатков на складе приёмки для перемещения.");
        }

        self::moveToFreeStockQty($rawWarehouseDbPath, $workshopDbPath, $itemId, $qty, $itemName);
    }

    /**
     * ==========================================
     * СВОБОДНОЕ ПРОИЗВОДСТВО (вне заказа) — "Смена", режим 2
     * ==========================================
     * В отличие от processWarehouseTransfer() (где сырьё/полуфабрикат едет
     * МЕЖДУ разными складами по графу заказа), здесь и списание компонентов,
     * и приход готовой детали происходят на ОДНОМ И ТОМ ЖЕ складе — складе
     * текущего цеха (материалы для производства уже должны там лежать).
     * Поэтому вся операция — это ОДИН файл и ОДНА блокировка: проверяем
     * достаточность ВСЕХ компонентов, и только если всего хватает — разом
     * списываем их и приходуем результат. Если чего-то не хватает — Exception
     * до какой-либо записи в файл (json_update_locked гарантирует, что при
     * исключении внутри мутатора файл останется нетронутым).
     *
     * ВАЖНО: компоненты списываются ТОЛЬКО из qty_free ("свободного" остатка) —
     * обычный qty всегда кому-то уже адресован (в графе какого-то заказа), и
     * свободное производство не имеет права его трогать, иначе можно случайно
     * "съесть" материал, который на самом деле уже едет по чужому заказу.
     * Сама произведённая деталь тоже целиком уходит в qty_free — она ни под
     * какой заказ не создавалась, значит по определению свободна.
     *
     * @param array $requiredInputs [ ['item_id'=>.., 'name'=>.., 'qty'=>..], ... ]
     * @throws Exception если количества введены некорректно или материалов не хватает
     */
    public static function produceFreeform(string $workshopDbPath, string $itemId, string $itemName, float $qty, array $requiredInputs): array {
        if ($qty <= 0.0001) {
            throw new Exception("Количество к производству должно быть больше нуля.");
        }

        $absPath = __DIR__ . '/' . ltrim($workshopDbPath, '/');

        return json_update_locked($absPath, function(array &$stock) use ($itemId, $itemName, $qty, $requiredInputs) {
            // Индекс id -> позиция в массиве, чтобы не бегать по списку заново на каждый инпут
            $index = [];
            foreach ($stock as $i => $node) {
                if (isset($node['id'])) {
                    $index[$node['id']] = $i;
                }
            }

            // Сначала проверяем ВСЕ компоненты (именно в qty_free) — и только
            // если хватает всех, что-то меняем
            foreach ($requiredInputs as $input) {
                $available = isset($index[$input['item_id']]) ? (float)($stock[$index[$input['item_id']]]['qty_free'] ?? 0) : 0.0;
                if ($input['qty'] > $available + 0.0001) {
                    throw new Exception("Недостаточно свободного остатка «{$input['name']}» на складе цеха: нужно " . round($input['qty'], 2) . ", есть " . round($available, 2) . ".");
                }
            }

            // Всего хватает — списываем компоненты из qty_free
            foreach ($requiredInputs as $input) {
                $stock[$index[$input['item_id']]]['qty_free'] = (float)($stock[$index[$input['item_id']]]['qty_free'] ?? 0) - $input['qty'];
            }

            // И приходуем произведённую деталь — тоже в qty_free, она свободна по определению
            if (isset($index[$itemId])) {
                $stock[$index[$itemId]]['qty_free'] = (float)($stock[$index[$itemId]]['qty_free'] ?? 0) + $qty;
                if (!array_key_exists('qty', $stock[$index[$itemId]])) {
                    $stock[$index[$itemId]]['qty'] = 0.0;
                }
            } else {
                $stock[] = ['id' => $itemId, 'name' => $itemName, 'qty' => 0.0, 'qty_free' => $qty];
            }
        });
    }


    /**
     * Прямая корректировка сданного количества из модалки
     */
    public function updateTaskProgress(string $orderId, string $taskId, float $qty): array {
        $updatedOrder = null;

        json_update_locked($this->ordersFile, function(array &$orders) use ($orderId, $taskId, $qty, &$updatedOrder) {
            if (!isset($orders[$orderId])) {
                throw new Exception("Заказ $orderId не найден.");
            }
            $order = &$orders[$orderId];
            if (!isset($order['tasks'][$taskId])) {
                throw new Exception("Задача $taskId не существует.");
            }

            $order['tasks'][$taskId]['qty_produced'] = max(0.0, $qty);

            // Никаких ручных назначений READY/COMPLETED здесь!
            // Просто сбрасываем статус в дефолт, перерасчет сделает всё сам
            $order['tasks'][$taskId]['status'] = 'WAITING';

            $this->recalculateGraphStatuses($order);
            $updatedOrder = $order;
        });

        $this->orders[$orderId] = $updatedOrder;
        return $updatedOrder;
    }

    public function resetTaskStatus(string $orderId, string $taskId): array {
        $updatedOrder = null;

        json_update_locked($this->ordersFile, function(array &$orders) use ($orderId, $taskId, &$updatedOrder) {
            if (!isset($orders[$orderId])) {
                throw new Exception("Заказ $orderId не найден.");
            }
            $order = &$orders[$orderId];
            if (!isset($order['tasks'][$taskId])) {
                throw new Exception("Задача $taskId не существует.");
            }

            $order['tasks'][$taskId]['qty_produced'] = 0.0;
            $order['tasks'][$taskId]['status'] = 'WAITING'; // Сброс в исходное состояние

            $this->recalculateGraphStatuses($order);
            $updatedOrder = $order;
        });

        $this->orders[$orderId] = $updatedOrder;
        return $updatedOrder;
    }

    /**
     * ==========================================
     * ДОСТУПНЫЙ ЗАДЕЛ РОДИТЕЛЯ С УЧЁТОМ ПАРАЛЛЕЛЬНЫХ ПОТРЕБИТЕЛЕЙ
     * ==========================================
     * Раньше буфер родителя считался так, будто он выделен ЦЕЛИКОМ только той
     * задаче, которая его сейчас проверяет: "сколько родитель произвёл минус
     * сколько Я уже сдал". Это ломается, если у одного и того же родителя
     * НЕСКОЛЬКО параллельных потребителей — например, 3 разные детали режутся
     * из одного и того же листа сырья. В таком случае каждый потребитель
     * независимо видел ВЕСЬ объём родителя как доступный ТОЛЬКО ему, и система
     * разрешала забрать по полной норме в КАЖДОЙ из трёх веток одновременно —
     * хотя физически сырья хватает только на суммарный объём всех троих.
     *
     * Правильный расчёт: берём общее произведённое количество родителя и
     * вычитаем то, что суммарно УЖЕ забрали ВСЕ его потребители (включая
     * саму текущую задачу), каждого — в единицах родителя (через его
     * собственный коэффициент qty_per_unit). Остаток буфера родителя делим
     * на коэффициент ТЕКУЩЕЙ задачи — это и есть сколько ЕЙ ещё можно взять.
     */
    private function computeAvailableBufferFromParent(array $order, array $task, string $depId): float {
        return self::computeAvailableBufferFromParentStatic($order, $task, $depId);
    }

    /**
     * Статическая версия — не требует экземпляра ProductionCore (не использует $this),
     * поэтому её можно звать откуда угодно (api.php, shift.php), где заказ уже прочитан
     * "сырым" способом без создания ядра, просто передав $order и $task.
     */
    public static function computeAvailableBufferFromParentStatic(array $order, array $task, string $depId): float {
        if (!isset($order['tasks'][$depId])) {
            return 0.0;
        }
        $depTask = $order['tasks'][$depId];
        $parentOutputItemId = $depTask['output_item_id'];

        // Коэффициент потребления родителя ТЕКУЩЕЙ задачей (сколько единиц родителя нужно на 1 её единицу)
        $qtyPerUnitCurrent = null;
        foreach ($task['inputs'] as $input) {
            if ($input['item_id'] === $parentOutputItemId) {
                $qtyPerUnitCurrent = $input['total_qty'] / $task['qty_to_produce'];
                break;
            }
        }
        if ($qtyPerUnitCurrent === null || $qtyPerUnitCurrent <= 0) {
            return 0.0;
        }

        // Суммарно уже потреблено ИЗ ЭТОГО РОДИТЕЛЯ всеми его потребителями сразу
        // (включая саму текущую задачу — её собственный прогресс тоже часть общего расхода)
        $totalConsumedFromParent = 0.0;
        foreach ($order['tasks'] as $sibling) {
            foreach (($sibling['inputs'] ?? []) as $sInput) {
                if ($sInput['item_id'] === $parentOutputItemId) {
                    $siblingQtyPerUnit = $sInput['total_qty'] / $sibling['qty_to_produce'];
                    $totalConsumedFromParent += (float)($sibling['qty_produced'] ?? 0) * $siblingQtyPerUnit;
                    break;
                }
            }
        }

        $parentProduced = (float)($depTask['qty_produced'] ?? 0);
        $remainingParentBuffer = $parentProduced - $totalConsumedFromParent;

        return $remainingParentBuffer / $qtyPerUnitCurrent;
    }

    /**
     * ==========================================
     * РЕАЛЬНО ДОСТУПНОЕ К СДАЧЕ КОЛИЧЕСТВО (с учётом общего буфера на всех потребителей)
     * ==========================================
     * "Сколько ещё нужно сдать по плану этой задачи" (qty_to_produce - qty_produced) —
     * это НЕ то же самое, что "сколько реально можно сдать прямо сейчас". Если у задачи
     * есть родитель с несколькими параллельными потребителями, по-настоящему доступное
     * количество — это МИНИМУМ из (а) собственного оставшегося плана и (б) буфера от
     * каждого родителя (тоже поделенного между всеми, кто из него черпает).
     *
     * Именно эту величину нужно показывать в UI как "остаток"/максимум для поля ввода —
     * иначе пользователь видит полный план как доступный, хотя фактический задел уже
     * исчерпан другими параллельными задачами, и упирается в ошибку сервера уже после
     * попытки отправить форму.
     */
    public static function getEffectiveAvailableQty(array $order, array $task): float {
        $ownRemaining = (float)($task['qty_to_produce'] ?? 0) - (float)($task['qty_produced'] ?? 0);

        if (empty($task['depends_on'])) {
            return max(0.0, $ownRemaining);
        }

        $minParentBuffer = null;
        foreach ($task['depends_on'] as $depId) {
            $buffer = self::computeAvailableBufferFromParentStatic($order, $task, $depId);
            if ($minParentBuffer === null || $buffer < $minParentBuffer) {
                $minParentBuffer = $buffer;
            }
        }

        $effective = min($ownRemaining, $minParentBuffer ?? $ownRemaining);
        return max(0.0, $effective);
    }

/**
     * Вспомогательный метод потокового пересчета статусов графа
     */
    private function recalculateGraphStatuses(array &$order): void {
        $changed = true;
        $maxPasses = 15;
        
        while ($changed && $maxPasses-- > 0) {
            $changed = false;
            
            foreach ($order['tasks'] as $id => &$task) {
                $oldStatus = $task['status'];
                $currentProduced = (float)($task['qty_produced'] ?? 0);

                // Если задача уже полностью выполнена — её статус окончательный
                if ($currentProduced >= $task['qty_to_produce'] - 0.0001) {
                    if ($task['status'] !== 'COMPLETED') {
                        $task['status'] = 'COMPLETED';
                        $changed = true;
                    }
                    continue;
                }

                // Если это первый шаг (зависимостей нет), он всегда READY
                if (empty($task['depends_on'])) {
                    $task['status'] = 'READY';
                    if ($task['status'] !== $oldStatus) $changed = true;
                    continue;
                }

				$allDependenciesSatisfied = true;

				foreach ($task['depends_on'] as $depId) {
    				$availableBuffer = $this->computeAvailableBufferFromParent($order, $task, $depId);

    			// Если хотя бы один родительский цех не обеспечил текущий прогресс с запасом — задела нет!
    				if ($availableBuffer <= 0.0001) {
        				$allDependenciesSatisfied = false;
        				break; // Дальше проверять нет смысла
    				}
				}

				// Потоковая магия: если ВСЕ компоненты имеют задел, задача переходит в READY
				if ($allDependenciesSatisfied) {
    				$task['status'] = 'READY';
				} else {
    				$task['status'] = 'WAITING';
				}

                if ($task['status'] !== $oldStatus) {
                    $changed = true;
                }
            }
        }
    }
    /**
     * ==========================================
     * РАСЧЕТ ВРЕМЕНИ ПРОИЗВОДСТВА ПО ЗАКАЗУ
     * ==========================================
     * Вычисляет общую и оставшуюся трудоемкость (сумму времени всех задач).
     * Предполагается, что execution_time задан в минутах.
     */
    public static function calculateOrderTimes(array $order): array {
        $totalTime = 0.0;
        $remainingTime = 0.0;

        foreach (($order['tasks'] ?? []) as $task) {
            // Если задача не производственная (например, RAW_MATERIAL), пропускаем
            if (!isset($task['execution_time'])) continue;

            $execTime = (float)$task['execution_time'];
            $ratio = (float)($task['output_ratio'] ?? 1.0);
            if ($ratio <= 0) $ratio = 1.0;

            $qtyTotal = (float)($task['qty_to_produce'] ?? 0);
            $qtyProduced = (float)($task['qty_produced'] ?? 0);
            
            // Вычисляем сколько осталось произвести (не уходя в минус)
            $qtyRemaining = max(0.0, $qtyTotal - $qtyProduced);

            // Количество операций (как в accumulateDemand)
            $opsTotal = $qtyTotal / $ratio;
            $opsRemaining = $qtyRemaining / $ratio;

            $totalTime += $opsTotal * $execTime;
            $remainingTime += $opsRemaining * $execTime;
        }

        return [
            'total_time' => $totalTime,
            'remaining_time' => $remainingTime
        ];
    }
}
