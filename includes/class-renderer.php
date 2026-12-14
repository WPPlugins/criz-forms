<?php
/**
 * Front-end form markup: accessible, theme-inheriting, works without JavaScript.
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_shortcode( 'crizforms', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * [crizforms id="12"], optionally with html_id, html_class, html_name and html_title for the
	 * <form> element (the switch keeps these from Contact Form 7's shortcodes). A form switched from
	 * Contact Form 7 also gets its wrapper, class names and browser events (see Switcher::answer()).
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'         => 0,
				'html_id'    => '',
				'html_class' => '',
				'html_name'  => '',
				'html_title' => '',
			),
			$atts,
			'crizforms'
		);
		$id   = (int) $atts['id'];
		$cf7  = Switcher::switched_from( $id );
		if ( $cf7 ) {
			return Switcher::answer(
				array(
					'form' => $id,
					'cf7'  => $cf7,
				),
				$atts
			);
		}
		return self::render(
			$id,
			array(
				'id'    => sanitize_html_class( (string) $atts['html_id'] ),
				'class' => implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', trim( (string) $atts['html_class'] ) ) ) ) ),
				'name'  => sanitize_text_field( (string) $atts['html_name'] ),
				'label' => sanitize_text_field( (string) $atts['html_title'] ),
			)
		);
	}

	/**
	 * Render a form.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $wrap    Optional attributes for the <form> element (used when a Contact Form 7
	 *                       shortcode is answered): id, class (added), name, label (aria-label).
	 * @return string
	 */
	public static function render( $form_id, array $wrap = array() ) {
		$form = Forms::get( $form_id );
		if ( ! $form || 'publish' !== $form['status'] ) {
			return current_user_can( Installer::CAP_MANAGE ) ? '<p class="cz-missing">' . /* translators: %s: plugin name */ esc_html( sprintf( __( '%s: this form does not exist or is not published.', 'criz-forms' ), Brand::name() ) ) . '</p>' : '';
		}
		Assets::enqueue_form();

		$config   = $form['config'];
		$id       = (int) $form['id'];
		$uid      = 'cz-' . $id . '-' . wp_rand( 100, 999 );
		$style    = Forms::style( $config );
		$provider = Spam::active_provider( $config );

		$defaults = array();
		foreach ( $config['fields'] as $field ) {
			$defaults[ $field['name'] ] = 'checkbox' === $field['type'] ? array() : ( 0 === strpos( $field['default'], '{query:' ) ? '' : $field['default'] );
		}
		$visible = Conditions::visibility( $config['fields'], $defaults );

		$js_fields = array();
		foreach ( $config['fields'] as $field ) {
			$js = array_intersect_key(
				$field,
				array_flip( array( 'name', 'type', 'label', 'required', 'conditions', 'min', 'max', 'maxlength', 'accept', 'max_size_mb', 'max_files', 'multiple', 'complete' ) )
			);
			if ( Forms::is_layout( $field ) ) {
				$js['layout'] = true;
			}
			$js_fields[] = $js;
		}
		$js_config = array(
			'id'       => $id,
			'fields'   => $js_fields,
			'pow'      => (bool) Settings::get( 'spam.pow', true ),
			'provider' => 'none' === $provider ? null : array(
				'name'    => $provider,
				'sitekey' => Settings::get( 'spam.' . $provider . '_site_key', '' ),
			),
		);

		/**
		 * Extra settings for the browser (Pro: steps, unfinished entries, analytics). Core keys can't be replaced.
		 *
		 * @param array $extra Extra keys.
		 * @param array $form  Form.
		 */
		$extra = apply_filters( 'crizforms_form_js', array(), $form );
		foreach ( is_array( $extra ) ? $extra : array() as $key => $value ) {
			if ( is_string( $key ) && ! array_key_exists( $key, $js_config ) && preg_match( '/^[a-z0-9_]{1,40}$/', $key ) ) {
				$js_config[ $key ] = $value;
			}
		}

		$notice = self::nojs_notice( $id );
		if ( $notice['done'] ) {
			return '<div class="cz cz--' . esc_attr( $style ) . '" id="crizforms-' . $id . '"><div class="cz-success" role="status">' . wp_kses_post( $notice['html'] ) . '</div></div>';
		}

		// Not taking entries: show why, and keep the form (hidden) so a cached copy of this page can
		// show it again once the form opens; the browser checks with the server when it loads.
		$avail = Forms::availability( $form );
		$shut  = 'open' !== $avail['state'];

		ob_start();
		?>
		<div class="cz cz--<?php echo esc_attr( $style ); ?>" id="crizforms-<?php echo (int) $id; ?>" data-cz-form="<?php echo (int) $id; ?>">
			<?php if ( $shut ) : ?>
				<div class="cz-closed" role="status"><?php echo esc_html( $avail['message'] ); ?></div>
			<?php endif; ?>
			<form class="cz-form<?php echo ! empty( $wrap['class'] ) ? ' ' . esc_attr( $wrap['class'] ) : ''; ?>"<?php echo ! empty( $wrap['id'] ) ? ' id="' . esc_attr( $wrap['id'] ) . '"' : ''; ?><?php echo ! empty( $wrap['name'] ) ? ' name="' . esc_attr( $wrap['name'] ) . '"' : ''; ?> <?php echo $shut ? 'hidden data-cz-closed="1"' : ''; ?> method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" novalidate data-cz-config="<?php echo esc_attr( wp_json_encode( $js_config ) ); ?>" aria-label="<?php echo esc_attr( ! empty( $wrap['label'] ) ? $wrap['label'] : $form['title'] ); ?>">
				<input type="hidden" name="action" value="crizforms_submit">
				<input type="hidden" name="_cz_form" value="<?php echo (int) $id; ?>">
				<input type="hidden" name="_cz_token" value="">
				<input type="hidden" name="_cz_pow" value="">
				<input type="hidden" name="_cz_attr" value="">
				<input type="hidden" name="_cz_provider_token" value="">
				<input type="hidden" name="_cz_provider_state" value="">
				<input type="hidden" name="_cz_return" value="<?php echo esc_url( self::current_url() ); ?>">
				<div class="cz-hp" aria-hidden="true">
					<label for="<?php echo esc_attr( $uid ); ?>-hp"><?php esc_html_e( 'Leave this field empty', 'criz-forms' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $uid ); ?>-hp" name="<?php echo esc_attr( Spam::HONEYPOT ); ?>" value="" tabindex="-1" autocomplete="off">
				</div>
				<div class="cz-notice" role="alert" tabindex="-1" <?php echo $notice['html'] ? '' : 'hidden'; ?>><?php echo wp_kses_post( $notice['html'] ); ?></div>
				<div class="cz-fields">
					<?php
					foreach ( $config['fields'] as $field ) {
						echo self::field( $field, $uid, ! empty( $visible[ $field['name'] ] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}
					?>
				</div>
				<?php if ( 'none' !== $provider ) : ?>
					<div class="cz-captcha" data-provider="<?php echo esc_attr( $provider ); ?>"></div>
				<?php endif; ?>
				<div class="cz-actions">
					<button type="submit" class="cz-submit wp-element-button"><span class="cz-submit__label"><?php echo esc_html( $config['settings']['submit_label'] ); ?></span></button>
				</div>
				<div class="cz-status" role="status" aria-live="polite"></div>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One field.
	 *
	 * @param array  $field   Field.
	 * @param string $uid     Form instance ID.
	 * @param bool   $visible Initially visible.
	 * @return string
	 */
	public static function field( array $field, $uid, $visible ) {
		$type   = $field['type'];
		$name   = $field['name'];
		$id     = $uid . '-' . $name;
		$hidden = $visible ? '' : ' hidden';
		$width  = 'hidden' === $type || Forms::is_layout( $field ) ? 'full' : $field['width'];
		$req    = $field['required'] ? '<span class="cz-req" aria-hidden="true">*</span>' : '';
		$attrs  = sprintf( ' data-cz-field="%s" class="cz-field cz-field--%s cz-w-%s"', esc_attr( $name ), esc_attr( $type ), esc_attr( $width ) );
		$desc   = $field['description'] ? sprintf( '<p class="cz-desc" id="%s-desc">%s</p>', esc_attr( $id ), esc_html( $field['description'] ) ) : '';
		$err    = sprintf( '<p class="cz-error" id="%s-err"></p>', esc_attr( $id ) );
		$aria   = trim( ( $field['description'] ? $id . '-desc ' : '' ) . $id . '-err' );
		$common = sprintf(
			' id="%s" aria-describedby="%s"%s',
			esc_attr( $id ),
			esc_attr( $aria ),
			$field['required'] ? ' required aria-required="true"' : ''
		);

		// A default of {query:param} is filled from the page address in the browser (form.js prefill()).
		$query = 0 === strpos( (string) $field['default'], '{query:' ) ? trim( substr( (string) $field['default'], 7 ), '}' ) : '';
		if ( '' !== $query && 'hidden' !== $type ) {
			$common         .= ' data-cz-query="' . esc_attr( $query ) . '"';
			$field['default'] = '';
		}

		if ( ! in_array( $type, Forms::FIELD_TYPES, true ) ) {
			/**
			 * HTML for an add-on field type (Pro: the 'page' step break). Empty means "render nothing".
			 *
			 * @param string $html    HTML.
			 * @param array  $field   Field.
			 * @param array  $context { id, attrs, hidden }: the element ID and the wrapper attributes to use.
			 */
			return (string) apply_filters(
				'crizforms_render_field',
				'',
				$field,
				array(
					'id'     => $id,
					'attrs'  => $attrs,
					'hidden' => $hidden,
				)
			);
		}

		switch ( $type ) {
			case 'hidden':
				return sprintf(
					'<input type="hidden" name="cz[%s]" value="%s"%s data-cz-field="%s">',
					esc_attr( $name ),
					esc_attr( $query ? '' : $field['default'] ),
					$query ? ' data-cz-query="' . esc_attr( $query ) . '"' : '',
					esc_attr( $name )
				);

			case 'html':
				return sprintf( '<div%s%s>%s</div>', $attrs, $hidden, wp_kses_post( $field['content'] ) );

			case 'textarea':
				$control = sprintf(
					'<textarea class="cz-input cz-textarea" name="cz[%s]" rows="5"%s%s%s>%s</textarea>',
					esc_attr( $name ),
					$common,
					$field['placeholder'] ? ' placeholder="' . esc_attr( $field['placeholder'] ) . '"' : '',
					! empty( $field['maxlength'] ) ? ' maxlength="' . (int) $field['maxlength'] . '"' : '',
					esc_textarea( $field['default'] )
				);
				break;

			case 'select':
				$opts = '<option value="">' . esc_html( $field['placeholder'] ? $field['placeholder'] : __( 'Select…', 'criz-forms' ) ) . '</option>';
				foreach ( $field['options'] as $opt ) {
					$opts .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $opt['value'] ), selected( $field['default'], $opt['value'], false ), esc_html( $opt['label'] ) );
				}
				$control = sprintf( '<select class="cz-input cz-select" name="cz[%s]"%s>%s</select>', esc_attr( $name ), $common, $opts );
				break;

			case 'radio':
			case 'checkbox':
				$opts = '';
				foreach ( $field['options'] as $i => $opt ) {
					$oid   = $id . '-' . $i;
					$opts .= sprintf(
						'<label class="cz-option" for="%1$s"><input class="cz-check" type="%2$s" id="%1$s" name="cz[%3$s]%4$s" value="%5$s"%6$s> <span>%7$s</span></label>',
						esc_attr( $oid ),
						esc_attr( $type ),
						esc_attr( $name ),
						'checkbox' === $type ? '[]' : '',
						esc_attr( $opt['value'] ),
						checked( $field['default'], $opt['value'], false ),
						esc_html( $opt['label'] )
					);
				}
				return sprintf(
					'<fieldset%s%s aria-describedby="%s"%s><legend class="cz-label">%s%s</legend>%s<div class="cz-options cz-options--%s">%s</div>%s</fieldset>',
					$attrs,
					$hidden,
					esc_attr( $aria ),
					$field['required'] ? ' data-required="1"' : '',
					esc_html( $field['label'] ),
					$req,
					$desc,
					esc_attr( $field['layout'] ),
					$opts,
					$err
				);

			case 'consent':
				return sprintf(
					'<div%s%s><label class="cz-option cz-consent" for="%s"><input class="cz-check" type="checkbox" name="cz[%s]" value="1"%s> <span>%s%s</span></label>%s%s</div>',
					$attrs,
					$hidden,
					esc_attr( $id ),
					esc_attr( $name ),
					$common,
					wp_kses( $field['consent_text'], array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ), 'strong' => array(), 'em' => array() ) ),
					$req,
					$desc,
					$err
				);

			case 'file':
				$control = sprintf(
					'<input class="cz-input cz-file" type="file" name="cz_file_%s[]"%s%s accept="%s" data-max-mb="%d" data-max-files="%d">',
					esc_attr( $name ),
					$common,
					! empty( $field['multiple'] ) ? ' multiple' : '',
					esc_attr( $field['accept'] ),
					(int) $field['max_size_mb'],
					! empty( $field['multiple'] ) ? (int) $field['max_files'] : 1
				);
				/* translators: 1: types, 2: size */
				$desc .= sprintf( '<p class="cz-hint">%s</p>', esc_html( sprintf( __( '%1$s · up to %2$d MB', 'criz-forms' ), strtoupper( str_replace( array( '.', ',' ), array( '', ', ' ), $field['accept'] ) ), (int) $field['max_size_mb'] ) ) );
				break;

			default:
				$input_type = in_array( $type, array( 'email', 'tel', 'url', 'number', 'date' ), true ) ? $type : 'text';
				$extra      = '';
				if ( 'address' === $type ) {
					// One box for the whole address. Add-ons find it by data-cz-address (Pro: suggestions).
					$extra .= ' data-cz-address="1" maxlength="' . (int) Address::MAX_LENGTH . '"';
					if ( ! $field['autocomplete'] ) {
						$field['autocomplete'] = 'street-address';
					}
				}
				if ( $field['placeholder'] ) {
					$extra .= ' placeholder="' . esc_attr( $field['placeholder'] ) . '"';
				}
				if ( $field['autocomplete'] ) {
					$extra .= ' autocomplete="' . esc_attr( $field['autocomplete'] ) . '"';
				}
				if ( ! empty( $field['maxlength'] ) ) {
					$extra .= ' maxlength="' . (int) $field['maxlength'] . '"';
				}
				foreach ( array( 'min', 'max', 'step' ) as $k ) {
					if ( isset( $field[ $k ] ) && '' !== $field[ $k ] ) {
						$extra .= ' ' . $k . '="' . esc_attr( $field[ $k ] ) . '"';
					}
				}
				if ( 'email' === $type ) {
					$extra .= ' inputmode="email" spellcheck="false"';
				}
				if ( 'number' === $type ) {
					$extra .= ' inputmode="decimal"';
				}
				$control = sprintf(
					'<input class="cz-input" type="%s" name="cz[%s]" value="%s"%s%s>',
					esc_attr( $input_type ),
					esc_attr( $name ),
					esc_attr( $field['default'] ),
					$common,
					$extra
				);
		}

		return sprintf(
			'<div%s%s><label class="cz-label" for="%s">%s%s</label>%s%s%s</div>',
			$attrs,
			$hidden,
			esc_attr( $id ),
			esc_html( $field['label'] ),
			$req,
			$desc,
			$control,
			$err
		);
	}

	/**
	 * Messages after a no-JavaScript submission.
	 *
	 * @param int $form_id Form ID.
	 * @return array{done:bool,html:string}
	 */
	private static function nojs_notice( $form_id ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['cz_form'] ) || (int) $_GET['cz_form'] !== (int) $form_id || empty( $_GET['cz_key'] ) ) {
			return array( 'done' => false, 'html' => '' );
		}
		$key  = sanitize_key( wp_unslash( $_GET['cz_key'] ) );
		// phpcs:enable
		$data = get_transient( 'crizforms_nojs_' . $key );
		if ( ! is_array( $data ) ) {
			return array( 'done' => false, 'html' => '' );
		}
		delete_transient( 'crizforms_nojs_' . $key ); // Show once: a shared or cached link won't reveal it again.
		if ( 'done' === $data['type'] ) {
			return array( 'done' => true, 'html' => $data['html'] );
		}
		$list = '';
		foreach ( (array) $data['errors'] as $msg ) {
			$list .= '<li>' . esc_html( $msg ) . '</li>';
		}
		return array(
			'done' => false,
			'html' => '<p>' . esc_html__( 'Please fix the following and send again:', 'criz-forms' ) . '</p><ul>' . $list . '</ul>',
		);
	}

	/**
	 * Current page URL (for returning after a no-JS submit).
	 *
	 * @return string
	 */
	private static function current_url() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return remove_query_arg( array( 'cz_form', 'cz_key' ), set_url_scheme( 'http://' . $host . $uri ) );
	}
}
