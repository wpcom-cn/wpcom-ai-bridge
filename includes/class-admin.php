<?php
/**
 * WPCOM AI Bridge — 后台连接说明页
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Admin {

	const PAGE_SLUG = 'wpcom-ai-bridge';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wpcom_ai_save_mode', array( __CLASS__, 'save_mode' ) );
	}

	/**
	 * 保存「只读模式」开关。
	 */
	public static function save_mode() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '权限不足', 'wpcom-ai-bridge' ) );
		}
		check_admin_referer( 'wpcom_ai_save_mode' );
		$mode = isset( $_POST['mode'] ) && 'read_only' === $_POST['mode'] ? 'read_only' : 'read_write';
		update_option( 'wpcom_ai_bridge_mode', $mode, false );
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG, 'updated' => '1' ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	public static function menu() {
		add_options_page(
			__( 'WPCOM AI 接口', 'wpcom-ai-bridge' ),
			__( 'WPCOM AI 接口', 'wpcom-ai-bridge' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * 环境状态检测。
	 *
	 * @return array
	 */
	private static function status() {
		global $wp_version;

		$adapter_active = false;
		if ( function_exists( 'is_plugin_active' ) ) {
			$adapter_active = is_plugin_active( 'mcp-adapter/mcp-adapter.php' );
		}
		if ( ! $adapter_active ) {
			$adapter_active = class_exists( 'WP\MCP\Core\McpAdapter' )
				|| is_dir( WP_PLUGIN_DIR . '/mcp-adapter' );
		}

		return array(
			'wp_version'    => $wp_version,
			'abilities'     => WPCOM_AI_Abilities::available(),
			'adapter'       => $adapter_active,
			'is_themer'     => defined( 'FRAMEWORK_PATH' ),
			'theme'         => wp_get_theme()->get_stylesheet(),
			'theme_name'    => wp_get_theme()->get( 'Name' ),
			'catalog'       => self::catalog_status(),
			// 非 HTTPS 站点 WordPress 默认禁用应用程序密码，会导致无法鉴权。
			'app_passwords' => function_exists( 'wp_is_application_passwords_available' )
				? (bool) wp_is_application_passwords_available()
				: true,
			'is_ssl'        => ( 0 === strpos( get_site_url(), 'https://' ) ),
		);
	}

	/**
	 * 字段定义状态（当前主题、字段数）。
	 */
	private static function catalog_status() {
		if ( ! class_exists( 'WPCOM_AI_Catalog' ) ) {
			require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-catalog.php';
		}
		$meta = WPCOM_AI_Catalog::meta();
		return array(
			'available'      => ! empty( $meta['available'] ),
			'theme'          => isset( $meta['theme'] ) ? $meta['theme'] : '',
			'field_count'    => isset( $meta['field_count'] ) ? (int) $meta['field_count'] : 0,
			'observed_count' => isset( $meta['observed_count'] ) ? (int) $meta['observed_count'] : 0,
		);
	}

	/**
	 * 渲染页面。
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$status   = self::status();
		$endpoint = WPCOM_AI_MCP_Server::endpoint_url();
		$user     = wp_get_current_user();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WPCOM AI 接口', 'wpcom-ai-bridge' ); ?></h1>

			<h2><?php esc_html_e( 'MCP 接口地址', 'wpcom-ai-bridge' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
					<tr>
						<th style="width:200px"><?php esc_html_e( '端点（远程 HTTP）', 'wpcom-ai-bridge' ); ?></th>
						<td><code style="font-size:13px"><?php echo esc_html( $endpoint ); ?></code></td>
					</tr>
					<tr>
						<th><?php esc_html_e( '传输方式', 'wpcom-ai-bridge' ); ?></th>
						<td><?php esc_html_e( 'MCP Streamable HTTP（无状态）', 'wpcom-ai-bridge' ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( '鉴权', 'wpcom-ai-bridge' ); ?></th>
						<td>
							<?php esc_html_e( 'HTTP Basic：用户名 + 应用程序密码。', 'wpcom-ai-bridge' ); ?><br>
							<a href="<?php echo esc_url( admin_url( 'profile.php#application-passwords' ) ); ?>" class="button button-small">
								<?php esc_html_e( '去创建应用程序密码', 'wpcom-ai-bridge' ); ?>
							</a>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( '访问模式', 'wpcom-ai-bridge' ); ?></th>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
								<input type="hidden" name="action" value="wpcom_ai_save_mode">
								<?php wp_nonce_field( 'wpcom_ai_save_mode' ); ?>
								<label><input type="radio" name="mode" value="read_write" <?php checked( ! WPCOM_AI_Tools::is_read_only() ); ?>>
									<?php esc_html_e( '读写', 'wpcom-ai-bridge' ); ?></label>
								<label><input type="radio" name="mode" value="read_only" <?php checked( WPCOM_AI_Tools::is_read_only() ); ?>>
									<?php esc_html_e( '只读', 'wpcom-ai-bridge' ); ?></label>
								<button type="submit" class="button"><?php esc_html_e( '保存', 'wpcom-ai-bridge' ); ?></button>
							</form>
						</td>
					</tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( '在 AI 客户端中配置', 'wpcom-ai-bridge' ); ?></h2>
			<p><?php esc_html_e( '支持远程 HTTP MCP 的客户端可使用以下配置：', 'wpcom-ai-bridge' ); ?></p>
			<pre style="max-width:900px;padding:12px;background:#f6f7f7;border:1px solid #dcdcde;overflow:auto"><?php echo esc_html( self::sample_config( $endpoint, $user->user_login ) ); ?></pre>

			<h2><?php esc_html_e( '环境状态', 'wpcom-ai-bridge' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<tbody>
					<?php
					self::row( __( 'WordPress 版本', 'wpcom-ai-bridge' ), $status['wp_version'] );
					self::row(
						__( '当前主题', 'wpcom-ai-bridge' ),
						$status['theme_name'] . ' (' . $status['theme'] . ')'
					);
					self::row_bool(
						__( 'Themer 系主题', 'wpcom-ai-bridge' ),
						$status['is_themer'],
						__( '工具可正常读写主题数据', 'wpcom-ai-bridge' ),
						__( '当前激活主题不是 Themer 系主题，主题相关工具会返回 not_themer 错误', 'wpcom-ai-bridge' )
					);
					self::row_bool(
						__( '应用程序密码', 'wpcom-ai-bridge' ),
						$status['app_passwords'],
						__( '可用', 'wpcom-ai-bridge' ),
						__( '不可用：生产环境需启用 HTTPS', 'wpcom-ai-bridge' )
					);
					self::row_bool(
						__( 'Abilities API', 'wpcom-ai-bridge' ),
						$status['abilities'],
						__( '可用', 'wpcom-ai-bridge' ),
						__( '不可用（需 WordPress 6.9+）', 'wpcom-ai-bridge' )
					);
					self::row_bool(
						__( '官方 MCP Adapter', 'wpcom-ai-bridge' ),
						$status['adapter'],
						__( '已安装', 'wpcom-ai-bridge' ),
						__( '未安装', 'wpcom-ai-bridge' )
					);

					$cat = $status['catalog'];
					if ( empty( $cat['available'] ) ) {
						self::row_bool(
							__( '设置字段定义', 'wpcom-ai-bridge' ),
							false,
							'',
							__( '当前主题没有注册设置字段。读取当前值仍可用；需要按字段校验与写入时，用 register-option-schema 从后台面板读取字段后注册。', 'wpcom-ai-bridge' )
						);
					} else {
						self::row(
							__( '设置字段定义', 'wpcom-ai-bridge' ),
							sprintf(
								/* translators: 1: theme, 2: field count, 3: registered count */
								__( '主题 %1$s，共 %2$d 个设置项（其中 %3$d 个来自注册）', 'wpcom-ai-bridge' ),
								$cat['theme'],
								$cat['field_count'],
								$cat['observed_count']
							)
						);
					}
					?>
				</tbody>
			</table>

			<?php if ( defined( 'WPCOM_AI_ALLOW_INSECURE_AUTH' ) && WPCOM_AI_ALLOW_INSECURE_AUTH && ! $status['is_ssl'] ) : ?>
				<div class="notice notice-warning" style="max-width:900px">
					<p><strong><?php esc_html_e( '不安全鉴权已开启', 'wpcom-ai-bridge' ); ?></strong>
						<?php esc_html_e( '本站非 HTTPS，但 WPCOM_AI_ALLOW_INSECURE_AUTH 已放开本插件路由的应用程序密码。凭据将以明文传输，仅限本地开发使用，切勿用于公网。', 'wpcom-ai-bridge' ); ?></p>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( '最近写入审计', 'wpcom-ai-bridge' ); ?></h2>
			<?php self::render_audit(); ?>
		</div>
		<?php
	}

	/**
	 * 渲染最近 20 条审计记录。
	 */
	private static function render_audit() {
		if ( ! class_exists( 'WPCOM_AI_Sanitizer' ) ) {
			require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-sanitizer.php';
		}
		if ( ! function_exists( 'wpcom_ai_audit_log' ) ) {
			require_once WPCOM_AI_BRIDGE_DIR . 'includes/class-handlers.php';
		}
		global $wpdb;
		wpcom_ai_audit_install();
		$table = wpcom_ai_audit_table();
		$rows  = $wpdb->get_results( "SELECT time,uid,tool,action,post_id,target,backup_id,result FROM {$table} ORDER BY id DESC LIMIT 20" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( '暂无写入记录。', 'wpcom-ai-bridge' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:900px"><thead><tr>';
		foreach ( array( '时间', '用户', '工具', '动作', '目标', '备份', '结果' ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$user   = get_userdata( (int) $r->uid );
			$target = (int) $r->post_id > 0 ? $r->target . ' #' . (int) $r->post_id : $r->target;
			echo '<tr>';
			echo '<td>' . esc_html( $r->time ) . '</td>';
			echo '<td>' . esc_html( $user ? $user->user_login : (string) $r->uid ) . '</td>';
			echo '<td>' . esc_html( $r->tool ) . '</td>';
			echo '<td>' . esc_html( $r->action ) . '</td>';
			echo '<td>' . esc_html( $target ) . '</td>';
			echo '<td><code style="font-size:11px">' . esc_html( $r->backup_id ) . '</code></td>';
			echo '<td>' . esc_html( $r->result ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * 示例配置。
	 */
	private static function sample_config( $endpoint, $user_login ) {
		$config = array(
			'servers' => array(
				'wpcom' => array(
					'type' => 'http',
					'url'  => $endpoint,
					'headers' => array(
						'Authorization' => 'Basic ' . 'base64(' . $user_login . ':应用程序密码)',
					),
				),
			),
		);
		return (string) wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	private static function row( $label, $value ) {
		echo '<tr><th style="width:200px">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
	}

	private static function row_bool( $label, $ok, $ok_text, $no_text ) {
		$badge = $ok
			? '<span style="color:#007017">●</span> '
			: '<span style="color:#996800">●</span> ';
		echo '<tr><th style="width:200px">' . esc_html( $label ) . '</th><td>'
			. $badge . esc_html( $ok ? $ok_text : $no_text )
			. '</td></tr>';
	}
}
