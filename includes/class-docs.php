<?php
/**
 * 插件内置使用文档，通过 MCP Resources 与同鉴权 REST 路由提供。
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Docs {

	private static function pages() {
		return array(
			'usage'          => '使用指南',
			'settings'       => '设置字段与值格式',
			'visual-editor'  => '可视化编辑器',
			'browser-schema' => '浏览器字段注册',
			'customization'  => '扩展字段与模块',
		);
	}

	public static function register_routes() {
		register_rest_route(
			'wpcom-ai/v1',
			'/docs/(?P<page>[a-z-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_read' ),
				'permission_callback' => array( 'WPCOM_AI_MCP_Server', 'permission' ),
				'args'                => array(
					'page' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	public static function rest_read( $request ) {
		$page = (string) $request->get_param( 'page' );
		$content = self::read( $page );
		if ( null === $content ) {
			return new WP_Error( 'wpcom_ai_doc_not_found', '文档不存在', array( 'status' => 404 ) );
		}
		return new WP_REST_Response(
			array(
				'page'    => $page,
				'title'   => self::pages()[ $page ],
				'content' => $content,
			)
		);
	}

	public static function context() {
		return array(
			'usage_uri'  => self::uri( 'usage' ),
			'usage_url'  => self::url( 'usage' ),
			'instruction' => '首次处理主题任务前读取使用指南；通过 resources/read 或 get-documentation 获取。',
			'resources'  => self::resources(),
		);
	}

	public static function resources() {
		$resources = array();
		foreach ( self::pages() as $page => $title ) {
			$resources[] = array(
				'uri'         => self::uri( $page ),
				'name'        => 'WPCOM AI Bridge：' . $title,
				'description' => $title,
				'mimeType'    => 'text/markdown',
			);
		}
		return $resources;
	}

	public static function read_resource( $uri ) {
		$parts = wp_parse_url( (string) $uri );
		if ( ! is_array( $parts ) || 'wpcom' !== ( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) || 'docs' !== ( isset( $parts['host'] ) ? $parts['host'] : '' ) ) {
			return null;
		}
		$page = trim( isset( $parts['path'] ) ? $parts['path'] : '', '/' );
		$content = self::read( $page );
		if ( null === $content ) {
			return null;
		}
		return array(
			'contents' => array(
				array(
					'uri'      => self::uri( $page ),
					'mimeType' => 'text/markdown',
					'text'     => $content,
				),
			),
		);
	}

	public static function read( $page ) {
		$page = (string) $page;
		if ( ! isset( self::pages()[ $page ] ) ) {
			return null;
		}
		$content = file_get_contents( WPCOM_AI_BRIDGE_DIR . 'docs/' . $page . '.md' );
		return false === $content ? null : $content;
	}

	public static function uri( $page ) {
		return 'wpcom://docs/' . $page;
	}

	public static function url( $page ) {
		return rest_url( 'wpcom-ai/v1/docs/' . $page );
	}
}
