<?php
require_once __DIR__ . '/BaseCollector.php';

class GpuCollector extends BaseCollector {
    private ?int $targetGpuId = null;
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
        $this->targetGpuId = $config['gpu_id'] ?? null;
    }
    
    public function getType(): string {
        return 'gpu';
    }
    
    public function getSchema(): array {
        return [
            'fan_speed' => 'REAL',
            'temperature' => 'REAL',
            'power' => 'REAL',
            'load' => 'REAL',
            'mem_percent' => 'REAL'
        ];
    }
    
    public function detectDevices(): array {
        $gpus = [];
        
        $output = shell_exec('rocm-smi --showproductname 2>&1');
        
        if ($output) {
            $lines = explode("\n", $output);
            $currentGpuId = null;
            $currentGpuName = null;
            
            foreach ($lines as $line) {
                if (preg_match('/GPU\[(\d+)\]\s*:\s*Card Series:\s*(.+)/i', $line, $matches)) {
                    $currentGpuId = intval($matches[1]);
                    $currentGpuName = trim($matches[2]);
                }
                
                if ($currentGpuId !== null && $currentGpuName !== null) {
                    $gpus[$currentGpuId] = "GPU{$currentGpuId} ({$currentGpuName})";
                    $currentGpuId = null;
                    $currentGpuName = null;
                }
            }
        }
        
        if (empty($gpus)) {
            for ($i = 0; $i < 8; $i++) {
                $testOutput = shell_exec("rocm-smi -d $i 2>&1");
                if ($testOutput && strpos($testOutput, 'not found') === false && strpos($testOutput, 'error') === false) {
                    $gpus[$i] = "GPU $i";
                }
            }
        }
        
        return $gpus;
    }
    
    protected function collect(): ?array {
        $output = shell_exec('rocm-smi -a --json 2>&1');
        
        if (!$output || trim($output) === '') {
            error_log("[GPU collect] No output from rocm-smi");
            return null;
        }
        
        $lines = explode("\n", $output);
        $json = '';
        foreach ($lines as $line) {
            if (strpos($line, 'WARNING') !== 0) {
                $json .= $line;
            }
        }
        
        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log("[GPU collect] JSON error: " . json_last_error_msg() . " | first 200 chars: " . substr($json, 0, 200));
            return null;
        }
        
        $cards = [];
        $keys = ['card0', 'card1', 'card2', 'card3', 'card4', 'card5', 'card6', 'card7'];
        
        foreach ($keys as $key) {
            if (!isset($data[$key])) continue;
            
            $card = $data[$key];
            $gpuId = intval(str_replace('card', '', $key));
            
            if ($this->targetGpuId !== null && $gpuId !== $this->targetGpuId) {
                continue;
            }
            
            $cards[] = [
                'gpu_id' => $gpuId,
                'gpu_name' => $card['Device Name'] ?? "GPU $gpuId",
                'fan_speed' => $this->parseValue($card['current_fan_speed (rpm)'] ?? null),
                'temperature' => $this->parseTemperature($card['temperature_edge (C)'] ?? $card['Temperature (Sensor edge) (C)'] ?? null),
                'power' => $this->parsePower($card['average_socket_power (W)'] ?? $card['Average Graphics Package Power (W)'] ?? null),
                'load' => $this->parsePercent($card['GPU use (%)'] ?? $card['average_gfx_activity (%)'] ?? null),
                'mem_used' => null,
                'mem_total' => null,
                'mem_percent' => $this->parsePercent($card['GPU Memory Allocated (VRAM%)'] ?? null)
            ];
        }
        
        if (empty($cards)) {
            error_log("[GPU collect] No cards found in data");
            return null;
        }
        
        error_log("[GPU collect] Cards found: " . count($cards));
        
        if ($this->targetGpuId !== null) {
            return $cards[0] ?? null;
        }
        
        $first = $cards[0];
        if (count($cards) > 1) {
            $first['fan_speed'] = $this->average(array_column($cards, 'fan_speed'));
            $first['temperature'] = $this->average(array_column($cards, 'temperature'));
            $first['power'] = $this->average(array_column($cards, 'power'));
            $first['load'] = $this->average(array_column($cards, 'load'));
            $first['mem_percent'] = $this->average(array_column($cards, 'mem_percent'));
            $first['gpu_name'] = 'All GPUs';
        }
        
        error_log("[GPU collect] Returning: " . json_encode($first));
        return $first;
    }
    
    private function parseValue($value): ?float {
        if ($value === null) return null;
        if (is_string($value)) {
            $value = str_replace(['%', 'rpm', ' '], '', trim($value));
        }
        $parsed = floatval($value);
        return $parsed >= 0 ? $parsed : null;
    }
    
    private function parseTemperature($value): ?float {
        if ($value === null) return null;
        if (is_string($value)) {
            $value = str_replace([' C', '°C'], '', trim($value));
        }
        $parsed = floatval($value);
        return $parsed > 0 ? $parsed : null;
    }
    
    private function parsePower($value): ?float {
        if ($value === null) return null;
        if (is_string($value)) {
            $value = str_replace(' W', '', trim($value));
        }
        $parsed = floatval($value);
        return $parsed >= 0 ? $parsed : null;
    }
    
    private function parsePercent($value): ?float {
        if ($value === null) return null;
        if (is_string($value)) {
            $value = str_replace('%', '', trim($value));
        }
        $parsed = floatval($value);
        return $parsed >= 0 ? $parsed : null;
    }
    
    private function average(array $values): ?float {
        $values = array_filter($values, fn($v) => $v !== null);
        if (empty($values)) return null;
        return round(array_sum($values) / count($values), 1);
    }
}
