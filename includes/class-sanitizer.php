<?php
/**
 * WPCOM AI Bridge — 输出脱敏
 *
 * 所有返回给 MCP 客户端（进而给大模型）的数据都必须过这里。
 * 目标：授权凭据、密钥、密文、超长 base64、服务器绝对路径一律不出站。
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Sanitizer {

	/** 键名命中即整键移除（凭据类，连存在性都不暴露）。 */
	const DROP_KEY_PATTERN = '/(^|[_-])(token|secret|passwd|password|pass|pwd|credential|private[_-]?key|salt|auth[_-]?key|apikey|api[_-]?key|secret[_-]?key|access[_-]?key|(google|baidu|amap|gaode|tencent|bing|map|wx|app)[_-]?(key|ak|sk|aid|secret)|license|activation|appid|appsecret|app[_-]?secret|smtp)([_-]|$)|(^|[_-])key$|_extras$|^izt_/i';

	/** 键名命中则保留键、值替换为占位（让 AI 知道有这项但拿不到值）。 */
	// 词边界匹配，避免误伤含相同子串的普通字段名。
	const REDACT_KEY_PATTERN = '/(^|[_-])(hash|signature|nonce|cookie|session|refresh[_-]?token|refresh)([_-]|$)/i';

	/** 绝对不允许出现在任何输出里的 option 名。 */
	const FORBIDDEN_OPTIONS = array(
		'izt_theme_token',
		'izt_theme_email',
		'wpcom_iconfont',
	);

	/** 单个字符串值的最大长度，超出截断。 */
	const MAX_STRING = 4000;

	/** 数组最大元素数，超出截断。 */
	const MAX_ARRAY_ITEMS = 300;

	/** 最大递归深度，防御循环引用与超深嵌套。 */
	const MAX_DEPTH = 12;

	const REDACTED = '__redacted__';

	/**
	 * 插件自身产生的响应信封字段（值是插件生成的令牌/指纹，不是站点凭据）。
	 * 仅在 clean() 中豁免键名规则；clean_theme_options() 对主题设置键仍严格丢弃，
	 * 因此即便某个主题设置恰好叫 plan_token 也依然受保护。
	 */
	const ENVELOPE_SAFE_KEYS = array( 'plan_token', 'payload_hash' );

	/**
	 * 递归脱敏任意结构。
	 *
	 * @param mixed $value 输入。
	 * @param int   $depth 当前深度。
	 * @return mixed
	 */
	public static function clean( $value, $depth = 0 ) {
		if ( $depth > self::MAX_DEPTH ) {
			return '__truncated_depth__';
		}

		if ( is_string( $value ) ) {
			return self::clean_string( $value );
		}

		if ( is_array( $value ) ) {
			$out   = array();
			$count = 0;
			$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
			foreach ( $value as $k => $v ) {
				if ( $count >= self::MAX_ARRAY_ITEMS ) {
					$out['__truncated__'] = sprintf( '已省略 %d 项', count( $value ) - $count );
					break;
				}
				if ( is_string( $k ) && ! in_array( $k, self::ENVELOPE_SAFE_KEYS, true ) ) {
					if ( self::should_drop_key( $k ) ) {
						continue;
					}
					if ( preg_match( self::REDACT_KEY_PATTERN, $k ) ) {
						$out[ $k ] = self::REDACTED;
						$count++;
						continue;
					}
				}
				$out[ $k ] = self::clean( $v, $depth + 1 );
				$count++;
			}
			return $is_list ? array_values( $out ) : $out;
		}

		if ( is_object( $value ) ) {
			return self::clean( get_object_vars( $value ), $depth + 1 );
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}

		return gettype( $value );
	}

	/**
	 * 字符串脱敏：截断超长、抹掉 base64 大块、抹掉绝对路径。
	 */
	private static function clean_string( $s ) {
		// 长 base64 密文整段替换；要求无空白且无长字母串，避免误伤普通长文本。
		if ( strlen( $s ) >= 512
			&& preg_match( '/^[A-Za-z0-9+\/=\r\n]+$/', $s )
			&& ! preg_match( '/\s/', $s )
			&& strlen( preg_replace( '/[^A-Za-z]/', '', $s ) ) > 0
			&& ! preg_match( '/[a-z]{12,}/i', $s ) ) {
			return '__redacted_base64__';
		}

		// 服务器绝对路径 → 只留相对片段。
		// URL 里也会出现 /xxx/wp-content/ 片段，那不是服务器路径，不能改写
		// （否则图片地址会变成不可用的 …/wp-content/…）。
		if ( ! preg_match( '#^(https?:)?//#i', $s ) ) {
			// preg_replace 出错时返回 null；直接赋值会把整段内容清空（静默数据丢失），
			// 因此只在返回字符串时才采用结果。
			$r = preg_replace( '#(/[\w.\-]+){2,}/wp-content/#', '…/wp-content/', $s );
			if ( is_string( $r ) ) {
				$s = $r;
			}
			$r = preg_replace( '#(/Users/|/home/|/var/www/|/www/)[\w.\-/]+#', '__path__', $s );
			if ( is_string( $r ) ) {
				$s = $r;
			}
		}

		if ( strlen( $s ) > self::MAX_STRING ) {
			return substr( $s, 0, self::MAX_STRING ) . sprintf( '…__truncated__(共%d字符)', strlen( $s ) );
		}

		return $s;
	}

	private static function should_drop_key( $key ) {
		return (bool) preg_match( self::DROP_KEY_PATTERN, $key );
	}

	/**
	 * 键名是否属于凭据类（值受保护，不可读取）。
	 * 用于字段目录标记 protected，让 AI 知道该设置项存在但读不到值。
	 */
	public static function is_protected_key( $key ) {
		return is_string( $key )
			&& ( preg_match( self::DROP_KEY_PATTERN, $key ) || preg_match( self::REDACT_KEY_PATTERN, $key ) );
	}

	/**
	 * 保真通道：只移除明确的凭据键，**不做任何有损变换**。
	 *
	 * 用于 "读给 AI 改" 的数据（get-page-modules 的 raw、写工具的 diff 载荷）：
	 * 页面模块的 settings 由主题注册表定义，不含站点凭据，因此可以原样返回；
	 * 若不小心混入凭据键，直接整键移除（而不是替换成占位符，避免写回时污染数据）。
	 *
	 * 与 clean() 的区别：不截断长字符串、不抹 base64、不改写路径、不限数组长度/深度。
	 *
	 * @param mixed $value 输入。
	 * @param int   $depth 当前深度（防循环引用）。
	 * @return mixed
	 */
	public static function clean_faithful( $value, $depth = 0 ) {
		if ( $depth > 64 ) {
			return $value; // 深层直接放弃遍历，保留原值
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && self::should_drop_key( $k ) ) {
					continue; // 凭据键整键移除
				}
				$out[ $k ] = self::clean_faithful( $v, $depth + 1 );
			}
			return $out;
		}
		if ( is_object( $value ) ) {
			return self::clean_faithful( get_object_vars( $value ), $depth + 1 );
		}
		return $value; // 字符串/数字/布尔/null 原样返回
	}

	/**
	 * 值是否像已知服务的凭据（用于键名没命中时的兜底）。
	 *
	 * @param mixed $value 值。
	 * @return bool
	 */
	public static function looks_like_secret( $value ) {
		if ( ! is_string( $value ) || strlen( $value ) < 16 ) {
			return false;
		}
		$patterns = array(
			'/^AIza[0-9A-Za-z_-]{30,}$/',   // Google API key
			'/^sk-[A-Za-z0-9_-]{16,}$/',    // OpenAI / Stripe
			'/^gh[pousr]_[A-Za-z0-9]{20,}$/', // GitHub token
			'/^xox[baprs]-[A-Za-z0-9-]{10,}$/', // Slack
			'/^AKIA[0-9A-Z]{16}$/',         // AWS access key
		);
		foreach ( $patterns as $p ) {
			if ( preg_match( $p, $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 仅做字符串级清洗（截断/base64/路径），**不按键名丢弃或替换**。
	 * 用于字段目录等「只含元数据、不含真实值」的输出：
	 * 凭据类设置项的定义（标题/说明/格式）可以安全展示。
	 *
	 * @param mixed $value 输入。
	 * @param int   $depth 当前深度。
	 * @return mixed
	 */
	public static function clean_meta( $value, $depth = 0 ) {
		if ( $depth > self::MAX_DEPTH ) {
			return '__truncated_depth__';
		}
		if ( is_string( $value ) ) {
			return self::clean_string( $value );
		}
		if ( is_array( $value ) ) {
			$out   = array();
			$count = 0;
			$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
			foreach ( $value as $k => $v ) {
				if ( $count >= self::MAX_ARRAY_ITEMS ) {
					$out['__truncated__'] = sprintf( '已省略 %d 项', count( $value ) - $count );
					break;
				}
				$out[ $k ] = self::clean_meta( $v, $depth + 1 );
				$count++;
			}
			return $is_list ? array_values( $out ) : $out;
		}
		if ( is_object( $value ) ) {
			return self::clean_meta( get_object_vars( $value ), $depth + 1 );
		}
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}
		return gettype( $value );
	}

	/**
	 * 判断一个 option 名是否禁止访问。
	 * 含 THEME_ID 派生键（{THEME_ID}_extras / izt_{THEME_ID}_panel / theme_update_{THEME_ID}）。
	 */
	public static function is_forbidden_option( $name ) {
		// 判断 option 名是否属于受保护、不可访问的项。
		if ( in_array( $name, self::FORBIDDEN_OPTIONS, true ) ) {
			return true;
		}
		if ( preg_match( '/^izt_/', $name ) && 'izt_theme_options' !== $name && 0 !== strpos( $name, 'izt_theme_options_' ) ) {
			return true;
		}
		if ( defined( 'THEME_ID' ) ) {
			$tid = THEME_ID;
			if ( in_array( $name, array( $tid . '_extras', 'izt_' . $tid . '_panel', 'theme_update_' . $tid, $tid . '_options' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 主题设置值脱敏：在通用规则之上，额外保护授权相关键。
	 */
	public static function clean_theme_options( $options ) {
		if ( ! is_array( $options ) ) {
			return array();
		}
		$out = array();
		foreach ( $options as $k => $v ) {
			if ( ! is_string( $k ) ) {
				continue;
			}
			if ( self::should_drop_key( $k ) ) {
				continue;
			}
			if ( preg_match( self::REDACT_KEY_PATTERN, $k ) ) {
				$out[ $k ] = self::REDACTED;
				continue;
			}
			// 键名没命中，但值明显是第三方凭据时也抹掉（如 google_map_key 的 AIza…）。
			if ( self::looks_like_secret( $v ) ) {
				$out[ $k ] = self::REDACTED;
				continue;
			}
			$out[ $k ] = self::clean( $v, 1 );
		}
		return $out;
	}

	/**
	 * 生成两份数据的扁平 diff（仅标量与浅层数组）。
	 *
	 * @return array<int, array{field:string, old:mixed, new:mixed, kind:string}>
	 */
	public static function diff( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		$out = array();
		foreach ( $new as $k => $v ) {
			$has_old = array_key_exists( $k, $old );
			if ( ! $has_old ) {
				$out[] = array(
					'field' => $k,
					'old'   => null,
					'new'   => self::clean( $v, 1 ),
					'kind'  => 'add',
				);
			} elseif ( ! self::loose_equal( $old[ $k ], $v ) ) {
				$out[] = array(
					'field' => $k,
					'old'   => self::clean( $old[ $k ], 1 ),
					'new'   => self::clean( $v, 1 ),
					'kind'  => 'change',
				);
			}
		}
		foreach ( $old as $k => $v ) {
			if ( ! array_key_exists( $k, $new ) ) {
				$out[] = array(
					'field' => $k,
					'old'  => self::clean( $v, 1 ),
					'new'  => null,
					'kind' => 'remove',
				);
			}
		}
		return $out;
	}

	/** 宽松相等：数字字符串与数字视为相等（表单提交后值常变字符串）。 */
	private static function loose_equal( $a, $b ) {
		if ( $a === $b ) {
			return true;
		}
		if ( is_scalar( $a ) && is_scalar( $b ) ) {
			return (string) $a === (string) $b;
		}
		if ( is_array( $a ) && is_array( $b ) ) {
			return wp_json_encode( $a ) === wp_json_encode( $b );
		}
		return false;
	}
}
