<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Plugin.php';
require_once __DIR__ . '/includes/Queue.php';

class MailFlow_Action extends Typecho_Widget implements Widget_Interface_Do
{
    public function action()
    {
        $do = (string) $this->request->get('do');
        switch ($do) {
            case 'subscribe':
                $this->subscribe();
                break;
            case 'confirm':
                $this->confirm();
                break;
            case 'unsubscribe':
                $this->unsubscribe();
                break;
            case 'open':
                $this->openTrack();
                break;
            case 'click':
                $this->clickTrack();
                break;
            case 'page':
                $this->subscribePage();
                break;
            case 'admin_run_queue':
                $this->adminRunQueue();
                break;
            case 'admin_clear_queue':
                $this->adminClearQueue();
                break;
            case 'admin_clear_logs':
                $this->adminClearLogs();
                break;
            case 'admin_clear_sent_records':
                $this->adminClearSentRecords();
                break;
            case 'admin_manual_send':
                $this->adminManualSend();
                break;
            case 'admin_update_status':
                $this->adminUpdateStatus();
                break;
            case 'admin_delete':
                $this->adminDelete();
                break;
            case 'admin_add_subscriber':
                $this->adminAddSubscriber();
                break;
            case 'admin_import_csv':
                $this->adminImportCsv();
                break;
            case 'admin_export_csv':
                $this->adminExportCsv();
                break;
            case 'admin_test_mail':
                $this->adminTestMail();
                break;
            case 'admin_apply_template_style':
                $this->adminApplyTemplateStyle();
                break;
            default:
                $this->response->throwJson(['ok' => false, 'message' => '无效操作']);
        }
    }

    private function subscribe(): void
    {
        if (trim((string) $this->request->get('website')) !== '') {
            $this->respond(true, '订阅成功');
        }

        $email = MailFlow_Util::normalizeEmail((string) $this->request->get('email'));
        $scope = (string) $this->request->get('scope', 'site');
        $source = (string) $this->request->get('source', 'form');
        $categoryIds = MailFlow_Util::parseIntList((string) $this->request->get('category_ids', ''));
        $tags = MailFlow_Util::parseTagList((string) $this->request->get('tags', ''));

        $res = MailFlow_Storage::subscribePending($email, [
            'scope' => $scope,
            'source' => $source,
            'categoryIds' => $categoryIds,
            'tags' => $tags,
            'ip' => (string) $this->request->getIp(),
            'ua' => (string) $this->request->getAgent(),
            'lang' => 'zh-CN',
        ]);
        if (!($res['ok'] ?? false)) {
            $this->respond(false, (string) ($res['message'] ?? '订阅失败'));
        }

        if ((string) ($res['action'] ?? '') !== 'exists') {
            $mail = MailFlow_Plugin::sendConfirmMail((array) ($res['subscriber'] ?? []), (string) ($res['token'] ?? ''));
            if (!($mail['ok'] ?? false)) {
                MailFlow_Storage::appendLog('send.log', 'confirm_mail_fail', [
                    'email' => $email,
                    'error' => (string) ($mail['error'] ?? 'unknown'),
                ]);
                $this->respond(false, '订阅已记录，但确认邮件发送失败，请检查发信配置');
            }
        }

        $this->respond(true, (string) ($res['message'] ?? '请检查邮箱并完成确认'));
    }

    private function confirm(): void
    {
        $token = trim((string) $this->request->get('token'));
        $res = MailFlow_Storage::confirmByToken($token);
        $ok = (bool) ($res['ok'] ?? false);
        if ($ok) {
            MailFlow_Plugin::sendWelcomeMail((array) ($res['subscriber'] ?? []));
        }
        $this->renderSimplePage($ok ? '订阅确认成功' : '订阅确认失败', (string) ($res['message'] ?? ''));
    }

    private function unsubscribe(): void
    {
        $token = trim((string) $this->request->get('token'));
        $res = MailFlow_Storage::unsubscribeByToken($token);
        $ok = (bool) ($res['ok'] ?? false);
        $this->renderSimplePage($ok ? '退订成功' : '退订失败', (string) ($res['message'] ?? ''));
    }

    private function openTrack(): void
    {
        $taskId = trim((string) $this->request->get('tid'));
        $subscriberId = trim((string) $this->request->get('sid'));
        $sig = trim((string) $this->request->get('s'));
        if (
            $taskId !== ''
            && $subscriberId !== ''
            && $sig !== ''
            && MailFlow_Util::verifyTrackingSignature('open', $taskId, $subscriberId, $sig, '')
        ) {
            MailFlow_Storage::registerOpen($taskId, $subscriberId);
        }

        // 1x1 transparent gif
        header('Content-Type: image/gif');
        echo base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==');
        exit;
    }

    private function clickTrack(): void
    {
        $taskId = trim((string) $this->request->get('tid'));
        $subscriberId = trim((string) $this->request->get('sid'));
        $url = trim((string) $this->request->get('u'));
        $sig = trim((string) $this->request->get('s'));
        $target = MailFlow_Util::buildAbsoluteUrl($url);

        if (
            $taskId !== ''
            && $subscriberId !== ''
            && $target !== ''
            && $sig !== ''
            && MailFlow_Util::verifyTrackingSignature('click', $taskId, $subscriberId, $sig, $url)
        ) {
            MailFlow_Storage::registerClick($taskId, $subscriberId, $target);
            header('Location: ' . $target, true, 302);
            exit;
        }

        header('Location: ' . (string) Helper::options()->siteUrl, true, 302);
        exit;
    }

    private function subscribePage(): void
    {
        $siteTitle = (string) (Helper::options()->title ?? 'Typecho');
        $actionUrl = MailFlow_Util::actionUrl();
        $cssUrl = MailFlow_Util::pluginUrl('assets/mailflow.css?v=0.1.0');
        $jsUrl = MailFlow_Util::pluginUrl('assets/mailflow.js?v=0.1.0');

        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<title>订阅更新 - ' . htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8') . '</title>';
        echo '<link rel="stylesheet" href="' . htmlspecialchars($cssUrl, ENT_QUOTES, 'UTF-8') . '">';
        echo '</head><body class="mailflow-page">';
        echo '<main class="mailflow-page-main"><h1>订阅更新</h1>';
        echo '<p class="mailflow-page-sub">输入邮箱，确认后即可收到新文章通知。</p>';
        echo '<section class="mailflow-card"><form class="mailflow-form" action="' . htmlspecialchars($actionUrl, ENT_QUOTES, 'UTF-8') . '" method="post">';
        echo '<input type="hidden" name="do" value="subscribe"><input type="hidden" name="scope" value="site"><input type="hidden" name="source" value="page">';
        echo '<input type="text" name="website" class="mailflow-hp" autocomplete="off" tabindex="-1" value="">';
        echo '<div class="mailflow-row"><input type="email" name="email" required placeholder="请输入邮箱地址"></div>';
        echo '<div class="mailflow-row"><button type="submit">订阅</button></div>';
        echo '<div class="mailflow-msg" data-mailflow-msg hidden></div>';
        echo '</form></section></main>';
        echo '<script src="' . htmlspecialchars($jsUrl, ENT_QUOTES, 'UTF-8') . '" defer></script>';
        echo '</body></html>';
        exit;
    }

    private function adminRunQueue(): void
    {
        $this->adminGuard();
        $cfg = MailFlow_Plugin::getConfig();
        $limit = max(1, (int) $this->request->get('limit', 100));
        $res = MailFlow_Queue::process($cfg, $limit);
        $this->adminBack('队列执行完成：成功 ' . (int) ($res['sent'] ?? 0) . '，失败 ' . (int) ($res['failed'] ?? 0), 'success');
    }

    private function adminClearQueue(): void
    {
        $this->adminGuard();
        $removed = MailFlow_Storage::clearQueue();
        $this->adminBack('已清空队列，移除任务：' . (int) $removed . ' 条', 'success');
    }

    private function adminClearLogs(): void
    {
        $this->adminGuard();
        $cleared = MailFlow_Storage::clearLogs();
        $this->adminBack('日志清理完成：' . (int) $cleared . ' 个日志文件已清空', 'success');
    }

    private function adminClearSentRecords(): void
    {
        $this->adminGuard();
        $removed = MailFlow_Storage::clearSentRecords();
        $this->adminBack('发送记录已清除：' . (int) $removed . ' 条', 'success');
    }

    private function adminManualSend(): void
    {
        $this->adminGuard();
        $cfg = MailFlow_Plugin::getConfig();
        $subject = (string) $this->request->get('subject');
        $content = (string) $this->request->get('content');
        $ids = $this->request->getArray('subscriber_ids');
        if (!is_array($ids)) {
            $ids = [];
        }
        $count = MailFlow_Queue::enqueueManual($cfg, $subject, $content, $ids);
        $this->adminBack('已写入队列：' . (int) $count . ' 条', 'success');
    }

    private function adminUpdateStatus(): void
    {
        $this->adminGuard();
        $id = trim((string) $this->request->get('id'));
        $status = trim((string) $this->request->get('status'));
        $ok = MailFlow_Storage::updateSubscriberStatus($id, $status);
        $this->adminBack($ok ? '状态已更新' : '状态更新失败', $ok ? 'success' : 'error');
    }

    private function adminDelete(): void
    {
        $this->adminGuard();
        $id = trim((string) $this->request->get('id'));
        $ok = MailFlow_Storage::deleteSubscriber($id);
        $this->adminBack($ok ? '订阅者已删除' : '删除失败', $ok ? 'success' : 'error');
    }

    private function adminAddSubscriber(): void
    {
        $this->adminGuard();
        $email = trim((string) $this->request->get('email'));
        $status = trim((string) $this->request->get('status', 'subscribed'));
        $scope = trim((string) $this->request->get('scope', 'site'));
        $cats = MailFlow_Util::parseIntList((string) $this->request->get('category_ids', ''));
        $tags = MailFlow_Util::parseTagList((string) $this->request->get('tags', ''));
        $res = MailFlow_Storage::upsertByAdmin($email, $status, [
            'scope' => $scope,
            'categoryIds' => $cats,
            'tags' => $tags,
            'source' => 'admin',
        ]);
        $this->adminBack((string) ($res['message'] ?? '处理完成'), ($res['ok'] ?? false) ? 'success' : 'error');
    }

    private function adminImportCsv(): void
    {
        $this->adminGuard();
        $csv = (string) $this->request->get('csv_text');
        $res = MailFlow_Storage::importSubscribersCsv($csv);
        $this->adminBack((string) ($res['message'] ?? '导入完成'), ($res['ok'] ?? false) ? 'success' : 'error');
    }

    private function adminExportCsv(): void
    {
        Typecho_Widget::widget('Widget_User')->pass('administrator');
        $csv = MailFlow_Storage::exportSubscribersCsv();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="mailflow-subscribers-' . date('Ymd-His') . '.csv"');
        echo "\xEF\xBB\xBF" . $csv;
        exit;
    }

    private function adminTestMail(): void
    {
        $this->adminGuard();
        $to = MailFlow_Util::normalizeEmail((string) $this->request->get('email'));
        if (!MailFlow_Util::isValidEmail($to)) {
            $this->adminBack('测试邮箱无效', 'error');
        }
        $cfg = MailFlow_Plugin::getConfig();
        $subject = '[' . (string) (Helper::options()->title ?? 'Typecho') . '] MailFlow 测试邮件';
        $html = '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">'
            . '<h2>MailFlow 测试邮件</h2><p>收到该邮件说明当前发信配置可用。</p><p>时间：' . date('Y-m-d H:i:s') . '</p></div>';
        $res = MailFlow_Mailer::send($cfg, $to, $subject, $html, 'MailFlow 测试邮件');
        $this->adminBack(($res['ok'] ?? false) ? '测试邮件已发送' : ('测试失败：' . (string) ($res['error'] ?? 'unknown')), ($res['ok'] ?? false) ? 'success' : 'error');
    }

    private function adminApplyTemplateStyle(): void
    {
        $this->adminGuard();
        $style = MailFlow_Template::normalizeTemplateStyle((string) $this->request->get('template_style', 'v3a'));
        $ok = MailFlow_Plugin::applyTemplateStyle($style);
        $label = MailFlow_Template::templateStyleLabel($style);
        $this->adminBack($ok ? ('模板样式已应用：' . $label) : '模板样式应用失败', $ok ? 'success' : 'error');
    }

    private function adminGuard(): void
    {
        Typecho_Widget::widget('Widget_User')->pass('administrator');
        Helper::security()->protect();
    }

    private function adminBack(string $message, string $type = 'success'): void
    {
        $url = Typecho_Common::url('extending.php?panel=MailFlow%2Fmanage.php', Helper::options()->adminUrl);
        $url .= '&mf_msg=' . rawurlencode($message) . '&mf_type=' . rawurlencode($type);
        $this->response->redirect($url);
        exit;
    }

    private function respond(bool $ok, string $message, array $extra = []): void
    {
        $isAjax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
        if ($isAjax) {
            $this->response->throwJson(array_merge(['ok' => $ok, 'message' => $message], $extra));
        }

        $this->renderSimplePage($ok ? '操作成功' : '操作失败', $message);
    }

    private function renderSimplePage(string $title, string $message): void
    {
        $siteTitle = (string) (Helper::options()->title ?? 'Typecho');
        $home = (string) (Helper::options()->siteUrl ?? '/');
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' - ' . htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8') . '</title>';
        echo '<style>body{font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;background:#f6f7f9;margin:0;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:16px}.card{max-width:520px;width:100%;background:#fff;border:1px solid #e7e7e7;border-radius:14px;padding:22px}h1{margin:0 0 12px;font-size:20px}p{margin:0 0 16px;color:#555;line-height:1.8}.btn{display:inline-block;background:#111;color:#fff;text-decoration:none;border-radius:10px;padding:10px 14px;font-size:14px}</style>';
        echo '</head><body><div class="card"><h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p><a class="btn" href="' . htmlspecialchars($home, ENT_QUOTES, 'UTF-8') . '">返回首页</a></div></body></html>';
        exit;
    }
}
