/**
 * Criz Forms phone taps (about 3 KB compressed). Runs on every page when tap counting or tap events are on.
 *
 * When a visitor taps a phone (tel:), text (sms:) or WhatsApp link, this script:
 * 1. tells Criz Forms, which adds the tap to this month's totals by channel. Nothing about
 *    the visitor is stored, only the totals;
 * 2. fires an event in the site's own Google tags (GA4, Tag Manager, Google Ads) when
 *    conversion tracking is on.
 *
 * It never blocks or delays the tap and stores nothing in the browser. A tap opens the
 * visitor's phone app; it doesn't prove the call was made.
 *
 * Buttons that dial without a link can call CrizFormsTaps.track( 'call', '+13135550100' ).
 */
(function () {
	'use strict';

	var cfg = window.CrizFormsTapsConfig || {};
	var TYPES = ['call', 'text', 'whatsapp'];
	var GA4 = { call: 'phone_tap', text: 'text_tap', whatsapp: 'whatsapp_tap' };
	// Type + number already handled on this page view (in memory only).
	var seen = {};

	function log() {
		if (cfg.debug && window.console) {
			window.console.info.apply(
				window.console,
				['[Criz Forms]'].concat([].slice.call(arguments))
			);
		}
	}

	/**
	 * Digits with an optional leading +, or '' when it isn't a plausible phone number.
	 * Stops at an extension, pause, query or second recipient: tel:+1-313-555-0100;ext=2.
	 */
	function clean(raw, international) {
		var s = String(raw || '');
		try {
			s = decodeURIComponent(s);
		} catch (e) {}
		s = s.split(/[;?,&#pPwW]/)[0];
		var plus = international || /^\s*\+/.test(s);
		var digits = s.replace(/\D/g, '');
		if (/^\s*00/.test(s) && !international) {
			digits = digits.slice(2);
			plus = true;
		}
		if (digits.length < 3 || digits.length > 15) {
			return '';
		}
		return (plus ? '+' : '') + digits;
	}

	function tap(type, raw, international) {
		var number = clean(raw, international);
		return number ? { type: type, number: number } : null;
	}

	/** { type, number } for a phone, text or WhatsApp link, else null. */
	function classify(href) {
		var h = String(href || '').trim();
		var lower = h.toLowerCase();
		var m;
		if (lower.indexOf('tel:') === 0) {
			return tap('call', h.slice(4));
		}
		if (lower.indexOf('sms:') === 0) {
			return tap('text', h.slice(4));
		}
		if (lower.indexOf('smsto:') === 0) {
			return tap('text', h.slice(6));
		}
		if (lower.indexOf('whatsapp:') === 0) {
			m = /[?&]phone=([^&#]*)/i.exec(h);
			return m ? tap('whatsapp', m[1], true) : null;
		}
		if (!/^(https?:)?\/\//i.test(h)) {
			return null;
		}
		var url;
		try {
			url = new URL(h, window.location.href);
		} catch (e) {
			return null;
		}
		var host = url.hostname.replace(/^www\./, '').toLowerCase();
		if (host === 'wa.me') {
			return tap('whatsapp', url.pathname.replace(/^\/+/, '').split('/')[0], true);
		}
		if (
			(host === 'api.whatsapp.com' || host === 'web.whatsapp.com') &&
			/^\/send/.test(url.pathname)
		) {
			return tap('whatsapp', url.searchParams.get('phone'), true);
		}
		return null;
	}

	var CLICK = {
		gclid: 'google_ads',
		gbraid: 'google_ads',
		wbraid: 'google_ads',
		msclkid: 'microsoft_ads',
		fbclid: 'meta',
		ttclid: 'tiktok',
		li_fat_id: 'linkedin',
		twclid: 'x'
	};
	var CLICK_SOURCE = {
		google_ads: 'google',
		microsoft_ads: 'bing',
		meta: 'facebook',
		tiktok: 'tiktok',
		linkedin: 'linkedin',
		x: 'x'
	};

	/**
	 * This page view's source, the same way the attribution script works it out: campaign tags,
	 * then an ad click, then an outside referrer. Click IDs themselves aren't sent, and the
	 * referrer is cut to its origin.
	 */
	function pageTouch() {
		var p = new URLSearchParams(window.location.search);
		var t = {
			source: (p.get('utm_source') || '').slice(0, 190),
			medium: (p.get('utm_medium') || '').slice(0, 190),
			campaign: (p.get('utm_campaign') || '').slice(0, 190),
			click_id_type: '',
			referrer: ''
		};
		for (var key in CLICK) {
			if (Object.prototype.hasOwnProperty.call(CLICK, key) && p.get(key)) {
				t.click_id_type = CLICK[key];
				break;
			}
		}
		var refHost = '';
		try {
			var ref = new URL(document.referrer);
			refHost = ref.hostname.replace(/^www\./, '').toLowerCase();
			if (
				refHost &&
				refHost !== window.location.hostname.replace(/^www\./, '').toLowerCase()
			) {
				t.referrer = ref.origin + '/';
			} else {
				refHost = '';
			}
		} catch (e) {}
		if (!t.source && t.click_id_type) {
			t.source = CLICK_SOURCE[t.click_id_type];
			if (t.click_id_type === 'google_ads' || t.click_id_type === 'microsoft_ads') {
				t.medium = t.medium || 'cpc';
			}
		}
		if (!t.source && refHost) {
			t.source = refHost;
			t.medium = 'referral';
		}
		return t;
	}

	function device() {
		try {
			return window.matchMedia && window.matchMedia('(pointer: coarse)').matches
				? 'mobile'
				: 'desktop';
		} catch (e) {
			return 'desktop';
		}
	}

	/** Add the tap to this month's totals in Criz Forms. */
	function count(t) {
		if (!cfg.count || !cfg.url) {
			return;
		}
		if (cfg.skip) {
			log(
				"Tap not counted: you're signed in as someone who manages Criz Forms. Test in a private window.",
				t
			);
			return;
		}
		var attr = null;
		if (window.CrizFormsAttribution) {
			try {
				var a = window.CrizFormsAttribution.get();
				attr = { first: a.first, last: a.last, current: a.current };
			} catch (e) {}
		} else if (cfg.attr) {
			// Site-wide tracking is off: only what this page view shows, and nothing is stored.
			attr = { current: pageTouch() };
		}
		var body = JSON.stringify({
			type: t.type,
			number: t.number,
			page: String(window.location.pathname || '/').slice(0, 190),
			device: device(),
			attr: attr
		});
		var sent = false;
		try {
			if (navigator.sendBeacon) {
				// text/plain needs no preflight; the server reads the raw body.
				sent = navigator.sendBeacon(
					cfg.url,
					new Blob([body], { type: 'text/plain;charset=UTF-8' })
				);
			}
		} catch (e) {}
		if (!sent && window.fetch) {
			try {
				window
					.fetch(cfg.url, {
						method: 'POST',
						body: body,
						keepalive: true,
						headers: { 'Content-Type': 'text/plain;charset=UTF-8' }
					})
					.catch(function () {});
			} catch (e) {}
		}
		log('tap sent to Criz Forms', t);
	}

	function hasGTM() {
		try {
			return (
				!!window.google_tag_manager &&
				Object.keys(window.google_tag_manager).some(function (k) {
					return /^GTM-/.test(k);
				})
			);
		} catch (e) {
			return false;
		}
	}

	/** Event in the site's own Google tags (same "Send to" rule as forms). */
	function fire(t) {
		if (!cfg.fire) {
			return;
		}
		var gtagFn = typeof window.gtag === 'function' ? window.gtag : null;
		var gtm = hasGTM();
		var mode = cfg.mode || 'auto';
		var useGtm = mode === 'gtm' || mode === 'both' || (mode === 'auto' && (gtm || !gtagFn));
		var useGtag = !!gtagFn && (mode === 'gtag' || mode === 'both' || (mode === 'auto' && !gtm));
		var ads = t.type === 'call' && cfg.ads ? cfg.ads : null;

		if (useGtm) {
			var data = {
				tap_type: t.type,
				phone_number: t.number,
				page: String(window.location.pathname || '/')
			};
			if (ads) {
				data.ads_send_to = ads.send_to;
			}
			var push = { event: cfg.gtm_event || 'crizforms_tap', crizforms: data };
			window.dataLayer = window.dataLayer || [];
			window.dataLayer.push(push);
			log('dataLayer.push', push);
		}
		if (useGtag) {
			var params = { tap_type: t.type, phone_number: t.number };
			gtagFn('event', GA4[t.type], params);
			log('gtag event', GA4[t.type], params);
			if (ads) {
				var conv = {};
				for (var k in ads) {
					if (Object.prototype.hasOwnProperty.call(ads, k)) {
						conv[k] = ads[k];
					}
				}
				gtagFn('event', 'conversion', conv);
				log('gtag Google Ads conversion', conv);
			}
		}
	}

	/** Count and report one tap. Returns false for unknown types, bad numbers and repeats. */
	function track(type, number) {
		if (TYPES.indexOf(type) === -1) {
			return false;
		}
		var t = tap(type, number, type === 'whatsapp');
		if (!t) {
			return false;
		}
		var key = t.type + '|' + t.number;
		if (seen[key]) {
			log('repeat tap on this page, not counted again', t);
			return false;
		}
		seen[key] = true;
		count(t);
		fire(t);
		return true;
	}

	function onClick(e) {
		if (e.type === 'auxclick' && e.button !== 1) {
			return;
		}
		var el = e.target;
		var link = el && el.closest ? el.closest('a[href]') : null;
		if (!link || link.hasAttribute('data-cz-no-track')) {
			return;
		}
		var t = classify(link.getAttribute('href'));
		if (t) {
			track(t.type, t.number);
		}
	}

	// Capture phase: runs even if the theme stops the click from bubbling. Never prevents it.
	document.addEventListener('click', onClick, true);
	document.addEventListener('auxclick', onClick, true);

	window.CrizFormsTaps = {
		track: track,
		classify: classify
	};
})();
