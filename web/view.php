<?php
require_once __DIR__ . '/config.php';

session_start([
    'cookie_path' => getCookiePath()
]);

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$taskId = intval($_GET['id'] ?? 0);

require_once __DIR__ . '/db.php';
require_once TEMPLATE_DIR . '/BaseCollector.php';

$task = null;
$schema = null;
$classMap = BaseCollector::discoverCollectors();

if ($taskId > 0) {
    $db = getDb();
    $stmt = $db->prepare("SELECT * FROM tasks WHERE id = ?");
    $stmt->bind_param('i', $taskId);
    $stmt->execute();
    $result = $stmt->get_result();
    $task = $result->fetch_assoc();
    
    if ($task && isset($classMap[$task['type']])) {
        
        if (isset($classMap[$task['type']])) {
            $collector = new $classMap[$task['type']](0, 5, []);
            $rawSchema = $collector->getSchema();
            
            $metadata = [
                'gpu' => [
                    'fan_speed' => ['name' => 'Fan Speed', 'unit' => 'RPM'],
                    'temperature' => ['name' => 'Temperature', 'unit' => '°C'],
                    'power' => ['name' => 'Power', 'unit' => 'W'],
                    'load' => ['name' => 'Load', 'unit' => '%'],
                    'mem_percent' => ['name' => 'Memory', 'unit' => '%']
                ],
                'phpfpm' => [
                    'process_count' => ['name' => 'Process Count', 'unit' => ''],
                    'total_cpu' => ['name' => 'Total CPU', 'unit' => '%'],
                    'total_memory' => ['name' => 'Total Memory', 'unit' => 'MB'],
                    'idle_processes' => ['name' => 'Idle Processes', 'unit' => ''],
                    'active_processes' => ['name' => 'Active Processes', 'unit' => ''],
                    'max_children_reached' => ['name' => 'Max Children Reached', 'unit' => '']
                ],
                'nginx' => [
                    'process_count' => ['name' => 'Process Count', 'unit' => ''],
                    'total_cpu' => ['name' => 'Total CPU', 'unit' => '%'],
                    'total_memory' => ['name' => 'Total Memory', 'unit' => 'MB'],
                    'total_threads' => ['name' => 'Total Threads', 'unit' => ''],
                    'qps' => ['name' => 'QPS', 'unit' => '/s'],
                    'connections_accepted' => ['name' => 'Connections Accepted', 'unit' => ''],
                    'connections_handled' => ['name' => 'Connections Handled', 'unit' => ''],
                    'requests_total' => ['name' => 'Total Requests', 'unit' => ''],
                    'reading' => ['name' => 'Reading', 'unit' => ''],
                    'writing' => ['name' => 'Writing', 'unit' => ''],
                    'waiting' => ['name' => 'Waiting', 'unit' => '']
                ],
                'emby' => [
                    'process_count' => ['name' => 'Process Count', 'unit' => ''],
                    'total_cpu' => ['name' => 'Total CPU', 'unit' => '%'],
                    'total_memory' => ['name' => 'Total Memory', 'unit' => 'MB'],
                    'process_cpu' => ['name' => 'Emby CPU', 'unit' => '%'],
                    'process_memory' => ['name' => 'Emby Memory', 'unit' => 'MB'],
                    'uptime' => ['name' => 'Uptime', 'unit' => 's']
                ],
                'llamacpp' => [
                    'process_count' => ['name' => 'Process Count', 'unit' => ''],
                    'total_cpu' => ['name' => 'Total CPU', 'unit' => '%'],
                    'total_memory' => ['name' => 'Total Memory', 'unit' => 'MB'],
                    'model_loaded' => ['name' => 'Model Loaded', 'unit' => ''],
                    'tokens_predicted' => ['name' => 'Tokens Predicted', 'unit' => ''],
                    'tokens_eval' => ['name' => 'Tokens Eval', 'unit' => ''],
                    'prompt_eval' => ['name' => 'Prompt Eval', 'unit' => ''],
                    'eval_duration' => ['name' => 'Eval Duration', 'unit' => 's'],
                    'queue_size' => ['name' => 'Queue Size', 'unit' => '']
                ],
                'mariadbd' => [
                    'process_count' => ['name' => 'Process Count', 'unit' => ''],
                    'total_cpu' => ['name' => 'Total CPU', 'unit' => '%'],
                    'total_memory' => ['name' => 'Total Memory', 'unit' => 'MB'],
                    'threads_connected' => ['name' => 'Threads Connected', 'unit' => ''],
                    'threads_running' => ['name' => 'Threads Running', 'unit' => ''],
                    'threads_cached' => ['name' => 'Threads Cached', 'unit' => ''],
                    'queries_per_sec' => ['name' => 'Queries/sec', 'unit' => ''],
                    'connections' => ['name' => 'Total Connections', 'unit' => ''],
                    'max_used_connections' => ['name' => 'Max Used Connections', 'unit' => ''],
                    'key_cache_hit_ratio' => ['name' => 'Key Cache Hit Ratio', 'unit' => '%'],
                    'bytes_received_per_sec' => ['name' => 'RX/sec', 'unit' => 'KB/s'],
                    'bytes_sent_per_sec' => ['name' => 'TX/sec', 'unit' => 'KB/s']
                ],
                'docker' => [
                    'total_containers' => ['name' => 'Total Containers', 'unit' => ''],
                    'running_containers' => ['name' => 'Running', 'unit' => ''],
                    'paused_containers' => ['name' => 'Paused', 'unit' => ''],
                    'stopped_containers' => ['name' => 'Stopped', 'unit' => ''],
                    'total_cpu' => ['name' => 'Total CPU', 'unit' => '%'],
                    'total_memory' => ['name' => 'Total Memory', 'unit' => 'MB'],
                    'total_memory_limit' => ['name' => 'Memory Limit', 'unit' => 'MB'],
                    'memory_usage_percent' => ['name' => 'Memory Usage', 'unit' => '%'],
                    'total_networks' => ['name' => 'Networks', 'unit' => ''],
                    'total_volumes' => ['name' => 'Volumes', 'unit' => '']
                ],
                'cpu' => [
                    'user' => ['name' => 'User', 'unit' => '%'],
                    'system' => ['name' => 'System', 'unit' => '%'],
                    'idle' => ['name' => 'Idle', 'unit' => '%'],
                    'iowait' => ['name' => 'I/O Wait', 'unit' => '%'],
                    'steal' => ['name' => 'Steal', 'unit' => '%'],
                    'temp_tctl' => ['name' => 'Temperature (Tctl)', 'unit' => '°C'],
                    'temp_tdie' => ['name' => 'Temperature (Tdie)', 'unit' => '°C'],
                    'load_avg_1' => ['name' => 'Load Avg (1m)', 'unit' => ''],
                    'load_avg_5' => ['name' => 'Load Avg (5m)', 'unit' => ''],
                    'load_avg_15' => ['name' => 'Load Avg (15m)', 'unit' => '']
                ],
                'memory' => [
                    'total' => ['name' => 'Total', 'unit' => 'MB'],
                    'used' => ['name' => 'Used', 'unit' => 'MB'],
                    'free' => ['name' => 'Free', 'unit' => 'MB'],
                    'available' => ['name' => 'Available', 'unit' => 'MB'],
                    'percent' => ['name' => 'Usage', 'unit' => '%'],
                    'swap_total' => ['name' => 'Swap Total', 'unit' => 'MB'],
                    'swap_used' => ['name' => 'Swap Used', 'unit' => 'MB'],
                    'swap_free' => ['name' => 'Swap Free', 'unit' => 'MB']
                ],
                'disk' => [
                    'read_bytes_per_sec' => ['name' => 'Read', 'unit' => 'MB/s'],
                    'write_bytes_per_sec' => ['name' => 'Write', 'unit' => 'MB/s'],
                    'read_iops' => ['name' => 'Read IOPS', 'unit' => ''],
                    'write_iops' => ['name' => 'Write IOPS', 'unit' => ''],
                    'utilization' => ['name' => 'Utilization', 'unit' => '%']
                ],
                'network' => [
                    'rx_bytes_per_sec' => ['name' => 'RX Speed', 'unit' => 'MB/s'],
                    'tx_bytes_per_sec' => ['name' => 'TX Speed', 'unit' => 'MB/s'],
                    'rx_packets_per_sec' => ['name' => 'RX Packets', 'unit' => '/s'],
                    'tx_packets_per_sec' => ['name' => 'TX Packets', 'unit' => '/s'],
                    'rx_errors' => ['name' => 'RX Errors', 'unit' => ''],
                    'tx_errors' => ['name' => 'TX Errors', 'unit' => ''],
                    'tcp_established' => ['name' => 'TCP Established', 'unit' => ''],
                    'tcp_timewait' => ['name' => 'TCP Timewait', 'unit' => ''],
                    'tcp_closewait' => ['name' => 'TCP Closewait', 'unit' => ''],
                    'tcp_synsent' => ['name' => 'TCP SynSent', 'unit' => ''],
                    'tcp_synrecv' => ['name' => 'TCP SynRecv', 'unit' => ''],
                    'tcp_listen' => ['name' => 'TCP Listen', 'unit' => ''],
                    'tcp_connections' => ['name' => 'TCP Connections', 'unit' => ''],
                    'tcp_in_segs' => ['name' => 'TCP In Segs', 'unit' => ''],
                    'tcp_out_segs' => ['name' => 'TCP Out Segs', 'unit' => ''],
                    'tcp_retrans' => ['name' => 'TCP Retrans', 'unit' => '']
                ]
            ];
            
            $schema = [];
            foreach ($rawSchema as $field => $dbType) {
                if (isset($metadata[$task['type']][$field])) {
                    $schema[$field] = array_merge(['type' => $dbType], $metadata[$task['type']][$field]);
                }
            }
        }
    }
}

function getDeviceLabel(string $type, array $config): string {
    switch ($type) {
        case 'gpu':
            return isset($config['gpu_id']) ? "GPU {$config['gpu_id']}" : 'All GPUs';
        case 'cpu':
            return isset($config['cpu_id']) ? "CPU {$config['cpu_id']}" : 'All CPUs';
        case 'disk':
            return $config['device'] ?? 'All Disks';
        case 'network':
            return $config['interface'] ?? 'All Interfaces';
        default:
            return 'All';
    }
}

$deviceLabel = $task ? getDeviceLabel($task['type'], json_decode($task['config'] ?? '{}', true)) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $task ? htmlspecialchars($task['name']) : 'Task Not Found' ?></title>
    <link rel="stylesheet" href="css/style.css">
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <style>
        body { margin: 0; padding: 0; }
        .task-detail-page { padding: 20px; }
        .content-header { margin-bottom: 20px; }
    </style>
</head>
<body>
    <div class="task-detail-page">
        <?php if ($task): ?>
            <div class="content-header">
                <h2 id="pageTitle"><?= htmlspecialchars($task['name']) ?></h2>
                <div class="task-meta">
                    <span class="task-type-badge"><?= strtoupper($task['type']) ?></span>
                    <span class="task-device"><?= htmlspecialchars($deviceLabel) ?></span>
                    <span class="task-interval"><?= intval($task['interval']) ?>s</span>
                </div>
            </div>
            
            <div class="controls">
                <div class="control-group">
                    <label>Time Range:</label>
                    <select id="dateSelect" onchange="onDateRangeChange()">
                        <option value="1h" selected>Last 1 Hour</option>
                        <option value="12h">Last 12 Hours</option>
                        <option value="today">Today</option>
                        <option value="yesterday">Yesterday</option>
                        <option value="7d">Last 7 Days</option>
                        <option value="14d">Last 14 Days</option>
                    </select>
                </div>
            </div>
            
            <div class="stats-grid" id="statsGrid"></div>
            <div class="charts-grid" id="chartsGrid"></div>
            
            <?php if ($task && $task['type'] === 'phpfpm'): ?>
            <div class="error-log-section" id="errorLogSection" style="margin-top: 20px;">
                <h3 style="margin-bottom: 15px; color: #2c3e50;">Recent PHP-FPM Errors</h3>
                <div class="error-log-list" id="errorLogList">
                    <div class="loading">Loading errors...</div>
                </div>
            </div>
            <?php endif; ?>
            
            <div class="loading-data" id="loadingData">Loading data...</div>
        <?php else: ?>
            <div class="error-message">
                <p>Task not found</p>
            </div>
        <?php endif; ?>
    </div>
    
    <?php if ($task): ?>
    <script>
        var CURRENT_TASK_ID = <?= $taskId ?>;
        var CURRENT_TASK_TYPE = '<?= $task['type'] ?>';
        var CURRENT_TASK_SCHEMA = <?= json_encode($schema) ?>;
    </script>
    <?php endif; ?>
    
    <script src="js/app.js"></script>
    
    <script>
        if (typeof CURRENT_TASK_ID !== 'undefined' && CURRENT_TASK_ID > 0) {
            window.isTaskPage = true;
            $(document).ready(function() {
                initTaskPage();
            });
        }
    </script>
</body>
</html>
