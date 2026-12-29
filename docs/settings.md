# 主题设置与文章/分类设置

## 主题设置

后台「主题设置」面板，按选项卡分组。选项卡与字段因主题不同，
一律以 `wpcom-ai-get-option-catalog` 返回为准（`tabs` 给选项卡与字段名清单）。

### 字段定义

```json
{
  "excerpt_len": {
    "title": "摘要长度",
    "tab": "常规设置",
    "value_type": "string",
    "desc": "文章列表摘要字数截取长度",
    "default": "90"
  },
  "multimage": {
    "title": "列表风格",
    "value_type": "string",
    "choices": { "": "默认风格", "0": "单图风格", "1": "多图风格", "2": "大图风格" }
  }
}
```

| 字段 | 说明 |
|------|------|
| `title` | 面板里显示的名称 |
| `tab` | 所在选项卡（告诉用户去后台哪里找） |
| `desc` | 设置说明 |
| `value_type` | 值格式（写入校验依据） |
| `choices` | 候选值，键=存储值、值=显示名 |
| `default` | 默认值 |
| `filter` | 显隐条件（依赖其他字段的值） |
| `mobile` | 另有 `{key}_mobile` 移动端配对值 |
| `repeat_row` | 重复器的行字段（等长平行数组） |
| `protected` | 凭据类设置项：可写新值，当前值不返回 |

### 查询与修改

查询：`wpcom-ai-get-option-catalog`（可带 `search` / `keys`），再 `wpcom-ai-get-theme-options` 取当前值。

主题设置需要 `manage_options`。修改：`wpcom-ai-plan-theme-option-change` 生成 diff → 用户确认 →
`wpcom-ai-update-theme-options`（先 `dry_run=true` 拿 `plan_token`，再带同一令牌 `confirmed=true` 写入）。

写入是按键合并：只改提交的键。写入前自动备份，可用 `wpcom-ai-restore-backup` 回滚。
保存后框架会重建静态样式；站点开了静态缓存时提示用户清缓存。

### 重复器（平行数组）

主题面板的重复器（如幻灯片、页脚图标、筛选工具）存储上**每个子字段是一个等长数组**：

```json
{
  "slider_title": ["标题1", "标题2"],
  "slider_img":   ["101", "102"],
  "slider_url":   ["/a, _blank", "/b"]
}
```

增删一行 = 同组所有子字段数组同步增删同一位置；调整顺序要整组同步重排。
字段定义里 `repeat_row: true` 标记这类字段，`title` 带「组名·」前缀标识同组。

## 文章设置

每篇文章编辑页的「设置选项」。字段来自主题与插件的 `wpcom_post_metas`。

读取用 `wpcom-ai-get-post-settings`，返回键可直接用于 `update-settings`。
修改使用 `wpcom-ai-update-settings {post_id, settings}`，需要目标文章的 `edit_post`；
值为 `null` 删除对应字段。也可同时用 `categories` / `tags` / `taxonomies` 更新分类挂载。

## 分类设置

分类/标签/专题编辑页的「设置选项」。字段来自 `wpcom_tax_metas`，按分类法不同而不同。

读取用 `wpcom-ai-get-term-settings`。修改使用
`wpcom-ai-update-settings {term_id, taxonomy, settings}`，需要目标分类项的 `edit_term`。

## 页面级设置

可视化编辑器页面的「页面设置」（详见 `wpcom://docs/visual-editor`）：

- 页面标题
- 设为首页（开关）
- 自定义 CSS（仅当前页生效；全站 CSS 在主题设置里）

## 值格式校验

写入前按 `value_type` 校验：

| value_type | 合法值示例 |
|------------|-----------|
| `string` | `"120"` |
| `string("1"|"")` | `"1"` / `"0"` |
| `string(color)` | `"#ff0000"`、`"rgba(255,0,0,0.5)"`、`""` |
| `string(color|gradient)` | 颜色，或 `{"c1":"#fff","c2":"#000","d":0}` |
| `string(length)` | `"32px"`、`"5%"` |
| `string(trbl)` | `"10px 20px"` |
| `string(url)` | `"https://…"`、`"/path"`、`"https://…, _blank, nofollow"` |
| `string(url|id)` | `"https://…/a.jpg"` 或 `"101"` |
| `string(icon)` | `"fa:star"`、`"mti:home"`、`"https://…/icon.png"` |
| `array` | `["1","2"]` |
| `array(id[])` | `["101","102"]` |
| `array(object[])` | 见重复器规则 |
| 带 `choices` | 键之一，如 `"2"` |

`wpcom-ai-plan-theme-option-change` 会自动校验并返回 `validation` 错误清单；
有校验错误时不要写入，先反馈给用户。