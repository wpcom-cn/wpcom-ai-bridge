# 使用指南

各工具的参数以 `tools/list` 返回的 `description` 和 `inputSchema` 为准。支持 MCP Resources 时用 `resources/list` 和 `resources/read` 读取文档；其他客户端可使用 `wpcom-ai-get-documentation`。

## 文档资源

| 文档 | MCP URI | 内容 |
|------|---------|------|
| 使用指南 | `wpcom://docs/usage` | 任务顺序、写入流程和通用约定 |
| 设置字段 | `wpcom://docs/settings` | 主题、文章、分类设置与值格式 |
| 可视化编辑器 | `wpcom://docs/visual-editor` | 页面模块树与页面 CSS |
| 浏览器字段注册 | `wpcom://docs/browser-schema` | `no_catalog` 时读取后台字段并注册 |
| 扩展字段 | `wpcom://docs/customization` | 自定义设置项与模块的可见性 |

## 任务顺序

1. 调 `wpcom-ai-get-site-context`，确认当前主题、权限和字段定义状态。
2. 修改设置前读取 `wpcom://docs/settings`，操作页面模块前读取 `wpcom://docs/visual-editor`。
3. 用 `wpcom-ai-get-option-catalog` 或 `wpcom-ai-get-module-schema` 查询字段定义，再读取当前值。
4. 字段引用分类、文章、附件或图标时，按 schema 的 `data_source` 调 `wpcom-ai-get-content-options` 获取真实候选值。
5. 写入前生成 diff 并向用户展示，得到确认后再正式写入。
6. 前台未反映变更时清理站点缓存。

## 写入约定

- 写工具默认 `dry_run=true`，返回计划、diff 和 `plan_token`，不修改站点。
- 正式写入必须带同一个 `plan_token`、`dry_run=false` 和 `confirmed=true`。
- `plan_token` 有效期 15 分钟且只能使用一次，绑定用户、工具、目标和内容；内容改变后必须重新 dry-run。
- 主题设置、对象设置、页面模块和页面 CSS 正式写入还必须带 dry-run 返回的 `base_revision`。版本不匹配时重新读取并生成计划。
- 写入前自动备份，返回 `backup_id`；`wpcom-ai-restore-backup` 可回滚。
- 其他内容操作使用站点标准 WordPress REST API `/wp-json/wp/v2/`。
- 模块 `raw` 和 CSS 全文应保真读写。

## 字段与值

- 不凭记忆猜设置键名、模块类型或字段名。
- 按 `value_type` 构造值；有 `choices` 时必须使用候选键。
- 主题设置重复器是等长平行数组；页面模块重复器是对象数组。
- 单图字段存附件 ID 标量，多图字段存附件 ID 数组。
- 开关存储为字符串 `"1"` / `"0"`，不是布尔值。
- 详见 `wpcom://docs/settings` 和模块 schema。

## 没有字段定义时

`get-option-catalog` 返回 `no_catalog` 时，读取 `wpcom://docs/browser-schema`，从后台面板提取字段定义，再调 `wpcom-ai-register-option-schema` 注册。

页面模块和页面 CSS 不需要这个流程。

## 只读模式

只读模式下 `tools/list` 不返回写工具，写工具调用也会被拒绝。站点管理员可在「设置 → WPCOM AI 接口」切换访问模式。
