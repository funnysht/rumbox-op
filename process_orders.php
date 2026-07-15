<?php
/**
 * ERP Обработчик Заказов (MRP-расчет и распределение по цехам)
 */

$storageDir = __DIR__ . '/db_json';
$itemsFile = $storageDir . '/items.json';
$routingsFile = $storageDir . '/routings.json';
$ordersFile = $storageDir . '/orders.json';

// Проверяем наличие всех файлов базы
if (!file_exists($itemsFile) || !file_exists($routingsFile) || !file_exists($ordersFile)) {
    die("Ошибка: Не все файлы БД (items, routings, orders) созданы.");
}

$items = json_decode(file_get_contents($itemsFile), true);
$routings = json_decode(file_get_contents($routingsFile), true);
$orders = json_decode(file_get_contents($ordersFile), true);

// Сюда будем собирать общую потребность
$rawMaterialsNeeded = []; // [item_id => qty]
$workshopTasks = [];      // [workshop => [ [product_id, qty, operation] ]]

/**
 * Рекурсивная функция обхода дерева техкарты (взрыв изделия)
 */
function explodeProduct(string $productId, float $requiredQty, array $routings, array $items, array &$rawMaterialsNeeded, array &$workshopTasks) {
    // Если для товара нет техкарты — это чистое сырье со склада
    if (!isset($routings[$productId])) {
        if (!isset($rawMaterialsNeeded[$productId])) {
            $rawMaterialsNeeded[$productId] = 0;
        }
        $rawMaterialsNeeded[$productId] += $requiredQty;
        return;
    }

    $route = $routings[$productId];
    $workshop = $route['workshop'];
    
    // Добавляем задачу в соответствующий цех
    if (!isset($workshopTasks[$workshop])) {
        $workshopTasks[$workshop] = [];
    }
    
    // Агрегируем задачи, чтобы не плодить дубли
    $taskKey = $productId . '_' . $route['operation'];
    if (!isset($workshopTasks[$workshop][$taskKey])) {
        $workshopTasks[$workshop][$taskKey] = [
            'product_id' => $productId,
            'name' => $items[$productId]['name'] ?? $productId,
            'operation' => $route['operation'],
            'qty' => 0
        ];
    }
    $workshopTasks[$workshop][$taskKey]['qty'] += $requiredQty;

    // Идем глубже по зависимостям
    foreach ($route['input_items'] as $input) {
        // Рассчитываем сколько нужно входящего элемента с учетом коэффициента расхода
        $neededInputQty = $requiredQty * $input['qty_per_unit'];
        explodeProduct($input['item_id'], $neededInputQty, $routings, $items, $rawMaterialsNeeded, $workshopTasks);
    }
}

// Обрабатываем каждый активный заказ
foreach ($orders as $order) {
    if ($order['status'] !== 'pending') continue; // Пропускаем уже выполненные
    
    explodeProduct(
        $order['product_id'], 
        $order['qty'], 
        $routings, 
        $items, 
        $rawMaterialsNeeded, 
        $workshopTasks
    );
}

// --- ВЫВОД РЕЗУЛЬТАТОВ РАСЧЕТА ---
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Панель управления производством</title>
    <style>
        body { font-family: sans-serif; background: #141419; color: #f5f5f5; padding: 20px; }
        h1, h2 { color: #4caf50; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-top: 20px; }
        .card { background: #1e1e26; border: 1px solid #3e3e4f; padding: 15px; border-radius: 8px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #3e3e4f; padding: 8px; text-align: left; }
        th { background: #2a2a35; }
        .badge { background: #2196f3; padding: 3px 8px; border-radius: 4px; font-size: 0.8rem; }
    </style>
</head>
<body>

    <h1>📊 Расчет под производство (на основе orders.json)</h1>
    <p>Скрипт разложил активные заказы на закупки и задачи для цехов.</p>

    <div class="grid">
        <!-- КАРТА СКЛАДА: Что нужно выдать -->
        <div class="card">
            <h2>📦 Потребность в сырье (Заявка на склад)</h2>
            <table>
                <thead>
                    <tr>
                        <th>ID Сырья</th>
                        <th>Название</th>
                        <th>Количество</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rawMaterialsNeeded as $matId => $qty): ?>
                        <tr>
                            <td><code><?= $matId ?></code></td>
                            <td><?= $items[$matId]['name'] ?? 'Неизвестно' ?></td>
                            <td><strong><?= $qty ?> шт.</strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- ЗАДАЧИ ПО ЦЕХАМ -->
        <div class="card">
            <h2>⚙️ Сменные задания по цехам</h2>
            <?php foreach ($workshopTasks as $workshop => $tasks): ?>
                <h3>Цех: <span class="badge"><?= $workshop ?></span></h3>
                <table>
                    <thead>
                        <tr>
                            <th>Что делать</th>
                            <th>Операция</th>
                            <th>Кол-во</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tasks as $task): ?>
                            <tr>
                                <td><?= $task['name'] ?></td>
                                <td><small><?= $task['operation'] ?></small></td>
                                <td><strong><?= $task['qty'] ?> шт.</strong></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endforeach; ?>
        </div>
    </div>

</body>
</html>
