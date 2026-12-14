/**
 * Criz Forms front end. No dependencies, no jQuery.
 *
 * - Inline validation as you type (after a field is first touched).
 * - Conditional logic (mirrors includes/class-conditions.php).
 * - Spam layers: fetches a fresh time-trap token + proof-of-work challenge when
 *   the form scrolls into view (cache-safe), solves the challenge in the background,
 *   and loads Turnstile / hCaptcha / reCAPTCHA lazily with automatic fallback.
 * - Submits with fetch(); without JavaScript the form still posts to admin-post.php.
 */
(function () {
	'use strict';

	var G = window.CrizFormsConfig || { rest: '', i18n: {} };

	/**
	 * REST URL that works with pretty and plain permalinks
	 * (plain ones look like "index.php?rest_route=/criz-forms/v1/", so the query joins with "&").
	 */
	function restUrl(route, query) {
		var url = G.rest + route;
		return query ? url + (url.indexOf('?') === -1 ? '?' : '&') + query : url;
	}
	var T = G.i18n || {};
	var PROVIDER_TIMEOUT = 8000;

	function t(key, fallback) {
		return T[key] || fallback || '';
	}

	function fmt(str, value) {
		return String(str || '').replace('%s', value);
	}

	function delay(ms) {
		return new Promise(function (resolve) {
			setTimeout(resolve, ms);
		});
	}

	/**
	 * Addresses typed into one box (the Address field): the same rules as the server's
	 * CrizForms\Address (class-address.php), which has the final say. Exposed as CrizForms.address.
	 */
	var Address = (function () {
		var STATES = {
			AL: 'Alabama',
			AK: 'Alaska',
			AZ: 'Arizona',
			AR: 'Arkansas',
			CA: 'California',
			CO: 'Colorado',
			CT: 'Connecticut',
			DE: 'Delaware',
			DC: 'District of Columbia',
			FL: 'Florida',
			GA: 'Georgia',
			HI: 'Hawaii',
			ID: 'Idaho',
			IL: 'Illinois',
			IN: 'Indiana',
			IA: 'Iowa',
			KS: 'Kansas',
			KY: 'Kentucky',
			LA: 'Louisiana',
			ME: 'Maine',
			MD: 'Maryland',
			MA: 'Massachusetts',
			MI: 'Michigan',
			MN: 'Minnesota',
			MS: 'Mississippi',
			MO: 'Missouri',
			MT: 'Montana',
			NE: 'Nebraska',
			NV: 'Nevada',
			NH: 'New Hampshire',
			NJ: 'New Jersey',
			NM: 'New Mexico',
			NY: 'New York',
			NC: 'North Carolina',
			ND: 'North Dakota',
			OH: 'Ohio',
			OK: 'Oklahoma',
			OR: 'Oregon',
			PA: 'Pennsylvania',
			RI: 'Rhode Island',
			SC: 'South Carolina',
			SD: 'South Dakota',
			TN: 'Tennessee',
			TX: 'Texas',
			UT: 'Utah',
			VT: 'Vermont',
			VA: 'Virginia',
			WA: 'Washington',
			WV: 'West Virginia',
			WI: 'Wisconsin',
			WY: 'Wyoming',
			PR: 'Puerto Rico',
			VI: 'Virgin Islands',
			GU: 'Guam',
			AS: 'American Samoa',
			MP: 'Northern Mariana Islands',
			AA: 'Armed Forces Americas',
			AE: 'Armed Forces Europe',
			AP: 'Armed Forces Pacific'
		};
		var SUFFIXES = [
			'aly',
			'alley',
			'ave',
			'av',
			'avenue',
			'bnd',
			'bend',
			'blvd',
			'boulevard',
			'byp',
			'bypass',
			'cir',
			'circle',
			'ct',
			'court',
			'cv',
			'cove',
			'dr',
			'drive',
			'expy',
			'expressway',
			'fwy',
			'freeway',
			'hwy',
			'highway',
			'holw',
			'hollow',
			'hts',
			'heights',
			'ln',
			'lane',
			'loop',
			'mnr',
			'manor',
			'pass',
			'path',
			'pike',
			'pkwy',
			'parkway',
			'pl',
			'place',
			'plz',
			'plaza',
			'pt',
			'point',
			'rd',
			'road',
			'row',
			'run',
			'sq',
			'square',
			'st',
			'street',
			'ter',
			'terrace',
			'tpke',
			'turnpike',
			'trl',
			'trail',
			'way',
			'xing',
			'crossing'
		].join('|');
		var UNITS =
			'apt|apartment|unit|ste|suite|fl|floor|rm|room|bldg|building|lot|spc|space|trlr|trailer|dept|department|ofc|office';
		var UNIT_VALUE = '(?:[A-Za-z]?\\d[A-Za-z0-9\\-]*|[A-Za-z])';
		var DIRECTIONS = 'n|s|e|w|ne|nw|se|sw|north|south|east|west';
		var BOX =
			'(?:p\\.?\\s*o\\.?\\s*box|post\\s+office\\s+box|box|r\\.?\\s*r\\.?|rural\\s+route|h\\.?\\s*c\\.?|highway\\s+contract)';
		var NAMES = Object.keys(STATES).sort(function (a, b) {
			return STATES[b].length - STATES[a].length;
		});

		function esc(str) {
			return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
		}
		function trimEnd(str) {
			return str.replace(/[ ,\t]+$/, '');
		}
		function tidy(text) {
			var s = text == null ? '' : String(text);
			s = s.replace(/\s*[\r\n]+\s*/g, ', ');
			s = s.replace(/[ \t]+/g, ' ');
			s = s.replace(/\s*,[\s,]*/g, ', ');
			return s.replace(/^[ ,\t]+|[ ,\t]+$/g, '');
		}
		function hasNumber(line) {
			return /^(?:\d+[A-Za-z]?(?:[-\/]\d+[A-Za-z]?)?|[NSEW]\d+\s?[NSEW]\d+)\s+\S/i.test(
				String(line).trim()
			);
		}
		function isBox(line) {
			return new RegExp('^' + BOX + '\\s*#?\\s*\\d', 'i').test(String(line).trim());
		}
		function isUnit(seg) {
			return new RegExp(
				'^(?:(?:' + UNITS + ')\\.?\\s*#?\\s*|#\\s*)' + UNIT_VALUE + '$',
				'i'
			).test(String(seg).trim());
		}
		function splitCity(s) {
			var words = s.trim().split(/\s+/);
			var m;
			if (
				isBox(s) &&
				(m = new RegExp(
					'^(' + BOX + '\\s*#?\\s*\\d+[A-Za-z0-9\\-]*(?:\\s+box\\s+\\d+)?)\\s+(\\S.*)$',
					'i'
				).exec(s))
			) {
				return [m[1], m[2]];
			}
			var n = words.length;
			var cut = -1;
			for (var i = 2; i < n - 1; i++) {
				if (new RegExp('^(?:' + SUFFIXES + ')\\.?$', 'i').test(words[i])) {
					cut = i;
					break;
				}
			}
			if (cut < 0) {
				return null;
			}
			var j = cut + 1;
			if (j < n - 1 && new RegExp('^(?:' + DIRECTIONS + ')\\.?$', 'i').test(words[j])) {
				j++;
			}
			if (j < n - 1 && new RegExp('^#' + UNIT_VALUE + '$').test(words[j])) {
				j++;
			} else if (
				j < n - 2 &&
				new RegExp('^(?:' + UNITS + ')\\.?$', 'i').test(words[j]) &&
				new RegExp('^#?' + UNIT_VALUE + '$').test(words[j + 1])
			) {
				j += 2;
			}
			return [words.slice(0, j).join(' '), words.slice(j).join(' ')];
		}
		function likelyHasCity(street) {
			var words = street.trim().split(/\s+/);
			var n = words.length;
			if (
				n < 3 ||
				new RegExp('^(?:' + SUFFIXES + '|' + DIRECTIONS + ')\\.?$', 'i').test(words[n - 1])
			) {
				return false;
			}
			return n > 3 || !new RegExp('^(?:' + DIRECTIONS + ')\\.?$', 'i').test(words[1]);
		}

		function parse(text) {
			var p = {
				street: '',
				unit: '',
				city: '',
				state: '',
				zip: '',
				country: '',
				split: true
			};
			var s = tidy(text);
			if (s === '') {
				return p;
			}
			s = s.replace(/[\s,]+(?:u\.?s\.?a?\.?|united\s+states(?:\s+of\s+america)?)$/i, '');
			var m = /(^|[\s,])(\d{5})(?:-?(\d{4}))?$/.exec(s);
			if (m) {
				p.zip = m[2] + (m[3] ? '-' + m[3] : '');
				s = trimEnd(s.slice(0, m.index));
			}
			for (var i = 0; i < NAMES.length; i++) {
				var re = new RegExp('(^|[\\s,])' + esc(STATES[NAMES[i]]) + '\\.?$', 'i');
				var mm = re.exec(s);
				if (mm) {
					p.state = NAMES[i];
					s = trimEnd(s.slice(0, mm.index));
					break;
				}
			}
			if (!p.state) {
				var c = /(^|[\s,])([A-Za-z]{2})\.?$/.exec(s);
				if (c) {
					var code = c[2].toUpperCase();
					var comma =
						c[0].indexOf(',') !== -1 || /,\s*$/.test(s.slice(0, c.index + c[1].length));
					if (STATES[code] && (/^[A-Z]{2}$/.test(c[2]) || p.zip || comma)) {
						p.state = code;
						s = trimEnd(s.slice(0, c.index));
					}
				}
			}
			if (p.zip || p.state) {
				p.country = 'US';
			}
			var segs = s
				.split(',')
				.map(function (x) {
					return x.trim();
				})
				.filter(Boolean);
			if (!segs.length) {
				return p;
			}
			if (segs.length > 1) {
				p.city = segs.pop();
				if (isUnit(p.city)) {
					segs.push(p.city);
					p.city = '';
				}
			} else if (!hasNumber(segs[0]) && !isBox(segs[0]) && p.country === 'US') {
				p.city = segs[0];
				return p;
			} else {
				var one = splitCity(segs[0]);
				if (one === null) {
					p.split = false;
				} else {
					segs = [one[0]];
					p.city = one[1];
				}
			}
			var si = 0;
			for (var k = 0; k < segs.length; k++) {
				if (hasNumber(segs[k]) || isBox(segs[k])) {
					si = k;
					break;
				}
			}
			var street = segs[si];
			var extra = segs.slice(0, si).concat(segs.slice(si + 1));
			var u = new RegExp(
				'^(.*\\S)\\s+((?:(?:' + UNITS + ')\\.?\\s*#?\\s*|#\\s*)' + UNIT_VALUE + ')$',
				'i'
			).exec(street);
			if (u && !isBox(street)) {
				street = u[1];
				extra.unshift(u[2]);
			}
			p.street = street;
			p.unit = extra.join(', ');
			return p;
		}

		function missing(text) {
			var p = parse(text);
			var miss = [];
			if (p.street.trim() === '') {
				miss.push('street');
			} else if (!hasNumber(p.street) && !isBox(p.street)) {
				miss.push('number');
			}
			if (p.city === '' && (p.split || !likelyHasCity(p.street))) {
				miss.push('city');
			}
			if (p.state === '') {
				miss.push('state');
			}
			if (p.zip === '') {
				miss.push('zip');
			}
			return miss;
		}

		function message(text) {
			var miss = missing(text);
			if (!miss.length) {
				return '';
			}
			var has = function (k) {
				return miss.indexOf(k) !== -1;
			};
			if ((has('street') || has('number')) && has('state') && has('zip')) {
				return t(
					'addressFull',
					'Please enter your full address: street, city, state and ZIP code.'
				);
			}
			var names = {
				street: t('addressStreet', 'street address'),
				number: t('addressNumber', 'street number'),
				city: t('addressCity', 'city'),
				state: t('addressState', 'state'),
				zip: t('addressZip', 'ZIP code')
			};
			var list = miss.map(function (k) {
				return names[k];
			});
			var last = list.pop();
			var joined = list.length
				? t('listAnd', '%1$s and %2$s')
						.replace('%1$s', list.join(t('listSep', ', ')))
						.replace('%2$s', last)
				: last;
			return fmt(t('addressAdd', 'Add your %s.'), joined);
		}

		return { parse: parse, missing: missing, message: message, tidy: tidy };
	})();

	/** Resolve with the promise's value, or with null after ms. */
	function withTimeout(promise, ms) {
		return Promise.race([
			Promise.resolve(promise).catch(function () {
				return null;
			}),
			delay(ms).then(function () {
				return null;
			})
		]);
	}

	/* ---------------------------------------------------------------------
	 * Conditional logic — keep in sync with class-conditions.php
	 * ------------------------------------------------------------------- */

	function evalRule(rule, values) {
		var target = String(rule.value == null ? '' : rule.value)
			.trim()
			.toLowerCase();
		var actual = values[rule.field];
		var list = (Array.isArray(actual) ? actual : [actual])
			.map(function (v) {
				return String(v == null ? '' : v)
					.trim()
					.toLowerCase();
			})
			.filter(function (v) {
				return v.length > 0;
			});
		var joined = list.join(', ');
		switch (rule.op) {
			case 'empty':
				return list.length === 0;
			case 'not_empty':
				return list.length > 0;
			case 'is':
				return list.indexOf(target) !== -1 || (list.length === 0 && target === '');
			case 'is_not':
				return list.indexOf(target) === -1;
			case 'contains':
				return target !== '' && joined.indexOf(target) !== -1;
			case 'not_contains':
				return target === '' || joined.indexOf(target) === -1;
			case 'starts_with':
				return target !== '' && joined.indexOf(target) === 0;
			case 'ends_with':
				return target !== '' && joined.slice(-target.length) === target;
			case 'gt':
				return (
					joined !== '' &&
					!isNaN(joined) &&
					!isNaN(target) &&
					target !== '' &&
					parseFloat(joined) > parseFloat(target)
				);
			case 'lt':
				return (
					joined !== '' &&
					!isNaN(joined) &&
					!isNaN(target) &&
					target !== '' &&
					parseFloat(joined) < parseFloat(target)
				);
		}
		return false;
	}

	function evalGroup(group, values, depth) {
		var rules = (group && group.rules) || [];
		if (!rules.length) {
			return true;
		}
		var any = group.logic === 'any';
		for (var i = 0; i < rules.length; i++) {
			var r = rules[i];
			var ok = r.rules && depth < 3 ? evalGroup(r, values, depth + 1) : evalRule(r, values);
			if (any && ok) {
				return true;
			}
			if (!any && !ok) {
				return false;
			}
		}
		return !any;
	}

	function fieldVisible(field, values) {
		var c = field.conditions;
		if (!c || !c.rules || !c.rules.length) {
			return true;
		}
		var result = evalGroup(c, values, 0);
		return c.action === 'hide' ? !result : result;
	}

	/* ---------------------------------------------------------------------
	 * Proof-of-work
	 * ------------------------------------------------------------------- */

	function hex(buffer) {
		var bytes = new Uint8Array(buffer);
		var out = '';
		for (var i = 0; i < bytes.length; i++) {
			out += (bytes[i] < 16 ? '0' : '') + bytes[i].toString(16);
		}
		return out;
	}

	function solve(ch) {
		if (!ch || !window.crypto || !window.crypto.subtle || !window.TextEncoder) {
			return Promise.resolve(null);
		}
		var enc = new TextEncoder();
		var n = 0;
		function step() {
			var batch = [];
			var start = n;
			for (var i = 0; i < 200 && n <= ch.maxnumber; i++, n++) {
				batch.push(window.crypto.subtle.digest('SHA-256', enc.encode(ch.salt + n)));
			}
			return Promise.all(batch).then(function (hashes) {
				for (var j = 0; j < hashes.length; j++) {
					if (hex(hashes[j]) === ch.challenge) {
						return {
							algorithm: ch.algorithm,
							challenge: ch.challenge,
							number: start + j,
							salt: ch.salt,
							signature: ch.signature
						};
					}
				}
				if (n > ch.maxnumber) {
					return null;
				}
				return delay(0).then(step);
			});
		}
		return step();
	}

	/* ---------------------------------------------------------------------
	 * CAPTCHA providers (loaded lazily, with fallback)
	 * ------------------------------------------------------------------- */

	var scriptCache = {};

	function loadScript(src) {
		if (scriptCache[src]) {
			return scriptCache[src];
		}
		scriptCache[src] = new Promise(function (resolve, reject) {
			var s = document.createElement('script');
			s.src = src;
			s.async = true;
			s.defer = true;
			s.onload = resolve;
			s.onerror = reject;
			document.head.appendChild(s);
		});
		return scriptCache[src];
	}

	function waitFor(test, ms) {
		var end = Date.now() + ms;
		return new Promise(function (resolve, reject) {
			(function poll() {
				if (test()) {
					return resolve();
				}
				if (Date.now() > end) {
					return reject(new Error('timeout'));
				}
				setTimeout(poll, 50);
			})();
		});
	}

	/* ---------------------------------------------------------------------
	 * Form controller
	 * ------------------------------------------------------------------- */

	function CrizForm(form) {
		this.form = form;
		this.wrap = form.closest('.cz') || form.parentNode;
		try {
			this.cfg = JSON.parse(form.getAttribute('data-cz-config') || '{}');
		} catch (e) {
			this.cfg = {};
		}
		this.fields = this.cfg.fields || [];
		this.dirty = {};
		this.busy = false;
		this.warm = false;
		this.tokenReady = null;
		this.powReady = null;
		this.providerState = '';
		this.providerToken = '';
		this.status = form.querySelector('.cz-status');
		this.notice = form.querySelector('.cz-notice');
		this.button = form.querySelector('.cz-submit');
		this.buttonLabel = this.button ? this.button.querySelector('.cz-submit__label') : null;
		this.originalLabel = this.buttonLabel ? this.buttonLabel.textContent : '';

		this.prefill();
		this.bind();
		this.cf7Events();
		this.applyConditions();
		this.observe();
		form.setAttribute('data-cz-ready', '1');
		instances.push(this);
		for (var i = 0; i < readyFns.length; i++) {
			try {
				readyFns[i](this);
			} catch (e) {}
		}
	}

	var instances = [];
	var readyFns = [];

	/**
	 * Run fn for every form on the page, now and as forms appear (add-ons such as Pro's steps).
	 * fn gets the form object: .form, .fields, .wrapperFor(), .controls(), .check(), .setError(),
	 * .validateField(), .showNotice(), .hideNotice(), .say(), .emit().
	 */
	function onReady(fn) {
		if (typeof fn !== 'function') {
			return;
		}
		readyFns.push(fn);
		for (var i = 0; i < instances.length; i++) {
			try {
				fn(instances[i]);
			} catch (e) {}
		}
	}

	CrizForm.prototype.hidden = function (name, value) {
		var el = this.form.querySelector('input[name="' + name + '"]');
		if (el && value !== undefined) {
			el.value = value;
		}
		return el;
	};

	/** A hidden value from an add-on. Names must start with _cz_ so they can't overwrite answers. */
	CrizForm.prototype.extraField = function (name, value) {
		var reserved = [
			'_cz_form',
			'_cz_token',
			'_cz_pow',
			'_cz_attr',
			'_cz_provider_token',
			'_cz_provider_state',
			'_cz_return'
		];
		if (!/^_cz_[a-z0-9_]{1,30}$/.test(String(name)) || reserved.indexOf(name) !== -1) {
			return;
		}
		var el = this.hidden(name);
		if (!el) {
			el = document.createElement('input');
			el.type = 'hidden';
			el.name = name;
			this.form.appendChild(el);
		}
		el.value = String(value == null ? '' : value).slice(0, 2000);
	};

	CrizForm.prototype.wrapperFor = function (name) {
		return this.form.querySelector('[data-cz-field="' + name + '"]');
	};

	CrizForm.prototype.controls = function (name) {
		return this.form.querySelectorAll(
			'[name="cz[' +
				name +
				']"], [name="cz[' +
				name +
				'][]"], [name="cz_file_' +
				name +
				'[]"]'
		);
	};

	/** Fields whose default is {query:param} take their value from the URL. */
	CrizForm.prototype.prefill = function () {
		var params = new URLSearchParams(window.location.search);
		var inputs = this.form.querySelectorAll('[data-cz-query]');
		for (var i = 0; i < inputs.length; i++) {
			var v = params.get(inputs[i].getAttribute('data-cz-query'));
			if (v && !inputs[i].value) {
				inputs[i].value = v.slice(0, 500);
				if (inputs[i].type !== 'hidden') {
					inputs[i].dispatchEvent(new Event('change', { bubbles: true }));
				}
			}
		}
	};

	CrizForm.prototype.value = function (field) {
		var els = this.controls(field.name);
		if (!els.length) {
			return field.type === 'checkbox' ? [] : '';
		}
		if (field.type === 'checkbox') {
			var out = [];
			for (var i = 0; i < els.length; i++) {
				if (els[i].checked) {
					out.push(els[i].value);
				}
			}
			return out;
		}
		if (field.type === 'radio') {
			for (var j = 0; j < els.length; j++) {
				if (els[j].checked) {
					return els[j].value;
				}
			}
			return '';
		}
		if (field.type === 'consent') {
			return els[0].checked ? '1' : '';
		}
		if (field.type === 'file') {
			return els[0].files ? Array.prototype.slice.call(els[0].files) : [];
		}
		return els[0].value;
	};

	CrizForm.prototype.values = function () {
		var values = {};
		for (var i = 0; i < this.fields.length; i++) {
			var f = this.fields[i];
			if (f.type !== 'html' && f.type !== 'file' && !f.layout) {
				values[f.name] = this.value(f);
			}
		}
		return values;
	};

	CrizForm.prototype.applyConditions = function () {
		var values = this.values();
		for (var i = 0; i < this.fields.length; i++) {
			var f = this.fields[i];
			var visible = fieldVisible(f, values);
			if (!visible) {
				values[f.name] = f.type === 'checkbox' ? [] : '';
			}
			var wrap = this.wrapperFor(f.name);
			if (!wrap || f.type === 'hidden') {
				continue;
			}
			var wasHidden = wrap.hasAttribute('hidden');
			if (visible === wasHidden) {
				if (visible) {
					wrap.removeAttribute('hidden');
				} else {
					wrap.setAttribute('hidden', '');
					this.setError(f.name, '');
				}
			}
			// Disabled controls are excluded from the submission, like the server expects.
			var els = this.controls(f.name);
			for (var j = 0; j < els.length; j++) {
				els[j].disabled = !visible;
			}
		}
	};

	CrizForm.prototype.fieldByName = function (name) {
		for (var i = 0; i < this.fields.length; i++) {
			if (this.fields[i].name === name) {
				return this.fields[i];
			}
		}
		return null;
	};

	/** Returns an error message, or '' when valid. Mirrors class-validator.php. */
	CrizForm.prototype.check = function (f) {
		var wrap = this.wrapperFor(f.name);
		if (
			f.type === 'html' ||
			f.type === 'hidden' ||
			f.layout ||
			(wrap && wrap.hasAttribute('hidden'))
		) {
			return '';
		}
		var v = this.value(f);
		var empty = Array.isArray(v) ? v.length === 0 : String(v).trim() === '';
		if (empty) {
			if (!f.required) {
				return '';
			}
			if (f.type === 'consent') {
				return t('consent', 'Please tick this box to continue.');
			}
			return ['select', 'radio', 'checkbox'].indexOf(f.type) !== -1
				? t('choose', 'Please choose an option.')
				: t('required', 'This field is required.');
		}
		if (f.type === 'file') {
			var maxFiles = f.multiple ? f.max_files || 5 : 1;
			if (v.length > maxFiles) {
				return fmt(t('fileCount', 'Please attach no more than %s files.'), maxFiles);
			}
			var allowed = String(f.accept || '')
				.replace(/\./g, '')
				.split(',')
				.map(function (s) {
					return s.trim();
				})
				.filter(Boolean);
			for (var i = 0; i < v.length; i++) {
				var ext = (v[i].name.split('.').pop() || '').toLowerCase();
				if (allowed.length && allowed.indexOf(ext) === -1) {
					return fmt(t('fileType', 'Allowed file types: %s.'), allowed.join(', '));
				}
				if (f.max_size_mb && v[i].size > f.max_size_mb * 1048576) {
					return fmt(t('fileSize', 'Files must be smaller than %s MB.'), f.max_size_mb);
				}
			}
			return '';
		}
		var s = String(v).trim();
		if (f.maxlength && s.length > f.maxlength) {
			return fmt(t('maxlength', 'Please keep this under %s characters.'), f.maxlength);
		}
		switch (f.type) {
			case 'email':
				if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(s)) {
					return t('email', 'Please enter a valid email address.');
				}
				break;
			case 'url':
				if (!/^https?:\/\/[^\s.]+\.[^\s]{2,}/i.test(s)) {
					return t('url', 'Please enter a valid web address, starting with https://.');
				}
				break;
			case 'tel':
				if (!/^[0-9+().\-\s\/x]{5,30}$/i.test(s) || (s.match(/\d/g) || []).length < 5) {
					return t('tel', 'Please enter a valid phone number.');
				}
				break;
			case 'address':
				if (f.complete !== false) {
					var addressMessage = Address.message(s);
					if (addressMessage) {
						return addressMessage;
					}
				}
				break;
			case 'number':
				if (isNaN(s)) {
					return t('number', 'Please enter a number.');
				}
				if (f.min !== '' && f.min != null && parseFloat(s) < parseFloat(f.min)) {
					return fmt(t('min', 'Please enter %s or more.'), f.min);
				}
				if (f.max !== '' && f.max != null && parseFloat(s) > parseFloat(f.max)) {
					return fmt(t('max', 'Please enter %s or less.'), f.max);
				}
				break;
		}
		return '';
	};

	CrizForm.prototype.setError = function (name, message) {
		var wrap = this.wrapperFor(name);
		if (!wrap) {
			return;
		}
		var err = wrap.querySelector('.cz-error');
		if (err) {
			err.textContent = message || '';
		}
		wrap.classList.toggle('cz-has-error', !!message);
		var els = this.controls(name);
		for (var i = 0; i < els.length; i++) {
			if (message) {
				els[i].setAttribute('aria-invalid', 'true');
			} else {
				els[i].removeAttribute('aria-invalid');
			}
		}
	};

	CrizForm.prototype.validateField = function (name) {
		var f = this.fieldByName(name);
		if (!f) {
			return '';
		}
		var msg = this.check(f);
		this.setError(name, msg);
		return msg;
	};

	CrizForm.prototype.validateAll = function () {
		var bad = [];
		for (var i = 0; i < this.fields.length; i++) {
			var f = this.fields[i];
			var msg = this.check(f);
			this.setError(f.name, msg);
			if (msg) {
				bad.push({ field: f, message: msg });
			}
		}
		return bad;
	};

	CrizForm.prototype.showNotice = function (errors, heading) {
		if (!this.notice) {
			return;
		}
		this.notice.textContent = '';
		var p = document.createElement('p');
		p.textContent = heading || t('summary', 'Please fix the highlighted fields.');
		this.notice.appendChild(p);
		if (errors && errors.length) {
			var ul = document.createElement('ul');
			for (var i = 0; i < errors.length; i++) {
				var li = document.createElement('li');
				var ctrl = this.controls(errors[i].field.name)[0];
				var a = document.createElement('a');
				a.href = ctrl && ctrl.id ? '#' + ctrl.id : '#';
				a.textContent =
					(errors[i].field.label || errors[i].field.name) + ': ' + errors[i].message;
				a.addEventListener(
					'click',
					(function (id) {
						return function (e) {
							var el = id && document.getElementById(id);
							if (el) {
								e.preventDefault();
								el.focus();
							}
						};
					})(ctrl && ctrl.id)
				);
				li.appendChild(a);
				ul.appendChild(li);
			}
			this.notice.appendChild(ul);
		}
		this.notice.removeAttribute('hidden');
	};

	CrizForm.prototype.hideNotice = function () {
		if (this.notice) {
			this.notice.setAttribute('hidden', '');
			this.notice.textContent = '';
		}
	};

	CrizForm.prototype.bind = function () {
		var self = this;
		var form = this.form;

		form.addEventListener('input', function (e) {
			var name = self.nameOf(e.target);
			if (!name) {
				return;
			}
			self.dirty[name] = true;
			self.applyConditions();
			var wrap = self.wrapperFor(name);
			if (wrap && wrap.classList.contains('cz-has-error')) {
				self.validateField(name);
			}
		});

		form.addEventListener('change', function (e) {
			var name = self.nameOf(e.target);
			if (!name) {
				return;
			}
			self.dirty[name] = true;
			self.applyConditions();
			var type = (self.fieldByName(name) || {}).type;
			if (['select', 'radio', 'checkbox', 'consent', 'file', 'date'].indexOf(type) !== -1) {
				self.validateField(name);
			}
		});

		form.addEventListener('focusout', function (e) {
			var name = self.nameOf(e.target);
			if (name && self.dirty[name]) {
				self.validateField(name);
			}
		});

		form.addEventListener('focusin', function () {
			self.warmup();
		});

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			self.submit();
		});
	};

	CrizForm.prototype.nameOf = function (el) {
		var n = el && el.name ? el.name : '';
		var m = n.match(/^cz\[([^\]]+)\]/) || n.match(/^cz_file_(.+)\[\]$/);
		return m ? m[1] : '';
	};

	/** Start spam checks when the form is about to be seen (not on page load). */
	CrizForm.prototype.observe = function () {
		var self = this;
		// A form that isn't taking entries yet is hidden: ask the server now whether it has opened.
		if (this.form.hasAttribute('data-cz-closed')) {
			this.warmup();
			return;
		}
		if (!('IntersectionObserver' in window)) {
			setTimeout(function () {
				self.warmup();
			}, 1500);
			return;
		}
		var io = new IntersectionObserver(
			function (entries) {
				if (
					entries.some(function (en) {
						return en.isIntersecting;
					})
				) {
					io.disconnect();
					self.warmup();
				}
			},
			{ rootMargin: '300px' }
		);
		io.observe(this.form);
	};

	/** Show the form, or the reason it isn't taking entries (from the server: open, not_yet, closed, full). */
	CrizForm.prototype.availability = function (state, message) {
		if (!state) {
			return;
		}
		var box = this.wrap.querySelector('.cz-closed');
		if (state === 'open') {
			if (this.form.hidden) {
				this.form.hidden = false;
				this.form.removeAttribute('data-cz-closed');
				this.applyConditions();
			}
			if (box && box.parentNode) {
				box.parentNode.removeChild(box);
			}
			return;
		}
		if (!box) {
			box = document.createElement('div');
			box.className = 'cz-closed';
			box.setAttribute('role', 'status');
			this.wrap.insertBefore(box, this.form);
		}
		box.textContent = message || '';
		this.form.hidden = true;
	};

	CrizForm.prototype.warmup = function () {
		if (this.warm) {
			return;
		}
		this.warm = true;
		var self = this;

		if (this.cfg.preview) {
			this.tokenReady = Promise.resolve(true);
			this.powReady = Promise.resolve(true);
			return;
		}

		// POST, because some hosts cache GET API responses (WP Engine: 10 minutes), which would give
		// every visitor the same token and hide a form opening or closing.
		var tokenBody = new FormData();
		tokenBody.append('form', this.cfg.id);
		this.tokenReady = fetch(restUrl('token'), {
			method: 'POST',
			body: tokenBody,
			credentials: 'same-origin',
			cache: 'no-store'
		})
			.then(function (r) {
				return r.ok ? r.json() : null;
			})
			.then(function (data) {
				if (!data) {
					return false;
				}
				self.hidden('_cz_token', data.token || '');
				self.availability(data.state, data.message);
				if (data.pow) {
					self.powReady = solve(data.pow).then(function (solution) {
						if (solution) {
							self.hidden('_cz_pow', JSON.stringify(solution));
						}
						return !!solution;
					});
				}
				return true;
			})
			.catch(function () {
				return false;
			});

		if (this.cfg.provider) {
			this.loadProvider();
		}
	};

	CrizForm.prototype.setProvider = function (state, token) {
		this.providerState = state;
		this.providerToken = token || '';
		this.hidden('_cz_provider_state', state);
		this.hidden('_cz_provider_token', this.providerToken);
	};

	CrizForm.prototype.loadProvider = function () {
		var self = this;
		var p = this.cfg.provider;
		var box = this.form.querySelector('.cz-captcha');
		var unavailable = function () {
			if (!self.providerToken) {
				self.setProvider('unavailable', '');
			}
		};
		var timer = setTimeout(unavailable, PROVIDER_TIMEOUT);
		var done = function () {
			clearTimeout(timer);
		};
		var cb = {
			callback: function (token) {
				done();
				self.setProvider('ok', token);
			},
			'error-callback': function () {
				done();
				unavailable();
			},
			'expired-callback': function () {
				self.setProvider('', '');
			}
		};

		if (p.name === 'turnstile') {
			loadScript('https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit')
				.then(function () {
					return waitFor(function () {
						return window.turnstile && window.turnstile.render;
					}, 4000);
				})
				.then(function () {
					self.widget = window.turnstile.render(box, {
						sitekey: p.sitekey,
						appearance: 'interaction-only',
						callback: cb.callback,
						'error-callback': cb['error-callback'],
						'expired-callback': cb['expired-callback'],
						'timeout-callback': cb['error-callback']
					});
				})
				.catch(function () {
					done();
					unavailable();
				});
		} else if (p.name === 'hcaptcha') {
			loadScript('https://js.hcaptcha.com/1/api.js?render=explicit')
				.then(function () {
					return waitFor(function () {
						return window.hcaptcha && window.hcaptcha.render;
					}, 4000);
				})
				.then(function () {
					self.widget = window.hcaptcha.render(box, {
						sitekey: p.sitekey,
						callback: cb.callback,
						'error-callback': cb['error-callback'],
						'expired-callback': cb['expired-callback']
					});
				})
				.catch(function () {
					done();
					unavailable();
				});
		} else if (p.name === 'recaptcha') {
			loadScript(
				'https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent(p.sitekey)
			)
				.then(function () {
					return waitFor(function () {
						return window.grecaptcha && window.grecaptcha.execute;
					}, 4000);
				})
				.then(function () {
					done();
					self.providerState = 'ready';
				})
				.catch(function () {
					done();
					unavailable();
				});
		}
	};

	/** Make sure we have a provider token, or fall back. */
	CrizForm.prototype.providerToken_ = function () {
		var self = this;
		var p = this.cfg.provider;
		if (!p || this.providerToken || this.providerState === 'unavailable') {
			return Promise.resolve();
		}
		if (p.name === 'recaptcha') {
			if (!window.grecaptcha || !window.grecaptcha.execute) {
				self.setProvider('unavailable', '');
				return Promise.resolve();
			}
			return withTimeout(
				new Promise(function (resolve) {
					window.grecaptcha.ready(function () {
						window.grecaptcha
							.execute(p.sitekey, { action: 'submit' })
							.then(resolve, function () {
								resolve(null);
							});
					});
				}),
				5000
			).then(function (token) {
				self.setProvider(token ? 'ok' : 'unavailable', token || '');
			});
		}
		// Turnstile / hCaptcha: wait briefly for the widget's callback.
		return withTimeout(
			waitFor(function () {
				return self.providerToken || self.providerState === 'unavailable';
			}, 6000),
			6500
		).then(function () {
			if (!self.providerToken) {
				self.setProvider('unavailable', '');
			}
		});
	};

	CrizForm.prototype.attribution = function () {
		var data = window.CrizFormsAttribution ? window.CrizFormsAttribution.get() : {};
		if (!data.current) {
			var p = new URLSearchParams(window.location.search);
			data.current = {
				source: p.get('utm_source') || '',
				medium: p.get('utm_medium') || '',
				campaign: p.get('utm_campaign') || '',
				referrer: document.referrer || '',
				landing_page: window.location.href
			};
		}
		data.conversion_page = window.location.href;
		data.page_title = document.title;
		return JSON.stringify(data);
	};

	CrizForm.prototype.setBusy = function (busy, label) {
		this.busy = busy;
		if (!this.button) {
			return;
		}
		this.button.disabled = busy;
		if (busy) {
			this.button.setAttribute('aria-busy', 'true');
		} else {
			this.button.removeAttribute('aria-busy');
		}
		if (this.buttonLabel) {
			this.buttonLabel.textContent = busy && label ? label : this.originalLabel;
		}
	};

	CrizForm.prototype.say = function (msg) {
		if (this.status) {
			this.status.textContent = msg || '';
		}
	};

	/**
	 * In place of a Contact Form 7 form (switched with the "Switch from Contact Form 7" wizard), fire
	 * the browser events Contact Form 7 fired, so tracking set up on them keeps working:
	 * wpcf7beforesubmit, then wpcf7mailsent, wpcf7spam or wpcf7invalid, then wpcf7submit, with the
	 * same detail shape (answers under their old field names). The wrapper carries data-cf7 only when
	 * the owner left this on.
	 *
	 * Spam: like Contact Form 7, an entry saved to Spam fires wpcf7spam (status "spam"), never
	 * wpcf7mailsent, so tracking on wpcf7mailsent counts real leads only. The submission sends
	 * _cz_cf7 and the server answers cf7: "spam" | "mail_sent" for switched forms with the events on.
	 * The message on the page stays the usual confirmation.
	 */
	CrizForm.prototype.cf7Events = function () {
		var holder = this.form.closest ? this.form.closest('[data-cf7]') : null;
		if (!holder) {
			return;
		}
		var info;
		try {
			info = JSON.parse(holder.getAttribute('data-cf7')) || {};
		} catch (e) {
			return;
		}
		var self = this;
		var names = info.names || {};
		function inputs() {
			var list = [];
			var fd = new FormData();
			(self.cfg.fields || []).forEach(function (f) {
				var tag = names[f.name];
				if (!tag || f.layout || f.type === 'file') {
					return;
				}
				var v = self.value(f);
				(Array.isArray(v) ? v : [v]).forEach(function (one) {
					var name = f.type === 'checkbox' ? tag + '[]' : tag;
					list.push({ name: name, value: one });
					fd.append(name, one);
				});
			});
			return { list: list, data: fd };
		}
		function detail(status, api) {
			var got = inputs();
			var d = {
				contactFormId: info.id,
				contactFormLocale: info.locale || '',
				unitTag: info.unit,
				containerPostId: info.post || 0,
				status: status,
				inputs: got.list,
				formData: got.data
			};
			if (api) {
				d.apiResponse = api;
			}
			return d;
		}
		function fire(type, d) {
			try {
				self.form.dispatchEvent(
					new CustomEvent('wpcf7' + type, { bubbles: true, detail: d })
				);
			} catch (e) {}
		}
		function api(status, message, invalid) {
			return {
				contact_form_id: info.id,
				status: status,
				message: message || '',
				posted_data_hash: '',
				into: '#' + info.unit,
				invalid_fields: invalid || []
			};
		}
		function text(html) {
			var box = document.createElement('div');
			box.innerHTML = html || '';
			return (box.textContent || '').trim();
		}
		this.form.addEventListener('crizforms:beforesubmit', function () {
			fire('beforesubmit', detail('init'));
		});
		this.form.addEventListener('crizforms:send', function (e) {
			if (e.detail && e.detail.field) {
				e.detail.field('_cz_cf7', '1');
			}
		});
		this.form.addEventListener('crizforms:invalid', function (e) {
			var errors = (e.detail && e.detail.errors) || [];
			var d = detail(
				'validation_failed',
				api(
					'validation_failed',
					text(self.notice ? self.notice.innerHTML : ''),
					errors.map(function (er) {
						return {
							field: names[er.field.name] || er.field.name,
							message: er.message || '',
							idref: null,
							error_id: info.unit + '-ve-' + (names[er.field.name] || er.field.name)
						};
					})
				)
			);
			fire('invalid', d);
			fire('submit', d);
		});
		this.form.addEventListener('crizforms:success', function (e) {
			var status = self.cf7Status === 'spam' ? 'spam' : 'mail_sent';
			var d = detail(status, api(status, text(e.detail && e.detail.message)));
			fire(status === 'spam' ? 'spam' : 'mailsent', d);
			fire('submit', d);
		});
	};

	/** Fires crizforms:<name>. With cancelable, returns false when a listener called preventDefault(). */
	CrizForm.prototype.emit = function (name, detail, cancelable) {
		try {
			return this.form.dispatchEvent(
				new CustomEvent('crizforms:' + name, {
					bubbles: true,
					cancelable: !!cancelable,
					detail: detail
				})
			);
		} catch (e) {
			return true;
		}
	};

	CrizForm.prototype.submit = function () {
		var self = this;
		if (this.busy) {
			return;
		}
		this.warmup();
		this.applyConditions();
		// An add-on can take over the submit (Pro's steps turn it into "Next" until the last step).
		if (!this.emit('beforesubmit', { formId: this.cfg.id }, true)) {
			return;
		}
		var errors = this.validateAll();
		if (errors.length) {
			this.showNotice(errors);
			var first = this.controls(errors[0].field.name)[0];
			if (first) {
				first.focus();
			}
			this.emit('invalid', { errors: errors });
			return;
		}
		this.hideNotice();
		this.setBusy(true, t('verifying', 'Verifying…'));
		this.emit('submit', { formId: this.cfg.id });

		withTimeout(this.tokenReady, 5000)
			.then(function () {
				return withTimeout(self.powReady, 10000);
			})
			.then(function () {
				return self.providerToken_();
			})
			.then(function () {
				self.setBusy(true, t('sending', 'Sending…'));
				self.hidden('_cz_attr', self.attribution());
				// Add-ons add hidden values to the submission here (e.g. a CRM's visitor ID).
				self.emit('send', {
					formId: self.cfg.id,
					field: function (name, value) {
						self.extraField(name, value);
					}
				});
				if (self.cfg.preview) {
					return delay(600).then(function () {
						return {
							ok: true,
							status: 200,
							data: {
								ok: true,
								entry_id: 0,
								confirmation: {
									type: 'message',
									message:
										self.cfg.previewMessage ||
										'<p>Thanks! (Preview mode: nothing was sent.)</p>'
								},
								track: self.cfg.previewTrack || null
							}
						};
					});
				}
				return fetch(restUrl('submit'), {
					method: 'POST',
					body: new FormData(self.form),
					credentials: 'same-origin'
				}).then(function (r) {
					return r
						.json()
						.catch(function () {
							return {};
						})
						.then(function (data) {
							return { ok: r.ok, status: r.status, data: data };
						});
				});
			})
			.then(function (res) {
				self.handle(res);
			})
			.catch(function () {
				self.setBusy(false);
				self.showNotice(
					null,
					t(
						'network',
						"We couldn't reach the server. Check your connection and try again."
					)
				);
				self.emit('error', { reason: 'network' });
			});
	};

	CrizForm.prototype.handle = function (res) {
		var data = res.data || {};
		if (res.status === 422 && data.errors) {
			this.setBusy(false);
			var list = [];
			for (var name in data.errors) {
				if (Object.prototype.hasOwnProperty.call(data.errors, name)) {
					this.setError(name, data.errors[name]);
					var f = this.fieldByName(name);
					if (f) {
						list.push({ field: f, message: data.errors[name] });
					}
				}
			}
			this.showNotice(list, data.message);
			if (this.notice) {
				this.notice.focus();
			}
			this.emit('invalid', { errors: list });
			return;
		}
		if (data.closed) {
			this.setBusy(false);
			this.availability('closed', data.message);
			this.emit('error', { reason: 'closed', status: res.status });
			return;
		}
		if (!res.ok || !data.ok) {
			this.setBusy(false);
			this.showNotice(
				null,
				data.message || t('generic', 'Something went wrong. Please try again.')
			);
			this.emit('error', { reason: 'server', status: res.status });
			return;
		}

		var c = data.confirmation || { type: 'message', message: '' };
		// Read by the Contact Form 7 events layer (cf7Events): "spam" or "mail_sent".
		this.cf7Status = data.cf7 || '';
		var detail = {
			formId: this.cfg.id,
			entryId: data.entry_id,
			confirmation: c.id || '',
			message: c.type === 'message' ? c.message || '' : ''
		};
		this.emit('success', detail);
		var tracked = fireConversion(data.track, c);

		if (c.type !== 'message' && c.url) {
			this.say(t('redirecting', 'Thanks! Taking you to the next page…'));
			var delay = new Promise(function (resolve) {
				setTimeout(resolve, Math.max(0, (c.delay || 0) * 1000));
			});
			// Wait for the analytics tags (capped by track.timeout) so the redirect doesn't cancel them.
			Promise.all([tracked, delay]).then(function () {
				window.location.assign(c.url);
			});
			return;
		}
		var box = document.createElement('div');
		box.className = 'cz-success';
		box.setAttribute('role', 'status');
		box.setAttribute('tabindex', '-1');
		box.innerHTML = c.message || '';
		this.wrap.innerHTML = '';
		this.wrap.appendChild(box);
		box.focus();
	};

	/* ---------------------------------------------------------------------
	 * Conversion tracking (GA4, Google Tag Manager, Google Ads)
	 *
	 * The server sends `track` only for real (non-spam) entries. Resolves when
	 * every tag has confirmed, or after track.timeout, whichever comes first.
	 * ------------------------------------------------------------------- */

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

	function fireConversion(track, confirmation) {
		if (!track) {
			return Promise.resolve();
		}
		var gtagFn = typeof window.gtag === 'function' ? window.gtag : null;
		var gtm = hasGTM();
		var mode = track.mode || 'auto';
		var useGtm = mode === 'gtm' || mode === 'both' || (mode === 'auto' && (gtm || !gtagFn));
		var useGtag = !!gtagFn && (mode === 'gtag' || mode === 'both' || (mode === 'auto' && !gtm));
		var waits = [];
		var log = function () {
			if (track.debug && window.console) {
				window.console.info.apply(
					window.console,
					['[Criz Forms]'].concat([].slice.call(arguments))
				);
			}
		};
		var waitFor = function (register) {
			waits.push(
				new Promise(function (resolve) {
					var done = false;
					var finish = function () {
						if (!done) {
							done = true;
							resolve();
						}
					};
					setTimeout(finish, track.timeout || 1500);
					try {
						register(finish);
					} catch (e) {
						finish();
					}
				})
			);
		};
		var copy = function (o) {
			var out = {};
			for (var k in o) {
				if (Object.prototype.hasOwnProperty.call(o, k)) {
					out[k] = o[k];
				}
			}
			return out;
		};

		if (useGtm) {
			var payload = copy(track.params);
			payload.channel = track.channel || '';
			payload.confirmation = (confirmation && confirmation.id) || '';
			if (track.ads) {
				payload.ads_send_to = track.ads.send_to;
			}
			if (track.user_data) {
				payload.user_data = track.user_data;
			}
			// Criz Forms Pro sent this lead to GA4 from the server: a GA4 tag in GTM can skip it.
			payload.ga4_server = !!track.ga4_server;
			window.dataLayer = window.dataLayer || [];
			waitFor(function (finish) {
				// eventCallback only runs when a GTM container is on the page; the timeout covers the rest.
				var push = {
					event: track.gtm_event || 'crizforms_submit',
					crizforms: payload,
					eventCallback: finish,
					eventTimeout: track.timeout || 1500
				};
				window.dataLayer.push(push);
				log('dataLayer.push', push);
				if (!gtm) {
					finish();
				}
			});
		}

		if (useGtag) {
			if (track.user_data) {
				gtagFn('set', 'user_data', track.user_data);
			}
			if (track.ga4_server) {
				// Criz Forms Pro sends this lead to GA4 from the server, so it's never counted twice.
				log('GA4 event sent from the server');
			} else {
				waitFor(function (finish) {
					var p = copy(track.params);
					p.event_callback = finish;
					p.event_timeout = track.timeout || 1500;
					gtagFn('event', track.ga4_event || 'generate_lead', p);
					log('gtag event', track.ga4_event, p);
				});
			}
			if (track.ads) {
				waitFor(function (finish) {
					var a = copy(track.ads);
					a.event_callback = finish;
					a.event_timeout = track.timeout || 1500;
					gtagFn('event', 'conversion', a);
					log('gtag Google Ads conversion', a);
				});
			}
		}
		return Promise.all(waits);
	}

	/* ---------------------------------------------------------------------
	 * Boot
	 * ------------------------------------------------------------------- */

	function init(root) {
		var forms = (root || document).querySelectorAll('form.cz-form:not([data-cz-ready])');
		for (var i = 0; i < forms.length; i++) {
			new CrizForm(forms[i]);
		}
	}

	window.CrizForms = {
		init: init,
		onReady: onReady,
		evalGroup: evalGroup,
		fieldVisible: fieldVisible,
		fireConversion: fireConversion,
		address: Address
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			init();
		});
	} else {
		init();
	}
})();
