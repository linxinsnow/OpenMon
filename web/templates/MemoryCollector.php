<?php
require_once __DIR__ . '/BaseCollector.php';

class MemoryCollector extends BaseCollector {
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
    }
    
    public function getType(): string {
        return 'memory';
    }
    
    public static function getHasDevice(): bool {
        return false;
    }
    
    public function getSchema(): array {
        return [
            'total' => 'REAL',
            'used' => 'REAL',
            'free' => 'REAL',
            'available' => 'REAL',
            'buffers' => 'REAL',
            'cached' => 'REAL',
            'swap_total' => 'REAL',
            'swap_used' => 'REAL',
            'swap_free' => 'REAL',
            'percent' => 'REAL'
        ];
    }
    
    public function detectDevices(): array {
        return [];
    }
    
    protected function collect(): ?array {
        $memInfo = $this->getMemInfo();
        
        if ($memInfo === null) {
            return null;
        }
        
        $total = $memInfo['MemTotal'] ?? 0;
        $free = $memInfo['MemFree'] ?? 0;
        $buffers = $memInfo['Buffers'] ?? 0;
        $cached = $memInfo['Cached'] ?? 0;
        $available = $memInfo['MemAvailable'] ?? ($free + $buffers + $cached);
        
        $used = $total - $free - $buffers - $cached;
        $percent = $total > 0 ? round(($used / $total) * 100, 1) : 0;
        
        $swapTotal = $memInfo['SwapTotal'] ?? 0;
        $swapFree = $memInfo['SwapFree'] ?? 0;
        $swapUsed = $swapTotal - $swapFree;
        
        return [
            'total' => round($total / 1024, 1),
            'used' => round($used / 1024, 1),
            'free' => round($free / 1024, 1),
            'available' => round($available / 1024, 1),
            'buffers' => round($buffers / 1024, 1),
            'cached' => round($cached / 1024, 1),
            'swap_total' => round($swapTotal / 1024, 1),
            'swap_used' => round($swapUsed / 1024, 1),
            'swap_free' => round($swapFree / 1024, 1),
            'percent' => $percent
        ];
    }
    
    private function getMemInfo(): ?array {
        $content = @file_get_contents('/proc/meminfo');
        if (!$content) return null;
        
        $info = [];
        $lines = explode("\n", $content);
        
        foreach ($lines as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $matches)) {
                $info[$matches[1]] = intval($matches[2]);
            }
        }
        
        return $info;
    }
}
