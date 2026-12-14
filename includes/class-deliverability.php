<?php
/**
 * DNS checks for the From domain: SPF, DMARC and (with a selector) DKIM.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Deliverability {

	/**
	 * Run checks.
	 *
	 * @param string $from_email From address to check.
	 * @return array
	 */
	public static function check( $from_email ) {
		$from_email = $from_email ? $from_email : Mailer::default_from_email();
		$domain     = strtolower( (string) substr( strrchr( $from_email, '@' ), 1 ) );
		$site_host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$out        = array(
			'from'   => $from_email,
			'domain' => $domain,
			'checks' => array(),
		);
		if ( ! $domain ) {
			$out['checks'][] = self::row( 'from', 'bad', __( 'From address', 'criz-forms' ), __( 'Set a valid From address.', 'criz-forms' ) );
			return $out;
		}

		if ( preg_match( '/(gmail|yahoo|outlook|hotmail|icloud|aol)\./', $domain ) ) {
			$out['checks'][] = self::row( 'from', 'bad', __( 'From address', 'criz-forms' ), __( 'Free mailbox domains (Gmail, Outlook…) can\'t be sent from your server. Use an address on your own domain and put the visitor in Reply-To.', 'criz-forms' ) );
		} elseif ( $site_host && false === strpos( $site_host, $domain ) && false === strpos( $domain, preg_replace( '/^www\./', '', $site_host ) ) ) {
			$out['checks'][] = self::row( 'from', 'warn', __( 'From address', 'criz-forms' ), __( 'The From domain differs from your site domain. Make sure it is authorized to send from this server.', 'criz-forms' ) );
		} else {
			$out['checks'][] = self::row( 'from', 'good', __( 'From address', 'criz-forms' ), $from_email );
		}

		if ( ! function_exists( 'dns_get_record' ) ) {
			$out['checks'][] = self::row( 'dns', 'unknown', __( 'DNS', 'criz-forms' ), __( 'This server can\'t look up DNS records, so SPF/DMARC could not be checked.', 'criz-forms' ) );
			return $out;
		}

		$spf = self::txt( $domain, 'v=spf1' );
		if ( ! $spf ) {
			$out['checks'][] = self::row( 'spf', 'bad', 'SPF', __( 'No SPF record. Receiving servers may reject or junk your form emails.', 'criz-forms' ) );
		} elseif ( false !== strpos( $spf, '+all' ) ) {
			$out['checks'][] = self::row( 'spf', 'warn', 'SPF', __( 'SPF uses +all, which lets anyone send as your domain.', 'criz-forms' ), $spf );
		} else {
			$out['checks'][] = self::row( 'spf', 'good', 'SPF', __( 'SPF record found.', 'criz-forms' ), $spf );
		}

		$dmarc = self::txt( '_dmarc.' . $domain, 'v=dmarc1' );
		$out['checks'][] = $dmarc
			? self::row( 'dmarc', 'good', 'DMARC', __( 'DMARC record found.', 'criz-forms' ), $dmarc )
			: self::row( 'dmarc', 'warn', 'DMARC', __( 'No DMARC record. Gmail and Yahoo require one for bulk senders and it improves inbox placement.', 'criz-forms' ) );

		$selector = sanitize_key( (string) Settings::get( 'mail.dkim_selector', '' ) );
		if ( $selector ) {
			$dkim            = self::txt( $selector . '._domainkey.' . $domain, 'v=dkim1' ) ?: self::txt( $selector . '._domainkey.' . $domain, 'k=rsa' ); // phpcs:ignore Universal.Operators.DisallowShortTernary
			$out['checks'][] = $dkim
				? self::row( 'dkim', 'good', 'DKIM', __( 'DKIM key found for selector.', 'criz-forms' ), $selector )
				: self::row( 'dkim', 'bad', 'DKIM', __( 'No DKIM key found for that selector.', 'criz-forms' ), $selector );
		} else {
			$out['checks'][] = self::row( 'dkim', 'unknown', 'DKIM', __( 'Add your DKIM selector (from your email provider) to check it.', 'criz-forms' ) );
		}

		$mailer          = Settings::get( 'mail.mailer', 'default' );
		$out['checks'][] = 'smtp' === $mailer
			? self::row( 'mailer', 'good', __( 'Sending method', 'criz-forms' ), __( 'SMTP is configured.', 'criz-forms' ) )
			: self::row( 'mailer', 'warn', __( 'Sending method', 'criz-forms' ), __( 'Using the server\'s PHP mail. Connect SMTP (or an SMTP plugin) for reliable delivery.', 'criz-forms' ) );

		return $out;
	}

	/**
	 * First TXT record on a host starting with a prefix.
	 *
	 * @param string $host   Host.
	 * @param string $prefix Lowercase prefix.
	 * @return string
	 */
	private static function txt( $host, $prefix ) {
		$records = @dns_get_record( $host, DNS_TXT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( (array) $records as $r ) {
			$txt = isset( $r['txt'] ) ? $r['txt'] : ( isset( $r['entries'] ) ? implode( '', $r['entries'] ) : '' );
			if ( 0 === strpos( strtolower( trim( $txt ) ), $prefix ) ) {
				return $txt;
			}
		}
		return '';
	}

	/**
	 * Result row.
	 *
	 * @param string $id      ID.
	 * @param string $status  good | warn | bad | unknown.
	 * @param string $label   Label.
	 * @param string $message Message.
	 * @param string $detail  Detail.
	 * @return array
	 */
	private static function row( $id, $status, $label, $message, $detail = '' ) {
		return compact( 'id', 'status', 'label', 'message', 'detail' );
	}
}
