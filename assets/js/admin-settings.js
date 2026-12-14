/**
 * Criz Forms Settings: one searchable page. ⌘S saves, / searches.
 */
(function () {
	'use strict';
	var CZ = window.CrizFormsAdmin;
	var h = CZ.h;

	function schema(ctx) {
		var provider = function (p) {
			return function (g) {
				return g('spam.provider') === p;
			};
		};
		var smtp = function (g) {
			return g('mail.mailer') === 'smtp';
		};
		var tracking = function (g) {
			return !!g('tracking.enabled');
		};
		var sections = [
			{
				id: 'spam',
				title: 'Spam protection',
				intro: 'Built-in layers (honeypot, time trap, proof-of-work, content rules) always run. Add a CAPTCHA provider on top. Nothing is ever silently dropped: blocked entries go to Spam with the reason.',
				rows: [
					{
						key: 'spam.provider',
						type: 'select',
						label: 'CAPTCHA provider',
						refresh: true,
						options: [
							['none', 'None — built-in checks only'],
							['turnstile', 'Cloudflare Turnstile (recommended)'],
							['recaptcha', 'Google reCAPTCHA v3'],
							['hcaptcha', 'hCaptcha']
						],
						help: "Turnstile is free with no monthly cap and is invisible for most visitors. reCAPTCHA's free tier is 10,000 checks a month shared across all your sites."
					},
					{
						key: 'spam.turnstile_site_key',
						type: 'text',
						label: 'Turnstile site key',
						show: provider('turnstile'),
						mono: true,
						help: "Cloudflare dashboard → Turnstile → Add widget. Your domain doesn't need to be on Cloudflare."
					},
					{
						key: 'spam.turnstile_secret',
						type: 'secret',
						label: 'Turnstile secret key',
						show: provider('turnstile')
					},
					{
						key: 'spam.recaptcha_site_key',
						type: 'text',
						label: 'reCAPTCHA v3 site key',
						show: provider('recaptcha'),
						mono: true
					},
					{
						key: 'spam.recaptcha_secret',
						type: 'secret',
						label: 'reCAPTCHA secret key',
						show: provider('recaptcha')
					},
					{
						key: 'spam.recaptcha_threshold',
						type: 'number',
						step: '0.1',
						min: '0',
						max: '1',
						label: 'reCAPTCHA minimum score',
						show: provider('recaptcha'),
						help: "0.0 = bot, 1.0 = human. 0.5 is Google's default."
					},
					{
						key: 'spam.hcaptcha_site_key',
						type: 'text',
						label: 'hCaptcha site key',
						show: provider('hcaptcha'),
						mono: true
					},
					{
						key: 'spam.hcaptcha_secret',
						type: 'secret',
						label: 'hCaptcha secret key',
						show: provider('hcaptcha')
					},
					{
						key: 'spam.fallback_mode',
						type: 'select',
						label: 'If the CAPTCHA service is down',
						show: function (g) {
							return g('spam.provider') !== 'none';
						},
						options: [
							['lenient', 'Accept, verified by built-in checks (recommended)'],
							['strict', 'Send to Spam for review']
						],
						help: 'Either way the entry is saved, so an outage never loses a lead.'
					},
					{
						key: 'spam.pow',
						type: 'toggle',
						label: 'Proof-of-work check',
						help: 'Invisible and self-hosted: the browser solves a small puzzle in the background. No cookies, no third party.'
					},
					{
						key: 'spam.pow_difficulty',
						type: 'select',
						label: 'Proof-of-work difficulty',
						show: function (g) {
							return g('spam.pow');
						},
						options: [
							['low', 'Low (~0.2s)'],
							['medium', 'Medium (~0.5–1s)'],
							['high', 'High (~2–4s)']
						]
					},
					{
						key: 'spam.min_seconds',
						type: 'number',
						label: 'Minimum seconds to fill a form',
						help: 'Faster submissions score as bots.'
					},
					{
						key: 'spam.rate_limit',
						type: 'number',
						label: 'Max submissions per visitor per 10 min',
						help: '0 turns this off.'
					},
					{
						key: 'spam.threshold',
						type: 'number',
						label: 'Spam score threshold',
						help: 'Entries scoring at or above this go to Spam. Default 60.'
					},
					{
						key: 'spam.block_disposable',
						type: 'toggle',
						label: 'Flag throwaway email addresses'
					},
					{
						key: 'spam.content_rules',
						type: 'toggle',
						label: 'Flag common spam phrases and link stuffing'
					},
					{
						key: 'spam.akismet',
						type: 'toggle',
						label: 'Check with Akismet',
						keywords: 'akismet automattic spam service',
						disabled: !ctx.akismet,
						help:
							(ctx.akismet
								? 'Off until you turn it on. '
								: 'Install and connect Akismet to use this. ') +
							"Each entry's name, email address, answers (except encrypted fields), IP address, browser and referring page are sent to Akismet, a service by Automattic, to check for spam. Mention it in your privacy policy."
					},
					{
						key: 'spam.blocklist',
						type: 'textarea',
						label: 'Blocklist',
						mono: true,
						help: 'One per line: words, email addresses, @domains or IP addresses.'
					},
					{
						key: 'spam.spam_retention_days',
						type: 'number',
						label: 'Delete spam after (days)',
						help: '0 keeps spam forever.'
					},
					{
						key: 'spam.alarm',
						type: 'toggle',
						label: 'Warn me if real leads may be going to Spam',
						keywords: 'alarm alert spam leads missing',
						help: 'Emails you (at most once a day) and flags the inbox when several submissions go to Spam only because a technical check failed, which usually means a cache, script optimizer or firewall is getting in the way.'
					}
				]
			},
			{
				id: 'mail',
				title: 'Email delivery',
				intro: "Entries are saved before any email is sent. Failed emails are retried 3 times and you're alerted if they still fail.",
				rows: [
					{
						key: 'mail.mailer',
						type: 'select',
						label: 'Send with',
						refresh: true,
						options: [
							['default', 'WordPress default (or your SMTP plugin)'],
							['smtp', 'Criz Forms SMTP']
						],
						help: 'Criz Forms SMTP only applies to Criz Forms emails, so it never conflicts with other plugins.'
					},
					{
						key: 'mail.smtp_host',
						type: 'text',
						label: 'SMTP host',
						show: smtp,
						mono: true,
						placeholder: 'smtp.example.com'
					},
					{ key: 'mail.smtp_port', type: 'number', label: 'Port', show: smtp },
					{
						key: 'mail.smtp_encryption',
						type: 'select',
						label: 'Encryption',
						show: smtp,
						options: [
							['tls', 'TLS (587)'],
							['ssl', 'SSL (465)'],
							['none', 'None']
						]
					},
					{ key: 'mail.smtp_auth', type: 'toggle', label: 'Authenticate', show: smtp },
					{ key: 'mail.smtp_user', type: 'text', label: 'Username', show: smtp },
					{
						key: 'mail.smtp_pass',
						type: 'secret',
						label: 'Password',
						show: smtp,
						help: 'Stored encrypted.'
					},
					{
						key: 'mail.from_email',
						type: 'text',
						label: 'Default From email',
						placeholder: ctx.defaults.from_email,
						help: 'Use an address on your own domain. Visitors go in Reply-To automatically.'
					},
					{
						key: 'mail.from_name',
						type: 'text',
						label: 'Default From name',
						placeholder: ctx.defaults.from_name
					},
					{
						key: 'mail.alert_email',
						type: 'text',
						label: 'Alert me about failures at',
						placeholder: ctx.defaults.admin
					},
					{
						key: 'health.quiet_alert',
						type: 'toggle',
						label: 'Warn me when a form goes quiet',
						keywords: 'health monitor quiet broken form no leads alert',
						help: "Checks every hour. A form counts as quiet when it has gone much longer than usual without a lead, judged against its own last four weeks (so normal weekends don't count). You're emailed once per quiet spell, and the inbox shows a banner."
					},
					{
						key: 'mail.dkim_selector',
						type: 'text',
						label: 'DKIM selector',
						mono: true,
						placeholder: 'e.g. s1 or google',
						help: 'From your email provider. Used by the check below.'
					},
					{
						type: 'custom',
						render: 'testEmail',
						label: 'Send a test email',
						keywords: 'test email send'
					},
					{
						type: 'custom',
						render: 'deliverability',
						label: 'Deliverability check',
						keywords: 'spf dkim dmarc dns deliverability'
					}
				]
			},
			{
				id: 'attribution',
				title: 'Attribution',
				intro: 'Records where each lead came from: first and last touch, UTM tags, ad click IDs, referrer, landing page and the page they submitted from.',
				rows: [
					{
						key: 'attribution.enabled',
						type: 'toggle',
						label: 'Record source and medium'
					},
					{
						key: 'attribution.sitewide',
						type: 'toggle',
						label: 'Track landing pages site-wide',
						help: 'Loads a ~2 KB script on every page so a visitor who lands on one page and converts on another is still attributed.'
					},
					{
						key: 'attribution.lifetime_days',
						type: 'number',
						label: 'Remember first touch for (days)'
					},
					{
						key: 'attribution.consent',
						type: 'select',
						label: 'Consent',
						options: [
							['always', 'Store without asking'],
							['consent_api', 'Wait for marketing consent (WP Consent API)']
						],
						help: 'With consent mode on, visitors who decline are still attributed from the page they submit on.'
					}
				]
			},
			{
				id: 'taps',
				title: 'Phone taps',
				intro: 'Counts taps on phone, text and WhatsApp links anywhere on your site, with the channel each visitor came from (Google Ads, organic search, social…). See them in the inbox under Phone taps. Only monthly totals are stored, nothing about the visitor.',
				rows: [
					{
						key: 'taps.enabled',
						type: 'toggle',
						label: 'Count taps on phone, text and WhatsApp links',
						keywords: 'call calls phone tel sms whatsapp click to call tracking',
						help: "Loads a small script (about 3 KB) on every page. A tap opens the visitor's phone app; it doesn't prove the call was made, and people who dial your number by hand aren't counted. Taps by people who can manage Criz Forms aren't counted, so test in a private window. The channel follows Attribution: with \"Track landing pages site-wide\" off, a tap only uses the page it happened on, and nothing is stored in the visitor's browser."
					}
				]
			},
			{
				id: 'tracking',
				title: 'Conversion tracking',
				intro: "Off until you turn it on. When it's on, a sent form fires a conversion in the Google Analytics 4, Google Tag Manager or Google Ads tags already on your site (Criz Forms doesn't add them). No names, emails or answers are sent unless you turn on enhanced conversions. Spam never counts. Redirects wait for the tags (up to 1.5s), so conversions aren't lost.",
				rows: [
					{
						key: 'tracking.enabled',
						type: 'toggle',
						label: 'Fire a conversion when a form is sent',
						refresh: true
					},
					{
						key: 'tracking.mode',
						type: 'select',
						label: 'Send to',
						show: tracking,
						options: [
							[
								'auto',
								"Automatic: Tag Manager if it's on the page, otherwise Google Analytics"
							],
							['gtm', 'Google Tag Manager only (dataLayer)'],
							['gtag', 'Google Analytics / Google tag only (gtag.js)'],
							['both', "Both (only if they don't send the same GA4 event)"]
						],
						help: 'Automatic avoids double counting: when Tag Manager is installed, your GA4 and Ads tags live there.'
					},
					{
						key: 'tracking.ga4_event',
						type: 'text',
						label: 'GA4 event name',
						show: tracking,
						mono: true,
						placeholder: 'generate_lead',
						help: "generate_lead is Google's recommended lead event. In GA4, mark it as a key event."
					},
					{
						key: 'tracking.gtm_event',
						type: 'text',
						label: 'Tag Manager event name',
						show: tracking,
						mono: true,
						placeholder: 'crizforms_submit',
						help: 'In GTM, create a Custom Event trigger with this name.'
					},
					{
						type: 'note',
						label: 'Tag Manager variables',
						show: tracking,
						keywords: 'gtm datalayer variables',
						text: "Data Layer Variables: crizforms.form_id, crizforms.form_name, crizforms.lead_id, crizforms.value, crizforms.currency, crizforms.channel. With enhanced conversions on: crizforms.user_data (use it in a User-Provided Data variable). With Criz Forms Pro's server-side GA4: crizforms.ga4_server is true when the server sent the GA4 event. Phone taps (event crizforms_tap): crizforms.tap_type (call, text or whatsapp), crizforms.phone_number, crizforms.page and, for calls, crizforms.ads_send_to."
					},
					{
						key: 'tracking.ads_send_to',
						type: 'text',
						label: 'Google Ads conversion',
						show: tracking,
						mono: true,
						placeholder: 'AW-123456789/AbCdEfGhIj',
						help: 'Optional. The send_to value from Google Ads → Goals → Conversions → Tag setup. Fired with the Google tag (gtag.js); with Tag Manager, set up the Ads tag there instead. Forms can override it.'
					},
					{
						key: 'tracking.taps',
						type: 'toggle',
						label: 'Also send taps on phone, text and WhatsApp links',
						show: tracking,
						refresh: true,
						keywords: 'call calls phone tel sms whatsapp phone_tap click to call',
						help: 'GA4 events phone_tap, text_tap and whatsapp_tap. Mark phone_tap as a key event to count call taps as conversions. Tag Manager event: crizforms_tap.'
					},
					{
						key: 'tracking.ads_tap_send_to',
						type: 'text',
						label: 'Google Ads conversion for call taps',
						show: function (g) {
							return !!g('tracking.enabled') && !!g('tracking.taps');
						},
						mono: true,
						placeholder: 'AW-123456789/AbCdEfGhIj',
						help: 'Optional. Use a separate conversion from your form one (for example "Phone call clicks"). Calls only: texts and WhatsApp go to GA4 and Tag Manager. With Tag Manager, set up the Ads tag there instead.'
					},
					{
						key: 'tracking.default_value',
						type: 'number',
						step: '0.01',
						min: '0',
						label: 'Default lead value',
						show: tracking,
						help: 'What a lead is worth to you, for reporting and bidding. 0 sends no value. Forms can override it.'
					},
					{
						key: 'tracking.currency',
						type: 'text',
						label: 'Currency',
						show: tracking,
						mono: true,
						placeholder: 'USD'
					},
					{
						key: 'tracking.enhanced',
						type: 'toggle',
						label: 'Google Ads enhanced conversions',
						show: tracking,
						help: "Sends the visitor's email and phone to Google's tag, which hashes them, to improve ad matching. Encrypted fields are never sent. Only turn this on if your privacy policy and consent banner cover it."
					},
					{
						key: 'tracking.debug',
						type: 'toggle',
						label: 'Log events to the browser console',
						show: tracking,
						help: "For setup and testing. Turn it off when you're done."
					}
				]
			},
			{
				id: 'privacy',
				title: 'Privacy & retention',
				rows: [
					{
						key: 'privacy.ip',
						type: 'select',
						label: 'IP addresses',
						options: [
							['anonymize', 'Store anonymized (recommended)'],
							['full', 'Store in full'],
							['none', "Don't store"]
						]
					},
					{
						key: 'privacy.retention_days',
						type: 'number',
						label: 'Delete entries after (days)',
						help: '0 keeps entries forever. Forms can override this.'
					},
					{
						key: 'privacy.delete_files',
						type: 'toggle',
						label: 'Delete uploaded files with their entry'
					},
					{
						type: 'note',
						label: 'Export and erase',
						text: 'Criz Forms entries are included in Tools → Export Personal Data and Erase Personal Data, matched by email address.'
					}
				]
			},
			{
				id: 'appearance',
				title: 'Appearance',
				rows: [
					{
						key: 'appearance.form_style',
						type: 'select',
						label: 'Default form style',
						options: [
							['inherit', 'Match theme'],
							['compact', 'Compact'],
							['comfortable', 'Comfortable']
						],
						help: "Forms pick up your theme's font, colors and buttons. Compact tightens spacing."
					}
				]
			},
			{
				id: 'uploads',
				title: 'File uploads',
				rows: [
					{
						type: 'custom',
						render: 'uploads',
						label: 'Upload folder protection',
						keywords: 'files private nginx htaccess'
					}
				]
			},
			{
				id: 'advanced',
				title: 'Advanced',
				rows: [
					{
						key: 'advanced.load_everywhere',
						type: 'toggle',
						label: 'Load form scripts on every page',
						help: "Only needed if forms appear in popups or page-builder widgets Criz Forms can't detect."
					},
					{
						key: 'advanced.uninstall_delete',
						type: 'toggle',
						label: 'Delete all data when the plugin is deleted'
					},
					{
						key: 'advanced.ip_source',
						type: 'select',
						label: 'Visitor IP address',
						keywords: 'cloudflare proxy ip rate limit',
						options: [
							[
								'auto',
								"Automatic: trust Cloudflare and your host's own proxy (recommended)"
							],
							['remote_addr', 'Direct connection only']
						],
						help: "Used for rate limiting and the IP saved with each entry. Automatic only believes proxy headers from Cloudflare (checked against its published addresses) or your host's private network, so visitors can't fake them."
					},
					{
						type: 'custom',
						render: 'ipCheck',
						label: 'Your IP, as Criz Forms sees it',
						keywords: 'ip check cloudflare'
					}
				]
			}
		];
		return CZ.hooks.applyFilters('settings.sections', sections, ctx);
	}

	CZ.apps.settings = function (root) {
		var state = { data: null, ctx: null, secrets: {}, dirty: false };
		var saveBtn = h(
			'button',
			{ type: 'button', class: 'cz-btn cz-btn--primary', onClick: save, title: 'Save (⌘S)' },
			'Save'
		);
		var savedLabel = h('span', { class: 'cz-saved' }, '');
		var search = h('input', {
			type: 'search',
			class: 'cz-search__input',
			placeholder: 'Search settings',
			'aria-label': 'Search settings',
			onInput: function () {
				render();
			}
		});
		var nav = h('nav', { class: 'cz-set-nav', 'aria-label': 'Settings sections' });
		var content = h('div', { class: 'cz-set-content' });

		CZ.append(root, [
			CZ.header('settings', [
				h(
					'label',
					{ class: 'cz-search' },
					CZ.icon('search', 14),
					search,
					h('kbd', { class: 'cz-search__kbd' }, '/')
				),
				savedLabel,
				saveBtn
			]),
			h('div', { class: 'cz-settings' }, nav, content)
		]);

		function get(path) {
			var parts = path.split('.');
			return state.data[parts[0]] ? state.data[parts[0]][parts[1]] : undefined;
		}

		function set(path, value) {
			var parts = path.split('.');
			state.data[parts[0]][parts[1]] = value;
			state.dirty = true;
			savedLabel.textContent = 'Unsaved changes';
			savedLabel.className = 'cz-saved is-dirty';
		}

		function control(r) {
			var v = get(r.key);
			var el;
			switch (r.type) {
				case 'toggle':
					el = h('input', {
						type: 'checkbox',
						class: 'cz-switch',
						checked: !!v,
						disabled: r.disabled,
						onChange: function () {
							set(r.key, el.checked);
							if (r.refresh !== false) {
								render();
							}
						}
					});
					return h(
						'label',
						{ class: 'cz-toggle' },
						el,
						h('span', { class: 'screen-reader-text' }, r.label)
					);
				case 'select':
					el = h(
						'select',
						{
							class: 'cz-select',
							onChange: function () {
								set(r.key, el.value);
								if (r.refresh) {
									render();
								}
							}
						},
						r.options.map(function (o) {
							return h(
								'option',
								{ value: o[0], selected: String(o[0]) === String(v) },
								o[1]
							);
						})
					);
					return el;
				case 'number':
					el = h('input', {
						type: 'number',
						class: 'cz-input cz-input--num',
						value: v,
						step: r.step || '1',
						min: r.min || '0',
						max: r.max || null,
						onInput: function () {
							set(
								r.key,
								r.step && r.step.indexOf('.') !== -1
									? parseFloat(el.value)
									: parseInt(el.value, 10) || 0
							);
						}
					});
					return el;
				case 'textarea':
					el = h('textarea', {
						class: 'cz-input' + (r.mono ? ' cz-mono' : ''),
						rows: '4',
						onInput: function () {
							set(r.key, el.value);
						}
					});
					el.value = v || '';
					return el;
				case 'secret':
					var isSet = get(r.key + '_set');
					el = h('input', {
						type: 'password',
						class: 'cz-input cz-mono',
						autocomplete: 'new-password',
						placeholder: isSet ? '•••••••• saved — type to replace' : 'Not set',
						onInput: function () {
							state.secrets[r.key] = el.value;
							set(r.key, el.value);
						}
					});
					if (state.secrets[r.key]) {
						el.value = state.secrets[r.key];
					}
					return h(
						'div',
						{ class: 'cz-secret' },
						el,
						isSet ? h('span', { class: 'cz-pill cz-pill--good' }, 'Saved') : null
					);
				default:
					el = h('input', {
						type: 'text',
						class: 'cz-input' + (r.mono ? ' cz-mono' : ''),
						value: v == null ? '' : v,
						placeholder: r.placeholder || '',
						onInput: function () {
							set(r.key, el.value);
						}
					});
					return el;
			}
		}

		var custom = {
			ipCheck: function () {
				var out = h('span', { class: 'cz-inline-result' }, 'Checking…');
				CZ.api('settings/ip-check')
					.then(function (r) {
						var via =
							{
								cloudflare: ' (through Cloudflare)',
								proxy: " (through your host's proxy)",
								direct: ''
							}[r.via] || '';
						out.textContent =
							(r.ip || 'unknown') +
							via +
							". If this isn't your public IP (search “what is my IP”), every visitor may look the same; contact your host.";
					})
					.catch(function () {
						out.textContent = "Couldn't check.";
					});
				return h('div', { class: 'cz-inline' }, out);
			},
			testEmail: function () {
				var to = h('input', {
					type: 'email',
					class: 'cz-input',
					value: state.ctx.defaults.admin,
					'aria-label': 'Send test to'
				});
				var out = h('span', { class: 'cz-inline-result' });
				var btn = h(
					'button',
					{
						type: 'button',
						class: 'cz-btn',
						onClick: function () {
							btn.disabled = true;
							out.textContent = state.dirty
								? 'Save first to test new settings. Sending with saved settings…'
								: 'Sending…';
							out.className = 'cz-inline-result';
							CZ.api('settings/test-email', {
								method: 'POST',
								body: { to: to.value }
							})
								.then(function (r) {
									out.textContent = r.ok
										? 'Sent. Check the inbox (and spam folder).'
										: 'Failed: ' + r.error;
									out.className =
										'cz-inline-result ' + (r.ok ? 'is-good' : 'is-bad');
								})
								.catch(CZ.error)
								.then(function () {
									btn.disabled = false;
								});
						}
					},
					CZ.icon('send', 14),
					'Send test'
				);
				return h('div', { class: 'cz-inline' }, to, btn, out);
			},
			deliverability: function () {
				var out = h('div', { class: 'cz-checks' });
				var btn = h(
					'button',
					{
						type: 'button',
						class: 'cz-btn',
						onClick: function () {
							btn.disabled = true;
							CZ.clear(out).appendChild(
								h('div', { class: 'cz-muted' }, 'Checking DNS…')
							);
							CZ.api('settings/deliverability')
								.then(function (r) {
									CZ.clear(out);
									out.appendChild(
										h('div', { class: 'cz-muted' }, 'Checked ' + r.from)
									);
									r.checks.forEach(function (c) {
										out.appendChild(
											h(
												'div',
												{ class: 'cz-check is-' + c.status },
												h(
													'span',
													{
														class:
															'cz-pill cz-pill--' +
															({
																good: 'good',
																warn: 'warn',
																bad: 'bad'
															}[c.status] || 'neutral')
													},
													{
														good: 'OK',
														warn: 'Check',
														bad: 'Fix',
														unknown: '—'
													}[c.status]
												),
												h('strong', null, c.label),
												h('span', null, c.message),
												c.detail
													? h(
															'code',
															{ class: 'cz-check__detail' },
															c.detail
														)
													: null
											)
										);
									});
								})
								.catch(CZ.error)
								.then(function () {
									btn.disabled = false;
								});
						}
					},
					'Run check'
				);
				return h('div', null, btn, out);
			},
			uploads: function () {
				var out = h('div', { class: 'cz-checks' });
				var btn = h(
					'button',
					{
						type: 'button',
						class: 'cz-btn',
						onClick: function () {
							btn.disabled = true;
							CZ.clear(out).appendChild(h('div', { class: 'cz-muted' }, 'Testing…'));
							CZ.api('settings/uploads-health')
								.then(function (r) {
									CZ.clear(out).appendChild(
										h(
											'div',
											{ class: 'cz-check is-' + r.status },
											h(
												'span',
												{
													class:
														'cz-pill cz-pill--' +
														({ good: 'good', bad: 'bad' }[r.status] ||
															'warn')
												},
												{
													good: 'Private',
													bad: 'Exposed',
													unknown: 'Unknown'
												}[r.status]
											),
											h('span', null, r.message)
										)
									);
								})
								.catch(CZ.error)
								.then(function () {
									btn.disabled = false;
								});
						}
					},
					'Test now'
				);
				return h(
					'div',
					null,
					h(
						'div',
						{ class: 'cz-ctl__help' },
						'Files are stored with random names in a private folder (uploads/crizforms-private) and only served to logged-in staff. Archives and macro-enabled Office files are never accepted.'
					),
					btn,
					out
				);
			}
		};
		// Add-ons add their own custom rows.
		custom =
			CZ.hooks.applyFilters('settings.custom', custom, {
				h: h,
				state: state,
				set: function (path, value) {
					set(path, value);
				},
				get: function (path) {
					return get(path);
				},
				refresh: function () {
					render();
				}
			}) || custom;

		function render() {
			var q = search.value.trim().toLowerCase();
			var sections = schema(state.ctx);
			CZ.clear(nav);
			CZ.clear(content);
			var shown = 0;
			sections.forEach(function (sec) {
				var rows = sec.rows.filter(function (r) {
					if (r.show && !r.show(get)) {
						return false;
					}
					if (!q) {
						return true;
					}
					return (
						(
							sec.title +
							' ' +
							r.label +
							' ' +
							(r.help || '') +
							' ' +
							(r.keywords || '') +
							' ' +
							(r.key || '')
						)
							.toLowerCase()
							.indexOf(q) !== -1
					);
				});
				if (!rows.length) {
					return;
				}
				shown++;
				nav.appendChild(
					h(
						'a',
						{
							href: '#' + sec.id,
							class: 'cz-set-nav__link',
							onClick: function (e) {
								e.preventDefault();
								var target = document.getElementById('cz-sec-' + sec.id);
								if (target) {
									target.scrollIntoView({ behavior: 'smooth', block: 'start' });
								}
								history.replaceState(null, '', '#' + sec.id);
							}
						},
						sec.title
					)
				);
				content.appendChild(
					h(
						'section',
						{ class: 'cz-set-sec', id: 'cz-sec-' + sec.id },
						h('h2', { class: 'cz-set-sec__title' }, sec.title),
						sec.intro && !q ? h('p', { class: 'cz-set-sec__intro' }, sec.intro) : null,
						rows.map(function (r) {
							if (r.type === 'note') {
								return h(
									'div',
									{ class: 'cz-set-row' },
									h(
										'div',
										{ class: 'cz-set-row__label' },
										h('div', { class: 'cz-strong' }, r.label)
									),
									h('div', { class: 'cz-set-row__control cz-muted' }, r.text)
								);
							}
							return h(
								'div',
								{
									class:
										'cz-set-row' +
										(r.type === 'custom' ? ' cz-set-row--wide' : '')
								},
								h(
									'div',
									{ class: 'cz-set-row__label' },
									h('div', { class: 'cz-strong' }, r.label),
									r.help && r.type !== 'custom'
										? h('div', { class: 'cz-ctl__help' }, r.help)
										: null
								),
								h(
									'div',
									{ class: 'cz-set-row__control' },
									r.type === 'custom'
										? typeof custom[r.render] === 'function'
											? custom[r.render]()
											: h('span', { class: 'cz-muted' }, 'Not available.')
										: control(r)
								)
							);
						})
					)
				);
			});
			if (!shown) {
				content.appendChild(
					h(
						'div',
						{ class: 'cz-empty' },
						h('div', { class: 'cz-empty__title' }, 'No settings match “' + q + '”')
					)
				);
			}
		}

		function save() {
			saveBtn.disabled = true;
			savedLabel.textContent = 'Saving…';
			var payload = CZ.clone(state.data);
			// Secret fields (core and add-on): send null to keep the stored value, or the new value typed in.
			var secrets = [];
			schema(state.ctx).forEach(function (sec) {
				sec.rows.forEach(function (r) {
					if (r.type === 'secret' && r.key) {
						secrets.push(r.key);
					}
				});
			});
			secrets.forEach(function (path) {
				var parts = path.split('.');
				if (!payload[parts[0]]) {
					return;
				}
				payload[parts[0]][parts[1]] = Object.prototype.hasOwnProperty.call(
					state.secrets,
					path
				)
					? state.secrets[path]
					: null;
				delete payload[parts[0]][parts[1] + '_set'];
			});
			return CZ.api('settings', { method: 'POST', body: payload })
				.then(function (r) {
					state.data = r.settings;
					state.secrets = {};
					state.dirty = false;
					savedLabel.textContent = 'Saved';
					savedLabel.className = 'cz-saved';
					CZ.toast('Settings saved');
					render();
				})
				.catch(function (e) {
					savedLabel.textContent = 'Not saved';
					CZ.error(e);
				})
				.then(function () {
					saveBtn.disabled = false;
				});
		}

		CZ.keys({
			'mod+s': function () {
				save();
			},
			'/': function () {
				search.focus();
			}
		});

		window.addEventListener('beforeunload', function (e) {
			if (state.dirty) {
				e.preventDefault();
				e.returnValue = '';
			}
		});

		content.appendChild(h('div', { class: 'cz-loading' }, 'Loading settings…'));
		CZ.api('settings')
			.then(function (r) {
				state.data = r.settings;
				state.ctx = { akismet: r.akismet, defaults: r.defaults || {} };
				savedLabel.textContent = 'Saved';
				render();
				if (window.location.hash) {
					var target = document.getElementById('cz-sec-' + window.location.hash.slice(1));
					if (target) {
						target.scrollIntoView();
					}
				}
			})
			.catch(CZ.error);
	};
})();
