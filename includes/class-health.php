<?php
/**
 * Form health: notice when a form that normally gets leads goes quiet.
 *
 * A form can break without any error reaching WordPress: the page was unpublished, a cache
 * serves an old copy, a theme or plugin update broke its scripts, an ad campaign stopped. The
 * only sign is silence. Once an hour this compares each published form's silence with its own
 * last four weeks:
 *
 * - it has a real rhythm (8+ leads over at least a week, on 4+ different days), and
 * - it has been silent for at least a day, and
 * - at its usual rate it would have had 5+ leads by now (the odds of that happening by chance
 *   are under 1%), and
 * - the silence is 1.5× longer than its usual longest gap in those four weeks (the second-longest,
 *   so weekends don't count, and one earlier outage doesn't hide the next).
 *
 * The site owner is emailed once per quiet spell, and the inbox shows a banner until a lead
 * arrives or someone dismisses it. Imported entries don't count (they came from another plugin).
 * Failed notification emails already have their own alert and admin notice (Mailer).
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Form health monitor.
 */
final class Health {

	const OPTION = 'crizforms_health';

	const WINDOW_DAYS  = 28;
	const MIN_ENTRIES  = 8;
	const MIN_DAYS     = 4;
	const MIN_SPAN     = 7;
	const MIN_EXPECTED = 5;
	const GAP_FACTOR   = 1.5;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'crizforms_retry_mail', array( __CLASS__, 'maybe_check' ) );
		add_action( 'crizforms_entry_saved', array( __CLASS__, 'on_saved' ), 30, 4 );
	}

	/**
	 * Whether the monitor is on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) Settings::get( 'health.quiet_alert', true );
	}

	/**
	 * Stored state.
	 *
	 * @return array{checked_at:int, quiet:array, dismissed:array}
	 */
	private static function stored() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array_merge(
			array(
				'checked_at' => 0,
				'quiet'      => array(),
				'dismissed'  => array(),
			),
			$s
		);
	}

	/**
	 * The 15-minute tick: check at most once an hour.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return array|null Quiet forms found, or null when it didn't run.
	 */
	public static function maybe_check( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( ! self::enabled() || $now - (int) self::stored()['checked_at'] < HOUR_IN_SECONDS ) {
			return null;
		}
		return self::check( $now );
	}

	/**
	 * A real lead arrived: that form isn't quiet any more.
	 *
	 * @param int   $entry_id Entry.
	 * @param array $form     Form.
	 * @param array $values   Values.
	 * @param array $spam     Spam result.
	 */
	public static function on_saved( $entry_id, $form, $values, $spam ) {
		if ( ! $entry_id || ! empty( $spam['spam'] ) || ! is_array( $form ) || empty( $form['id'] ) ) {
			return;
		}
		$s = self::stored();
		if ( isset( $s['quiet'][ (int) $form['id'] ] ) ) {
			unset( $s['quiet'][ (int) $form['id'] ] );
			update_option( self::OPTION, $s, false );
		}
	}

	/**
	 * Check every published form, email about new quiet spells, and save the result.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return array Quiet forms (form ID => details).
	 */
	public static function check( $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$s     = self::stored();
		$quiet = array();
		$new   = array();
		$forms = get_posts(
			array(
				'post_type'      => Forms::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 500,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		foreach ( (array) $forms as $post ) {
			$q = self::quiet( (int) $post->ID, $now );
			if ( ! $q ) {
				continue;
			}
			$q['title'] = (string) $post->post_title;
			$old        = isset( $s['quiet'][ $post->ID ] ) ? $s['quiet'][ $post->ID ] : null;
			// The same spell (same last lead) keeps its "emailed" mark.
			$q['emailed']        = $old && (int) $old['last'] === (int) $q['last'] ? (int) $old['emailed'] : 0;
			$quiet[ $post->ID ] = $q;
			if ( ! $q['emailed'] ) {
				$new[] = $post->ID;
			}
		}
		if ( $new ) {
			self::email( array_intersect_key( $quiet, array_flip( $new ) ) );
			foreach ( $new as $id ) {
				$quiet[ $id ]['emailed'] = $now;
			}
		}
		// Dismissals only last for the spell they were made in.
		$dismissed = array();
		foreach ( $s['dismissed'] as $key ) {
			list( $fid, $last ) = array_map( 'intval', explode( ':', (string) $key ) + array( 0, 0 ) );
			if ( isset( $quiet[ $fid ] ) && (int) $quiet[ $fid ]['last'] === $last ) {
				$dismissed[] = $key;
			}
		}
		update_option(
			self::OPTION,
			array(
				'checked_at' => $now,
				'quiet'      => $quiet,
				'dismissed'  => $dismissed,
			),
			false
		);
		return $quiet;
	}

	/**
	 * Whether one form has gone quiet, measured against its own last four weeks.
	 *
	 * @param int $form_id Form.
	 * @param int $now     Unix time.
	 * @return array|null form, last, days, per_day, longest, spam.
	 */
	public static function quiet( $form_id, $now ) {
		global $wpdb;
		$table = Installer::tables()['entries'];
		$last  = $wpdb->get_var( $wpdb->prepare( 'SELECT created_at FROM %i WHERE form_id = %d AND status <> %s AND channel <> %s ORDER BY created_at DESC LIMIT 1', $table, (int) $form_id, 'spam', 'Imported' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $last ) {
			return null;
		}
		$last_ts = (int) strtotime( $last . ' UTC' );
		$silent  = ( $now - $last_ts ) / DAY_IN_SECONDS;
		if ( $silent < 1 ) {
			return null;
		}
		$from  = gmdate( 'Y-m-d H:i:s', $last_ts - self::WINDOW_DAYS * DAY_IN_SECONDS );
		$times = $wpdb->get_col( $wpdb->prepare( 'SELECT created_at FROM %i WHERE form_id = %d AND status <> %s AND channel <> %s AND created_at >= %s AND created_at <= %s ORDER BY created_at ASC LIMIT 5000', $table, (int) $form_id, 'spam', 'Imported', $from, $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ts    = array();
		$days  = array();
		foreach ( (array) $times as $t ) {
			$u                            = (int) strtotime( $t . ' UTC' );
			$ts[]                         = $u;
			$days[ gmdate( 'Y-m-d', $u ) ] = true;
		}
		sort( $ts );
		$n = count( $ts );
		if ( $n < self::MIN_ENTRIES || count( $days ) < self::MIN_DAYS ) {
			return null;
		}
		$span = ( $ts[ $n - 1 ] - $ts[0] ) / DAY_IN_SECONDS;
		if ( $span < self::MIN_SPAN ) {
			return null; // A burst of test entries isn't a rhythm.
		}
		// The second-longest gap: weekly patterns (weekends) repeat in four weeks, so they're still
		// in it, while one earlier outage doesn't make the next one take longer to notice.
		$gaps = array();
		for ( $i = 1; $i < $n; $i++ ) {
			$gaps[] = $ts[ $i ] - $ts[ $i - 1 ];
		}
		rsort( $gaps );
		$longest = ( isset( $gaps[1] ) ? $gaps[1] : $gaps[0] ) / DAY_IN_SECONDS;
		$rate    = ( $n - 1 ) / max( $span, 1 ); // n leads, first to last, are n - 1 gaps.
		if ( $rate * $silent < self::MIN_EXPECTED || $silent < self::GAP_FACTOR * $longest ) {
			return null;
		}
		$spam = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE form_id = %d AND status = 'spam' AND created_at > %s", $table, (int) $form_id, $last ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'form'    => (int) $form_id,
			'last'    => $last_ts,
			'days'    => (int) floor( $silent ),
			'per_day' => round( $rate, 2 ),
			'longest' => round( $longest, 1 ),
			'spam'    => $spam,
		);
	}

	/**
	 * "about 3 a day" / "about 4 a week".
	 *
	 * @param float $per_day Rate.
	 * @return string
	 */
	public static function usual( $per_day ) {
		if ( $per_day >= 1 ) {
			$n = (int) round( $per_day );
			/* translators: %d: number of leads */
			return sprintf( _n( 'about %d lead a day', 'about %d leads a day', $n, 'criz-forms' ), $n );
		}
		$n = max( 1, (int) round( $per_day * 7 ) );
		/* translators: %d: number of leads */
		return sprintf( _n( 'about %d lead a week', 'about %d leads a week', $n, 'criz-forms' ), $n );
	}

	/**
	 * What the inbox banner shows: quiet forms nobody dismissed.
	 *
	 * @return array[]|null
	 */
	public static function state() {
		if ( ! self::enabled() ) {
			return null;
		}
		$s   = self::stored();
		$out = array();
		foreach ( $s['quiet'] as $id => $q ) {
			if ( in_array( $id . ':' . (int) $q['last'], $s['dismissed'], true ) ) {
				continue;
			}
			$out[] = array(
				'form'    => (int) $id,
				'title'   => (string) $q['title'],
				'days'    => (int) $q['days'],
				'usual'   => self::usual( (float) $q['per_day'] ),
				'spam'    => (int) $q['spam'],
				'lastAt'  => gmdate( 'c', (int) $q['last'] ),
			);
		}
		return $out ? $out : null;
	}

	/**
	 * Days quiet for one form (the forms list shows it), or 0.
	 *
	 * @param int $form_id Form.
	 * @return int
	 */
	public static function quiet_days( $form_id ) {
		$s = self::stored();
		return self::enabled() && isset( $s['quiet'][ (int) $form_id ] ) ? max( 1, (int) $s['quiet'][ (int) $form_id ]['days'] ) : 0;
	}

	/**
	 * Hide the banner for the current quiet spells.
	 *
	 * @return array
	 */
	public static function dismiss() {
		$s = self::stored();
		foreach ( $s['quiet'] as $id => $q ) {
			$s['dismissed'][] = $id . ':' . (int) $q['last'];
		}
		$s['dismissed'] = array_values( array_unique( $s['dismissed'] ) );
		update_option( self::OPTION, $s, false );
		return array( 'dismissed' => true );
	}

	/**
	 * Email the site owner about newly quiet forms.
	 *
	 * @param array $quiet Form ID => details.
	 */
	private static function email( array $quiet ) {
		$to = Settings::get( 'mail.alert_email', '' );
		$to = $to ? $to : get_option( 'admin_email' );
		if ( ! $to || ! $quiet ) {
			return;
		}
		$p     = '<p style="font-size:14px;color:#1d2327;margin:0 0 12px">';
		$inner = '';
		foreach ( $quiet as $q ) {
			$line = sprintf(
				/* translators: 1: form name, 2: number of days, 3: e.g. "about 3 leads a day" */
				_n( '%1$s hasn\'t had a lead in %2$d day. It usually gets %3$s.', '%1$s hasn\'t had a lead in %2$d days. It usually gets %3$s.', (int) $q['days'], 'criz-forms' ),
				'“' . $q['title'] . '”',
				(int) $q['days'],
				self::usual( (float) $q['per_day'] )
			);
			if ( $q['spam'] ) {
				$line .= ' ' . sprintf(
					/* translators: %d: number of submissions */
					_n( '%d submission went to Spam in that time: check it isn\'t a real lead.', '%d submissions went to Spam in that time: check they aren\'t real leads.', (int) $q['spam'], 'criz-forms' ),
					(int) $q['spam']
				);
			}
			$inner .= $p . esc_html( $line ) . '</p>';
		}
		$inner .= $p . esc_html__( 'Worth checking: open the page and send a test entry, make sure the page is still published and the form shows, and think about what changed recently (a cache or optimization setting, a theme or plugin update, an ad campaign that ended).', 'criz-forms' ) . '</p>';
		$first  = reset( $quiet );
		wp_mail(
			$to,
			1 === count( $quiet )
				/* translators: 1: plugin name, 2: form name */
				? sprintf( __( '%1$s: “%2$s” has gone quiet', 'criz-forms' ), Brand::name(), $first['title'] )
				/* translators: 1: plugin name, 2: number of forms */
				: sprintf( __( '%1$s: %2$d forms have gone quiet', 'criz-forms' ), Brand::name(), count( $quiet ) ),
			Mailer::template( 1 === count( $quiet ) ? __( 'A form has gone quiet', 'criz-forms' ) : __( 'Some forms have gone quiet', 'criz-forms' ), $inner, admin_url( 'admin.php?page=crizforms&form=' . (int) $first['form'] ) ),
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
	}
}
