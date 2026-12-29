<?php
/**
 * WPCOM AI Bridge — schema 规范化
 *
 * 把主题字段定义展开为 MCP 可读的稳定结构，并保留原始定义。
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Schema {

	/**
	 * 类型缩写 → 实际注册组件名。
	 * 字段类型缩写映射。未列出的类型视为已是全称。
	 */
	const TYPE_MAP = array(
		'a'              => 'alert',
		'b'              => 'border',
		'bs'             => 'box-shadow',
		'at'             => 'attachment',
		't'              => 'toggle',
		'tt'             => 'title',
		'ts'             => 'use-settings',
		'us'             => 'use-settings',
		'ta'             => 'textarea',
		'e'              => 'editor',
		'p'              => 'select',
		'page'           => 'select',
		's'              => 'select',
		'r'              => 'radio',
		'rp'             => 'repeat',
		'c'              => 'color',
		'cs'             => 'select',
		'cat'            => 'select',
		'cat-single'     => 'select',
		'cm'             => 'select-multi',
		'cat-multi'      => 'select-multi',
		'sm'             => 'select-multi',
		'cms'            => 'select-multi',
		'cat-multi-sort' => 'select-multi',
		'cb'             => 'checkbox',
		'cbs'            => 'checkbox-sort',
		'cbk'            => 'callback',
		'i'              => 'info',
		'u'              => 'upload',
		'w'              => 'wrapper',
		'ic'             => 'icon',
		'l'              => 'length',
		'nav'            => 'navigator',
		'pf'             => 'platforms',
		'dp'             => 'datepicker',
	);

	/**
	 * MCP 可识别的字段类型。
	 */
	const REGISTERED_TYPES = array(
		'title', 'text', 'textarea', 'select', 'select-multi', 'radio', 'range',
		'checkbox', 'checkbox-sort', 'toggle', 'length', 'trbl', 'url',
		'border', 'box-shadow', 'color', 'upload', 'attachment', 'icon',
		'editor', 'gutenberg', 'columns', 'repeat', 'wrapper', 'alert', 'info',
		'animate', 'datepicker', 'version', 'use-settings', 'hook', 'module-id',
	);

	/** 数组语义的类型（写入时必须是数组）。 */
	const ARRAY_TYPES = array( 'checkbox', 'checkbox-sort', 'select-multi', 'columns', 'repeat' );

	/** 不存值的纯展示类型。 */
	const DISPLAY_TYPES = array( 'title', 'alert', 'info', 'wrapper' );

	/**
	 * 规范化一整棵 schema（选项卡数组或字段数组）。
	 *
	 * @param mixed  $ops   apply_filters('wpcom_settings', []) 等的返回值。
	 * @param string $panel theme|post|taxonomy|module|widget|menu。
	 * @return array{tabs: array, fields: array, warnings: array}
	 */
	public static function normalize( $ops, $panel = 'theme' ) {
		$result = array(
			'tabs'     => array(),
			'fields'   => array(),
			'warnings' => array(),
		);

		if ( ! is_array( $ops ) || empty( $ops ) ) {
			return $result;
		}

		$current_tab = null;
		foreach ( $ops as $key => $def ) {
			if ( ! is_array( $def ) ) {
				continue;
			}

			// 选项卡：含 tab-name 且子项为字段定义。
			if ( isset( $def['tab-name'] ) ) {
				$current_tab = array(
					'title'  => $def['tab-name'],
					'icon'   => isset( $def['icon'] ) ? $def['icon'] : ( isset( $def['i'] ) ? $def['i'] : '' ),
					'fields' => array(),
				);
				$result['tabs'][] = &$current_tab;
				unset( $def['tab-name'] );
			}

			foreach ( $def as $fkey => $fdef ) {
				if ( ! is_array( $fdef ) ) {
					continue;
				}
				$field = self::normalize_field( $fkey, $fdef, $panel, $result['warnings'] );
				$result['fields'][] = $field;
				if ( null !== $current_tab ) {
					$current_tab['fields'][] = $field['key'];
				}
			}
			unset( $current_tab );
		}

		// tabs 里的 fields 只留 key 引用，避免重复 payload。
		return $result;
	}

	/**
	 * 收集一个模块（或任意面板）允许写入的全部 settings 键。
	 *
	 * 支持三种形态：选项卡数组（含 tab-name）、单组字段、嵌套重复器的行字段。
	 * 同时收录字段声明的存储别名（n / name）。
	 *
	 * @param mixed $options 模块 options（明文）。
	 * @return string[]
	 */
	public static function collect_field_keys( $options ) {
		$keys = array();
		self::walk_field_keys( $options, $keys );
		return array_keys( $keys );
	}

	/**
	 * collect_field_keys 的递归实现。
	 *
	 * @param mixed $options 待遍历定义。
	 * @param array $keys    引用传递：键 => true。
	 */
	private static function walk_field_keys( $options, &$keys ) {
		if ( ! is_array( $options ) ) {
			return;
		}
		foreach ( $options as $k => $def ) {
			if ( ! is_array( $def ) ) {
				continue;
			}
			// 选项卡容器（{tab-name, 字段...}）：字段直接挂在容器上，下钻容器本身。
			if ( isset( $def['tab-name'] ) ) {
				self::walk_field_keys( $def, $keys );
				continue;
			}
			if ( 'tab-name' === $k ) {
				continue;
			}
			// 纯展示项（分组标题/说明）不存值。
			$raw_type = isset( $def['type'] ) ? $def['type'] : ( isset( $def['t'] ) ? $def['t'] : 'text' );
			$type     = isset( self::TYPE_MAP[ $raw_type ] ) ? self::TYPE_MAP[ $raw_type ] : $raw_type;
			if ( in_array( $type, self::DISPLAY_TYPES, true ) ) {
				continue;
			}
			// 有存储键：记为合法字段（含 n/oname 声明的别名）。
			if ( is_string( $k ) && ! is_numeric( $k ) ) {
				$keys[ $k ] = true;
				foreach ( array( 'n', 'oname' ) as $alias_key ) {
					if ( isset( $def[ $alias_key ] ) && is_string( $def[ $alias_key ] ) && '' !== $def[ $alias_key ] ) {
						$keys[ $def[ $alias_key ] ] = true;
					}
				}
			}
			// 嵌套子字段（repeat / wrapper / columns 的行字段）。
			foreach ( array( 'o', 'options', 'items' ) as $nk ) {
				if ( isset( $def[ $nk ] ) && is_array( $def[ $nk ] ) ) {
					self::walk_field_keys( $def[ $nk ], $keys );
				}
			}
		}
	}

	/**
	 * 由字段默认值推导「新增模块时的初始 settings」，可直接作为模块 settings 写入。
	 *
	 * @param mixed $options 模块 options（明文）。
	 * @return array 初始 settings。
	 */
	public static function defaults( $options ) {
		$out = array();
		if ( ! is_array( $options ) ) {
			return $out;
		}
		foreach ( $options as $k => $def ) {
			if ( ! is_array( $def ) ) {
				continue;
			}
			// 选项卡容器（{tab-name, 字段...}）：字段直接挂在容器上。
			if ( isset( $def['tab-name'] ) ) {
				$out += self::defaults( $def );
				continue;
			}
			if ( 'tab-name' === $k ) {
				continue;
			}
			$raw_type = isset( $def['type'] ) ? $def['type'] : ( isset( $def['t'] ) ? $def['t'] : 'text' );
			$type     = isset( self::TYPE_MAP[ $raw_type ] ) ? self::TYPE_MAP[ $raw_type ] : $raw_type;
			if ( in_array( $type, self::DISPLAY_TYPES, true ) ) {
				continue; // 纯展示项不落库
			}
			if ( is_string( $k ) && ! is_numeric( $k ) ) {
				$out[ $k ] = self::default_for_field( $def );
			} else {
				// 无存储键的分组：把子字段平铺进同一层（与面板存储一致）。
				$out += self::defaults( $def );
			}
		}
		return $out;
	}

	/**
	 * 单个字段的默认值。
	 *
	 * @param array $def 原始字段定义。
	 * @return mixed
	 */
	private static function default_for_field( $def ) {
		$raw_type = isset( $def['type'] ) ? $def['type'] : ( isset( $def['t'] ) ? $def['t'] : 'text' );
		$type     = isset( self::TYPE_MAP[ $raw_type ] ) ? self::TYPE_MAP[ $raw_type ] : $raw_type;
		$value    = self::pick( $def, array( 'value', 'std', 's' ) );

		if ( in_array( $type, self::DISPLAY_TYPES, true ) ) {
			return null; // 调用方跳过
		}

		$children = null;
		foreach ( array( 'o', 'options', 'items' ) as $nk ) {
			if ( isset( $def[ $nk ] ) && is_array( $def[ $nk ] ) && self::looks_like_fields( $def[ $nk ] ) ) {
				$children = $def[ $nk ];
				break;
			}
		}

		if ( in_array( $type, array( 'repeat' ), true ) ) {
			// 与后台一致：新增时给一行空行，便于用户直接填。
			return array( $children ? self::defaults( $children ) : array() );
		}
		if ( in_array( $type, array( 'checkbox', 'checkbox-sort', 'select-multi', 'columns' ), true ) ) {
			return null === $value ? array() : (array) $value;
		}
		if ( 'attachment' === $type ) {
			if ( null !== $value && '' !== $value ) {
				return 1 === ( isset( $def['limit'] ) ? (int) $def['limit'] : 0 ) ? $value : (array) $value;
			}
			return isset( $def['limit'] ) && 1 === (int) $def['limit'] ? '' : array();
		}
		if ( 'toggle' === $type ) {
			return null === $value ? '0' : (string) $value;
		}
		if ( 'trbl' === $type && is_array( $value ) ) {
			return $value;
		}
		return null === $value ? '' : $value;
	}

	/**
	 * 规范化单个字段定义。
	 *
	 * @param string $key      数组键 = 存储键（name）。
	 * @param array  $def      原始定义。
	 * @param string $panel    面板类型。
	 * @param array  $warnings 引用传递，收集异常。
	 * @return array
	 */
	public static function normalize_field( $key, $def, $panel = 'theme', &$warnings = array(), $in_row = false ) {
		// 标题：n / l / title / name。注意 name 在 schema 里是「标题」而非存储键。
		$title = '';
		foreach ( array( 'title', 'l', 'n', 'name' ) as $tk ) {
			if ( isset( $def[ $tk ] ) && is_string( $def[ $tk ] ) && '' !== $def[ $tk ] ) {
				$title = $def[ $tk ];
				break;
			}
		}
		if ( '' === $title && ! is_numeric( $key ) ) {
			$title = $key;
		}

		$raw_type = isset( $def['type'] ) ? $def['type'] : ( isset( $def['t'] ) ? $def['t'] : 'text' );
		$type     = isset( self::TYPE_MAP[ $raw_type ] ) ? self::TYPE_MAP[ $raw_type ] : $raw_type;

		if ( ! in_array( $type, self::REGISTERED_TYPES, true ) ) {
			$warnings[] = sprintf( '字段 "%s" 的类型 "%s" 不受支持', $key, $type );
		}

		$options = null;
		foreach ( array( 'options', 'o', 'option' ) as $ok ) {
			if ( isset( $def[ $ok ] ) && is_array( $def[ $ok ] ) ) {
				$options = self::normalize_choices( $def[ $ok ], $def );
				break;
			}
		}

		$field = array(
			'key'         => is_string( $key ) ? $key : (string) $key,
			'title'       => $title,
			'type'        => $type,
			'raw_type'    => $raw_type,
			'desc'        => isset( $def['desc'] ) ? $def['desc'] : ( isset( $def['d'] ) ? $def['d'] : '' ),
			'default'     => self::pick( $def, array( 'value', 'std', 's' ) ),
			'options'     => $options,
			'filter'      => self::pick( $def, array( 'filter', 'f' ) ),
			'mobile'      => (bool) self::pick( $def, array( 'mobile', 'm' ) ),
			'required'    => (bool) self::pick( $def, array( 'require', 'required' ) ),
			'value_shape' => self::value_shape( $type, $def, $in_row ),
			'panel'       => $panel,
			'stored_as'   => self::stored_as( $key, $panel ),
		);

		// 控件的呈现形态（ux=1 按钮组 / ux=2 图片卡片）。
		$ux = isset( $def['ux'] ) ? (int) $def['ux'] : 0;
		if ( $ux ) {
			$field['ui'] = 1 === $ux ? 'button-group' : ( 2 === $ux ? 'image-radio' : 'ux' . $ux );
		}

		// 该字段的候选值需要哪些运行时数据（分类/页面/文章/附件/图标）。
		$source = self::data_source( $type, $def, $raw_type );
		if ( $source ) {
			$field['data_source'] = $source;
		}

		// 仅在存在时透传的扩展属性，避免噪音。
		$passthrough = array( 'tax', 'units', 'use', 'ux', 'limit', 'rows', 'r', 'code', 'openMore', 'addto', 'index', 'icon', 'i' );
		$extra       = array();
		foreach ( $passthrough as $pk ) {
			if ( isset( $def[ $pk ] ) ) {
				$extra[ $pk ] = $def[ $pk ];
			}
		}
		if ( $extra ) {
			$field['extra'] = $extra;
		}

		// 嵌套子字段（repeat / wrapper / columns）。
		foreach ( array( 'options', 'o', 'items' ) as $nk ) {
			if ( isset( $def[ $nk ] ) && is_array( $def[ $nk ] ) && self::looks_like_fields( $def[ $nk ] ) ) {
				$sub = array();
				foreach ( $def[ $nk ] as $sk => $sd ) {
					if ( is_array( $sd ) ) {
						$sub[] = self::normalize_field( $sk, $sd, $panel, $warnings, true );
					}
				}
				if ( $sub ) {
					$field['children'] = $sub;
				}
				break;
			}
		}

		$field['filter_parsed'] = self::parse_filter( $field['filter'] );

		return $field;
	}

	/**
	 * 判断数组是「候选项 map」还是「子字段定义」。
	 * 子字段定义的值是数组且含 name/n/t/type/l 之一。
	 */
	private static function looks_like_fields( $arr ) {
		foreach ( $arr as $v ) {
			if ( is_array( $v ) ) {
				foreach ( array( 'name', 'n', 't', 'type', 'l', 'title' ) as $mk ) {
					if ( isset( $v[ $mk ] ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * 候选项 {value: label} → [{value, label, ...}]。
	 *
	 * 图片型选项（radio ux=2 / 部分 select）的标签写作「文字||图片地址」，
	 * 面板会拆开分别渲染图片与文字；这里同样拆出 image，并补成可直接访问的地址。
	 *
	 * @param array $options 原始候选值。
	 * @param array $def     所属字段定义（用于判定是否图片形态）。
	 * @return array
	 */
	private static function normalize_choices( $options, $def = array() ) {
		$out  = array();
		$is_img_ui = isset( $def['ux'] ) && 2 === (int) $def['ux'];
		foreach ( $options as $v => $label ) {
			if ( is_array( $label ) ) {
				// 富定义。两种常见形态：
				//   {ID, title}      —— 文章/页面等动态选项（值是 ID）
				//   {name|l, ...}    —— 分组或图标等自定义选项
				$value = (string) $v;
				$text  = null;
				if ( isset( $label['ID'] ) && '' !== $label['ID'] ) {
					$value = (string) $label['ID'];
					$text  = isset( $label['title'] ) ? (string) $label['title'] : '';
				} elseif ( isset( $label['value'] ) && is_scalar( $label['value'] ) ) {
					$value = (string) $label['value'];
					$text  = isset( $label['label'] ) ? (string) $label['label'] : '';
				}
				if ( null === $text ) {
					$text = isset( $label['name'] ) ? $label['name'] : ( isset( $label['l'] ) ? $label['l'] : $value );
				}
				$out[] = array(
					'value' => $value,
					'label' => (string) $text,
					'raw'   => $label,
				);
				continue;
			}

			$text = is_scalar( $label ) ? (string) $label : (string) $v;
			$item = array(
				'value' => (string) $v,
				'label' => $text,
			);

			// 「文字||图片」形态：拆出图片地址（面板用 split('||') 渲染）。
			if ( false !== strpos( $text, '||' ) ) {
				$parts = explode( '||', $text );
				$item['label'] = trim( $parts[0] );
				$item['image'] = self::asset_url( trim( isset( $parts[1] ) ? $parts[1] : '' ) );
			} elseif ( $is_img_ui && '' !== $text ) {
				// 纯图片形态：值本身就是图片地址。
				$item['image'] = self::asset_url( $text );
			}

			$out[] = $item;
		}
		return $out;
	}

	/**
	 * 内置资源（模块缩略图、选项示意图）的相对路径 → 可直接访问的绝对地址。
	 * 预览资源使用统一的资源地址。
	 *
	 * @param string $path 相对路径或已是绝对地址。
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
		return self::preview_asset_url( $path );
	}

	/**
	 * 内置示意图/模块缩略图的绝对地址。
	 *
	 * 预览域名可用 wpcom_ai_preview_asset_base 过滤器改到自有 CDN。
	 *
	 * @param string $path 相对路径。
	 * @return string
	 */
	public static function preview_asset_url( $path ) {
		$path = (string) $path;
		if ( '' === $path ) {
			return '';
		}
		$base = apply_filters( 'wpcom_ai_preview_asset_base', 'https://demo.wpcom.cn/preview/options' );
		return rtrim( $base, '/' ) . ( 0 === strpos( $path, '/' ) ? '' : '/' ) . $path;
	}

	/**
	 * 字段候选值依赖的运行时数据源。
	 *
	 * 这些字段的值不是自由文本，而是站点/主题里的既有数据（分类、页面、文章、
	 * 附件、图标）。MCP 侧提供对应的数据接口，AI 取到 id 后再写入。
	 *
	 * @param string $type 组件类型。
	 * @param array  $def  原始定义。
	 * @return array|null
	 */
	public static function data_source( $type, $def, $raw_type = '' ) {
		$tax = isset( $def['tax'] ) ? (string) $def['tax'] : '';
		$raw = (string) $raw_type;

		// 通过 ajax 搜索候选值的下拉（search 为 ajax action 名），
		// 常见于「手动指定文章」这类字段：值应为文章 ID，需按需检索。
		if ( isset( $def['search'] ) && is_string( $def['search'] ) && '' !== $def['search'] ) {
			return array(
				'kind'   => 'post',
				'post_type' => 'post',
				'search_ajax' => $def['search'],
				'tool'   => 'get-content-options',
				'note'   => '候选值来自工具检索；先用 get-content-options {kind:"post", search:"关键词"} 找到文章 ID 再写入。',
			);
		}

		// 分类法类控件：cat/cat-single/cs（单选）、cm/cat-multi/cms（多选）、
		// 以及显式声明 tax 的 select（如搜索方式、活动类型）。
		$taxonomy_raw = array( 'cat', 'cat-single', 'cs', 'cm', 'cat-multi', 'cms' );
		$multi_raw    = array( 'cm', 'cat-multi', 'cms' );
		if ( in_array( $raw, $taxonomy_raw, true ) || ( '' !== $tax && in_array( $type, array( 'select', 'select-multi' ), true ) ) ) {
			$taxonomy = '' !== $tax ? $tax : ( 'cat-single' === $raw || 'cm' === $raw || 'cms' === $raw || 'cat-multi' === $raw || 'cs' === $raw || 'cat' === $raw ? 'category' : '' );
			return array(
				'kind'     => 'taxonomy',
				'taxonomy' => $taxonomy,
				'multiple' => in_array( $raw, $multi_raw, true ) || 'select-multi' === $type,
				'tool'     => 'get-content-options',
			);
		}

		if ( 'page' === $raw ) {
			return array( 'kind' => 'post', 'post_type' => 'page', 'tool' => 'get-content-options' );
		}
		if ( 'mid' === $type ) {
			return array( 'kind' => 'page_module', 'tool' => 'get-content-options' );
		}
		if ( 'attachment' === $type || 'upload' === $type ) {
			return array( 'kind' => 'attachment', 'tool' => 'get-content-options' );
		}
		if ( 'icon' === $type ) {
			return array( 'kind' => 'icon', 'tool' => 'get-content-options', 'note' => '图标值写作 前缀:名称，如 mti:verified_user / fa:star / if:xxx / ri:xxx' );
		}
		return null;
	}

	/**
	 * 描述该类型应有的值形态，供写入前校验与 AI 理解。
	 */
	private static function value_shape( $type, $def, $in_row = false ) {
		if ( in_array( $type, self::DISPLAY_TYPES, true ) ) {
			return 'none';
		}
		if ( in_array( $type, self::ARRAY_TYPES, true ) ) {
			return 'array';
		}
		switch ( $type ) {
			case 'attachment':
				// 重复器（repeat）行内的附件字段按行存单个 ID，
				// 顶层附件字段才是 ID 数组。
				if ( $in_row ) {
					return 'scalar(attachment_id)';
				}
				$limit = isset( $def['limit'] ) ? (int) $def['limit'] : 0;
				return 1 === $limit ? 'scalar(attachment_id)' : 'array(attachment_id)';
			case 'toggle':
				return "string('1'|'0')";
			case 'color':
				return empty( $def['gradient'] ) && empty( $def['g'] )
					? "string(rgba|'')"
					: "string(rgba|gradient_json|'')";
			case 'border':
			case 'box-shadow':
			case 'animate':
				return 'json_string';
			case 'editor':
			case 'gutenberg':
				return 'html_string';
			case 'trbl':
				return 'string|array(按 extra.use)';
			case 'upload':
				return 'string(url|attachment_id)';
			case 'url':
				return 'string(url[, _blank][, nofollow])';
			case 'icon':
				return 'string(prefix:name|url)';
			default:
				return 'scalar';
		}
	}

	/**
	 * 描述字段在 MCP schema 中的存储位置。
	 */
	private static function stored_as( $key, $panel ) {
		$is_private = is_string( $key ) && '_' === substr( $key, 0, 1 );
		switch ( $panel ) {
			case 'theme':
				return 'option:izt_theme_options[key]';
			case 'post':
				return $is_private ? "post_meta:{$key}" : "post_meta:_wpcom_metas[{$key}]";
			case 'taxonomy':
				return $is_private ? "term_meta:{$key}" : "term_meta:_wpcom_metas[{$key}]";
			case 'module':
				return '_page_modules[].settings[key]';
			case 'widget':
				return 'widget_instance[key]';
			case 'menu':
				return 'nav_menu_item_meta[key]';
			default:
				return 'unknown';
		}
	}

	/**
	 * 解析 filter 表达式为结构化条件。
	 * 语法：'a:1&&b:2,c:3' → OR[ AND[a=1,b=2], AND[c=3] ]
	 * 值：'!!!' 非空 / '!!x' 不等于 / 'null' 为空 / 其他 等于
	 */
	public static function parse_filter( $rule ) {
		if ( ! is_string( $rule ) || '' === trim( $rule ) ) {
			return null;
		}
		$groups = array();
		foreach ( explode( ',', $rule ) as $group ) {
			$conds = array();
			foreach ( explode( '&&', $group ) as $item ) {
				if ( '' === trim( $item ) ) {
					continue;
				}
				$parts = explode( ':', $item, 2 );
				$k     = trim( $parts[0] );
				$v     = isset( $parts[1] ) ? trim( $parts[1] ) : null;
				$op    = 'eq';
				if ( '!!!' === $v ) {
					$op = 'notEmpty';
					$v  = null;
				} elseif ( null !== $v && '!!' === substr( $v, 0, 2 ) && '!!!' !== $v ) {
					$op = 'neq';
					$v  = substr( $v, 2 );
				} elseif ( 'null' === $v ) {
					$op = 'isNull';
					$v  = null;
				}
				$conds[] = array(
					'field' => $k,
					'op'    => $op,
					'value' => $v,
				);
			}
			if ( $conds ) {
				$groups[] = $conds;
			}
		}
		return $groups ? array( 'or' => $groups ) : null;
	}

	/** 按优先级取第一个存在的键。 */
	private static function pick( $def, $keys ) {
		foreach ( $keys as $k ) {
			if ( isset( $def[ $k ] ) ) {
				return $def[ $k ];
			}
		}
		return null;
	}
}
