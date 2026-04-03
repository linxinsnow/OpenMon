<?php
require_once __DIR__ . '/BaseCollector.php';

class LlamaCppCollector extends BaseCollector {
    private string $defaultHost = 'http://127.0.0.1:8080';
    
    public function __construct(int $taskId, int $interval, array $config) {
        parent::__construct($taskId, $interval, $config);
    }
    
    public function getType(): string {
        return 'llamacpp';
    }
    
    public static function getDefaultInterval(): int {
        return 10;
    }
    
    public static function getHasDevice(): bool {
        return false;
    }
    
    public function getSchema(): array {
        return [
            'process_count' => 'INTEGER',
            'total_cpu' => 'REAL',
            'total_memory' => 'INTEGER',
            'model_loaded' => 'INTEGER',
            'tokens_predicted' => 'INTEGER',
            'tokens_eval' => 'INTEGER',
            'prompt_eval' => 'INTEGER',
            'eval_duration' => 'REAL',
            'queue_size' => 'INTEGER'
        ];
    }
    
    public function detectDevices(): array {
        $output = shell_exec('ps aux | grep llama | grep -v grep | grep -v lgpt');
        if (empty($output)) {
            return [];
        }
        
        $devices = ['default' => 'Default'];
        
        return $devices;
    }
    
    protected function collect(): ?array {
        $data = [
            'process_count' => 0,
            'total_cpu' => 0,
            'total_memory' => 0,
            'model_loaded' => 0,
            'tokens_predicted' => 0,
            'tokens_eval' => 0,
            'prompt_eval' => 0,
            'eval_duration' => 0,
            'queue_size' => 0
        ];
        
        $output = shell_exec('ps aux | grep -i llama | grep -v grep');
        if ($output) {
            $lines = explode("\n", trim($output));
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;
                
                $parts = preg_split('/\s+/', $line);
                if (count($parts) >= 11) {
                    $data['process_count']++;
                    $data['total_cpu'] += floatval($parts[2]);
                    $data['total_memory'] += intval($parts[5]);
                }
            }
        }
        
        $apiData = $this->getLlamaCppMetrics();
        if ($apiData) {
            $data = array_merge($data, $apiData);
        }
        
        return $data;
    }
    
    private function getLlamaCppMetrics(): array {
        $host = $this->config['host'] ?? $this->defaultHost;
        
        $urls = [
            $host . '/v1/model',
            $host . '/metrics',
            $host . '/embedding'
        ];
        
        foreach ($urls as $url) {
            $output = shell_exec('curl -s ' . escapeshellarg($url) . ' --max-time 2 2>/dev/null');
            if ($output) {
                break;
            }
        }
        
        if (empty($output)) {
            return [];
        }
        
        $result = [
            'model_loaded' => 0,
            'tokens_predicted' => 0,
            'tokens_eval' => 0,
            'prompt_eval' => 0,
            'eval_duration' => 0,
            'queue_size' => 0
        ];
        
        if (preg_match('/llama_eval_tokens_count(\d+)/', $output, $matches)) {
            $result['tokens_eval'] = intval($matches[1]);
        }
        
        if (preg_match('/llama_predict_tokens_count(\d+)/', $output, $matches)) {
            $result['tokens_predicted'] = intval($matches[1]);
        }
        
        if (preg_match('/llama_prompt_eval_count(\d+)/', $output, $matches)) {
            $result['prompt_eval'] = intval($matches[1]);
        }
        
        if (preg_match('/llama_eval_duration_ns(\d+)/', $output, $matches)) {
            $result['eval_duration'] = round(intval($matches[1]) / 1000000000, 3);
        }
        
        if (preg_match('/llama_tokens_in_queue(\d+)/', $output, $matches)) {
            $result['queue_size'] = intval($matches[1]);
        }
        
        if (strpos($output, 'model_loaded') !== false || strpos($output, '"id"') !== false) {
            $result['model_loaded'] = 1;
        }
        
        return $result;
    }
}
