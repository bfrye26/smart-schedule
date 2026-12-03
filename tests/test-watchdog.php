<?php
/**
 * Live WordPress test of the missed-schedule watchdog. CLI only:
 *   php tests/test-watchdog.php
 *
 * Creates temporary posts titled "[Smart Schedule Watchdog Test]", simulates a
 * lost cron event, a missed schedule and a long-missed schedule, runs the
 * watchdog and checks the repairs, then deletes the posts in a finally block.
 */
if ( PHP_SAPI !== 'cli' ) {
	exit( 'CLI only.' );
}
$wp_load = dirname( __DIR__, 4 ) . '/wp-load.php';
if ( ! file_exists( $wp_load ) ) {
	fwrite( STDERR, "SKIP: wp-load.php not found at $wp_load\n" );
	exit( 0 );
}
$_SERVER['HTTP_HOST']      = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'localhost';
$_SERVER['REQUEST_SCHEME'] = isset( $_SERVER['REQUEST_SCHEME'] ) ? $_SERVER['REQUEST_SCHEME'] : 'http';
$_SERVER['REQUEST_URI']    = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
require $wp_load;

if ( ! class_exists( 'Smart_Schedule_Watchdog' ) ) {
	fwrite( STDERR, "SKIP: Smart Schedule 1.4+ is not active.\n" );
	exit( 0 );
}

$passed  = 0;
$created = array();
function check( $label, $truth ) {
	global $passed;
	if ( ! $truth ) {
		throw new RuntimeException( "FAIL: $label" );
	}
	$passed++;
	echo "PASS: $label\n";
}
function scheduled_post( $minutes_ahead ) {
	global $created;
	$id = wp_insert_post( array(
		'post_title'    => '[Smart Schedule Watchdog Test] ' . wp_rand(),
		'post_status'   => 'future',
		'post_type'     => 'post',
		'post_content'  => 'Temporary watchdog test post.',
		'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + $minutes_ahead * 60 ),
		'post_date'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() + $minutes_ahead * 60 ) ),
	), true );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'Could not create test post: ' . $id->get_error_message() );
	}
	$created[] = $id;
	return $id;
}
/** Move a scheduled post into the past directly, as if its time came and cron never fired. */
function make_overdue( $id, $minutes_ago ) {
	global $wpdb;
	$gmt = gmdate( 'Y-m-d H:i:s', time() - $minutes_ago * 60 );
	$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $gmt, 'post_date' => get_date_from_gmt( $gmt ) ), array( 'ID' => $id ) );
	wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
	clean_post_cache( $id );
}

try {
	// 1. Lost event on an upcoming post is restored at the post's exact time.
	$upcoming = scheduled_post( 90 );
	$due      = strtotime( get_post( $upcoming )->post_date_gmt . ' GMT' );
	check( 'core registered the publish event', (bool) wp_next_scheduled( 'publish_future_post', array( $upcoming ) ) );
	wp_clear_scheduled_hook( 'publish_future_post', array( $upcoming ) );
	check( 'event removed (simulated loss)', ! wp_next_scheduled( 'publish_future_post', array( $upcoming ) ) );
	$report = Smart_Schedule_Watchdog::report();
	check( 'diagnostics list the post as missing its event', in_array( $upcoming, $report['missing'], true ) );

	// 2. Event registered later than the post date is corrected.
	$late = scheduled_post( 120 );
	$late_due = strtotime( get_post( $late )->post_date_gmt . ' GMT' );
	wp_clear_scheduled_hook( 'publish_future_post', array( $late ) );
	wp_schedule_single_event( $late_due + 3 * HOUR_IN_SECONDS, 'publish_future_post', array( $late ) );

	// 3. Missed by five minutes: published by an automatic run.
	$missed = scheduled_post( 30 );
	make_overdue( $missed, 5 );

	// 4. Missed by three days: left for a person to decide (default 48 h limit).
	$stale = scheduled_post( 30 );
	make_overdue( $stale, 3 * 24 * 60 );

	$report = Smart_Schedule_Watchdog::report();
	check( 'diagnostics list the missed post', in_array( $missed, $report['overdue'], true ) );
	check( 'diagnostics flag the long-missed post as stale', in_array( $stale, $report['stale'], true ) );

	$result = Smart_Schedule_Watchdog::run( 'cron' );
	check( 'automatic run completed', is_array( $result ) );
	check( 'lost event restored', in_array( $upcoming, $result['rescheduled'], true ) && wp_next_scheduled( 'publish_future_post', array( $upcoming ) ) === $due );
	check( 'late event moved to the post time', in_array( $late, $result['rescheduled'], true ) && wp_next_scheduled( 'publish_future_post', array( $late ) ) === $late_due );
	clean_post_cache( $missed );
	check( 'missed post published', in_array( $missed, $result['published'], true ) && 'publish' === get_post_status( $missed ) );
	check( 'published post keeps its scheduled date', strtotime( get_post( $missed )->post_date_gmt . ' GMT' ) < time() - 4 * 60 );
	check( 'no stale event left for the published post', ! wp_next_scheduled( 'publish_future_post', array( $missed ) ) );
	clean_post_cache( $stale );
	check( 'long-missed post NOT auto-published', 'future' === get_post_status( $stale ) && ! in_array( $stale, $result['published'], true ) );
	check( 'upcoming posts untouched', 'future' === get_post_status( $upcoming ) && 'future' === get_post_status( $late ) );

	$state = get_option( Smart_Schedule_Watchdog::STATE );
	check( 'state records the run and a bounded next check', is_array( $state ) && $state['next'] >= time() + 50 && $state['next'] <= time() + Smart_Schedule_Watchdog::HEARTBEAT + 5 );
	$log = get_option( Smart_Schedule_Watchdog::LOG );
	check( 'repair logged', is_array( $log ) && in_array( $missed, $log[0]['published'], true ) );

	// 5. A second run is a no-op (idempotent).
	$again = Smart_Schedule_Watchdog::run( 'cron' );
	check( 'second run changes nothing', ! in_array( $upcoming, $again['rescheduled'], true ) && ! in_array( $late, $again['rescheduled'], true ) && ! $again['published'] );

	// 6. Only one run at a time.
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Smart_Schedule_Watchdog::LOCK, (string) ( time() + 60 ) ) );
	check( 'concurrent run refused while locked', false === Smart_Schedule_Watchdog::run( 'cron' ) );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", (string) ( time() - 5 ), Smart_Schedule_Watchdog::LOCK ) );
	check( 'expired lock taken over', is_array( Smart_Schedule_Watchdog::run( 'cron' ) ) );
	check( 'lock released after run', ! $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Smart_Schedule_Watchdog::LOCK ) ) );

	// 7. A manual run publishes the long-missed post too.
	$manual = Smart_Schedule_Watchdog::run( 'manual' );
	clean_post_cache( $stale );
	check( 'manual run publishes the long-missed post', in_array( $stale, $manual['published'], true ) && 'publish' === get_post_status( $stale ) );

	// 8. Scheduling a post that is due sooner pulls the fallback check forward.
	update_option( Smart_Schedule_Watchdog::STATE, array( 'last' => time(), 'source' => 'test', 'next' => time() + 900 ), true );
	$soon = scheduled_post( 3 );
	$state = get_option( Smart_Schedule_Watchdog::STATE );
	check( 'next check moved up to the new post time', $state['next'] <= strtotime( get_post( $soon )->post_date_gmt . ' GMT' ) + Smart_Schedule_Watchdog::GRACE );

	// 9. Empty cron slots (left by code writing the cron array directly) are pruned.
	$crons = _get_cron_array();
	$crons[ time() - 30 * DAY_IN_SECONDS ] = array();
	ksort( $crons );
	_set_cron_array( $crons );
	$pruned = Smart_Schedule_Watchdog::run( 'cron' );
	$slots  = _get_cron_array();
	check( 'empty cron slot pruned', $pruned['pruned'] >= 1 && ! in_array( array(), $slots, true ) );
	check( 'cron lag ignores empty slots', Smart_Schedule_Watchdog::report()['cron_lag'] < 30 * DAY_IN_SECONDS );

	check( 'recurring watchdog event registered', (bool) wp_next_scheduled( Smart_Schedule_Watchdog::HOOK ) );
	echo "All $passed watchdog assertions passed.\n";
	$exit = 0;
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . "\n" );
	$exit = 1;
} finally {
	foreach ( $created as $id ) {
		wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
		wp_delete_post( $id, true );
	}
	// Drop the test entries from the repair log.
	$log = get_option( Smart_Schedule_Watchdog::LOG, array() );
	$log = array_values( array_filter( (array) $log, function ( $entry ) use ( $created ) {
		return ! array_intersect( array_merge( $entry['published'], $entry['rescheduled'], $entry['failed'] ), $created );
	} ) );
	$log ? update_option( Smart_Schedule_Watchdog::LOG, $log, false ) : delete_option( Smart_Schedule_Watchdog::LOG );
	echo 'Cleaned up ' . count( $created ) . " test post(s).\n";
}
exit( $exit );
