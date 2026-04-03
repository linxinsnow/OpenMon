<?php
/**
 * AlertAction - Execute alert notification actions
 */

require_once __DIR__ . '/config.php';

class AlertAction {
    
    public function execute(string $type, array $config, int $alertId, array $data, array $matched): bool {
        switch ($type) {
            case 'email':
                return $this->sendEmail($config, $alertId, $data, $matched);
            case 'webhook':
                return $this->sendWebhook($config, $alertId, $data, $matched);
            default:
                return false;
        }
    }
    
    private function sendEmail(array $config, int $alertId, array $data, array $matched): bool {
        $smtpConfig = $this->getSmtpConfig();
        if (empty($smtpConfig['host'])) {
            error_log("[Alert] SMTP not configured, skipping email notification for alert $alertId");
            return false;
        }
        
        $recipients = $config['recipients'] ?? [];
        if (empty($recipients)) {
            return false;
        }
        
        $subject = $this->buildSubject($config, $matched);
        $body = $this->buildEmailBody($config, $matched, $data);
        
        $headers = $this->buildEmailHeaders($smtpConfig);
        
        $to = is_array($recipients) ? implode(',', $recipients) : $recipients;
        
        if (function_exists('mail')) {
            return mail($to, $subject, $body, $headers);
        }
        
        return $this->sendSmtp($smtpConfig, $to, $subject, $body);
    }
    
    private function sendSmtp(array $smtpConfig, string $to, string $subject, string $body): bool {
        $host = $smtpConfig['host'];
        $port = $smtpConfig['port'] ?? 587;
        $username = $smtpConfig['username'] ?? '';
        $password = $smtpConfig['password'] ?? '';
        $encryption = $smtpConfig['encryption'] ?? 'tls';
        
        $socket = fsockopen(
            ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host,
            $port,
            $errno,
            $errstr,
            30
        );
        
        if (!$socket) {
            error_log("[Alert] SMTP connection failed: $errstr ($errno)");
            return false;
        }
        
        $response = fgets($socket, 512);
        if (intval($response) !== 220) {
            fclose($socket);
            return false;
        }
        
        $this->smtpCommand($socket, "EHLO " . $_SERVER['SERVER_NAME'] ?? 'localhost');
        
        if ($encryption === 'tls' && $port == 587) {
            $this->smtpCommand($socket, "STARTTLS");
            stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $this->smtpCommand($socket, "EHLO " . $_SERVER['SERVER_NAME'] ?? 'localhost');
        }
        
        if (!empty($username)) {
            $this->smtpCommand($socket, "AUTH LOGIN");
            $this->smtpCommand($socket, base64_encode($username));
            $this->smtpCommand($socket, base64_encode($password));
        }
        
        $from = $smtpConfig['from'] ?? $username;
        $this->smtpCommand($socket, "MAIL FROM:<$from>");
        
        $recipients = explode(',', $to);
        foreach ($recipients as $recipient) {
            $recipient = trim($recipient);
            $this->smtpCommand($socket, "RCPT TO:<$recipient>");
        }
        
        $this->smtpCommand($socket, "DATA");
        
        $headers = "From: " . ($smtpConfig['from_name'] ?? 'OpenMon Alert') . " <$from>\r\n";
        $headers .= "To: $to\r\n";
        $headers .= "Subject: $subject\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "MIME-Version: 1.0\r\n\r\n";
        
        fwrite($socket, $headers . $body . "\r\n.\r\n");
        $response = fgets($socket, 512);
        
        $this->smtpCommand($socket, "QUIT");
        fclose($socket);
        
        return intval($response) === 250;
    }
    
    private function smtpCommand($socket, string $cmd): string {
        fwrite($socket, $cmd . "\r\n");
        return fgets($socket, 512);
    }
    
    private function buildSubject(array $config, array $matched): string {
        if (!empty($config['subject'])) {
            return $config['subject'];
        }
        return "OpenMon Alert: {$matched['field']} {$matched['operator']} {$matched['threshold']}";
    }
    
    private function buildEmailBody(array $config, array $matched, array $data): string {
        $html = '<html><body style="font-family: Arial, sans-serif; padding: 20px;">';
        $html .= '<h2 style="color: #e74c3c;">OpenMon Alert Triggered</h2>';
        $html .= '<table style="border-collapse: collapse; width: 100%; max-width: 600px;">';
        $html .= '<tr style="background: #f5f5f5;"><th style="padding: 10px; text-align: left; border: 1px solid #ddd;">Field</th><th style="padding: 10px; text-align: left; border: 1px solid #ddd;">Value</th></tr>';
        
        foreach ($matched as $key => $value) {
            $html .= "<tr><td style='padding: 10px; border: 1px solid #ddd;'>$key</td><td style='padding: 10px; border: 1px solid #ddd;'>$value</td></tr>";
        }
        
        $html .= '</table>';
        $html .= '<p style="margin-top: 20px; color: #7f8c8d;">Triggered at: ' . date('Y-m-d H:i:s') . '</p>';
        $html .= '</body></html>';
        
        return $html;
    }
    
    private function buildEmailHeaders(array $smtpConfig): string {
        $from = $smtpConfig['from'] ?? $smtpConfig['username'] ?? 'alerts@openmon';
        $fromName = $smtpConfig['from_name'] ?? 'OpenMon Alert';
        
        return "From: $fromName <$from>\r\n" .
               "Content-Type: text/html; charset=UTF-8\r\n" .
               "MIME-Version: 1.0\r\n";
    }
    
    private function sendWebhook(array $config, int $alertId, array $data, array $matched): bool {
        $url = $config['url'] ?? '';
        if (empty($url)) {
            return false;
        }
        
        $method = $config['method'] ?? 'POST';
        $bodyTemplate = $config['body'] ?? '';
        
        $payload = $this->buildWebhookPayload($bodyTemplate, $alertId, $data, $matched);
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        
        $headers = ['Content-Type: application/json'];
        if (!empty($config['headers'])) {
            foreach ($config['headers'] as $key => $value) {
                $headers[] = "$key: $value";
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        
        if ($method === 'POST' || $method === 'PUT') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        }
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        return $httpCode >= 200 && $httpCode < 300;
    }
    
    private function buildWebhookPayload(string $template, int $alertId, array $data, array $matched): array {
        if (!empty($template)) {
            $template = str_replace('{{alert_id}}', $alertId, $template);
            $template = str_replace('{{timestamp}}', time(), $template);
            foreach ($matched as $key => $value) {
                $template = str_replace("{{matched.$key}}", $value, $template);
            }
            foreach ($data as $key => $value) {
                $template = str_replace("{{data.$key}}", $value, $template);
            }
            
            $decoded = json_decode($template, true);
            if ($decoded !== null) {
                return $decoded;
            }
        }
        
        return [
            'alert_id' => $alertId,
            'timestamp' => time(),
            'triggered_at' => date('Y-m-d H:i:s'),
            'matched' => $matched,
            'data' => $data
        ];
    }
    
    private function getSmtpConfig(): array {
        if (function_exists('getSmtpConfig')) {
            return getSmtpConfig();
        }
        
        $configFile = APP_ROOT . '/smtp_config.php';
        if (file_exists($configFile)) {
            return require $configFile;
        }
        
        return [
            'host' => '',
            'port' => 587,
            'username' => '',
            'password' => '',
            'encryption' => 'tls',
            'from' => '',
            'from_name' => 'OpenMon Alert'
        ];
    }
}
