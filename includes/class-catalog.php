<?php
/**
 * WPCOM AI Bridge — 设置字段定义
 *
 * 字段定义有两个来源，合并后供 get-option-catalog 与写入校验使用：
 *   1. register-option-schema 注册的定义（从后台主题面板读取）
 *   2. 运行时注册的字段（wpcom_settings / wpcom_post_metas / wpcom_tax_metas）
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Catalog {

	/** 运行时字段缓存（面板|分类法 => 字段）。 */
	private static $runtime = array();

	/** 选项卡概览缓存（面板 => 选项卡）。 */
	private static $tabs = array();

	/**
	 * 是否已有可用的字段定义。
	 *
	 * @return bool
	 */
	public static function available() {
		return (bool) self::merged_fields( 'theme' );
	}

	/**
	 * 字段定义来源与规模。
	 *
	 * @return array
	 */
	public static function meta() {
		$fields   = self::merged_fields( 'theme' );
		$runtime  = self::runtime_fields( 'theme' );
		$observed = self::observed_fields();
		return array(
			'available'         => (bool) $fields,
			'theme'             => function_exists( 'get_template' ) ? get_template() : '',
			'field_count'       => is_array( $fields ) ? count( $fields ) : 0,
			'runtime_count'     => count( $runtime ),
			'observed_count'    => count( $observed ),
			// 主题自身面板字段只能经浏览器读取后注册，未注册时仅剩运行时字段。
			'needs_register'    => ! $observed,
		);
	}

	/**
	 * 取某面板的字段 map。
	 *
	 * @param string $panel theme|post|page|taxonomy。
	 * @param string $tax   panel=taxonomy 时的分类法 slug。
	 * @return array|null key => entry。
	 */
	public static function fields( $panel, $tax = '' ) {
		$fields = self::runtime_fields( $panel, $tax );
		return $fields ? $fields : null;
	}

	/**
	 * 取某面板的选项卡概览。
	 *
	 * @param string $panel 面板。
	 * @return array
	 */
	public static function tabs( $panel ) {
		self::runtime_fields( $panel );
		return isset( self::$tabs[ $panel ] ) ? self::$tabs[ $panel ] : array();
	}

	/**
	 * 运行时注册的字段（已规范化为目录条目结构）。
	 *
	 * @param string $panel theme|post|page|taxonomy。
	 * @param string $tax   panel=taxonomy 时的分类法 slug。
	 * @return array key => entry。
	 */
	public static function runtime_fields( $panel = 'theme', $tax = '' ) {
		$panel = (string) $panel;
		$tax   = (string) $tax;
		$ck    = $panel . '|' . $tax;
		if ( isset( self::$runtime[ $ck ] ) ) {
			return self::$runtime[ $ck ];
		}

		$out  = array();
		$tabs = array();

		switch ( $panel ) {
			case 'theme':
				$items = apply_filters( 'wpcom_settings', array() );
				break;
			case 'post':
				$items = self::post_fields( '' );
				break;
			case 'page':
				$items = self::post_fields( 'page' );
				break;
			case 'taxonomy':
				$items = self::tax_fields( $tax );
				break;
			default:
				$items = array();
		}

		if ( is_array( $items ) && $items ) {
			self::walk( $items, '', $out, $tabs );
		}

		self::$runtime[ $ck ] = $out;
		self::$tabs[ $panel ] = $tabs;
		return $out;
	}

	/**
	 * 文章设置字段：wpcom_post_metas 返回 {post_type: [分组…]}。
	 *
	 * @param string $only 只取该 post_type（空=全部）。
	 * @return array
	 */
	private static function post_fields( $only = '' ) {
		$metas = apply_filters( 'wpcom_post_metas', array() );
		if ( ! is_array( $metas ) || ! $metas ) {
			return array();
		}
		if ( '' !== $only ) {
			return isset( $metas[ $only ] ) && is_array( $metas[ $only ] ) ? $metas[ $only ] : array();
		}
		$out = array();
		foreach ( $metas as $groups ) {
			if ( is_array( $groups ) ) {
				foreach ( $groups as $group ) {
					$out[] = $group;
				}
			}
		}
		return $out;
	}

	/**
	 * 分类设置字段：wpcom_tax_metas 返回 {taxonomy: [字段…]}。
	 *
	 * @param string $tax 分类法 slug（空=合并全部）。
	 * @return array
	 */
	private static function tax_fields( $tax = '' ) {
		$metas = apply_filters( 'wpcom_tax_metas', array() );
		if ( ! is_array( $metas ) || ! $metas ) {
			return array();
		}
		if ( '' !== $tax ) {
			return isset( $metas[ $tax ] ) && is_array( $metas[ $tax ] ) ? $metas[ $tax ] : array();
		}
		$out = array();
		foreach ( $metas as $fields ) {
			if ( is_array( $fields ) ) {
				foreach ( $fields as $field ) {
					$out[] = $field;
				}
			}
		}
		return $out;
	}

	/**
	 * 遍历字段定义，支持分组（含 o/option 子字段）与扁平字段列表。
	 *
	 * @param mixed  $items 字段或分组。
	 * @param string $tab   当前选项卡。
	 * @param array  $out   引用传递：key => entry。
	 * @param array  $tabs  引用传递：选项卡概览。
	 */
	private static function walk( $items, $tab, &$out, &$tabs ) {
		if ( ! is_array( $items ) ) {
			return;
		}

		foreach ( $items as $array_key => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$children = null;
			foreach ( array( 'o', 'option' ) as $gk ) {
				if ( isset( $item[ $gk ] ) && is_array( $item[ $gk ] ) ) {
					$children = $item[ $gk ];
					break;
				}
			}

			$title    = self::label( $item );
			$raw_type = isset( $item['t'] ) ? (string) $item['t'] : ( isset( $item['type'] ) ? (string) $item['type'] : 'text' );

			// 分组项：无存储键，子字段归属分组标题所指的选项卡。
			if ( null !== $children && '' === self::storage_key( $item, $array_key ) ) {
				self::walk( $children, '' !== $title ? $title : $tab, $out, $tabs );
				continue;
			}

			$key = self::storage_key( $item, $array_key );
			if ( '' === $key ) {
				continue;
			}

			if ( in_array( $raw_type, array( 'tt', 'title', 'a', 'alert', 'i', 'info', 'w', 'wrapper', 'version' ), true ) ) {
				continue;
			}

			$is_repeat = in_array( $raw_type, array( 'rp', 'repeat' ), true );
			$entry     = array(
				'title'      => '' !== $title ? $title : $key,
				'tab'        => '' !== $tab ? $tab : '常规设置',
				'value_type' => self::value_type( $item, $is_repeat ),
				'source'     => 'runtime',
			);

			$desc = isset( $item['d'] ) ? $item['d'] : ( isset( $item['desc'] ) ? $item['desc'] : '' );
			if ( '' !== (string) $desc ) {
				$entry['desc'] = trim( wp_strip_all_tags( (string) $desc ) );
			}

			foreach ( array( 's', 'value', 'std' ) as $dk ) {
				if ( isset( $item[ $dk ] ) && '' !== $item[ $dk ] ) {
					$entry['default'] = $item[ $dk ];
					break;
				}
			}

			if ( $is_repeat && null !== $children ) {
				// 重复器：子字段以等长平行数组存储，逐个登记。
				$sub = array();
				$sub_tabs = array();
				self::walk( $children, $tab, $sub, $sub_tabs );
				foreach ( $sub as $ck => $ce ) {
					$ce['repeat_row'] = true;
					$ce['title']      = $entry['title'] . '·' . $ce['title'];
					$out[ $ck ]       = $ce;
					self::add_tab( $tabs, $ck, $tab );
				}
			} elseif ( null !== $children ) {
				$choices = array();
				foreach ( $children as $v => $label ) {
					if ( is_array( $label ) ) {
						if ( isset( $label['value'] ) && is_scalar( $label['value'] ) ) {
							$choices[ (string) $label['value'] ] = isset( $label['label'] ) ? (string) $label['label'] : (string) $label['value'];
						}
						continue;
					}
					$choices[ (string) $v ] = is_scalar( $label ) ? (string) $label : (string) $v;
				}
				if ( $choices ) {
					$entry['choices'] = $choices;
				}
			}

			if ( ! empty( $item['f'] ) && is_string( $item['f'] ) ) {
				$entry['filter'] = $item['f'];
			} elseif ( ! empty( $item['filter'] ) && is_string( $item['filter'] ) ) {
				$entry['filter'] = $item['filter'];
			}
			if ( ! empty( $item['m'] ) || ! empty( $item['mobile'] ) ) {
				$entry['mobile'] = true;
			}

			$out[ $key ] = $entry;
			self::add_tab( $tabs, $key, $tab );
		}
	}

	/**
	 * 字段显示名：title > l > name。
	 *
	 * @param array $item 字段定义。
	 * @return string
	 */
	private static function label( $item ) {
		foreach ( array( 'title', 'l', 'name' ) as $tk ) {
			if ( isset( $item[ $tk ] ) && is_string( $item[ $tk ] ) && '' !== $item[ $tk ] ) {
				return trim( wp_strip_all_tags( $item[ $tk ] ) );
			}
		}
		return '';
	}

	/**
	 * 字段存储键：n > name（title 为显示名时） > 数组键。
	 *
	 * @param array      $item      字段定义。
	 * @param string|int $array_key 数组键。
	 * @return string
	 */
	private static function storage_key( $item, $array_key ) {
		if ( isset( $item['n'] ) && is_string( $item['n'] ) && '' !== $item['n'] ) {
			return trim( $item['n'] );
		}
		if ( isset( $item['title'] ) && isset( $item['name'] ) && is_string( $item['name'] ) ) {
			return trim( $item['name'] );
		}
		if ( is_string( $array_key ) && ! is_numeric( $array_key ) ) {
			return trim( $array_key );
		}
		return '';
	}

	/**
	 * 记录字段所属选项卡。
	 *
	 * @param array  $tabs 引用传递：选项卡概览。
	 * @param string $key  字段键。
	 * @param string $tab  选项卡名。
	 */
	private static function add_tab( &$tabs, $key, $tab ) {
		$tab = '' !== $tab ? $tab : '常规设置';
		foreach ( $tabs as $i => $t ) {
			if ( $t['title'] === $tab ) {
				$tabs[ $i ]['fields'][] = $key;
				return;
			}
		}
		$tabs[] = array( 'title' => $tab, 'fields' => array( $key ) );
	}

	/**
	 * 字段定义 → value_type。
	 *
	 * @param array $item      字段定义。
	 * @param bool  $is_repeat 是否重复器。
	 * @return string
	 */
	private static function value_type( $item, $is_repeat = false ) {
		if ( $is_repeat ) {
			return 'array(object[])';
		}
		$t = isset( $item['t'] ) ? (string) $item['t'] : ( isset( $item['type'] ) ? (string) $item['type'] : 'text' );
		switch ( $t ) {
			case 'c':
			case 'color':
				return ( ! empty( $item['gradient'] ) || ! empty( $item['g'] ) ) ? 'string(color|gradient)' : 'string(color)';
			case 'l':
			case 'length':
				return 'string(length)';
			case 'trbl':
				return 'string(trbl)';
			case 'url':
				return 'string(url)';
			case 'u':
			case 'upload':
				return 'string(url|id)';
			case 'at':
			case 'attachment':
				return isset( $item['limit'] ) && 1 === (int) $item['limit'] ? 'string(id)' : 'array(id[])';
			case 'ic':
			case 'icon':
				return 'string(icon)';
			case 'e':
			case 'editor':
			case 'gutenberg':
				return 'string(html)';
			case 't':
			case 'toggle':
				return 'string("1"|"")';
			case 'b':
			case 'border':
			case 'bs':
			case 'box-shadow':
			case 'animate':
				return 'string(json)';
			case 'cm':
			case 'cat-multi':
			case 'cms':
			case 'cat-multi-sort':
			case 'sm':
			case 'select-multi':
			case 'cb':
			case 'checkbox':
			case 'cbs':
			case 'checkbox-sort':
			case 'columns':
				return 'array';
			case 'dp':
			case 'datepicker':
				return 'string(date)';
			default:
				return 'string';
		}
	}

	/**
	 * 运行时字段 + 注册字段（注册优先）。
	 *
	 * @param string $panel theme|post|page|taxonomy。
	 * @param string $tax   分类法。
	 * @return array|null
	 */
	public static function merged_fields( $panel = 'theme', $tax = '' ) {
		$fields = array();
		foreach ( self::observed_fields() as $key => $entry ) {
			$entry['source'] = 'browser-observed';
			$fields[ $key ]  = $entry;
		}
		foreach ( self::runtime_fields( $panel, $tax ) as $key => $entry ) {
			if ( ! isset( $fields[ $key ] ) ) {
				$fields[ $key ] = $entry;
			}
		}
		if ( ! $fields ) {
			return null;
		}
		foreach ( $fields as $key => &$entry ) {
			self::annotate_choices( $entry );
		}
		unset( $entry );
		return $fields;
	}

	/**
	 * 读取经 register-option-schema 注册的字段定义。
	 *
	 * @return array key => entry。
	 */
	public static function observed_fields() {
		$key = self::observed_key();
		if ( '' === $key ) {
			return array();
		}
		$data = get_option( $key );
		if ( ! is_array( $data ) || empty( $data['fields'] ) || ! is_array( $data['fields'] ) ) {
			return array();
		}
		if ( ! empty( $data['time'] ) && ( time() - (int) $data['time'] ) > HOUR_IN_SECONDS ) {
			return array();
		}
		return $data['fields'];
	}

	/**
	 * 注册字段的 option 键（按用户 + 主题模板 + THEME_ID 隔离）。
	 *
	 * @return string
	 */
	public static function observed_key() {
		if ( ! function_exists( 'get_template' ) ) {
			return '';
		}
		$tid = defined( 'THEME_ID' ) ? THEME_ID : '';
		return 'wpcom_ai_observed_' . get_current_user_id() . '_' . md5( get_template() . '|' . $tid );
	}

	/**
	 * 补全候选值的图片语义。
	 *
	 * 图片型选项（radio ux=2）的值形如「文字||图片地址」或直接是图片路径。
	 *
	 * @param array $entry 引用传递：目录条目。
	 */
	private static function annotate_choices( &$entry ) {
		if ( empty( $entry['choices'] ) || ! is_array( $entry['choices'] ) ) {
			return;
		}
		$has_image = false;
		foreach ( $entry['choices'] as $value => $label ) {
			if ( ! is_string( $label ) ) {
				continue;
			}
			if ( false !== strpos( $label, '||' ) ) {
				$parts = explode( '||', $label );
				$entry['choices'][ $value ] = trim( $parts[0] );
				$entry['choice_images'][ $value ] = self::asset_url( trim( isset( $parts[1] ) ? $parts[1] : '' ) );
				$has_image = true;
			} elseif ( preg_match( '#^(\.?/|https?://).+\.(png|jpe?g|gif|webp|svg)(\?.*)?$#i', $label ) ) {
				$entry['choice_images'][ $value ] = self::asset_url( $label );
				$has_image = true;
			}
		}
		if ( $has_image ) {
			$entry['choices_are_images'] = true;
			if ( ! isset( $entry['ui'] ) ) {
				$entry['ui'] = 'image-radio';
			}
		}
	}

	/**
	 * 内置资源相对路径 → 可访问的绝对地址。
	 *
	 * @param string $path 相对/绝对路径。
	 * @return string
	 */
	public static function asset_url( $path ) {
		$path = (string) $path;
		if ( '' === $path ) {
			return '';
		}
		if ( preg_match( '#^(https?:)?//|^data:image/#i', $path ) ) {
			return $path;
		}
		return WPCOM_AI_Schema::preview_asset_url( $path );
	}

	/**
	 * 按关键字过滤字段（key/title/desc 模糊匹配）。
	 *
	 * @param array  $fields key => entry。
	 * @param string $search 关键字。
	 * @return array
	 */
	public static function search( $fields, $search ) {
		if ( '' === $search || ! is_array( $fields ) ) {
			return $fields;
		}
		$search = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
		$out    = array();
		foreach ( $fields as $key => $entry ) {
			$hay = $key . ' ' . $entry['title'] . ' ' . ( isset( $entry['desc'] ) ? $entry['desc'] : '' );
			$hay = function_exists( 'mb_strtolower' ) ? mb_strtolower( $hay ) : strtolower( $hay );
			if ( false !== strpos( $hay, $search ) ) {
				$out[ $key ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * 校验值是否符合条目的 value_type / choices。
	 *
	 * @param array $entry 字段条目。
	 * @param mixed $value 待写入值。
	 * @return string[] 错误列表（空=通过）。
	 */
	public static function validate_value( $entry, $value ) {
		$errors = array();
		$vt     = isset( $entry['value_type'] ) ? $entry['value_type'] : 'string';
		$key    = isset( $entry['title'] ) ? $entry['title'] : '';

		// 重复器行字段本身是数组：递归按元素校验。
		if ( ! empty( $entry['repeat_row'] ) ) {
			if ( ! is_array( $value ) ) {
				return array( "{$key} 是重复器行字段，需要数组（与同组其他行字段等长）" );
			}
			$inner = $entry;
			unset( $inner['repeat_row'] );
			foreach ( $value as $idx => $item ) {
				foreach ( self::validate_value( $inner, $item ) as $err ) {
					$errors[] = "[{$idx}] " . $err;
				}
			}
			return $errors;
		}

		if ( ! empty( $entry['choices'] ) && is_array( $entry['choices'] ) ) {
			$choices = $entry['choices'];
			$is_list = array_keys( $choices ) === range( 0, count( $choices ) - 1 );
			if ( $is_list ) {
				$map = array();
				foreach ( $choices as $idx => $label ) {
					$map[ (string) $idx ] = is_scalar( $label ) ? (string) $label : (string) $idx;
				}
				$choices = $map;
			}
			$allowed = array_map( 'strval', array_keys( $choices ) );
			$check   = is_array( $value ) ? $value : array( $value );
			foreach ( $check as $cv ) {
				if ( is_array( $cv ) ) {
					continue;
				}
				if ( '' !== $cv && ! in_array( (string) $cv, $allowed, true ) ) {
					$errors[] = sprintf(
						'%s 的值 "%s" 不在可选范围（可选: %s）',
						$key, $cv,
						implode( ' | ', array_map(
							function ( $v ) use ( $choices ) { return $v . '=' . $choices[ $v ]; },
							$allowed
						) )
					);
				}
			}
		}

		switch ( $vt ) {
			case 'string("1"|"")':
				if ( ! in_array( $value, array( '1', '0', '', 1, 0, true, false ), true ) ) {
					$errors[] = "{$key} 是开关，值须为 \"1\"（开）或 \"0\"（关）";
				}
				break;

			case 'string(color)':
			case 'string(color|gradient)':
				if ( is_array( $value ) ) {
					$errors[] = "{$key} 是颜色，值须为字符串";
					break;
				}
				$value = (string) $value;
				if ( '' === $value ) {
					break;
				}
				$gradient_ok = ( 'string(color|gradient)' === $vt ) && self::is_gradient( $value );
				if ( ! $gradient_ok && ! preg_match( '/^(#[0-9a-fA-F]{3,8}|rgba?\([\d\s.,%]+\))$/', $value ) ) {
					$errors[] = 'string(color|gradient)' === $vt
						? "{$key} 是颜色，值须为 #hex、rgba() 或渐变 JSON {\"c1\":…,\"c2\":…,\"d\":0}，透明用空字符串"
						: "{$key} 是颜色，值须为 #hex 或 rgba()，透明用空字符串";
				}
				break;

			case 'string(length)':
				if ( is_array( $value ) || ( '' !== $value && ! preg_match( '/^-?\d+(\.\d+)?(px|%|em|rem|vh|vw|pt)$/', (string) $value ) ) ) {
					$errors[] = "{$key} 是长度，值须带单位（如 32px、5%）";
				}
				break;

			case 'string(trbl)':
				if ( is_array( $value ) || ( '' !== $value && ! preg_match( '/^-?[\d.]+\w*(\s+-?[\d.]+\w*){0,3}$/', trim( (string) $value ) ) ) ) {
					$errors[] = "{$key} 是间距，值形如 10px 20px（空格分隔 1~4 个带单位数值）";
				}
				break;

			case 'string(url)':
				if ( is_array( $value ) || ( '' !== $value && ! preg_match( '/^(https?:\/\/|\/\/|\/|\?|#)/i', (string) $value ) ) ) {
					$errors[] = "{$key} 是链接，值须为 URL 或站内路径，可追加「, _blank」与「, nofollow」";
				}
				break;

			case 'string(url|id)':
				if ( is_array( $value ) || ( '' !== $value && ! is_numeric( $value ) && ! preg_match( '/^(https?:\/\/|\/\/|\/)/i', (string) $value ) ) ) {
					$errors[] = "{$key} 是上传项，值须为图片 URL 或附件 ID";
				}
				break;

			case 'string(icon)':
				if ( is_array( $value ) || ( '' !== $value && ! preg_match( '/^([a-z]+:\S+|https?:\/\/\S+)$/i', (string) $value ) ) ) {
					$errors[] = "{$key} 是图标，值形如 前缀:名称（fa:star / mti:home / ri:user-line / if:xxx）或图片 URL";
				}
				break;

			case 'array':
			case 'array(id[])':
				if ( ! is_array( $value ) ) {
					$errors[] = "{$key} 需要数组，收到 " . gettype( $value );
				} elseif ( 'array(id[])' === $vt ) {
					foreach ( $value as $iv ) {
						if ( ! is_numeric( $iv ) && '' !== $iv ) {
							$errors[] = "{$key} 的元素须为附件 ID（数字），收到 \"{$iv}\"";
							break;
						}
					}
				}
				break;

			case 'array(object[])':
				if ( ! is_array( $value ) ) {
					$errors[] = "{$key} 是重复器，需要数组";
				}
				break;

			case 'string(id)':
				if ( is_array( $value ) || ( '' !== $value && ! is_numeric( $value ) ) ) {
					$errors[] = "{$key} 需要单个附件 ID（数字）";
				}
				break;

			case 'none':
				$errors[] = "{$key} 是纯展示项，不接受值";
				break;

			default: // string / string(html) / string(json) / string(date)
				if ( is_array( $value ) ) {
					$errors[] = "{$key} 需要标量字符串，收到数组";
				}
				if ( 'string(json)' === $vt && is_string( $value ) && '' !== $value && null === json_decode( $value, true ) ) {
					$errors[] = "{$key} 需要合法 JSON 字符串";
				}
				break;
		}

		return $errors;
	}

	/**
	 * 是否为渐变值（JSON：{"c1":…,"c2":…,"d":0}）。
	 *
	 * @param string $value 值。
	 * @return bool
	 */
	private static function is_gradient( $value ) {
		$data = json_decode( (string) $value, true );
		return is_array( $data ) && isset( $data['c1'] ) && isset( $data['c2'] );
	}

	/**
	 * 校验一组重复器平行数组的长度一致性。
	 *
	 * @param array $changes 待写入的键值。
	 * @return string[] 错误列表。
	 */
	public static function validate_repeat_groups( $changes ) {
		$fields = self::merged_fields( 'theme' );
		if ( ! $fields ) {
			return array();
		}
		$groups = array();
		foreach ( $fields as $key => $entry ) {
			if ( empty( $entry['repeat_row'] ) ) {
				continue;
			}
			$group = isset( $entry['title'] ) && false !== strpos( $entry['title'], '·' )
				? substr( $entry['title'], 0, strpos( $entry['title'], '·' ) )
				: ( isset( $entry['tab'] ) ? $entry['tab'] : '' );
			$groups[ $group ][] = $key;
		}
		$errors = array();
		foreach ( $groups as $group => $keys ) {
			$lengths = array();
			foreach ( $keys as $k ) {
				if ( isset( $changes[ $k ] ) && is_array( $changes[ $k ] ) ) {
					$lengths[ $k ] = count( $changes[ $k ] );
				}
			}
			if ( count( array_unique( $lengths ) ) > 1 ) {
				$errors[] = sprintf(
					'重复器「%s」的子字段数组长度不一致: %s（同组字段须等长）',
					$group,
					implode( ', ', array_map( function ( $k ) use ( $lengths ) { return $k . '=' . $lengths[ $k ]; }, array_keys( $lengths ) ) )
				);
			}
		}
		return $errors;
	}
}