<?php
// components/history.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ==========================================
// НОВАЯ СИСТЕМА: журнал теперь ТОЛЬКО ДЛЯ ЧТЕНИЯ.
// ==========================================
// В старой версии лог был независимой ручной записью, привязанной к одной
// позиции в едином stocks.json — правка "числа" в логе была тривиальной
// (просто скорректировать qty в одном месте). Сейчас каждая сдача в shift.php
// автоматически двигает НЕСКОЛЬКО складских файлов сразу (см.
// processWarehouseTransfer() в erp_core.php: списание инпутов, создание
// позиции, перемещение между цехами, при браке — ещё и изолятор) и завязана
// на граф конкретного заказа/задачи. Отредактировать одну строку лога, просто
// изменив qty, больше не значит то же самое — понадобился бы полноценный откат
// графа задачи и всех связанных складских движений. Это отдельная, более
// рискованная функциональность ("отменить сдачу"), которую стоит делать
// осознанно и отдельно, если она понадобится.
//
// Записи в HISTORY_FILE теперь пишет сам api.php (см. append_history_log())
// при каждой сдаче задачи — одна строка на один клик "Сдать"/корректировку,
// а не на каждое внутреннее складское движение.

$production_logs = load_json(HISTORY_FILE);
$defect_logs = load_json(DEFECTS_FILE);

// Приводим оба источника к единому виду для отображения в одной таблице
$logs = [];

foreach ($production_logs as $log) {
    $logs[] = [
        'time' => $log['time'] ?? '',
        'user' => $log['user'] ?? 'Система',
        'workshop' => $log['workshop'] ?? '',
        'order_id' => $log['order_id'] ?? '',
        'item' => $log['item'] ?? '',
        'qty' => (float)($log['qty'] ?? 0),
        'type' => $log['type'] ?? 'production'
    ];
}

foreach ($defect_logs as $log) {
    $itemLabel = $log['item_name'] ?? '';
    if (!empty($log['reason'])) {
        $itemLabel .= ' — ' . $log['reason'];
    }
    $logs[] = [
        'time' => $log['created_at'] ?? '',
        'user' => $log['reported_by_name'] ?? 'Система',
        'workshop' => $log['reported_by_workshop'] ?? '',
        'order_id' => $log['order_id'] ?? '',
        'item' => $itemLabel,
        'qty' => -1 * (float)($log['qty'] ?? 0), // брак показываем как списание, красным
        'type' => 'defect'
    ];
}

usort($logs, function($a, $b) {
    return strtotime($b['time'] ?? '') - strtotime($a['time'] ?? '');
});

// Метки для колонки "Тип" — чисто визуальные, ни на что не влияют
$typeLabels = [
    'production' => ['label' => 'Сдача', 'color' => '#4ade80'],
    'correction' => ['label' => 'Коррекция', 'color' => '#60a5fa'],
    'defect'     => ['label' => 'Брак', 'color' => '#f87171'],
];
?>
<div class="history-wrapper">
    <h2>📋 История операций (Логи)</h2>

    <div class="mobile-table-scroll">
        <table class="table" style="width: 100%; border-collapse: collapse;">
            <thead>
                <tr>
                    <th>Время</th>
                    <th>Сотрудник</th>
                    <th>Цех / Участок</th>
                    <th>Заказ</th>
                    <th>Деталь / Причина</th>
                    <th>Тип</th>
                    <th>Кол-во</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($logs)): ?>
                    <?php foreach ($logs as $log): ?>
                        <?php
                        $ws_id = $log['workshop'];
                        if (is_numeric($ws_id) && $ws_id !== '') {
                            $ws_name = $WORKSHOPS_DB[(int)$ws_id]['name'] ?? "Цех #$ws_id";
                        } else {
                            $ws_name = !empty($ws_id) ? $ws_id : 'Не указан';
                        }

                        $typeInfo = $typeLabels[$log['type']] ?? ['label' => $log['type'], 'color' => '#a1a1aa'];
                        $rowBg = $log['type'] === 'defect' ? 'background: rgba(248, 113, 113, 0.06);' : '';
                        ?>
                        <tr class="log-row" style="<?php echo $rowBg; ?>">
                            <td class="log-time"><?php echo htmlspecialchars($log['time']); ?></td>
                            <td><strong><?php echo htmlspecialchars($log['user']); ?></strong></td>
                            <td><span class="badge"><?php echo htmlspecialchars($ws_name); ?></span></td>
                            <td>
                                <?php if (!empty($log['order_id'])): ?>
                                    <span style="font-family: monospace; color: #ff9800;"><?php echo htmlspecialchars($log['order_id']); ?></span>
                                <?php else: ?>
                                    <span style="color: var(--text-muted);">—</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars($log['item']); ?></td>
                            <td><span class="badge" style="background: <?php echo $typeInfo['color']; ?>22; color: <?php echo $typeInfo['color']; ?>; border: 1px solid <?php echo $typeInfo['color']; ?>44;"><?php echo htmlspecialchars($typeInfo['label']); ?></span></td>
                            <td class="log-qty" style="color: <?php echo ($log['qty'] < 0) ? '#f87171' : '#4ade80'; ?>;">
                                <?php echo $log['qty'] > 0 ? '+' . $log['qty'] : $log['qty']; ?> шт.
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="7" style="text-align:center; color:var(--text-muted);">История операций пока пуста.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
