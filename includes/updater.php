<?php
/**
 * Ažuriranja preko GitHub Releases.
 *
 * Repozitorij se čita iz zaglavlja plugina ("Update URI: https://github.com/VLASNIK/REPO")
 * ili iz konstante CDM_GITHUB_REPO u wp-config.php ("vlasnik/repo").
 * Za privatni repozitorij u wp-config.php dodaj:
 *     define( 'CDM_GITHUB_TOKEN', 'github_pat_...' );
 *
 * Svaki release mora imati priloženu datoteku custom-document-manager.zip
 * (GitHub Action iz .github/workflows/release.yml je radi automatski).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CDM_Updater {

	const ASSET     = 'custom-document-manager.zip';
	const SLUG      = 'custom-document-manager';
	const CACHE     = 'cdm_gh_release';
	const ERROR     = 'cdm_gh_error';
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	private static $file;
	private static $basename;
	private static $repo = '';

	public static function init( $plugin_file ) {
		self::$file     = $plugin_file;
		self::$basename = plugin_basename( $plugin_file );
		self::$repo     = self::detect_repo();

		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'handle_manual_check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'manual_check_notice' ) );

		if ( ! self::$repo ) {
			return;
		}
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check_update' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'private_download' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 0 );
	}

	private static function detect_repo() {
		if ( defined( 'CDM_GITHUB_REPO' ) && preg_match( '#^[\w.-]+/[\w.-]+$#', CDM_GITHUB_REPO ) ) {
			return CDM_GITHUB_REPO;
		}
		$data = get_file_data( self::$file, array( 'uri' => 'Update URI' ) );
		if ( preg_match( '#^https://github\.com/([\w.-]+)/([\w.-]+?)/?$#', trim( $data['uri'] ), $m ) && $m[1] !== 'VLASNIK' ) {
			return $m[1] . '/' . $m[2];
		}
		return '';
	}

	private static function token() {
		return defined( 'CDM_GITHUB_TOKEN' ) ? (string) CDM_GITHUB_TOKEN : '';
	}

	private static function api_headers( $accept = 'application/vnd.github+json' ) {
		$h = array(
			'Accept'               => $accept,
			'User-Agent'           => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url(),
			'X-GitHub-Api-Version' => '2022-11-28',
		);
		if ( self::token() ) {
			$h['Authorization'] = 'Bearer ' . self::token();
		}
		return $h;
	}

	/** Zadnji release s GitHuba (keširano 6 h; greške 30 min da ne potrošimo API limit). */
	public static function release( $force = false ) {
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE );
			if ( is_array( $cached ) ) {
				return $cached ? $cached : null;
			}
		}

		$res = wp_remote_get(
			'https://api.github.com/repos/' . self::$repo . '/releases/latest',
			array( 'timeout' => 15, 'headers' => self::api_headers() )
		);
		$code = (int) wp_remote_retrieve_response_code( $res );

		if ( is_wp_error( $res ) || $code !== 200 ) {
			$msg = is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . $code;
			if ( $code === 404 ) {
				$msg .= self::token()
					? ' – repozitorij nije pronađen ili token nema pristup.'
					: ' – repozitorij ne postoji, nema nijednog releasea ili je privatan (dodaj CDM_GITHUB_TOKEN).';
			} elseif ( $code === 401 ) {
				$msg .= ' – token je neispravan ili istekao.';
			} elseif ( $code === 403 ) {
				$msg .= ' – dosegnut je GitHub API limit, pokušaj kasnije.';
			}
			set_site_transient( self::ERROR, $msg, 30 * MINUTE_IN_SECONDS );
			set_site_transient( self::CACHE, array(), 30 * MINUTE_IN_SECONDS );
			return null;
		}

		$data    = json_decode( wp_remote_retrieve_body( $res ), true );
		$package = '';
		foreach ( (array) ( isset( $data['assets'] ) ? $data['assets'] : array() ) as $asset ) {
			if ( isset( $asset['name'] ) && $asset['name'] === self::ASSET ) {
				// Privatni repo: preuzimanje ide preko API URL-a uz token.
				$package = self::token() ? $asset['url'] : $asset['browser_download_url'];
			}
		}
		if ( ! $package ) {
			set_site_transient( self::ERROR, 'Zadnji release nema priloženu datoteku ' . self::ASSET . '.', 30 * MINUTE_IN_SECONDS );
			set_site_transient( self::CACHE, array(), 30 * MINUTE_IN_SECONDS );
			return null;
		}

		$release = array(
			'version'   => ltrim( (string) $data['tag_name'], 'vV' ),
			'package'   => $package,
			'url'       => (string) $data['html_url'],
			'changelog' => (string) $data['body'],
			'date'      => (string) $data['published_at'],
		);
		delete_site_transient( self::ERROR );
		set_site_transient( self::CACHE, $release, self::CACHE_TTL );
		return $release;
	}

	/** Filter iz WP core-a: WordPress sam uspoređuje verzije i prikazuje obavijest. */
	public static function check_update( $update, $plugin_data, $plugin_file ) {
		if ( $plugin_file !== self::$basename ) {
			return $update;
		}
		$r = self::release();
		if ( ! $r ) {
			return $update;
		}
		$header = get_file_data( self::$file, array( 'req' => 'Requires at least', 'php' => 'Requires PHP' ) );
		return array(
			'slug'         => self::SLUG,
			'version'      => $r['version'],
			'url'          => $r['url'],
			'package'      => $r['package'],
			'requires'     => $header['req'],
			'requires_php' => $header['php'],
			'tested'       => get_bloginfo( 'version' ),
		);
	}

	/** Prozor "Prikaži detalje" s popisom promjena. */
	public static function plugin_info( $result, $action, $args ) {
		if ( $action !== 'plugin_information' || ! isset( $args->slug ) || $args->slug !== self::SLUG ) {
			return $result;
		}
		$r = self::release();
		if ( ! $r ) {
			return $result;
		}
		$data = get_plugin_data( self::$file, false, false );
		return (object) array(
			'name'          => $data['Name'],
			'slug'          => self::SLUG,
			'version'       => $r['version'],
			'author'        => '<a href="' . esc_url( $data['AuthorURI'] ) . '">' . esc_html( $data['Author'] ) . '</a>',
			'homepage'      => $data['PluginURI'],
			'requires'      => $data['RequiresWP'],
			'requires_php'  => $data['RequiresPHP'],
			'last_updated'  => $r['date'],
			'download_link' => $r['package'],
			'sections'      => array(
				'changelog'   => self::markdown( $r['changelog'] ),
				'description' => esc_html( $data['Description'] ),
			),
		);
	}

	/**
	 * Privatni repo: GitHub API preusmjerava na privremeni link bez autentikacije.
	 * Token šaljemo samo GitHubu, a datoteku preuzimamo s preusmjerenog linka.
	 */
	public static function private_download( $reply, $package, $upgrader ) {
		if ( strpos( (string) $package, 'https://api.github.com/repos/' . self::$repo . '/releases/assets/' ) !== 0 ) {
			return $reply;
		}
		$res = wp_remote_get( $package, array(
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => self::api_headers( 'application/octet-stream' ),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 300 && $code < 400 ) {
			if ( ! function_exists( 'download_url' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			return download_url( wp_remote_retrieve_header( $res, 'location' ), 300 );
		}
		if ( $code === 200 ) {
			if ( ! function_exists( 'wp_tempnam' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$tmp = wp_tempnam( self::ASSET );
			file_put_contents( $tmp, wp_remote_retrieve_body( $res ) ); // phpcs:ignore
			return $tmp;
		}
		return new WP_Error( 'cdm_download', 'Preuzimanje s GitHuba nije uspjelo (HTTP ' . $code . ').' );
	}

	public static function flush() {
		delete_site_transient( self::CACHE );
		delete_site_transient( self::ERROR );
	}

	/* ---------------- Gumb "Provjeri ažuriranja" na popisu dodataka ---------------- */

	public static function row_meta( $links, $file ) {
		if ( $file !== self::$basename || ! current_user_can( 'update_plugins' ) ) {
			return $links;
		}
		if ( ! self::$repo ) {
			$links[] = '<span style="color:#b32d2e">Ažuriranja isključena: u zaglavlju plugina upiši GitHub repozitorij (Update URI).</span>';
			return $links;
		}
		$links[] = sprintf(
			'<a href="%s">Provjeri ažuriranja</a>',
			esc_url( wp_nonce_url( admin_url( 'plugins.php?cdm_check_update=1' ), 'cdm_check_update' ) )
		);
		$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener">GitHub</a>', esc_url( 'https://github.com/' . self::$repo ) );
		$err = get_site_transient( self::ERROR );
		if ( $err ) {
			$links[] = '<span style="color:#b32d2e">Provjera ažuriranja: ' . esc_html( $err ) . '</span>';
		}
		return $links;
	}

	public static function handle_manual_check() {
		if ( empty( $_GET['cdm_check_update'] ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		check_admin_referer( 'cdm_check_update' );
		self::flush();
		self::release( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'plugins.php?cdm_checked=1' ) );
		exit;
	}

	public static function manual_check_notice() {
		if ( empty( $_GET['cdm_checked'] ) ) {
			return;
		}
		$err = get_site_transient( self::ERROR );
		$r   = get_site_transient( self::CACHE );
		if ( $err ) {
			echo '<div class="notice notice-error is-dismissible"><p><strong>Lynxdocs Document Manager:</strong> ' . esc_html( $err ) . '</p></div>';
			return;
		}
		$current = get_file_data( self::$file, array( 'v' => 'Version' ) );
		if ( is_array( $r ) && $r && version_compare( $r['version'], $current['v'], '>' ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>Lynxdocs Document Manager:</strong> dostupna je verzija ' . esc_html( $r['version'] ) . '. Ažuriraj je u popisu ispod.</p></div>';
		} else {
			echo '<div class="notice notice-success is-dismissible"><p><strong>Lynxdocs Document Manager:</strong> imaš najnoviju verziju (' . esc_html( $current['v'] ) . ').</p></div>';
		}
	}

	/** Minimalni Markdown → HTML za opis releasea. */
	private static function markdown( $md ) {
		$out  = '';
		$list = false;
		foreach ( preg_split( '/\R/', (string) $md ) as $line ) {
			$line = rtrim( $line );
			$html = esc_html( $line );
			$html = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $html );
			$html = preg_replace( '/`(.+?)`/', '<code>$1</code>', $html );
			if ( preg_match( '/^\s*[-*]\s+(.*)$/', $html, $m ) ) {
				$out .= ( $list ? '' : '<ul>' ) . '<li>' . $m[1] . '</li>';
				$list = true;
				continue;
			}
			if ( $list ) {
				$out .= '</ul>';
				$list = false;
			}
			if ( preg_match( '/^#{1,6}\s+(.*)$/', $html, $m ) ) {
				$out .= '<h4>' . $m[1] . '</h4>';
			} elseif ( $html !== '' ) {
				$out .= '<p>' . $html . '</p>';
			}
		}
		return $out . ( $list ? '</ul>' : '' );
	}
}
