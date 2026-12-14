<?php
/**
 * Layered spam defense.
 *
 * Every layer adds points with a human-readable reason. Entries at or above the
 * threshold go to the spam quarantine. Nothing is ever silently dropped.
 *
 * Layers: honeypot, time trap (signed token), proof-of-work, CAPTCHA provider
 * (Turnstile / reCAPTCHA v3 / hCaptcha) with automatic fallback, rate limit,
 * blocklist, disposable email, content rules, Akismet.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Spam {

	const HONEYPOT = 'cz_hp_url';

	/**
	 * Issue a signed time-trap token. Fetched by the browser after page load, so
	 * full-page caching never serves a stale token.
	 *
	 * @param int $form_id Form ID.
	 * @return string
	 */
	public static function issue_token( $form_id ) {
		$payload = (int) $form_id . '|' . time() . '|' . wp_generate_password( 8, false );
		return rtrim( strtr( base64_encode( $payload ), '+/', '-_' ), '=' ) . '.' . Crypto::sign( $payload ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Parse a token.
	 *
	 * @param string $token Token.
	 * @return array{form_id:int,issued:int}|null
	 */
	public static function parse_token( $token ) {
		$parts = explode( '.', (string) $token );
		if ( 2 !== count( $parts ) ) {
			return null;
		}
		$payload = base64_decode( strtr( $parts[0], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $payload || ! hash_equals( Crypto::sign( $payload ), $parts[1] ) ) {
			return null;
		}
		$bits = explode( '|', $payload );
		return array(
			'form_id' => (int) $bits[0],
			'issued'  => isset( $bits[1] ) ? (int) $bits[1] : 0,
		);
	}

	/**
	 * Which provider is actually usable (selected and has keys)?
	 *
	 * @param array $config Form config.
	 * @return string turnstile | recaptcha | hcaptcha | none
	 */
	public static function active_provider( array $config ) {
		$provider = Forms::provider( $config );
		if ( 'none' === $provider ) {
			return 'none';
		}
		$site   = Settings::get( 'spam.' . $provider . '_site_key', '' );
		$secret = Settings::get( 'spam.' . $provider . '_secret', '' );
		return ( $site && $secret ) ? $provider : 'none';
	}

	/**
	 * Run every layer.
	 *
	 * @param array $form   Form (id, title, config).
	 * @param array $values Sanitized values.
	 * @param array $meta   { token, pow, provider_token, provider_state, honeypot, ip, user_agent, referer },
	 *                      plus content_only (skip the checks that need Criz's own form in the browser:
	 *                      honeypot, time trap, proof-of-work, CAPTCHA) and verification (its label then).
	 * @return array{score:int,spam:bool,reasons:array,verification:string}
	 */
	public static function check( array $form, array $values, array $meta ) {
		$meta = array_merge(
			array(
				'token'          => '',
				'pow'            => '',
				'provider_token' => '',
				'provider_state' => '',
				'honeypot'       => '',
				'ip'             => '',
				'user_agent'     => '',
				'referer'        => '',
			),
			$meta
		);
		$reasons = array();
		$add     = function ( $code, $points, $label ) use ( &$reasons ) {
			$reasons[] = array(
				'code'   => $code,
				'points' => (int) $points,
				'label'  => $label,
			);
		};
		$config       = $form['config'];
		$verification = 'basic';
		$browser      = empty( $meta['content_only'] );
		// Fields set to "Encrypt in database": their answers never appear in a spam reason in plain text.
		$private = false;
		foreach ( (array) $config['fields'] as $f ) {
			if ( ! empty( $f['encrypt'] ) ) {
				$private = true;
				break;
			}
		}
		if ( ! $browser ) {
			// A submission that didn't come from Criz's form (Contact Form 7's, on a cached page): the
			// browser checks can't apply, so only the visitor-independent ones below decide.
			$verification = isset( $meta['verification'] ) ? sanitize_key( (string) $meta['verification'] ) : 'content';
		}

		if ( $browser ) {
			// 1. Honeypot: humans never see it.
			if ( '' !== trim( (string) $meta['honeypot'] ) ) {
				$add( 'honeypot', 100, __( 'Hidden honeypot field was filled in.', 'criz-forms' ) );
			}

			// 2. Time trap.
			$token = self::parse_token( $meta['token'] );
			if ( ! $token || (int) $token['form_id'] !== (int) $form['id'] ) {
				$add( 'no_token', 40, __( 'No valid page token (JavaScript disabled or a scripted submission).', 'criz-forms' ) );
			} else {
				$age = time() - $token['issued'];
				$min = (int) Settings::get( 'spam.min_seconds', 3 );
				if ( $age < $min ) {
					/* translators: %d: seconds */
					$add( 'too_fast', 60, sprintf( __( 'Submitted %d seconds after the form loaded.', 'criz-forms' ), max( 0, $age ) ) );
				} elseif ( $age > DAY_IN_SECONDS ) {
					$add( 'stale_token', 10, __( 'Page token was more than a day old.', 'criz-forms' ) );
				}
			}

			// 3. Proof-of-work.
			$pow_ok = false;
			if ( Settings::get( 'spam.pow', true ) ) {
				$pow_ok = Pow::verify( $meta['pow'] );
				if ( $pow_ok ) {
					$verification = 'pow';
				} else {
					$add( 'pow', 40, __( 'Proof-of-work check missing or invalid.', 'criz-forms' ) );
				}
			}

			// 4. CAPTCHA provider with automatic fallback.
			$provider = self::active_provider( $config );
			if ( 'none' !== $provider ) {
				$ptoken = trim( (string) $meta['provider_token'] );
				$result = $ptoken ? self::verify_provider( $provider, $ptoken, $meta['ip'] ) : 'missing';
				if ( 'ok' === $result ) {
					$verification = $provider;
				} elseif ( 'failed' === $result ) {
					/* translators: %s: provider name */
					$add( 'provider_failed', 100, sprintf( __( '%s rejected the visitor.', 'criz-forms' ), self::provider_label( $provider ) ) );
				} elseif ( 'unreachable' === $result || ( 'missing' === $result && 'unavailable' === $meta['provider_state'] && self::provider_down( $provider ) ) ) {
					// The fallback is only for a real outage: either this check couldn't reach the provider,
					// or the browser said the widget didn't load and the server confirms the provider is down.
					// A browser's word alone isn't enough (a script could just say so).
					$verification = 'fallback';
					$strict       = 'strict' === Settings::get( 'spam.fallback_mode', 'lenient' );
					$add(
						'provider_fallback',
						$strict ? 60 : ( $pow_ok ? 15 : 40 ),
						/* translators: %s: provider name */
						sprintf( __( '%s was unavailable; verified by built-in checks instead.', 'criz-forms' ), self::provider_label( $provider ) )
					);
				} else {
					/* translators: %s: provider name */
					$add( 'provider_missing', 60, sprintf( __( 'No %s response was sent.', 'criz-forms' ), self::provider_label( $provider ) ) );
				}
			}
		}

		// 5. Rate limit per visitor per form.
		$limit = (int) Settings::get( 'spam.rate_limit', 5 );
		if ( $limit > 0 && $meta['ip'] ) {
			$key   = 'crizforms_rl_' . substr( Crypto::sign( $meta['ip'] . '|' . $form['id'] ), 0, 32 );
			$state = get_transient( $key );
			$state = is_array( $state ) ? $state : array( 'n' => 0, 'start' => time() );
			if ( $state['n'] >= $limit ) {
				/* translators: %d: limit */
				$add( 'rate_limit', 60, sprintf( __( 'More than %d submissions from this visitor in 10 minutes.', 'criz-forms' ), $limit ) );
			}
			$state['n']++;
			set_transient( $key, $state, max( 60, 10 * MINUTE_IN_SECONDS - ( time() - $state['start'] ) ) );
		}

		// 6. Blocklist, disposable email, content rules.
		$text   = strtolower( self::flatten( $values ) );
		$emails = self::emails( $config, $values );
		foreach ( self::blocklist() as $entry ) {
			if ( filter_var( $entry, FILTER_VALIDATE_IP ) ) {
				if ( $meta['ip'] === $entry ) {
					$add( 'blocked_ip', 100, __( 'IP address is on your blocklist.', 'criz-forms' ) );
				}
			} elseif ( false !== strpos( $entry, '@' ) ) {
				foreach ( $emails as $email ) {
					if ( $email === $entry || ( '@' === $entry[0] && substr( $email, -strlen( $entry ) ) === $entry ) ) {
						$add( 'blocked_email', 100, __( 'Email address is on your blocklist.', 'criz-forms' ) );
					}
				}
			} elseif ( '' !== $entry && false !== strpos( $text, $entry ) ) {
				$add(
					'blocked_word',
					60,
					$private
						? __( 'Contains a word on your blocklist.', 'criz-forms' )
						/* translators: %s: blocked word */
						: sprintf( __( 'Contains a blocked word: "%s".', 'criz-forms' ), $entry )
				);
			}
		}

		if ( Settings::get( 'spam.block_disposable', true ) ) {
			foreach ( $emails as $email ) {
				$domain = substr( strrchr( $email, '@' ), 1 );
				if ( $domain && in_array( $domain, self::disposable_domains(), true ) ) {
					$add(
						'disposable',
						50,
						$private
							? __( 'Uses a disposable email address.', 'criz-forms' )
							/* translators: %s: domain */
							: sprintf( __( 'Uses a disposable email domain (%s).', 'criz-forms' ), $domain )
					);
				}
			}
		}

		if ( Settings::get( 'spam.content_rules', true ) ) {
			$hits = 0;
			foreach ( self::spam_phrases() as $phrase ) {
				if ( false !== strpos( $text, $phrase ) ) {
					$hits++;
				}
			}
			if ( $hits ) {
				/* translators: %d: count */
				$add( 'phrases', min( 45, 15 * $hits ), sprintf( _n( 'Contains %d common spam phrase.', 'Contains %d common spam phrases.', $hits, 'criz-forms' ), $hits ) );
			}
			$links = preg_match_all( '#https?://#i', $text );
			if ( $links > 3 ) {
				/* translators: %d: count */
				$add( 'links', 20, sprintf( __( 'Contains %d links.', 'criz-forms' ), $links ) );
			}
			if ( false !== strpos( $text, '[url=' ) || false !== strpos( $text, '[link=' ) ) {
				$add( 'bbcode', 30, __( 'Contains forum link markup.', 'criz-forms' ) );
			}
		}

		// 7. Akismet: only when the owner turned it on and Akismet is connected.
		if ( Settings::get( 'spam.akismet', false ) && self::akismet_says_spam( $form, $values, $emails, $meta ) ) {
			$add( 'akismet', 80, __( 'Akismet flagged this as spam.', 'criz-forms' ) );
		}

		/**
		 * Add or adjust reasons (AI scoring, custom rules).
		 *
		 * @param array $reasons Reasons.
		 * @param array $form    Form.
		 * @param array $values  Values.
		 * @param array $meta    Request meta.
		 */
		$reasons = (array) apply_filters( 'crizforms_spam_reasons', $reasons, $form, $values, $meta );

		$score = 0;
		foreach ( $reasons as $r ) {
			$score += (int) $r['points'];
		}
		$threshold = max( 1, (int) Settings::get( 'spam.threshold', 60 ) );

		return array(
			'score'        => min( 999, $score ),
			'spam'         => $score >= $threshold,
			'reasons'      => $reasons,
			'verification' => $verification,
		);
	}

	/**
	 * Server-side provider check.
	 *
	 * @param string $provider Provider.
	 * @param string $token    Browser token.
	 * @param string $ip       Visitor IP.
	 * @return string ok | failed | unreachable
	 */
	private static function verify_provider( $provider, $token, $ip ) {
		// Server-side token checks with the CAPTCHA provider the site owner chose (readme: External services).
		$endpoints = array(
			'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a verification API call, not an offloaded asset.
			'recaptcha' => 'https://www.google.com/recaptcha/api/siteverify',
			'hcaptcha'  => 'https://api.hcaptcha.com/siteverify',
		);
		$response = wp_remote_post(
			$endpoints[ $provider ],
			array(
				'timeout' => 6,
				'body'    => array(
					'secret'   => Settings::get( 'spam.' . $provider . '_secret', '' ),
					'response' => $token,
					'remoteip' => $ip,
				),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return 'unreachable';
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return 'unreachable';
		}
		if ( empty( $body['success'] ) ) {
			return 'failed';
		}
		if ( 'recaptcha' === $provider && isset( $body['score'] ) && (float) $body['score'] < (float) Settings::get( 'spam.recaptcha_threshold', 0.5 ) ) {
			return 'failed';
		}
		return 'ok';
	}

	/**
	 * Whether the provider is down right now, checked from the server (remembered for a minute, so a
	 * burst of submissions makes one check). A reachable provider rejects the dummy token.
	 *
	 * @param string $provider Provider.
	 * @return bool
	 */
	private static function provider_down( $provider ) {
		$key  = 'crizforms_provider_down_' . $provider;
		$seen = get_transient( $key );
		if ( 'down' === $seen || 'up' === $seen ) {
			return 'down' === $seen;
		}
		$down = 'unreachable' === self::verify_provider( $provider, 'crizforms-probe-' . wp_generate_password( 12, false ), '' );
		set_transient( $key, $down ? 'down' : 'up', MINUTE_IN_SECONDS );
		return $down;
	}

	/**
	 * Display name.
	 *
	 * @param string $provider Provider.
	 * @return string
	 */
	public static function provider_label( $provider ) {
		$labels = array(
			'turnstile' => 'Cloudflare Turnstile',
			'recaptcha' => 'reCAPTCHA',
			'hcaptcha'  => 'hCaptcha',
		);
		return isset( $labels[ $provider ] ) ? $labels[ $provider ] : $provider;
	}

	/**
	 * Akismet comment-check.
	 *
	 * @param array $form   Form.
	 * @param array $values Values.
	 * @param array $emails Emails.
	 * @param array $meta   Meta.
	 * @return bool
	 */
	private static function akismet_says_spam( array $form, array $values, array $emails, array $meta ) {
		if ( ! class_exists( '\\Akismet' ) || ! method_exists( '\\Akismet', 'http_post' ) || ! \Akismet::get_api_key() ) {
			return false;
		}
		// Encrypted fields stay on this site.
		foreach ( (array) $form['config']['fields'] as $f ) {
			if ( ! empty( $f['encrypt'] ) ) {
				unset( $values[ $f['name'] ] );
			}
		}
		$emails = self::emails( $form['config'], $values );
		$query    = array(
			'blog'                 => home_url(),
			'user_ip'              => $meta['ip'],
			'user_agent'           => $meta['user_agent'],
			'referrer'             => $meta['referer'],
			'comment_type'         => 'contact-form',
			'comment_author'       => isset( $values['name'] ) && is_string( $values['name'] ) ? $values['name'] : '',
			'comment_author_email' => $emails ? $emails[0] : '',
			'comment_content'      => self::flatten( $values ),
			'blog_lang'            => get_locale(),
		);
		$response = \Akismet::http_post( http_build_query( $query ), 'comment-check' );
		return is_array( $response ) && isset( $response[1] ) && 'true' === trim( $response[1] );
	}

	/**
	 * Email values found in a submission.
	 *
	 * @param array $config Config.
	 * @param array $values Values.
	 * @return string[]
	 */
	public static function emails( array $config, array $values ) {
		$out = array();
		foreach ( $config['fields'] as $field ) {
			if ( 'email' === $field['type'] && ! empty( $values[ $field['name'] ] ) && is_string( $values[ $field['name'] ] ) ) {
				$out[] = strtolower( $values[ $field['name'] ] );
			}
		}
		return $out;
	}

	/**
	 * Flatten values for text matching.
	 *
	 * @param array $values Values.
	 * @return string
	 */
	private static function flatten( array $values ) {
		$parts = array();
		array_walk_recursive(
			$values,
			function ( $v ) use ( &$parts ) {
				$parts[] = (string) $v;
			}
		);
		return implode( "\n", $parts );
	}

	/**
	 * Parsed blocklist entries (lowercase).
	 *
	 * @return string[]
	 */
	private static function blocklist() {
		$lines = preg_split( '/\r\n|\r|\n/', (string) Settings::get( 'spam.blocklist', '' ) );
		return array_values( array_filter( array_map( 'strtolower', array_map( 'trim', (array) $lines ) ), 'strlen' ) );
	}

	/**
	 * Common throwaway inbox domains.
	 *
	 * @return string[]
	 */
	private static function disposable_domains() {
		return (array) apply_filters(
			'crizforms_disposable_domains',
			array(
				'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', 'guerrillamail.org', 'guerrillamail.info', 'sharklasers.com', 'grr.la',
				'10minutemail.com', '10minutemail.net', 'tempmail.com', 'temp-mail.org', 'temp-mail.io', 'tempmailo.com', 'tempail.com', 'tempr.email',
				'yopmail.com', 'yopmail.net', 'trashmail.com', 'trashmail.de', 'getnada.com', 'maildrop.cc', 'dispostable.com', 'throwawaymail.com',
				'fakeinbox.com', 'mintemail.com', 'mohmal.com', 'emailondeck.com', 'burnermail.io', 'spamgourmet.com', 'mailnesia.com', 'mytemp.email',
				'moakt.com', 'inboxkitten.com', 'mailcatch.com', 'pokemail.net', 'spam4.me', 'harakirimail.com', 'discard.email', 'tmail.ws',
				'emltmp.com', '1secmail.com', '1secmail.org', '1secmail.net', 'minuteinbox.com', 'tempinbox.com', 'mailpoof.com', 'fexbox.org',
				'trbvm.com', 'wwjmp.com', 'esiix.com', 'xojxe.com', 'yoggm.com', 'dropmail.me', 'mail.tm', 'tempmail.plus', 'mailsac.com',
			)
		);
	}

	/**
	 * Phrases that almost only appear in unsolicited pitches.
	 *
	 * @return string[]
	 */
	private static function spam_phrases() {
		return (array) apply_filters(
			'crizforms_spam_phrases',
			array(
				'seo services', 'backlinks', 'guest post', 'first page of google', 'rank your website', 'increase your traffic',
				'web design services', 'outsource your', 'crypto investment', 'bitcoin', 'casino', 'viagra', 'cialis',
				'loan offer', 'make money online', 'whatsapp me', 'business proposal for you', 'virtual assistant services',
			)
		);
	}
}
