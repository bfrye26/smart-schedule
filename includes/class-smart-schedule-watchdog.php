<?php
/**
 * Missed-schedule watchdog.
 *
 * WordPress publishes a scheduled post when its single `publish_future_post`
 * cron event fires. That event can be lost (concurrent writes to the shared
 * `cron` option, plugins rewriting the cron array, object-cache races) or never
 * fire (page-load cron disabled without an external runner, full-page caching
 * that keeps PHP from running). The post then sits in "Missed schedule".
 *
 * The watchdog repairs both cases using core's own functions:
 * - overdue `future` posts are published with check_and_publish_future_post();
 * - upcoming `future` posts whose cron event is missing, or registered later
 *   than the post date, get a correct event again.
 *
 * It runs from its own recurring cron event and, because cron itself may be
 * what failed, from a throttled shutdown fallback. The fallback costs one
 * autoloaded option read per request until something is actually due.
 *
 * @package SmartSchedule
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Smart_Schedule_Watchdog {
    const HOOK      = 'smart_schedule_watchdog';
    const INTERVAL  = 'smart_schedule_five_minutes';
    const STATE     = 'smart_schedule_watchdog_state';
    const LOG       = 'smart_schedule_watchdog_log';
    const LOCK      = 'smart_schedule_watchdog_lock';
    const LOCK_TTL  = 120;
    /** Core cron gets this long to publish a post itself before the watchdog steps in. */
    const GRACE     = 60;
    /** Longest gap between fallback checks when nothing is due. */
    const HEARTBEAT = 900;
    const BATCH     = 25;
    const SCAN      = 200;
    const LOG_SIZE  = 20;

    public static function init() {
        add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
        add_action( self::HOOK, array( __CLASS__, 'cron_run' ) );
        if ( ! self::enabled() ) {
            return;
        }
        add_action( 'admin_init', array( __CLASS__, 'ensure_event' ) );
        add_action( 'shutdown', array( __CLASS__, 'fallback' ) );
        add_action( 'transition_post_status', array( __CLASS__, 'post_scheduled' ), 10, 3 );
    }

    public static function enabled() {
        $opts = Smart_Schedule::options();
        return ! empty( $opts['watchdog'] );
    }

    public static function schedules( $schedules ) {
        if ( ! isset( $schedules[ self::INTERVAL ] ) ) {
            $schedules[ self::INTERVAL ] = array(
                'interval' => 5 * MINUTE_IN_SECONDS,
                'display'  => __( 'Every five minutes (Smart Schedule)', 'smart-schedule' ),
            );
        }
        return $schedules;
    }

    public static function ensure_event() {
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK );
        }
    }

    public static function unschedule() {
        wp_clear_scheduled_hook( self::HOOK );
    }

    public static function cron_run() {
        if ( ! self::enabled() ) {
            // Disabled after the event was registered: remove it instead of running.
            self::unschedule();
            return;
        }
        self::run( 'cron' );
    }

    /**
     * Shutdown fallback for sites where cron is not running at all. Skips
     * cron requests (the event handles those) and installs.
     */
    public static function fallback() {
        if ( wp_doing_cron() || wp_installing() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            return;
        }
        $state = get_option( self::STATE );
        if ( is_array( $state ) && isset( $state['next'] ) && time() < (int) $state['next'] ) {
            return;
        }
        self::run( 'fallback' );
    }

    /**
     * A newly scheduled post may be due before the stored next check; pull the
     * check forward so the fallback does not wait for the heartbeat.
     */
    public static function post_scheduled( $new_status, $old_status, $post ) {
        if ( 'future' !== $new_status || ! $post instanceof WP_Post ) {
            return;
        }
        $due = strtotime( $post->post_date_gmt . ' GMT' );
        if ( ! $due ) {
            return;
        }
        $state = get_option( self::STATE );
        $next  = is_array( $state ) && isset( $state['next'] ) ? (int) $state['next'] : 0;
        if ( $next && $due + self::GRACE < $next ) {
            $state['next'] = $due + self::GRACE;
            update_option( self::STATE, $state, true );
        }
    }

    /** Post types whose scheduled posts the watchdog looks after: every registered type. */
    private static function post_types() {
        return array_values( array_diff( get_post_types(), array( 'attachment', 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles' ) ) );
    }

    private static function max_overdue() {
        /**
         * Automatic runs only publish posts missed by less than this many
         * seconds, so enabling the watchdog never surprises anyone by publishing
         * a long-forgotten post. Older ones are listed in diagnostics and
         * published by "Run check now". Return 0 for no limit.
         */
        return max( 0, (int) apply_filters( 'smart_schedule_watchdog_max_overdue', 2 * DAY_IN_SECONDS ) );
    }

    private static function in_types_sql( $types ) {
        return implode( ', ', array_fill( 0, count( $types ), '%s' ) );
    }

    /**
     * IDs of scheduled posts whose time has passed.
     *
     * @param int $before Unix time: only posts due at or before it.
     * @param int $after  Unix time: only posts due after it (0 = no lower bound).
     */
    private static function overdue_ids( $before, $after, $limit ) {
        global $wpdb;
        $types = self::post_types();
        if ( ! $types ) {
            return array();
        }
        $sql  = "SELECT ID FROM {$wpdb->posts} WHERE post_type IN (" . self::in_types_sql( $types ) . ") AND post_status = 'future' AND post_date_gmt <= %s AND post_date_gmt > %s ORDER BY post_date_gmt ASC LIMIT %d";
        $args = array_merge( $types, array( gmdate( 'Y-m-d H:i:s', $before ), gmdate( 'Y-m-d H:i:s', max( 86400, $after ) ), $limit ) );
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /** Upcoming scheduled posts, earliest first, as ID => due timestamp. */
    private static function upcoming( $limit ) {
        global $wpdb;
        $types = self::post_types();
        if ( ! $types ) {
            return array();
        }
        $sql  = "SELECT ID, post_date_gmt FROM {$wpdb->posts} WHERE post_type IN (" . self::in_types_sql( $types ) . ") AND post_status = 'future' AND post_date_gmt > %s ORDER BY post_date_gmt ASC LIMIT %d";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $types, array( gmdate( 'Y-m-d H:i:s' ), $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $out  = array();
        foreach ( (array) $rows as $row ) {
            $out[ (int) $row->ID ] = (int) strtotime( $row->post_date_gmt . ' GMT' );
        }
        return $out;
    }

    /**
     * Atomic cross-request lock in the options table. INSERT IGNORE succeeds
     * for exactly one request; a lock older than LOCK_TTL is taken over with a
     * conditional UPDATE so a crashed run cannot block the watchdog forever.
     * Two requests publishing the same post would fire publish hooks (social
     * sharing, notifications) twice, so this matters.
     */
    private static function lock() {
        global $wpdb;
        $now     = time();
        $expires = (string) ( $now + self::LOCK_TTL );
        if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK, $expires ) ) ) {
            return true;
        }
        return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $expires, self::LOCK, $now ) );
    }

    private static function unlock() {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
    }

    /**
     * Publish missed posts and repair missing cron events.
     *
     * @param string $source cron|fallback|manual. A manual run publishes every
     *                       overdue post immediately, ignoring the grace period
     *                       and the max-overdue limit.
     * @return array|false Summary, or false if another request holds the lock.
     */
    public static function run( $source = 'cron' ) {
        if ( ! self::lock() ) {
            return false;
        }
        $now      = time();
        $manual   = 'manual' === $source;
        $result   = array( 'time' => $now, 'source' => $source, 'published' => array(), 'rescheduled' => array(), 'failed' => array() );
        $max_age  = $manual ? 0 : self::max_overdue();
        try {
            $before = $manual ? $now : $now - self::GRACE;
            foreach ( self::overdue_ids( $before, $max_age ? $now - $max_age : 0, self::BATCH ) as $id ) {
                // Re-read from the database: another process may have published it.
                clean_post_cache( $id );
                $post = get_post( $id );
                if ( ! $post || 'future' !== $post->post_status ) {
                    continue;
                }
                check_and_publish_future_post( $post );
                clean_post_cache( $id );
                if ( 'publish' === get_post_status( $id ) ) {
                    // Its stale event would only no-op later; remove it now.
                    wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
                    $result['published'][] = $id;
                } else {
                    $result['failed'][] = $id;
                }
            }
            foreach ( self::upcoming( self::SCAN ) as $id => $due ) {
                // Core registers the event with an integer post ID; the args
                // must match exactly or wp_next_scheduled() will not find it.
                $event = wp_next_scheduled( 'publish_future_post', array( $id ) );
                if ( $event && $event <= $due + self::GRACE ) {
                    continue; // Present, and not late. Early events reschedule themselves in core.
                }
                wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
                if ( true === wp_schedule_single_event( $due, 'publish_future_post', array( $id ), true ) ) {
                    $result['rescheduled'][] = $id;
                } else {
                    $result['failed'][] = $id;
                }
            }
            $result['pruned'] = self::prune_empty_cron_slots();
            self::save_state( $now, $source, $max_age );
            if ( $result['published'] || $result['rescheduled'] || $result['failed'] ) {
                self::log( $result );
            }
            self::ensure_event();
        } finally {
            self::unlock();
        }
        /** Fires after each watchdog run with its summary. */
        do_action( 'smart_schedule_watchdog_ran', $result );
        return $result;
    }

    /**
     * Remove timestamp slots with no events from the cron array. Core never
     * leaves them, but code that writes the array directly can. wp-cron reads
     * the first slot to decide whether anything is due, so an old empty slot
     * makes every page load try to spawn cron. Re-reads the array right before
     * writing to keep the window for racing another writer as small as possible.
     *
     * @return int Slots removed.
     */
    private static function prune_empty_cron_slots() {
        if ( ! function_exists( '_get_cron_array' ) || ! function_exists( '_set_cron_array' ) ) {
            return 0;
        }
        $crons = _get_cron_array();
        $empty = 0;
        foreach ( $crons as $ts => $hooks ) {
            if ( empty( $hooks ) ) {
                unset( $crons[ $ts ] );
                $empty++;
            }
        }
        if ( $empty ) {
            _set_cron_array( $crons );
        }
        return $empty;
    }

    /**
     * Store when the fallback should next look: shortly after the earliest
     * scheduled post is due (core cron gets the grace period first), never
     * sooner than one minute and never later than the heartbeat.
     */
    private static function save_state( $now, $source, $max_age ) {
        global $wpdb;
        $types = self::post_types();
        $next  = $now + self::HEARTBEAT;
        if ( $types ) {
            $floor = gmdate( 'Y-m-d H:i:s', $max_age ? $now - $max_age : 86400 );
            $sql   = "SELECT MIN(post_date_gmt) FROM {$wpdb->posts} WHERE post_type IN (" . self::in_types_sql( $types ) . ") AND post_status = 'future' AND post_date_gmt > %s";
            $min   = $wpdb->get_var( $wpdb->prepare( $sql, array_merge( $types, array( $floor ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            if ( $min ) {
                $next = min( $next, (int) strtotime( $min . ' GMT' ) + self::GRACE );
            }
        }
        $next = max( $now + MINUTE_IN_SECONDS, $next );
        update_option( self::STATE, array( 'last' => $now, 'source' => $source, 'next' => $next ), true );
    }

    private static function log( $entry ) {
        $log = get_option( self::LOG, array() );
        $log = is_array( $log ) ? $log : array();
        array_unshift( $log, $entry );
        update_option( self::LOG, array_slice( $log, 0, self::LOG_SIZE ), false );
    }

    /** Snapshot for the settings page. Bounded queries only. */
    public static function report() {
        $now      = time();
        $max_age  = self::max_overdue();
        $overdue  = self::overdue_ids( $now - self::GRACE, 0, 100 );
        $stale    = $max_age ? self::overdue_ids( $now - $max_age, 0, 100 ) : array();
        $missing  = array();
        foreach ( self::upcoming( self::SCAN ) as $id => $due ) {
            $event = wp_next_scheduled( 'publish_future_post', array( $id ) );
            if ( ! $event || $event > $due + self::GRACE ) {
                $missing[] = $id;
            }
        }
        // The oldest event still waiting in the cron array tells whether
        // WP-Cron is running at all on this site.
        $oldest = 0;
        $crons  = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
        foreach ( (array) $crons as $ts => $hooks ) {
            if ( is_numeric( $ts ) && ! empty( $hooks ) ) {
                $oldest = (int) $ts;
                break; // The array is sorted by timestamp.
            }
        }
        $state = get_option( self::STATE );
        $log   = get_option( self::LOG, array() );
        return array(
            'enabled'     => self::enabled(),
            'overdue'     => $overdue,
            'stale'       => $stale,
            'missing'     => $missing,
            'cron_lag'    => $oldest && $oldest < $now ? $now - $oldest : 0,
            'next_event'  => wp_next_scheduled( self::HOOK ),
            'last_run'    => is_array( $state ) && ! empty( $state['last'] ) ? (int) $state['last'] : 0,
            'last_source' => is_array( $state ) && ! empty( $state['source'] ) ? (string) $state['source'] : '',
            'log'         => is_array( $log ) ? $log : array(),
            'max_overdue' => $max_age,
        );
    }
}
