<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Util.php';

class MailFlow_Mailer
{
    public static function canSend(array $cfg): bool
    {
        $transport = strtolower(trim((string) ($cfg['transport'] ?? 'smtp')));
        $from = trim((string) ($cfg['fromEmail'] ?? ''));
        if ($from === '' && $transport === 'smtp') {
            $from = trim((string) ($cfg['smtpUser'] ?? ''));
        }

        if ($from === '') {
            return false;
        }

        if ($transport === 'mail') {
            return function_exists('mail');
        }
        if ($transport === 'smtp') {
            return trim((string) ($cfg['smtpHost'] ?? '')) !== ''
                && trim((string) ($cfg['smtpUser'] ?? '')) !== ''
                && trim((string) ($cfg['smtpPass'] ?? '')) !== '';
        }
        if ($transport === 'sendgrid') {
            return trim((string) ($cfg['sendgridApiKey'] ?? '')) !== '';
        }
        if ($transport === 'mailgun') {
            return trim((string) ($cfg['mailgunDomain'] ?? '')) !== ''
                && trim((string) ($cfg['mailgunApiKey'] ?? '')) !== '';
        }
        if ($transport === 'ses') {
            return trim((string) ($cfg['sesAccessKey'] ?? '')) !== ''
                && trim((string) ($cfg['sesSecretKey'] ?? '')) !== ''
                && trim((string) ($cfg['sesRegion'] ?? '')) !== '';
        }

        return false;
    }

    public static function send(array $cfg, string $to, string $subject, string $html, string $text = ''): array
    {
        $to = trim($to);
        if (!MailFlow_Util::isValidEmail($to)) {
            return ['ok' => false, 'error' => '收件邮箱不正确'];
        }

        $subject = MailFlow_Util::sanitizeHeaderText($subject);
        $html = MailFlow_Util::sanitizeHtml($html);
        $text = trim($text !== '' ? $text : strip_tags($html));

        $transport = strtolower(trim((string) ($cfg['transport'] ?? 'smtp')));
        $fromEmail = trim((string) ($cfg['fromEmail'] ?? ''));
        if ($fromEmail === '' && $transport === 'smtp') {
            $fromEmail = trim((string) ($cfg['smtpUser'] ?? ''));
        }
        $fromName = trim((string) ($cfg['fromName'] ?? ''));
        if ($fromName === '') {
            $fromName = (string) (Helper::options()->title ?? 'Typecho');
        }

        if ($fromEmail === '') {
            return ['ok' => false, 'error' => '发件邮箱未配置'];
        }

        if ($transport === 'mail') {
            return self::sendByMail($to, $subject, $html, $fromEmail, $fromName);
        }
        if ($transport === 'sendgrid') {
            return self::sendBySendGrid($cfg, $to, $subject, $html, $text, $fromEmail, $fromName);
        }
        if ($transport === 'mailgun') {
            return self::sendByMailgun($cfg, $to, $subject, $html, $text, $fromEmail, $fromName);
        }
        if ($transport === 'ses') {
            return self::sendBySesApi($cfg, $to, $subject, $html, $text, $fromEmail, $fromName);
        }

        return self::sendBySmtp($cfg, $to, $subject, $html, $text, $fromEmail, $fromName);
    }

    private static function sendByMail(
        string $to,
        string $subject,
        string $html,
        string $fromEmail,
        string $fromName
    ): array {
        if (!function_exists('mail')) {
            return ['ok' => false, 'error' => '当前环境不支持 mail()'];
        }

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $headers = [];
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: text/html; charset=UTF-8';
        $headers[] = 'From: ' . self::formatAddress($fromEmail, $fromName);
        $headers[] = 'Reply-To: ' . self::formatAddress($fromEmail, $fromName);
        $ok = @mail($to, $encodedSubject, $html, implode("\r\n", $headers));

        return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'mail() 发送失败'];
    }

    private static function sendBySmtp(
        array $cfg,
        string $to,
        string $subject,
        string $html,
        string $text,
        string $fromEmail,
        string $fromName
    ): array {
        $host = trim((string) ($cfg['smtpHost'] ?? ''));
        $port = (int) ($cfg['smtpPort'] ?? 587);
        $user = trim((string) ($cfg['smtpUser'] ?? ''));
        $pass = (string) ($cfg['smtpPass'] ?? '');
        $secure = strtolower(trim((string) ($cfg['smtpSecure'] ?? 'tls')));

        if ($host === '' || $user === '' || $pass === '') {
            return ['ok' => false, 'error' => 'SMTP 配置不完整'];
        }

        require_once __DIR__ . '/../lib/PHPMailer/Exception.php';
        require_once __DIR__ . '/../lib/PHPMailer/PHPMailer.php';
        require_once __DIR__ . '/../lib/PHPMailer/SMTP.php';

        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->CharSet = 'UTF-8';
            $mail->isSMTP();
            $mail->Host = $host;
            $mail->Port = $port > 0 ? $port : 587;
            $mail->SMTPAuth = true;
            $mail->Username = $user;
            $mail->Password = $pass;
            if (in_array($secure, ['ssl', 'tls'], true)) {
                $mail->SMTPSecure = $secure;
            }
            $mail->setFrom($fromEmail, $fromName);
            $mail->addAddress($to);
            $mail->Subject = $subject;
            $mail->isHTML(true);
            $mail->Body = $html;
            $mail->AltBody = $text !== '' ? $text : strip_tags($html);
            $mail->send();
            return ['ok' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private static function sendBySendGrid(
        array $cfg,
        string $to,
        string $subject,
        string $html,
        string $text,
        string $fromEmail,
        string $fromName
    ): array {
        $apiKey = trim((string) ($cfg['sendgridApiKey'] ?? ''));
        if ($apiKey === '') {
            return ['ok' => false, 'error' => 'SendGrid API Key 未配置'];
        }

        $payload = [
            'personalizations' => [[
                'to' => [['email' => $to]],
            ]],
            'from' => ['email' => $fromEmail, 'name' => $fromName],
            'subject' => $subject,
            'content' => [
                ['type' => 'text/plain', 'value' => $text !== '' ? $text : strip_tags($html)],
                ['type' => 'text/html', 'value' => $html],
            ],
        ];

        $res = self::httpRequest(
            'POST',
            'https://api.sendgrid.com/v3/mail/send',
            [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        if (($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 300) {
            return ['ok' => true];
        }

        return ['ok' => false, 'error' => 'SendGrid 发送失败：HTTP ' . (int) ($res['status'] ?? 0)];
    }

    private static function sendByMailgun(
        array $cfg,
        string $to,
        string $subject,
        string $html,
        string $text,
        string $fromEmail,
        string $fromName
    ): array {
        $domain = trim((string) ($cfg['mailgunDomain'] ?? ''));
        $apiKey = trim((string) ($cfg['mailgunApiKey'] ?? ''));
        $endpoint = trim((string) ($cfg['mailgunEndpoint'] ?? 'https://api.mailgun.net'));
        if ($domain === '' || $apiKey === '') {
            return ['ok' => false, 'error' => 'Mailgun 配置不完整'];
        }
        if ($endpoint === '') {
            $endpoint = 'https://api.mailgun.net';
        }

        $url = rtrim($endpoint, '/') . '/v3/' . rawurlencode($domain) . '/messages';
        $fields = http_build_query([
            'from' => self::formatAddress($fromEmail, $fromName),
            'to' => $to,
            'subject' => $subject,
            'text' => $text !== '' ? $text : strip_tags($html),
            'html' => $html,
        ]);

        $res = self::httpRequest(
            'POST',
            $url,
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Authorization: Basic ' . base64_encode('api:' . $apiKey),
            ],
            $fields
        );

        if (($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 300) {
            return ['ok' => true];
        }

        return ['ok' => false, 'error' => 'Mailgun 发送失败：HTTP ' . (int) ($res['status'] ?? 0)];
    }

    private static function sendBySesApi(
        array $cfg,
        string $to,
        string $subject,
        string $html,
        string $text,
        string $fromEmail,
        string $fromName
    ): array {
        $accessKey = trim((string) ($cfg['sesAccessKey'] ?? ''));
        $secretKey = trim((string) ($cfg['sesSecretKey'] ?? ''));
        $region = trim((string) ($cfg['sesRegion'] ?? ''));
        if ($accessKey === '' || $secretKey === '' || $region === '') {
            return ['ok' => false, 'error' => 'SES 配置不完整'];
        }

        $host = 'email.' . $region . '.amazonaws.com';
        $uri = '/v2/email/outbound-emails';
        $url = 'https://' . $host . $uri;
        $amzDate = gmdate('Ymd\THis\Z');
        $date = gmdate('Ymd');

        $payload = [
            'FromEmailAddress' => self::formatAddress($fromEmail, $fromName),
            'Destination' => ['ToAddresses' => [$to]],
            'Content' => [
                'Simple' => [
                    'Subject' => ['Data' => $subject, 'Charset' => 'UTF-8'],
                    'Body' => [
                        'Text' => ['Data' => $text !== '' ? $text : strip_tags($html), 'Charset' => 'UTF-8'],
                        'Html' => ['Data' => $html, 'Charset' => 'UTF-8'],
                    ],
                ],
            ],
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return ['ok' => false, 'error' => 'SES 请求体生成失败'];
        }

        $hashBody = hash('sha256', $body);
        $canonicalHeaders = "content-type:application/json\nhost:{$host}\nx-amz-content-sha256:{$hashBody}\nx-amz-date:{$amzDate}\n";
        $signedHeaders = 'content-type;host;x-amz-content-sha256;x-amz-date';
        $canonicalRequest = "POST\n{$uri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$hashBody}";
        $scope = "{$date}/{$region}/ses/aws4_request";
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n" . hash('sha256', $canonicalRequest);
        $signature = self::awsSignature($secretKey, $date, $region, 'ses', $stringToSign);
        $authorization = 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

        $headers = [
            'Content-Type: application/json',
            'Host: ' . $host,
            'X-Amz-Date: ' . $amzDate,
            'X-Amz-Content-Sha256: ' . $hashBody,
            'Authorization: ' . $authorization,
        ];

        $res = self::httpRequest('POST', $url, $headers, $body);
        if (($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 300) {
            return ['ok' => true];
        }

        return ['ok' => false, 'error' => 'SES 发送失败：HTTP ' . (int) ($res['status'] ?? 0)];
    }

    private static function awsSignature(string $secret, string $date, string $region, string $service, string $stringToSign): string
    {
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        return hash_hmac('sha256', $stringToSign, $kSigning);
    }

    private static function httpRequest(string $method, string $url, array $headers, string $body = ''): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'error' => 'curl 不可用'];
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        if ($body !== '' && strtoupper($method) !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return [
            'ok' => $status >= 200 && $status < 300 && $err === '',
            'status' => $status,
            'error' => $err,
            'body' => is_string($raw) ? $raw : '',
        ];
    }

    private static function formatAddress(string $email, string $name): string
    {
        $email = trim($email);
        $name = trim($name);
        if ($name === '') {
            return $email;
        }
        return '=?UTF-8?B?' . base64_encode($name) . '?= <' . $email . '>';
    }
}

