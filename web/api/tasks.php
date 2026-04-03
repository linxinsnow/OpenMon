<?php
require_once __DIR__ . '/../config.php';

session_start([
    'cookie_path' => getCookiePath()
]);

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', LOG_DIR . '/php_error.log');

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

function isAdmin(): bool {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
}

$db = getDb();

$db->query("CREATE TABLE IF NOT EXISTS `settings` (
    `key` VARCHAR(50) PRIMARY KEY,
    `value` TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function getTaskDevices(string $type): array {
    require_once TEMPLATE_DIR . '/BaseCollector.php';
    
    $classMap = BaseCollector::discoverCollectors();
    
    if (!isset($classMap[$type])) {
        return [];
    }
    
    $collector = new $classMap[$type](0, 5, []);
    return $collector->detectDevices();
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($method) {
    case 'GET':
        if ($action === 'devices') {
            $type = $_GET['type'] ?? '';
            $devices = getTaskDevices($type);
            echo json_encode(['success' => true, 'devices' => $devices]);
            break;
        }
        
        if ($action === 'types') {
            require_once TEMPLATE_DIR . '/BaseCollector.php';
            $types = BaseCollector::getAvailableTypes();
            
            echo json_encode([
                'success' => true,
                'types' => $types
            ]);
            break;
        }
        
        if ($action === 'defaultInterval') {
            $type = $_GET['type'] ?? '';
            
            require_once TEMPLATE_DIR . '/BaseCollector.php';
            $interval = BaseCollector::getInterval($type);
            
            echo json_encode([
                'success' => true,
                'interval' => $interval
            ]);
            break;
        }
        
        if ($action === 'hasDevice') {
            $type = $_GET['type'] ?? '';
            
            require_once TEMPLATE_DIR . '/BaseCollector.php';
            $hasDevice = BaseCollector::hasDevice($type);
            
            echo json_encode([
                'success' => true,
                'hasDevice' => $hasDevice
            ]);
            break;
        }
        
        if ($action === 'collectorStatus') {
            $runningTasks = 0;
            $totalTasks = 0;
            $result = $db->query("SELECT status, actual_status FROM tasks");
            while ($row = $result->fetch_assoc()) {
                $totalTasks++;
                if ($row['actual_status'] === 'running') {
                    $runningTasks++;
                }
            }
            echo json_encode([
                'success' => true,
                'running' => $runningTasks,
                'total' => $totalTasks,
                'status' => $runningTasks > 0 ? 'running' : 'stopped'
            ]);
            break;
        }
        
        if ($action === 'monitorStatus') {
            $pid = 0;
            $isRunning = false;
            
            $result = $db->query("SELECT value FROM settings WHERE `key` = 'monitor_pid'");
            $row = $result->fetch_assoc();
            $savedPid = $row ? intval($row['value']) : 0;
            
            if ($savedPid > 0 && file_exists("/proc/$savedPid")) {
                $pid = $savedPid;
                $isRunning = true;
            } else {
                exec('pgrep -f php.*gpumon.*monitor 2>/dev/null', $output);
                if (!empty($output)) {
                    foreach ($output as $p) {
                        $p = intval(trim($p));
                        if ($p > 0 && file_exists("/proc/$p")) {
                            $pid = $p;
                            $isRunning = true;
                            $db->query("INSERT INTO settings (`key`, value) VALUES ('monitor_pid', '$pid') ON DUPLICATE KEY UPDATE value = '$pid'");
                            break;
                        }
                    }
                }
                
                if (!$isRunning) {
                    $db->query("UPDATE settings SET value = '' WHERE `key` = 'monitor_pid'");
                }
            }
            
            echo json_encode([
                'success' => true,
                'status' => $isRunning ? 'running' : 'stopped',
                'pid' => $pid
            ]);
            break;
        }
        
        if ($action === 'startMonitor') {
            requireAuth();
            
            chdir(APP_ROOT);
            $cmd = "php monitor.php >/dev/null &";
            exec($cmd);
            
            $lockFile = LOG_DIR . '/.monitor.lock';
            file_put_contents($lockFile, '');
            
            echo json_encode(['success' => true]);
            break;
        }
        
        if ($action === 'stopMonitor') {
            requireAuth();
            
            $lockFile = LOG_DIR . '/.monitor.lock';
            if (file_exists($lockFile)) {
                unlink($lockFile);
            }
            
            echo json_encode(['success' => true]);
            break;
        }
        
        if ($action === 'start') {
            requireAuth();
            
            $taskId = intval($_GET['id'] ?? 0);
            if ($taskId <= 0) {
                echo json_encode(['success' => false, 'error' => 'Invalid task ID']);
                break;
            }
            
            error_log("[API START] Request for task ID: $taskId");
            
            $stmt = $db->prepare("SELECT status, pid FROM tasks WHERE id = ?");
            $stmt->bind_param('i', $taskId);
            $stmt->execute();
            $result = $stmt->get_result();
            $task = $result->fetch_assoc();
            
            if (!$task) {
                echo json_encode(['success' => false, 'error' => 'Task not found']);
                break;
            }
            
            error_log("[API START] Task current status: " . $task['status'] . ", pid: " . $task['pid']);
            
            if ($task['pid'] && $task['pid'] > 0) {
                $checkPid = shell_exec("ps -p " . intval($task['pid']) . " -o pid=");
                if (trim($checkPid ?? '') == strval($task['pid'])) {
                    echo json_encode(['success' => false, 'error' => 'Task collector is already running']);
                    break;
                }
            }
            
            if ($task['status'] === 'running' || $task['status'] == 0) {
                echo json_encode(['success' => false, 'error' => 'Task already running']);
                break;
            }
            
            $time = time();
            $updateStmt = $db->prepare("UPDATE tasks SET status = 'running', updated_at = ? WHERE id = ?");
            $updateStmt->bind_param('ii', $time, $taskId);
            $updateStmt->execute();
            
            error_log("[API START] Task ID: $taskId, Status updated to: running");
            
            echo json_encode(['success' => true, 'message' => 'Task start requested']);
            break;
        }
        
        if ($action === 'stop') {
            requireAuth();
            
            $taskId = intval($_GET['id'] ?? 0);
            if ($taskId <= 0) {
                echo json_encode(['success' => false, 'error' => 'Invalid task ID']);
                break;
            }
            
            $stmt = $db->prepare("SELECT status FROM tasks WHERE id = ?");
            $stmt->bind_param('i', $taskId);
            $stmt->execute();
            $result = $stmt->get_result();
            $task = $result->fetch_assoc();
            
            if (!$task) {
                echo json_encode(['success' => false, 'error' => 'Task not found']);
                break;
            }
            
            if ($task['status'] === 'stopped' || $task['status'] == 1) {
                echo json_encode(['success' => false, 'error' => 'Task already stopped']);
                break;
            }
            
            $time = time();
            $updateStmt = $db->prepare("UPDATE tasks SET status = 'stopped', updated_at = ? WHERE id = ?");
            $updateStmt->bind_param('ii', $time, $taskId);
            $updateStmt->execute();
            
            error_log("[TASK STOP] Task ID: $taskId, Status updated to: stopped");
            
            echo json_encode(['success' => true, 'message' => 'Task stop requested']);
            break;
        }
        
        $tasks = [];
        $result = $db->query("SELECT * FROM tasks ORDER BY created_at DESC");
        while ($row = $result->fetch_assoc()) {
            $row['config'] = json_decode($row['config'] ?? '{}', true);
            $row['is_running'] = ($row['actual_status'] ?? 'stopped') === 'running';
            $tasks[] = $row;
        }
        echo json_encode(['success' => true, 'tasks' => $tasks]);
        break;
    
    case 'POST':
        requireAuth();
        
        $input = json_decode(file_get_contents('php://input'), true);
        
        $name = trim($input['name'] ?? '');
        $type = trim($input['type'] ?? '');
        $interval = isset($input['interval']) ? intval($input['interval']) : null;
        $config = $input['config'] ?? [];
        
        if (empty($name) || empty($type)) {
            echo json_encode(['success' => false, 'error' => 'Name and type are required']);
            break;
        }
        
        require_once TEMPLATE_DIR . '/BaseCollector.php';
        
        $validTypes = array_keys(BaseCollector::discoverCollectors());
        
        if (!in_array($type, $validTypes)) {
            echo json_encode(['success' => false, 'error' => 'Invalid type']);
            break;
        }
        
        if ($interval === null) {
            $interval = BaseCollector::getInterval($type);
        } else {
            if ($interval < 1) $interval = 1;
            if ($interval > 3600) $interval = 3600;
        }
        
        $collectorClass = BaseCollector::getCollectorClass($type);
        $collector = new $collectorClass(0, 5, $config);
        $schema = $collector->getSchema();
        
        $stmt = $db->prepare("
            INSERT INTO tasks (name, type, config, `interval`, status, actual_status, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'stopped', 'stopped', ?, ?, ?)
        ");
        $stmt->bind_param('sssiiii', $name, $type, $configJson, $interval, $createdBy, $createdAt, $updatedAt);
        
        $configJson = json_encode($config);
        $createdBy = $_SESSION['user_id'];
        $createdAt = time();
        $updatedAt = time();
        
        $stmt->execute();
        
        $taskId = $db->lastInsertId();
        
        $tableName = "task_data_$taskId";
        $columns = ['id INT AUTO_INCREMENT PRIMARY KEY', 'ts DOUBLE NOT NULL'];
        foreach ($schema as $field => $mysqlType) {
            $columns[] = "`$field` DOUBLE";
        }
        
        $createTableSql = "CREATE TABLE IF NOT EXISTS `$tableName` (" . implode(', ', $columns) . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $db->query($createTableSql);
        
        $updateStmt = $db->prepare("UPDATE tasks SET table_name = ? WHERE id = ?");
        $updateStmt->bind_param('si', $tableName, $taskId);
        $updateStmt->execute();
        
        echo json_encode(['success' => true, 'task_id' => $taskId]);
        break;
        
    case 'PUT':
        requireAuth();
        
        $taskId = intval($_GET['id'] ?? 0);
        if ($taskId <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid task ID']);
            break;
        }
        
        $input = json_decode(file_get_contents('php://input'), true);
        
        $name = trim($input['name'] ?? '');
        $interval = intval($input['interval'] ?? 5);
        $config = $input['config'] ?? [];
        
        if (!empty($name)) {
            $stmt = $db->prepare("UPDATE tasks SET name = ?, `interval` = ?, config = ?, updated_at = ? WHERE id = ?");
            $stmt->bind_param('sssii', $name, $interval, $configJson, $updatedAt, $taskId);
        } else {
            $stmt = $db->prepare("UPDATE tasks SET `interval` = ?, config = ?, updated_at = ? WHERE id = ?");
            $stmt->bind_param('siii', $interval, $configJson, $updatedAt, $taskId);
        }
        $configJson = json_encode($config);
        $updatedAt = time();
        $stmt->execute();
        
        echo json_encode(['success' => true]);
        break;
        
    case 'DELETE':
        requireAuth();
        
        $taskId = intval($_GET['id'] ?? 0);
        if ($taskId <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid task ID']);
            break;
        }
        
        $stmt = $db->prepare("SELECT pid, table_name FROM tasks WHERE id = ?");
        $stmt->bind_param('i', $taskId);
        $stmt->execute();
        $result = $stmt->get_result();
        $task = $result->fetch_assoc();
        
        if (!$task) {
            echo json_encode(['success' => false, 'error' => 'Task not found']);
            break;
        }
        
        if ($task['pid']) {
            shell_exec("kill -15 " . intval($task['pid']) . " 2>/dev/null");
        }
        
        if ($task['table_name']) {
            $db->query("DROP TABLE IF EXISTS `{$task['table_name']}`");
        }
        
        $stmt = $db->prepare("DELETE FROM tasks WHERE id = ?");
        $stmt->bind_param('i', $taskId);
        $stmt->execute();
        
        echo json_encode(['success' => true]);
        break;
        
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Bad Request']);
}
