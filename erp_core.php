<?php
/**
 * ERP/MRP Производственное Ядро v2.1 (Параллельный Граф)
 * Разработано специально под структуру из множества параллельных цехов и узлов сборки.
 */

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
                file_put_contents($file, json_encode([]));
            }
        }
    }

    private function loadData(): void {
        $this->items = json_decode(file_get_contents($this->itemsFile), true) ?? [];
        $this->routings = json_decode(file_get_contents($this->routingsFile), true) ?? [];
        $this->orders = json_decode(file_get_contents($this->ordersFile), true) ?? [];
    }

    private function save(string $type): void {
        if ($type === 'items') file_put_contents($this->itemsFile, json_encode($this->items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        if ($type === 'routings') file_put_contents($this->routingsFile, json_encode($this->routings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        if ($type === 'orders') file_put_contents($this->ordersFile, json_encode($this->orders, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    // ==========================================
    // 1. КОНСТРУКТОР НОМЕНКЛАТУРЫ
    // ==========================================
    public function setItem(string $id, string $name, string $type): void {
        $this->items[$id] = [
            'id' => $id,
            'name' => $name,
            'type' => $type, // 'raw', 'semi', 'finished'
            'updated_at' => date('Y-m-d H:i:s')
        ];
        $this->save('items');
    }

    // ==========================================
    // 2. КОНСТРУКТОР ТЕХКАРТ (БЛОКИ И СТРЕЛКИ)
    // ==========================================
    public function createRouting(string $productId, string $workshop, string $operation, float $outputRatio = 1.0): void {
        $this->routings[$productId] = [
            'product_id' => $productId,
            'workshop' => $workshop,
            'operation' => $operation,
            'output_ratio' => $outputRatio,
            'input_items' => []
        ];
        $this->save('routings');
    }

    public function addInputToRouting(string $productId, string $inputItemId, float $qtyPerUnit): void {
        if (!isset($this->routings[$productId])) {
            throw new Exception("Сначала создайте базовую техкарту для: $productId");
        }
        $this->routings[$productId]['input_items'] = array_filter(
            $this->routings[$productId]['input_items'],
            fn($item) => $item['item_id'] !== $inputItemId
        );
        $this->routings[$productId]['input_items'][] = [
            'item_id' => $inputItemId,
            'qty_per_unit' => $qtyPerUnit
        ];
        $this->routings[$productId]['input_items'] = array_values($this->routings[$productId]['input_items']);
        $this->save('routings');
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

        $this->orders[$orderId] = [
            'order_id' => $orderId,
            'product_id' => $productId,
            'product_name' => $this->items[$productId]['name'],
            'target_qty' => $quantity,
            'created_at' => date('Y-m-d H:i:s'),
            'tasks' => $tasks
        ];

        $this->save('orders');
        return $this->orders[$orderId];
    }

// ==========================================
    // ДВИЖОК ДИНАМИЧЕСКИХ ТРИГГЕРОВ (ПОТОКОВЫЙ РАСЧЕТ)
    // ==========================================

    /**
     * Сдача количества (потоковая, с учетом задела предыдущих шагов)
     */
    public function completeTask(string $orderId, string $taskId, float $qty): array {
        if (!isset($this->orders[$orderId])) {
            throw new Exception("Заказ $orderId не найден.");
        }

        $order = &$this->orders[$orderId];

        if (!isset($order['tasks'][$taskId])) {
            throw new Exception("Задача $taskId не существует в этом заказе.");
        }

        $task = &$order['tasks'][$taskId];

        if ($task['status'] !== 'READY') {
            throw new Exception("Нельзя сдать задачу со статусом " . $task['status']);
        }

        // --- КРИТИЧЕСКИЙ ДЕФЕКТ ИСПРАВЛЕН ТУТ ---
        // Проверяем, сколько полуфабрикатов реально доступно с предыдущих шагов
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

        $this->save('orders');
        return $order;
    }
    /**
     * Прямая корректировка сданного количества из модалки
     */
public function updateTaskProgress(string $orderId, string $taskId, float $qty): array {
    if (!isset($this->orders[$orderId])) {
        throw new Exception("Заказ $orderId не найден.");
    }
    $order = &$this->orders[$orderId];
    if (!isset($order['tasks'][$taskId])) {
        throw new Exception("Задача $taskId не существует.");
    }

    $task = &$order['tasks'][$taskId];
    $task['qty_produced'] = max(0.0, $qty);

    // Никаких ручных назначений READY/COMPLETED здесь!
    // Просто сбрасываем статус в дефолт, перерасчет сделает всё сам
    $task['status'] = 'WAITING'; 

    $this->recalculateGraphStatuses($order);
    $this->save('orders');
    return $order;
}

public function resetTaskStatus(string $orderId, string $taskId): array {
    if (!isset($this->orders[$orderId])) {
        throw new Exception("Заказ $orderId не найден.");
    }
    $order = &$this->orders[$orderId];
    if (!isset($order['tasks'][$taskId])) {
        throw new Exception("Задача $taskId не существует.");
    }

    $order['tasks'][$taskId]['qty_produced'] = 0.0;
    $order['tasks'][$taskId]['status'] = 'WAITING'; // Сброс в исходное состояние
    
    $this->recalculateGraphStatuses($order);
    $this->save('orders');
    return $order;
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
