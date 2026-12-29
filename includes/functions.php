<?php
/**
 * WPCOM AI Bridge — 公共函数与响应载体
 *
 * handler 通过 wpcom_ai_ok() / wpcom_ai_fail() 结束，二者抛出 WPCOM_AI_Response，
 * 由主插件的 tools/call 分发器捕获并转为 JSON-RPC 响应。
 * 身份由 WordPress REST 鉴权（应用程序密码）确定，无需再手动设置用户。
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * handler 的返回载体（借异常做控制流，类似 wp_die）。
 */
class WPCOM_AI_Response extends Exception {
	/** @var bool 成功与否。 */
	public $ok;
	/** @var mixed 已脱敏的结果或错误结构。 */
	public $payload;

	public function __construct( $ok, $payload ) {
		$this->ok      = (bool) $ok;
		$this->payload = $payload;
		parent::__construct( is_string( $payload ) ? $payload : 'wpcom-ai-response' );
	}
}

/**
 * 成功返回（全脱敏通道：用于含真实设置值的输出）。
 *
 * @param mixed $result 结果。
 */
function wpcom_ai_ok( $result ) {
	throw new WPCOM_AI_Response( true, WPCOM_AI_Sanitizer::clean( $result ) );
}

/**
 * 成功返回（保真通道，不整体过 clean()）。
 *
 * 用于需要原样写回的载荷（模块 raw、CSS 全文）。调用方须逐字段处理：
 * 展示字段用 clean()，写回字段用 clean_faithful()。
 *
 * @param mixed $result 已由调用方逐字段处理过的结果。
 */
function wpcom_ai_ok_faithful( $result ) {
	throw new WPCOM_AI_Response( true, $result );
}

/**
 * 成功返回（元数据通道：仅字符串清洗，不按键名丢弃）。
 * 用于字段目录 / 模块 schema 等纯定义数据——凭据类字段的「定义」可展示，值仍不可读。
 *
 * @param mixed $result 结果。
 */
function wpcom_ai_ok_meta( $result ) {
	throw new WPCOM_AI_Response( true, WPCOM_AI_Sanitizer::clean_meta( $result ) );
}

/**
 * 失败返回。
 *
 * @param string $message 错误信息。
 * @param array  $extra   附加字段（code / validation / errors …）。
 */
function wpcom_ai_fail( $message, $extra = array() ) {
	throw new WPCOM_AI_Response( false, array_merge( array( 'error' => $message ), $extra ) );
}

/**
 * capability 断言。
 *
 * @param string $cap  能力名。
 * @param string $what 说明（用于错误信息）。
 */
function wpcom_ai_require( $cap, $what = '' ) {
	if ( ! current_user_can( $cap ) ) {
		wpcom_ai_fail(
			sprintf( '权限不足：需要 %s%s', $cap, $what ? "（{$what}）" : '' ),
			array( 'code' => 'forbidden', 'required_capability' => $cap )
		);
	}
}

/**
 * 断言当前是 Themer 系主题。
 */
function wpcom_ai_require_framework() {
	if ( ! defined( 'FRAMEWORK_PATH' ) ) {
		wpcom_ai_fail(
			'当前激活主题不是 Themer 系主题（FRAMEWORK_PATH 未定义）',
			array( 'code' => 'not_themer', 'active_theme' => wp_get_theme()->get_stylesheet() )
		);
	}
}

/**
 * 取框架全局 Panel 实例。
 */
function wpcom_ai_panel() {
	global $wpcom_panel;
	if ( ! $wpcom_panel ) {
		wpcom_ai_fail( '框架未就绪（$wpcom_panel 不存在）', array( 'code' => 'no_panel' ) );
	}
	return $wpcom_panel;
}

/**
 * 取参数。
 */
function wpcom_ai_arg( $args, $key, $default = null ) {
	return isset( $args[ $key ] ) ? $args[ $key ] : $default;
}

/**
 * 取正整数 ID 参数，非法则失败。
 */
function wpcom_ai_id( $args, $key = 'id' ) {
	$id = (int) wpcom_ai_arg( $args, $key, 0 );
	if ( $id <= 0 ) {
		wpcom_ai_fail( sprintf( '参数 %s 必须是正整数', $key ), array( 'code' => 'bad_args' ) );
	}
	return $id;
}

/**
 * 检查文章对象编辑权限并返回文章。
 *
 * @param int $post_id 文章 ID。
 * @return WP_Post
 */
function wpcom_ai_require_post( $post_id ) {
	$post = get_post( (int) $post_id );
	if ( ! $post ) {
		wpcom_ai_fail( "文章 {$post_id} 不存在", array( 'code' => 'not_found' ) );
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		wpcom_ai_fail( "无权操作文章 {$post->ID}", array( 'code' => 'forbidden' ) );
	}
	return $post;
}

/**
 * 检查分类项权限并返回分类项。
 *
 * @param int    $term_id  分类项 ID。
 * @param string $taxonomy 分类法，可为空。
 * @param string $cap      edit_term、assign_term 或 delete_term。
 * @return WP_Term
 */
function wpcom_ai_require_term( $term_id, $taxonomy = '', $cap = 'edit_term' ) {
	$term = get_term( (int) $term_id, $taxonomy ?: null );
	if ( ! $term || is_wp_error( $term ) ) {
		wpcom_ai_fail( "分类项 {$term_id} 不存在", array( 'code' => 'not_found' ) );
	}
	if ( ! current_user_can( $cap, $term->term_id ) ) {
		wpcom_ai_fail( "无权操作分类项 {$term_id}", array( 'code' => 'forbidden', 'required_capability' => $cap ) );
	}
	return $term;
}

/**
 * 检查分类法管理权限。
 *
 * @param string $taxonomy 分类法。
 * @return WP_Taxonomy
 */
function wpcom_ai_require_manage_terms( $taxonomy ) {
	$tax_obj = get_taxonomy( $taxonomy );
	if ( ! $tax_obj ) {
		wpcom_ai_fail( "分类法 {$taxonomy} 不存在", array( 'code' => 'bad_taxonomy' ) );
	}
	if ( ! current_user_can( $tax_obj->cap->manage_terms ) ) {
		wpcom_ai_fail(
			"管理 {$taxonomy} 分类项需要 {$tax_obj->cap->manage_terms} 能力",
			array( 'code' => 'forbidden', 'required_capability' => $tax_obj->cap->manage_terms )
		);
	}
	return $tax_obj;
}

/**
 * 检查文章类型创建及状态权限。
 *
 * @param string $post_type 文章类型。
 * @param string $status    目标状态。
 * @return WP_Post_Type
 */
function wpcom_ai_require_post_type( $post_type, $status = 'draft' ) {
	$type_obj = get_post_type_object( $post_type );
	if ( ! $type_obj ) {
		wpcom_ai_fail(
			"文章类型 {$post_type} 不存在",
			array( 'code' => 'bad_post_type', 'available' => get_post_types( array( 'public' => true ), 'names' ) )
		);
	}
	if ( ! current_user_can( $type_obj->cap->create_posts ) ) {
		wpcom_ai_fail(
			"无权创建 {$post_type}",
			array( 'code' => 'forbidden', 'required_capability' => $type_obj->cap->create_posts )
		);
	}
	if ( in_array( $status, array( 'publish', 'private' ), true ) && ! current_user_can( $type_obj->cap->publish_posts ) ) {
		wpcom_ai_fail(
			"设为 {$status} 需要 {$type_obj->cap->publish_posts} 能力",
			array( 'code' => 'forbidden', 'required_capability' => $type_obj->cap->publish_posts )
		);
	}
	return $type_obj;
}

/**
 * 检查可视化编辑器权限。
 *
 * @param int $post_id 页面 ID。
 * @return WP_Post
 */
function wpcom_ai_require_visual_editor( $post_id ) {
	$post = wpcom_ai_require_post( $post_id );
	if ( ! current_user_can( 'customize' ) ) {
		wpcom_ai_fail( '使用可视化编辑器需要 customize 能力', array( 'code' => 'forbidden', 'required_capability' => 'customize' ) );
	}
	return $post;
}

/**
 * 检查页面 CSS 权限。
 *
 * @param int $post_id 页面 ID。
 * @return WP_Post
 */
function wpcom_ai_require_page_css( $post_id ) {
	return wpcom_ai_require_visual_editor( $post_id );
}

/**
 * 设置中包含可视化编辑器数据时检查对应权限。
 *
 * @param int   $post_id  页面 ID。
 * @param array $settings 设置键值。
 */
function wpcom_ai_require_visual_settings( $post_id, $settings ) {
	$keys   = array_keys( (array) $settings );
	$visual = in_array( '_page_modules', $keys, true ) || in_array( 'wpcom_css', $keys, true );
	if ( $visual && $post_id ) {
		wpcom_ai_require_visual_editor( $post_id );
	} elseif ( $visual && ! current_user_can( 'customize' ) ) {
		wpcom_ai_fail( '使用可视化编辑器需要 customize 能力', array( 'code' => 'forbidden', 'required_capability' => 'customize' ) );
	}
}

/**
 * 检查已注册 meta 的原生写入权限。
 *
 * @param string   $type   post | term。
 * @param WP_Post|WP_Term $object 目标对象。
 * @param string   $key    meta 键。
 */
function wpcom_ai_require_meta_write( $type, $object, $key ) {
	$subtype = 'post' === $type ? $object->post_type : $object->taxonomy;
	$keys    = (array) get_registered_meta_keys( $type, $subtype );
	if ( ! array_key_exists( $key, $keys ) ) {
		return;
	}
	$cap = 'post' === $type ? 'edit_post_meta' : 'edit_term_meta';
	$id  = 'post' === $type ? (int) $object->ID : (int) $object->term_id;
	if ( ! current_user_can( $cap, $id, $key ) ) {
		wpcom_ai_fail( "无权写入字段 {$key}", array( 'code' => 'forbidden', 'required_capability' => $cap ) );
	}
}

/**
 * 检查一组已注册 meta 的写入权限。
 *
 * @param string   $type   post | term。
 * @param WP_Post|WP_Term $object 目标对象。
 * @param array    $values meta 键值。
 */
function wpcom_ai_require_settings_meta( $type, $object, $values ) {
	foreach ( array_keys( (array) $values ) as $key ) {
		wpcom_ai_require_meta_write( $type, $object, $key );
	}
}
