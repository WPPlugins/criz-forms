/**
 * Criz Forms Forms list + compact form editor.
 *
 * Editor layout: field palette · compact canvas · side panel (Field / Form / Notifications / Confirmations).
 * ⌘S save · ⌘K jump · j/k select field · ⌥↑/⌥↓ move field · Delete remove field
 */
(function () {
	'use strict';
	var CZ = window.CrizFormsAdmin;
	var h = CZ.h;

	var BASE_TYPES = {
		text: ['Text', 'text'],
		email: ['Email', 'mail'],
		tel: ['Phone', 'phone'],
		address: ['Address', 'pin'],
		url: ['Website', 'link'],
		number: ['Number', 'hash'],
		textarea: ['Paragraph', 'paragraph'],
		select: ['Dropdown', 'select'],
		radio: ['Radio buttons', 'radio'],
		checkbox: ['Checkboxes', 'checkbox'],
		consent: ['Consent', 'consent'],
		date: ['Date', 'calendar'],
		file: ['File upload', 'file'],
		hidden: ['Hidden', 'eye'],
		html: ['HTML block', 'code']
	};
	var CHOICE = ['select', 'radio', 'checkbox'];
	var OPERATORS = [
		['is', 'is'],
		['is_not', 'is not'],
		['contains', 'contains'],
		['not_contains', 'does not contain'],
		['starts_with', 'starts with'],
		['ends_with', 'ends with'],
		['gt', 'greater than'],
		['lt', 'less than'],
		['empty', 'is empty'],
		['not_empty', 'is not empty']
	];
	var STD_TAGS = [
		'form_title',
		'entry_id',
		'entry_url',
		'site_name',
		'admin_email',
		'date',
		'source',
		'medium',
		'campaign',
		'channel',
		'landing_page',
		'referrer',
		'conversion_page',
		'all_fields',
		'attribution'
	];

	function slug(s) {
		return (
			String(s || '')
				.toLowerCase()
				.replace(/[^a-z0-9]+/g, '_')
				.replace(/^_+|_+$/g, '')
				.slice(0, 40) || 'field'
		);
	}

	CZ.apps.editor = function (root, page) {
		if (page === 'forms' || !CZ.boot.formId) {
			formsList(root);
		} else {
			editor(root, CZ.boot.formId);
		}
	};

	/* ===================================================================
	 * Forms list
	 * ================================================================= */

	function formsList(root) {
		var body = h('div', { class: 'cz-page' });
		var menu = null;
		var create = function (template) {
			CZ.api('forms', {
				method: 'POST',
				body: {
					title: template === 'blank' ? 'Untitled form' : 'Contact us',
					template: template
				}
			})
				.then(function (f) {
					window.location.href = CZ.boot.urls.forms + '&form=' + f.id;
				})
				.catch(CZ.error);
		};
		var newBtn = h(
			'button',
			{
				type: 'button',
				class: 'cz-btn cz-btn--primary',
				'aria-haspopup': 'true',
				onClick: function (e) {
					e.stopPropagation();
					if (menu) {
						menu.remove();
						menu = null;
						return;
					}
					menu = h(
						'div',
						{ class: 'cz-menu', role: 'menu' },
						h(
							'button',
							{
								type: 'button',
								role: 'menuitem',
								class: 'cz-menu__item',
								onClick: function () {
									create('contact');
								}
							},
							h('strong', null, 'Contact form'),
							h('span', null, 'Name, email, phone, topic, message, consent')
						),
						h(
							'button',
							{
								type: 'button',
								role: 'menuitem',
								class: 'cz-menu__item',
								onClick: function () {
									create('blank');
								}
							},
							h('strong', null, 'Blank form'),
							h('span', null, 'Start with just an email field')
						)
					);
					newBtn.parentNode.appendChild(menu);
					document.addEventListener('click', function close() {
						if (menu) {
							menu.remove();
							menu = null;
						}
						document.removeEventListener('click', close);
					});
				}
			},
			CZ.icon('plus', 14),
			'New form'
		);

		var importable = [];
		var importBtn = h(
			'button',
			{
				type: 'button',
				class: 'cz-btn',
				hidden: true,
				onClick: function () {
					openImport(importBtn);
				}
			},
			CZ.icon('down', 14),
			'Import'
		);
		var invite = h('div', { class: 'cz-import-invite', hidden: true });

		CZ.append(root, [
			CZ.header('forms', h('div', { class: 'cz-rel cz-row-gap' }, importBtn, newBtn)),
			invite,
			body
		]);

		function sourcesText(list) {
			var names = [];
			list.forEach(function (f) {
				if (names.indexOf(f.sourceLabel) === -1) {
					names.push(f.sourceLabel);
				}
			});
			return names.length > 1
				? names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1]
				: names[0];
		}

		function showInvite() {
			if (CZ.boot.cf7Invite) {
				CZ.clear(invite);
				invite.hidden = false;
				importBtn.hidden = !importable.length;
				CZ.append(invite, [
					h(
						'span',
						null,
						h('strong', null, 'Contact Form 7 found.'),
						' Switch in a few minutes and keep your past entries.'
					),
					h('span', { class: 'cz-spacer' }),
					h(
						'a',
						{ class: 'cz-btn cz-btn--primary cz-btn--xs', href: CZ.boot.urls.switch },
						'Start'
					),
					h(
						'button',
						{
							type: 'button',
							class: 'cz-btn cz-btn--xs',
							onClick: function () {
								CZ.boot.cf7Invite = false;
								CZ.api('switch/dismiss', { method: 'POST' }).catch(function () {});
								showInvite();
							}
						},
						'Not now'
					)
				]);
				return;
			}
			var waiting = importable.filter(function (f) {
				return !f.imported && f.source !== 'cf7';
			});
			var dismissed = false;
			try {
				dismissed =
					window.localStorage.getItem('crizforms_import_invite') ===
					String(waiting.length);
			} catch (e) {}
			importBtn.hidden = !importable.length;
			CZ.clear(invite);
			invite.hidden = !waiting.length || dismissed;
			if (invite.hidden) {
				return;
			}
			CZ.append(invite, [
				h(
					'span',
					null,
					h(
						'strong',
						null,
						CZ.plural(waiting.length, 'form') + ' from ' + sourcesText(waiting)
					),
					' can be copied into Criz Forms. The originals stay as they are.'
				),
				h('span', { class: 'cz-spacer' }),
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--primary cz-btn--xs',
						onClick: function () {
							openImport(importBtn);
						}
					},
					'Import forms'
				),
				h(
					'button',
					{
						type: 'button',
						class: 'cz-icon-btn',
						'aria-label': 'Dismiss',
						onClick: function () {
							try {
								window.localStorage.setItem(
									'crizforms_import_invite',
									String(waiting.length)
								);
							} catch (e) {}
							invite.hidden = true;
						}
					},
					CZ.icon('x', 12)
				)
			]);
		}

		function loadImportable() {
			return CZ.api('import')
				.then(function (list) {
					importable = Array.isArray(list) ? list : [];
					showInvite();
				})
				.catch(function () {});
		}

		function openImport(opener) {
			var picked = {};
			var withEntries = true;
			var busy = false;
			importable.forEach(function (f) {
				picked[f.source + ':' + f.id] = !f.imported && f.source !== 'cf7';
			});
			var list = h('div', { class: 'cz-import__list' });
			var foot = h('span', { class: 'cz-muted' });
			var go = h(
				'button',
				{ type: 'button', class: 'cz-btn cz-btn--primary', onClick: run },
				'Import'
			);
			var closeBtn = h(
				'button',
				{ type: 'button', class: 'cz-btn', onClick: close },
				'Cancel'
			);
			var hasEntries = importable.some(function (f) {
				return f.entries && f.source !== 'cf7';
			});
			var entriesToggle = hasEntries
				? h(
						'label',
						{ class: 'cz-toggle cz-import__entries' },
						h('input', {
							type: 'checkbox',
							class: 'cz-checkbox',
							checked: true,
							onChange: function (e) {
								withEntries = e.target.checked;
								count();
							}
						}),
						h(
							'span',
							null,
							'Also copy their entries',
							h(
								'span',
								{ class: 'cz-ctl__help' },
								'They arrive as read, with their original dates. No emails are sent and no integrations run.'
							)
						)
					)
				: null;

			function key(f) {
				return f.source + ':' + f.id;
			}
			function count() {
				var forms = importable.filter(function (f) {
					return picked[key(f)];
				});
				var entries = 0;
				forms.forEach(function (f) {
					entries +=
						withEntries && f.entries ? Math.max(0, f.entries - f.entries_done) : 0;
				});
				foot.textContent = forms.length
					? CZ.plural(forms.length, 'form') +
						(entries
							? ', ' + CZ.plural(entries, 'entry').replace(/entrys$/, 'entries')
							: '')
					: 'Nothing selected';
				go.disabled = busy || !forms.length;
			}
			function status(f, text, cls) {
				var el = list.querySelector('[data-key="' + key(f) + '"] .cz-import__status');
				if (el) {
					CZ.clear(el);
					el.className = 'cz-import__status' + (cls ? ' ' + cls : '');
					if (typeof text === 'string') {
						el.textContent = text;
					} else {
						el.appendChild(text);
					}
				}
			}
			function draw() {
				CZ.clear(list);
				var groups = {};
				importable.forEach(function (f) {
					(groups[f.sourceLabel] = groups[f.sourceLabel] || []).push(f);
				});
				Object.keys(groups).forEach(function (label) {
					list.appendChild(h('div', { class: 'cz-import__group' }, label));
					if (label === 'Contact Form 7' && CZ.boot.urls.switch) {
						// Contact Form 7 forms come over with their entries and pages through the switch.
						list.appendChild(
							h(
								'div',
								{ class: 'cz-import__row' },
								h('span'),
								h(
									'span',
									{ class: 'cz-import__name' },
									h('strong', null, CZ.plural(groups[label].length, 'form')),
									h(
										'span',
										{ class: 'cz-muted' },
										'Bring them over with their past entries, and keep your pages working.'
									)
								),
								h(
									'a',
									{ class: 'cz-btn cz-btn--xs', href: CZ.boot.urls.switch },
									'Switch from Contact Form 7'
								)
							)
						);
						return;
					}
					groups[label].forEach(function (f) {
						var meta = [CZ.plural(f.fields, 'field')];
						if (f.entries === null) {
							meta.push('no entries kept');
						} else {
							meta.push(CZ.plural(f.entries, 'entry').replace(/entrys$/, 'entries'));
						}
						list.appendChild(
							h(
								'label',
								{ class: 'cz-import__row', 'data-key': key(f) },
								h('input', {
									type: 'checkbox',
									class: 'cz-checkbox',
									checked: !!picked[key(f)],
									onChange: function (e) {
										picked[key(f)] = e.target.checked;
										count();
									}
								}),
								h(
									'span',
									{ class: 'cz-import__name' },
									h('strong', null, f.title),
									h('span', { class: 'cz-muted' }, meta.join(' · '))
								),
								h(
									'span',
									{ class: 'cz-import__status' },
									f.imported
										? h(
												'a',
												{
													href: CZ.boot.urls.forms + '&form=' + f.imported
												},
												'Imported'
											)
										: ''
								)
							)
						);
					});
				});
			}

			function entries(f, formId) {
				return CZ.api('import/' + f.source + '/' + f.id + '/entries', {
					method: 'POST'
				}).then(function (r) {
					f.entries_done = r.done;
					status(f, 'Entries ' + Math.min(r.done, r.total) + ' of ' + r.total + '…');
					return r.finished ? r : entries(f, formId);
				});
			}

			function run() {
				var queue = importable.filter(function (f) {
					return picked[key(f)];
				});
				var notes = [];
				var created = 0;
				busy = true;
				go.disabled = true;
				list.querySelectorAll('input').forEach(function (i) {
					i.disabled = true;
				});
				if (entriesToggle) {
					entriesToggle.querySelector('input').disabled = true;
				}
				function next() {
					var f = queue.shift();
					if (!f) {
						return done();
					}
					status(f, 'Copying…');
					return CZ.api('import/' + f.source + '/' + f.id, { method: 'POST' })
						.then(function (r) {
							if (!f.imported) {
								created++;
							}
							f.imported = r.form_id;
							(r.notes || []).forEach(function (n) {
								notes.push(f.title + ': ' + n);
							});
							if (withEntries && r.entries && r.entries_done < r.entries) {
								return entries(f, r.form_id);
							}
						})
						.then(function () {
							status(
								f,
								h(
									'a',
									{ href: CZ.boot.urls.forms + '&form=' + f.imported },
									'Done · open'
								),
								'is-ok'
							);
						})
						.catch(function (err) {
							status(f, (err && err.message) || 'Failed', 'is-err');
						})
						.then(next);
				}
				function done() {
					busy = false;
					go.hidden = true;
					closeBtn.textContent = 'Close';
					foot.textContent = created
						? CZ.plural(created, 'form') +
							' imported. Check each one’s notification and confirmation, then swap the shortcode on your pages.'
						: 'Finished.';
					if (notes.length) {
						list.appendChild(
							h(
								'div',
								{ class: 'cz-import__notes' },
								h('strong', null, 'Not carried over'),
								h(
									'ul',
									null,
									notes.map(function (n) {
										return h('li', null, n);
									})
								)
							)
						);
					}
					load();
					showInvite();
				}
				next();
			}
			function close() {
				if (busy) {
					return;
				}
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

			var box = h(
				'div',
				{
					class: 'cz-export cz-import',
					role: 'dialog',
					'aria-modal': 'true',
					'aria-labelledby': 'cz-import-title'
				},
				h(
					'div',
					{ class: 'cz-export__head' },
					h('h2', { id: 'cz-import-title', class: 'cz-export__title' }, 'Import forms'),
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
					h(
						'p',
						{ class: 'cz-muted cz-import__intro' },
						'Fields, the first notification and the confirmation message are copied. Nothing in the other plugin is changed, so its forms keep working until you swap the shortcodes.'
					),
					list,
					entriesToggle
				),
				h(
					'div',
					{ class: 'cz-export__foot' },
					foot,
					h('span', { class: 'cz-spacer' }),
					closeBtn,
					go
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
			draw();
			count();
			document.body.appendChild(overlay);
			document.addEventListener('keydown', onKey, true);
			go.focus();
		}

		function render(forms) {
			CZ.clear(body);
			if (!forms.length) {
				body.appendChild(
					h(
						'div',
						{ class: 'cz-empty' },
						h('div', { class: 'cz-empty__title' }, 'No forms yet'),
						h(
							'div',
							{ class: 'cz-empty__text' },
							importable.length
								? 'Create one with “New form”, or bring yours over with “Import”.'
								: 'Create one with “New form”.'
						)
					)
				);
				return;
			}
			body.appendChild(
				h(
					'table',
					{ class: 'cz-table' },
					h(
						'thead',
						null,
						h(
							'tr',
							null,
							['Form', 'Shortcode', 'Entries', 'Unread', 'Updated', ''].map(
								function (t) {
									return h('th', { scope: 'col' }, t);
								}
							)
						)
					),
					h(
						'tbody',
						null,
						forms.map(function (f) {
							var edit = CZ.boot.urls.forms + '&form=' + f.id;
							return h(
								'tr',
								null,
								h(
									'td',
									null,
									h(
										'a',
										{ class: 'cz-strong', href: edit },
										f.title || '(untitled)'
									),
									f.status !== 'publish'
										? h('span', { class: 'cz-pill' }, f.status)
										: null,
									f.availability && f.availability !== 'open'
										? h(
												'span',
												{
													class:
														'cz-pill' +
														(f.availability === 'not_yet'
															? ''
															: ' cz-pill--warn'),
													title:
														f.availability === 'not_yet'
															? 'Has an opening time in the future'
															: 'Not taking entries'
												},
												{
													not_yet: 'Scheduled',
													closed: 'Closed',
													full: 'Full'
												}[f.availability]
											)
										: null,
									f.quiet
										? h(
												'span',
												{
													class: 'cz-pill cz-pill--warn',
													title: 'No leads for much longer than usual. Open its page and send a test entry.'
												},
												CZ.icon('clock', 11),
												'Quiet ' + CZ.plural(f.quiet, 'day')
											)
										: null
								),
								h(
									'td',
									null,
									h(
										'button',
										{
											type: 'button',
											class: 'cz-code',
											title: 'Copy shortcode',
											onClick: function () {
												CZ.copy(f.shortcode);
											}
										},
										f.shortcode,
										CZ.icon('copy', 12)
									)
								),
								h(
									'td',
									{ class: 'cz-num' },
									h(
										'a',
										{ href: CZ.boot.urls.inbox + '&form=' + f.id },
										String(f.entries)
									)
								),
								h(
									'td',
									{ class: 'cz-num' },
									f.unread
										? h('span', { class: 'cz-count' }, String(f.unread))
										: '—'
								),
								h('td', { class: 'cz-muted' }, CZ.timeAgo(f.updated)),
								h(
									'td',
									{ class: 'cz-row-actions' },
									h(
										'a',
										{ class: 'cz-btn cz-btn--ghost cz-btn--xs', href: edit },
										'Edit'
									),
									h(
										'button',
										{
											type: 'button',
											class: 'cz-btn cz-btn--ghost cz-btn--xs',
											onClick: function () {
												CZ.api('forms/' + f.id + '/duplicate', {
													method: 'POST'
												})
													.then(load)
													.catch(CZ.error);
											}
										},
										'Duplicate'
									),
									h(
										'button',
										{
											type: 'button',
											class: 'cz-btn cz-btn--ghost cz-btn--xs cz-danger',
											onClick: function () {
												if (
													window.confirm(
														'Move “' +
															f.title +
															'” to the trash? Its entries are kept.'
													)
												) {
													CZ.api('forms/' + f.id, { method: 'DELETE' })
														.then(load)
														.catch(CZ.error);
												}
											}
										},
										'Delete'
									)
								)
							);
						})
					)
				)
			);
		}

		function load() {
			return CZ.api('forms').then(render).catch(CZ.error);
		}
		loadImportable().then(load);
	}

	/* ===================================================================
	 * Editor
	 * ================================================================= */

	/**
	 * Field types: the built-ins plus any an add-on registers with the `editor.fieldTypes` filter.
	 * An entry is [ label, icon, def ]. def (optional, add-on types only):
	 *   layout:     true when the type holds no answer (like an HTML block)
	 *   defaults:   object merged into a new field
	 *   row(f):     text shown in the canvas row (defaults to the label)
	 *   rowClass:   extra class on the canvas row
	 *   panel(body, f, api): draws the type's options in the Field tab
	 *   conditions: false hides conditional logic for the type
	 */
	function editorTypes() {
		var out = CZ.hooks.applyFilters('editor.fieldTypes', Object.assign({}, BASE_TYPES));
		var types = {};
		Object.keys(BASE_TYPES).forEach(function (k) {
			types[k] = BASE_TYPES[k];
		});
		Object.keys(out && typeof out === 'object' ? out : {}).forEach(function (k) {
			if (
				!BASE_TYPES[k] &&
				Array.isArray(out[k]) &&
				out[k][0] &&
				(CZ.boot.fieldTypes || []).indexOf(k) !== -1
			) {
				types[k] = out[k];
			}
		});
		return types;
	}

	function editor(root, formId) {
		var state = {
			form: null,
			sel: -1,
			tab: 'field',
			dirty: false,
			pages: null,
			lastInput: null
		};
		var TYPES = editorTypes();
		var def = function (type) {
			return (TYPES[type] && TYPES[type][2]) || {};
		};
		var isLayout = function (f) {
			return f.type === 'html' || !!def(f.type).layout;
		};
		var typeLabel = function (type) {
			return TYPES[type] ? TYPES[type][0] : type;
		};

		var saveBtn = h(
			'button',
			{ type: 'button', class: 'cz-btn cz-btn--primary', onClick: save, title: 'Save (⌘S)' },
			'Save'
		);
		var savedLabel = h('span', { class: 'cz-saved' }, '');
		var codeChip = h('button', { type: 'button', class: 'cz-code', title: 'Copy shortcode' });
		var palCol = h('aside', { class: 'cz-ed-palette', 'aria-label': 'Add field' });
		var canvas = h('section', { class: 'cz-ed-canvas', 'aria-label': 'Form fields' });
		var panel = h('aside', { class: 'cz-ed-panel', 'aria-label': 'Settings' });

		CZ.append(root, [
			CZ.header('forms', [
				savedLabel,
				codeChip,
				h('a', { class: 'cz-btn cz-btn--ghost', href: CZ.boot.urls.forms }, 'All forms'),
				saveBtn
			]),
			h('div', { class: 'cz-editor' }, palCol, canvas, panel)
		]);

		/* ----------------------------------------------------------- Model */

		function cfg() {
			return state.form.config;
		}

		function fields() {
			return cfg().fields;
		}

		function selected() {
			return fields()[state.sel] || null;
		}

		function touch() {
			state.dirty = true;
			savedLabel.textContent = 'Unsaved changes';
			savedLabel.className = 'cz-saved is-dirty';
		}

		function uniqueName(base, except) {
			var name = slug(base);
			var taken = {};
			fields().forEach(function (f) {
				if (f !== except) {
					taken[f.name] = true;
				}
			});
			var n = 2;
			var out = name;
			while (taken[out]) {
				out = name + '_' + n++;
			}
			return out;
		}

		/** When a field is renamed, update conditions and merge tags that point at it. */
		function renameRefs(from, to) {
			if (!from || from === to) {
				return;
			}
			var fixGroup = function (g) {
				if (!g || !g.rules) {
					return;
				}
				g.rules.forEach(function (r) {
					if (r.rules) {
						fixGroup(r);
					} else if (r.field === from) {
						r.field = to;
					}
				});
			};
			// {field:name} and an address's parts, {field:name.zip}.
			var re = new RegExp(
				'\\{field:' + from.replace(/[^a-z0-9_]/g, '') + '(\\.[a-z]+)?\\}',
				'g'
			);
			// Keep the part: {field:old.zip} becomes {field:new.zip}, not the whole address.
			function keepPart(m, part) {
				return '{field:' + to + (part || '') + '}';
			}
			fields().forEach(function (f) {
				fixGroup(f.conditions);
			});
			cfg().notifications.forEach(function (n) {
				fixGroup(n.conditions);
				['to', 'cc', 'bcc', 'reply_to', 'subject', 'body', 'from_name'].forEach(
					function (k) {
						if (n[k]) {
							n[k] = n[k].replace(re, keepPart);
						}
					}
				);
			});
			cfg().confirmations.forEach(function (c) {
				fixGroup(c.conditions);
				['message', 'url', 'query'].forEach(function (k) {
					if (c[k]) {
						c[k] = c[k].replace(re, keepPart);
					}
				});
			});
		}

		function newField(type) {
			var label = TYPES[type][0];
			var f = {
				id: CZ.uid('f_'),
				type: type,
				label: label,
				name: uniqueName(label),
				required: false,
				width: 'full',
				placeholder: '',
				description: '',
				default: '',
				conditions: null
			};
			if (CHOICE.indexOf(type) !== -1) {
				f.options = [
					{ label: 'Option 1', value: 'option_1' },
					{ label: 'Option 2', value: 'option_2' }
				];
				f.layout = 'stacked';
			}
			if (type === 'consent') {
				f.label = 'Consent';
				f.name = uniqueName('consent');
				f.required = true;
				f.consent_text = 'I agree to be contacted about my enquiry.';
			}
			if (type === 'file') {
				f.accept = '.pdf,.jpg,.jpeg,.png,.doc,.docx';
				f.max_size_mb = 10;
				f.multiple = false;
				f.max_files = 5;
			}
			if (type === 'html') {
				f.content = '<p>Add some helpful text.</p>';
			}
			if (type === 'number') {
				f.min = '';
				f.max = '';
				f.step = '';
			}
			if (type === 'address') {
				f.placeholder = 'Street, city, state, ZIP';
				f.complete = true;
			}
			var extra = def(type).defaults;
			if (typeof extra === 'function') {
				extra = extra(fields());
			}
			if (extra && typeof extra === 'object') {
				Object.keys(extra).forEach(function (k) {
					f[k] = JSON.parse(JSON.stringify(extra[k]));
				});
				if (extra.name) {
					f.name = uniqueName(extra.name);
				}
			}
			return f;
		}

		function addField(type) {
			var f = newField(type);
			var at = state.sel >= 0 ? state.sel + 1 : fields().length;
			fields().splice(at, 0, f);
			state.sel = at;
			state.tab = 'field';
			touch();
			renderCanvas();
			renderPanel(true);
		}

		function moveField(from, to) {
			if (to < 0 || to >= fields().length || from === to) {
				return;
			}
			var f = fields().splice(from, 1)[0];
			fields().splice(to, 0, f);
			state.sel = to;
			touch();
			renderCanvas();
		}

		function removeField(i) {
			var f = fields()[i];
			if (
				!f ||
				!window.confirm('Delete the “' + f.label + '” field? Past entries keep their data.')
			) {
				return;
			}
			fields().splice(i, 1);
			state.sel = Math.min(i, fields().length - 1);
			touch();
			renderCanvas();
			renderPanel();
		}

		function duplicateField(i) {
			var copy = CZ.clone(fields()[i]);
			copy.id = CZ.uid('f_');
			copy.label += ' (copy)';
			copy.name = uniqueName(copy.name, null);
			fields().splice(i + 1, 0, copy);
			state.sel = i + 1;
			touch();
			renderCanvas();
			renderPanel();
		}

		function save() {
			saveBtn.disabled = true;
			savedLabel.textContent = 'Saving…';
			return CZ.api('forms/' + formId, {
				method: 'POST',
				body: { title: state.form.title, config: cfg() }
			})
				.then(function (f) {
					var selId = selected() ? selected().id : null;
					state.form = f;
					state.dirty = false;
					state.sel = selId
						? fields().findIndex(function (x) {
								return x.id === selId;
							})
						: state.sel;
					savedLabel.textContent = 'Saved';
					savedLabel.className = 'cz-saved';
					CZ.toast('Form saved');
					renderCanvas();
					renderPanel();
				})
				.catch(function (e) {
					savedLabel.textContent = 'Not saved';
					savedLabel.className = 'cz-saved is-dirty';
					CZ.error(e);
				})
				.then(function () {
					saveBtn.disabled = false;
				});
		}

		/* -------------------------------------------------------- Controls */

		function row(label, control, help, extraClass) {
			var id = CZ.uid('c_');
			if (
				control &&
				control.tagName &&
				/INPUT|TEXTAREA|SELECT/.test(control.tagName) &&
				!control.id
			) {
				control.id = id;
			}
			return h(
				'div',
				{ class: 'cz-ctl' + (extraClass ? ' ' + extraClass : '') },
				label
					? h(
							'label',
							{
								class: 'cz-ctl__label',
								for: control && control.id ? control.id : null
							},
							label
						)
					: null,
				control,
				help ? h('div', { class: 'cz-ctl__help' }, help) : null
			);
		}

		function trackFocus(el) {
			el.addEventListener('focus', function () {
				state.lastInput = el;
			});
			return el;
		}

		function text(label, value, onInput, opts) {
			opts = opts || {};
			var el = trackFocus(
				h('input', {
					type: opts.type || 'text',
					class: 'cz-input' + (opts.mono ? ' cz-mono' : ''),
					value: value == null ? '' : value,
					placeholder: opts.placeholder || '',
					onInput: function () {
						onInput(el.value);
						touch();
					},
					onChange: opts.onChange || null
				})
			);
			return row(label, el, opts.help);
		}

		function area(label, value, onInput, opts) {
			opts = opts || {};
			var el = trackFocus(
				h('textarea', {
					class: 'cz-input' + (opts.mono ? ' cz-mono' : ''),
					rows: String(opts.rows || 3),
					placeholder: opts.placeholder || '',
					onInput: function () {
						onInput(el.value);
						touch();
					}
				})
			);
			el.value = value || '';
			return row(label, el, opts.help);
		}

		function select(label, value, options, onChange, help) {
			var el = h(
				'select',
				{
					class: 'cz-select',
					onChange: function () {
						onChange(el.value);
						touch();
					}
				},
				options.map(function (o) {
					return h(
						'option',
						{ value: String(o[0]), selected: String(o[0]) === String(value) },
						o[1]
					);
				})
			);
			return row(label, el, help);
		}

		function toggle(label, checked, onChange, help) {
			var el = h('input', {
				type: 'checkbox',
				class: 'cz-switch',
				checked: !!checked,
				onChange: function () {
					onChange(el.checked);
					touch();
				}
			});
			return h(
				'div',
				{ class: 'cz-ctl cz-ctl--toggle' },
				h('label', { class: 'cz-toggle' }, el, h('span', null, label)),
				help ? h('div', { class: 'cz-ctl__help' }, help) : null
			);
		}

		function segment(label, value, options, onChange) {
			var wrap = h('div', { class: 'cz-seg', role: 'radiogroup', 'aria-label': label });
			options.forEach(function (o) {
				wrap.appendChild(
					h(
						'button',
						{
							type: 'button',
							role: 'radio',
							'aria-checked': value === o[0] ? 'true' : 'false',
							class: 'cz-seg__btn' + (value === o[0] ? ' is-on' : ''),
							onClick: function () {
								onChange(o[0]);
								touch();
							}
						},
						o[1]
					)
				);
			});
			return row(label, wrap);
		}

		function tagChips(tags) {
			return h(
				'div',
				{ class: 'cz-tags', 'aria-label': 'Insert merge tag' },
				tags.map(function (tag) {
					return h(
						'button',
						{
							type: 'button',
							class: 'cz-tag',
							onMousedown: function (e) {
								e.preventDefault();
							},
							onClick: function () {
								var el = state.lastInput;
								if (!el) {
									return CZ.copy('{' + tag + '}');
								}
								var s =
									el.selectionStart == null ? el.value.length : el.selectionStart;
								var e2 =
									el.selectionEnd == null ? el.value.length : el.selectionEnd;
								el.value =
									el.value.slice(0, s) + '{' + tag + '}' + el.value.slice(e2);
								el.dispatchEvent(new Event('input', { bubbles: true }));
								el.focus();
							}
						},
						'{' + tag + '}'
					);
				})
			);
		}

		function fieldTags() {
			return fields()
				.filter(function (f) {
					return !isLayout(f);
				})
				.reduce(function (out, f) {
					out.push('field:' + f.name);
					if (f.type === 'address') {
						['street', 'city', 'state', 'zip'].forEach(function (part) {
							out.push('field:' + f.name + '.' + part);
						});
					}
					return out;
				}, []);
		}

		/* ------------------------------------------------ Condition builder */

		function conditions(group, onSet, opts) {
			opts = opts || {};
			var wrap = h('div', { class: 'cz-cond' });
			var others = fields().filter(function (f) {
				return !isLayout(f) && f.type !== 'file' && (!opts.self || f !== opts.self);
			});

			function redraw() {
				CZ.clear(wrap);
				if (!group || !group.rules || !group.rules.length) {
					wrap.appendChild(
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost cz-btn--xs',
								disabled: !others.length,
								onClick: function () {
									group = {
										logic: 'all',
										rules: [
											{
												field: others[0] ? others[0].name : '',
												op: 'is',
												value: ''
											}
										]
									};
									if (opts.withAction) {
										group.action = 'show';
									}
									onSet(group);
									touch();
									redraw();
								}
							},
							CZ.icon('branch', 12),
							others.length
								? opts.addLabel || 'Add conditional logic'
								: 'Add another field first'
						)
					);
					return;
				}
				var head = h('div', { class: 'cz-cond__head' });
				if (opts.withAction) {
					head.appendChild(
						miniSelect(
							group.action || 'show',
							[
								['show', 'Show'],
								['hide', 'Hide']
							],
							function (v) {
								group.action = v;
							}
						)
					);
					head.appendChild(h('span', null, ' this field if '));
				} else {
					head.appendChild(h('span', null, opts.lead || 'Only if '));
				}
				head.appendChild(
					miniSelect(
						group.logic,
						[
							['all', 'all'],
							['any', 'any']
						],
						function (v) {
							group.logic = v;
						}
					)
				);
				head.appendChild(h('span', null, ' of these match:'));
				head.appendChild(
					h(
						'button',
						{
							type: 'button',
							class: 'cz-btn cz-btn--ghost cz-btn--xs cz-cond__clear',
							onClick: function () {
								group = null;
								onSet(null);
								touch();
								redraw();
							}
						},
						'Remove'
					)
				);
				wrap.appendChild(head);
				wrap.appendChild(rules(group, 0));
			}

			function rules(g, depth) {
				var list = h('div', { class: 'cz-cond__rules' + (depth ? ' is-nested' : '') });
				g.rules.forEach(function (r, i) {
					if (r.rules) {
						list.appendChild(
							h(
								'div',
								{ class: 'cz-cond__group' },
								h(
									'div',
									{ class: 'cz-cond__head' },
									miniSelect(
										r.logic,
										[
											['any', 'any'],
											['all', 'all']
										],
										function (v) {
											r.logic = v;
										}
									),
									h('span', null, ' of:'),
									h(
										'button',
										{
											type: 'button',
											class: 'cz-icon-btn',
											'aria-label': 'Remove group',
											onClick: function () {
												g.rules.splice(i, 1);
												touch();
												redraw();
											}
										},
										CZ.icon('x', 12)
									)
								),
								rules(r, depth + 1)
							)
						);
						return;
					}
					var src = others.filter(function (f) {
						return f.name === r.field;
					})[0];
					var noValue = r.op === 'empty' || r.op === 'not_empty';
					var valueCtl;
					if (
						src &&
						src.options &&
						src.options.length &&
						(r.op === 'is' || r.op === 'is_not')
					) {
						valueCtl = miniSelect(
							r.value,
							[['', '—']].concat(
								src.options.map(function (o) {
									return [o.value, o.label];
								})
							),
							function (v) {
								r.value = v;
							}
						);
					} else if (
						src &&
						src.type === 'consent' &&
						(r.op === 'is' || r.op === 'is_not')
					) {
						valueCtl = miniSelect(
							r.value,
							[
								['1', 'ticked'],
								['', 'not ticked']
							],
							function (v) {
								r.value = v;
							}
						);
					} else {
						valueCtl = h('input', {
							class: 'cz-input cz-input--xs',
							value: r.value || '',
							placeholder: 'value',
							'aria-label': 'Value',
							onInput: function (e) {
								r.value = e.target.value;
								touch();
							}
						});
					}
					list.appendChild(
						h(
							'div',
							{ class: 'cz-cond__rule' },
							miniSelect(
								r.field,
								others.map(function (f) {
									return [f.name, f.label];
								}),
								function (v) {
									r.field = v;
									r.value = '';
									redraw();
								}
							),
							miniSelect(r.op, OPERATORS, function (v) {
								r.op = v;
								redraw();
							}),
							noValue ? h('span') : valueCtl,
							h(
								'button',
								{
									type: 'button',
									class: 'cz-icon-btn',
									'aria-label': 'Remove rule',
									onClick: function () {
										g.rules.splice(i, 1);
										if (!group.rules.length) {
											group = null;
											onSet(null);
										}
										touch();
										redraw();
									}
								},
								CZ.icon('x', 12)
							)
						)
					);
				});
				list.appendChild(
					h(
						'div',
						{ class: 'cz-cond__add' },
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost cz-btn--xs',
								onClick: function () {
									g.rules.push({
										field: others[0] ? others[0].name : '',
										op: 'is',
										value: ''
									});
									touch();
									redraw();
								}
							},
							CZ.icon('plus', 12),
							'Rule'
						),
						depth === 0
							? h(
									'button',
									{
										type: 'button',
										class: 'cz-btn cz-btn--ghost cz-btn--xs',
										onClick: function () {
											g.rules.push({
												logic: 'any',
												rules: [
													{
														field: others[0] ? others[0].name : '',
														op: 'is',
														value: ''
													}
												]
											});
											touch();
											redraw();
										}
									},
									CZ.icon('plus', 12),
									'Group'
								)
							: null
					)
				);
				return list;
			}

			function miniSelect(value, options, onChange) {
				var el = h(
					'select',
					{
						class: 'cz-select cz-select--xs',
						onChange: function () {
							onChange(el.value);
							touch();
						}
					},
					options.map(function (o) {
						return h(
							'option',
							{ value: o[0], selected: String(o[0]) === String(value) },
							o[1]
						);
					})
				);
				return el;
			}

			redraw();
			return wrap;
		}

		/* ---------------------------------------------------------- Render */

		function renderPalette() {
			CZ.clear(palCol);
			palCol.appendChild(h('div', { class: 'cz-ed-palette__title' }, 'Add field'));
			Object.keys(TYPES).forEach(function (type) {
				palCol.appendChild(
					h(
						'button',
						{
							type: 'button',
							class: 'cz-ed-palette__btn',
							onClick: function () {
								addField(type);
							}
						},
						CZ.icon(TYPES[type][1], 14),
						TYPES[type][0]
					)
				);
			});
			palCol.appendChild(
				h(
					'div',
					{ class: 'cz-ed-palette__hint' },
					h('kbd', null, '⌘K'),
					' to jump anywhere'
				)
			);
		}

		var dragFrom = -1;

		function renderCanvas() {
			CZ.clear(canvas);
			var title = h('input', {
				class: 'cz-ed-title',
				value: state.form.title,
				'aria-label': 'Form title',
				placeholder: 'Form title',
				onInput: function () {
					state.form.title = title.value;
					touch();
				}
			});
			canvas.appendChild(title);

			var list = h('div', { class: 'cz-ed-fields', role: 'listbox', 'aria-label': 'Fields' });
			if (!fields().length) {
				list.appendChild(
					h(
						'div',
						{ class: 'cz-empty' },
						h('div', { class: 'cz-empty__title' }, 'No fields yet'),
						h('div', { class: 'cz-empty__text' }, 'Pick a field type on the left.')
					)
				);
			}
			// One shared column layout for every row (and the Button row below), so keys and
			// badges line up like a table. Badge columns only exist when some field uses them.
			var hasLogic = function (f) {
				return !!(f.conditions && f.conditions.rules && f.conditions.rules.length);
			};
			var isNarrow = function (f) {
				return f.width === 'half' || f.width === 'third';
			};
			var cols = [
				[
					'req',
					'60px',
					function (f) {
						return f.required
							? h(
									'span',
									{ class: 'cz-badge cz-badge--req', title: 'Required' },
									'Required'
								)
							: null;
					}
				],
				[
					'width',
					'22px',
					function (f) {
						return isNarrow(f)
							? h(
									'span',
									{
										class: 'cz-badge',
										title: f.width === 'half' ? 'Half width' : 'One-third width'
									},
									f.width === 'half' ? '½' : '⅓'
								)
							: null;
					}
				],
				[
					'logic',
					'52px',
					function (f) {
						return hasLogic(f)
							? h(
									'span',
									{
										class: 'cz-badge cz-badge--logic',
										title: 'Has conditional logic'
									},
									CZ.icon('branch', 11),
									'Logic'
								)
							: null;
					}
				],
				[
					'enc',
					'20px',
					function (f) {
						return f.encrypt
							? h(
									'span',
									{ class: 'cz-badge', title: 'Encrypted at rest' },
									CZ.icon('lock', 11)
								)
							: null;
					}
				]
			].filter(function (c) {
				return fields().some(function (f) {
					return c[2](f) !== null;
				});
			});
			var longestKey = fields().reduce(function (m, f) {
				return Math.max(m, String(f.name || '').length);
			}, 0);
			var keyWidth = Math.min(150, Math.max(48, Math.ceil(longestKey * 6.7) + 4));
			var badgeTracks = cols
				.map(function (c) {
					return c[1];
				})
				.concat(['88px'])
				.join(' ');
			// Narrow canvases drop the type column, then the key column (see the container queries in admin.css).
			canvas.style.setProperty(
				'--cz-ed-cols',
				'14px 86px minmax(0, 1fr) ' + keyWidth + 'px ' + badgeTracks
			);
			canvas.style.setProperty(
				'--cz-ed-cols-narrow',
				'14px minmax(0, 1fr) ' + keyWidth + 'px ' + badgeTracks
			);
			canvas.style.setProperty('--cz-ed-cols-tiny', '14px minmax(0, 1fr) ' + badgeTracks);

			fields().forEach(function (f, i) {
				var badgeCells = cols.map(function (c) {
					return h('span', { class: 'cz-ed-field__cell' }, c[2](f));
				});
				var d = def(f.type);
				var rowEl = h(
					'div',
					{
						class:
							'cz-ed-field' +
							(i === state.sel ? ' is-selected' : '') +
							(f.width !== 'full' ? ' is-narrow' : '') +
							(d.rowClass ? ' ' + d.rowClass : ''),
						role: 'option',
						tabindex: '0',
						'aria-selected': i === state.sel ? 'true' : 'false',
						draggable: 'true',
						onClick: function () {
							select_(i);
						},
						onKeydown: function (e) {
							if (e.key === 'Enter') {
								select_(i);
							}
						},
						onDragstart: function (e) {
							dragFrom = i;
							rowEl.classList.add('is-dragging');
							e.dataTransfer.effectAllowed = 'move';
							try {
								e.dataTransfer.setData('text/plain', String(i));
							} catch (err) {}
						},
						onDragend: function () {
							rowEl.classList.remove('is-dragging');
							dragFrom = -1;
						},
						onDragover: function (e) {
							e.preventDefault();
							var r = rowEl.getBoundingClientRect();
							rowEl.classList.toggle('drop-before', e.clientY < r.top + r.height / 2);
							rowEl.classList.toggle('drop-after', e.clientY >= r.top + r.height / 2);
						},
						onDragleave: function () {
							rowEl.classList.remove('drop-before', 'drop-after');
						},
						onDrop: function (e) {
							e.preventDefault();
							var after = rowEl.classList.contains('drop-after');
							rowEl.classList.remove('drop-before', 'drop-after');
							if (dragFrom < 0) {
								return;
							}
							var to = i + (after ? 1 : 0);
							if (dragFrom < to) {
								to--;
							}
							moveField(dragFrom, to);
						}
					},
					h(
						'span',
						{ class: 'cz-ed-field__drag', 'aria-hidden': 'true' },
						CZ.icon('drag', 14)
					),
					h('span', { class: 'cz-ed-field__type' }, typeLabel(f.type)),
					h(
						'span',
						{ class: 'cz-ed-field__label' },
						typeof d.row === 'function'
							? d.row(f)
							: f.type === 'consent'
								? (f.consent_text || f.label).replace(/<[^>]+>/g, '')
								: f.label
					),
					h('code', { class: 'cz-ed-field__name', title: f.name }, f.name),
					badgeCells,
					h(
						'span',
						{ class: 'cz-ed-field__actions' },
						h(
							'button',
							{
								type: 'button',
								class: 'cz-icon-btn',
								title: 'Move up (⌥↑)',
								'aria-label': 'Move up',
								onClick: function (e) {
									e.stopPropagation();
									moveField(i, i - 1);
								}
							},
							CZ.icon('up', 12)
						),
						h(
							'button',
							{
								type: 'button',
								class: 'cz-icon-btn',
								title: 'Move down (⌥↓)',
								'aria-label': 'Move down',
								onClick: function (e) {
									e.stopPropagation();
									moveField(i, i + 1);
								}
							},
							CZ.icon('down', 12)
						),
						h(
							'button',
							{
								type: 'button',
								class: 'cz-icon-btn',
								title: 'Duplicate',
								'aria-label': 'Duplicate',
								onClick: function (e) {
									e.stopPropagation();
									duplicateField(i);
								}
							},
							CZ.icon('copy', 12)
						),
						h(
							'button',
							{
								type: 'button',
								class: 'cz-icon-btn cz-danger',
								title: 'Delete',
								'aria-label': 'Delete',
								onClick: function (e) {
									e.stopPropagation();
									removeField(i);
								}
							},
							CZ.icon('trash', 12)
						)
					)
				);
				list.appendChild(rowEl);
			});
			canvas.appendChild(list);

			canvas.appendChild(
				h(
					'div',
					{ class: 'cz-ed-submit' },
					h('span', { 'aria-hidden': 'true' }),
					h('span', { class: 'cz-ed-field__type' }, 'Button'),
					h(
						'span',
						{ class: 'cz-ed-submit__label' },
						cfg().settings.submit_label || 'Submit'
					),
					h('span', { class: 'cz-ed-field__name' }),
					cols.map(function () {
						return h('span');
					}),
					h(
						'span',
						{ class: 'cz-ed-submit__actions' },
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost cz-btn--xs',
								onClick: function () {
									state.tab = 'form';
									renderPanel();
								}
							},
							'Edit'
						)
					)
				)
			);

			var stats = h(
				'div',
				{ class: 'cz-ed-foot' },
				CZ.plural(fields().length, 'field') +
					' · ' +
					CZ.plural(cfg().notifications.length, 'notification') +
					' · ' +
					CZ.plural(cfg().confirmations.length, 'confirmation')
			);
			canvas.appendChild(stats);
		}

		function select_(i) {
			state.sel = i;
			state.tab = 'field';
			renderCanvas();
			renderPanel();
		}

		/** Panel tabs. Add-ons add their own through the `editor.tabs` filter (Pro: CRM). */
		function editorTabs() {
			var tabs = [
				{ id: 'field', label: 'Field', render: fieldPanel },
				{ id: 'form', label: 'Form', render: formPanel },
				{
					id: 'notifications',
					label: 'Emails',
					render: notificationsPanel,
					count: function () {
						return cfg().notifications.length;
					}
				},
				{ id: 'confirmations', label: 'Confirmations', render: confirmationsPanel }
			];
			var out = CZ.hooks.applyFilters('editor.tabs', tabs, hookApi());
			return Array.isArray(out)
				? out.filter(function (t) {
						return t && t.id && typeof t.render === 'function';
					})
				: tabs;
		}

		/** Building blocks handed to add-ons, so their panels look and behave like the built-in ones. */
		function hookApi() {
			return {
				h: h,
				cfg: cfg,
				fields: fields,
				fieldTags: fieldTags,
				state: state,
				selected: selected,
				renderCanvas: function () {
					renderCanvas();
				},
				text: text,
				area: area,
				select: select,
				toggle: toggle,
				segment: segment,
				row: row,
				card: card,
				conditions: conditions,
				tagChips: tagChips,
				trackFocus: trackFocus,
				touch: touch,
				render: function () {
					renderPanel();
				}
			};
		}

		function renderPanel(focusLabel) {
			CZ.clear(panel);
			var tabs = editorTabs();
			if (
				!tabs.some(function (t) {
					return t.id === state.tab;
				})
			) {
				state.tab = 'field';
			}
			panel.appendChild(
				h(
					'div',
					{ class: 'cz-tabs', role: 'tablist' },
					tabs.map(function (t) {
						var count = typeof t.count === 'function' ? t.count() : 0;
						return h(
							'button',
							{
								type: 'button',
								role: 'tab',
								'aria-selected': state.tab === t.id ? 'true' : 'false',
								class: 'cz-tabs__tab' + (state.tab === t.id ? ' is-active' : ''),
								onClick: function () {
									state.tab = t.id;
									renderPanel();
								}
							},
							t.label,
							count ? h('span', { class: 'cz-tabs__count' }, String(count)) : null
						);
					})
				)
			);
			// With add-on tabs the strip scrolls sideways; keep the open tab in view.
			var on = panel.querySelector('.cz-tabs__tab.is-active');
			if (on && on.parentNode.scrollWidth > on.parentNode.clientWidth) {
				var strip = on.parentNode;
				var x =
					on.getBoundingClientRect().left -
					strip.getBoundingClientRect().left +
					strip.scrollLeft;
				strip.scrollLeft = Math.max(0, x - strip.clientWidth / 2 + on.offsetWidth / 2);
			}
			var body = h('div', { class: 'cz-ed-panel__body', role: 'tabpanel' });
			panel.appendChild(body);
			tabs.filter(function (t) {
				return t.id === state.tab;
			})[0].render(body, hookApi());
			if (focusLabel) {
				var first = body.querySelector('input');
				if (first) {
					first.focus();
					first.select();
				}
			}
		}

		function fieldPanel(body) {
			var f = selected();
			if (!f) {
				body.appendChild(
					h(
						'div',
						{ class: 'cz-empty' },
						h('div', { class: 'cz-empty__title' }, 'Select a field'),
						h('div', { class: 'cz-empty__text' }, 'Or add one from the left.')
					)
				);
				return;
			}
			var redrawCanvas = CZ.debounce(renderCanvas, 120);
			var nameTouched = false;
			var nameCtl;

			var d = def(f.type);
			var core = !!BASE_TYPES[f.type];
			body.appendChild(h('div', { class: 'cz-ed-panel__kicker' }, typeLabel(f.type)));

			if (f.type !== 'consent') {
				body.appendChild(
					text(d.labelText || 'Label', f.label, function (v) {
						f.label = v;
						if (
							!nameTouched &&
							(f.name === slug(f._prevLabel || '') ||
								/^(field|text|email|phone|website|number|paragraph|dropdown|radio_buttons|checkboxes|date|file_upload|hidden|html_block)(_\d+)?$/.test(
									f.name
								))
						) {
							var old = f.name;
							f.name = uniqueName(v, f);
							renameRefs(old, f.name);
							if (nameCtl) {
								nameCtl.value = f.name;
							}
						}
						f._prevLabel = v;
						redrawCanvas();
					})
				);
			}
			f._prevLabel = f.label;

			var nameRow = text(
				'Field key',
				f.name,
				function (v) {
					nameTouched = true;
					var old = f.name;
					f.name = slug(v);
					renameRefs(old, f.name);
					redrawCanvas();
				},
				{
					mono: true,
					help:
						f.type === 'address'
							? 'Used in merge tags as {field:' +
								f.name +
								'}, with parts like {field:' +
								f.name +
								'.city} and .street, .unit, .state, .zip, and in exports.'
							: 'Used in merge tags as {field:' + f.name + '} and in exports.'
				}
			);
			nameCtl = nameRow.querySelector('input');
			if (core || !d.layout) {
				body.appendChild(nameRow);
			}

			if (!isLayout(f) && f.type !== 'hidden') {
				body.appendChild(
					toggle('Required', f.required, function (v) {
						f.required = v;
						redrawCanvas();
					})
				);
				body.appendChild(
					segment(
						'Width',
						f.width,
						[
							['full', 'Full'],
							['half', 'Half'],
							['third', 'Third']
						],
						function (v) {
							f.width = v;
							renderCanvas();
							renderPanel();
						}
					)
				);
			}

			if (
				[
					'text',
					'email',
					'tel',
					'url',
					'number',
					'textarea',
					'select',
					'date',
					'address'
				].indexOf(f.type) !== -1
			) {
				body.appendChild(
					text(
						f.type === 'select' ? 'Empty option text' : 'Placeholder',
						f.placeholder,
						function (v) {
							f.placeholder = v;
						},
						{ placeholder: f.type === 'select' ? 'Select…' : '' }
					)
				);
			}
			if (!isLayout(f) && f.type !== 'hidden') {
				body.appendChild(
					text(
						'Help text',
						f.description,
						function (v) {
							f.description = v;
						},
						{ placeholder: 'Shown under the label' }
					)
				);
			}
			if (!core && typeof d.panel === 'function') {
				try {
					d.panel(body, f, Object.assign(hookApi(), { redrawCanvas: redrawCanvas }));
				} catch (e) {
					window.console && console.error('Criz Forms add-on field panel failed', e);
				}
			}
			if (f.type === 'hidden') {
				body.appendChild(
					text(
						'Value',
						f.default,
						function (v) {
							f.default = v;
						},
						{
							mono: true,
							help: 'Fixed value, or {query:param} to read it from the page URL (e.g. {query:ref}).'
						}
					)
				);
			} else if (
				['text', 'email', 'tel', 'url', 'number', 'textarea', 'date'].indexOf(f.type) !== -1
			) {
				body.appendChild(
					text('Default value', f.default, function (v) {
						f.default = v;
					})
				);
			}

			if (CHOICE.indexOf(f.type) !== -1) {
				body.appendChild(optionsEditor(f));
				if (f.type !== 'select') {
					body.appendChild(
						segment(
							'Layout',
							f.layout || 'stacked',
							[
								['stacked', 'Stacked'],
								['inline', 'Inline']
							],
							function (v) {
								f.layout = v;
								renderPanel();
							}
						)
					);
				}
			}
			if (f.type === 'consent') {
				body.appendChild(
					area(
						'Consent text',
						f.consent_text,
						function (v) {
							f.consent_text = v;
							redrawCanvas();
						},
						{
							rows: 3,
							help: 'The exact wording is saved with every entry as proof of consent. Links allowed: <a href="…">privacy policy</a>.'
						}
					)
				);
			}
			if (f.type === 'number') {
				body.appendChild(
					h(
						'div',
						{ class: 'cz-ctl-grid' },
						text(
							'Min',
							f.min,
							function (v) {
								f.min = v;
							},
							{ type: 'number' }
						),
						text(
							'Max',
							f.max,
							function (v) {
								f.max = v;
							},
							{ type: 'number' }
						),
						text(
							'Step',
							f.step,
							function (v) {
								f.step = v;
							},
							{ type: 'number' }
						)
					)
				);
			}
			if (f.type === 'address') {
				body.appendChild(
					toggle(
						'Ask for a complete address',
						f.complete !== false,
						function (v) {
							f.complete = v;
						},
						'Before the form sends, asks for a street number, city, state and ZIP code, and says which is missing. It checks US addresses: turn it off if visitors may live elsewhere.'
					)
				);
			}
			if (['text', 'textarea', 'email', 'url', 'tel'].indexOf(f.type) !== -1) {
				body.appendChild(
					text(
						'Max characters',
						f.maxlength || '',
						function (v) {
							f.maxlength = parseInt(v, 10) || 0;
						},
						{ type: 'number', placeholder: 'No limit' }
					)
				);
			}
			if (f.type === 'file') {
				body.appendChild(
					text(
						'Allowed types',
						f.accept,
						function (v) {
							f.accept = v;
						},
						{
							mono: true,
							help: 'Comma-separated extensions. Scripts, web files, archives (.zip and the like) and macro-enabled Office files are always blocked.'
						}
					)
				);
				body.appendChild(
					h(
						'div',
						{ class: 'cz-ctl-grid' },
						text(
							'Max size (MB)',
							f.max_size_mb,
							function (v) {
								f.max_size_mb = parseInt(v, 10) || 10;
							},
							{ type: 'number' }
						),
						f.multiple
							? text(
									'Max files',
									f.max_files,
									function (v) {
										f.max_files = parseInt(v, 10) || 5;
									},
									{ type: 'number' }
								)
							: h('span')
					)
				);
				body.appendChild(
					toggle('Allow multiple files', f.multiple, function (v) {
						f.multiple = v;
						renderPanel();
					})
				);
			}
			if (f.type === 'html') {
				body.appendChild(
					area(
						'Content (HTML)',
						f.content,
						function (v) {
							f.content = v;
						},
						{ rows: 6, mono: true }
					)
				);
			}
			if (['text', 'email', 'tel', 'url', 'address'].indexOf(f.type) !== -1) {
				body.appendChild(
					select(
						'Autofill',
						f.autocomplete || '',
						[
							[
								'',
								f.type === 'address'
									? 'Street address (default)'
									: 'Browser decides'
							],
							['name', 'Full name'],
							['given-name', 'First name'],
							['family-name', 'Last name'],
							['email', 'Email'],
							['tel', 'Phone'],
							['organization', 'Company'],
							['street-address', 'Street address'],
							['postal-code', 'Postal code'],
							['country-name', 'Country'],
							['url', 'Website'],
							['off', 'Off']
						],
						function (v) {
							f.autocomplete = v;
						}
					)
				);
			}
			// Add-ons add settings for a field (Pro: address suggestions).
			CZ.hooks.doAction('editor.fieldPanel', body, f, hookApi());
			if (f.type === 'file') {
				// Files are kept in a private folder, but their contents aren't encrypted.
				body.appendChild(
					h(
						'div',
						{ class: 'cz-ctl' },
						h(
							'div',
							{ class: 'cz-ctl__help' },
							"Uploaded files are kept in a private folder and opened through the inbox, but they aren't encrypted. Ask for very sensitive documents another way."
						)
					)
				);
			} else if (['html', 'consent'].indexOf(f.type) === -1 && !isLayout(f)) {
				body.appendChild(
					toggle(
						'Encrypt in database',
						f.encrypt,
						function (v) {
							f.encrypt = v;
							redrawCanvas();
						},
						"For sensitive answers. Encrypted values can't be searched."
					)
				);
			}

			if (f.type !== 'hidden' && d.conditions !== false) {
				body.appendChild(
					h(
						'div',
						{ class: 'cz-ctl' },
						h('div', { class: 'cz-ctl__label' }, 'Conditional logic'),
						conditions(
							f.conditions,
							function (g) {
								f.conditions = g;
								renderCanvas();
							},
							{ withAction: true, self: f }
						)
					)
				);
			}
		}

		function optionsEditor(f) {
			var wrap = h(
				'div',
				{ class: 'cz-ctl' },
				h('div', { class: 'cz-ctl__label' }, 'Options')
			);
			var list = h('div', { class: 'cz-opts' });
			function draw() {
				CZ.clear(list);
				f.options.forEach(function (o, i) {
					var valueTouched = o.value !== slug(o.label) && o.value !== o.label;
					var val = h('input', {
						class: 'cz-input cz-input--xs cz-mono',
						value: o.value,
						'aria-label': 'Value',
						onInput: function () {
							o.value = val.value;
							valueTouched = true;
							touch();
						}
					});
					var lab = h('input', {
						class: 'cz-input cz-input--xs',
						value: o.label,
						'aria-label': 'Label',
						onInput: function () {
							o.label = lab.value;
							if (!valueTouched) {
								o.value = slug(lab.value);
								val.value = o.value;
							}
							touch();
						},
						onKeydown: function (e) {
							if (e.key === 'Enter') {
								e.preventDefault();
								f.options.splice(i + 1, 0, { label: '', value: '' });
								touch();
								draw();
								var inputs = list.querySelectorAll('.cz-opt input:first-child');
								if (inputs[i + 1]) {
									inputs[i + 1].focus();
								}
							}
						}
					});
					list.appendChild(
						h(
							'div',
							{ class: 'cz-opt' },
							lab,
							val,
							h(
								'button',
								{
									type: 'button',
									class: 'cz-icon-btn',
									'aria-label': 'Move up',
									disabled: i === 0,
									onClick: function () {
										var o2 = f.options.splice(i, 1)[0];
										f.options.splice(i - 1, 0, o2);
										touch();
										draw();
									}
								},
								CZ.icon('up', 12)
							),
							h(
								'button',
								{
									type: 'button',
									class: 'cz-icon-btn',
									'aria-label': 'Remove option',
									onClick: function () {
										f.options.splice(i, 1);
										touch();
										draw();
									}
								},
								CZ.icon('x', 12)
							)
						)
					);
				});
				list.appendChild(
					h(
						'div',
						{ class: 'cz-opts__foot' },
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost cz-btn--xs',
								onClick: function () {
									var n = f.options.length + 1;
									f.options.push({ label: 'Option ' + n, value: 'option_' + n });
									touch();
									draw();
								}
							},
							CZ.icon('plus', 12),
							'Add option'
						),
						h(
							'button',
							{
								type: 'button',
								class: 'cz-btn cz-btn--ghost cz-btn--xs',
								onClick: function () {
									var bulk = window.prompt('Paste options, one per line:');
									if (bulk) {
										bulk.split(/\r?\n/)
											.map(function (s) {
												return s.trim();
											})
											.filter(Boolean)
											.forEach(function (s) {
												f.options.push({ label: s, value: slug(s) });
											});
										touch();
										draw();
									}
								}
							},
							'Paste list'
						)
					)
				);
			}
			draw();
			wrap.appendChild(list);
			wrap.appendChild(
				h(
					'div',
					{ class: 'cz-ctl__help' },
					'Label is shown; value is saved. Press Enter in a label to add the next option.'
				)
			);
			return wrap;
		}

		function formPanel(body) {
			var s = cfg().settings;
			body.appendChild(
				text('Submit button text', s.submit_label, function (v) {
					s.submit_label = v;
					renderCanvas();
				})
			);
			body.appendChild(
				select(
					'Style',
					s.style || 'global',
					[
						['global', 'Use site default'],
						['inherit', 'Match theme'],
						['compact', 'Compact'],
						['comfortable', 'Comfortable']
					],
					function (v) {
						s.style = v;
					}
				)
			);
			body.appendChild(
				select(
					'CAPTCHA',
					s.provider || 'global',
					[
						['global', 'Use site default'],
						['turnstile', 'Cloudflare Turnstile'],
						['recaptcha', 'reCAPTCHA v3'],
						['hcaptcha', 'hCaptcha'],
						['none', 'None (built-in checks only)']
					],
					function (v) {
						s.provider = v;
					},
					'Built-in honeypot, time trap and proof-of-work always run.'
				)
			);
			body.appendChild(
				text(
					'Keep entries for (days)',
					s.retention_days == null ? '' : s.retention_days,
					function (v) {
						s.retention_days = v === '' ? null : Math.max(0, parseInt(v, 10) || 0);
					},
					{
						type: 'number',
						placeholder: 'Use site default',
						help: 'Blank uses the site setting. 0 keeps forever.'
					}
				)
			);
			body.appendChild(
				toggle('One entry per email address', s.one_per_email, function (v) {
					s.one_per_email = v;
				})
			);
			// Availability: when the form opens and closes, and how many entries it takes.
			var tz = (CZ.boot.timezone || 'site time').replace(/_/g, ' ');
			body.appendChild(
				h(
					'div',
					{ class: 'cz-ctl cz-ctl--group' },
					h('div', { class: 'cz-ctl__label' }, 'Availability'),
					h(
						'div',
						{ class: 'cz-ctl-grid' },
						text(
							'Opens',
							(s.opens_at || '').replace(' ', 'T'),
							function (v) {
								s.opens_at = v.replace('T', ' ');
							},
							{ type: 'datetime-local' }
						),
						text(
							'Closes',
							(s.closes_at || '').replace(' ', 'T'),
							function (v) {
								s.closes_at = v.replace('T', ' ');
							},
							{ type: 'datetime-local' }
						)
					),
					text(
						'Maximum entries',
						s.max_entries ? s.max_entries : '',
						function (v) {
							s.max_entries = v === '' ? 0 : Math.max(0, parseInt(v, 10) || 0);
						},
						{
							type: 'number',
							placeholder: 'No limit',
							help: "Spam and imported entries don't count. With an opening time, only entries since then count."
						}
					),
					text(
						'Message when closed or full',
						s.closed_message || '',
						function (v) {
							s.closed_message = v;
						},
						{
							placeholder: 'This form is closed.',
							help:
								'Times are in ' +
								tz +
								'. Before it opens, visitors see when it opens. Leave the times empty to keep it open.'
						}
					)
				)
			);
			body.appendChild(
				toggle(
					'Count as a conversion',
					s.track !== false,
					function (v) {
						s.track = v;
						renderPanel();
					},
					'Fires your GA4 / Tag Manager / Google Ads conversion (Settings → Conversion tracking).'
				)
			);
			if (s.track !== false) {
				body.appendChild(
					text(
						'Lead value',
						s.lead_value == null ? '' : s.lead_value,
						function (v) {
							s.lead_value = v === '' ? null : Math.max(0, parseFloat(v) || 0);
						},
						{
							type: 'number',
							placeholder: 'Use site default',
							help: 'Blank uses the site default.'
						}
					)
				);
				body.appendChild(
					text(
						'Google Ads conversion',
						s.ads_send_to || '',
						function (v) {
							s.ads_send_to = v.trim();
						},
						{
							mono: true,
							placeholder: 'Use site default',
							help: 'Optional send_to for this form only, e.g. AW-123456789/AbCdEfGhIj.'
						}
					)
				);
			}
			body.appendChild(
				h(
					'div',
					{ class: 'cz-ctl' },
					h('div', { class: 'cz-ctl__label' }, 'Embed'),
					h(
						'button',
						{
							type: 'button',
							class: 'cz-code',
							onClick: function () {
								CZ.copy('[crizforms id="' + formId + '"]');
							}
						},
						'[crizforms id="' + formId + '"]',
						CZ.icon('copy', 12)
					),
					h(
						'div',
						{ class: 'cz-ctl__help' },
						'Or add the Criz Forms block in the editor.'
					)
				)
			);
			// Add-on form settings go here (Pro: unfinished entries).
			CZ.hooks.doAction('editor.formPanel', body, hookApi());
		}

		function card(title, enabled, onToggle, onDelete, content, open) {
			var isOpen = !!open;
			var bodyEl = h('div', { class: 'cz-card__body', hidden: !isOpen }, content);
			var chev = CZ.icon('chevronD', 14);
			return h(
				'div',
				{ class: 'cz-card' + (isOpen ? ' is-open' : '') },
				h(
					'div',
					{ class: 'cz-card__head' },
					onToggle
						? h('input', {
								type: 'checkbox',
								class: 'cz-switch cz-switch--sm',
								checked: enabled,
								'aria-label': 'Enabled',
								onChange: function (e) {
									onToggle(e.target.checked);
									touch();
								}
							})
						: null,
					h(
						'button',
						{
							type: 'button',
							class: 'cz-card__title',
							'aria-expanded': isOpen ? 'true' : 'false',
							onClick: function (e) {
								isOpen = !isOpen;
								bodyEl.hidden = !isOpen;
								e.currentTarget.setAttribute(
									'aria-expanded',
									isOpen ? 'true' : 'false'
								);
								e.currentTarget.parentNode.parentNode.classList.toggle(
									'is-open',
									isOpen
								);
							}
						},
						h('span', null, title),
						chev
					),
					onDelete
						? h(
								'button',
								{
									type: 'button',
									class: 'cz-icon-btn cz-danger',
									'aria-label': 'Delete',
									onClick: onDelete
								},
								CZ.icon('trash', 12)
							)
						: null
				),
				bodyEl
			);
		}

		function notificationsPanel(body) {
			var list = cfg().notifications;
			body.appendChild(
				h(
					'p',
					{ class: 'cz-ctl__help' },
					'Every entry is saved before any email is sent, and every send is logged in the inbox.'
				)
			);
			list.forEach(function (n, i) {
				var priv = toggle(
					'Private: no answers in the email',
					!!n.private,
					function (v) {
						n.private = v;
						state.openCard = n.id;
						renderPanel();
					},
					"The email only says a lead arrived, with a link to it in WordPress. No answers, files, PDF or Reply-To address. For firms that can't have client details in email."
				);
				var content = n.private
					? [
							text('Name', n.name, function (v) {
								n.name = v;
							}),
							text(
								'Send to',
								n.to,
								function (v) {
									n.to = v;
								},
								{ placeholder: '{admin_email}', help: 'Comma-separated.' }
							),
							h(
								'div',
								{ class: 'cz-ctl-grid' },
								text('CC', n.cc, function (v) {
									n.cc = v;
								}),
								text('BCC', n.bcc, function (v) {
									n.bcc = v;
								})
							),
							text(
								'Subject',
								n.subject,
								function (v) {
									n.subject = v;
								},
								{
									help:
										'Answer tags like {field:name} are left out of private emails. Empty: “New lead from ' +
										((state.form && state.form.title) || 'this form') +
										'”.'
								}
							),
							priv
						]
					: [
							text('Name', n.name, function (v) {
								n.name = v;
							}),
							text(
								'Send to',
								n.to,
								function (v) {
									n.to = v;
								},
								{
									placeholder: '{admin_email}',
									help: 'Comma-separated. Merge tags allowed, e.g. {field:email} for an autoresponder.'
								}
							),
							h(
								'div',
								{ class: 'cz-ctl-grid' },
								text('CC', n.cc, function (v) {
									n.cc = v;
								}),
								text('BCC', n.bcc, function (v) {
									n.bcc = v;
								})
							),
							text(
								'Reply-to',
								n.reply_to,
								function (v) {
									n.reply_to = v;
								},
								{ placeholder: '{field:email}' }
							),
							h(
								'div',
								{ class: 'cz-ctl-grid' },
								text(
									'From name',
									n.from_name,
									function (v) {
										n.from_name = v;
									},
									{ placeholder: 'Site default' }
								),
								text(
									'From email',
									n.from_email,
									function (v) {
										n.from_email = v;
									},
									{ placeholder: 'Site default' }
								)
							),
							text('Subject', n.subject, function (v) {
								n.subject = v;
							}),
							area(
								'Message',
								n.body,
								function (v) {
									n.body = v;
								},
								{
									rows: 5,
									help: '{all_fields} lists every answer. Click a tag to insert it.'
								}
							),
							tagChips(fieldTags().concat(STD_TAGS)),
							toggle(
								'Include where the lead came from',
								n.include_attribution,
								function (v) {
									n.include_attribution = v;
								}
							),
							toggle('Attach uploaded files', n.attach_files, function (v) {
								n.attach_files = v;
							}),
							priv
						];
				// Add-ons add their own options here (Pro: attach a PDF of the entry).
				content =
					CZ.hooks.applyFilters('editor.notification', content, n, hookApi()) || content;
				content.push(
					h(
						'div',
						{ class: 'cz-ctl' },
						h('div', { class: 'cz-ctl__label' }, 'Send conditions'),
						conditions(
							n.conditions,
							function (g) {
								n.conditions = g;
							},
							{ lead: 'Send only if ', addLabel: 'Send only when…' }
						)
					)
				);
				body.appendChild(
					card(
						n.name || 'Notification',
						n.enabled,
						function (v) {
							n.enabled = v;
						},
						function () {
							if (window.confirm('Delete “' + n.name + '”?')) {
								list.splice(i, 1);
								touch();
								renderPanel();
							}
						},
						content,
						i === 0 || state.openCard === n.id
					)
				);
			});
			body.appendChild(
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--ghost',
						onClick: function () {
							var n = {
								id: CZ.uid('n_'),
								name: list.length ? 'Autoresponder' : 'Admin notification',
								enabled: true,
								to: list.length ? '{field:email}' : '{admin_email}',
								cc: '',
								bcc: '',
								from_name: '',
								from_email: '',
								reply_to: '',
								subject: list.length
									? 'Thanks for getting in touch'
									: 'New submission: {form_title}',
								body: list.length
									? "Hi {field:name},\n\nThanks for your message. We'll reply soon.\n\n{all_fields}"
									: '{all_fields}',
								include_attribution: !list.length,
								attach_files: false,
								conditions: null
							};
							list.push(n);
							state.openCard = n.id;
							touch();
							renderPanel();
						}
					},
					CZ.icon('plus', 14),
					'Add notification'
				)
			);
		}

		function confirmationsPanel(body) {
			var list = cfg().confirmations;
			body.appendChild(
				h(
					'p',
					{ class: 'cz-ctl__help' },
					'The first confirmation whose conditions match is used. One without conditions is the default.'
				)
			);
			list.forEach(function (c, i) {
				var typeSpecific = [];
				if (c.type === 'message') {
					typeSpecific.push(
						area(
							'Message',
							c.message,
							function (v) {
								c.message = v;
							},
							{ rows: 4 }
						),
						tagChips(fieldTags().concat(['form_title', 'site_name']))
					);
				} else if (c.type === 'page') {
					var pageSel = h(
						'select',
						{
							class: 'cz-select',
							onChange: function () {
								c.page_id = parseInt(pageSel.value, 10) || 0;
								touch();
							}
						},
						h(
							'option',
							{ value: '0' },
							state.pages ? 'Choose a page…' : 'Loading pages…'
						)
					);
					(state.pages || []).forEach(function (p) {
						pageSel.appendChild(
							h(
								'option',
								{ value: String(p.id), selected: p.id === c.page_id },
								p.title
							)
						);
					});
					if (!state.pages) {
						CZ.api('pages')
							.then(function (pages) {
								state.pages = pages;
								renderPanel();
							})
							.catch(function () {
								state.pages = [];
							});
					}
					typeSpecific.push(row('Page', pageSel));
				} else {
					typeSpecific.push(
						text(
							'URL',
							c.url,
							function (v) {
								c.url = v;
							},
							{ placeholder: 'https://…', mono: true }
						)
					);
				}
				if (c.type !== 'message') {
					typeSpecific.push(
						toggle(
							'Add answers to the URL',
							c.pass_query,
							function (v) {
								c.pass_query = v;
								renderPanel();
							},
							'Avoid personal data in URLs; analytics tools record them.'
						),
						c.pass_query
							? text(
									'Query string',
									c.query,
									function (v) {
										c.query = v;
									},
									{ mono: true, placeholder: 'topic={field:topic}&src={source}' }
								)
							: null,
						text(
							'Delay (seconds)',
							c.delay || 0,
							function (v) {
								c.delay = Math.min(30, Math.max(0, parseInt(v, 10) || 0));
							},
							{ type: 'number' }
						)
					);
				}
				var content = [
					text('Name', c.name, function (v) {
						c.name = v;
					}),
					segment(
						'After submit',
						c.type,
						[
							['message', 'Show message'],
							['page', 'Go to page'],
							['url', 'Go to URL']
						],
						function (v) {
							c.type = v;
							state.openCard = c.id;
							renderPanel();
						}
					),
					typeSpecific,
					h(
						'div',
						{ class: 'cz-ctl' },
						h('div', { class: 'cz-ctl__label' }, 'Use when'),
						conditions(
							c.conditions,
							function (g) {
								c.conditions = g;
								renderPanel();
							},
							{ lead: 'Use only if ', addLabel: 'Use only when…' }
						)
					)
				];
				var name = c.name || 'Confirmation';
				var label =
					name +
					(c.conditions
						? ' · when conditions match'
						: /^default$/i.test(name)
							? ''
							: ' · fallback');
				body.appendChild(
					card(
						label,
						null,
						null,
						list.length > 1
							? function () {
									if (window.confirm('Delete “' + c.name + '”?')) {
										list.splice(i, 1);
										touch();
										renderPanel();
									}
								}
							: null,
						content,
						i === 0 || state.openCard === c.id
					)
				);
			});
			body.appendChild(
				h(
					'button',
					{
						type: 'button',
						class: 'cz-btn cz-btn--ghost',
						onClick: function () {
							// Appended after the default, so it only takes over once it has conditions.
							var c = {
								id: CZ.uid('c_'),
								name: 'Conditional confirmation',
								type: 'url',
								message: '',
								page_id: 0,
								url: '',
								pass_query: false,
								query: '',
								delay: 0,
								conditions: null
							};
							list.push(c);
							state.openCard = c.id;
							touch();
							renderPanel();
						}
					},
					CZ.icon('plus', 14),
					'Add confirmation'
				)
			);
		}

		/* -------------------------------------------------------- Keyboard */

		var palette = CZ.palette(function () {
			var items = [];
			fields().forEach(function (f, i) {
				items.push({
					label: f.label || f.name,
					hint: typeLabel(f.type) + ' · ' + f.name,
					keywords: 'field',
					run: function () {
						select_(i);
					}
				});
			});
			Object.keys(TYPES).forEach(function (type) {
				items.push({
					label:
						'Add ' + TYPES[type][0].toLowerCase() + (def(type).layout ? '' : ' field'),
					hint: 'Add',
					run: function () {
						addField(type);
					}
				});
			});
			editorTabs()
				.filter(function (t) {
					return t.id !== 'field';
				})
				.forEach(function (t) {
					items.push({
						label: t.label === 'Form' ? 'Form settings' : t.label,
						hint: 'Panel',
						run: function () {
							state.tab = t.id;
							renderPanel();
						}
					});
				});
			items.push({ label: 'Save form', hint: '⌘S', run: save });
			items.push({
				label: 'Open entries for this form',
				hint: 'Inbox',
				run: function () {
					window.location.href = CZ.boot.urls.inbox + '&form=' + formId;
				}
			});
			items.push({
				label: 'Site settings',
				hint: 'Settings',
				run: function () {
					window.location.href = CZ.boot.urls.settings;
				}
			});
			return items;
		});

		CZ.keys({
			'mod+s': function () {
				save();
			},
			'mod+k': palette,
			j: function () {
				if (state.sel < fields().length - 1) {
					select_(state.sel + 1);
				}
			},
			k: function () {
				if (state.sel > 0) {
					select_(state.sel - 1);
				}
			},
			'alt+arrowup': function () {
				if (state.sel > 0) {
					moveField(state.sel, state.sel - 1);
					renderPanel();
				}
			},
			'alt+arrowdown': function () {
				if (state.sel >= 0 && state.sel < fields().length - 1) {
					moveField(state.sel, state.sel + 1);
					renderPanel();
				}
			},
			delete: function () {
				if (state.sel >= 0) {
					removeField(state.sel);
				}
			},
			backspace: function () {
				if (state.sel >= 0) {
					removeField(state.sel);
				}
			},
			'?': function () {
				CZ.help([
					['⌘ S', 'Save'],
					['⌘ K', 'Jump to field, setting or action'],
					['j', 'Next field'],
					['k', 'Previous field'],
					['⌥ ↑', 'Move field up'],
					['⌥ ↓', 'Move field down'],
					['Delete', 'Remove field']
				]);
			}
		});

		window.addEventListener('beforeunload', function (e) {
			if (state.dirty) {
				e.preventDefault();
				e.returnValue = '';
			}
		});

		/* ------------------------------------------------------------ Boot */

		CZ.clear(canvas).appendChild(h('div', { class: 'cz-loading' }, 'Loading form…'));
		CZ.api('forms/' + formId)
			.then(function (f) {
				state.form = f;
				state.sel = f.config.fields.length ? 0 : -1;
				CZ.clear(codeChip);
				CZ.append(codeChip, ['[crizforms id="' + formId + '"]', CZ.icon('copy', 12)]);
				codeChip.onclick = function () {
					CZ.copy('[crizforms id="' + formId + '"]');
				};
				savedLabel.textContent = 'Saved';
				renderPalette();
				renderCanvas();
				renderPanel();
			})
			.catch(CZ.error);
	}
})();
