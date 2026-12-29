<?php
/**
 * WPCOM AI Bridge — MCP 端点
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_MCP_Server {

	const PROTOCOL_VERSION = '2025-06-18';

	const SUPPORTED_PROTOCOLS = array( '2025-06-18', '2025-03-26', '2024-11-05' );

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'rest_api_init', array( 'WPCOM_AI_Docs', 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'wpcom-ai/v1',
			'/mcp',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'handle' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
				// GET 用于 SSE 流；无状态模式下不需要长连接，明确告知客户端。
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'handle_get' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'handle_delete' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
			)
		);
	}

	public static function permission() {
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
		return true;
	}

	public static function handle_get() {
		return new WP_Error(
			'wpcom_ai_no_sse',
			'本服务以无状态模式运行，不提供 SSE 流；请直接 POST JSON-RPC 消息。',
			array( 'status' => 405 )
		);
	}

	public static function handle_delete() {
		return new WP_REST_Response( null, 204 );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$raw = $request->get_body();
			$body = $raw ? json_decode( $raw, true ) : null;
		}
		if ( ! is_array( $body ) ) {
			return self::rpc_error( null, -32700, '请求体不是合法 JSON' );
		}

		if ( array() === $body ) {
			return self::rpc_error( null, -32600, '空请求或空批次无效' );
		}

		$is_batch = $body === array_values( $body ) && isset( $body[0] );
		if ( $is_batch ) {
			if ( count( $body ) > 20 ) {
				return self::rpc_error( null, -32600, '批量请求不得超过 20 条' );
			}
			$write_count = 0;
			foreach ( $body as $item ) {
				if ( ! is_array( $item ) || ! isset( $item['method'] ) || 'tools/call' !== $item['method'] ) {
					continue;
				}
				$name = isset( $item['params']['name'] ) ? (string) $item['params']['name'] : '';
				$def  = WPCOM_AI_Tools::find( $name );
				if ( $def && empty( $def['readonly'] ) ) {
					$write_count++;
				}
			}
			if ( $write_count > 1 ) {
				return self::rpc_error( null, -32600, '批量请求中最多只能包含 1 个写操作' );
			}
		}
		if ( $is_batch ) {
			$responses = array();
			foreach ( $body as $item ) {
				$r = self::dispatch( $item );
				if ( $r instanceof WP_REST_Response && null !== $r->get_data() ) {
					$responses[] = $r->get_data();
				}
			}
			if ( ! $responses ) {
				return new WP_REST_Response( null, 202 );
			}
			return new WP_REST_Response( $responses, 200 );
		}

		return self::dispatch( $body );
	}

	private static function dispatch( $body ) {
		if ( ! is_array( $body ) || ! isset( $body['jsonrpc'], $body['method'] ) || '2.0' !== $body['jsonrpc'] || ! is_string( $body['method'] ) || '' === $body['method'] ) {
			return self::rpc_error( null, -32600, '无效的 JSON-RPC 请求' );
		}
		if ( array_key_exists( 'id', $body ) && ! is_string( $body['id'] ) && ! is_int( $body['id'] ) && ! is_float( $body['id'] ) && null !== $body['id'] ) {
			return self::rpc_error( null, -32600, 'JSON-RPC id 必须是字符串、数字或 null' );
		}
		$method = $body['method'];
		$id     = isset( $body['id'] ) ? $body['id'] : null;
		$params = isset( $body['params'] ) && is_array( $body['params'] ) ? $body['params'] : array();
		$is_notification = ! array_key_exists( 'id', $body );

		if ( $is_notification ) {
			return new WP_REST_Response( null, 202 );
		}

		switch ( $method ) {
			case 'initialize':
				$version = isset( $params['protocolVersion'] ) ? (string) $params['protocolVersion'] : self::PROTOCOL_VERSION;
				if ( ! in_array( $version, self::SUPPORTED_PROTOCOLS, true ) ) {
					$version = self::PROTOCOL_VERSION;
				}
				return self::rpc_result(
					$id,
					array(
						'protocolVersion' => $version,
						'capabilities'    => array(
							'tools'     => array( 'listChanged' => false ),
							'resources' => array( 'subscribe' => false, 'listChanged' => false ),
						),
						'serverInfo'      => array(
							'name'    => 'wpcom-ai-bridge',
							'title'   => 'WPCOM 主题 AI 接口',
							'version' => WPCOM_AI_BRIDGE_VERSION,
						),
						'instructions'    => '首次处理主题任务前用 resources/read 读取 wpcom://docs/usage，再按文档查询字段定义与执行操作；不支持 Resources 时调用 wpcom-ai-get-documentation。修改类工具均为两步：先 dry_run=true 取得 diff 并展示给用户确认，再以 confirmed=true 正式写入；写入前自动备份，可用 restore-backup 回滚。新建文章/页面/分类项用 create-content；删除、批量改状态等未覆盖的操作使用站点标准 WordPress REST API。',
					)
				);

			case 'notifications/initialized':
			case 'notifications/cancelled':
				return new WP_REST_Response( null, 202 );

			case 'ping':
				return self::rpc_result( $id, new stdClass() );

			case 'resources/list':
				return self::rpc_result( $id, array( 'resources' => WPCOM_AI_Docs::resources() ) );

			case 'resources/read':
				$resource = isset( $params['uri'] ) ? WPCOM_AI_Docs::read_resource( $params['uri'] ) : null;
				return $resource ? self::rpc_result( $id, $resource ) : self::rpc_error( $id, -32602, '文档资源不存在或 URI 无效' );

			case 'tools/list':
				return self::rpc_result( $id, array( 'tools' => self::tool_list() ) );

			case 'tools/call':
				return self::call_tool( $id, $params );

			default:
				if ( 0 === strpos( $method, 'notifications/' ) ) {
					return new WP_REST_Response( null, 202 );
				}
				if ( $is_notification ) {
					return new WP_REST_Response( null, 202 );
				}
				return self::rpc_error( $id, -32601, "不支持的方法: {$method}" );
		}
	}

	private static function tool_list() {
		$tools = array();
		foreach ( WPCOM_AI_Tools::definitions() as $def ) {
			$tools[] = array(
				'name'         => WPCOM_AI_Tools::mcp_name( $def['name'] ),
				'title'        => $def['label'],
				'description'  => $def['description'],
				'inputSchema'  => self::encode_schema( $def['input_schema'] ),
				'annotations'  => array(
					'title'       => $def['label'],
					'readOnlyHint'    => ! empty( $def['readonly'] ),
					'destructiveHint' => ! empty( $def['destructive'] ),
					'idempotentHint'  => ! empty( $def['readonly'] ),
				),
			);
		}
		return $tools;
	}

	private static function encode_schema( $schema ) {
		if ( isset( $schema['properties'] ) && $schema['properties'] instanceof stdClass ) {
			$schema['properties'] = new stdClass();
		} elseif ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) && empty( $schema['properties'] ) ) {
			$schema['properties'] = new stdClass();
		}
		return $schema;
	}

	private static function call_tool( $id, $params ) {
		$name  = isset( $params['name'] ) ? (string) $params['name'] : '';
		$input = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();

		$def = WPCOM_AI_Tools::find( $name );
		if ( ! $def ) {
			return self::rpc_error( $id, -32602, "未知工具: {$name}" );
		}

		$allowed = WPCOM_AI_Abilities::check_permission( $def, $input );
		if ( is_wp_error( $allowed ) ) {
			return self::tool_error(
				$id,
				array(
					'error' => $allowed->get_error_message(),
					'code'  => $allowed->get_error_code(),
				)
			);
		}

		$result = WPCOM_AI_Tools::execute( $def, $input );

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$payload = is_array( $data ) ? $data : array();
			$payload['error'] = $result->get_error_message();
			$payload['code']  = $result->get_error_code();
			return self::tool_error( $id, $payload );
		}

		return self::rpc_result(
			$id,
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => (string) wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ),
					),
				),
			)
		);
	}

	private static function tool_error( $id, $payload ) {
		return self::rpc_result(
			$id,
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ),
					),
				),
				'isError' => true,
			)
		);
	}

	private static function rpc_result( $id, $result ) {
		return new WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
			200
		);
	}

	private static function rpc_error( $id, $code, $message ) {
		$status = in_array( $code, array( -32700, -32600 ), true ) ? 400 : 200;
		return new WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => array(
					'code'    => $code,
					'message' => $message,
				),
			),
			$status
		);
	}

	public static function endpoint_url() {
		return rest_url( 'wpcom-ai/v1/mcp' );
	}
}
