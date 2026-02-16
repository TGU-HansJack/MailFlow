<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class MailFlow_Util
{
    public static function normalizeEmail($email): string
    {
        return strtolower(trim((string) $email));
    }

    public static function isValidEmail(string $email): bool
    {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    public static function boolValue($value): bool
    {
        if (is_array($value)) {
            return in_array('1', $value, true) || in_array(1, $value, true);
        }
        if (is_bool($value)) {
            return $value;
        }

        $v = strtolower(trim((string) $value));
        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    public static function cut(string $text, int $len): string
    {
        if ($len <= 0) {
            return '';
        }

        if (function_exists('mb_substr')) {
            return (string) mb_substr($text, 0, $len, 'UTF-8');
        }

        return substr($text, 0, $len);
    }

    public static function excerpt(string $text, int $length = 160): string
    {
        $text = str_replace('<!--markdown-->', '', $text);
        $text = preg_replace('/```[\s\S]*?```/u', ' ', $text);
        $text = preg_replace('/`[^`]*`/u', ' ', $text);
        $text = preg_replace('/!\[[^\]]*\]\([^)]+\)/u', ' ', $text);
        $text = preg_replace('/\[[^\]]+\]\([^)]+\)/u', '$1', $text);
        $text = trim(strip_tags($text));
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim((string) $text);

        if ($text === '') {
            return '';
        }

        if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $length) {
            return (string) mb_substr($text, 0, $length, 'UTF-8') . '...';
        }
        if (!function_exists('mb_strlen') && strlen($text) > $length) {
            return substr($text, 0, $length) . '...';
        }

        return $text;
    }

    public static function randomToken(int $bytes = 24): string
    {
        try {
            return rtrim(strtr(base64_encode(random_bytes(max(8, $bytes))), '+/', '-_'), '=');
        } catch (Throwable $e) {
            return sha1(uniqid('', true) . mt_rand());
        }
    }

    public static function normalizeScope(string $scope): string
    {
        $scope = strtolower(trim($scope));
        if (!in_array($scope, ['site', 'category', 'tag'], true)) {
            return 'site';
        }

        return $scope;
    }

    public static function parseIntList($raw): array
    {
        $tokens = [];
        if (is_array($raw)) {
            $tokens = $raw;
        } else {
            $tokens = preg_split('/[\s,]+/', (string) $raw) ?: [];
        }

        $out = [];
        foreach ($tokens as $item) {
            $item = trim((string) $item);
            if ($item === '' || !ctype_digit($item)) {
                continue;
            }
            $id = (int) $item;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }

        return array_values($out);
    }

    public static function parseTagList($raw): array
    {
        $tokens = [];
        if (is_array($raw)) {
            $tokens = $raw;
        } else {
            $tokens = preg_split('/[\r\n,]+/', (string) $raw) ?: [];
        }

        $out = [];
        foreach ($tokens as $tag) {
            $tag = trim((string) $tag);
            if ($tag === '') {
                continue;
            }
            $key = self::lower($tag);
            if ($key === '') {
                continue;
            }
            $out[$key] = self::cut($tag, 60);
        }

        return array_values($out);
    }

    public static function lower(string $text): string
    {
        if (function_exists('mb_strtolower')) {
            return (string) mb_strtolower($text, 'UTF-8');
        }

        return strtolower($text);
    }

    public static function safeJsonEncode($data): string
    {
        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );

        return is_string($json) ? $json : '[]';
    }

    public static function safeJsonDecode(string $raw, $default)
    {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        return $default;
    }

    public static function secretKey(): string
    {
        $secret = '';
        try {
            $secret = (string) (Helper::options()->secret ?? '');
        } catch (Throwable $e) {
        }

        if ($secret === '') {
            $secret = 'mailflow-fallback-secret';
        }

        return hash('sha256', $secret . '|mailflow|sign');
    }

    public static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, self::secretKey());
    }

    public static function trackingSignature(string $type, string $taskId, string $subscriberId, string $target = ''): string
    {
        $payload = implode('|', [
            'mailflow-track',
            $type,
            $taskId,
            $subscriberId,
            $target,
        ]);

        return self::sign($payload);
    }

    public static function verifyTrackingSignature(
        string $type,
        string $taskId,
        string $subscriberId,
        string $signature,
        string $target = ''
    ): bool {
        $expected = self::trackingSignature($type, $taskId, $subscriberId, $target);
        if (function_exists('hash_equals')) {
            return hash_equals($expected, $signature);
        }

        return $expected === $signature;
    }

    public static function parseSendMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['instant', 'daily', 'weekly'], true)) {
            return 'instant';
        }

        return $mode;
    }

    public static function actionUrl(array $query = []): string
    {
        $url = Typecho_Common::url('/action/mailflow', Helper::options()->index);
        if (!empty($query)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }

        return $url;
    }

    public static function pluginUrl(string $path = ''): string
    {
        $base = rtrim((string) Helper::options()->pluginUrl, '/') . '/MailFlow';
        if ($path !== '') {
            return $base . '/' . ltrim($path, '/');
        }

        return $base;
    }

    public static function sanitizeHtml(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $html = preg_replace('/<\s*script[^>]*>[\s\S]*?<\s*\/\s*script\s*>/iu', '', $html);
        $html = preg_replace('/\son[a-z]+\s*=\s*("|\').*?\1/iu', '', $html);
        $html = str_replace(['javascript:', 'data:text/html'], '', $html);
        $html = strip_tags(
            (string) $html,
            '<a><b><strong><i><em><br><p><ul><ol><li><blockquote><h1><h2><h3><h4><div><span>'
        );

        return self::cut((string) $html, 20000);
    }

    public static function buildAbsoluteUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (strpos($url, '//') === 0) {
            return 'https:' . $url;
        }
        if (strpos($url, '/') === 0) {
            return Typecho_Common::url($url, Helper::options()->siteUrl);
        }

        return Typecho_Common::url('/' . ltrim($url, '/'), Helper::options()->siteUrl);
    }

    public static function sanitizeHeaderText(string $text, int $max = 220): string
    {
        $text = trim(strip_tags($text));
        $text = str_replace(["\r", "\n"], ' ', $text);
        return self::cut($text, $max);
    }

    public static function formatTime(int $ts): string
    {
        if ($ts <= 0) {
            return '-';
        }
        return date('Y-m-d H:i:s', $ts);
    }
}

