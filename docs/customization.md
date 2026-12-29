# 自定义字段与模块在 MCP 中的可见性

主题、子主题或插件用 Themer 的 hook 追加的设置项与模块，MCP 会直接读到。

## 自定义设置项

通过 `wpcom_settings`（主题设置）、`wpcom_post_metas`（文章设置）、
`wpcom_tax_metas`（分类设置）追加的字段，会出现在 `wpcom-ai-get-option-catalog` 中，
标记 `source: "runtime"`。

- 字段定义（标题、值格式、候选值、默认值、显隐条件）由注册时的定义推导
- 当前值用 `wpcom-ai-get-theme-options` 读取
- 写入走同一个 `plan-theme-option-change` → `update-theme-options` 流程

## 自定义模块

通过 `register_module()` 注册的模块会自动出现在 `wpcom-ai-list-registered-modules`，
父主题与子主题的模块都在内；子主题可以覆盖父主题的同名模块。

- 清单含 id、名称、图标、缩略图地址、字段名清单
- 完整字段定义用 `wpcom-ai-get-module-schema {type}`
- 页面里用它搭建的方式与内置模块一致

## 小工具

边栏小工具的配置不在 MCP 工具范围内，需在后台「外观 → 小工具」操作。
MCP 可读取边栏位置与数量（`export-theme-snapshot`）。

## 需要写代码时

注册设置项、开发模块与小工具的写法见对应主题的开发文档；本文只覆盖通过 MCP 操作站点数据。