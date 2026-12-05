# uub_sms_bazaar — WellCMS 3.0 接码/账号供需市场

> Telegram 生态的 B2B 供需撮合：群内 `/post` 采集 → AI 流水线（意图判断 + 字段抽取 +
> 联系方式裁定）→ 结构化货源/需求上架 → 文本撮合引擎自动回贴配对 → Mini App 浏览/
> 发布/评价/信誉/通知。配套基础设施：[uuub_ai_hub](../uuub_ai_hub/)（AI 调用必经）、
> [uuub_ai_translate](../uuub_ai_translate/)（多语言，软依赖可选）。

## 功能总览

- **Telegram 采集**：群内回复 `/post` 或私聊直发文本 → 收录队列 → AI 流水线自动
  区分货源/求购、抽数字段、裁定联系方式（广告原文 > 作者 bio 客服 > username，
  附证据校验防幻觉）→ 上架并回贴撮合结果。
- **文本撮合引擎**：品类/国家/服务三层归一（别名库 + AI 自动注册新黑话），
  类目级父子互认；新货源上架自动反匹配开放需求并私聊提醒。
- **Mini App（主使用端）**：信息流、AI 解析发布、评价/信誉/拉黑、通知偏好，
  按 Telegram 用户语言出界面（中/英）。
- **Web 端**：信息流与详情的服务端渲染页（SEO），多语言访客出译文。
- **治理**：品类三档策略（放行/人审/拒收）、频控、防轰炸链（每小时上限 →
  指纹窗口 → 反匹配间隔 → 用户偏好）。

## 环境要求

- WellCMS 3.0 + `uuub_ai_hub`（AI 调用；需在连接设置里配置 `intent` / `extract`
  两个槽位的 provider）
- 可选：`uuub_ai_translate`（内容多语言；不装则市场照常运行）
- Telegram Bot（BotFather 创建），业务方具备建群与频道运营能力

## 安装与部署路径

1. 后台安装启用插件 → 「接码供需市场 → 市场设置」完成品类开关、时效、频控等基础配置。
2. 「AI 服务中枢 → AI 连接设置」配置 provider，并绑定 `intent` / `extract` 槽位。
3. 「市场设置」填写 Bot Token（Mini App 验签与 Bot 通道共用，仅存服务器 0600 配置文件），
   「Webhook 配置」动作自动注册 webhook 并同步 Bot 命令菜单。
4. BotFather 将菜单按钮指向 Mini App 宿主页（站点 `/smsApp`），Web 回退页为 `/bazaar`。
5. 配置两个计划任务：

   ```
   php /www/wwwroot/wellcmsV3/bin/sms_pipeline.php >> /www/wwwroot/wellcmsV3/storage/logs/pipeline.log 2>&1
   ```

   （AI 流水线消费，每分钟；另翻译插件的 `uuub_ai_translate_worker` 如启用翻译同理。）

6. 群内发第一条广告 → `/post` → 观察「采集队列」与流水线日志跑通首单。

## 数据与隐私边界

- 数据表（`sms_listing` / `sms_demand` / `sms_raw_ingest` / `sms_tg_binding` 等）
  存业务数据，随卸载清理；Bot Token 与 webhook 密钥仅存 `config/sms.php`（0600，
  gitignore 覆盖，仓库只带 `sms.example.php` 模板）。
- 群消息作者不自动建站内账号（绑定 + 认领模型，见 `docs/方案v3.md` 设计——该文档
  不随开源发布）。

## 目录结构

```
Controllers/Frontend/   Mini App JSON API + Web 页 + Telegram webhook
Controllers/Admin/      市场设置 / 别名库 / 采集队列 / Webhook 配置
Services/               采集流水线 / 撮合 / 发布 / 通知 / 评价 / 翻译 provider（参考实现）
Language/{zh,en}/       语言包（Mini App 字典经 API 注入前端）
docs/踩坑记录.md         开发踩坑与方法论（已脱敏）
bin/../../bin/sms_pipeline.php   AI 流水线 worker（宝塔 cron 每分钟）
```

## 多语言

界面文案中英双语（Mini App 按 Telegram 用户 `language_code` 自动切换）；
内容翻译由 [uuub_ai_translate](../uuub_ai_translate/) 的 provider 接入
（`Services/SmsBazaarTranslateProvider.php` 即 payload 模式接入的参考实现），
用户发布的广告原文不做机翻（原文即商品信息）。
