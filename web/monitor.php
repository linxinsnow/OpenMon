#!/usr/bin/env php
<?php
/**
 * monitor.php - Background Service
 * Manages collector processes based on task status in database
 * 
 * Usage: php monitor.php
 * Run in background: nohup php monitor.php > /dev/null 2>&1 &
 */

if (!extension_loaded('pcntl')) {
    echo "Error: PHP pcntl extension is required.\n";
    exit(1);
}

require_once __DIR__ . '/config.php';

if (!isInstalled()) {
    echo "Error: Database not configured. Please run install.php\n";
    exit(1);
}

require_once __DIR__ . '/db.php';
require_once TEMPLATE_DIR . '/AlertEngine.php';

define('CHECK_INTERVAL', 5);
define('LOCK_FILE', LOG_DIR . '/.monitor.lock');
define('LOG_FILE', LOG_DIR . '/monitor.log');

function logMsg(string $msg): void {
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents(LOG_FILE, "[$timestamp] $msg\n", FILE_APPEND);
}

function getSetting(string $key): ?string {
    $db = getDb();
    $stmt = $db->prepare("SELECT value FROM settings WHERE `key` = ?");
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    return $row ? $row['value'] : null;
}

function setSetting(string $key, string $value): void {
    $db = getDb();
    $stmt = $db->prepare("INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?");
    $stmt->bind_param('sss', $key, $value, $value);
    $stmt->execute();
}

function isProcessRunning(?int $pid): bool {
    if ($pid === null || $pid <= 0) {
        return false;
    }
    $result = shell_exec("ps -p $pid -o pid=");
    $trimmed = trim($result ?? '');
    logMsg("isProcessRunning($pid): ps result='$trimmed', check=" . ($trimmed == (string)$pid ? 'true' : 'false'));
    return $trimmed == (string)$pid;
}

function killProcess(?int $pid): bool {
    if ($pid === null || $pid <= 0) {
        return false;
    }
    shell_exec("kill -15 $pid 2>/dev/null");
    usleep(500000);
    if (isProcessRunning($pid)) {
        shell_exec("kill -9 $pid 2>/dev/null");
    }
    return !isProcessRunning($pid);
}

function startCollector(int $taskId): ?int {
    $command = sprintf(
        'nohup php %s %d > %s 2>&1 & echo $!',
        escapeshellarg(APP_ROOT . '/collector.php'),
        $taskId,
        escapeshellarg(LOG_DIR . '/task_' . $taskId . '.log')
    );
    
    $output = shell_exec($command);
    $pid = intval(trim($output ?? ''));
    
    if ($pid > 0) {
        logMsg("Started collector for task $taskId with PID $pid");
        return $pid;
    }
    
    logMsg("Failed to start collector for task $taskId");
    return null;
}

function syncTasks(): void {
    try {
        $db = getDb();
        $result = $db->query("SELECT * FROM tasks WHERE 1");
        
        logMsg("=== Starting task sync check ===");
        
        while ($row = $result->fetch_assoc()) {
            $taskId = $row['id'];
            $desiredStatus = $row['status'];
            $dbPid = $row['pid'] ? intval($row['pid']) : null;
            
            $isRunning = isProcessRunning($dbPid);
            $actualStatus = $row['actual_status'] ?? 'stopped';
            
            // 恢复逻辑：如果进程实际在运行但 actual_status 是 stopped（意外情况）
            // 只更新 actual_status，不修改用户控制的 status
            if ($dbPid && $isRunning && $actualStatus === 'stopped') {
                $time = time();
                $stmt = $db->prepare("UPDATE tasks SET actual_status = 'running', updated_at = ? WHERE id = ?");
                $stmt->bind_param('ii', $time, $taskId);
                $stmt->execute();
                logMsg("[RECOVERY] Task $taskId: process $dbPid still running, restored actual_status to 'running'");
            }
            
            if ($dbPid && !$isRunning) {
                $stmt = $db->prepare("UPDATE tasks SET pid = NULL, actual_status = 'stopped', updated_at = ? WHERE id = ?");
                $stmt->bind_param('ii', $time, $taskId);
                $time = time();
                $stmt->execute();
                logMsg("Task $taskId: cleaned up stale pid=$dbPid");
                $dbPid = null;
            }
            
            logMsg("Task $taskId: desired_status=$desiredStatus, actual_status=$actualStatus, db_pid=$dbPid, is_running=" . ($isRunning ? 'true' : 'false'));
            
            $desiredRunning = ($desiredStatus === 'running' || $desiredStatus == 0);
            
            if ($desiredRunning && !$isRunning) {
                $lockFile = LOG_DIR . '/.task_' . $taskId . '.lock';
                if (file_exists($lockFile) && (time() - filemtime($lockFile)) < 10) {
                    logMsg("[ACTION START] Task $taskId: skipped, recently started (lock exists)");
                    continue;
                }
                touch($lockFile);
                
                logMsg("[ACTION START] Task $taskId: desired=running, actual=not running -> starting collector");
                $pid = startCollector($taskId);
                if ($pid) {
                    $stmt = $db->prepare("UPDATE tasks SET pid = ?, actual_status = 'running', updated_at = ? WHERE id = ?");
                    $stmt->bind_param('sii', $pid, $time, $taskId);
                    $time = time();
                    $stmt->execute();
                    logMsg("[ACTION START] Task $taskId: updated pid=$pid, actual_status=running");
                } else {
                    $stmt = $db->prepare("UPDATE tasks SET actual_status = 'stopped', updated_at = ? WHERE id = ?");
                    $stmt->bind_param('ii', $time, $taskId);
                    $time = time();
                    $stmt->execute();
                    logMsg("[ACTION START] Task $taskId: failed to start collector, actual_status=stopped");
                }
            } elseif (!$desiredRunning && $isRunning) {
                logMsg("[ACTION STOP] Task $taskId: desired=stopped, actual=running -> stopping process");
                $killed = killProcess($dbPid);
                if ($killed) {
                    $stmt = $db->prepare("UPDATE tasks SET pid = NULL, actual_status = 'stopped', updated_at = ? WHERE id = ?");
                    $stmt->bind_param('ii', $time, $taskId);
                    $time = time();
                    $stmt->execute();
                    logMsg("[ACTION STOP] Task $taskId: process killed, actual_status=stopped");
                } else {
                    logMsg("[ACTION STOP] Task $taskId: failed to kill process $dbPid");
                }
            } elseif ($desiredRunning && $isRunning) {
                logMsg("[STATUS CHECK] Task $taskId: desired=running, actual=running -> no action needed");
                $stmt = $db->prepare("UPDATE tasks SET actual_status = 'running', updated_at = ? WHERE id = ?");
                $stmt->bind_param('ii', $time, $taskId);
                $time = time();
                $stmt->execute();
            } elseif (!$desiredRunning && !$isRunning) {
                logMsg("[STATUS CHECK] Task $taskId: desired=stopped, actual=stopped -> no action needed");
                $stmt = $db->prepare("UPDATE tasks SET actual_status = 'stopped', updated_at = ? WHERE id = ?");
                $stmt->bind_param('ii', $time, $taskId);
                $time = time();
                $stmt->execute();
            }
        }
        
        logMsg("=== Task sync check completed ===");
    } catch (Exception $e) {
        logMsg("ERROR: " . $e->getMessage());
    }
}

function evaluateAlerts(): void {
    try {
        $db = getDb();
        $alertEngine = new AlertEngine();
        
        // Get all tasks with enabled alerts
        $result = $db->query("
            SELECT DISTINCT t.id, t.type, t.table_name 
            FROM tasks t 
            INNER JOIN alerts a ON t.id = a.task_id 
            WHERE a.enabled = 1
        ");
        
        if (!$result || $result->num_rows === 0) {
            return;
        }
        
        while ($task = $result->fetch_assoc()) {
            $taskId = $task['id'];
            $tableName = $task['table_name'];
            
            if (empty($tableName)) continue;
            
            // Get latest data from task table
            $dataRow = $db->query("SELECT * FROM `$tableName` ORDER BY ts DESC LIMIT 1")->fetch_assoc();
            if (!$dataRow) continue;
            
            // Remove metadata columns, keep only data fields
            unset($dataRow['id'], $dataRow['ts'], $dataRow['task_id']);
            
            // Evaluate alerts for this task
            $triggered = $alertEngine->evaluate($taskId, $dataRow);
            
            if (!empty($triggered)) {
                logMsg("[ALERT] Task $taskId: " . count($triggered) . " alert(s) triggered");
            }
            
            // Cache data for historical comparisons
            foreach ($triggered as $alertId) {
                $alertEngine->cacheData($alertId, $dataRow);
            }
        }
    } catch (Exception $e) {
        logMsg("ERROR in alert evaluation: " . $e->getMessage());
    }
}

echo "Monitor service started. Press Ctrl+C to stop.\n";
logMsg("Monitor service started");

$currentPid = getmypid();
setSetting('monitor_pid', (string)$currentPid);

$failureCount = 0;

if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, function() {
        logMsg("Received SIGTERM, shutting down...");
        exit(0);
    });
    
    pcntl_signal(SIGINT, function() {
        logMsg("Received SIGINT, shutting down...");
        exit(0);
    });
}

while (true) {
    if (!file_exists(LOCK_FILE)) {
        logMsg("Lock file removed, exiting...");
        break;
    }
    
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }
    
    try {
        syncTasks();
        evaluateAlerts();
        $failureCount = 0;
    } catch (Throwable $e) {
        $failureCount++;
        logMsg("FATAL ERROR in main loop: " . $e->getMessage());
        logMsg("Failure count: $failureCount");
        
        if ($failureCount >= 10) {
            logMsg("Too many failures, exiting...");
            break;
        }
    }
    
    sleep(CHECK_INTERVAL);
}

setSetting('monitor_pid', '');
logMsg("Monitor service stopped");