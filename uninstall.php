<?php
/**
 * WPCOM AI Bridge — 卸载清理
 *
 * 删除插件时清理自动备份、计划令牌、审计表、媒体来源标记与版本/模式记录。
 * 不触碰主题设置、页面模块等站点内容数据。
 *
 * @package WPCOM_AI_Bridge
 */

// 仅在 WordPress 卸载流程中执行。
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// 删除自动备份（option 前缀 wpcom_ai_backup_）。
$like = $wpdb->esc_like( 'wpcom_ai_backup_' ) . '%';
$names = $wpdb->get_col(
	$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like )
);
if ( is_array( $names ) ) {
	foreach ( $names as $name ) {
		delete_option( $name );
	}
}

// 计划令牌（transient，含对象缓存站点）。
$plan_like = $wpdb->esc_like( '_transient_wpcom_ai_plan_' ) . '%';
$plan_names = $wpdb->get_col(
	$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $plan_like )
);
if ( is_array( $plan_names ) ) {
	foreach ( $plan_names as $name ) {
		delete_option( $name );
	}
}
$plan_timeout_like = $wpdb->esc_like( '_transient_timeout_wpcom_ai_plan_' ) . '%';
$plan_timeouts = $wpdb->get_col(
	$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $plan_timeout_like )
);
if ( is_array( $plan_timeouts ) ) {
	foreach ( $plan_timeouts as $name ) {
		delete_option( $name );
	}
}

// 计划令牌 option 与速率计数。
$plan_option_like = $wpdb->esc_like( 'wpcom_ai_plan_' ) . '%';
$plan_options = $wpdb->get_col(
	$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $plan_option_like )
);
foreach ( (array) $plan_options as $name ) {
	delete_option( $name );
}
$rate_like = $wpdb->esc_like( '_transient_wpcom_ai_plan_rate_' ) . '%';
$rate_names = $wpdb->get_col(
	$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $rate_like )
);
foreach ( (array) $rate_names as $name ) {
	delete_option( $name );
}
$rate_timeout_like = $wpdb->esc_like( '_transient_timeout_wpcom_ai_plan_rate_' ) . '%';
$rate_timeouts = $wpdb->get_col(
	$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $rate_timeout_like )
);
foreach ( (array) $rate_timeouts as $name ) {
	delete_option( $name );
}

// 媒体来源标记（_wpcom_ai_source，插件写入的 postmeta）。
delete_post_meta_by_key( '_wpcom_ai_source' );

// 审计表。
$audit_table = $wpdb->prefix . 'wpcom_ai_audit';
$wpdb->query( "DROP TABLE IF EXISTS {$audit_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

// 版本与模式记录。
delete_option( 'wpcom_ai_bridge_version' );
delete_option( 'wpcom_ai_bridge_mode' );
delete_option( 'wpcom_ai_audit_db_version' );

// 注册的字段定义（wpcom_ai_observed_{user}_{hash}）。
$observed_like = $wpdb->esc_like( 'wpcom_ai_observed_' ) . '%';
$observed_names = $wpdb->get_col(
	$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $observed_like )
);
if ( is_array( $observed_names ) ) {
	foreach ( $observed_names as $name ) {
		delete_option( $name );
	}
}
