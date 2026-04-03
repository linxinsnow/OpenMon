<?php
/**
 * AlertEngine - Core alert evaluation and triggering logic
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../db.php';
require_once APP_ROOT . '/AlertAction.php';

class AlertEngine {
    private $db;
    
    public function __construct() {
        $this->db = getDb();
    }
    
    public function evaluate(int $taskId, array $data): array {
        $stmt = $this->db->prepare("
            SELECT a.*, t.type as task_type 
            FROM alerts a 
            JOIN tasks t ON a.task_id = t.id 
            WHERE a.task_id = ? AND a.enabled = 1
        ");
        $stmt->bind_param('i', $taskId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $triggered = [];
        
        while ($alert = $result->fetch_assoc()) {
            $conditions = $this->getConditions($alert['id']);
            $matched = $this->evaluateConditions($alert['id'], $conditions, $data);
            
            if ($matched) {
                $isSuppressed = $this->checkFatigue($alert['id'], $alert['fatigue_mode'], $alert['fatigue_window'], $alert['fatigue_max'] ?? 0);
                
                if ($isSuppressed) {
                    $this->updateSuppressedLog($alert['id'], $data, $matched);
                } else {
                    $this->logTrigger($alert['id'], $data, $matched);
                    $this->executeActions($alert['id'], $data, $matched);
                }
                
                $triggered[] = $alert['id'];
            }
        }
        
        return $triggered;
    }
    
    private function getConditions(int $alertId): array {
        $stmt = $this->db->prepare("SELECT * FROM alert_conditions WHERE alert_id = ?");
        $stmt->bind_param('i', $alertId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $conditions = [];
        while ($row = $result->fetch_assoc()) {
            $conditions[] = $row;
        }
        return $conditions;
    }
    
    private function evaluateConditions(int $alertId, array $conditions, array $data): ?array {
        if (empty($conditions)) {
            return null;
        }
        
        foreach ($conditions as $condition) {
            $field = $condition['field'];
            $type = $condition['condition_type'];
            $operator = $condition['operator'];
            $threshold = floatval($condition['threshold'] ?? 0);
            $pctThreshold = floatval($condition['pct_threshold'] ?? 0);
            $period = $condition['period'] ?? 'hour';
            
            if (!isset($data[$field])) {
                continue;
            }
            
            $currentValue = floatval($data[$field]);
            
            switch ($type) {
                case 'absolute':
                    if ($this->compare($currentValue, $operator, $threshold)) {
                        return [
                            'condition_id' => $condition['id'],
                            'field' => $field,
                            'type' => 'absolute',
                            'current_value' => $currentValue,
                            'threshold' => $threshold,
                            'operator' => $operator
                        ];
                    }
                    break;
                    
                case 'yoy':
                    $compareValue = $this->getHistoricalValue($alertId, $field, $period);
                    if ($compareValue !== null && $compareValue != 0) {
                        $changePct = (($currentValue - $compareValue) / abs($compareValue)) * 100;
                        if ($this->compare($changePct, '>', $pctThreshold)) {
                            return [
                                'condition_id' => $condition['id'],
                                'field' => $field,
                                'type' => 'yoy',
                                'period' => $period,
                                'current_value' => $currentValue,
                                'historical_value' => $compareValue,
                                'change_pct' => round($changePct, 2),
                                'deviation_pct' => $pctThreshold
                            ];
                        }
                    }
                    break;
                    
                case 'mom':
                    $compareValue = $this->getPreviousValue($alertId, $field, $period);
                    if ($compareValue !== null && $compareValue != 0) {
                        $changePct = (($currentValue - $compareValue) / abs($compareValue)) * 100;
                        if ($this->compare($changePct, '>', $pctThreshold)) {
                            return [
                                'condition_id' => $condition['id'],
                                'field' => $field,
                                'type' => 'mom',
                                'period' => $period,
                                'current_value' => $currentValue,
                                'previous_value' => $compareValue,
                                'change_pct' => round($changePct, 2),
                                'deviation_pct' => $pctThreshold
                            ];
                        }
                    }
                    break;
            }
        }
        
        return null;
    }
    
    private function compare(float $value, string $operator, float $threshold): bool {
        switch ($operator) {
            case '>': return $value > $threshold;
            case '<': return $value < $threshold;
            case '>=': return $value >= $threshold;
            case '<=': return $value <= $threshold;
            case '==': return abs($value - $threshold) < 0.0001;
            case '!=': return abs($value - $threshold) >= 0.0001;
            default: return false;
        }
    }
    
    private function getPreviousValue(int $alertId, string $field, string $period): ?float {
        $periodMinutes = $this->getPeriodMinutes($period);
        $targetTs = time() - ($periodMinutes * 60);
        $window = max($periodMinutes * 30, 60);
        
        $stmt = $this->db->prepare("
            SELECT value FROM alert_data_cache 
            WHERE alert_id = ? AND field = ? AND ts BETWEEN ? AND ?
            ORDER BY ABS(ts - ?) ASC LIMIT 1
        ");
        $tsStart = $targetTs - $window;
        $tsEnd = $targetTs + $window;
        $stmt->bind_param('isddd', $alertId, $field, $tsStart, $tsEnd, $targetTs);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        return $row ? floatval($row['value']) : null;
    }
    
    private function getHistoricalValue(int $alertId, string $field, string $period): ?float {
        $periodMinutes = $this->getPeriodMinutes($period);
        $targetTs = time() - ($periodMinutes * 60);
        $window = max($periodMinutes * 30, 60);
        
        $stmt = $this->db->prepare("
            SELECT value FROM alert_data_cache 
            WHERE alert_id = ? AND field = ? AND ts BETWEEN ? AND ?
            ORDER BY ABS(ts - ?) ASC LIMIT 1
        ");
        $tsStart = $targetTs - $window;
        $tsEnd = $targetTs + $window;
        $stmt->bind_param('isddd', $alertId, $field, $tsStart, $tsEnd, $targetTs);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        return $row ? floatval($row['value']) : null;
    }
    
    private function getPeriodMinutes(string $period): int {
        switch ($period) {
            case 'minute': return 1;
            case 'hour': return 60;
            case 'day': return 1440;
            default: return 60;
        }
    }
    
    public function cacheData(int $alertId, array $data): void {
        $ts = time();
        foreach ($data as $field => $value) {
            if (!is_numeric($value)) continue;
            
            $stmt = $this->db->prepare("
                INSERT INTO alert_data_cache (alert_id, field, value, ts) 
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE value = VALUES(value), ts = VALUES(ts)
            ");
            $val = floatval($value);
            $stmt->bind_param('isdd', $alertId, $field, $val, $ts);
            $stmt->execute();
        }
    }
    
    private function checkFatigue(int $alertId, string $mode, int $window, int $maxCount): bool {
        if ($mode === 'cooldown') {
            $stmt = $this->db->prepare("
                SELECT COUNT(*) as cnt FROM alert_logs 
                WHERE alert_id = ? AND triggered_at > ? AND suppressed = 0
            ");
            $sinceTs = time() - $window;
            $stmt->bind_param('ii', $alertId, $sinceTs);
            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result->fetch_assoc();
            return intval($row['cnt']) > 0;
        }
        
        $stmt = $this->db->prepare("
            SELECT COUNT(*) as cnt FROM alert_logs 
            WHERE alert_id = ? AND triggered_at > ? AND suppressed = 0
        ");
        $sinceTs = time() - $window;
        $stmt->bind_param('ii', $alertId, $sinceTs);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        return intval($row['cnt']) >= $maxCount;
    }
    
    private function updateSuppressedLog(int $alertId, array $data, array $matched): void {
        $stmt = $this->db->prepare("
            SELECT id, suppress_count FROM alert_logs 
            WHERE alert_id = ? AND suppressed = 1 AND condition_matched = ?
            ORDER BY triggered_at DESC LIMIT 1
        ");
        $matchedJson = json_encode($matched);
        $stmt->bind_param('is', $alertId, $matchedJson);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        
        if ($row) {
            $stmt = $this->db->prepare("
                UPDATE alert_logs 
                SET suppress_count = suppress_count + 1, 
                    triggered_at = ?, 
                    data_snapshot = ?
                WHERE id = ?
            ");
            $ts = time();
            $dataJson = json_encode($data);
            $stmt->bind_param('isi', $ts, $dataJson, $row['id']);
            $stmt->execute();
        } else {
            $stmt = $this->db->prepare("
                INSERT INTO alert_logs (alert_id, triggered_at, data_snapshot, condition_matched, suppressed, suppress_count)
                VALUES (?, ?, ?, ?, 1, 1)
            ");
            $ts = time();
            $dataJson = json_encode($data);
            $stmt->bind_param('iiss', $alertId, $ts, $dataJson, $matchedJson);
            $stmt->execute();
        }
    }
    
    private function logTrigger(int $alertId, array $data, array $matched): void {
        $stmt = $this->db->prepare("
            INSERT INTO alert_logs (alert_id, triggered_at, data_snapshot, condition_matched) 
            VALUES (?, ?, ?, ?)
        ");
        $ts = time();
        $dataJson = json_encode($data);
        $matchedJson = json_encode($matched);
        $stmt->bind_param('iiss', $alertId, $ts, $dataJson, $matchedJson);
        $stmt->execute();
    }
    
    private function executeActions(int $alertId, array $data, array $matched): void {
        $stmt = $this->db->prepare("SELECT * FROM alert_actions WHERE alert_id = ?");
        $stmt->bind_param('i', $alertId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $actionExecutor = new AlertAction();
        
        while ($action = $result->fetch_assoc()) {
            $config = json_decode($action['config'], true) ?? [];
            $actionExecutor->execute(
                $action['action_type'],
                $config,
                $alertId,
                $data,
                $matched
            );
        }
    }
}
