<?php
/**
 * Uvoz dokumenata i kategorija iz WordPress Download Managera (WPDM).
 *
 * - Radi i kad je WPDM aktivan i kad je deaktiviran (podaci ostaju u bazi).
 * - Originalne datoteke se KOPIRAJU u medijateku; WPDM ostaje netaknut.
 * - Može se pokrenuti više puta: već uvezeni paketi se preskaču.
 * - Nakon deaktivacije WPDM-a stari shortcodeovi [wpdm_package] i
 *   [wpdm_category] nastavljaju raditi preko novog prikaza.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CDM_WPDM_Import {

	const SRC_PT  = 'wpdmpro';
	const SRC_TAX = 'wpdmcategory';
	const BATCH   = 5;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'wp_ajax_cdm_wpdm_import', array( __CLASS__, 'ajax_batch' ) );
		add_action( 'init', array( __CLASS__, 'legacy_shortcodes' ), 99 );
	}

	/** Ako je WPDM deaktiviran, registriraj minimalnu taksonomiju da možemo čitati kategorije. */
	private static function ensure_source_taxonomy() {
		if ( ! taxonomy_exists( self::SRC_TAX ) ) {
			register_taxonomy( self::SRC_TAX, self::SRC_PT, array(
				'public'       => false,
				'hierarchical' => true,
				'rewrite'      => false,
				'show_ui'      => false,
			) );
		}
	}

	private static function statuses() {
		return array( 'publish', 'draft', 'pending', 'private', 'future' );
	}

	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=' . CDM_Plugin::PT,
			'Uvoz iz Download Managera',
			'Uvoz iz WPDM',
			'manage_options',
			'cdm-wpdm-import',
			array( __CLASS__, 'render' )
		);
	}

	/* ------------------------------------------------------------------ */

	public static function render() {
		self::ensure_source_taxonomy();
		$total = (int) ( new WP_Query( array(
			'post_type'      => self::SRC_PT,
			'post_status'    => self::statuses(),
			'posts_per_page' => 1,
			'fields'         => 'ids',
		) ) )->found_posts;
		$terms = get_terms( array( 'taxonomy' => self::SRC_TAX, 'hide_empty' => false ) );
		$terms = is_wp_error( $terms ) ? array() : $terms;
		$nonce = wp_create_nonce( 'cdm_wpdm_import' );
		?>
		<div class="wrap cdm-bulk">
			<h1>Uvoz iz WordPress Download Managera</h1>

			<?php if ( ! $total ) : ?>
				<div class="notice notice-warning"><p>U bazi nisu pronađeni dokumenti iz Download Managera.</p></div>
				<?php return; ?>
			<?php endif; ?>

			<div class="cdm-panel">
				<p>Pronađeno je <strong><?php echo (int) $total; ?></strong> dokumenata u <strong><?php echo count( $terms ); ?></strong> kategorija.</p>
				<ul style="list-style:disc;margin-left:20px">
					<li>Kategorije se prenose s istim nazivima, slugovima i hijerarhijom.</li>
					<li>Datoteke se <strong>kopiraju</strong> u medijateku, a originali i Download Manager ostaju netaknuti. Provjeri ima li na hostingu dovoljno prostora.</li>
					<li>Prenose se i naziv, opis, datum objave, broj preuzimanja i ograničenje „samo za prijavljene”.</li>
					<li>Uvoz možeš pokrenuti više puta jer se već uvezeni dokumenti preskaču.</li>
				</ul>
			</div>

			<div class="cdm-panel">
				<h2>Kategorije za uvoz</h2>
				<p>
					<label><input type="checkbox" id="cdm-imp-all" checked /> <strong>Sve kategorije</strong></label>
				</p>
				<div class="cdm-cats" id="cdm-imp-cats">
					<?php self::render_tree( $terms, 0 ); ?>
				</div>
				<p><label><input type="checkbox" id="cdm-imp-uncat" checked /> Uključi i dokumente bez kategorije</label></p>
				<p class="description">Odabirom nadređene kategorije ne uvoze se automatski i podkategorije, nego ih treba posebno označiti.</p>
			</div>

			<p>
				<button type="button" class="button button-primary button-large" id="cdm-imp-start">Pokreni uvoz</button>
				<span id="cdm-imp-progress" style="margin-left:10px;font-weight:600"></span>
			</p>
			<div class="cdm-panel" id="cdm-imp-log-wrap" style="display:none">
				<h2>Zapisnik</h2>
				<ol id="cdm-imp-log" style="max-height:400px;overflow:auto;font-family:monospace;font-size:12px"></ol>
			</div>
		</div>
		<script>
		(function ($) {
			var $all = $('#cdm-imp-all'), $cats = $('#cdm-imp-cats input');
			$all.on('change', function () { $cats.prop('checked', this.checked).prop('disabled', this.checked); $('#cdm-imp-uncat').prop('checked', this.checked); }).trigger('change');

			$('#cdm-imp-start').on('click', function () {
				var all = $all.is(':checked');
				var cats = all ? [] : $cats.filter(':checked').map(function () { return this.value; }).get();
				if (!all && !cats.length && !$('#cdm-imp-uncat').is(':checked')) { alert('Odaberi barem jednu kategoriju.'); return; }
				if (!confirm('Pokrenuti uvoz?')) return;
				var $btn = $(this).prop('disabled', true), $log = $('#cdm-imp-log'), done = 0, stats = { ok: 0, skip: 0, err: 0 };
				$('#cdm-imp-log-wrap').show();
				(function step(offset) {
					$.post(ajaxurl, {
						action: 'cdm_wpdm_import', nonce: '<?php echo esc_js( $nonce ); ?>',
						offset: offset, all: all ? 1 : 0, cats: cats, uncat: $('#cdm-imp-uncat').is(':checked') ? 1 : 0
					}).done(function (r) {
						if (!r.success) { $log.append($('<li style="color:#d63638">').text(r.data.message)); $btn.prop('disabled', false); return; }
						r.data.log.forEach(function (l) {
							stats[l.type]++;
							$log.append($('<li>').css('color', l.type === 'err' ? '#d63638' : (l.type === 'skip' ? '#646970' : '')).text(l.msg));
						});
						$log.scrollTop($log[0].scrollHeight);
						done = r.data.next;
						$('#cdm-imp-progress').text(Math.min(done, r.data.total) + ' / ' + r.data.total);
						if (r.data.next < r.data.total) { step(r.data.next); }
						else {
							$('#cdm-imp-progress').html('Gotovo! Uvezeno: ' + stats.ok + ', preskočeno: ' + stats.skip + ', greške: ' + stats.err +
								' – <a href="edit.php?post_type=cdm_document">Pogledaj dokumente</a>');
							$btn.prop('disabled', false);
						}
					}).fail(function (x) {
						$log.append($('<li style="color:#d63638">').text('Greška poslužitelja (' + x.status + '). Pokušavam nastaviti…'));
						setTimeout(function () { step(offset + <?php echo (int) self::BATCH; ?>); }, 1500);
					});
				})(0);
			});
		})(jQuery);
		</script>
		<?php
	}

	private static function render_tree( $terms, $parent ) {
		$children = array_filter( $terms, function ( $t ) use ( $parent ) {
			return (int) $t->parent === (int) $parent;
		} );
		if ( ! $children ) {
			return;
		}
		echo '<ul>';
		foreach ( $children as $t ) {
			printf(
				'<li><label><input type="checkbox" value="%d" /> %s <span class="description">(%d)</span></label>',
				(int) $t->term_id,
				esc_html( $t->name ),
				(int) $t->count
			);
			self::render_tree( $terms, $t->term_id );
			echo '</li>';
		}
		echo '</ul>';
	}

	/* ------------------------------------------------------------------ */

	private static function source_query_args( $all, $cats, $uncat ) {
		$args = array(
			'post_type'      => self::SRC_PT,
			'post_status'    => self::statuses(),
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
			'posts_per_page' => -1,
		);
		if ( ! $all ) {
			$or = array( 'relation' => 'OR' );
			if ( $cats ) {
				$or[] = array( 'taxonomy' => self::SRC_TAX, 'terms' => $cats, 'include_children' => false );
			}
			if ( $uncat ) {
				$or[] = array( 'taxonomy' => self::SRC_TAX, 'operator' => 'NOT EXISTS' );
			}
			$args['tax_query'] = $or;
		}
		return $args;
	}

	public static function ajax_batch() {
		check_ajax_referer( 'cdm_wpdm_import', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Nemate ovlasti.' ), 403 );
		}
		self::ensure_source_taxonomy();
		@set_time_limit( 300 ); // phpcs:ignore

		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$all    = ! empty( $_POST['all'] );
		$uncat  = ! empty( $_POST['uncat'] );
		$cats   = isset( $_POST['cats'] ) ? array_filter( array_map( 'absint', (array) $_POST['cats'] ) ) : array();

		// Stabilan popis ID-eva (sortiran po ID-u), pa offset uvijek pokazuje na isto mjesto.
		$ids   = get_posts( self::source_query_args( $all, $cats, $uncat ) );
		$total = count( $ids );
		$batch = array_slice( $ids, $offset, self::BATCH );
		$log   = array();

		foreach ( $batch as $src_id ) {
			$log[] = self::import_one( $src_id );
		}

		wp_send_json_success( array(
			'total' => $total,
			'next'  => $offset + self::BATCH,
			'log'   => $log,
		) );
	}

	private static function import_one( $src_id ) {
		$src   = get_post( $src_id );
		$label = '#' . $src_id . ' „' . $src->post_title . '”';

		$existing = get_posts( array(
			'post_type'   => CDM_Plugin::PT,
			'post_status' => 'any',
			'meta_key'    => '_cdm_wpdm_id',
			'meta_value'  => $src_id,
			'fields'      => 'ids',
			'numberposts' => 1,
		) );
		if ( $existing ) {
			return array( 'type' => 'skip', 'msg' => $label . ': već uvezeno, preskačem.' );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// 1) Datoteke.
		$att_ids  = array();
		$problems = array();
		foreach ( self::source_files( $src_id ) as $ref ) {
			$path = self::resolve_path( $ref );
			if ( ! $path ) {
				$problems[] = 'nije pronađena: ' . $ref;
				continue;
			}
			$tmp = wp_tempnam( basename( $path ) );
			if ( ! @copy( $path, $tmp ) ) { // phpcs:ignore
				$problems[] = 'ne mogu kopirati: ' . basename( $path );
				continue;
			}
			$att = media_handle_sideload(
				array( 'name' => self::clean_filename( basename( $path ) ), 'tmp_name' => $tmp ),
				0,
				null,
				array( 'post_date' => $src->post_date, 'post_date_gmt' => $src->post_date_gmt )
			);
			if ( is_wp_error( $att ) ) {
				wp_delete_file( $tmp );
				$problems[] = basename( $path ) . ': ' . $att->get_error_message();
				continue;
			}
			$att_ids[] = (int) $att;
		}

		if ( ! $att_ids ) {
			return array( 'type' => 'err', 'msg' => $label . ': nijedna datoteka nije uvezena (' . implode( '; ', $problems ) . ').' );
		}

		// 2) Dokument.
		$doc_id = wp_insert_post( array(
			'post_type'     => CDM_Plugin::PT,
			'post_title'    => $src->post_title,
			'post_content'  => $src->post_content,
			'post_status'   => in_array( $src->post_status, array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) ? $src->post_status : 'draft',
			'post_date'     => $src->post_date,
			'post_date_gmt' => $src->post_date_gmt,
			'post_author'   => $src->post_author,
		), true );
		if ( is_wp_error( $doc_id ) ) {
			foreach ( $att_ids as $a ) {
				wp_delete_attachment( $a, true );
			}
			return array( 'type' => 'err', 'msg' => $label . ': ' . $doc_id->get_error_message() );
		}
		foreach ( $att_ids as $a ) {
			wp_update_post( array( 'ID' => $a, 'post_parent' => $doc_id ) );
		}

		update_post_meta( $doc_id, '_cdm_files', $att_ids );
		update_post_meta( $doc_id, '_cdm_wpdm_id', $src_id );
		update_post_meta( $doc_id, '_cdm_downloads', (int) get_post_meta( $src_id, '__wpdm_download_count', true ) );
		update_post_meta( $doc_id, '_cdm_members_only', self::is_members_only( $src_id ) ? 1 : 0 );

		// 3) Kategorije.
		$src_terms = wp_get_object_terms( $src_id, self::SRC_TAX );
		if ( $src_terms && ! is_wp_error( $src_terms ) ) {
			$new = array();
			foreach ( $src_terms as $t ) {
				$mapped = self::map_term( $t );
				if ( $mapped ) {
					$new[] = $mapped;
				}
			}
			wp_set_object_terms( $doc_id, $new, CDM_Plugin::TAX );
		}

		$msg = $label . ': uvezeno (' . count( $att_ids ) . ' datot.)';
		if ( $problems ) {
			$msg .= '. UPOZORENJE: ' . implode( '; ', $problems );
		}
		return array( 'type' => $problems ? 'err' : 'ok', 'msg' => $msg );
	}

	/** Popis datoteka paketa iz meta polja __wpdm_files (format se mijenjao kroz verzije). */
	private static function source_files( $src_id ) {
		$files = get_post_meta( $src_id, '__wpdm_files', true );
		if ( is_string( $files ) ) {
			$maybe = maybe_unserialize( $files );
			$files = is_array( $maybe ) ? $maybe : ( $files !== '' ? array( $files ) : array() );
		}
		$out = array();
		foreach ( (array) $files as $f ) {
			if ( is_array( $f ) ) {
				$f = isset( $f['file'] ) ? $f['file'] : ( isset( $f['path'] ) ? $f['path'] : '' );
			}
			$f = trim( (string) $f );
			if ( $f !== '' ) {
				$out[] = $f;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Pretvara referencu iz WPDM-a (ime datoteke, apsolutna putanja ili URL) u lokalnu putanju. */
	private static function resolve_path( $ref ) {
		$up   = wp_get_upload_dir();
		$base = $up['basedir'];

		$candidates = array();
		if ( preg_match( '#^https?://#i', $ref ) ) {
			// URL na istoj stranici → lokalna putanja.
			if ( strpos( $ref, $up['baseurl'] ) === 0 ) {
				$candidates[] = $base . urldecode( substr( $ref, strlen( $up['baseurl'] ) ) );
			}
			$site = content_url();
			if ( strpos( $ref, $site ) === 0 ) {
				$candidates[] = WP_CONTENT_DIR . urldecode( substr( $ref, strlen( $site ) ) );
			}
		} else {
			$candidates[] = $ref; // apsolutna putanja
			if ( defined( 'UPLOAD_DIR' ) ) {
				$candidates[] = trailingslashit( UPLOAD_DIR ) . $ref; // WPDM konstanta
			}
			$candidates[] = $base . '/download-manager-files/' . $ref;
			$candidates[] = $base . '/' . ltrim( $ref, '/' );
			$candidates[] = ABSPATH . ltrim( $ref, '/' );
		}

		foreach ( $candidates as $c ) {
			$real = realpath( $c );
			// Dozvoli samo datoteke unutar WordPress instalacije / wp-content.
			if ( $real && is_file( $real ) && is_readable( $real )
				&& ( strpos( $real, realpath( WP_CONTENT_DIR ) ) === 0 || strpos( $real, realpath( ABSPATH ) ) === 0 ) ) {
				return $real;
			}
		}
		return false;
	}

	/** WPDM imenima dodaje prefiks (npr. "1634567890wpdm_Ime.pdf"), pa ga mičemo. */
	private static function clean_filename( $name ) {
		$clean = preg_replace( '/^\d+wpdm_/', '', $name );
		return $clean !== '' ? $clean : $name;
	}

	/** WPDM: __wpdm_access je popis uloga; "guest" znači da je javno. */
	private static function is_members_only( $src_id ) {
		$access = get_post_meta( $src_id, '__wpdm_access', true );
		$access = maybe_unserialize( $access );
		if ( empty( $access ) || ! is_array( $access ) ) {
			return false;
		}
		return ! in_array( 'guest', $access, true );
	}

	/** Mapira WPDM kategoriju (s cijelom hijerarhijom) u našu taksonomiju. */
	private static function map_term( $t ) {
		$cached = get_term_meta( $t->term_id, '_cdm_mapped_term', true );
		if ( $cached && term_exists( (int) $cached, CDM_Plugin::TAX ) ) {
			return (int) $cached;
		}

		$parent = 0;
		if ( $t->parent ) {
			$p = get_term( $t->parent, self::SRC_TAX );
			if ( $p && ! is_wp_error( $p ) ) {
				$parent = (int) self::map_term( $p );
			}
		}

		$existing = get_term_by( 'slug', $t->slug, CDM_Plugin::TAX );
		if ( $existing ) {
			$id = (int) $existing->term_id;
		} else {
			$res = wp_insert_term( $t->name, CDM_Plugin::TAX, array(
				'slug'        => $t->slug,
				'parent'      => $parent,
				'description' => $t->description,
			) );
			if ( is_wp_error( $res ) ) {
				$id = isset( $res->error_data['term_exists'] ) ? (int) $res->error_data['term_exists'] : 0;
			} else {
				$id = (int) $res['term_id'];
			}
		}
		if ( $id ) {
			update_term_meta( $t->term_id, '_cdm_mapped_term', $id );
		}
		return $id;
	}

	/* ------------------------------------------------------------------ *
	 * Stari shortcodeovi nakon deaktivacije WPDM-a
	 * ------------------------------------------------------------------ */

	public static function legacy_shortcodes() {
		if ( ! shortcode_exists( 'wpdm_package' ) ) {
			add_shortcode( 'wpdm_package', array( __CLASS__, 'sc_package' ) );
		}
		if ( ! shortcode_exists( 'wpdm_category' ) ) {
			add_shortcode( 'wpdm_category', array( __CLASS__, 'sc_category' ) );
		}
	}

	public static function sc_package( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts );
		$ids  = get_posts( array(
			'post_type'   => CDM_Plugin::PT,
			'meta_key'    => '_cdm_wpdm_id',
			'meta_value'  => absint( $atts['id'] ),
			'fields'      => 'ids',
			'numberposts' => 1,
		) );
		return $ids ? CDM_Plugin::shortcode( array( 'id' => $ids[0], 'pretraga' => 'ne' ) ) : '';
	}

	public static function sc_category( $atts ) {
		$atts = shortcode_atts( array( 'id' => '' ), $atts );
		// WPDM u atributu id prima slug(ove) kategorije, odvojene zarezom.
		return CDM_Plugin::shortcode( array( 'kategorija' => $atts['id'] ) );
	}
}

CDM_WPDM_Import::init();
