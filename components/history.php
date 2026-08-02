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
    'production'       => ['label' => 'Сдача', 'color' => '#4ade80'],
    'correction'       => ['label' => 'Коррекция', 'color' => '#60a5fa'],
    'defect'           => ['label' => 'Брак', 'color' => '#f87171'],
    'manual'           => ['label' => 'Ручная операция', 'color' => '#c084fc'],
    'warehouse_pickup' => ['label' => 'Забрано со склада', 'color' => '#38bdf8'],
];

// Тот же список, но в форме, в которой его отдаёт get_history_logs (с уже
// резолвленным workshop_name вместо сырого id) — чтобы посеять снепшот для
// поллинга и не перерисовывать таблицу зря на первом же тике
$logsForJs = array_map(function($log) use ($WORKSHOPS_DB) {
    $ws_id = $log['workshop'];
    if (is_numeric($ws_id) && $ws_id !== '') {
        $ws_name = $WORKSHOPS_DB[(int)$ws_id]['name'] ?? "Цех #$ws_id";
    } else {
        $ws_name = !empty($ws_id) ? $ws_id : 'Не указан';
    }
    return [
        'time' => $log['time'],
        'user' => $log['user'],
        'workshop_name' => $ws_name,
        'order_id' => $log['order_id'],
        'item' => $log['item'],
        'qty' => $log['qty'],
        'type' => $log['type']
    ];
}, $logs);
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
            <tbody id="history-log-body">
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
                    <tr id="history-empty-row">
                        <td colspan="7" style="text-align:center; color:var(--text-muted);">История операций пока пуста.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
// ==========================================
// ЖИВОЕ ОБНОВЛЕНИЕ: вкладка "Логи" — журнал только для чтения, поэтому здесь
// не нужна щадящая точечная правка отдельных строк (нет ни открытых меню, ни
// полей ввода, которые можно случайно сбить) — при обнаружении изменения
// (см. общий поллинг в script.js) просто перерисовываем всю таблицу целиком.
// ==========================================
const HISTORY_TYPE_LABELS = {
    production: { label: 'Сдача', color: '#4ade80' },
    correction: { label: 'Коррекция', color: '#60a5fa' },
    defect: { label: 'Брак', color: '#f87171' },
    manual: { label: 'Ручная операция', color: '#c084fc' },
    warehouse_pickup: { label: 'Забрано со склада', color: '#38bdf8' }
};

function escapeHtmlHistory(str) {
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

function renderLogRowJS(log) {
    const typeInfo = HISTORY_TYPE_LABELS[log.type] || { label: log.type, color: '#a1a1aa' };
    const rowBg = log.type === 'defect' ? 'background: rgba(248, 113, 113, 0.06);' : '';
    const qty = parseFloat(log.qty || 0);
    const qtyColor = qty < 0 ? '#f87171' : '#4ade80';
    const orderCell = log.order_id
        ? `<span style="font-family: monospace; color: #ff9800;">${escapeHtmlHistory(log.order_id)}</span>`
        : `<span style="color: var(--text-muted);">—</span>`;

    return `
        <tr class="log-row" style="${rowBg}">
            <td class="log-time">${escapeHtmlHistory(log.time)}</td>
            <td><strong>${escapeHtmlHistory(log.user)}</strong></td>
            <td><span class="badge">${escapeHtmlHistory(log.workshop_name)}</span></td>
            <td>${orderCell}</td>
            <td>${escapeHtmlHistory(log.item)}</td>
            <td><span class="badge" style="background: ${typeInfo.color}22; color: ${typeInfo.color}; border: 1px solid ${typeInfo.color}44;">${escapeHtmlHistory(typeInfo.label)}</span></td>
            <td class="log-qty" style="color: ${qtyColor};">${qty > 0 ? '+' + qty : qty} шт.</td>
        </tr>`;
}

let __historyLogsSnapshot = <?php echo json_encode(json_encode($logsForJs, JSON_UNESCAPED_UNICODE), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

function pollHistoryLogs() {
    const tbody = document.getElementById('history-log-body');
    if (!tbody) return; // вкладка "Логи" не отрендерена на этой странице

    fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'get_history_logs' })
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) return;

        const signature = JSON.stringify(data.logs);
        if (signature === __historyLogsSnapshot) {
            return; // ничего не поменялось — не трогаем DOM
        }
        __historyLogsSnapshot = signature;

        if (data.logs.length === 0) {
            tbody.innerHTML = '<tr id="history-empty-row"><td colspan="7" style="text-align:center; color:var(--text-muted);">История операций пока пуста.</td></tr>';
            return;
        }

        tbody.innerHTML = data.logs.map(renderLogRowJS).join('');
    })
    .catch(e => console.log('Фоновый поллинг логов: ', e));
}
</script>
