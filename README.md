# MailFlow

MailFlow 是一个面向 Typecho 的本地化邮件订阅插件，提供双重确认订阅、文章推送、发送队列、发送统计与后台管理能力。

## 快速使用

1. 在 Typecho 后台启用 `MailFlow`。
2. 在插件设置中配置发信通道（SMTP/SendGrid/Mailgun/SES）与发件人信息。
3. 在主题中插入：
   - 短代码：`[mailflow-form]`
   - 模板函数：`<?php MailFlow_Plugin::renderForm(); ?>`
4. 访问后台 `控制台 -> MailFlow` 管理订阅者、执行队列、手动群发、导入导出 CSV。
5. 若出现历史积压任务，可在面板使用“清空发送队列”快速止损；也可使用“清理日志”“清除发送记录”进行后台数据清理。

## 本地存储

所有数据均写入插件目录 `storage/`：

- `subscribers.json`
- `queue.json`
- `stats.json`
- `state.json`
- `digest.json`
- `sent.json`
- `logs/*.log`

## 说明

- 默认启用双重确认订阅。
- 每封邮件自动附带退订链接。
- 支持即时发送 / 每日摘要 / 每周周报三种模式。
- 默认不会在首次启用时补发历史文章；仅对后续新发布文章生效。
- 同一篇文章默认仅推送一次，避免旧文章重复触发发送。
- 邮件模板支持三种预设样式：`简约卡片（Vue3Admin）`、`默认（CommentNotifier）`、`PureMail（CommentNotifier）`，可在管理面板下拉选择并一键应用。
