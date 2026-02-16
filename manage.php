<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

include 'common.php';
include 'header.php';
include 'menu.php';

require_once __DIR__ . '/Plugin.php';

$user->pass('administrator');

$cfg = MailFlow_Plugin::getConfig();
$subs = MailFlow_Storage::listSubscribers();
$queue = MailFlow_Storage::listQueue();
$stats = MailFlow_Storage::getStats();
$counts = MailFlow_Storage::getStatusCounts();
$sentRecords = MailFlow_Storage::listSentRecords(100);

$filterStatus = strtolower(trim((string) $request->get('status', 'all')));
$filterScope = strtolower(trim((string) $request->get('scope', 'all')));
$q = trim((string) $request->get('q', ''));
if (!in_array($filterStatus, ['all', 'pending', 'subscribed', 'unsubscribed', 'blacklisted'], true)) {
    $filterStatus = 'all';
}
if (!in_array($filterScope, ['all', 'site', 'category', 'tag'], true)) {
    $filterScope = 'all';
}

$filtered = [];
foreach ($subs as $sub) {
    if (!is_array($sub)) {
        continue;
    }
    $email = (string) ($sub['email'] ?? '');
    $status = (string) ($sub['status'] ?? '');
    $scope = (string) ($sub['scope'] ?? 'site');
    if ($filterStatus !== 'all' && $status !== $filterStatus) {
        continue;
    }
    if ($filterScope !== 'all' && $scope !== $filterScope) {
        continue;
    }
    if ($q !== '' && stripos($email . ' ' . $scope . ' ' . (string) ($sub['id'] ?? ''), $q) === false) {
        continue;
    }
    $filtered[] = $sub;
}

$baseUrl = Typecho_Common::url('extending.php?panel=MailFlow%2Fmanage.php', $options->adminUrl);
$actionUrl = $security->getIndex('/action/mailflow');
$msg = (string) $request->get('mf_msg', '');
$msgType = (string) $request->get('mf_type', 'success');
$transport = strtolower(trim((string) ($cfg['transport'] ?? 'smtp')));
$sendMode = strtolower(trim((string) ($cfg['sendMode'] ?? 'instant')));
$storagePath = MailFlow_Storage::storageDir();
$storageHealth = MailFlow_Storage::storageHealth();
$storageWritableOk = !empty($storageHealth['storageDirWritable'])
    && !empty($storageHealth['logDirWritable'])
    && !empty($storageHealth['subscribersWritable'])
    && !empty($storageHealth['queueWritable'])
    && !empty($storageHealth['stateWritable']);
$canSend = MailFlow_Mailer::canSend($cfg);
$templateStyle = MailFlow_Template::normalizeTemplateStyle((string) ($cfg['templateStyle'] ?? 'v3a'));
$templateStyleOptions = MailFlow_Template::templateStyleOptions();

function sm_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function mf_scope_label(string $scope, array $sub): string
{
    if ($scope === 'category') {
        $ids = MailFlow_Util::parseIntList($sub['categoryIds'] ?? []);
        return '分类：' . (empty($ids) ? '-' : implode(', ', $ids));
    }
    if ($scope === 'tag') {
        $tags = MailFlow_Util::parseTagList($sub['tags'] ?? []);
        return '标签：' . (empty($tags) ? '-' : implode(', ', $tags));
    }
    return '全站';
}

function mf_status_label(string $status): string
{
    $map = [
        'pending' => '待确认',
        'subscribed' => '已订阅',
        'unsubscribed' => '已退订',
        'blacklisted' => '黑名单',
    ];
    return $map[$status] ?? $status;
}

function mf_transport_label(string $transport): string
{
    $map = [
        'smtp' => 'SMTP',
        'mail' => 'PHP 内置 mail()',
        'sendgrid' => 'SendGrid 接口',
        'mailgun' => 'Mailgun 接口',
        'ses' => 'Amazon SES 接口',
    ];
    return $map[$transport] ?? $transport;
}

function mf_send_mode_label(string $mode): string
{
    $map = [
        'instant' => '即时发送',
        'daily' => '每日摘要',
        'weekly' => '每周周报',
    ];
    return $map[$mode] ?? $mode;
}

function mf_record_type_label(string $type): string
{
    $map = [
        'post_instant' => '新文章通知',
        'digest_daily' => '每日摘要',
        'digest_weekly' => '每周周报',
        'manual' => '手动群发',
    ];
    if ($type === '') {
        return '-';
    }
    return $map[$type] ?? $type;
}

function mf_log_action_label(string $action): string
{
    $map = [
        'send_ok' => '邮件发送成功',
        'send_fail' => '邮件发送失败',
        'confirm_mail_fail' => '确认邮件发送失败',
        'enqueue_post' => '文章通知入队',
        'enqueue_post_no_subscribers' => '文章无可发订阅者',
        'enqueue_digest' => '摘要通知入队',
        'enqueue_manual' => '手动群发入队',
        'digest_buffered' => '摘要暂存',
        'queue_send_disabled' => '发送未启用',
        'queue_rate_limited' => '触发发送限流',
        'queue_process_error' => '队列处理异常',
        'queue_cleared' => '已清空发送队列',
        'sent_records_cleared' => '已清除发送记录',
        'publish_flow_done' => '发布流程完成',
        'publish_sync_scan' => '发布同步扫描',
        'publish_sync_bootstrap' => '首次基线初始化',
        'publish_sync_error' => '发布同步异常',
        'publish_skip_status' => '发布跳过（状态）',
        'publish_skip_invalid_cid' => '发布跳过（CID无效）',
        'publish_skip_duplicate' => '发布跳过（重复）',
        'finish_publish_error' => '发布处理异常',
        'finish_comment_error' => '评论订阅异常',
        'save_config_patch_error' => '配置保存异常',
        'runtime_tick_force' => '强制运行轮询',
        'open' => '邮件打开',
        'click' => '邮件点击',
    ];
    return $map[$action] ?? $action;
}

function mf_log_key_label(string $key): string
{
    $map = [
        'cid' => '文章ID',
        'count' => '数量',
        'removed' => '移除数量',
        'tracked' => '基线数量',
        'pending' => '待处理',
        'enqueue' => '入队',
        'sent' => '成功',
        'failed' => '失败',
        'remaining' => '剩余',
        'mode' => '模式',
        'source' => '来源',
        'status' => '状态',
        'error' => '错误',
        'to' => '收件人',
        'type' => '类型',
        'attempts' => '重试',
        'transport' => '通道',
        'perMinute' => '每分钟上限',
        'perHour' => '每小时上限',
        'taskId' => '任务ID',
        'subscriberId' => '订阅者ID',
        'method' => '请求方法',
        'uri' => '请求地址',
        'admin' => '后台请求',
        'url' => '链接',
    ];
    return $map[$key] ?? $key;
}

function mf_log_parse_line(string $line, string $source): array
{
    $line = trim($line);
    $entry = [
        'source' => $source,
        'time' => '-',
        'ts' => 0,
        'action' => '',
        'actionLabel' => '-',
        'detail' => $line,
        'raw' => $line,
    ];

    if ($line === '') {
        return $entry;
    }

    if (!preg_match('/^\[([^\]]+)\]\s+([a-zA-Z0-9_]+)(?:\s+(\{.*\}))?$/u', $line, $m)) {
        return $entry;
    }

    $time = trim((string) ($m[1] ?? ''));
    $action = trim((string) ($m[2] ?? ''));
    $ctxRaw = trim((string) ($m[3] ?? ''));
    $ctx = [];
    if ($ctxRaw !== '') {
        $decoded = json_decode($ctxRaw, true);
        if (is_array($decoded)) {
            $ctx = $decoded;
        }
    }

    $detail = '';
    switch ($action) {
        case 'sent_records_cleared':
            $detail = '已清除 ' . (int) ($ctx['removed'] ?? 0) . ' 条发送记录';
            break;
        case 'queue_cleared':
            $detail = '已清空 ' . (int) ($ctx['removed'] ?? 0) . ' 条队列任务';
            break;
        case 'publish_sync_bootstrap':
            $detail = '建立初始基线：' . (int) ($ctx['tracked'] ?? 0) . ' 篇文章';
            break;
        case 'publish_sync_scan':
            $detail = '扫描到 ' . (int) ($ctx['pending'] ?? 0) . ' 篇，入队 ' . (int) ($ctx['enqueue'] ?? 0) . ' 条';
            break;
        case 'enqueue_post':
            $detail = '文章 #' . (int) ($ctx['cid'] ?? 0) . ' 入队 ' . (int) ($ctx['count'] ?? 0) . ' 条';
            break;
        case 'enqueue_post_no_subscribers':
            $detail = '文章 #' . (int) ($ctx['cid'] ?? 0) . ' 无可发送订阅者';
            break;
        case 'publish_flow_done':
            $detail = '文章 #' . (int) ($ctx['cid'] ?? 0)
                . ' 入队 ' . (int) ($ctx['enqueue'] ?? 0)
                . '，成功 ' . (int) ($ctx['sent'] ?? 0)
                . '，失败 ' . (int) ($ctx['failed'] ?? 0)
                . '，剩余 ' . (int) ($ctx['remaining'] ?? 0);
            break;
        case 'send_ok':
            $detail = '发送至 ' . (string) ($ctx['to'] ?? '-') . ' 成功';
            break;
        case 'send_fail':
            $detail = '发送至 ' . (string) ($ctx['to'] ?? '-') . ' 失败：' . (string) ($ctx['error'] ?? '-');
            break;
        case 'queue_send_disabled':
            $detail = '发送未启用或配置不完整（通道：' . (string) ($ctx['transport'] ?? '-') . '）';
            break;
        case 'queue_rate_limited':
            $detail = '触发限流（每分钟 ' . (int) ($ctx['perMinute'] ?? 0) . ' / 每小时 ' . (int) ($ctx['perHour'] ?? 0) . '）';
            break;
        case 'runtime_tick_force':
            $detail = '强制运行：' . (string) ($ctx['method'] ?? '') . ' ' . (string) ($ctx['uri'] ?? '');
            break;
        default:
            if (!empty($ctx)) {
                $parts = [];
                foreach ($ctx as $k => $v) {
                    if (is_array($v)) {
                        $v = implode(',', $v);
                    }
                    if (is_bool($v)) {
                        $v = $v ? '1' : '0';
                    }
                    $parts[] = mf_log_key_label((string) $k) . '：' . (string) $v;
                }
                $detail = implode('；', $parts);
            } else {
                $detail = '-';
            }
            break;
    }

    $entry['time'] = $time !== '' ? $time : '-';
    $entry['ts'] = $time !== '' ? (int) strtotime($time) : 0;
    $entry['action'] = $action;
    $entry['actionLabel'] = mf_log_action_label($action);
    $entry['detail'] = $detail;

    return $entry;
}

$parsedLogs = [];
$previewLogs = [
    'event.log' => MailFlow_Storage::readLog('event.log', 20),
    'send.log' => MailFlow_Storage::readLog('send.log', 20),
];
foreach ($previewLogs as $source => $lines) {
    foreach ($lines as $line) {
        if (!is_string($line) || trim($line) === '') {
            continue;
        }
        $parsedLogs[] = mf_log_parse_line($line, $source);
    }
}
usort($parsedLogs, function (array $a, array $b): int {
    return (int) ($b['ts'] ?? 0) <=> (int) ($a['ts'] ?? 0);
});
if (count($parsedLogs) > 30) {
    $parsedLogs = array_slice($parsedLogs, 0, 30);
}
?>

<style>
.sm-wrap,.sm-wrap *{box-sizing:border-box}
.sm-wrap{--sm-bg:#f6f9ff;--sm-card:#ffffff;--sm-line:#dfe7f5;--sm-text:#223049;--sm-muted:#5c6b84;--sm-primary:#2557d6;--sm-ok:#188f4b;--sm-bad:#d44646;color:var(--sm-text)}
.sm-stack{display:flex;flex-direction:column;gap:14px;padding:18px}
.sm-banner{padding:14px 16px;border:1px solid var(--sm-line);border-radius:12px;background:linear-gradient(130deg,#f9fbff,#eef3ff)}
.sm-banner h2{margin:0 0 4px;font-size:18px}
.sm-banner p{margin:0;color:var(--sm-muted);font-size:13px;line-height:1.7}
.sm-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.sm-card{background:var(--sm-card);border:1px solid var(--sm-line);border-radius:12px;padding:14px;box-shadow:0 1px 2px rgba(35,72,164,.06)}
.sm-k{font-size:12px;color:var(--sm-muted)}
.sm-v{font-size:24px;font-weight:700;line-height:1.2;margin-top:4px}
.sm-title{font-size:15px;font-weight:700;margin:0 0 10px}
.sm-row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.sm-row input[type="text"],.sm-row input[type="number"],.sm-row input[type="email"],.sm-row select,.sm-area{border:1px solid var(--sm-line);border-radius:8px;padding:8px 10px;background:#fff;color:var(--sm-text)}
.sm-row input[type="text"],.sm-row input[type="number"],.sm-row input[type="email"],.sm-row select{height:34px}
.sm-row input[type="text"],.sm-row input[type="number"],.sm-row input[type="email"],.sm-row select{min-width:160px}
.sm-area{width:100%;min-height:140px;line-height:1.6}
.sm-btn{display:inline-flex;align-items:center;justify-content:center;height:34px;padding:0 12px;border:1px solid var(--sm-line);border-radius:8px;background:#fff;color:var(--sm-text);line-height:1;font-size:13px;text-decoration:none;vertical-align:middle;cursor:pointer}
.sm-btn.primary{background:var(--sm-primary);border-color:var(--sm-primary);color:#fff}
.sm-btn.danger{border-color:#f3c7c7;color:var(--sm-bad)}
.sm-btn.soft{border-color:#c9d6f5;border-radius:999px;background:linear-gradient(180deg,#fff,#f2f6ff);color:#25438f;font-weight:600}
.sm-btn.soft:hover{background:linear-gradient(180deg,#fff,#eaf1ff)}
.sm-row form{margin:0}
.sm-template-bar{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.sm-template-select{height:34px;min-width:240px;padding:0 32px 0 12px;border:1px solid var(--sm-line);border-radius:10px;background:#fff;color:var(--sm-text);font-size:13px;line-height:1;appearance:none;background-image:linear-gradient(45deg,transparent 50%,#6a7da8 50%),linear-gradient(135deg,#6a7da8 50%,transparent 50%);background-position:calc(100% - 16px) 14px,calc(100% - 10px) 14px;background-size:6px 6px,6px 6px;background-repeat:no-repeat}
.sm-template-hint{margin-top:8px;color:var(--sm-muted);font-size:12px;line-height:1.7}
.sm-note{padding:10px 12px;border-radius:8px;border:1px solid var(--sm-line);font-size:13px}
.sm-note.ok{background:rgba(24,143,75,.08);border-color:rgba(24,143,75,.25)}
.sm-note.bad{background:rgba(212,70,70,.08);border-color:rgba(212,70,70,.25)}
.sm-table-wrap{overflow:auto}
.sm-table{width:100%;border-collapse:collapse;background:#fff;border-radius:12px;overflow:hidden}
.sm-table th,.sm-table td{border-bottom:1px solid var(--sm-line);padding:10px 12px;font-size:13px;text-align:left;vertical-align:top}
.sm-table th{background:#f2f6ff;color:var(--sm-muted);font-weight:600}
.sm-table tr:last-child td{border-bottom:0}
.sm-code{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;background:#eef2ff;padding:2px 6px;border-radius:6px}
.sm-cert{white-space:pre-wrap;background:#f8faff;border:1px dashed var(--sm-line);border-radius:10px;padding:12px;font-size:12px;line-height:1.7}
.sm-log-src{display:inline-flex;align-items:center;height:20px;padding:0 8px;border:1px solid #d6def3;border-radius:999px;background:#f4f7ff;color:#3a4f86;font-size:11px;line-height:1}
@media (max-width: 960px){.sm-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width: 680px){.sm-grid{grid-template-columns:1fr}.sm-stack{padding:14px}}
</style>

<main class="main">
    <div class="body container sm-wrap">
        <?php include 'page-title.php'; ?>
        <div class="typecho-page-main" role="main">
            <div class="sm-stack">
                <section class="sm-banner">
                    <h2>MailFlow 管理中心</h2>
                    <p>邮件订阅、双重确认、队列发送、日志统计与批量管理。功能清单：<span class="sm-code"><?php echo sm_h(__DIR__ . '/FEATURES.md'); ?></span></p>
                </section>

                <?php if ($msg !== ''): ?>
                    <div class="sm-note <?php echo $msgType === 'error' ? 'bad' : 'ok'; ?>"><?php echo sm_h($msg); ?></div>
                <?php endif; ?>

                <section class="sm-grid">
                    <article class="sm-card"><div class="sm-k">总订阅</div><div class="sm-v"><?php echo (int) ($counts['total'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">已订阅</div><div class="sm-v"><?php echo (int) ($counts['subscribed'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">待确认</div><div class="sm-v"><?php echo (int) ($counts['pending'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">待发队列</div><div class="sm-v"><?php echo count($queue); ?></div></article>
                </section>

                <section class="sm-grid">
                    <article class="sm-card"><div class="sm-k">发送成功</div><div class="sm-v"><?php echo (int) ($stats['sentSuccess'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">发送失败</div><div class="sm-v"><?php echo (int) ($stats['sentFailed'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">打开次数</div><div class="sm-v"><?php echo (int) ($stats['openCount'] ?? 0); ?></div></article>
                    <article class="sm-card"><div class="sm-k">点击次数</div><div class="sm-v"><?php echo (int) ($stats['clickCount'] ?? 0); ?></div></article>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">运行状态</h3>
                    <div class="sm-row">
                        <span class="sm-code">发信通道：<?php echo sm_h(mf_transport_label($transport)); ?></span>
                        <span class="sm-code">发送模式：<?php echo sm_h(mf_send_mode_label($sendMode)); ?></span>
                        <span class="sm-code">发送能力：<?php echo $canSend ? '可用' : '未配置'; ?></span>
                        <span class="sm-code">存储可写：<?php echo $storageWritableOk ? '正常' : '异常'; ?></span>
                    </div>
                    <div class="sm-row" style="margin-top:10px">
                        <div class="sm-cert"><?php echo sm_h(
                            '存储目录：' . $storagePath . PHP_EOL
                            . '目录可写=' . (!empty($storageHealth['storageDirWritable']) ? '1' : '0')
                            . '，日志目录可写=' . (!empty($storageHealth['logDirWritable']) ? '1' : '0') . PHP_EOL
                            . 'subscribers.json 可写=' . (!empty($storageHealth['subscribersWritable']) ? '1' : '0')
                            . '，queue.json 可写=' . (!empty($storageHealth['queueWritable']) ? '1' : '0')
                            . '，state.json 可写=' . (!empty($storageHealth['stateWritable']) ? '1' : '0') . PHP_EOL
                            . '队列批次=' . (int) ($cfg['queueBatch'] ?? 5)
                            . '，发布批次=' . (int) ($cfg['publishBatch'] ?? 20)
                            . '，失败重试=' . (int) ($cfg['maxRetries'] ?? 3)
                            . '，每分钟上限=' . (int) ($cfg['ratePerMinute'] ?? 20)
                            . '，每小时上限=' . (int) ($cfg['ratePerHour'] ?? 300)
                        ); ?></div>
                    </div>
                    <?php if (!$storageWritableOk): ?>
                        <div class="sm-note bad" style="margin-top:10px">存储目录不可写，队列与日志无法落盘。请检查 <code><?php echo sm_h($storagePath); ?></code> 及其子目录权限。</div>
                    <?php endif; ?>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">邮件模板样式</h3>
                    <form method="post" action="<?php echo sm_h($actionUrl); ?>" class="sm-template-bar">
                        <input type="hidden" name="do" value="admin_apply_template_style">
                        <select name="template_style" class="sm-template-select">
                            <?php foreach ($templateStyleOptions as $styleValue => $styleLabel): ?>
                                <option value="<?php echo sm_h((string) $styleValue); ?>"<?php echo $templateStyle === (string) $styleValue ? ' selected' : ''; ?>>
                                    <?php echo sm_h((string) $styleLabel); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="sm-btn primary">应用样式</button>
                    </form>
                    <div class="sm-template-hint">应用后将覆盖以下模板：确认邮件、欢迎邮件、新文章通知、每日摘要、每周周报、手动群发。</div>
                    <div class="sm-row" style="margin-top:10px">
                        <span class="sm-code">当前样式：<?php echo sm_h((string) ($templateStyleOptions[$templateStyle] ?? $templateStyle)); ?></span>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">快捷操作</h3>
                    <div class="sm-row">
                        <form method="post" action="<?php echo sm_h($actionUrl); ?>" class="sm-row">
                            <input type="hidden" name="do" value="admin_run_queue">
                            <input type="number" name="limit" value="100" min="1" step="1" style="width:96px">
                            <button type="submit" class="sm-btn primary">立即执行队列</button>
                        </form>

                        <form method="post" action="<?php echo sm_h($actionUrl); ?>" class="sm-row">
                            <input type="hidden" name="do" value="admin_test_mail">
                            <input type="email" name="email" placeholder="测试邮箱" required>
                            <button type="submit" class="sm-btn">发送测试邮件</button>
                        </form>

                        <form method="get" action="<?php echo sm_h($actionUrl); ?>" class="sm-row">
                            <input type="hidden" name="do" value="admin_export_csv">
                            <button type="submit" class="sm-btn soft">导出 CSV</button>
                        </form>

                        <form method="post" action="<?php echo sm_h($actionUrl); ?>" class="sm-row" onsubmit="return confirm('确认清空当前发送队列吗？');">
                            <input type="hidden" name="do" value="admin_clear_queue">
                            <button type="submit" class="sm-btn danger">清空发送队列</button>
                        </form>

                        <form method="post" action="<?php echo sm_h($actionUrl); ?>" class="sm-row" onsubmit="return confirm('确认清理发送/事件/打开/点击日志吗？');">
                            <input type="hidden" name="do" value="admin_clear_logs">
                            <button type="submit" class="sm-btn danger">清理日志</button>
                        </form>

                        <form method="post" action="<?php echo sm_h($actionUrl); ?>" class="sm-row" onsubmit="return confirm('确认清除最近发送记录吗？');">
                            <input type="hidden" name="do" value="admin_clear_sent_records">
                            <button type="submit" class="sm-btn danger">清除发送记录</button>
                        </form>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">新增订阅者</h3>
                    <form method="post" action="<?php echo sm_h($actionUrl); ?>">
                        <input type="hidden" name="do" value="admin_add_subscriber">
                        <div class="sm-row">
                            <input type="email" name="email" placeholder="邮箱地址" required>
                            <select name="status">
                                <option value="subscribed">已订阅</option>
                                <option value="pending">待确认</option>
                                <option value="unsubscribed">已退订</option>
                                <option value="blacklisted">黑名单</option>
                            </select>
                            <select name="scope">
                                <option value="site">全站</option>
                                <option value="category">分类</option>
                                <option value="tag">标签</option>
                            </select>
                        </div>
                        <div class="sm-row" style="margin-top:10px">
                            <input type="text" name="category_ids" placeholder="分类编号，逗号分隔（仅分类订阅时填写）" style="flex:1 1 300px;min-width:300px">
                            <input type="text" name="tags" placeholder="标签，逗号分隔（仅标签订阅时填写）" style="flex:1 1 300px;min-width:300px">
                        </div>
                        <div class="sm-row" style="margin-top:10px">
                            <button type="submit" class="sm-btn primary">保存</button>
                        </div>
                    </form>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">手动群发</h3>
                    <form method="post" action="<?php echo sm_h($actionUrl); ?>">
                        <input type="hidden" name="do" value="admin_manual_send">
                        <div class="sm-row">
                            <input type="text" name="subject" placeholder="邮件标题" required style="flex:1 1 420px;min-width:260px">
                        </div>
                        <div class="sm-row" style="margin-top:10px">
                            <textarea class="sm-area" name="content" placeholder="支持基础 HTML 内容" required></textarea>
                        </div>
                        <div class="sm-row" style="margin-top:10px">
                            <input type="text" name="subscriber_ids[]" placeholder="可选：仅发指定订阅者编号（留空则全体已订阅）" style="flex:1 1 420px;min-width:260px">
                            <button type="submit" class="sm-btn primary">写入发送队列</button>
                        </div>
                    </form>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">CSV 导入</h3>
                    <form method="post" action="<?php echo sm_h($actionUrl); ?>">
                        <input type="hidden" name="do" value="admin_import_csv">
                        <div class="sm-row">
                            <textarea class="sm-area" name="csv_text" placeholder="粘贴 CSV（至少包含邮箱列）"></textarea>
                        </div>
                        <div class="sm-row" style="margin-top:10px">
                            <button type="submit" class="sm-btn">导入 CSV</button>
                        </div>
                    </form>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">订阅者管理</h3>
                    <form method="get" class="sm-row">
                        <input type="hidden" name="panel" value="MailFlow/manage.php">
                        <input type="text" name="q" value="<?php echo sm_h($q); ?>" placeholder="搜索邮箱/编号">
                        <select name="status">
                            <option value="all"<?php echo $filterStatus === 'all' ? ' selected' : ''; ?>>全部状态</option>
                            <option value="pending"<?php echo $filterStatus === 'pending' ? ' selected' : ''; ?>>待确认</option>
                            <option value="subscribed"<?php echo $filterStatus === 'subscribed' ? ' selected' : ''; ?>>已订阅</option>
                            <option value="unsubscribed"<?php echo $filterStatus === 'unsubscribed' ? ' selected' : ''; ?>>已退订</option>
                            <option value="blacklisted"<?php echo $filterStatus === 'blacklisted' ? ' selected' : ''; ?>>黑名单</option>
                        </select>
                        <select name="scope">
                            <option value="all"<?php echo $filterScope === 'all' ? ' selected' : ''; ?>>全部范围</option>
                            <option value="site"<?php echo $filterScope === 'site' ? ' selected' : ''; ?>>全站</option>
                            <option value="category"<?php echo $filterScope === 'category' ? ' selected' : ''; ?>>分类</option>
                            <option value="tag"<?php echo $filterScope === 'tag' ? ' selected' : ''; ?>>标签</option>
                        </select>
                        <button class="sm-btn primary" type="submit">筛选</button>
                        <button class="sm-btn" type="button" onclick="window.location.href='<?php echo sm_h($baseUrl); ?>'">重置</button>
                    </form>

                    <div class="sm-table-wrap" style="margin-top:12px">
                        <table class="sm-table">
                            <thead>
                            <tr>
                                <th>编号</th>
                                <th>邮箱</th>
                                <th>订阅范围</th>
                                <th>状态</th>
                                <th>更新时间</th>
                                <th>操作</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($filtered)): ?>
                                <tr><td colspan="6">暂无记录</td></tr>
                            <?php else: ?>
                                <?php foreach ($filtered as $sub): ?>
                                    <?php
                                    $id = (string) ($sub['id'] ?? '');
                                    $status = (string) ($sub['status'] ?? 'pending');
                                    $scope = (string) ($sub['scope'] ?? 'site');
                                    ?>
                                    <tr>
                                        <td><span class="sm-code"><?php echo sm_h(substr($id, 0, 12)); ?></span></td>
                                        <td><span class="sm-code"><?php echo sm_h((string) ($sub['email'] ?? '')); ?></span></td>
                                        <td><?php echo sm_h(mf_scope_label($scope, $sub)); ?></td>
                                        <td><?php echo sm_h(mf_status_label($status)); ?></td>
                                        <td><?php echo sm_h(MailFlow_Util::formatTime((int) ($sub['updatedAt'] ?? 0))); ?></td>
                                        <td>
                                            <div class="sm-row">
                                                <form method="post" action="<?php echo sm_h($actionUrl); ?>" class="sm-row">
                                                    <input type="hidden" name="do" value="admin_update_status">
                                                    <input type="hidden" name="id" value="<?php echo sm_h($id); ?>">
                                                    <select name="status">
                                                        <option value="pending"<?php echo $status === 'pending' ? ' selected' : ''; ?>>待确认</option>
                                                        <option value="subscribed"<?php echo $status === 'subscribed' ? ' selected' : ''; ?>>已订阅</option>
                                                        <option value="unsubscribed"<?php echo $status === 'unsubscribed' ? ' selected' : ''; ?>>已退订</option>
                                                        <option value="blacklisted"<?php echo $status === 'blacklisted' ? ' selected' : ''; ?>>黑名单</option>
                                                    </select>
                                                    <button type="submit" class="sm-btn">更新</button>
                                                </form>
                                                <form method="post" action="<?php echo sm_h($actionUrl); ?>">
                                                    <input type="hidden" name="do" value="admin_delete">
                                                    <input type="hidden" name="id" value="<?php echo sm_h($id); ?>">
                                                    <button type="submit" class="sm-btn danger" onclick="return confirm('确认删除该订阅者？');">删除</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">最近发送记录</h3>
                    <div class="sm-table-wrap">
                        <table class="sm-table">
                            <thead>
                            <tr>
                                <th>时间</th>
                                <th>收件人</th>
                                <th>类型</th>
                                <th>打开</th>
                                <th>点击</th>
                                <th>标题</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($sentRecords)): ?>
                                <tr><td colspan="6">暂无发送记录</td></tr>
                            <?php else: ?>
                                <?php foreach ($sentRecords as $row): ?>
                                    <tr>
                                        <td><?php echo sm_h(MailFlow_Util::formatTime((int) ($row['time'] ?? 0))); ?></td>
                                        <td><span class="sm-code"><?php echo sm_h((string) ($row['to'] ?? '')); ?></span></td>
                                        <td><?php echo sm_h(mf_record_type_label((string) ($row['type'] ?? ''))); ?></td>
                                        <td><?php echo (int) ($row['openCount'] ?? 0); ?></td>
                                        <td><?php echo (int) ($row['clickCount'] ?? 0); ?></td>
                                        <td><?php echo sm_h((string) ($row['subject'] ?? '')); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="sm-card">
                    <h3 class="sm-title">日志预览</h3>
                    <div class="sm-row">
                        <span class="sm-code">发送日志（send.log）</span>
                        <span class="sm-code">事件日志（event.log）</span>
                    </div>
                    <div class="sm-table-wrap" style="margin-top:10px">
                        <table class="sm-table">
                            <thead>
                            <tr>
                                <th>时间</th>
                                <th>来源</th>
                                <th>事件</th>
                                <th>说明</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (empty($parsedLogs)): ?>
                                <tr><td colspan="4">暂无日志</td></tr>
                            <?php else: ?>
                                <?php foreach ($parsedLogs as $log): ?>
                                    <tr>
                                        <td><?php echo sm_h((string) ($log['time'] ?? '-')); ?></td>
                                        <td><span class="sm-log-src"><?php echo sm_h((string) ($log['source'] ?? '-')); ?></span></td>
                                        <td><?php echo sm_h((string) ($log['actionLabel'] ?? '-')); ?></td>
                                        <td><?php echo sm_h((string) ($log['detail'] ?? '-')); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </div>
    </div>
</main>

<?php include 'footer.php'; ?>
