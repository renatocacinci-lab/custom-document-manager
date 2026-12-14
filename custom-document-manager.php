<?php
/**
 * Plugin Name:       Lynxdocs Document Manager
 * Description:       Jednostavno upravljanje dokumentima: kategorije, bulk upload (više datoteka odjednom, kao zasebni dokumenti ili kao jedan paket), brojač preuzimanja, uvoz iz WordPress Download Managera (WPDM) i shortcode [dokumenti] za prikaz.
 * Version:           1.4.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Lynx Digital
 * Author URI:        https://lynx-digital.net
 * Plugin URI:        https://lynx-digital.net/hr/rjesenja/lynxdocs-document-manager/
 * Text Domain:       cdm
 * Update URI:        https://github.com/renatocacinci-lab/custom-document-manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CDM_VERSION', '1.4.0' );
define( 'CDM_URL', plugin_dir_url( __FILE__ ) );

final class CDM_Plugin {

	const PT  = 'cdm_document';
	const TAX = 'cdm_category';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );

		// Admin.
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'wp_ajax_cdm_bulk_upload', array( __CLASS__, 'ajax_upload' ) );
		add_action( 'wp_ajax_cdm_create_category', array( __CLASS__, 'ajax_create_category' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_' . self::PT, array( __CLASS__, 'save_meta' ), 10, 2 );
		add_filter( 'manage_' . self::PT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::PT . '_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'category_filter' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'apply_category_filter' ) );

		// Frontend.
		add_action( 'template_redirect', array( __CLASS__, 'handle_download' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'frontend_assets' ) );
		add_shortcode( 'dokumenti', array( __CLASS__, 'shortcode' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Registracija tipa sadržaja i kategorija
	 * ------------------------------------------------------------------ */

	public static function register() {
		register_post_type(
			self::PT,
			array(
				'labels'          => array(
					'name'               => 'Dokumenti',
					'singular_name'      => 'Dokument',
					'add_new'            => 'Dodaj dokument',
					'add_new_item'       => 'Dodaj novi dokument',
					'edit_item'          => 'Uredi dokument',
					'all_items'          => 'Svi dokumenti',
					'search_items'       => 'Pretraži dokumente',
					'not_found'          => 'Nema dokumenata',
					'not_found_in_trash' => 'Nema dokumenata u smeću',
					'menu_name'          => 'Dokumenti',
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'menu_icon'       => 'dashicons-media-document',
				'menu_position'   => 21,
				'supports'        => array( 'title', 'editor' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);

		register_taxonomy(
			self::TAX,
			self::PT,
			array(
				'labels'            => array(
					'name'          => 'Kategorije dokumenata',
					'singular_name' => 'Kategorija',
					'add_new_item'  => 'Dodaj kategoriju',
					'edit_item'     => 'Uredi kategoriju',
					'search_items'  => 'Pretraži kategorije',
					'parent_item'   => 'Nadređena kategorija',
					'menu_name'     => 'Kategorije',
				),
				'hierarchical'      => true,
				'public'            => false,
				'show_ui'           => true,
				'show_admin_column' => true,
				'rewrite'           => false,
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Pomoćne funkcije
	 * ------------------------------------------------------------------ */

	/** Vraća ID-eve privitaka (attachment) dokumenta, redoslijedom. */
	public static function get_files( $doc_id ) {
		$ids = get_post_meta( $doc_id, '_cdm_files', true );
		$ids = is_array( $ids ) ? array_map( 'absint', $ids ) : array();
		return array_values( array_filter( $ids, function ( $id ) {
			return $id && get_post( $id );
		} ) );
	}

	/**
	 * Link za preuzimanje. Uz $view = true PDF se otvara u pregledniku
	 * (Content-Disposition: inline) umjesto da se sprema na disk.
	 */
	public static function download_url( $doc_id, $file = 'all', $view = false ) {
		$args = array(
			'cdm_download' => (int) $doc_id,
			'file'         => $file,
		);
		if ( $view ) {
			$args['view'] = 1;
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	/** Je li privitak PDF (po ekstenziji datoteke). */
	public static function is_pdf( $att_id ) {
		$path = get_attached_file( $att_id );
		if ( ! $path ) {
			return false;
		}
		$type = wp_check_filetype( $path );
		return $type['type'] === 'application/pdf';
	}

	private static function file_ext( $att_id ) {
		$path = get_attached_file( $att_id );
		return $path ? strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) : '';
	}

	private static function file_size( $att_id ) {
		$path = get_attached_file( $att_id );
		return ( $path && file_exists( $path ) ) ? (int) filesize( $path ) : 0;
	}

	private static function title_from_filename( $filename ) {
		$name = pathinfo( $filename, PATHINFO_FILENAME );
		$name = preg_replace( '/[-_]+/', ' ', $name );
		return trim( $name ) !== '' ? trim( $name ) : $filename;
	}

	/* ------------------------------------------------------------------ *
	 * Admin: izbornik i bulk upload
	 * ------------------------------------------------------------------ */

	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=' . self::PT,
			'Bulk upload',
			'Bulk upload',
			'upload_files',
			'cdm-bulk-upload',
			array( __CLASS__, 'render_bulk_page' )
		);
	}

	public static function admin_assets( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== self::PT ) {
			return;
		}
		wp_enqueue_style( 'cdm-admin', CDM_URL . 'assets/admin.css', array(), CDM_VERSION );

		if ( $screen->base === 'post' ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'cdm-admin', CDM_URL . 'assets/admin.js', array( 'jquery' ), CDM_VERSION, true );
		wp_localize_script(
			'cdm-admin',
			'CDM',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'cdm_bulk' ),
				'maxUpload'   => wp_max_upload_size(),
				'maxUploadHr' => size_format( wp_max_upload_size() ),
			)
		);
	}

	public static function render_bulk_page() {
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( 'Nemate ovlasti.' );
		}
		$terms = get_terms( array( 'taxonomy' => self::TAX, 'hide_empty' => false ) );
		?>
		<div class="wrap cdm-bulk">
			<h1>Bulk upload dokumenata</h1>

			<div class="cdm-panel">
				<h2>1. Kategorija</h2>
				<div class="cdm-cats" id="cdm-cats">
					<?php if ( empty( $terms ) || is_wp_error( $terms ) ) : ?>
						<p class="description" id="cdm-no-cats">Još nema kategorija – dodaj prvu ispod.</p>
					<?php else : ?>
						<?php self::render_term_checkboxes( 0 ); ?>
					<?php endif; ?>
				</div>
				<p class="cdm-newcat">
					<input type="text" id="cdm-new-cat" placeholder="Nova kategorija" />
					<select id="cdm-new-cat-parent">
						<option value="0">— bez nadređene —</option>
						<?php
						if ( ! is_wp_error( $terms ) ) {
							foreach ( $terms as $t ) {
								printf( '<option value="%d">%s</option>', (int) $t->term_id, esc_html( $t->name ) );
							}
						}
						?>
					</select>
					<button type="button" class="button" id="cdm-add-cat">Dodaj kategoriju</button>
				</p>
			</div>

			<div class="cdm-panel">
				<h2>2. Način spremanja</h2>
				<label class="cdm-mode">
					<input type="radio" name="cdm_mode" value="separate" checked />
					<strong>Svaka datoteka kao zaseban dokument</strong>
					<span class="description">Naziv dokumenta = naziv datoteke.</span>
				</label>
				<label class="cdm-mode">
					<input type="radio" name="cdm_mode" value="package" />
					<strong>Sve datoteke u jedan dokument (paket)</strong>
					<span class="description">Posjetitelj može preuzeti pojedinačne datoteke ili sve kao ZIP.</span>
				</label>
				<p id="cdm-package-title-wrap" style="display:none">
					<input type="text" id="cdm-package-title" class="regular-text" placeholder="Naziv paketa (npr. Natječajna dokumentacija 2026)" />
				</p>
				<p>
					<label>Status:
						<select id="cdm-status">
							<option value="publish">Objavljeno</option>
							<option value="draft">Skica</option>
						</select>
					</label>
					&nbsp;
					<label><input type="checkbox" id="cdm-members-only" /> Samo za prijavljene korisnike</label>
				</p>
			</div>

			<div class="cdm-panel">
				<h2>3. Datoteke</h2>
				<div id="cdm-dropzone" class="cdm-dropzone">
					<p><strong>Povuci datoteke ovdje</strong> ili</p>
					<p><button type="button" class="button" id="cdm-pick">Odaberi datoteke</button></p>
					<input type="file" id="cdm-files" multiple hidden />
					<p class="description">Najveća veličina po datoteci: <?php echo esc_html( size_format( wp_max_upload_size() ) ); ?>. Broj datoteka nije ograničen – šalju se jedna po jedna.</p>
				</div>
				<table class="widefat striped cdm-queue" id="cdm-queue" style="display:none">
					<thead><tr><th>Datoteka</th><th style="width:100px">Veličina</th><th style="width:260px">Status</th><th style="width:40px"></th></tr></thead>
					<tbody></tbody>
				</table>
				<p>
					<button type="button" class="button button-primary button-large" id="cdm-start" disabled>Učitaj</button>
					<button type="button" class="button" id="cdm-clear" disabled>Očisti popis</button>
					<span id="cdm-summary"></span>
				</p>
			</div>
		</div>
		<?php
	}

	private static function render_term_checkboxes( $parent ) {
		$terms = get_terms( array( 'taxonomy' => self::TAX, 'hide_empty' => false, 'parent' => $parent ) );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return;
		}
		echo '<ul>';
		foreach ( $terms as $t ) {
			printf(
				'<li><label><input type="checkbox" name="cdm_cat[]" value="%d" /> %s</label>',
				(int) $t->term_id,
				esc_html( $t->name )
			);
			self::render_term_checkboxes( $t->term_id );
			echo '</li>';
		}
		echo '</ul>';
	}

	public static function ajax_create_category() {
		check_ajax_referer( 'cdm_bulk', 'nonce' );
		if ( ! current_user_can( 'manage_categories' ) ) {
			wp_send_json_error( array( 'message' => 'Nemate ovlasti za dodavanje kategorija.' ), 403 );
		}
		$name   = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$parent = isset( $_POST['parent'] ) ? absint( $_POST['parent'] ) : 0;
		if ( $name === '' ) {
			wp_send_json_error( array( 'message' => 'Upiši naziv kategorije.' ), 400 );
		}
		$existing = term_exists( $name, self::TAX, $parent );
		if ( $existing ) {
			wp_send_json_success( array( 'id' => (int) $existing['term_id'], 'name' => $name, 'existed' => true ) );
		}
		$res = wp_insert_term( $name, self::TAX, array( 'parent' => $parent ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'id' => (int) $res['term_id'], 'name' => $name, 'existed' => false ) );
	}

	/**
	 * Prima JEDNU datoteku po zahtjevu (JS ih šalje redom), pa nema problema
	 * s post_max_size / max_file_uploads ni kod stotina datoteka.
	 */
	public static function ajax_upload() {
		check_ajax_referer( 'cdm_bulk', 'nonce' );
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'Nemate ovlasti.' ), 403 );
		}
		if ( empty( $_FILES['file'] ) ) {
			wp_send_json_error( array( 'message' => 'Datoteka nije primljena.' ), 400 );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$mode    = ( isset( $_POST['mode'] ) && $_POST['mode'] === 'package' ) ? 'package' : 'separate';
		$status  = ( isset( $_POST['status'] ) && $_POST['status'] === 'draft' ) ? 'draft' : 'publish';
		$members = ! empty( $_POST['members_only'] );
		$cats    = isset( $_POST['categories'] ) ? array_filter( array_map( 'absint', (array) $_POST['categories'] ) ) : array();
		$doc_id  = isset( $_POST['doc_id'] ) ? absint( $_POST['doc_id'] ) : 0;

		if ( ! current_user_can( 'publish_posts' ) ) {
			$status = 'pending';
		}

		// Postojeći paket – provjeri da je naš i da ga korisnik smije uređivati.
		if ( $doc_id && ( get_post_type( $doc_id ) !== self::PT || ! current_user_can( 'edit_post', $doc_id ) ) ) {
			wp_send_json_error( array( 'message' => 'Neispravan paket.' ), 400 );
		}

		$att_id = media_handle_upload( 'file', 0, array(), array( 'test_form' => false ) );
		if ( is_wp_error( $att_id ) ) {
			wp_send_json_error( array( 'message' => $att_id->get_error_message() ), 400 );
		}

		$filename = sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) );

		if ( ! $doc_id ) {
			if ( $mode === 'package' ) {
				$title = isset( $_POST['package_title'] ) ? sanitize_text_field( wp_unslash( $_POST['package_title'] ) ) : '';
				$title = $title !== '' ? $title : 'Paket ' . wp_date( 'd.m.Y. H:i' );
			} else {
				$title = self::title_from_filename( $filename );
			}
			$doc_id = wp_insert_post(
				array(
					'post_type'   => self::PT,
					'post_title'  => $title,
					'post_status' => $status,
				),
				true
			);
			if ( is_wp_error( $doc_id ) ) {
				wp_delete_attachment( $att_id, true );
				wp_send_json_error( array( 'message' => $doc_id->get_error_message() ), 500 );
			}
			if ( $cats ) {
				wp_set_object_terms( $doc_id, $cats, self::TAX );
			}
			update_post_meta( $doc_id, '_cdm_members_only', $members ? 1 : 0 );
			update_post_meta( $doc_id, '_cdm_downloads', 0 );
		}

		$files   = self::get_files( $doc_id );
		$files[] = (int) $att_id;
		update_post_meta( $doc_id, '_cdm_files', $files );
		wp_update_post( array( 'ID' => $att_id, 'post_parent' => $doc_id ) );

		wp_send_json_success(
			array(
				'doc_id'   => (int) $doc_id,
				'title'    => get_the_title( $doc_id ),
				'edit_url' => get_edit_post_link( $doc_id, 'raw' ),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Admin: uređivanje dokumenta
	 * ------------------------------------------------------------------ */

	public static function meta_boxes() {
		add_meta_box( 'cdm_files', 'Datoteke', array( __CLASS__, 'render_files_box' ), self::PT, 'normal', 'high' );
		add_meta_box( 'cdm_options', 'Postavke preuzimanja', array( __CLASS__, 'render_options_box' ), self::PT, 'side' );
	}

	public static function render_files_box( $post ) {
		wp_nonce_field( 'cdm_save', 'cdm_nonce' );
		$files = self::get_files( $post->ID );
		?>
		<input type="hidden" name="cdm_files" id="cdm-files-input" value="<?php echo esc_attr( implode( ',', $files ) ); ?>" />
		<ul id="cdm-file-list" class="cdm-file-list">
			<?php foreach ( $files as $id ) : ?>
				<li data-id="<?php echo (int) $id; ?>">
					<span class="cdm-ext"><?php echo esc_html( strtoupper( self::file_ext( $id ) ) ); ?></span>
					<span class="cdm-name"><?php echo esc_html( basename( (string) get_attached_file( $id ) ) ); ?></span>
					<span class="cdm-size"><?php echo esc_html( size_format( self::file_size( $id ) ) ); ?></span>
					<button type="button" class="button-link cdm-up" title="Gore">↑</button>
					<button type="button" class="button-link cdm-down" title="Dolje">↓</button>
					<button type="button" class="button-link cdm-remove" title="Ukloni">✕</button>
				</li>
			<?php endforeach; ?>
		</ul>
		<p><button type="button" class="button" id="cdm-add-files">Dodaj datoteke</button></p>
		<p class="description">Uklanjanje datoteke s popisa ne briše je iz medijateke.</p>
		<?php
	}

	public static function render_options_box( $post ) {
		$members = (int) get_post_meta( $post->ID, '_cdm_members_only', true );
		$count   = (int) get_post_meta( $post->ID, '_cdm_downloads', true );
		?>
		<p><label><input type="checkbox" name="cdm_members_only" value="1" <?php checked( $members, 1 ); ?> /> Samo za prijavljene korisnike</label></p>
		<p>Broj preuzimanja: <strong><?php echo (int) $count; ?></strong></p>
		<?php $files = self::get_files( $post->ID ); ?>
		<?php if ( $post->post_status === 'publish' && $files ) : ?>
			<p><a href="<?php echo esc_url( self::download_url( $post->ID ) ); ?>">Testno preuzimanje</a></p>
			<?php if ( count( $files ) === 1 && self::is_pdf( $files[0] ) ) : ?>
				<p><a href="<?php echo esc_url( self::download_url( $post->ID, 'all', true ) ); ?>" target="_blank" rel="noopener">Otvori PDF u pregledniku</a></p>
			<?php endif; ?>
		<?php endif; ?>
		<p class="description">Shortcode za samo ovaj dokument:<br /><code>[dokumenti id="<?php echo (int) $post->ID; ?>"]</code></p>
		<?php
	}

	public static function save_meta( $post_id, $post ) {
		if ( ! isset( $_POST['cdm_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['cdm_nonce'] ), 'cdm_save' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$raw   = isset( $_POST['cdm_files'] ) ? sanitize_text_field( wp_unslash( $_POST['cdm_files'] ) ) : '';
		$files = array_values( array_filter( array_map( 'absint', explode( ',', $raw ) ), function ( $id ) {
			return $id && get_post_type( $id ) === 'attachment';
		} ) );
		update_post_meta( $post_id, '_cdm_files', $files );
		update_post_meta( $post_id, '_cdm_members_only', empty( $_POST['cdm_members_only'] ) ? 0 : 1 );
	}

	/* ------------------------------------------------------------------ *
	 * Admin: popis dokumenata
	 * ------------------------------------------------------------------ */

	public static function columns( $cols ) {
		$new = array();
		foreach ( $cols as $k => $v ) {
			$new[ $k ] = $v;
			if ( $k === 'title' ) {
				$new['cdm_files']     = 'Datoteke';
				$new['cdm_downloads'] = 'Preuzimanja';
			}
		}
		return $new;
	}

	public static function column_content( $col, $post_id ) {
		if ( $col === 'cdm_files' ) {
			$files = self::get_files( $post_id );
			if ( ! $files ) {
				echo '<span style="color:#b32d2e">— nema datoteka —</span>';
				return;
			}
			$total = 0;
			$exts  = array();
			foreach ( $files as $id ) {
				$total += self::file_size( $id );
				$exts[] = strtoupper( self::file_ext( $id ) );
			}
			$exts = array_unique( array_filter( $exts ) );
			printf(
				'%d × %s <span class="description">(%s)</span>',
				count( $files ),
				esc_html( implode( ', ', $exts ) ),
				esc_html( size_format( $total ) )
			);
		} elseif ( $col === 'cdm_downloads' ) {
			echo (int) get_post_meta( $post_id, '_cdm_downloads', true );
		}
	}

	public static function category_filter( $post_type ) {
		if ( $post_type !== self::PT ) {
			return;
		}
		wp_dropdown_categories(
			array(
				'taxonomy'        => self::TAX,
				'name'            => 'cdm_cat',
				'show_option_all' => 'Sve kategorije',
				'hide_empty'      => false,
				'hierarchical'    => true,
				'selected'        => isset( $_GET['cdm_cat'] ) ? absint( $_GET['cdm_cat'] ) : 0,
			)
		);
	}

	public static function apply_category_filter( $q ) {
		if ( ! is_admin() || ! $q->is_main_query() || $q->get( 'post_type' ) !== self::PT || empty( $_GET['cdm_cat'] ) ) {
			return;
		}
		$q->set(
			'tax_query',
			array(
				array(
					'taxonomy' => self::TAX,
					'terms'    => absint( $_GET['cdm_cat'] ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Frontend: preuzimanje
	 * ------------------------------------------------------------------ */

	public static function handle_download() {
		if ( empty( $_GET['cdm_download'] ) ) {
			return;
		}
		$doc_id = absint( $_GET['cdm_download'] );
		$which  = isset( $_GET['file'] ) ? sanitize_key( $_GET['file'] ) : 'all';
		$view   = ! empty( $_GET['view'] );
		$doc    = get_post( $doc_id );

		$can_preview = $doc && current_user_can( 'edit_post', $doc_id );
		if ( ! $doc || $doc->post_type !== self::PT || ( $doc->post_status !== 'publish' && ! $can_preview ) ) {
			wp_die( 'Dokument nije pronađen.', 'Nije pronađeno', array( 'response' => 404 ) );
		}
		if ( get_post_meta( $doc_id, '_cdm_members_only', true ) && ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::download_url( $doc_id, $which, $view ) ) );
			exit;
		}

		$files = self::get_files( $doc_id );
		if ( ! $files ) {
			wp_die( 'Dokument nema datoteka.', 'Nije pronađeno', array( 'response' => 404 ) );
		}

		// Jedna datoteka: ili tražena, ili jedina u dokumentu.
		if ( $which !== 'all' || count( $files ) === 1 ) {
			$att_id = ( $which === 'all' ) ? $files[0] : absint( $which );
			if ( ! in_array( $att_id, $files, true ) ) {
				wp_die( 'Datoteka ne pripada ovom dokumentu.', 'Greška', array( 'response' => 404 ) );
			}
			$path = get_attached_file( $att_id );
			if ( ! $path || ! is_readable( $path ) ) {
				wp_die( 'Datoteka nije dostupna.', 'Greška', array( 'response' => 404 ) );
			}
			self::count_download( $doc_id );
			// PDF uz ?view=1 otvara se u pregledniku; sve ostalo se preuzima.
			$inline = $view && self::is_pdf( $att_id );
			self::send_file( $path, basename( $path ), $inline ? 'application/pdf' : '', false, $inline );
		}

		// Više datoteka: ZIP.
		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die( 'Poslužitelj ne podržava ZIP. Preuzmite datoteke pojedinačno.', 'Greška', array( 'response' => 500 ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'cdm-zip' );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $tmp, ZipArchive::OVERWRITE ) ) {
			wp_die( 'ZIP se ne može kreirati.', 'Greška', array( 'response' => 500 ) );
		}
		$used = array();
		foreach ( $files as $att_id ) {
			$path = get_attached_file( $att_id );
			if ( ! $path || ! is_readable( $path ) ) {
				continue;
			}
			$name = basename( $path );
			$base = $name;
			$i    = 1;
			while ( isset( $used[ strtolower( $name ) ] ) ) {
				$name = pathinfo( $base, PATHINFO_FILENAME ) . '-' . ( ++$i ) . '.' . pathinfo( $base, PATHINFO_EXTENSION );
			}
			$used[ strtolower( $name ) ] = true;
			$zip->addFile( $path, $name );
		}
		$zip->close();

		self::count_download( $doc_id );
		$zip_name = sanitize_file_name( $doc->post_title ) . '.zip';
		self::send_file( $tmp, $zip_name, 'application/zip', true );
	}

	private static function count_download( $doc_id ) {
		// Ne broji preuzimanja administratora/urednika.
		if ( current_user_can( 'edit_post', $doc_id ) ) {
			return;
		}
		$count = (int) get_post_meta( $doc_id, '_cdm_downloads', true );
		update_post_meta( $doc_id, '_cdm_downloads', $count + 1 );
	}

	private static function send_file( $path, $download_name, $mime = '', $delete_after = false, $inline = false ) {
		if ( ! $mime ) {
			$type = wp_check_filetype( $path );
			$mime = $type['type'] ? $type['type'] : 'application/octet-stream';
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . str_replace( '"', '', $download_name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $download_name ) );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path );
		if ( $delete_after ) {
			wp_delete_file( $path );
		}
		exit;
	}

	/* ------------------------------------------------------------------ *
	 * Frontend: shortcode [dokumenti]
	 * ------------------------------------------------------------------ */

	public static function frontend_assets() {
		wp_register_style( 'cdm-front', CDM_URL . 'assets/front.css', array(), CDM_VERSION );
		wp_register_script( 'cdm-front', CDM_URL . 'assets/front.js', array(), CDM_VERSION, true );
	}

	/**
	 * [dokumenti]                               – navigacija po razinama (kartice kategorija → podkategorije → dokumenti)
	 * [dokumenti kategorija="sjednice"]          – navigacija koja kreće od te kategorije
	 * [dokumenti kategorija="zapisnici,odluke"]  – navigacija s tim kategorijama na vrhu
	 * [dokumenti id="123"]                      – jedan dokument
	 * Atributi: prikaz="navigacija|grupirano|lista", pretraga="da|ne", poredak="datum|naziv",
	 *           poredak_kategorija="naziv|naziv_obrnuto", naslov="Dokumenti", broj="-1",
	 *           prikazi_preuzimanja="da|ne", pdf="preglednik|preuzmi"
	 */
	public static function shortcode( $atts ) {
		$atts = (array) $atts;
		$a    = shortcode_atts(
			array(
				'kategorija'          => '',
				'id'                  => '',
				'prikaz'              => 'navigacija',
				'grupiraj'            => '',
				'pretraga'            => 'da',
				'poredak'             => 'datum',
				'poredak_kategorija'  => 'naziv',
				'naslov'              => 'Dokumenti',
				'broj'                => -1,
				'prikazi_preuzimanja' => 'ne',
				'pdf'                 => 'preglednik',
			),
			$atts,
			'dokumenti'
		);

		// Kompatibilnost sa starijim atributom grupiraj="da|ne".
		if ( ! isset( $atts['prikaz'] ) && $a['grupiraj'] !== '' ) {
			$a['prikaz'] = $a['grupiraj'] === 'ne' ? 'lista' : 'grupirano';
		}

		wp_enqueue_style( 'cdm-front' );

		$args = array(
			'post_type'      => self::PT,
			'post_status'    => 'publish',
			'posts_per_page' => (int) $a['broj'],
			'orderby'        => $a['poredak'] === 'naziv' ? 'title' : 'date',
			'order'          => $a['poredak'] === 'naziv' ? 'ASC' : 'DESC',
		);
		if ( $a['id'] !== '' ) {
			$args['post__in'] = array_map( 'absint', explode( ',', $a['id'] ) );
			$a['prikaz']      = 'lista';
		}
		$slugs = array_filter( array_map( 'sanitize_title', explode( ',', $a['kategorija'] ) ) );

		if ( $a['prikaz'] === 'navigacija' ) {
			$args['posts_per_page'] = -1;
			return self::render_navigation( $args, $slugs, $a );
		}
		if ( $slugs ) {
			$args['tax_query'] = array(
				array(
					'taxonomy'         => self::TAX,
					'field'            => 'slug',
					'terms'            => $slugs,
					'include_children' => true,
				),
			);
		}

		$docs = get_posts( $args );
		if ( ! $docs ) {
			return '<p class="cdm-empty">Trenutno nema dokumenata.</p>';
		}

		ob_start();
		echo '<div class="cdm-docs">';

		if ( $a['pretraga'] === 'da' && count( $docs ) > 5 ) {
			wp_enqueue_script( 'cdm-front' );
			echo '<input type="search" class="cdm-search" placeholder="Pretraži dokumente…" aria-label="Pretraži dokumente" />';
		}

		if ( $a['prikaz'] === 'grupirano' ) {
			foreach ( self::group_by_category( $docs, $slugs ) as $group ) {
				echo '<section class="cdm-group">';
				echo '<h3 class="cdm-group-title">' . esc_html( $group['label'] ) . '</h3>';
				self::render_list( $group['docs'], $a );
				echo '</section>';
			}
		} else {
			self::render_list( $docs, $a );
		}

		echo '<p class="cdm-noresults" hidden>Nema rezultata.</p>';
		echo '</div>';
		return ob_get_clean();
	}

	/* ------------------------------------------------------------------ *
	 * Navigacija po razinama
	 * ------------------------------------------------------------------ */

	/** Trenutni URL stranice bez naših parametara navigacije. */
	private static function base_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore
		return remove_query_arg( array( 'dkat', 'dtrazi' ), home_url( $uri ) );
	}

	private static function level_url( $term = null ) {
		$url = self::base_url();
		if ( $term ) {
			$url = add_query_arg( 'dkat', $term->slug, $url );
		}
		return $url . '#cdm-docs';
	}

	/** Hrvatska množina: 1 dokument, 2–4 dokumenta, 5+ dokumenata (11–14 → dokumenata). */
	private static function plural( $n, $one, $few, $many ) {
		$n10  = $n % 10;
		$n100 = $n % 100;
		if ( $n10 === 1 && $n100 !== 11 ) {
			return $n . ' ' . $one;
		}
		if ( $n10 >= 2 && $n10 <= 4 && ( $n100 < 12 || $n100 > 14 ) ) {
			return $n . ' ' . $few;
		}
		return $n . ' ' . $many;
	}

	private static function sort_terms( $terms, $a ) {
		usort( $terms, function ( $x, $y ) {
			return strnatcasecmp( $x->name, $y->name );
		} );
		return $a['poredak_kategorija'] === 'naziv_obrnuto' ? array_reverse( $terms ) : $terms;
	}

	private static function render_navigation( $args, $slugs, $a ) {
		$docs = get_posts( $args );
		$byid = array();
		foreach ( $docs as $d ) {
			$byid[ $d->ID ] = $d;
		}

		// Kategorije svakog dokumenta → izravni i ukupni (s podkategorijama) popisi.
		$direct    = array(); // term_id => [doc_id, ...]
		$recursive = array(); // term_id => [doc_id => true]
		$has_terms = array();
		if ( $byid ) {
			$rel = wp_get_object_terms( array_keys( $byid ), self::TAX, array( 'fields' => 'all_with_object_id' ) );
			foreach ( is_wp_error( $rel ) ? array() : $rel as $t ) {
				$doc_id                         = (int) $t->object_id;
				$has_terms[ $doc_id ]           = true;
				$direct[ $t->term_id ][]        = $doc_id;
				$recursive[ $t->term_id ][ $doc_id ] = true;
				foreach ( get_ancestors( $t->term_id, self::TAX, 'taxonomy' ) as $anc ) {
					$recursive[ $anc ][ $doc_id ] = true;
				}
			}
		}
		$count = function ( $term_id ) use ( $recursive ) {
			return isset( $recursive[ $term_id ] ) ? count( $recursive[ $term_id ] ) : 0;
		};

		// Korijen navigacije.
		$root_terms = array();
		foreach ( $slugs as $s ) {
			$t = get_term_by( 'slug', $s, self::TAX );
			if ( $t ) {
				$root_terms[] = $t;
			}
		}
		$root_term = count( $root_terms ) === 1 ? $root_terms[0] : null; // jedna kategorija = ona je korijen
		$root_ids  = wp_list_pluck( $root_terms, 'term_id' );

		// Trenutna razina (?dkat=slug), samo ako je unutar dozvoljenog dijela stabla.
		$current = $root_term;
		if ( ! empty( $_GET['dkat'] ) ) { // phpcs:ignore
			$req = get_term_by( 'slug', sanitize_title( wp_unslash( $_GET['dkat'] ) ), self::TAX ); // phpcs:ignore
			if ( $req ) {
				$lineage = array_merge( array( $req->term_id ), get_ancestors( $req->term_id, self::TAX, 'taxonomy' ) );
				if ( ! $root_ids || array_intersect( $root_ids, $lineage ) ) {
					$current = $req;
				}
			}
		}

		// Podkategorije na ovoj razini (samo one koje imaju dokumente).
		if ( $current ) {
			$children = get_terms( array( 'taxonomy' => self::TAX, 'parent' => $current->term_id, 'hide_empty' => false ) );
		} elseif ( $root_terms ) {
			$children = $root_terms;
		} else {
			$children = get_terms( array( 'taxonomy' => self::TAX, 'parent' => 0, 'hide_empty' => false ) );
		}
		$children = is_wp_error( $children ) ? array() : array_filter( $children, function ( $t ) use ( $count ) {
			return $count( $t->term_id ) > 0;
		} );
		$children = self::sort_terms( $children, $a );

		// Dokumenti izravno na ovoj razini.
		$level_docs = array();
		if ( $current ) {
			$ids = isset( $direct[ $current->term_id ] ) ? array_flip( $direct[ $current->term_id ] ) : array();
		} elseif ( ! $root_terms ) {
			$ids = array_diff_key( $byid, $has_terms ); // dokumenti bez kategorije
		} else {
			$ids = array();
		}
		foreach ( $byid as $id => $d ) { // zadrži redoslijed iz upita
			if ( isset( $ids[ $id ] ) ) {
				$level_docs[] = $d;
			}
		}

		// Pretraga (?dtrazi=…) unutar trenutne razine i svih podkategorija.
		$query   = isset( $_GET['dtrazi'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['dtrazi'] ) ) ) : ''; // phpcs:ignore
		$results = array();
		if ( $query !== '' ) {
			$pool = $current ? ( isset( $recursive[ $current->term_id ] ) ? $recursive[ $current->term_id ] : array() ) : $byid;
			foreach ( $byid as $id => $d ) {
				if ( ! isset( $pool[ $id ] ) ) {
					continue;
				}
				$hay = $d->post_title . ' ' . wp_strip_all_tags( $d->post_content );
				foreach ( self::get_files( $id ) as $f ) {
					$hay .= ' ' . basename( (string) get_attached_file( $f ) );
				}
				if ( mb_stripos( $hay, $query ) !== false ) {
					$results[] = $d;
				}
			}
		}

		ob_start();
		echo '<div class="cdm-docs cdm-nav" id="cdm-docs">';

		// Putanja (breadcrumb).
		$is_root = ( $current === $root_term );
		if ( ! $is_root || $query !== '' ) {
			$trail = array();
			if ( $current ) {
				$chain = array_reverse( get_ancestors( $current->term_id, self::TAX, 'taxonomy' ) );
				$chain[] = $current->term_id;
				$started = ! $root_term && ! $root_ids;
				foreach ( $chain as $tid ) {
					if ( ! $started ) {
						// Preskoči sve iznad korijena shortcodea.
						if ( ( $root_term && $tid === $root_term->term_id ) || in_array( $tid, $root_ids, true ) ) {
							$started = true;
							if ( $root_term ) {
								continue; // korijen je već prvi link
							}
						} else {
							continue;
						}
					}
					$trail[] = get_term( $tid, self::TAX );
				}
			}
			echo '<nav class="cdm-crumbs" aria-label="Putanja">';
			printf( '<a href="%s">%s</a>', esc_url( self::level_url() ), esc_html( $root_term ? $root_term->name : $a['naslov'] ) );
			foreach ( $trail as $i => $t ) {
				echo '<span class="cdm-sep">›</span>';
				if ( $i === count( $trail ) - 1 && $query === '' ) {
					echo '<span aria-current="page">' . esc_html( $t->name ) . '</span>';
				} else {
					printf( '<a href="%s">%s</a>', esc_url( self::level_url( $t ) ), esc_html( $t->name ) );
				}
			}
			if ( $query !== '' ) {
				echo '<span class="cdm-sep">›</span><span aria-current="page">Pretraga</span>';
			}
			echo '</nav>';
		}

		// Tražilica.
		if ( $a['pretraga'] === 'da' && $byid ) {
			$keep = $_GET; // phpcs:ignore
			unset( $keep['dtrazi'], $keep['dkat'] );
			echo '<form class="cdm-searchform" method="get" action="' . esc_url( self::base_url() ) . '#cdm-docs" role="search">';
			foreach ( $keep as $k => $v ) {
				if ( is_scalar( $v ) ) {
					printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $k ), esc_attr( wp_unslash( $v ) ) );
				}
			}
			if ( $current && $current !== $root_term ) {
				printf( '<input type="hidden" name="dkat" value="%s" />', esc_attr( $current->slug ) );
			}
			$ph = ( $current && $current !== $root_term ) ? 'Pretraži u kategoriji „' . $current->name . '”…' : 'Pretraži dokumente…';
			printf(
				'<input type="search" name="dtrazi" class="cdm-search" value="%s" placeholder="%s" aria-label="Pretraži dokumente" /><button type="submit" class="cdm-btn">Traži</button>',
				esc_attr( $query ),
				esc_attr( $ph )
			);
			echo '</form>';
		}

		if ( $query !== '' ) {
			$back = $current && $current !== $root_term ? self::level_url( $current ) : self::level_url();
			printf(
				'<p class="cdm-result-info">Rezultati za „%s”: <strong>%s</strong> · <a href="%s">Poništi pretragu</a></p>',
				esc_html( $query ),
				esc_html( self::plural( count( $results ), 'dokument', 'dokumenta', 'dokumenata' ) ),
				esc_url( $back )
			);
			if ( $results ) {
				self::render_list( $results, $a, true );
			}
			echo '</div>';
			return ob_get_clean();
		}

		// Naslov i opis trenutne kategorije.
		if ( $current && ! $is_root ) {
			echo '<h3 class="cdm-level-title">' . esc_html( $current->name ) . '</h3>';
		}
		if ( $current && trim( $current->description ) !== '' ) {
			echo '<div class="cdm-level-desc">' . wp_kses_post( wpautop( $current->description ) ) . '</div>';
		}

		// Kartice (pod)kategorija.
		if ( $children ) {
			echo '<div class="cdm-cards">';
			foreach ( $children as $t ) {
				$subs = get_terms( array( 'taxonomy' => self::TAX, 'parent' => $t->term_id, 'hide_empty' => false, 'fields' => 'ids' ) );
				$subs = is_wp_error( $subs ) ? 0 : count( array_filter( $subs, function ( $id ) use ( $count ) {
					return $count( $id ) > 0;
				} ) );
				$meta = self::plural( $count( $t->term_id ), 'dokument', 'dokumenta', 'dokumenata' );
				if ( $subs ) {
					$meta .= ' · ' . self::plural( $subs, 'podkategorija', 'podkategorije', 'podkategorija' );
				}
				printf(
					'<a class="cdm-card" href="%s"><svg class="cdm-card-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6.5A1.5 1.5 0 0 1 4.5 5h4.38a1.5 1.5 0 0 1 1.06.44L11.5 7h8A1.5 1.5 0 0 1 21 8.5v9a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 17.5z"/></svg><span class="cdm-card-name">%s</span><span class="cdm-card-meta">%s</span></a>',
					esc_url( self::level_url( $t ) ),
					esc_html( $t->name ),
					esc_html( $meta )
				);
			}
			echo '</div>';
		}

		// Dokumenti ove razine.
		if ( $level_docs ) {
			if ( $children ) {
				echo '<h4 class="cdm-sub-title">' . ( $current ? 'Dokumenti' : 'Ostali dokumenti' ) . '</h4>';
			}
			self::render_list( $level_docs, $a );
		} elseif ( ! $children ) {
			echo '<p class="cdm-empty">U ovoj kategoriji trenutno nema dokumenata.</p>';
		}

		echo '</div>';
		return ob_get_clean();
	}

	private static function group_by_category( $docs, $limit_slugs ) {
		$groups = array();
		$other  = array();

		foreach ( $docs as $doc ) {
			$terms = get_the_terms( $doc, self::TAX );
			if ( ! $terms || is_wp_error( $terms ) ) {
				$other[] = $doc;
				continue;
			}
			foreach ( $terms as $t ) {
				if ( ! isset( $groups[ $t->term_id ] ) ) {
					$groups[ $t->term_id ] = array(
						'label' => self::term_path( $t ),
						'docs'  => array(),
					);
				}
				$groups[ $t->term_id ]['docs'][] = $doc;
			}
		}

		uasort( $groups, function ( $x, $y ) {
			return strnatcasecmp( $x['label'], $y['label'] );
		} );
		if ( $other ) {
			$groups['other'] = array( 'label' => 'Ostalo', 'docs' => $other );
		}
		return $groups;
	}

	private static function term_path( $term ) {
		$names = array( $term->name );
		while ( $term->parent ) {
			$term = get_term( $term->parent, self::TAX );
			if ( ! $term || is_wp_error( $term ) ) {
				break;
			}
			array_unshift( $names, $term->name );
		}
		return implode( ' › ', $names );
	}

	private static function render_list( $docs, $a, $show_category = false ) {
		$pdf_view = ! isset( $a['pdf'] ) || $a['pdf'] !== 'preuzmi';
		echo '<ul class="cdm-list">';
		foreach ( $docs as $doc ) {
			$files = self::get_files( $doc->ID );
			if ( ! $files ) {
				continue;
			}
			$locked = get_post_meta( $doc->ID, '_cdm_members_only', true ) && ! is_user_logged_in();
			$single = count( $files ) === 1;
			$ext    = $single ? self::file_ext( $files[0] ) : 'zip';
			$size   = 0;
			foreach ( $files as $f ) {
				$size += self::file_size( $f );
			}

			$search_text = $doc->post_title;
			foreach ( $files as $f ) {
				$search_text .= ' ' . basename( (string) get_attached_file( $f ) );
			}

			echo '<li class="cdm-item" data-search="' . esc_attr( mb_strtolower( $search_text ) ) . '">';
			echo '<span class="cdm-icon cdm-icon-' . esc_attr( $ext ) . '">' . esc_html( strtoupper( $ext ) ) . '</span>';
			echo '<div class="cdm-body">';
			echo '<span class="cdm-title">' . esc_html( $doc->post_title ) . '</span>';

			if ( $show_category ) {
				$terms = get_the_terms( $doc, self::TAX );
				if ( $terms && ! is_wp_error( $terms ) ) {
					$links = array();
					foreach ( $terms as $t ) {
						$links[] = sprintf( '<a href="%s">%s</a>', esc_url( self::level_url( $t ) ), esc_html( self::term_path( $t ) ) );
					}
					echo '<span class="cdm-meta cdm-item-cat">' . implode( ', ', $links ) . '</span>'; // phpcs:ignore
				}
			}

			$meta = array( esc_html( get_the_date( 'd.m.Y.', $doc ) ), esc_html( size_format( $size ) ) );
			if ( ! $single ) {
				$meta[] = count( $files ) . ' datoteka';
			}
			if ( $a['prikazi_preuzimanja'] === 'da' ) {
				$meta[] = (int) get_post_meta( $doc->ID, '_cdm_downloads', true ) . ' preuzimanja';
			}
			echo '<span class="cdm-meta">' . implode( ' · ', $meta ) . '</span>';

			if ( trim( $doc->post_content ) !== '' ) {
				echo '<div class="cdm-desc">' . wp_kses_post( wpautop( $doc->post_content ) ) . '</div>';
			}

			if ( ! $single && ! $locked ) {
				echo '<details class="cdm-files"><summary>Prikaži datoteke</summary><ul>';
				foreach ( $files as $f ) {
					$name = basename( (string) get_attached_file( $f ) );
					$fsize = size_format( self::file_size( $f ) );
					if ( $pdf_view && self::is_pdf( $f ) ) {
						printf(
							'<li><a href="%s" target="_blank" rel="noopener nofollow" title="Otvori u novoj kartici">%s</a> <span class="cdm-meta">%s · <a href="%s" rel="nofollow">preuzmi</a></span></li>',
							esc_url( self::download_url( $doc->ID, $f, true ) ),
							esc_html( $name ),
							esc_html( $fsize ),
							esc_url( self::download_url( $doc->ID, $f ) )
						);
					} else {
						printf(
							'<li><a href="%s" rel="nofollow">%s</a> <span class="cdm-meta">%s</span></li>',
							esc_url( self::download_url( $doc->ID, $f ) ),
							esc_html( $name ),
							esc_html( $fsize )
						);
					}
				}
				echo '</ul></details>';
			}
			echo '</div>';

			if ( $locked ) {
				printf(
					'<a class="cdm-btn cdm-btn-locked" href="%s">Prijavite se za preuzimanje</a>',
					esc_url( wp_login_url( empty( $_GET['dkat'] ) ? self::base_url() : add_query_arg( 'dkat', sanitize_title( wp_unslash( $_GET['dkat'] ) ), self::base_url() ) ) ) // phpcs:ignore
				);
			} elseif ( $single && $pdf_view && self::is_pdf( $files[0] ) ) {
				// PDF: glavna tipka otvara dokument u novoj kartici, ispod je link za spremanje.
				printf(
					'<span class="cdm-actions"><a class="cdm-btn" href="%s" target="_blank" rel="noopener nofollow">Otvori</a><a class="cdm-dl-link" href="%s" rel="nofollow">Preuzmi</a></span>',
					esc_url( self::download_url( $doc->ID, 'all', true ) ),
					esc_url( self::download_url( $doc->ID ) )
				);
			} else {
				printf(
					'<a class="cdm-btn" href="%s" rel="nofollow">%s</a>',
					esc_url( self::download_url( $doc->ID ) ),
					$single ? 'Preuzmi' : 'Preuzmi sve (ZIP)'
				);
			}
			echo '</li>';
		}
		echo '</ul>';
	}
}

CDM_Plugin::init();

require_once __DIR__ . '/includes/wpdm-import.php';
require_once __DIR__ . '/includes/updater.php';
CDM_Updater::init( __FILE__ );
