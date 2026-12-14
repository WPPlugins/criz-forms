/**
 * Criz Forms admin: shared helpers (API, DOM builder, icons, toasts, shortcuts, ⌘K palette).
 * Each screen registers itself on CZ.apps and is mounted into #cz-app.
 */
(function () {
	'use strict';

	var CZ = (window.CrizFormsAdmin = window.CrizFormsAdmin || {});
	CZ.boot = window.CrizFormsBoot || {};
	CZ.apps = CZ.apps || {};

	/* ---------------------------------------------------------------- Hooks */

	/**
	 * Tiny hook system so add-ons (like Criz Forms Pro) can extend the admin screens.
	 * CZ.hooks.addFilter( 'settings.sections', function ( sections, ctx ) { return sections; }, 10 );
	 */
	CZ.hooks =
		CZ.hooks ||
		(function () {
			var filters = {};
			var actions = {};
			function add(store, name, fn, priority) {
				(store[name] = store[name] || []).push({
					fn: fn,
					p: typeof priority === 'number' ? priority : 10,
					i: (store[name] || []).length
				});
				store[name].sort(function (a, b) {
					return a.p - b.p || a.i - b.i;
				});
			}
			return {
				addFilter: function (name, fn, priority) {
					add(filters, name, fn, priority);
				},
				applyFilters: function (name, value) {
					var args = Array.prototype.slice.call(arguments, 1);
					(filters[name] || []).forEach(function (h) {
						try {
							var out = h.fn.apply(null, args);
							if (out !== undefined) {
								args[0] = out;
							}
						} catch (e) {
							window.console &&
								console.error('Criz Forms add-on filter "' + name + '" failed', e);
						}
					});
					return args[0];
				},
				addAction: function (name, fn, priority) {
					add(actions, name, fn, priority);
				},
				doAction: function (name) {
					var args = Array.prototype.slice.call(arguments, 1);
					(actions[name] || []).forEach(function (h) {
						try {
							h.fn.apply(null, args);
						} catch (e) {
							window.console &&
								console.error('Criz Forms add-on action "' + name + '" failed', e);
						}
					});
				}
			};
		})();

	/* ------------------------------------------------------------------ API */

	CZ.api =
		CZ.api ||
		function (path, opts) {
			opts = opts || {};
			// Add-ons with their own REST namespace pass a full URL.
			var url = /^https?:\/\//.test(path) ? path : CZ.boot.rest + path.replace(/^\//, '');
			// On sites without pretty permalinks the base is "…?rest_route=/…", so a query in the path joins with &.
			var q = url.indexOf('?');
			if (q !== -1) {
				url = url.slice(0, q + 1) + url.slice(q + 1).replace(/\?/g, '&');
			}
			if (opts.query) {
				var qs = Object.keys(opts.query)
					.filter(function (k) {
						return opts.query[k] !== '' && opts.query[k] != null;
					})
					.map(function (k) {
						return encodeURIComponent(k) + '=' + encodeURIComponent(opts.query[k]);
					})
					.join('&');
				if (qs) {
					url += (url.indexOf('?') === -1 ? '?' : '&') + qs;
				}
			}
			var init = {
				method: opts.method || 'GET',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': CZ.boot.nonce, Accept: 'application/json' }
			};
			if (opts.body !== undefined) {
				init.headers['Content-Type'] = 'application/json';
				init.body = JSON.stringify(opts.body);
			}
			return fetch(url, init).then(function (r) {
				return r
					.json()
					.catch(function () {
						return {};
					})
					.then(function (data) {
						if (!r.ok) {
							throw {
								status: r.status,
								message:
									(data && data.message) || 'Request failed (' + r.status + ')'
							};
						}
						return data;
					});
			});
		};

	/* ------------------------------------------------------------ DOM builder */

	/**
	 * h('div', {class:'x', onClick: fn, dataset: {id: 1}}, 'text', child, [more])
	 */
	CZ.h = function (tag, attrs) {
		var el = tag instanceof Node ? tag : document.createElement(tag);
		attrs = attrs || {};
		Object.keys(attrs).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) {
				return;
			}
			if (k === 'class') {
				el.className = Array.isArray(v) ? v.filter(Boolean).join(' ') : v;
			} else if (k === 'text') {
				el.textContent = v;
			} else if (k === 'dataset') {
				Object.keys(v).forEach(function (d) {
					el.dataset[d] = v[d];
				});
			} else if (k === 'style' && typeof v === 'object') {
				Object.keys(v).forEach(function (s) {
					el.style[s] = v[s];
				});
			} else if (k.indexOf('on') === 0 && typeof v === 'function') {
				el.addEventListener(k.slice(2).toLowerCase(), v);
			} else if (k === 'value') {
				el.value = v;
			} else if (
				k === 'checked' ||
				k === 'disabled' ||
				k === 'selected' ||
				k === 'hidden' ||
				k === 'multiple'
			) {
				el[k] = !!v;
			} else {
				el.setAttribute(k, v === true ? '' : v);
			}
		});
		for (var i = 2; i < arguments.length; i++) {
			CZ.append(el, arguments[i]);
		}
		return el;
	};

	CZ.append = function (el, child) {
		if (child === null || child === undefined || child === false) {
			return el;
		}
		if (Array.isArray(child)) {
			child.forEach(function (c) {
				CZ.append(el, c);
			});
		} else if (child instanceof Node) {
			el.appendChild(child);
		} else {
			el.appendChild(document.createTextNode(String(child)));
		}
		return el;
	};

	CZ.clear = function (el) {
		while (el.firstChild) {
			el.removeChild(el.firstChild);
		}
		return el;
	};

	/* ---------------------------------------------------------------- Icons */

	var ICONS = {
		inbox: 'M3 13h4l2 3h6l2-3h4M5 5h14l2 8v6H3v-6z',
		steps: 'M4 5h16M4 9h16M3 14h3M10.5 14h3M18 14h3M4 19h16',
		clock: 'M12 3.5a8.5 8.5 0 1 0 0 17a8.5 8.5 0 1 0 0-17zM12 7.5V12l3 2',
		chart: 'M3.5 20h17M6.5 17v-5M11.5 17V7M16.5 17v-8',
		star: 'M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 16.9l-5.2 2.7 1-5.8L3.5 9.7l5.9-.9z',
		archive: 'M4 7h16v3H4zM6 10v9h12v-9M10 14h4',
		spam: 'M12 3l8 4v5c0 4.5-3.4 8.2-8 9-4.6-.8-8-4.5-8-9V7zM9 9l6 6M15 9l-6 6',
		check: 'M5 12.5l4.5 4.5L19 7.5',
		mail: 'M4 6h16v12H4zM4 7l8 6 8-6',
		trash: 'M5 7h14M10 7V5h4v2M7 7l1 12h8l1-12',
		search: 'M10.5 4a6.5 6.5 0 1 1 0 13 6.5 6.5 0 0 1 0-13zM20 20l-4.8-4.8',
		chevronL: 'M14.5 6l-6 6 6 6',
		chevronR: 'M9.5 6l6 6-6 6',
		chevronD: 'M6 9.5l6 6 6-6',
		plus: 'M12 5v14M5 12h14',
		copy: 'M9 9h10v10H9zM5 15V5h10',
		drag: 'M9 6h.01M15 6h.01M9 12h.01M15 12h.01M9 18h.01M15 18h.01',
		up: 'M12 19V5M6 11l6-6 6 6',
		down: 'M12 5v14M6 13l6 6 6-6',
		x: 'M6 6l12 12M18 6L6 18',
		dot: 'M12 10a2 2 0 1 1 0 4 2 2 0 0 1 0-4z',
		file: 'M7 3h7l5 5v13H7zM14 3v5h5',
		lock: 'M7 11h10v9H7zM9 11V8a3 3 0 0 1 6 0v3',
		branch: 'M7 4v16M7 8c6 0 10 2 10 8M14 13l3 3 3-3',
		keyboard: 'M3 7h18v10H3zM7 11h.01M11 11h.01M15 11h.01M8 14h8',
		settings:
			'M12 9a3 3 0 1 1 0 6 3 3 0 0 1 0-6zM4 12h2M18 12h2M12 4v2M12 18v2M6.3 6.3l1.4 1.4M16.3 16.3l1.4 1.4M6.3 17.7l1.4-1.4M16.3 7.7l1.4-1.4',
		send: 'M4 12l16-8-6 16-2.5-6.5z',
		link: 'M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1',
		density: 'M4 6h16M4 10h16M4 14h16M4 18h16',
		forms: 'M5 4h14v16H5zM8 8h8M8 12h8M8 16h5',
		eye: 'M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12zM12 9a3 3 0 1 1 0 6 3 3 0 0 1 0-6z',
		text: 'M5 7V5h14v2M12 5v14M9 19h6',
		paragraph: 'M4 6h16M4 10h16M4 14h16M4 18h10',
		phone: 'M8 3h8v18H8zM11 18h2',
		hash: 'M9 4L7 20M17 4l-2 16M4 9h16M3 15h16',
		radio: 'M12 4a8 8 0 1 1 0 16 8 8 0 0 1 0-16zM12 9.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5z',
		checkbox: 'M4 4h16v16H4zM8 12l3 3 5-6',
		consent: 'M12 3l7 3v5c0 4.4-3 8.3-7 10-4-1.7-7-5.6-7-10V6zM9 12l2 2 4-4',
		calendar: 'M4 6h16v14H4zM4 10h16M8 3v4M16 3v4',
		pin: 'M12 21s-6.5-5.6-6.5-11a6.5 6.5 0 0 1 13 0c0 5.4-6.5 11-6.5 11zM12 7.5a2.5 2.5 0 1 0 0 5a2.5 2.5 0 1 0 0-5z',
		select: 'M4 6h16v12H4zM9 11l3 3 3-3',
		refresh: 'M20 12a8 8 0 1 1-8-8c2.24 0 4.38.9 5.99 2.44L20 8.5M20 4v4.5h-4.5',
		code: 'M9 7l-5 5 5 5M15 7l5 5-5 5'
	};

	CZ.plural = function (n, word) {
		return n + ' ' + word + (n === 1 ? '' : 's');
	};

	CZ.icon = function (name, size) {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('width', size || 16);
		svg.setAttribute('height', size || 16);
		svg.setAttribute('aria-hidden', 'true');
		svg.setAttribute('class', 'cz-icon cz-icon--' + name);
		var path = document.createElementNS(ns, 'path');
		path.setAttribute('d', ICONS[name] || ICONS.dot);
		svg.appendChild(path);
		return svg;
	};

	/* --------------------------------------------------------------- Helpers */

	CZ.timeAgo = function (iso) {
		if (!iso) {
			return '';
		}
		var d = new Date(iso);
		var diff = (Date.now() - d.getTime()) / 1000;
		if (diff < 60) {
			return 'now';
		}
		if (diff < 3600) {
			return Math.floor(diff / 60) + 'm';
		}
		if (diff < 86400 && d.getDate() === new Date().getDate()) {
			return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
		}
		if (diff < 86400 * 6) {
			return d.toLocaleDateString([], { weekday: 'short' });
		}
		return d.toLocaleDateString([], { month: 'short', day: 'numeric' });
	};

	CZ.fullDate = function (iso) {
		return iso
			? new Date(iso).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })
			: '';
	};

	CZ.bytes = function (n) {
		if (n < 1024) {
			return n + ' B';
		}
		if (n < 1048576) {
			return Math.round(n / 1024) + ' KB';
		}
		return (n / 1048576).toFixed(1) + ' MB';
	};

	CZ.channelClass = function (channel) {
		return (
			'cz-chip cz-chip--' +
			String(channel || 'none')
				.toLowerCase()
				.replace(/[^a-z]+/g, '-')
		);
	};

	CZ.copy = function (text) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			return navigator.clipboard.writeText(text).then(function () {
				CZ.toast('Copied');
			});
		}
		var ta = CZ.h('textarea', { value: text, style: { position: 'fixed', left: '-9999px' } });
		document.body.appendChild(ta);
		ta.select();
		document.execCommand('copy');
		document.body.removeChild(ta);
		CZ.toast('Copied');
		return Promise.resolve();
	};

	CZ.debounce = function (fn, ms) {
		var timer;
		return function () {
			var args = arguments;
			var self = this;
			clearTimeout(timer);
			timer = setTimeout(function () {
				fn.apply(self, args);
			}, ms);
		};
	};

	CZ.uid = function (prefix) {
		return (prefix || '') + Math.random().toString(36).slice(2, 10);
	};

	CZ.clone = function (obj) {
		return JSON.parse(JSON.stringify(obj));
	};

	/* ---------------------------------------------------------------- Toasts */

	CZ.toast = function (message, type) {
		var host = document.querySelector('.cz-toasts');
		if (!host) {
			host = CZ.h('div', { class: 'cz-toasts', role: 'status', 'aria-live': 'polite' });
			document.body.appendChild(host);
		}
		var el = CZ.h('div', { class: 'cz-toast' + (type ? ' cz-toast--' + type : '') }, message);
		host.appendChild(el);
		setTimeout(function () {
			el.classList.add('is-out');
		}, 2600);
		setTimeout(function () {
			if (el.parentNode) {
				el.parentNode.removeChild(el);
			}
		}, 3000);
	};

	CZ.error = function (err) {
		CZ.toast((err && err.message) || 'Something went wrong', 'error');
	};

	/* ------------------------------------------------------------- Shortcuts */

	CZ.isTyping = function (e) {
		var el = e.target;
		return el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
	};

	/**
	 * map keys: 'j', 'shift+3', 'mod+s', 'escape', '/', '?'. Handlers get the event.
	 * Plain keys are ignored while typing; mod+ and escape always fire.
	 */
	CZ.keys = function (map) {
		var handler = function (e) {
			if (document.querySelector('.cz-palette') && e.key !== 'Escape') {
				return;
			}
			var key = e.key.length === 1 ? e.key.toLowerCase() : e.key.toLowerCase();
			var combo = (e.metaKey || e.ctrlKey ? 'mod+' : '') + (e.altKey ? 'alt+' : '') + key;
			var fn = map[combo];
			if (!fn) {
				return;
			}
			if (CZ.isTyping(e) && combo.indexOf('mod+') !== 0 && key !== 'escape') {
				return;
			}
			if (fn(e) !== true) {
				e.preventDefault();
			}
		};
		document.addEventListener('keydown', handler);
		return function () {
			document.removeEventListener('keydown', handler);
		};
	};

	/* --------------------------------------------------------- ⌘K palette */

	CZ.palette = function (getItems) {
		var open = function () {
			if (document.querySelector('.cz-palette')) {
				return;
			}
			var items = getItems();
			var active = 0;
			var input = CZ.h('input', {
				class: 'cz-palette__input',
				type: 'text',
				placeholder: 'Jump to a field, setting or action…',
				'aria-label': 'Command palette'
			});
			var list = CZ.h('div', { class: 'cz-palette__list', role: 'listbox' });
			var overlay = CZ.h(
				'div',
				{
					class: 'cz-palette',
					onMousedown: function (e) {
						if (e.target === overlay) {
							close();
						}
					}
				},
				CZ.h(
					'div',
					{
						class: 'cz-palette__box',
						role: 'dialog',
						'aria-modal': 'true',
						'aria-label': 'Command palette'
					},
					CZ.h('div', { class: 'cz-palette__search' }, CZ.icon('search'), input),
					list,
					CZ.h(
						'div',
						{ class: 'cz-palette__foot' },
						CZ.h('kbd', null, '↑↓'),
						' navigate  ',
						CZ.h('kbd', null, '↵'),
						' open  ',
						CZ.h('kbd', null, 'esc'),
						' close'
					)
				)
			);
			var filtered = items;
			function render() {
				var q = input.value.trim().toLowerCase();
				filtered = items
					.filter(function (it) {
						return (
							!q ||
							(it.label + ' ' + (it.hint || '') + ' ' + (it.keywords || ''))
								.toLowerCase()
								.indexOf(q) !== -1
						);
					})
					.slice(0, 40);
				active = Math.min(active, Math.max(0, filtered.length - 1));
				CZ.clear(list);
				if (!filtered.length) {
					list.appendChild(CZ.h('div', { class: 'cz-palette__empty' }, 'No matches'));
				}
				filtered.forEach(function (it, i) {
					list.appendChild(
						CZ.h(
							'div',
							{
								class: 'cz-palette__item' + (i === active ? ' is-active' : ''),
								role: 'option',
								'aria-selected': i === active ? 'true' : 'false',
								onMousemove: function () {
									if (active !== i) {
										active = i;
										render();
									}
								},
								onClick: function () {
									choose(i);
								}
							},
							CZ.h('span', { class: 'cz-palette__label' }, it.label),
							it.hint ? CZ.h('span', { class: 'cz-palette__hint' }, it.hint) : null
						)
					);
				});
			}
			function choose(i) {
				var it = filtered[i];
				close();
				if (it && it.run) {
					it.run();
				}
			}
			function close() {
				if (overlay.parentNode) {
					overlay.parentNode.removeChild(overlay);
				}
			}
			input.addEventListener('input', function () {
				active = 0;
				render();
			});
			input.addEventListener('keydown', function (e) {
				if (e.key === 'ArrowDown') {
					active = Math.min(filtered.length - 1, active + 1);
					render();
					e.preventDefault();
				}
				if (e.key === 'ArrowUp') {
					active = Math.max(0, active - 1);
					render();
					e.preventDefault();
				}
				if (e.key === 'Enter') {
					choose(active);
					e.preventDefault();
				}
				if (e.key === 'Escape') {
					close();
					e.preventDefault();
				}
			});
			document.body.appendChild(overlay);
			render();
			input.focus();
		};
		return open;
	};

	/* --------------------------------------------------------- App header */

	CZ.header = function (active, right) {
		var u = CZ.boot.urls || {};
		var tabs = [['inbox', 'Inbox', u.inbox, 'inbox']];
		(CZ.boot.addonPages || []).forEach(function (p) {
			tabs.push([p.app, p.label, p.url, p.icon || 'inbox']);
		});
		if (CZ.boot.canManage) {
			tabs.push(
				['forms', 'Forms', u.forms, 'forms'],
				['settings', 'Settings', u.settings, 'settings']
			);
		}
		var brand = CZ.boot.brand || {};
		var name = brand.name || 'Criz Forms';
		return CZ.h(
			'header',
			{ class: 'cz-bar' },
			CZ.h(
				'div',
				{ class: 'cz-bar__brand' },
				brand.logo
					? CZ.h('img', { class: 'cz-logo-img', src: brand.logo, alt: '' })
					: CZ.h('span', { class: 'cz-logo', 'aria-hidden': 'true' }),
				name
			),
			CZ.h(
				'nav',
				{ class: 'cz-bar__nav', 'aria-label': name },
				tabs.map(function (tab) {
					return CZ.h(
						'a',
						{
							href: tab[2] || '#',
							class: 'cz-bar__tab' + (tab[0] === active ? ' is-active' : ''),
							'aria-current': tab[0] === active ? 'page' : null,
							title: tab[1]
						},
						CZ.icon(tab[3], 14),
						CZ.h('span', { class: 'cz-bar__label' }, tab[1])
					);
				})
			),
			CZ.h('div', { class: 'cz-bar__right' }, right || null)
		);
	};

	CZ.densityToggle = function (root) {
		var btn = CZ.h(
			'button',
			{
				type: 'button',
				class: 'cz-btn cz-btn--ghost cz-btn--icon',
				title: 'Toggle compact / comfortable',
				'aria-label': 'Toggle density',
				onClick: function () {
					var comfy = !root.classList.contains('cz-density-comfortable');
					root.classList.toggle('cz-density-comfortable', comfy);
					root.classList.toggle('cz-density-compact', !comfy);
					CZ.api('preferences', {
						method: 'POST',
						body: { density: comfy ? 'comfortable' : 'compact' }
					}).catch(function () {});
				}
			},
			CZ.icon('density')
		);
		return btn;
	};

	/** Shows a list of keyboard shortcuts. */
	CZ.help = function (rows) {
		var overlay = CZ.h(
			'div',
			{
				class: 'cz-palette',
				onMousedown: function (e) {
					if (e.target === overlay) {
						close();
					}
				}
			},
			CZ.h(
				'div',
				{
					class: 'cz-palette__box cz-help',
					role: 'dialog',
					'aria-label': 'Keyboard shortcuts'
				},
				CZ.h('div', { class: 'cz-help__title' }, 'Keyboard shortcuts'),
				CZ.h(
					'div',
					{ class: 'cz-help__grid' },
					rows.map(function (r) {
						return [
							CZ.h(
								'div',
								{ class: 'cz-help__keys' },
								r[0].split(' ').map(function (k) {
									return CZ.h('kbd', null, k);
								})
							),
							CZ.h('div', null, r[1])
						];
					})
				)
			)
		);
		function close() {
			if (overlay.parentNode) {
				overlay.parentNode.removeChild(overlay);
			}
			document.removeEventListener('keydown', esc);
		}
		function esc(e) {
			if (e.key === 'Escape') {
				close();
			}
		}
		document.addEventListener('keydown', esc);
		document.body.appendChild(overlay);
	};

	/* ---------------------------------------------------------------- Mount */

	CZ.mount = function () {
		var root = document.getElementById('cz-app');
		if (!root) {
			return;
		}
		var name = root.getAttribute('data-page');
		var app = CZ.apps[name === 'forms' ? 'editor' : name];
		if (app) {
			CZ.clear(root);
			app(root, name);
		}
	};

	if (!window.CZ_PREVIEW) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', function () {
				CZ.mount();
			});
		} else {
			setTimeout(CZ.mount, 0);
		}
	}
})();
