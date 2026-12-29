<?php
/**
 * WPCOM AI Bridge — 媒体来源标记
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Media {

	/** 来源标记 meta 键。 */
	const META_KEY = '_wpcom_ai_source';

	/** 远程导入原始地址 meta 键。 */
	const URL_KEY = '_wpcom_ai_source_url';

	/** 列名 / 筛选参数名。 */
	const COLUMN = 'wpcom_ai_source';

	/** 无标记时的推断来源。 */
	const DEFAULT_SOURCE = 'manual';

	/**
	 * 来源取值 => 后台显示名。
	 *
	 * @return array
	 */
	public static function sources() {
		return apply_filters( 'wpcom_ai_media_sources', array(
			'mcp'    => 'MCP 上传',
			'import' => '批量导入',
			'manual' => '手工上传',
			'other'  => '其他',
		) );
	}

	/** @var string|null 当前请求中新建附件的来源。 */
	private static $pending = null;

	public static function init() {
		add_action( 'add_attachment', array( __CLASS__, 'on_add_attachment' ) );
		add_filter( 'manage_upload_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'render_column' ), 10, 2 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'render_filter' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'apply_filter' ) );
	}

	/**
	 * 声明接下来由本请求创建的附件属于哪个来源。
	 *
	 * @param string $source 来源取值。
	 */
	public static function set_pending_source( $source ) {
		self::$pending = (string) $source;
	}

	/**
	 * 新附件落库时写入来源标记。
	 *
	 * @param int $attachment_id 附件 ID。
	 */
	public static function on_add_attachment( $attachment_id ) {
		if ( ! self::$pending ) {
			return;
		}
		self::write_source( $attachment_id, self::$pending );
	}

	/**
	 * 写来源标记。
	 *
	 * @param int    $attachment_id 附件 ID。
	 * @param string $source        取值须在 sources() 清单内。
	 * @return bool
	 */
	public static function write_source( $attachment_id, $source ) {
		$source = (string) $source;
		if ( ! array_key_exists( $source, self::sources() ) ) {
			return false;
		}
		update_post_meta( (int) $attachment_id, self::META_KEY, $source );
		return true;
	}

	/**
	 * 读来源标记；无标记时返回推断值 manual。
	 *
	 * @param int $attachment_id 附件 ID。
	 * @return string
	 */
	public static function get_source( $attachment_id ) {
		$source = get_post_meta( (int) $attachment_id, self::META_KEY, true );
		return is_string( $source ) && '' !== $source ? $source : self::DEFAULT_SOURCE;
	}

	/**
	 * 来源显示名。
	 *
	 * @param string $source 取值。
	 * @return string
	 */
	public static function source_label( $source ) {
		$map = self::sources();
		return isset( $map[ $source ] ) ? $map[ $source ] : $source;
	}

	/**
	 * 附件摘要（供工具与列表复用）。
	 *
	 * @param int $attachment_id 附件 ID。
	 * @return array
	 */
	public static function describe( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$post          = get_post( $attachment_id );
		if ( ! $post ) {
			return array();
		}
		$author_id = (int) $post->post_author;
		$author    = $author_id ? get_userdata( $author_id ) : null;

		return array(
			'id'     => $attachment_id,
			'title'  => get_the_title( $attachment_id ),
			'source' => self::get_source( $attachment_id ),
			'author' => $author ? $author->display_name : '',
			'url'    => (string) wp_get_attachment_url( $attachment_id ),
			'date'   => $post->post_date,
		);
	}

	/**
	 * 媒体库加「来源」列，排在上传者后面。
	 *
	 * @param array $columns 原列定义。
	 * @return array
	 */
	public static function add_column( $columns ) {
		if ( ! is_array( $columns ) || ! current_user_can( 'upload_files' ) ) {
			return $columns;
		}
		$out    = array();
		$column = array( self::COLUMN => __( '来源', 'wpcom-ai-bridge' ) );
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'author' === $key ) {
				$out = array_merge( $out, $column );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( '来源', 'wpcom-ai-bridge' );
		}
		return $out;
	}

	/**
	 * 列表模式渲染来源单元格。
	 *
	 * @param string $column_name 列名。
	 * @param int    $post_id     附件 ID。
	 */
	public static function render_column( $column_name, $post_id ) {
		if ( self::COLUMN !== $column_name ) {
			return;
		}
		echo wp_kses( self::badge( $post_id ), array( 'span' => array( 'style' => array() ) ) );
		$url = get_post_meta( (int) $post_id, self::URL_KEY, true );
		if ( $url ) {
			printf(
				'<br><span style="color:#787c82;font-size:11px">%s</span>',
				esc_html( wp_basename( (string) $url ) )
			);
		}
	}

	/**
	 * 附件详情页加「来源」信息框。
	 */
	public static function add_meta_box() {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		add_meta_box(
			'wpcom-ai-media-source',
			__( 'AI 来源', 'wpcom-ai-bridge' ),
			array( __CLASS__, 'render_meta_box' ),
			'attachment',
			'side',
			'default'
		);
	}

	/**
	 * 渲染来源信息框。
	 *
	 * @param WP_Post $post 附件。
	 */
	public static function render_meta_box( $post ) {
		$source = self::get_source( $post->ID );
		$url    = get_post_meta( $post->ID, self::URL_KEY, true );
		printf(
			'<p><strong>%s</strong> %s</p>',
			esc_html__( '来源：', 'wpcom-ai-bridge' ),
			wp_kses( self::badge( $post->ID ), array( 'span' => array( 'style' => array() ) ) )
		);
		if ( $url ) {
			printf(
				'<p style="word-break:break-all"><strong>%s</strong><br><code>%s</code></p>',
				esc_html__( '原始地址', 'wpcom-ai-bridge' ),
				esc_html( (string) $url )
			);
		}
	}

	/**
	 * 来源徽章 HTML。
	 *
	 * @param int $post_id 附件 ID。
	 * @return string
	 */
	public static function badge( $post_id ) {
		$source = self::get_source( $post_id );
		$labels = array(
			'mcp'    => array( '#117d57', '#f2fcf7' ),
			'import' => array( '#2271b1', '#f0f6fc' ),
			'manual' => array( '#787c82', '#f6f7f7' ),
			'other'  => array( '#787c82', '#f6f7f7' ),
		);
		$color  = isset( $labels[ $source ] ) ? $labels[ $source ][0] : '#787c82';
		$bg     = isset( $labels[ $source ] ) ? $labels[ $source ][1] : '#f6f7f7';
		return sprintf(
			'<span style="display:inline-block;padding:1px 7px;border-radius:9px;font-size:11px;color:%1$s;background:%2$s;border:1px solid %1$s">%3$s</span>',
			esc_attr( $color ),
			esc_attr( $bg ),
			esc_html( self::source_label( $source ) )
		);
	}

	/**
	 * 媒体库筛选条：按来源过滤。
	 *
	 * @param string $post_type 当前筛选的文章类型。
	 */
	public static function render_filter( $post_type ) {
		if ( 'attachment' !== $post_type || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$current = isset( $_GET[ self::COLUMN ] ) ? sanitize_key( wp_unslash( $_GET[ self::COLUMN ] ) ) : '';
		$options = array( '' => __( '全部来源', 'wpcom-ai-bridge' ) ) + self::sources();
		echo '<select name="' . esc_attr( self::COLUMN ) . '" id=' . esc_attr( self::COLUMN ) . '>';
		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	/**
	 * 应用来源筛选。
	 *
	 * 未标记的附件按 manual 归类，因此筛 manual 时要把「无标记」一起带上。
	 *
	 * @param WP_Query $query 查询对象。
	 */
	public static function apply_filter( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'attachment' !== $query->get( 'post_type' ) ) {
			return;
		}
		$source = isset( $_GET[ self::COLUMN ] ) ? sanitize_key( wp_unslash( $_GET[ self::COLUMN ] ) ) : '';
		if ( '' === $source || ! array_key_exists( $source, self::sources() ) ) {
			return;
		}

		$meta = array(
			'relation' => 'OR',
			array(
				'key'     => self::META_KEY,
				'value'   => $source,
				'compare' => '=',
			),
		);
		if ( self::DEFAULT_SOURCE === $source ) {
			$meta[] = array(
				'key'     => self::META_KEY,
				'compare' => 'NOT EXISTS',
			);
		}

		$existing = $query->get( 'meta_query' );
		$existing = is_array( $existing ) ? $existing : array();
		if ( $existing ) {
			$query->set( 'meta_query', array_merge( $existing, array( $meta ) ) );
		} else {
			$query->set( 'meta_query', array( $meta ) );
		}
	}
}
