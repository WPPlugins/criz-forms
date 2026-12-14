/**
 * Criz Forms: Switch from Contact Form 7.
 *
 * Scan → Import forms → Import entries → Preview → Switch → Check pages → Done (with undo).
 * "Contact Form 7" only ever names what's being switched from.
 */
(function () {
	'use strict';
	var CZ = window.CrizFormsAdmin;
	var h = CZ.h;

	var STEPS = [
		['scan', 'Scan'],
		['forms', 'Forms'],
		['entries', 'Entries'],
		['preview', 'Preview'],
		['switch', 'Switch'],
		['check', 'Check pages'],
		['done', 'Done']
	];

	function entriesWord(n) {
		return n + (n === 1 ? ' entry' : ' entries');
	}
	function list(names) {
		return names.length > 1
			? names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1]
			: names[0] || '';
	}
	function neededText(names) {
		var one = names.length === 1;
		return (
			'Contact Form 7 stays on because ' +
			list(names) +
			(one ? ' needs' : ' need') +
			' it (WordPress won’t turn it off while ' +
			(one ? 'that plugin is' : 'those plugins are') +
			' on). Your pages still switch. If you no longer use ' +
			(one ? 'that plugin' : 'them') +
			', turn ' +
			(one ? 'it' : 'them') +
			' off on the Plugins screen, then turn off Contact Form 7.'
		);
	}
	function previewUrl(url) {
		return url + (url.indexOf('?') === -1 ? '?' : '&') + 'crizforms_cf7_preview=1';
	}

	CZ.apps.switch = function (root) {
		var scan = null;
		var step = 'scan';
		var busy = false;
		var log = {}; // Per form: notes from importing, entry progress.
		var lastSwitch = null; // What switching emptied (shown on the check step).
		var page = h('div', { class: 'cz-page cz-switch' });
		CZ.append(root, [CZ.header('forms'), page]);

		function load(then) {
			return CZ.api('switch/scan')
				.then(function (s) {
					scan = s;
					if (then) {
						then();
					}
				})
				.catch(CZ.error);
		}

		function totals() {
			var by = {};
			var total = 0;
			scan.forms.forEach(function (f) {
				if (f.best) {
					by[f.best] = (by[f.best] || 0) + f.stores[f.best];
					total += f.stores[f.best];
				}
			});
			return {
				total: total,
				parts: Object.keys(by).map(function (s) {
					return scan.labels[s] + ' ' + by[s];
				})
			};
		}
		function pageCount() {
			var auto = scan.pages.auto.length;
			var hand = scan.pages.by_hand.length;
			return { auto: auto, hand: hand, all: auto + hand };
		}
		function imported() {
			return scan.forms.filter(function (f) {
				return f.imported;
			});
		}
		// What a store's import got through: entries imported, copies and spam skipped, rows that
		// couldn't be read (never more than the store held when it ran).
		function handled(p) {
			return p
				? Math.min(
						(p.done || 0) + (p.duplicates || 0) + (p.spam || 0) + (p.unreadable || 0),
						p.total || 0
					)
				: 0;
		}
		// What isn't in Criz Forms yet, store by store. A form's entries count as copied only when every
		// store holding them has finished importing at least as many as it holds now, and holds none
		// newer than the last one imported (entries deleted and new ones added keep the count the same),
		// with nothing unreadable and no upload left behind. Entries of deleted forms (scan.unmatched)
		// count the same way, against what their import recorded. Warnings the owner stopped
		// (scan.left_ok) are left out while their counts are the same.
		// Returns { lines: sentences, stores: labels of the plugins they're about, keys: warning =>
		// counts (for "Stop warning"), quiet: labels of the plugins with a stopped warning }.
		function entriesLeft() {
			var lines = [];
			var stores = {};
			var keys = {};
			var quiet = {};
			var ok = scan.left_ok || {};
			function n(count, one, many) {
				return count + ' ' + (count === 1 ? one : many);
			}
			function check(key, label, held, p, what) {
				var got = handled(p);
				var newer = p && p.newer ? p.newer : 0;
				var missing = Math.max(held - got, newer);
				var unread = p && p.unreadable ? p.unreadable : 0;
				var left = p && p.files_left ? p.files_left : 0;
				if (missing <= 0 && !unread && !left) {
					return;
				}
				var sig = [held, got, newer, unread, left].join(':');
				if (ok[key] === sig) {
					quiet[label] = true;
					return;
				}
				keys[key] = sig;
				stores[label] = true;
				if (missing > 0) {
					lines.push(
						label +
							' has ' +
							n(missing, 'entry', 'entries') +
							' ' +
							what +
							' that ' +
							(missing === 1 ? 'wasn’t' : 'weren’t') +
							' imported.'
					);
				}
				if (unread) {
					lines.push(
						n(unread, label + ' entry', label + ' entries') +
							' ' +
							what +
							' couldn’t be read, so ' +
							(unread === 1 ? 'it wasn’t' : 'they weren’t') +
							' imported.'
					);
				}
				if (left) {
					lines.push(
						n(left, 'uploaded file', 'uploaded files') +
							' ' +
							what +
							' couldn’t be copied: ' +
							(left === 1 ? 'it’s' : 'they’re') +
							' still in ' +
							label +
							'’s uploads, linked from each entry’s note.'
					);
				}
			}
			scan.forms.forEach(function (f) {
				var p = f.progress || {};
				Object.keys(f.stores || {}).forEach(function (s) {
					var held = typeof f.stores[s] === 'number' ? f.stores[s] : 0;
					if (held > 0 || p[s]) {
						check('f' + f.id + ':' + s, scan.labels[s], held, p[s], 'for ' + f.title);
					}
				});
			});
			scan.unmatched.forEach(function (ch) {
				var store = ch.store || 'flamingo';
				var src = ch.source || ch.term_id;
				check(
					'u:' + store + ':' + src,
					scan.labels[store],
					ch.count || 0,
					unmatchedProgress(ch),
					'from “' + ch.name + '”, a deleted form,'
				);
			});
			return {
				lines: lines,
				stores: Object.keys(stores),
				keys: keys,
				quiet: Object.keys(quiet)
			};
		}
		// What an import recorded for a deleted form's entries: brought into a form (its progress names
		// the slot), or imported with their own form before it was deleted (the scan matched it).
		function unmatchedProgress(ch) {
			var slot = (ch.store || 'flamingo') + ':' + (ch.source || ch.term_id);
			var p = ch.progress || null;
			scan.forms.forEach(function (f) {
				if (!p && f.progress && f.progress[slot]) {
					p = f.progress[slot];
				}
			});
			return p;
		}
		// Whether a deleted form's entries are all in already (nothing left to bring in).
		function unmatchedDone(ch) {
			var p = unmatchedProgress(ch);
			return !!p && handled(p) >= (ch.count || 0) && !p.newer;
		}

		function render() {
			CZ.clear(page);
			if (!scan) {
				page.appendChild(
					h(
						'div',
						{ class: 'cz-loading' },
						'Looking for Contact Form 7 forms, entries and pages…'
					)
				);
				return;
			}
			var at = STEPS.map(function (s) {
				return s[0];
			}).indexOf(step);
			page.appendChild(
				h(
					'ol',
					{ class: 'cz-switch__steps', 'aria-label': 'Steps' },
					STEPS.map(function (s, i) {
						return h(
							'li',
							{
								class:
									'cz-switch__step' +
									(i === at ? ' is-current' : '') +
									(i < at ? ' is-done' : ''),
								'aria-current': i === at ? 'step' : null
							},
							h(
								'span',
								{ class: 'cz-switch__num' },
								i < at ? CZ.icon('check', 11) : String(i + 1)
							),
							s[1]
						);
					})
				)
			);
			var card = h('section', { class: 'cz-switch__card' });
			page.appendChild(card);
			({
				scan: stepScan,
				forms: stepForms,
				entries: stepEntries,
				preview: stepPreview,
				switch: stepSwitch,
				check: stepCheck,
				done: stepDone
			})[step](card);
		}
		function go(next) {
			step = next;
			render();
			window.scrollTo(0, 0);
		}
		function foot(card, buttons) {
			card.appendChild(h('div', { class: 'cz-switch__foot' }, buttons));
		}
		function title(card, text, sub) {
			card.appendChild(h('h2', { class: 'cz-switch__title' }, text));
			if (sub) {
				card.appendChild(h('p', { class: 'cz-switch__lead' }, sub));
			}
		}

		/* ---------------------------------------------------------- 1. Scan */

		function stepScan(card) {
			var t = totals();
			var p = pageCount();
			title(card, 'Switch from Contact Form 7');
			if (!scan.forms.length) {
				card.appendChild(h('p', null, 'No Contact Form 7 forms were found on this site.'));
				return;
			}
			var sentence =
				'Here’s what we found: ' +
				CZ.plural(scan.forms.length, 'form') +
				', ' +
				entriesWord(t.total) +
				(t.parts.length ? ' (' + t.parts.join(', ') + ')' : '') +
				', and ' +
				CZ.plural(p.all, 'page') +
				'.';
			if (p.all) {
				sentence +=
					' ' +
					(p.auto === p.all
						? p.all === 1
							? 'It switches automatically.'
							: 'All of them switch automatically.'
						: p.auto +
							' switch' +
							(p.auto === 1 ? 'es' : '') +
							' automatically; ' +
							p.hand +
							' need' +
							(p.hand === 1 ? 's' : '') +
							' a quick edit.');
			}
			card.appendChild(h('p', { class: 'cz-switch__lead' }, sentence));
			if (!t.total) {
				card.appendChild(
					h(
						'p',
						{ class: 'cz-muted' },
						'Contact Form 7 keeps no entries itself, and no plugin that saves them (Flamingo, CFDB7 or Advanced CF7 DB) has any here, so only the forms come over.'
					)
				);
			}
			card.appendChild(
				h(
					'ul',
					{ class: 'cz-switch__facts' },
					h(
						'li',
						null,
						'Nothing in Contact Form 7, Flamingo, CFDB7 or Advanced CF7 DB is changed. Forms and entries are copied.'
					),
					h(
						'li',
						null,
						'When you switch, the Contact Form 7 shortcodes and blocks on your pages are swapped for Criz Forms ones, so no page needs editing. Switching back puts them back.'
					),
					h(
						'li',
						null,
						'Imported entries arrive as read, with their original dates. No emails are sent.'
					)
				)
			);
			if (scan.retention) {
				card.appendChild(
					h(
						'div',
						{ class: 'cz-banner cz-banner--warn' },
						h('strong', null, 'Retention: '),
						'Criz Forms is set to delete entries older than ' +
							scan.retention.days +
							' days. ' +
							entriesWord(scan.retention.count) +
							' you’re about to import are older, so they’d be deleted at the next cleanup. ',
						h('a', { href: CZ.boot.urls.settings + '#privacy' }, 'Change the setting'),
						' or continue.'
					)
				);
			}
			if (scan.kept && scan.kept.length) {
				card.appendChild(
					h(
						'div',
						{ class: 'cz-banner cz-banner--warn' },
						h(
							'p',
							null,
							'Switch back left these places showing the Criz form, because they changed after the switch (or are too large to change safely). Edit them if you want Contact Form 7’s shortcode there again:'
						),
						h(
							'ul',
							{ class: 'cz-switch__pages' },
							scan.kept.map(function (p) {
								return h(
									'li',
									null,
									h(
										'span',
										null,
										h('strong', null, p.title),
										(p.before || []).length
											? h(
													'code',
													{ class: 'cz-switch__code' },
													p.before.join(' ')
												)
											: null
									),
									p.edit ? h('a', { href: p.edit }, 'Edit') : null
								);
							})
						)
					)
				);
			}
			if (scan.takeover.on) {
				card.appendChild(
					h(
						'div',
						{ class: 'cz-banner' },
						'This site already switched. ',
						h(
							'a',
							{
								href: '#',
								onClick: function (e) {
									e.preventDefault();
									go('check');
								}
							},
							'Check your pages'
						),
						' or see what came over below.'
					)
				);
			}
			foot(card, [
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--primary',
						onClick: function () {
							go('forms');
						}
					},
					'Import forms'
				)
			]);
		}

		/* ---------------------------------------------------------- 2. Forms */

		function stepForms(card) {
			title(
				card,
				'Import forms',
				'Each form comes over with its fields, its notification (and Mail (2) as an autoresponder) and its sent message. Check what didn’t carry over.'
			);
			var rows = h('tbody');
			var table = h(
				'table',
				{ class: 'cz-table cz-switch__table' },
				h(
					'thead',
					null,
					h(
						'tr',
						null,
						['Form', 'Fields', 'Didn’t carry over', ''].map(function (x) {
							return h('th', { scope: 'col' }, x);
						})
					)
				),
				rows
			);
			card.appendChild(table);
			function draw() {
				CZ.clear(rows);
				scan.forms.forEach(function (f) {
					var l = log[f.id] || {};
					rows.appendChild(
						h(
							'tr',
							null,
							h('td', null, h('strong', null, f.title)),
							h('td', { class: 'cz-num' }, String(f.fields)),
							h(
								'td',
								null,
								l.notes
									? l.notes.length
										? h(
												'ul',
												{ class: 'cz-switch__notes' },
												l.notes.map(function (n) {
													return h('li', null, n);
												})
											)
										: h('span', { class: 'cz-muted' }, 'Nothing')
									: h(
											'span',
											{ class: 'cz-muted' },
											f.imported ? 'Imported earlier' : '—'
										)
							),
							h(
								'td',
								null,
								l.error
									? h('span', { class: 'cz-pill cz-pill--bad' }, l.error)
									: f.imported
										? h(
												'a',
												{
													href: CZ.boot.urls.forms + '&form=' + f.imported
												},
												'Open'
											)
										: l.busy
											? 'Copying…'
											: ''
							)
						)
					);
				});
			}
			draw();
			var go1 = h(
				'button',
				{ type: 'button', class: 'cz-btn cz-btn--primary', onClick: run },
				imported().length === scan.forms.length
					? 'Next: entries'
					: 'Import ' + CZ.plural(scan.forms.length - imported().length, 'form')
			);
			foot(card, [
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn',
						onClick: function () {
							go('scan');
						}
					},
					'Back'
				),
				h('span', { class: 'cz-spacer' }),
				go1
			]);
			function run() {
				if (busy) {
					return;
				}
				var queue = scan.forms.filter(function (f) {
					return !f.imported;
				});
				if (!queue.length) {
					return go('entries');
				}
				busy = true;
				go1.disabled = true;
				(function next() {
					var f = queue.shift();
					if (!f) {
						busy = false;
						go1.disabled = false;
						go1.textContent = 'Next: entries';
						return;
					}
					log[f.id] = { busy: true };
					draw();
					CZ.api('import/cf7/' + f.id, { method: 'POST' })
						.then(function (r) {
							f.imported = r.form_id;
							log[f.id] = { notes: r.notes || [] };
						})
						.catch(function (err) {
							log[f.id] = { error: (err && err.message) || 'Failed' };
						})
						.then(function () {
							draw();
							next();
						});
				})();
			}
		}

		/* ---------------------------------------------------------- 3. Entries */

		function stepEntries(card) {
			var withEntries = scan.forms.filter(function (f) {
				return (
					f.imported &&
					Object.keys(f.stores).some(function (s) {
						return f.stores[s];
					})
				);
			});
			title(
				card,
				'Import past entries',
				withEntries.length
					? 'Pick where each form’s entries come from. Every plugin that saved entries for a form is ticked: copies of the same submission are skipped, so a second one only brings what the first one lacked.'
					: ''
			);
			var choice = {};
			var unmatched = {};
			var orphans = scan.unmatched.filter(function (ch) {
				return !unmatchedDone(ch);
			});
			if (!withEntries.length) {
				card.appendChild(
					h(
						'p',
						{ class: 'cz-muted' },
						'No saved entries were found for these forms (Contact Form 7 keeps none itself).'
					)
				);
			}
			var rows = h('tbody');
			if (withEntries.length) {
				card.appendChild(
					h(
						'table',
						{ class: 'cz-table cz-switch__table' },
						h(
							'thead',
							null,
							h(
								'tr',
								null,
								['Form', 'From', 'Progress'].map(function (x) {
									return h('th', { scope: 'col' }, x);
								})
							)
						),
						rows
					)
				);
			}
			function progressText(f) {
				var l = log[f.id] || {};
				if (l.error) {
					return h('span', { class: 'cz-pill cz-pill--bad' }, l.error);
				}
				var p = f.progress || {};
				var done = 0,
					dupes = 0,
					spam = 0,
					files = 0,
					unread = 0,
					left = 0;
				Object.keys(p).forEach(function (k) {
					done += p[k].done || 0;
					dupes += p[k].duplicates || 0;
					spam += p[k].spam || 0;
					files += p[k].files || 0;
					unread += p[k].unreadable || 0;
					left += p[k].files_left || 0;
				});
				if (!done && !dupes && !l.busy) {
					return h('span', { class: 'cz-muted' }, '—');
				}
				var parts = ['Imported ' + done];
				if (dupes) {
					parts.push('duplicates skipped ' + dupes);
				}
				if (spam) {
					parts.push('marked spam in Flamingo, skipped ' + spam);
				}
				parts.push('files copied ' + files);
				if (left) {
					parts.push('files not copied ' + left);
				}
				if (unread) {
					parts.push('couldn’t read ' + unread);
				}
				return h('span', null, (l.busy ? l.busy + ' · ' : '') + parts.join(' · '));
			}
			function draw() {
				CZ.clear(rows);
				withEntries.forEach(function (f) {
					if (!choice[f.id]) {
						choice[f.id] = {};
						Object.keys(f.stores).forEach(function (s) {
							if (f.stores[s]) {
								choice[f.id][s] = true;
							}
						});
					}
					var stores = Object.keys(f.stores).filter(function (s) {
						return f.stores[s];
					});
					rows.appendChild(
						h(
							'tr',
							null,
							h('td', null, h('strong', null, f.title)),
							h(
								'td',
								null,
								h(
									'div',
									{ class: 'cz-switch__stores' },
									stores.map(function (s) {
										var done =
											f.progress && f.progress[s] && f.progress[s].done;
										return h(
											'label',
											{ class: 'cz-toggle' },
											h('input', {
												type: 'checkbox',
												class: 'cz-checkbox',
												checked: !!choice[f.id][s],
												disabled: busy,
												onChange: function (e) {
													choice[f.id][s] = e.target.checked;
												}
											}),
											h(
												'span',
												null,
												scan.labels[s] +
													' (' +
													f.stores[s] +
													')' +
													(done ? ' ✓' : '')
											)
										);
									})
								)
							),
							h('td', null, progressText(f))
						)
					);
				});
			}
			draw();

			if (orphans.length) {
				var targets = imported();
				card.appendChild(
					h('h3', { class: 'cz-switch__sub' }, 'Entries from deleted forms')
				);
				card.appendChild(
					h(
						'p',
						{ class: 'cz-muted' },
						'Their Contact Form 7 form no longer exists. Bring them into one of your imported forms (answers land in fields with the same names, and the rest are kept in a note on each entry), or skip them.'
					)
				);
				card.appendChild(
					h(
						'div',
						{ class: 'cz-switch__unmatched' },
						orphans.map(function (ch) {
							return h(
								'label',
								{ class: 'cz-switch__pick' },
								h(
									'span',
									null,
									h('strong', null, ch.name),
									' · ' + entriesWord(ch.count) + ' in ' + scan.labels[ch.store]
								),
								h(
									'select',
									{
										class: 'cz-input',
										disabled: busy,
										onChange: function (e) {
											unmatched[ch.store + ':' + ch.source] =
												parseInt(e.target.value, 10) || 0;
										}
									},
									h('option', { value: '0' }, 'Skip'),
									targets.map(function (f) {
										return h(
											'option',
											{ value: String(f.id) },
											'Into ' + f.title
										);
									})
								)
							);
						})
					)
				);
			}

			var next = h(
				'button',
				{ type: 'button', class: 'cz-btn cz-btn--primary', onClick: run },
				withEntries.length || orphans.length ? 'Import entries' : 'Next: preview'
			);
			var skip = h(
				'button',
				{
					type: 'button',
					class: 'cz-btn',
					onClick: function () {
						go('preview');
					}
				},
				'Skip'
			);
			foot(card, [
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn',
						onClick: function () {
							go('forms');
						}
					},
					'Back'
				),
				h('span', { class: 'cz-spacer' }),
				skip,
				next
			]);

			function pump(f, store, channel) {
				var body = { store: store };
				if (channel) {
					body.channel = channel;
				}
				return CZ.api('import/cf7/' + f.id + '/entries', {
					method: 'POST',
					body: body
				}).then(function (r) {
					var slot = store + (channel ? ':' + channel : '');
					f.progress = f.progress || {};
					f.progress[slot] = {
						done: r.done,
						duplicates: r.duplicates,
						spam: r.spam_skipped,
						files: r.files_copied,
						unreadable: r.unreadable || 0,
						files_left: r.files_left || 0,
						total: r.total
					};
					log[f.id] = {
						busy:
							scan.labels[store] +
							' ' +
							Math.min(
								r.done + r.duplicates + r.spam_skipped + (r.unreadable || 0),
								r.total
							) +
							' of ' +
							r.total
					};
					draw();
					return r.finished ? r : pump(f, store, channel);
				});
			}
			function run() {
				if (busy) {
					return;
				}
				if (next.textContent === 'Next: preview') {
					return go('preview');
				}
				busy = true;
				next.disabled = true;
				skip.disabled = true;
				draw();
				var jobs = [];
				withEntries.forEach(function (f) {
					var picked = Object.keys(choice[f.id]).filter(function (s) {
						return choice[f.id][s];
					});
					picked.sort(function (a, b) {
						return (b === f.best) - (a === f.best);
					}); // The biggest first.
					picked.forEach(function (s) {
						jobs.push([f, s, 0]);
					});
				});
				Object.keys(unmatched).forEach(function (slot) {
					var f = scan.forms.filter(function (x) {
						return x.id === unmatched[slot];
					})[0];
					if (f) {
						jobs.push([f, slot.split(':')[0], parseInt(slot.split(':')[1], 10)]);
					}
				});
				(function nextJob() {
					var j = jobs.shift();
					if (!j) {
						busy = false;
						withEntries.forEach(function (f) {
							if (log[f.id] && !log[f.id].error) {
								log[f.id] = {};
							}
						});
						draw();
						next.disabled = false;
						skip.hidden = true;
						next.textContent = 'Next: preview';
						return;
					}
					pump(j[0], j[1], j[2])
						.catch(function (err) {
							log[j[0].id] = { error: (err && err.message) || 'Failed' };
							draw();
						})
						.then(nextJob);
				})();
			}
		}

		/* ---------------------------------------------------------- 4. Preview */

		function choiceToggle(key, label, help) {
			return h(
				'label',
				{ class: 'cz-toggle cz-switch__choice' },
				h('input', {
					type: 'checkbox',
					class: 'cz-checkbox',
					checked: !!scan.takeover[key],
					onChange: function (e) {
						var body = {};
						body[key] = e.target.checked;
						CZ.api('switch/choices', { method: 'POST', body: body })
							.then(function (t) {
								scan.takeover = t;
								CZ.toast('Saved');
							})
							.catch(CZ.error);
					}
				}),
				h('span', null, label, h('span', { class: 'cz-ctl__help' }, help))
			);
		}

		function stepPreview(card) {
			title(
				card,
				'Preview your pages',
				'See each page with Criz Forms in place before anyone else does. Only you see the preview; visitors still see Contact Form 7 until you switch.'
			);
			var pages = scan.pages.auto.filter(function (p) {
				return p.view;
			});
			if (pages.length) {
				card.appendChild(
					h(
						'ul',
						{ class: 'cz-switch__pages' },
						pages.map(function (p) {
							return h(
								'li',
								null,
								h('span', null, p.title),
								h(
									'a',
									{ href: previewUrl(p.view), target: '_blank', rel: 'noopener' },
									'Preview'
								)
							);
						})
					)
				);
			} else {
				card.appendChild(
					h('p', { class: 'cz-muted' }, 'No published pages show a Contact Form 7 form.')
				);
			}
			card.appendChild(
				h(
					'div',
					{ class: 'cz-switch__choices' },
					choiceToggle(
						'styling',
						'Keep Contact Form 7’s CSS class names',
						'Adds “wpcf7” and “wpcf7-form”, so styling your theme gave Contact Form 7 forms applies to these too.'
					),
					choiceToggle(
						'events',
						'Fire Contact Form 7’s browser events',
						'Keeps Tag Manager or Analytics set up on events such as wpcf7mailsent counting leads. As in Contact Form 7, an entry saved to Spam fires wpcf7spam, never wpcf7mailsent. Criz Forms also sends its own conversion (crizforms_submit / generate_lead): if your tags listen to both, a lead counts twice, so keep one.'
					)
				)
			);
			foot(card, [
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn',
						onClick: function () {
							go('entries');
						}
					},
					'Back'
				),
				h('span', { class: 'cz-spacer' }),
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--primary',
						onClick: function () {
							go('switch');
						}
					},
					'Next: switch'
				)
			]);
		}

		/* ---------------------------------------------------------- 5. Switch */

		function stepSwitch(card) {
			var c = scan.cf7;
			var needed = c.needed_by || [];
			var canOff = c.active && c.plugin && !c.network && !needed.length;
			var turnOff = canOff;
			title(card, 'Switch', '');
			if (scan.takeover.on) {
				card.appendChild(
					h(
						'p',
						null,
						'This site has switched: Criz Forms shows your forms where Contact Form 7’s were.'
					)
				);
				foot(card, [
					h('span', { class: 'cz-spacer' }),
					h(
						'button',
						{
							type: 'button',
							class: 'cz-btn cz-btn--primary',
							onClick: function () {
								go('check');
							}
						},
						'Next: check pages'
					)
				]);
				return;
			}
			if (c.network) {
				card.appendChild(
					h(
						'div',
						{ class: 'cz-banner cz-banner--warn' },
						'Contact Form 7 is network-activated on this multisite, so it can’t be turned off from this site. Ask your network admin to turn it off here, then switch.'
					)
				);
			}
			if (canOff && !scan.canPlugins) {
				card.appendChild(
					h(
						'div',
						{ class: 'cz-banner cz-banner--warn' },
						'Turning plugins off needs an administrator.'
					)
				);
			}
			if (c.active && needed.length) {
				card.appendChild(h('div', { class: 'cz-banner' }, neededText(needed)));
			}
			var places = scan.pages.auto.length;
			card.appendChild(
				h(
					'p',
					null,
					'Switching swaps the Contact Form 7 shortcodes and blocks ' +
						(places
							? 'in ' + places + ' place' + (places === 1 ? '' : 's') + ' '
							: '') +
						'for Criz Forms ones. ' +
						(canOff
							? 'Contact Form 7 stays installed, so you can switch back here at any time: your pages get their old shortcodes back.'
							: 'You can switch back here at any time: your pages get their old shortcodes back.')
				)
			);
			if (canOff) {
				card.appendChild(
					h(
						'label',
						{ class: 'cz-toggle cz-switch__choice' },
						h('input', {
							type: 'checkbox',
							class: 'cz-checkbox',
							checked: true,
							onChange: function (e) {
								turnOff = e.target.checked;
								btn.textContent = turnOff
									? 'Turn off Contact Form 7 and switch my pages'
									: 'Switch my pages';
							}
						}),
						h(
							'span',
							null,
							'Turn off Contact Form 7 now',
							h(
								'span',
								{ class: 'cz-ctl__help' },
								'A page a CDN still has cached with the old form only sends while Contact Form 7 is on. If you can’t purge your CDN now, leave it on for a day and turn it off from the Plugins screen later.'
							)
						)
					)
				);
			}
			card.appendChild(
				h(
					'p',
					{ class: 'cz-muted' },
					'Page caches we know (WP Engine, WP Rocket, W3 Total Cache, LiteSpeed, WP Super Cache, SiteGround) are emptied for you. If you use a CDN such as Cloudflare, purge it too.'
				)
			);
			var btn = h(
				'button',
				{
					type: 'button',
					class: 'cz-btn cz-btn--primary',
					disabled: c.network || (canOff && !scan.canPlugins),
					onClick: function () {
						if (busy) {
							return;
						}
						busy = true;
						btn.disabled = true;
						btn.textContent = 'Switching…';
						CZ.api('switch/on', { method: 'POST', body: { deactivate: !!turnOff } })
							.then(function (r) {
								busy = false;
								lastSwitch = r;
								return load(function () {
									go('check');
								});
							})
							.catch(function (err) {
								busy = false;
								btn.disabled = false;
								btn.textContent = turnOff
									? 'Turn off Contact Form 7 and switch my pages'
									: 'Switch my pages';
								CZ.error(err);
							});
					}
				},
				turnOff ? 'Turn off Contact Form 7 and switch my pages' : 'Switch my pages'
			);
			foot(card, [
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn',
						onClick: function () {
							go('preview');
						}
					},
					'Back'
				),
				h('span', { class: 'cz-spacer' }),
				btn
			]);
		}

		/* ---------------------------------------------------------- 6. Check */

		function shortcodeFor(cf7) {
			var f = scan.forms.filter(function (x) {
				return x.id === cf7;
			})[0];
			return f && f.imported ? '[crizforms id="' + f.imported + '"]' : '';
		}

		function stepCheck(card) {
			title(card, 'Check your pages', '');
			if (lastSwitch && lastSwitch.purged) {
				card.appendChild(
					h(
						'p',
						{ class: 'cz-muted' },
						(lastSwitch.swapped
							? 'Swapped ' +
								CZ.plural(lastSwitch.swapped, 'form') +
								' on your pages. '
							: '') +
							(lastSwitch.purged.length
								? 'Emptied: ' + list(lastSwitch.purged) + '. Purge any CDN too.'
								: 'No page cache plugin found to empty. If your host or a CDN caches pages, purge it.')
					)
				);
			}
			if (lastSwitch && lastSwitch.needed_by && lastSwitch.needed_by.length) {
				card.appendChild(
					h('div', { class: 'cz-banner' }, neededText(lastSwitch.needed_by))
				);
			}
			var lead = h('p', { class: 'cz-switch__lead' }, 'Checking…');
			card.appendChild(lead);
			var out = h('ul', { class: 'cz-switch__pages' });
			card.appendChild(out);
			var pages = scan.pages.auto.filter(function (p) {
				return p.view;
			});
			var good = 0;
			var bad = [];
			Promise.all(
				pages.map(function (p) {
					var url =
						p.view +
						(p.view.indexOf('?') === -1 ? '?' : '&') +
						'crizforms_check=' +
						Date.now();
					return fetch(url, { credentials: 'same-origin', cache: 'no-store' })
						.then(function (r) {
							return r.text();
						})
						.then(function (html) {
							if (html.indexOf('crizforms-cf7') !== -1) {
								good++;
							} else {
								bad.push([
									p,
									html.indexOf('_wpcf7_version') !== -1
										? 'Still shows Contact Form 7. The page is probably cached: purge your cache or CDN, then check again.'
										: 'No Criz form found on this page.'
								]);
							}
						})
						.catch(function () {
							bad.push([p, 'Couldn’t load the page.']);
						});
				})
			).then(function () {
				lead.textContent = pages.length
					? good +
						' of ' +
						pages.length +
						' page' +
						(pages.length === 1 ? '' : 's') +
						' show your Criz form.'
					: 'No published pages to check.';
				bad.forEach(function (b) {
					out.appendChild(
						h(
							'li',
							{ class: 'is-bad' },
							h('span', null, h('strong', null, b[0].title), ' · ' + b[1]),
							h(
								'span',
								null,
								h(
									'a',
									{ href: b[0].view, target: '_blank', rel: 'noopener' },
									'Open'
								),
								' ',
								h('a', { href: b[0].edit }, 'Edit')
							)
						)
					);
				});
			});
			if (scan.pages.by_hand.length) {
				card.appendChild(h('h3', { class: 'cz-switch__sub' }, 'Fix by hand'));
				card.appendChild(
					h(
						'p',
						{ class: 'cz-muted' },
						'These don’t switch by themselves. Paste the Criz Forms shortcode in place of the old form.'
					)
				);
				if (
					scan.pages.by_hand.some(function (p) {
						return p.swap;
					})
				) {
					var again = h(
						'button',
						{
							type: 'button',
							class: 'cz-btn cz-btn--xs',
							onClick: function () {
								again.disabled = true;
								CZ.api('switch/on', { method: 'POST', body: { deactivate: false } })
									.then(function (r) {
										lastSwitch = r;
										return load(function () {
											go('check');
										});
									})
									.catch(function (err) {
										again.disabled = false;
										CZ.error(err);
									});
							}
						},
						'Swap again'
					);
					card.appendChild(
						h(
							'p',
							null,
							'Some pages show Contact Form 7 again, and their forms are imported. ',
							again
						)
					);
				}
				var shortcodes = imported().map(function (f) {
					return f.title + ': [crizforms id="' + f.imported + '"]';
				});
				card.appendChild(
					h(
						'ul',
						{ class: 'cz-switch__pages' },
						scan.pages.by_hand.map(function (p) {
							var codes = (p.forms || [])
								.map(function (r) {
									return shortcodeFor(r.cf7_id);
								})
								.filter(Boolean);
							return h(
								'li',
								null,
								h(
									'span',
									null,
									h('strong', null, p.title),
									' · ' + p.why,
									h(
										'code',
										{ class: 'cz-switch__code' },
										codes.length ? codes.join(' ') : shortcodes.join(' · ')
									)
								),
								p.edit ? h('a', { href: p.edit }, 'Edit') : null
							);
						})
					)
				);
			}
			foot(card, [
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn',
						onClick: function () {
							go('check');
						}
					},
					'Check again'
				),
				h('span', { class: 'cz-spacer' }),
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--primary',
						onClick: function () {
							go('done');
						}
					},
					'Done'
				)
			]);
		}

		/* ---------------------------------------------------------- 7. Done */

		function stepDone(card) {
			var forms = imported();
			var entries = 0;
			forms.forEach(function (f) {
				Object.keys(f.progress || {}).forEach(function (k) {
					entries += f.progress[k].done || 0;
				});
			});
			title(
				card,
				'Your ' +
					CZ.plural(forms.length, 'form') +
					(entries
						? ' and ' + entries + ' past ' + (entries === 1 ? 'entry' : 'entries')
						: '') +
					(forms.length === 1 && !entries ? ' is' : ' are') +
					' in Criz Forms.'
			);
			var stores = [];
			Object.keys(scan.stores).forEach(function (s) {
				if (scan.stores[s]) {
					stores.push(scan.labels[s]);
				}
			});
			var needed = (scan.cf7 && scan.cf7.needed_by) || [];
			var left = entriesLeft();
			if (left.lines.length) {
				var shown = left.lines.slice(0, 6);
				var more = left.lines.length - shown.length;
				var oneStore = left.stores.length === 1;
				// Nothing is said about what those plugins do to their data when deleted: it varies by
				// plugin and version, and if it's wrong the owner loses leads.
				card.appendChild(
					h(
						'div',
						{ class: 'cz-banner cz-banner--warn' },
						h('strong', null, 'Some past entries aren’t in Criz Forms yet:'),
						h(
							'ul',
							{ class: 'cz-switch__left' },
							shown
								.map(function (l) {
									return h('li', null, l);
								})
								.concat(more ? [h('li', null, 'And ' + more + ' more.')] : [])
						),
						h(
							'span',
							null,
							'Import them before you rely on Criz Forms alone. Keep ' +
								list(left.stores) +
								' until you have: deleting ' +
								(oneStore ? 'it' : 'them') +
								' may delete the entries ' +
								(oneStore ? 'it' : 'they') +
								' saved. '
						),
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--xs',
								onClick: function () {
									go('entries');
								}
							},
							'Import entries'
						),
						' ',
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--xs cz-switch__quiet',
								onClick: function (e) {
									if (
										!window.confirm(
											'Stop warning about these entries? Only do this if you know they’re already in Criz Forms, or you don’t need them. The warning comes back if more arrive.'
										)
									) {
										return;
									}
									var b = e.target;
									b.disabled = true;
									CZ.api('switch/entries-ok', {
										method: 'POST',
										body: { keys: left.keys }
									})
										.then(function (r) {
											scan.left_ok = (r && r.left_ok) || {};
											render();
										})
										.catch(function (err) {
											b.disabled = false;
											CZ.error(err);
										});
								}
							},
							'Stop warning about these'
						)
					)
				);
			} else {
				var quiet = left.quiet;
				var remove = stores.filter(function (s) {
					return quiet.indexOf(s) === -1;
				});
				if (!needed.length) {
					remove.unshift('Contact Form 7');
				}
				var oneQuiet = quiet.length === 1;
				card.appendChild(
					h(
						'p',
						null,
						remove.length
							? [
									'When you’re happy, delete ' + list(remove) + ' from the ',
									h('a', { href: CZ.boot.urls.plugins }, 'Plugins screen'),
									'.' +
										(stores.length && !quiet.length
											? ' Your entries are already copied.'
											: '')
								]
							: null,
						quiet.length
							? (remove.length ? ' ' : '') +
									'You stopped the warning about some past entries in ' +
									list(quiet) +
									'. Keep ' +
									(oneQuiet ? 'it' : 'them') +
									' unless you’re sure you don’t need them: deleting ' +
									(oneQuiet ? 'it' : 'them') +
									' may delete the entries ' +
									(oneQuiet ? 'it' : 'they') +
									' saved.'
							: null,
						needed.length
							? (remove.length || quiet.length ? ' ' : '') +
									'Keep Contact Form 7 while ' +
									list(needed) +
									(needed.length === 1 ? ' needs' : ' need') +
									' it.'
							: null
					)
				);
			}
			card.appendChild(h('h3', { class: 'cz-switch__sub' }, 'Undo'));
			var undo = h('ul', { class: 'cz-switch__pages' });
			card.appendChild(undo);
			if (scan.takeover.on && scan.cf7.no_back) {
				// Contact Form 7 (or its forms) deleted: no Switch back, and why (from the server).
				undo.appendChild(
					h('li', { class: 'cz-switch__nocf7' }, h('span', null, scan.cf7.no_back))
				);
			} else if (scan.takeover.on) {
				undo.appendChild(
					h(
						'li',
						null,
						h(
							'span',
							null,
							'Switch back: your pages get their Contact Form 7 shortcodes and blocks back, and Contact Form 7 is turned back on.'
						),
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--xs',
								onClick: function (e) {
									var b = e.target;
									b.disabled = true;
									CZ.api('switch/off', {
										method: 'POST',
										body: { reactivate: true }
									})
										.then(function (r) {
											CZ.toast(
												'Switched back.' +
													(r && r.cf7_on
														? ' Contact Form 7 is on again.'
														: '') +
													(r && r.kept
														? ' ' +
															CZ.plural(r.kept, 'place') +
															' changed since the switch kept the Criz form.'
														: '')
											);
											return load(function () {
												go('scan');
											});
										})
										.catch(function (err) {
											b.disabled = false;
											CZ.error(err);
										});
								}
							},
							'Switch back'
						)
					)
				);
			}
			forms.forEach(function (f) {
				var has = Object.keys(f.progress || {}).some(function (k) {
					return f.progress[k].done;
				});
				undo.appendChild(
					h(
						'li',
						null,
						h(
							'span',
							null,
							h('strong', null, f.title),
							' · ',
							h(
								'a',
								{ href: CZ.boot.urls.forms + '&form=' + f.imported },
								'Open the form'
							),
							' (delete it from Forms if you don’t want it)'
						),
						has
							? h(
									'button',
									{
										type: 'button',
										class: 'cz-btn cz-btn--xs',
										onClick: function (e) {
											var b = e.target;
											if (
												!window.confirm(
													'Remove the entries imported into “' +
														f.title +
														'”? Entries it received directly stay.'
												)
											) {
												return;
											}
											b.disabled = true;
											(function more() {
												return CZ.api('switch/remove/' + f.id, {
													method: 'POST'
												}).then(function (r) {
													return r.finished ? r : more();
												});
											})()
												.then(function () {
													CZ.toast('Imported entries removed.');
													return load(render);
												})
												.catch(function (err) {
													b.disabled = false;
													CZ.error(err);
												});
										}
									},
									'Remove imported entries'
								)
							: null
					)
				);
			});
		}

		render();
		load(function () {
			step = scan.takeover.on
				? location.hash === '#switch-back'
					? 'done'
					: 'check'
				: 'scan';
			render();
		});
	};
})();
