<?php
/**
 * Lesson page.
 *
 * Mirrors the prototype's lesson.dc.html structure so the existing CSS applies. Course
 * values come from Tutor; the fixed teaching quote is owner-approved. The prototype swaps
 * lessons in script; in WordPress each lesson is its own address. The phase list becomes
 * links and progress is Tutor's own, kept server-side.
 *
 * HOW IT IS WIRED. Tutor's `learning-area/index.php` is the stock learning area: a dark
 * navy app shell that is not the agreed design. Forking that 226-line file would freeze a
 * copy of it and go stale with every Tutor release, and it also handles quizzes, quiz
 * attempts and the course sub-pages, none of which this file touches. So this claims only
 * the ordinary lesson view through `template_include` — the same route inc/cas-course-single.php
 * takes for the single course — and hands everything else back to Tutor untouched.
 *
 * Tutor still owns student access, progress and completion. The student access test is Tutor's own
 * CourseModel::has_course_content_access(), the same call the stock template makes. A separate
 * current-course-author exception at this page's gate permits the verified limited editor to
 * preview their own work, without enrolment or a global Tutor-access override. Everyone else
 * refused by Tutor falls through to its enrolment / sign-in screen. Completing a lesson
 * is Tutor's own form post (`tutor_action=tutor_complete_lesson`, with its nonce), so its
 * checks and its `tutor_lesson_completed_*` hooks all run.
 *
 * WHAT THE PROTOTYPE HAS THAT THIS DOES NOT, and why:
 *   - the "Share your skies" band and the finish card's
 *     heading and blurb are the prototype's own demo copy. Nothing in Tutor holds them and
 *     none of it is Crystal's supplied wording, so none of it is invented here.
 *   - The course films card and multi-part lessons need data Tutor does not hold.
 *   - Portrait lessons are pillarboxed in the prototype from a measurement taken at import.
 *     Tutor stores no orientation, so every film is shown in the 16:9 stage.
 *   - Quizzes and assignments are not ported; they keep Tutor's own screens.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/cas-lesson-restart.php';

/** View-only author decision; capability mapping uses the separate helper's explicit checked user ID. */
function cas_lesson_author_course( $lesson_id ) {
	return function_exists( 'cas_content_author_lesson_course' ) ? cas_content_author_lesson_course( $lesson_id, get_current_user_id() ) : 0;
}

/**
 * The course a lesson belongs to, or 0.
 *
 * @param int $lesson_id Lesson post ID.
 *
 * @return int
 */
function cas_lesson_course_id( $lesson_id ) {
	$author_course = cas_lesson_author_course( $lesson_id );
	if ( $author_course ) {
		return $author_course;
	}
	if ( ! function_exists( 'tutor_utils' ) ) {
		return 0;
	}

	return (int) tutor_utils()->get_course_id_by_subcontent( $lesson_id );
}

/**
 * Whether this request is the ordinary lesson view that this file renders.
 *
 * Anything else — another post type, a learning-area sub-page, or a visitor refused by both
 * the narrow author check and Tutor — is left to Tutor. Memoised because the asset hook and
 * the template filter both ask.
 *
 * @return bool
 */
function cas_lesson_is_ours() {
	static $ours = null;

	if ( null !== $ours ) {
		return $ours;
	}

	$ours = false;

	if ( ! is_singular( 'lesson' ) || ! class_exists( '\Tutor\Models\CourseModel' ) ) {
		return $ours;
	}

	// Course sub-pages ("Course info" and the like) are addressed with ?subpage=.
	if ( isset( $_GET['subpage'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return $ours;
	}

	$lesson_id = get_queried_object_id();
	$course_id = cas_lesson_course_id( $lesson_id );

	if ( ! $lesson_id || ! $course_id ) {
		return $ours;
	}
	if ( cas_lesson_author_course( $lesson_id ) === $course_id ) {
		return $ours = true;
	}
	try {
		$enrolled = \Tutor\Models\EnrollmentModel::is_enrolled( $course_id );
		$public = \TUTOR\Course_List::is_public( $course_id );
		// A limited editor's stale instructor link must not substitute for actual course authorship.
		if ( function_exists( 'cas_content_is_user' ) && cas_content_is_user( get_current_user_id() )
			&& ! $enrolled && ! $public && ! get_post_meta( $lesson_id, '_is_preview', true ) ) {
			return $ours;
		}
		$ours = (bool) \Tutor\Models\CourseModel::has_course_content_access(
			array(
				'current_post_type' => 'lesson',
				'current_post_id'   => $lesson_id,
				'course_id'         => $course_id,
				'is_public'         => $public,
				'is_enrolled'       => $enrolled,
			)
		);
	} catch ( \Throwable $e ) {
		$ours = false;
	}

	return $ours;
}

/** Every singular lesson response may contain paid content or signed Bunny video URLs; never cache it. */
function cas_lesson_send_nocache_headers() {
	if ( ! is_singular( 'lesson' ) ) {
		return;
	}
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	do_action( 'litespeed_control_set_nocache', 'Lesson signed video URLs' );
	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
		header( 'Vary: Cookie', false );
	}
}
add_action( 'template_redirect', 'cas_lesson_send_nocache_headers', -10 );

/**
 * Authorization gate for signing Bunny _video tokens on lesson records.
 *
 * Keeps protected inc/cas-video-token.php untouched while ensuring unauthorized callers
 * reading _video metadata on a paid lesson never receive a signed Bunny URL.
 */
function cas_lesson_can_sign_video( $lesson_id ) {
	$lesson_id = (int) $lesson_id;
	if ( $lesson_id <= 0 || 'lesson' !== get_post_type( $lesson_id ) ) {
		return true;
	}
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}
	if ( (bool) get_post_meta( $lesson_id, '_is_preview', true ) ) {
		return true;
	}
	if ( cas_lesson_author_course( $lesson_id ) || current_user_can( 'edit_post', $lesson_id ) ) {
		return true;
	}
	$course_id = cas_lesson_course_id( $lesson_id );
	if ( $course_id > 0 ) {
		if ( class_exists( '\TUTOR\Course_List' ) && \TUTOR\Course_List::is_public( $course_id ) ) {
			return true;
		}
		if ( is_user_logged_in() && class_exists( '\Tutor\Models\EnrollmentModel' ) && \Tutor\Models\EnrollmentModel::is_enrolled( $course_id ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Intercept unauthorized _video metadata reads on lessons before cas-video-token.php (priority 10)
 * signs embedded mediadelivery.net URLs, returning the raw unsigned meta values instead.
 */
function cas_lesson_gate_video_token_meta( $value, $object_id, $meta_key, $single ) {
	static $busy = false;
	if ( $busy || '_video' !== $meta_key || null !== $value || 'lesson' !== get_post_type( (int) $object_id ) ) {
		return $value;
	}
	$busy = true;
	try {
		$allowed = cas_lesson_can_sign_video( (int) $object_id );
	} finally {
		$busy = false;
	}
	if ( $allowed ) {
		return $value;
	}
	if ( function_exists( 'wp_cache_get' ) ) {
		$meta_cache = wp_cache_get( (int) $object_id, 'post_meta' );
		if ( ! is_array( $meta_cache ) && function_exists( 'update_meta_cache' ) ) {
			$all        = update_meta_cache( 'post', array( (int) $object_id ) );
			$meta_cache = is_array( $all ) && isset( $all[ (int) $object_id ] ) ? $all[ (int) $object_id ] : null;
		}
		if ( is_array( $meta_cache ) && isset( $meta_cache['_video'] ) && is_array( $meta_cache['_video'] ) ) {
			return array_map( 'maybe_unserialize', $meta_cache['_video'] );
		}
		return $value;
	}
	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_col' ) && method_exists( $wpdb, 'prepare' ) ) {
		$rows = (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_video'", (int) $object_id ) );
		if ( $rows ) {
			return array_map( 'maybe_unserialize', $rows );
		}
	}
	return $value;
}
add_filter( 'get_post_metadata', 'cas_lesson_gate_video_token_meta', 9, 4 );

/**
 * Tutor swaps the learning-area template in through `template_include`, so the theme file
 * has to be claimed back at a later priority. See the note at the top of this file for why
 * this is a route and not a fork of Tutor's own template.
 */
add_filter(
	'template_include',
	function ( $template ) {
		if ( ! cas_lesson_is_ours() ) {
			return $template;
		}

		$own = get_stylesheet_directory() . '/single-lesson.php';

		return file_exists( $own ) ? $own : $template;
	},
	999
);

function cas_lesson_total_runtime( $seconds ) {
	return cas_compact_video_duration( $seconds );
}

/**
 * Print one lesson row's length as m:ss, the way the prototype's fmt0() does.
 *
 * @param int $seconds Length in seconds.
 *
 * @return string
 */
function cas_lesson_clock( $seconds ) {
	$seconds = max( 0, (int) $seconds );

	return floor( $seconds / 60 ) . ':' . str_pad( (string) ( $seconds % 60 ), 2, '0', STR_PAD_LEFT );
}

/**
 * Whether the current visitor may open a lesson that is not free, public or theirs by
 * enrolment. The verified current course author has a separate page-local preview exception;
 * other visitors retain Tutor's own test.
 *
 * @param int $lesson_id Lesson post ID.
 * @param int $course_id Course post ID.
 *
 * @return bool
 */
function cas_lesson_can_open( $lesson_id, $course_id ) {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	try {
		$author_course = cas_lesson_author_course( $lesson_id );
		if ( $author_course ) {
			return $author_course === (int) $course_id;
		}
		if ( function_exists( 'cas_content_is_user' ) && cas_content_is_user( get_current_user_id() )
			&& ! get_post_meta( $lesson_id, '_is_preview', true ) && ! \Tutor\Models\EnrollmentModel::is_enrolled( $course_id ) ) {
			return false;
		}
		return (bool) \Tutor\Models\CourseModel::has_course_content_access(
			array(
				'current_post_type' => 'lesson',
				'current_post_id'   => (int) $lesson_id,
				'course_id'         => (int) $course_id,
				'is_public'         => false,
				'is_enrolled'       => false,
			)
		);
	} catch ( \Throwable $e ) {
		return false;
	}
}

/**
 * Every lesson of a course, in Tutor's own order, with the state the page needs.
 *
 * Read from the same topics -> lessons tree the single-course syllabus reads, so the two
 * cannot disagree about order or count.
 *
 * @param int $course_id Course post ID.
 *
 * @return array{ topics: int, items: array<int, array<string, mixed>> }
 */
function cas_lesson_outline( $course_id ) {
	$user_id  = get_current_user_id();
	$enrolled = (bool) \Tutor\Models\EnrollmentModel::is_enrolled( $course_id );
	$public   = (bool) \TUTOR\Course_List::is_public( $course_id );
	$author   = (int) $course_id > 0 && cas_lesson_author_course( get_queried_object_id() ) === (int) $course_id;
	$statuses = $author ? array( 'publish', 'draft', 'pending', 'private', 'future', 'auto-draft' ) : 'publish';
	$times = cas_course_video_times( $course_id, $statuses );
	$items = array();

	foreach ( $times['topics'] as $ti => $topic ) {
		foreach ( $topic['lessons'] as $lesson ) {
			$preview = (bool) get_post_meta( $lesson['id'], '_is_preview', true );

			$items[] = array(
				'id'       => (int) $lesson['id'],
				'title'    => get_the_title( $lesson['id'] ),
				'topic'    => (int) $ti,
				'topic_t'  => get_the_title( $topic['id'] ),
				'thumb'    => (int) get_post_thumbnail_id( $lesson['id'] ),
				'seconds'  => $lesson['seconds'],
				'open'     => $enrolled || $public || $preview || cas_lesson_can_open( $lesson['id'], $course_id ),
				'done'     => $user_id && $enrolled && (bool) tutor_utils()->is_completed_lesson( $lesson['id'], $user_id ),
				'url'      => get_permalink( $lesson['id'] ),
			);
		}
	}

	return array(
		'topics' => count( $times['topics'] ),
		'items'  => $items,
	);
}

/**
 * The film for a lesson, as the stage should draw it.
 *
 * Every lesson on this site stores its film as an embed snippet (`source_embedded`) that
 * points at the video host. The prototype's stage is a poster with the player's own
 * iframe laid over it, so the address is lifted out of the snippet and the frame is drawn
 * here. That address is read through get_post_meta(), which inc/cas-video-token.php signs
 * as it is read, and is passed through cas_video_sign_url() as well. That call leaves an
 * address that already carries a signature exactly as it found it, and returns it
 * unchanged when no signing key is configured.
 *
 * A lesson with a different kind of source (YouTube, Vimeo, an uploaded file) keeps
 * Tutor's own player markup, so nothing that works today stops working.
 *
 * @param int $lesson_id Lesson post ID.
 *
 * @return array{ src: string, native: string }
 */
function cas_lesson_film( $lesson_id ) {
	$film  = array(
		'src'    => '',
		'native' => '',
	);
	$video = get_post_meta( $lesson_id, '_video', true );

	if ( ! is_array( $video ) || empty( $video['source'] ) ) {
		return $film;
	}

	if ( 'embedded' === $video['source'] && ! empty( $video['source_embedded'] ) ) {
		if ( preg_match( '~\bsrc\s*=\s*(["\'])(.*?)\1~i', (string) $video['source_embedded'], $m ) ) {
			$src = html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' );

			if ( function_exists( 'cas_video_sign_url' ) && ( 'lesson' !== get_post_type( $lesson_id ) || cas_lesson_can_sign_video( $lesson_id ) ) ) {
				$src = cas_video_sign_url( $src );
			}

			$film['src'] = $src;
		}

		return $film;
	}

	if ( function_exists( 'tutor_lesson_video' ) && function_exists( 'tutor_utils' ) ) {
		$info = tutor_utils()->get_video_info( $lesson_id );

		if ( is_object( $info ) && ! empty( $info->source ) ) {
			$film['native'] = (string) tutor_lesson_video( false );
		}
	}

	return $film;
}

/**
 * A lesson's attachments, split the way the prototype splits them: the pictures the lesson
 * is painted from, and everything else.
 *
 * @param int $lesson_id Lesson post ID.
 *
 * @return array{ photos: array<int, object>, files: array<int, object> }
 */
function cas_lesson_attachments( $lesson_id ) {
	$out = array(
		'photos' => array(),
		'files'  => array(),
	);

	if ( ! function_exists( 'tutor_utils' ) ) {
		return $out;
	}

	foreach ( (array) tutor_utils()->get_attachments( $lesson_id ) as $att ) {
		if ( empty( $att->id ) || empty( $att->url ) ) {
			continue;
		}

		if ( wp_attachment_is_image( (int) $att->id ) ) {
			$out['photos'][] = $att;
		} else {
			$out['files'][] = $att;
		}
	}

	return $out;
}

/**
 * The inline icon on a download row. The prototype draws two: a document and a picture.
 *
 * @param object $att Tutor attachment record.
 *
 * @return string
 */
function cas_lesson_file_icon( $att ) {
	$paths = 'image' === ( $att->icon ?? '' )
		? '<rect x="3" y="5" width="18" height="14" rx="2"></rect><circle cx="8.5" cy="10" r="1.5"></circle><path d="M21 16l-5-5-9 8"></path>'
		: '<rect x="5" y="3" width="14" height="18" rx="2"></rect><path d="M9 8h6M9 12h6M9 16h4"></path>';

	return '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $paths . '</svg>';
}

/**
 * The lesson page.
 *
 * @return string
 */
function cas_render_lesson() {
	$lesson_id = get_queried_object_id();
	$course_id = cas_lesson_course_id( $lesson_id );

	if ( ! $lesson_id || ! $course_id ) {
		return '';
	}

	$user_id  = get_current_user_id();
	$enrolled = (bool) \Tutor\Models\EnrollmentModel::is_enrolled( $course_id );
	$outline  = cas_lesson_outline( $course_id );
	$items    = $outline['items'];
	$phased   = $outline['topics'] > 1;
	$position = 0;

	foreach ( $items as $i => $item ) {
		if ( $item['id'] === $lesson_id ) {
			$position = $i;
			break;
		}
	}

	$current = $items[ $position ] ?? null;
	$next    = $items[ $position + 1 ] ?? null;
	$title   = get_the_title( $course_id );
	$stats   = tutor_utils()->get_course_completed_percent( $course_id, $user_id, true );
	$done_n  = (int) ( $stats['completed_count'] ?? 0 );
	$total_n = (int) ( $stats['total_count'] ?? count( $items ) );
	$percent = $total_n ? (int) round( $done_n / $total_n * 100 ) : 0;
	$film    = cas_lesson_film( $lesson_id );
	$attach  = cas_lesson_attachments( $lesson_id );
	$author = cas_lesson_author_course( $lesson_id ) === (int) $course_id;
	$may_files = $enrolled || current_user_can( 'manage_options' ) || $author;
	$course_files = function_exists( 'tutor_utils' ) ? (array) tutor_utils()->get_attachments( $course_id ) : array();
	if ( $author && ! $enrolled && ! current_user_can( 'manage_options' ) ) {
		// Stage permission is not file permission: the separate provenance/download handler decides each file.
		$can_file = static function ( $file ) {
			return ! empty( $file->id ) && function_exists( 'cas_private_author_can_download' ) && cas_private_author_can_download( (int) $file->id );
		};
		$course_files = array_values( array_filter( $course_files, $can_file ) );
		foreach ( array( 'photos', 'files' ) as $group ) {
			$attach[ $group ] = array_values( array_filter( $attach[ $group ], $can_file ) );
		}
	}
	$files   = $may_files ? array_values( array_column( array_merge( $course_files, $attach['files'] ), null, 'id' ) ) : array();
	$cats    = wp_get_post_terms( $course_id, 'course-category', array( 'fields' => 'names' ) );
	$tag     = ( ! is_wp_error( $cats ) && $cats ) ? $cats[0] : '';
	$level   = (string) get_post_meta( $course_id, '_tutor_course_level', true );
	$level   = $level ? ucfirst( str_replace( '-', ' ', $level ) ) : '';
	$runtime = cas_lesson_total_runtime( array_sum( array_column( $items, 'seconds' ) ) );
	// Design Direction §1.4.9/§8.1 requires the lesson's description, despite the prototype's course-level copy.
	$lesson_body = trim( strip_shortcodes( cas_raw_content_without_image_captions( (string) get_post_field( 'post_content', $lesson_id ) ) ) );
	if ( '' !== $lesson_body ) {
		$lesson_body = trim( (string) preg_replace( '#<p>(?:\s|&nbsp;|\xC2\xA0)*</p>#i', '', $lesson_body ) );
	}
	$thumb   = $current ? $current['thumb'] : 0;
	$is_tall = false;

	if ( $thumb ) {
		$meta    = wp_get_attachment_metadata( $thumb );
		$is_tall = ! empty( $meta['width'] ) && ! empty( $meta['height'] ) && $meta['height'] > $meta['width'];
	}

	$facts = array_filter(
		array(
			'Media'        => $tag,
			'Level'        => $level,
			'Lessons'      => $items ? (string) count( $items ) : '',
			'Running time' => $runtime ? '~' . $runtime : '',
			'Taught by'    => 'Crystal Lau',
		)
	);

	ob_start();
	?>
	<header class="page-hero">
		<div class="container">
			<div class="crumbs"><a href="<?php echo esc_url( cas_page_url( 'courses' ) ); ?>">Courses</a> <span aria-hidden="true">&rarr;</span> <a id="lx-course-link" href="<?php echo esc_url( get_permalink( $course_id ) ); ?>"><?php echo esc_html( $title ); ?></a></div>
			<div class="lesson-meta-row" id="lx-meta">
				<?php foreach ( $facts as $label => $value ) : ?>
					<span class="lf"><i><?php echo esc_html( $label ); ?></i><?php echo esc_html( $value ); ?></span>
				<?php endforeach; ?>
			</div>
			<div class="logo2"><img src="<?php echo esc_url( cas_brand_image( 'cas_logo2' ) ); ?>" alt="Crystal Lau Art" decoding="async"></div>
		</div>
	</header>

	<main class="container" id="content" tabindex="-1" style="padding-bottom:30px;">
		<div class="lesson-cols">

			<div>
				<div class="player">
					<div class="stage<?php echo ( $film['src'] || $film['native'] ) ? ' has-video' : ' is-missing'; ?><?php echo $is_tall ? ' is-poster-tall' : ''; ?>" id="stage">
						<?php
						if ( $thumb ) {
							echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput -- escapes its own attributes.
								$thumb,
								'large',
								false,
								array(
									'class'         => 'poster',
									'id'            => 'stage-poster',
									'alt'           => $current ? sprintf( 'Lesson %d — %s', $position + 1, $current['title'] ) : '',
									'sizes'         => '(max-width: 1024px) 94vw, (max-width: 1280px) 64vw, 56vw',
									'fetchpriority' => 'high',
									'decoding'      => 'async',
								)
							);
						}
						?>
						<?php if ( $film['src'] ) : ?>
							<iframe class="gdrive-frame" id="gdrive-frame" title="Lesson video player" data-cas-media-src="<?php echo esc_url( $film['src'] ); ?>" allow="autoplay; fullscreen" loading="lazy"></iframe>
						<?php elseif ( $film['native'] ) : ?>
							<div class="cas-lesson-native"><?php echo cas_privacy_video_html( $film['native'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- Tutor's own player markup. ?></div>
						<?php endif; ?>
						<div class="stage-missing" id="stage-missing">Video coming soon</div>
						<span class="unit-flag" id="unit-flag"><?php echo esc_html( sprintf( 'Lesson %d — %s', $position + 1, $current ? $current['title'] : '' ) ); ?></span>
					</div>
				</div>

				<?php if ( $enrolled && $total_n && $done_n >= $total_n ) : ?>
					<div class="finish-card show" id="finish-card">
						<span class="fc-star">&#10022;</span>
						<div class="cert">
							<div class="c1">Crystal's Art School</div>
							<div class="c2"><?php echo esc_html( $title ); ?></div>
							<div class="c3"><?php echo esc_html( sprintf( 'completed · %1$d of %1$d %2$s', $total_n, 1 === $total_n ? 'lesson' : 'lessons' ) ); ?></div>
						</div>
						<div class="fc-btns">
							<a class="btn primary big" href="<?php echo esc_url( cas_page_url( 'courses' ) ); ?>">Browse all courses <span class="arr" aria-hidden="true">&rarr;</span></a>
						</div>
					</div>
				<?php endif; ?>

				<div class="unit-panel">
					<h1><?php echo esc_html( $title ); ?></h1>
					<?php if ( '' !== $lesson_body ) : ?>
						<div class="course-desc" id="course-desc">
							<div class="cd-body">
								<?php
								if ( $thumb ) {
									echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput -- escapes its own attributes.
										$thumb,
										'medium_large',
										false,
										array(
											'class'    => 'cd-cover',
											'alt'      => $current ? $current['title'] : '',
											'sizes'    => '(max-width: 620px) 94vw, 320px',
											'decoding' => 'async',
										)
									);
								}
									echo wpautop( wp_kses_post( $lesson_body ) ); // phpcs:ignore WordPress.Security.EscapeOutput
								?>
							</div>
						</div>
					<?php endif; ?>

					<?php if ( $current ) : ?>
						<article class="unit-notes active" data-unit="<?php echo esc_attr( $position ); ?>">
							<?php if ( $phased ) : ?>
								<div style="font-family:var(--font-cond);font-weight:600;font-size:12.5px;letter-spacing:var(--tracking-label);text-transform:uppercase;color:var(--coral);margin-bottom:8px;"><?php echo esc_html( sprintf( 'Phase %d · %s', $current['topic'] + 1, $current['topic_t'] ) ); ?></div>
							<?php endif; ?>
							<h2><?php echo esc_html( $current['title'] ); ?></h2>
						</article>
					<?php endif; ?>

					<?php if ( $enrolled && $current ) : ?>
						<form class="complete-row" method="post">
							<?php wp_nonce_field( tutor()->nonce_action, tutor()->nonce, false ); ?>
							<input type="hidden" name="lesson_id" value="<?php echo esc_attr( $lesson_id ); ?>">
							<input type="hidden" name="tutor_action" value="tutor_complete_lesson">
							<?php if ( $next ) : ?>
								<input type="hidden" name="cas_next" value="<?php echo esc_attr( $next['id'] ); ?>">
							<?php endif; ?>
							<button class="btn primary big" id="complete-btn" type="submit" name="complete_lesson_btn"><?php echo $next ? 'Mark complete &amp; continue' : 'Mark complete &amp; finish'; ?> <span class="arr" aria-hidden="true">&rarr;</span></button>
							<?php if ( $current['done'] ) : ?>
								<span class="done-tag" id="done-tag">done ✓ — nicely painted</span>
							<?php endif; ?>
						</form>
					<?php endif; ?>
				</div>

				<?php if ( $may_files && $attach['photos'] ) : ?>
					<div class="curr-card materials-card ref-card" id="ref-card">
						<div class="ch">Reference photos</div>
						<p class="res-note">The photographs this lesson is painted from. Open one to see it full size, or download it to work from.</p>
						<div class="ref-grid" id="ref-grid">
							<?php foreach ( $attach['photos'] as $k => $photo ) : ?>
								<figure>
									<a href="<?php echo esc_url( $photo->url ); ?>" target="_blank" rel="noopener">
										<?php
										echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput -- escapes its own attributes.
											(int) $photo->id,
											'large',
											false,
											array(
												'class'    => 'ref-shot',
												'alt'      => sprintf( 'Reference photograph %d for lesson %d — %s', $k + 1, $position + 1, $current ? $current['title'] : '' ),
												'loading'  => 'lazy',
												'decoding' => 'async',
											)
										);
										?>
									</a>
									<figcaption><span><?php echo esc_html( 'Reference ' . ( $k + 1 ) ); ?></span><a download="<?php echo esc_attr( $photo->name ); ?>" href="<?php echo esc_url( $photo->url ); ?>">Download</a></figcaption>
								</figure>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>

				<?php if ( $files ) : ?>
				<div class="curr-card materials-card" id="materials-card">
					<div class="ch">Course materials</div>
					<div class="res-all" id="res-all">
						<button class="btn primary" type="button" id="res-all-btn">Download all <span class="arr" aria-hidden="true">&darr;</span></button>
						<span class="res-all-note"><?php echo esc_html( count( $files ) . ( 1 === count( $files ) ? ' file' : ' files' ) ); ?></span>
					</div>
					<div class="res-list" id="res-list" style="padding:0 4px 8px;">
						<?php foreach ( $files as $file ) : ?>
							<a class="res-item" download="<?php echo esc_attr( $file->name ); ?>" href="<?php echo esc_url( $file->url ); ?>">
								<span class="res-ico" aria-hidden="true"><?php echo cas_lesson_file_icon( $file ); // phpcs:ignore WordPress.Security.EscapeOutput -- static markup. ?></span>
								<span class="res-body"><span class="nm"><?php echo esc_html( $file->title ); ?></span><br>
									<span class="sz"><?php echo esc_html( strtoupper( (string) $file->ext ) . ' · ' . $file->size ); ?></span></span>
								<span class="res-get">Download &darr;</span>
							</a>
						<?php endforeach; ?>
					</div>
				</div>
				<?php endif; ?>
			</div>

			<aside class="side-stick">
				<?php if ( $enrolled ) : ?>
					<div class="progress-card">
						<div class="pc-top">
							<span class="pc-label">Your progress</span>
							<span class="pc-count"><span id="done-count"><?php echo esc_html( $done_n ); ?></span> of <span id="lx-total"><?php echo esc_html( $total_n ); ?></span></span>
						</div>
						<div class="pbar" id="pbar" role="progressbar" aria-label="Course progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( $percent ); ?>" aria-valuetext="<?php echo esc_attr( sprintf( '%d of %d %s complete', $done_n, $total_n, 1 === $total_n ? 'lesson' : 'lessons' ) ); ?>"><div class="pfill" id="pfill" style="width:<?php echo esc_attr( $percent ); ?>%;"></div></div>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="cas_restart_course">
							<input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
							<?php wp_nonce_field( 'cas_restart_course_' . $course_id, '_cas_restart_nonce', false ); ?>
							<button class="pc-reset" id="reset-btn" type="submit" title="Clear your completion for this course and return to lesson 1">restart course</button>
						</form>
					</div>
				<?php endif; ?>

				<div class="curr-card">
					<div id="rows-holder">
						<?php
						foreach ( $items as $i => $item ) :
							$is_now = $i === $position;
							$row_cl = 'unit-row' . ( $item['done'] ? ' done' : '' ) . ( $is_now ? ' current' : '' ) . ( $item['open'] ? '' : ' is-locked' );
							$tag_el = $item['open'] ? 'a' : 'span';

							if ( $phased && ( 0 === $i || $items[ $i - 1 ]['topic'] !== $item['topic'] ) ) :
								?>
								<div class="ch"<?php echo $i ? ' style="margin-top:16px;"' : ''; ?>><?php echo esc_html( sprintf( 'Phase %d — %s', $item['topic'] + 1, $item['topic_t'] ) ); ?></div>
							<?php endif; ?>
							<<?php echo $tag_el; // phpcs:ignore WordPress.Security.EscapeOutput ?> class="<?php echo esc_attr( $row_cl ); ?>" data-odd="<?php echo esc_attr( $i % 2 ); ?>"<?php echo $item['open'] ? ' href="' . esc_url( $item['url'] ) . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput ?> aria-current="<?php echo $is_now ? 'true' : 'false'; ?>">
								<span class="st"><?php echo $item['done'] ? '✓' : esc_html( $i + 1 ); ?></span>
								<span class="uthumb-wrap<?php echo $item['thumb'] ? '' : ' is-empty'; ?>">
									<?php
									if ( $item['thumb'] ) {
										echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput -- escapes its own attributes.
											$item['thumb'],
											'thumbnail',
											false,
											array(
												'class'    => 'uthumb',
												'alt'      => '',
												'sizes'    => '78px',
												'loading'  => $i < 6 ? false : 'lazy',
												'decoding' => 'async',
											)
										);
									}
									?>
									<?php if ( $is_now ) : ?>
										<span class="now"><span class="now-dot" aria-hidden="true"></span>Now playing</span>
									<?php endif; ?>
								</span>
								<span class="ut"><?php echo esc_html( $item['title'] ); ?></span><span class="ud"><?php echo esc_html( $item['seconds'] ? cas_lesson_clock( $item['seconds'] ) : '' ); ?></span>
							</<?php echo $tag_el; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
						<?php endforeach; ?>
					</div>
				</div>
				<div class="teach-card">
					<img src="<?php echo esc_url( get_stylesheet_directory_uri() . '/img/ProfilePic-96.jpg' ); ?>"
						srcset="<?php echo esc_attr( get_stylesheet_directory_uri() . '/img/ProfilePic-96.jpg 96w, ' . get_stylesheet_directory_uri() . '/img/ProfilePic-160.jpg 160w, ' . get_stylesheet_directory_uri() . '/img/ProfilePic-384.jpg 384w' ); ?>"
						sizes="54px" width="96" height="96" alt="Crystal Lau" loading="lazy" decoding="async">
					<div class="tq">"Take it slowly. The paint dries at its own speed, and so do we." — Crystal</div>
				</div>
			</aside>
		</div>
	</main>
	<?php

	return ob_get_clean();
}

/**
 * "Mark complete & continue" moves to the next lesson.
 *
 * The prototype's button marks the lesson done and then opens the next one. Tutor's own
 * completion form only records the lesson and re-shows the same page, so the form above
 * carries the next lesson's ID and this follows it — but only after Tutor's handler has run
 * to the end, so its nonce, enrolment and validation checks have all already passed. The
 * ID is trusted only if it is a published lesson of the same course.
 *
 * @param int $lesson_id Lesson that has just been completed.
 * @param int $user_id   The student.
 *
 * @return void
 */
function cas_lesson_continue_after_complete( $lesson_id, $user_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Tutor verified its nonce before firing this action.
	$next = isset( $_POST['cas_next'] ) ? absint( wp_unslash( $_POST['cas_next'] ) ) : 0;

	if ( ! $next || 'lesson' !== get_post_type( $next ) || 'publish' !== get_post_status( $next ) ) {
		return;
	}

	if ( cas_lesson_course_id( $next ) !== cas_lesson_course_id( (int) $lesson_id ) ) {
		return;
	}

	wp_safe_redirect( get_permalink( $next ) );
	exit;
}
add_action( 'tutor_lesson_completed_after', 'cas_lesson_continue_after_complete', 99, 2 );

/**
 * The lesson page's own stylesheet and script — only when this file is rendering the page.
 *
 * The rules the prototype keeps in the page's own <style> block; the shared lesson layout
 * (`.lesson-cols`, `.stage`, `.unit-row`, `.progress-card` and the rest) is already in
 * industrial-2.css and industrial-3.css.
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! cas_lesson_is_ours() ) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();

		wp_enqueue_style( 'cas-lesson', $uri . '/css/cas-lesson.css', array( 'cas-industrial-3' ), filemtime( $dir . '/css/cas-lesson.css' ) );
		wp_enqueue_script( 'cas-lesson', $uri . '/js/cas-lesson.js', array( 'cas-site-extras' ), filemtime( $dir . '/js/cas-lesson.js' ), true );
	},
	27
);

/**
 * Tutor's learning-area stylesheet and script are not wanted on a lesson this file renders.
 *
 * Tutor enqueues its core and learning-area CSS for every learning-area request, and the
 * core sheet sets `body { background-color: var(--tutor-surface-base) }` — in dark mode a
 * navy ground that paints over the site's warm charcoal. The page is built from the site's
 * own classes, so none of Tutor's learning-area styling or script has anything to act on.
 * Dropped late (after Tutor's own enqueue) and only on this route: a quiz or any other
 * learning-area screen still gets Tutor's assets.
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! cas_lesson_is_ours() ) {
			return;
		}

		foreach ( array( 'tutor-core', 'tutor-learning', 'tutor-google-fonts', 'tutor-kids' ) as $handle ) {
			wp_dequeue_style( $handle );
		}

		foreach ( array( 'tutor-core', 'tutor-learning' ) as $handle ) {
			wp_dequeue_script( $handle );
		}
	},
	100
);
