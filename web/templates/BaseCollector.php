<?php
/**
 * BaseCollector - Abstract base class for all collectors
 */

require_once __DIR__ . '/../config.php';

abstract class BaseCollector {
    protected int $taskId;
    protected int $interval;
    protected array $config;
    protected $db;
    protected bool $running = true;
    protected ?string $tableName = null;
    
    public function __construct(int $taskId, int $interval, array $config) {
        $this->taskId = $taskId;
        $this->interval = $interval;
        $this->config = $config;
    }
    
    abstract public function getType(): string;
    
    abstract public function getSchema(): array;
    
    abstract public function detectDevices(): array;
    
    abstract protected function collect(): ?array;
    
    public static function getDefaultInterval(): int {
        return 5;
    }
    
    public static function getInterval(string $type): int {
        $classMap = self::discoverCollectors();
        
        if (!isset($classMap[$type])) {
            return 5;
        }
        
        $className = $classMap[$type];
        return $className::getDefaultInterval();
    }
    
    public static function hasDevice(string $type): bool {
        $classMap = self::discoverCollectors();
        
        if (!isset($classMap[$type])) {
            return false;
        }
        
        $className = $classMap[$type];
        return $className::getHasDevice();
    }
    
    public static function getHasDevice(): bool {
        return true;
    }
    
    public function getTableName(): string {
        return $this->tableName ?? 'data';
    }
    
    protected function initDatabase(): void {
        require_once __DIR__ . '/../db.php';
        
        $db = getDb();
        
        $stmt = $db->prepare("SELECT table_name FROM tasks WHERE id = ?");
        $stmt->bind_param('i', $this->taskId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        
        if ($row && $row['table_name']) {
            $this->tableName = $row['table_name'];
            $this->db = $db;
        } else {
            throw new Exception("Task {$this->taskId} has no data table configured");
        }
    }
    
    public function start(): void {
        $this->initDatabase();
        $this->registerSignalHandlers();
        
        $lastHeartbeat = time();
        
        while ($this->running) {
            $data = $this->collect();
            
            if ($data !== null) {
                $this->saveData($data);
            }
            
            $now = time();
            
            if ($now - $lastHeartbeat >= 60) {
                $this->updateHeartbeat();
                $lastHeartbeat = $now;
            }
            
            sleep($this->interval);
        }
    }
    
    protected function registerSignalHandlers(): void {
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, [$this, 'handleSignal']);
            pcntl_signal(SIGINT, [$this, 'handleSignal']);
            pcntl_async_signals(true);
        }
    }
    
    public function handleSignal(int $signal): void {
        $this->running = false;
    }
    
    protected function saveData(array $data): void {
        $ts = microtime(true);
        
        $columns = ['ts'];
        $placeholders = ['?'];
        $values = [$ts];
        $types = ['d'];
        
        foreach ($this->getSchema() as $field => $type) {
            if (isset($data[$field])) {
                $columns[] = "`$field`";
                $placeholders[] = '?';
                $values[] = $data[$field];
                $types[] = 'd';
            }
        }
        
        $sql = sprintf(
            "INSERT INTO %s (%s) VALUES (%s)",
            $this->tableName,
            implode(', ', $columns),
            implode(', ', $placeholders)
        );
        
        $stmt = $this->db->prepare($sql);
        
        $ref = [];
        foreach ($values as $i => $v) {
            $ref[$i] = &$values[$i];
        }
        
        call_user_func_array([$stmt, 'bind_param'], array_merge([implode('', $types)], $ref));
        
        $stmt->execute();
    }
    
    protected function updateHeartbeat(): void {
        require_once __DIR__ . '/../db.php';
        $db = getDb();
        
        $stmt = $db->prepare("UPDATE tasks SET updated_at = ? WHERE id = ?");
        $stmt->bind_param('ii', $time, $taskId);
        $time = time();
        $taskId = $this->taskId;
        $stmt->execute();
    }
    
    protected function checkDateChange(): bool {
        static $lastDate = null;
        $currentDate = date('Y-m-d');
        
        if ($lastDate !== null && $lastDate !== $currentDate) {
            $lastDate = $currentDate;
            return true;
        }
        
        $lastDate = $currentDate;
        return false;
    }
    
    public static function getCollectorClass(string $type): ?string {
        $collectors = self::discoverCollectors();
        return $collectors[$type] ?? null;
    }
    
    public static function discoverCollectors(): array {
        static $cache = null;
        
        if ($cache !== null) {
            return $cache;
        }
        
        $cache = [];
        $templateDir = defined('TEMPLATE_DIR') ? TEMPLATE_DIR : __DIR__;
        
        if (!is_dir($templateDir)) {
            return $cache;
        }
        
        $files = glob($templateDir . '/*Collector.php');
        
        foreach ($files as $file) {
            $filename = basename($file, '.php');
            
            if ($filename === 'BaseCollector') {
                continue;
            }
            
            require_once $file;
            
            if (class_exists($filename)) {
                $instance = new $filename(0, 5, []);
                if (method_exists($instance, 'getType')) {
                    $collectorType = $instance->getType();
                    $cache[$collectorType] = $filename;
                }
            }
        }
        
        return $cache;
    }
    
    public static function getAvailableTypes(): array {
        $collectors = self::discoverCollectors();
        
        $systemTypes = ['gpu', 'cpu', 'memory', 'disk', 'network'];
        $result = [
            'system' => [],
            'app' => []
        ];
        
        $typeNames = [
            'gpu' => 'GPU',
            'cpu' => 'CPU',
            'memory' => 'Memory',
            'disk' => 'Disk',
            'network' => 'Network',
            'phpfpm' => 'PHP-FPM',
            'docker' => 'Docker'
        ];
        
        foreach ($collectors as $type => $class) {
            $name = $typeNames[$type] ?? ucfirst($type);
            
            if (in_array($type, $systemTypes)) {
                $result['system'][$type] = $name;
            } else {
                $result['app'][$type] = $name;
            }
        }
        
        return $result;
    }
    
    public static function getAllSchema(): array {
        $collectors = self::discoverCollectors();
        $schemas = [];
        
        foreach ($collectors as $type => $class) {
            $instance = new $class(0, 5, []);
            $schemas[$type] = $instance->getSchema();
        }
        
        return $schemas;
    }
}