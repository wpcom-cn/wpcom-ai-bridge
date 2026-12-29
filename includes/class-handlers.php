<?php
/**
 * WPCOM AI Bridge — 工具处理器
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-schema.php';
require_once __DIR__ . '/class-catalog.php';
require_once __DIR__ . '/class-media.php';

// ══════════════════════════════════════════════════════════════════
//  内部助手
// ══════════════════════════════════════════════════════════════════

/** 备份 option 前缀与保留上限。 */
defined( 'WPCOM_AI_BACKUP_PREFIX' ) || define( 'WPCOM_AI_BACKUP_PREFIX', 'wpcom_ai_backup_' );
defined( 'WPCOM_AI_BACKUP_LIMIT' ) || define( 'WPCOM_AI_BACKUP_LIMIT', 10 );

/**
 * 模块注册表（不含 save-module / page-setting）。
 */
function wpcom_ai_modules_registry() {
	$registry = (array) apply_filters( 'wpcom_modules', new stdClass() );
	unset( $registry['save-module'], $registry['page-setting'] );
	return $registry;
}

/**
 * 模块类型是否已注册（含 my_module → my-module 归一化）。
 */
function wpcom_ai_module_registered( $type, $registry = null ) {
	if ( null === $registry ) {
		$registry = wpcom_ai_modules_registry();
	}
	if ( 'my_module' === $type ) {
		$type = 'my-module';
	}
	if ( 'my-module' === $type ) {
		return true; // 内建类型（引用「我的模块」）
	}
	return isset( $registry[ $type ] );
}

/**
 * 某模块的字段 schema（明文）。
 */
function wpcom_ai_module_options( $type, $registry = null ) {
	if ( null === $registry ) {
		$registry = wpcom_ai_modules_registry();
	}
	if ( 'my_module' === $type ) {
		$type = 'my-module';
	}
	if ( isset( $registry[ $type ]['options'] ) ) {
		return $registry[ $type ]['options'];
	}
	return null;
}

/**
 * 解析备份 option 名，返回 [kind, time]。
 *
 * @param string $option_name 完整 option 名。
 * @return array|null
 */
function wpcom_ai_backup_name_parts( $option_name ) {
	$id = substr( (string) $option_name, strlen( WPCOM_AI_BACKUP_PREFIX ) );
	if ( preg_match( '/^(\d{14})_([a-z_]+)_[a-f0-9]{6}$/', $id, $m ) ) {
		return array( $m[2], $m[1] );
	}
	if ( preg_match( '/^([a-z_]+)_(\d{14})_[a-f0-9]{6}$/', $id, $m ) ) {
		return array( $m[1], $m[2] );
	}
	return null;
}

/**
 * 按类型裁剪旧备份，每类各保留 WPCOM_AI_BACKUP_LIMIT 份。
 *
 * 只查 option_name（kind 与时间编码在名字里），不读备份正文。
 *
 * @param string $kind 只裁剪该类型；传空串裁剪全部类型。
 */
function wpcom_ai_trim_backups( $kind = '' ) {
	global $wpdb;
	$like = $wpdb->esc_like( WPCOM_AI_BACKUP_PREFIX ) . '%';
	$names = $wpdb->get_col(
		$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like )
	);
	if ( ! is_array( $names ) || ! $names ) {
		return;
	}

	$buckets = array();
	foreach ( $names as $name ) {
		$parts = wpcom_ai_backup_name_parts( $name );
		if ( ! $parts ) {
			continue;
		}
		if ( '' !== $kind && $parts[0] !== $kind ) {
			continue;
		}
		$buckets[ $parts[0] ][] = array( 'name' => $name, 'time' => $parts[1] );
	}

	foreach ( $buckets as $list ) {
		if ( count( $list ) <= WPCOM_AI_BACKUP_LIMIT ) {
			continue;
		}
		usort(
			$list,
			function ( $a, $b ) {
				return strcmp( $b['time'], $a['time'] );
			}
		);
		foreach ( array_slice( $list, WPCOM_AI_BACKUP_LIMIT ) as $old ) {
			delete_option( $old['name'] );
		}
	}
}

/**
 * 写备份（autoload=no），返回备份 ID。
 *
 * @param string $kind 备份类型。
 * @param mixed  $raw  原始值，false 归一化为 null。
 * @param array  $meta 附加信息。
 * @return string 备份 ID。
 */
function wpcom_ai_make_backup( $kind, $raw, $meta = array() ) {
	$id = gmdate( 'YmdHis' ) . '_' . $kind . '_' . substr( md5( uniqid( '', true ) ), 0, 6 );

	if ( false === $raw ) {
		$raw = null;
	}
	$entry = array(
		'id'      => $id,
		'kind'    => $kind,
		'time'    => current_time( 'mysql' ),
		'uid'     => get_current_user_id(),
		'existed' => null !== $raw,
		'value'   => $raw,
	);
	if ( $meta ) {
		$entry['meta'] = $meta;
	}
	update_option( WPCOM_AI_BACKUP_PREFIX . $id, $entry, false );

	wpcom_ai_trim_backups( $kind );
	return $id;
}

/**
 * 备份列表（不含 value 正文）。
 */
function wpcom_ai_all_backups() {
	global $wpdb;
	$like = $wpdb->esc_like( WPCOM_AI_BACKUP_PREFIX ) . '%';
	$rows = $wpdb->get_results(
		$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name DESC", $like )
	);
	$out = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			$entry = maybe_unserialize( $row->option_value );
			if ( is_array( $entry ) && isset( $entry['id'] ) ) {
				$value = array_key_exists( 'value', $entry ) ? $entry['value'] : '';
				$out[] = array(
					'id'   => $entry['id'],
					'kind' => isset( $entry['kind'] ) ? $entry['kind'] : '',
					'time' => isset( $entry['time'] ) ? $entry['time'] : '',
					'meta' => isset( $entry['meta'] ) ? $entry['meta'] : array(),
					// existed=false 表示备份时该数据尚不存在（回滚将删除）。
					'empty'=> empty( $entry['existed'] ),
					'size' => is_scalar( $value ) ? strlen( (string) $value ) : strlen( (string) wp_json_encode( $value ) ),
				);
			}
		}
	}
	return $out;
}

/**
 * 模块树规模校验（节点数 / 深度 / 序列化体积）。
 *
 * 节点数与深度防递归爆栈；体积上限防「节点不多但每个 settings 塞超大字符串」
 * 构造出数十 MB 的 meta 写入。
 *
 * @param array $nodes 模块树。
 * @return string[] 错误列表。
 */
function wpcom_ai_check_module_tree_size( $nodes ) {
	$errors = array();
	$count  = 0;
	$max    = 2000;
	$deep   = 20;

	$bytes = strlen( (string) wp_json_encode( $nodes ) );
	if ( $bytes > 2097152 ) {
		$errors[] = sprintf( '模块树体积 %.1fMB 超过 2MB 上限', $bytes / 1048576 );
	}

	$walk = function ( $list, $depth ) use ( &$walk, &$count, $max, $deep, &$errors ) {
		if ( $depth > $deep ) {
			$errors[] = "模块嵌套超过 {$deep} 层";
			return;
		}
		foreach ( (array) $list as $node ) {
			if ( ++$count > $max ) {
				$errors[] = "模块节点超过 {$max} 个";
				return;
			}
			if ( ! is_array( $node ) || ! isset( $node['settings'] ) || ! is_array( $node['settings'] ) ) {
				continue;
			}
			$settings = $node['settings'];
			foreach ( array( 'modules', 'grids', 'tabs' ) as $ck ) {
				if ( ! isset( $settings[ $ck ] ) || ! is_array( $settings[ $ck ] ) ) {
					continue;
				}
				if ( 'modules' === $ck ) {
					$walk( $settings[ $ck ], $depth + 1 );
				} else {
					foreach ( $settings[ $ck ] as $sub ) {
						if ( is_array( $sub ) ) {
							$walk( $sub, $depth + 1 );
						}
					}
				}
			}
		}
	};
	$walk( $nodes, 0 );

	return $errors;
}

/**
 * 页面模块内容的 revision（DB 原始值的 sha1）。
 *
 * 用于乐观并发控制：客户端读到的 revision 与写入时不同，说明中途被人改过。
 *
 * @param int $post_id 页面 ID。
 * @return string 无模块时为空串。
 */
function wpcom_ai_page_revision( $post_id ) {
	$raw = wpcom_ai_raw_meta( 'post', (int) $post_id, '_page_modules' );
	return false === $raw ? '' : sha1( (string) $raw );
}

/**
 * 页面自定义 CSS 的 revision（DB 原始值的 sha1）。
 *
 * @param int $post_id 页面 ID。
 * @return string 无 CSS 时为空串。
 */
function wpcom_ai_css_revision( $post_id ) {
	$css = wpcom_ai_read_page_css( (int) $post_id );
	return sha1( (string) $css );
}

/**
 * 读取页面自定义 CSS 的实际值（两处存储位置都读，取有值的那个）。
 *
 * @param int $post_id 页面 ID。
 * @return string
 */
function wpcom_ai_read_page_css( $post_id ) {
	$metas = get_post_meta( $post_id, '_wpcom_metas', true );
	if ( is_array( $metas ) && isset( $metas['css'] ) && is_string( $metas['css'] ) ) {
		return $metas['css'];
	}
	$raw = wpcom_ai_raw_meta( 'post', $post_id, '_wpcom_metas' );
	if ( is_string( $raw ) && '' !== $raw ) {
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) && isset( $decoded['css'] ) && is_string( $decoded['css'] ) ) {
			return $decoded['css'];
		}
	}
	$legacy = get_post_meta( $post_id, 'wpcom_css', true );
	return is_string( $legacy ) ? $legacy : '';
}

/**
 * 备份页面 CSS。
 *
 * @return array|false 两处都不存在时返回 false。
 */
function wpcom_ai_page_css_snapshot( $post_id ) {
	$snapshot = array(
		'aggregate' => wpcom_ai_raw_meta( 'post', $post_id, '_wpcom_metas' ),
		'legacy'    => wpcom_ai_raw_meta( 'post', $post_id, 'wpcom_css' ),
	);
	return false === $snapshot['aggregate'] && false === $snapshot['legacy'] ? false : $snapshot;
}

/**
 * 只恢复 CSS，保留回滚前其他聚合设置的变化。
 *
 * @return string[] 恢复错误。
 */
function wpcom_ai_restore_page_css_snapshot( $post_id, $snapshot ) {
	$snapshot  = is_array( $snapshot ) ? $snapshot : array( 'aggregate' => false, 'legacy' => false );
	$original = maybe_unserialize( isset( $snapshot['aggregate'] ) ? $snapshot['aggregate'] : false );
	if ( is_string( $original ) ) {
		$decoded  = json_decode( $original, true );
		$original = is_array( $decoded ) ? $decoded : json_decode( wp_unslash( $original ), true );
	}
	$original        = is_array( $original ) ? $original : array();
	$current         = wpcom_ai_merged_settings( 'post', $post_id );
	$had_css         = array_key_exists( 'css', $original );
	$aggregate_css   = $had_css && is_string( $original['css'] );
	$expected        = $aggregate_css ? $original['css'] : '';
	$legacy          = isset( $snapshot['legacy'] ) ? $snapshot['legacy'] : false;
	if ( ! $aggregate_css && is_string( $legacy ) ) {
		$expected = $legacy;
	}

	if ( $had_css ) {
		$current['css'] = $original['css'];
	} else {
		unset( $current['css'] );
	}
	if ( $current ) {
		update_post_meta( $post_id, '_wpcom_metas', wp_slash( $current ) );
	} else {
		delete_post_meta( $post_id, '_wpcom_metas' );
	}
	wp_cache_delete( $post_id, 'post_meta' );

	$errors = wpcom_ai_restore_raw_meta_values( 'post', $post_id, 'wpcom_css', is_string( $legacy ) ? array( $legacy ) : array() );
	if ( wpcom_ai_read_page_css( $post_id ) !== $expected ) {
		$errors[] = '页面 CSS 恢复后校验失败';
	}
	return array_values( array_unique( $errors ) );
}

/**
 * 读 meta 的原始 DB 值，用于保真备份与 revision。
 *
 * @param string $type      元数据类型（post/term/user）。
 * @param int    $object_id 对象 ID。
 * @param string $key       meta 键。
 * @return string|false DB 原文；不存在返回 false。
 */
function wpcom_ai_raw_meta( $type, $object_id, $key ) {
	// 直查 DB 取原文：get_metadata_raw() 会经过过滤器，拿到的不是落库原值，
	// 用它做备份会导致回滚后数据无法还原。
	global $wpdb;
	$table = _get_meta_table( $type );
	if ( ! $table ) {
		return false;
	}
	$column = sanitize_key( $type . '_id' );
	$row = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s LIMIT 1",
			$object_id,
			$key
		)
	);
	return $row && property_exists( $row, 'meta_value' ) ? (string) $row->meta_value : false;
}

/**
 * 读取同一个 meta 键的全部数据库原值，保留多值字段及顺序。
 *
 * @return string[] 不存在时为空数组。
 */
function wpcom_ai_raw_meta_values( $type, $object_id, $key ) {
	global $wpdb;
	$table = _get_meta_table( $type );
	if ( ! $table ) {
		return array();
	}
	$column = sanitize_key( $type . '_id' );
	$rows   = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s ORDER BY meta_id ASC",
			$object_id,
			$key
		)
	);
	return array_map( 'strval', (array) $rows );
}

/**
 * 按数据库原文恢复单值或多值 meta。
 *
 * @param string[] $values 原始 meta_value 列表；空数组表示删除。
 * @return string[] 恢复错误。
 */
function wpcom_ai_restore_raw_meta_values( $type, $object_id, $key, $values ) {
	global $wpdb;
	$table = _get_meta_table( $type );
	if ( ! $table ) {
		return array( "字段 {$key} 的元数据类型无效" );
	}
	$column  = sanitize_key( $type . '_id' );
	$deleted = $wpdb->delete(
		$table,
		array( $column => (int) $object_id, 'meta_key' => (string) $key ),
		array( '%d', '%s' )
	);
	wp_cache_delete( $object_id, $type . '_meta' );
	if ( false === $deleted ) {
		return array( "字段 {$key} 恢复失败" );
	}
	foreach ( (array) $values as $value ) {
		$inserted = $wpdb->insert(
			$table,
			array( $column => (int) $object_id, 'meta_key' => (string) $key, 'meta_value' => (string) $value ),
			array( '%d', '%s', '%s' )
		);
		if ( false === $inserted ) {
			wp_cache_delete( $object_id, $type . '_meta' );
			return array( "字段 {$key} 恢复失败" );
		}
	}
	wp_cache_delete( $object_id, $type . '_meta' );
	if ( wpcom_ai_raw_meta_values( $type, $object_id, $key ) !== array_map( 'strval', (array) $values ) ) {
		return array( "字段 {$key} 恢复后校验失败" );
	}
	return array();
}

// ══════════════════════════════════════════════════════════════════
//  计划令牌
// ══════════════════════════════════════════════════════════════════

/** 计划令牌有效期（秒）。 */
defined( 'WPCOM_AI_PLAN_TTL' ) || define( 'WPCOM_AI_PLAN_TTL', 900 );

/**
 * 计算载荷指纹。
 *
 * @param mixed $payload 变更内容。
 * @return string sha256。
 */
function wpcom_ai_payload_hash( $payload ) {
	return hash( 'sha256', (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
}

/**
 * 清理过期的计划令牌。
 */
function wpcom_ai_gc_plans() {
	global $wpdb;
	$like = $wpdb->esc_like( 'wpcom_ai_plan_' ) . '%';
	$rows = $wpdb->get_results(
		$wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $like )
	);
	$now = time();
	foreach ( (array) $rows as $row ) {
		$rec = maybe_unserialize( $row->option_value );
		if ( ! is_array( $rec ) || empty( $rec['issued'] ) || ( $now - (int) $rec['issued'] ) > WPCOM_AI_PLAN_TTL ) {
			delete_option( $row->option_name );
		}
	}
}

function wpcom_ai_plan_issue( $tool, $target, $payload ) {
	$rate_key = 'wpcom_ai_plan_rate_' . get_current_user_id();
	$count    = (int) get_transient( $rate_key );
	if ( $count >= 60 ) {
		wpcom_ai_fail( 'dry-run 请求过于频繁，请稍后再试', array( 'code' => 'rate_limited' ) );
	}
	set_transient( $rate_key, $count + 1, WPCOM_AI_PLAN_TTL );

	$record = array(
		'tool'         => (string) $tool,
		'target'       => (string) $target,
		'payload_hash' => wpcom_ai_payload_hash( $payload ),
		'uid'          => get_current_user_id(),
		'issued'       => time(),
	);
	$token = hash_hmac( 'sha256', wp_json_encode( $record ) . uniqid( '', true ), wp_salt( 'auth' ) );
	$record['token_hash'] = hash( 'sha256', $token );
	// 存 option，避免对象缓存未持久化时令牌丢失。
	update_option( 'wpcom_ai_plan_' . substr( $token, 0, 40 ), $record, false );
	if ( 1 === mt_rand( 1, 20 ) ) {
		wpcom_ai_gc_plans();
	}
	return $token;
}

/**
 * 校验正式写入携带的计划令牌。不通过直接终止（抛响应载体）。
 *
 * @param string $tool    工具短名。
 * @param string $target  目标标识。
 * @param mixed  $payload 写入内容。
 * @param string $token   客户端携带的令牌。
 */
function wpcom_ai_plan_verify( $tool, $target, $payload, $token ) {
	$token = (string) $token;
	if ( '' === $token ) {
		wpcom_ai_fail(
			'正式写入需要 plan_token：请先以 dry_run=true 调用取得 diff 与 plan_token，向用户展示确认后再写入。',
			array( 'code' => 'plan_required' )
		);
	}
	if ( 64 !== strlen( $token ) || ! ctype_xdigit( $token ) ) {
		wpcom_ai_fail( 'plan_token 无效，请重新 dry_run。', array( 'code' => 'plan_invalid' ) );
	}
	$record = get_option( 'wpcom_ai_plan_' . substr( $token, 0, 40 ) );
	if ( ! is_array( $record ) || empty( $record['token_hash'] ) || ! hash_equals( (string) $record['token_hash'], hash( 'sha256', $token ) ) ) {
		wpcom_ai_fail(
			'plan_token 无效或已过期（有效期 ' . ( WPCOM_AI_PLAN_TTL / 60 ) . ' 分钟），请重新 dry_run。',
			array( 'code' => 'plan_invalid' )
		);
	}
	if ( $record['tool'] !== (string) $tool || $record['target'] !== (string) $target ) {
		wpcom_ai_fail( 'plan_token 与工具/目标不符，请重新 dry_run。', array( 'code' => 'plan_mismatch' ) );
	}
	if ( (int) $record['uid'] !== get_current_user_id() ) {
		wpcom_ai_fail( 'plan_token 属于其他用户，请重新 dry_run。', array( 'code' => 'plan_mismatch' ) );
	}
	if ( $record['payload_hash'] !== wpcom_ai_payload_hash( $payload ) ) {
		wpcom_ai_fail(
			'写入内容与已确认的 diff 不一致（内容指纹不匹配）。请把新内容重新 dry_run 并再次取得用户确认。',
			array( 'code' => 'plan_mismatch' )
		);
	}
	if ( ( time() - (int) $record['issued'] ) > WPCOM_AI_PLAN_TTL ) {
		delete_option( 'wpcom_ai_plan_' . substr( $token, 0, 40 ) );
		wpcom_ai_fail( 'plan_token 已过期，请重新 dry_run。', array( 'code' => 'plan_invalid' ) );
	}
	// 一次性使用：校验通过即作废，避免一个令牌重复写入不同内容。
	delete_option( 'wpcom_ai_plan_' . substr( $token, 0, 40 ) );
	// 一次性：用掉即失效，防止同一令牌重复写入。
	delete_transient( 'wpcom_ai_plan_' . substr( $token, 0, 40 ) );
}

// ══════════════════════════════════════════════════════════════════
//  审计日志
// ══════════════════════════════════════════════════════════════════

/**
 * 审计表名。
 *
 * @return string
 */
function wpcom_ai_audit_table() {
	global $wpdb;
	return $wpdb->prefix . 'wpcom_ai_audit';
}

/**
 * 建表（幂等，按版本号只跑一次）。
 */
function wpcom_ai_audit_install() {
	if ( get_option( 'wpcom_ai_audit_db_version' ) === WPCOM_AI_BRIDGE_VERSION ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = wpcom_ai_audit_table();
	$collate = $GLOBALS['wpdb']->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			time DATETIME NOT NULL,
			uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
			tool VARCHAR(64) NOT NULL DEFAULT '',
			action VARCHAR(32) NOT NULL DEFAULT '',
			post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			target VARCHAR(191) NOT NULL DEFAULT '',
			payload_hash CHAR(64) NOT NULL DEFAULT '',
			backup_id VARCHAR(191) NOT NULL DEFAULT '',
			result VARCHAR(32) NOT NULL DEFAULT '',
			detail TEXT NULL,
			ip VARCHAR(45) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY time (time),
			KEY tool (tool),
			KEY post_id (post_id)
		) {$collate};"
	);
	update_option( 'wpcom_ai_audit_db_version', WPCOM_AI_BRIDGE_VERSION, false );
}

/**
 * 记一条审计。失败不影响主流程（审计是旁路）。
 *
 * @param array $data tool/action/post_id/target/payload_hash/backup_id/result/detail。
 */
function wpcom_ai_audit_log( $data ) {
	global $wpdb;
	wpcom_ai_audit_install();
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$wpdb->insert(
		wpcom_ai_audit_table(),
		array(
			'time'         => current_time( 'mysql' ),
			'uid'          => get_current_user_id(),
			'tool'         => isset( $data['tool'] ) ? (string) $data['tool'] : '',
			'action'       => isset( $data['action'] ) ? (string) $data['action'] : 'write',
			'post_id'      => isset( $data['post_id'] ) ? (int) $data['post_id'] : 0,
			'target'       => isset( $data['target'] ) ? (string) $data['target'] : '',
			'payload_hash' => isset( $data['payload_hash'] ) ? (string) $data['payload_hash'] : '',
			'backup_id'    => isset( $data['backup_id'] ) ? (string) $data['backup_id'] : '',
			'result'       => isset( $data['result'] ) ? (string) $data['result'] : 'ok',
			'detail'       => isset( $data['detail'] ) ? (string) wp_json_encode( $data['detail'], JSON_UNESCAPED_UNICODE ) : '',
			'ip'           => $ip,
		),
		array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
	);
}

/**
 * 写入模块/页面 CSS 后清理缓存，否则前台看不到改动。
 *
 * @param int $post_id 页面 ID。
 */
function wpcom_ai_flush_page_caches( $post_id ) {
	$post_id = (int) $post_id;

	// 1) 模块级对象缓存（按对象 ID + 协议分别缓存）。
	foreach ( array( 'http', 'https', '' ) as $scheme ) {
		if ( function_exists( 'apply_filters' ) ) {
			$key = apply_filters( 'wpcom_module_cached_id', $scheme ? $post_id . '-' . $scheme : $post_id );
			wp_cache_delete( $key, 'module' );
		}
	}

	// 2) 主题静态缓存时间戳（Static_Cache::rebuild 等价）。
	delete_option( 'wpcom_static_time' );
	do_action( 'wpcom_static_cache_clear' );

	// 3) wpcom-cache 整页缓存：按请求路径落盘，直接清掉该页目录。
	if ( function_exists( 'wpcom_ai_purge_page_cache_dir' ) ) {
		wpcom_ai_purge_page_cache_dir( $post_id );
	}
}

/**
 * 删除某页面的整页缓存目录（wp-content/cache[/mobile-cache]/<path>）。
 *
 * @param int $post_id 页面 ID。
 */
function wpcom_ai_purge_page_cache_dir( $post_id ) {
	$permalink = get_permalink( $post_id );
	if ( ! $permalink ) {
		return;
	}

	// 路径为空（首页/朴素固定链接）时只删首页缓存文件，不能删缓存根目录。
	$path = (string) wp_parse_url( $permalink, PHP_URL_PATH );
	$path = trim( $path, '/' );

	$base = WP_CONTENT_DIR . '/cache';
	$root = realpath( $base );
	if ( false === $root ) {
		return;
	}

	foreach ( array( '', '/mobile-cache' ) as $variant ) {
		if ( '' === $path ) {
			// 首页：只清首页自己的缓存文件，绝不删目录。
			foreach ( array( '/index.php', '/home/index.php', '/front-page/index.php' ) as $file ) {
				$target = $base . $variant . $file;
				if ( is_file( $target ) && ! is_link( $target ) ) {
					@unlink( $target );
				}
			}
			continue;
		}

		$dir  = $base . $variant . '/' . $path;
		$real = realpath( $dir );
		// 三道防线：真实路径存在、不等于缓存根、必须仍在缓存根之下。
		if ( false === $real || $real === $root || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
			continue;
		}
		if ( is_dir( $real ) && ! is_link( $dir ) ) {
			wpcom_ai_rmdir( $real );
		}
	}
}

/**
 * 递归删除目录（尽力而为，不抛错）。
 *
 * @param string $dir 目录。
 */
function wpcom_ai_rmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = @scandir( $dir );
	if ( false === $items ) {
		return;
	}
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$target = $dir . '/' . $item;
		if ( is_link( $target ) ) {
			@unlink( $target ); // 符号链接只删链接本身，绝不进入
		} elseif ( is_dir( $target ) ) {
			wpcom_ai_rmdir( $target );
		} else {
			@unlink( $target );
		}
	}
	@rmdir( $dir );
}


// ══════════════════════════════════════════════════════════════════
//  只读工具
// ══════════════════════════════════════════════════════════════════

/**
 * get_site_context — 站点上下文与当前用户能力。
 */
function wpcom_ai_tool_site_context( $args ) {
	$theme     = wp_get_theme();
	$is_themer = defined( 'FRAMEWORK_PATH' );

	$ctx = array(
		'site_url'        => get_site_url(),
		'wp_version'      => get_bloginfo( 'version' ),
		'active_theme'    => array(
			'name'       => $theme->get( 'Name' ),
			'stylesheet' => $theme->get_stylesheet(),
			'version'    => $theme->get( 'Version' ),
		),
		'is_themer_based' => $is_themer,
		'current_user'    => array(
			'id'    => get_current_user_id(),
			'login' => wp_get_current_user()->user_login,
			'can'   => array(
				'manage_options'     => current_user_can( 'manage_options' ),
				'edit_theme_options' => current_user_can( 'edit_theme_options' ),
				'customize'          => current_user_can( 'customize' ),
				'edit_css'           => current_user_can( 'edit_css' ),
				'edit_posts'         => current_user_can( 'edit_posts' ),
			),
		),
		'option_catalog'  => WPCOM_AI_Catalog::meta(),
		'documentation'   => WPCOM_AI_Docs::context(),
	);

	if ( $is_themer ) {
		$ctx['framework_version'] = defined( 'FRAMEWORK_VERSION' ) ? FRAMEWORK_VERSION : '';
		$ctx['theme_version']     = defined( 'THEME_VERSION' ) ? THEME_VERSION : '';
		$ctx['admin_panel_url']   = admin_url( 'admin.php?page=wpcom-panel' );
		$meta = WPCOM_AI_Catalog::meta();
		$ctx['browser_schema_flow'] = array(
			'needed'              => ! empty( $meta['needs_register'] ),
			'observed_registered' => isset( $meta['observed_count'] ) ? (int) $meta['observed_count'] : 0,
			'note'                => 'needed=true 时读取 wpcom://docs/browser-schema，用浏览器登录后台打开 admin_panel_url 提取字段后调 register-option-schema。',
		);
	}

	wpcom_ai_ok( $ctx );
}

/**
 * get_documentation — 读取插件内置使用文档。
 */
function wpcom_ai_tool_documentation( $args ) {
	$page = (string) wpcom_ai_arg( $args, 'page', 'usage' );
	$content = WPCOM_AI_Docs::read( $page );
	if ( null === $content ) {
		wpcom_ai_fail( '文档不存在', array( 'code' => 'not_found' ) );
	}
	wpcom_ai_ok(
		array(
			'page'    => $page,
			'uri'     => WPCOM_AI_Docs::uri( $page ),
			'url'     => WPCOM_AI_Docs::url( $page ),
			'content' => $content,
		)
	);
}

/**
 * get_option_catalog — 设置字段定义（title/desc/value_type/choices…）。
 * args: panel=theme|post|page|taxonomy, tax=分类法slug, search=关键字, keys=[...]
 */
function wpcom_ai_tool_option_catalog( $args ) {
	wpcom_ai_require_framework();
	wpcom_ai_require( 'manage_options' );

	$panel  = (string) wpcom_ai_arg( $args, 'panel', 'theme' );
	$tax    = (string) wpcom_ai_arg( $args, 'tax', '' );
	$search = (string) wpcom_ai_arg( $args, 'search', '' );
	$keys   = wpcom_ai_arg( $args, 'keys', null );

	$fields = WPCOM_AI_Catalog::merged_fields( $panel, $tax );
	if ( null === $fields ) {
		wpcom_ai_fail(
			"面板 \"{$panel}\" 没有已注册的字段定义" . ( $tax ? "（tax: {$tax}）" : '' ) . '，可用 register-option-schema 补齐',
			array( 'code' => 'no_catalog', 'panels' => array( 'theme', 'post', 'page', 'taxonomy' ) )
		);
	}

	if ( is_array( $keys ) && $keys ) {
		$fields = array_intersect_key( $fields, array_flip( $keys ) );
	}
	$fields = WPCOM_AI_Catalog::search( $fields, $search );

	// 标记凭据类字段：定义可见，但当前值受保护不可读。
	foreach ( $fields as $key => &$entry ) {
		if ( WPCOM_AI_Sanitizer::is_protected_key( $key ) ) {
			$entry['protected'] = true;
			$entry['protected_note'] = '凭据类设置项：可写入新值，但当前值受保护、不可读取';
		}
	}
	unset( $entry );

	$result = array(
		'panel'       => $panel,
		'count'       => count( $fields ),
		'catalog'     => WPCOM_AI_Catalog::meta(),
		'fields'      => $fields,
	);
	if ( 'theme' === $panel && ! $search && ! $keys ) {
		$result['tabs'] = WPCOM_AI_Catalog::tabs( 'theme' );
	}
	if ( 'taxonomy' === $panel ) {
		$result['tax'] = $tax;
	}

	// 字段定义只含元数据，走 meta 通道（不按键名丢弃凭据字段的定义）。
	wpcom_ai_ok_meta( $result );
}

/**
 * register_option_schema — 注册从后台主题面板读取到的字段定义，作为本站会话的校验依据。
 *
 * 读取流程见 docs/browser-schema.md。存 user meta，按用户+主题隔离，1 小时过期。
 *
 * args: fields = { 存储键: {title?, desc?, value_type?, choices?, default?, tab?} }, replace?
 */
function wpcom_ai_tool_register_schema( $args ) {
	wpcom_ai_require_framework();
	wpcom_ai_require( 'manage_options' );

	$fields = wpcom_ai_arg( $args, 'fields', null );
	if ( ! is_array( $fields ) || ! $fields ) {
		wpcom_ai_fail( '缺少 fields（{存储键: {title,value_type,choices,…}} 映射）', array( 'code' => 'bad_args' ) );
	}
	if ( count( $fields ) > 1000 ) {
		wpcom_ai_fail( 'fields 超过 1000 项上限', array( 'code' => 'bad_args' ) );
	}

	$allowed_types = array(
		'string', 'string("1"|"")', 'string(color)', 'string(color|gradient)', 'string(length)',
		'string(trbl)', 'string(url)', 'string(url|id)', 'string(icon)', 'string(html)',
		'string(json)', 'string(date)', 'string(id)',
		'array', 'array(id[])', 'array(object[])', 'none',
	);

	$out = array();
	foreach ( $fields as $key => $entry ) {
		$key = (string) $key;
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $key ) ) {
			wpcom_ai_fail( "非法设置键 \"{$key}\"（只允许字母/数字/下划线/连字符，≤100 字符）", array( 'code' => 'bad_args' ) );
		}
		if ( ! is_array( $entry ) ) {
			$entry = array();
		}
		$clean = array(
			'title'      => isset( $entry['title'] ) ? wp_strip_all_tags( (string) $entry['title'] ) : $key,
			'tab'        => isset( $entry['tab'] ) ? wp_strip_all_tags( (string) $entry['tab'] ) : '',
			'value_type' => ( isset( $entry['value_type'] ) && in_array( $entry['value_type'], $allowed_types, true ) ) ? $entry['value_type'] : 'string',
			'source'     => 'browser-observed',
		);
		if ( isset( $entry['desc'] ) ) {
			$clean['desc'] = wp_strip_all_tags( (string) $entry['desc'] );
		}
		if ( isset( $entry['default'] ) && is_scalar( $entry['default'] ) ) {
			$clean['default'] = $entry['default'];
		}
		if ( isset( $entry['choices'] ) && is_array( $entry['choices'] ) ) {
			$choices = array();
			foreach ( $entry['choices'] as $cv => $cl ) {
				if ( is_scalar( $cv ) && is_scalar( $cl ) ) {
					$choices[ (string) $cv ] = (string) $cl;
				}
			}
			if ( $choices ) {
				$clean['choices'] = $choices;
			}
		}
		if ( ! empty( $entry['repeat_row'] ) ) {
			$clean['repeat_row'] = true;
		}
		$out[ $key ] = $clean;
	}

	// 默认累积合并：面板分选项卡，agent 可能逐卡观察后分批注册。
	// 传 replace=true 可整体重置。
	$replace = (bool) wpcom_ai_arg( $args, 'replace', false );
	$merged  = $replace ? $out : array_merge( WPCOM_AI_Catalog::observed_fields(), $out );
	if ( count( $merged ) > 1000 ) {
		wpcom_ai_fail( '累积 schema 超过 1000 项上限，请用 replace=true 重置', array( 'code' => 'bad_args' ) );
	}
	if ( strlen( (string) wp_json_encode( $merged ) ) > 524288 ) {
		wpcom_ai_fail( 'schema 体积超过 512KB 上限', array( 'code' => 'bad_args' ) );
	}

	$ttl = HOUR_IN_SECONDS;
	update_option(
		WPCOM_AI_Catalog::observed_key(),
		array(
			'time'   => time(),
			'fields' => $merged,
		),
		false
	);

	wpcom_ai_ok(
		array(
			'registered'  => count( $out ),
			'total'       => count( $merged ),
			'mode'        => $replace ? 'replace' : 'merge',
			'expires_in'  => $ttl,
			'source'      => 'browser-observed',
			'note'        => '字段定义按用户和主题保存，有效期 1 小时。',
			'next_step'   => '使用 get-theme-options 读取当前值，再通过 plan-theme-option-change 和 update-theme-options 预览并写入。',
		)
	);
}

/**
 * get_theme_options — 主题设置当前值（脱敏）。args: keys=[...]
 */
function wpcom_ai_tool_theme_options( $args ) {
	wpcom_ai_require_framework();
	wpcom_ai_require( 'manage_options' );

	$panel  = wpcom_ai_panel();
	$values = $panel->get_theme_options();
	$values = is_array( $values ) ? $values : array();
	$values = WPCOM_AI_Sanitizer::clean_theme_options( $values );

	$only = wpcom_ai_arg( $args, 'keys', null );
	if ( is_array( $only ) && $only ) {
		$values = array_intersect_key( $values, array_flip( $only ) );
	}

	wpcom_ai_ok(
		array(
			'count'   => count( $values ),
			'options' => $values,
		)
	);
}

/**
 * get_post_settings — 文章设置当前值（只读）。args: post_id
 */
function wpcom_ai_tool_post_settings( $args ) {
	wpcom_ai_require_framework();
	$post_id = wpcom_ai_id( $args, 'post_id' );

	$post = wpcom_ai_require_post( $post_id );
	if ( metadata_exists( 'post', $post_id, '_page_modules' ) || metadata_exists( 'post', $post_id, 'wpcom_css' ) ) {
		wpcom_ai_require_visual_editor( $post_id );
	}

	wpcom_ai_ok(
		array(
			'post_id'     => $post_id,
			'post_type'   => $post->post_type,
			'post_title'  => $post->post_title,
			'post_status' => $post->post_status,
			'settings'    => wpcom_ai_settings_all( 'post', $post_id ),
			'note'        => '修改请用 update-settings（post_id + settings，键名即此处返回的键）。',
		)
	);
}

/**
 * get_term_settings — 分类设置当前值（只读）。args: term_id, taxonomy
 */
function wpcom_ai_tool_term_settings( $args ) {
	wpcom_ai_require_framework();
	$term_id = wpcom_ai_id( $args, 'term_id' );
	$tax     = (string) wpcom_ai_arg( $args, 'taxonomy', '' );

	$term = wpcom_ai_require_term( $term_id, $tax );

	wpcom_ai_ok(
		array(
			'term_id'  => $term_id,
			'taxonomy' => $term->taxonomy,
			'name'     => $term->name,
			'settings' => wpcom_ai_settings_all( 'term', $term_id ),
			'note'     => '修改请用 update-settings（term_id + taxonomy + settings，键名即此处返回的键）。',
		)
	);
}

/**
 * 模块缩略图的绝对地址。
 *
 * thumb 为相对路径时补成可直接访问的预览地址。
 *
 * @param string $thumb 原始 thumb。
 * @return string
 */
function wpcom_ai_module_thumb_url( $thumb ) {
	$thumb = (string) $thumb;
	if ( '' === $thumb ) {
		return '';
	}
	if ( preg_match( '#^(https?:)?//|^data:image/#i', $thumb ) ) {
		return $thumb;
	}
	return WPCOM_AI_Schema::preview_asset_url( $thumb );
}

/**
 * 把模块注册表条目整理成统一描述结构。
 *
 * @param string $type        模块 id。
 * @param array  $def         注册表条目（含 name/icon/thumb/options）。
 * @param bool   $with_schema 是否附字段定义与默认 settings。
 * @return array
 */
function wpcom_ai_module_descriptor( $type, $def, $with_schema = true ) {
	$options = isset( $def['options'] ) && is_array( $def['options'] ) ? $def['options'] : array();

	$item = array(
		'id'   => $type,
		'name' => isset( $def['name'] ) ? $def['name'] : '',
		'icon' => isset( $def['icon'] ) ? $def['icon'] : '',
		'thumb' => wpcom_ai_module_thumb_url( isset( $def['thumb'] ) ? $def['thumb'] : '' ),
		'thumb_path' => isset( $def['thumb'] ) ? $def['thumb'] : '',
		'field_count' => 0,
	);

	if ( ! $with_schema ) {
		$keys = WPCOM_AI_Schema::collect_field_keys( $options );
		$item['field_count'] = count( $keys );
		$item['fields']      = $keys;
		return $item;
	}

	$normalized = WPCOM_AI_Schema::normalize( $options, 'module' );

	$item['field_count'] = count( $normalized['fields'] );
	$item['tabs']        = $normalized['tabs'];
	$item['fields']      = $normalized['fields'];
	// 新增模块时的初始 settings（由字段默认值推导），可直接作为改动起点。
	$item['defaults']    = WPCOM_AI_Schema::defaults( $options );
	if ( $normalized['warnings'] ) {
		$item['warnings'] = $normalized['warnings'];
	}
	return $item;
}

/**
 * get_content_options — 字段候选项的真实数据（分类/页面/文章/附件/图标）。
 *
 * 模块字段里有很多「引用站内既有数据」的控件（分类下拉、页面选择、附件上传、
 * 图标库），它们的值不是自由文本，必须从站点真实数据里取 id/url。这个工具就是
 * 这些数据的统一出口；schema 里的 data_source 会指明某个字段该取哪种数据。
 *
 * args:
 *   kind      taxonomy | post | attachment | icon | page_module | all
 *   taxonomy  分类法 slug（kind=taxonomy）
 *   post_type 文章类型（kind=post，默认 post）
 *   search    关键字（taxonomy/post/page_module 按标题过滤；attachment 按文件名）
 *   ids       附件 ID 数组（kind=attachment 时精确取 URL）
 *   prefix    图标前缀（kind=icon，mti/fa/if/ri）
 *   limit     返回条数上限（默认 100，最大 500）
 *   format    map（默认，id => 名称）| list（[{value,label}]）
 */
function wpcom_ai_tool_content_options( $args ) {
	wpcom_ai_require_framework();

	$kind   = (string) wpcom_ai_arg( $args, 'kind', 'all' );
	$search = (string) wpcom_ai_arg( $args, 'search', '' );
	$limit  = (int) wpcom_ai_arg( $args, 'limit', 100 );
	$limit  = $limit > 0 ? min( $limit, 500 ) : 100;
	$format = (string) wpcom_ai_arg( $args, 'format', 'map' );

	wpcom_ai_require( 'edit_posts' );

	$buckets            = array();
	$attachment_detail = array();

	if ( in_array( $kind, array( 'all', 'taxonomy' ), true ) ) {
		$tax = (string) wpcom_ai_arg( $args, 'taxonomy', '' );
		$taxonomies = $tax ? array( $tax ) : get_taxonomies( array( 'public' => true ), 'names' );
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$tax_obj = get_taxonomy( $taxonomy );
			if ( ! $tax_obj || empty( $tax_obj->public ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => $limit,
					'search'     => $search,
					'orderby'    => 'name',
					'order'      => 'ASC',
				)
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			$items = array();
			foreach ( $terms as $term ) {
				$items[ $term->term_id ] = $term->name;
			}
			if ( $items ) {
				$buckets['taxonomy'][ $taxonomy ] = $items;
			}
		}
	}

	if ( in_array( $kind, array( 'all', 'post' ), true ) ) {
		$post_type = (string) wpcom_ai_arg( $args, 'post_type', 'post' );
		$types     = 'all' === $kind ? array( $post_type ) : array( $post_type );
		foreach ( $types as $type ) {
			// 只取公开 post_type，且只返回当前用户有权读取的状态。
			if ( ! post_type_exists( $type ) ) {
				continue;
			}
			$pto = get_post_type_object( $type );
			if ( ! $pto || empty( $pto->public ) ) {
				continue;
			}
			$statuses = array( 'publish' );
			if ( current_user_can( $pto->cap->edit_posts ) ) {
				$statuses[] = 'private';
				$statuses[] = 'draft';
			}
			$posts = get_posts(
				array(
					'post_type'        => $type,
					'post_status'      => $statuses,
					// 必须带 perm，否则私密/草稿不会按作者限制，会读到他人的内容。
					'perm'             => 'readable',
					'posts_per_page'   => $limit,
					's'                => $search,
					'orderby'          => 'date',
					'order'            => 'DESC',
					'suppress_filters' => false,
				)
			);
			$items = array();
			foreach ( $posts as $post ) {
				// 逐条兜底：不依赖查询层一定生效。
				if ( ! current_user_can( 'read_post', $post->ID ) ) {
					continue;
				}
				$items[ $post->ID ] = get_the_title( $post ) . ( 'publish' === $post->post_status ? '' : "（{$post->post_status}）" );
			}
			if ( $items ) {
				$buckets['post'][ $type ] = $items;
			}
		}
	}

	if ( in_array( $kind, array( 'all', 'page_module' ), true ) ) {
		$mods = get_posts(
			array(
				'post_type'        => 'page_module',
				'post_status'      => 'publish',
				'posts_per_page'   => $limit,
				's'                => $search,
				'suppress_filters' => false,
			)
		);
		$items = array();
		foreach ( $mods as $mod ) {
			$items[ $mod->ID ] = get_the_title( $mod );
		}
		if ( $items ) {
			$buckets['page_module'] = $items;
		}
	}

	if ( in_array( $kind, array( 'all', 'attachment' ), true ) ) {
		$ids          = wpcom_ai_arg( $args, 'ids', null );
		$src_filter   = (string) wpcom_ai_arg( $args, 'source', '' );
		$attachments  = array();
		$attachment_x = array();
		$meta_query   = array();
		if ( '' !== $src_filter && array_key_exists( $src_filter, WPCOM_AI_Media::sources() ) ) {
			$clause = array(
				'relation' => 'OR',
				array(
					'key'     => WPCOM_AI_Media::META_KEY,
					'value'   => $src_filter,
					'compare' => '=',
				),
			);
			if ( WPCOM_AI_Media::DEFAULT_SOURCE === $src_filter ) {
				$clause[] = array(
					'key'     => WPCOM_AI_Media::META_KEY,
					'compare' => 'NOT EXISTS',
				);
			}
			$meta_query[] = $clause;
		}
		if ( is_array( $ids ) && $ids ) {
			foreach ( array_slice( $ids, 0, $limit ) as $id ) {
				$id = (int) $id;
				$att = get_post( $id );
				if ( ! $att || 'attachment' !== $att->post_type ) {
					continue;
				}
				if ( 'private' === $att->post_status && ! current_user_can( 'read_post', $id ) ) {
					continue;
				}
				$url = wp_get_attachment_url( $id );
				if ( $url && ( '' === $src_filter || WPCOM_AI_Media::get_source( $id ) === $src_filter ) ) {
					$attachments[ $id ] = $url;
					$attachment_x[ $id ] = WPCOM_AI_Media::describe( $id );
				}
			}
		} else {
			$query_args = array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => $limit,
				's'              => $search,
				'orderby'        => 'date',
				'order'          => 'DESC',
			);
			if ( $meta_query ) {
				$query_args['meta_query'] = $meta_query;
			}
			$query = new WP_Query( $query_args );
			foreach ( $query->posts as $att ) {
				// 私密附件按文章读取权限过滤。
				if ( 'private' === $att->post_status && ! current_user_can( 'read_post', $att->ID ) ) {
					continue;
				}
				$url = wp_get_attachment_url( $att->ID );
				if ( $url ) {
					$attachments[ $att->ID ] = $url;
					$attachment_x[ $att->ID ] = WPCOM_AI_Media::describe( $att->ID );
				}
			}
		}
		if ( $attachments ) {
			$buckets['attachment'] = $attachments;
			$attachment_detail      = array_values( $attachment_x );
		}
	}

	if ( in_array( $kind, array( 'all', 'icon' ), true ) ) {
		$prefix = (string) wpcom_ai_arg( $args, 'prefix', '' );
		foreach ( wpcom_ai_icon_libraries() as $ns => $library ) {
			if ( $prefix && $prefix !== $ns ) {
				continue;
			}
			$names = $library['icons'];
			if ( '' !== $search ) {
				$names = array_values(
					array_filter(
						$names,
						function ( $n ) use ( $search ) {
							return false !== stripos( $n, $search );
						}
					)
				);
			}
			$total = count( $names );
			$names = array_slice( $names, 0, $limit );
			$buckets['icon'][ $ns ] = array(
				'name'    => $library['name'],
				'prefix'  => $ns,
				'usage'   => $ns . ':图标名',
				'total'   => $total,
				'icons'   => $names,
				'truncated' => $total > count( $names ),
			);
		}
	}

	if ( ! $buckets ) {
		wpcom_ai_ok(
			array(
				'kind'  => $kind,
				'count' => 0,
				'data'  => new stdClass(),
				'note'  => '没有匹配的数据；确认 kind / taxonomy / search 参数，或站点内暂无该类内容。',
			)
		);
	}

	$result = array(
		'kind' => $kind,
		'data' => $buckets,
	);
	if ( 'list' === $format ) {
		$result['data'] = wpcom_ai_options_to_list( $buckets );
	}
	if ( $attachment_detail ) {
		$result['attachment_detail'] = $attachment_detail;
	}
	$result['note'] = 'taxonomy/post/page_module 的键是 ID、值是名称；attachment 的键是附件 ID、值是图片 URL。写入模块 settings 时用这些键。attachment_detail 附来源（mcp/import/manual）与上传者；站内缺图时用 upload-attachment 上传。';
	wpcom_ai_ok( $result );
}

/**
 * {kind: {key: label}} → {kind: [{value, label}]}，便于直接挑选。
 *
 * @param array $buckets 原始数据。
 * @return array
 */
function wpcom_ai_options_to_list( $buckets ) {
	$out = array();
	foreach ( $buckets as $kind => $group ) {
		if ( 'page_module' === $kind ) {
			$list = array();
			foreach ( $group as $id => $title ) {
				$list[] = array( 'value' => (string) $id, 'label' => (string) $title );
			}
			$out[ $kind ] = $list;
			continue;
		}
		if ( 'attachment' === $kind ) {
			$list = array();
			foreach ( $group as $id => $url ) {
				$list[] = array( 'value' => (string) $id, 'label' => $url );
			}
			$out[ $kind ] = $list;
			continue;
		}
		foreach ( $group as $sub => $items ) {
			if ( ! is_array( $items ) ) {
				continue;
			}
			// icon 桶结构不同，单独透传。
			if ( 'icon' === $kind ) {
				$out[ $kind ][ $sub ] = $items;
				continue;
			}
			$list = array();
			foreach ( $items as $value => $label ) {
				$list[] = array( 'value' => (string) $value, 'label' => (string) $label );
			}
			$out[ $kind ][ $sub ] = $list;
		}
	}
	return $out;
}

/**
 * 主题图标库（按主题设置启用的库返回）。
 *
 * @return array ns => ['name'=>..., 'icons'=>[名称...]]
 */
function wpcom_ai_icon_libraries() {
	global $options;
	$out  = array();
	$tpl  = get_template_directory();

	if ( ! isset( $options['fontawesome'] ) || $options['fontawesome'] ) {
		$file = $tpl . '/fonts/icons.json';
		if ( file_exists( $file ) ) {
			$list = json_decode( (string) file_get_contents( $file ), true );
			if ( is_array( $list ) ) {
				$out['fa'] = array( 'name' => 'FontAwesome', 'icons' => wpcom_ai_icon_names( $list ) );
			}
		}
	}
	if ( ! empty( $options['iconfont'] ) ) {
		$list = json_decode( (string) get_option( 'wpcom_iconfont' ), true );
		if ( is_array( $list ) ) {
			$out['if'] = array( 'name' => 'Iconfont', 'icons' => wpcom_ai_icon_names( $list ) );
		}
	}
	if ( ! empty( $options['material_icons'] ) ) {
		$file = $tpl . '/fonts/material-icons.json';
		if ( file_exists( $file ) ) {
			$list = json_decode( (string) file_get_contents( $file ), true );
			if ( is_array( $list ) ) {
				$out['mti'] = array( 'name' => 'Material Icons', 'icons' => wpcom_ai_icon_names( $list ) );
			}
		}
	}
	if ( ! empty( $options['remixicon'] ) ) {
		$file = $tpl . '/fonts/remixicon.json';
		if ( file_exists( $file ) ) {
			$list = json_decode( (string) file_get_contents( $file ), true );
			if ( is_array( $list ) ) {
				$out['ri'] = array( 'name' => 'Remix Icon', 'icons' => wpcom_ai_icon_names( $list ) );
			}
		}
	}
	return $out;
}

/**
 * 图标 JSON 结构归一为纯名称数组。
 *
 * 兼容 ['icon-a','icon-b'] 与 [{name:'icon-a'}] 等形态。
 *
 * @param array $list 解码后的图标列表。
 * @return string[]
 */
function wpcom_ai_icon_names( $list ) {
	$names = array();
	foreach ( $list as $k => $v ) {
		if ( is_string( $v ) ) {
			$names[] = $v;
		} elseif ( is_array( $v ) ) {
			foreach ( array( 'name', 'id', 'class', 'icon' ) as $nk ) {
				if ( isset( $v[ $nk ] ) && is_string( $v[ $nk ] ) ) {
					$names[] = $v[ $nk ];
					break;
				}
			}
		} elseif ( is_string( $k ) && ! is_numeric( $k ) ) {
			$names[] = $k;
		}
	}
	return array_values( array_unique( $names ) );
}

/**
 * list_registered_modules — 可视化编辑器可用模块清单（模块目录）。
 *
 * args:
 *   type   只返回指定模块（此时默认带完整 schema）
 *   detail summary | schema（默认 summary）
 *
 * 模块来自运行时注册表 apply_filters('wpcom_modules')，父主题与子主题的模块都在内。
 */
function wpcom_ai_tool_list_modules( $args ) {
	wpcom_ai_require_framework();
	wpcom_ai_require( 'customize' );

	$registry = wpcom_ai_modules_registry();
	$only     = (string) wpcom_ai_arg( $args, 'type', '' );
	$detail   = (string) wpcom_ai_arg( $args, 'detail', '' );

	if ( '' !== $only ) {
		if ( ! wpcom_ai_module_registered( $only, $registry ) ) {
			wpcom_ai_fail(
				"模块类型 \"{$only}\" 未注册",
				array( 'code' => 'unknown_module', 'available' => array_keys( $registry ) )
			);
		}
		$type = 'my_module' === $only ? 'my-module' : $only;
		$def  = isset( $registry[ $type ] ) ? $registry[ $type ] : array();
		wpcom_ai_ok_meta( wpcom_ai_module_descriptor( $type, $def, true ) );
	}

	// 未指定 detail 时给 summary（列表太大，不适合每次都带全量字段）。
	$with_schema = in_array( $detail, array( 'schema', 'full' ), true );

	$out = array();
	foreach ( $registry as $id => $def ) {
		$out[] = wpcom_ai_module_descriptor( $id, $def, $with_schema );
	}

	$result = array(
		'count'   => count( $out ),
		'detail'  => $with_schema ? 'schema' : 'summary',
		'modules' => $out,
		'note'    => 'summary 只含 id/名称/图标/缩略图/字段名清单；需要字段说明、值格式、候选值、默认 settings 时，用 type 指定单个模块，或传 detail=schema。my-module（引用「我的模块」）为内建类型。',
	);
	if ( ! $with_schema ) {
		$result['next_step'] = '选定模块后调用 list-registered-modules {type:"<模块id>"}（等价 get-module-schema）取完整字段定义与默认 settings。';
	}
	wpcom_ai_ok_meta( $result );
}

/**
 * get_module_schema — 指定模块的字段定义。args: type
 */
function wpcom_ai_tool_module_schema( $args ) {
	wpcom_ai_require_framework();
	wpcom_ai_require( 'customize' );

	$type = (string) wpcom_ai_arg( $args, 'type', '' );
	if ( '' === $type ) {
		wpcom_ai_fail( '缺少参数 type', array( 'code' => 'bad_args' ) );
	}

	$registry = wpcom_ai_modules_registry();
	if ( ! wpcom_ai_module_registered( $type, $registry ) ) {
		wpcom_ai_fail(
			"模块类型 \"{$type}\" 未注册",
			array( 'code' => 'unknown_module', 'available' => array_keys( $registry ) )
		);
	}

	$options = wpcom_ai_module_options( $type, $registry );
	if ( null === $options ) {
		wpcom_ai_ok(
			array(
				'type'      => $type,
				'available' => false,
				'reason'    => '该模块无可配置字段（纯容器或内建模块）',
			)
		);
	}

	$def = isset( $registry[ $type ] ) ? $registry[ $type ] : array();

	// 模块字段定义是元数据，走 meta 通道。
	$result                = wpcom_ai_module_descriptor( $type, $def, true );
	$result['available']   = true;
	// writable_settings_keys：写入 update-page-modules 时允许出现的 settings 键
	// （字段键 + 存储别名 + 内建键），避免 AI 猜键名被拒。
	$result['writable_settings_keys'] = array_values(
		array_unique(
			array_merge(
				WPCOM_AI_Schema::collect_field_keys( $options ),
				array( 'modules-id', 'parent-id', 'modules', 'grids', 'tabs', 'mid', 'animate' )
			)
		)
	);
	unset( $result['warnings'] );

	wpcom_ai_ok_meta( $result );
}

/**
 * get_page_modules — 页面模块树。args: post_id, full=false
 */
function wpcom_ai_tool_page_modules( $args ) {
	wpcom_ai_require_framework();

	$post_id = wpcom_ai_id( $args, 'post_id' );
	$post    = wpcom_ai_require_visual_editor( $post_id );
	$full    = (bool) wpcom_ai_arg( $args, 'full', false );

	$modules = get_post_meta( $post_id, '_page_modules', true );
	if ( ! is_array( $modules ) ) {
		$modules = array();
	}
	if ( isset( $modules['type'] ) ) {
		$modules = array( $modules );
	}

	$registry = wpcom_ai_modules_registry();
	$summary  = array();
	$unknown  = array();

	$walk = function ( $nodes, $depth ) use ( &$walk, &$summary, &$unknown, $registry, $full ) {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || ! isset( $node['type'] ) ) {
				continue;
			}
			$type = $node['type'];
			if ( ! wpcom_ai_module_registered( $type, $registry ) ) {
				$unknown[] = $type;
			}
			$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
			$name     = '';
			if ( isset( $registry[ $type ]['name'] ) ) {
				$name = $registry[ $type ]['name'];
			}
			$entry = array(
				'id'     => isset( $node['id'] ) ? $node['id'] : '',
				'type'   => $type,
				'module' => $name,
				'depth'  => $depth,
				'title'  => isset( $settings['title'] ) && is_string( $settings['title'] ) ? $settings['title'] : '',
			);
			if ( $full ) {
				$entry['settings'] = WPCOM_AI_Sanitizer::clean( $settings );
			}
			$summary[] = $entry;

			foreach ( array( 'modules', 'grids', 'tabs' ) as $ck ) {
				if ( isset( $settings[ $ck ] ) && is_array( $settings[ $ck ] ) ) {
					if ( 'modules' === $ck ) {
						$walk( $settings[ $ck ], $depth + 1 );
					} else {
						foreach ( $settings[ $ck ] as $sub ) {
							if ( is_array( $sub ) ) {
								$walk( $sub, $depth + 1 );
							}
						}
					}
				}
			}
		}
	};
	$walk( $modules, 0 );

	// 摘要可截断，raw 保持完整。
	$result = array(
		'post_id'      => $post_id,
		'post_title'   => WPCOM_AI_Sanitizer::clean( $post->post_title ),
		'is_home'      => 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post_id,
		'module_count' => count( $summary ),
		'modules'      => WPCOM_AI_Sanitizer::clean( $summary ),
		'has_page_css' => (bool) get_post_meta( $post_id, 'wpcom_css', true ),
		// revision：DB 原始值的指纹。写回时以 base_revision 携带，做并发保护，
		// 避免「读-改-写」之间页面被他人改动而整体覆盖（丢失更新）。
		'revision'     => wpcom_ai_page_revision( $post_id ),
	);
	if ( $unknown ) {
		$result['unknown_types'] = WPCOM_AI_Sanitizer::clean( array_values( array_unique( $unknown ) ) );
	}

	if ( $full ) {
		// raw 用于读取后修改并整树写回，保持原始结构。
		$result['raw'] = $modules;
	}

	// 保真通道：raw 需原样写回，不整体过 clean()。
	wpcom_ai_ok_faithful( $result );
}

/**
 * export_theme_snapshot — 主题配置快照（设置值/菜单/边栏/首页）。
 */
function wpcom_ai_tool_snapshot( $args ) {
	wpcom_ai_require_framework();
	wpcom_ai_require( 'manage_options' );

	$panel  = wpcom_ai_panel();
	$values = $panel->get_theme_options();
	$values = is_array( $values ) ? WPCOM_AI_Sanitizer::clean_theme_options( $values ) : array();

	$menus = array();
	foreach ( get_nav_menu_locations() as $loc => $menu_id ) {
		$menu        = wp_get_nav_menu_object( $menu_id );
		$menus[ $loc ] = $menu ? array( 'name' => $menu->name, 'items' => (int) $menu->count ) : null;
	}

	$sidebars = array();
	foreach ( wp_get_sidebars_widgets() as $sid => $widgets ) {
		if ( is_array( $widgets ) ) {
			$sidebars[ $sid ] = count( $widgets );
		}
	}

	wpcom_ai_ok(
		array(
			'generated_at' => current_time( 'mysql' ),
			'theme'        => wp_get_theme()->get_stylesheet(),
			'options'      => $values,
			'menus'        => $menus,
			'sidebars'     => $sidebars,
			'front_page'   => array(
				'show_on_front' => get_option( 'show_on_front' ),
				'page_on_front' => (int) get_option( 'page_on_front' ),
			),
		)
	);
}

/**
 * list_backups — 备份列表。
 */
function wpcom_ai_tool_list_backups( $args ) {
	wpcom_ai_require( 'manage_options' );
	wpcom_ai_ok( array( 'backups' => wpcom_ai_all_backups() ) );
}

/**
 * list_audit_log — 写入审计日志。args: limit=50, tool, post_id
 */
function wpcom_ai_tool_list_audit( $args ) {
	wpcom_ai_require( 'manage_options' );
	global $wpdb;

	$limit = (int) wpcom_ai_arg( $args, 'limit', 50 );
	$limit = $limit > 0 ? min( $limit, 200 ) : 50;
	$tool  = (string) wpcom_ai_arg( $args, 'tool', '' );
	$pid   = (int) wpcom_ai_arg( $args, 'post_id', 0 );

	wpcom_ai_audit_install();
	$table = wpcom_ai_audit_table();

	$where  = 'WHERE 1=1';
	$params = array();
	if ( '' !== $tool ) {
		$where   .= ' AND tool = %s';
		$params[] = $tool;
	}
	if ( $pid > 0 ) {
		$where   .= ' AND post_id = %d';
		$params[] = $pid;
	}
	$params[] = $limit;

	$sql  = "SELECT id,time,uid,tool,action,post_id,target,payload_hash,backup_id,result,detail,ip FROM {$table} {$where} ORDER BY id DESC LIMIT %d";
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );

	$out = array();
	foreach ( (array) $rows as $r ) {
		$user = get_userdata( (int) $r->uid );
		$out[] = array(
			'id'           => (int) $r->id,
			'time'         => $r->time,
			'user'         => $user ? $user->user_login : (string) $r->uid,
			'tool'         => $r->tool,
			'action'       => $r->action,
			'post_id'      => (int) $r->post_id,
			'target'       => $r->target,
			'payload_hash' => $r->payload_hash,
			'backup_id'    => $r->backup_id,
			'result'       => $r->result,
			'detail'       => $r->detail ? json_decode( $r->detail, true ) : null,
			'ip'           => $r->ip,
		);
	}

	wpcom_ai_ok(
		array(
			'count' => count( $out ),
			'audit' => $out,
			'note'  => '每次正式写入与回滚都会记录。payload_hash 是写入内容的 sha256，可与 dry-run diff 核对。',
		)
	);
}

// ══════════════════════════════════════════════════════════════════
//  计划 / 写入工具
// ══════════════════════════════════════════════════════════════════

/** 直接 echo 到前台的代码类字段（写入前必须做内容安全校验）。 */
function wpcom_ai_is_raw_code_field( $key ) {
	return (bool) preg_match( '/(^|[_-])(head[_-]?code|footer[_-]?code|body[_-]?code|tracking[_-]?code|verify[_-]?code|head[_-]?js|footer[_-]?js|custom[_-]?js|ads?[_-]?code)$/i', (string) $key );
}

/**
 * 代码类设置项的内容安全校验（防注入到全站页面的 XSS）。
 *
 * 允许：统计脚本、站长验证 meta、结构化数据等正常用法。
 * 拒绝：清单外的外部域名、窃取 cookie 的模式、外部 iframe。
 *
 * @param string $key   设置键。
 * @param mixed  $value 值。
 * @return string[] 错误列表（空=通过）。
 */
function wpcom_ai_validate_raw_code( $key, $value ) {
	if ( ! wpcom_ai_is_raw_code_field( $key ) ) {
		return array();
	}
	if ( is_array( $value ) ) {
		return array( "{$key} 需要字符串，收到数组" );
	}
	$code = (string) $value;
	if ( '' === trim( $code ) ) {
		return array(); // 清空代码字段无风险
	}
	$scan = html_entity_decode( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$scan = preg_replace( '#https:/(?!/)#i', 'https://', $scan );
	$scan = preg_replace( '#http:/(?!/)#i', 'http://', $scan );

	$errors = array();

	// 可执行内容写入要求 unfiltered_html。
	if ( ! current_user_can( 'unfiltered_html' ) ) {
		$errors[] = "{$key} 会被原样输出到全站页面，写入需要 unfiltered_html 能力（当前用户不具备）。请在后台主题设置中手动填写。";
	}

	// 数据窃取 / 混淆执行模式检查。
	$dangerous = array(
		'/document\s*(\.|\[\s*[\'"])cookie/i'        => '读取 document.cookie',
		'/localStorage|sessionStorage/i'             => '读取浏览器存储',
		'/new\s+Function\s*\(|\beval\s*\(/i'         => '动态执行代码',
		'/<iframe[^>]+src\s*=\s*["\']?(https?:)?\/\//i' => '嵌入外部 iframe',
		'/\batob\s*\(|fromCharCode/i'                => '编码混淆执行',
	);
	foreach ( $dangerous as $pattern => $why ) {
		if ( preg_match( $pattern, $scan ) ) {
			$errors[] = "{$key} 含高风险内容（{$why}），为避免全站 XSS 已拒绝。如确需，请在后台主题设置中手动填写。";
		}
	}

	// 外传域名检查，覆盖 http(s):// 与协议相对 //host 两种写法。
	if ( preg_match_all( '#(?:https?:)?//([^/"\'\s<>\\\\]+)#i', $scan, $m ) ) {
		$allowed = apply_filters(
			'wpcom_ai_allowed_code_hosts',
			array(
				'www.googletagmanager.com', 'www.google-analytics.com', 'google-analytics.com',
				'hm.baidu.com', 'zz.bdstatic.com', 'push.zhanzhang.baidu.com', 'hmcdn.baidu.com',
				'static.cloudflareinsights.com', 'clarity.ms', 'www.clarity.ms',
			)
		);
		// 白名单只放具体统计/验证域名，不放通用 JS CDN（可投递任意代码）。
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		foreach ( array_unique( $m[1] ) as $h ) {
			$h = strtolower( $h );
			if ( '' === $host || $h === $host || in_array( $h, $allowed, true ) ) {
				continue;
			}
			$errors[] = "{$key} 引用了未在允许清单内的外部域名（{$h}）。如需放行，请用过滤器 wpcom_ai_allowed_code_hosts 添加。";
		}
	}

	return array_values( array_unique( $errors ) );
}

/**
 * 标注变更中使用 register-option-schema 校验的键。
 *
 * @param array $changes 变更键值。
 * @return array|null 无注册来源时返回 null。
 */
function wpcom_ai_schema_provenance( $changes ) {
	$observed = WPCOM_AI_Catalog::observed_fields();
	if ( ! $observed || ! is_array( $changes ) ) {
		return null;
	}
	$keys = array_keys( array_intersect_key( $changes, $observed ) );
	if ( ! $keys ) {
		return null;
	}
	return array(
		'schema_source' => 'browser-observed',
		'observed_keys' => array_slice( $keys, 0, 50 ),
		'schema_note'   => '这些键的字段定义由 register-option-schema 注册，请在确认 diff 时核对键名与值格式。',
	);
}

/**
 * 用目录校验一组主题设置变更。返回 [diff, validation_errors]。
 */
function wpcom_ai_validate_changes( $changes, $current ) {
	$fields     = WPCOM_AI_Catalog::merged_fields( 'theme' );
	$fields     = is_array( $fields ) ? $fields : array();
	$validation = array();
	$diff       = array();

	foreach ( $changes as $key => $value ) {
		if ( ! isset( $fields[ $key ] ) ) {
			// 目录里没有：给出相近候选。
			$candidates = array_slice(
				array_filter(
					array_keys( $fields ),
					function ( $k ) use ( $key ) {
						similar_text( strtolower( $k ), strtolower( $key ), $p );
						return $p > 60 || false !== strpos( strtolower( $k ), strtolower( $key ) );
					}
				),
				0, 5
			);
			$validation[ $key ] = array( "设置项 \"{$key}\" 不在字段目录中" . ( $candidates ? '，相近候选: ' . implode( ', ', $candidates ) : '' ) );
			continue;
		}
		$entry = $fields[ $key ];
		$errs  = WPCOM_AI_Catalog::validate_value( $entry, $value );
		// 代码类字段会原样输出到页面，需额外做内容安全检查。
		$code_errs = wpcom_ai_validate_raw_code( $key, $value );
		if ( $code_errs ) {
			$errs = array_merge( (array) $errs, $code_errs );
		}
		if ( $errs ) {
			$validation[ $key ] = $errs;
		}
		$old = array_key_exists( $key, $current ) ? $current[ $key ] : null;
		$diff[] = array(
			'field' => $key,
			'title' => $entry['title'],
			'tab'   => isset( $entry['tab'] ) ? $entry['tab'] : '',
			'desc'  => isset( $entry['desc'] ) ? $entry['desc'] : '',
			'old'   => WPCOM_AI_Sanitizer::clean( $old, 1 ),
			'new'   => WPCOM_AI_Sanitizer::clean( $value, 1 ),
			'kind'  => array_key_exists( $key, $current ) ? 'change' : 'add',
		);
	}

	// 重复器平行数组长度一致性。
	$repeat_errs = WPCOM_AI_Catalog::validate_repeat_groups( array_replace( $current, $changes ) );
	if ( $repeat_errs ) {
		$validation['__repeat__'] = $repeat_errs;
	}

	return array( $diff, $validation );
}

/**
 * plan_theme_option_change — 生成变更计划（diff + 校验），不写入。
 * args: changes={key:value}
 */
function wpcom_ai_tool_plan_option_change( $args ) {
	wpcom_ai_require_framework();
	wpcom_ai_require( 'manage_options' );

	$changes = wpcom_ai_arg( $args, 'changes', null );
	if ( ! is_array( $changes ) || empty( $changes ) ) {
		wpcom_ai_fail( '缺少 changes（{key: value} 映射）', array( 'code' => 'bad_args' ) );
	}

	$panel   = wpcom_ai_panel();
	$current = $panel->get_theme_options();
	$current = is_array( $current ) ? $current : array();

	list( $diff, $validation ) = wpcom_ai_validate_changes( $changes, $current );

	$result = array(
		'dry_run'      => true,
		'change_count' => count( $diff ),
		'diff'         => $diff,
		'validation'   => $validation,
		'valid'        => empty( $validation ),
		'next_step'    => empty( $validation )
			? '向用户展示 diff（含设置说明），确认后调用 update_theme_options（先 dry_run=true，再 confirmed=true）。'
			: '校验未通过，请先修正值或键名，不要写入。',
	);
	$prov = wpcom_ai_schema_provenance( $changes );
	if ( $prov ) {
		$result = array_merge( $result, $prov );
	}
	wpcom_ai_ok( $result );
}

/**
 * update_theme_options — 写入主题设置（按键合并）。
 * args: changes, dry_run=true, confirmed=false
 */
function wpcom_ai_tool_update_options( $args ) {
	wpcom_ai_require_framework();
	wpcom_ai_require( 'manage_options' );

	$changes = wpcom_ai_arg( $args, 'changes', null );
	if ( ! is_array( $changes ) || empty( $changes ) ) {
		wpcom_ai_fail( '缺少 changes（{key: value} 映射）', array( 'code' => 'bad_args' ) );
	}
	$dry_run   = (bool) wpcom_ai_arg( $args, 'dry_run', true );
	$confirmed = (bool) wpcom_ai_arg( $args, 'confirmed', false );

	$panel   = wpcom_ai_panel();
	$current = $panel->get_theme_options();
	$current = is_array( $current ) ? $current : array();
	$current_revision = sha1( (string) wp_json_encode( $current ) );
	$base_revision    = (string) wpcom_ai_arg( $args, 'base_revision', '' );
	if ( ! $dry_run && '' === $base_revision ) {
		wpcom_ai_fail( '正式写入需要 base_revision，请先 dry_run 获取当前设置版本', array( 'code' => 'revision_required', 'current_revision' => $current_revision ) );
	}
	if ( ! $dry_run && $current_revision !== $base_revision ) {
		wpcom_ai_fail( '主题设置已被他人修改，请重新 dry_run', array( 'code' => 'revision_mismatch', 'current_revision' => $current_revision ) );
	}

	list( $diff, $validation ) = wpcom_ai_validate_changes( $changes, $current );
	if ( $validation ) {
		wpcom_ai_fail( '校验未通过，已阻止写入', array( 'code' => 'validation_failed', 'validation' => $validation ) );
	}

	if ( $dry_run ) {
		$result = array(
			'dry_run'      => true,
			'change_count' => count( $diff ),
			'diff'         => $diff,
			'base_revision' => $current_revision,
			'plan_token'   => wpcom_ai_plan_issue( 'update-theme-options', $panel->options_key(), $changes ),
			'message'      => 'dry-run 未写入。把 diff 展示给用户确认后，带同一 plan_token、dry_run=false、confirmed=true 重新调用。',
		);
		$prov = wpcom_ai_schema_provenance( $changes );
		if ( $prov ) {
			$result = array_merge( $result, $prov );
		}
		wpcom_ai_ok( $result );
	}
	if ( ! $confirmed ) {
		wpcom_ai_fail( '正式写入需要 confirmed=true（须已向用户展示 diff 并取得同意）', array( 'code' => 'not_confirmed' ) );
	}
	// 确认绑定：写入内容必须与已展示并确认的 diff 一致。
	wpcom_ai_plan_verify( 'update-theme-options', $panel->options_key(), $changes, wpcom_ai_arg( $args, 'plan_token', '' ) );

	// 备份原始 option 值（保真）。
	$option_key = $panel->options_key();
	$backup_id  = wpcom_ai_make_backup(
		'theme_options',
		get_option( $option_key ),
		array(
			'keys'       => array_keys( $changes ),
			// 多语言站点 options_key 随语言变化，必须记录，回滚才能写回正确的语言。
			'option_key' => $option_key,
			'lang'       => function_exists( 'pll_current_language' ) ? pll_current_language()
				: ( function_exists( 'icl_get_current_language' ) ? icl_get_current_language() : '' ),
		)
	);

	// 按键合并写入。
	if ( ! $panel->set_theme_options( $changes ) ) {
		wpcom_ai_fail( '写入失败，数据未改动', array( 'code' => 'write_failed', 'backup_id' => $backup_id ) );
	}

	// 触发保存后动作。
	$updated = $panel->get_theme_options();
	do_action( 'wpcom_options_updated', $updated, $current );
	if ( ! wp_next_scheduled( 'wpcom_themer_updated_check' ) ) {
		wp_schedule_single_event( time() + 10, 'wpcom_themer_updated_check' );
	}

	wpcom_ai_audit_log(
		array(
			'tool'         => 'update-theme-options',
			'target'       => $option_key,
			'payload_hash' => wpcom_ai_payload_hash( $changes ),
			'backup_id'    => $backup_id,
			'result'       => 'ok',
			'detail'       => array(
				'keys'          => array_keys( $changes ),
				'schema_source' => wpcom_ai_schema_provenance( $changes ) ? 'browser-observed' : 'runtime',
			),
		)
	);

	wpcom_ai_ok(
		array(
			'dry_run'      => false,
			'written'      => true,
			'change_count' => count( $diff ),
			'diff'         => $diff,
			'backup_id'    => $backup_id,
			'restore_hint' => "回滚：restore-backup（backup_id={$backup_id}，先 dry_run=true，再带 plan_token、dry_run=false、confirmed=true）",
			'follow_up'    => '若站点开启了静态缓存，请提醒用户到后台清理缓存后再验证前台。',
		)
	);
}

/**
 * 建立模块字段映射。
 *
 * @param array $fields 规范化字段。
 * @param array $map    字段映射。
 */
function wpcom_ai_module_field_map( $fields, &$map ) {
	foreach ( $fields as $field ) {
		$map[ $field['key'] ] = $field;
		if ( ! empty( $field['children'] ) ) {
			wpcom_ai_module_field_map( $field['children'], $map );
		}
	}
}

/**
 * 校验模块设置值。
 *
 * @param array  $options 模块字段定义。
 * @param array  $settings 模块设置。
 * @param string $path     错误路径。
 * @return string[] 错误列表。
 */
function wpcom_ai_validate_module_values( $options, $settings, $path ) {
	$normalized = WPCOM_AI_Schema::normalize( $options, 'module' );
	$map        = array();
	wpcom_ai_module_field_map( $normalized['fields'], $map );
	$errors = array();

	foreach ( $settings as $key => $value ) {
		$base = preg_replace( '/_mobile$/', '', (string) $key );
		$field = isset( $map[ $key ] ) ? $map[ $key ] : ( isset( $map[ $base ] ) ? $map[ $base ] : null );
		if ( ! $field || null === $value ) {
			continue;
		}
		$shape = $field['value_shape'];
		$where = "{$path}.{$key}";
		if ( 'array' === $shape && ! is_array( $value ) ) {
			$errors[] = "{$where} 需要数组";
			continue;
		}
		if ( 'array(attachment_id)' === $shape ) {
			if ( ! is_array( $value ) ) {
				$errors[] = "{$where} 需要附件 ID 数组";
			} elseif ( array_filter( $value, function ( $id ) { return '' !== $id && ! is_numeric( $id ); } ) ) {
				$errors[] = "{$where} 含非法附件 ID";
			}
			continue;
		}
		if ( 'scalar(attachment_id)' === $shape && ( is_array( $value ) || ( '' !== $value && ! is_numeric( $value ) ) ) ) {
			$errors[] = "{$where} 需要附件 ID";
			continue;
		}
		if ( 'json_string' === $shape && ( ! is_string( $value ) || ( '' !== $value && null === json_decode( $value, true ) ) ) ) {
			$errors[] = "{$where} 需要合法 JSON 字符串";
			continue;
		}
		if ( 'html_string' === $shape ) {
			if ( ! is_string( $value ) ) {
				$errors[] = "{$where} 需要 HTML 字符串";
			} elseif ( ! current_user_can( 'unfiltered_html' ) && wp_kses_post( $value ) !== $value ) {
				$errors[] = "{$where} 含当前用户无权写入的 HTML";
			}
			continue;
		}
		if ( ! in_array( $shape, array( 'array', 'string|array(按 extra.use)' ), true ) && is_array( $value ) ) {
			$errors[] = "{$where} 需要标量值";
			continue;
		}
		if ( ! empty( $field['children'] ) ) {
			if ( 'repeat' === $field['type'] ) {
				foreach ( (array) $value as $index => $row ) {
					if ( ! is_array( $row ) ) {
						$errors[] = "{$where}[{$index}] 需要对象";
					}
				}
			}
			continue;
		}
		if ( ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
			$allowed = array_map( 'strval', wp_list_pluck( $field['options'], 'value' ) );
			foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
				if ( '' !== $item && ! in_array( (string) $item, $allowed, true ) ) {
					$errors[] = "{$where} 的值不在候选范围";
				}
			}
		}
	}
	return $errors;
}

/**
 * update_page_modules — 整树替换页面模块。
 * args: post_id, modules, dry_run=true, confirmed=false
 */
function wpcom_ai_tool_update_page_modules( $args ) {
	wpcom_ai_require_framework();

	$post_id = wpcom_ai_id( $args, 'post_id' );
	wpcom_ai_require_visual_editor( $post_id );
	$modules      = wpcom_ai_arg( $args, 'modules', null );
	$dry_run      = (bool) wpcom_ai_arg( $args, 'dry_run', true );
	$confirmed    = (bool) wpcom_ai_arg( $args, 'confirmed', false );
	$base_revision = (string) wpcom_ai_arg( $args, 'base_revision', '' );

	if ( ! is_array( $modules ) ) {
		wpcom_ai_fail( 'modules 必须是数组（完整模块树）', array( 'code' => 'bad_args' ) );
	}

	// 规模上限：防止超深/超大结构造成栈溢出或内存耗尽。
	$size_errors = wpcom_ai_check_module_tree_size( $modules );
	if ( $size_errors ) {
		wpcom_ai_fail( '模块树超出规模上限', array( 'code' => 'bad_args', 'errors' => $size_errors ) );
	}

	// 整树替换的并发保护：正式写入必须带 base_revision。
	// 页面尚无 _page_modules（新建页/空页）时 revision 为空串，空 base 视为合法首次写入。
	$current_revision = wpcom_ai_page_revision( $post_id );
	if ( '' === $base_revision ) {
		if ( ! $dry_run && '' !== $current_revision ) {
			wpcom_ai_fail(
				'正式写入需要 base_revision：请先 get-page-modules(full=true) 取 raw 与 revision，在其上修改后带回。',
				array( 'code' => 'revision_required', 'current_revision' => $current_revision )
			);
		}
	} elseif ( $current_revision !== $base_revision ) {
		wpcom_ai_fail(
			'页面在读取后被修改过（revision 不匹配），请重新 get-page-modules 后再改。',
			array(
				'code'             => 'revision_mismatch',
				'current_revision' => $current_revision,
				'hint'             => '重新 get-page-modules 取 raw 与 revision，再重放你的改动。',
			)
		);
	}

	$registry = wpcom_ai_modules_registry();
	$errors   = array();
	$ids      = array();

	$validate = function ( $nodes, $path ) use ( &$validate, &$errors, &$ids, $registry ) {
		foreach ( $nodes as $i => $node ) {
			if ( ! is_array( $node ) || ! isset( $node['type'] ) || ! is_string( $node['type'] ) || '' === $node['type'] ) {
				$errors[] = "{$path}[{$i}] 缺少有效的 type";
				continue;
			}
			$type = $node['type'];
			$here = "{$path}[{$i}]({$type})";
			if ( ! wpcom_ai_module_registered( $type, $registry ) ) {
				$errors[] = "{$here} 类型未注册";
				continue;
			}
			if ( isset( $node['id'] ) && is_scalar( $node['id'] ) && '' !== (string) $node['id'] ) {
				if ( isset( $ids[ $node['id'] ] ) ) {
					$errors[] = "{$here} id \"{$node['id']}\" 重复";
				}
				$ids[ $node['id'] ] = true;
			} else {
				$errors[] = "{$here} 缺少有效 id";
			}

			if ( isset( $node['settings'] ) && ! is_array( $node['settings'] ) ) {
				$errors[] = "{$here}.settings 需要对象";
			}
			$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
			$options  = wpcom_ai_module_options( $type, $registry );
			if ( is_array( $options ) ) {
				// 字段键用 schema 统一收集：兼容「选项卡数组」与「字段数组」两种形态，
				// 并收录 n/oname 声明的存储别名。
				$allowed = WPCOM_AI_Schema::collect_field_keys( $options );
				$builtin = array( 'modules-id', 'parent-id', 'modules', 'grids', 'tabs', 'mid', 'animate' );
				foreach ( $settings as $sk => $sv ) {
					$base = preg_replace( '/_mobile$/', '', (string) $sk );
					if ( ! in_array( $sk, $allowed, true ) && ! in_array( $base, $allowed, true ) && ! in_array( $sk, $builtin, true ) ) {
						$errors[] = "{$here} 含未知字段 \"{$sk}\"";
					}
				}
				$errors = array_merge( $errors, wpcom_ai_validate_module_values( $options, $settings, $here . '.settings' ) );
			}

			foreach ( array( 'modules', 'grids', 'tabs' ) as $ck ) {
				if ( isset( $settings[ $ck ] ) && is_array( $settings[ $ck ] ) ) {
					if ( 'modules' === $ck ) {
						$validate( $settings[ $ck ], "{$here}.{$ck}" );
					} else {
						foreach ( $settings[ $ck ] as $j => $sub ) {
							if ( is_array( $sub ) ) {
								$validate( $sub, "{$here}.{$ck}[{$j}]" );
							}
						}
					}
				}
			}
		}
	};
	$validate( $modules, 'modules' );

	if ( $errors ) {
		wpcom_ai_fail( '模块校验未通过，已阻止写入', array( 'code' => 'validation_failed', 'errors' => array_slice( $errors, 0, 50 ) ) );
	}

	// 结构化 diff：让「向用户展示变更摘要」有实际内容可展示。
	$old_modules = get_post_meta( $post_id, '_page_modules', true );
	if ( ! is_array( $old_modules ) ) {
		$old_modules = array();
	}
	if ( isset( $old_modules['type'] ) ) {
		$old_modules = array( $old_modules );
	}
	$diff = wpcom_ai_modules_diff( $old_modules, $modules );

	if ( $dry_run ) {
		wpcom_ai_ok(
			array(
				'dry_run'      => true,
				'post_id'      => $post_id,
				'module_count' => count( $ids ),
				'diff'         => $diff,
				'base_revision' => $current_revision,
				'plan_token'   => wpcom_ai_plan_issue( 'update-page-modules', (string) $post_id, $modules ),
				'message'      => 'dry-run 校验通过，未写入。把 diff 展示给用户确认后，带同一 base_revision 与 plan_token、dry_run=false、confirmed=true 重新调用。',
			)
		);
	}
	if ( ! $confirmed ) {
		wpcom_ai_fail( '正式写入需要 confirmed=true', array( 'code' => 'not_confirmed' ) );
	}
	// 确认绑定：写入内容必须与已展示并确认的 diff 一致。
	wpcom_ai_plan_verify( 'update-page-modules', (string) $post_id, $modules, wpcom_ai_arg( $args, 'plan_token', '' ) );

	$backup_id = wpcom_ai_make_backup(
		'page_modules',
		wpcom_ai_raw_meta( 'post', $post_id, '_page_modules' ),
		array( 'post_id' => $post_id )
	);

	// 模块树以 JSON 字符串保存。
	$json    = wp_json_encode( $modules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	$payload = wp_slash( $json );
	$result  = update_post_meta( $post_id, '_page_modules', $payload );
	if ( false === $result && wpcom_ai_raw_meta( 'post', $post_id, '_page_modules' ) !== $json ) {
		wpcom_ai_fail( '页面模块写入失败，可使用备份回滚', array( 'code' => 'write_failed', 'backup_id' => $backup_id ) );
	}

	// 模块内容变了，静态缓存/模块缓存都需要重建。
	wpcom_ai_flush_page_caches( $post_id );

	wpcom_ai_audit_log(
		array(
			'tool'         => 'update-page-modules',
			'post_id'      => $post_id,
			'target'       => '_page_modules',
			'payload_hash' => wpcom_ai_payload_hash( $modules ),
			'backup_id'    => $backup_id,
			'result'       => 'ok',
			'detail'       => $diff['summary'],
		)
	);

	wpcom_ai_ok(
		array(
			'dry_run'      => false,
			'written'      => true,
			'post_id'      => $post_id,
			'module_count' => count( $ids ),
			'diff'         => $diff['summary'],
			'backup_id'    => $backup_id,
			'restore_hint' => "回滚：restore-backup（backup_id={$backup_id}，先 dry_run=true，再带 plan_token、dry_run=false、confirmed=true）",
			'follow_up'    => '请提醒用户清理站点缓存并到前台验证页面。',
		)
	);
}

/**
 * 页面 CSS 与模块操作统一要求 customize，已有目标另需 edit_post，无需 edit_css。
 * 保留脚本逃逸和历史浏览器执行向量防护，允许常规站外资源与 @import。
 *
 * @param string $css CSS 全文。
 * @return string[] 错误列表（空=通过）。
 */
function wpcom_ai_validate_css( $css ) {
	$errors = array();
	if ( strlen( $css ) > 200000 ) {
		$errors[] = 'CSS 超过 200KB 上限';
	}
	foreach ( array( 'expression(', 'javascript:', '</style', 'behavior:', '-moz-binding' ) as $bad ) {
		if ( false !== stripos( $css, $bad ) ) {
			$errors[] = "CSS 含禁止内容: {$bad}";
		}
	}
	return $errors;
}

/**
 * 模块树结构化 diff（按 id 对齐），供 dry-run 展示给用户确认。
 *
 * @param array $old 旧模块树。
 * @param array $new 新模块树。
 * @return array{added:array,removed:array,changed:array,summary:array}
 */
function wpcom_ai_modules_diff( $old, $new ) {
	$flatten = function ( $nodes, &$map, $depth = 0 ) use ( &$flatten ) {
		foreach ( (array) $nodes as $node ) {
			if ( ! is_array( $node ) || ! isset( $node['type'] ) ) {
				continue;
			}
			$id = isset( $node['id'] ) ? (string) $node['id'] : '';
			if ( '' === $id ) {
				continue;
			}
			$map[ $id ] = array(
				'type'     => $node['type'],
				'depth'    => $depth,
				'settings' => isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array(),
			);
			$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
			foreach ( array( 'modules', 'grids', 'tabs' ) as $ck ) {
				if ( ! isset( $settings[ $ck ] ) || ! is_array( $settings[ $ck ] ) ) {
					continue;
				}
				if ( 'modules' === $ck ) {
					$flatten( $settings[ $ck ], $map, $depth + 1 );
				} else {
					foreach ( $settings[ $ck ] as $sub ) {
						if ( is_array( $sub ) ) {
							$flatten( $sub, $map, $depth + 1 );
						}
					}
				}
			}
		}
	};

	$old_map = array();
	$new_map = array();
	$flatten( $old, $old_map );
	$flatten( $new, $new_map );

	$added = $removed = $changed = array();
	foreach ( $new_map as $id => $n ) {
		if ( ! isset( $old_map[ $id ] ) ) {
			$added[] = array( 'id' => $id, 'type' => $n['type'] );
			continue;
		}
		if ( $old_map[ $id ]['type'] !== $n['type'] ) {
			$changed[] = array( 'id' => $id, 'type_changed' => array( $old_map[ $id ]['type'], $n['type'] ) );
			continue;
		}
		$fields = WPCOM_AI_Sanitizer::diff( $old_map[ $id ]['settings'], $n['settings'] );
		if ( $fields ) {
			$changed[] = array(
				'id'     => $id,
				'type'   => $n['type'],
				'fields' => array_slice( $fields, 0, 30 ),
			);
		}
	}
	foreach ( $old_map as $id => $o ) {
		if ( ! isset( $new_map[ $id ] ) ) {
			$removed[] = array( 'id' => $id, 'type' => $o['type'] );
		}
	}

	return array(
		'added'   => array_slice( $added, 0, 50 ),
		'removed' => array_slice( $removed, 0, 50 ),
		'changed' => array_slice( $changed, 0, 50 ),
		'summary' => array(
			'added'   => count( $added ),
			'removed' => count( $removed ),
			'changed' => count( $changed ),
			'old_total' => count( $old_map ),
			'new_total' => count( $new_map ),
		),
	);
}

/**
 * 两段 CSS 的行级 diff。
 *
 * 只做「按行比较」的增删统计与前若干条示例，够用户/模型判断改动范围即可，
 * 不追求标准 diff 算法。
 *
 * @param string $old 旧 CSS。
 * @param string $new 新 CSS。
 * @return array
 */
function wpcom_ai_css_diff( $old, $new ) {
	$old_lines = array_filter( array_map( 'trim', preg_split( '/\R/', (string) $old ) ), 'strlen' );
	$new_lines = array_filter( array_map( 'trim', preg_split( '/\R/', (string) $new ) ), 'strlen' );

	$added   = array_values( array_diff( $new_lines, $old_lines ) );
	$removed = array_values( array_diff( $old_lines, $new_lines ) );

	return array(
		'added_lines'   => count( $added ),
		'removed_lines' => count( $removed ),
		'added_sample'   => array_slice( $added, 0, 20 ),
		'removed_sample' => array_slice( $removed, 0, 20 ),
	);
}

/**
 * 读取页面自定义 CSS 全文（保真）与 revision。
 *
 * 这是「读给 AI 改」的载荷，必须走 clean_faithful：clean() 会在 4000 字符处
 * 截断并追加 __truncated__ 标记，而 CSS 写入上限是 200KB，读改写即损坏样式表。
 */
function wpcom_ai_tool_get_page_css( $args ) {
	wpcom_ai_require_framework();

	$post_id = wpcom_ai_id( $args, 'post_id' );
	wpcom_ai_require_visual_editor( $post_id );

	$css = (string) get_post_meta( $post_id, 'wpcom_css', true );

	// 保真通道：css 是要原样写回的载荷，不能再被 clean() 截断。
	wpcom_ai_ok_faithful(
		array(
			'post_id'  => $post_id,
			'css'      => WPCOM_AI_Sanitizer::clean_faithful( $css ),
			'size'     => strlen( $css ),
			'revision' => wpcom_ai_css_revision( $post_id ),
		)
	);
}

/**
 * update_page_css — 写入页面自定义 CSS。
 * args: post_id, css, dry_run=true, confirmed=false
 */
function wpcom_ai_tool_update_page_css( $args ) {
	wpcom_ai_require_framework();

	$post_id = wpcom_ai_id( $args, 'post_id' );
	wpcom_ai_require_page_css( $post_id );
	$css           = (string) wpcom_ai_arg( $args, 'css', '' );
	$dry_run       = (bool) wpcom_ai_arg( $args, 'dry_run', true );
	$confirmed     = (bool) wpcom_ai_arg( $args, 'confirmed', false );
	$base_revision = (string) wpcom_ai_arg( $args, 'base_revision', '' );

	$problems = wpcom_ai_validate_css( $css );
	if ( $problems ) {
		wpcom_ai_fail( 'CSS 校验未通过', array( 'code' => 'validation_failed', 'errors' => $problems ) );
	}

	// 乐观并发：整体替换必须先读过当前内容，正式写入强制要求 base_revision。
	$current_revision = wpcom_ai_css_revision( $post_id );
	if ( '' === $base_revision ) {
		if ( ! $dry_run ) {
			wpcom_ai_fail(
				'正式写入需要 base_revision：请先 get-page-css 取全文与 revision，在其上修改后带回。',
				array( 'code' => 'revision_required', 'current_revision' => $current_revision )
			);
		}
	} elseif ( $current_revision !== $base_revision ) {
		wpcom_ai_fail(
			'页面 CSS 在读取后被修改过（revision 不匹配），请重新 get-page-css 后再改。',
			array( 'code' => 'revision_mismatch', 'current_revision' => $current_revision )
		);
	}

	$old  = (string) get_post_meta( $post_id, 'wpcom_css', true );
	$diff = wpcom_ai_css_diff( $old, $css );

	if ( $dry_run ) {
		wpcom_ai_ok(
			array(
				'dry_run'       => true,
				'post_id'       => $post_id,
				'old_size'      => strlen( $old ),
				'new_size'      => strlen( $css ),
				'diff'          => $diff,
				'base_revision' => $current_revision,
				'plan_token'    => wpcom_ai_plan_issue( 'update-page-css', (string) $post_id, $css ),
				'message'       => 'dry-run 未写入。把 diff 展示给用户确认后，带同一 base_revision 与 plan_token、dry_run=false、confirmed=true 重新调用。',
			)
		);
	}
	if ( ! $confirmed ) {
		wpcom_ai_fail( '正式写入需要 confirmed=true', array( 'code' => 'not_confirmed' ) );
	}
	wpcom_ai_plan_verify( 'update-page-css', (string) $post_id, $css, wpcom_ai_arg( $args, 'plan_token', '' ) );

	$backup_id = wpcom_ai_make_backup(
		'page_css',
		wpcom_ai_page_css_snapshot( $post_id ),
		array( 'post_id' => $post_id, 'css_snapshot' => true )
	);

	$result = update_post_meta( $post_id, 'wpcom_css', wp_slash( $css ) );
	if ( false === $result && wpcom_ai_read_page_css( $post_id ) !== $css ) {
		wpcom_ai_fail( '页面 CSS 写入失败，可使用备份回滚', array( 'code' => 'write_failed', 'backup_id' => $backup_id ) );
	}
	wpcom_ai_flush_page_caches( $post_id );

	wpcom_ai_audit_log(
		array(
			'tool'         => 'update-page-css',
			'post_id'      => $post_id,
			'target'       => 'wpcom_css',
			'payload_hash' => wpcom_ai_payload_hash( $css ),
			'backup_id'    => $backup_id,
			'result'       => 'ok',
			'detail'       => array( 'old_size' => strlen( $old ), 'new_size' => strlen( $css ) ),
		)
	);

	wpcom_ai_ok(
		array(
			'dry_run'   => false,
			'written'   => true,
			'post_id'   => $post_id,
			'backup_id' => $backup_id,
			'follow_up' => '请提醒用户清理站点静态 CSS 缓存并到前台验证。',
		)
	);
}

/**
 * 保存一组 meta 的数据库原值。
 *
 * @param string $type      post | term。
 * @param int    $object_id 对象 ID。
 * @param array  $keys      meta 键。
 * @return array
 */
function wpcom_ai_snapshot_meta( $type, $object_id, $keys ) {
	$out = array();
	foreach ( array_unique( $keys ) as $key ) {
		$values = wpcom_ai_raw_meta_values( $type, $object_id, $key );
		$out[ $key ] = array(
			'exists' => ! empty( $values ),
			'value'  => 1 === count( $values ) ? $values[0] : null,
		);
		if ( count( $values ) > 1 ) {
			$out[ $key ]['values'] = $values;
		}
	}
	return $out;
}

/**
 * 保存文章及其 MCP 相关数据。
 *
 * @param int   $post_id  文章 ID。
 * @param array $settings 创建时提交的设置。
 * @return array
 */
function wpcom_ai_post_snapshot( $post_id, $settings = array() ) {
	$post = get_post( $post_id );
	$keys = array_merge(
		array( '_page_modules', 'wpcom_css', '_wpcom_metas', '_wp_page_template', '_thumbnail_id' ),
		array_keys( (array) $settings )
	);
	$taxonomies = array();
	foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
		$ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
		$taxonomies[ $taxonomy ] = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
	}
	return array(
		'post_type'    => $post->post_type,
		'post_title'   => $post->post_title,
		'post_status'  => $post->post_status,
		'post_content' => (string) $post->post_content,
		'post_excerpt' => (string) $post->post_excerpt,
		'post_name'    => $post->post_name,
		'post_parent'  => (int) $post->post_parent,
		'post_author'  => (int) $post->post_author,
		'post_password' => $post->post_password,
		'comment_status' => $post->comment_status,
		'ping_status'  => $post->ping_status,
		'menu_order'   => (int) $post->menu_order,
		'meta'         => wpcom_ai_snapshot_meta( 'post', $post_id, $keys ),
		'taxonomies'   => $taxonomies,
	);
}

/**
 * 保存分类项及其 MCP 相关数据。
 *
 * @param WP_Term $term     分类项。
 * @param array   $settings 创建时提交的设置。
 * @return array
 */
function wpcom_ai_term_snapshot( $term, $settings = array() ) {
	$keys = array_merge( array( '_wpcom_metas' ), array_keys( (array) $settings ) );
	return array(
		'taxonomy'    => $term->taxonomy,
		'name'        => $term->name,
		'slug'        => $term->slug,
		'parent'      => (int) $term->parent,
		'description' => (string) $term->description,
		'meta'        => wpcom_ai_snapshot_meta( 'term', $term->term_id, $keys ),
	);
}

/**
 * 还原 meta 快照。
 *
 * @param string $type      post | term。
 * @param int    $object_id 对象 ID。
 * @param array  $snapshot  meta 快照。
 * @return string[] 错误列表。
 */
function wpcom_ai_restore_meta_snapshot( $type, $object_id, $snapshot ) {
	$errors = array();
	foreach ( (array) $snapshot as $key => $entry ) {
		$exists = is_array( $entry ) && ! empty( $entry['exists'] );
		$value  = is_array( $entry ) && array_key_exists( 'value', $entry ) ? $entry['value'] : $entry;
		if ( $exists && is_array( $entry ) && isset( $entry['values'] ) && is_array( $entry['values'] ) ) {
			$errors = array_merge( $errors, wpcom_ai_restore_raw_meta_values( $type, $object_id, $key, $entry['values'] ) );
			continue;
		}
		if ( $exists ) {
			$result = 'term' === $type
				? update_term_meta( $object_id, $key, wp_slash( $value ) )
				: update_post_meta( $object_id, $key, wp_slash( $value ) );
			if ( false === $result && (string) wpcom_ai_raw_meta( $type, $object_id, $key ) !== (string) $value ) {
				$errors[] = "字段 {$key} 恢复失败";
			}
		} elseif ( 'term' === $type ) {
			delete_term_meta( $object_id, $key );
		} else {
			delete_post_meta( $object_id, $key );
		}
	}
	wp_cache_delete( $object_id, $type . '_meta' );
	return $errors;
}

/**
 * 检查回滚目标权限。
 *
 * @param string $kind  备份类型。
 * @param array  $meta  备份元信息。
 * @param array  $value 备份内容。
 */
function wpcom_ai_restore_authorize( $kind, $meta, $value ) {
	switch ( $kind ) {
		case 'page_modules':
			wpcom_ai_require_visual_editor( isset( $meta['post_id'] ) ? (int) $meta['post_id'] : 0 );
			break;
		case 'page_css':
			wpcom_ai_require_page_css( isset( $meta['post_id'] ) ? (int) $meta['post_id'] : 0 );
			break;
		case 'created':
			$object_id = isset( $meta['object_id'] ) ? (int) $meta['object_id'] : 0;
			if ( 'post' === $meta['object_type'] ) {
				$obj = get_post( $object_id );
				if ( ! $obj || ! current_user_can( 'delete_post', $object_id ) ) {
					wpcom_ai_fail( "无权删除 {$object_id}", array( 'code' => 'forbidden' ) );
				}
			} else {
				wpcom_ai_require_term( $object_id, isset( $meta['taxonomy'] ) ? $meta['taxonomy'] : '', 'delete_term' );
			}
			break;
		case 'deleted':
			if ( 'post' === $meta['object_type'] ) {
				wpcom_ai_require_post_type( $value['post_type'], isset( $value['post_status'] ) ? $value['post_status'] : 'draft' );
				if ( isset( $value['meta'] ) ) {
					wpcom_ai_require_visual_settings( 0, $value['meta'] );
				}
				if ( isset( $meta['taxonomies'] ) ) {
					wpcom_ai_require_restore_taxonomies( (array) $meta['taxonomies'] );
				}
			} else {
				wpcom_ai_require_manage_terms( isset( $meta['taxonomy'] ) ? $meta['taxonomy'] : '' );
			}
			break;
		case 'attachment_source':
			wpcom_ai_require( 'manage_options' );
			wpcom_ai_require( 'upload_files' );
			foreach ( array_keys( (array) $value ) as $id ) {
				$attachment = wpcom_ai_require_post( (int) $id );
				wpcom_ai_require_meta_write( 'post', $attachment, WPCOM_AI_Media::META_KEY );
			}
			break;
		case 'settings':
			$object_id = isset( $meta['object_id'] ) ? (int) $meta['object_id'] : 0;
			if ( 'post' === $meta['object_type'] ) {
				wpcom_ai_require_post( $object_id );
				wpcom_ai_require_visual_settings( $object_id, $value );
				$meta_values = array();
				foreach ( (array) $value as $key => $old ) {
					if ( 0 === strpos( $key, 'm:' ) ) {
						$key = 'wpcom_' . substr( $key, 2 );
					} elseif ( 0 === strpos( $key, 'p:' ) ) {
						$key = substr( $key, 2 );
					}
					$meta_values[ $key ] = $old;
				}
				wpcom_ai_require_settings_meta( 'post', get_post( $object_id ), $meta_values );
				if ( isset( $meta['taxonomies'] ) ) {
					wpcom_ai_require_restore_taxonomies( (array) $meta['taxonomies'] );
				}
			} else {
				$term = wpcom_ai_require_term( $object_id, isset( $meta['taxonomy'] ) ? $meta['taxonomy'] : '' );
				wpcom_ai_require_settings_meta( 'term', $term, $value );
			}
			break;
	}
}

/**
 * 检查回滚分类挂载的权限。
 *
 * @param array $taxonomies 分类法与分类项 ID 快照。
 */
function wpcom_ai_require_restore_taxonomies( $taxonomies ) {
	foreach ( $taxonomies as $tax => $term_ids ) {
		if ( ! taxonomy_exists( $tax ) ) {
			continue;
		}
		$tax_obj = get_taxonomy( $tax );
		if ( ! current_user_can( $tax_obj->cap->assign_terms ) ) {
			wpcom_ai_fail( "挂载 {$tax} 需要 {$tax_obj->cap->assign_terms} 能力", array( 'code' => 'forbidden' ) );
		}
		foreach ( (array) $term_ids as $term_id ) {
			if ( get_term( (int) $term_id, $tax ) ) {
				wpcom_ai_require_term( (int) $term_id, $tax, 'assign_term' );
			}
		}
	}
}

/**
 * restore_backup — 从备份回滚。args: backup_id, confirmed=false
 */
function wpcom_ai_tool_restore_backup( $args ) {
	// 内容创建/删除类备份的回滚按对象类型单独校验能力，不要求管理员。
	$backup_id = (string) wpcom_ai_arg( $args, 'backup_id', '' );
	if ( '' === $backup_id ) {
		wpcom_ai_fail( '缺少 backup_id', array( 'code' => 'bad_args' ) );
	}
	$confirmed = (bool) wpcom_ai_arg( $args, 'confirmed', false );
	$dry_run   = (bool) wpcom_ai_arg( $args, 'dry_run', true );

	$entry = get_option( WPCOM_AI_BACKUP_PREFIX . $backup_id );
	if ( ! is_array( $entry ) || ! isset( $entry['kind'] ) || ! array_key_exists( 'value', $entry ) ) {
		wpcom_ai_fail( "备份 {$backup_id} 不存在", array( 'code' => 'not_found' ) );
	}
	if ( ! in_array( $entry['kind'], array( 'created', 'deleted', 'settings', 'page_modules', 'page_css', 'attachment_source' ), true ) ) {
		wpcom_ai_require( 'manage_options' );
	}
	if ( empty( $entry['uid'] ) || (int) $entry['uid'] !== get_current_user_id() ) {
		wpcom_ai_require( 'manage_options' );
	}

	$info = array(
		'id'      => $entry['id'],
		'kind'    => $entry['kind'],
		'time'    => isset( $entry['time'] ) ? $entry['time'] : '',
		'meta'    => isset( $entry['meta'] ) ? $entry['meta'] : array(),
		'existed' => ! empty( $entry['existed'] ),
	);
	$kind    = $entry['kind'];
	$value   = $entry['value'];
	$existed = ! empty( $entry['existed'] );
	$meta    = isset( $entry['meta'] ) ? $entry['meta'] : array();
	wpcom_ai_restore_authorize( $kind, $meta, $value );

	if ( $dry_run ) {
		wpcom_ai_ok(
			array(
				'dry_run'    => true,
				'backup'     => $info,
				'plan_token' => wpcom_ai_plan_issue( 'restore-backup', 'restore:' . $backup_id, array( 'backup_id' => $backup_id ) ),
				'message'    => 'dry-run 未回滚。确认备份信息后，带 plan_token、dry_run=false、confirmed=true 重新调用。',
			)
		);
	}
	if ( ! $confirmed ) {
		wpcom_ai_fail( '回滚需要 confirmed=true', array( 'code' => 'not_confirmed', 'backup' => $info ) );
	}
	wpcom_ai_plan_verify( 'restore-backup', 'restore:' . $backup_id, array( 'backup_id' => $backup_id ), wpcom_ai_arg( $args, 'plan_token', '' ) );

	switch ( $kind ) {
		case 'theme_options':
			wpcom_ai_require_framework();
			$panel = wpcom_ai_panel();
			// 按备份时记录的 option 回滚（多语言站点 option 名随语言变化）。
			$option_key = ! empty( $meta['option_key'] ) ? (string) $meta['option_key'] : $panel->options_key();
			// 回滚目标 option 名须过受保护清单。
			if ( WPCOM_AI_Sanitizer::is_forbidden_option( $option_key ) ) {
				wpcom_ai_fail( '备份记录的目标 option 受保护，拒绝回滚', array( 'code' => 'forbidden_option' ) );
			}
			// 回滚前先给当前状态建反向备份，使主题设置回滚同样可撤销。
			$before_restore = get_option( $option_key );
			$undo_id = wpcom_ai_make_backup(
				'theme_options',
				$before_restore,
				array( 'option_key' => $option_key, 'undo_of' => $backup_id )
			);
			if ( $existed ) {
				update_option( $option_key, $value );
			} else {
				// 写入前不存在 → 回滚即删除整个主题设置 option。
				delete_option( $option_key );
			}
			wp_cache_delete( $option_key, 'options' );
			do_action( 'wpcom_options_updated', $panel->get_theme_options(), $before_restore );
			if ( ! wp_next_scheduled( 'wpcom_themer_updated_check' ) ) {
				wp_schedule_single_event( time() + 10, 'wpcom_themer_updated_check' );
			}
			break;

		case 'page_modules':
			$post_id = isset( $meta['post_id'] ) ? (int) $meta['post_id'] : 0;
			if ( ! $post_id || ! get_post( $post_id ) ) {
				wpcom_ai_fail( '备份缺少有效 post_id，无法回滚', array( 'code' => 'bad_backup' ) );
			}
			wpcom_ai_require_visual_editor( $post_id );
			$undo_id = wpcom_ai_make_backup(
				'page_modules',
				wpcom_ai_raw_meta( 'post', $post_id, '_page_modules' ),
				array( 'post_id' => $post_id, 'undo_of' => $backup_id )
			);
			// $value 是 DB 原文（JSON 字符串，已 slashed），按原样落库。
			if ( $existed ) {
				update_post_meta( $post_id, '_page_modules', wp_slash( (string) $value ) );
			} else {
				delete_post_meta( $post_id, '_page_modules' );
			}
			wpcom_ai_flush_page_caches( $post_id );
			break;

		case 'page_css':
			$post_id = isset( $meta['post_id'] ) ? (int) $meta['post_id'] : 0;
			if ( ! $post_id || ! get_post( $post_id ) ) {
				wpcom_ai_fail( '备份缺少有效 post_id，无法回滚', array( 'code' => 'bad_backup' ) );
			}
			wpcom_ai_require_page_css( $post_id );
			$undo_id = wpcom_ai_make_backup(
				'page_css',
				wpcom_ai_page_css_snapshot( $post_id ),
				array( 'post_id' => $post_id, 'css_snapshot' => true, 'undo_of' => $backup_id )
			);
			if ( ! empty( $meta['css_snapshot'] ) ) {
				$errors = wpcom_ai_restore_page_css_snapshot( $post_id, $value );
				if ( $errors ) {
					wpcom_ai_fail( '页面 CSS 回滚失败，可使用反向备份恢复', array( 'code' => 'write_failed', 'errors' => $errors, 'undo_backup_id' => $undo_id ) );
				}
			} elseif ( $existed ) {
				// 兼容旧版独立 CSS 备份。
				update_post_meta( $post_id, 'wpcom_css', wp_slash( (string) $value ) );
			} else {
				update_post_meta( $post_id, 'wpcom_css', '' );
			}
			wpcom_ai_flush_page_caches( $post_id );
			break;

		case 'created':
			// create-content 的备份：回滚 = 删除刚创建的对象。
			$object_type = isset( $meta['object_type'] ) ? (string) $meta['object_type'] : '';
			$object_id   = isset( $meta['object_id'] ) ? (int) $meta['object_id'] : 0;
			if ( ! $object_id ) {
				wpcom_ai_fail( '备份缺少有效对象 ID，无法回滚', array( 'code' => 'bad_backup' ) );
			}
			if ( 'post' === $object_type ) {
				$obj = get_post( $object_id );
				if ( ! $obj ) {
					wpcom_ai_fail( "文章/页面 {$object_id} 已不存在", array( 'code' => 'not_found' ) );
				}
				$type_obj = get_post_type_object( $obj->post_type );
				if ( ! $type_obj || ! current_user_can( $type_obj->cap->delete_post, $object_id ) ) {
					wpcom_ai_fail( "无权删除 {$object_id}", array( 'code' => 'forbidden' ) );
				}
				$undo_id = wpcom_ai_make_backup(
					'deleted',
					wpcom_ai_post_snapshot( $object_id, isset( $value['settings'] ) ? $value['settings'] : array() ),
					array( 'object_type' => 'post', 'object_id' => $object_id, 'undo_of' => $backup_id )
				);
				if ( ! wp_delete_post( $object_id, true ) ) {
					wpcom_ai_fail( "删除 {$object_id} 失败", array( 'code' => 'delete_failed' ) );
				}
				wpcom_ai_flush_page_caches( $object_id );
				$restored_desc = "已删除文章/页面 {$object_id}。反向备份 {$undo_id} 可重建（新 ID）。";
			} elseif ( 'term' === $object_type ) {
				$taxonomy = isset( $meta['taxonomy'] ) ? (string) $meta['taxonomy'] : '';
				$term     = get_term( $object_id, $taxonomy );
				if ( ! $term || is_wp_error( $term ) ) {
					wpcom_ai_fail( "分类项 {$object_id} 已不存在", array( 'code' => 'not_found' ) );
				}
				if ( ! current_user_can( 'delete_term', $object_id ) ) {
					wpcom_ai_fail( "无权删除分类项 {$object_id}", array( 'code' => 'forbidden' ) );
				}
				$undo_id = wpcom_ai_make_backup(
					'deleted',
					wpcom_ai_term_snapshot( $term, isset( $value['settings'] ) ? $value['settings'] : array() ),
					array( 'object_type' => 'term', 'object_id' => $object_id, 'taxonomy' => $taxonomy, 'undo_of' => $backup_id )
				);
				$done = wp_delete_term( $object_id, $taxonomy );
				if ( is_wp_error( $done ) || false === $done ) {
					$msg = is_wp_error( $done ) ? $done->get_error_message() : '删除失败';
					wpcom_ai_fail( $msg, array( 'code' => 'delete_failed' ) );
				}
				$restored_desc = "已删除分类项 {$object_id}。反向备份 {$undo_id} 可重建（新 ID）。";
			} else {
				wpcom_ai_fail( "未知对象类型 {$object_type}，无法回滚", array( 'code' => 'bad_backup' ) );
			}
			break;

		case 'deleted':
			// 删除类备份：回滚 = 重建对象（ID 会变）。
			$object_type = isset( $meta['object_type'] ) ? (string) $meta['object_type'] : '';
			$taxonomy    = isset( $meta['taxonomy'] ) ? (string) $meta['taxonomy'] : '';
			if ( 'post' === $object_type ) {
				$type_obj = wpcom_ai_require_post_type( $value['post_type'], isset( $value['post_status'] ) ? $value['post_status'] : 'draft' );
				$author   = isset( $value['post_author'] ) ? (int) $value['post_author'] : get_current_user_id();
				if ( $author && $author !== get_current_user_id() && ! current_user_can( $type_obj->cap->edit_others_posts ) ) {
					wpcom_ai_fail( '恢复其他作者的内容需要 edit_others_posts 能力', array( 'code' => 'forbidden' ) );
				}
				$terms_re = array();
				foreach ( isset( $value['taxonomies'] ) ? (array) $value['taxonomies'] : array() as $tax => $ids ) {
					foreach ( (array) $ids as $term_id ) {
						if ( get_term( (int) $term_id, $tax ) ) {
							wpcom_ai_require_term( (int) $term_id, $tax, 'assign_term' );
							$terms_re[ $tax ][] = (int) $term_id;
						}
					}
				}
				$postarr_re = array(
					'post_type'    => $value['post_type'],
					'post_title'   => $value['post_title'],
					'post_status'  => $value['post_status'],
					'post_content' => $value['post_content'],
					'post_excerpt' => isset( $value['post_excerpt'] ) ? $value['post_excerpt'] : '',
					'post_name'    => isset( $value['post_name'] ) ? $value['post_name'] : '',
					'post_parent'  => isset( $value['post_parent'] ) ? (int) $value['post_parent'] : 0,
					'post_author'  => $author,
					'post_password' => isset( $value['post_password'] ) ? $value['post_password'] : '',
					'comment_status' => isset( $value['comment_status'] ) ? $value['comment_status'] : 'open',
					'ping_status'  => isset( $value['ping_status'] ) ? $value['ping_status'] : 'open',
					'menu_order'   => isset( $value['menu_order'] ) ? (int) $value['menu_order'] : 0,
				);
				if ( ! empty( $value['page_template'] ) && 'default' !== $value['page_template'] ) {
					$postarr_re['page_template'] = $value['page_template'];
				}
				$new_id = wp_insert_post( wp_slash( $postarr_re ), true, true );
				if ( is_wp_error( $new_id ) ) {
					wpcom_ai_fail( $new_id->get_error_message(), array( 'code' => $new_id->get_error_code() ) );
				}
				try {
					wpcom_ai_require_settings_meta( 'post', get_post( $new_id ), isset( $value['meta'] ) ? $value['meta'] : array() );
				} catch ( WPCOM_AI_Response $e ) {
					wp_delete_post( $new_id, true );
					throw $e;
				}
				$errors = wpcom_ai_restore_meta_snapshot( 'post', $new_id, isset( $value['meta'] ) ? $value['meta'] : array() );
				foreach ( $terms_re as $tax => $ids ) {
					$assigned = wp_set_object_terms( $new_id, $ids, $tax );
					if ( is_wp_error( $assigned ) ) {
						$errors[] = $assigned->get_error_message();
					}
				}
				if ( $errors ) {
					wp_delete_post( $new_id, true );
					wpcom_ai_fail( '内容恢复失败', array( 'code' => 'write_failed', 'errors' => $errors ) );
				}
				$undo_id = wpcom_ai_make_backup(
					'created', $value,
					array( 'object_type' => 'post', 'object_id' => $new_id, 'undo_of' => $backup_id )
				);
				wpcom_ai_flush_page_caches( $new_id );
				$restored_desc = "已重建文章/页面，新 ID {$new_id}（原 ID 不保留）";
			} elseif ( 'term' === $object_type ) {
				$tax_obj = wpcom_ai_require_manage_terms( $taxonomy );
				$done = wp_insert_term(
					$value['name'],
					$taxonomy,
					array(
						'slug'        => $value['slug'],
						'description' => $value['description'],
						'parent'      => (int) $value['parent'],
					)
				);
				if ( is_wp_error( $done ) ) {
					wpcom_ai_fail( $done->get_error_message(), array( 'code' => $done->get_error_code() ) );
				}
				$term_id = (int) $done['term_id'];
				try {
					wpcom_ai_require_settings_meta( 'term', get_term( $term_id, $taxonomy ), isset( $value['meta'] ) ? $value['meta'] : array() );
				} catch ( WPCOM_AI_Response $e ) {
					wp_delete_term( $term_id, $taxonomy );
					throw $e;
				}
				$errors  = wpcom_ai_restore_meta_snapshot( 'term', $term_id, isset( $value['meta'] ) ? $value['meta'] : array() );
				if ( $errors ) {
					wp_delete_term( $term_id, $taxonomy );
					wpcom_ai_fail( '分类项恢复失败', array( 'code' => 'write_failed', 'errors' => $errors ) );
				}
				$undo_id = wpcom_ai_make_backup(
					'created', $value,
					array( 'object_type' => 'term', 'object_id' => $term_id, 'taxonomy' => $taxonomy, 'undo_of' => $backup_id )
				);
				$restored_desc = "已重建分类项，新 term_id {$term_id}（原 ID 不保留）";
			} else {
				wpcom_ai_fail( "未知对象类型 {$object_type}，无法回滚", array( 'code' => 'bad_backup' ) );
			}
			break;

		case 'attachment_source':
			$undo_id = wpcom_ai_make_backup(
				'attachment_source',
				wpcom_ai_attachment_source_snapshot( array_keys( (array) $value ) ),
				array( 'undo_of' => $backup_id )
			);
			foreach ( (array) $value as $id => $old ) {
				$id = (int) $id;
				if ( ! empty( $old['exists'] ) ) {
					update_post_meta( $id, WPCOM_AI_Media::META_KEY, wp_slash( $old['source'] ) );
				} else {
					delete_post_meta( $id, WPCOM_AI_Media::META_KEY );
				}
				if ( (int) get_post_field( 'post_author', $id ) !== (int) $old['author'] ) {
					$result = wp_update_post( array( 'ID' => $id, 'post_author' => (int) $old['author'] ), true, false );
					if ( is_wp_error( $result ) ) {
						wpcom_ai_fail( '附件作者回滚失败', array( 'code' => 'write_failed', 'undo_backup_id' => $undo_id ) );
					}
				}
			}
			$restored_desc = '已还原附件来源和上传者。';
			break;

		case 'settings':
			// 设置选项写入的回滚：逐键还原写前状态。
			$object_type = isset( $meta['object_type'] ) ? (string) $meta['object_type'] : 'post';
			$object_id   = isset( $meta['object_id'] ) ? (int) $meta['object_id'] : 0;
			if ( ! $object_id ) {
				wpcom_ai_fail( '备份缺少对象 ID，无法回滚', array( 'code' => 'bad_backup' ) );
			}
			if ( 'post' === $object_type ) {
				wpcom_ai_require_post( $object_id );
				wpcom_ai_require_visual_settings( $object_id, $value );
			} elseif ( 'term' === $object_type ) {
				wpcom_ai_require_term( $object_id, isset( $meta['taxonomy'] ) ? (string) $meta['taxonomy'] : '' );
			}
			// 先备份当前状态，再按备份记录逐键还原。
			$undo_writes  = array();
			$undo_deletes = array();
			$undo_raw     = array();
			$undo_prev    = array();
			foreach ( (array) $value as $key => $old ) {
				$key = (string) $key;
				if ( 0 === strpos( $key, 'm:' ) ) {
					$key = 'wpcom_' . substr( $key, 2 );
				} elseif ( 0 === strpos( $key, 'p:' ) ) {
					$key = substr( $key, 2 );
				}
				$undo_prev[ $key ] = wpcom_ai_snapshot_setting( $object_type, $object_id, $key );

				$has_old   = is_array( $old ) && array_key_exists( 'exists', $old ) ? ! empty( $old['exists'] ) : null !== $old;
				$old_value = is_array( $old ) && array_key_exists( 'value', $old ) ? $old['value'] : $old;
				if ( $has_old && is_array( $old ) && isset( $old['values'] ) && is_array( $old['values'] ) ) {
					$undo_raw[ $key ] = $old['values'];
				} elseif ( $has_old ) {
					$undo_writes[ $key ] = $old_value;
				} else {
					$undo_deletes[] = $key;
				}
			}
			$undo_meta = array( 'object_type' => $object_type, 'object_id' => $object_id, 'taxonomy' => $meta['taxonomy'] ?? '', 'undo_of' => $backup_id );
			if ( 'post' === $object_type && isset( $meta['taxonomies'] ) && is_array( $meta['taxonomies'] ) ) {
				// 反向备份记录当前挂载，撤销回滚时可再还原。
				$cur_tax = array();
				foreach ( array_keys( $meta['taxonomies'] ) as $tax ) {
					$ids = wp_get_object_terms( $object_id, $tax, array( 'fields' => 'ids' ) );
					$cur_tax[ $tax ] = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
				}
				$undo_meta['taxonomies'] = $cur_tax;
			}
			$undo_id = wpcom_ai_make_backup( 'settings', $undo_prev, $undo_meta );

			$restore_errors = array();
			if ( $undo_writes ) {
				$restore_errors = wpcom_ai_write_settings( $object_type, $object_id, $undo_writes, true );
			}
			if ( $undo_deletes ) {
				$restore_errors = array_merge( $restore_errors, wpcom_ai_delete_settings( $object_type, $object_id, $undo_deletes ) );
			}
			foreach ( $undo_raw as $key => $values ) {
				$restore_errors = array_merge( $restore_errors, wpcom_ai_restore_raw_meta_values( $object_type, $object_id, $key, $values ) );
			}
			// 还原分类挂载（写工具记录的写前快照）。
			if ( 'post' === $object_type && isset( $meta['taxonomies'] ) && is_array( $meta['taxonomies'] ) ) {
				foreach ( $meta['taxonomies'] as $tax => $term_ids ) {
					if ( taxonomy_exists( $tax ) ) {
						$assigned = wp_set_object_terms( $object_id, array_map( 'intval', (array) $term_ids ), $tax );
						if ( is_wp_error( $assigned ) ) {
							$restore_errors[] = $assigned->get_error_message();
						}
					}
				}
			}
			if ( $restore_errors ) {
				wpcom_ai_fail( '设置回滚失败，可使用反向备份恢复', array( 'code' => 'write_failed', 'errors' => $restore_errors, 'undo_backup_id' => $undo_id ) );
			}
			if ( 'post' === $object_type ) {
				wpcom_ai_flush_page_caches( $object_id );
			}
			$restored_desc = "已还原 {$object_type} {$object_id} 的设置选项。";
			break;

		default:
			wpcom_ai_fail( "未知备份类型 {$kind}", array( 'code' => 'bad_backup' ) );
	}

	delete_option( WPCOM_AI_BACKUP_PREFIX . $backup_id );

	wpcom_ai_audit_log(
		array(
			'tool'      => 'restore-backup',
			'action'    => 'restore',
			'post_id'   => isset( $meta['post_id'] ) ? (int) $meta['post_id'] : 0,
			'target'    => $kind,
			'backup_id' => $backup_id,
			'result'    => 'ok',
			'detail'    => array( 'undo_backup_id' => isset( $undo_id ) ? $undo_id : '' ),
		)
	);

	$result = array(
		'restored' => true,
		'backup'   => $info,
		'message'  => isset( $restored_desc )
			? $restored_desc
			: '已回滚。回滚前的状态已自动备份，可用 undo_backup_id 再次恢复。',
	);
	if ( 'deleted' === $kind ) {
		$result['new_id']      = 'post' === $object_type ? (int) $new_id : (int) $done['term_id'];
		$result['object_type'] = $object_type;
	}
	if ( ! empty( $undo_id ) ) {
		$result['undo_backup_id'] = $undo_id;
		$result['undo_hint']      = "撤销回滚：restore-backup（backup_id={$undo_id}，先 dry_run=true，再带 plan_token、dry_run=false、confirmed=true）";
	}
	wpcom_ai_ok( $result );
}

// ══════════════════════════════════════════════════════════════════
//  媒体上传
// ══════════════════════════════════════════════════════════════════

/** 单次上传调用的条目上限。 */
defined( 'WPCOM_AI_UPLOAD_LIMIT' ) || define( 'WPCOM_AI_UPLOAD_LIMIT', 20 );

/**
 * 允许上传的图片类型（站点允许的 mime 子集）。
 *
 * @return array {扩展名: mime}
 */
function wpcom_ai_upload_mimes() {
	$wanted = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'ico' );
	$allowed = array();
	foreach ( get_allowed_mime_types() as $exts => $mime ) {
		if ( 0 !== strpos( $mime, 'image/' ) ) {
			continue;
		}
		foreach ( explode( '|', $exts ) as $ext ) {
			if ( in_array( $ext, $wanted, true ) ) {
				$allowed[ $ext ] = $mime;
			}
		}
	}
	/**
	 * 扩展可上传类型。
	 *
	 * @param array $allowed {扩展名: mime}
	 */
	return apply_filters( 'wpcom_ai_upload_mimes', $allowed );
}

/**
 * 为真实 mime 选一个在允许清单内的扩展名。
 *
 * @param string $mime          图片真实 mime。
 * @param array  $allowed_mimes {扩展名: mime}
 * @return string 扩展名，无匹配返回空串。
 */
function wpcom_ai_extension_for_mime( $mime, $allowed_mimes ) {
	$preferred = array( 'image/jpeg' => 'jpg', 'image/x-icon' => 'ico' );
	if ( isset( $preferred[ $mime ] ) && isset( $allowed_mimes[ $preferred[ $mime ] ] ) ) {
		return $preferred[ $mime ];
	}
	foreach ( $allowed_mimes as $ext => $type ) {
		if ( $type === $mime ) {
			return $ext;
		}
	}
	$fallback = function_exists( 'wp_get_default_extension_for_mime_type' )
		? wp_get_default_extension_for_mime_type( $mime )
		: false;
	return $fallback && isset( $allowed_mimes[ $fallback ] ) ? $fallback : '';
}

/**
 * 按来源地址查已导入的附件，避免重复下载。
 *
 * @param string $url 原始地址。
 * @return int 附件 ID，0 表示没有。
 */
function wpcom_ai_attachment_by_source_url( $url ) {
	$found = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'meta_key'       => WPCOM_AI_Media::URL_KEY,
			'meta_value'     => $url,
			'fields'         => 'ids',
			'numberposts'    => 1,
			'no_found_rows'  => true,
		)
	);
	return $found ? (int) $found[0] : 0;
}

/**
 * 校验远程地址是否可取（协议 / 主机 / 内网）。
 *
 * @param string $url 地址。
 * @return true|WP_Error
 */
function wpcom_ai_check_upload_url( $url ) {
	if ( ! wp_http_validate_url( $url ) ) {
		return new WP_Error( 'bad_url', '地址不是合法的 http/https 链接' );
	}
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( ! $host ) {
		return new WP_Error( 'bad_url', '地址缺少主机名' );
	}
	$allow_local = apply_filters( 'wpcom_ai_allow_local_uploads', false, $url );
	if ( ! $allow_local ) {
		$ip = gethostbyname( $host );
		if ( $ip && filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) === false ) {
			return new WP_Error( 'local_url', '默认拒绝内网/回环地址，需要时加过滤器 wpcom_ai_allow_local_uploads' );
		}
	}
	return true;
}

/**
 * 归一化上传条目。
 *
 * @param array $args 工具入参。
 * @return array {items: [...], errors: [...]}
 */
function wpcom_ai_normalize_upload_items( $args ) {
	$raw   = wpcom_ai_arg( $args, 'items', null );
	$url   = (string) wpcom_ai_arg( $args, 'url', '' );
	$items = array();
	$errors = array();

	if ( is_array( $raw ) && $raw ) {
		$rows = $raw;
	} elseif ( '' !== $url ) {
		$rows = array(
			array(
				'url'     => $url,
				'title'   => wpcom_ai_arg( $args, 'title', '' ),
				'alt'     => wpcom_ai_arg( $args, 'alt', '' ),
				'caption' => wpcom_ai_arg( $args, 'caption', '' ),
			),
		);
	} else {
		return array( 'items' => array(), 'errors' => array( '缺少 url 或 items 参数' ) );
	}

	if ( count( $rows ) > WPCOM_AI_UPLOAD_LIMIT ) {
		$errors[] = sprintf( '单次最多 %d 个条目，请分批调用', WPCOM_AI_UPLOAD_LIMIT );
		return array( 'items' => $items, 'errors' => $errors );
	}

	$allowed_mimes = wpcom_ai_upload_mimes();
	if ( ! $allowed_mimes ) {
		return array( 'items' => array(), 'errors' => array( '站点没有允许的图片类型，无法上传' ) );
	}
	foreach ( array_values( $rows ) as $i => $row ) {
		$at = '#' . ( $i + 1 );
		if ( ! is_array( $row ) ) {
			$errors[] = "{$at} 需要对象";
			continue;
		}
		$row_url = isset( $row['url'] ) ? trim( (string) $row['url'] ) : '';
		if ( '' === $row_url ) {
			$errors[] = "{$at} 缺少 url";
			continue;
		}
		$check = wpcom_ai_check_upload_url( $row_url );
		if ( is_wp_error( $check ) ) {
			$errors[] = $at . ' ' . $check->get_error_message();
			continue;
		}
		$ext = strtolower( (string) pathinfo( (string) wp_parse_url( $row_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		// 无扩展名的地址（CDN 直链常这样）留到下载后按真实内容判定。
		if ( '' !== $ext && ! isset( $allowed_mimes[ $ext ] ) ) {
			$errors[] = $at . " 类型 .{$ext} 不在允许清单（" . implode( '/', array_keys( $allowed_mimes ) ) . '）';
			continue;
		}
		$items[] = array(
			'url'     => $row_url,
			'title'   => isset( $row['title'] ) ? sanitize_text_field( (string) $row['title'] ) : '',
			'alt'     => isset( $row['alt'] ) ? sanitize_text_field( (string) $row['alt'] ) : '',
			'caption' => isset( $row['caption'] ) ? wp_kses_post( (string) $row['caption'] ) : '',
		);
	}
	return array( 'items' => $items, 'errors' => $errors );
}

/**
 * 下载远程图片，并在传输过程中限制大小。
 *
 * @param string $url       图片地址。
 * @param int    $max_bytes 最大字节数。
 * @return string|WP_Error 临时文件名。
 */
function wpcom_ai_download_upload( $url, $max_bytes ) {
	$tmp = wp_tempnam( 'wpcom-ai-upload' );
	if ( ! $tmp ) {
		return new WP_Error( 'download_failed', '无法创建临时文件' );
	}
	$args = array(
		'timeout'  => 60,
		'stream'   => true,
		'filename' => $tmp,
	);
	if ( $max_bytes > 0 ) {
		$args['limit_response_size'] = $max_bytes + 1;
	}
	$response = wp_safe_remote_get( $url, $args );
	if ( is_wp_error( $response ) ) {
		@unlink( $tmp );
		return $response;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $code ) {
		@unlink( $tmp );
		return new WP_Error( 'download_failed', '远程地址返回 HTTP ' . $code );
	}
	if ( $max_bytes > 0 && filesize( $tmp ) > $max_bytes ) {
		@unlink( $tmp );
		return new WP_Error( 'file_too_large', '文件超过上限 ' . size_format( $max_bytes ) );
	}
	return $tmp;
}

/**
 * upload_attachment — 上传/导入图片附件并标记来源。
 *
 * args:
 *   url / items   单张地址，或 [{url,title,alt,caption}] 批量（≤20）
 *   post_id       关联文章（默认 0，作为独立附件）
 *   duplicate     true 时不做去重，强制新建
 *   dry_run / confirmed / plan_token
 */
function wpcom_ai_tool_upload_attachment( $args ) {
	wpcom_ai_require( 'upload_files' );

	$normalized = wpcom_ai_normalize_upload_items( $args );
	$items      = $normalized['items'];
	if ( ! $items ) {
		wpcom_ai_fail( '没有可执行的上传条目', array( 'code' => 'bad_args', 'errors' => $normalized['errors'] ) );
	}

	$post_id   = (int) wpcom_ai_arg( $args, 'post_id', 0 );
	$duplicate = (bool) wpcom_ai_arg( $args, 'duplicate', false );
	$dry_run   = (bool) wpcom_ai_arg( $args, 'dry_run', true );
	$confirmed = (bool) wpcom_ai_arg( $args, 'confirmed', false );

	if ( $post_id ) {
		$parent = get_post( $post_id );
		if ( ! $parent ) {
			wpcom_ai_fail( "文章 {$post_id} 不存在", array( 'code' => 'not_found' ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wpcom_ai_fail( "无权把附件关联到文章 {$post_id}", array( 'code' => 'forbidden' ) );
		}
	}

	$payload = array(
		'items'     => $items,
		'post_id'   => $post_id,
		'duplicate' => $duplicate,
	);
	$target = 'upload';

	if ( $dry_run ) {
		$plan = array();
		foreach ( $items as $item ) {
			$existing = $duplicate ? 0 : wpcom_ai_attachment_by_source_url( $item['url'] );
			if ( ! $existing && ! $duplicate ) {
				$existing = (int) attachment_url_to_postid( $item['url'] );
			}
			$plan[] = array(
				'url'     => $item['url'],
				'title'   => $item['title'],
				'action'  => $existing ? 'reused' : 'create',
				'exists'  => $existing,
			);
		}
		wpcom_ai_ok(
			array(
				'dry_run'    => true,
				'post_id'    => $post_id,
				'count'      => count( $plan ),
				'plan'       => $plan,
				'invalid'    => $normalized['errors'],
				'plan_token' => wpcom_ai_plan_issue( 'upload-attachment', $target, $payload ),
				'message'    => 'dry-run 未上传。把计划展示给用户确认后，带同一 plan_token、dry_run=false、confirmed=true 重新调用。',
			)
		);
	}

	if ( ! $confirmed ) {
		wpcom_ai_fail( '上传需要 confirmed=true', array( 'code' => 'not_confirmed' ) );
	}
	wpcom_ai_plan_verify( 'upload-attachment', $target, $payload, wpcom_ai_arg( $args, 'plan_token', '' ) );

	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$max_bytes     = (int) apply_filters( 'wpcom_ai_upload_max_bytes', min( 20 * 1024 * 1024, (int) wp_max_upload_size() ) );
	$author        = get_current_user_id();
	$allowed_mimes = wpcom_ai_upload_mimes();

	$uploaded = array();
	$failed   = array();
	WPCOM_AI_Media::set_pending_source( 'mcp' );

	foreach ( $items as $item ) {
		$existing = $duplicate ? 0 : wpcom_ai_attachment_by_source_url( $item['url'] );
		if ( ! $existing && ! $duplicate ) {
			$existing = (int) attachment_url_to_postid( $item['url'] );
		}
		if ( $existing ) {
			$entry              = WPCOM_AI_Media::describe( $existing );
			$entry['action']    = 'reused';
			$uploaded[]         = $entry;
			continue;
		}

		$tmp = wpcom_ai_download_upload( $item['url'], $max_bytes );
		if ( is_wp_error( $tmp ) ) {
			$failed[] = array( 'url' => $item['url'], 'error' => $tmp->get_error_message() );
			continue;
		}
		if ( $max_bytes > 0 && file_exists( $tmp ) && filesize( $tmp ) > $max_bytes ) {
			unlink( $tmp );
			$failed[] = array( 'url' => $item['url'], 'error' => '文件超过上限 ' . size_format( $max_bytes ) );
			continue;
		}

		$mime     = wp_get_image_mime( $tmp );
		$ext      = strtolower( (string) pathinfo( (string) wp_parse_url( $item['url'], PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		$basename = sanitize_file_name( basename( (string) wp_parse_url( $item['url'], PHP_URL_PATH ) ) );
		if ( ! $mime ) {
			@unlink( $tmp );
			$failed[] = array( 'url' => $item['url'], 'error' => '内容不是可识别的图片' );
			continue;
		}
		if ( '' === $ext || ! isset( $allowed_mimes[ $ext ] ) ) {
			$ext = wpcom_ai_extension_for_mime( $mime, $allowed_mimes );
		}
		if ( '' === $ext ) {
			@unlink( $tmp );
			$failed[] = array( 'url' => $item['url'], 'error' => '图片类型 ' . $mime . ' 不在允许清单' );
			continue;
		}
		if ( '' === $basename ) {
			$basename = 'upload';
		}
		if ( strtolower( (string) pathinfo( $basename, PATHINFO_EXTENSION ) ) !== $ext ) {
			$basename = preg_replace( '/\.[^.]+$/', '', $basename ) . '.' . $ext;
		}
		$file = array(
			'name'     => $basename,
			'type'     => $mime,
			'tmp_name' => $tmp,
			'error'    => '',
			'size'     => (int) filesize( $tmp ),
		);

		$post_data = array( 'post_author' => $author );
		if ( '' !== $item['caption'] ) {
			$post_data['post_content'] = $item['caption'];
		}
		$attachment_id = media_handle_sideload( $file, $post_id, $item['title'] ?: null, $post_data );
		@unlink( $tmp );

		if ( is_wp_error( $attachment_id ) ) {
			$failed[] = array( 'url' => $item['url'], 'error' => $attachment_id->get_error_message() );
			continue;
		}
		$attachment_id = (int) $attachment_id;
		if ( '' !== $item['alt'] ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $item['alt'] );
		}
		update_post_meta( $attachment_id, WPCOM_AI_Media::URL_KEY, $item['url'] );
		WPCOM_AI_Media::write_source( $attachment_id, 'mcp' );

		$entry           = WPCOM_AI_Media::describe( $attachment_id );
		$entry['action'] = 'created';
		$uploaded[]      = $entry;
	}

	WPCOM_AI_Media::set_pending_source( null );

	wpcom_ai_audit_log(
		array(
			'tool'         => 'upload-attachment',
			'action'       => 'write',
			'post_id'      => $post_id,
			'target'       => 'attachment',
			'payload_hash' => wpcom_ai_payload_hash( $payload ),
			'result'       => $failed && ! $uploaded ? 'failed' : 'ok',
			'detail'       => array(
				'uploaded' => wp_list_pluck( $uploaded, 'id' ),
				'failed'   => count( $failed ),
			),
		)
	);

	if ( ! $uploaded ) {
		wpcom_ai_fail( '全部条目上传失败', array( 'code' => 'upload_failed', 'errors' => $failed ) );
	}

	wpcom_ai_ok(
		array(
			'dry_run'   => false,
			'uploaded'  => $uploaded,
			'failed'    => $failed,
			'invalid'   => $normalized['errors'],
			'parent'    => $post_id,
			'message'   => $post_id
				? '已上传并关联到文章 ' . $post_id . '（附件 post_parent 已设置）。'
				: '已上传为独立附件，可用附件 ID 写入模块 settings 的图片字段。',
		)
	);
}

/**
 * 保存附件来源和作者。
 *
 * @param array $ids 附件 ID。
 * @return array
 */
function wpcom_ai_attachment_source_snapshot( $ids ) {
	$out = array();
	foreach ( $ids as $id ) {
		$id = (int) $id;
		$out[ $id ] = array(
			'exists' => metadata_exists( 'post', $id, WPCOM_AI_Media::META_KEY ),
			'source' => get_post_meta( $id, WPCOM_AI_Media::META_KEY, true ),
			'author' => (int) get_post_field( 'post_author', $id ),
		);
	}
	return $out;
}

/**
 * set_attachment_source — 批量标记附件来源 / 回填上传者。
 *
 * args:
 *   ids        附件 ID 数组（≤200）
 *   unassigned true 时选取所有 post_author=0 的附件
 *   source     mcp | import | manual | other（默认 mcp）
 *   author_id  回填的上传者用户 ID（0 = 不改作者）
 *   dry_run / confirmed / plan_token
 */
function wpcom_ai_tool_set_attachment_source( $args ) {
	wpcom_ai_require( 'upload_files' );
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		wpcom_ai_fail( '改别人的附件需要 edit_others_posts 能力', array( 'code' => 'forbidden' ) );
	}

	$source     = (string) wpcom_ai_arg( $args, 'source', 'mcp' );
	$author_id  = (int) wpcom_ai_arg( $args, 'author_id', 0 );
	$unassigned = (bool) wpcom_ai_arg( $args, 'unassigned', false );
	$dry_run    = (bool) wpcom_ai_arg( $args, 'dry_run', true );
	$confirmed  = (bool) wpcom_ai_arg( $args, 'confirmed', false );

	if ( ! array_key_exists( $source, WPCOM_AI_Media::sources() ) ) {
		wpcom_ai_fail(
			'source 取值必须是: ' . implode( ' / ', array_keys( WPCOM_AI_Media::sources() ) ),
			array( 'code' => 'bad_args' )
		);
	}
	if ( $author_id && ! get_userdata( $author_id ) ) {
		wpcom_ai_fail( "用户 {$author_id} 不存在", array( 'code' => 'bad_args' ) );
	}

	$ids = array();
	if ( $unassigned ) {
		// WP_Query 的 author=0 等于不过滤，只能直接查无作者附件。
		global $wpdb;
		$ids = $wpdb->get_col(
			"SELECT ID FROM {$wpdb->posts}
			 WHERE post_type = 'attachment'
			   AND post_status IN ('inherit', 'private')
			   AND post_author = 0
			 ORDER BY ID DESC
			 LIMIT 200"
		);
		$ids = array_map( 'intval', (array) $ids );
	} else {
		foreach ( (array) wpcom_ai_arg( $args, 'ids', array() ) as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
	}
	$ids = array_values( array_unique( $ids ) );
	if ( ! $ids ) {
		wpcom_ai_fail( '没有匹配的附件：给出 ids，或 unassigned=true', array( 'code' => 'bad_args' ) );
	}
	if ( count( $ids ) > 200 ) {
		wpcom_ai_fail( '单次最多 200 个附件', array( 'code' => 'bad_args' ) );
	}

	$payload = array( 'ids' => $ids, 'source' => $source, 'author_id' => $author_id );
	$target  = 'attachments';

	$current = array();
	$missing = array();
	foreach ( $ids as $id ) {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			$missing[] = $id;
			continue;
		}
		$current[ $id ] = array(
			'id'           => $id,
			'title'        => get_the_title( $id ),
			'source_old'   => get_post_meta( $id, WPCOM_AI_Media::META_KEY, true ),
			'source_new'   => $source,
			'author_old'   => (int) $post->post_author,
			'author_new'   => $author_id ? $author_id : (int) $post->post_author,
		);
	}

	if ( $dry_run ) {
		wpcom_ai_ok(
			array(
				'dry_run'    => true,
				'count'      => count( $current ),
				'missing'    => $missing,
				'plan'       => array_values( $current ),
				'plan_token' => wpcom_ai_plan_issue( 'set-attachment-source', $target, $payload ),
				'message'    => 'dry-run 未写入。确认后带 plan_token、dry_run=false、confirmed=true 重新调用。',
			)
		);
	}
	if ( ! $confirmed ) {
		wpcom_ai_fail( '正式写入需要 confirmed=true', array( 'code' => 'not_confirmed' ) );
	}
	wpcom_ai_plan_verify( 'set-attachment-source', $target, $payload, wpcom_ai_arg( $args, 'plan_token', '' ) );

	$backup_id = wpcom_ai_make_backup(
		'attachment_source',
		wpcom_ai_attachment_source_snapshot( array_keys( $current ) )
	);
	$changed = 0;
	$errors  = array();
	foreach ( array_keys( $current ) as $id ) {
		WPCOM_AI_Media::write_source( $id, $source );
		if ( $author_id && (int) get_post_field( 'post_author', $id ) !== $author_id ) {
			$result = wp_update_post(
				array(
					'ID'          => $id,
					'post_author' => $author_id,
				),
				true,
				false
			);
			if ( is_wp_error( $result ) ) {
				$errors[] = "附件 {$id} 作者更新失败：" . $result->get_error_message();
			}
		}
		$changed++;
	}
	if ( $errors ) {
		wpcom_ai_fail( '部分附件更新失败，可使用备份回滚', array( 'code' => 'write_failed', 'errors' => $errors, 'backup_id' => $backup_id ) );
	}

	wpcom_ai_audit_log(
		array(
			'tool'         => 'set-attachment-source',
			'action'       => 'write',
			'target'       => 'attachment',
			'payload_hash' => wpcom_ai_payload_hash( $payload ),
			'backup_id'    => $backup_id,
			'result'       => 'ok',
			'detail'       => array(
				'count'     => $changed,
				'source'    => $source,
				'author_id' => $author_id,
			),
		)
	);

	$result = array(
		'dry_run' => false,
		'updated' => $changed,
		'missing' => $missing,
		'items'   => array_values( array_map( array( 'WPCOM_AI_Media', 'describe' ), array_keys( $current ) ) ),
		'backup_id' => $backup_id,
		'restore_hint' => "回滚：restore-backup（backup_id={$backup_id}，先 dry_run=true，再带 plan_token、dry_run=false、confirmed=true）",
	);
	wpcom_ai_ok( $result );
}

// ══════════════════════════════════════════════════════════════════
//  内容创建
// ══════════════════════════════════════════════════════════════════

/**
 * 解析主题的「可视化编辑器」页面模板文件名。
 *
 * 模板显示名由子主题 HEADER 注释声明，各主题措辞不一，可用
 * wpcom_ai_visual_template 过滤器直接指定文件名。
 *
 * @param array $templates get_page_templates() 结果（文件名 => 显示名）。
 * @return string 文件名，未找到返回空串。
 */
function wpcom_ai_visual_template_file( $templates ) {
	$forced = (string) apply_filters( 'wpcom_ai_visual_template', '' );
	if ( '' !== $forced && isset( $templates[ $forced ] ) ) {
		return $forced;
	}
	foreach ( $templates as $file => $name ) {
		if ( false !== strpos( (string) $name, '可视化' ) || preg_match( '/visual|editor/i', (string) $name ) ) {
			return (string) $file;
		}
	}
	return '';
}

/**
 * 归一化并校验分类挂载参数，返回 { taxonomy => [term_id|名称, ...] }。
 *
 * 支持自定义分类法：taxonomies={event_type:[12,"秋季"], product_cat:[3]}，
 * 值项为数字按 term_id 校验存在性，字符串按名称（不存在则挂载时新建）。
 * categories / tags 为便捷参数，并入 category / post_tag。
 *
 * @param array  $args      工具入参。
 * @param string $post_type 目标文章类型。
 * @param array  $warnings  引用传递：忽略项说明。
 * @return array taxonomy => 待挂载项列表。
 */
function wpcom_ai_normalize_tax_input( $args, $post_type, &$warnings ) {
	$map = array();

	$tax_arg = wpcom_ai_arg( $args, 'taxonomies', null );
	if ( is_array( $tax_arg ) ) {
		foreach ( $tax_arg as $tax => $terms ) {
			$tax = sanitize_key( (string) $tax );
			if ( '' === $tax ) {
				continue;
			}
			if ( ! is_array( $terms ) ) {
				$terms = array_filter( array_map( 'trim', explode( ',', (string) $terms ) ) );
			}
			$map[ $tax ] = array_merge( isset( $map[ $tax ] ) ? $map[ $tax ] : array(), $terms );
		}
	}

	// 便捷参数：categories（ID）/ tags（名称）。
	$categories = wpcom_ai_arg( $args, 'categories', array() );
	$categories = is_array( $categories ) ? array_values( array_filter( array_map( 'intval', $categories ) ) ) : array();
	$tags       = wpcom_ai_arg( $args, 'tags', array() );
	$tags       = is_array( $tags ) ? array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $tags ) ) ) ) : array();
	if ( array_key_exists( 'categories', $args ) ) {
		$map['category'] = array_merge( isset( $map['category'] ) ? $map['category'] : array(), $categories );
	}
	if ( array_key_exists( 'tags', $args ) ) {
		$map['post_tag'] = array_merge( isset( $map['post_tag'] ) ? $map['post_tag'] : array(), $tags );
	}

	$result = array();
	foreach ( $map as $tax => $terms ) {
		$explicit_empty = array() === $terms;
		$terms = array_values( array_filter( $terms, function ( $t ) {
			return is_numeric( $t ) ? (int) $t > 0 : '' !== trim( (string) $t );
		} ) );
		if ( ! taxonomy_exists( $tax ) ) {
			$warnings[] = "分类法 {$tax} 不存在，已忽略";
			continue;
		}
		if ( ! is_object_in_taxonomy( $post_type, $tax ) ) {
			$warnings[] = "文章类型 {$post_type} 不支持 {$tax}，已忽略";
			continue;
		}
		$tax_obj = get_taxonomy( $tax );
		if ( ! current_user_can( $tax_obj->cap->assign_terms ) ) {
			wpcom_ai_fail( "挂载 {$tax} 需要 {$tax_obj->cap->assign_terms} 能力", array( 'code' => 'forbidden' ) );
		}
		$clean = array();
		foreach ( $terms as $t ) {
			if ( is_numeric( $t ) ) {
				$term = get_term( (int) $t, $tax );
				if ( $term && ! is_wp_error( $term ) ) {
					wpcom_ai_require_term( (int) $t, $tax, 'assign_term' );
					$clean[] = (int) $t;
				} else {
					$warnings[] = "{$tax} 分类项 {$t} 不存在，已忽略";
				}
				continue;
			}

			$name     = sanitize_text_field( (string) $t );
			$existing = term_exists( $name, $tax );
			if ( $existing ) {
				wpcom_ai_require_term( (int) $existing['term_id'], $tax, 'assign_term' );
			} else {
				wpcom_ai_require_manage_terms( $tax );
			}
			$clean[] = $name;
		}
		if ( $clean || $explicit_empty ) {
			$result[ $tax ] = $clean;
		}
	}

	return $result;
}

/**
 * 判断设置键是否使用聚合读取方式。
 *
 * @param string $key 设置键。
 * @return bool
 */
function wpcom_ai_is_routed_meta_key( $key, $type = '' ) {
	if ( 0 !== stripos( $key, 'wpcom_' ) ) {
		return false;
	}
	if ( 'post' === $type || 'term' === $type ) {
		$exclude = apply_filters( "wpcom_exclude_{$type}_metas", array() );
		return ! in_array( substr( $key, 6 ), (array) $exclude, true );
	}
	return true;
}

/**
 * 读取聚合设置的原始值。
 *
 * @param string $type      post | term。
 * @param int    $object_id 对象 ID。
 * @return array
 */
function wpcom_ai_merged_settings( $type, $object_id ) {
	$raw   = wpcom_ai_raw_meta( $type, $object_id, '_wpcom_metas' );
	$metas = maybe_unserialize( $raw );
	if ( is_string( $metas ) ) {
		$decoded = json_decode( $metas, true );
		$metas   = is_array( $decoded ) ? $decoded : json_decode( wp_unslash( $metas ), true );
	}
	return is_array( $metas ) ? $metas : array();
}

/**
 * 读取设置值，并区分空值与不存在的字段。
 *
 * @param string $type      post | term。
 * @param int    $object_id 对象 ID。
 * @param string $key       meta 键。
 * @return array{exists:bool,value:mixed}
 */
function wpcom_ai_read_setting( $type, $object_id, $key ) {
	$exists = false;
	$value  = null;

	if ( wpcom_ai_is_routed_meta_key( $key, $type ) ) {
		$metas = wpcom_ai_merged_settings( $type, $object_id );
		$short = substr( $key, 6 );
		if ( is_array( $metas ) && array_key_exists( $short, $metas ) ) {
			$exists = true;
			$value  = $metas[ $short ];
		}
	} else {
		$exists = metadata_exists( $type, $object_id, $key );
		if ( $exists ) {
			$value = 'term' === $type
				? get_term_meta( $object_id, $key, true )
				: get_post_meta( $object_id, $key, true );
		}
	}

	return array( 'exists' => $exists, 'value' => $value );
}

/**
 * 比较数据库读回值与提交值。
 *
 * @param mixed $a 第一个值。
 * @param mixed $b 第二个值。
 * @return bool
 */
function wpcom_ai_setting_equal( $a, $b ) {
	if ( is_scalar( $a ) && is_scalar( $b ) ) {
		return (string) $a === (string) $b;
	}
	return wp_json_encode( $a ) === wp_json_encode( $b );
}

/**
 * 读取对象设置，返回可用于 update-settings 的键值。
 *
 * 过滤 WordPress 内部维护字段。
 *
 * @param string $type      post | term。
 * @param int    $object_id 对象 ID。
 * @return array meta 键 => 值。
 */
function wpcom_ai_settings_all( $type, $object_id ) {
	$raw = 'term' === $type ? get_term_meta( $object_id ) : get_post_meta( $object_id );
	$out = array();
	foreach ( (array) $raw as $key => $vals ) {
		if ( '_wpcom_metas' === $key ) {
			foreach ( wpcom_ai_merged_settings( $type, $object_id ) as $k => $v ) {
				$out[ 'wpcom_' . $k ] = $v;
			}
			continue;
		}
		if ( preg_match( '/^(_edit_lock|_edit_last|_wp_old_slug|_wp_attachment_|_encloseme|_pingme)/', $key ) ) {
			continue;
		}
		$out[ $key ] = maybe_unserialize( 1 === count( $vals ) ? $vals[0] : $vals );
	}
	return WPCOM_AI_Sanitizer::clean( $out );
}

/**
 * 校验「设置选项」字段。
 *
 * 键名即真实 meta 键，支持其他插件注册的字段；拒绝空键、凭据类键与内部聚合键。
 * 创建场景不接受 null（删除语义仅更新工具使用）。
 *
 * @param array $settings   {key: value}。
 * @param array $errors     引用传递：校验错误。
 * @param bool  $allow_null 是否允许 null（删除）。
 * @return array key => value。
 */
function wpcom_ai_validate_settings( $settings, &$errors, $allow_null = false ) {
	$values = array();

	foreach ( (array) $settings as $key => $value ) {
		$key = (string) $key;
		if ( '' === $key ) {
			$errors[] = '存在空键名';
			continue;
		}
		if ( in_array( $key, array( '_wpcom_metas', '_page_modules' ), true ) ) {
			$errors[] = "字段 \"{$key}\" 是内部聚合字段，不可通过 settings 直写；请逐键修改或使用 update-page-modules";
			continue;
		}
		if ( WPCOM_AI_Sanitizer::is_protected_key( $key ) ) {
			$errors[] = "字段 \"{$key}\" 属受保护项，不可写入";
			continue;
		}
		if ( null === $value ) {
			if ( ! $allow_null ) {
				$errors[] = "字段 \"{$key}\" 创建时值不能为 null";
				continue;
			}
			continue; // null 由更新工具单独走删除路径
		}
		if ( 'wpcom_css' === $key ) {
			if ( ! is_string( $value ) ) {
				$errors[] = '字段 "wpcom_css" 需要 CSS 字符串';
				continue;
			}
			$errors = array_merge( $errors, wpcom_ai_validate_css( $value ) );
		}
		$values[ $key ] = $value;
	}

	return $values;
}

/**
 * 逐键写入对象设置并检查读回结果。
 *
 * @param string $type           post | term。
 * @param int    $object_id      对象 ID。
 * @param array  $values         meta 键 => 值。
 * @param bool   $preserve_empty 回滚时保留已存在的空字符串。
 * @return string[] 写入错误列表。
 */
function wpcom_ai_write_settings( $type, $object_id, $values, $preserve_empty = false ) {
	$errors = array();
	foreach ( $values as $key => $value ) {
		if ( $preserve_empty && '' === $value && wpcom_ai_is_routed_meta_key( $key, $type ) ) {
			$metas = wpcom_ai_merged_settings( $type, $object_id );
			$metas[ substr( $key, 6 ) ] = '';
			$result = 'term' === $type
				? update_term_meta( $object_id, '_wpcom_metas', wp_slash( $metas ) )
				: update_post_meta( $object_id, '_wpcom_metas', wp_slash( $metas ) );
		} else {
			$result = 'term' === $type
				? update_term_meta( $object_id, $key, wp_slash( $value ) )
				: update_post_meta( $object_id, $key, wp_slash( $value ) );
		}
		wp_cache_delete( $object_id, $type . '_meta' );
		if ( false !== $result ) {
			continue;
		}
		$current = wpcom_ai_read_setting( $type, $object_id, $key );
		if ( ! $current['exists'] || ! wpcom_ai_setting_equal( $current['value'], $value ) ) {
			$errors[] = "字段 {$key} 写入失败";
		}
	}
	return $errors;
}

/**
 * create_content — 新建文章 / 页面 / 分类项。
 *
 * args: kind=post|page|term, title|name, content, excerpt, status, slug,
 *       parent, post_type, template, taxonomy, description, categories, tags,
 *       taxonomies, settings, thumbnail, dry_run / confirmed / plan_token
 */
function wpcom_ai_tool_create_content( $args ) {
	$kind = (string) wpcom_ai_arg( $args, 'kind', 'post' );
	if ( ! in_array( $kind, array( 'post', 'page', 'term' ), true ) ) {
		wpcom_ai_fail( 'kind 仅支持 post / page / term', array( 'code' => 'bad_args' ) );
	}

	$dry_run   = (bool) wpcom_ai_arg( $args, 'dry_run', true );
	$confirmed = (bool) wpcom_ai_arg( $args, 'confirmed', false );

	if ( 'term' === $kind ) {
		wpcom_ai_create_term( $args, $dry_run, $confirmed );
	}
	wpcom_ai_create_post( $args, $kind, $dry_run, $confirmed );
}

/**
 * 新建文章或页面。
 */
function wpcom_ai_create_post( $args, $kind, $dry_run, $confirmed ) {
	$title = trim( (string) wpcom_ai_arg( $args, 'title', '' ) );
	if ( '' === $title ) {
		wpcom_ai_fail( '缺少 title', array( 'code' => 'bad_args' ) );
	}

	$post_type = 'page' === $kind ? 'page' : (string) wpcom_ai_arg( $args, 'post_type', 'post' );
	if ( '' === $post_type ) {
		$post_type = 'post';
	}
	$status = (string) wpcom_ai_arg( $args, 'status', 'draft' );
	if ( ! in_array( $status, array( 'draft', 'publish', 'pending', 'private' ), true ) ) {
		wpcom_ai_fail( 'status 仅支持 draft / publish / pending / private', array( 'code' => 'bad_args' ) );
	}
	$type_obj = wpcom_ai_require_post_type( $post_type, $status );

	// 正文清洗规则与 REST 一致：无 unfiltered_html 时过 kses。
	$content = (string) wpcom_ai_arg( $args, 'content', '' );
	$excerpt = (string) wpcom_ai_arg( $args, 'excerpt', '' );
	if ( ! current_user_can( 'unfiltered_html' ) ) {
		$content = wp_kses_post( $content );
		$excerpt = wp_kses_post( $excerpt );
	}

	$parent = (int) wpcom_ai_arg( $args, 'parent', 0 );
	if ( $parent ) {
		if ( ! get_post( $parent ) ) {
			wpcom_ai_fail( "父级 {$parent} 不存在", array( 'code' => 'not_found' ) );
		}
		if ( ! current_user_can( 'edit_post', $parent ) ) {
			wpcom_ai_fail( "无权把内容挂到 {$parent} 下", array( 'code' => 'forbidden' ) );
		}
	}

	$slug = sanitize_title( (string) wpcom_ai_arg( $args, 'slug', '' ) );

	$templates = array();
	$template  = '';
	if ( 'page' === $kind ) {
		$templates = wp_get_theme()->get_page_templates( null, 'page' );
		$template  = (string) wpcom_ai_arg( $args, 'template', '' );
		if ( 'visual' === $template ) {
			$template = wpcom_ai_visual_template_file( $templates );
			if ( '' === $template ) {
				wpcom_ai_fail(
					'当前主题没有「可视化编辑器」页面模板',
					array( 'code' => 'no_visual_template', 'templates' => $templates )
				);
			}
		}
		if ( '' !== $template && 'default' !== $template && ! isset( $templates[ $template ] ) ) {
			wpcom_ai_fail(
				"页面模板 {$template} 不可用",
				array( 'code' => 'bad_template', 'templates' => $templates )
			);
		}
	}

	$warnings    = array();
	$tax_assign  = wpcom_ai_normalize_tax_input( $args, $post_type, $warnings );

	// 设置选项（自定义字段）。
	$settings   = wpcom_ai_arg( $args, 'settings', null );
	$set_values = array();
	if ( is_array( $settings ) && $settings ) {
		$set_errors = array();
		$set_values = wpcom_ai_validate_settings( $settings, $set_errors );
		if ( $set_errors ) {
			wpcom_ai_fail( '设置选项校验未通过', array( 'code' => 'validation_failed', 'errors' => array_slice( $set_errors, 0, 30 ) ) );
		}
	}
	wpcom_ai_require_visual_settings( 0, $set_values );

	// 缩略图。
	$thumbnail = (int) wpcom_ai_arg( $args, 'thumbnail', 0 );
	if ( $thumbnail ) {
		$att = get_post( $thumbnail );
		if ( ! $att || 'attachment' !== $att->post_type ) {
			wpcom_ai_fail( "附件 {$thumbnail} 不存在或不是媒体", array( 'code' => 'bad_args' ) );
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			wpcom_ai_fail( '设置缩略图需要 upload_files 能力', array( 'code' => 'forbidden' ) );
		}
	}

	$payload = array(
		'kind'       => $kind,
		'post_type'  => $post_type,
		'title'      => $title,
		'content'    => $content,
		'excerpt'    => $excerpt,
		'status'     => $status,
		'slug'       => $slug,
		'parent'     => $parent,
		'template'   => $template,
		'taxonomies' => $tax_assign,
		'settings'   => $settings,
		'thumbnail'  => $thumbnail,
	);
	$target = 'create:' . $post_type;

	if ( $dry_run ) {
		wpcom_ai_ok(
			array(
				'dry_run'     => true,
				'kind'        => $kind,
				'plan'        => array(
					'post_type'  => $post_type,
					'title'      => $title,
					'status'     => $status,
					'slug'       => $slug,
					'parent'     => $parent,
					'template'   => $template,
					'taxonomies' => $tax_assign,
					'settings'   => $set_values,
					'thumbnail'  => $thumbnail,
					'content_len'=> strlen( $content ),
				),
				'templates'   => $templates,
				'warnings'    => $warnings,
				'plan_token'  => wpcom_ai_plan_issue( 'create-content', $target, $payload ),
				'message'     => 'dry-run 未创建。把计划展示给用户确认后，带同一 plan_token、dry_run=false、confirmed=true 重新调用。',
				'next_step'   => 'page' === $kind && '' !== $template
					? '创建成功后用 update-page-modules 写模块树（新页面 base_revision 传空串）。'
					: '',
			)
		);
	}

	if ( ! $confirmed ) {
		wpcom_ai_fail( '创建需要 confirmed=true', array( 'code' => 'not_confirmed' ) );
	}
	wpcom_ai_plan_verify( 'create-content', $target, $payload, wpcom_ai_arg( $args, 'plan_token', '' ) );

	$postarr = array(
		'post_type'    => $post_type,
		'post_status'  => $status,
		'post_title'   => sanitize_text_field( $title ),
		'post_content' => $content,
		'post_excerpt' => $excerpt,
		'post_parent'  => $parent,
	);
	if ( '' !== $slug ) {
		$postarr['post_name'] = $slug;
	}
	if ( '' !== $template ) {
		$postarr['page_template'] = $template;
	}

	$post_id = wp_insert_post( wp_slash( $postarr ), true, true );
	if ( is_wp_error( $post_id ) ) {
		wpcom_ai_fail( $post_id->get_error_message(), array( 'code' => $post_id->get_error_code() ) );
	}
	$post_id = (int) $post_id;
	try {
		wpcom_ai_require_settings_meta( 'post', get_post( $post_id ), $set_values );
	} catch ( WPCOM_AI_Response $e ) {
		wp_delete_post( $post_id, true );
		throw $e;
	}

	$write_errors = array();
	foreach ( $tax_assign as $tax => $terms ) {
		$assigned = wp_set_object_terms( $post_id, $terms, $tax );
		if ( is_wp_error( $assigned ) ) {
			$write_errors[] = "分类 {$tax} 挂载失败：" . $assigned->get_error_message();
		}
	}
	if ( $thumbnail && ! set_post_thumbnail( $post_id, $thumbnail ) ) {
		$write_errors[] = '特色图设置失败';
	}
	if ( $set_values ) {
		$write_errors = array_merge( $write_errors, wpcom_ai_write_settings( 'post', $post_id, $set_values ) );
	}
	if ( $write_errors ) {
		wp_delete_post( $post_id, true );
		wpcom_ai_fail( '内容创建后的数据处理失败，已删除新建文章', array( 'code' => 'write_failed', 'errors' => $write_errors ) );
	}

	$snapshot = array_merge( $payload, array( 'post_name' => (string) get_post_field( 'post_name', $post_id ) ) );
	$backup_id = wpcom_ai_make_backup(
		'created',
		$snapshot,
		array( 'object_type' => 'post', 'object_id' => $post_id, 'rollback' => 'delete' )
	);

	wpcom_ai_audit_log(
		array(
			'tool'         => 'create-content',
			'action'       => 'create',
			'post_id'      => $post_id,
			'target'       => $post_type,
			'payload_hash' => wpcom_ai_payload_hash( $payload ),
			'backup_id'    => $backup_id,
			'result'       => 'ok',
			'detail'       => array(
				'title'  => $title,
				'status' => $status,
			),
		)
	);

	wpcom_ai_flush_page_caches( $post_id );

	wpcom_ai_ok(
		array(
			'dry_run'     => false,
			'created'     => true,
			'kind'        => $kind,
			'id'          => $post_id,
			'title'       => $title,
			'status'      => $status,
			'post_type'   => $post_type,
			'template'    => $template,
			'link'        => get_permalink( $post_id ),
			'warnings'    => $warnings,
			'backup_id'   => $backup_id,
			'restore_hint'=> "回滚（删除本条）：restore-backup（backup_id={$backup_id}，先 dry_run=true，再带 plan_token、dry_run=false、confirmed=true）",
			'next_step'   => 'page' === $kind && '' !== $template
				? '用 update-page-modules 写模块树：post_id=' . $post_id . '，base_revision 传空串。'
				: '',
		)
	);
}

/**
 * 备份一个设置键；独立多值 meta 保留全部数据库原值。
 */
function wpcom_ai_snapshot_setting( $type, $object_id, $key ) {
	if ( wpcom_ai_is_routed_meta_key( $key, $type ) ) {
		return wpcom_ai_read_setting( $type, $object_id, $key );
	}
	$values = wpcom_ai_raw_meta_values( $type, $object_id, $key );
	$out    = array(
		'exists' => ! empty( $values ),
		'value'  => 1 === count( $values ) ? $values[0] : null,
	);
	if ( count( $values ) > 1 ) {
		$out['values'] = $values;
	}
	return $out;
}

/**
 * 为设置字段写入建备份：记录各键写前是否存在及其原值。
 *
 * @return string backup_id。
 */
function wpcom_ai_backup_settings( $type, $object_id, $values, $taxonomy = '', $tax_prev = null ) {
	$prev = array();
	foreach ( array_keys( $values ) as $key ) {
		$prev[ $key ] = wpcom_ai_snapshot_setting( $type, $object_id, $key );
	}

	$meta = array( 'object_type' => $type, 'object_id' => $object_id, 'taxonomy' => $taxonomy );
	if ( null !== $tax_prev ) {
		$meta['taxonomies'] = $tax_prev;
	}

	return wpcom_ai_make_backup( 'settings', $prev, $meta );
}

/**
 * 删除设置字段。
 *
 * 按设置键的存储方式删除字段，并检查删除结果。
 *
 * @return string[] 删除错误列表。
 *
 * @param string $type      post | term。
 * @param int    $object_id 对象 ID。
 * @param array  $keys      meta 键列表。
 */
function wpcom_ai_delete_settings( $type, $object_id, $keys ) {
	$errors = array();
	foreach ( $keys as $key ) {
		$key = (string) $key;
		if ( wpcom_ai_is_routed_meta_key( $key, $type ) ) {
			if ( 'term' === $type ) {
				update_term_meta( $object_id, $key, '' );
			} else {
				update_post_meta( $object_id, $key, '' );
			}
		} elseif ( 'term' === $type ) {
			delete_term_meta( $object_id, $key );
		} else {
			delete_post_meta( $object_id, $key );
		}
		wp_cache_delete( $object_id, $type . '_meta' );
		if ( wpcom_ai_read_setting( $type, $object_id, $key )['exists'] ) {
			$errors[] = "字段 {$key} 删除失败";
		}
	}
	return $errors;
}

/**
 * 新建分类项。
 */
function wpcom_ai_create_term( $args, $dry_run, $confirmed ) {
	$name = trim( (string) wpcom_ai_arg( $args, 'name', '' ) );
	if ( '' === $name ) {
		$name = trim( (string) wpcom_ai_arg( $args, 'title', '' ) );
	}
	if ( '' === $name ) {
		wpcom_ai_fail( 'kind=term 需要 name', array( 'code' => 'bad_args' ) );
	}

	$taxonomy = (string) wpcom_ai_arg( $args, 'taxonomy', 'category' );
	if ( '' === $taxonomy ) {
		$taxonomy = 'category';
	}
	if ( ! taxonomy_exists( $taxonomy ) ) {
		wpcom_ai_fail(
			"分类法 {$taxonomy} 不存在",
			array( 'code' => 'bad_taxonomy', 'available' => get_taxonomies( array( 'public' => true ), 'names' ) )
		);
	}
	$tax_obj = wpcom_ai_require_manage_terms( $taxonomy );

	$parent = (int) wpcom_ai_arg( $args, 'parent', 0 );
	if ( $parent ) {
		if ( ! $tax_obj->hierarchical ) {
			wpcom_ai_fail( "分类法 {$taxonomy} 不支持层级，不能指定 parent", array( 'code' => 'bad_args' ) );
		}
		$pt = get_term( $parent, $taxonomy );
		if ( ! $pt || is_wp_error( $pt ) ) {
			wpcom_ai_fail( "父级分类项 {$parent} 不存在", array( 'code' => 'not_found' ) );
		}
	}

	$description = (string) wpcom_ai_arg( $args, 'description', '' );
	if ( ! current_user_can( 'unfiltered_html' ) ) {
		$description = wp_filter_post_kses( $description );
	}
	$slug = sanitize_title( (string) wpcom_ai_arg( $args, 'slug', '' ) );

	$settings   = wpcom_ai_arg( $args, 'settings', null );
	$set_values = array();
	if ( is_array( $settings ) && $settings ) {
		$set_errors = array();
		$set_values = wpcom_ai_validate_settings( $settings, $set_errors );
		if ( $set_errors ) {
			wpcom_ai_fail( '分类设置校验未通过', array( 'code' => 'validation_failed', 'errors' => array_slice( $set_errors, 0, 30 ) ) );
		}
	}

	$existing = term_exists( $name, $taxonomy, $parent );
	if ( ! $existing && '' !== $slug ) {
		$existing = term_exists( $slug, $taxonomy, $parent );
	}
	$existing_id = $existing ? (int) $existing['term_id'] : 0;

	$payload = array(
		'kind'        => 'term',
		'taxonomy'    => $taxonomy,
		'name'        => $name,
		'description' => $description,
		'slug'        => $slug,
		'parent'      => $parent,
		'settings'    => $settings,
	);
	$target = 'create:term:' . $taxonomy;

	if ( $dry_run ) {
		wpcom_ai_ok(
			array(
				'dry_run'    => true,
				'kind'       => 'term',
				'plan'       => array(
					'taxonomy'    => $taxonomy,
					'name'        => $name,
					'slug'        => $slug,
					'parent'      => $parent,
					'description' => $description,
					'settings'    => $set_values,
				),
				'exists'     => $existing_id,
				'taxonomies' => get_taxonomies( array( 'public' => true ), 'names' ),
				'plan_token' => wpcom_ai_plan_issue( 'create-content', $target, $payload ),
				'message'    => $existing_id
					? "同名分类项已存在（term_id={$existing_id}），正式调用将直接返回它而不重复创建。"
					: 'dry-run 未创建。把计划展示给用户确认后，带同一 plan_token、dry_run=false、confirmed=true 重新调用。',
			)
		);
	}

	if ( ! $confirmed ) {
		wpcom_ai_fail( '创建需要 confirmed=true', array( 'code' => 'not_confirmed' ) );
	}
	wpcom_ai_plan_verify( 'create-content', $target, $payload, wpcom_ai_arg( $args, 'plan_token', '' ) );

	if ( $existing_id ) {
		if ( $set_values ) {
			wpcom_ai_require_term( $existing_id, $taxonomy, 'edit_term' );
			wpcom_ai_require_settings_meta( 'term', get_term( $existing_id, $taxonomy ), $set_values );
			$backup_id    = wpcom_ai_backup_settings( 'term', $existing_id, $set_values, $taxonomy );
			$write_errors = wpcom_ai_write_settings( 'term', $existing_id, $set_values );
			if ( $write_errors ) {
				wpcom_ai_fail( '分类设置写入失败，可使用备份回滚', array( 'code' => 'write_failed', 'errors' => $write_errors, 'backup_id' => $backup_id ) );
			}
			wpcom_ai_audit_log(
				array(
					'tool'         => 'create-content',
					'action'       => 'write',
					'target'       => 'term:' . $taxonomy,
					'payload_hash' => wpcom_ai_payload_hash( $payload ),
					'backup_id'    => $backup_id,
					'result'       => 'ok',
					'detail'       => array( 'term_id' => $existing_id, 'reused' => true ),
				)
			);
			wpcom_ai_ok(
				array(
					'dry_run'      => false,
					'created'      => false,
					'reused'       => true,
					'kind'         => 'term',
					'id'           => $existing_id,
					'taxonomy'     => $taxonomy,
					'name'         => $name,
					'backup_id'    => $backup_id,
					'restore_hint' => "回滚设置：restore-backup（backup_id={$backup_id}，先 dry_run=true，再带 plan_token、dry_run=false、confirmed=true）",
					'message'      => '同名分类项已存在，未重复创建；设置选项已写入。',
				)
			);
		}
		wpcom_ai_ok(
			array(
				'dry_run' => false,
				'created' => false,
				'reused'  => true,
				'kind'    => 'term',
				'id'      => $existing_id,
				'taxonomy'=> $taxonomy,
				'name'    => $name,
				'message' => '同名分类项已存在，未重复创建。',
			)
		);
	}

	$term_args = array( 'description' => $description );
	if ( $parent ) {
		$term_args['parent'] = $parent;
	}
	if ( '' !== $slug ) {
		$term_args['slug'] = $slug;
	}

	$result = wp_insert_term( $name, $taxonomy, $term_args );
	if ( is_wp_error( $result ) ) {
		wpcom_ai_fail( $result->get_error_message(), array( 'code' => $result->get_error_code() ) );
	}
	$term_id = (int) $result['term_id'];
	try {
		wpcom_ai_require_settings_meta( 'term', get_term( $term_id, $taxonomy ), $set_values );
	} catch ( WPCOM_AI_Response $e ) {
		wp_delete_term( $term_id, $taxonomy );
		throw $e;
	}

	if ( $set_values ) {
		$write_errors = wpcom_ai_write_settings( 'term', $term_id, $set_values );
		if ( $write_errors ) {
			wp_delete_term( $term_id, $taxonomy );
			wpcom_ai_fail( '分类设置写入失败，已删除新建分类项', array( 'code' => 'write_failed', 'errors' => $write_errors ) );
		}
	}

	$backup_id = wpcom_ai_make_backup(
		'created',
		$payload,
		array( 'object_type' => 'term', 'object_id' => $term_id, 'taxonomy' => $taxonomy, 'rollback' => 'delete' )
	);

	wpcom_ai_audit_log(
		array(
			'tool'         => 'create-content',
			'action'       => 'create',
			'target'       => 'term:' . $taxonomy,
			'payload_hash' => wpcom_ai_payload_hash( $payload ),
			'backup_id'    => $backup_id,
			'result'       => 'ok',
			'detail'       => array( 'term_id' => $term_id, 'name' => $name ),
		)
	);

	$link = get_term_link( $term_id, $taxonomy );

	wpcom_ai_ok(
		array(
			'dry_run'      => false,
			'created'      => true,
			'kind'         => 'term',
			'id'           => $term_id,
			'taxonomy'     => $taxonomy,
			'name'         => $name,
			'link'         => is_wp_error( $link ) ? '' : $link,
			'backup_id'    => $backup_id,
			'restore_hint' => "回滚（删除本分类项）：restore-backup（backup_id={$backup_id}，先 dry_run=true，再带 plan_token、dry_run=false、confirmed=true）",
		)
	);
}

/**
 * 计算对象设置及分类关系的 revision。
 *
 * @param string $type      post | term。
 * @param int    $object_id 对象 ID。
 * @return string
 */
function wpcom_ai_settings_revision( $type, $object_id ) {
	$meta  = 'term' === $type ? get_term_meta( $object_id ) : get_post_meta( $object_id );
	$terms = array();
	if ( 'post' === $type ) {
		$post = get_post( $object_id );
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$ids = wp_get_object_terms( $object_id, $taxonomy, array( 'fields' => 'ids' ) );
			$terms[ $taxonomy ] = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
		}
	}
	return sha1( (string) wp_json_encode(
		array(
			'meta'      => $meta,
			'aggregate' => wpcom_ai_raw_meta( $type, $object_id, '_wpcom_metas' ),
			'terms'     => $terms,
		)
	) );
}

/**
 * update_settings — 修改文章/页面/分类项的自定义字段与分类挂载。
 *
 * args: post_id 或 term_id+taxonomy, settings={key:value},
 *       categories/tags/taxonomies（post 目标）, dry_run / confirmed / plan_token
 * settings 键名即真实 meta 键，传 null 删除该键。
 * 调用需要目标对象的 edit_post 或 edit_term 权限。
 */
function wpcom_ai_tool_update_settings( $args ) {
	wpcom_ai_require_framework();

	$post_id = (int) wpcom_ai_arg( $args, 'post_id', 0 );
	$term_id = (int) wpcom_ai_arg( $args, 'term_id', 0 );

	if ( $post_id && $term_id ) {
		wpcom_ai_fail( 'post_id 与 term_id 二选一', array( 'code' => 'bad_args' ) );
	}

	$settings = wpcom_ai_arg( $args, 'settings', array() );
	if ( ! is_array( $settings ) ) {
		wpcom_ai_fail( 'settings 必须是 {key: value} 映射，值为 null 表示删除该键', array( 'code' => 'bad_args' ) );
	}
	$dry_run   = (bool) wpcom_ai_arg( $args, 'dry_run', true );
	$confirmed = (bool) wpcom_ai_arg( $args, 'confirmed', false );

	// 解析目标对象、面板与权限。
	if ( $term_id ) {
		$taxonomy = (string) wpcom_ai_arg( $args, 'taxonomy', '' );
		$term     = wpcom_ai_require_term( $term_id, $taxonomy );
		$type    = 'term';
		$obj_id  = $term_id;
		$panel   = 'taxonomy';
		$tax_arg = $term->taxonomy;
		$target  = 'term_settings:' . $term->taxonomy . ':' . $term_id;
	} else {
		if ( ! $post_id ) {
			wpcom_ai_fail( '需要 post_id 或 term_id', array( 'code' => 'bad_args' ) );
		}
		$post = wpcom_ai_require_post( $post_id );
		$type    = 'post';
		$obj_id  = $post_id;
		$panel   = 'page' === $post->post_type ? 'page' : 'post';
		$tax_arg = '';
		$target  = 'post_settings:' . $post_id;
	}

	$errors  = array();
	$writes  = array();
	$deletes = array();
	$diff    = array();

	$current_revision = wpcom_ai_settings_revision( $type, $obj_id );
	$base_revision    = (string) wpcom_ai_arg( $args, 'base_revision', '' );
	if ( ! $dry_run && '' === $base_revision ) {
		wpcom_ai_fail( '正式写入需要 base_revision，请先 dry_run 获取目标对象版本', array( 'code' => 'revision_required', 'current_revision' => $current_revision ) );
	}
	if ( ! $dry_run && $current_revision !== $base_revision ) {
		wpcom_ai_fail( '目标对象已被他人修改，请重新 dry_run', array( 'code' => 'revision_mismatch', 'current_revision' => $current_revision ) );
	}
	if ( 'post' === $type ) {
		wpcom_ai_require_visual_settings( $obj_id, $settings );
	}

	// 分类挂载（仅 post 目标）：categories / tags / taxonomies，语义同 create-content。
	$tax_assign = array();
	$tax_keys   = array();
	$tax_warnings = array();
	if ( 'post' === $type ) {
		$tax_keys = array_filter( array( 'categories', 'tags', 'taxonomies' ), function ( $k ) use ( $args ) {
			return array_key_exists( $k, $args ) && null !== $args[ $k ];
		} );
		if ( $tax_keys ) {
			$tax_assign = wpcom_ai_normalize_tax_input( $args, $post ? $post->post_type : '', $tax_warnings );
		}
	}

	foreach ( $settings as $key => $value ) {
		$key = (string) $key;
		if ( '' === $key || in_array( $key, array( '_wpcom_metas', '_page_modules' ), true ) || WPCOM_AI_Sanitizer::is_protected_key( $key ) ) {
			$errors[] = "字段 \"{$key}\" 不可写；内部结构请使用对应的专用工具";
			continue;
		}
		if ( 'wpcom_css' === $key && null !== $value ) {
			if ( ! is_string( $value ) ) {
				$errors[] = '字段 "wpcom_css" 需要 CSS 字符串';
				continue;
			}
			$errors = array_merge( $errors, wpcom_ai_validate_css( $value ) );
		}
		wpcom_ai_require_meta_write( $type, 'post' === $type ? $post : $term, $key );
		$current = wpcom_ai_read_setting( $type, $obj_id, $key );
		$cur     = $current['exists'] ? $current['value'] : null;

		if ( null === $value ) {
			$deletes[] = $key;
		} else {
			$writes[ $key ] = $value;
		}
		$diff[] = array(
			'field' => $key,
			'title' => $key,
			'old'   => WPCOM_AI_Sanitizer::clean( $cur, 1 ),
			'new'   => null === $value ? null : WPCOM_AI_Sanitizer::clean( $value, 1 ),
		);
	}

	if ( ! $settings && ! $tax_assign && ! $tax_keys ) {
		wpcom_ai_fail( '缺少要写入的内容：settings 或 categories/tags/taxonomies 至少给一项', array( 'code' => 'bad_args' ) );
	}

	if ( $errors ) {
		wpcom_ai_fail( '校验未通过，已阻止写入', array( 'code' => 'validation_failed', 'errors' => array_slice( $errors, 0, 30 ) ) );
	}

	$payload = array(
		'type'       => $type,
		'id'         => $obj_id,
		'taxonomy'   => $tax_arg,
		'settings'   => $settings,
		'taxonomies' => $tax_assign,
	);

	if ( $dry_run ) {
		wpcom_ai_ok(
			array(
				'dry_run'     => true,
				'type'        => $type,
				'id'          => $obj_id,
				'panel'       => $panel,
				'diff'        => $diff,
				'base_revision' => $current_revision,
				'taxonomies'  => $tax_assign,
				'warnings'    => $tax_warnings,
				'plan_token'  => wpcom_ai_plan_issue( 'update-settings', $target, $payload ),
				'message'     => 'dry-run 未写入。把 diff 展示给用户确认后，带同一 plan_token、dry_run=false、confirmed=true 重新调用。',
			)
		);
	}
	if ( ! $confirmed ) {
		wpcom_ai_fail( '正式写入需要 confirmed=true', array( 'code' => 'not_confirmed' ) );
	}
	wpcom_ai_plan_verify( 'update-settings', $target, $payload, wpcom_ai_arg( $args, 'plan_token', '' ) );

	// 分类挂载写前快照（回滚时还原）。
	$tax_prev = array();
	foreach ( array_keys( $tax_assign ) as $tax ) {
		$ids = wp_get_object_terms( $obj_id, $tax, array( 'fields' => 'ids' ) );
		$tax_prev[ $tax ] = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
	}

	$backup_id    = wpcom_ai_backup_settings( $type, $obj_id, $writes + array_fill_keys( $deletes, null ), $tax_arg, $tax_prev );
	$write_errors = array();
	if ( $writes ) {
		$write_errors = wpcom_ai_write_settings( $type, $obj_id, $writes );
	}
	if ( $deletes ) {
		$write_errors = array_merge( $write_errors, wpcom_ai_delete_settings( $type, $obj_id, $deletes ) );
	}
	foreach ( $tax_assign as $tax => $terms ) {
		$assigned = wp_set_object_terms( $obj_id, $terms, $tax );
		if ( is_wp_error( $assigned ) ) {
			$write_errors[] = "分类 {$tax} 挂载失败：" . $assigned->get_error_message();
		}
	}
	if ( $write_errors ) {
		wpcom_ai_audit_log(
			array(
				'tool' => 'update-settings', 'action' => 'write', 'post_id' => 'post' === $type ? $obj_id : 0,
				'target' => 'term' === $type ? 'term:' . $tax_arg : 'post:' . $obj_id,
				'payload_hash' => wpcom_ai_payload_hash( $payload ), 'backup_id' => $backup_id,
				'result' => 'failed', 'detail' => array( 'errors' => $write_errors ),
			)
		);
		wpcom_ai_fail( '部分数据写入失败，可使用备份回滚', array( 'code' => 'write_failed', 'errors' => $write_errors, 'backup_id' => $backup_id ) );
	}

	if ( 'post' === $type ) {
		wpcom_ai_flush_page_caches( $obj_id );
	}

	wpcom_ai_audit_log(
		array(
			'tool'         => 'update-settings',
			'action'       => 'write',
			'post_id'      => 'post' === $type ? $obj_id : 0,
			'target'       => 'term' === $type ? 'term:' . $tax_arg : 'post:' . $obj_id,
			'payload_hash' => wpcom_ai_payload_hash( $payload ),
			'backup_id'    => $backup_id,
			'result'       => 'ok',
			'detail'       => array( 'keys' => array_keys( $settings ), 'taxonomies' => array_keys( $tax_assign ), 'type' => $type, 'id' => $obj_id ),
		)
	);

	wpcom_ai_ok(
		array(
			'dry_run'      => false,
			'written'      => true,
			'type'         => $type,
			'id'           => $obj_id,
			'change_count' => count( $diff ),
			'diff'         => $diff,
			'taxonomies'   => $tax_assign,
			'warnings'     => $tax_warnings,
			'backup_id'    => $backup_id,
			'restore_hint' => "回滚：restore-backup（backup_id={$backup_id}，先 dry_run=true，再带 plan_token、dry_run=false、confirmed=true）",
			'follow_up'    => '若站点开启了静态缓存，请提醒用户清缓存后再验证前台。',
		)
	);
}
