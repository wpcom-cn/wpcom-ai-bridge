<?php
/**
 * Plugin Name: WPCOM AI Bridge
 * Plugin URI: https://www.wpcom.cn
 * Update URI: https://github.com/wpcom-cn/wpcom-ai-bridge
 * Description: 为 AI 客户端提供 Themer 系主题的远程 MCP 接口，可查询和修改主题、文章与分类设置，以及可视化编辑器页面模块。
 * Version: 1.0.0
 * Author: WPCOM
 * Author URI: https://www.wpcom.cn
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: wpcom-ai-bridge
 */

defined( 'ABSPATH' ) || exit;

define( 'WPCOM_AI_BRIDGE_VERSION', '1.0.0' );
define( 'WPCOM_AI_BRIDGE_FILE', __FILE__ );
define( 'WPCOM_AI_BRIDGE_DIR', plugin_dir_path( __FILE__ ) );

require_once WPCOM_AI_BRIDGE_DIR . 'includes/functions.php';
require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-media.php';
require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-docs.php';
require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-updater.php';
require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-tools.php';
require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-abilities.php';
require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-mcp-server.php';
require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-admin.php';

add_action( 'plugins_loaded', array( 'WPCOM_AI_Abilities', 'init' ), 20 );

WPCOM_AI_MCP_Server::init();
WPCOM_AI_Admin::init();
WPCOM_AI_Media::init();
WPCOM_AI_Updater::init();

// 仅限本地开发：仅对本插件和 Abilities 的 REST 路由启用非 HTTPS 应用程序密码。
if ( defined( 'WPCOM_AI_ALLOW_INSECURE_AUTH' ) && WPCOM_AI_ALLOW_INSECURE_AUTH ) {
	add_filter(
		'wp_is_application_passwords_available',
		function ( $available ) {
			if ( $available ) {
				return true;
			}
			$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : '';
			$rest_path = '/' . rest_get_url_prefix() . '/';
			$pos = strpos( $path, $rest_path );
			if ( false === $pos ) {
				return false;
			}
			$route = substr( $path, $pos + strlen( $rest_path ) );
			return 'wpcom-ai/v1/mcp' === $route || 0 === strpos( $route, 'wp-abilities/v1/' );
		}
	);
}

register_activation_hook(
	__FILE__,
	function () {
		update_option( 'wpcom_ai_bridge_version', WPCOM_AI_BRIDGE_VERSION );
		require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-sanitizer.php';
		require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-handlers.php';
		wpcom_ai_audit_install();
	}
);
