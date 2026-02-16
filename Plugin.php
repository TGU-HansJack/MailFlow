<?php
/**
 * MailFlow：为 Typecho 提供邮箱订阅、文章自动推送与读者通知的完整邮件订阅系统
 *
 * @package MailFlow
 * @author HansJack
 * @version 0.1.0
 * @link https://www.hansjack.com/
 */

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/includes/Queue.php';

class MailFlow_Plugin implements Typecho_Plugin_Interface
{
    private const VERSION = '0.1.0';
    private const STATE_BOOTSTRAPPED_AT = '__bootstrappedAt';
    private static bool $footerRendered = false;
    private static bool $runtimeTicked = false;

    public static function activate()
    {
        MailFlow_Storage::ensureReady();
        Helper::addAction('mailflow', 'MailFlow_Action');
        Helper::addPanel(1, 'MailFlow/manage.php', 'MailFlow', 'MailFlow', 'administrator');

        Typecho_Plugin::factory('Widget_Abstract_Contents')->contentEx = [__CLASS__, 'filterContent'];
        Typecho_Plugin::factory('Widget_Abstract_Contents')->excerptEx = [__CLASS__, 'filterContent'];
        Typecho_Plugin::factory('Widget_Archive')->footer = [__CLASS__, 'renderFooter'];
        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishPublish = [__CLASS__, 'finishPublish'];
        Typecho_Plugin::factory('Widget_Feedback')->finishComment = [__CLASS__, 'finishComment'];
        Typecho_Plugin::factory('index.php')->begin = [__CLASS__, 'runtimeTick'];
        Typecho_Plugin::factory('admin/common.php')->begin = [__CLASS__, 'runtimeTick'];

        return _t('MailFlow 已启用：请先完善发信配置。');
    }

    public static function deactivate()
    {
        Helper::removeAction('mailflow');
        Helper::removePanel(1, 'MailFlow/manage.php');
    }

    public static function config(Typecho_Widget_Helper_Form $form)
    {
        echo '<p>功能清单：<code>' . htmlspecialchars(__DIR__ . '/FEATURES.md', ENT_QUOTES, 'UTF-8') . '</code></p>';
        echo '<p>本地数据目录：<code>' . htmlspecialchars(__DIR__ . '/storage', ENT_QUOTES, 'UTF-8') . '</code></p>';

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enableFrontend',
            ['1' => _t('启用前端订阅组件（短代码/弹窗/底部 CTA）')],
            ['1'],
            _t('前端开关')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enablePopup',
            ['1' => _t('首次访问弹窗提示订阅')],
            ['1'],
            _t('弹窗订阅')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'enablePostCta',
            ['1' => _t('文章底部显示订阅 CTA')],
            ['1'],
            _t('文章 CTA')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Checkbox(
            'commentSubscribeEnabled',
            ['1' => _t('评论区显示“订阅更新”勾选')],
            ['1'],
            _t('评论订阅')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Select(
            'sendMode',
            ['instant' => '即时发送', 'daily' => '每日摘要', 'weekly' => '每周周报'],
            'instant',
            _t('发送模式')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'digestHour',
            null,
            '8',
            _t('摘要发送小时'),
            _t('daily/weekly 模式生效，0-23')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Select(
            'transport',
            [
                'smtp' => 'SMTP（推荐）',
                'mail' => 'PHP mail()',
                'sendgrid' => 'SendGrid API',
                'mailgun' => 'Mailgun API',
                'ses' => 'Amazon SES API',
            ],
            'smtp',
            _t('发信通道')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('fromEmail', null, '', _t('发件邮箱 From Email')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('fromName', null, '', _t('发件人名称 From Name')));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('smtpHost', null, '', _t('SMTP Host')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('smtpPort', null, '587', _t('SMTP Port')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('smtpUser', null, '', _t('SMTP User')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Password('smtpPass', null, '', _t('SMTP Password')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Select(
            'smtpSecure',
            ['tls' => 'TLS', 'ssl' => 'SSL', '' => '无'],
            'tls',
            _t('SMTP Secure')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('sendgridApiKey', null, '', _t('SendGrid API Key')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('mailgunDomain', null, '', _t('Mailgun Domain')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('mailgunApiKey', null, '', _t('Mailgun API Key')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('mailgunEndpoint', null, 'https://api.mailgun.net', _t('Mailgun Endpoint')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('sesAccessKey', null, '', _t('SES Access Key')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('sesSecretKey', null, '', _t('SES Secret Key')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('sesRegion', null, 'us-east-1', _t('SES Region')));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('queueBatch', null, '5', _t('队列每次发送数量')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('publishBatch', null, '20', _t('发布后立即发送上限')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('maxRetries', null, '3', _t('失败重试次数')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('ratePerMinute', null, '20', _t('每分钟发送上限')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('ratePerHour', null, '300', _t('每小时发送上限')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text('excerptLength', null, '180', _t('邮件摘要长度')));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Select(
            'templateStyle',
            MailFlow_Template::templateStyleOptions(),
            'v3a',
            _t('邮件模板样式'),
            _t('可在管理面板中一键应用预设样式到全部模板')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'confirmSubject',
            null,
            '[{siteTitle}] 请确认邮箱订阅',
            _t('确认邮件标题模板')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'confirmTemplate',
            null,
            '',
            _t('确认邮件模板'),
            _t('可用变量：{siteTitle} {confirmUrl} {subscriberEmail}')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'welcomeSubject',
            null,
            '[{siteTitle}] 欢迎订阅',
            _t('欢迎邮件标题模板')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'welcomeTemplate',
            null,
            '',
            _t('欢迎邮件模板'),
            _t('可用变量：{siteTitle} {siteUrl} {unsubscribeUrl} {actionUrl} {actionTitle} {actionDescription}')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'postSubject',
            null,
            '[{siteTitle}] 新文章：{postTitle}',
            _t('文章通知标题模板')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'postTemplate',
            null,
            '',
            _t('文章通知模板'),
            _t('可用变量：{siteTitle} {postTitle} {postUrl} {postExcerpt} {unsubscribeUrl} {trackingPixel}')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'dailySubject',
            null,
            '[{siteTitle}] 今日文章摘要',
            _t('每日摘要标题模板')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'dailyTemplate',
            null,
            '',
            _t('每日摘要模板'),
            _t('可用变量：{siteTitle} {periodLabel} {postItems} {unsubscribeUrl} {trackingPixel}')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'weeklySubject',
            null,
            '[{siteTitle}] 本周文章周报',
            _t('每周周报标题模板')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'weeklyTemplate',
            null,
            '',
            _t('每周周报模板'),
            _t('可用变量：{siteTitle} {periodLabel} {postItems} {unsubscribeUrl} {trackingPixel}')
        ));
        $form->addInput(new Typecho_Widget_Helper_Form_Element_Textarea(
            'manualTemplate',
            null,
            '',
            _t('手动群发模板'),
            _t('可用变量：{siteTitle} {manualContent} {unsubscribeUrl} {trackingPixel}')
        ));
    }

    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
    }

    public static function getConfig(): array
    {
        $defaults = [
            'enableFrontend' => true,
            'enablePopup' => true,
            'enablePostCta' => true,
            'commentSubscribeEnabled' => true,
            'sendMode' => 'instant',
            'digestHour' => 8,
            'transport' => 'smtp',
            'fromEmail' => '',
            'fromName' => '',
            'smtpHost' => '',
            'smtpPort' => 587,
            'smtpUser' => '',
            'smtpPass' => '',
            'smtpSecure' => 'tls',
            'sendgridApiKey' => '',
            'mailgunDomain' => '',
            'mailgunApiKey' => '',
            'mailgunEndpoint' => 'https://api.mailgun.net',
            'sesAccessKey' => '',
            'sesSecretKey' => '',
            'sesRegion' => 'us-east-1',
            'queueBatch' => 5,
            'publishBatch' => 20,
            'maxRetries' => 3,
            'ratePerMinute' => 20,
            'ratePerHour' => 300,
            'excerptLength' => 180,
            'templateStyle' => 'v3a',
            'confirmSubject' => '[{siteTitle}] 请确认邮箱订阅',
            'confirmTemplate' => '',
            'welcomeSubject' => '[{siteTitle}] 欢迎订阅',
            'welcomeTemplate' => '',
            'postSubject' => '[{siteTitle}] 新文章：{postTitle}',
            'postTemplate' => '',
            'dailySubject' => '[{siteTitle}] 今日文章摘要',
            'weeklySubject' => '[{siteTitle}] 本周文章周报',
            'dailyTemplate' => '',
            'weeklyTemplate' => '',
            'manualTemplate' => '',
        ];

        try {
            $raw = Helper::options()->plugin('MailFlow')->toArray();
            if (!is_array($raw)) {
                $raw = [];
            }
        } catch (Throwable $e) {
            $raw = [];
        }

        $cfg = array_merge($defaults, $raw);
        $cfg['enableFrontend'] = MailFlow_Util::boolValue($cfg['enableFrontend'] ?? null);
        $cfg['enablePopup'] = MailFlow_Util::boolValue($cfg['enablePopup'] ?? null);
        $cfg['enablePostCta'] = MailFlow_Util::boolValue($cfg['enablePostCta'] ?? null);
        $cfg['commentSubscribeEnabled'] = MailFlow_Util::boolValue($cfg['commentSubscribeEnabled'] ?? null);

        $cfg['sendMode'] = MailFlow_Util::parseSendMode((string) ($cfg['sendMode'] ?? 'instant'));
        $cfg['digestHour'] = max(0, min(23, (int) ($cfg['digestHour'] ?? 8)));
        $cfg['queueBatch'] = max(1, (int) ($cfg['queueBatch'] ?? 5));
        $cfg['publishBatch'] = max(1, (int) ($cfg['publishBatch'] ?? 20));
        $cfg['maxRetries'] = max(1, (int) ($cfg['maxRetries'] ?? 3));
        $cfg['ratePerMinute'] = max(1, (int) ($cfg['ratePerMinute'] ?? 20));
        $cfg['ratePerHour'] = max(1, (int) ($cfg['ratePerHour'] ?? 300));
        $cfg['excerptLength'] = max(60, (int) ($cfg['excerptLength'] ?? 180));
        $cfg['smtpPort'] = max(1, (int) ($cfg['smtpPort'] ?? 587));
        $cfg['transport'] = strtolower(trim((string) ($cfg['transport'] ?? 'smtp')));
        $cfg['smtpSecure'] = in_array((string) ($cfg['smtpSecure'] ?? 'tls'), ['tls', 'ssl', ''], true)
            ? (string) $cfg['smtpSecure']
            : 'tls';
        $cfg['templateStyle'] = MailFlow_Template::normalizeTemplateStyle((string) ($cfg['templateStyle'] ?? 'v3a'));

        return $cfg;
    }

    public static function templateStyleOptions(): array
    {
        return MailFlow_Template::templateStyleOptions();
    }

    public static function templateStyleLabel(string $style): string
    {
        return MailFlow_Template::templateStyleLabel($style);
    }

    public static function applyTemplateStyle(string $style): bool
    {
        $style = MailFlow_Template::normalizeTemplateStyle($style);
        $patch = MailFlow_Template::defaultTemplatesByStyle($style);
        $patch['templateStyle'] = $style;
        return self::saveConfigPatch($patch);
    }

    public static function saveConfigPatch(array $patch): bool
    {
        if (empty($patch)) {
            return true;
        }

        try {
            $raw = Helper::options()->plugin('MailFlow')->toArray();
            if (!is_array($raw)) {
                $raw = [];
            }
        } catch (Throwable $e) {
            $raw = [];
        }
        $next = array_merge($raw, $patch);

        try {
            $db = Typecho_Db::get();
            $name = 'plugin:MailFlow';
            $exists = (int) ($db->fetchObject(
                $db->select(['COUNT(*)' => 'num'])
                    ->from('table.options')
                    ->where('name = ? AND user = ?', $name, 0)
            )->num ?? 0);
            $value = serialize($next);

            if ($exists > 0) {
                $db->query(
                    $db->update('table.options')
                        ->rows(['value' => $value])
                        ->where('name = ? AND user = ?', $name, 0),
                    Typecho_Db::WRITE
                );
            } else {
                $db->query(
                    $db->insert('table.options')
                        ->rows(['name' => $name, 'value' => $value, 'user' => 0]),
                    Typecho_Db::WRITE
                );
            }
            return true;
        } catch (Throwable $e) {
            MailFlow_Storage::appendLog('event.log', 'save_config_patch_error', ['error' => $e->getMessage()]);
            return false;
        }
    }

    public static function filterContent($text, $widget, $lastResult)
    {
        $html = empty($lastResult) ? $text : $lastResult;
        if (!is_string($html) || $html === '' || self::isAdminRequest()) {
            return $html;
        }
        if (strpos($html, '[mailflow-form') === false) {
            return $html;
        }

        return preg_replace_callback('/\[mailflow-form(?:\s+([^\]]+))?\]/i', function ($m) {
            $attrRaw = trim((string) ($m[1] ?? ''));
            $scope = 'site';
            $value = '';
            if ($attrRaw !== '') {
                if (preg_match('/scope\s*=\s*"(site|category|tag)"/i', $attrRaw, $sm)) {
                    $scope = strtolower($sm[1]);
                }
                if (preg_match('/value\s*=\s*"([^"]+)"/i', $attrRaw, $vm)) {
                    $value = trim($vm[1]);
                }
            }
            return self::renderFormHtml($scope, 'shortcode', '订阅更新', false, $value);
        }, $html) ?? $html;
    }

    public static function renderForm(array $options = []): void
    {
        $scope = MailFlow_Util::normalizeScope((string) ($options['scope'] ?? 'site'));
        $source = (string) ($options['source'] ?? 'theme');
        $title = (string) ($options['title'] ?? '订阅更新');
        $compact = !empty($options['compact']);
        $value = (string) ($options['value'] ?? '');
        echo self::renderFormHtml($scope, $source, $title, $compact, $value);
    }

    public static function renderFooter($archive): void
    {
        if (self::isAdminRequest() || self::$footerRendered) {
            return;
        }
        self::$footerRendered = true;

        $cfg = self::getConfig();
        self::runtimeTick();

        if (empty($cfg['enableFrontend'])) {
            return;
        }

        $actionUrl = MailFlow_Util::actionUrl();
        $cssUrl = MailFlow_Util::pluginUrl('assets/mailflow.css?v=' . self::VERSION);
        $jsUrl = MailFlow_Util::pluginUrl('assets/mailflow.js?v=' . self::VERSION);

        $isPost = is_object($archive) && method_exists($archive, 'is') && $archive->is('post');
        $isCategory = is_object($archive) && method_exists($archive, 'is') && $archive->is('category');
        $isTag = is_object($archive) && method_exists($archive, 'is') && $archive->is('tag');

        $defaultScope = 'site';
        $defaultValue = '';
        if ($isCategory) {
            $defaultScope = 'category';
            $defaultValue = (string) ((int) ($archive->mid ?? 0));
        } elseif ($isTag) {
            $defaultScope = 'tag';
            $defaultValue = (string) ($archive->slug ?? '');
        }

        echo '<link rel="stylesheet" href="' . htmlspecialchars($cssUrl, ENT_QUOTES, 'UTF-8') . '">';
        echo '<div id="mailflow-root" class="mailflow-root"'
            . ' data-mailflow-action="' . htmlspecialchars($actionUrl, ENT_QUOTES, 'UTF-8') . '"'
            . ' data-mailflow-popup="' . (!empty($cfg['enablePopup']) ? '1' : '0') . '"'
            . ' data-mailflow-comment="' . (!empty($cfg['commentSubscribeEnabled']) ? '1' : '0') . '">';
        echo self::renderFormHtml($defaultScope, 'footer', '邮件订阅', true, $defaultValue);
        echo '</div>';

        if ($isPost && !empty($cfg['enablePostCta'])) {
            echo '<div class="mailflow-post-cta">' . self::renderFormHtml('site', 'post-cta', '喜欢这篇文章？订阅更新', true, '') . '</div>';
        }

        echo '<script src="' . htmlspecialchars($jsUrl, ENT_QUOTES, 'UTF-8') . '" defer></script>';
    }

    public static function runtimeTick(bool $force = false): void
    {
        if (self::$runtimeTicked && !$force) {
            return;
        }
        self::$runtimeTicked = true;

        try {
            if ($force) {
                MailFlow_Storage::appendLog('event.log', 'runtime_tick_force', [
                    'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
                    'uri' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
                    'admin' => self::isAdminRequest() ? 1 : 0,
                ]);
            }
            $cfg = self::getConfig();
            self::syncPublishedPosts($cfg);
            MailFlow_Queue::process($cfg, (int) ($cfg['queueBatch'] ?? 5));
        } catch (Throwable $e) {
            MailFlow_Storage::appendLog('event.log', 'queue_process_error', ['error' => $e->getMessage()]);
        }
    }

    private static function syncPublishedPosts(array $cfg): void
    {
        try {
            $db = Typecho_Db::get();
            $limit = max(20, min(200, (int) (($cfg['publishBatch'] ?? 20) * 6)));
            $rows = $db->fetchAll(
                $db->select('cid', 'title', 'text', 'created', 'modified')
                    ->from('table.contents')
                    ->where('type = ?', 'post')
                    ->where('status = ?', 'publish')
                    ->order('modified', Typecho_Db::SORT_DESC)
                    ->limit($limit)
            );
            if (empty($rows) || !is_array($rows)) {
                return;
            }

            $state = MailFlow_Storage::getState();
            $hasTrackedPost = false;
            foreach ($state as $k => $v) {
                if (ctype_digit((string) $k)) {
                    $hasTrackedPost = true;
                    break;
                }
            }

            // 首次启用（无历史状态）时只建立基线，不补发历史文章，避免一次性触发旧文群发。
            $bootstrapped = (int) ($state[self::STATE_BOOTSTRAPPED_AT] ?? 0) > 0;
            if (!$bootstrapped && !$hasTrackedPost) {
                $tracked = 0;
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $cid = (int) ($row['cid'] ?? 0);
                    if ($cid <= 0) {
                        continue;
                    }
                    $state[(string) $cid] = (int) ($row['modified'] ?? time());
                    $tracked++;
                }
                $state[self::STATE_BOOTSTRAPPED_AT] = time();
                MailFlow_Storage::setState($state);
                MailFlow_Storage::appendLog('event.log', 'publish_sync_bootstrap', [
                    'tracked' => $tracked,
                    'mode' => (string) ($cfg['sendMode'] ?? 'instant'),
                    'source' => self::isAdminRequest() ? 'admin' : 'front',
                ]);
                return;
            }

            $pendingRows = [];
            $pendingCids = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $cid = (int) ($row['cid'] ?? 0);
                if ($cid <= 0) {
                    continue;
                }
                // 同一篇文章仅推送一次（避免旧文章因 modified 变化反复入队）。
                if (array_key_exists((string) $cid, $state)) {
                    continue;
                }
                $pendingRows[] = $row;
                $pendingCids[] = $cid;
            }
            if (empty($pendingRows)) {
                return;
            }

            $catMap = [];
            $tagMap = [];
            $relRows = $db->fetchAll(
                $db->select('table.relationships.cid', 'table.metas.type', 'table.metas.mid', 'table.metas.name')
                    ->from('table.relationships')
                    ->join('table.metas', 'table.relationships.mid = table.metas.mid')
                    ->where('table.relationships.cid IN ?', $pendingCids)
                    ->where('table.metas.type = ? OR table.metas.type = ?', 'category', 'tag')
            );
            foreach ((array) $relRows as $rel) {
                if (!is_array($rel)) {
                    continue;
                }
                $cid = (int) ($rel['cid'] ?? 0);
                $type = (string) ($rel['type'] ?? '');
                if ($cid <= 0) {
                    continue;
                }
                if ($type === 'category') {
                    $mid = (int) ($rel['mid'] ?? 0);
                    if ($mid > 0) {
                        $catMap[$cid][] = $mid;
                    }
                } elseif ($type === 'tag') {
                    $name = trim((string) ($rel['name'] ?? ''));
                    if ($name !== '') {
                        $tagMap[$cid][] = $name;
                    }
                }
            }

            $siteUrl = (string) (Helper::options()->siteUrl ?? '/');
            $pending = 0;
            $enqueue = 0;
            foreach ($pendingRows as $row) {
                $cid = (int) ($row['cid'] ?? 0);
                if ($cid <= 0) {
                    continue;
                }

                $post = [
                    'cid' => $cid,
                    'title' => (string) ($row['title'] ?? ''),
                    'permalink' => Typecho_Common::url('?p=' . $cid, $siteUrl),
                    'excerpt' => MailFlow_Util::excerpt((string) ($row['text'] ?? ''), (int) ($cfg['excerptLength'] ?? 180)),
                    'created' => (int) ($row['created'] ?? time()),
                    'categoryIds' => array_values(array_unique(MailFlow_Util::parseIntList($catMap[$cid] ?? []))),
                    'tags' => array_values(array_unique(MailFlow_Util::parseTagList($tagMap[$cid] ?? []))),
                ];
                $enqueue += MailFlow_Queue::enqueuePost($cfg, $post);
                $state[(string) $cid] = (int) ($row['modified'] ?? time());
                $pending++;
            }

            MailFlow_Storage::setState($state);
            MailFlow_Storage::appendLog('event.log', 'publish_sync_scan', [
                'pending' => $pending,
                'enqueue' => $enqueue,
                'mode' => (string) ($cfg['sendMode'] ?? 'instant'),
                'source' => self::isAdminRequest() ? 'admin' : 'front',
            ]);
        } catch (Throwable $e) {
            MailFlow_Storage::appendLog('event.log', 'publish_sync_error', ['error' => $e->getMessage()]);
        }
    }

    public static function finishPublish($contents, $widget): void
    {
        try {
            $status = (string) ($widget->status ?? '');
            if ($status !== 'publish') {
                MailFlow_Storage::appendLog('event.log', 'publish_skip_status', ['status' => $status]);
                return;
            }
            $cid = (int) ($widget->cid ?? 0);
            if ($cid <= 0) {
                MailFlow_Storage::appendLog('event.log', 'publish_skip_invalid_cid', ['cid' => $cid]);
                return;
            }

            $cfg = self::getConfig();
            $state = MailFlow_Storage::getState();
            if (array_key_exists((string) $cid, $state)) {
                MailFlow_Storage::appendLog('event.log', 'publish_skip_duplicate', ['cid' => $cid]);
                return;
            }
            $modified = (int) ($widget->modified ?? time());

            $categoryIds = [];
            if (!empty($widget->categories) && is_array($widget->categories)) {
                foreach ($widget->categories as $cat) {
                    $mid = (int) ($cat['mid'] ?? 0);
                    if ($mid > 0) {
                        $categoryIds[] = $mid;
                    }
                }
            }

            $tags = [];
            if (!empty($widget->tags) && is_array($widget->tags)) {
                foreach ($widget->tags as $tag) {
                    $name = trim((string) ($tag['name'] ?? ''));
                    if ($name !== '') {
                        $tags[] = $name;
                    }
                }
            }

            $post = [
                'cid' => $cid,
                'title' => (string) ($widget->title ?? ''),
                'permalink' => (string) ($widget->permalink ?? ''),
                'excerpt' => MailFlow_Util::excerpt((string) ($widget->text ?? ''), (int) $cfg['excerptLength']),
                'created' => (int) ($widget->created ?? time()),
                'categoryIds' => array_values(array_unique($categoryIds)),
                'tags' => array_values(array_unique($tags)),
            ];

            $enqueueCount = MailFlow_Queue::enqueuePost($cfg, $post);
            $state[(string) $cid] = $modified;
            if (!isset($state[self::STATE_BOOTSTRAPPED_AT])) {
                $state[self::STATE_BOOTSTRAPPED_AT] = time();
            }
            MailFlow_Storage::setState($state);
            $processRes = MailFlow_Queue::process($cfg, (int) $cfg['publishBatch']);
            MailFlow_Storage::appendLog('event.log', 'publish_flow_done', [
                'cid' => $cid,
                'mode' => (string) ($cfg['sendMode'] ?? 'instant'),
                'enqueue' => (int) $enqueueCount,
                'sent' => (int) ($processRes['sent'] ?? 0),
                'failed' => (int) ($processRes['failed'] ?? 0),
                'remaining' => (int) ($processRes['remaining'] ?? 0),
                'disabled' => !empty($processRes['disabled']) ? 1 : 0,
                'rateLimited' => !empty($processRes['rateLimited']) ? 1 : 0,
            ]);
        } catch (Throwable $e) {
            MailFlow_Storage::appendLog('event.log', 'finish_publish_error', ['error' => $e->getMessage()]);
        }
    }

    public static function finishComment($feedback): void
    {
        try {
            $cfg = self::getConfig();
            if (empty($cfg['commentSubscribeEnabled'])) {
                return;
            }
            if ((string) ($_POST['mailflow_comment_subscribe'] ?? '0') !== '1') {
                return;
            }

            $email = MailFlow_Util::normalizeEmail((string) ($feedback->mail ?? ($_POST['mail'] ?? '')));
            if (!MailFlow_Util::isValidEmail($email)) {
                return;
            }

            $res = MailFlow_Storage::subscribePending($email, [
                'scope' => 'site',
                'source' => 'comment',
                'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                'ua' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
                'lang' => 'zh-CN',
            ]);
            if (!($res['ok'] ?? false) || (string) ($res['action'] ?? '') === 'exists') {
                return;
            }
            self::sendConfirmMail((array) ($res['subscriber'] ?? []), (string) ($res['token'] ?? ''));
        } catch (Throwable $e) {
            MailFlow_Storage::appendLog('event.log', 'finish_comment_error', ['error' => $e->getMessage()]);
        }
    }

    public static function sendConfirmMail(array $subscriber, string $token): array
    {
        $cfg = self::getConfig();
        $confirmUrl = MailFlow_Util::actionUrl(['do' => 'confirm', 'token' => $token]);
        $mail = MailFlow_Template::makeConfirm($cfg, $subscriber, $confirmUrl);
        $to = (string) ($subscriber['email'] ?? '');
        return MailFlow_Mailer::send($cfg, $to, $mail['subject'], $mail['html'], $mail['text']);
    }

    public static function sendWelcomeMail(array $subscriber): array
    {
        $cfg = self::getConfig();
        $unsubscribeUrl = MailFlow_Util::actionUrl(['do' => 'unsubscribe', 'token' => (string) ($subscriber['unsubscribeToken'] ?? '')]);
        $mail = MailFlow_Template::makeWelcome($cfg, $subscriber, $unsubscribeUrl);
        $to = (string) ($subscriber['email'] ?? '');
        return MailFlow_Mailer::send($cfg, $to, $mail['subject'], $mail['html'], $mail['text']);
    }

    private static function renderFormHtml(
        string $scope,
        string $source,
        string $title,
        bool $compact = false,
        string $value = ''
    ): string {
        $scope = MailFlow_Util::normalizeScope($scope);
        $action = MailFlow_Util::actionUrl();
        $placeholder = $compact ? '输入邮箱订阅更新' : '请输入邮箱地址';

        $extraHidden = '';
        if ($scope === 'category') {
            $extraHidden = '<input type="hidden" name="category_ids" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">';
        } elseif ($scope === 'tag') {
            $extraHidden = '<input type="hidden" name="tags" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">';
        }

        $classes = 'mailflow-form' . ($compact ? ' is-compact' : '');
        return '<section class="mailflow-card">'
            . '<h3 class="mailflow-title">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h3>'
            . '<form class="' . $classes . '" action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '" method="post">'
            . '<input type="hidden" name="do" value="subscribe">'
            . '<input type="hidden" name="scope" value="' . htmlspecialchars($scope, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="source" value="' . htmlspecialchars($source, ENT_QUOTES, 'UTF-8') . '">'
            . $extraHidden
            . '<input type="text" name="website" class="mailflow-hp" autocomplete="off" tabindex="-1" value="">'
            . '<div class="mailflow-row"><input type="email" name="email" required placeholder="' . htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8') . '"></div>'
            . '<div class="mailflow-row"><button type="submit">订阅</button></div>'
            . '<div class="mailflow-msg" data-mailflow-msg hidden></div>'
            . '</form>'
            . '</section>';
    }

    private static function isAdminRequest(): bool
    {
        return defined('__TYPECHO_ADMIN__') && __TYPECHO_ADMIN__;
    }
}
