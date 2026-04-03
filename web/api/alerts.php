<?php
require_once __DIR__ . '/../config.php';

session_start([
    'cookie_path' => getCookiePath()
]);

header('Content-Type: application/json');

require_once __DIR__ . '/../db.php';

function requireAuth(): array {
    if (!isset($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
        exit;
    }
    return [
        'user_id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'role' => $_SESSION['role']
    ];
}

$db = getDb();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($method) {
    case 'GET':
        if ($action === 'list') {
            $result = $db->query("
                SELECT a.*, t.name as task_name 
                FROM alerts a 
                LEFT JOIN tasks t ON a.task_id = t.id 
                ORDER BY a.created_at DESC
            ");
            $alerts = [];
            while ($row = $result->fetch_assoc()) {
                $alerts[] = $row;
            }
            echo json_encode(['success' => true, 'alerts' => $alerts]);
            break;
        }
        
        if ($action === 'stats') {
            $result = $db->query("SELECT COUNT(*) as total, SUM(enabled) as enabled FROM alerts");
            $row = $result->fetch_assoc();
            echo json_encode([
                'success' => true,
                'total' => intval($row['total']),
                'enabled' => intval($row['enabled'] ?? 0)
            ]);
            break;
        }
        
        if ($action === 'schema') {
            $taskId = intval($_GET['task_id'] ?? 0);
            if ($taskId <= 0) {
                echo json_encode(['success' => false, 'error' => 'Invalid task ID']);
                break;
            }
            
            $stmt = $db->prepare("SELECT type FROM tasks WHERE id = ?");
            $stmt->bind_param('i', $taskId);
            $stmt->execute();
            $result = $stmt->get_result();
            $task = $result->fetch_assoc();
            
            if (!$task) {
                echo json_encode(['success' => false, 'error' => 'Task not found']);
                break;
            }
            
            require_once TEMPLATE_DIR . '/BaseCollector.php';
            $classMap = BaseCollector::discoverCollectors();
            
            if (!isset($classMap[$task['type']])) {
                echo json_encode(['success' => false, 'error' => 'Unknown task type']);
                break;
            }
            
            $collector = new $classMap[$task['type']](0, 5, []);
            $rawSchema = $collector->getSchema();
            
            $metadata = [
                'total_containers' => ['name' => 'Total Containers', 'unit' => ''],
                'running_containers' => ['name' => 'Running', 'unit' => ''],
                'paused_containers' => ['name' => 'Paused', 'unit' => ''],
                'stopped_containers' => ['name' => 'Stopped', 'unit' => ''],
                'total_cpu' => ['name' => 'Total CPU', 'unit' => '%'],
                'total_memory' => ['name' => 'Total Memory', 'unit' => 'MB'],
                'total_memory_limit' => ['name' => 'Memory Limit', 'unit' => 'MB'],
                'memory_usage_percent' => ['name' => 'Memory Usage', 'unit' => '%'],
                'total_networks' => ['name' => 'Networks', 'unit' => ''],
                'total_volumes' => ['name' => 'Volumes', 'unit' => ''],
                'process_count' => ['name' => 'Process Count', 'unit' => ''],
                'threads_connected' => ['name' => 'Threads Connected', 'unit' => ''],
                'threads_running' => ['name' => 'Threads Running', 'unit' => ''],
                'queries_per_sec' => ['name' => 'Queries/sec', 'unit' => ''],
                'connections' => ['name' => 'Connections', 'unit' => ''],
                'temperature' => ['name' => 'Temperature', 'unit' => '°C'],
                'load' => ['name' => 'Load', 'unit' => '%'],
                'mem_percent' => ['name' => 'Memory %', 'unit' => '%'],
                'user' => ['name' => 'User CPU', 'unit' => '%'],
                'system' => ['name' => 'System CPU', 'unit' => '%'],
                'idle' => ['name' => 'Idle', 'unit' => '%'],
                'temp_tctl' => ['name' => 'Temperature (Tctl)', 'unit' => '°C'],
                'temp_tdie' => ['name' => 'Temperature (Tdie)', 'unit' => '°C'],
                'used' => ['name' => 'Used', 'unit' => 'MB'],
                'percent' => ['name' => 'Usage', 'unit' => '%'],
                'read_bytes_per_sec' => ['name' => 'Read Speed', 'unit' => 'MB/s'],
                'write_bytes_per_sec' => ['name' => 'Write Speed', 'unit' => 'MB/s'],
                'utilization' => ['name' => 'Utilization', 'unit' => '%'],
                'rx_bytes_per_sec' => ['name' => 'RX Speed', 'unit' => 'MB/s'],
                'tx_bytes_per_sec' => ['name' => 'TX Speed', 'unit' => 'MB/s']
            ];
            
            $schema = [];
            foreach ($rawSchema as $field => $dbType) {
                if (isset($metadata[$field])) {
                    $schema[$field] = $metadata[$field];
                } else {
                    $schema[$field] = ['name' => $field, 'unit' => ''];
                }
            }
            
            echo json_encode(['success' => true, 'schema' => $schema]);
            break;
        }
        
        if ($action === 'currentData') {
            $taskId = intval($_GET['task_id'] ?? 0);
            if ($taskId <= 0) {
                echo json_encode(['success' => false, 'error' => 'Invalid task ID']);
                break;
            }
            
            $stmt = $db->prepare("SELECT type, table_name FROM tasks WHERE id = ?");
            $stmt->bind_param('i', $taskId);
            $stmt->execute();
            $result = $stmt->get_result();
            $task = $result->fetch_assoc();
            
            if (!$task || empty($task['table_name'])) {
                echo json_encode(['success' => false, 'error' => 'Task not found or no data']);
                break;
            }
            
            $tableName = $task['table_name'];
            $row = $db->query("SELECT * FROM `$tableName` ORDER BY ts DESC LIMIT 1")->fetch_assoc();
            
            if (!$row) {
                echo json_encode(['success' => true, 'data' => []]);
                break;
            }
            
            unset($row['id'], $row['ts'], $row['task_id']);
            echo json_encode(['success' => true, 'data' => $row]);
            break;
        }
        
        if ($action === 'detail') {
            $alertId = intval($_GET['id'] ?? 0);
            if ($alertId <= 0) {
                echo json_encode(['success' => false, 'error' => 'Invalid alert ID']);
                break;
            }
            
            $stmt = $db->prepare("SELECT * FROM alerts WHERE id = ?");
            $stmt->bind_param('i', $alertId);
            $stmt->execute();
            $result = $stmt->get_result();
            $alert = $result->fetch_assoc();
            
            if (!$alert) {
                echo json_encode(['success' => false, 'error' => 'Alert not found']);
                break;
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
            
            $alert['conditions'] = $conditions;
            $alert['actions'] = $actions;
            
            echo json_encode(['success' => true, 'alert' => $alert]);
            break;
        }
        
        if ($action === 'logs') {
            $alertId = intval($_GET['id'] ?? 0);
            $limit = intval($_GET['limit'] ?? 50);
            $since = intval($_GET['since'] ?? 0);
            
            $sql = "SELECT * FROM alert_logs WHERE alert_id = ?";
            $params = [$alertId];
            $types = 'i';
            
            if ($since > 0) {
                $sql .= " AND triggered_at >= ?";
                $params[] = $since;
                $types .= 'i';
            }
            
            $sql .= " ORDER BY triggered_at DESC LIMIT ?";
            $params[] = $limit;
            $types .= 'i';
            
            $stmt = $db->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            $logs = [];
            while ($row = $result->fetch_assoc()) {
                $logs[] = $row;
            }
            
            echo json_encode(['success' => true, 'logs' => $logs]);
            break;
        }
        
        echo json_encode(['success' => false, 'error' => 'Unknown action']);
        break;
    
    case 'POST':
        $user = requireAuth();
        
        $input = json_decode(file_get_contents('php://input'), true);
        
        $name = trim($input['name'] ?? '');
        $taskId = intval($input['task_id'] ?? 0);
        $fatigueMode = $input['fatigue_mode'] ?? 'window';
        $fatigueWindow = intval($input['fatigue_window'] ?? 300);
        $fatigueMax = intval($input['fatigue_max'] ?? 5);
        $conditions = $input['conditions'] ?? [];
        $actions = $input['actions'] ?? [];
        
        if (empty($name) || $taskId <= 0) {
            echo json_encode(['success' => false, 'error' => 'Name and task are required']);
            break;
        }
        
        if (empty($conditions)) {
            echo json_encode(['success' => false, 'error' => 'At least one condition is required']);
            break;
        }
        
        $stmt = $db->prepare("SELECT id FROM tasks WHERE id = ?");
        $stmt->bind_param('i', $taskId);
        $stmt->execute();
        $result = $stmt->get_result();
        if (!$result->fetch_assoc()) {
            echo json_encode(['success' => false, 'error' => 'Task not found']);
            break;
        }
        
        $time = time();
        $stmt = $db->prepare("
            INSERT INTO alerts (name, task_id, fatigue_mode, fatigue_window, fatigue_max, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param('sisiiiii', $name, $taskId, $fatigueMode, $fatigueWindow, $fatigueMax, $user['user_id'], $time, $time);
        $stmt->execute();
        
        $alertId = $db->lastInsertId();
        
        $stmt = $db->prepare("
            INSERT INTO alert_conditions (alert_id, field, condition_type, operator, threshold, pct_threshold, period)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        
        foreach ($conditions as $condition) {
            $field = $condition['field'] ?? '';
            $type = $condition['type'] ?? 'absolute';
            $operator = $condition['operator'] ?? '>';
            $threshold = floatval($condition['threshold'] ?? 0);
            $pctThreshold = floatval($condition['pct_threshold'] ?? 0);
            $period = $condition['period'] ?? 'hour';
            
            if (empty($field)) continue;
            
            $stmt->bind_param('isssdss', $alertId, $field, $type, $operator, $threshold, $pctThreshold, $period);
            $stmt->execute();
        }
        
        $stmt = $db->prepare("
            INSERT INTO alert_actions (alert_id, action_type, config)
            VALUES (?, ?, ?)
        ");
        
        foreach ($actions as $action) {
            $actionType = $action['type'] ?? '';
            $config = json_encode($action['config'] ?? []);
            
            if (empty($actionType)) continue;
            
            $stmt->bind_param('iss', $alertId, $actionType, $config);
            $stmt->execute();
        }
        
        echo json_encode(['success' => true, 'alert_id' => $alertId]);
        break;
    
    case 'PUT':
        $user = requireAuth();
        
        if ($action === 'toggle') {
            $alertId = intval($_GET['id'] ?? 0);
            if ($alertId <= 0) {
                echo json_encode(['success' => false, 'error' => 'Invalid alert ID']);
                break;
            }
            
            $stmt = $db->prepare("SELECT enabled FROM alerts WHERE id = ?");
            $stmt->bind_param('i', $alertId);
            $stmt->execute();
            $result = $stmt->get_result();
            $alert = $result->fetch_assoc();
            
            if (!$alert) {
                echo json_encode(['success' => false, 'error' => 'Alert not found']);
                break;
            }
            
            $enabledParam = $_GET['enabled'] ?? null;
            if ($enabledParam !== null) {
                $newEnabled = intval($enabledParam) ? 1 : 0;
            } else {
                $newEnabled = $alert['enabled'] ? 0 : 1;
            }
            
            $time = time();
            $stmt = $db->prepare("UPDATE alerts SET enabled = ?, updated_at = ? WHERE id = ?");
            $stmt->bind_param('iii', $newEnabled, $time, $alertId);
            $stmt->execute();
            
            echo json_encode(['success' => true, 'enabled' => (bool)$newEnabled]);
            break;
        }
        
        $alertId = intval($_GET['id'] ?? 0);
        if ($alertId <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid alert ID']);
            break;
        }
        
        $input = json_decode(file_get_contents('php://input'), true);
        
        $name = trim($input['name'] ?? '');
        $taskId = intval($input['task_id'] ?? 0);
        $fatigueMode = $input['fatigue_mode'] ?? 'window';
        $fatigueWindow = intval($input['fatigue_window'] ?? 300);
        $fatigueMax = intval($input['fatigue_max'] ?? 5);
        $conditions = $input['conditions'] ?? [];
        $actions = $input['actions'] ?? [];
        
        if (empty($name)) {
            echo json_encode(['success' => false, 'error' => 'Name is required']);
            break;
        }
        
        $time = time();
        $stmt = $db->prepare("
            UPDATE alerts SET name = ?, task_id = ?, fatigue_mode = ?, fatigue_window = ?, fatigue_max = ?, updated_at = ?
            WHERE id = ?
        ");
        $stmt->bind_param('sisiiii', $name, $taskId, $fatigueMode, $fatigueWindow, $fatigueMax, $time, $alertId);
        $stmt->execute();
        
        if (!empty($conditions)) {
            $stmt = $db->prepare("DELETE FROM alert_conditions WHERE alert_id = ?");
            $stmt->bind_param('i', $alertId);
            $stmt->execute();
            
            $stmt = $db->prepare("
                INSERT INTO alert_conditions (alert_id, field, condition_type, operator, threshold, pct_threshold, period)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            
            foreach ($conditions as $condition) {
                $field = $condition['field'] ?? '';
                $type = $condition['type'] ?? 'absolute';
                $operator = $condition['operator'] ?? '>';
                $threshold = floatval($condition['threshold'] ?? 0);
                $pctThreshold = floatval($condition['pct_threshold'] ?? 0);
                $period = $condition['period'] ?? 'hour';
                
                if (empty($field)) continue;
                
                $stmt->bind_param('isssdss', $alertId, $field, $type, $operator, $threshold, $pctThreshold, $period);
                $stmt->execute();
            }
        }
        
        if (!empty($actions)) {
            $stmt = $db->prepare("DELETE FROM alert_actions WHERE alert_id = ?");
            $stmt->bind_param('i', $alertId);
            $stmt->execute();
            
            $stmt = $db->prepare("
                INSERT INTO alert_actions (alert_id, action_type, config)
                VALUES (?, ?, ?)
            ");
            
            foreach ($actions as $action) {
                $actionType = $action['type'] ?? '';
                $config = json_encode($action['config'] ?? []);
                
                if (empty($actionType)) continue;
                
                $stmt->bind_param('iss', $alertId, $actionType, $config);
                $stmt->execute();
            }
        }
        
        echo json_encode(['success' => true]);
        break;
    
    case 'DELETE':
        $user = requireAuth();
        
        $alertId = intval($_GET['id'] ?? 0);
        if ($alertId <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid alert ID']);
            break;
        }
        
        $stmt = $db->prepare("SELECT id FROM alerts WHERE id = ?");
        $stmt->bind_param('i', $alertId);
        $stmt->execute();
        $result = $stmt->get_result();
        if (!$result->fetch_assoc()) {
            echo json_encode(['success' => false, 'error' => 'Alert not found']);
            break;
        }
        
        $stmt = $db->prepare("DELETE FROM alert_logs WHERE alert_id = ?");
        $stmt->bind_param('i', $alertId);
        $stmt->execute();
        
        $stmt = $db->prepare("DELETE FROM alert_actions WHERE alert_id = ?");
        $stmt->bind_param('i', $alertId);
        $stmt->execute();
        
        $stmt = $db->prepare("DELETE FROM alert_conditions WHERE alert_id = ?");
        $stmt->bind_param('i', $alertId);
        $stmt->execute();
        
        $stmt = $db->prepare("DELETE FROM alerts WHERE id = ?");
        $stmt->bind_param('i', $alertId);
        $stmt->execute();
        
        echo json_encode(['success' => true]);
        break;
    
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Bad Request']);
}
