# WPCOM AI Bridge

为 AI 客户端提供 Themer 系主题的远程 MCP 接口，可查询和修改主题设置、文章与分类设置，以及可视化编辑器中的页面模块。

## 环境要求

- WordPress 6.4+
- PHP 7.4+
- Themer 系主题
- 生产环境使用 HTTPS

## 安装

1. 将 `wpcom-ai-bridge` 目录上传到 `wp-content/plugins/`。
2. 在 WordPress 后台「插件」中启用 **WPCOM AI Bridge**。
3. 打开「设置 → WPCOM AI 接口」，查看接口地址和客户端配置。

## 客户端配置

在「用户 → 个人资料 → 应用程序密码」中创建密码，然后将以下配置加入支持远程 HTTP MCP 的客户端：

```json
{
  "servers": {
    "wpcom": {
      "type": "http",
      "url": "https://你的站点/wp-json/wpcom-ai/v1/mcp",
      "headers": {
        "Authorization": "Basic base64(用户名:应用程序密码)"
      }
    }
  }
}
```

仅支持本地 stdio 的客户端可使用 `@automattic/mcp-wordpress-remote` 连接同一地址。

## 功能

- 查询和修改主题、文章、页面及分类设置。
- 读取页面模块和 CSS，修改可视化编辑器页面。
- 新建文章、页面和分类项，上传图片并管理附件来源。
- 写入前预览变更，确认后执行，自动备份并支持回滚。
- 记录写入和回滚审计日志，可切换只读模式。
- 通过 MCP Resources 提供接口使用文档。
- WordPress 6.9+ 可同步使用 Abilities API。

接口鉴权使用 WordPress 应用程序密码，建议为 AI 客户端创建独立用户并按需分配权限。删除插件时会清理插件产生的备份、计划令牌和审计数据，不会删除主题或文章内容。

## 许可

GPL-2.0-or-later
