<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Util.php';

class MailFlow_Storage
{
    private static bool $ready = false;
    private static bool $initializing = false;

    private const DIR = __DIR__ . '/../storage';
    private const LOG_DIR = self::DIR . '/logs';

    private const SUBSCRIBERS = 'subscribers.json';
    private const QUEUE = 'queue.json';
    private const STATS = 'stats.json';
    private const STATE = 'state.json';
    private const DIGEST = 'digest.json';
    private const SENT = 'sent.json';

    public static function ensureReady(): void
    {
        if (self::$ready || self::$initializing) {
            return;
        }
        self::$initializing = true;
        try {
            if (!is_dir(self::DIR)) {
                @mkdir(self::DIR, 0755, true);
            }
            if (!is_dir(self::DIR)) {
                self::debugError('storage_dir_create_fail', ['dir' => self::DIR]);
                return;
            }
            if (!is_dir(self::LOG_DIR)) {
                @mkdir(self::LOG_DIR, 0755, true);
            }
            if (!is_dir(self::LOG_DIR)) {
                self::debugError('storage_log_dir_create_fail', ['dir' => self::LOG_DIR]);
                return;
            }
            if (!is_file(self::DIR . '/index.html')) {
                @file_put_contents(self::DIR . '/index.html', '', LOCK_EX);
            }
            if (!is_file(self::LOG_DIR . '/index.html')) {
                @file_put_contents(self::LOG_DIR . '/index.html', '', LOCK_EX);
            }
            if (!is_file(self::DIR . '/.htaccess')) {
                @file_put_contents(self::DIR . '/.htaccess', "Order allow,deny\nDeny from all\n", LOCK_EX);
            }

            self::touchJson(self::SUBSCRIBERS, []);
            self::touchJson(self::QUEUE, []);
            self::touchJson(self::STATS, self::defaultStats());
            self::touchJson(self::STATE, []);
            self::touchJson(self::DIGEST, self::defaultDigest());
            self::touchJson(self::SENT, []);

            self::$ready = true;
        } finally {
            self::$initializing = false;
        }
    }

    public static function storageDir(): string
    {
        self::ensureReady();
        return self::DIR;
    }

    public static function storageHealth(): array
    {
        self::ensureReady();

        $subsFile = self::path(self::SUBSCRIBERS);
        $queueFile = self::path(self::QUEUE);
        $stateFile = self::path(self::STATE);

        return [
            'storageDir' => self::DIR,
            'logDir' => self::LOG_DIR,
            'storageDirExists' => is_dir(self::DIR),
            'storageDirWritable' => is_dir(self::DIR) && is_writable(self::DIR),
            'logDirExists' => is_dir(self::LOG_DIR),
            'logDirWritable' => is_dir(self::LOG_DIR) && is_writable(self::LOG_DIR),
            'subscribersFileExists' => is_file($subsFile),
            'subscribersWritable' => is_file($subsFile) ? is_writable($subsFile) : (is_dir(self::DIR) && is_writable(self::DIR)),
            'queueFileExists' => is_file($queueFile),
            'queueWritable' => is_file($queueFile) ? is_writable($queueFile) : (is_dir(self::DIR) && is_writable(self::DIR)),
            'stateFileExists' => is_file($stateFile),
            'stateWritable' => is_file($stateFile) ? is_writable($stateFile) : (is_dir(self::DIR) && is_writable(self::DIR)),
        ];
    }

    public static function listSubscribers(): array
    {
        self::ensureReady();
        $list = self::readJson(self::SUBSCRIBERS, []);
        if (!is_array($list)) {
            return [];
        }
        usort($list, function ($a, $b) {
            return (int) ($b['updatedAt'] ?? 0) <=> (int) ($a['updatedAt'] ?? 0);
        });
        return $list;
    }

    public static function getSubscriberById(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach (self::listSubscribers() as $sub) {
            if ((string) ($sub['id'] ?? '') === $id) {
                return $sub;
            }
        }
        return null;
    }

    public static function subscribePending(string $email, array $payload): array
    {
        self::ensureReady();
        $email = MailFlow_Util::normalizeEmail($email);
        if (!MailFlow_Util::isValidEmail($email)) {
            return ['ok' => false, 'message' => '邮箱格式不正确'];
        }

        $scope = MailFlow_Util::normalizeScope((string) ($payload['scope'] ?? 'site'));
        $categoryIds = MailFlow_Util::parseIntList($payload['categoryIds'] ?? []);
        $tags = MailFlow_Util::parseTagList($payload['tags'] ?? []);
        $source = MailFlow_Util::cut((string) ($payload['source'] ?? 'form'), 40);
        $lang = MailFlow_Util::cut((string) ($payload['lang'] ?? 'zh-CN'), 16);
        $ip = MailFlow_Util::cut((string) ($payload['ip'] ?? ''), 64);
        $ua = MailFlow_Util::cut((string) ($payload['ua'] ?? ''), 255);

        if ($scope === 'category' && empty($categoryIds)) {
            $scope = 'site';
        }
        if ($scope === 'tag' && empty($tags)) {
            $scope = 'site';
        }

        $now = time();
        $token = MailFlow_Util::randomToken(24);
        $tokenHash = hash('sha256', $token);
        $result = [
            'ok' => true,
            'message' => '请检查邮箱并完成确认',
            'action' => 'created',
            'token' => $token,
            'subscriber' => null,
        ];

        self::updateJson(self::SUBSCRIBERS, [], function (array $subs) use (
            $email,
            $scope,
            $categoryIds,
            $tags,
            $source,
            $lang,
            $ip,
            $ua,
            $tokenHash,
            $now,
            &$result
        ) {
            $idx = -1;
            foreach ($subs as $i => $sub) {
                if (!is_array($sub)) {
                    continue;
                }
                if (MailFlow_Util::normalizeEmail((string) ($sub['email'] ?? '')) === $email) {
                    $idx = $i;
                    break;
                }
            }

            if ($idx >= 0) {
                $current = $subs[$idx];
                $status = (string) ($current['status'] ?? '');
                if ($status === 'blacklisted') {
                    $result['ok'] = false;
                    $result['message'] = '该邮箱已在黑名单中';
                    return $subs;
                }
                if ($status === 'subscribed') {
                    if (
                        (string) ($current['scope'] ?? 'site') === $scope
                        && self::sameIntSet((array) ($current['categoryIds'] ?? []), $categoryIds)
                        && self::sameTagSet((array) ($current['tags'] ?? []), $tags)
                    ) {
                        $result['action'] = 'exists';
                        $result['message'] = '该邮箱已订阅';
                        $result['subscriber'] = $current;
                        return $subs;
                    }
                }

                $subs[$idx]['status'] = 'pending';
                $subs[$idx]['scope'] = $scope;
                $subs[$idx]['categoryIds'] = $categoryIds;
                $subs[$idx]['tags'] = $tags;
                $subs[$idx]['source'] = $source;
                $subs[$idx]['lang'] = $lang;
                $subs[$idx]['ip'] = $ip;
                $subs[$idx]['ua'] = $ua;
                $subs[$idx]['confirmTokenHash'] = $tokenHash;
                $subs[$idx]['confirmTokenExpire'] = $now + 172800;
                $subs[$idx]['updatedAt'] = $now;
                $subs[$idx]['confirmedAt'] = 0;
                $subs[$idx]['unsubscribedAt'] = 0;
                if (empty($subs[$idx]['unsubscribeToken'])) {
                    $subs[$idx]['unsubscribeToken'] = MailFlow_Util::randomToken(18);
                }

                $result['action'] = 'updated';
                $result['subscriber'] = $subs[$idx];
                return $subs;
            }

            $sub = [
                'id' => self::randomHex(16),
                'email' => $email,
                'emailHash' => sha1($email),
                'status' => 'pending',
                'scope' => $scope,
                'categoryIds' => $categoryIds,
                'tags' => $tags,
                'source' => $source,
                'lang' => $lang,
                'ip' => $ip,
                'ua' => $ua,
                'confirmTokenHash' => $tokenHash,
                'confirmTokenExpire' => $now + 172800,
                'unsubscribeToken' => MailFlow_Util::randomToken(18),
                'createdAt' => $now,
                'updatedAt' => $now,
                'confirmedAt' => 0,
                'unsubscribedAt' => 0,
            ];
            $subs[] = $sub;
            $result['subscriber'] = $sub;
            return $subs;
        });

        return $result;
    }

    public static function confirmByToken(string $token): array
    {
        self::ensureReady();
        $token = trim($token);
        if ($token === '') {
            return ['ok' => false, 'message' => '参数错误'];
        }

        $hash = hash('sha256', $token);
        $now = time();
        $result = ['ok' => false, 'message' => '确认链接无效或已过期', 'subscriber' => null];

        self::updateJson(self::SUBSCRIBERS, [], function (array $subs) use ($hash, $now, &$result) {
            foreach ($subs as $idx => $sub) {
                if (!is_array($sub)) {
                    continue;
                }
                $tokenHash = (string) ($sub['confirmTokenHash'] ?? '');
                $expire = (int) ($sub['confirmTokenExpire'] ?? 0);
                if ($tokenHash === '' || $expire <= 0) {
                    continue;
                }
                $matched = function_exists('hash_equals') ? hash_equals($tokenHash, $hash) : ($tokenHash === $hash);
                if (!$matched) {
                    continue;
                }
                if ($expire < $now) {
                    $result = ['ok' => false, 'message' => '确认链接已过期', 'subscriber' => $sub];
                    return $subs;
                }
                if ((string) ($sub['status'] ?? '') === 'blacklisted') {
                    $result = ['ok' => false, 'message' => '该邮箱已在黑名单中', 'subscriber' => $sub];
                    return $subs;
                }

                $subs[$idx]['status'] = 'subscribed';
                $subs[$idx]['confirmTokenHash'] = '';
                $subs[$idx]['confirmTokenExpire'] = 0;
                $subs[$idx]['confirmedAt'] = $now;
                $subs[$idx]['updatedAt'] = $now;
                $result = ['ok' => true, 'message' => '订阅确认成功', 'subscriber' => $subs[$idx]];
                return $subs;
            }
            return $subs;
        });

        return $result;
    }

    public static function unsubscribeByToken(string $token): array
    {
        self::ensureReady();
        $token = trim($token);
        if ($token === '') {
            return ['ok' => false, 'message' => '参数错误'];
        }

        $now = time();
        $result = ['ok' => false, 'message' => '退订链接无效', 'subscriber' => null];
        self::updateJson(self::SUBSCRIBERS, [], function (array $subs) use ($token, $now, &$result) {
            foreach ($subs as $idx => $sub) {
                if (!is_array($sub) || (string) ($sub['unsubscribeToken'] ?? '') !== $token) {
                    continue;
                }
                if ((string) ($sub['status'] ?? '') === 'unsubscribed') {
                    $result = ['ok' => true, 'message' => '该邮箱已退订', 'subscriber' => $sub];
                    return $subs;
                }
                if ((string) ($sub['status'] ?? '') === 'blacklisted') {
                    $result = ['ok' => false, 'message' => '该邮箱已在黑名单中', 'subscriber' => $sub];
                    return $subs;
                }

                $subs[$idx]['status'] = 'unsubscribed';
                $subs[$idx]['unsubscribedAt'] = $now;
                $subs[$idx]['updatedAt'] = $now;
                $subs[$idx]['confirmTokenHash'] = '';
                $subs[$idx]['confirmTokenExpire'] = 0;
                $result = ['ok' => true, 'message' => '已成功退订', 'subscriber' => $subs[$idx]];
                return $subs;
            }
            return $subs;
        });

        return $result;
    }

    public static function upsertByAdmin(string $email, string $status, array $payload = []): array
    {
        $email = MailFlow_Util::normalizeEmail($email);
        if (!MailFlow_Util::isValidEmail($email)) {
            return ['ok' => false, 'message' => '邮箱格式不正确'];
        }

        $status = strtolower(trim($status));
        if (!in_array($status, ['pending', 'subscribed', 'unsubscribed', 'blacklisted'], true)) {
            $status = 'subscribed';
        }
        $scope = MailFlow_Util::normalizeScope((string) ($payload['scope'] ?? 'site'));
        $cats = MailFlow_Util::parseIntList($payload['categoryIds'] ?? []);
        $tags = MailFlow_Util::parseTagList($payload['tags'] ?? []);
        $source = MailFlow_Util::cut((string) ($payload['source'] ?? 'admin'), 40);

        $now = time();
        $result = ['ok' => true, 'message' => '已保存', 'subscriber' => null];
        self::updateJson(self::SUBSCRIBERS, [], function (array $subs) use (
            $email,
            $status,
            $scope,
            $cats,
            $tags,
            $source,
            $now,
            &$result
        ) {
            foreach ($subs as $idx => $sub) {
                if (MailFlow_Util::normalizeEmail((string) ($sub['email'] ?? '')) !== $email) {
                    continue;
                }
                $subs[$idx]['status'] = $status;
                $subs[$idx]['scope'] = $scope;
                $subs[$idx]['categoryIds'] = $cats;
                $subs[$idx]['tags'] = $tags;
                $subs[$idx]['source'] = $source;
                $subs[$idx]['updatedAt'] = $now;
                if ($status === 'subscribed') {
                    $subs[$idx]['confirmedAt'] = $now;
                } elseif ($status === 'unsubscribed') {
                    $subs[$idx]['unsubscribedAt'] = $now;
                }
                if (empty($subs[$idx]['unsubscribeToken'])) {
                    $subs[$idx]['unsubscribeToken'] = MailFlow_Util::randomToken(18);
                }
                $result['subscriber'] = $subs[$idx];
                return $subs;
            }

            $sub = [
                'id' => self::randomHex(16),
                'email' => $email,
                'emailHash' => sha1($email),
                'status' => $status,
                'scope' => $scope,
                'categoryIds' => $cats,
                'tags' => $tags,
                'source' => $source,
                'lang' => 'zh-CN',
                'ip' => '',
                'ua' => '',
                'confirmTokenHash' => '',
                'confirmTokenExpire' => 0,
                'unsubscribeToken' => MailFlow_Util::randomToken(18),
                'createdAt' => $now,
                'updatedAt' => $now,
                'confirmedAt' => $status === 'subscribed' ? $now : 0,
                'unsubscribedAt' => $status === 'unsubscribed' ? $now : 0,
            ];
            $subs[] = $sub;
            $result['subscriber'] = $sub;
            return $subs;
        });

        return $result;
    }

    public static function updateSubscriberStatus(string $id, string $status): bool
    {
        $id = trim($id);
        $status = strtolower(trim($status));
        if ($id === '' || !in_array($status, ['pending', 'subscribed', 'unsubscribed', 'blacklisted'], true)) {
            return false;
        }

        $ok = false;
        $now = time();
        self::updateJson(self::SUBSCRIBERS, [], function (array $subs) use ($id, $status, $now, &$ok) {
            foreach ($subs as $idx => $sub) {
                if ((string) ($sub['id'] ?? '') !== $id) {
                    continue;
                }
                $subs[$idx]['status'] = $status;
                $subs[$idx]['updatedAt'] = $now;
                if ($status === 'subscribed') {
                    $subs[$idx]['confirmedAt'] = $now;
                } elseif ($status === 'unsubscribed') {
                    $subs[$idx]['unsubscribedAt'] = $now;
                }
                $ok = true;
                break;
            }
            return $subs;
        });
        return $ok;
    }

    public static function deleteSubscriber(string $id): bool
    {
        $id = trim($id);
        if ($id === '') {
            return false;
        }
        $deleted = false;
        self::updateJson(self::SUBSCRIBERS, [], function (array $subs) use ($id, &$deleted) {
            $next = [];
            foreach ($subs as $sub) {
                if ((string) ($sub['id'] ?? '') === $id) {
                    $deleted = true;
                    continue;
                }
                $next[] = $sub;
            }
            return $next;
        });
        return $deleted;
    }

    public static function getStatusCounts(): array
    {
        $counts = ['pending' => 0, 'subscribed' => 0, 'unsubscribed' => 0, 'blacklisted' => 0, 'total' => 0];
        foreach (self::listSubscribers() as $sub) {
            $status = (string) ($sub['status'] ?? '');
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
            $counts['total']++;
        }
        return $counts;
    }

    public static function listEligibleSubscribers(array $categoryIds, array $tags): array
    {
        $cats = MailFlow_Util::parseIntList($categoryIds);
        $tagSet = [];
        foreach (MailFlow_Util::parseTagList($tags) as $tag) {
            $tagSet[MailFlow_Util::lower($tag)] = 1;
        }

        $out = [];
        foreach (self::listSubscribers() as $sub) {
            if ((string) ($sub['status'] ?? '') !== 'subscribed') {
                continue;
            }
            $scope = (string) ($sub['scope'] ?? 'site');
            if ($scope === 'site') {
                $out[] = $sub;
                continue;
            }
            if ($scope === 'category') {
                $watchCats = MailFlow_Util::parseIntList($sub['categoryIds'] ?? []);
                if (!empty(array_intersect($cats, $watchCats))) {
                    $out[] = $sub;
                }
                continue;
            }
            if ($scope === 'tag') {
                foreach (MailFlow_Util::parseTagList($sub['tags'] ?? []) as $watchTag) {
                    if (isset($tagSet[MailFlow_Util::lower($watchTag)])) {
                        $out[] = $sub;
                        break;
                    }
                }
            }
        }

        return $out;
    }

    public static function listQueue(): array
    {
        self::ensureReady();
        $list = self::readJson(self::QUEUE, []);
        return is_array($list) ? $list : [];
    }

    public static function enqueue(array $tasks): int
    {
        if (empty($tasks)) {
            return 0;
        }
        $count = 0;
        self::updateJson(self::QUEUE, [], function (array $queue) use ($tasks, &$count) {
            foreach ($tasks as $task) {
                if (!is_array($task)) {
                    continue;
                }
                $queue[] = $task;
                $count++;
            }
            return array_values($queue);
        });
        return $count;
    }

    public static function updateQueue(callable $updater): void
    {
        self::updateJson(self::QUEUE, [], function (array $queue) use ($updater) {
            $next = $updater($queue);
            return is_array($next) ? array_values($next) : $queue;
        });
    }

    public static function clearQueue(): int
    {
        $removed = count(self::listQueue());
        self::writeJson(self::QUEUE, []);
        self::appendLog('event.log', 'queue_cleared', ['removed' => $removed]);
        return $removed;
    }

    public static function clearSentRecords(): int
    {
        $rows = self::readJson(self::SENT, []);
        $removed = is_array($rows) ? count($rows) : 0;
        self::writeJson(self::SENT, []);
        self::appendLog('event.log', 'sent_records_cleared', ['removed' => $removed]);
        return $removed;
    }

    public static function clearLogs(): int
    {
        self::ensureReady();
        $files = ['send.log', 'event.log', 'open.log', 'click.log'];
        $cleared = 0;

        foreach ($files as $file) {
            $path = self::LOG_DIR . '/' . $file;
            if (!is_file($path)) {
                continue;
            }
            $ok = @file_put_contents($path, '', LOCK_EX);
            if ($ok === false) {
                self::debugError('clear_log_fail', ['path' => $path]);
                continue;
            }
            $cleared++;
        }

        return $cleared;
    }

    public static function getState(): array
    {
        $state = self::readJson(self::STATE, []);
        return is_array($state) ? $state : [];
    }

    public static function setState(array $state): void
    {
        self::writeJson(self::STATE, $state);
    }

    public static function getDigestState(): array
    {
        $state = self::readJson(self::DIGEST, self::defaultDigest());
        if (!is_array($state)) {
            return self::defaultDigest();
        }
        if (!isset($state['pending']) || !is_array($state['pending'])) {
            $state['pending'] = [];
        }
        if (!isset($state['lastDailyKey'])) {
            $state['lastDailyKey'] = '';
        }
        if (!isset($state['lastWeeklyKey'])) {
            $state['lastWeeklyKey'] = '';
        }
        return $state;
    }

    public static function setDigestState(array $state): void
    {
        self::writeJson(self::DIGEST, $state);
    }

    public static function appendDigestPost(array $post): void
    {
        self::updateJson(self::DIGEST, self::defaultDigest(), function (array $state) use ($post) {
            if (!isset($state['pending']) || !is_array($state['pending'])) {
                $state['pending'] = [];
            }
            $cid = (int) ($post['cid'] ?? 0);
            $updated = false;
            foreach ($state['pending'] as $idx => $row) {
                if ((int) ($row['cid'] ?? 0) === $cid && $cid > 0) {
                    $state['pending'][$idx] = $post;
                    $updated = true;
                    break;
                }
            }
            if (!$updated) {
                $state['pending'][] = $post;
            }
            return $state;
        });
    }

    public static function getStats(): array
    {
        $stats = self::readJson(self::STATS, self::defaultStats());
        return array_merge(self::defaultStats(), is_array($stats) ? $stats : []);
    }

    public static function registerSendResult(bool $ok): void
    {
        $now = time();
        self::updateJson(self::STATS, self::defaultStats(), function (array $stats) use ($ok, $now) {
            $stats = array_merge(self::defaultStats(), $stats);
            if ($ok) {
                $stats['sentSuccess'] = (int) $stats['sentSuccess'] + 1;
            } else {
                $stats['sentFailed'] = (int) $stats['sentFailed'] + 1;
            }
            $window = is_array($stats['sendWindow']) ? $stats['sendWindow'] : [];
            $window[] = $now;
            $stats['sendWindow'] = array_values(array_filter($window, function ($ts) use ($now) {
                return (int) $ts >= ($now - 3600);
            }));
            return $stats;
        });
    }

    public static function registerOpen(string $taskId, string $subscriberId): void
    {
        self::updateJson(self::STATS, self::defaultStats(), function (array $stats) use ($taskId, $subscriberId) {
            $stats = array_merge(self::defaultStats(), $stats);
            $stats['openCount'] = (int) $stats['openCount'] + 1;
            if ($taskId !== '') {
                $stats['taskOpen'][$taskId] = (int) ($stats['taskOpen'][$taskId] ?? 0) + 1;
            }
            if ($subscriberId !== '') {
                $stats['subscriberOpen'][$subscriberId] = (int) ($stats['subscriberOpen'][$subscriberId] ?? 0) + 1;
            }
            return $stats;
        });
        self::touchSentRecord($taskId, 'openCount', 'lastOpenAt');
        self::appendLog('open.log', 'open', ['taskId' => $taskId, 'subscriberId' => $subscriberId]);
    }

    public static function registerClick(string $taskId, string $subscriberId, string $url): void
    {
        self::updateJson(self::STATS, self::defaultStats(), function (array $stats) use ($taskId, $subscriberId) {
            $stats = array_merge(self::defaultStats(), $stats);
            $stats['clickCount'] = (int) $stats['clickCount'] + 1;
            if ($taskId !== '') {
                $stats['taskClick'][$taskId] = (int) ($stats['taskClick'][$taskId] ?? 0) + 1;
            }
            if ($subscriberId !== '') {
                $stats['subscriberClick'][$subscriberId] = (int) ($stats['subscriberClick'][$subscriberId] ?? 0) + 1;
            }
            return $stats;
        });
        self::touchSentRecord($taskId, 'clickCount', 'lastClickAt');
        self::appendLog('click.log', 'click', ['taskId' => $taskId, 'subscriberId' => $subscriberId, 'url' => $url]);
    }

    public static function allowedByRate(int $perMinute, int $perHour): int
    {
        $perMinute = max(1, $perMinute);
        $perHour = max(1, $perHour);
        $window = self::getStats()['sendWindow'];
        $now = time();
        $m = 0;
        $h = 0;
        foreach ($window as $ts) {
            $ts = (int) $ts;
            if ($ts >= ($now - 60)) {
                $m++;
            }
            if ($ts >= ($now - 3600)) {
                $h++;
            }
        }
        return max(0, min($perMinute - $m, $perHour - $h));
    }

    public static function addSentRecord(array $record): void
    {
        self::updateJson(self::SENT, [], function (array $rows) use ($record) {
            $record['time'] = (int) ($record['time'] ?? time());
            $record['openCount'] = (int) ($record['openCount'] ?? 0);
            $record['clickCount'] = (int) ($record['clickCount'] ?? 0);
            $rows[] = $record;
            if (count($rows) > 2000) {
                $rows = array_slice($rows, -2000);
            }
            return array_values($rows);
        });
    }

    public static function listSentRecords(int $limit = 100): array
    {
        $rows = self::readJson(self::SENT, []);
        if (!is_array($rows)) {
            return [];
        }
        usort($rows, function ($a, $b) {
            return (int) ($b['time'] ?? 0) <=> (int) ($a['time'] ?? 0);
        });
        return array_slice($rows, 0, max(1, $limit));
    }

    public static function appendLog(string $file, string $message, array $context = []): void
    {
        self::ensureReady();
        $path = self::LOG_DIR . '/' . basename($file);
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $message;
        if (!empty($context)) {
            $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $line .= PHP_EOL;
        $bytes = @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
        if ($bytes === false) {
            self::debugError('append_log_fail', ['path' => $path, 'message' => $message]);
        }
    }

    public static function readLog(string $file, int $limit = 120): array
    {
        $path = self::LOG_DIR . '/' . basename($file);
        if (!is_file($path)) {
            return [];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }
        return count($lines) > $limit ? array_slice($lines, -$limit) : $lines;
    }

    public static function exportSubscribersCsv(): string
    {
        $rows = [['email', 'status', 'scope', 'category_ids', 'tags', 'source', 'created_at', 'updated_at']];
        foreach (self::listSubscribers() as $sub) {
            $rows[] = [
                (string) ($sub['email'] ?? ''),
                (string) ($sub['status'] ?? ''),
                (string) ($sub['scope'] ?? 'site'),
                implode('|', MailFlow_Util::parseIntList($sub['categoryIds'] ?? [])),
                implode('|', MailFlow_Util::parseTagList($sub['tags'] ?? [])),
                (string) ($sub['source'] ?? ''),
                MailFlow_Util::formatTime((int) ($sub['createdAt'] ?? 0)),
                MailFlow_Util::formatTime((int) ($sub['updatedAt'] ?? 0)),
            ];
        }

        $fp = fopen('php://temp', 'w+');
        if ($fp === false) {
            return '';
        }
        foreach ($rows as $row) {
            fputcsv($fp, $row);
        }
        rewind($fp);
        $text = stream_get_contents($fp);
        fclose($fp);
        return is_string($text) ? $text : '';
    }

    public static function importSubscribersCsv(string $csvText): array
    {
        $csvText = trim($csvText);
        if ($csvText === '') {
            return ['ok' => false, 'message' => 'CSV 内容为空', 'imported' => 0, 'skipped' => 0];
        }

        $fp = fopen('php://temp', 'w+');
        if ($fp === false) {
            return ['ok' => false, 'message' => '无法读取 CSV', 'imported' => 0, 'skipped' => 0];
        }
        fwrite($fp, $csvText);
        rewind($fp);
        $header = fgetcsv($fp);
        if (!is_array($header)) {
            fclose($fp);
            return ['ok' => false, 'message' => 'CSV 缺少表头', 'imported' => 0, 'skipped' => 0];
        }
        $header = array_map(function ($h) {
            return MailFlow_Util::lower(trim((string) $h));
        }, $header);
        $iEmail = array_search('email', $header, true);
        if ($iEmail === false) {
            fclose($fp);
            return ['ok' => false, 'message' => 'CSV 缺少 email 列', 'imported' => 0, 'skipped' => 0];
        }
        $iStatus = array_search('status', $header, true);
        $iScope = array_search('scope', $header, true);
        $iCats = array_search('category_ids', $header, true);
        $iTags = array_search('tags', $header, true);
        $iSource = array_search('source', $header, true);

        $imported = 0;
        $skipped = 0;
        while (($row = fgetcsv($fp)) !== false) {
            $email = MailFlow_Util::normalizeEmail((string) ($row[$iEmail] ?? ''));
            if (!MailFlow_Util::isValidEmail($email)) {
                $skipped++;
                continue;
            }
            $status = $iStatus !== false ? (string) ($row[$iStatus] ?? 'subscribed') : 'subscribed';
            $scope = $iScope !== false ? (string) ($row[$iScope] ?? 'site') : 'site';
            $cats = $iCats !== false ? str_replace('|', ',', (string) ($row[$iCats] ?? '')) : '';
            $tags = $iTags !== false ? str_replace('|', ',', (string) ($row[$iTags] ?? '')) : '';
            $source = $iSource !== false ? (string) ($row[$iSource] ?? 'import') : 'import';
            $res = self::upsertByAdmin($email, $status, [
                'scope' => $scope,
                'categoryIds' => MailFlow_Util::parseIntList($cats),
                'tags' => MailFlow_Util::parseTagList($tags),
                'source' => $source,
            ]);
            if ($res['ok']) {
                $imported++;
            } else {
                $skipped++;
            }
        }
        fclose($fp);

        return [
            'ok' => true,
            'message' => "导入完成：成功 {$imported}，跳过 {$skipped}",
            'imported' => $imported,
            'skipped' => $skipped,
        ];
    }

    private static function touchSentRecord(string $taskId, string $counterField, string $timeField): void
    {
        if ($taskId === '') {
            return;
        }
        self::updateJson(self::SENT, [], function (array $rows) use ($taskId, $counterField, $timeField) {
            foreach ($rows as $idx => $row) {
                if ((string) ($row['taskId'] ?? '') !== $taskId) {
                    continue;
                }
                $rows[$idx][$counterField] = (int) ($rows[$idx][$counterField] ?? 0) + 1;
                $rows[$idx][$timeField] = time();
                break;
            }
            return $rows;
        });
    }

    private static function defaultStats(): array
    {
        return [
            'sentSuccess' => 0,
            'sentFailed' => 0,
            'openCount' => 0,
            'clickCount' => 0,
            'sendWindow' => [],
            'taskOpen' => [],
            'taskClick' => [],
            'subscriberOpen' => [],
            'subscriberClick' => [],
        ];
    }

    private static function defaultDigest(): array
    {
        return [
            'pending' => [],
            'lastDailyKey' => '',
            'lastWeeklyKey' => '',
        ];
    }

    private static function randomHex(int $bytes): string
    {
        try {
            return bin2hex(random_bytes(max(8, $bytes)));
        } catch (Throwable $e) {
            return sha1(uniqid('', true) . mt_rand());
        }
    }

    private static function sameIntSet(array $a, array $b): bool
    {
        $x = MailFlow_Util::parseIntList($a);
        $y = MailFlow_Util::parseIntList($b);
        sort($x);
        sort($y);
        return $x === $y;
    }

    private static function sameTagSet(array $a, array $b): bool
    {
        $x = [];
        foreach (MailFlow_Util::parseTagList($a) as $item) {
            $x[MailFlow_Util::lower($item)] = 1;
        }
        $y = [];
        foreach (MailFlow_Util::parseTagList($b) as $item) {
            $y[MailFlow_Util::lower($item)] = 1;
        }
        ksort($x);
        ksort($y);
        return $x === $y;
    }

    private static function touchJson(string $file, array $default): void
    {
        $path = self::path($file);
        if (is_file($path)) {
            return;
        }
        self::writeJson($file, $default);
    }

    private static function path(string $file): string
    {
        return self::DIR . '/' . $file;
    }

    private static function readJson(string $file, array $default): array
    {
        self::ensureReady();
        $path = self::path($file);
        if (!is_file($path)) {
            return $default;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return $default;
        }
        $decoded = MailFlow_Util::safeJsonDecode($raw, $default);
        return is_array($decoded) ? $decoded : $default;
    }

    private static function writeJson(string $file, array $data): void
    {
        self::ensureReady();
        $path = self::path($file);
        $bytes = @file_put_contents($path, MailFlow_Util::safeJsonEncode($data), LOCK_EX);
        if ($bytes === false) {
            self::debugError('write_json_fail', ['path' => $path]);
        }
    }

    private static function updateJson(string $file, array $default, callable $callback): array
    {
        self::ensureReady();
        $path = self::path($file);
        $fp = @fopen($path, 'c+');
        if (!$fp) {
            self::debugError('open_json_fail', ['path' => $path]);
            return $default;
        }
        if (!@flock($fp, LOCK_EX)) {
            self::debugError('lock_json_fail', ['path' => $path]);
            fclose($fp);
            return $default;
        }

        $raw = stream_get_contents($fp);
        $current = $default;
        if (is_string($raw) && trim($raw) !== '') {
            $current = MailFlow_Util::safeJsonDecode($raw, $default);
        }
        if (!is_array($current)) {
            $current = $default;
        }

        $next = $callback($current);
        if (!is_array($next)) {
            $next = $current;
        }

        if (!ftruncate($fp, 0)) {
            self::debugError('truncate_json_fail', ['path' => $path]);
        }
        rewind($fp);
        $written = fwrite($fp, MailFlow_Util::safeJsonEncode($next));
        if ($written === false) {
            self::debugError('write_json_stream_fail', ['path' => $path]);
        }
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        return $next;
    }

    private static function debugError(string $code, array $context = []): void
    {
        $prefix = '[MailFlow::Storage] ' . $code;
        if (empty($context)) {
            @error_log($prefix);
            return;
        }
        $ctx = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($ctx) || $ctx === '') {
            @error_log($prefix);
            return;
        }
        @error_log($prefix . ' ' . $ctx);
    }
}
