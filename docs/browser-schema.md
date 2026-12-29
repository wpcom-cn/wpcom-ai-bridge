# 浏览器字段注册

`wpcom-ai-get-option-catalog` 返回 `no_catalog` 时，使用有浏览器操作能力的客户端，以管理员身份登录站点并读取字段定义。

## 打开面板

用 `get-site-context` 返回的 `admin_panel_url` 打开后台主题面板，等字段渲染完成。

## 逐选项卡提取字段

面板按选项卡分组，每次只渲染当前选项卡。逐个点开，各提取一次。

DOM 选择器：

| 内容 | 选择器 |
|------|--------|
| 字段行 | `.wpcom-field-item` |
| 标题 | `.wpcom-field-label` |
| 说明 | `small.wpcom-input-notice` |
| 存储键 + 当前值 | `input[type=hidden][name]`（**name 即存储键**） |

移动端配对值会额外输出 `{键}__pc` 与 `{键}__mobile`，**注册时只取主键**。

在浏览器里执行：

```js
(() => {
  const out = {};
  document.querySelectorAll('.wpcom-field-item').forEach(row => {
    const hidden = row.querySelector('input[type=hidden][name]');
    if (!hidden) return;
    const key = hidden.name;
    if (/__(pc|mobile)$/.test(key)) return;
    const label = row.querySelector('.wpcom-field-label');
    const notice = row.querySelector('small.wpcom-input-notice');
    const entry = { title: label ? label.textContent.trim() : key };
    if (notice) entry.desc = notice.textContent.trim();

    const sel = row.querySelector('select');
    const radios = row.querySelectorAll('input[type=radio]');
    const checks = row.querySelectorAll('input[type=checkbox]');
    if (sel) {
      entry.value_type = sel.multiple ? 'array' : 'string';
      entry.choices = {};
      sel.querySelectorAll('option').forEach(o => {
        if (o.value !== '') entry.choices[o.value] = o.textContent.trim();
      });
    } else if (radios.length) {
      entry.value_type = 'string';
      entry.choices = {};
      radios.forEach(r => { entry.choices[r.value] = (r.closest('label')||{}).textContent?.trim() || r.value; });
    } else if (checks.length) {
      entry.value_type = 'array';
    } else if (row.querySelector('.wp-color-picker, input[type=color]')) {
      entry.value_type = 'string(color)';
    } else if (row.querySelector('input[type=url]')) {
      entry.value_type = 'string(url)';
    } else if (row.querySelector('textarea, .wp-editor-area')) {
      entry.value_type = 'string(html)';
    } else {
      entry.value_type = 'string';
    }
    out[key] = entry;
  });
  return out;
})()
```

推断只是起点，按实际控件修正：开关记 `string("1"|"")`、长度记 `string(length)`、
值形如 `10px 20px` 记 `string(trbl)`、图标记 `string(icon)`、
附件记 `string(id)` 或 `array(id[])`、重复器记 `array(object[])`。
拿不准时用 `string`，并在展示 diff 时说明格式是推断的。

## 补齐隐藏字段

不满足显隐条件的字段不会渲染。分批处理：

- 先按现状提取一批；
- 切换控制显隐的开关/选择项，让隐藏字段显现，再提取一批；
- 重复器需至少存在一行才会渲染行字段。

分批注册即可，工具默认累积合并。

## 注册字段

```
wpcom-ai-register-option-schema { "fields": { …第 2 步的结果… } }
```

- 默认累积合并；`replace: true` 整体重置。
- 按用户+主题隔离，1 小时过期。
- 键名只允许字母/数字/下划线/连字符；上限 1000 项 / 512KB。

## 写入设置

```
get-theme-options → plan-theme-option-change / update-theme-options(dry_run=true)
→ 把 diff 展示给用户确认 → 带同一 plan_token、dry_run=false、confirmed=true 写入
```

## 注意事项

- dry-run 会带 `schema_source: "browser-observed"` 与 `observed_keys`，审计同样标注。
- 键名或格式有误时，写入后可用 `restore-backup` 回滚。

## 什么时候不需要本流程

- `get-option-catalog` 正常返回 → 直接用。
- 只读当前值（`get-theme-options`）→ 不需要字段定义。
- 页面模块 / 页面 CSS → 走运行时模块注册表，与本流程无关。