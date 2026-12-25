<?php
/**
 * Read-only Bunny Video Dashboard for Content Editors and Administrators.
 *
 * Accessible to manage_cas_content and manage_options only; zero delete, purge,
 * rename, upload, or edit actions are exposed.
 */

defined( 'ABSPATH' ) || exit;

final class CAS_Bunny_Dashboard {
	const PAGE_SLUG      = 'cas-bunny-dashboard';
	const REFRESH_ACTION = 'cas_bunny_dashboard_refresh';
	const ASSET_VERSION  = '1.3.2';

	/**
	 * Register admin menu, allowlist filter, and assets.
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 25 );
		add_filter( 'cas_content_allowed_pages', array( __CLASS__, 'allow_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 20 );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	/**
	 * Whether the current user may view the read-only Bunny Video Dashboard.
	 *
	 * @return bool
	 */
	public static function can_view() {
		return current_user_can( 'manage_cas_content' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Add the dashboard slug to the restricted content role allowlist.
	 *
	 * @param string[] $pages Allowed admin page slugs.
	 * @return string[]
	 */
	public static function allow_page( $pages ) {
		$pages   = is_array( $pages ) ? $pages : array();
		$pages[] = self::PAGE_SLUG;
		return array_values( array_unique( $pages ) );
	}

	/**
	 * Register the dashboard submenu under Content Hub.
	 */
	public static function register_menu() {
		$cap = current_user_can( 'manage_cas_content' ) ? 'manage_cas_content' : 'manage_options';
		add_submenu_page(
			'cas-content-hub',
			'Bunny Video Dashboard',
			'Bunny Videos',
			$cap,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Whether the current request is the Bunny Video Dashboard screen.
	 *
	 * @return bool
	 */
	public static function is_screen() {
		$page = $_GET['page'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return is_string( $page ) && self::PAGE_SLUG === $page && self::can_view();
	}

	/**
	 * Add body class for warm Content Hub background styling.
	 *
	 * @param string $classes Existing body classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		if ( ! self::is_screen() ) {
			return $classes;
		}
		if ( ! str_contains( ' ' . $classes . ' ', ' cas-content-screen ' ) ) {
			$classes .= ' cas-content-screen';
		}
		return $classes . ' cas-bunny-dashboard-screen';
	}

	/**
	 * Enqueue dashboard-specific stylesheet and script on top of Content Hub's shared styles.
	 */
	public static function enqueue_assets() {
		if ( ! self::is_screen() ) {
			return;
		}
		$deps = array();
		if ( function_exists( 'wp_style_is' ) && wp_style_is( 'cas-content-ui', 'enqueued' ) ) {
			$deps[] = 'cas-content-ui';
		} else {
			if ( function_exists( 'cas_content_ui_fonts' ) ) {
				wp_enqueue_style( 'cas-content-fonts', cas_content_ui_fonts(), array(), null );
				$deps[] = 'cas-content-fonts';
			}
			if ( function_exists( 'cas_content_ui_stylesheet' ) ) {
				wp_enqueue_style( 'cas-content-materials', cas_content_ui_stylesheet( 'cas-content-materials' ), array(), null );
				wp_enqueue_style( 'cas-content-ui', cas_content_ui_stylesheet( 'cas-content-ui' ), array( 'cas-content-materials', 'cas-content-fonts' ), null );
				$deps = array( 'cas-content-ui' );
			}
		}
		wp_enqueue_style(
			'cas-bunny-dashboard',
			plugins_url( 'assets/dashboard.css', __FILE__ ),
			$deps,
			self::ASSET_VERSION
		);
		wp_enqueue_script(
			'cas-bunny-dashboard',
			plugins_url( 'assets/dashboard.js', __FILE__ ),
			array(),
			self::ASSET_VERSION,
			true
		);
	}

	/**
	 * Render the WordPress admin page with strict capability enforcement.
	 */
	public static function render_page() {
		if ( ! self::can_view() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view the Bunny Video Dashboard.', 'hello-elementor-child' ), '', array( 'response' => 403 ) );
		}

		$bypass_cache = false;
		if ( ! empty( $_GET['refresh'] ) && ! empty( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ) {
			if ( wp_verify_nonce( wp_unslash( $_GET['_wpnonce'] ), self::REFRESH_ACTION ) ) {
				$bypass_cache = true;
			}
		}

		if ( ! class_exists( 'CAS_Bunny_Uploader' ) || ! CAS_Bunny_Uploader::enabled() ) {
			$inventory = new WP_Error( 'cas_bunny_unconfigured', 'Bunny Stream is awaiting server configuration. No videos could be loaded.' );
		} elseif ( ! class_exists( 'CAS_Bunny_Inventory' ) ) {
			$inventory = new WP_Error( 'cas_bunny_inventory_missing', 'Bunny inventory module is unavailable.' );
		} else {
			$inventory = CAS_Bunny_Inventory::build_inventory(
				array(
					'bypass_cache'    => $bypass_cache,
					'persist_tracker' => true,
					'sign_previews'   => true,
				)
			);
		}

		$hub_url     = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=cas-content-hub' ) : '#';
		$refresh_url = function_exists( 'wp_nonce_url' ) && function_exists( 'admin_url' )
			? wp_nonce_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&refresh=1' ), self::REFRESH_ACTION )
			: '#';

		echo self::render_markup( $inventory, $hub_url, $refresh_url, $bypass_cache ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Render pure HTML markup for the read-only Bunny Video Dashboard.
	 * Separated for deterministic offline/unit testing and local visual previews.
	 *
	 * @param array|WP_Error $inventory    Result from CAS_Bunny_Inventory::build_inventory().
	 * @param string         $hub_url      URL back to Content Hub.
	 * @param string         $refresh_url  Nonce-protected read-only refresh URL.
	 * @param bool           $just_refreshed Whether cache was just bypassed.
	 * @return string Escaped HTML.
	 */
	public static function render_markup( $inventory, $hub_url, $refresh_url, $just_refreshed = false ) {
		$esc_html = static function ( $v ) {
			return function_exists( 'esc_html' ) ? esc_html( (string) $v ) : htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
		};
		$esc_attr = static function ( $v ) {
			return function_exists( 'esc_attr' ) ? esc_attr( (string) $v ) : htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
		};
		$esc_url  = static function ( $v ) {
			return function_exists( 'esc_url' ) ? esc_url( (string) $v ) : htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' );
		};

		ob_start();
		?>
		<div class="wrap cas-content-ui cas-bd-wrap" data-cas-bunny-dashboard="readonly" data-cas-rendered-at="<?php echo $esc_attr( (string) time() ); ?>">
			<header class="cas-editor-header cas-bd-header">
				<div class="cas-bd-header-main">
					<a class="cas-bd-back" href="<?php echo $esc_url( $hub_url ); ?>">&larr; Back to Content Hub</a>
					<div class="cas-bd-title-row">
						<h1>Bunny Video Dashboard</h1>
						<span class="cas-bd-readonly-pill">Read-Only</span>
					</div>
					<p class="cas-bd-subtitle">Read-only overview of your Bunny Stream library. Unassociated videos are kept for 7 days from when they become unused, then purged automatically.</p>
				</div>
				<div class="cas-bd-header-actions">
					<a class="button button-primary cas-bd-refresh-btn" href="<?php echo $esc_url( $refresh_url ); ?>">Refresh List</a>
					<?php if ( ! is_wp_error( $inventory ) && ! empty( $inventory['summary'] ) ) : ?>
						<p class="cas-bd-refreshed" aria-live="polite">
							<?php echo $just_refreshed ? 'Freshly loaded · ' : 'Updated · '; ?>
							UK: <?php echo $esc_html( $inventory['summary']['generated_uk'] ?? '—' ); ?>
							<span class="cas-bd-sep">/</span>
							HK: <?php echo $esc_html( $inventory['summary']['generated_hk'] ?? '—' ); ?>
						</p>
					<?php endif; ?>
				</div>
			</header>

			<?php if ( is_wp_error( $inventory ) ) : ?>
				<div class="cas-bd-error-card" role="alert">
					<h2>Unable to load Bunny Stream inventory</h2>
					<p><?php echo $esc_html( $inventory->get_error_message() ); ?></p>
					<p class="cas-bd-error-note">For safety, no automatic deletions run while Bunny Stream or WordPress reference checks are unavailable.</p>
					<a class="button" href="<?php echo $esc_url( $refresh_url ); ?>">Try Again</a>
				</div>
			</div>
			<?php
			return (string) ob_get_clean();
		endif;

		$summary = $inventory['summary'];
		$videos  = $inventory['videos'];
		?>

			<section class="cas-bd-kpis" aria-label="Library summary">
				<div class="cas-bd-kpi cas-leather">
					<span class="cas-bd-kpi-label">Total Bunny Videos</span>
					<strong class="cas-bd-kpi-value"><?php echo $esc_html( (int) $summary['total_count'] ); ?></strong>
				</div>
				<div class="cas-bd-kpi cas-leather cas-bd-kpi--good">
					<span class="cas-bd-kpi-label">In Use</span>
					<strong class="cas-bd-kpi-value"><?php echo $esc_html( (int) $summary['in_use_count'] ); ?></strong>
				</div>
				<div class="cas-bd-kpi cas-leather cas-bd-kpi--warn">
					<span class="cas-bd-kpi-label">Unassociated (7-Day Purge)</span>
					<strong class="cas-bd-kpi-value"><?php echo $esc_html( (int) $summary['unassociated_count'] ); ?></strong>
				</div>
				<div class="cas-bd-kpi cas-leather">
					<span class="cas-bd-kpi-label">Total Storage</span>
					<strong class="cas-bd-kpi-value"><?php echo $esc_html( $summary['total_storage_formatted'] ); ?></strong>
				</div>
				<div class="cas-bd-kpi cas-leather cas-bd-kpi--sweep">
					<span class="cas-bd-kpi-label">Next Scheduled Sweep</span>
					<?php if ( ! empty( $summary['next_sweep_ts'] ) ) : ?>
						<span class="cas-bd-kpi-tz"><strong>UK:</strong> <?php echo $esc_html( $summary['next_sweep_uk'] ); ?></span>
						<span class="cas-bd-kpi-tz"><strong>HK:</strong> <?php echo $esc_html( $summary['next_sweep_hk'] ); ?></span>
					<?php else : ?>
						<span class="cas-bd-kpi-tz">Daily WP-Cron scheduled on next site tick</span>
					<?php endif; ?>
				</div>
			</section>

			<section class="cas-bd-toolbar" aria-label="Filter and display controls">
				<div class="cas-bd-tabs" role="tablist" aria-label="Filter videos">
					<button type="button" class="cas-bd-tab is-active" role="tab" aria-selected="true" data-cas-filter="all">
						All <span class="cas-bd-count"><?php echo $esc_html( (int) $summary['total_count'] ); ?></span>
					</button>
					<button type="button" class="cas-bd-tab" role="tab" aria-selected="false" data-cas-filter="in_use">
						In Use <span class="cas-bd-count"><?php echo $esc_html( (int) $summary['in_use_count'] ); ?></span>
					</button>
					<button type="button" class="cas-bd-tab" role="tab" aria-selected="false" data-cas-filter="unassociated">
						Unassociated <span class="cas-bd-count"><?php echo $esc_html( (int) $summary['unassociated_count'] ); ?></span>
					</button>
					<button type="button" class="cas-bd-tab" role="tab" aria-selected="false" data-cas-filter="processing_failed">
						Processing / Failed <span class="cas-bd-count"><?php echo $esc_html( (int) $summary['processing_failed_count'] ); ?></span>
					</button>
				</div>

				<div class="cas-bd-tools-right">
					<label class="cas-bd-search-wrap">
						<span class="screen-reader-text">Search videos</span>
						<input type="search" class="cas-bd-search" id="cas-bd-search" placeholder="Search title, course, lesson, or GUID…" autocomplete="off" />
					</label>

					<div class="cas-bd-col-menu-wrap">
						<button type="button" class="button cas-bd-col-toggle" id="cas-bd-col-toggle" aria-expanded="false" aria-controls="cas-bd-col-popover">
							Columns
						</button>
						<div class="cas-bd-col-popover" id="cas-bd-col-popover" role="region" aria-label="Choose table columns" hidden>
							<p class="cas-bd-col-heading">Toggle optional columns</p>
							<label><input type="checkbox" data-cas-col-toggle="status" checked /> Status</label>
							<label><input type="checkbox" data-cas-col-toggle="duration" checked /> Duration</label>
							<label><input type="checkbox" data-cas-col-toggle="storage" /> Storage Size</label>
							<label><input type="checkbox" data-cas-col-toggle="resolution" /> Resolution &amp; Encoding</label>
							<label><input type="checkbox" data-cas-col-toggle="format" /> Format / Extension</label>
							<label><input type="checkbox" data-cas-col-toggle="guid" /> Bunny Video ID (GUID)</label>
							<label><input type="checkbox" data-cas-col-toggle="views" /> Views</label>
						</div>
					</div>
				</div>
			</section>

			<div class="cas-bd-table-card">
				<div class="cas-bd-table-scroll">
					<table class="cas-bd-table" id="cas-bd-table">
						<thead class="cas-leather">
							<tr>
								<th scope="col" class="cas-bd-col-video">Video</th>
								<th scope="col" class="cas-bd-col-course">Associated Course</th>
								<th scope="col" class="cas-bd-col-placement">Associated Video / Placement</th>
								<th scope="col" class="cas-bd-col-uploaded">Uploaded (UK &amp; HK)</th>
								<th scope="col" class="cas-bd-col-purge">Estimated Purge (UK &amp; HK)</th>
								<th scope="col" data-cas-col="status">Status</th>
								<th scope="col" data-cas-col="duration">Duration</th>
								<th scope="col" data-cas-col="storage" hidden>Storage Size</th>
								<th scope="col" data-cas-col="resolution" hidden>Resolution &amp; Encoding</th>
								<th scope="col" data-cas-col="format" hidden>Format / Extension</th>
								<th scope="col" data-cas-col="guid" hidden>Bunny Video ID (GUID)</th>
								<th scope="col" data-cas-col="views" hidden>Views</th>
							</tr>
						</thead>
						<tbody id="cas-bd-tbody">
							<?php if ( empty( $videos ) ) : ?>
								<tr class="cas-bd-empty-static">
									<td colspan="12">No videos found in this Bunny Stream library.</td>
								</tr>
							<?php else : ?>
								<?php foreach ( $videos as $v ) : ?>
									<?php
									$in_use      = ! empty( $v['protected'] );
									$is_ready    = 'ready' === $v['status_key'];
									$can_preview = $is_ready && ! empty( $v['preview_url'] );
									$search_blob = strtolower(
										implode(
											' ',
											array(
												$v['title'],
												$v['course_title'],
												$v['placement_label'],
												$v['guid'],
												$v['trash_note'],
											)
										)
									);
									$course_display = '' !== $v['course_title']
										? $v['course_title']
										: ( $in_use ? 'Site Content' : 'Unassociated' );
									?>
									<tr
										class="cas-bd-row<?php echo $in_use ? '' : ' is-unassociated'; ?>"
										data-cas-in-use="<?php echo $in_use ? '1' : '0'; ?>"
										data-cas-status="<?php echo $esc_attr( $v['status_key'] ); ?>"
										data-cas-search="<?php echo $esc_attr( $search_blob ); ?>"
									>
										<td class="cas-bd-cell-video">
											<div class="cas-bd-video-item">
												<?php if ( $can_preview ) : ?>
													<button
														type="button"
														class="cas-bd-thumb-btn"
														data-cas-preview-trigger
														aria-label="<?php echo $esc_attr( 'Preview ' . $v['title'] ); ?>"
														data-preview-url="<?php echo $esc_attr( $v['preview_url'] ); ?>"
														data-title="<?php echo $esc_attr( $v['title'] ); ?>"
														data-status="<?php echo $esc_attr( $v['status_label'] ); ?>"
														data-status-key="<?php echo $esc_attr( $v['status_key'] ); ?>"
														data-course="<?php echo $esc_attr( $course_display ); ?>"
														data-placement="<?php echo $esc_attr( $v['placement_label'] ); ?>"
														data-duration="<?php echo $esc_attr( $v['duration_formatted'] ); ?>"
														data-storage="<?php echo $esc_attr( $v['storage_formatted'] ); ?>"
														data-resolution="<?php echo $esc_attr( $v['resolution_label'] ); ?>"
														data-format="<?php echo $esc_attr( $v['format_label'] ); ?>"
														data-uploaded-uk="<?php echo $esc_attr( $v['uploaded_uk'] ); ?>"
														data-uploaded-hk="<?php echo $esc_attr( $v['uploaded_hk'] ); ?>"
														data-purge-uk="<?php echo $esc_attr( $in_use ? '' : $v['estimated_purge_uk'] ); ?>"
														data-purge-hk="<?php echo $esc_attr( $in_use ? '' : $v['estimated_purge_hk'] ); ?>"
														data-purge-rel="<?php echo $esc_attr( $in_use ? '' : $v['estimated_purge_relative'] ); ?>"
													>
												<?php else : ?>
													<div class="cas-bd-thumb-box">
												<?php endif; ?>
													<?php
													$show_thumb = ! empty( $v['thumbnail_url'] )
														&& ( ! class_exists( 'CAS_Bunny_Inventory' ) || CAS_Bunny_Inventory::is_displayable_thumbnail_url( $v['thumbnail_url'] ) );
													if ( $show_thumb ) :
														?>
														<img src="<?php echo $esc_url( $v['thumbnail_url'] ); ?>" alt="" loading="lazy" class="cas-bd-thumb-img" onerror="this.hidden=true" />
													<?php endif; ?>
													<span class="cas-bd-thumb-fallback" aria-hidden="true"><span class="cas-bd-play-glyph">&#9654;</span></span>
												<?php echo $can_preview ? '</button>' : '</div>'; ?>

												<div class="cas-bd-video-meta">
													<span class="cas-bd-video-title"><?php echo $esc_html( $v['title'] ); ?></span>
													<?php if ( $can_preview ) : ?>
														<button
															type="button"
															class="cas-bd-preview-link"
															data-cas-preview-trigger
															data-preview-url="<?php echo $esc_attr( $v['preview_url'] ); ?>"
															data-title="<?php echo $esc_attr( $v['title'] ); ?>"
															data-status="<?php echo $esc_attr( $v['status_label'] ); ?>"
															data-status-key="<?php echo $esc_attr( $v['status_key'] ); ?>"
															data-course="<?php echo $esc_attr( $course_display ); ?>"
															data-placement="<?php echo $esc_attr( $v['placement_label'] ); ?>"
															data-duration="<?php echo $esc_attr( $v['duration_formatted'] ); ?>"
															data-storage="<?php echo $esc_attr( $v['storage_formatted'] ); ?>"
															data-resolution="<?php echo $esc_attr( $v['resolution_label'] ); ?>"
															data-format="<?php echo $esc_attr( $v['format_label'] ); ?>"
															data-uploaded-uk="<?php echo $esc_attr( $v['uploaded_uk'] ); ?>"
															data-uploaded-hk="<?php echo $esc_attr( $v['uploaded_hk'] ); ?>"
															data-purge-uk="<?php echo $esc_attr( $in_use ? '' : $v['estimated_purge_uk'] ); ?>"
															data-purge-hk="<?php echo $esc_attr( $in_use ? '' : $v['estimated_purge_hk'] ); ?>"
															data-purge-rel="<?php echo $esc_attr( $in_use ? '' : $v['estimated_purge_relative'] ); ?>"
														>Preview</button>
													<?php else : ?>
														<span class="cas-bd-no-preview">Preview unavailable</span>
													<?php endif; ?>
												</div>
											</div>
										</td>

										<td class="cas-bd-cell-course">
											<?php if ( $in_use ) : ?>
												<span class="cas-bd-course-name"><?php echo $esc_html( $course_display ); ?></span>
												<?php if ( ! empty( $v['course_status_label'] ) ) : ?>
													<span class="cas-bd-pill cas-bd-pill--course-<?php echo $esc_attr( $v['course_status'] ); ?>"><?php echo $esc_html( $v['course_status_label'] ); ?></span>
												<?php endif; ?>
											<?php else : ?>
												<span class="cas-bd-pill cas-bd-pill--unassociated">Unassociated</span>
												<?php if ( ! empty( $v['trash_note'] ) ) : ?>
													<span class="cas-bd-subnote"><?php echo $esc_html( $v['trash_note'] ); ?></span>
												<?php endif; ?>
											<?php endif; ?>
										</td>

										<td class="cas-bd-cell-placement">
											<span class="cas-bd-placement-text<?php echo $in_use ? '' : ' is-muted'; ?>"><?php echo $esc_html( $v['placement_label'] ); ?></span>
										</td>

										<td class="cas-bd-cell-tz">
											<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">UK</span> <?php echo $esc_html( $v['uploaded_uk'] ); ?></div>
											<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">HK</span> <?php echo $esc_html( $v['uploaded_hk'] ); ?></div>
										</td>

										<td class="cas-bd-cell-purge">
											<?php if ( ! $in_use && ! empty( $v['estimated_purge_at'] ) ) : ?>
												<span class="cas-bd-pill cas-bd-pill--purge"><?php echo $esc_html( $v['estimated_purge_relative'] ); ?></span>
												<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">UK</span> <?php echo $esc_html( $v['estimated_purge_uk'] ); ?></div>
												<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">HK</span> <?php echo $esc_html( $v['estimated_purge_hk'] ); ?></div>
											<?php elseif ( ! empty( $v['in_trash'] ) ) : ?>
												<span class="cas-bd-inuse-dash" title="Protected while in WordPress Trash until emptied">—</span>
											<?php else : ?>
												<span class="cas-bd-inuse-dash" title="Protected while linked on the site">—</span>
											<?php endif; ?>
										</td>

										<td data-cas-col="status">
											<span class="cas-bd-pill cas-bd-pill--status-<?php echo $esc_attr( $v['status_key'] ); ?>"><?php echo $esc_html( $v['status_label'] ); ?></span>
										</td>

										<td data-cas-col="duration" class="cas-bd-num"><?php echo $esc_html( $v['duration_formatted'] ); ?></td>

										<td data-cas-col="storage" class="cas-bd-num" hidden><?php echo $esc_html( $v['storage_formatted'] ); ?></td>

										<td data-cas-col="resolution" hidden><?php echo $esc_html( $v['resolution_label'] ); ?></td>

										<td data-cas-col="format" hidden><?php echo $esc_html( $v['format_label'] ); ?></td>

										<td data-cas-col="guid" hidden>
											<div class="cas-bd-guid-wrap">
												<code class="cas-bd-guid"><?php echo $esc_html( $v['guid'] ); ?></code>
												<button type="button" class="cas-bd-copy-guid" data-copy-guid="<?php echo $esc_attr( $v['guid'] ); ?>">Copy</button>
											</div>
										</td>

										<td data-cas-col="views" class="cas-bd-num" hidden><?php echo $esc_html( number_format( (int) $v['views'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
				<p class="cas-bd-empty-filter" id="cas-bd-empty-filter" hidden>No videos match the current filter and search.</p>
			</div>

			<div class="cas-bd-modal" id="cas-bd-spotlight" role="dialog" aria-modal="true" aria-labelledby="cas-bd-spotlight-title" hidden>
				<div class="cas-bd-modal-backdrop" data-cas-modal-close></div>
				<div class="cas-bd-modal-dialog">
					<div class="cas-bd-modal-head">
						<div class="cas-bd-modal-title-wrap">
							<span class="cas-bd-readonly-pill cas-bd-readonly-pill--dark">Read-only Preview</span>
							<h2 id="cas-bd-spotlight-title">Video preview</h2>
						</div>
						<button type="button" class="cas-bd-modal-close" data-cas-modal-close aria-label="Close preview">&times;</button>
					</div>
					<div class="cas-bd-modal-expiry" id="cas-bd-spotlight-expiry" role="alert" hidden style="padding:12px 22px;background:#5e2408;color:#fff8e5;border-bottom:1px solid rgba(208,168,119,0.35);font-size:13.5px;line-height:1.5;">
						Preview links expire after 1 hour. This page has been open for over 55 minutes — click <a class="cas-bd-modal-refresh-link" href="<?php echo $esc_url( $refresh_url ); ?>" style="color:#ffdca8;text-decoration:underline;font-weight:600;">Refresh List</a> for a fresh signed preview URL.
					</div>
					<div class="cas-bd-modal-player" id="cas-bd-spotlight-player">
						<div class="cas-bd-modal-loading" id="cas-bd-spotlight-loading" hidden>Loading signed Bunny player…</div>
					</div>
					<dl class="cas-bd-modal-meta" id="cas-bd-spotlight-meta">
						<div><dt>Course</dt><dd data-meta="course">—</dd></div>
						<div><dt>Placement</dt><dd data-meta="placement">—</dd></div>
						<div><dt>Status</dt><dd data-meta="status">—</dd></div>
						<div><dt>Duration</dt><dd data-meta="duration">—</dd></div>
						<div><dt>Storage Size</dt><dd data-meta="storage">—</dd></div>
						<div><dt>Resolution &amp; Encoding</dt><dd data-meta="resolution">—</dd></div>
						<div><dt>Format</dt><dd data-meta="format">—</dd></div>
						<div><dt>Uploaded (UK &amp; HK)</dt><dd data-meta="uploaded">—</dd></div>
						<div data-meta-purge-row hidden><dt>Estimated Purge (UK &amp; HK)</dt><dd data-meta="purge">—</dd></div>
					</dl>
				</div>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
