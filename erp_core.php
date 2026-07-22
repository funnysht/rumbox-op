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

/**
 * Безопасное чтение JSON-файла под разделяемой блокировкой.
 */
function json_read_locked(string $file, $default = []) {
    if (!file_exists($file)) {
        return $default;
    }
    $fp = @fopen($file, 'r');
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
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    if (!file_exists($file)) {
        // Атомарное создание "если не существует" — исключает гонку при самом первом обращении
        $createFp = @fopen($file, 'x');
        if ($createFp !== false) {
            fwrite($createFp, json_encode([]));
            fclose($createFp);
        }
        // Если fopen('x') не удался — файл уже создан параллельным запросом, это ожидаемо
    }

    $fp = fopen($file, 'c+');
    if ($fp === false) {
        throw new Exception("Не удалось открыть файл для блокировки: " . basename($file));
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        throw new Exception("Не удалось получить эксклюзивную блокировку файла: " . basename($file));
    }

    try {
        $raw = stream_get_contents($fp);
        $trimmed = trim($raw);
        if ($trimmed === '') {
            $current = [];
        } else {
            $current = json_decode($raw, true);
            if ($current === null && $trimmed !== 'null') {
                throw new Exception("Файл повреждён (невалидный JSON): " . basename($file));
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
    private function buildParallelGraph(string $itemId, float $neededQty, array &$tasks): string {
        // Если у элемента нет техкарты — это сырье со склада. Возвращаем null (нет родительской задачи)
        if (!isset($this->routings[$itemId])) {
            return 'RAW_MATERIAL';
        }

        $route = $this->routings[$itemId];
        $itemMeta = $this->items[$itemId] ?? null;
        
        $operationsCount = $neededQty / $route['output_ratio'];
        
        // Генерируем уникальный ID для этой конкретной задачи в графе
        // Формат: ТАСК_имяКомпонента_цех
        $taskId = "TASK_" . strtoupper($itemId) . "_" . strtoupper($route['workshop']);

        // Если такая задача для этого компонента уже рассчитывалась в графе, просто возвращаем её ID
        if (isset($tasks[$taskId])) {
            return $taskId;
        }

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
            $childTaskId = $this->buildParallelGraph($input['item_id'], $subQty, $tasks);
            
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
                    $depTask = $order['tasks'][$depId];

                    // Рассчитываем, сколько единиц готовой продукции (для текущего шага) обеспечивает parent-задача
                    // Нам нужно знать коэффициент пропорции.
                    // total_qty текущего инпута к qty_to_produce родителя.
                    $qtyPerUnit = 1.0;
                    foreach ($task['inputs'] as $input) {
                        if ($input['item_id'] === $depTask['output_item_id']) {
                            // Сколько нужно этого инпута на весь объем текущей задачи
                            $qtyPerUnit = $input['total_qty'] / $task['qty_to_produce'];
                            break;
                        }
                    }

                    $parentProduced = (float)($depTask['qty_produced'] ?? 0);
                    $currentProduced = (float)($task['qty_produced'] ?? 0);

                    // Сколько максимльно штук текущей задачи обеспечено производством родительской задачи
                    $maxPossibleByParent = $parentProduced / $qtyPerUnit;

                    // Доступный сейчас остаток задела для взятия в работу
                    $availableBuffer = $maxPossibleByParent - $currentProduced;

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
                    $depTask = $order['tasks'][$depId];
                    $qtyPerUnit = 1.0;
                    foreach ($task['inputs'] as $input) {
                        if ($input['item_id'] === $depTask['output_item_id']) {
                            $qtyPerUnit = $input['total_qty'] / $task['qty_to_produce'];
                            break;
                        }
                    }
                    $parentProduced = (float)($depTask['qty_produced'] ?? 0);
                    $currentProduced = (float)($task['qty_produced'] ?? 0);
                    $maxPossibleByParent = $parentProduced / $qtyPerUnit;
                    $availableBuffer = $maxPossibleByParent - $currentProduced;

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
    				$depTask = $order['tasks'][$depId];
    
    				$qtyPerUnit = 1.0;
    				foreach ($task['inputs'] as $input) {
        				if ($input['item_id'] === $depTask['output_item_id']) {
            			$qtyPerUnit = $input['total_qty'] / $task['qty_to_produce'];
            			break;
        				}
    				}

    			$parentProduced = (float)($depTask['qty_produced'] ?? 0);
    			$maxPossibleByParent = $parentProduced / $qtyPerUnit;
    
    			// Если хотя бы один родительский цех не обеспечил текущий прогресс с запасом — задела нет!
    				if ($maxPossibleByParent <= ($currentProduced + 0.0001)) {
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
}
