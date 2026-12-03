<?php
/** Course duration comes from the saved films in the ordered Tutor topic/lesson tree. */
defined( 'ABSPATH' ) || exit;

const CAS_DURATION_SHARED_COURSES = true;

function cas_saved_lesson_seconds( $lesson_id ) {
	$video  = get_post_meta( $lesson_id, '_video', true );
	$source = $video['source'] ?? '';
	if ( ! is_string( $source ) || '' === $source || '-1' === $source ) { return 0; }
	$reference = $video[ 'source_' . $source ] ?? '';
	if ( ! $reference && ( 'html5' !== $source || empty( $video['source_video_id'] ) ) ) {
		return 0;
	}
	$runtime = $video['runtime'] ?? array();
	$seconds = 0;
	foreach ( array( 'hours' => 3600, 'minutes' => 60, 'seconds' => 1 ) as $unit => $factor ) {
		$value = $runtime[ $unit ] ?? 0;
		if ( is_numeric( $value ) && $value > 0 ) {
			$seconds += (int) $value * $factor;
		}
	}
	return is_int( $seconds ) ? $seconds : 0;
}

function cas_course_video_times( $course_id, $statuses = 'publish' ) {
	if ( ! $course_id || 'courses' !== get_post_type( $course_id ) ) {
		return array( 'topics' => array(), 'seconds' => 0 );
	}
	$query = array(
		'post_status' => $statuses,
		'numberposts' => -1,
		'orderby'     => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
	);
	$topics = array();
	foreach ( get_posts( $query + array( 'post_type' => 'topics', 'post_parent' => $course_id ) ) as $topic ) {
		$topics[ $topic->ID ] = array(
			'id'      => $topic->ID,
			'title'   => $topic->post_title,
			'status'  => $topic->post_status,
			'lessons' => array(),
			'seconds' => 0,
		);
	}
	$total = 0;
	if ( $topics ) {
		foreach ( get_posts( $query + array( 'post_type' => 'lesson', 'post_parent__in' => array_keys( $topics ) ) ) as $lesson ) {
			$seconds = cas_saved_lesson_seconds( $lesson->ID );
			$topics[ $lesson->post_parent ]['lessons'][] = array(
				'id'      => $lesson->ID,
				'title'   => $lesson->post_title,
				'status'  => $lesson->post_status,
				'seconds' => $seconds,
			);
			$topics[ $lesson->post_parent ]['seconds'] += $seconds;
			$total += $seconds;
		}
	}
	return array( 'topics' => array_values( $topics ), 'seconds' => $total );
}

function cas_course_total_seconds( $course_id ) {
	return cas_course_video_times( $course_id )['seconds'];
}

/** Match Tutor's compact displays: whole hours/minutes, or seconds alone for a short film. */
function cas_compact_video_duration( $seconds ) {
	$seconds = (int) $seconds;
	if ( $seconds < 60 ) { return $seconds > 0 ? $seconds . 's' : ''; }
	$hours = intdiv( $seconds, 3600 );
	$minutes = intdiv( $seconds % 3600, 60 );
	return trim( ( $hours ? $hours . 'h ' : '' ) . ( $minutes ? $minutes . 'm' : '' ) );
}

/** WP unwraps the first list element for a single keyed read. Bulk export uses serialized meta rows. */
function cas_course_duration_meta( $value, $id, $key, $single ) {
	if ( ( '_course_duration' !== $key && '' !== $key ) || 'courses' !== get_post_type( $id ) ) { return $value; }
	$seconds = cas_course_total_seconds( $id );
	$duration = array( 'hours' => intdiv( $seconds, 3600 ), 'minutes' => intdiv( $seconds % 3600, 60 ), 'seconds' => $seconds % 60 );
	if ( '_course_duration' === $key ) { return array( $duration ); }

	if ( null === $value ) {
		$meta = wp_cache_get( $id, 'post_meta' );
		if ( false === $meta ) {
			$cache = update_meta_cache( 'post', array( $id ) );
			$meta = $cache[ $id ] ?? array();
		}
	} else {
		$meta = $single && is_array( $value ) ? ( $value[0] ?? null ) : $value;
		if ( ! is_array( $meta ) ) { return $value; }
	}
	$meta['_course_duration'] = array( maybe_serialize( $duration ) );
	return $single ? array( $meta ) : $meta;
}
add_filter( 'get_post_metadata', 'cas_course_duration_meta', 20, 4 );

// Native course, classic and REST saves can all submit the retired field. Keep old rows inert.
function cas_ignore_course_duration_write( $check, $id, $key ) {
	return '_course_duration' === $key && 'courses' === get_post_type( $id ) ? true : $check;
}
add_filter( 'update_post_metadata', 'cas_ignore_course_duration_write', 10, 3 );
add_filter( 'add_post_metadata', 'cas_ignore_course_duration_write', 10, 3 );

add_filter( 'tutor_localize_data', static function ( $data ) {
	if ( current_user_can( 'manage_cas_content' ) ) {
		foreach ( array( 'admin', 'instructor' ) as $role ) {
			$data['visibility_control']['course_builder'][ 'additional_total_course_duration_' . $role ] = 'off';
		}
	}
	return $data;
}, 1101 );

function cas_can_view_builder_duration( $id ) {
	return $id && 'courses' === get_post_type( $id ) && 'trash' !== get_post_status( $id )
		&& current_user_can( 'manage_cas_content' ) && current_user_can( 'edit_post', $id )
		&& ( ! cas_content_is_user( get_current_user_id() ) || cas_builder_owns_course( $id, true ) );
}

add_action( 'tutor_course_builder_footer', static function () {
	$id = absint( $_GET['course_id'] ?? 0 );
	if ( ! cas_can_view_builder_duration( $id ) ) { return; }
	$file = '/js/cas-course-duration.js';
	wp_enqueue_script( 'cas-course-duration', get_stylesheet_directory_uri() . $file, array( 'tutor-course-builder' ), filemtime( get_stylesheet_directory() . $file ), true );
	wp_localize_script( 'cas-course-duration', 'casCourseDuration', array(
		'url'   => add_query_arg( 'action', 'cas_course_video_times', admin_url( 'admin-ajax.php' ) ),
		'id'    => $id,
		'nonce' => wp_create_nonce( 'cas_course_video_times_' . $id ),
	) );
} );

function cas_duration_row_title( $row ) {
	if ( 'publish' === $row['status'] ) { return $row['title']; }
	$status = get_post_status_object( $row['status'] );
	return $row['title'] . ' (' . $status->label . ')';
}

function cas_duration_clock( $seconds ) {
	return sprintf( '%d:%02d:%02d', intdiv( $seconds, 3600 ), intdiv( $seconds % 3600, 60 ), $seconds % 60 );
}

add_action( 'wp_ajax_cas_course_video_times', static function () {
	$id = absint( $_POST['course_id'] ?? 0 );
	check_ajax_referer( 'cas_course_video_times_' . $id, 'nonce' );
	if ( ! cas_can_view_builder_duration( $id ) ) { wp_send_json_error( null, 403 ); }
	$times = cas_course_video_times( $id, array( 'publish', 'draft', 'pending', 'private', 'future' ) );
	ob_start();
	?>
	<table>
		<caption>Lesson video durations<span>Includes saved drafts. Public totals include only published lessons in published topics.</span></caption>
		<thead><tr><th scope="col">Lesson</th><th scope="col">Video duration</th></tr></thead>
		<?php foreach ( $times['topics'] as $topic ) : ?>
			<tbody>
				<tr class="cas-duration-topic"><th scope="rowgroup" colspan="2"><?php echo esc_html( cas_duration_row_title( $topic ) ); ?></th></tr>
				<?php foreach ( $topic['lessons'] as $lesson ) : ?>
					<tr><th scope="row"><?php echo esc_html( cas_duration_row_title( $lesson ) ); ?></th>
						<td><?php echo $lesson['seconds'] ? esc_html( cas_duration_clock( $lesson['seconds'] ) ) : 'Unavailable'; ?></td></tr>
				<?php endforeach; ?>
				<tr class="cas-duration-subtotal"><th scope="row">Topic subtotal</th><td><?php echo esc_html( cas_duration_clock( $topic['seconds'] ) ); ?></td></tr>
			</tbody>
		<?php endforeach; ?>
		<?php if ( ! $times['topics'] ) : ?><tbody><tr><td colspan="2">No saved lessons yet.</td></tr></tbody><?php endif; ?>
		<tfoot><tr><th scope="row">Grand total</th><td><?php echo esc_html( cas_duration_clock( $times['seconds'] ) ); ?></td></tr></tfoot>
	</table>
	<?php
	wp_send_json_success( ob_get_clean() );
} );
