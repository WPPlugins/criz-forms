<?php
/**
 * Privacy: IP handling, consent records, retention, WordPress export/erase tools.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'crizforms_daily', array( __CLASS__, 'apply_retention' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/**
	 * Visitor IP. Only REMOTE_ADDR is trusted; behind a proxy, filter 'crizforms_client_ip'.
	 *
	 * @return string
	 */
	public static function client_ip() {
		return self::detect_ip()['ip'];
	}

	/**
	 * Cloudflare's published ranges (cloudflare.com/ips, last changed Sep 2023).
	 * Extend with the `crizforms_trusted_proxies` filter if your host adds its own proxy.
	 */
	const CLOUDFLARE = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
		'190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	/**
	 * Work out the visitor's real IP without trusting headers anyone could fake.
	 *
	 * Proxy headers are only believed when the connection itself comes from a
	 * trusted hop: Cloudflare (verified against its published ranges) or a
	 * private-network proxy/load balancer run by the host. Otherwise a visitor
	 * could send a fake X-Forwarded-For and dodge rate limits or frame someone.
	 * Behind Cloudflare without this, every visitor would share Cloudflare's IP.
	 *
	 * @param array|null $server $_SERVER (for tests).
	 * @return array{ip:string,remote:string,via:string}
	 */
	public static function detect_ip( $server = null ) {
		$server = null === $server ? $_SERVER : $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$remote = isset( $server['REMOTE_ADDR'] ) ? trim( (string) $server['REMOTE_ADDR'] ) : '';
		$remote = filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
		$ip     = $remote;
		$via    = 'direct';

		if ( $remote && 'remote_addr' !== Settings::get( 'advanced.ip_source', 'auto' ) ) {
			$proxies = (array) apply_filters( 'crizforms_trusted_proxies', self::CLOUDFLARE );
			$cf      = isset( $server['HTTP_CF_CONNECTING_IP'] ) ? trim( (string) $server['HTTP_CF_CONNECTING_IP'] ) : '';
			$cf      = filter_var( $cf, FILTER_VALIDATE_IP ) ? $cf : '';
			$hops    = array( $remote );
			if ( ! empty( $server['HTTP_X_FORWARDED_FOR'] ) ) {
				$hops = array_merge( $hops, array_reverse( array_map( 'trim', explode( ',', (string) $server['HTTP_X_FORWARDED_FOR'] ) ) ) );
			}
			// Walk back from the connection; stop at the first hop we don't control.
			foreach ( array_slice( $hops, 0, 10 ) as $i => $hop ) {
				if ( ! filter_var( $hop, FILTER_VALIDATE_IP ) ) {
					break;
				}
				$is_cf = self::ip_in_ranges( $hop, $proxies );
				if ( $is_cf && $cf ) {
					$ip  = $cf;
					$via = 'cloudflare';
					break;
				}
				if ( ! $is_cf && ! self::is_private( $hop ) ) {
					$ip  = $hop;
					$via = 0 === $i ? 'direct' : 'proxy';
					break;
				}
				if ( 0 === $i && ! isset( $hops[1] ) ) {
					break; // A trusted hop that told us nothing: keep REMOTE_ADDR.
				}
			}
		}

		$filtered = (string) apply_filters( 'crizforms_client_ip', $ip, $remote );
		return array(
			'ip'     => filter_var( $filtered, FILTER_VALIDATE_IP ) ? $filtered : '',
			'remote' => $remote,
			'via'    => $via,
		);
	}

	/**
	 * Private, loopback or reserved address (a proxy inside the host's network).
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	public static function is_private( $ip ) {
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Whether an IPv4/IPv6 address is inside any CIDR range.
	 *
	 * @param string   $ip     IP.
	 * @param string[] $ranges CIDR ranges.
	 * @return bool
	 */
	public static function ip_in_ranges( $ip, array $ranges ) {
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bin ) {
			return false;
		}
		foreach ( $ranges as $range ) {
			$parts = explode( '/', (string) $range, 2 );
			$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $net || strlen( $net ) !== strlen( $bin ) ) {
				continue;
			}
			$bits  = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
			$bytes = intdiv( $bits, 8 );
			if ( substr( $bin, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
				continue;
			}
			$rem = $bits % 8;
			if ( 0 === $rem ) {
				return true;
			}
			$mask = chr( ( 0xFF << ( 8 - $rem ) ) & 0xFF );
			if ( ( $bin[ $bytes ] & $mask ) === ( $net[ $bytes ] & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * IP as it should be stored, per the privacy setting.
	 *
	 * @param string $ip IP.
	 * @return string
	 */
	public static function ip_for_storage( $ip ) {
		switch ( Settings::get( 'privacy.ip', 'anonymize' ) ) {
			case 'full':
				return $ip;
			case 'none':
				return '';
			default:
				return $ip ? wp_privacy_anonymize_ip( $ip ) : '';
		}
	}

	/**
	 * Proof of consent: the exact wording shown, a hash of it, and when.
	 *
	 * @param array $config Form config.
	 * @param array $values Values.
	 * @return array
	 */
	public static function consent_records( array $config, array $values ) {
		$out = array();
		foreach ( $config['fields'] as $field ) {
			if ( 'consent' !== $field['type'] || ! array_key_exists( $field['name'], $values ) ) {
				continue;
			}
			$text  = wp_strip_all_tags( $field['consent_text'] );
			$out[] = array(
				'field' => $field['name'],
				'given' => '1' === (string) $values[ $field['name'] ],
				'text'  => $text,
				'hash'  => hash( 'sha256', $text ),
				'at'    => gmdate( 'c' ),
			);
		}
		return $out;
	}

	/**
	 * Daily cron: delete entries past their retention period.
	 */
	public static function apply_retention() {
		$global = (int) Settings::get( 'privacy.retention_days', 0 );
		foreach ( Forms::all() as $summary ) {
			$form = Forms::get( $summary['id'] );
			if ( ! $form ) {
				continue;
			}
			$days = null !== $form['config']['settings']['retention_days'] ? (int) $form['config']['settings']['retention_days'] : $global;
			if ( $days > 0 ) {
				foreach ( Entries::ids_older_than( $days, $form['id'] ) as $id ) {
					Entries::delete( $id );
				}
			}
		}
		if ( $global > 0 ) {
			global $wpdb;
			$table = Installer::tables()['entries'];
			$known  = array_map( 'intval', wp_list_pluck( Forms::all(), 'id' ) );
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - $global * DAY_IN_SECONDS );
			$ids    = $known
				? $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE created_at < %s AND form_id NOT IN (' . implode( ',', array_fill( 0, count( $known ), '%d' ) ) . ') LIMIT 500', array_merge( array( $table, $cutoff ), $known ) ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				: $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE created_at < %s LIMIT 500', $table, $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $ids as $id ) {
				Entries::delete( (int) $id ); // Entries whose form was deleted.
			}
		}
		$spam_days = (int) Settings::get( 'spam.spam_retention_days', 30 );
		if ( $spam_days > 0 ) {
			foreach ( Entries::ids_older_than( $spam_days, 0, 'spam' ) as $id ) {
				Entries::delete( $id );
			}
		}
	}

	/**
	 * Register exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['crizforms'] = array(
			/* translators: %s: plugin name */
			'exporter_friendly_name' => sprintf( __( '%s entries', 'criz-forms' ), Brand::name() ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['crizforms'] = array(
			/* translators: %s: plugin name */
			'eraser_friendly_name' => sprintf( __( '%s entries', 'criz-forms' ), Brand::name() ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export personal data for an email address.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		$items = array();
		foreach ( Entries::ids_by_email( $email ) as $id ) {
			$entry = Entries::get( $id );
			if ( ! $entry ) {
				continue;
			}
			$data = array(
				array(
					'name'  => __( 'Form', 'criz-forms' ),
					'value' => $entry['form_title'],
				),
				array(
					'name'  => __( 'Submitted', 'criz-forms' ),
					'value' => $entry['created_at'],
				),
			);
			foreach ( $entry['fields'] as $f ) {
				$data[] = array(
					'name'  => $f['label'],
					'value' => $f['value'],
				);
			}
			// Tracking data is personal data too: include it in the export.
			$a     = is_array( $entry['attribution'] ) ? $entry['attribution'] : array();
			$extra = array(
				__( 'Source / medium', 'criz-forms' ) => trim( $entry['source'] . ' / ' . $entry['medium'], ' /' ),
				__( 'First touch', 'criz-forms' )     => trim( $entry['first_source'] . ' / ' . $entry['first_medium'], ' /' ),
				__( 'Landing page', 'criz-forms' )    => $entry['landing_page'],
				__( 'Referrer', 'criz-forms' )        => $entry['referrer'],
				__( 'IP address', 'criz-forms' )      => $entry['ip'],
				__( 'Browser', 'criz-forms' )         => $entry['user_agent'],
			);
			if ( ! empty( $a['journey'] ) ) {
				$extra[ __( 'Pages viewed', 'criz-forms' ) ] = implode(
					"\n",
					array_map(
						function ( $p ) {
							return gmdate( 'Y-m-d H:i', (int) $p['ts'] ) . ' UTC  ' . $p['u'] . ( $p['t'] ? '  (' . $p['t'] . ')' : '' );
						},
						$a['journey']
					)
				);
			}
			foreach ( (array) $entry['consent'] as $c ) {
				$extra[ __( 'Consent', 'criz-forms' ) ] = ( ! empty( $c['given'] ) ? __( 'Given', 'criz-forms' ) : __( 'Not given', 'criz-forms' ) ) . ': ' . $c['text'] . ' (' . $c['at'] . ')';
			}
			foreach ( $extra as $name => $value ) {
				if ( '' !== (string) $value ) {
					$data[] = array(
						'name'  => $name,
						'value' => $value,
					);
				}
			}
			$items[] = array(
				'group_id'    => 'crizforms',
				'group_label' => __( 'Form submissions', 'criz-forms' ),
				'item_id'     => 'crizforms-entry-' . $id,
				'data'        => $data,
			);
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Erase personal data for an email address.
	 *
	 * @param string $email Email.
	 * @param int    $page  Page.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		$removed = 0;
		foreach ( Entries::ids_by_email( $email ) as $id ) {
			if ( Entries::delete( $id ) ) {
				$removed++;
			}
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Suggested privacy policy text.
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			Brand::name(),
			wp_kses_post(
				'<p>' . __( 'When you submit a form on this site, we store what you entered, the time, and an anonymized IP address so we can respond and prevent abuse. To understand which pages and campaigns bring visitors to us, we may also record the web page you arrived from, the page you first landed on, and campaign tags in the link you followed. Uploaded files are stored privately. Submissions are kept for the period stated in this policy and can be exported or erased on request.', 'criz-forms' ) . '</p>'
				. '<p>' . __( 'If you tap a phone number, text or WhatsApp link on this site, we count the tap, the number tapped, the page and the kind of visit you came from (for example a search engine or an ad, and its campaign name) in monthly totals that don\'t identify you. To avoid counting the same tap twice, a scrambled form of your IP address is kept for up to an hour.', 'criz-forms' ) . '</p>'
			)
		);
	}
}
