<?php
require_once __DIR__ . '/BaseCollector.php';

class CpuCollector extends BaseCollector {
    private array $prevStats = [];
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
    }
    
    public function getType(): string {
        return 'cpu';
    }
    
    public function getSchema(): array {
        return [
            'user' => 'REAL',
            'system' => 'REAL',
            'idle' => 'REAL',
            'iowait' => 'REAL',
            'steal' => 'REAL',
            'temp_tctl' => 'REAL',
            'temp_tdie' => 'REAL',
            'load_avg_1' => 'REAL',
            'load_avg_5' => 'REAL',
            'load_avg_15' => 'REAL'
        ];
    }
    
    public function detectDevices(): array {
        $cpus = [];
        
        $cpuInfo = file_get_contents('/proc/cpuinfo');
        if ($cpuInfo) {
            preg_match('/model name\s*:\s*(.+)/', $cpuInfo, $modelMatch);
            $cpuModel = trim($modelMatch[1] ?? 'CPU');
            $cpus[''] = $cpuModel;
        }
        
        return $cpus;
    }
    
    protected function collect(): ?array {
        $cpuStats = $this->getCpuStats();
        $loadAvg = $this->getLoadAverage();
        $temperatures = $this->getCpuTemperature();
        
        if ($cpuStats === null) {
            return null;
        }
        
        $currentTotal = array_sum($cpuStats);
        $idle = $cpuStats['idle'] + ($cpuStats['iowait'] ?? 0);
        
        if (isset($this->prevStats['total']) && $this->prevStats['total'] > 0) {
            $totalDiff = $currentTotal - $this->prevStats['total'];
            $idleDiff = $idle - $this->prevStats['idle'];
            
            if ($totalDiff > 0) {
                $cpuPercent = 100 * (1 - $idleDiff / $totalDiff);
                
                $userPercent = 100 * ($cpuStats['user'] - $this->prevStats['user']) / $totalDiff;
                $systemPercent = 100 * ($cpuStats['system'] - $this->prevStats['system']) / $totalDiff;
                $iowaitPercent = 100 * (($cpuStats['iowait'] ?? 0) - $this->prevStats['iowait']) / $totalDiff;
                $stealPercent = 100 * (($cpuStats['steal'] ?? 0) - $this->prevStats['steal']) / $totalDiff;
                
                $this->prevStats = [
                    'user' => $cpuStats['user'],
                    'system' => $cpuStats['system'],
                    'idle' => $idle,
                    'iowait' => $cpuStats['iowait'] ?? 0,
                    'steal' => $cpuStats['steal'] ?? 0,
                    'total' => $currentTotal
                ];
                
                return [
                    'user' => round($userPercent, 1),
                    'system' => round($systemPercent, 1),
                    'idle' => round(100 - $cpuPercent, 1),
                    'iowait' => round($iowaitPercent, 1),
                    'steal' => round($stealPercent, 1),
                    'temp_tctl' => $temperatures['tctl'] ?? null,
                    'temp_tdie' => $temperatures['tdie'] ?? null,
                    'load_avg_1' => $loadAvg[0] ?? null,
                    'load_avg_5' => $loadAvg[1] ?? null,
                    'load_avg_15' => $loadAvg[2] ?? null
                ];
            }
        }
        
        $this->prevStats = [
            'user' => $cpuStats['user'],
            'system' => $cpuStats['system'],
            'idle' => $idle,
            'iowait' => $cpuStats['iowait'] ?? 0,
            'steal' => $cpuStats['steal'] ?? 0,
            'total' => $currentTotal
        ];
        
        return null;
    }
    
    private function getCpuStats(): ?array {
        $content = file_get_contents('/proc/stat');
        if (!$content) return null;
        
        $lines = explode("\n", $content);
        
        foreach ($lines as $line) {
            if (preg_match('/^cpu\s+(.+)$/', $line, $matches)) {
                $fields = preg_split('/\s+/', trim($matches[1]));
                
                return [
                    'user' => floatval($fields[0] ?? 0),
                    'nice' => floatval($fields[1] ?? 0),
                    'system' => floatval($fields[2] ?? 0),
                    'idle' => floatval($fields[3] ?? 0),
                    'iowait' => floatval($fields[4] ?? 0),
                    'irq' => floatval($fields[5] ?? 0),
                    'softirq' => floatval($fields[6] ?? 0),
                    'steal' => floatval($fields[7] ?? 0)
                ];
            }
        }
        
        return null;
    }
    
    private function getLoadAverage(): array {
        $content = file_get_contents('/proc/loadavg');
        if (!$content) return [null, null, null];
        
        $parts = preg_split('/\s+/', trim($content));
        
        return [
            isset($parts[0]) ? floatval($parts[0]) : null,
            isset($parts[1]) ? floatval($parts[1]) : null,
            isset($parts[2]) ? floatval($parts[2]) : null
        ];
    }
    
    private function getCpuTemperature(): array {
        $result = ['tctl' => null, 'tdie' => null];
        
        $output = shell_exec('sensors 2>&1');
        
        if (!$output) {
            return $result;
        }
        
        if (preg_match('/Tctl:\s*\+?([\d.]+).C/', $output, $matches)) {
            $result['tctl'] = floatval($matches[1]);
        }
        
        if (preg_match('/Tdie:\s*\+?([\d.]+).C/', $output, $matches)) {
            $result['tdie'] = floatval($matches[1]);
        }
        
        return $result;
    }
}
