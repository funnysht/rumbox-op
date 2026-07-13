<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user'])) {
    exit('Доступ запрещен');
}

// Предполагается, что функции load_json, save_json и константы/массивы 
// WORKSHOPS_DB и HISTORY_FILE подключены из вашего основного config.php

// Получаем историю для вывода логов
$all_logs = array_reverse(load_json(HISTORY_FILE)); // Свежие логи сверху
?>

<!-- СЕТКА ВСЕХ ЦЕХОВ И ИХ ОСТАТКОВ -->
<h2>🏭 Состояние производственных цехов</h2>
<p style="color: var(--text-muted); margin-bottom: 20px;">
    Актуальные остатки сырья, полуфабрикатов и готовой продукции на каждом участке.
</p>

<div class="workshops-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; margin-bottom: 30px;">
    <?php foreach ($WORKSHOPS_DB as $id => $info): ?>
        <?php 
        // Загружаем остатки конкретного цеха
        $ws_items = load_json($info['db']); 
        ?>
        <div class="card" style="border-top: 4px solid var(--accent-color, #5b5bd6); display: flex; flex-direction: column; justify-content: space-between;">
            <div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                    <h3 style="margin: 0;">🏢 <?php echo htmlspecialchars($info['name']); ?></h3>
                    <span style="font-size: 0.75rem; background: #252529; padding: 2px 6px; border-radius: 4px; color: var(--text-muted);">ID: <?php echo $id; ?></span>
                </div>
                
                <div class="ws-balance-list" style="max-height: 180px; overflow-y: auto; font-size: 0.85rem;">
                    <?php if (!empty($ws_items)): ?>
                        <table style="width: 100%; border-collapse: collapse;">
                            <thead>
                                <tr style="border-bottom: 1px solid var(--border-color); text-align: left; color: var(--text-muted);">
                                    <th style="padding: 4px 0;">Наименование</th>
                                    <th style="padding: 4px 0; text-align: right;">Кол-во</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($ws_items as $item_name => $qty): ?>
                                    <tr style="border-bottom: 1px solid #252529;">
                                        <td style="padding: 6px 0; font-weight: bold;"><?php echo htmlspecialchars($item_name); ?></td>
                                        <td style="padding: 6px 0; text-align: right; color: #a3e635;"><?php echo $qty; ?> шт.</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p style="color: var(--text-muted); font-style: italic; margin: 10px 0;">Остатки на складе участка отсутствуют.</p>
                    <?php endif; ?>
                </div>
            </div>
            
            <div style="margin-top: 15px; padding-top: 10px; border-top: 1px solid var(--border-color); font-size: 0.75rem; color: var(--text-muted);">
                Файл БД: <code style="color: #f43f5e;"><?php echo htmlspecialchars(basename($info['db'])); ?></code>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- ТАБЛИЦА ИСТОРИИ ДВИЖЕНИЯ ДЕТАЛЕЙ -->
<div class="card" style="width: 100%;">
    <h3>📜 Журнал последних операций (Движение ТМЦ)</h3>
    <div style="max-height: 400px; overflow-y: auto; margin-top: 15px;">
        <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem; text-align: left;">
            <thead>
                <tr style="background: #1c1c1f; border-bottom: 2px solid var(--border-color);">
                    <th style="padding: 10px;">Дата / Время</th>
                    <th style="padding: 10px;">Инициатор</th>
                    <th style="padding: 10px;">Исходный цех</th>
                    <th style="padding: 10px;">Операция и Деталь</th>
                    <th style="padding: 10px; text-align: right;">Количество</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($all_logs)): ?>
                    <?php foreach ($all_logs as $log): ?>
                        <?php 
                        $ws_name = $WORKSHOPS_DB[$log['workshop']]['name'] ?? "Цех #{$log['workshop']}";
                        $is_production = ($log['qty'] > 0);
                        $qty_style = $is_production ? "color: #4ade80; font-weight:bold;" : "color: #f87171; font-weight:bold;";
                        $qty_prefix = $is_production ? "+" : "";
                        ?>
                        <tr style="border-bottom: 1px solid var(--border-color); transition: background 0.2s;" onmouseover="this.style.background='#1c1c1f'" onmouseout="this.style.background='transparent'">
                            <td style="padding: 10px; color: var(--text-muted);"><?php echo htmlspecialchars($log['time']); ?></td>
                            <td style="padding: 10px;">👤 <?php echo htmlspecialchars($log['user']); ?></td>
                            <td style="padding: 10px;"><span class="badge" style="background: #252529; padding: 3px 6px; border-radius: 4px;"><?php echo htmlspecialchars($ws_name); ?></span></td>
                            <td style="padding: 10px;"><?php echo htmlspecialchars($log['item']); ?></td>
                            <td style="padding: 10px; text-align: right; <?php echo $qty_style; ?>"><?php echo $qty_prefix . $log['qty']; ?> шт.</td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" style="padding: 20px; text-align: center; color: var(--text-muted);">История операций пока пуста.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
