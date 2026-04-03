<?php
require_once __DIR__ . '/../config.php';

session_start([
    'cookie_path' => getCookiePath()
]);
header('Content-Type: application/json');
error_reporting(E_ALL);
ini_set('display_errors', 0);

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

require_once __DIR__ . '/../db.php';

$taskId = isset($_GET['task_id']) ? intval($_GET['task_id']) : 0;
$dateRange = $_GET['date'] ?? '1h';
$aggregate = $_GET['aggregate'] ?? '';

if ($taskId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid task ID']);
    exit;
}

$db = getDb();
$stmt = $db->prepare("SELECT * FROM tasks WHERE id = ?");
$stmt->bind_param('i', $taskId);
$stmt->execute();
$result = $stmt->get_result();
$task = $result->fetch_assoc();

if (!$task) {
    echo json_encode(['success' => false, 'error' => 'Task not found']);
    exit;
}

if (empty($task['table_name'])) {
    echo json_encode([
        'success' => true,
        'task' => [
            'id' => $task['id'],
            'name' => $task['name'],
            'type' => $task['type']
        ],
        'schema' => getTaskSchema($task['type']),
        'data' => [],
        'stats' => []
    ]);
    exit;
}

$config = json_decode($task['config'] ?? '{}', true);
$schema = getTaskSchema($task['type']);

if (!$schema) {
    echo json_encode(['success' => false, 'error' => 'Unknown task type']);
    exit;
}

migrateTableSchema($task['type'], $task['table_name'], $schema);

$fields = array_keys($schema);
$data = [];
$stats = [];

foreach ($fields as $field) {
    $data[$field] = [
        'labels' => [],
        'values' => []
    ];
    $stats[$field] = [
        'avg' => null,
        'min' => null,
        'max' => null
    ];
}

$timeFilter = getTimeFilter($dateRange);
$tableName = $task['table_name'];

$allValues = [];
foreach ($fields as $field) {
    $allValues[$field] = [];
}

$quotedFields = array_map(fn($f) => "`$f`", $fields);
$sql = "SELECT ts, " . implode(', ', $quotedFields) . " FROM `$tableName`";
if ($timeFilter) {
    $sql .= " WHERE ts >= ?";
    $params = [$timeFilter];
    $types = 'd';
} else {
    $params = [];
    $types = '';
}

$sql .= " ORDER BY ts ASC";

if (!empty($params)) {
    $stmt = $db->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
} else {
    $result = $db->query($sql);
}

while ($row = $result->fetch_assoc()) {
    $ts = floatval($row['ts']);
    foreach ($fields as $field) {
        $value = $row[$field] !== null ? floatval($row[$field]) : null;
        $allValues[$field][] = [
            'ts' => $ts,
            'value' => $value
        ];
    }
}

foreach ($fields as $field) {
    if (!empty($allValues[$field])) {
        usort($allValues[$field], fn($a, $b) => $a['ts'] - $b['ts']);
        
        $aggregated = aggregateData($allValues[$field], $aggregate, $dateRange);
        
        $values = array_column($aggregated, 'value');
        $timestamps = array_column($aggregated, 'ts');
        
        $data[$field]['labels'] = $timestamps;
        $data[$field]['values'] = $values;
        
        $nonNullValues = array_filter($values, fn($v) => $v !== null);
        if (!empty($nonNullValues)) {
            $stats[$field]['avg'] = round(array_sum($nonNullValues) / count($nonNullValues), 2);
            $stats[$field]['min'] = round(min($nonNullValues), 2);
            $stats[$field]['max'] = round(max($nonNullValues), 2);
        }
    }
}

echo json_encode([
    'success' => true,
    'task' => [
        'id' => $task['id'],
        'name' => $task['name'],
        'type' => $task['type']
    ],
    'schema' => $schema,
    'data' => $data,
    'stats' => $stats
]);

function migrateTableSchema(string $type, string $tableName, array $schema): void {
    global $db;
    
    $result = $db->query("DESCRIBE `$tableName`");
    $existingColumns = [];
    while ($row = $result->fetch_assoc()) {
        $existingColumns[] = $row['Field'];
    }
    
    foreach ($schema as $field => $mysqlType) {
        if (!in_array($field, $existingColumns)) {
            $colType = strtolower($mysqlType) === 'integer' ? 'INT' : 'DOUBLE';
            $db->query("ALTER TABLE `$tableName` ADD COLUMN `$field` $colType");
        }
    }
}

function getTaskSchema(string $type): ?array {
    require_once TEMPLATE_DIR . '/BaseCollector.php';
    
    $classMap = BaseCollector::discoverCollectors();
    
    if (!isset($classMap[$type])) {
        return null;
    }
    
    $collector = new $classMap[$type](0, 5, []);
    return $collector->getSchema();
}

function getTimeFilter(string $dateRange): ?float {
    $now = time();
    
    switch ($dateRange) {
        case '1h':
            return $now - 3600;
        case '12h':
            return $now - 43200;
        case 'today':
            return strtotime('today');
        case 'yesterday':
            return strtotime('yesterday');
        case '7d':
            return strtotime('-7 days');
        case '14d':
            return strtotime('-14 days');
        default:
            return null;
    }
}

function aggregateData(array $data, string $aggregate, string $dateRange): array {
    if (empty($data)) return [];
    
    if ($aggregate === 'hourly') {
        return aggregateHourly($data);
    } elseif ($aggregate === 'daily') {
        return aggregateDaily($data);
    }
    return $data;
}

function aggregateHourly(array $data): array {
    $hours = [];
    
    foreach ($data as $point) {
        $hourKey = date('Y-m-d H', $point['ts']);
        if (!isset($hours[$hourKey])) {
            $hours[$hourKey] = ['ts' => strtotime($hourKey), 'values' => [], 'count' => 0];
        }
        if ($point['value'] !== null) {
            $hours[$hourKey]['values'][] = $point['value'];
            $hours[$hourKey]['count']++;
        }
    }
    
    $result = [];
    foreach ($hours as $hourKey => $hour) {
        $result[] = [
            'ts' => $hour['ts'],
            'value' => $hour['count'] > 0 ? array_sum($hour['values']) / $hour['count'] : null
        ];
    }
    
    usort($result, fn($a, $b) => $a['ts'] - $b['ts']);
    return $result;
}

function aggregateDaily(array $data): array {
    $days = [];
    
    foreach ($data as $point) {
        $dayKey = date('Y-m-d', $point['ts']);
        if (!isset($days[$dayKey])) {
            $days[$dayKey] = ['ts' => strtotime($dayKey), 'values' => [], 'count' => 0];
        }
        if ($point['value'] !== null) {
            $days[$dayKey]['values'][] = $point['value'];
            $days[$dayKey]['count']++;
        }
    }
    
    $result = [];
    foreach ($days as $dayKey => $day) {
        $result[] = [
            'ts' => $day['ts'],
            'value' => $day['count'] > 0 ? array_sum($day['values']) / $day['count'] : null
        ];
    }
    
    usort($result, fn($a, $b) => $a['ts'] - $b['ts']);
    return $result;
}