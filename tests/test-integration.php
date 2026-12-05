<?php
/**
 * Live WordPress integration test. Runs real REST requests against this install.
 * CLI only: php tests/test-integration.php
 *
 * Creates temporary posts (title prefix "[Smart Schedule Test]"), asserts the
 * REST conversion + UTC-intent handoff + cron scheduling, then deletes them.
 * It does NOT wait for or trigger actual publication.
 */
if ( PHP_SAPI !== 'cli' ) {
	exit( 'CLI only.' );
}
$wp_load = dirname( __DIR__, 4 ) . '/wp-load.php';
if ( ! file_exists( $wp_load ) ) {
	fwrite( STDERR, "SKIP: wp-load.php not found at $wp_load\n" );
	exit( 0 );
}
// Provide the server variables wp-config.php reads for its URL defines.
// (Do not define WP_CLI: some bundled plugins then try to load WP-CLI classes.)
$_SERVER['HTTP_HOST']      = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'localhost';
$_SERVER['REQUEST_SCHEME'] = isset( $_SERVER['REQUEST_SCHEME'] ) ? $_SERVER['REQUEST_SCHEME'] : 'http';
$_SERVER['REQUEST_URI']    = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
require $wp_load;

if ( ! defined( 'SMART_SCHEDULE_VERSION' ) ) {
	fwrite( STDERR, "SKIP: Smart Schedule plugin is not active.\n" );
	exit( 0 );
}

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( ! $admins ) {
	fwrite( STDERR, "SKIP: no administrator user found.\n" );
	exit( 0 );
}
wp_set_current_user( (int) $admins[0] );

$passed = 0;
$created = array();
function check( $label, $truth ) {
	global $passed;
	if ( ! $truth ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	$passed++;
	echo "PASS: $label\n";
}
function rest( $method, $route, $params = array() ) {
	$req = new WP_REST_Request( $method, $route );
	foreach ( $params as $k => $v ) {
		$req->set_param( $k, $v );
	}
	return rest_do_request( $req );
}
function make_post( $status, $date = null ) {
	global $created;
	$params = array( 'title' => '[Smart Schedule Test] ' . $status . ' ' . wp_rand(), 'status' => $status, 'content' => 'Temporary integration-test post.' );
	if ( $date ) {
		$params['date'] = $date;
	}
	$res = rest( 'POST', '/wp/v2/posts', $params );
	if ( $res->get_status() !== 201 ) {
		fwrite( STDERR, "FAIL: could not create test post (HTTP " . $res->get_status() . ")\n" );
		exit( 1 );
	}
	$id = $res->get_data()['id'];
	$created[] = $id;
	return $id;
}

try {
	// 1. Conversion endpoint agrees with the engine for a cross-zone time.
	$preview = Smart_Schedule_Time::preview( '2027-06-15', '09:30', 'America/Los_Angeles' );
	$res = rest( 'POST', '/smart-schedule/v1/convert', array( 'date' => '2027-06-15', 'time' => '09:30', 'timezone' => 'America/Los_Angeles' ) );
	check( 'REST /convert returns 200', $res->get_status() === 200 );
	check( 'REST /convert matches engine UTC', $res->get_data()['utc'] === $preview['utc'] );

	// 2. Unauthenticated callers cannot convert.
	wp_set_current_user( 0 );
	$res = rest( 'POST', '/smart-schedule/v1/convert', array( 'date' => '2027-06-15', 'time' => '09:30', 'timezone' => 'UTC' ) );
	check( 'REST /convert rejects logged-out callers', in_array( $res->get_status(), array( 401, 403 ), true ) );
	wp_set_current_user( (int) $GLOBALS['admins'][0] );

	// 3. Schedule a draft through the real REST intent handoff.
	$draft = make_post( 'draft' );
	$future_utc = gmdate( 'Y-m-d\TH:i:s\Z', time() + 3600 );
	$site_local = ( new DateTimeImmutable( $future_utc ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i:s' );
	$res = rest( 'POST', '/wp/v2/posts/' . $draft, array( 'status' => 'future', 'date' => $site_local, 'smart_schedule_utc_intent' => $future_utc ) );
	check( 'Intent save returns 200', $res->get_status() === 200 );
	$post = get_post( $draft );
	check( 'post_status is future', $post->post_status === 'future' );
	check( 'post_date_gmt preserves exact UTC', $post->post_date_gmt === str_replace( array( 'T', 'Z' ), array( ' ', '' ), $future_utc ) );
	check( 'publish_future_post cron event scheduled', (bool) wp_next_scheduled( 'publish_future_post', array( $draft ) ) );

	// 4. Mismatched site-local date is rejected with 409.
	$res = rest( 'POST', '/wp/v2/posts/' . $draft, array( 'date' => '2027-01-01T00:00:00', 'smart_schedule_utc_intent' => $future_utc ) );
	check( 'Date mismatch rejected with 409', $res->get_status() === 409 );

	// 5. Published post cannot be moved to a future date (server-side guard).
	$published = make_post( 'publish' );
	$res = rest( 'POST', '/wp/v2/posts/' . $published, array( 'date' => $site_local, 'smart_schedule_utc_intent' => $future_utc ) );
	check( 'Published + future intent rejected', $res->get_status() === 400 && $res->get_data()['code'] === 'smart_schedule_published_future' );
	$res = rest( 'POST', '/wp/v2/posts/' . $published, array( 'status' => 'future', 'date' => $site_local, 'smart_schedule_utc_intent' => $future_utc ) );
	check( 'Published + future intent + status=future rejected', $res->get_status() === 400 && $res->get_data()['code'] === 'smart_schedule_published_future' );
	check( 'Published post stayed published', get_post( $published )->post_status === 'publish' );

	// 6. Published post CAN be backdated to another past date.
	$past_utc = gmdate( 'Y-m-d\TH:i:s\Z', time() - 86400 );
	$past_local = ( new DateTimeImmutable( $past_utc ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i:s' );
	$res = rest( 'POST', '/wp/v2/posts/' . $published, array( 'date' => $past_local, 'smart_schedule_utc_intent' => $past_utc ) );
	check( 'Published backdating accepted', $res->get_status() === 200 );
	check( 'Backdated post_date_gmt exact', get_post( $published )->post_date_gmt === str_replace( array( 'T', 'Z' ), array( ' ', '' ), $past_utc ) );

	// 6b. Drafts and scheduled posts can be backdated too.
	$old_utc   = gmdate( 'Y-m-d\TH:i:s\Z', time() - 30 * DAY_IN_SECONDS );
	$old_local = ( new DateTimeImmutable( $old_utc ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i:s' );
	$old_gmt   = str_replace( array( 'T', 'Z' ), array( ' ', '' ), $old_utc );
	$bd_draft  = make_post( 'draft' );
	$res = rest( 'POST', '/wp/v2/posts/' . $bd_draft, array( 'date' => $old_local, 'smart_schedule_utc_intent' => $old_utc ) );
	check( 'Draft backdating accepted', $res->get_status() === 200 );
	$post = get_post( $bd_draft );
	check( 'Backdated draft stays a draft with the exact date', 'draft' === $post->post_status && $post->post_date_gmt === $old_gmt );
	$res = rest( 'POST', '/wp/v2/posts/' . $bd_draft, array( 'status' => 'publish' ) );
	$post = get_post( $bd_draft );
	check( 'Publishing the backdated draft keeps its date', 200 === $res->get_status() && 'publish' === $post->post_status && $post->post_date_gmt === $old_gmt );
	$bd_sched = make_post( 'future', $site_local );
	$res = rest( 'POST', '/wp/v2/posts/' . $bd_sched, array( 'status' => 'future', 'date' => $old_local, 'smart_schedule_utc_intent' => $old_utc ) );
	$post = get_post( $bd_sched );
	check( 'Backdated scheduled post publishes now with the past date', 200 === $res->get_status() && 'publish' === $post->post_status && $post->post_date_gmt === $old_gmt );
	check( 'Backdated scheduled post has no leftover publish event', ! wp_next_scheduled( 'publish_future_post', array( $bd_sched ) ) );
	$bd_new = rest( 'POST', '/wp/v2/posts', array( 'title' => '[Smart Schedule Test] new backdate', 'status' => 'publish', 'date' => $old_local, 'smart_schedule_utc_intent' => $old_utc ) );
	if ( 201 === $bd_new->get_status() ) {
		$created[] = $bd_new->get_data()['id'];
	}
	check( 'New post published with a backdate', 201 === $bd_new->get_status() && get_post( $bd_new->get_data()['id'] )->post_date_gmt === $old_gmt );
	$near_utc   = gmdate( 'Y-m-d\TH:i:s\Z', time() + 60 );
	$near_local = ( new DateTimeImmutable( $near_utc ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i:s' );
	$res = rest( 'POST', '/wp/v2/posts/' . $draft, array( 'status' => 'future', 'date' => $near_local, 'smart_schedule_utc_intent' => $near_utc ) );
	check( 'Time inside the lead window rejected', 400 === $res->get_status() && 'smart_schedule_invalid_intent' === $res->get_data()['code'] );

	// 7. Out-of-range years are rejected through the intent path.
	$res = rest( 'POST', '/wp/v2/posts/' . $draft, array( 'date' => '9999-12-31T23:59:59', 'smart_schedule_utc_intent' => '9999-12-31T23:59:59Z' ) );
	check( 'Year 9999 intent rejected', $res->get_status() === 400 );

	// 8. DST fold: both occurrences of a repeated site-local hour persist exactly.
	$zone = wp_timezone();
	$transitions = $zone->getTransitions( time(), time() + 400 * DAY_IN_SECONDS );
	$fold_ts = null;
	if ( is_array( $transitions ) ) {
		foreach ( $transitions as $i => $tr ) {
			if ( $i > 0 && $tr['offset'] < $transitions[ $i - 1 ]['offset'] && ! $tr['isdst'] ) {
				$fold_ts = $tr['ts'];
				break;
			}
		}
	}
	if ( $fold_ts ) {
		$wall = ( new DateTimeImmutable( '@' . ( $fold_ts + 1800 ) ) )->setTimezone( $zone );
		$first = Smart_Schedule_Time::preview( $wall->format( 'Y-m-d' ), $wall->format( 'H:i' ), $zone->getName(), 'first' );
		$second = Smart_Schedule_Time::preview( $wall->format( 'Y-m-d' ), $wall->format( 'H:i' ), $zone->getName(), 'second' );
		if ( isset( $first['utc'], $second['utc'] ) && $first['utc'] !== $second['utc'] ) {
			$fold_post = make_post( 'draft' );
			foreach ( array( $first, $second ) as $occurrence ) {
				$local = ( new DateTimeImmutable( $occurrence['utc'] ) )->setTimezone( $zone )->format( 'Y-m-d\TH:i:s' );
				$res = rest( 'POST', '/wp/v2/posts/' . $fold_post, array( 'status' => 'future', 'date' => $local, 'smart_schedule_utc_intent' => $occurrence['utc'] ) );
				check( 'DST occurrence saves (' . $occurrence['choice'] . ')', $res->get_status() === 200 && get_post( $fold_post )->post_date_gmt === str_replace( array( 'T', 'Z' ), array( ' ', '' ), $occurrence['utc'] ) );
			}
		} else {
			echo "SKIP: site timezone has no upcoming DST fold to test.\n";
		}
	} else {
		echo "SKIP: site timezone has no upcoming DST fold to test.\n";
	}

	// 9. The Now control: the server clock feeds the picker, and the native null-date
	// reset stamps the save time on a published post and publishes a scheduled one.
	$before = time();
	$res    = rest( 'GET', '/smart-schedule/v1/format', array( 'now' => 1, 'timezone' => wp_timezone()->getName() ) );
	$now    = $res->get_data();
	$now_ts = isset( $now['utc'] ) ? strtotime( $now['utc'] . ' UTC' ) : 0;
	check( 'REST /format?now returns 200', $res->get_status() === 200 );
	check( '/format?now is minute-precise and not in the future', isset( $now['utc'] ) && 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:00Z$/D', $now['utc'] ) && false === $now['future'] );
	check( '/format?now follows the server clock', $now_ts >= $before - 60 && $now_ts <= time() );
	check( '/format?now website time matches the UTC instant', isset( $now['site']['iso_local'] ) && $now['site']['iso_local'] === ( new DateTimeImmutable( $now['utc'] ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i:s' ) );
	wp_set_current_user( 0 );
	$res = rest( 'GET', '/smart-schedule/v1/format', array( 'now' => 1, 'timezone' => 'UTC' ) );
	check( 'REST /format?now rejects logged-out callers', in_array( $res->get_status(), array( 401, 403 ), true ) );
	wp_set_current_user( (int) $GLOBALS['admins'][0] );

	// The editor's Now action sends WordPress a null date with any staged intent cleared.
	$year_ago_utc   = gmdate( 'Y-m-d\TH:i:s\Z', time() - 365 * DAY_IN_SECONDS );
	$year_ago_local = ( new DateTimeImmutable( $year_ago_utc ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i:s' );
	$reset          = make_post( 'publish' );
	$res = rest( 'POST', '/wp/v2/posts/' . $reset, array( 'date' => $year_ago_local, 'smart_schedule_utc_intent' => $year_ago_utc ) );
	check( 'Published post backdated one year', $res->get_status() === 200 && get_post( $reset )->post_date_gmt === str_replace( array( 'T', 'Z' ), array( ' ', '' ), $year_ago_utc ) );
	$res = rest( 'POST', '/wp/v2/posts/' . $reset, array( 'date' => null, 'smart_schedule_utc_intent' => '' ) );
	check( 'Now (null date) accepted on a published post', $res->get_status() === 200 );
	check( 'Now stamps the save time on a published post', abs( strtotime( get_post( $reset )->post_date_gmt . ' UTC' ) - time() ) <= 10 );
	check( 'Now keeps the post published', get_post( $reset )->post_status === 'publish' );
	$res = rest( 'POST', '/wp/v2/posts/' . $reset, array( 'date' => null, 'smart_schedule_utc_intent' => $year_ago_utc ) );
	check( 'Now with a stale UTC intent rejected with 409', $res->get_status() === 409 && $res->get_data()['code'] === 'smart_schedule_date_mismatch' );
	$scheduled = make_post( 'future', $site_local );
	$res = rest( 'POST', '/wp/v2/posts/' . $scheduled, array( 'date' => null, 'smart_schedule_utc_intent' => '' ) );
	check( 'Now publishes a scheduled post immediately', $res->get_status() === 200 && get_post( $scheduled )->post_status === 'publish' );
	$floating = make_post( 'draft' );
	$res = rest( 'POST', '/wp/v2/posts/' . $floating, array( 'date' => null, 'smart_schedule_utc_intent' => '' ) );
	check( 'Now returns a draft to Immediately (floating date)', $res->get_status() === 200 && get_post( $floating )->post_status === 'draft' && '0000-00-00 00:00:00' === get_post( $floating )->post_date_gmt );

	echo "All $passed live WordPress integration assertions passed.\n";
} finally {
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
	echo 'Cleaned up ' . count( $created ) . " test post(s).\n";
}