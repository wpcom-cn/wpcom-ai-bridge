# 可视化编辑器

## 页面结构

使用「可视化编辑器」模板的页面由模块树组成，模块可嵌套：

- **边栏布局**是容器，主内容与边栏各放子模块
- **Tab 类模块**是容器，每个 Tab 内放子模块
- 其余为内容模块

每个模块实例有唯一 `id`，前台对应 `<section id="modules-{id}">`。

模块种类与字段因主题不同，用 `wpcom-ai-list-registered-modules` 查当前站点的实际清单。

## 我的模块

常用模块组合可保存为「我的模块」：

- **引用保存**：页面里的模块变成引用，改「我的模块」时所有引用处同步更新
- **复制保存**：拷贝一份独立副本

引用模块在页面数据里类型为 `my-module`，通过 `mid` 指向对应的「我的模块」。

## 页面设置

可视化编辑器右上角「页面设置」：

- **页面标题**
- **设为首页**：开关。开启后该页成为站点首页；关闭且原本是首页时取消
- **自定义 CSS**：仅当前页生效

## 用 MCP 操作页面模块

### 查看

```
wpcom-ai-get-page-modules {post_id, full:false}   → 模块清单（id/type/depth/title）
wpcom-ai-get-page-modules {post_id, full:true}    → 含每个模块完整 settings 与 raw
```

### 修改

`wpcom-ai-update-page-modules` 是**整树替换**：

1. `get-page-modules(full:true)` 取 `raw` 与 `revision`
2. 在 `raw` 上修改：
   - 新增模块：写 `{type, id, settings}`，`settings` 用模块 schema 的 `defaults` 再覆盖需要的项；
     `id` 取不与现有冲突的短随机串，`type` 必须已注册
   - 删除模块：从数组移除（容器子模块在 `settings.modules` / `tabs` 里）
   - 排序：调整数组顺序
3. `update-page-modules {post_id, modules, base_revision, dry_run:true}` 校验
4. 展示变更摘要给用户确认
5. 带同一 `base_revision` + `plan_token`、`dry_run=false, confirmed=true` 写入
6. 提示用户到前台验证

字段取值前先看模块 schema 的 `data_source`，需要真实数据时用 `get-content-options` 取。

### 校验规则

- 每个节点必须有 `type`，且为已注册模块类型
- `settings` 里不允许出现该模块 schema 之外的未知字段
  （通用键 `modules-id`/`parent-id`/`modules`/`grids`/`tabs`/`mid`/`animate` 与 `*_mobile` 变体除外）
- 校验失败会返回具体错误位置，修正后再提交

### 页面 CSS

`wpcom-ai-update-page-css {post_id, css, base_revision, dry_run, confirmed}`。
允许 `@import`、站外资源与 data 图片；禁止 `expression(`、`javascript:`、`</style>`、`behavior:`、`-moz-binding`；上限 200KB。

## 常见问题

| 问题 | 处理 |
|------|------|
| 改了模块前台没变化 | 清缓存后强刷（Cmd+Shift+R） |
| 页面白屏 | 模块数据损坏，用最近备份 `wpcom-ai-restore-backup` 回滚 |
| 找不到可视化编辑入口 | 确认页面模板是「可视化编辑器」、当前用户有目标页面的编辑权限 |
| 模块编辑面板空白 | 模块类型未注册（旧数据或主题未更新），核对 `wpcom-ai-list-registered-modules` |
| 边栏不显示小工具 | 到「外观 → 小工具」或主题设置里的边栏设置检查对应边栏 |