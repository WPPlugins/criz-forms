/**
 * Criz Forms attribution (~2 KB). Runs on every page so it can see where a visitor
 * landed, even if they reach the form three pages later.
 *
 * Records a first touch (kept for N days) and a last touch (the latest visit that
 * arrived with campaign tags, an ad click ID or an external referrer). Direct
 * visits never overwrite a real last touch.
 *
 * Respects consent: with consent mode "consent_api", nothing is stored until the
 * WP Consent API reports marketing consent. The form still sends what the current
 * page knows, so attribution degrades gracefully instead of disappearing.
 *
 * Add-ons extend what's sent with CrizFormsAttribution.extend( fn ).
 */
(function () {
	'use strict';

	var cfg = window.CrizFormsAttributionConfig || { days: 90, consent: 'always' };
	var FIRST = 'cz_attr_first';
	var LAST = 'cz_attr_last';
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

	function consentGiven() {
		if (cfg.consent !== 'consent_api') {
			return true;
		}
		try {
			return (
				typeof window.wp_has_consent === 'function' && !!window.wp_has_consent('marketing')
			);
		} catch (e) {
			return false;
		}
	}

	function storage() {
		try {
			var probe = '__cz';
			window.localStorage.setItem(probe, '1');
			window.localStorage.removeItem(probe);
			return window.localStorage;
		} catch (e) {
			return null;
		}
	}

	function read(key) {
		var s = storage();
		if (!s) {
			return null;
		}
		try {
			var item = JSON.parse(s.getItem(key) || 'null');
			if (!item) {
				return null;
			}
			if (item.exp && item.exp < Date.now()) {
				s.removeItem(key);
				return null;
			}
			return item.touch || null;
		} catch (e) {
			return null;
		}
	}

	function write(key, touch) {
		var s = storage();
		if (!s || !consentGiven()) {
			return;
		}
		try {
			s.setItem(
				key,
				JSON.stringify({ touch: touch, exp: Date.now() + (cfg.days || 90) * 864e5 })
			);
		} catch (e) {}
	}

	function host(url) {
		try {
			return new URL(url).hostname.replace(/^www\./, '').toLowerCase();
		} catch (e) {
			return '';
		}
	}

	/** What this page view tells us. */
	function currentTouch() {
		var p = new URLSearchParams(window.location.search);
		var t = {
			source: (p.get('utm_source') || '').slice(0, 190),
			medium: (p.get('utm_medium') || '').slice(0, 190),
			campaign: (p.get('utm_campaign') || '').slice(0, 190),
			term: (p.get('utm_term') || '').slice(0, 190),
			content: (p.get('utm_content') || '').slice(0, 190),
			id: (p.get('utm_id') || '').slice(0, 190),
			click_id_type: '',
			click_id: '',
			referrer: document.referrer || '',
			landing_page: window.location.href.slice(0, 2000),
			ts: Math.floor(Date.now() / 1000)
		};
		for (var key in CLICK) {
			if (Object.prototype.hasOwnProperty.call(CLICK, key) && p.get(key)) {
				t.click_id_type = CLICK[key];
				t.click_id = p.get(key).slice(0, 255);
				break;
			}
		}
		var refHost = host(t.referrer);
		var selfHost = window.location.hostname.replace(/^www\./, '').toLowerCase();
		var external = refHost && refHost !== selfHost;
		if (!external) {
			t.referrer = '';
		}
		if (!t.source && t.click_id_type) {
			t.source = CLICK_SOURCE[t.click_id_type];
			if (t.click_id_type === 'google_ads' || t.click_id_type === 'microsoft_ads') {
				t.medium = t.medium || 'cpc';
			}
		}
		if (!t.source && external) {
			t.source = refHost;
			t.medium = 'referral';
		}
		return t;
	}

	var now = currentTouch();

	function record() {
		if (now.source) {
			if (!read(FIRST)) {
				write(FIRST, now);
			}
			write(LAST, now);
		} else if (!read(FIRST)) {
			var direct = {};
			for (var k in now) {
				if (Object.prototype.hasOwnProperty.call(now, k)) {
					direct[k] = now[k];
				}
			}
			direct.source = '(direct)';
			direct.medium = '(none)';
			write(FIRST, direct);
			write(LAST, direct);
		}
	}

	record();

	// Consent granted later on this page view: store what we saw.
	document.addEventListener('wp_listen_for_consent_change', function () {
		if (consentGiven()) {
			record();
		}
	});

	// Add-ons (Criz Forms Pro's journey) add their own data to what the form sends.
	var extensions = [];

	window.CrizFormsAttribution = {
		get: function () {
			var data = {
				first: read(FIRST),
				last: read(LAST),
				current: now
			};
			extensions.forEach(function (fn) {
				try {
					fn(data);
				} catch (e) {}
			});
			return data;
		},
		current: currentTouch,
		/** Register fn( data ): add keys to the data sent with each form. */
		extend: function (fn) {
			if (typeof fn === 'function') {
				extensions.push(fn);
			}
		},
		/** Helpers for add-ons, so they follow the same consent and storage rules. */
		now: now,
		days: cfg.days || 90,
		consent: consentGiven,
		storage: storage
	};
})();
