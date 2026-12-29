<?php
/**
 * 通过 GitHub Releases 接入 WordPress 原生插件更新。
 *
 * @package WPCOM_AI_Bridge
 */

defined( 'ABSPATH' ) || exit;

class WPCOM_AI_Updater {

	const REPOSITORY = 'wpcom-cn/wpcom-ai-bridge';
	const REPOSITORY_URL = 'https://github.com/wpcom-cn/wpcom-ai-bridge';
	const PLUGIN_BASENAME = 'wpcom-ai-bridge/wpcom-ai-bridge.php';
	const CACHE_KEY = 'wpcom_ai_bridge_github_release';
	const CACHE_TTL = 43200;

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_information' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'validate_package' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ), 10, 2 );
		add_action( 'deleted_site_transient', array( __CLASS__, 'refresh_cache' ) );
	}

	public static function refresh_cache( $transient ) {
		if ( 'update_plugins' === $transient ) {
			delete_site_transient( self::CACHE_KEY );
		}
	}

	public static function check_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$release = self::latest_release();
		if ( ! $release ) {
			return $transient;
		}

		$item = self::update_item( $release );
		if ( version_compare( $release['version'], WPCOM_AI_BRIDGE_VERSION, '>' ) ) {
			$transient->response[ self::PLUGIN_BASENAME ] = $item;
		} else {
			$transient->no_update[ self::PLUGIN_BASENAME ] = $item;
		}
		return $transient;
	}

	public static function plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || 'wpcom-ai-bridge' !== $args->slug ) {
			return $result;
		}
		$release = self::latest_release();
		if ( ! $release ) {
			return $result;
		}

		$changelog = ! empty( $release['body'] ) ? nl2br( esc_html( $release['body'] ) ) : '';
		return (object) array(
			'name'          => 'WPCOM AI Bridge',
			'slug'          => 'wpcom-ai-bridge',
			'version'       => $release['version'],
			'author'        => '<a href="https://www.wpcom.cn">WPCOM</a>',
			'homepage'      => self::REPOSITORY_URL,
			'requires'      => '6.4',
			'requires_php'  => '7.4',
			'download_link' => $release['package'],
			'last_updated'  => $release['published_at'],
			'sections'      => array(
				'description' => '为 AI 大模型提供 Themer 系主题的远程 MCP 接口。',
				'changelog'   => $changelog,
			),
		);
	}

	/**
	 * 本插件升级时只允许下载指定仓库的 Release ZIP。
	 *
	 * @param mixed  $reply      已有下载结果，false 表示继续默认下载。
	 * @param string $package    包地址。
	 * @param object $upgrader   升级器。
	 * @param array  $hook_extra 升级上下文。
	 * @return mixed
	 */
	public static function validate_package( $reply, $package, $upgrader, $hook_extra ) {
		if ( ! $upgrader instanceof Plugin_Upgrader || empty( $hook_extra['plugin'] ) || self::PLUGIN_BASENAME !== $hook_extra['plugin'] ) {
			return $reply;
		}
		if ( ! self::is_release_package( $package ) ) {
			return new WP_Error( 'wpcom_ai_invalid_update_package', '更新包地址不属于本插件的 GitHub Release' );
		}
		return $reply;
	}

	public static function clear_cache( $upgrader, $options ) {
		if ( ! $upgrader instanceof Plugin_Upgrader || empty( $options['action'] ) || 'update' !== $options['action'] || empty( $options['plugins'] ) ) {
			return;
		}
		if ( in_array( self::PLUGIN_BASENAME, (array) $options['plugins'], true ) ) {
			delete_site_transient( self::CACHE_KEY );
		}
	}

	private static function latest_release() {
		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && ! empty( $cached['version'] ) && ! empty( $cached['package'] ) ) {
			return $cached;
		}

		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WPCOM-AI-Bridge/' . WPCOM_AI_BRIDGE_VERSION . '; ' . home_url(),
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			return null;
		}

		$package = self::release_package_url( $data );
		if ( ! $package ) {
			return null;
		}
		$release = array(
			'version'      => ltrim( (string) $data['tag_name'], 'vV' ),
			'url'          => isset( $data['html_url'] ) ? esc_url_raw( $data['html_url'] ) : self::REPOSITORY_URL . '/releases',
			'package'      => $package,
			'body'         => isset( $data['body'] ) ? (string) $data['body'] : '',
			'published_at' => isset( $data['published_at'] ) ? (string) $data['published_at'] : '',
		);
		set_site_transient( self::CACHE_KEY, $release, self::CACHE_TTL );
		return $release;
	}

	private static function update_item( $release ) {
		return (object) array(
			'id'           => self::REPOSITORY_URL,
			'slug'         => 'wpcom-ai-bridge',
			'plugin'       => self::PLUGIN_BASENAME,
			'new_version'  => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'icons'        => array(),
			'banners'      => array(),
			'tested'       => '6.9',
			'requires'     => '6.4',
			'requires_php' => '7.4',
		);
	}

	private static function release_package_url( $release ) {
		foreach ( isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array() as $asset ) {
			if ( empty( $asset['name'] ) || 'wpcom-ai-bridge.zip' !== $asset['name'] || empty( $asset['browser_download_url'] ) ) {
				continue;
			}
			$url = esc_url_raw( $asset['browser_download_url'] );
			return self::is_release_package( $url ) ? $url : null;
		}
		return null;
	}

	private static function is_release_package( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || 'https' !== ( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) || 'github.com' !== ( isset( $parts['host'] ) ? $parts['host'] : '' ) ) {
			return false;
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '';
		return 1 === preg_match( '#^/' . self::REPOSITORY . '/releases/download/[^/]+/wpcom-ai-bridge\.zip$#', $path );
	}
}
