#!/usr/bin/env php
<?php
/**
 * collector.php - Collector Process Entry Point
 * Usage: php collector.php <task_id>
 * 
 * This script is called by the web interface to start a collection task.
 * It loads the appropriate collector class based on the task configuration
 * and starts the collection loop.
 */

require_once __DIR__ . '/config.php';

if (!isInstalled()) {
    echo "Error: Database not configured. Please run install.php\n";
    exit(1);
}

if ($argc < 2) {
    echo "Usage: php collector.php <task_id>\n";
    exit(1);
}

$taskId = intval($argv[1]);

require_once __DIR__ . '/db.php';
require_once TEMPLATE_DIR . '/BaseCollector.php';

$task = loadTask($taskId);

if ($task === null) {
    echo "Error: Task $taskId not found.\n";
    exit(1);
}

$collectorClass = BaseCollector::getCollectorClass($task['type']);

if ($collectorClass === null) {
    echo "Error: Unknown collector type '{$task['type']}'.\n";
    exit(1);
}

$config = json_decode($task['config'] ?? '{}', true);
$interval = intval($task['interval']) ?: 5;

updateTaskStatus($taskId, 'running', getmypid());

$collector = new $collectorClass($taskId, $interval, $config);

echo "Starting collector for task $taskId (type: {$task['type']}, interval: {$interval}s)\n";

try {
    $collector->start();
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
    updateTaskStatus($taskId, 'stopped', null);
    exit(1);
}

updateTaskStatus($taskId, 'stopped', null);
echo "Collector for task $taskId stopped.\n";

function loadTask(int $taskId): ?array {
    $db = getDb();
    $stmt = $db->prepare("SELECT * FROM tasks WHERE id = ?");
    $stmt->bind_param('i', $taskId);
    $stmt->execute();
    $result = $stmt->get_result();
    $task = $result->fetch_assoc();
    return $task ?: null;
}

function updateTaskStatus(int $taskId, string $actualStatus, ?int $pid): void {
    $db = getDb();
    $time = time();
    
    if ($pid === null) {
        $stmt = $db->prepare("UPDATE tasks SET actual_status = ?, pid = NULL, updated_at = ? WHERE id = ?");
        $stmt->bind_param('sii', $actualStatus, $time, $taskId);
    } else {
        $stmt = $db->prepare("UPDATE tasks SET actual_status = ?, pid = ?, updated_at = ? WHERE id = ?");
        $stmt->bind_param('siii', $actualStatus, $pid, $time, $taskId);
    }
    $stmt->execute();
}