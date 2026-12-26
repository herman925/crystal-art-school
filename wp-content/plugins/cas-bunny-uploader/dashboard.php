<?php
/**
 * Bunny Video Dashboard, direct library upload, and safe video association controls for Content Editors and Administrators.
 *
 * Accessible to manage_cas_content and manage_options only. Supports direct TUS uploads to Bunny Stream,
 * read-only Spotlight previews, and safe 1-to-1 Tutor course/lesson association, reassignment, and disassociation
 * for Ready videos. Zero delete, purge, or rename actions are exposed here.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Safe server-side association engine for Bunny Stream videos.
 *
 * Coordinates with CAS_Bunny_Inventory's MySQL GET_LOCK purge lock, enforces per-object edit_post
 * capabilities on both target and vacated source posts, verifies Bunny Ready status, protects
 * external/non-Tutor embeds, checks WordPress _edit_lock, enforces optimistic concurrency,
 * updates _video metadata atomically, recalculates course durations, syncs the 7-day purge
 * tracker/cache immediately, and writes non-PII audit logs.
 */
final class CAS_Bunny_Association {
	/**
	 * Build the editable Course -> Topic -> Lesson target catalog for the current user.
	 * Contains zero PII, emails, or signed playback tokens.
	 *
	 * @param array|null $inventory Optional inventory array from CAS_Bunny_Inventory::build_inventory().
	 * @return array{courses:array<int,array<string,mixed>>}
	 */
	public static function build_catalog( $inventory = null ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array( 'courses' => array() );
		}

		$titles_by_guid = array();
		if ( is_array( $inventory ) && ! empty( $inventory['videos'] ) && is_array( $inventory['videos'] ) ) {
			foreach ( $inventory['videos'] as $vid ) {
				if ( ! empty( $vid['guid'] ) && is_string( $vid['guid'] ) ) {
					$titles_by_guid[ strtolower( $vid['guid'] ) ] = (string) ( $vid['title'] ?? '' );
				}
			}
		}

		$course_rows = $wpdb->get_results(
			"SELECT ID, post_title, post_status
			 FROM {$wpdb->posts}
			 WHERE post_type = 'courses'
			   AND post_status IN ('publish', 'draft', 'pending', 'private', 'future')
			 ORDER BY post_title ASC, ID ASC"
		);
		if ( ! is_array( $course_rows ) || empty( $course_rows ) ) {
			return array( 'courses' => array() );
		}

		$editable_courses = array();
		$course_ids       = array();
		foreach ( $course_rows as $c ) {
			$cid = (int) $c->ID;
			if ( $cid <= 0 || ! current_user_can( 'edit_post', $cid ) ) {
				continue;
			}
			$course_ids[]             = $cid;
			$editable_courses[ $cid ] = $c;
		}
		if ( empty( $course_ids ) ) {
			return array( 'courses' => array() );
		}

		$course_slots = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
		$topic_rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_parent, post_title, post_status, menu_order
				 FROM {$wpdb->posts}
				 WHERE post_type = 'topics'
				   AND post_parent IN ($course_slots)
				   AND post_status NOT IN ('trash', 'auto-draft')
				 ORDER BY menu_order ASC, ID ASC",
				$course_ids
			)
		);
		$topic_rows = is_array( $topic_rows ) ? $topic_rows : array();

		$topics_by_course = array();
		$topic_ids        = array();
		foreach ( $topic_rows as $t ) {
			$tid = (int) $t->ID;
			$cid = (int) $t->post_parent;
			if ( $tid <= 0 || ! isset( $editable_courses[ $cid ] ) ) {
				continue;
			}
			$topic_ids[]               = $tid;
			$topics_by_course[ $cid ][] = $t;
		}

		$lessons_by_topic = array();
		$lesson_ids       = array();
		if ( ! empty( $topic_ids ) ) {
			$topic_slots = implode( ',', array_fill( 0, count( $topic_ids ), '%d' ) );
			$lesson_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_parent, post_title, post_status, menu_order
					 FROM {$wpdb->posts}
					 WHERE post_type = 'lesson'
					   AND post_parent IN ($topic_slots)
					   AND post_status IN ('publish', 'draft', 'pending', 'private', 'future')
					 ORDER BY menu_order ASC, ID ASC",
					$topic_ids
				)
			);
			foreach ( (array) $lesson_rows as $l ) {
				$lid = (int) $l->ID;
				$tid = (int) $l->post_parent;
				if ( $lid <= 0 || ! current_user_can( 'edit_post', $lid ) ) {
					continue;
				}
				$lesson_ids[]               = $lid;
				$lessons_by_topic[ $tid ][] = $l;
			}
		}

		// Batch-load _video postmeta for editable courses & lessons.
		$all_ids   = array_values( array_unique( array_merge( $course_ids, $lesson_ids ) ) );
		$video_map = array();
		if ( ! empty( $all_ids ) ) {
			$id_slots  = implode( ',', array_fill( 0, count( $all_ids ), '%d' ) );
			$meta_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_value
					 FROM {$wpdb->postmeta}
					 WHERE meta_key = '_video'
					   AND post_id IN ($id_slots)
					 ORDER BY meta_id ASC",
					$all_ids
				)
			);
			foreach ( (array) $meta_rows as $mr ) {
				$pid = (int) $mr->post_id;
				if ( isset( $video_map[ $pid ] ) ) {
					continue;
				}
				$raw = is_serialized( $mr->meta_value )
					? @unserialize( (string) $mr->meta_value, array( 'allowed_classes' => false, 'max_depth' => 8 ) )
					: $mr->meta_value;
				$video_map[ $pid ] = is_array( $raw ) ? $raw : array();
			}
		}

		$extract_slot_video = static function ( $raw ) use ( $titles_by_guid ) {
			$raw = is_array( $raw ) ? $raw : array();
			$ref = class_exists( 'CAS_Bunny_Uploader' ) ? CAS_Bunny_Uploader::reference( $raw ) : null;
			if ( $ref && ! empty( $ref['video'] ) ) {
				$g = strtolower( (string) $ref['video'] );
				return array(
					'guid'          => $g,
					'title'         => $titles_by_guid[ $g ] ?? '',
					'has_non_bunny' => false,
				);
			}
			$has_other = class_exists( 'CAS_Bunny_Uploader' )
				&& CAS_Bunny_Uploader::identity( $raw ) !== CAS_Bunny_Uploader::identity( array() );
			return array(
				'guid'          => $has_other ? 'non_bunny' : '',
				'title'         => $has_other ? 'External / non-Bunny video' : '',
				'has_non_bunny' => $has_other,
			);
		};

		$courses_out = array();
		foreach ( $editable_courses as $cid => $c ) {
			$c_vid      = $extract_slot_video( $video_map[ $cid ] ?? array() );
			$topics_out = array();
			foreach ( $topics_by_course[ $cid ] ?? array() as $t ) {
				$tid         = (int) $t->ID;
				$lessons_out = array();
				foreach ( $lessons_by_topic[ $tid ] ?? array() as $l ) {
					$lid           = (int) $l->ID;
					$l_vid         = $extract_slot_video( $video_map[ $lid ] ?? array() );
					$l_title       = html_entity_decode( (string) $l->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					$lessons_out[] = array(
						'id'            => $lid,
						'title'         => '' !== $l_title ? $l_title : 'Lesson #' . $lid,
						'status'        => (string) $l->post_status,
						'status_short'  => CAS_Bunny_Inventory::format_short_status( (string) $l->post_status ),
						'video_guid'    => $l_vid['guid'],
						'video_title'   => $l_vid['title'],
						'has_non_bunny' => $l_vid['has_non_bunny'],
					);
				}
				if ( empty( $lessons_out ) ) {
					continue;
				}
				$t_title      = html_entity_decode( (string) $t->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$topics_out[] = array(
					'id'      => $tid,
					'title'   => '' !== $t_title ? $t_title : 'Topic #' . $tid,
					'lessons' => $lessons_out,
				);
			}

			$c_title       = html_entity_decode( (string) $c->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$courses_out[] = array(
				'id'                   => $cid,
				'title'                => '' !== $c_title ? $c_title : 'Course #' . $cid,
				'status'               => (string) $c->post_status,
				'status_short'         => CAS_Bunny_Inventory::format_short_status( (string) $c->post_status ),
				'highlights_guid'      => $c_vid['guid'],
				'highlights_title'     => $c_vid['title'],
				'highlights_non_bunny' => $c_vid['has_non_bunny'],
				'topics'               => $topics_out,
			);
		}

		return array( 'courses' => $courses_out );
	}

	/**
	 * Normalize a list of slot descriptors (e.g. ["lesson:101"] or [{"post_type":"lesson","post_id":101}])
	 * into a sorted, deduplicated list of canonical "post_type:post_id" strings.
	 *
	 * @param mixed $raw Input slots value.
	 * @return string[]|WP_Error
	 */
	public static function normalize_slot_keys( $raw ) {
		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'cas_bunny_invalid_slots', 'Expected source slots must be a list.', array( 'status' => 400 ) );
		}
		$out = array();
		foreach ( $raw as $entry ) {
			if ( is_string( $entry ) ) {
				if ( ! preg_match( '/^(courses|lesson):([1-9][0-9]*)$/', trim( $entry ), $m ) ) {
					return new WP_Error( 'cas_bunny_invalid_slots', 'Invalid source slot format.', array( 'status' => 400 ) );
				}
				$out[] = $m[1] . ':' . (int) $m[2];
			} elseif ( is_array( $entry ) ) {
				$pt  = (string) ( $entry['post_type'] ?? '' );
				$pid = (int) ( $entry['post_id'] ?? 0 );
				if ( ! in_array( $pt, array( 'courses', 'lesson' ), true ) || $pid <= 0 ) {
					return new WP_Error( 'cas_bunny_invalid_slots', 'Invalid source slot entry.', array( 'status' => 400 ) );
				}
				$out[] = $pt . ':' . $pid;
			} else {
				return new WP_Error( 'cas_bunny_invalid_slots', 'Invalid source slot entry.', array( 'status' => 400 ) );
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Check whether another user holds an active WordPress _edit_lock on a post.
	 * Works in REST requests even when wp-admin/includes/post.php is not loaded.
	 *
	 * @param int $post_id Post ID to check.
	 * @param int $now     Current Unix timestamp.
	 * @return int Locking user ID when locked by another user, or 0 when unlocked / locked by self.
	 */
	public static function get_active_edit_lock_user( $post_id, $now ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return 0;
		}
		$lock = get_post_meta( $post_id, '_edit_lock', true );
		if ( ! is_string( $lock ) || ! str_contains( $lock, ':' ) ) {
			return 0;
		}
		$parts = explode( ':', $lock, 2 );
		$time  = (int) $parts[0];
		$user  = (int) $parts[1];
		if ( $time <= 0 || $user <= 0 ) {
			return 0;
		}
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 );
		if ( $time > ( (int) $now - $window ) && $user !== (int) get_current_user_id() ) {
			return $user;
		}
		return 0;
	}

	/**
	 * Read a post's raw _video postmeta cleanly, refusing duplicate or malformed rows.
	 *
	 * @param int $post_id Post ID.
	 * @return array|WP_Error
	 */
	private static function read_video_meta( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_col' ) && method_exists( $wpdb, 'prepare' ) && ! empty( $wpdb->postmeta ) ) {
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_video' ORDER BY meta_id ASC",
					$post_id
				)
			);
			if ( is_array( $rows ) ) {
				if ( count( $rows ) > 1 ) {
					return new WP_Error( 'cas_bunny_duplicate_video', 'This destination has duplicate video records. Ask the administrator to reconcile them.', array( 'status' => 409 ) );
				}
				if ( empty( $rows ) ) {
					return array();
				}
				$val = is_serialized( $rows[0] )
					? @unserialize( (string) $rows[0], array( 'allowed_classes' => false, 'max_depth' => 8 ) )
					: $rows[0];
				if ( ! is_array( $val ) || ( class_exists( 'CAS_Bunny_Uploader' ) && ! CAS_Bunny_Uploader::plain( $val ) ) ) {
					return new WP_Error( 'cas_bunny_invalid_video_meta', 'This destination has an unsupported video record. Ask the administrator to reconcile it.', array( 'status' => 409 ) );
				}
				return $val;
			}
		}
		$val = get_post_meta( $post_id, '_video', true );
		if ( '' === $val || false === $val || null === $val ) {
			return array();
		}
		if ( ! is_array( $val ) ) {
			return new WP_Error( 'cas_bunny_invalid_video_meta', 'This destination has an unsupported video record.', array( 'status' => 409 ) );
		}
		return $val;
	}

	/**
	 * Clear WordPress post and postmeta caches for an affected post ID.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function clear_post_caches( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $post_id );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
	}

	/**
	 * Execute a validated, atomic assign / move / replace / disassociate operation.
	 *
	 * @param array    $params Request parameters:
	 *   - guid (string)
	 *   - mode ('lesson'|'highlights'|'disassociate')
	 *   - target_post_id (int, required when mode !== 'disassociate')
	 *   - public_approved (bool, required true when mode === 'highlights')
	 *   - expected_target_guid (string, required when mode !== 'disassociate')
	 *   - expected_source_slots (array, required)
	 * @param int|null $now    Optional Unix timestamp override for deterministic tests.
	 * @return array|WP_Error
	 */
	public static function execute( array $params, $now = null ) {
		global $wpdb;
		$now = null !== $now ? (int) $now : time();

		if ( ! class_exists( 'CAS_Bunny_Uploader' ) || ! CAS_Bunny_Uploader::enabled() ) {
			return new WP_Error( 'cas_bunny_unconfigured', 'Bunny Stream is awaiting server configuration.', array( 'status' => 503 ) );
		}
		if ( ! get_current_user_id() ) {
			return new WP_Error( 'cas_bunny_unauthorized', 'Sign in to manage Bunny videos.', array( 'status' => 401 ) );
		}
		if ( ! CAS_Bunny_Dashboard::can_view() ) {
			return new WP_Error( 'cas_bunny_forbidden', 'You do not have permission to manage Bunny video associations.', array( 'status' => 403 ) );
		}

		// 1. Validate request shape.
		$guid = CAS_Bunny_Inventory::normalize_guid( $params['guid'] ?? '' );
		if ( '' === $guid ) {
			return new WP_Error( 'cas_bunny_invalid_guid', 'Invalid Bunny video ID.', array( 'status' => 400 ) );
		}

		$mode = is_string( $params['mode'] ?? null ) ? trim( $params['mode'] ) : '';
		if ( ! in_array( $mode, array( 'lesson', 'highlights', 'disassociate' ), true ) ) {
			return new WP_Error( 'cas_bunny_invalid_mode', 'Invalid association mode.', array( 'status' => 400 ) );
		}

		if ( ! array_key_exists( 'expected_source_slots', $params ) ) {
			return new WP_Error( 'cas_bunny_missing_expected_source', 'Current video association state is required. Refresh the list and try again.', array( 'status' => 400 ) );
		}
		$expected_source_keys = self::normalize_slot_keys( $params['expected_source_slots'] );
		if ( is_wp_error( $expected_source_keys ) ) {
			return $expected_source_keys;
		}

		$target_post_id       = 0;
		$target_course_id     = 0;
		$expected_target_guid = '';
		$duration_sec         = 0;
		$target_post          = null;

		if ( 'disassociate' !== $mode ) {
			$raw_target = $params['target_post_id'] ?? 0;
			if ( ( ! is_int( $raw_target ) && ! is_string( $raw_target ) ) || ! preg_match( '/^[1-9][0-9]*$/', (string) $raw_target ) ) {
				return new WP_Error( 'cas_bunny_invalid_target', 'Choose a valid destination course or lesson.', array( 'status' => 400 ) );
			}
			$target_post_id = (int) $raw_target;

			if ( ! array_key_exists( 'expected_target_guid', $params ) || ! is_string( $params['expected_target_guid'] ) ) {
				return new WP_Error( 'cas_bunny_missing_expected_target', 'Destination state is required. Refresh the list and try again.', array( 'status' => 400 ) );
			}
			$raw_exp_target = trim( $params['expected_target_guid'] );
			if ( '' === $raw_exp_target || 'non_bunny' === $raw_exp_target ) {
				$expected_target_guid = $raw_exp_target;
			} else {
				$norm_exp = CAS_Bunny_Inventory::normalize_guid( $raw_exp_target );
				if ( '' === $norm_exp ) {
					return new WP_Error( 'cas_bunny_invalid_expected_target', 'Invalid expected destination video ID.', array( 'status' => 400 ) );
				}
				$expected_target_guid = $norm_exp;
			}

			if ( 'highlights' === $mode && true !== ( $params['public_approved'] ?? false ) ) {
				return new WP_Error( 'cas_bunny_public_approval_required', 'Confirm that this video is approved for public Course Highlights playback.', array( 'status' => 400 ) );
			}

			// 2. Validate target post type, status, hierarchy, and edit_post capability.
			$target_post = get_post( $target_post_id );
			if ( ! $target_post ) {
				return new WP_Error( 'cas_bunny_target_not_found', 'The selected destination no longer exists.', array( 'status' => 404 ) );
			}

			$required_type = 'highlights' === $mode ? 'courses' : 'lesson';
			if ( $required_type !== (string) $target_post->post_type ) {
				return new WP_Error( 'cas_bunny_invalid_target_type', 'The selected destination does not match the chosen association type.', array( 'status' => 400 ) );
			}

			$allowed_statuses = array( 'publish', 'draft', 'pending', 'private', 'future' );
			if ( ! in_array( (string) $target_post->post_status, $allowed_statuses, true ) ) {
				return new WP_Error( 'cas_bunny_invalid_target_status', 'Videos cannot be assigned to trashed or auto-draft destinations.', array( 'status' => 400 ) );
			}

			if ( 'lesson' === $mode ) {
				$target_course_id = CAS_Bunny_Uploader::lesson_course( $target_post_id );
				$parent_course    = $target_course_id > 0 ? get_post( $target_course_id ) : null;
				if ( $target_course_id <= 0 || ! $parent_course || 'courses' !== (string) $parent_course->post_type || ! in_array( (string) $parent_course->post_status, $allowed_statuses, true ) ) {
					return new WP_Error( 'cas_bunny_orphan_lesson', 'This lesson does not belong to an active course.', array( 'status' => 400 ) );
				}
				if ( ! current_user_can( 'edit_post', $target_post_id ) || ! current_user_can( 'edit_post', $target_course_id ) ) {
					return new WP_Error( 'cas_bunny_forbidden_target', 'You do not have permission to edit the selected lesson or course.', array( 'status' => 403 ) );
				}
			} else {
				$target_course_id = $target_post_id;
				if ( ! current_user_can( 'edit_post', $target_post_id ) ) {
					return new WP_Error( 'cas_bunny_forbidden_target', 'You do not have permission to edit the selected course.', array( 'status' => 403 ) );
				}
			}

			// 3. Ready-only gate via real Bunny Stream Get/List readiness contract (outside DB lock).
			$remote_video = CAS_Bunny_Inventory::fetch_video( $guid );
			if ( is_wp_error( $remote_video ) ) {
				return $remote_video;
			}
			$status_info = CAS_Bunny_Inventory::classify_status( $remote_video );
			if ( 'ready' !== $status_info['key'] ) {
				return new WP_Error( 'cas_bunny_video_not_ready', 'Only Ready videos can be assigned or moved. Wait until Bunny finishes processing this video.', array( 'status' => 409 ) );
			}
			$duration_sec = max( 0, (int) ( $remote_video['length'] ?? 0 ) );
		}

		// 4. Coordinate with the 7-day auto-purge lock so purge can never race with reassignment.
		$purge_lock = CAS_Bunny_Inventory::acquire_purge_lock( $now, 5 );
		if ( is_wp_error( $purge_lock ) ) {
			return new WP_Error( 'cas_bunny_busy', 'Another video update or scheduled cleanup is running. Please try again in a moment.', array( 'status' => 409 ) );
		}

		try {
			// 5. Inspect live WordPress references under lock.
			$refs = CAS_Bunny_Inventory::collect_wp_references( array( $guid => true ), $now );
			if ( is_wp_error( $refs ) ) {
				return new WP_Error( 'cas_bunny_db_error', 'Could not verify current video references. No changes were made.', array( 'status' => 503 ) );
			}

			$active_refs = $refs['active'][ $guid ] ?? array();
			$trash_refs  = $refs['trash'][ $guid ] ?? array();

			// Refuse moving or unlinking videos referenced in Free Videos, post_content, _elementor_data, options, or non-Tutor posts.
			foreach ( array_merge( $active_refs, $trash_refs ) as $ref ) {
				if ( CAS_Bunny_Inventory::is_external_placement_type( $ref['placement_type'] ?? '' ) ) {
					return new WP_Error(
						'cas_bunny_external_reference',
						'This video is embedded on a public page or Free Videos entry and cannot be moved or unlinked here.',
						array( 'status' => 409 )
					);
				}
			}

			if ( ! empty( $trash_refs ) ) {
				return new WP_Error(
					'cas_bunny_in_trash',
					'This video is linked to a trashed course or lesson. Restore or empty Trash before changing it.',
					array( 'status' => 409 )
				);
			}

			$source_slots = array();
			$seen_sources = array();
			foreach ( $active_refs as $ref ) {
				if ( ! empty( $ref['active_job'] ) ) {
					if ( in_array( (string) ( $ref['job_state'] ?? '' ), array( 'creating', 'uploading', 'processing', 'staged' ), true ) ) {
						return new WP_Error(
							'cas_bunny_active_job',
							'This video has an active upload or unsaved edit in Course Builder. Finish or cancel it there first.',
							array( 'status' => 409 )
						);
					}
					continue;
				}
				$ptype = (string) ( $ref['placement_type'] ?? '' );
				if ( ! in_array( $ptype, array( 'lesson', 'highlights' ), true ) || empty( $ref['post_id'] ) ) {
					continue;
				}
				$slot_pt  = 'highlights' === $ptype ? 'courses' : 'lesson';
				$slot_pid = (int) $ref['post_id'];
				$slot_key = $slot_pt . ':' . $slot_pid;
				if ( isset( $seen_sources[ $slot_key ] ) ) {
					continue;
				}
				$seen_sources[ $slot_key ] = true;
				$slot_cid                  = 'courses' === $slot_pt ? $slot_pid : (int) ( $ref['course_id'] ?? 0 );
				if ( 'lesson' === $slot_pt && $slot_cid <= 0 ) {
					$slot_cid = CAS_Bunny_Uploader::lesson_course( $slot_pid );
				}
				$source_slots[ $slot_key ] = array(
					'key'       => $slot_key,
					'post_type' => $slot_pt,
					'post_id'   => $slot_pid,
					'course_id' => $slot_cid,
				);
			}
			ksort( $source_slots, SORT_STRING );
			$actual_source_keys = array_keys( $source_slots );

			// 6. Optimistic concurrency: source slots must match what the UI loaded.
			if ( $actual_source_keys !== $expected_source_keys ) {
				return new WP_Error(
					'cas_bunny_conflict',
					'This video’s association changed since you loaded the page. Refresh the list and try again.',
					array(
						'status'              => 409,
						'refresh_required'    => true,
						'actual_source_slots' => $actual_source_keys,
					)
				);
			}

			if ( 'disassociate' === $mode && empty( $source_slots ) ) {
				return new WP_Error( 'cas_bunny_not_linked', 'This video is already unlinked.', array( 'status' => 409 ) );
			}

			// 7. Optimistic concurrency: destination slot must match what the UI loaded.
			$target_raw         = array();
			$actual_target_guid = '';
			if ( 'disassociate' !== $mode ) {
				$target_raw = self::read_video_meta( $target_post_id );
				if ( is_wp_error( $target_raw ) ) {
					return $target_raw;
				}
				$target_ref = CAS_Bunny_Uploader::reference( $target_raw );
				if ( $target_ref && ! empty( $target_ref['video'] ) ) {
					$actual_target_guid = strtolower( (string) $target_ref['video'] );
				} elseif ( CAS_Bunny_Uploader::identity( $target_raw ) !== CAS_Bunny_Uploader::identity( array() ) ) {
					$actual_target_guid = 'non_bunny';
				}
				if ( $actual_target_guid !== $expected_target_guid ) {
					return new WP_Error(
						'cas_bunny_conflict',
						'The destination slot changed since you loaded the page. Refresh the list and try again.',
						array(
							'status'             => 409,
							'refresh_required'   => true,
							'actual_target_guid' => $actual_target_guid,
						)
					);
				}

				$target_key = ( 'highlights' === $mode ? 'courses' : 'lesson' ) . ':' . $target_post_id;
				if ( array( $target_key ) === $actual_source_keys && $actual_target_guid === $guid ) {
					return array(
						'ok'               => true,
						'changed'          => false,
						'action'           => 'noop',
						'guid'             => $guid,
						'displaced_guid'   => '',
						'vacated_slots'    => array(),
						'course_durations' => array(),
						'message'          => 'This video is already linked to that destination.',
					);
				}
			}

			// 8. Per-object capability check on EVERY vacated source slot.
			foreach ( $source_slots as $slot ) {
				if ( ! current_user_can( 'edit_post', $slot['post_id'] ) ) {
					return new WP_Error( 'cas_bunny_forbidden_source', 'You do not have permission to edit the course or lesson currently linked to this video.', array( 'status' => 403 ) );
				}
				if ( 'lesson' === $slot['post_type'] && $slot['course_id'] > 0 && ! current_user_can( 'edit_post', $slot['course_id'] ) ) {
					return new WP_Error( 'cas_bunny_forbidden_source', 'You do not have permission to edit the course currently linked to this video.', array( 'status' => 403 ) );
				}
			}

			// 9. Edit-lock guard on every affected course and lesson.
			$affected_post_ids = array();
			if ( $target_post_id > 0 ) {
				$affected_post_ids[ $target_post_id ] = true;
			}
			if ( $target_course_id > 0 ) {
				$affected_post_ids[ $target_course_id ] = true;
			}
			foreach ( $source_slots as $slot ) {
				$affected_post_ids[ $slot['post_id'] ] = true;
				if ( $slot['course_id'] > 0 ) {
					$affected_post_ids[ $slot['course_id'] ] = true;
				}
			}
			foreach ( array_keys( $affected_post_ids ) as $pid ) {
				if ( self::get_active_edit_lock_user( $pid, $now ) > 0 ) {
					return new WP_Error(
						'cas_bunny_edit_locked',
						'Another user is currently editing an affected course or lesson. Wait until they finish and try again.',
						array( 'status' => 409 )
					);
				}
			}

			// 10. Prepare atomic update scope, course locks (sorted ascending to prevent deadlocks), and duration sync set.
			$scope_map           = array();
			$lock_course_ids     = array();
			$duration_course_ids = array();
			$vacated_slots       = array();

			foreach ( $source_slots as $slot ) {
				if ( 'disassociate' !== $mode && $slot['post_id'] === $target_post_id ) {
					continue;
				}
				$vacated_slots[] = $slot;
				if ( $slot['course_id'] > 0 ) {
					$scope_map[ $slot['post_id'] ]     = $slot['course_id'];
					$lock_course_ids[ $slot['course_id'] ] = true;
				}
				if ( 'lesson' === $slot['post_type'] && $slot['course_id'] > 0 ) {
					$duration_course_ids[ $slot['course_id'] ] = true;
				}
			}

			if ( 'disassociate' !== $mode ) {
				$scope_map[ $target_post_id ]        = $target_course_id;
				$lock_course_ids[ $target_course_id ] = true;
				if ( 'lesson' === $mode && $target_course_id > 0 ) {
					$duration_course_ids[ $target_course_id ] = true;
				}
			}

			$sorted_course_locks = array_keys( $lock_course_ids );
			sort( $sorted_course_locks, SORT_NUMERIC );

			$is_mysqli  = is_object( $wpdb ) && isset( $wpdb->dbh ) && $wpdb->dbh instanceof mysqli;
			$started_tx = false;

			try {
				foreach ( $sorted_course_locks as $cid ) {
					CAS_Bunny_Uploader::lock( $cid );
				}
				if ( $is_mysqli ) {
					if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
						return new WP_Error( 'cas_bunny_tx_failed', 'Could not start a safe database update. Please try again.', array( 'status' => 503 ) );
					}
					$started_tx = true;
				}

				CAS_Bunny_Uploader::with_association_scope(
					$scope_map,
					static function () use ( $vacated_slots, $mode, $target_post_id, $guid, $duration_sec, $target_raw ) {
						foreach ( $vacated_slots as $slot ) {
							delete_post_meta( $slot['post_id'], '_video' );
							self::clear_post_caches( $slot['post_id'] );
						}
						if ( 'disassociate' !== $mode ) {
							$new_meta = CAS_Bunny_Uploader::build_video_meta( $guid, $duration_sec, $target_raw, 'highlights' === $mode );
							$to_store = function_exists( 'wp_slash' ) ? wp_slash( $new_meta ) : $new_meta;
							update_post_meta( $target_post_id, '_video', $to_store );
							self::clear_post_caches( $target_post_id );
						}
					}
				);

				if ( $started_tx ) {
					if ( false === $wpdb->query( 'COMMIT' ) ) {
						$wpdb->query( 'ROLLBACK' );
						$started_tx = false;
						return new WP_Error( 'cas_bunny_tx_commit_failed', 'The video update could not be confirmed. No changes were saved.', array( 'status' => 503 ) );
					}
					$started_tx = false;
				}
			} catch ( Throwable $e ) {
				if ( $started_tx && is_object( $wpdb ) && method_exists( $wpdb, 'query' ) ) {
					$wpdb->query( 'ROLLBACK' );
				}
				foreach ( array_keys( $scope_map ) as $pid ) {
					self::clear_post_caches( $pid );
				}
				$decoded = json_decode( $e->getMessage(), true );
				$msg     = is_array( $decoded ) && ! empty( $decoded[1] ) ? (string) $decoded[1] : 'The video update could not be completed. Please try again.';
				$status  = is_array( $decoded ) && ! empty( $decoded[2] ) ? (int) $decoded[2] : 503;
				return new WP_Error( 'cas_bunny_write_failed', $msg, array( 'status' => $status ) );
			} finally {
				CAS_Bunny_Uploader::unlock();
			}

			// 11. Automatic course duration sync on BOTH target course AND any vacated source course.
			$course_durations = array();
			$sorted_dur_ids   = array_keys( $duration_course_ids );
			sort( $sorted_dur_ids, SORT_NUMERIC );
			foreach ( $sorted_dur_ids as $cid ) {
				self::clear_post_caches( $cid );
				$seconds                  = function_exists( 'cas_course_total_seconds' ) ? (int) cas_course_total_seconds( $cid ) : null;
				$course_durations[ $cid ] = $seconds;
				if ( function_exists( 'do_action' ) ) {
					do_action( 'cas_bunny_course_duration_synced', $cid, $seconds );
					do_action( 'litespeed_purge_post', $cid );
				}
			}
			if ( function_exists( 'do_action' ) ) {
				foreach ( array_keys( $affected_post_ids ) as $pid ) {
					if ( ! isset( $duration_course_ids[ $pid ] ) ) {
						do_action( 'litespeed_purge_post', $pid );
					}
				}
			}

			// 12. Immediate 7-day purge-timer and inventory cache sync.
			$displaced_guid = ( 'disassociate' !== $mode && '' !== $actual_target_guid && 'non_bunny' !== $actual_target_guid && $actual_target_guid !== $guid )
				? $actual_target_guid
				: '';
			$sync_guids     = array( $guid );
			if ( '' !== $displaced_guid ) {
				$sync_guids[] = $displaced_guid;
			}
			CAS_Bunny_Inventory::sync_unassociated_tracker_for_guids( $sync_guids, $now );

			// 13. Non-PII audit log entry (IDs & GUIDs only; zero emails or secrets).
			$vacated_keys = array_map(
				static function ( $s ) {
					return $s['key'];
				},
				$vacated_slots
			);
			if ( 'disassociate' === $mode ) {
				$action_name  = 'disassociate';
				$audit_event  = 'bunny_video_disassociated';
				$message      = 'Video unlinked. Its 7-day auto-purge timer has started.';
			} elseif ( ! empty( $vacated_keys ) && '' !== $displaced_guid ) {
				$action_name  = 'move_replace';
				$audit_event  = 'bunny_video_moved';
				$message      = 'Video moved and replaced the previous video on this slot.';
			} elseif ( ! empty( $vacated_keys ) ) {
				$action_name  = 'move';
				$audit_event  = 'bunny_video_moved';
				$message      = 'Video moved to its new destination.';
			} elseif ( '' !== $displaced_guid ) {
				$action_name  = 'replace';
				$audit_event  = 'bunny_video_replaced';
				$message      = 'Video assigned and replaced the previous video on this slot.';
			} else {
				$action_name  = 'assign';
				$audit_event  = 'bunny_video_assigned';
				$message      = 'Video assigned successfully.';
			}

			$target_desc  = 'disassociate' === $mode
				? 'none'
				: ( ( 'highlights' === $mode ? 'courses' : 'lesson' ) . ':' . $target_post_id );
			$audit_detail = 'guid=' . $guid
				. ' mode=' . $mode
				. ' target=' . $target_desc
				. ' course=' . (int) $target_course_id
				. ' vacated=' . ( ! empty( $vacated_keys ) ? implode( ',', $vacated_keys ) : 'none' )
				. ' displaced=' . ( '' !== $displaced_guid ? $displaced_guid : 'none' );
			if ( function_exists( 'cas_audit_log' ) ) {
				cas_audit_log( $audit_event, $audit_detail );
			}

			return array(
				'ok'               => true,
				'changed'          => true,
				'action'           => $action_name,
				'guid'             => $guid,
				'mode'             => $mode,
				'target_post_id'   => $target_post_id,
				'target_course_id' => $target_course_id,
				'displaced_guid'   => $displaced_guid,
				'vacated_slots'    => $vacated_keys,
				'course_durations' => $course_durations,
				'message'          => $message,
			);
		} finally {
			CAS_Bunny_Inventory::release_purge_lock( $purge_lock );
		}
	}
}

final class CAS_Bunny_Dashboard {
	const PAGE_SLUG      = 'cas-bunny-dashboard';
	const REFRESH_ACTION = 'cas_bunny_dashboard_refresh';
	const REST_NAMESPACE = 'cas-bunny/v1';
	const ASSET_VERSION  = '1.5.0';

	/**
	 * Register admin menu, allowlist filter, assets, REST API routes, and Heartbeat nonce refresh.
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 25 );
		add_filter( 'cas_content_allowed_pages', array( __CLASS__, 'allow_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 20 );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_filter( 'heartbeat_received', array( __CLASS__, 'heartbeat_received' ), 10, 2 );
	}

	/**
	 * Whether the current user may view and manage video associations on the Bunny Video Dashboard.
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
	 * Refresh the wp_rest nonce over WordPress Heartbeat so long-open dashboard tabs stay active.
	 *
	 * @param array $response Heartbeat response payload.
	 * @param array $data     Heartbeat request payload.
	 * @return array
	 */
	public static function heartbeat_received( $response, $data ) {
		if ( ! is_array( $response ) || ! is_array( $data ) || ! get_current_user_id() || ! self::can_view() ) {
			return $response;
		}
		if ( ! empty( $data['cas_bunny_dashboard'] ) && function_exists( 'wp_create_nonce' ) ) {
			$response['cas_bunny_rest_nonce'] = wp_create_nonce( 'wp_rest' );
		}
		return $response;
	}

	/**
	 * Register REST API routes under cas-bunny/v1.
	 */
	public static function register_routes() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		register_rest_route(
			self::REST_NAMESPACE,
			'/inventory',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'callback'            => array( __CLASS__, 'rest_get_inventory' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/associate',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'callback'            => array( __CLASS__, 'rest_associate' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/uploads',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'callback'            => array( __CLASS__, 'rest_create_upload' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/uploads/(?P<id>[a-f0-9]{32})',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'callback'            => array( __CLASS__, 'rest_get_upload' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/uploads/(?P<id>[a-f0-9]{32})/authorisation',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'callback'            => array( __CLASS__, 'rest_upload_authorisation' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/uploads/(?P<id>[a-f0-9]{32})/received',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'callback'            => array( __CLASS__, 'rest_upload_received' ),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/uploads/(?P<id>[a-f0-9]{32})/cancel',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'callback'            => array( __CLASS__, 'rest_upload_cancel' ),
			)
		);
	}

	/**
	 * Convert a CAS_Bunny_Uploader JSON-encoded RuntimeException into a WP_Error.
	 *
	 * @param Throwable $e Caught exception.
	 * @return WP_Error
	 */
	private static function upload_exception_to_error( Throwable $e ) {
		$decoded = json_decode( $e->getMessage(), true );
		$code    = is_array( $decoded ) && ! empty( $decoded[0] ) ? (string) $decoded[0] : 'unexpected';
		$message = is_array( $decoded ) && ! empty( $decoded[1] ) ? (string) $decoded[1] : 'The upload operation could not be verified. Please reload.';
		$status  = is_array( $decoded ) && ! empty( $decoded[2] ) ? (int) $decoded[2] : 503;
		return new WP_Error( 'cas_bunny_' . $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Extract JSON/request parameters from a WP_REST_Request or test array.
	 *
	 * @param mixed $request Request object or array.
	 * @return array
	 */
	private static function extract_request_params( $request ) {
		$params = is_object( $request ) && method_exists( $request, 'get_json_params' )
			? $request->get_json_params()
			: ( is_array( $request ) ? $request : array() );
		if ( ! is_array( $params ) || empty( $params ) ) {
			$params = is_object( $request ) && method_exists( $request, 'get_params' ) ? (array) $request->get_params() : array();
		}
		return is_array( $params ) ? $params : array();
	}

	/**
	 * POST /cas-bunny/v1/uploads — create a dashboard-initiated library upload job.
	 *
	 * @param mixed $request WP_REST_Request or array.
	 * @return array|WP_Error
	 */
	public static function rest_create_upload( $request ) {
		$params = self::extract_request_params( $request );
		try {
			return CAS_Bunny_Uploader::library_create( $params );
		} catch ( Throwable $e ) {
			return self::upload_exception_to_error( $e );
		} finally {
			CAS_Bunny_Uploader::unlock();
		}
	}

	/**
	 * GET /cas-bunny/v1/uploads/{id} — refresh a dashboard library upload job from Bunny.
	 *
	 * @param mixed $request WP_REST_Request or array.
	 * @return array|WP_Error
	 */
	public static function rest_get_upload( $request ) {
		$params = self::extract_request_params( $request );
		$id     = isset( $params['id'] ) ? (string) $params['id'] : ( is_object( $request ) && method_exists( $request, 'get_param' ) ? (string) $request->get_param( 'id' ) : '' );
		try {
			return CAS_Bunny_Uploader::library_status( $id );
		} catch ( Throwable $e ) {
			return self::upload_exception_to_error( $e );
		} finally {
			CAS_Bunny_Uploader::unlock();
		}
	}

	/**
	 * POST /cas-bunny/v1/uploads/{id}/authorisation — mint/refresh TUS signature with server clock.
	 *
	 * @param mixed $request WP_REST_Request or array.
	 * @return array|WP_Error
	 */
	public static function rest_upload_authorisation( $request ) {
		$params = self::extract_request_params( $request );
		$id     = isset( $params['id'] ) ? (string) $params['id'] : ( is_object( $request ) && method_exists( $request, 'get_param' ) ? (string) $request->get_param( 'id' ) : '' );
		try {
			return CAS_Bunny_Uploader::library_authorisation( $id );
		} catch ( Throwable $e ) {
			return self::upload_exception_to_error( $e );
		} finally {
			CAS_Bunny_Uploader::unlock();
		}
	}

	/**
	 * POST /cas-bunny/v1/uploads/{id}/received — durably record Bunny receipt confirmation.
	 *
	 * @param mixed $request WP_REST_Request or array.
	 * @return array|WP_Error
	 */
	public static function rest_upload_received( $request ) {
		$params = self::extract_request_params( $request );
		$id     = isset( $params['id'] ) ? (string) $params['id'] : ( is_object( $request ) && method_exists( $request, 'get_param' ) ? (string) $request->get_param( 'id' ) : '' );
		try {
			return CAS_Bunny_Uploader::library_received( $id );
		} catch ( Throwable $e ) {
			return self::upload_exception_to_error( $e );
		} finally {
			CAS_Bunny_Uploader::unlock();
		}
	}

	/**
	 * POST /cas-bunny/v1/uploads/{id}/cancel — cancel an active or failed library upload job.
	 *
	 * @param mixed $request WP_REST_Request or array.
	 * @return array|WP_Error
	 */
	public static function rest_upload_cancel( $request ) {
		$params = self::extract_request_params( $request );
		$id     = isset( $params['id'] ) ? (string) $params['id'] : ( is_object( $request ) && method_exists( $request, 'get_param' ) ? (string) $request->get_param( 'id' ) : '' );
		try {
			return CAS_Bunny_Uploader::library_cancel( $id );
		} catch ( Throwable $e ) {
			return self::upload_exception_to_error( $e );
		} finally {
			CAS_Bunny_Uploader::unlock();
		}
	}

	/**
	 * Authenticate and authorize REST requests under cas-bunny/v1.
	 *
	 * @param mixed $request WP_REST_Request instance.
	 * @return true|WP_Error
	 */
	public static function rest_permission( $request ) {
		if ( ! get_current_user_id() ) {
			return new WP_Error( 'cas_bunny_unauthorized', 'Sign in to manage Bunny videos.', array( 'status' => 401 ) );
		}
		if ( ! class_exists( 'CAS_Bunny_Uploader' ) || ! CAS_Bunny_Uploader::enabled() ) {
			return new WP_Error( 'cas_bunny_unconfigured', 'Bunny Stream is awaiting server configuration.', array( 'status' => 503 ) );
		}
		$nonce = is_object( $request ) && method_exists( $request, 'get_header' )
			? (string) $request->get_header( 'X-WP-Nonce' )
			: '';
		if ( '' === $nonce || ! function_exists( 'wp_verify_nonce' ) || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error( 'rest_cookie_invalid_nonce', 'Your session expired or changed. Reload this page and try again.', array( 'status' => 403 ) );
		}
		if ( ! self::can_view() ) {
			return new WP_Error( 'cas_bunny_forbidden', 'You do not have permission to manage Bunny video associations.', array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * GET /cas-bunny/v1/inventory — return refreshed inventory and editable target catalog.
	 *
	 * @return array|WP_Error
	 */
	public static function rest_get_inventory() {
		$inventory = CAS_Bunny_Inventory::build_inventory(
			array(
				'bypass_cache'    => true,
				'persist_tracker' => true,
				'sign_previews'   => true,
			)
		);
		if ( is_wp_error( $inventory ) ) {
			return new WP_Error( $inventory->get_error_code(), $inventory->get_error_message(), array( 'status' => 503 ) );
		}
		$catalog = CAS_Bunny_Association::build_catalog( $inventory );
		return array(
			'ok'        => true,
			'inventory' => $inventory,
			'catalog'   => $catalog,
			'rendered'  => time(),
		);
	}

	/**
	 * POST /cas-bunny/v1/associate — execute safe video association mutation and return refreshed state.
	 *
	 * @param mixed $request WP_REST_Request instance.
	 * @return array|WP_Error
	 */
	public static function rest_associate( $request ) {
		$params = is_object( $request ) && method_exists( $request, 'get_json_params' )
			? $request->get_json_params()
			: ( is_array( $request ) ? $request : array() );
		if ( ! is_array( $params ) || empty( $params ) ) {
			$params = is_object( $request ) && method_exists( $request, 'get_params' ) ? (array) $request->get_params() : array();
		}

		$result = CAS_Bunny_Association::execute( $params );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$inventory = CAS_Bunny_Inventory::build_inventory(
			array(
				'bypass_cache'    => true,
				'persist_tracker' => true,
				'sign_previews'   => true,
			)
		);
		if ( ! is_wp_error( $inventory ) ) {
			$result['inventory'] = $inventory;
			$result['catalog']   = CAS_Bunny_Association::build_catalog( $inventory );
			$result['rendered']  = time();
		}

		return $result;
	}

	/**
	 * Enqueue dashboard-specific stylesheet, script, Heartbeat, and localized REST config.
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
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'heartbeat' );
			wp_enqueue_script(
				'cas-bunny-tus',
				plugins_url( 'vendor/tus.min.js', __FILE__ ),
				array(),
				'4.3.1',
				true
			);
		}
		wp_enqueue_script(
			'cas-bunny-dashboard',
			plugins_url( 'assets/dashboard.js', __FILE__ ),
			array( 'cas-bunny-tus' ),
			self::ASSET_VERSION,
			true
		);
		if ( function_exists( 'wp_localize_script' ) ) {
			$refresh_url = function_exists( 'wp_nonce_url' ) && function_exists( 'admin_url' )
				? wp_nonce_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&refresh=1' ), self::REFRESH_ACTION )
				: '#';
			wp_localize_script(
				'cas-bunny-dashboard',
				'casBunnyDashboard',
				array(
					'restRoot'   => function_exists( 'rest_url' ) ? rest_url( self::REST_NAMESPACE . '/' ) : '',
					'nonce'      => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '',
					'refreshUrl' => $refresh_url,
				)
			);
		}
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

		$catalog = array( 'courses' => array() );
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
			if ( ! is_wp_error( $inventory ) ) {
				$catalog = CAS_Bunny_Association::build_catalog( $inventory );
			}
		}

		$hub_url     = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=cas-content-hub' ) : '#';
		$refresh_url = function_exists( 'wp_nonce_url' ) && function_exists( 'admin_url' )
			? wp_nonce_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&refresh=1' ), self::REFRESH_ACTION )
			: '#';

		echo self::render_markup( $inventory, $hub_url, $refresh_url, $bypass_cache, $catalog ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Normalize a video item so older unit-test fixtures that omit new structured fields
	 * still render cleanly with zero notices.
	 *
	 * @param array $v Raw video row from inventory.
	 * @return array
	 */
	private static function normalize_video_row( array $v ) {
		$in_use       = ! empty( $v['protected'] );
		$in_trash     = ! empty( $v['in_trash'] );
		$status_key   = (string) ( $v['status_key'] ?? 'processing' );
		$status_label = (string) ( $v['status_label'] ?? 'Processing' );
		$course_title = (string) ( $v['course_title'] ?? '' );
		$course_stat  = (string) ( $v['course_status'] ?? '' );
		$placement    = (string) ( $v['placement_label'] ?? '' );

		$role_type = (string) ( $v['role_type'] ?? '' );
		$role_label = (string) ( $v['role_label'] ?? '' );
		$lesson_title = (string) ( $v['lesson_title'] ?? '' );
		$lesson_status_short = (string) ( $v['lesson_status_short'] ?? '' );
		$course_status_short = array_key_exists( 'course_status_short', $v )
			? (string) $v['course_status_short']
			: CAS_Bunny_Inventory::format_short_status( $course_stat );
		$external_source = (string) ( $v['external_source_label'] ?? '' );
		$has_external    = ! empty( $v['has_external_refs'] );
		$tutor_slots     = is_array( $v['tutor_slots'] ?? null ) ? $v['tutor_slots'] : array();
		$extra_slots     = (int) ( $v['extra_slots_count'] ?? max( 0, count( $tutor_slots ) - 1 ) );

		if ( '' === $role_type ) {
			if ( ! $in_use ) {
				$role_type  = 'unassociated';
				$role_label = '';
			} elseif ( str_contains( $placement, 'Course Highlights' ) ) {
				$role_type  = 'highlights';
				$role_label = 'Highlights';
			} elseif ( preg_match( '/^Lesson:\s*(.+)$/', $placement, $m ) ) {
				$role_type    = 'lesson';
				$role_label   = 'Lesson';
				$lesson_title = trim( $m[1] );
			} elseif ( preg_match( '/^Free Video:\s*(.+)$/', $placement, $m ) ) {
				$role_type       = 'external';
				$role_label      = 'Free Video';
				$external_source = trim( $m[1] );
				$has_external    = true;
			} elseif ( $in_trash ) {
				$role_type  = 'lesson';
				$role_label = 'Lesson';
				if ( preg_match( '/Lesson:\s*(.+)$/', $placement, $m ) ) {
					$lesson_title = trim( $m[1] );
				}
				$lesson_status_short = 'Trash';
			} elseif ( '' !== $course_title ) {
				$role_type  = 'lesson';
				$role_label = 'Lesson';
				if ( '' === $lesson_title && '' !== $placement && 'Not linked on site' !== $placement ) {
					$lesson_title = preg_replace( '/^(?:Lesson|Upload in progress|Staged in editor):\s*/i', '', $placement );
				}
			} else {
				$role_type       = 'external';
				$role_label      = 'Page Content';
				$external_source = '' !== $placement ? $placement : 'Site Content';
				$has_external    = true;
			}
		}

		$action_state = (string) ( $v['action_state'] ?? '' );
		if ( '' === $action_state ) {
			if ( 'ready' !== $status_key ) {
				$action_state = 'not_ready';
			} elseif ( $has_external ) {
				$action_state = 'managed_externally';
			} elseif ( $in_trash ) {
				$action_state = 'trashed';
			} elseif ( ! empty( $v['active_job'] ) && empty( $tutor_slots ) ) {
				$action_state = 'active_job';
			} elseif ( $in_use ) {
				$action_state = 'change';
			} else {
				$action_state = 'assign';
			}
		}

		return array_merge(
			$v,
			array(
				'status_key'            => $status_key,
				'status_label'          => $status_label,
				'course_title'          => $course_title,
				'course_status'         => $course_stat,
				'course_status_short'   => $course_status_short,
				'role_type'             => $role_type,
				'role_label'            => $role_label,
				'lesson_title'          => $lesson_title,
				'lesson_status_short'   => $lesson_status_short,
				'external_source_label' => $external_source,
				'has_external_refs'     => $has_external,
				'tutor_slots'           => $tutor_slots,
				'extra_slots_count'     => $extra_slots,
				'action_state'          => $action_state,
			)
		);
	}

	/**
	 * Render pure HTML markup for the Bunny Video Dashboard and modals.
	 * Separated for deterministic offline/unit testing and isolated local visual renders.
	 *
	 * @param array|WP_Error $inventory      Result from CAS_Bunny_Inventory::build_inventory().
	 * @param string         $hub_url        URL back to Content Hub.
	 * @param string         $refresh_url    Nonce-protected refresh URL.
	 * @param bool           $just_refreshed Whether cache was just bypassed.
	 * @param array|null     $catalog        Optional editable course/lesson catalog for the modal.
	 * @return string Escaped HTML.
	 */
	public static function render_markup( $inventory, $hub_url, $refresh_url, $just_refreshed = false, $catalog = null ) {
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
		<div class="wrap cas-content-ui cas-bd-wrap" data-cas-bunny-dashboard="manage" data-cas-rendered-at="<?php echo $esc_attr( (string) time() ); ?>">
			<header class="cas-editor-header cas-bd-header">
				<div class="cas-bd-header-main">
					<a class="cas-bd-back" href="<?php echo $esc_url( $hub_url ); ?>">&larr; Back to Content Hub</a>
					<div class="cas-bd-title-row">
						<h1>Bunny Video Dashboard</h1>
					</div>
					<p class="cas-bd-subtitle">Overview of your Bunny Stream library. Upload new videos directly, preview Ready videos, or assign, move, and unlink them across your courses and lessons. Unlinked videos auto-purge after 7 days.</p>
				</div>
				<div class="cas-bd-header-actions">
					<div class="cas-bd-header-buttons">
						<?php if ( ! is_wp_error( $inventory ) ) : ?>
							<button type="button" class="button button-primary cas-bd-upload-btn" id="cas-bd-upload-open">+ Upload Video</button>
						<?php endif; ?>
						<a class="button cas-bd-refresh-btn" id="cas-bd-refresh-btn" href="<?php echo $esc_url( $refresh_url ); ?>">Refresh List</a>
					</div>
					<?php if ( ! is_wp_error( $inventory ) && ! empty( $inventory['summary'] ) ) : ?>
						<p class="cas-bd-refreshed" id="cas-bd-refreshed" aria-live="polite">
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

		$summary           = $inventory['summary'];
		$videos            = array_map( array( __CLASS__, 'normalize_video_row' ), (array) $inventory['videos'] );
		$catalog_data      = is_array( $catalog ) && isset( $catalog['courses'] ) ? $catalog : array( 'courses' => array() );
		$bootstrap_videos  = array();
		foreach ( $videos as $bv ) {
			$bootstrap_videos[ $bv['guid'] ] = array(
				'guid'                  => $bv['guid'],
				'title'                 => $bv['title'],
				'status_key'            => $bv['status_key'],
				'status_label'          => $bv['status_label'],
				'duration_formatted'    => $bv['duration_formatted'],
				'course_id'             => (int) ( $bv['course_id'] ?? 0 ),
				'course_title'          => $bv['course_title'],
				'role_type'             => $bv['role_type'],
				'role_label'            => $bv['role_label'],
				'lesson_id'             => (int) ( $bv['lesson_id'] ?? 0 ),
				'lesson_title'          => $bv['lesson_title'],
				'action_state'          => $bv['action_state'],
				'tutor_slots'           => array_values(
					array_map(
						static function ( $s ) {
							return array(
								'key'          => (string) ( $s['key'] ?? '' ),
								'post_type'    => (string) ( $s['post_type'] ?? '' ),
								'post_id'      => (int) ( $s['post_id'] ?? 0 ),
								'role'         => (string) ( $s['role'] ?? '' ),
								'course_id'    => (int) ( $s['course_id'] ?? 0 ),
								'course_title' => (string) ( $s['course_title'] ?? '' ),
								'lesson_title' => (string) ( $s['lesson_title'] ?? '' ),
							);
						},
						(array) $bv['tutor_slots']
					)
				),
			);
		}
		$bootstrap_payload = array(
			'catalog'    => $catalog_data,
			'videos'     => $bootstrap_videos,
			'refreshUrl' => $refresh_url,
		);
		$bootstrap_json    = function_exists( 'wp_json_encode' )
			? wp_json_encode( $bootstrap_payload )
			: json_encode( $bootstrap_payload );
		$bootstrap_json    = str_replace( '</', '<\/', (string) $bootstrap_json );
		?>

			<section class="cas-bd-kpis" aria-label="Library summary">
				<div class="cas-bd-kpi cas-leather">
					<span class="cas-bd-kpi-label">Total Bunny Videos</span>
					<strong class="cas-bd-kpi-value" data-cas-kpi="total"><?php echo $esc_html( (int) $summary['total_count'] ); ?></strong>
				</div>
				<div class="cas-bd-kpi cas-leather cas-bd-kpi--good">
					<span class="cas-bd-kpi-label">In Use</span>
					<strong class="cas-bd-kpi-value" data-cas-kpi="in_use"><?php echo $esc_html( (int) $summary['in_use_count'] ); ?></strong>
				</div>
				<div class="cas-bd-kpi cas-leather cas-bd-kpi--warn">
					<span class="cas-bd-kpi-label">Unassociated (7-Day Purge)</span>
					<strong class="cas-bd-kpi-value" data-cas-kpi="unassociated"><?php echo $esc_html( (int) $summary['unassociated_count'] ); ?></strong>
				</div>
				<div class="cas-bd-kpi cas-leather">
					<span class="cas-bd-kpi-label">Total Storage</span>
					<strong class="cas-bd-kpi-value" data-cas-kpi="storage"><?php echo $esc_html( $summary['total_storage_formatted'] ); ?></strong>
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
						All <span class="cas-bd-count" data-cas-tab-count="all"><?php echo $esc_html( (int) $summary['total_count'] ); ?></span>
					</button>
					<button type="button" class="cas-bd-tab" role="tab" aria-selected="false" data-cas-filter="in_use">
						In Use <span class="cas-bd-count" data-cas-tab-count="in_use"><?php echo $esc_html( (int) $summary['in_use_count'] ); ?></span>
					</button>
					<button type="button" class="cas-bd-tab" role="tab" aria-selected="false" data-cas-filter="unassociated">
						Unassociated <span class="cas-bd-count" data-cas-tab-count="unassociated"><?php echo $esc_html( (int) $summary['unassociated_count'] ); ?></span>
					</button>
					<button type="button" class="cas-bd-tab" role="tab" aria-selected="false" data-cas-filter="processing_failed">
						Processing / Failed <span class="cas-bd-count" data-cas-tab-count="processing_failed"><?php echo $esc_html( (int) $summary['processing_failed_count'] ); ?></span>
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
								<th scope="col" class="cas-bd-col-lesson">Associated Lesson</th>
								<th scope="col" class="cas-bd-col-uploaded">Uploaded (UK &amp; HK)</th>
								<th scope="col" class="cas-bd-col-purge">Est. Purge (UK &amp; HK)</th>
								<th scope="col" data-cas-col="status">Status</th>
								<th scope="col" data-cas-col="duration">Duration</th>
								<th scope="col" data-cas-col="storage" hidden>Storage Size</th>
								<th scope="col" data-cas-col="resolution" hidden>Resolution &amp; Encoding</th>
								<th scope="col" data-cas-col="format" hidden>Format / Extension</th>
								<th scope="col" data-cas-col="guid" hidden>Bunny Video ID (GUID)</th>
								<th scope="col" data-cas-col="views" hidden>Views</th>
								<th scope="col" class="cas-bd-col-action">Action</th>
							</tr>
						</thead>
						<tbody id="cas-bd-tbody">
							<?php if ( empty( $videos ) ) : ?>
								<tr class="cas-bd-empty-static">
									<td colspan="13">No videos found in this Bunny Stream library.</td>
								</tr>
							<?php else : ?>
								<?php foreach ( $videos as $v ) : ?>
									<?php
									$in_use      = ! empty( $v['protected'] );
									$in_trash    = ! empty( $v['in_trash'] );
									$is_ready    = 'ready' === $v['status_key'];
									$can_preview = $is_ready && ! empty( $v['preview_url'] );
									$role_type   = (string) $v['role_type'];
									$role_label  = (string) $v['role_label'];

									$primary_course_text = '' !== $v['course_title']
										? $v['course_title']
										: ( '' !== $v['external_source_label'] ? $v['external_source_label'] : ( $in_use ? 'Site Content' : 'Not linked' ) );

									$search_blob = strtolower(
										implode(
											' ',
											array(
												$v['title'],
												$v['course_title'],
												$v['external_source_label'],
												$v['lesson_title'],
												$v['role_label'],
												$v['placement_label'],
												$v['guid'],
												$v['trash_note'],
											)
										)
									);
									?>
									<tr
										class="cas-bd-row<?php echo $in_use ? '' : ' is-unassociated'; ?>"
										data-cas-guid="<?php echo $esc_attr( $v['guid'] ); ?>"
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
														data-course="<?php echo $esc_attr( $primary_course_text ); ?>"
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
													<?php if ( ! $can_preview ) : ?>
														<span class="cas-bd-no-preview">Preview unavailable</span>
													<?php endif; ?>
												</div>
											</div>
										</td>

										<td class="cas-bd-cell-course">
											<?php if ( $in_use ) : ?>
												<div class="cas-bd-course-line">
													<span class="cas-bd-course-name"><?php echo $esc_html( $primary_course_text ); ?></span>
													<?php if ( '' !== $v['course_status_short'] ) : ?>
														<span class="cas-bd-status-note">&middot; <?php echo $esc_html( $v['course_status_short'] ); ?></span>
													<?php endif; ?>
												</div>
												<?php if ( '' !== $role_label ) : ?>
													<span class="cas-bd-role-badge cas-bd-role-badge--<?php echo $esc_attr( $role_type ); ?>"><?php echo $esc_html( $role_label ); ?></span>
												<?php endif; ?>
											<?php else : ?>
												<span class="cas-bd-not-linked">Not linked</span>
											<?php endif; ?>
										</td>

										<td class="cas-bd-cell-lesson">
											<?php if ( 'lesson' === $role_type && '' !== $v['lesson_title'] ) : ?>
												<span class="cas-bd-lesson-title"><?php echo $esc_html( $v['lesson_title'] ); ?></span>
												<?php if ( '' !== $v['lesson_status_short'] ) : ?>
													<span class="cas-bd-status-note">&middot; <?php echo $esc_html( $v['lesson_status_short'] ); ?></span>
												<?php endif; ?>
												<?php if ( ! empty( $v['extra_slots_count'] ) ) : ?>
													<span class="cas-bd-status-note">(+<?php echo $esc_html( (int) $v['extra_slots_count'] ); ?> more)</span>
												<?php endif; ?>
											<?php else : ?>
												<span class="cas-bd-dash">&mdash;</span>
											<?php endif; ?>
										</td>

										<td class="cas-bd-cell-tz">
											<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">UK</span> <?php echo $esc_html( $v['uploaded_uk'] ); ?></div>
											<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">HK</span> <?php echo $esc_html( $v['uploaded_hk'] ); ?></div>
										</td>

										<td class="cas-bd-cell-purge">
											<?php if ( ! $in_use && ! empty( $v['estimated_purge_at'] ) ) : ?>
												<div class="cas-bd-purge-rel"><?php echo $esc_html( $v['estimated_purge_relative'] ); ?></div>
												<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">UK</span> <?php echo $esc_html( $v['estimated_purge_uk'] ); ?></div>
												<div class="cas-bd-tz-line"><span class="cas-bd-tz-tag">HK</span> <?php echo $esc_html( $v['estimated_purge_hk'] ); ?></div>
											<?php elseif ( $in_trash ) : ?>
												<span class="cas-bd-trash-protected" title="Protected while in WordPress Trash until emptied">In Trash (protected)</span>
											<?php else : ?>
												<span class="cas-bd-dash" title="Protected while linked on the site">&mdash;</span>
											<?php endif; ?>
										</td>

										<td data-cas-col="status" class="cas-bd-cell-status">
											<span class="cas-bd-status cas-bd-status--<?php echo $esc_attr( $v['status_key'] ); ?>">
												<span class="cas-bd-status-dot" aria-hidden="true"></span><?php echo $esc_html( $v['status_label'] ); ?>
											</span>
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

										<td class="cas-bd-cell-action">
											<?php if ( 'assign' === $v['action_state'] ) : ?>
												<button type="button" class="cas-bd-action-btn" data-cas-assoc-trigger data-guid="<?php echo $esc_attr( $v['guid'] ); ?>">Assign</button>
											<?php elseif ( 'change' === $v['action_state'] ) : ?>
												<button type="button" class="cas-bd-action-btn" data-cas-assoc-trigger data-guid="<?php echo $esc_attr( $v['guid'] ); ?>">Change</button>
											<?php elseif ( 'managed_externally' === $v['action_state'] ) : ?>
												<span class="cas-bd-action-muted">Managed on page</span>
											<?php elseif ( 'trashed' === $v['action_state'] ) : ?>
												<span class="cas-bd-action-muted">In Trash</span>
											<?php elseif ( 'active_job' === $v['action_state'] ) : ?>
												<span class="cas-bd-action-muted">Upload active</span>
											<?php else : ?>
												<span class="cas-bd-action-muted">Not ready</span>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
				<p class="cas-bd-empty-filter" id="cas-bd-empty-filter" hidden>No videos match the current filter and search.</p>
			</div>

			<script type="application/json" id="cas-bd-bootstrap"><?php echo $bootstrap_json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></script>

			<div class="cas-bd-modal" id="cas-bd-spotlight" role="dialog" aria-modal="true" aria-labelledby="cas-bd-spotlight-title" hidden>
				<div class="cas-bd-modal-backdrop" data-cas-modal-close></div>
				<div class="cas-bd-modal-dialog">
					<div class="cas-bd-modal-head">
						<div class="cas-bd-modal-title-wrap">
							<span class="cas-bd-readonly-pill cas-bd-readonly-pill--dark">Signed Preview</span>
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
						<div data-meta-purge-row hidden><dt>Est. Purge (UK &amp; HK)</dt><dd data-meta="purge">—</dd></div>
					</dl>
				</div>
			</div>

			<div class="cas-bd-modal cas-bd-assoc-modal" id="cas-bd-assoc-modal" role="dialog" aria-modal="true" aria-labelledby="cas-bd-assoc-title" hidden>
				<div class="cas-bd-modal-backdrop" data-cas-assoc-close></div>
				<div class="cas-bd-assoc-dialog">
					<div class="cas-bd-assoc-head cas-leather">
						<div class="cas-bd-assoc-head-text">
							<span class="cas-bd-assoc-kicker">Video Association</span>
							<h2 id="cas-bd-assoc-title">Change association</h2>
						</div>
						<button type="button" class="cas-bd-assoc-close" data-cas-assoc-close aria-label="Close association dialog">&times;</button>
					</div>

					<div class="cas-bd-assoc-body">
						<div class="cas-bd-assoc-summary" id="cas-bd-assoc-summary">
							<div class="cas-bd-assoc-video-title" id="cas-bd-assoc-video-title"></div>
							<div class="cas-bd-assoc-video-meta" id="cas-bd-assoc-video-meta"></div>
						</div>

						<fieldset class="cas-bd-assoc-modes">
							<legend class="cas-bd-assoc-legend">Where should this video be used?</legend>
							<label class="cas-bd-mode-option" data-cas-mode-wrap="lesson">
								<input type="radio" name="cas_bd_assoc_mode" value="lesson" id="cas-bd-mode-lesson" />
								<span class="cas-bd-mode-content">
									<strong>Lesson video</strong>
									<span>Attach to a single course lesson (updates course total duration).</span>
								</span>
							</label>
							<label class="cas-bd-mode-option" data-cas-mode-wrap="highlights">
								<input type="radio" name="cas_bd_assoc_mode" value="highlights" id="cas-bd-mode-highlights" />
								<span class="cas-bd-mode-content">
									<strong>Course Highlights</strong>
									<span>Public preview video shown on the course page before enrollment.</span>
								</span>
							</label>
							<label class="cas-bd-mode-option cas-bd-mode-option--unlink" data-cas-mode-wrap="disassociate" id="cas-bd-mode-disassociate-wrap" hidden>
								<input type="radio" name="cas_bd_assoc_mode" value="disassociate" id="cas-bd-mode-disassociate" />
								<span class="cas-bd-mode-content">
									<strong>Not linked (Disassociate)</strong>
									<span>Remove from its current course or lesson and start the 7-day auto-purge timer.</span>
								</span>
							</label>
						</fieldset>

						<div class="cas-bd-assoc-panel" id="cas-bd-panel-lesson">
							<div class="cas-bd-field">
								<label for="cas-bd-select-course">Course</label>
								<select id="cas-bd-select-course" class="cas-bd-select"></select>
							</div>
							<div class="cas-bd-field">
								<label for="cas-bd-select-lesson">Lesson</label>
								<select id="cas-bd-select-lesson" class="cas-bd-select"></select>
							</div>
						</div>

						<div class="cas-bd-assoc-panel" id="cas-bd-panel-highlights" hidden>
							<div class="cas-bd-field">
								<label for="cas-bd-select-highlights-course">Course</label>
								<select id="cas-bd-select-highlights-course" class="cas-bd-select"></select>
							</div>
							<label class="cas-bd-consent-box" for="cas-bd-public-consent">
								<input type="checkbox" id="cas-bd-public-consent" />
								<span>I confirm this video is approved for public Course Highlights playback (anyone visiting the course page can watch it without enrolling).</span>
							</label>
						</div>

						<div class="cas-bd-assoc-panel" id="cas-bd-panel-disassociate" hidden>
							<div class="cas-bd-unlink-note">
								Unlinking removes this video from its current course or lesson slot. It will not be deleted immediately — it becomes unassociated and will be automatically purged from Bunny Stream after <strong>7 days</strong> unless reassigned.
							</div>
						</div>

						<div class="cas-bd-assoc-warning" id="cas-bd-assoc-warning" role="status" aria-live="polite" hidden></div>

						<div class="cas-bd-assoc-error" id="cas-bd-assoc-error" role="alert" hidden>
							<p class="cas-bd-assoc-error-text" id="cas-bd-assoc-error-text"></p>
							<div class="cas-bd-assoc-error-actions" id="cas-bd-assoc-error-actions" hidden>
								<button type="button" class="button cas-bd-assoc-retry-btn" id="cas-bd-assoc-refresh-btn" hidden>Refresh list</button>
								<button type="button" class="button button-primary cas-bd-assoc-reload-btn" id="cas-bd-assoc-reload-btn" hidden>Reload page</button>
							</div>
						</div>
					</div>

					<div class="cas-bd-assoc-foot">
						<button type="button" class="button" data-cas-assoc-close id="cas-bd-assoc-cancel">Cancel</button>
						<button type="button" class="button button-primary" id="cas-bd-assoc-save" disabled>Save association</button>
					</div>
				</div>
			</div>

			<div class="cas-bd-modal cas-bd-upload-modal" id="cas-bd-upload-modal" role="dialog" aria-modal="true" aria-labelledby="cas-bd-upload-title" hidden>
				<div class="cas-bd-modal-backdrop" data-cas-upload-close></div>
				<div class="cas-bd-assoc-dialog cas-bd-upload-dialog">
					<div class="cas-bd-assoc-head cas-leather">
						<div class="cas-bd-assoc-head-text">
							<span class="cas-bd-assoc-kicker">Direct Upload</span>
							<h2 id="cas-bd-upload-title">Upload video</h2>
						</div>
						<button type="button" class="cas-bd-assoc-close cas-bd-upload-close" data-cas-upload-close aria-label="Close upload dialog">&times;</button>
					</div>

					<div class="cas-bd-assoc-body">
						<input type="file" id="cas-bd-upload-file" accept="video/*" hidden />
						<div class="cas-bd-dropzone" id="cas-bd-upload-dropzone" tabindex="0" role="button" aria-label="Choose or drop a video file to upload">
							<div class="cas-bd-dropzone-empty" id="cas-bd-upload-dropzone-empty">
								<span class="cas-bd-dropzone-icon" aria-hidden="true">&#8682;</span>
								<strong class="cas-bd-dropzone-heading">Drop a video file here, or click to browse</strong>
								<span class="cas-bd-dropzone-hint">Uploads directly to Bunny Stream (MP4, MOV, WebM, MKV). Keep this tab open until Bunny confirms receipt.</span>
							</div>
							<div class="cas-bd-dropzone-selected" id="cas-bd-upload-dropzone-selected" hidden>
								<div class="cas-bd-dropzone-file-info">
									<strong class="cas-bd-dropzone-file-name" id="cas-bd-upload-file-name"></strong>
									<span class="cas-bd-dropzone-file-meta" id="cas-bd-upload-file-meta"></span>
								</div>
								<button type="button" class="button cas-bd-dropzone-change" id="cas-bd-upload-file-change">Change file</button>
							</div>
						</div>

						<div class="cas-bd-field">
							<label for="cas-bd-upload-title-input">Video title</label>
							<input type="text" id="cas-bd-upload-title-input" class="cas-bd-input" maxlength="200" placeholder="Enter a clear title for this video…" autocomplete="off" />
						</div>

						<fieldset class="cas-bd-assoc-modes">
							<legend class="cas-bd-assoc-legend">Destination after encoding</legend>
							<label class="cas-bd-mode-option is-selected" data-cas-upload-dest-wrap="library">
								<input type="radio" name="cas_bd_upload_dest" value="library" id="cas-bd-upload-dest-library" checked />
								<span class="cas-bd-mode-content">
									<strong>Upload to library (Assign later)</strong>
									<span>Starts unlinked in Bunny Stream. Unlinked videos stay available for 7 days before auto-purge.</span>
								</span>
							</label>
							<label class="cas-bd-mode-option" data-cas-upload-dest-wrap="lesson">
								<input type="radio" name="cas_bd_upload_dest" value="lesson" id="cas-bd-upload-dest-lesson" />
								<span class="cas-bd-mode-content">
									<strong>Attach to a Lesson</strong>
									<span>Automatically assigns to this lesson once Ready and updates total course duration.</span>
								</span>
							</label>
							<label class="cas-bd-mode-option" data-cas-upload-dest-wrap="highlights">
								<input type="radio" name="cas_bd_upload_dest" value="highlights" id="cas-bd-upload-dest-highlights" />
								<span class="cas-bd-mode-content">
									<strong>Attach as Course Highlights</strong>
									<span>Public preview video shown on the course page before enrollment once Ready.</span>
								</span>
							</label>
						</fieldset>

						<div class="cas-bd-assoc-panel" id="cas-bd-upload-panel-library">
							<div class="cas-bd-library-note">
								Your video will appear in the library once encoding finishes. You can assign it to any lesson or Course Highlights anytime within the <strong>7-day</strong> grace window.
							</div>
						</div>

						<div class="cas-bd-assoc-panel" id="cas-bd-upload-panel-lesson" hidden>
							<div class="cas-bd-field">
								<label for="cas-bd-upload-course">Course</label>
								<select id="cas-bd-upload-course" class="cas-bd-select"></select>
							</div>
							<div class="cas-bd-field">
								<label for="cas-bd-upload-lesson">Lesson</label>
								<select id="cas-bd-upload-lesson" class="cas-bd-select"></select>
							</div>
						</div>

						<div class="cas-bd-assoc-panel" id="cas-bd-upload-panel-highlights" hidden>
							<div class="cas-bd-field">
								<label for="cas-bd-upload-highlights-course">Course</label>
								<select id="cas-bd-upload-highlights-course" class="cas-bd-select"></select>
							</div>
							<label class="cas-bd-consent-box" for="cas-bd-upload-public-consent">
								<input type="checkbox" id="cas-bd-upload-public-consent" />
								<span>I confirm this video is approved for public Course Highlights playback (anyone visiting the course page can watch it without enrolling).</span>
							</label>
						</div>

						<div class="cas-bd-assoc-warning" id="cas-bd-upload-warning" role="status" aria-live="polite" hidden></div>

						<div class="cas-bd-assoc-error" id="cas-bd-upload-error" role="alert" hidden>
							<p class="cas-bd-assoc-error-text" id="cas-bd-upload-error-text"></p>
						</div>
					</div>

					<div class="cas-bd-assoc-foot">
						<button type="button" class="button" data-cas-upload-close id="cas-bd-upload-cancel">Cancel</button>
						<button type="button" class="button button-primary cas-bd-upload-submit-btn" id="cas-bd-upload-submit" disabled>Start Upload</button>
					</div>
				</div>
			</div>

			<aside class="cas-bd-drawer" id="cas-bd-activity-drawer" role="region" aria-label="Activity and uploads" aria-live="polite" hidden>
				<div class="cas-bd-drawer-head cas-leather">
					<div class="cas-bd-drawer-title-wrap">
						<span class="cas-bd-drawer-dot" id="cas-bd-drawer-dot" aria-hidden="true"></span>
						<span class="cas-bd-drawer-summary" id="cas-bd-drawer-summary">Activity</span>
					</div>
					<div class="cas-bd-drawer-controls">
						<button type="button" class="cas-bd-drawer-clear" id="cas-bd-drawer-clear" hidden>Clear completed</button>
						<button type="button" class="cas-bd-drawer-icon-btn" id="cas-bd-drawer-toggle" aria-expanded="true" aria-label="Minimize activity drawer" title="Minimize">&minus;</button>
						<button type="button" class="cas-bd-drawer-icon-btn" id="cas-bd-drawer-close" aria-label="Close activity drawer" title="Close">&times;</button>
					</div>
				</div>
				<div class="cas-bd-drawer-body" id="cas-bd-drawer-body">
					<div class="cas-bd-drawer-list" id="cas-bd-drawer-list" role="list"></div>
				</div>
			</aside>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
