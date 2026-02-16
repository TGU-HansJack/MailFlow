<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/Template.php';

class MailFlow_Queue
{
    public static function enqueuePost(array $cfg, array $post): int
    {
        $mode = MailFlow_Util::parseSendMode((string) ($cfg['sendMode'] ?? 'instant'));
        if ($mode !== 'instant') {
            MailFlow_Storage::appendDigestPost($post);
            MailFlow_Storage::appendLog('event.log', 'digest_buffered', [
                'mode' => $mode,
                'cid' => (int) ($post['cid'] ?? 0),
            ]);
            return 0;
        }

        $subs = MailFlow_Storage::listEligibleSubscribers(
            (array) ($post['categoryIds'] ?? []),
            (array) ($post['tags'] ?? [])
        );
        if (empty($subs)) {
            MailFlow_Storage::appendLog('event.log', 'enqueue_post_no_subscribers', [
                'cid' => (int) ($post['cid'] ?? 0),
                'scope' => 'eligible_subscribed',
            ]);
        }

        $tasks = [];
        foreach ($subs as $subscriber) {
            $task = self::makePostTask($cfg, $subscriber, $post);
            if ($task !== null) {
                $tasks[] = $task;
            }
        }

        $count = MailFlow_Storage::enqueue($tasks);
        if ($count > 0) {
            MailFlow_Storage::appendLog('event.log', 'enqueue_post', [
                'cid' => (int) ($post['cid'] ?? 0),
                'count' => $count,
            ]);
        }
        return $count;
    }

    public static function dispatchDigestIfDue(array $cfg): int
    {
        $mode = MailFlow_Util::parseSendMode((string) ($cfg['sendMode'] ?? 'instant'));
        if ($mode === 'instant') {
            return 0;
        }

        $state = MailFlow_Storage::getDigestState();
        $pending = (array) ($state['pending'] ?? []);
        if (empty($pending)) {
            return 0;
        }

        $hour = (int) date('G');
        $digestHour = max(0, min(23, (int) ($cfg['digestHour'] ?? 8)));
        if ($hour < $digestHour) {
            return 0;
        }

        $dailyKey = date('Y-m-d');
        $weeklyKey = date('o-W');
        if ($mode === 'daily' && (string) ($state['lastDailyKey'] ?? '') === $dailyKey) {
            return 0;
        }
        if ($mode === 'weekly' && (string) ($state['lastWeeklyKey'] ?? '') === $weeklyKey) {
            return 0;
        }

        $subs = MailFlow_Storage::listSubscribers();
        $tasks = [];
        foreach ($subs as $subscriber) {
            if (!is_array($subscriber) || (string) ($subscriber['status'] ?? '') !== 'subscribed') {
                continue;
            }
            $matchedPosts = self::matchPostsForSubscriber($subscriber, $pending);
            if (empty($matchedPosts)) {
                continue;
            }

            $taskId = self::randomHex(16);
            $tracking = self::buildTracking(
                $taskId,
                (string) ($subscriber['id'] ?? ''),
                (string) ($subscriber['unsubscribeToken'] ?? ''),
                (string) ($matchedPosts[0]['permalink'] ?? '')
            );
            $mail = MailFlow_Template::makeDigest($cfg, $subscriber, $matchedPosts, $tracking, $mode);
            $tasks[] = self::makeTaskBase(
                $taskId,
                $subscriber,
                $mail['subject'],
                $mail['html'],
                $mail['text'],
                $mode === 'weekly' ? 'digest_weekly' : 'digest_daily',
                ['postCount' => count($matchedPosts)]
            );
        }

        $count = MailFlow_Storage::enqueue($tasks);
        if ($count <= 0) {
            return 0;
        }

        $state['pending'] = [];
        if ($mode === 'daily') {
            $state['lastDailyKey'] = $dailyKey;
        } else {
            $state['lastWeeklyKey'] = $weeklyKey;
        }
        MailFlow_Storage::setDigestState($state);
        MailFlow_Storage::appendLog('event.log', 'enqueue_digest', ['mode' => $mode, 'count' => $count]);

        return $count;
    }

    public static function enqueueManual(array $cfg, string $subject, string $contentHtml, array $subscriberIds = []): int
    {
        $subject = MailFlow_Util::sanitizeHeaderText($subject, 200);
        if ($subject === '') {
            return 0;
        }

        $contentHtml = MailFlow_Util::sanitizeHtml($contentHtml);
        if ($contentHtml === '') {
            return 0;
        }

        $targets = [];
        $idSet = [];
        foreach ($subscriberIds as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $idSet[$id] = 1;
            }
        }

        foreach (MailFlow_Storage::listSubscribers() as $subscriber) {
            if (!is_array($subscriber) || (string) ($subscriber['status'] ?? '') !== 'subscribed') {
                continue;
            }
            if (!empty($idSet) && !isset($idSet[(string) ($subscriber['id'] ?? '')])) {
                continue;
            }
            $targets[] = $subscriber;
        }

        $tasks = [];
        foreach ($targets as $subscriber) {
            $taskId = self::randomHex(16);
            $tracking = self::buildTracking(
                $taskId,
                (string) ($subscriber['id'] ?? ''),
                (string) ($subscriber['unsubscribeToken'] ?? ''),
                (string) Helper::options()->siteUrl
            );
            $mail = MailFlow_Template::makeManual($cfg, $subscriber, $subject, $contentHtml, $tracking);
            $tasks[] = self::makeTaskBase($taskId, $subscriber, $mail['subject'], $mail['html'], $mail['text'], 'manual', []);
        }

        $count = MailFlow_Storage::enqueue($tasks);
        if ($count > 0) {
            MailFlow_Storage::appendLog('event.log', 'enqueue_manual', ['count' => $count]);
        }
        return $count;
    }

    public static function process(array $cfg, int $limit): array
    {
        $limit = max(1, $limit);
        self::dispatchDigestIfDue($cfg);

        if (!MailFlow_Mailer::canSend($cfg)) {
            MailFlow_Storage::appendLog('event.log', 'queue_send_disabled', [
                'transport' => (string) ($cfg['transport'] ?? 'smtp'),
            ]);
            return [
                'sent' => 0,
                'failed' => 0,
                'remaining' => count(MailFlow_Storage::listQueue()),
                'disabled' => true,
            ];
        }

        $rateAllowed = MailFlow_Storage::allowedByRate(
            max(1, (int) ($cfg['ratePerMinute'] ?? 20)),
            max(1, (int) ($cfg['ratePerHour'] ?? 300))
        );
        if ($rateAllowed <= 0) {
            MailFlow_Storage::appendLog('event.log', 'queue_rate_limited', [
                'perMinute' => max(1, (int) ($cfg['ratePerMinute'] ?? 20)),
                'perHour' => max(1, (int) ($cfg['ratePerHour'] ?? 300)),
            ]);
            return [
                'sent' => 0,
                'failed' => 0,
                'remaining' => count(MailFlow_Storage::listQueue()),
                'rateLimited' => true,
            ];
        }

        $maxRetry = max(1, (int) ($cfg['maxRetries'] ?? 3));
        $budget = min($limit, $rateAllowed);
        $sent = 0;
        $failed = 0;
        $now = time();

        MailFlow_Storage::updateQueue(function (array $queue) use ($cfg, $maxRetry, $budget, $now, &$sent, &$failed) {
            $out = [];
            $used = 0;
            foreach ($queue as $task) {
                if (!is_array($task)) {
                    continue;
                }

                if ($used >= $budget) {
                    $out[] = $task;
                    continue;
                }

                $nextTryAt = (int) ($task['nextTryAt'] ?? 0);
                if ($nextTryAt > $now) {
                    $out[] = $task;
                    continue;
                }

                $to = trim((string) ($task['to'] ?? ''));
                $subject = (string) ($task['subject'] ?? '');
                $html = (string) ($task['html'] ?? '');
                $text = (string) ($task['text'] ?? '');
                if (!MailFlow_Util::isValidEmail($to) || $subject === '' || $html === '') {
                    $failed++;
                    continue;
                }

                $res = MailFlow_Mailer::send($cfg, $to, $subject, $html, $text);
                $used++;
                MailFlow_Storage::registerSendResult((bool) ($res['ok'] ?? false));

                if (!($res['ok'] ?? false)) {
                    $attempts = (int) ($task['attempts'] ?? 0) + 1;
                    if ($attempts <= $maxRetry) {
                        $task['attempts'] = $attempts;
                        $task['nextTryAt'] = $now + min(3600, 60 * (2 ** max(0, $attempts - 1)));
                        $task['lastError'] = (string) ($res['error'] ?? '发送失败');
                        $out[] = $task;
                    }
                    $failed++;
                    MailFlow_Storage::appendLog('send.log', 'send_fail', [
                        'taskId' => (string) ($task['id'] ?? ''),
                        'to' => $to,
                        'error' => (string) ($res['error'] ?? 'unknown'),
                        'attempts' => $attempts ?? 1,
                    ]);
                    continue;
                }

                $sent++;
                MailFlow_Storage::addSentRecord([
                    'taskId' => (string) ($task['id'] ?? ''),
                    'subscriberId' => (string) ($task['subscriberId'] ?? ''),
                    'type' => (string) ($task['type'] ?? ''),
                    'to' => $to,
                    'subject' => $subject,
                    'time' => $now,
                    'status' => 'sent',
                    'openCount' => 0,
                    'clickCount' => 0,
                ]);
                MailFlow_Storage::appendLog('send.log', 'send_ok', [
                    'taskId' => (string) ($task['id'] ?? ''),
                    'to' => $to,
                    'type' => (string) ($task['type'] ?? ''),
                ]);
            }
            return $out;
        });

        return [
            'sent' => $sent,
            'failed' => $failed,
            'remaining' => count(MailFlow_Storage::listQueue()),
        ];
    }

    private static function makePostTask(array $cfg, array $subscriber, array $post): ?array
    {
        $taskId = self::randomHex(16);
        $tracking = self::buildTracking(
            $taskId,
            (string) ($subscriber['id'] ?? ''),
            (string) ($subscriber['unsubscribeToken'] ?? ''),
            (string) ($post['permalink'] ?? '')
        );
        $mail = MailFlow_Template::makePost($cfg, $subscriber, $post, $tracking);
        if ($mail['subject'] === '' || $mail['html'] === '') {
            return null;
        }

        return self::makeTaskBase(
            $taskId,
            $subscriber,
            $mail['subject'],
            $mail['html'],
            $mail['text'],
            'post_instant',
            ['cid' => (int) ($post['cid'] ?? 0)]
        );
    }

    private static function makeTaskBase(
        string $taskId,
        array $subscriber,
        string $subject,
        string $html,
        string $text,
        string $type,
        array $meta
    ): array {
        return [
            'id' => $taskId,
            'subscriberId' => (string) ($subscriber['id'] ?? ''),
            'to' => (string) ($subscriber['email'] ?? ''),
            'subject' => MailFlow_Util::sanitizeHeaderText($subject, 220),
            'html' => MailFlow_Util::sanitizeHtml($html),
            'text' => trim($text),
            'type' => $type,
            'meta' => $meta,
            'attempts' => 0,
            'nextTryAt' => 0,
            'createdAt' => time(),
        ];
    }

    private static function buildTracking(string $taskId, string $subscriberId, string $unsubscribeToken, string $targetUrl): array
    {
        $pixelSig = MailFlow_Util::trackingSignature('open', $taskId, $subscriberId, '');
        $pixelUrl = MailFlow_Util::actionUrl([
            'do' => 'open',
            'tid' => $taskId,
            'sid' => $subscriberId,
            's' => $pixelSig,
        ]);

        $clickSig = MailFlow_Util::trackingSignature('click', $taskId, $subscriberId, $targetUrl);
        $clickUrl = MailFlow_Util::actionUrl([
            'do' => 'click',
            'tid' => $taskId,
            'sid' => $subscriberId,
            'u' => $targetUrl,
            's' => $clickSig,
        ]);

        $unsubscribeUrl = MailFlow_Util::actionUrl([
            'do' => 'unsubscribe',
            'token' => $unsubscribeToken,
        ]);

        return [
            'pixelUrl' => $pixelUrl,
            'readUrl' => $clickUrl,
            'unsubscribeUrl' => $unsubscribeUrl,
        ];
    }

    private static function matchPostsForSubscriber(array $subscriber, array $posts): array
    {
        $scope = (string) ($subscriber['scope'] ?? 'site');
        if ($scope === 'site') {
            return $posts;
        }

        $matched = [];
        if ($scope === 'category') {
            $watch = MailFlow_Util::parseIntList($subscriber['categoryIds'] ?? []);
            foreach ($posts as $post) {
                $cats = MailFlow_Util::parseIntList($post['categoryIds'] ?? []);
                if (!empty(array_intersect($watch, $cats))) {
                    $matched[] = $post;
                }
            }
            return $matched;
        }

        if ($scope === 'tag') {
            $watchSet = [];
            foreach (MailFlow_Util::parseTagList($subscriber['tags'] ?? []) as $tag) {
                $watchSet[MailFlow_Util::lower($tag)] = 1;
            }
            foreach ($posts as $post) {
                foreach (MailFlow_Util::parseTagList($post['tags'] ?? []) as $tag) {
                    if (isset($watchSet[MailFlow_Util::lower($tag)])) {
                        $matched[] = $post;
                        break;
                    }
                }
            }
        }

        return $matched;
    }

    private static function randomHex(int $bytes): string
    {
        try {
            return bin2hex(random_bytes(max(8, $bytes)));
        } catch (Throwable $e) {
            return sha1(uniqid('', true) . mt_rand());
        }
    }
}
