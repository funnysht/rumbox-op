<?php
// components/orders_view.php
require_once 'erp_core.php';
$core = new ProductionCore(ERP_DIR);

// Инициализация нового заказа при отправке формы
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_new_order'])) {
    $order_id = 'ORD-' . strtoupper(uniqid());
    $product_id = $_POST['product_id'] ?? '';
    $quantity = (float)($_POST['quantity'] ?? 1);

    try {
        $core->createProductionOrder($order_id, $product_id, $quantity);
        echo "<script>window.location.href='index.php';</script>";
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Завершение конкретной задачи в графе
if (isset($_GET['complete_task_id']) && isset($_GET['order_id'])) {
    try {
        $core->completeTask($_GET['order_id'], $_GET['complete_task_id']);
        echo "<script>window.location.href='index.php';</script>";
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$orders = load_json(ERP_DIR . '/orders.json');
$items = load_json(ERP_DIR . '/items.json');
$finished_items = array_filter($items, fn($i) => ($i['type'] ?? '') === 'finished');
?>

<div class="orders-container card">
    <h2>🎯 Управление заказами на производстве (Параллельный Граф)</h2>

    <?php if (isset($error)): ?>
        <div class="alert-card danger"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <!-- Форма создания нового заказа -->
    <form method="POST" action="" style="display: flex; gap: 15px; margin-bottom: 30px; align-items: flex-end; flex-wrap: wrap;">
        <div>
            <label style="font-weight: bold;">Что производим:</label>
            <select name="product_id" required style="padding: 8px; border-radius: 6px; background: #1c1c1f; color: #fff;">
                <?php foreach ($finished_items as $item): ?>
                    <option value="<?php echo $item['id']; ?>"><?php echo htmlspecialchars($item['name']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label style="font-weight: bold;">Количество (шт):</label>
            <input type="number" name="quantity" value="10" min="1" required style="padding: 8px; width: 100px;">
        </div>
        <button type="submit" name="create_new_order" class="btn btn-success" style="padding: 10px 20px;">🚀 Запустить в производство</button>
    </form>

    <hr style="border-color: var(--border-color); margin-bottom: 25px;">

    <!-- Список активных заказов -->
    <h3>Активные технологические цепочки</h3>
    <?php if (!empty($orders)): ?>
        <?php foreach ($orders as $order): ?>
            <div class="order-card" style="border: 1px solid var(--border-color); background: #18181c; padding: 20px; border-radius: 10px; margin-bottom: 20px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                    <h4>📦 Заказ: <span style="color: #4ade80;"><?php echo htmlspecialchars($order['order_id']); ?></span></h4>
                    <span style="font-size: 0.9rem; color: var(--text-muted);">Создан: <?php echo $order['created_at']; ?></span>
                </div>
                <p><strong>Целевой продукт:</strong> <?php echo htmlspecialchars($order['product_name']); ?> (<?php echo $order['target_qty']; ?> шт)</p>

                <!-- Задачи графа внутри заказа -->
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 15px; margin-top: 15px;">
                    <?php foreach ($order['tasks'] as $task): ?>
                        <?php 
                            $status_color = '#1e293b'; 
                            $status_text = 'Ожидание';
                            $btn_html = '';

                            if ($task['status'] === 'READY') {
                                $status_color = '#15803d';
                                $status_text = 'Готово к работе';
                                $btn_html = "<a href='index.php?complete_task_id={$task['task_id']}&order_id={$order['order_id']}' class='btn btn-success' style='display:block; text-align:center; margin-top: 10px; font-size: 13px; padding: 6px;'>✅ Завершить операцию</a>";
                            } elseif ($task['status'] === 'COMPLETED') {
                                $status_color = '#1e1b4b';
                                $status_text = 'Выполнено';
                            }
                        ?>
                        <div style="background: <?php echo $status_color; ?>; padding: 15px; border-radius: 8px; border: 1px solid #334155;">
                            <div style="display: flex; justify-content: space-between;">
                                <strong>[<?php echo htmlspecialchars($task['workshop']); ?>]</strong>
                                <span style="font-size: 11px; text-transform: uppercase;"><?php echo $status_text; ?></span>
                            </div>
                            <div style="margin-top: 8px; font-size: 14px;"><?php echo htmlspecialchars($task['operation']); ?></div>
                            <div style="font-size: 12px; color: #94a3b8; margin-top: 4px;">Нужно выпустить: <?php echo $task['qty_to_produce']; ?> шт.</div>
                            <?php echo $btn_html; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <p style="color: var(--text-muted); font-style: italic;">На производстве нет активных заказов.</p>
    <?php endif; ?>
</div>
