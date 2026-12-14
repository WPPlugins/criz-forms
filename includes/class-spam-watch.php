<?php
/**
 * "Leads going to Spam" alarm.
 *
 * Spam protection can misfire in a way that looks like silence: a page cache serves an old copy
 * of the form, a script-optimization plugin delays Criz Forms' scripts, or a firewall blocks its
 * page-token request. Real people then fail only the *technical* checks (no page token, no
 * proof-of-work, no CAPTCHA response) and land in Spam, and nobody is emailed.
 *
 * This watches for exactly that pattern: spam entries whose only reasons are technical ones (no
 * honeypot, no blocklist, no spammy content). When several arrive within a day, or they make up
 * a large share of submissions, Criz Forms emails the site owner once a day and shows a banner in
 * the inbox until someone reviews or dismisses it.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

/**
 * Watches Spam for real-looking leads.
 */
final class SpamWatch {

	const OPTION = 'crizforms_spam_alarm';

	/** Reasons that only mean "the browser didn't complete a check", not "this is spam". */
	const TECHNICAL = array( 'no_token', 'stale_token', 'too_fast', 'pow', 'provider_missing', 'provider_fallback' );

	/** Raise the alarm at this many suspect entries in 24 hours… */
	const MIN_COUNT = 3;

	/** …or at 2+ when they're at least this share of all submissions in 24 hours. */
	const MIN_SHARE = 0.3;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'crizforms_entry_saved', array( __CLASS__, 'on_saved' ), 20, 4 );
	}

	/**
	 * Whether a spam entry was flagged only by technical checks.
	 *
	 * @param mixed $reasons Spam reasons (array, or JSON from the database).
	 * @return bool
	 */
	public static function is_suspect( $reasons ) {
		$reasons = is_string( $reasons ) ? json_decode( $reasons, true ) : $reasons;
		if ( ! is_array( $reasons ) || ! $reasons ) {
			return false;
		}
		foreach ( $reasons as $r ) {
			if ( ! is_array( $r ) || ! isset( $r['code'] ) || ! in_array( $r['code'], self::TECHNICAL, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * After each saved entry: re-check the last 24 hours when a suspect spam entry arrives.
	 *
	 * @param int   $entry_id Entry.
	 * @param array $form     Form.
	 * @param array $values   Values.
	 * @param array $spam     Spam result.
	 */
	public static function on_saved( $entry_id, $form, $values, $spam ) {
		if ( ! $entry_id || empty( $spam['spam'] ) || ! Settings::get( 'spam.alarm', true ) || ! self::is_suspect( isset( $spam['reasons'] ) ? $spam['reasons'] : array() ) ) {
			return;
		}
		self::evaluate();
	}

	/**
	 * Count the last 24 hours and raise the alarm if the pattern is there.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return array|null Alarm state, or null.
	 */
	public static function evaluate( $now = null ) {
		global $wpdb;
		$now   = null === $now ? time() : (int) $now;
		$table = Installer::tables()['entries'];
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, status, spam_reasons FROM %i WHERE created_at >= %s ORDER BY id DESC LIMIT 1000", $table, gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total   = 0;
		$suspect = array();
		foreach ( (array) $rows as $row ) {
			$total++;
			if ( 'spam' === $row['status'] && self::is_suspect( $row['spam_reasons'] ) ) {
				$suspect[] = (int) $row['id'];
			}
		}
		$n = count( $suspect );
		if ( $n < 2 || ( $n < self::MIN_COUNT && $n / max( 1, $total ) < self::MIN_SHARE ) ) {
			return null;
		}

		$state = self::stored();
		// Dismissed: only come back for suspects that arrived after the dismissal.
		if ( $state['dismissed'] && max( $suspect ) <= $state['dismissed_at_id'] ) {
			return null;
		}
		$state = array_merge(
			$state,
			array(
				'count'     => $n,
				'total'     => $total,
				'ids'       => array_slice( $suspect, 0, 20 ),
				'raised_at' => $now,
				'dismissed' => false,
			)
		);
		if ( $now - (int) $state['emailed_at'] >= DAY_IN_SECONDS ) {
			self::email( $n, $total );
			$state['emailed_at'] = $now;
		}
		update_option( self::OPTION, $state, false );
		return self::state( $now );
	}

	/**
	 * Stored state with defaults.
	 *
	 * @return array
	 */
	private static function stored() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array_merge(
			array(
				'count'           => 0,
				'total'           => 0,
				'ids'             => array(),
				'raised_at'       => 0,
				'emailed_at'      => 0,
				'dismissed'       => false,
				'dismissed_at_id' => 0,
			),
			$s
		);
	}

	/**
	 * What the inbox banner shows, or null when there's nothing to show. A raised alarm stays
	 * visible for 7 days unless someone dismisses it.
	 *
	 * @param int|null $now Unix time (tests).
	 * @return array{count:int,total:int,raisedAt:string}|null
	 */
	public static function state( $now = null ) {
		$now = null === $now ? time() : (int) $now;
		$s   = self::stored();
		if ( $s['dismissed'] || ! $s['raised_at'] || $now - (int) $s['raised_at'] > 7 * DAY_IN_SECONDS || ! Settings::get( 'spam.alarm', true ) ) {
			return null;
		}
		return array(
			'count'    => (int) $s['count'],
			'total'    => (int) $s['total'],
			'raisedAt' => gmdate( 'c', (int) $s['raised_at'] ),
		);
	}

	/**
	 * Hide the banner until new suspect entries arrive.
	 *
	 * @return array
	 */
	public static function dismiss() {
		global $wpdb;
		$s                    = self::stored();
		$s['dismissed']       = true;
		$s['dismissed_at_id'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', Installer::tables()['entries'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( self::OPTION, $s, false );
		return array( 'dismissed' => true );
	}

	/**
	 * Email the site owner.
	 *
	 * @param int $n     Suspect entries in 24 hours.
	 * @param int $total All entries in 24 hours.
	 */
	private static function email( $n, $total ) {
		$to = Settings::get( 'mail.alert_email', '' );
		$to = $to ? $to : get_option( 'admin_email' );
		if ( ! $to ) {
			return;
		}
		$link  = admin_url( 'admin.php?page=crizforms&view=spam' );
		$inner = '<p style="font-size:14px;color:#1d2327">' . esc_html(
			sprintf(
				/* translators: 1: number of entries, 2: number of all entries */
				_n( 'In the last 24 hours, %1$d of %2$d submissions went to Spam only because a technical check didn\'t complete. Real visitors may be affected.', 'In the last 24 hours, %1$d of %2$d submissions went to Spam only because a technical check didn\'t complete. Real visitors may be affected.', $n, 'criz-forms' ),
				$n,
				$total
			)
		) . '</p>'
			. '<p style="font-size:14px;color:#1d2327">' . esc_html__( 'Common causes: a page cache serving an old copy of the form, a plugin that delays or combines scripts, or a firewall blocking the form\'s requests.', 'criz-forms' ) . '</p>'
			. '<p style="font-size:14px;color:#1d2327">' . esc_html__( 'Open Spam and check them. Marking an entry "Not spam" sends its notifications. Nothing has been deleted.', 'criz-forms' ) . '</p>';
		wp_mail(
			$to,
			/* translators: 1: plugin name, 2: number of entries */
			sprintf( _n( '%1$s: %2$d lead may have gone to Spam by mistake', '%1$s: %2$d leads may have gone to Spam by mistake', $n, 'criz-forms' ), Brand::name(), $n ),
			Mailer::template( __( 'Leads may be going to Spam', 'criz-forms' ), $inner, $link ),
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
	}
}
