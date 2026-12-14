<?php
/**
 * Activation, tables, capabilities and cron.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Installer {

	const CAP_MANAGE  = 'crizforms_manage';
	const CAP_ENTRIES = 'crizforms_view_entries';
	const CAP_EDIT    = 'crizforms_edit_entries';

	/**
	 * Table names.
	 *
	 * @return array{entries:string,notes:string,mail:string}
	 */
	public static function tables() {
		global $wpdb;
		return array(
			'entries' => $wpdb->prefix . 'crizforms_entries',
			'notes'   => $wpdb->prefix . 'crizforms_notes',
			'mail'    => $wpdb->prefix . 'crizforms_mail_log',
		);
	}

	/**
	 * Activation hook.
	 */
	public static function activate() {
		$was = get_option( 'crizforms_db_version' );
		self::install();
		self::flag_cf7_migration( $was );
		Forms::register_post_type();
		if ( ! get_posts( array( 'post_type' => Forms::POST_TYPE, 'posts_per_page' => 1, 'post_status' => 'any', 'fields' => 'ids' ) ) ) {
			Forms::create( __( 'Contact us', 'criz-forms' ), Forms::starter_config() );
		}
	}

	/**
	 * Deactivation hook: stop cron, keep all data. From WP-CLI, which no confirm can stop, a switched
	 * site gets a warning saying what this does to its pages.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'crizforms_daily' );
		wp_clear_scheduled_hook( 'crizforms_retry_mail' );
		wp_clear_scheduled_hook( 'crizforms_cf7_migrate' );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) && Switcher::takeover()['on'] ) {
			\WP_CLI::warning( Switcher::leaving_text() );
		}
	}

	/**
	 * Run install again when the stored DB version is behind.
	 */
	public static function maybe_upgrade() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		$was = get_option( 'crizforms_db_version' );
		if ( CRIZFORMS_DB_VERSION !== $was ) {
			self::install();
			self::flag_cf7_migration( $was );
		}
		self::schedule();
	}

	/**
	 * Before database version 4 (Criz Forms 0.9), a site switched from Contact Form 7 had its
	 * shortcodes answered by Criz Forms; now they're swapped on the pages. Coming from 1–3 with the
	 * switch on (by update or by activation), flag the one-time swap and run it from cron soon
	 * (Switcher::maybe_migrate(), which also handles a site that went back to Contact Form 7).
	 *
	 * @param mixed $was The stored database version before this install.
	 */
	private static function flag_cf7_migration( $was ) {
		if ( ! $was || (int) $was >= 4 ) {
			return;
		}
		$switch = get_option( 'crizforms_cf7_takeover', array() );
		if ( ! is_array( $switch ) || empty( $switch['on'] ) ) {
			return;
		}
		update_option( 'crizforms_cf7_migrate', 1, false );
		if ( ! wp_next_scheduled( 'crizforms_cf7_migrate' ) ) {
			wp_schedule_single_event( time() + 30, 'crizforms_cf7_migrate' );
		}
	}

	/**
	 * Create or update tables, caps and the private upload folder.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$t       = self::tables();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$t['entries']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  form_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'new',
  starred tinyint(1) NOT NULL DEFAULT 0,
  email varchar(190) NOT NULL DEFAULT '',
  fields longtext NULL,
  files longtext NULL,
  channel varchar(40) NOT NULL DEFAULT '',
  first_source varchar(190) NOT NULL DEFAULT '',
  first_medium varchar(190) NOT NULL DEFAULT '',
  first_campaign varchar(190) NOT NULL DEFAULT '',
  last_source varchar(190) NOT NULL DEFAULT '',
  last_medium varchar(190) NOT NULL DEFAULT '',
  last_campaign varchar(190) NOT NULL DEFAULT '',
  click_id_type varchar(20) NOT NULL DEFAULT '',
  landing_page text NULL,
  referrer text NULL,
  conversion_page text NULL,
  attribution longtext NULL,
  confirmation varchar(64) NOT NULL DEFAULT '',
  spam_score smallint(5) NOT NULL DEFAULT 0,
  spam_reasons text NULL,
  verification varchar(40) NOT NULL DEFAULT '',
  consent text NULL,
  ip varchar(64) NOT NULL DEFAULT '',
  user_agent varchar(255) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY form_status (form_id,status,created_at),
  KEY status_created (status,created_at),
  KEY email (email),
  KEY channel (channel),
  KEY last_source (last_source)
) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$t['notes']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  entry_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  note text NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY entry_id (entry_id)
) $charset;"
		);

		dbDelta(
			"CREATE TABLE {$t['mail']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
  form_id bigint(20) unsigned NOT NULL DEFAULT 0,
  notification_id varchar(64) NOT NULL DEFAULT '',
  recipient text NULL,
  subject text NULL,
  status varchar(20) NOT NULL DEFAULT 'queued',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  error text NULL,
  payload longtext NULL,
  created_at datetime NOT NULL,
  last_attempt_at datetime NULL,
  PRIMARY KEY  (id),
  KEY entry_id (entry_id),
  KEY status_attempt (status,last_attempt_at)
) $charset;"
		);

		foreach ( array( 'administrator' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				$role->add_cap( self::CAP_MANAGE );
				$role->add_cap( self::CAP_ENTRIES );
				$role->add_cap( self::CAP_EDIT );
			}
		}

		Uploads::ensure_private_dir();
		update_option( 'crizforms_db_version', CRIZFORMS_DB_VERSION, false );
	}

	/**
	 * Custom cron interval for the mail retry queue.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules['crizforms_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Every 15 minutes (Criz Forms)',
		);
		return $schedules;
	}

	/**
	 * Make sure our cron events exist.
	 */
	private static function schedule() {
		if ( ! wp_next_scheduled( 'crizforms_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'crizforms_daily' );
		}
		if ( ! wp_next_scheduled( 'crizforms_retry_mail' ) ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'crizforms_15min', 'crizforms_retry_mail' );
		}
	}
}
