<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Util.php';

class MailFlow_Template
{
    public static function makeConfirm(array $cfg, array $subscriber, string $confirmUrl): array
    {
        $siteTitle = (string) (Helper::options()->title ?? 'Typecho');
        $siteUrl = (string) (Helper::options()->siteUrl ?? '');
        $subjectTpl = (string) ($cfg['confirmSubject'] ?? '[{siteTitle}] 请确认邮箱订阅');
        $htmlTpl = self::templateFromConfig($cfg, 'confirmTemplate', 'confirm');

        $vars = self::baseVars($subscriber);
        $vars['siteTitle'] = $siteTitle;
        $vars['siteUrl'] = $siteUrl;
        $vars['confirmUrl'] = $confirmUrl;
        $vars['actionTitle'] = '完成订阅确认';
        $vars['actionDescription'] = '请点击下方按钮完成邮箱验证。';
        $vars['actionButton'] = '确认订阅';

        $subject = self::renderText($subjectTpl, $vars);
        $html = self::renderHtml($htmlTpl, $vars);
        $text = "请完成邮箱确认：\n" . $confirmUrl . "\n";

        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }

    public static function makeWelcome(array $cfg, array $subscriber, string $unsubscribeUrl): array
    {
        $siteTitle = (string) (Helper::options()->title ?? 'Typecho');
        $siteUrl = (string) (Helper::options()->siteUrl ?? '');
        $subjectTpl = (string) ($cfg['welcomeSubject'] ?? '[{siteTitle}] 欢迎订阅');
        $htmlTpl = self::templateFromConfig($cfg, 'welcomeTemplate', 'welcome');

        $vars = self::baseVars($subscriber);
        $vars['siteTitle'] = $siteTitle;
        $vars['siteUrl'] = $siteUrl;
        $vars['unsubscribeUrl'] = $unsubscribeUrl;
        $vars['actionTitle'] = '欢迎加入邮件订阅';
        $vars['actionDescription'] = '你已成功订阅，后续有新内容会通过邮件通知。';
        $vars['actionButton'] = '访问网站';
        $vars['actionUrl'] = $siteUrl;

        $subject = self::renderText($subjectTpl, $vars);
        $html = self::renderHtml($htmlTpl, $vars);
        $text = "欢迎订阅 {$siteTitle}\n站点地址：{$siteUrl}\n退订地址：{$unsubscribeUrl}\n";

        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }

    public static function makePost(array $cfg, array $subscriber, array $post, array $tracking): array
    {
        $siteTitle = (string) (Helper::options()->title ?? 'Typecho');
        $subjectTpl = (string) ($cfg['postSubject'] ?? '[{siteTitle}] 新文章：{postTitle}');
        $htmlTpl = self::templateFromConfig($cfg, 'postTemplate', 'post');

        $vars = self::baseVars($subscriber);
        $vars['siteTitle'] = $siteTitle;
        $vars['postTitle'] = (string) ($post['title'] ?? '');
        $vars['postUrl'] = (string) ($tracking['readUrl'] ?? ($post['permalink'] ?? ''));
        $vars['postRawUrl'] = (string) ($post['permalink'] ?? '');
        $vars['postExcerpt'] = (string) ($post['excerpt'] ?? '');
        $vars['postDate'] = MailFlow_Util::formatTime((int) ($post['created'] ?? time()));
        $vars['unsubscribeUrl'] = (string) ($tracking['unsubscribeUrl'] ?? '');
        $vars['trackingPixel'] = self::trackingPixel((string) ($tracking['pixelUrl'] ?? ''));

        $subject = self::renderText($subjectTpl, $vars);
        $html = self::renderHtml($htmlTpl, $vars);
        $text = self::buildPostText($vars);

        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }

    public static function makeDigest(
        array $cfg,
        array $subscriber,
        array $posts,
        array $tracking,
        string $period = 'daily'
    ): array {
        $siteTitle = (string) (Helper::options()->title ?? 'Typecho');
        $subjectTpl = $period === 'weekly'
            ? (string) ($cfg['weeklySubject'] ?? '[{siteTitle}] 本周文章周报')
            : (string) ($cfg['dailySubject'] ?? '[{siteTitle}] 今日文章摘要');
        $htmlTpl = $period === 'weekly'
            ? self::templateFromConfig($cfg, 'weeklyTemplate', 'weekly')
            : self::templateFromConfig($cfg, 'dailyTemplate', 'daily');

        $itemsHtml = '';
        $itemsText = [];
        foreach ($posts as $post) {
            if (!is_array($post)) {
                continue;
            }
            $title = htmlspecialchars((string) ($post['title'] ?? ''), ENT_QUOTES, 'UTF-8');
            $excerpt = htmlspecialchars((string) ($post['excerpt'] ?? ''), ENT_QUOTES, 'UTF-8');
            $url = htmlspecialchars((string) ($post['permalink'] ?? ''), ENT_QUOTES, 'UTF-8');
            $itemsHtml .= '<li style="margin:0 0 12px 0;"><a href="' . $url . '" style="color:#111;text-decoration:none;font-weight:600;">'
                . $title . '</a><div style="margin-top:4px;color:#666;font-size:13px;">' . $excerpt . '</div></li>';
            $itemsText[] = '- ' . (string) ($post['title'] ?? '') . ' ' . (string) ($post['permalink'] ?? '');
        }

        $vars = self::baseVars($subscriber);
        $vars['siteTitle'] = $siteTitle;
        $vars['periodLabel'] = $period === 'weekly' ? '每周周报' : '每日摘要';
        $vars['postItems'] = '<ul style="padding-left:18px;margin:12px 0;">' . $itemsHtml . '</ul>';
        $vars['unsubscribeUrl'] = (string) ($tracking['unsubscribeUrl'] ?? '');
        $vars['trackingPixel'] = self::trackingPixel((string) ($tracking['pixelUrl'] ?? ''));

        $subject = self::renderText($subjectTpl, $vars);
        $html = self::renderHtml($htmlTpl, $vars);
        $text = $vars['periodLabel'] . "\n\n" . implode("\n", $itemsText) . "\n\n退订：{$vars['unsubscribeUrl']}\n";

        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }

    public static function makeManual(
        array $cfg,
        array $subscriber,
        string $subject,
        string $contentHtml,
        array $tracking
    ): array {
        $siteTitle = (string) (Helper::options()->title ?? 'Typecho');
        $htmlTpl = self::templateFromConfig($cfg, 'manualTemplate', 'manual');

        $vars = self::baseVars($subscriber);
        $vars['siteTitle'] = $siteTitle;
        $vars['manualContent'] = MailFlow_Util::sanitizeHtml($contentHtml);
        $vars['unsubscribeUrl'] = (string) ($tracking['unsubscribeUrl'] ?? '');
        $vars['trackingPixel'] = self::trackingPixel((string) ($tracking['pixelUrl'] ?? ''));

        return [
            'subject' => MailFlow_Util::sanitizeHeaderText($subject),
            'html' => self::renderHtml($htmlTpl, $vars),
            'text' => trim(strip_tags($vars['manualContent'])) . "\n\n退订：{$vars['unsubscribeUrl']}\n",
        ];
    }

    public static function templateStyleOptions(): array
    {
        return [
            'v3a' => '简约卡片（Vue3Admin）',
            'cn_default' => '默认（CommentNotifier）',
            'cn_pure' => 'PureMail（CommentNotifier）',
        ];
    }

    public static function templateStyleLabel(string $style): string
    {
        $style = self::normalizeTemplateStyle($style);
        $map = self::templateStyleOptions();
        return $map[$style] ?? $map['v3a'];
    }

    public static function normalizeTemplateStyle(string $style): string
    {
        $style = strtolower(trim($style));
        if (!in_array($style, ['v3a', 'cn_default', 'cn_pure'], true)) {
            return 'v3a';
        }
        return $style;
    }

    public static function defaultTemplatesByStyle(string $style): array
    {
        $style = self::normalizeTemplateStyle($style);
        return [
            'confirmTemplate' => self::defaultTemplate('confirm', $style),
            'welcomeTemplate' => self::defaultTemplate('welcome', $style),
            'postTemplate' => self::defaultTemplate('post', $style),
            'dailyTemplate' => self::defaultTemplate('daily', $style),
            'weeklyTemplate' => self::defaultTemplate('weekly', $style),
            'manualTemplate' => self::defaultTemplate('manual', $style),
        ];
    }

    private static function baseVars(array $subscriber): array
    {
        return [
            'subscriberEmail' => (string) ($subscriber['email'] ?? ''),
            'scope' => (string) ($subscriber['scope'] ?? 'site'),
            'date' => date('Y-m-d H:i:s'),
            'year' => date('Y'),
        ];
    }

    private static function renderText(string $template, array $vars): string
    {
        $text = self::render($template, $vars);
        $text = str_replace(["\r", "\n"], ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return MailFlow_Util::sanitizeHeaderText((string) $text, 220);
    }

    private static function renderHtml(string $template, array $vars): string
    {
        $html = self::render($template, $vars);
        return MailFlow_Util::sanitizeHtml($html);
    }

    private static function render(string $template, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{' . $k . '}'] = (string) $v;
        }
        return strtr($template, $map);
    }

    private static function trackingPixel(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        return '<img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
            . '" width="1" height="1" alt="" style="display:none;opacity:0;">';
    }

    private static function buildPostText(array $vars): string
    {
        return "标题：{$vars['postTitle']}\n"
            . "链接：{$vars['postRawUrl']}\n\n"
            . "{$vars['postExcerpt']}\n\n"
            . "退订：{$vars['unsubscribeUrl']}\n";
    }

    private static function templateFromConfig(array $cfg, string $key, string $kind): string
    {
        $raw = trim((string) ($cfg[$key] ?? ''));
        if ($raw !== '') {
            return $raw;
        }

        $style = self::normalizeTemplateStyle((string) ($cfg['templateStyle'] ?? 'v3a'));
        return self::defaultTemplate($kind, $style);
    }

    private static function defaultTemplate(string $kind, string $style): string
    {
        $style = self::normalizeTemplateStyle($style);
        if ($style === 'cn_default') {
            return self::cnDefaultTemplate($kind);
        }
        if ($style === 'cn_pure') {
            return self::cnPureTemplate($kind);
        }
        return self::v3aTemplate($kind);
    }

    private static function v3aTemplate(string $kind): string
    {
        switch ($kind) {
            case 'confirm':
                return '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,\'PingFang SC\',\'Hiragino Sans GB\',\'Microsoft YaHei\',sans-serif;color:#111;line-height:1.7;">'
                    . '<div style="border:1px solid rgba(0,0,0,.08);border-radius:10px;overflow:hidden;">'
                    . '<div style="padding:14px 16px;background:#fafafa;border-bottom:1px solid rgba(0,0,0,.06);">'
                    . '<div style="font-weight:700;">{siteTitle}</div>'
                    . '<div style="font-size:12px;color:#666;">邮箱订阅确认</div>'
                    . '</div>'
                    . '<div style="padding:14px 16px;">'
                    . '<h2 style="margin:0 0 12px 0;font-size:20px;">{actionTitle}</h2>'
                    . '<p style="margin:0 0 14px 0;color:#444;">{actionDescription}</p>'
                    . '<p style="margin:0 0 16px 0;"><a href="{confirmUrl}" style="display:inline-block;background:#2563eb;color:#fff;padding:10px 16px;border-radius:10px;text-decoration:none;">{actionButton}</a></p>'
                    . '<p style="margin:0;color:#666;font-size:13px;">如果按钮不可用，请复制链接：{confirmUrl}</p>'
                    . '</div>'
                    . '</div>'
                    . '</div>';
            case 'welcome':
                return '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,\'PingFang SC\',\'Hiragino Sans GB\',\'Microsoft YaHei\',sans-serif;color:#111;line-height:1.7;">'
                    . '<div style="border:1px solid rgba(0,0,0,.08);border-radius:10px;overflow:hidden;">'
                    . '<div style="padding:14px 16px;background:#fafafa;border-bottom:1px solid rgba(0,0,0,.06);">'
                    . '<div style="font-weight:700;">{siteTitle}</div>'
                    . '<div style="font-size:12px;color:#666;">欢迎订阅</div>'
                    . '</div>'
                    . '<div style="padding:14px 16px;">'
                    . '<h2 style="margin:0 0 12px 0;font-size:20px;">{actionTitle}</h2>'
                    . '<p style="margin:0 0 14px 0;color:#444;">{actionDescription}</p>'
                    . '<p style="margin:0 0 16px 0;"><a href="{actionUrl}" style="display:inline-block;background:#2563eb;color:#fff;padding:10px 16px;border-radius:10px;text-decoration:none;">{actionButton}</a></p>'
                    . '<p style="margin:0;color:#666;font-size:13px;">退订：<a href="{unsubscribeUrl}" style="color:#666;">一键退订</a></p>'
                    . '</div>'
                    . '</div>'
                    . '</div>';
            case 'post':
                return '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,\'PingFang SC\',\'Hiragino Sans GB\',\'Microsoft YaHei\',sans-serif;color:#111;line-height:1.7;">'
                    . '<div style="border:1px solid rgba(0,0,0,.08);border-radius:10px;overflow:hidden;">'
                    . '<div style="padding:14px 16px;background:#fafafa;border-bottom:1px solid rgba(0,0,0,.06);">'
                    . '<div style="font-weight:700;">{siteTitle}</div>'
                    . '<div style="font-size:12px;color:#666;">新文章发布</div>'
                    . '</div>'
                    . '<div style="padding:14px 16px;">'
                    . '<p style="margin:0 0 10px 0;"><a href="{postUrl}" style="color:#111;text-decoration:none;font-size:20px;font-weight:700;">{postTitle}</a></p>'
                    . '<p style="margin:0 0 14px 0;color:#555;">{postExcerpt}</p>'
                    . '<p style="margin:0 0 16px 0;"><a href="{postUrl}" style="display:inline-block;background:#2563eb;color:#fff;padding:10px 16px;border-radius:10px;text-decoration:none;">阅读全文</a></p>'
                    . '<p style="margin:0;color:#666;font-size:13px;">退订：<a href="{unsubscribeUrl}" style="color:#666;">一键退订</a></p>'
                    . '{trackingPixel}'
                    . '</div>'
                    . '</div>'
                    . '</div>';
            case 'daily':
            case 'weekly':
                return '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,\'PingFang SC\',\'Hiragino Sans GB\',\'Microsoft YaHei\',sans-serif;color:#111;line-height:1.7;">'
                    . '<div style="border:1px solid rgba(0,0,0,.08);border-radius:10px;overflow:hidden;">'
                    . '<div style="padding:14px 16px;background:#fafafa;border-bottom:1px solid rgba(0,0,0,.06);">'
                    . '<div style="font-weight:700;">{siteTitle}</div>'
                    . '<div style="font-size:12px;color:#666;">{periodLabel}</div>'
                    . '</div>'
                    . '<div style="padding:14px 16px;">'
                    . '{postItems}'
                    . '<p style="margin:8px 0 0 0;color:#666;font-size:13px;">退订：<a href="{unsubscribeUrl}" style="color:#666;">一键退订</a></p>'
                    . '{trackingPixel}'
                    . '</div>'
                    . '</div>'
                    . '</div>';
            case 'manual':
            default:
                return '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,\'PingFang SC\',\'Hiragino Sans GB\',\'Microsoft YaHei\',sans-serif;color:#111;line-height:1.7;">'
                    . '<div style="border:1px solid rgba(0,0,0,.08);border-radius:10px;overflow:hidden;">'
                    . '<div style="padding:14px 16px;background:#fafafa;border-bottom:1px solid rgba(0,0,0,.06);">'
                    . '<div style="font-weight:700;">{siteTitle}</div>'
                    . '<div style="font-size:12px;color:#666;">站点通知</div>'
                    . '</div>'
                    . '<div style="padding:14px 16px;">'
                    . '{manualContent}'
                    . '<hr style="border:none;border-top:1px solid #eee;margin:18px 0;">'
                    . '<p style="margin:0;color:#666;font-size:13px;">退订：<a href="{unsubscribeUrl}" style="color:#666;">一键退订</a></p>'
                    . '{trackingPixel}'
                    . '</div>'
                    . '</div>'
                    . '</div>';
        }
    }

    private static function cnDefaultTemplate(string $kind): string
    {
        switch ($kind) {
            case 'confirm':
                return self::cnDefaultShell(
                    '请确认你的邮箱订阅',
                    '<p>你好，感谢订阅 <span style="color:#12ADDB;">{siteTitle}</span>。</p>'
                    . '<p>请点击下方链接完成邮箱验证：</p>'
                    . '<p><a style="text-decoration:none;color:#12addb;" href="{confirmUrl}" target="_blank" rel="noopener">确认订阅</a></p>'
                    . '<p>若无法点击，请复制链接：{confirmUrl}</p>'
                );
            case 'welcome':
                return self::cnDefaultShell(
                    '欢迎加入邮件订阅',
                    '<p>{actionDescription}</p>'
                    . '<p>访问站点：<a style="text-decoration:none;color:#12addb;" href="{actionUrl}" target="_blank" rel="noopener">{siteTitle}</a></p>'
                    . '<p>若不再接收邮件，可<a style="text-decoration:none;color:#12addb;" href="{unsubscribeUrl}" target="_blank" rel="noopener">一键退订</a>。</p>'
                );
            case 'post':
                return self::cnDefaultShell(
                    '你订阅的博客有新文章了',
                    '<p>标题：<a style="text-decoration:none;color:#12ADDB;" href="{postUrl}" target="_blank" rel="noopener">{postTitle}</a></p>'
                    . '<p>发布时间：{postDate}</p>'
                    . '<div style="background-color:#f5f5f5;border:0;padding:10px 15px;margin:18px 0">{postExcerpt}</div>'
                    . '<p>点击 <a style="text-decoration:none;color:#12addb" href="{postUrl}" target="_blank" rel="noopener">阅读全文</a>。</p>'
                    . '<p>退订：<a style="text-decoration:none;color:#12addb" href="{unsubscribeUrl}" target="_blank" rel="noopener">一键退订</a></p>'
                    . '{trackingPixel}'
                );
            case 'daily':
            case 'weekly':
                return self::cnDefaultShell(
                    '{periodLabel}',
                    '<p>以下是本期内容汇总：</p>'
                    . '{postItems}'
                    . '<p>退订：<a style="text-decoration:none;color:#12addb" href="{unsubscribeUrl}" target="_blank" rel="noopener">一键退订</a></p>'
                    . '{trackingPixel}'
                );
            case 'manual':
            default:
                return self::cnDefaultShell(
                    '站点通知',
                    '{manualContent}'
                    . '<p>退订：<a style="text-decoration:none;color:#12addb" href="{unsubscribeUrl}" target="_blank" rel="noopener">一键退订</a></p>'
                    . '{trackingPixel}'
                );
        }
    }

    private static function cnPureTemplate(string $kind): string
    {
        switch ($kind) {
            case 'confirm':
                return self::cnPureShell(
                    'Notice · 邮箱确认',
                    '请确认你的邮箱订阅',
                    '<div style="margin:0 0 18px 0;">你好，欢迎订阅 <strong>{siteTitle}</strong>。</div>'
                    . '<div style="margin-top:22px;">'
                    . '<a href="{confirmUrl}" style="display:inline-block;background:#ea868f;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:10px;font-size:14px;">确认订阅</a>'
                    . '</div>'
                    . '<div style="margin-top:14px;color:#999999;font-size:12px;">如果按钮不可用，请复制：{confirmUrl}</div>'
                );
            case 'welcome':
                return self::cnPureShell(
                    'Notice · 欢迎订阅',
                    '欢迎加入邮件订阅',
                    '<div style="margin:0 0 18px 0;">{actionDescription}</div>'
                    . '<div style="margin-top:22px;">'
                    . '<a href="{actionUrl}" style="display:inline-block;background:#ea868f;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:10px;font-size:14px;">访问站点</a>'
                    . '</div>'
                    . '<div style="margin-top:14px;color:#999999;font-size:12px;">退订：<a href="{unsubscribeUrl}" style="color:#999999;text-decoration:none;">一键退订</a></div>'
                );
            case 'post':
                return self::cnPureShell(
                    'Notice · 新文章',
                    '你订阅的博客有新文章了',
                    '<div style="margin:0 0 18px 0;">'
                    . '<a href="{postUrl}" style="color:#ea868f;text-decoration:none;">《{postTitle}》</a>'
                    . '</div>'
                    . '<div style="background:#f6f6f6;border-radius:12px;padding:14px 16px;color:#333333;margin-bottom:18px;">{postExcerpt}</div>'
                    . '<div style="margin-top:22px;">'
                    . '<a href="{postUrl}" style="display:inline-block;background:#ea868f;color:#ffffff;text-decoration:none;padding:10px 16px;border-radius:10px;font-size:14px;">阅读全文</a>'
                    . '</div>'
                    . '<div style="margin-top:14px;color:#999999;font-size:12px;">退订：<a href="{unsubscribeUrl}" style="color:#999999;text-decoration:none;">一键退订</a></div>'
                    . '{trackingPixel}'
                );
            case 'daily':
            case 'weekly':
                return self::cnPureShell(
                    'Digest · 内容摘要',
                    '{periodLabel}',
                    '<div style="margin:0 0 18px 0;">以下是本期内容：</div>'
                    . '{postItems}'
                    . '<div style="margin-top:14px;color:#999999;font-size:12px;">退订：<a href="{unsubscribeUrl}" style="color:#999999;text-decoration:none;">一键退订</a></div>'
                    . '{trackingPixel}'
                );
            case 'manual':
            default:
                return self::cnPureShell(
                    'Notice · 站点通知',
                    '站点通知',
                    '{manualContent}'
                    . '<div style="margin-top:14px;color:#999999;font-size:12px;">退订：<a href="{unsubscribeUrl}" style="color:#999999;text-decoration:none;">一键退订</a></div>'
                    . '{trackingPixel}'
                );
        }
    }

    private static function cnDefaultShell(string $title, string $body): string
    {
        return '<style type="text/css">.qmbox style, .qmbox script, .qmbox head, .qmbox link, .qmbox meta {display: none !important;}.emailz{background-color:white;border-top:2px solid #12ADDB;box-shadow:0 1px 3px #AAAAAA;line-height:180%;padding:0 15px 12px;width:500px;margin:35px auto;color:#555555;font-family:\'Century Gothic\',\'Trebuchet MS\',\'Hiragino Sans GB\',微软雅黑,\'Microsoft Yahei\',Tahoma,Helvetica,Arial,\'SimSun\',sans-serif;font-size:14px;}@media(max-width:767px){.emailz{width:88%;}}</style>'
            . '<div class="emailz">'
            . '<h2 style="border-bottom:1px solid #DDD;font-size:14px;font-weight:normal;padding:13px 0 10px 8px;">'
            . '<span style="color:#12ADDB;font-weight:bold;">&gt; </span>' . $title . '</h2>'
            . '<div style="padding:0 12px 0 12px;margin-top:18px">' . $body . '</div>'
            . '</div>';
    }

    private static function cnPureShell(string $eyebrow, string $title, string $body): string
    {
        return '<table width="100%" cellpadding="0" cellspacing="0" bgcolor="#f6f6f6">'
            . '<tr><td align="center" style="padding:48px 0;">'
            . '<table width="560" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border-radius:12px;">'
            . '<tr><td style="padding:40px 40px 36px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',\'PingFang SC\',\'Microsoft YaHei\',Arial,sans-serif;color:#333333;font-size:15px;line-height:28px;">'
            . '<div style="color:#aaaaaa;font-size:12px;letter-spacing:1px;margin-bottom:18px;">' . $eyebrow . '</div>'
            . '<div style="font-size:26px;line-height:36px;margin-bottom:10px;">' . $title . '</div>'
            . '<table cellpadding="0" cellspacing="0" style="margin:0 0 28px 0;"><tr><td width="96" height="8" bgcolor="#ea868f" style="border-radius:6px;font-size:0;"></td></tr></table>'
            . $body
            . '<div style="margin-top:26px;color:#999999;font-size:12px;line-height:20px;">{siteTitle}<br><a href="{siteUrl}" style="color:#999999;text-decoration:none;">{siteUrl}</a></div>'
            . '</td></tr></table>'
            . '</td></tr>'
            . '</table>';
    }
}
