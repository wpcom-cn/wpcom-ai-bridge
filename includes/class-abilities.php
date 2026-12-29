<?php
/**
 * WPCOM AI Bridge — WordPress Abilities API 适配层
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Abilities {

	/**
	 * Abilities API 是否可用（WP 6.9+ 核心，或早期 abilities-api 插件）。
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' );
	}

	/**
	 * 挂载注册钩子。
	 */
	public static function init() {
		if ( ! self::available() ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * 注册 ability 分类（必须先于 abilities 注册）。
	 */
	public static function register_category() {
		wp_register_ability_category(
			WPCOM_AI_Tools::CATEGORY,
			array(
				'label'       => __( 'Themer 主题', 'wpcom-ai-bridge' ),
				'description' => __( '查询与修改 Themer 系主题（justnews 等）的主题设置、文章/分类设置，以及可视化编辑器页面模块。', 'wpcom-ai-bridge' ),
			)
		);
	}

	/**
	 * 注册全部 abilities。
	 */
	public static function register_abilities() {
		$defs = WPCOM_AI_Tools::definitions();
		foreach ( $defs as $def ) {
			self::register_one( $def );
		}
		foreach ( $defs as $def ) {
			if ( 'update-settings' === $def['name'] ) {
				$def['name'] = 'update-post-settings';
				self::register_one( $def );
				break;
			}
		}
	}

	/**
	 * 注册单个 ability。
	 *
	 * @param array $def 工具定义。
	 */
	private static function register_one( $def ) {
		$name = WPCOM_AI_Tools::ability_name( $def['name'] );

		$args = array(
			'label'        => $def['label'],
			'description'  => $def['description'],
			'category'     => WPCOM_AI_Tools::CATEGORY,
			// 始终声明 input_schema（无参工具为空 properties + default 空对象），
			// 这样 execute() / execute([]) / execute(new stdClass()) 都能通过校验。
			'input_schema' => $def['input_schema'],
			// 闭包捕获 $def，避免依赖执行期 hook 追踪当前 ability。
			'execute_callback'    => static function ( $input = null ) use ( $def ) {
				return WPCOM_AI_Tools::execute( $def, $input );
			},
			'permission_callback' => static function ( $input = null ) use ( $def ) {
				return WPCOM_AI_Abilities::check_permission( $def, $input );
			},
			'meta' => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => ! empty( $def['readonly'] ),
					'destructive' => ! empty( $def['destructive'] ),
					'idempotent'  => ! empty( $def['readonly'] ),
				),
				// 官方 MCP Adapter 的默认 server 只暴露带此标记的 ability。
				'mcp'       => array(
					'public' => true,
				),
				// 自有元信息，便于调试与文档对照。
				'wpcom_ai' => array(
					'short_name' => $def['name'],
					'capability' => $def['capability'],
					'mcp_tool'   => WPCOM_AI_Tools::mcp_name( $def['name'] ),
				),
			),
		);

		/**
		 * 过滤 ability 注册参数。
		 *
		 * 例如关闭某个写工具的 MCP 公开暴露：
		 *   add_filter('wpcom_ai_ability_args', function($args, $name){
		 *       if ($name === 'wpcom-ai/update-page-modules') {
		 *           $args['meta']['mcp']['public'] = false;
		 *       }
		 *       return $args;
		 *   }, 10, 2);
		 *
		 * @param array  $args 注册参数。
		 * @param string $name ability 全名。
		 * @param array  $def  工具定义。
		 */
		$args = apply_filters( 'wpcom_ai_ability_args', $args, $name, $def );

		wp_register_ability( $name, $args );
	}

	/**
	 * 权限检查。
	 *
	 * Abilities API 在定义了 input_schema 时会把 input 传进来，
	 * 可按具体对象做上下文权限判断。
	 *
	 * @param array $def   工具定义。
	 * @param mixed $input 输入。
	 * @return true|WP_Error
	 */
	public static function check_permission( $def, $input = null ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'wpcom_ai_unauthenticated',
				'需要身份验证：请使用 WordPress 应用程序密码（Authorization: Basic base64(user:app_password)）',
				array( 'status' => 401 )
			);
		}

		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return new WP_Error(
				'wpcom_ai_forbidden',
				'MCP 仅面向站点日常管理，需要编辑及以上权限（edit_others_posts）',
				array( 'status' => 403 )
			);
		}

		if ( ! current_user_can( $def['capability'] ) ) {
			return new WP_Error(
				'wpcom_ai_forbidden',
				sprintf( '权限不足：需要 %s 能力', $def['capability'] ),
				array( 'status' => 403 )
			);
		}

		// 上下文权限：涉及具体文章/页面时逐个校验。
		if ( is_array( $input ) && ! empty( $input['post_id'] ) ) {
			$post_id = (int) $input['post_id'];
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return new WP_Error(
					'wpcom_ai_forbidden',
					sprintf( '无权操作文章/页面 %d', $post_id ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}
}
