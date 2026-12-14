/**
 * Criz Forms Inbox: a dense, keyboard-first split pane.
 *
 * j / k      next / previous entry        e   archive (or back to inbox)
 * s          star                         #   spam / not spam
 * u          mark unread                  x   select
 * /          search                       ?   shortcuts      ⌘K  jump anywhere
 * r          refresh
 *
 * While the inbox is on screen it asks once a minute (and when you come back to the tab) whether
 * anything new has arrived. New entries show as a "2 new entries · Show" bar instead of moving
 * the list under you; the unread counts, admin menu badge and tab title stay current.
 */
(function () {
	'use strict';
	var CZ = window.CrizFormsAdmin;
	var h = CZ.h;

	var VIEWS = [
		['inbox', 'Inbox', 'inbox'],
		['unread', 'Unread', 'dot'],
		['starred', 'Starred', 'star'],
		['archived', 'Archived', 'archive'],
		['spam', 'Spam', 'spam']
	];
	var CHANNELS = [
		'Paid Search',
		'Organic Search',
		'Paid Social',
		'Organic Social',
		'AI Assistants',
		'Email',
		'Referral',
		'Direct',
		'Display',
		'Affiliate'
	];
	var PER_PAGE = 50;
	// How often the open inbox asks about new entries, and how long since the last ask before
	// coming back to the tab asks again.
	var CHECK_EVERY = 60000;
	var CHECK_ON_RETURN = 15000;
	var AD_PLATFORMS = {
		google_ads: 'Google Ads',
		microsoft_ads: 'Microsoft Ads',
		meta: 'Meta',
		tiktok: 'TikTok',
		linkedin: 'LinkedIn',
		x: 'X'
	};
	// People with "view entries" only get a read-only inbox (the server enforces this too).
	var canEdit = !!CZ.boot.canEdit;

	CZ.apps.inbox = function (root) {
		var state = {
			view: CZ.boot.view || 'inbox',
			alarm: CZ.boot.spamAlarm || null,
			health: CZ.boot.health || null,
			form: CZ.boot.formId || 0,
			channel: '',
			search: '',
			page: 1,
			items: [],
			total: 0,
			counts: {},
			cursor: -1,
			selected: {},
			openId: 0,
			detail: null,
			forms: [],
			loading: false,
			// Newest entry ID when page 1 was last loaded; the check counts what's arrived since.
			latest: null,
			fresh: 0,
			stale: false,
			unreadAll: null
		};

		/* ------------------------------------------------------------ Layout */

		var searchInput = h('input', {
			type: 'search',
			class: 'cz-search__input',
			placeholder: 'Search entries',
			'aria-label': 'Search entries',
			onInput: CZ.debounce(function () {
				state.search = searchInput.value.trim();
				state.page = 1;
				load();
			}, 250),
			onKeydown: function (e) {
				if (e.key === 'Escape') {
					searchInput.blur();
				}
				if (e.key === 'Enter' || e.key === 'ArrowDown') {
					searchInput.blur();
					move(0, true);
					e.preventDefault();
				}
			}
		});
		var help = h(
			'button',
			{
				type: 'button',
				class: 'cz-btn cz-btn--ghost cz-btn--icon',
				title: 'Keyboard shortcuts (?)',
				'aria-label': 'Keyboard shortcuts',
				onClick: showHelp
			},
			CZ.icon('keyboard')
		);
		// Always visible (the sidebar's Export link hides on narrower screens).
		var exportBtn = h(
			'button',
			{
				type: 'button',
				class: 'cz-btn',
				title: 'Export entries to Excel, CSV or PDF by date range',
				onClick: function (ev) {
					openExport(ev.currentTarget);
				}
			},
			CZ.icon('down', 14),
			'Export'
		);
		// Views for narrower screens, where the sidebar is hidden.
		var viewSelect = h('select', {
			class: 'cz-select cz-select--sm cz-view-select',
			'aria-label': 'View',
			onChange: function () {
				setView(viewSelect.value);
			}
		});

		var side = h('aside', { class: 'cz-side', 'aria-label': 'Views and filters' });
		var listBody = h('div', {
			class: 'cz-list__rows',
			role: 'listbox',
			'aria-label': 'Entries',
			tabindex: '0'
		});
		var listBar = h('div', { class: 'cz-list__bar' });
		var listFoot = h('div', { class: 'cz-list__foot' });
		var alarmBox = h('div', { class: 'cz-alarm-box' });
		// Stays in the page (empty when there's nothing to say) so screen readers announce it.
		var newBar = h('div', { class: 'cz-newbar', role: 'status', 'aria-live': 'polite' });
		var detail = h('section', {
			class: 'cz-detail',
			'aria-label': 'Entry',
			'aria-live': 'polite'
		});

		CZ.append(root, [
			CZ.header('inbox', [
				viewSelect,
				h(
					'label',
					{ class: 'cz-search' },
					CZ.icon('search', 14),
					searchInput,
					h('kbd', { class: 'cz-search__kbd' }, '/')
				),
				exportBtn,
				CZ.densityToggle(root),
				help
			]),
			h(
				'div',
				{ class: 'cz-inbox' },
				side,
				h('section', { class: 'cz-list' }, listBar, newBar, alarmBox, listBody, listFoot),
				detail
			)
		]);

		/* ------------------------------------------------------------- Data */

		function load(keepCursor) {
			state.loading = true;
			loads++;
			root.classList.add('is-loading');
			// Keep the cursor on the same entry, wherever new entries move it.
			var keepId = keepCursor && state.items[state.cursor] ? state.items[state.cursor].id : 0;
			var firstPage = state.page === 1;
			return CZ.api('entries', {
				query: {
					view: state.view,
					form: state.form || '',
					channel: state.channel,
					search: state.search,
					page: state.page,
					per_page: PER_PAGE
				}
			})
				.then(function (data) {
					state.items = data.items || [];
					state.total = data.total || 0;
					state.counts = data.counts || {};
					if (!keepCursor) {
						state.cursor = state.items.length ? 0 : -1;
						state.selected = {};
					} else {
						var at = keepId ? indexOf(keepId) : -1;
						state.cursor =
							at !== -1 ? at : Math.min(state.cursor, state.items.length - 1);
						Object.keys(state.selected).forEach(function (k) {
							if (indexOf(Number(k)) === -1) {
								delete state.selected[k];
							}
						});
					}
					// New entries land at the top of page 1, so only loading page 1 shows them.
					if (firstPage && typeof data.latest === 'number') {
						state.latest = data.latest;
						state.fresh = 0;
					}
					if (state.stale) {
						state.stale = false;
						stopped = false;
					}
					renderNew();
					setUnread(data.unread_all);
					lastCheck = Date.now();
					schedule();
					renderSide();
					renderList();
					if (!state.openId && state.items.length && window.innerWidth > 960) {
						open(state.items[0].id, true, true);
					} else if (!state.items.length && !state.openId) {
						renderDetail(null);
					}
				})
				.catch(CZ.error)
				.then(function () {
					state.loading = false;
					root.classList.remove('is-loading');
				});
		}

		/* ------------------------------------------------ Refresh and new entries */

		var loads = 0;
		var checkTimer = 0;
		var lastCheck = Date.now();
		var checking = false;
		var stopped = false;
		var baseTitle = document.title.replace(/^\(\d+\)\s+/, '');

		/**
		 * Load the list again with the current view, filters and page.
		 *
		 * @param {boolean} toTop Go to page 1 first (where new entries are).
		 */
		function refresh(toTop) {
			var focused = document.activeElement;
			var fromButton =
				focused && focused.hasAttribute && focused.hasAttribute('data-cz-refresh');
			var fromBar = newBar.contains(focused);
			if (toTop) {
				state.page = 1;
			}
			return load(true).then(function () {
				if (toTop) {
					listBody.scrollTop = 0;
				}
				// The toolbar and bar are drawn again, so put focus back where it was.
				var again = fromButton && listBar.querySelector('[data-cz-refresh]');
				if (again) {
					again.focus();
				} else if (fromBar) {
					listBody.focus();
				}
			});
		}

		function schedule() {
			clearTimeout(checkTimer);
			checkTimer = stopped ? 0 : setTimeout(check, CHECK_EVERY);
		}

		// Ask what's arrived since page 1 was loaded. Changes nothing in the list itself.
		function check() {
			checkTimer = 0;
			if (stopped) {
				return;
			}
			if (!root.isConnected) {
				stop();
				return;
			}
			if (document.hidden) {
				return; // wake() asks when the tab is back.
			}
			if (checking || state.loading || state.latest === null) {
				schedule();
				return;
			}
			checking = true;
			lastCheck = Date.now();
			var at = loads;
			CZ.api('entries/check', {
				query: {
					since: state.latest,
					view: state.view,
					form: state.form || '',
					channel: state.channel,
					search: state.search
				}
			})
				.then(function (d) {
					// A load started meanwhile answers for itself.
					if (at !== loads || !d) {
						return;
					}
					setUnread(d.unread_all);
					if (d.counts && JSON.stringify(d.counts) !== JSON.stringify(state.counts)) {
						state.counts = d.counts;
						// Don't redraw the filters under someone using them.
						if (!side.contains(document.activeElement)) {
							renderSide();
						}
					}
					var n = Math.max(0, parseInt(d.new, 10) || 0);
					if (n !== state.fresh) {
						state.fresh = n;
						renderNew();
					}
				})
				.catch(function (err) {
					// Signed out, or the page's security token has expired: only a reload helps.
					if (err && (err.status === 401 || err.status === 403)) {
						stopped = true;
						state.stale = true;
						renderNew();
					}
				})
				.then(function () {
					checking = false;
					schedule();
				});
		}

		function wake() {
			if (stopped || document.hidden) {
				return;
			}
			if (Date.now() - lastCheck > CHECK_ON_RETURN) {
				check();
			} else if (!checkTimer) {
				schedule();
			}
		}

		function stop() {
			stopped = true;
			clearTimeout(checkTimer);
			checkTimer = 0;
			document.removeEventListener('visibilitychange', wake);
			window.removeEventListener('focus', wake);
		}

		document.addEventListener('visibilitychange', wake);
		window.addEventListener('focus', wake);

		function renderNew() {
			CZ.clear(newBar);
			if (state.stale) {
				newBar.appendChild(
					h(
						'div',
						{ class: 'cz-newbar__stale' },
						h(
							'span',
							null,
							'Couldn’t check for new entries. Reload the page to see the latest.'
						),
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--xs',
								onClick: function () {
									window.location.reload();
								}
							},
							'Reload page'
						)
					)
				);
				return;
			}
			if (!state.fresh) {
				return;
			}
			newBar.appendChild(
				h(
					'button',
					{
						type: 'button',
						class: 'cz-newbar__btn',
						onClick: function () {
							refresh(true);
						}
					},
					CZ.icon('up', 12),
					h(
						'strong',
						null,
						state.fresh === 1 ? '1 new entry' : state.fresh + ' new entries'
					),
					h('span', { class: 'cz-newbar__go' }, 'Show')
				)
			);
		}

		// Site-wide unread: the admin menu badge and the tab title, e.g. "(3) Inbox".
		function setUnread(n) {
			if (typeof n !== 'number' || n < 0) {
				return;
			}
			state.unreadAll = n;
			document.title = (n ? '(' + n + ') ' : '') + baseTitle;
			var name = document.querySelector('#toplevel_page_crizforms .wp-menu-name');
			if (!name) {
				return;
			}
			var badge = name.querySelector('.awaiting-mod');
			if (!n) {
				if (badge) {
					badge.parentNode.removeChild(badge);
				}
				return;
			}
			if (!badge) {
				badge = h('span', { class: 'awaiting-mod' });
				name.appendChild(document.createTextNode(' '));
				name.appendChild(badge);
			}
			badge.textContent = String(n);
		}

		/**
		 * @param {number}  id
		 * @param {boolean} quiet Keep the detail scroll position.
		 * @param {boolean} peek  Auto-opened on load: show it, but leave it unread.
		 */
		function open(id, quiet, peek) {
			state.openId = id;
			var idx = indexOf(id);
			if (idx !== -1) {
				state.cursor = idx;
			}
			renderList();
			detail.classList.add('is-loading');
			return CZ.api('entries/' + id, peek ? { query: { mark_read: 0 } } : {})
				.then(function (e) {
					if (state.openId !== id) {
						return;
					}
					state.detail = e;
					var row = state.items[indexOf(id)];
					if (row && row.status === 'new' && !peek && canEdit) {
						row.status = 'read';
						state.counts.unread = Math.max(0, (state.counts.unread || 1) - 1);
						if (state.unreadAll) {
							setUnread(state.unreadAll - 1);
						}
						renderSide();
						renderList();
					}
					renderDetail(e);
					if (!quiet) {
						detail.scrollTop = 0;
					}
				})
				.catch(CZ.error)
				.then(function () {
					detail.classList.remove('is-loading');
				});
		}

		function indexOf(id) {
			for (var i = 0; i < state.items.length; i++) {
				if (state.items[i].id === id) {
					return i;
				}
			}
			return -1;
		}

		function current() {
			return state.items[state.cursor] || null;
		}

		/**
		 * The "one PDF" download link with extra query parameters.
		 *
		 * @param {Object} query ids, or the Export dialog's filters.
		 * @return {string}
		 */
		function pdfBulkUrl(query) {
			var url = CZ.boot.urls.pdfBulk;
			Object.keys(query).forEach(function (k) {
				url += '&' + k + '=' + encodeURIComponent(query[k]);
			});
			return url;
		}

		/** Download the selected entries (or the open one) as one PDF. */
		function downloadPdf() {
			var ids = targetIds();
			var max = CZ.boot.pdfBulkMax || 200;
			if (!ids.length) {
				return;
			}
			if (ids.length > max) {
				CZ.toast('Pick ' + max + ' entries or fewer, or use Export with a date range.');
				return;
			}
			window.location.href = pdfBulkUrl({ ids: ids.join(',') });
			CZ.toast(
				'Preparing a PDF of ' +
					CZ.plural(ids.length, 'entry').replace(/entrys$/, 'entries') +
					'…'
			);
		}

		function targetIds() {
			var ids = Object.keys(state.selected)
				.filter(function (k) {
					return state.selected[k];
				})
				.map(Number);
			if (!ids.length && current()) {
				ids = [current().id];
			}
			return ids;
		}

		/** Apply an action to selected rows (or the cursor row). */
		function act(action, ids) {
			ids = ids || targetIds();
			if (!ids.length || !canEdit) {
				return Promise.resolve();
			}
			if (
				action === 'delete' &&
				!window.confirm(
					ids.length === 1
						? 'Delete this entry permanently? Files and notes go too.'
						: 'Delete ' + ids.length + ' entries permanently?'
				)
			) {
				return Promise.resolve();
			}
			var leaves = {
				archive: state.view !== 'archived',
				inbox: state.view === 'archived' || state.view === 'spam',
				spam: state.view !== 'spam',
				not_spam: state.view === 'spam',
				delete: true,
				unstar: state.view === 'starred'
			};
			var idx = state.cursor;
			return CZ.api('entries/bulk', { method: 'POST', body: { ids: ids, action: action } })
				.then(function () {
					var labels = {
						archive: 'Archived',
						inbox: 'Moved to inbox',
						spam: 'Marked as spam',
						not_spam: 'Not spam — notifications sent',
						delete: 'Deleted',
						star: 'Starred',
						unstar: 'Unstarred',
						read: 'Marked read',
						unread: 'Marked unread'
					};
					CZ.toast(
						(ids.length > 1 ? ids.length + ' entries: ' : '') +
							(labels[action] || 'Done')
					);
					if (leaves[action]) {
						var wasOpen = ids.indexOf(state.openId) !== -1;
						state.items = state.items.filter(function (it) {
							return ids.indexOf(it.id) === -1;
						});
						state.selected = {};
						state.cursor = Math.min(idx, state.items.length - 1);
						renderList();
						if (wasOpen) {
							state.openId = 0;
							if (current()) {
								open(current().id, true);
							} else {
								renderDetail(null);
							}
						}
						return load(true);
					}
					state.items.forEach(function (it) {
						if (ids.indexOf(it.id) !== -1) {
							if (action === 'star' || action === 'unstar') {
								it.starred = action === 'star';
							}
							if (action === 'unread') {
								it.status = 'new';
							}
							if (action === 'read') {
								it.status = 'read';
							}
						}
					});
					if (state.detail && ids.indexOf(state.detail.id) !== -1) {
						if (action === 'star' || action === 'unstar') {
							state.detail.starred = action === 'star';
						}
						renderDetail(state.detail);
					}
					renderList();
					return load(true);
				})
				.catch(CZ.error);
		}

		/* ----------------------------------------------------------- Render */

		function renderSide() {
			CZ.clear(viewSelect);
			VIEWS.forEach(function (v) {
				var count = state.counts[v[0]];
				viewSelect.appendChild(
					h(
						'option',
						{ value: v[0], selected: state.view === v[0] },
						v[1] + (count ? ' (' + count + ')' : '')
					)
				);
			});
			CZ.clear(side);
			side.appendChild(
				h(
					'div',
					{ class: 'cz-side__group', role: 'tablist', 'aria-label': 'Views' },
					VIEWS.map(function (v) {
						var count = state.counts[v[0]];
						return h(
							'button',
							{
								type: 'button',
								role: 'tab',
								'aria-selected': state.view === v[0] ? 'true' : 'false',
								class: 'cz-side__item' + (state.view === v[0] ? ' is-active' : ''),
								onClick: function () {
									setView(v[0]);
								}
							},
							CZ.icon(v[2], 14),
							h('span', { class: 'cz-side__label' }, v[1]),
							count
								? h(
										'span',
										{
											class:
												'cz-side__count' +
												(v[0] === 'unread' ? ' is-strong' : '')
										},
										String(count)
									)
								: null
						);
					})
				)
			);

			var formSelect = h(
				'select',
				{
					class: 'cz-select cz-select--sm',
					'aria-label': 'Filter by form',
					onChange: function () {
						state.form = Number(formSelect.value);
						state.page = 1;
						load();
					}
				},
				h('option', { value: '0' }, 'All forms'),
				state.forms.map(function (f) {
					return h(
						'option',
						{ value: String(f.id), selected: state.form === f.id },
						f.title
					);
				})
			);
			var channelSelect = h(
				'select',
				{
					class: 'cz-select cz-select--sm',
					'aria-label': 'Filter by channel',
					onChange: function () {
						state.channel = channelSelect.value;
						state.page = 1;
						load();
					}
				},
				h('option', { value: '' }, 'All channels'),
				CHANNELS.map(function (c) {
					return h('option', { value: c, selected: state.channel === c }, c);
				})
			);

			side.appendChild(
				h(
					'div',
					{ class: 'cz-side__group' },
					h('div', { class: 'cz-side__heading' }, 'Filters'),
					state.forms.length ? formSelect : null,
					channelSelect
				)
			);
			side.appendChild(
				h(
					'div',
					{ class: 'cz-side__group cz-side__group--end' },
					tapsButton(),
					h(
						'button',
						{
							type: 'button',
							class: 'cz-side__link',
							onClick: function (ev) {
								openExport(ev.currentTarget);
							}
						},
						CZ.icon('down', 14),
						'Export…'
					)
				)
			);
		}

		/* ------------------------------------------------------- Export */

		function ymd(d) {
			return d.toISOString().slice(0, 10);
		}

		/** Preset → [from, to] as Y-m-d in the site's time zone ('' = open-ended). */
		function rangeFor(preset) {
			var today = CZ.boot.today || ymd(new Date());
			var t = new Date(today + 'T00:00:00Z');
			var shift = function (days) {
				var d = new Date(t);
				d.setUTCDate(d.getUTCDate() + days);
				return ymd(d);
			};
			var y = t.getUTCFullYear();
			var m = t.getUTCMonth();
			switch (preset) {
				case 'today':
					return [today, today];
				case 'yesterday':
					return [shift(-1), shift(-1)];
				case 'last7':
					return [shift(-6), today];
				case 'last30':
					return [shift(-29), today];
				case 'this_month':
					return [ymd(new Date(Date.UTC(y, m, 1))), today];
				case 'last_month':
					return [ymd(new Date(Date.UTC(y, m - 1, 1))), ymd(new Date(Date.UTC(y, m, 0)))];
				case 'this_year':
					return [y + '-01-01', today];
				case 'last_year':
					return [y - 1 + '-01-01', y - 1 + '-12-31'];
				default:
					return ['', ''];
			}
		}

		function openExport(opener) {
			var opts = {
				preset: 'this_month',
				from: '',
				to: '',
				form: state.form,
				view: state.view === 'spam' ? 'spam' : 'all',
				useFilters: !!(state.channel || state.search),
				format: 'xlsx'
			};
			var countEl = h('span', { class: 'cz-export__count' }, 'Counting…');
			var fromInput = h('input', {
				type: 'date',
				class: 'cz-input cz-input--xs',
				'aria-label': 'From',
				max: CZ.boot.today,
				onChange: function () {
					opts.from = fromInput.value;
					refresh();
				}
			});
			var toInput = h('input', {
				type: 'date',
				class: 'cz-input cz-input--xs',
				'aria-label': 'To',
				max: CZ.boot.today,
				onChange: function () {
					opts.to = toInput.value;
					refresh();
				}
			});
			var custom = h(
				'div',
				{ class: 'cz-export__custom' },
				fromInput,
				h('span', { class: 'cz-muted' }, 'to'),
				toInput
			);
			var timer = null;
			var download = h(
				'button',
				{ type: 'button', class: 'cz-btn cz-btn--primary', onClick: go },
				CZ.icon('down', 14),
				'Download'
			);

			function range() {
				return opts.preset === 'custom' ? [opts.from, opts.to] : rangeFor(opts.preset);
			}
			function params() {
				var r = range();
				return {
					view: opts.view,
					form: opts.form || 0,
					channel: opts.useFilters ? state.channel : '',
					search: opts.useFilters ? state.search : '',
					from: r[0],
					to: r[1]
				};
			}
			function refresh() {
				custom.hidden = opts.preset !== 'custom';
				var r = range();
				if (opts.preset === 'custom' && r[0] && r[1] && r[0] > r[1]) {
					countEl.textContent = '“From” is after “To”.';
					download.disabled = true;
					return;
				}
				countEl.textContent = 'Counting…';
				clearTimeout(timer);
				timer = setTimeout(function () {
					var q = params();
					q.per_page = 1;
					CZ.api('entries', { query: q })
						.then(function (res) {
							countEl.textContent = res.total
								? CZ.plural(res.total, 'entry').replace(/entrys$/, 'entries')
								: 'No entries match';
							download.disabled = !res.total;
						})
						.catch(function () {
							countEl.textContent = '';
							download.disabled = false;
						});
				}, 200);
			}
			function go() {
				var q = params();
				q.format = opts.format;
				var extra = formats.filter(function (f) {
					return f.id === opts.format && typeof f.url === 'function';
				})[0];
				if (extra) {
					window.location.href = extra.url(q);
					CZ.toast('Preparing your ' + extra.label + '…');
					close();
					return;
				}
				var url = CZ.boot.urls.export;
				Object.keys(q).forEach(function (k) {
					url += '&' + k + '=' + encodeURIComponent(q[k]);
				});
				window.location.href = url;
				CZ.toast('Preparing your ' + (opts.format === 'xlsx' ? 'Excel file' : 'CSV') + '…');
				close();
			}
			function close() {
				document.removeEventListener('keydown', onKey, true);
				overlay.remove();
				if (opener) {
					opener.focus();
				}
			}
			function onKey(e) {
				if (e.key === 'Escape') {
					e.preventDefault();
					e.stopPropagation();
					close();
				}
			}
			function row(label, control) {
				return h(
					'div',
					{ class: 'cz-export__row' },
					h('label', { class: 'cz-export__label' }, label),
					h('div', null, control)
				);
			}
			var presets = [
				['today', 'Today'],
				['yesterday', 'Yesterday'],
				['last7', 'Last 7 days'],
				['last30', 'Last 30 days'],
				['this_month', 'This month'],
				['last_month', 'Last month'],
				['this_year', 'This year'],
				['last_year', 'Last year'],
				['all', 'All time'],
				['custom', 'Custom range…']
			];
			var presetSel = h(
				'select',
				{
					class: 'cz-select',
					onChange: function () {
						opts.preset = presetSel.value;
						if (opts.preset === 'custom' && !opts.from) {
							var r = rangeFor('this_month');
							opts.from = fromInput.value = r[0];
							opts.to = toInput.value = r[1];
						}
						refresh();
					}
				},
				presets.map(function (p) {
					return h('option', { value: p[0], selected: p[0] === opts.preset }, p[1]);
				})
			);
			var formSel = h(
				'select',
				{
					class: 'cz-select',
					onChange: function () {
						opts.form = parseInt(formSel.value, 10) || 0;
						refresh();
					}
				},
				h('option', { value: '0' }, 'All forms'),
				state.forms.map(function (f) {
					return h(
						'option',
						{ value: String(f.id), selected: f.id === opts.form },
						f.title
					);
				})
			);
			var viewSel = h(
				'select',
				{
					class: 'cz-select',
					onChange: function () {
						opts.view = viewSel.value;
						refresh();
					}
				},
				[
					['all', 'All except spam'],
					['inbox', 'Inbox (not archived)'],
					['starred', 'Starred'],
					['archived', 'Archived'],
					['spam', 'Spam'],
					['everything', 'Everything, including spam']
				].map(function (v) {
					return h('option', { value: v[0], selected: v[0] === opts.view }, v[1]);
				})
			);
			var filterNote =
				state.channel || state.search
					? h(
							'label',
							{ class: 'cz-toggle cz-export__filters' },
							h('input', {
								type: 'checkbox',
								class: 'cz-checkbox',
								checked: opts.useFilters,
								onChange: function (e) {
									opts.useFilters = e.target.checked;
									refresh();
								}
							}),
							h(
								'span',
								null,
								'Only entries matching the inbox filter: ' +
									[state.channel, state.search ? '“' + state.search + '”' : '']
										.filter(Boolean)
										.join(', ')
							)
						)
					: null;
			var HELP = {
				xlsx: 'One sheet per form, with sortable dates and a filter on every column.',
				csv: 'One table for every form. Opens in Excel, Google Sheets or anything else.'
			};
			// One PDF: each entry on its own pages with a bookmark, oldest first.
			var pdfFormat = {
				id: 'pdf',
				label: 'PDF',
				help:
					'One PDF, each entry on its own page with a bookmark, oldest first. Up to ' +
					(CZ.boot.pdfBulkMax || 200) +
					' entries.',
				url: function (q) {
					var out = {};
					Object.keys(q).forEach(function (k) {
						if (k !== 'format') {
							out[k] = q[k];
						}
					});
					return pdfBulkUrl(out);
				}
			};
			// Add-on formats: { id, label, help, url( params ) }.
			var formats = [pdfFormat].concat(
				(CZ.hooks.applyFilters('inbox.exportFormats', []) || []).filter(function (f) {
					return f && f.id && f.label && ['xlsx', 'csv', 'pdf'].indexOf(f.id) === -1;
				})
			);
			formats.forEach(function (f) {
				HELP[f.id] = f.help || '';
			});
			var formatSeg = h(
				'div',
				{ class: 'cz-seg', role: 'group', 'aria-label': 'Format' },
				[
					['xlsx', 'Excel'],
					['csv', 'CSV']
				]
					.concat(
						formats.map(function (f) {
							return [f.id, f.label];
						})
					)
					.map(function (f) {
						var b = h(
							'button',
							{
								type: 'button',
								class: 'cz-seg__btn' + (opts.format === f[0] ? ' is-on' : ''),
								'aria-pressed': opts.format === f[0] ? 'true' : 'false',
								onClick: function () {
									opts.format = f[0];
									formatSeg
										.querySelectorAll('.cz-seg__btn')
										.forEach(function (x) {
											x.classList.toggle('is-on', x === b);
											x.setAttribute(
												'aria-pressed',
												x === b ? 'true' : 'false'
											);
										});
									formatHelp.textContent = HELP[f[0]];
								}
							},
							f[1]
						);
						return b;
					})
			);
			var formatHelp = h('div', { class: 'cz-ctl__help' }, HELP[opts.format]);

			var box = h(
				'div',
				{
					class: 'cz-export',
					role: 'dialog',
					'aria-modal': 'true',
					'aria-labelledby': 'cz-export-title'
				},
				h(
					'div',
					{ class: 'cz-export__head' },
					h('h2', { id: 'cz-export-title', class: 'cz-export__title' }, 'Export entries'),
					h(
						'button',
						{
							type: 'button',
							class: 'cz-icon-btn',
							'aria-label': 'Close',
							onClick: close
						},
						CZ.icon('x', 14)
					)
				),
				h(
					'div',
					{ class: 'cz-export__body' },
					row('Dates', h('div', null, presetSel, custom)),
					state.forms.length > 1 ? row('Form', formSel) : null,
					row('Include', viewSel),
					filterNote ? row('', filterNote) : null,
					row('Format', h('div', null, formatSeg, formatHelp))
				),
				h(
					'div',
					{ class: 'cz-export__foot' },
					h(
						'span',
						{ class: 'cz-muted' },
						countEl,
						CZ.boot.timezone ? ' · dates in ' + CZ.boot.timezone.replace(/_/g, ' ') : ''
					),
					h('span', { class: 'cz-spacer' }),
					h('button', { type: 'button', class: 'cz-btn', onClick: close }, 'Cancel'),
					download
				)
			);
			var overlay = h(
				'div',
				{
					class: 'cz-admin cz-export-overlay',
					onClick: function (e) {
						if (e.target === overlay) {
							close();
						}
					}
				},
				box
			);
			document.body.appendChild(overlay);
			document.addEventListener('keydown', onKey, true);
			refresh();
			presetSel.focus();
		}

		/* --------------------------------------------------- Phone taps */

		var TAP_TYPES = [
			['call', 'Calls'],
			['text', 'Texts'],
			['whatsapp', 'WhatsApp']
		];

		/** "202612" → "December 2026". */
		function monthLabel(ym) {
			var d = new Date(Date.UTC(Number(ym.slice(0, 4)), Number(ym.slice(4, 6)) - 1, 1));
			return d.toLocaleDateString('en-US', {
				month: 'long',
				year: 'numeric',
				timeZone: 'UTC'
			});
		}

		/** "+13135550100" → "(313) 555-0100"; other numbers as they are. */
		function phoneLabel(n) {
			var m = /^\+1(\d{3})(\d{3})(\d{4})$/.exec(n) || /^(\d{3})(\d{3})(\d{4})$/.exec(n);
			return m ? '(' + m[1] + ') ' + m[2] + '-' + m[3] : n;
		}

		function tapsButton() {
			var t = CZ.boot.taps || {};
			var count = t.enabled
				? t.total
					? h('span', { class: 'cz-side__count' }, String(t.total))
					: null
				: h('span', { class: 'cz-side__count' }, 'Off');
			return h(
				'button',
				{
					type: 'button',
					class: 'cz-side__link',
					title: t.enabled
						? 'Taps on phone, text and WhatsApp links this month'
						: 'Counting is off',
					onClick: function (ev) {
						openTaps(ev.currentTarget);
					}
				},
				CZ.icon('phone', 14),
				h('span', { class: 'cz-side__label' }, 'Phone taps'),
				count
			);
		}

		function openTaps(opener) {
			var month = '';
			var body = h('div', { class: 'cz-export__body cz-taps__body' });
			var monthSel = h('select', {
				class: 'cz-select cz-select--sm',
				'aria-label': 'Month',
				onChange: function () {
					month = monthSel.value;
					load();
				}
			});

			function close() {
				document.removeEventListener('keydown', onKey, true);
				overlay.remove();
				if (opener && document.body.contains(opener)) {
					opener.focus();
				}
			}
			function onKey(e) {
				if (e.key === 'Escape') {
					e.preventDefault();
					e.stopPropagation();
					close();
				}
			}
			function heading(text) {
				return h('h3', { class: 'cz-taps__heading' }, text);
			}

			/** Rows with a count per type. Only types that have taps this month get a column. */
			function typedTable(label, rows, types, cell) {
				return h(
					'table',
					{ class: 'cz-table cz-taps__table' },
					h(
						'thead',
						null,
						h(
							'tr',
							null,
							h('th', { scope: 'col' }, label),
							types.map(function (t) {
								return h('th', { scope: 'col', class: 'cz-num' }, t[1]);
							}),
							types.length > 1
								? h('th', { scope: 'col', class: 'cz-num' }, 'Total')
								: null
						)
					),
					h(
						'tbody',
						null,
						rows.map(function (r) {
							return h(
								'tr',
								null,
								h('td', null, cell(r)),
								types.map(function (t) {
									return h('td', { class: 'cz-num' }, String(r[t[0]] || 0));
								}),
								types.length > 1
									? h(
											'td',
											{ class: 'cz-num' },
											h('strong', null, String(r.total))
										)
									: null
							);
						})
					)
				);
			}

			function topTable(label, rows) {
				var shown = rows.slice(0, 10);
				return h(
					'table',
					{ class: 'cz-table cz-taps__table' },
					h(
						'thead',
						null,
						h(
							'tr',
							null,
							h('th', { scope: 'col' }, label),
							h('th', { scope: 'col', class: 'cz-num' }, 'Taps')
						)
					),
					h(
						'tbody',
						null,
						shown.map(function (r) {
							return h(
								'tr',
								null,
								h('td', { class: 'cz-taps__name', title: r.name }, r.name),
								h('td', { class: 'cz-num' }, String(r.total))
							);
						})
					)
				);
			}

			function render(d) {
				month = d.month;
				CZ.clear(monthSel);
				d.months.forEach(function (m) {
					monthSel.appendChild(
						h('option', { value: m, selected: m === d.month }, monthLabel(m))
					);
				});
				CZ.clear(body);
				if (!d.enabled) {
					body.appendChild(
						h(
							'p',
							{ class: 'cz-taps__off' },
							'Counting is off, so new taps aren’t counted. ',
							CZ.boot.canManage
								? h(
										'a',
										{ href: CZ.boot.urls.settings + '#taps' },
										'Turn it on in Settings → Phone taps'
									)
								: 'An administrator can turn it on in Settings → Phone taps.'
						)
					);
				}
				if (!d.total) {
					body.appendChild(
						h(
							'div',
							{ class: 'cz-empty cz-taps__empty' },
							h(
								'div',
								{ class: 'cz-empty__title' },
								'No taps in ' + monthLabel(d.month)
							),
							h(
								'div',
								{ class: 'cz-empty__text' },
								'When a visitor taps a phone, text or WhatsApp link on your site, it’s counted here with the channel they came from.'
							)
						)
					);
					return;
				}
				var types = TAP_TYPES.filter(function (t) {
					return d.type[t[0]] > 0;
				});
				var parts = types.map(function (t) {
					return (
						d.type[t[0]] + ' ' + (t[0] === 'whatsapp' ? 'WhatsApp' : t[1].toLowerCase())
					);
				});
				var dev = d.device || {};
				body.appendChild(
					h(
						'p',
						{ class: 'cz-taps__summary' },
						h('strong', null, CZ.plural(d.total, 'tap')),
						types.length > 1 ? ': ' + parts.join(', ') : '',
						dev.mobile || dev.desktop
							? ' · ' +
									(dev.mobile || 0) +
									' on mobile, ' +
									(dev.desktop || 0) +
									' on desktop'
							: ''
					)
				);
				var one = types.length > 1 ? types : [[types[0][0], 'Taps']];
				body.appendChild(heading('By channel'));
				body.appendChild(
					typedTable('Channel', d.channel, one, function (r) {
						return r.name === 'Unknown'
							? h(
									'span',
									{ class: 'cz-muted', title: 'Attribution was off' },
									'Unknown'
								)
							: h('span', { class: CZ.channelClass(r.name) }, r.name);
					})
				);
				if (d.number.length) {
					body.appendChild(heading(d.number.length > 1 ? 'Numbers' : 'Number'));
					body.appendChild(
						typedTable('Number', d.number, one, function (r) {
							return h('span', { class: 'cz-num' }, phoneLabel(r.name));
						})
					);
				}
				var lists = [
					['Source / medium', d.source],
					['Campaign', d.campaign],
					['Page', d.page]
				].filter(function (l) {
					return l[1].length;
				});
				if (lists.length) {
					body.appendChild(
						h(
							'div',
							{ class: 'cz-taps__lists' },
							lists.map(function (l) {
								return h('div', null, heading(l[0]), topTable(l[0], l[1]));
							})
						)
					);
				}
			}

			function load() {
				CZ.clear(body);
				body.appendChild(h('p', { class: 'cz-muted' }, 'Loading…'));
				CZ.api('taps', { query: { month: month } })
					.then(render)
					.catch(function (err) {
						CZ.clear(body);
						body.appendChild(
							h(
								'p',
								{ class: 'cz-taps__off' },
								(err && err.message) || 'Couldn’t load the counts.'
							)
						);
					});
			}

			var box = h(
				'div',
				{
					class: 'cz-export cz-taps',
					role: 'dialog',
					'aria-modal': 'true',
					'aria-labelledby': 'cz-taps-title'
				},
				h(
					'div',
					{ class: 'cz-export__head' },
					h(
						'h2',
						{ id: 'cz-taps-title', class: 'cz-export__title' },
						'Phone, text and WhatsApp taps'
					),
					monthSel,
					h(
						'button',
						{
							type: 'button',
							class: 'cz-icon-btn',
							'aria-label': 'Close',
							onClick: close
						},
						CZ.icon('x', 14)
					)
				),
				body,
				h(
					'div',
					{ class: 'cz-export__foot cz-taps__foot' },
					h(
						'span',
						{ class: 'cz-muted' },
						'A tap opens the visitor’s phone app; it doesn’t prove the call was made. Monthly totals' +
							(CZ.boot.timezone
								? ' in ' + CZ.boot.timezone.replace(/_/g, ' ') + ' time'
								: '') +
							'. Taps by people who manage Criz Forms aren’t counted.'
					),
					h('button', { type: 'button', class: 'cz-btn', onClick: close }, 'Close')
				)
			);
			var overlay = h(
				'div',
				{
					class: 'cz-admin cz-export-overlay',
					onClick: function (e) {
						if (e.target === overlay) {
							close();
						}
					}
				},
				box
			);
			document.body.appendChild(overlay);
			document.addEventListener('keydown', onKey, true);
			load();
			monthSel.focus();
		}

		function setView(view) {
			state.view = view;
			state.page = 1;
			state.openId = 0;
			load();
		}

		// "Leads going to Spam" banner: shown until dismissed or a week old (the server decides).
		function alarmBanner() {
			CZ.clear(alarmBox);
			healthBanner();
			var a = state.alarm;
			if (!a || !a.count) {
				return;
			}
			var onSpam = state.view === 'spam';
			alarmBox.appendChild(
				h(
					'div',
					{ class: 'cz-alarm', role: 'status' },
					CZ.icon('spam', 14),
					h(
						'span',
						{ class: 'cz-alarm__text' },
						h('strong', null, CZ.plural(a.count, 'submission') + ' went to Spam'),
						// The banner stays up to 7 days, so an older alarm names its day.
						(a.raisedAt && Date.now() - new Date(a.raisedAt).getTime() > 86400000
							? ' in the day up to ' +
								new Date(a.raisedAt).toLocaleDateString([], {
									weekday: 'short',
									month: 'short',
									day: 'numeric'
								})
							: ' in the last day') +
							' only because a technical check failed' +
							(a.total ? ' (out of ' + a.total + ')' : '') +
							'. They may be real leads. A page cache or a script optimizer can cause this.'
					),
					h(
						'span',
						{ class: 'cz-alarm__actions' },
						onSpam
							? null
							: h(
									'button',
									{
										type: 'button',
										class: 'cz-btn cz-btn--xs',
										onClick: function () {
											setView('spam');
										}
									},
									'Review Spam'
								),
						!canEdit
							? null
							: h(
									'button',
									{
										type: 'button',
										class: 'cz-btn cz-btn--ghost cz-btn--xs',
										onClick: function () {
											CZ.api('spam-alarm/dismiss', { method: 'POST' })
												.then(function () {
													state.alarm = null;
													alarmBanner();
													CZ.toast(
														"Dismissed. You'll hear again if it happens again."
													);
												})
												.catch(CZ.error);
										}
									},
									'Dismiss'
								)
					)
				)
			);
		}

		// "A form has gone quiet" banner: until a lead arrives or someone dismisses it (the server decides).
		function healthBanner() {
			var list = state.health || [];
			if (!list.length) {
				return;
			}
			var one = list.length === 1 ? list[0] : null;
			var spam = 0;
			list.forEach(function (q) {
				spam += q.spam || 0;
			});
			var text = one
				? [
						h(
							'strong',
							null,
							'“' + one.title + '” hasn’t had a lead in ' + CZ.plural(one.days, 'day')
						),
						'. It usually gets ' +
							one.usual +
							'. Open its page and send a test entry to make sure it still works.'
					]
				: [
						h('strong', null, list.length + ' forms have gone quiet: '),
						list
							.map(function (q) {
								return '“' + q.title + '” (' + CZ.plural(q.days, 'day') + ')';
							})
							.join(', ') +
							'. Open their pages and send a test entry to make sure they still work.'
					];
			if (spam) {
				text.push(' ' + CZ.plural(spam, 'submission') + ' went to Spam in that time.');
			}
			alarmBox.appendChild(
				h(
					'div',
					{ class: 'cz-alarm cz-alarm--quiet', role: 'status' },
					CZ.icon('clock', 14),
					h('span', { class: 'cz-alarm__text' }, text),
					h(
						'span',
						{ class: 'cz-alarm__actions' },
						spam && state.view !== 'spam'
							? h(
									'button',
									{
										type: 'button',
										class: 'cz-btn cz-btn--xs',
										onClick: function () {
											setView('spam');
										}
									},
									'Review Spam'
								)
							: null,
						one && CZ.boot.canManage
							? h(
									'a',
									{
										class: 'cz-btn cz-btn--xs',
										href: CZ.boot.urls.forms + '&form=' + one.form
									},
									'Open form'
								)
							: null,
						!canEdit
							? null
							: h(
									'button',
									{
										type: 'button',
										class: 'cz-btn cz-btn--ghost cz-btn--xs',
										onClick: function () {
											CZ.api('health/dismiss', { method: 'POST' })
												.then(function () {
													state.health = null;
													alarmBanner();
													CZ.toast(
														"Dismissed. You'll hear again if it goes quiet again."
													);
												})
												.catch(CZ.error);
										}
									},
									'Dismiss'
								)
					)
				)
			);
		}

		function renderList() {
			alarmBanner();
			// Toolbar
			CZ.clear(listBar);
			var selectedCount = Object.keys(state.selected).filter(function (k) {
				return state.selected[k];
			}).length;
			var all = h('input', {
				type: 'checkbox',
				class: 'cz-checkbox',
				'aria-label': 'Select all on this page',
				checked: selectedCount > 0 && selectedCount === state.items.length,
				onChange: function () {
					state.selected = {};
					if (all.checked) {
						state.items.forEach(function (it) {
							state.selected[it.id] = true;
						});
					}
					renderList();
				}
			});
			all.indeterminate = selectedCount > 0 && selectedCount < state.items.length;
			var bulk = function (icon, label, action) {
				return h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--ghost cz-btn--icon',
						title: label,
						'aria-label': label,
						disabled: !state.items.length,
						onClick: function () {
							act(action);
						}
					},
					CZ.icon(icon)
				);
			};
			var inArchive = state.view === 'archived';
			var inSpam = state.view === 'spam';
			CZ.append(listBar, [
				all,
				!canEdit
					? null
					: inArchive || inSpam
						? bulk('inbox', 'Move to inbox', inSpam ? 'not_spam' : 'inbox')
						: bulk('archive', 'Archive (e)', 'archive'),
				!canEdit || inSpam ? null : bulk('spam', 'Mark as spam (#)', 'spam'),
				!canEdit ? null : bulk('mail', 'Mark unread (u)', 'unread'),
				!canEdit ? null : bulk('trash', 'Delete', 'delete'),
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--ghost cz-btn--icon',
						title: 'Download as one PDF',
						'aria-label': 'Download as one PDF',
						disabled: !state.items.length,
						onClick: downloadPdf
					},
					CZ.icon('file')
				),
				// Add-on actions for the selected rows (or the open one).
				(
					CZ.hooks.applyFilters('inbox.bulkActions', [], {
						view: state.view,
						form: state.form
					}) || []
				)
					.filter(function (a) {
						return a && a.label && typeof a.run === 'function';
					})
					.map(function (a) {
						return h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost cz-btn--icon',
								title: a.label,
								'aria-label': a.label,
								disabled: !state.items.length,
								onClick: function () {
									a.run(targetIds(), {
										toast: CZ.toast,
										reload: function () {
											load(true);
										}
									});
								}
							},
							CZ.icon(a.icon || 'down')
						);
					}),
				h(
					'span',
					{ class: 'cz-list__selected' },
					selectedCount ? selectedCount + ' selected' : ''
				),
				h('span', { class: 'cz-spacer' }),
				h(
					'span',
					{ class: 'cz-list__view' },
					(VIEWS.filter(function (v) {
						return v[0] === state.view;
					})[0] || ['', ''])[1]
				),
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--ghost cz-btn--icon cz-refresh',
						title: 'Refresh (r)',
						'aria-label': 'Refresh',
						'data-cz-refresh': '1',
						onClick: function () {
							refresh();
						}
					},
					CZ.icon('refresh')
				)
			]);

			// Rows
			CZ.clear(listBody);
			if (!state.items.length) {
				listBody.appendChild(
					h(
						'div',
						{ class: 'cz-empty' },
						h(
							'div',
							{ class: 'cz-empty__title' },
							state.search
								? 'No entries match “' + state.search + '”'
								: state.view === 'spam'
									? 'No spam. Nice.'
									: 'Nothing here yet'
						),
						h(
							'div',
							{ class: 'cz-empty__text' },
							state.view === 'inbox' && !state.search
								? 'New submissions land here the moment they arrive, even if email delivery fails.'
								: ''
						)
					)
				);
			}
			state.items.forEach(function (it, i) {
				var check = h('input', {
					type: 'checkbox',
					class: 'cz-checkbox',
					'aria-label': 'Select entry ' + it.id,
					checked: !!state.selected[it.id],
					onClick: function (e) {
						e.stopPropagation();
					},
					onChange: function () {
						state.selected[it.id] = check.checked;
						renderList();
					}
				});
				var star = !canEdit
					? h(
							'span',
							{
								class: 'cz-star' + (it.starred ? ' is-on' : ''),
								title: it.starred ? 'Starred' : ''
							},
							it.starred ? CZ.icon('star', 14) : null
						)
					: h(
							'button',
							{
								type: 'button',
								class: 'cz-star' + (it.starred ? ' is-on' : ''),
								'aria-label': it.starred ? 'Unstar' : 'Star',
								'aria-pressed': it.starred ? 'true' : 'false',
								onClick: function (e) {
									e.stopPropagation();
									act(it.starred ? 'unstar' : 'star', [it.id]);
								}
							},
							CZ.icon('star', 14)
						);
				var who = it.name || it.email || 'Entry #' + it.id;
				listBody.appendChild(
					h(
						'div',
						{
							class: [
								'cz-row',
								it.status === 'new' ? 'is-unread' : '',
								i === state.cursor ? 'is-cursor' : '',
								state.openId === it.id ? 'is-open' : '',
								state.selected[it.id] ? 'is-selected' : ''
							],
							role: 'option',
							'aria-selected': state.openId === it.id ? 'true' : 'false',
							dataset: { id: String(it.id) },
							onClick: function () {
								state.cursor = i;
								open(it.id);
							}
						},
						check,
						star,
						h(
							'span',
							{ class: 'cz-row__who', title: it.email || '' },
							it.status === 'new'
								? h('span', { class: 'cz-unread-dot', 'aria-label': 'Unread' })
								: null,
							who
						),
						// Labels get their own column, so a narrow list shrinks the name, not the label.
						h(
							'span',
							{ class: 'cz-row__badges' },
							it.suspect
								? h(
										'span',
										{
											class: 'cz-pill cz-pill--warn cz-row__suspect',
											title: 'Only a technical check failed. Probably a real person.'
										},
										'Maybe a lead'
									)
								: null,
							CZ.hooks.applyFilters('inbox.rowBadges', [], it) || null
						),
						h(
							'span',
							{ class: 'cz-row__snippet' },
							state.form ? null : h('span', { class: 'cz-row__form' }, it.form_title),
							it.snippet
						),
						it.channel
							? h(
									'span',
									{
										class: CZ.channelClass(it.channel),
										title:
											(it.source || '') + (it.medium ? ' / ' + it.medium : '')
									},
									it.channel
								)
							: h('span'),
						h(
							'time',
							{
								class: 'cz-row__time',
								datetime: it.created_at,
								title: CZ.fullDate(it.created_at)
							},
							CZ.timeAgo(it.created_at)
						)
					)
				);
			});
			var cur = listBody.querySelector('.is-cursor');
			if (cur && cur.scrollIntoView) {
				cur.scrollIntoView({ block: 'nearest' });
			}

			// Footer / pager
			CZ.clear(listFoot);
			var from = state.total ? (state.page - 1) * PER_PAGE + 1 : 0;
			var to = Math.min(state.total, state.page * PER_PAGE);
			CZ.append(listFoot, [
				h('span', null, state.total ? from + '–' + to + ' of ' + state.total : '0 entries'),
				h('span', { class: 'cz-spacer' }),
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--ghost cz-btn--icon',
						'aria-label': 'Previous page',
						disabled: state.page <= 1,
						onClick: function () {
							state.page--;
							load();
						}
					},
					CZ.icon('chevronL')
				),
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--ghost cz-btn--icon',
						'aria-label': 'Next page',
						disabled: to >= state.total,
						onClick: function () {
							state.page++;
							load();
						}
					},
					CZ.icon('chevronR')
				)
			]);
		}

		function section(title, body, extra) {
			return h(
				'section',
				{ class: 'cz-sec' },
				h('h3', { class: 'cz-sec__title' }, title, extra || null),
				body
			);
		}

		function kv(rows) {
			return h(
				'dl',
				{ class: 'cz-kv' },
				rows
					.filter(function (r) {
						return r && r[1] !== '' && r[1] != null;
					})
					.map(function (r) {
						return [h('dt', null, r[0]), h('dd', null, r[1])];
					})
			);
		}

		function link(url) {
			if (!url) {
				return '';
			}
			if (!/^https?:\/\//i.test(url)) {
				return url; // Only real web addresses become clickable.
			}
			var short = url.replace(/^https?:\/\/(www\.)?/, '');
			return h(
				'a',
				{ href: url, target: '_blank', rel: 'noopener noreferrer', title: url },
				short.length > 70 ? short.slice(0, 70) + '…' : short
			);
		}

		function sm(touch) {
			if (!touch || !touch.source) {
				return '';
			}
			return touch.source + (touch.medium ? ' / ' + touch.medium : '');
		}

		function renderDetail(e) {
			CZ.clear(detail);
			if (!e) {
				detail.appendChild(
					h(
						'div',
						{ class: 'cz-empty cz-empty--detail' },
						h('div', { class: 'cz-empty__title' }, 'Select an entry'),
						h(
							'div',
							{ class: 'cz-empty__text' },
							'Use j and k to move, ? for all shortcuts.'
						)
					)
				);
				return;
			}
			var isSpam = e.status === 'spam';
			var who = e.name || e.email || 'Entry #' + e.id;
			var actions = h(
				'div',
				{ class: 'cz-actions' },
				!canEdit
					? null
					: h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost' + (e.starred ? ' is-on' : ''),
								title: 'Star (s)',
								onClick: function () {
									act(e.starred ? 'unstar' : 'star', [e.id]);
								}
							},
							CZ.icon('star', 14),
							e.starred ? 'Starred' : 'Star'
						),
				!canEdit
					? null
					: e.status === 'archived'
						? h(
								'button',
								{
									type: 'button',
									class: 'cz-btn cz-btn--ghost',
									onClick: function () {
										act('inbox', [e.id]);
									}
								},
								CZ.icon('inbox', 14),
								'Move to inbox'
							)
						: isSpam
							? null
							: h(
									'button',
									{
										type: 'button',
										class: 'cz-btn cz-btn--ghost',
										title: 'Archive (e)',
										onClick: function () {
											act('archive', [e.id]);
										}
									},
									CZ.icon('archive', 14),
									'Archive'
								),
				!canEdit
					? null
					: h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost',
								title: isSpam ? 'Not spam (#)' : 'Spam (#)',
								onClick: function () {
									act(isSpam ? 'not_spam' : 'spam', [e.id]);
								}
							},
							CZ.icon(isSpam ? 'check' : 'spam', 14),
							isSpam ? 'Not spam' : 'Spam'
						),
				e.email
					? h(
							'a',
							{
								class: 'cz-btn cz-btn--ghost',
								href:
									'mailto:' +
									e.email +
									'?subject=' +
									encodeURIComponent('Re: ' + (e.form_title || 'your enquiry'))
							},
							CZ.icon('send', 14),
							'Reply'
						)
					: null,
				e.pdf_url
					? h(
							'a',
							{
								class: 'cz-btn cz-btn--ghost',
								href: e.pdf_url,
								target: '_blank',
								rel: 'noopener',
								title: 'Open as PDF (p)',
								'data-cz-pdf': String(e.id)
							},
							CZ.icon('file', 14),
							'PDF'
						)
					: null,
				h('span', { class: 'cz-spacer' }),
				!canEdit
					? null
					: h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost cz-btn--icon',
								title: 'Delete',
								'aria-label': 'Delete entry',
								onClick: function () {
									act('delete', [e.id]);
								}
							},
							CZ.icon('trash')
						)
			);

			var head = h(
				'header',
				{ class: 'cz-detail__head' },
				h('h2', { class: 'cz-detail__title' }, who),
				h(
					'div',
					{ class: 'cz-detail__meta' },
					e.email && e.name ? h('a', { href: 'mailto:' + e.email }, e.email) : null,
					h('span', null, e.form_title),
					h('time', { datetime: e.created_at }, CZ.fullDate(e.created_at)),
					e.channel ? h('span', { class: CZ.channelClass(e.channel) }, e.channel) : null
				),
				actions
			);
			detail.appendChild(head);

			if (isSpam) {
				detail.appendChild(
					h(
						'div',
						{ class: 'cz-banner cz-banner--warn' },
						h('strong', null, 'Quarantined as spam (score ' + e.spam_score + ').'),
						e.suspect
							? ' This looks like a real person: it only failed a technical check, not the honeypot, blocklist or content checks. If it is, mark it “Not spam” to send its notifications.'
							: ' Nothing was emailed. Marking it “Not spam” sends its notifications. Files are not kept for spam.'
					)
				);
			}

			var body = h('div', { class: 'cz-detail__body' });
			detail.appendChild(body);
			var hookApi = {
				h: h,
				section: section,
				kv: kv,
				link: link,
				reload: function () {
					open(e.id, true);
				},
				refreshList: function () {
					load();
				}
			};
			CZ.hooks.doAction('inbox.beforeSubmission', body, e, hookApi);

			body.appendChild(
				section(
					'Submission',
					kv(
						e.fields.map(function (f) {
							var value = f.value;
							if (f.lines && f.lines.length) {
								// An address: two lines and a map link.
								value = h(
									'span',
									{ class: 'cz-address' },
									f.lines.map(function (line, i) {
										return [i ? h('br') : null, line];
									}),
									f.map
										? h(
												'a',
												{
													class: 'cz-address__map',
													href: f.map,
													target: '_blank',
													rel: 'noopener noreferrer'
												},
												'Open in Maps'
											)
										: null
								);
							}
							return [
								f.label,
								f.encrypted
									? h('span', null, value, ' ', CZ.icon('lock', 12))
									: value
							];
						})
					)
				)
			);

			if (e.files && e.files.length) {
				body.appendChild(
					section(
						'Files',
						h(
							'ul',
							{ class: 'cz-files' },
							e.files.map(function (f) {
								return h(
									'li',
									null,
									CZ.icon('file', 14),
									h('a', { href: f.url }, f.original),
									h('span', { class: 'cz-muted' }, ' ' + CZ.bytes(f.size))
								);
							})
						)
					)
				);
			}

			var a = e.attribution || {};
			// Other entries from the same person (by email), across forms.
			var hist = e.history || { total: 0, items: [] };
			if (hist.total) {
				body.appendChild(
					section(
						'Also from ' + (e.name || e.email),
						h(
							'div',
							null,
							h(
								'ul',
								{ class: 'cz-history' },
								hist.items.map(function (it) {
									return h(
										'li',
										null,
										h(
											'button',
											{
												type: 'button',
												class: 'cz-history__item',
												onClick: function () {
													open(it.id);
												}
											},
											h('span', { class: 'cz-history__form' }, it.form_title),
											CZ.hooks.applyFilters('inbox.rowBadges', [], it) ||
												null,
											h(
												'span',
												{ class: 'cz-history__snippet' },
												it.snippet || ''
											),
											h(
												'time',
												{
													class: 'cz-history__time',
													datetime: it.created_at,
													title: CZ.fullDate(it.created_at)
												},
												CZ.timeAgo(it.created_at)
											)
										)
									);
								})
							),
							hist.total > hist.items.length
								? h(
										'button',
										{
											type: 'button',
											class: 'cz-btn cz-btn--ghost cz-btn--xs cz-history__all',
											onClick: function () {
												searchInput.value = e.email;
												state.search = e.email;
												state.view = 'all';
												state.page = 1;
												load();
											}
										},
										'Show all ' + (hist.total + 1) + ' in the inbox'
									)
								: null
						),
						h('span', { class: 'cz-sec__count' }, String(hist.total))
					)
				);
			}

			body.appendChild(
				section(
					'Where they came from',
					kv([
						[
							'Channel',
							e.channel
								? h('span', { class: CZ.channelClass(e.channel) }, e.channel)
								: ''
						],
						['Last touch', sm(a.last)],
						['Campaign', a.last && a.last.campaign ? a.last.campaign : ''],
						[
							'Term / content',
							a.last && (a.last.term || a.last.content)
								? [a.last.term, a.last.content].filter(Boolean).join(' · ')
								: ''
						],
						[
							'First touch',
							a.first
								? h(
										'span',
										null,
										sm(a.first),
										a.first_channel
											? h(
													'span',
													{ class: 'cz-muted' },
													' · ' + a.first_channel
												)
											: null
									)
								: ''
						],
						[
							'Ad click',
							a.last && a.last.click_id_type
								? (AD_PLATFORMS[a.last.click_id_type] || a.last.click_id_type) +
									(a.last.click_id ? ' · ' + a.last.click_id : '')
								: ''
						],
						['Landing page', link(e.landing_page)],
						['Referrer', link(e.referrer)],
						['Submitted from', link(e.conversion_page)]
					])
				)
			);

			// Add-ons add sections here (Pro: the visitor journey).
			CZ.hooks.doAction('inbox.afterSource', body, e, hookApi);

			var reasons = e.spam_reasons || [];
			var ver =
				{
					turnstile: 'Cloudflare Turnstile',
					recaptcha: 'reCAPTCHA',
					hcaptcha: 'hCaptcha',
					pow: 'Proof-of-work',
					fallback: 'Built-in checks (provider unavailable)',
					basic: 'Honeypot + time trap',
					imported: 'Imported (checked by the plugin it came from)',
					'cf7-fallback':
						'Content checks (sent from a page that still had the Contact Form 7 form cached)'
				}[e.verification] || e.verification;
			body.appendChild(
				section(
					'Spam check',
					h(
						'div',
						null,
						h(
							'div',
							{ class: 'cz-score' },
							h(
								'div',
								{ class: 'cz-score__bar' },
								h('span', {
									style: { width: Math.min(100, e.spam_score) + '%' },
									class:
										e.spam_score >= 60
											? 'is-bad'
											: e.spam_score >= 25
												? 'is-warn'
												: 'is-good'
								})
							),
							h('span', { class: 'cz-score__num' }, 'Score ' + e.spam_score),
							h(
								'span',
								{ class: 'cz-muted' },
								(isSpam ? 'Checked with ' : 'Verified by ') + ver
							)
						),
						reasons.length
							? h(
									'ul',
									{ class: 'cz-reasons' },
									reasons.map(function (r) {
										return h(
											'li',
											null,
											h('span', { class: 'cz-reasons__pts' }, '+' + r.points),
											r.label
										);
									})
								)
							: h('div', { class: 'cz-muted' }, 'Passed every check.')
					)
				)
			);

			if (e.consent && e.consent.length) {
				body.appendChild(
					section(
						'Consent',
						h(
							'ul',
							{ class: 'cz-consent-log' },
							e.consent.map(function (c) {
								return h(
									'li',
									null,
									h(
										'span',
										{ class: c.given ? 'cz-pill cz-pill--good' : 'cz-pill' },
										c.given ? 'Given' : 'Not given'
									),
									' “' + c.text + '”',
									h(
										'span',
										{ class: 'cz-muted' },
										' · ' +
											CZ.fullDate(c.at) +
											' · #' +
											String(c.hash).slice(0, 8)
									)
								);
							})
						)
					)
				);
			}

			var resend = h(
				'button',
				{
					type: 'button',
					class: 'cz-btn cz-btn--ghost cz-btn--xs',
					onClick: function () {
						resend.disabled = true;
						CZ.api('entries/' + e.id + '/resend', { method: 'POST' })
							.then(function (fresh) {
								CZ.toast('Notifications sent again');
								state.detail = fresh;
								renderDetail(fresh);
							})
							.catch(CZ.error);
					}
				},
				'Resend'
			);
			body.appendChild(
				section(
					'Email log',
					e.mail_log && e.mail_log.length
						? h(
								'ul',
								{ class: 'cz-maillog' },
								e.mail_log.map(function (m) {
									var retry =
										m.status === 'failed' && canEdit
											? h(
													'button',
													{
														type: 'button',
														class: 'cz-btn cz-btn--ghost cz-btn--xs',
														onClick: function () {
															CZ.api('mail/' + m.id + '/retry', {
																method: 'POST'
															})
																.then(function (r) {
																	CZ.toast(
																		r.sent
																			? 'Sent'
																			: 'Still failing',
																		r.sent ? '' : 'error'
																	);
																	open(e.id, true);
																})
																.catch(CZ.error);
														}
													},
													'Retry'
												)
											: null;
									return h(
										'li',
										null,
										h(
											'span',
											{
												class:
													'cz-pill cz-pill--' +
													(m.status === 'sent'
														? 'good'
														: m.status === 'failed'
															? 'bad'
															: 'warn')
											},
											m.status
										),
										h('span', { class: 'cz-maillog__to' }, m.recipient || '—'),
										h(
											'span',
											{ class: 'cz-maillog__subject cz-muted' },
											m.subject
										),
										h(
											'span',
											{ class: 'cz-muted' },
											m.attempts > 1 ? m.attempts + ' tries' : ''
										),
										retry,
										m.error
											? h('div', { class: 'cz-maillog__error' }, m.error)
											: null
									);
								})
							)
						: h(
								'div',
								{ class: 'cz-muted' },
								isSpam
									? 'Not sent (quarantined).'
									: 'No notifications for this entry.'
							),
					isSpam || !canEdit ? null : resend
				)
			);

			// Add-ons add sections here (Pro: the CRM log with Retry).
			CZ.hooks.doAction('inbox.afterMail', body, e, hookApi);

			var noteInput = h('textarea', {
				class: 'cz-input cz-input--note',
				rows: '2',
				placeholder: 'Add an internal note… (⌘↵ to save)',
				'aria-label': 'Add a note'
			});
			var saveNote = function () {
				var text = noteInput.value.trim();
				if (!text) {
					return;
				}
				CZ.api('entries/' + e.id + '/notes', { method: 'POST', body: { note: text } })
					.then(function (fresh) {
						state.detail = fresh;
						renderDetail(fresh);
					})
					.catch(CZ.error);
			};
			noteInput.addEventListener('keydown', function (ev) {
				if (ev.key === 'Enter' && (ev.metaKey || ev.ctrlKey)) {
					saveNote();
					ev.preventDefault();
				}
			});
			body.appendChild(
				section(
					'Notes',
					h(
						'div',
						null,
						(e.notes || []).map(function (n) {
							return h(
								'div',
								{ class: 'cz-note' },
								h(
									'div',
									{ class: 'cz-note__meta' },
									n.author + ' · ' + CZ.fullDate(n.created_at)
								),
								h('div', { class: 'cz-note__text' }, n.note)
							);
						}),
						canEdit
							? h(
									'div',
									{ class: 'cz-note-form' },
									noteInput,
									h(
										'button',
										{ type: 'button', class: 'cz-btn', onClick: saveNote },
										'Add note'
									)
								)
							: e.notes && e.notes.length
								? null
								: h('div', { class: 'cz-muted' }, 'No notes.')
					)
				)
			);

			body.appendChild(
				section(
					'Technical',
					kv([
						['Entry ID', String(e.id)],
						['IP', e.ip || 'Not stored'],
						['Browser', e.user_agent]
					])
				)
			);
		}

		/* -------------------------------------------------------- Keyboard */

		function move(delta, openIt) {
			if (!state.items.length) {
				return;
			}
			state.cursor = Math.max(
				0,
				Math.min(state.items.length - 1, (state.cursor < 0 ? 0 : state.cursor) + delta)
			);
			if (openIt !== false) {
				open(state.items[state.cursor].id);
			} else {
				renderList();
			}
		}

		function showHelp() {
			CZ.help([
				['j', 'Next entry'],
				['k', 'Previous entry'],
				['e', 'Archive / move to inbox'],
				['s', 'Star / unstar'],
				['#', 'Spam / not spam'],
				['u', 'Mark unread'],
				['p', 'Open as PDF'],
				['x', 'Select'],
				['r', 'Refresh'],
				['/', 'Search'],
				['⌘ K', 'Jump to view or form'],
				['esc', 'Clear selection']
			]);
		}

		var palette = CZ.palette(function () {
			var items = VIEWS.map(function (v) {
				return {
					label: 'View: ' + v[1],
					hint: state.counts[v[0]] ? String(state.counts[v[0]]) : '',
					run: function () {
						setView(v[0]);
					}
				};
			});
			state.forms.forEach(function (f) {
				items.push({
					label: 'Form: ' + f.title,
					hint: f.unread ? f.unread + ' unread' : '',
					run: function () {
						state.form = f.id;
						state.page = 1;
						load();
					}
				});
			});
			CHANNELS.forEach(function (c) {
				items.push({
					label: 'Channel: ' + c,
					run: function () {
						state.channel = c;
						state.page = 1;
						load();
					}
				});
			});
			items.push({
				label: 'Export entries…',
				hint: 'Excel, CSV or PDF',
				run: function () {
					openExport(exportBtn);
				}
			});
			items.push({
				label: 'Clear filters',
				run: function () {
					state.form = 0;
					state.channel = '';
					state.search = '';
					searchInput.value = '';
					load();
				}
			});
			if (CZ.boot.canManage) {
				items.push({
					label: 'Go to Forms',
					run: function () {
						window.location.href = CZ.boot.urls.forms;
					}
				});
				items.push({
					label: 'Go to Settings',
					run: function () {
						window.location.href = CZ.boot.urls.settings;
					}
				});
			}
			return items;
		});

		CZ.keys({
			j: function () {
				move(1);
			},
			arrowdown: function () {
				move(1);
			},
			k: function () {
				move(-1);
			},
			arrowup: function () {
				move(-1);
			},
			enter: function () {
				if (current()) {
					open(current().id);
				}
			},
			o: function () {
				if (current()) {
					open(current().id);
				}
			},
			e: function () {
				act(state.view === 'archived' ? 'inbox' : 'archive');
			},
			s: function () {
				var c =
					state.detail && state.detail.id === (current() || {}).id
						? state.detail
						: current();
				if (c) {
					act(c.starred ? 'unstar' : 'star', [c.id]);
				}
			},
			'#': function () {
				act(state.view === 'spam' ? 'not_spam' : 'spam');
			},
			'!': function () {
				act(state.view === 'spam' ? 'not_spam' : 'spam');
			},
			u: function () {
				act('unread');
			},
			p: function () {
				var btn = detail.querySelector('[data-cz-pdf]');
				if (btn) {
					btn.click();
				}
			},
			x: function () {
				var c = current();
				if (c) {
					state.selected[c.id] = !state.selected[c.id];
					renderList();
				}
			},
			r: function () {
				refresh();
			},
			'/': function () {
				searchInput.focus();
				searchInput.select();
			},
			'?': showHelp,
			'mod+k': palette,
			escape: function () {
				state.selected = {};
				renderList();
				return true;
			}
		});

		/* ------------------------------------------------------------- Boot */

		renderDetail(null);
		if (CZ.boot.canManage) {
			CZ.api('forms')
				.then(function (forms) {
					state.forms = forms || [];
					renderSide();
				})
				.catch(function () {});
		}
		load().then(function () {
			if (CZ.boot.entryId) {
				open(CZ.boot.entryId);
			}
		});
	};
})();
