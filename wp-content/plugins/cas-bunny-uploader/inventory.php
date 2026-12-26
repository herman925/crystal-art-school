<?php
/**
 * Shared Bunny Stream inventory, WordPress reference classifier, and fail-closed 7-day auto-purge.
 *
 * Single source of truth used by both the read-only Bunny Video Dashboard and the daily
 * scheduled auto-purge sweep. Fails closed on any Bunny API or WordPress database error.
 */

defined( 'ABSPATH' ) || exit;

final class CAS_Bunny_Inventory {
	const GRACE_DAYS          = 7;
	const PURGE_MAX_PER_RUN   = 20;
	const CACHE_TTL           = 60;
	const MAX_PAGES           = 100;
	const ITEMS_PER_PAGE      = 100;
	const CRON_HOOK           = 'cas_bunny_purge_unused_videos';
	const OPTION_UNASSOCIATED = 'cas_bunny_unassociated_since';
	const OPTION_LAST_RUN     = 'cas_bunny_purge_last_run';
	const TRANSIENT_CACHE     = 'cas_bunny_inventory_cache_v1';
	const TRANSIENT_LOCK      = 'cas_bunny_purge_lock_v1';

	/**
	 * Register WP-Cron schedule and hook.
	 */
	public static function boot() {
		add_action( 'init', array( __CLASS__, 'schedule_cron' ), 20 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled_purge' ) );
	}

	/**
	 * Ensure the daily purge sweep is scheduled when the uploader is enabled.
	 */
	public static function schedule_cron() {
		if ( function_exists( 'wp_installing' ) && wp_installing() ) {
			return;
		}
		if ( ! class_exists( 'CAS_Bunny_Uploader' ) || ! CAS_Bunny_Uploader::enabled() ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 600, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Scheduled WP-Cron callback.
	 */
	public static function run_scheduled_purge() {
		self::run_purge( false );
	}

	/**
	 * Clear the short-lived dashboard inventory cache.
	 */
	public static function clear_cache() {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_CACHE );
		}
	}

	/**
	 * Write a secret-free audit log entry when cas_audit_log() is available.
	 *
	 * @param string $event  Short event identifier.
	 * @param string $detail Plain detail string (never pass keys, nonces, or signatures).
	 */
	private static function audit( $event, $detail ) {
		if ( function_exists( 'cas_audit_log' ) ) {
			cas_audit_log( $event, $detail );
		}
	}

	/**
	 * Validate a canonical 36-character UUID/GUID.
	 *
	 * @param mixed $value Candidate string.
	 * @return string Lowercase GUID or empty string when invalid.
	 */
	public static function normalize_guid( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$clean = strtolower( trim( $value ) );
		return preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $clean ) ? $clean : '';
	}

	/**
	 * Extract all unique canonical 36-char GUIDs from an arbitrary string.
	 *
	 * @param string $text Raw text or serialized value.
	 * @return string[]
	 */
	public static function extract_guids( $text ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return array();
		}
		if ( ! preg_match_all( '/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/i', $text, $matches ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'strtolower', $matches[0] ) ) );
	}

	/**
	 * Execute a Bunny Stream API request (supports test filter injection).
	 *
	 * @param string $method HTTP method ('GET' or 'DELETE').
	 * @param string $path   Path suffix under /library/{id}/videos (e.g. '' or '/{guid}').
	 * @param array  $query  Optional query parameters.
	 * @return array|WP_Error wp_remote_request-compatible response array or WP_Error.
	 */
	private static function http_request( $method, $path = '', $query = array() ) {
		$cfg = class_exists( 'CAS_Bunny_Uploader' ) ? CAS_Bunny_Uploader::config() : array();
		if ( empty( $cfg['enabled'] ) || empty( $cfg['library_id'] ) || empty( $cfg['library_key'] ) ) {
			return new WP_Error( 'cas_bunny_unconfigured', 'Bunny Stream library configuration is unavailable.' );
		}

		$filtered = apply_filters( 'cas_bunny_inventory_http', null, $method, $path, $query );
		if ( null !== $filtered ) {
			return $filtered;
		}

		$url = 'https://video.bunnycdn.com/library/' . rawurlencode( (string) $cfg['library_id'] ) . '/videos' . $path;
		if ( ! empty( $query ) ) {
			$url = add_query_arg( $query, $url );
		}

		return wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'timeout'     => 25,
				'redirection' => 0,
				'headers'     => array(
					'AccessKey'    => (string) $cfg['library_key'],
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
			)
		);
	}

	/**
	 * Fetch all videos from the configured Bunny Stream library across all pages.
	 * Fails closed if any page errors, returns malformed JSON, or is truncated.
	 *
	 * @return array|WP_Error Map of lowercase guid => raw Bunny video item.
	 */
	public static function fetch_all_videos() {
		$collected   = array();
		$page        = 1;
		$total_items = null;

		while ( $page <= self::MAX_PAGES ) {
			$response = self::http_request(
				'GET',
				'',
				array(
					'page'         => $page,
					'itemsPerPage' => self::ITEMS_PER_PAGE,
				)
			);
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'cas_bunny_api_error', 'Bunny Stream could not be reached. No changes were made.' );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( 200 !== $status || ! is_array( $body ) || ! isset( $body['items'] ) || ! is_array( $body['items'] ) || ! isset( $body['totalItems'] ) || ! is_numeric( $body['totalItems'] ) ) {
				return new WP_Error( 'cas_bunny_api_malformed', 'Bunny Stream returned an unexpected response (HTTP ' . $status . ').' );
			}

			$page_total = (int) $body['totalItems'];
			if ( $page_total < 0 ) {
				return new WP_Error( 'cas_bunny_api_malformed', 'Bunny Stream returned an invalid video total.' );
			}
			$total_items = $page_total;

			$items = $body['items'];
			if ( 0 === $total_items ) {
				return array();
			}
			if ( empty( $items ) ) {
				break;
			}

			$added_this_page = 0;
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					return new WP_Error( 'cas_bunny_api_malformed', 'Bunny Stream returned a malformed video entry.' );
				}
				$guid = self::normalize_guid( $item['guid'] ?? '' );
				if ( '' === $guid ) {
					return new WP_Error( 'cas_bunny_api_malformed', 'Bunny Stream returned a video without a valid ID.' );
				}
				if ( ! isset( $collected[ $guid ] ) ) {
					$added_this_page++;
				}
				$collected[ $guid ] = $item;
			}

			if ( count( $collected ) >= $total_items ) {
				break;
			}
			if ( 0 === $added_this_page ) {
				return new WP_Error( 'cas_bunny_api_truncated', 'Bunny Stream pagination stalled before all videos were retrieved.' );
			}
			$page++;
		}

		if ( null === $total_items || count( $collected ) < $total_items ) {
			return new WP_Error( 'cas_bunny_api_truncated', 'Bunny Stream returned an incomplete video list. Aborting safely.' );
		}

		return $collected;
	}

	/**
	 * Fetch a single video from the configured Bunny Stream library by GUID.
	 *
	 * @param string $guid Canonical 36-char video GUID.
	 * @return array|WP_Error Raw Bunny video item or WP_Error on failure.
	 */
	public static function fetch_video( $guid ) {
		$guid = self::normalize_guid( $guid );
		if ( '' === $guid ) {
			return new WP_Error( 'cas_bunny_invalid_guid', 'Invalid video ID.', array( 'status' => 400 ) );
		}
		$response = self::http_request( 'GET', '/' . rawurlencode( $guid ) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'cas_bunny_api_error', 'Bunny Stream could not be reached. Please try again.', array( 'status' => 503 ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $status ) {
			return new WP_Error( 'cas_bunny_not_found', 'This video was not found in Bunny Stream.', array( 'status' => 404 ) );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status || ! is_array( $body ) ) {
			return new WP_Error( 'cas_bunny_api_malformed', 'Bunny Stream returned an unexpected response (HTTP ' . $status . ').', array( 'status' => 503 ) );
		}
		$returned_guid = self::normalize_guid( $body['guid'] ?? '' );
		if ( $returned_guid !== $guid ) {
			return new WP_Error( 'cas_bunny_api_malformed', 'Bunny Stream returned an unexpected video ID.', array( 'status' => 503 ) );
		}
		$cfg = class_exists( 'CAS_Bunny_Uploader' ) ? CAS_Bunny_Uploader::config() : array();
		if ( isset( $body['videoLibraryId'] ) && ! empty( $cfg['library_id'] ) && (string) $body['videoLibraryId'] !== (string) $cfg['library_id'] ) {
			return new WP_Error( 'cas_bunny_api_malformed', 'Bunny Stream returned a video from a different library.', array( 'status' => 503 ) );
		}
		return $body;
	}

	/**
	 * Delete a single video from Bunny Stream.
	 *
	 * @param string $guid Canonical 36-char video GUID.
	 * @return true|WP_Error
	 */
	public static function delete_remote_video( $guid ) {
		$guid = self::normalize_guid( $guid );
		if ( '' === $guid ) {
			return new WP_Error( 'cas_bunny_invalid_guid', 'Invalid video ID.' );
		}
		$response = self::http_request( 'DELETE', '/' . rawurlencode( $guid ) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'cas_bunny_delete_error', 'Bunny Stream delete request failed.' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $status, array( 200, 204, 404 ), true ) ) {
			return true;
		}
		return new WP_Error( 'cas_bunny_delete_http', 'Bunny Stream rejected delete (HTTP ' . $status . ').' );
	}

	/**
	 * Scan all WordPress references (courses, lessons, free videos, post content, Elementor,
	 * options, and active/pending upload jobs) for Bunny GUIDs.
	 *
	 * Active statuses (publish, draft, pending, private, future, auto-draft) AND posts in
	 * 'trash' (or lessons whose parent topic/course is in 'trash') protect videos until the
	 * WordPress Trash is permanently emptied, preventing premature deletion during the 30-day
	 * WP Trash recovery window. Trashed references are returned separately so the dashboard
	 * can label them clearly as In Trash (protected until emptied).
	 *
	 * Fails closed on any database error.
	 *
	 * @param array $known_guids Map of lowercase guid => true.
	 * @param int   $now         Current Unix timestamp.
	 * @return array|WP_Error    array( 'active' => [...], 'trash' => [...] )
	 */
	public static function collect_wp_references( $known_guids, $now ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return new WP_Error( 'cas_bunny_db_unavailable', 'WordPress database connection is unavailable.' );
		}

		$active = array();
		$trash  = array();

		$add_ref = static function ( &$bucket, $guid, $ref ) {
			if ( ! isset( $bucket[ $guid ] ) ) {
				$bucket[ $guid ] = array();
			}
			$bucket[ $guid ][] = $ref;
		};

		$check_db = static function () use ( $wpdb ) {
			if ( ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'cas_bunny_db_error', 'Database read failed while checking video references.' );
			}
			return null;
		};

		// 1. Scan _video postmeta across ALL post types and statuses, joining lesson -> topic -> course.
		$err        = null;
		$video_rows = $wpdb->get_results(
			"SELECT p.ID, p.post_type, p.post_status, p.post_title, pm.meta_value,
				t.ID AS topic_id, t.post_status AS topic_status,
				c.ID AS course_id, c.post_status AS course_status, c.post_title AS course_title
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 LEFT JOIN {$wpdb->posts} t ON t.ID = p.post_parent AND p.post_type = 'lesson'
			 LEFT JOIN {$wpdb->posts} c ON c.ID = t.post_parent AND t.post_type = 'topics'
			 WHERE pm.meta_key = '_video'
			   AND p.post_type <> 'revision'"
		);
		$err = $check_db();
		if ( null === $video_rows || $err ) {
			return $err ?: new WP_Error( 'cas_bunny_db_error', 'Failed to inspect _video metadata.' );
		}

		foreach ( $video_rows as $row ) {
			$guids = self::extract_guids( (string) $row->meta_value );
			if ( empty( $guids ) ) {
				continue;
			}
			$post_type   = (string) $row->post_type;
			$post_status = (string) $row->post_status;
			$post_title  = html_entity_decode( (string) $row->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$is_trashed  = ( 'trash' === $post_status );

			if ( 'lesson' === $post_type ) {
				$topic_status  = (string) ( $row->topic_status ?? '' );
				$course_status = (string) ( $row->course_status ?? '' );
				$course_id     = (int) ( $row->course_id ?? 0 );
				$course_title  = $course_id ? html_entity_decode( (string) ( $row->course_title ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';

				if ( 'trash' === $topic_status || 'trash' === $course_status ) {
					$is_trashed = true;
				}
				$ref = array(
					'post_id'         => (int) $row->ID,
					'post_type'       => 'lesson',
					'course_id'       => $course_id,
					'course_title'    => $course_title ?: ( $is_trashed ? 'Trashed course' : 'Unassigned course' ),
					'course_status'   => $course_status ?: $post_status,
					'lesson_title'    => $post_title ?: '#' . (int) $row->ID,
					'source_label'    => '',
					'placement_type'  => 'lesson',
					'placement_label' => 'Lesson: ' . ( $post_title ?: '#' . (int) $row->ID ),
					'post_status'     => $post_status,
					'active_job'      => false,
				);
			} elseif ( 'courses' === $post_type ) {
				$ref = array(
					'post_id'         => (int) $row->ID,
					'post_type'       => 'courses',
					'course_id'       => (int) $row->ID,
					'course_title'    => $post_title ?: 'Course #' . (int) $row->ID,
					'course_status'   => $post_status,
					'lesson_title'    => '',
					'source_label'    => '',
					'placement_type'  => 'highlights',
					'placement_label' => 'Course Highlights',
					'post_status'     => $post_status,
					'active_job'      => false,
				);
			} else {
				$ref = array(
					'post_id'         => (int) $row->ID,
					'post_type'       => $post_type,
					'course_id'       => 0,
					'course_title'    => '',
					'course_status'   => $post_status,
					'lesson_title'    => '',
					'source_label'    => $post_title ?: '#' . (int) $row->ID,
					'placement_type'  => 'post',
					'placement_label' => ucfirst( $post_type ) . ': ' . ( $post_title ?: '#' . (int) $row->ID ),
					'post_status'     => $post_status,
					'active_job'      => false,
				);
			}

			foreach ( $guids as $guid ) {
				if ( $is_trashed ) {
					$add_ref( $trash, $guid, $ref );
				} else {
					$add_ref( $active, $guid, $ref );
				}
			}
		}

		// 2. Scan _cas_free_video_url (Free Videos / Shorts).
		$free_rows = $wpdb->get_results(
			"SELECT p.ID, p.post_type, p.post_status, p.post_title, pm.meta_value
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_cas_free_video_url'
			   AND p.post_type <> 'revision'"
		);
		$err = $check_db();
		if ( null === $free_rows || $err ) {
			return $err ?: new WP_Error( 'cas_bunny_db_error', 'Failed to inspect free video links.' );
		}
		foreach ( $free_rows as $row ) {
			$guids = self::extract_guids( (string) $row->meta_value );
			if ( empty( $guids ) ) {
				continue;
			}
			$title = html_entity_decode( (string) $row->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$ref   = array(
				'post_id'         => (int) $row->ID,
				'post_type'       => (string) $row->post_type,
				'course_id'       => 0,
				'course_title'    => '',
				'course_status'   => (string) $row->post_status,
				'lesson_title'    => '',
				'source_label'    => $title ?: '#' . (int) $row->ID,
				'placement_type'  => 'free_video',
				'placement_label' => 'Free Video: ' . ( $title ?: '#' . (int) $row->ID ),
				'post_status'     => (string) $row->post_status,
				'active_job'      => false,
			);
			foreach ( $guids as $guid ) {
				if ( 'trash' === $row->post_status ) {
					$add_ref( $trash, $guid, $ref );
				} else {
					$add_ref( $active, $guid, $ref );
				}
			}
		}

		// 3. Scan post_content for any embedded Bunny GUIDs (non-revision; trashed posts tracked separately and protected).
		$content_rows = $wpdb->get_results(
			"SELECT ID, post_type, post_status, post_title, post_content
			 FROM {$wpdb->posts}
			 WHERE post_type <> 'revision'
			   AND post_content LIKE '%-%-%-%-%'"
		);
		$err = $check_db();
		if ( null === $content_rows || $err ) {
			return $err ?: new WP_Error( 'cas_bunny_db_error', 'Failed to inspect post content.' );
		}
		foreach ( $content_rows as $row ) {
			$guids = self::extract_guids( (string) $row->post_content );
			if ( empty( $guids ) ) {
				continue;
			}
			$title = html_entity_decode( (string) $row->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$ref   = array(
				'post_id'         => (int) $row->ID,
				'post_type'       => (string) $row->post_type,
				'course_id'       => 'courses' === $row->post_type ? (int) $row->ID : 0,
				'course_title'    => 'courses' === $row->post_type ? $title : '',
				'course_status'   => (string) $row->post_status,
				'lesson_title'    => '',
				'source_label'    => $title ?: '#' . (int) $row->ID,
				'placement_type'  => 'content',
				'placement_label' => 'Embedded in ' . $row->post_type . ': ' . ( $title ?: '#' . (int) $row->ID ),
				'post_status'     => (string) $row->post_status,
				'active_job'      => false,
			);
			foreach ( $guids as $guid ) {
				if ( empty( $known_guids ) || isset( $known_guids[ $guid ] ) ) {
					if ( 'trash' === $row->post_status ) {
						$add_ref( $trash, $guid, $ref );
					} else {
						$add_ref( $active, $guid, $ref );
					}
				}
			}
		}

		// 4. Scan _elementor_data for any embedded Bunny GUIDs (non-revision; trashed posts tracked separately and protected).
		$elementor_rows = $wpdb->get_results(
			"SELECT p.ID, p.post_type, p.post_status, p.post_title, pm.meta_value
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = '_elementor_data'
			   AND p.post_type <> 'revision'
			   AND pm.meta_value LIKE '%-%-%-%-%'"
		);
		$err = $check_db();
		if ( null === $elementor_rows || $err ) {
			return $err ?: new WP_Error( 'cas_bunny_db_error', 'Failed to inspect Elementor data.' );
		}
		foreach ( $elementor_rows as $row ) {
			$guids = self::extract_guids( (string) $row->meta_value );
			if ( empty( $guids ) ) {
				continue;
			}
			$title = html_entity_decode( (string) $row->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$ref   = array(
				'post_id'         => (int) $row->ID,
				'post_type'       => (string) $row->post_type,
				'course_id'       => 0,
				'course_title'    => '',
				'course_status'   => (string) $row->post_status,
				'lesson_title'    => '',
				'source_label'    => $title ?: '#' . (int) $row->ID,
				'placement_type'  => 'elementor',
				'placement_label' => 'Elementor: ' . ( $title ?: '#' . (int) $row->ID ),
				'post_status'     => (string) $row->post_status,
				'active_job'      => false,
			);
			foreach ( $guids as $guid ) {
				if ( empty( $known_guids ) || isset( $known_guids[ $guid ] ) ) {
					if ( 'trash' === $row->post_status ) {
						$add_ref( $trash, $guid, $ref );
					} else {
						$add_ref( $active, $guid, $ref );
					}
				}
			}
		}

		// 5. Scan wp_options for any Bunny video references (excluding our own tracker/cache/cron options).
		$option_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value
				 FROM {$wpdb->options}
				 WHERE option_name NOT IN (%s, %s, 'cron')
				   AND option_name NOT LIKE %s
				   AND option_name NOT LIKE %s
				   AND option_value LIKE %s",
				self::OPTION_UNASSOCIATED,
				self::OPTION_LAST_RUN,
				$wpdb->esc_like( '_transient_cas_bunny_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_cas_bunny_' ) . '%',
				'%-%-%-%-%'
			)
		);
		$err = $check_db();
		if ( null === $option_rows || $err ) {
			return $err ?: new WP_Error( 'cas_bunny_db_error', 'Failed to inspect site options.' );
		}
		foreach ( $option_rows as $row ) {
			$guids = self::extract_guids( (string) $row->option_value );
			if ( empty( $guids ) ) {
				continue;
			}
			$ref = array(
				'post_id'         => 0,
				'post_type'       => 'option',
				'course_id'       => 0,
				'course_title'    => '',
				'course_status'   => 'publish',
				'lesson_title'    => '',
				'source_label'    => (string) $row->option_name,
				'placement_type'  => 'option',
				'placement_label' => 'Site Setting: ' . (string) $row->option_name,
				'post_status'     => 'publish',
				'active_job'      => false,
			);
			foreach ( $guids as $guid ) {
				if ( empty( $known_guids ) || isset( $known_guids[ $guid ] ) ) {
					$add_ref( $active, $guid, $ref );
				}
			}
		}

		// 6. Scan cas_video_jobs for active uploads, processing jobs, staged edits, and unexpired leave-and-return ready jobs.
		if ( class_exists( 'CAS_Bunny_Uploader' ) ) {
			$jobs_table = CAS_Bunny_Uploader::table();
			$exists     = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $jobs_table ) ) );
			if ( $err = $check_db() ) {
				return $err;
			}
			if ( $exists === $jobs_table ) {
				// 6a. Active/unexpired upload, processing, or leave-and-return ready video jobs.
				$job_rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT j.id, j.video_id, j.state, j.target, j.course_id, j.lesson_id,
							c.post_title AS course_title, c.post_status AS course_status,
							l.post_title AS lesson_title
						 FROM {$jobs_table} j
						 LEFT JOIN {$wpdb->posts} c ON c.ID = j.course_id
						 LEFT JOIN {$wpdb->posts} l ON l.ID = j.lesson_id AND j.lesson_id > 0
						 WHERE j.kind = 'video'
						   AND j.video_id <> ''
						   AND j.state IN ('creating', 'uploading', 'processing', 'ready')
						   AND NOT (j.target = 'library' AND j.state = 'ready')
						   AND j.expires > %d",
						(int) $now
					)
				);
				$err = $check_db();
				if ( null === $job_rows || $err ) {
					return $err ?: new WP_Error( 'cas_bunny_db_error', 'Failed to inspect active upload jobs.' );
				}
				foreach ( $job_rows as $job ) {
					$guid = self::normalize_guid( (string) $job->video_id );
					if ( '' === $guid ) {
						continue;
					}
					if ( 'library' === (string) ( $job->target ?? '' ) ) {
						if ( 'ready' === (string) ( $job->state ?? '' ) ) {
							continue;
						}
						$add_ref(
							$active,
							$guid,
							array(
								'post_id'         => 0,
								'post_type'       => 'library',
								'course_id'       => 0,
								'course_title'    => '',
								'course_status'   => '',
								'lesson_title'    => '',
								'source_label'    => '',
								'placement_type'  => 'active_job',
								'placement_label' => 'Library upload in progress',
								'post_status'     => 'draft',
								'active_job'      => true,
								'job_target'      => 'library',
								'job_state'       => (string) $job->state,
							)
						);
						continue;
					}
					$course_title = ! empty( $job->course_title )
						? html_entity_decode( (string) $job->course_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
						: '';
					$lesson_title = ! empty( $job->lesson_title )
						? html_entity_decode( (string) $job->lesson_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
						: '';
					$label = 'ready' === $job->state
						? ( 'course' === $job->target ? 'Upload ready (unsaved Course Highlights)' : 'Upload ready (awaiting lesson save' . ( $lesson_title ? ': ' . $lesson_title : '' ) . ')' )
						: ( 'course' === $job->target ? 'Upload in progress (Course Highlights)' : 'Upload in progress' . ( $lesson_title ? ': ' . $lesson_title : '' ) );

					$add_ref(
						$active,
						$guid,
						array(
							'post_id'         => 'course' === $job->target ? (int) $job->course_id : (int) $job->lesson_id,
							'post_type'       => 'course' === $job->target ? 'courses' : 'lesson',
							'course_id'       => (int) $job->course_id,
							'course_title'    => $course_title,
							'course_status'   => (string) ( $job->course_status ?: 'draft' ),
							'lesson_title'    => $lesson_title,
							'source_label'    => '',
							'placement_type'  => 'active_job',
							'placement_label' => $label,
							'post_status'     => 'draft',
							'active_job'      => true,
							'job_target'      => (string) $job->target,
							'job_state'       => (string) $job->state,
						)
					);
				}

				// 6b. Active editing contexts selecting a video job (`selection = 'use'`).
				$ctx_rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT v.video_id, ctx.target, ctx.course_id, ctx.lesson_id,
							c.post_title AS course_title, c.post_status AS course_status,
							l.post_title AS lesson_title
						 FROM {$jobs_table} ctx
						 INNER JOIN {$jobs_table} v ON v.id = ctx.selected_id
						 LEFT JOIN {$wpdb->posts} c ON c.ID = ctx.course_id
						 LEFT JOIN {$wpdb->posts} l ON l.ID = ctx.lesson_id AND ctx.lesson_id > 0
						 WHERE ctx.kind = 'context'
						   AND ctx.state = 'editing'
						   AND ctx.selection = 'use'
						   AND ctx.selected_id <> ''
						   AND ctx.expires > %d
						   AND v.video_id <> ''",
						(int) $now
					)
				);
				$err = $check_db();
				if ( null === $ctx_rows || $err ) {
					return $err ?: new WP_Error( 'cas_bunny_db_error', 'Failed to inspect active editor sessions.' );
				}
				foreach ( $ctx_rows as $ctx ) {
					$guid = self::normalize_guid( (string) $ctx->video_id );
					if ( '' === $guid ) {
						continue;
					}
					$course_title = ! empty( $ctx->course_title )
						? html_entity_decode( (string) $ctx->course_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
						: '';
					$lesson_title = ! empty( $ctx->lesson_title )
						? html_entity_decode( (string) $ctx->lesson_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
						: '';
					$add_ref(
						$active,
						$guid,
						array(
							'post_id'         => 'course' === $ctx->target ? (int) $ctx->course_id : (int) $ctx->lesson_id,
							'post_type'       => 'course' === $ctx->target ? 'courses' : 'lesson',
							'course_id'       => (int) $ctx->course_id,
							'course_title'    => $course_title,
							'course_status'   => (string) ( $ctx->course_status ?: 'draft' ),
							'lesson_title'    => $lesson_title,
							'source_label'    => '',
							'placement_type'  => 'active_job',
							'placement_label' => 'Staged in editor' . ( $lesson_title ? ': ' . $lesson_title : '' ),
							'post_status'     => 'draft',
							'active_job'      => true,
							'job_target'      => (string) $ctx->target,
							'job_state'       => 'staged',
						)
					);
				}
			}
		}

		return array(
			'active' => $active,
			'trash'  => $trash,
		);
	}

	/**
	 * Parse a Bunny Stream ISO-8601 UTC timestamp (which often omits a trailing 'Z').
	 *
	 * @param mixed $raw Raw date string from Bunny API.
	 * @return int Unix timestamp, or 0 if unparseable.
	 */
	public static function parse_bunny_timestamp( $raw ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return 0;
		}
		try {
			$dt = new DateTimeImmutable( trim( $raw ), new DateTimeZone( 'UTC' ) );
			return $dt->getTimestamp();
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * Format a Unix timestamp in both UK (Europe/London) and Hong Kong (Asia/Hong_Kong).
	 *
	 * @param int $timestamp Unix timestamp (UTC).
	 * @return array{uk:string,hk:string}
	 */
	public static function format_uk_hk( $timestamp ) {
		$ts = (int) $timestamp;
		if ( $ts <= 0 ) {
			return array(
				'uk' => '—',
				'hk' => '—',
			);
		}
		$dt = new DateTimeImmutable( '@' . $ts );
		return array(
			'uk' => $dt->setTimezone( new DateTimeZone( 'Europe/London' ) )->format( 'j M Y, H:i T' ),
			'hk' => $dt->setTimezone( new DateTimeZone( 'Asia/Hong_Kong' ) )->format( 'j M Y, H:i T' ),
		);
	}

	/**
	 * Format a relative countdown string until purge.
	 *
	 * @param int $target_ts Purge timestamp.
	 * @param int $now       Current timestamp.
	 * @return string
	 */
	public static function format_relative_purge( $target_ts, $now ) {
		$diff = (int) $target_ts - (int) $now;
		if ( $diff <= 0 ) {
			return 'Due soon';
		}
		if ( $diff < HOUR_IN_SECONDS ) {
			$mins = max( 1, (int) ceil( $diff / MINUTE_IN_SECONDS ) );
			return 'In ' . $mins . ' min';
		}
		if ( $diff < DAY_IN_SECONDS ) {
			$hours = (int) ceil( $diff / HOUR_IN_SECONDS );
			return 'In ' . $hours . ( 1 === $hours ? ' hour' : ' hours' );
		}
		$days = (int) ceil( $diff / DAY_IN_SECONDS );
		return 'In ' . $days . ( 1 === $days ? ' day' : ' days' );
	}

	/**
	 * Format seconds as mm:ss or h:mm:ss.
	 *
	 * @param int $seconds Duration in seconds.
	 * @return string
	 */
	public static function format_duration( $seconds ) {
		$s = max( 0, (int) $seconds );
		if ( 0 === $s ) {
			return '0:00';
		}
		$h = (int) floor( $s / 3600 );
		$m = (int) floor( ( $s % 3600 ) / 60 );
		$r = $s % 60;
		if ( $h > 0 ) {
			return sprintf( '%d:%02d:%02d', $h, $m, $r );
		}
		return sprintf( '%d:%02d', $m, $r );
	}

	/**
	 * Format bytes into human-readable storage size.
	 *
	 * @param int|float $bytes Byte count.
	 * @return string
	 */
	public static function format_bytes( $bytes ) {
		$n = max( 0, (float) $bytes );
		if ( $n < 1024 ) {
			return (int) round( $n ) . ' B';
		}
		if ( $n < 1024 * 1024 ) {
			return number_format( $n / 1024, 1 ) . ' KB';
		}
		if ( $n < 1024 * 1024 * 1024 ) {
			return number_format( $n / ( 1024 * 1024 ), 1 ) . ' MB';
		}
		return number_format( $n / ( 1024 * 1024 * 1024 ), 2 ) . ' GB';
	}

	/**
	 * Build a clean resolution & encoding summary from a Bunny video object.
	 *
	 * @param array $item Raw Bunny item.
	 * @return string
	 */
	public static function format_resolution_encoding( $item ) {
		$parts = array();
		$res   = is_string( $item['availableResolutions'] ?? null ) ? trim( $item['availableResolutions'] ) : '';
		if ( '' !== $res ) {
			$list = array_filter( array_map( 'trim', explode( ',', $res ) ) );
			usort(
				$list,
				static function ( $a, $b ) {
					return (int) $b <=> (int) $a;
				}
			);
			if ( ! empty( $list ) ) {
				$parts[] = $list[0];
			}
		}
		$w = (int) ( $item['width'] ?? 0 );
		$h = (int) ( $item['height'] ?? 0 );
		if ( $w > 0 && $h > 0 ) {
			$parts[] = $w . '×' . $h;
		}
		$codecs = is_string( $item['outputCodecs'] ?? null ) ? trim( $item['outputCodecs'] ) : '';
		if ( '' !== $codecs ) {
			$parts[] = $codecs;
		} elseif ( ! empty( $item['framerate'] ) && is_numeric( $item['framerate'] ) && (float) $item['framerate'] > 0 ) {
			$parts[] = round( (float) $item['framerate'] ) . ' fps';
		}
		return $parts ? implode( ' · ', $parts ) : '—';
	}

	/**
	 * Derive a clean Format / Extension label from Bunny metadata.
	 *
	 * @param array $item Raw Bunny item.
	 * @return string
	 */
	public static function format_container_label( $item ) {
		$container = is_string( $item['containerFormat'] ?? null ) ? strtolower( trim( $item['containerFormat'] ) ) : '';
		$mp4       = ! empty( $item['hasMP4Fallback'] );
		$hls       = ! empty( $item['availableResolutions'] );

		if ( '' !== $container ) {
			$ext = '.' . ltrim( $container, '.' );
			return $hls ? $ext . ' / HLS' : $ext;
		}
		if ( $hls && $mp4 ) {
			return 'HLS / .mp4';
		}
		if ( $hls ) {
			return 'HLS Stream';
		}
		if ( $mp4 ) {
			return '.mp4';
		}
		return 'Video Stream';
	}

	/**
	 * Map Bunny Stream numeric status to key & readable label.
	 *
	 * Bunny Stream status codes:
	 * 0 = Created, 1 = Uploaded, 2 = Processing, 3 = Transcoding, 4 = Finished (Ready),
	 * 5 = Error, 6 = UploadFailed.
	 *
	 * Bunny Stream's List Videos endpoint (`GET /library/{id}/videos`) returns
	 * `outputCodecs: null` even on fully finished playable videos (whereas Get Video
	 * `GET /library/{id}/videos/{guid}` populates `outputCodecs`, e.g. `"x264"`).
	 * Readiness therefore checks the fields populated on List Videos:
	 * `status === 4`, `encodeProgress === 100`, `length > 0`, and non-empty
	 * `availableResolutions`.
	 *
	 * @param array $item Raw Bunny item.
	 * @return array{key:string,label:string}
	 */
	public static function classify_status( $item ) {
		$code        = (int) ( $item['status'] ?? -1 );
		$progress    = max( 0, min( 100, (int) ( $item['encodeProgress'] ?? 0 ) ) );
		$length      = max( 0, (int) ( $item['length'] ?? 0 ) );
		$resolutions = is_string( $item['availableResolutions'] ?? null ) ? trim( $item['availableResolutions'] ) : '';

		if ( 4 === $code && 100 === $progress && $length > 0 && '' !== $resolutions ) {
			return array(
				'key'   => 'ready',
				'label' => 'Ready',
			);
		}
		if ( in_array( $code, array( 5, 6 ), true ) ) {
			return array(
				'key'   => 'failed',
				'label' => 'Failed',
			);
		}
		if ( 0 === $code ) {
			return array(
				'key'   => 'processing',
				'label' => 'Uploading',
			);
		}
		return array(
			'key'   => 'processing',
			'label' => $progress > 0 && $progress < 100 ? 'Processing (' . $progress . '%)' : 'Processing',
		);
	}

	/**
	 * Short muted post status label shown ONLY when a post is not published.
	 *
	 * @param string $status WP post_status.
	 * @return string Empty string for 'publish', short label otherwise.
	 */
	public static function format_short_status( $status ) {
		switch ( (string) $status ) {
			case '':
			case 'publish':
				return '';
			case 'draft':
			case 'auto-draft':
				return 'Draft';
			case 'pending':
				return 'Pending';
			case 'private':
				return 'Private';
			case 'future':
				return 'Scheduled';
			case 'trash':
				return 'In Trash';
			default:
				return ucfirst( (string) $status );
		}
	}

	/**
	 * Whether a WP reference placement_type is an external/non-Tutor reference that
	 * must be protected from dashboard moves or disassociation.
	 *
	 * @param string $placement_type Placement type from collect_wp_references().
	 * @return bool
	 */
	public static function is_external_placement_type( $placement_type ) {
		return in_array( (string) $placement_type, array( 'free_video', 'content', 'elementor', 'option', 'post' ), true );
	}

	/**
	 * Human-readable role tag for external/non-Tutor references.
	 *
	 * @param array $ref Reference row from collect_wp_references().
	 * @return string
	 */
	private static function format_external_role( $ref ) {
		switch ( (string) ( $ref['placement_type'] ?? '' ) ) {
			case 'free_video':
				return 'Free Video';
			case 'content':
				return 'Page Content';
			case 'elementor':
				return 'Elementor';
			case 'option':
				return 'Site Setting';
			case 'post':
				$pt = (string) ( $ref['post_type'] ?? 'post' );
				return ucfirst( $pt );
			default:
				return 'Page';
		}
	}

	/**
	 * Human-readable WordPress post status pill label.
	 *
	 * @param string $status WP post_status.
	 * @return string
	 */
	private static function format_post_status( $status ) {
		switch ( $status ) {
			case 'publish':
				return 'Published';
			case 'draft':
				return 'Draft';
			case 'private':
				return 'Private';
			case 'pending':
				return 'Pending';
			case 'future':
				return 'Scheduled';
			case 'auto-draft':
				return 'Draft';
			case 'trash':
				return 'In Trash (protected until emptied)';
			default:
				return ucfirst( (string) $status );
		}
	}

	/**
	 * Whether a thumbnail URL is safe to render directly in an <img> tag without triggering
	 * token-auth 403 broken-image icons.
	 *
	 * Bunny Stream pull zones on *.b-cdn.net enforce CDN Token Authentication (bcdn_token),
	 * so raw unsigned thumbnailUrl values return HTTP 403 in the browser.
	 *
	 * @param mixed $url Raw thumbnail URL.
	 * @return bool
	 */
	public static function is_displayable_thumbnail_url( $url ) {
		if ( ! is_string( $url ) ) {
			return false;
		}
		$clean = trim( $url );
		if ( '' === $clean || ! preg_match( '~^https://[a-z0-9.-]+/~i', $clean ) ) {
			return false;
		}
		$host = strtolower( (string) parse_url( $clean, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		if ( str_ends_with( $host, '.b-cdn.net' ) || 'b-cdn.net' === $host ) {
			return str_contains( $clean, 'bcdn_token=' ) || str_contains( $clean, 'token=' );
		}
		return true;
	}

	/**
	 * Build the complete single-source-of-truth Bunny video inventory.
	 *
	 * @param array $options Optional keys:
	 *   - bypass_cache (bool)    Skip 60s transient cache (default false)
	 *   - now (int|null)         Override current timestamp for deterministic testing
	 *   - persist_tracker (bool) Update cas_bunny_unassociated_since option (default true)
	 *   - sign_previews (bool)   Include short-lived signed iframe preview URLs for Ready videos (default true)
	 * @return array|WP_Error
	 */
	public static function build_inventory( $options = array() ) {
		$bypass_cache    = ! empty( $options['bypass_cache'] );
		$custom_now      = isset( $options['now'] ) && is_numeric( $options['now'] ) ? (int) $options['now'] : null;
		$now             = null !== $custom_now ? $custom_now : time();
		$persist_tracker = array_key_exists( 'persist_tracker', $options ) ? (bool) $options['persist_tracker'] : true;
		$sign_previews   = array_key_exists( 'sign_previews', $options ) ? (bool) $options['sign_previews'] : true;

		if ( ! $bypass_cache && null === $custom_now && function_exists( 'get_transient' ) ) {
			$cached = get_transient( self::TRANSIENT_CACHE );
			if ( is_array( $cached ) && isset( $cached['videos'], $cached['summary'] ) ) {
				if ( $sign_previews ) {
					$cached['videos'] = self::attach_preview_urls( $cached['videos'] );
				}
				return $cached;
			}
		}

		$remote = self::fetch_all_videos();
		if ( is_wp_error( $remote ) ) {
			return $remote;
		}

		$known_guids = array_fill_keys( array_keys( $remote ), true );
		$refs        = self::collect_wp_references( $known_guids, $now );
		if ( is_wp_error( $refs ) ) {
			return $refs;
		}

		$tracked_raw = get_option( self::OPTION_UNASSOCIATED, array() );
		$tracked     = is_array( $tracked_raw ) ? $tracked_raw : array();
		$next_track  = array();
		$videos      = array();

		$in_use_count            = 0;
		$unassociated_count      = 0;
		$processing_failed_count = 0;
		$total_storage_bytes     = 0;

		foreach ( $remote as $guid => $item ) {
			$active_refs = $refs['active'][ $guid ] ?? array();
			$trash_refs  = $refs['trash'][ $guid ] ?? array();

			$associated = ! empty( $active_refs );
			$in_trash   = ! $associated && ! empty( $trash_refs );
			$active_job = false;
			foreach ( $active_refs as $ref ) {
				if ( ! empty( $ref['active_job'] ) ) {
					$active_job = true;
					break;
				}
			}
			$protected = $associated || $active_job || ! empty( $trash_refs );

			$status_info = self::classify_status( $item );
			if ( 'ready' !== $status_info['key'] ) {
				$processing_failed_count++;
			}

			$storage_bytes        = max( 0, (int) ( $item['storageSize'] ?? 0 ) );
			$total_storage_bytes += $storage_bytes;

			$uploaded_ts = self::parse_bunny_timestamp( $item['dateUploaded'] ?? '' );
			$uploaded_tz = self::format_uk_hk( $uploaded_ts );

			$unassociated_since       = null;
			$estimated_purge_at       = null;
			$estimated_purge_uk       = '';
			$estimated_purge_hk       = '';
			$estimated_purge_relative = '';

			if ( $protected ) {
				$in_use_count++;
			} else {
				$unassociated_count++;
				$existing_since = isset( $tracked[ $guid ] ) && is_numeric( $tracked[ $guid ] ) && (int) $tracked[ $guid ] > 0
					? (int) $tracked[ $guid ]
					: 0;
				$unassociated_since       = $existing_since > 0 ? $existing_since : $now;
				$next_track[ $guid ]      = $unassociated_since;
				$estimated_purge_at       = $unassociated_since + ( self::GRACE_DAYS * DAY_IN_SECONDS );
				$purge_tz                 = self::format_uk_hk( $estimated_purge_at );
				$estimated_purge_uk       = $purge_tz['uk'];
				$estimated_purge_hk       = $purge_tz['hk'];
				$estimated_purge_relative = self::format_relative_purge( $estimated_purge_at, $now );
			}

			// Pick primary course & placement display fields from active references.
			$course_id             = 0;
			$course_title          = '';
			$course_status         = '';
			$course_status_label   = '';
			$course_status_short   = '';
			$role_type             = 'unassociated';
			$role_label            = '';
			$lesson_id             = 0;
			$lesson_title          = '';
			$lesson_status         = '';
			$lesson_status_short   = '';
			$external_source_label = '';
			$has_external_refs     = false;
			$has_blocking_job      = false;
			$tutor_slots           = array();
			$placement_labels      = array();

			// Check external refs across both active and trash references.
			foreach ( array_merge( $active_refs, $trash_refs ) as $any_ref ) {
				if ( self::is_external_placement_type( $any_ref['placement_type'] ?? '' ) ) {
					$has_external_refs = true;
				}
			}

			if ( $associated ) {
				// Prefer non-job permanent content references over transient job rows when both exist.
				$permanent_refs = array();
				$job_refs       = array();
				$seen_slots     = array();
				foreach ( $active_refs as $ref ) {
					if ( empty( $ref['active_job'] ) ) {
						$permanent_refs[] = $ref;
						$ptype            = (string) ( $ref['placement_type'] ?? '' );
						if ( in_array( $ptype, array( 'lesson', 'highlights' ), true ) && ! empty( $ref['post_id'] ) ) {
							$slot_post_type = 'highlights' === $ptype ? 'courses' : 'lesson';
							$slot_key       = $slot_post_type . ':' . (int) $ref['post_id'];
							if ( ! isset( $seen_slots[ $slot_key ] ) ) {
								$seen_slots[ $slot_key ] = true;
								$tutor_slots[]           = array(
									'key'           => $slot_key,
									'post_type'     => $slot_post_type,
									'post_id'       => (int) $ref['post_id'],
									'role'          => $ptype,
									'course_id'     => (int) ( $ref['course_id'] ?? 0 ),
									'course_title'  => (string) ( $ref['course_title'] ?? '' ),
									'course_status' => (string) ( $ref['course_status'] ?? '' ),
									'lesson_title'  => (string) ( $ref['lesson_title'] ?? '' ),
									'post_status'   => (string) ( $ref['post_status'] ?? '' ),
								);
							}
						}
					} else {
						$job_refs[] = $ref;
						if ( in_array( (string) ( $ref['job_state'] ?? '' ), array( 'creating', 'uploading', 'processing', 'staged' ), true ) ) {
							$has_blocking_job = true;
						}
					}
				}
				usort(
					$tutor_slots,
					static function ( $a, $b ) {
						return strcmp( $a['key'], $b['key'] );
					}
				);

				$sorted_refs = array_merge( $permanent_refs, $job_refs );
				foreach ( $sorted_refs as $ref ) {
					if ( '' === $course_title && ! empty( $ref['course_title'] ) ) {
						$course_id           = (int) ( $ref['course_id'] ?? 0 );
						$course_title        = $ref['course_title'];
						$course_status       = (string) ( $ref['course_status'] ?? '' );
						$course_status_label = '' !== $course_status ? self::format_post_status( $course_status ) : '';
						$course_status_short = self::format_short_status( $course_status );
					}
				}

				// Determine structured role badge and clean lesson title.
				$primary_tutor = ! empty( $tutor_slots ) ? $tutor_slots[0] : null;
				if ( $primary_tutor ) {
					$course_id           = (int) $primary_tutor['course_id'];
					$course_title        = $primary_tutor['course_title'] ?: $course_title;
					$course_status       = $primary_tutor['course_status'] ?: $course_status;
					$course_status_label = '' !== $course_status ? self::format_post_status( $course_status ) : $course_status_label;
					$course_status_short = self::format_short_status( $course_status );
					if ( 'highlights' === $primary_tutor['role'] ) {
						$role_type = 'highlights';
						$role_label = 'Highlights';
					} else {
						$role_type           = 'lesson';
						$role_label          = 'Lesson';
						$lesson_id           = (int) $primary_tutor['post_id'];
						$lesson_title        = $primary_tutor['lesson_title'];
						$lesson_status       = $primary_tutor['post_status'];
						$lesson_status_short = self::format_short_status( $lesson_status );
					}
				} else {
					// Check external non-Tutor references first, then active upload/staged jobs.
					$primary_external = null;
					foreach ( $permanent_refs as $ref ) {
						if ( self::is_external_placement_type( $ref['placement_type'] ?? '' ) ) {
							$primary_external = $ref;
							break;
						}
					}
					if ( $primary_external ) {
						$role_type             = 'external';
						$role_label            = self::format_external_role( $primary_external );
						$external_source_label = ! empty( $primary_external['source_label'] )
							? $primary_external['source_label']
							: (string) ( $primary_external['placement_label'] ?? 'Site Content' );
						$course_status         = (string) ( $primary_external['post_status'] ?? '' );
						$course_status_short   = self::format_short_status( $course_status );
					} elseif ( ! empty( $job_refs ) ) {
						$primary_job = $job_refs[0];
						if ( 'library' === ( $primary_job['job_target'] ?? '' ) ) {
							$role_type           = 'unassociated';
							$role_label          = '';
							$lesson_title        = '';
							$lesson_status_short = '';
						} else {
							$is_course_job       = 'course' === ( $primary_job['job_target'] ?? '' )
								|| str_contains( (string) ( $primary_job['placement_label'] ?? '' ), 'Course Highlights' );
							$role_type           = $is_course_job ? 'highlights' : 'lesson';
							$role_label          = $is_course_job ? 'Highlights' : 'Lesson';
							$lesson_title        = (string) ( $primary_job['lesson_title'] ?? '' );
							$lesson_status_short = 'staged' === ( $primary_job['job_state'] ?? '' ) ? 'Staged' : ( 'ready' === ( $primary_job['job_state'] ?? '' ) ? 'Unsaved' : 'Uploading' );
						}
					}
				}

				$has_permanent = ! empty( $permanent_refs );
				foreach ( $permanent_refs as $ref ) {
					if ( ! empty( $ref['placement_label'] ) && ! in_array( $ref['placement_label'], $placement_labels, true ) ) {
						$placement_labels[] = $ref['placement_label'];
					}
				}

				// When already saved in WordPress (_video, etc.), suppress redundant "Upload ready" / "Staged"
				// job notes while still surfacing genuinely in-flight uploading/processing jobs.
				$has_staged_job = false;
				foreach ( $job_refs as $ref ) {
					if ( 'staged' === ( $ref['job_state'] ?? '' ) ) {
						$has_staged_job = true;
						break;
					}
				}
				foreach ( $job_refs as $ref ) {
					$jstate = (string) ( $ref['job_state'] ?? '' );
					$in_flight = in_array( $jstate, array( 'creating', 'uploading', 'processing' ), true );
					if ( $has_permanent && ! $in_flight ) {
						continue;
					}
					// If an unsaved video has both a "Staged in editor" context and a "ready" job, show one clean label.
					if ( ! $has_permanent && $has_staged_job && 'ready' === $jstate ) {
						continue;
					}
					if ( ! empty( $ref['placement_label'] ) && ! in_array( $ref['placement_label'], $placement_labels, true ) ) {
						$placement_labels[] = $ref['placement_label'];
					}
				}
			}

			$trash_note = '';
			if ( $in_trash ) {
				$first_trash         = $trash_refs[0];
				$course_id           = (int) ( $first_trash['course_id'] ?? 0 );
				$course_title        = ! empty( $first_trash['course_title'] ) ? $first_trash['course_title'] : '';
				$course_status       = 'trash';
				$course_status_label = 'In Trash (protected until emptied)';
				$course_status_short = 'In Trash';
				$trash_ptype         = (string) ( $first_trash['placement_type'] ?? '' );
				if ( 'highlights' === $trash_ptype ) {
					$role_type  = 'highlights';
					$role_label = 'Highlights';
				} elseif ( 'lesson' === $trash_ptype ) {
					$role_type           = 'lesson';
					$role_label          = 'Lesson';
					$lesson_id           = (int) ( $first_trash['post_id'] ?? 0 );
					$lesson_title        = (string) ( $first_trash['lesson_title'] ?? '' );
					$lesson_status       = 'trash';
					$lesson_status_short = 'Trash';
				} else {
					$role_type             = 'external';
					$role_label            = self::format_external_role( $first_trash );
					$external_source_label = ! empty( $first_trash['source_label'] ) ? $first_trash['source_label'] : ( $course_title ?: 'Trashed item' );
				}
				$trash_labels        = array();
				foreach ( $trash_refs as $tref ) {
					if ( ! empty( $tref['placement_label'] ) && ! in_array( $tref['placement_label'], $trash_labels, true ) ) {
						$trash_labels[] = $tref['placement_label'];
					}
				}
				if ( ! empty( $trash_labels ) ) {
					$placement_labels[] = 'In Trash (protected until emptied) — ' . implode( '; ', $trash_labels );
					$trash_note         = 'In Trash (protected until emptied) — ' . $trash_labels[0];
				} else {
					$placement_labels[] = 'In Trash (protected until emptied)';
					$trash_note         = 'In Trash (protected until emptied)';
				}
			} elseif ( ! $protected && ! empty( $trash_refs ) ) {
				$first_trash = $trash_refs[0];
				$trash_note  = 'In Trash (' . ( $first_trash['placement_label'] ?: $first_trash['course_title'] ) . ')';
			}

			// Determine safe dashboard Action state.
			if ( 'ready' !== $status_info['key'] ) {
				$action_state = 'not_ready';
			} elseif ( $has_external_refs ) {
				$action_state = 'managed_externally';
			} elseif ( $in_trash || ! empty( $trash_refs ) ) {
				$action_state = 'trashed';
			} elseif ( $has_blocking_job ) {
				$action_state = 'active_job';
			} elseif ( ! empty( $tutor_slots ) ) {
				$action_state = 'change';
			} else {
				$action_state = 'assign';
			}

			$raw_thumb = is_string( $item['thumbnailUrl'] ?? null ) ? trim( $item['thumbnailUrl'] ) : '';
			$thumb_url = self::is_displayable_thumbnail_url( $raw_thumb ) ? $raw_thumb : '';

			$duration_sec = max( 0, (int) ( $item['length'] ?? 0 ) );
			$raw_title    = is_string( $item['title'] ?? null ) ? trim( $item['title'] ) : '';

			$videos[] = array(
				'guid'                     => $guid,
				'title'                    => '' !== $raw_title ? $raw_title : '(Untitled video)',
				'status_code'              => (int) ( $item['status'] ?? -1 ),
				'status_key'               => $status_info['key'],
				'status_label'             => $status_info['label'],
				'encode_progress'          => max( 0, min( 100, (int) ( $item['encodeProgress'] ?? 0 ) ) ),
				'duration_sec'             => $duration_sec,
				'duration_formatted'       => self::format_duration( $duration_sec ),
				'storage_bytes'            => $storage_bytes,
				'storage_formatted'        => self::format_bytes( $storage_bytes ),
				'resolution_label'         => self::format_resolution_encoding( $item ),
				'available_resolutions'    => is_string( $item['availableResolutions'] ?? null ) ? $item['availableResolutions'] : '',
				'output_codecs'            => is_string( $item['outputCodecs'] ?? null ) ? $item['outputCodecs'] : '',
				'format_label'             => self::format_container_label( $item ),
				'views'                    => max( 0, (int) ( $item['views'] ?? 0 ) ),
				'thumbnail_url'            => $thumb_url,
				'date_uploaded_raw'        => is_string( $item['dateUploaded'] ?? null ) ? $item['dateUploaded'] : '',
				'uploaded_ts'              => $uploaded_ts,
				'uploaded_uk'              => $uploaded_tz['uk'],
				'uploaded_hk'              => $uploaded_tz['hk'],
				'associated'               => $associated,
				'in_trash'                 => $in_trash,
				'protected'                => $protected,
				'active_job'               => $active_job,
				'course_id'                => $course_id,
				'course_title'             => $course_title,
				'course_status'            => $course_status,
				'course_status_label'      => $course_status_label,
				'course_status_short'      => $course_status_short,
				'role_type'                => $role_type,
				'role_label'               => $role_label,
				'lesson_id'                => $lesson_id,
				'lesson_title'             => $lesson_title,
				'lesson_status'            => $lesson_status,
				'lesson_status_short'      => $lesson_status_short,
				'external_source_label'    => $external_source_label,
				'has_external_refs'        => $has_external_refs,
				'tutor_slots'              => $tutor_slots,
				'extra_slots_count'        => max( 0, count( $tutor_slots ) - 1 ),
				'action_state'             => $action_state,
				'placement_label'          => ! empty( $placement_labels ) ? implode( '; ', $placement_labels ) : 'Not linked on site',
				'trash_note'               => $trash_note,
				'unassociated_since'       => $unassociated_since,
				'estimated_purge_at'       => $estimated_purge_at,
				'estimated_purge_uk'       => $estimated_purge_uk,
				'estimated_purge_hk'       => $estimated_purge_hk,
				'estimated_purge_relative' => $estimated_purge_relative,
				'preview_url'              => '',
			);
		}

		// Sort newest uploaded first so recent uploads are immediately visible.
		usort(
			$videos,
			static function ( $a, $b ) {
				if ( $b['uploaded_ts'] !== $a['uploaded_ts'] ) {
					return $b['uploaded_ts'] <=> $a['uploaded_ts'];
				}
				return strcmp( $a['title'], $b['title'] );
			}
		);

		ksort( $next_track );
		$normalized_old = $tracked;
		ksort( $normalized_old );
		if ( $persist_tracker && $next_track !== $normalized_old ) {
			update_option( self::OPTION_UNASSOCIATED, $next_track, false );
		}

		$next_sweep_ts = function_exists( 'wp_next_scheduled' ) ? (int) wp_next_scheduled( self::CRON_HOOK ) : 0;
		$next_sweep_tz = self::format_uk_hk( $next_sweep_ts );
		$gen_tz        = self::format_uk_hk( $now );
		$last_run      = get_option( self::OPTION_LAST_RUN, null );

		$result = array(
			'videos'  => $videos,
			'summary' => array(
				'total_count'             => count( $videos ),
				'in_use_count'            => $in_use_count,
				'unassociated_count'      => $unassociated_count,
				'processing_failed_count' => $processing_failed_count,
				'total_storage_bytes'     => $total_storage_bytes,
				'total_storage_formatted' => self::format_bytes( $total_storage_bytes ),
				'grace_days'              => self::GRACE_DAYS,
				'next_sweep_ts'           => $next_sweep_ts,
				'next_sweep_uk'           => $next_sweep_tz['uk'],
				'next_sweep_hk'           => $next_sweep_tz['hk'],
				'generated_at'            => $now,
				'generated_uk'            => $gen_tz['uk'],
				'generated_hk'            => $gen_tz['hk'],
				'last_run'                => is_array( $last_run ) ? $last_run : null,
			),
		);

		// Cache without signed preview URLs so tokens are always freshly signed per request.
		if ( null === $custom_now && function_exists( 'set_transient' ) ) {
			set_transient( self::TRANSIENT_CACHE, $result, self::CACHE_TTL );
		}

		if ( $sign_previews ) {
			$result['videos'] = self::attach_preview_urls( $result['videos'] );
		}

		return $result;
	}

	/**
	 * Attach fresh short-lived server-signed Bunny Stream preview URLs to Ready videos.
	 *
	 * @param array $videos List of video arrays.
	 * @return array
	 */
	private static function attach_preview_urls( $videos ) {
		foreach ( $videos as &$video ) {
			if ( 'ready' === ( $video['status_key'] ?? '' ) && ! empty( $video['guid'] ) && class_exists( 'CAS_Bunny_Uploader' ) ) {
				$url                  = CAS_Bunny_Uploader::preview( $video['guid'] );
				$video['preview_url'] = is_string( $url ) ? $url : '';
			} else {
				$video['preview_url'] = '';
			}
		}
		unset( $video );
		return $videos;
	}

	/**
	 * Immediately synchronize cas_bunny_unassociated_since for a specific list of GUIDs
	 * after an assign, move, replace, or disassociate mutation, and clear the inventory cache.
	 *
	 * @param string[] $guids Canonical GUIDs affected by the change.
	 * @param int|null $now   Optional Unix timestamp override for deterministic tests.
	 * @return array|WP_Error Updated tracker map or WP_Error if reference scan fails.
	 */
	public static function sync_unassociated_tracker_for_guids( array $guids, $now = null ) {
		$now   = null !== $now ? (int) $now : time();
		$clean = array();
		foreach ( $guids as $raw ) {
			$g = self::normalize_guid( $raw );
			if ( '' !== $g ) {
				$clean[ $g ] = true;
			}
		}
		if ( empty( $clean ) ) {
			self::clear_cache();
			$tracked = get_option( self::OPTION_UNASSOCIATED, array() );
			return is_array( $tracked ) ? $tracked : array();
		}

		$refs = self::collect_wp_references( $clean, $now );
		if ( is_wp_error( $refs ) ) {
			return $refs;
		}

		$tracked = get_option( self::OPTION_UNASSOCIATED, array() );
		$tracked = is_array( $tracked ) ? $tracked : array();
		$changed = false;

		foreach ( array_keys( $clean ) as $guid ) {
			$has_ref = ! empty( $refs['active'][ $guid ] ) || ! empty( $refs['trash'][ $guid ] );
			if ( $has_ref ) {
				if ( array_key_exists( $guid, $tracked ) ) {
					unset( $tracked[ $guid ] );
					$changed = true;
				}
			} else {
				if ( empty( $tracked[ $guid ] ) || ! is_numeric( $tracked[ $guid ] ) ) {
					$tracked[ $guid ] = $now;
					$changed          = true;
				}
			}
		}

		if ( $changed ) {
			ksort( $tracked );
			update_option( self::OPTION_UNASSOCIATED, $tracked, false );
		}
		self::clear_cache();
		return $tracked;
	}

	/**
	 * Acquire an atomic database lock via MySQL GET_LOCK() to serialize purge sweeps
	 * and video association mutations, with a safe transient fallback for SQLite/non-MySQL
	 * unit-test environments.
	 *
	 * @param int|null $now          Current Unix timestamp.
	 * @param int      $wait_seconds Seconds to wait for lock (0 for non-blocking sweep).
	 * @return array|WP_Error Lock descriptor on success, or WP_Error when busy/unavailable.
	 */
	public static function acquire_purge_lock( $now = null, $wait_seconds = 0 ) {
		global $wpdb;
		$now          = null !== $now ? (int) $now : time();
		$wait_seconds = max( 0, min( 15, (int) $wait_seconds ) );

		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
			$db_name   = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
			$prefix    = (string) ( $wpdb->prefix ?? '' );
			$lock_name = 'cas-bunny-purge-' . sha1( $db_name . ':' . $prefix );
			$got       = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $wait_seconds ) );

			if ( is_numeric( $got ) ) {
				if ( 1 === (int) $got ) {
					return array(
						'type' => 'mysql',
						'name' => $lock_name,
					);
				}
				return new WP_Error( 'cas_bunny_purge_locked', 'Another Bunny purge sweep or video update is already running.' );
			}

			// Fail closed on real MySQL DB errors; only fall back to transient on non-MySQL (e.g. SQLite) engines.
			$is_mysqli = isset( $wpdb->dbh ) && $wpdb->dbh instanceof mysqli;
			if ( $is_mysqli ) {
				return new WP_Error( 'cas_bunny_db_error', 'Failed to acquire database purge lock.' );
			}
			if ( ! empty( $wpdb->last_error ) ) {
				$err_lower = strtolower( (string) $wpdb->last_error );
				if ( ! str_contains( $err_lower, 'no such function' ) && ! str_contains( $err_lower, 'get_lock' ) ) {
					return new WP_Error( 'cas_bunny_db_error', 'Database connection failed while acquiring purge lock.' );
				}
				$wpdb->last_error = '';
			}
		}

		if ( function_exists( 'get_transient' ) && get_transient( self::TRANSIENT_LOCK ) ) {
			return new WP_Error( 'cas_bunny_purge_locked', 'Another Bunny purge sweep or video update is already running.' );
		}
		if ( function_exists( 'set_transient' ) ) {
			set_transient( self::TRANSIENT_LOCK, $now, 10 * MINUTE_IN_SECONDS );
		}
		return array(
			'type' => 'transient',
			'name' => self::TRANSIENT_LOCK,
		);
	}

	/**
	 * Release a lock acquired by acquire_purge_lock().
	 *
	 * @param array|null $lock Lock descriptor.
	 */
	public static function release_purge_lock( $lock ) {
		if ( ! is_array( $lock ) || empty( $lock['type'] ) ) {
			return;
		}
		if ( 'mysql' === $lock['type'] ) {
			global $wpdb;
			if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) && ! empty( $lock['name'] ) ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock['name'] ) );
			}
			return;
		}
		if ( 'transient' === $lock['type'] && function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_LOCK );
		}
	}

	/**
	 * Execute the fail-closed 7-day unused video purge sweep.
	 *
	 * @param bool     $dry_run When true, computes eligible candidates without deleting anything on Bunny.
	 * @param int|null $now     Optional Unix timestamp override for deterministic tests.
	 * @return array|WP_Error Summary report or WP_Error on fail-closed abort.
	 */
	public static function run_purge( $dry_run = false, $now = null ) {
		$now  = null !== $now ? (int) $now : time();
		$mode = $dry_run ? 'dry_run' : 'live';

		$lock = self::acquire_purge_lock( $now );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}

		try {
			$inventory = self::build_inventory(
				array(
					'bypass_cache'    => true,
					'now'             => $now,
					'persist_tracker' => ! $dry_run,
					'sign_previews'   => false,
				)
			);

			if ( is_wp_error( $inventory ) ) {
				$fail_summary = array(
					'timestamp'   => $now,
					'mode'        => $mode,
					'status'      => 'aborted',
					'error'       => $inventory->get_error_message(),
					'scanned'     => 0,
					'eligible'    => 0,
					'purged'      => 0,
					'skipped_cap' => 0,
					'errors'      => array( $inventory->get_error_code() ),
				);
				if ( ! $dry_run ) {
					update_option( self::OPTION_LAST_RUN, $fail_summary, false );
				}
				self::audit( 'bunny_purge_aborted', 'mode=' . $mode . ' code=' . $inventory->get_error_code() );
				return $inventory;
			}

			$eligible = array();
			foreach ( $inventory['videos'] as $video ) {
				if (
					empty( $video['associated'] )
					&& empty( $video['in_trash'] )
					&& empty( $video['protected'] )
					&& empty( $video['active_job'] )
					&& ! empty( $video['unassociated_since'] )
					&& ! empty( $video['estimated_purge_at'] )
					&& $now >= (int) $video['estimated_purge_at']
				) {
					$eligible[] = $video;
				}
			}

			// Purge oldest unassociated videos first, respecting the per-run safety cap.
			usort(
				$eligible,
				static function ( $a, $b ) {
					return (int) $a['unassociated_since'] <=> (int) $b['unassociated_since'];
				}
			);

			$batch       = array_slice( $eligible, 0, self::PURGE_MAX_PER_RUN );
			$skipped_cap = max( 0, count( $eligible ) - count( $batch ) );
			$purged      = array();
			$skipped_ref = array();
			$errors      = array();

			if ( $dry_run ) {
				$candidate_guids = array_values(
					array_map(
						static function ( $v ) {
							return $v['guid'];
						},
						$batch
					)
				);
				self::audit(
					'bunny_purge_dry_run',
					'scanned=' . count( $inventory['videos'] ) . ' eligible=' . count( $eligible ) . ' batch=' . count( $batch ) . ' skipped_cap=' . $skipped_cap
				);
				return array(
					'timestamp'   => $now,
					'mode'        => 'dry_run',
					'status'      => 'ok',
					'scanned'     => count( $inventory['videos'] ),
					'eligible'    => count( $eligible ),
					'candidates'  => $candidate_guids,
					'purged'      => 0,
					'purged_ids'  => array(),
					'skipped_cap' => $skipped_cap,
					'errors'      => array(),
				);
			}

			$tracked = get_option( self::OPTION_UNASSOCIATED, array() );
			$tracked = is_array( $tracked ) ? $tracked : array();

			foreach ( $batch as $video ) {
				$guid = $video['guid'];

				// Pre-delete live DB re-check: abort deletion if a concurrent save/upload/trash
				// reference appeared after the initial inventory snapshot (or if DB read fails).
				$live_refs = self::collect_wp_references( array( $guid => true ), $now );
				if ( is_wp_error( $live_refs ) ) {
					$errors[] = $guid . ':' . $live_refs->get_error_code();
					self::audit( 'bunny_purge_error', 'guid=' . $guid . ' code=' . $live_refs->get_error_code() );
					break;
				}
				if ( ! empty( $live_refs['active'][ $guid ] ) || ! empty( $live_refs['trash'][ $guid ] ) ) {
					$skipped_ref[] = $guid;
					unset( $tracked[ $guid ] );
					self::audit( 'bunny_purge_skipped_referenced', 'guid=' . $guid );
					continue;
				}

				$res = self::delete_remote_video( $guid );
				if ( is_wp_error( $res ) ) {
					$errors[] = $guid . ':' . $res->get_error_code();
					self::audit( 'bunny_purge_error', 'guid=' . $guid . ' code=' . $res->get_error_code() );
				} else {
					$purged[] = $guid;
					unset( $tracked[ $guid ] );
					self::audit(
						'bunny_video_purged',
						'guid=' . $guid . ' unassociated_since=' . (int) $video['unassociated_since']
					);
				}
			}

			if ( ! empty( $purged ) || ! empty( $skipped_ref ) ) {
				update_option( self::OPTION_UNASSOCIATED, $tracked, false );
				self::clear_cache();
			}

			$summary = array(
				'timestamp'          => $now,
				'mode'               => 'live',
				'status'             => empty( $errors ) ? 'ok' : 'partial',
				'scanned'            => count( $inventory['videos'] ),
				'eligible'           => count( $eligible ),
				'purged'             => count( $purged ),
				'purged_ids'         => $purged,
				'skipped_referenced' => count( $skipped_ref ),
				'skipped_cap'        => $skipped_cap,
				'errors'             => $errors,
			);
			update_option( self::OPTION_LAST_RUN, $summary, false );
			self::audit(
				'bunny_purge_sweep',
				'scanned=' . $summary['scanned'] . ' eligible=' . $summary['eligible'] . ' purged=' . $summary['purged'] . ' skipped_ref=' . count( $skipped_ref ) . ' skipped_cap=' . $skipped_cap . ' errors=' . count( $errors )
			);

			return $summary;
		} finally {
			self::release_purge_lock( $lock );
		}
	}
}

/**
 * Convenience helper for WP-CLI / admin dry-run verification.
 *
 * @param bool     $dry_run Default true (safe dry run, zero deletions).
 * @param int|null $now     Optional Unix timestamp override.
 * @return array|WP_Error
 */
function cas_bunny_run_purge( $dry_run = true, $now = null ) {
	return CAS_Bunny_Inventory::run_purge( (bool) $dry_run, $now );
}
