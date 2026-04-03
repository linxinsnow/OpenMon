<?php
require_once __DIR__ . '/config.php';

session_start([
    'cookie_path' => getCookiePath()
]);

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db.php';
require_once TEMPLATE_DIR . '/BaseCollector.php';

$alertId = intval($_GET['id'] ?? 0);
$isEdit = $alertId > 0;

$db = getDb();

if ($isEdit) {
    $stmt = $db->prepare("SELECT a.*, t.name as task_name, t.type as task_type FROM alerts a JOIN tasks t ON a.task_id = t.id WHERE a.id = ?");
    $stmt->bind_param('i', $alertId);
    $stmt->execute();
    $result = $stmt->get_result();
    $alert = $result->fetch_assoc();
    
    if (!$alert) {
        die('Alert not found');
    }
    
    $stmt = $db->prepare("SELECT * FROM alert_conditions WHERE alert_id = ?");
    $stmt->bind_param('i', $alertId);
    $stmt->execute();
    $result = $stmt->get_result();
    $conditions = [];
    while ($row = $result->fetch_assoc()) {
        $conditions[] = $row;
    }
    
    $stmt = $db->prepare("SELECT * FROM alert_actions WHERE alert_id = ?");
    $stmt->bind_param('i', $alertId);
    $stmt->execute();
    $result = $stmt->get_result();
    $actions = [];
    while ($row = $result->fetch_assoc()) {
        $row['config'] = json_decode($row['config'], true);
        $actions[] = $row;
    }
    
    $taskId = $alert['task_id'];
    $stmt = $db->prepare("SELECT type FROM tasks WHERE id = ?");
    $stmt->bind_param('i', $taskId);
    $stmt->execute();
    $result = $stmt->get_result();
    $taskInfo = $result->fetch_assoc();
    $taskType = $taskInfo['type'] ?? '';
    
    require_once TEMPLATE_DIR . '/BaseCollector.php';
    $classMap = BaseCollector::discoverCollectors();
    $schema = [];
    if (isset($classMap[$taskType])) {
        $collector = new $classMap[$taskType](0, 5, []);
        $rawSchema = $collector->getSchema();
        $metadata = [
            'total_containers' => ['name' => 'Total Containers', 'unit' => ''],
            'running_containers' => ['name' => 'Running', 'unit' => ''],
            'total_cpu' => ['name' => 'Total CPU', 'unit' => '%'],
            'total_memory' => ['name' => 'Total Memory', 'unit' => 'MB'],
            'memory_usage_percent' => ['name' => 'Memory Usage', 'unit' => '%'],
            'temperature' => ['name' => 'Temperature', 'unit' => '°C'],
            'load' => ['name' => 'Load', 'unit' => '%'],
            'mem_percent' => ['name' => 'Memory %', 'unit' => '%'],
            'user' => ['name' => 'User CPU', 'unit' => '%'],
            'system' => ['name' => 'System CPU', 'unit' => '%'],
            'idle' => ['name' => 'Idle', 'unit' => '%'],
            'used' => ['name' => 'Used', 'unit' => 'MB'],
            'percent' => ['name' => 'Usage', 'unit' => '%'],
            'read_bytes_per_sec' => ['name' => 'Read Speed', 'unit' => 'MB/s'],
            'write_bytes_per_sec' => ['name' => 'Write Speed', 'unit' => 'MB/s'],
            'utilization' => ['name' => 'Utilization', 'unit' => '%'],
            'rx_bytes_per_sec' => ['name' => 'RX Speed', 'unit' => 'MB/s'],
            'tx_bytes_per_sec' => ['name' => 'TX Speed', 'unit' => 'MB/s'],
            'process_count' => ['name' => 'Process Count', 'unit' => ''],
            'threads_connected' => ['name' => 'Threads', 'unit' => ''],
            'queries_per_sec' => ['name' => 'QPS', 'unit' => '']
        ];
        foreach ($rawSchema as $field => $dbType) {
            $schema[$field] = $metadata[$field] ?? ['name' => $field, 'unit' => ''];
        }
    }
} else {
    $alert = [
        'name' => '',
        'task_id' => 0,
        'enabled' => 1,
        'fatigue_mode' => 'window',
        'fatigue_window' => 300,
        'fatigue_max' => 5
    ];
    $conditions = [];
    $actions = [];
    $schema = [];
}

$tasks = [];
$result = $db->query("SELECT id, name, type FROM tasks ORDER BY name");
while ($row = $result->fetch_assoc()) {
    $tasks[] = $row;
}

$smtpAvailable = isSmtpConfigured();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $isEdit ? 'Edit' : 'New' ?> Alert - OpenMon</title>
    <link rel="stylesheet" href="css/style.css">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
        body { background: #f5f5f5; padding: 20px; }
        .task-page { max-width: 900px; margin: 0 auto; }
        .task-header { display: flex; align-items: center; gap: 15px; margin-bottom: 20px; }
        .task-header h2 { margin: 0; }
        .btn-back { padding: 8px 16px; background: #3498db; color: white; text-decoration: none; border-radius: 5px; }
        .form-section { background: white; border-radius: 8px; padding: 20px; margin-bottom: 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); }
        .form-section h3 { margin: 0 0 15px 0; font-size: 16px; color: #2c3e50; border-bottom: 1px solid #eee; padding-bottom: 10px; }
        .condition-row, .action-row { background: #f8f9fa; border-radius: 5px; padding: 15px; margin-bottom: 10px; position: relative; }
        .condition-row select, .condition-row input, .action-row select, .action-row input, .action-row textarea { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px; font-size: 13px; margin-bottom: 8px; box-sizing: border-box; }
        .condition-fields select, .condition-fields input { margin-bottom: 0; width: auto; }
        .condition-fields { display: flex; gap: 8px; align-items: center; }
        .condition-fields select, .condition-fields input { padding: 8px; border: 1px solid #ddd; border-radius: 4px; font-size: 13px; box-sizing: border-box; }
        .cond-field { flex: 2; min-width: 0; }
        .cond-type { flex: 1; min-width: 0; }
        .cond-operator { flex: 0.5; min-width: 0; }
        .cond-threshold { flex: 1; min-width: 0; }
        .cond-period { flex: 0.8; min-width: 0; }
        .cond-pct { flex: 1; min-width: 0; }
        .btn-remove { position: absolute; top: 5px; right: 5px; background: transparent; border: none; color: #e74c3c; cursor: pointer; font-size: 18px; }
        .btn-add-item { padding: 10px; background: #ecf0f1; border: 1px dashed #bdc3c7; border-radius: 5px; cursor: pointer; width: 100%; text-align: center; color: #7f8c8d; margin-bottom: 15px; }
        .btn-add-item:hover { background: #e0e0e0; }
        .smtp-warning { background: #fff3cd; border: 1px solid #ffc107; border-radius: 5px; padding: 10px; margin-bottom: 15px; font-size: 13px; color: #856404; }
        .form-actions { display: flex; gap: 10px; justify-content: flex-end; padding-top: 10px; }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: 500; color: #555; }
    </style>
</head>
<body>
    <div class="task-page">
        <div class="task-header">
            <button type="button" class="btn-back" onclick="parent.showDashboard()">← Back</button>
            <h2><?= $isEdit ? 'Edit Alert' : 'New Alert' ?></h2>
        </div>
        
        <form id="editAlertForm">
            <input type="hidden" id="alertId" value="<?= $alertId ?>">
            
            <div class="form-section">
                <h3>Basic Information</h3>
                <div class="form-group">
                    <label>Alert Name</label>
                    <input type="text" id="alertName" value="<?= htmlspecialchars($alert['name']) ?>" required style="width:100%;padding:10px;border:1px solid #ddd;border-radius:5px;">
                </div>
                <div class="form-group">
                    <label>Monitor Task</label>
                    <select id="alertTask" required onchange="loadTaskFields()" style="width:100%;padding:10px;border:1px solid #ddd;border-radius:5px;">
                        <option value="">Select task...</option>
                        <?php foreach ($tasks as $task): ?>
                            <option value="<?= $task['id'] ?>" <?= ($isEdit && $task['id'] == $alert['task_id']) ? 'selected' : '' ?> data-type="<?= $task['type'] ?>">
                                <?= htmlspecialchars($task['name']) ?> (<?= strtoupper($task['type']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($isEdit): ?>
                <div class="form-group">
                    <label>Status</label>
                    <label class="toggle-switch" style="transform: scale(0.8);">
                        <input type="checkbox" id="alertEnabled" <?= $alert['enabled'] ? 'checked' : '' ?>>
                        <span class="toggle-slider">
                            <span class="toggle-on">ON</span>
                            <span class="toggle-off">OFF</span>
                        </span>
                    </label>
                </div>
                <?php endif; ?>
            </div>
            
            <div class="form-section">
                <h3>Conditions</h3>
                <div id="conditionsContainer"></div>
                <button type="button" class="btn-add-item" onclick="addCondition()">+ Add Condition</button>
            </div>
            
            <div class="form-section">
                <h3>Actions</h3>
                <div id="actionsContainer"></div>
                <button type="button" class="btn-add-item" onclick="addAction()">+ Add Action</button>
                <?php if (!$smtpAvailable): ?>
                    <div class="smtp-warning">⚠️ SMTP not configured. Configure in smtp_config.php</div>
                <?php endif; ?>
            </div>
            
            <div class="form-section">
                <h3>Fatigue Control</h3>
                <div class="form-group">
                    <label>Mode</label>
                    <select id="fatigueMode" style="width:100%;padding:10px;border:1px solid #ddd;border-radius:5px;">
                        <option value="window" <?= $alert['fatigue_mode'] == 'window' ? 'selected' : '' ?>>Window (max N times in period)</option>
                        <option value="cooldown" <?= $alert['fatigue_mode'] == 'cooldown' ? 'selected' : '' ?>>Cooldown (once per period)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Window (seconds)</label>
                    <input type="number" id="fatigueWindow" value="<?= $alert['fatigue_window'] ?>" min="10" max="86400" style="width:100%;padding:10px;border:1px solid #ddd;border-radius:5px;">
                </div>
                <div class="form-group" id="fatigueMaxGroup">
                    <label>Max Triggers in Window</label>
                    <input type="number" id="fatigueMax" value="<?= $alert['fatigue_max'] ?>" min="1" max="100" style="width:100%;padding:10px;border:1px solid #ddd;border-radius:5px;">
                </div>
            </div>
            
            <div class="form-actions">
                <button type="button" class="btn-secondary" onclick="parent.showDashboard()" style="padding:10px 20px;border:1px solid #ddd;border-radius:5px;background:#ecf0f1;cursor:pointer;">Cancel</button>
                <button type="submit" class="btn-primary" style="padding:10px 20px;border:none;border-radius:5px;background:#3498db;color:white;cursor:pointer;"><?= $isEdit ? 'Save Changes' : 'Create Alert' ?></button>
            </div>
        </form>
    </div>
    
    <script>
        let TASK_SCHEMA = <?= json_encode($schema) ?>;
        let CURRENT_TASK_DATA = {};
        let schemaLoaded = false;
        let dataLoaded = false;
        const SMTP_AVAILABLE = <?= $smtpAvailable ? 'true' : 'false' ?>;
        const EXISTING_CONDITIONS = <?= json_encode($conditions) ?>;
        const EXISTING_ACTIONS = <?= json_encode($actions) ?>;
        
        function loadTaskFields() {
            const taskId = document.getElementById('alertTask').value;
            if (!taskId) {
                TASK_SCHEMA = {};
                CURRENT_TASK_DATA = {};
                return;
            }
            
            schemaLoaded = false;
            dataLoaded = false;
            
            Promise.all([
                fetch('api/alerts.php?action=schema&task_id=' + taskId)
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) {
                            TASK_SCHEMA = data.schema;
                            schemaLoaded = true;
                        }
                    }),
                fetch('api/alerts.php?action=currentData&task_id=' + taskId)
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) {
                            CURRENT_TASK_DATA = data.data;
                            dataLoaded = true;
                        }
                    })
                    .catch(err => console.error('Error fetching current data:', err))
            ]).then(() => {
                updateConditionFieldOptions();
            });
        }
        
        function updateConditionFieldOptions() {
            const fieldOptions = Object.keys(TASK_SCHEMA).map(k => {
                const name = TASK_SCHEMA[k].name || k;
                const unit = TASK_SCHEMA[k].unit || '';
                const currentVal = CURRENT_TASK_DATA[k];
                const display = currentVal !== undefined && currentVal !== null 
                    ? `${name} (${currentVal}${unit ? ' ' + unit : ''})`
                    : `${name} (${unit || 'no data'})`;
                return `<option value="${k}">${display}</option>`;
            }).join('');
            
            document.querySelectorAll('.cond-field').forEach(select => {
                const currentValue = select.value;
                select.innerHTML = '<option value="">Select field...</option>' + fieldOptions;
                if (currentValue && TASK_SCHEMA[currentValue]) {
                    select.value = currentValue;
                }
            });
        }
        
        function addCondition(data = {}) {
            const id = Date.now() + Math.random();
            const fieldOptions = Object.keys(TASK_SCHEMA).map(k => {
                const name = TASK_SCHEMA[k].name || k;
                const unit = TASK_SCHEMA[k].unit || '';
                const currentVal = CURRENT_TASK_DATA[k];
                const display = currentVal !== undefined && currentVal !== null 
                    ? `${name} (${currentVal}${unit ? ' ' + unit : ''})`
                    : `${name} (${unit || 'no data'})`;
                return `<option value="${k}" ${data.field == k ? 'selected' : ''}>${display}</option>`;
            }).join('');
            
            const condType = data.condition_type || 'absolute';
            const period = data.period || 'hour';
            const isAbsolute = condType === 'absolute';
            const isComparison = condType === 'yoy' || condType === 'mom';
            
            const html = `
                <div class="condition-row" id="condition_${id}">
                    <button type="button" class="btn-remove" onclick="removeCondition('${id}')">&times;</button>
                    <div class="condition-fields">
                        <select name="field" class="cond-field">
                            <option value="">Select field...</option>
                            ${fieldOptions}
                        </select>
                        <select name="type" class="cond-type" onchange="updateConditionFields(this)">
                            <option value="absolute" ${condType == 'absolute' ? 'selected' : ''}>Absolute</option>
                            <option value="yoy" ${condType == 'yoy' ? 'selected' : ''}>YoY</option>
                            <option value="mom" ${condType == 'mom' ? 'selected' : ''}>MoM</option>
                        </select>
                        <select name="operator" class="cond-operator" style="display: ${isAbsolute ? 'inline-block' : 'none'}">
                            <option value=">" ${data.operator == '>' ? 'selected' : ''}>&gt;</option>
                            <option value="<" ${data.operator == '<' ? 'selected' : ''}>&lt;</option>
                            <option value=">=" ${data.operator == '>=' ? 'selected' : ''}>&gt;=</option>
                            <option value="<=" ${data.operator == '<=' ? 'selected' : ''}>&lt;=</option>
                            <option value="==" ${data.operator == '==' ? 'selected' : ''}>==</option>
                            <option value="!=" ${data.operator == '!=' ? 'selected' : ''}>!=</option>
                        </select>
                        <input type="number" step="any" name="threshold" class="cond-threshold" placeholder="Threshold" value="${data.threshold || ''}" style="display: ${isAbsolute ? 'inline-block' : 'none'}">
                        <select name="period" class="cond-period" style="display: ${isComparison ? 'inline-block' : 'none'}">
                            <option value="minute" ${period == 'minute' ? 'selected' : ''}>Minute</option>
                            <option value="hour" ${period == 'hour' ? 'selected' : ''}>Hour</option>
                            <option value="day" ${period == 'day' ? 'selected' : ''}>Day</option>
                        </select>
                        <input type="number" step="any" name="pct_threshold" class="cond-pct" placeholder="Deviation %)" value="${data.pct_threshold || ''}" style="display: ${isComparison ? 'inline-block' : 'none'}">
                    </div>
                </div>
            `;
            
            document.getElementById('conditionsContainer').insertAdjacentHTML('beforeend', html);
        }
        
        function updateConditionFields(select) {
            const row = select.closest('.condition-row');
            const operator = row.querySelector('.cond-operator');
            const threshold = row.querySelector('.cond-threshold');
            const period = row.querySelector('.cond-period');
            const pct = row.querySelector('.cond-pct');
            
            if (select.value === 'absolute') {
                operator.style.display = 'inline-block';
                threshold.style.display = 'inline-block';
                period.style.display = 'none';
                pct.style.display = 'none';
            } else {
                operator.style.display = 'none';
                threshold.style.display = 'none';
                period.style.display = 'inline-block';
                pct.style.display = 'inline-block';
            }
        }
        
        function removeCondition(id) {
            document.getElementById(`condition_${id}`).remove();
        }
        
        function addAction(data = {}) {
            const id = Date.now() + Math.random();
            const type = data.action_type || 'log_only';
            const config = data.config || {};
            const smtpDisabled = !SMTP_AVAILABLE ? 'disabled style="opacity:0.5"' : '';
            
            const html = `
                <div class="action-row" id="action_${id}">
                    <button type="button" class="btn-remove" onclick="removeAction('${id}')">&times;</button>
                    <select name="type" onchange="toggleActionConfig('${id}')">
                        <option value="log_only" ${type === 'log_only' ? 'selected' : ''}>Log Only</option>
                        <option value="email" ${type === 'email' ? 'selected' : ''}>Email</option>
                        <option value="webhook" ${type === 'webhook' ? 'selected' : ''}>HTTP Webhook</option>
                    </select>
                    <div id="action_email_${id}" style="display: ${type === 'email' ? 'block' : 'none'}">
                        <textarea name="recipients" placeholder="Email recipients (one per line)" rows="3" ${smtpDisabled}>${(config.recipients || []).join('\n')}</textarea>
                        <input type="text" name="subject" placeholder="Subject (optional)" value="${config.subject || ''}">
                    </div>
                    <div id="action_webhook_${id}" style="display: ${type === 'webhook' ? 'block' : 'none'}">
                        <input type="url" name="url" placeholder="Webhook URL" value="${config.url || ''}">
                        <select name="method">
                            <option value="POST" ${config.method == 'POST' ? 'selected' : ''}>POST</option>
                            <option value="PUT" ${config.method == 'PUT' ? 'selected' : ''}>PUT</option>
                            <option value="GET" ${config.method == 'GET' ? 'selected' : ''}>GET</option>
                        </select>
                        <textarea name="body" placeholder="Request body (JSON)" rows="3">${config.body || ''}</textarea>
                    </div>
                </div>
            `;
            
            document.getElementById('actionsContainer').insertAdjacentHTML('beforeend', html);
        }
        
        function removeAction(id) {
            document.getElementById(`action_${id}`).remove();
        }
        
        function toggleActionConfig(id) {
            const row = document.getElementById(`action_${id}`);
            const type = row.querySelector('select[name="type"]').value;
            document.getElementById(`action_email_${id}`).style.display = type === 'email' ? 'block' : 'none';
            document.getElementById(`action_webhook_${id}`).style.display = type === 'webhook' ? 'block' : 'none';
        }
        
        EXISTING_CONDITIONS.forEach(c => addCondition(c));
        EXISTING_ACTIONS.forEach(a => addAction(a));
        
        const initialTaskId = document.getElementById('alertTask').value;
        if (initialTaskId) {
            loadTaskFields();
        }
        
        document.getElementById('fatigueMode').addEventListener('change', function() {
            document.getElementById('fatigueMaxGroup').style.display = this.value === 'window' ? 'block' : 'none';
        });
        
        document.getElementById('editAlertForm').addEventListener('submit', function(e) {
            e.preventDefault();
            
            const alertId = document.getElementById('alertId').value;
            const isNew = !alertId || alertId === '0';
            
            const formData = {
                name: document.getElementById('alertName').value,
                task_id: parseInt(document.getElementById('alertTask').value),
                enabled: document.getElementById('alertEnabled') ? document.getElementById('alertEnabled').checked : 1,
                fatigue_mode: document.getElementById('fatigueMode').value,
                fatigue_window: parseInt(document.getElementById('fatigueWindow').value),
                fatigue_max: parseInt(document.getElementById('fatigueMax').value),
                conditions: [],
                actions: []
            };
            
            document.querySelectorAll('#conditionsContainer .condition-row').forEach(row => {
                const data = {
                    field: row.querySelector('[name="field"]').value,
                    type: row.querySelector('[name="type"]').value,
                    operator: row.querySelector('[name="operator"]').value,
                    threshold: parseFloat(row.querySelector('[name="threshold"]').value) || 0,
                    pct_threshold: parseFloat(row.querySelector('[name="pct_threshold"]').value) || 0,
                    period: row.querySelector('[name="period"]') ? row.querySelector('[name="period"]').value : ''
                };
                if (data.field) formData.conditions.push(data);
            });
            
            document.querySelectorAll('#actionsContainer .action-row').forEach(row => {
                const type = row.querySelector('[name="type"]').value;
                const config = {};
                
                if (type === 'email') {
                    const recipients = row.querySelector('[name="recipients"]').value;
                    if (recipients) {
                        config.recipients = recipients.split('\n').filter(r => r.trim());
                        config.subject = row.querySelector('[name="subject"]').value;
                    }
                } else if (type === 'webhook') {
                    const url = row.querySelector('[name="url"]').value;
                    if (url) {
                        config.url = url;
                        config.method = row.querySelector('[name="method"]').value;
                        config.body = row.querySelector('[name="body"]').value;
                    }
                }
                
                formData.actions.push({ type: type, config: config });
            });
            
            if (formData.conditions.length === 0) {
                alert('At least one condition is required');
                return;
            }
            
            const url = isNew ? 'api/alerts.php' : `api/alerts.php?id=${alertId}`;
            const method = isNew ? 'POST' : 'PUT';
            
            fetch(url, {
                method: method,
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(formData)
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    parent.showDashboard();
                } else {
                    alert(data.error || 'Failed to save alert');
                }
            });
        });
    </script>
</body>
</html>
