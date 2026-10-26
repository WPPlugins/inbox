/* Inbox – front-end app. Plain JavaScript, no dependencies.
 * All message text is inserted with textContent, never as HTML. */
(function () {
	'use strict';

	var cfg = window.InboxConfig;
	var root = document.getElementById('inbox-app');
	if (!cfg || !root) {
		return;
	}
	var t = cfg.i18n;

	var state = {
		folder: 'inbox', q: '', page: 1, threads: [], more: false,
		openId: 0, thread: null, counts: { inbox: 0, requests: 0 },
		prefs: {}, canSearch: false, blocks: []
	};
	var els = {};
	var listSeq = 0;
	var flashTimer = null;

	/* ---------- Helpers ---------- */

	function el(tag, attrs, kids) {
		var n = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) { return; }
			if (k === 'class') { n.className = v; }
			else if (k === 'text') { n.textContent = v; }
			else if (k.slice(0, 2) === 'on') { n.addEventListener(k.slice(2), v); }
			else { n.setAttribute(k, v === true ? '' : v); }
		});
		(kids || []).forEach(function (c) {
			if (c === null || c === undefined) { return; }
			n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return n;
	}

	function clear(n) {
		while (n.firstChild) { n.removeChild(n.firstChild); }
	}

	function api(action, data) {
		var body = new FormData();
		body.append('action', 'inbox_' + action);
		body.append('_inbox_nonce', cfg.nonce);
		Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function (r) {
				return r.json().catch(function () { return { success: false, data: { message: t.error } }; });
			})
			.then(function (j) {
				if (!j || !j.success) {
					throw new Error((j && j.data && j.data.message) || t.error);
				}
				return j.data;
			});
	}

	function short(iso) {
		var d = new Date(iso);
		if (isNaN(d.getTime())) { return ''; }
		if (d.toDateString() === new Date().toDateString()) {
			return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
		}
		return d.toLocaleDateString([], { month: 'short', day: 'numeric' });
	}

	function full(iso) {
		var d = new Date(iso);
		return isNaN(d.getTime()) ? '' : d.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
	}

	function flash(message, isError) {
		if (!els.flash) { return; }
		els.flash.textContent = message;
		els.flash.className = 'inbox-flash' + (isError ? ' is-error' : '');
		els.flash.hidden = false;
		clearTimeout(flashTimer);
		flashTimer = setTimeout(function () { els.flash.hidden = true; }, 4000);
	}

	function fail(e) {
		flash(e && e.message ? e.message : t.error, true);
	}

	function setCounts(c) {
		if (!c) { return; }
		state.counts = c;
		renderSide();
	}

	function button(label, cls, onClick, extra) {
		var attrs = { type: 'button', class: 'inbox-btn ' + (cls || ''), text: label, onclick: onClick };
		Object.keys(extra || {}).forEach(function (k) { attrs[k] = extra[k]; });
		return el('button', attrs);
	}

	/* ---------- Layout ---------- */

	function build() {
		clear(root);
		els.flash = el('div', { class: 'inbox-flash', role: 'status', hidden: true });
		root.parentNode.insertBefore(els.flash, root);
		els.side = el('nav', { class: 'inbox-side', 'aria-label': t.inbox });
		els.list = el('section', { class: 'inbox-list' });
		els.pane = el('section', { class: 'inbox-pane', 'aria-live': 'polite' });
		root.appendChild(els.side);
		root.appendChild(els.list);
		root.appendChild(els.pane);
		renderSide();
		buildListShell();
		showEmptyPane();
	}

	function renderSide() {
		if (!els.side) { return; }
		clear(els.side);
		els.side.appendChild(button(t.newMessage, 'inbox-btn-primary', function () { showCompose(null); }));
		[['inbox', t.inbox], ['requests', t.requests], ['sent', t.sent], ['archived', t.archived], ['trash', t.trash]].forEach(function (f) {
			var n = state.counts[f[0]] || 0;
			els.side.appendChild(el('button', {
				type: 'button',
				class: 'inbox-nav' + (state.folder === f[0] && state.view !== 'settings' ? ' is-active' : ''),
				onclick: function () { goFolder(f[0]); }
			}, [el('span', { text: f[1] }), n ? el('span', { class: 'inbox-badge', text: String(n) }) : null]));
		});
		els.side.appendChild(el('span', { class: 'inbox-gap' }));
		els.side.appendChild(el('button', { type: 'button', class: 'inbox-nav', onclick: showSettings }, [el('span', { text: t.settings })]));
	}

	function buildListShell() {
		clear(els.list);
		var timer;
		els.search = el('input', {
			type: 'search', placeholder: t.search, 'aria-label': t.search,
			oninput: function (e) {
				clearTimeout(timer);
				var v = e.target.value;
				timer = setTimeout(function () { state.q = v.trim(); loadList(); }, 300);
			}
		});
		els.list.appendChild(el('div', { class: 'inbox-search' }, [els.search]));
		els.threads = el('div', { class: 'inbox-threads', role: 'list' });
		els.list.appendChild(els.threads);
	}

	function goFolder(f) {
		state.folder = f;
		state.view = 'folder';
		state.q = '';
		if (els.search) { els.search.value = ''; }
		root.classList.remove('is-thread-open');
		state.openId = 0;
		renderSide();
		showEmptyPane();
		loadList();
	}

	/* ---------- Thread list ---------- */

	function loadList(append) {
		if (!append) { state.page = 1; }
		var seq = ++listSeq;
		return api('list', { folder: state.folder, q: state.q, page: state.page }).then(function (d) {
			if (seq !== listSeq) { return; }
			state.threads = append ? state.threads.concat(d.threads) : d.threads;
			state.more = d.more;
			setCounts(d.counts);
			renderThreads();
		}).catch(fail);
	}

	function renderThreads() {
		clear(els.threads);
		if (!state.threads.length) {
			els.threads.appendChild(el('div', { class: 'inbox-empty', text: t.empty }));
			return;
		}
		if (state.folder === 'trash') {
			els.threads.appendChild(button(t.emptyTrash, 'inbox-btn-danger inbox-more', function () {
				if (!window.confirm(t.confirmEmpty)) { return; }
				api('empty_trash').then(function (r) { setCounts(r.counts); flash(t.saved); loadList(); }).catch(fail);
			}));
		}
		state.threads.forEach(function (th) {
			var from = th.from || (th.type === 'support' ? t.support : '');
			els.threads.appendChild(el('button', {
				type: 'button', role: 'listitem', 'data-id': th.id,
				class: 'inbox-row' + (th.unread ? ' is-unread' : '') + (th.id === state.openId ? ' is-active' : ''),
				onclick: function () { openThread(th.id); }
			}, [
				el('div', { class: 'inbox-row-top' }, [
					el('span', { class: 'inbox-row-from' }, [th.unread ? el('span', { class: 'inbox-dot', text: '\u25CF', 'aria-label': 'Unread' }) : null, from]),
					el('span', { class: 'inbox-row-when', text: short(th.when) })
				]),
				el('div', { class: 'inbox-row-subject', text: th.subject }),
				el('div', { class: 'inbox-row-preview', text: th.preview })
			]));
		});
		if (state.more) {
			els.threads.appendChild(button(t.loadMore, 'inbox-more', function () { state.page++; loadList(true); }));
		}
	}

	/* ---------- Pane ---------- */

	function paneHead(title, sub, actions) {
		var back = button('\u2190 ' + t.back, 'inbox-back', function () {
			root.classList.remove('is-thread-open');
			state.openId = 0;
			renderThreads();
		});
		return el('div', { class: 'inbox-pane-head' }, [
			el('div', {}, [back, el('h3', { class: 'inbox-pane-title', text: title }), sub ? el('div', { class: 'inbox-pane-sub', text: sub }) : null]),
			actions ? el('div', { class: 'inbox-actions' }, actions) : null
		]);
	}

	function showEmptyPane() {
		clear(els.pane);
		els.pane.appendChild(el('div', { class: 'inbox-pane-empty', text: t.selectThread }));
	}

	function openThread(id, syncFolder) {
		state.openId = id;
		state.view = 'folder';
		root.classList.add('is-thread-open');
		clear(els.pane);
		els.pane.appendChild(el('div', { class: 'inbox-pane-empty', text: t.loading }));
		api('open', { id: id }).then(function (d) {
			if (state.openId !== id) { return; }
			state.thread = d.thread;
			setCounts(d.counts);
			if (syncFolder && ['inbox', 'requests', 'archived', 'trash'].indexOf(d.thread.folder) !== -1) {
				state.folder = d.thread.folder;
				renderSide();
				loadList();
			}
			renderThread(d);
			var row = els.threads.querySelector('[data-id="' + id + '"]');
			if (row) { row.classList.remove('is-unread'); }
		}).catch(function (e) {
			clear(els.pane);
			els.pane.appendChild(paneHead(t.error));
			els.pane.appendChild(el('div', { class: 'inbox-pane-empty', text: e.message }));
		});
	}

	function renderThread(d) {
		var th = d.thread;
		var names = th.others.map(function (o) { return o.email ? o.label + ' (' + o.email + ')' : o.label; }).join(', ');
		var sub = th.type === 'broadcast' ? t.announcement : names;
		var actions = [];

		function act(label, cls, fn) { actions.push(button(label, cls, fn)); }
		function move(to) {
			return function () {
				api('move', { id: th.id, to: to }).then(function (r) {
					setCounts(r.counts);
					root.classList.remove('is-thread-open');
					state.openId = 0;
					showEmptyPane();
					loadList();
				}).catch(fail);
			};
		}

		if (th.folder === 'requests') { act(t.accept, '', move('inbox')); }
		if (th.folder === 'inbox' || th.folder === 'requests') { act(t.archive, '', move('archived')); }
		if (th.folder === 'archived') { act(t.unarchive, '', move('inbox')); }
		if (th.folder === 'trash') {
			act(t.restore, '', move('inbox'));
			act(t.deleteForever, 'inbox-btn-danger', function () { if (window.confirm(t.confirmDelete)) { move('deleted')(); } });
		} else {
			act(t.delete, '', move('trash'));
			act(t.markUnread, '', function () {
				api('unread', { id: th.id }).then(function (r) {
					setCounts(r.counts);
					root.classList.remove('is-thread-open');
					state.openId = 0;
					loadList();
				}).catch(fail);
			});
		}
		if (th.blockable) {
			['block', 'spam'].forEach(function (reason) {
				act(reason === 'block' ? t.block : t.spam, 'inbox-btn-danger', function () {
					if (!window.confirm(t.confirmBlock)) { return; }
					api('block', { id: th.id, reason: reason }).then(function (r) {
						state.blocks = r.blocks;
						setCounts(r.counts);
						root.classList.remove('is-thread-open');
						state.openId = 0;
						showEmptyPane();
						loadList();
					}).catch(fail);
				});
			});
		}
		if (th.is_staff) {
			var closing = th.status !== 'closed';
			act(closing ? t.closeThread : t.reopenThread, '', function () {
				api('status', { id: th.id, status: closing ? 'closed' : 'open' }).then(function () { openThread(th.id); }).catch(fail);
			});
		}

		clear(els.pane);
		els.pane.appendChild(paneHead(th.subject, sub, actions));

		var list = el('div', { class: 'inbox-messages' });
		d.messages.forEach(function (m) {
			list.appendChild(el('div', { class: 'inbox-msg' + (m.mine ? ' is-mine' : '') }, [
				el('div', { class: 'inbox-msg-meta', text: (m.mine ? t.you : m.author) + ' \u00B7 ' + full(m.when) }),
				el('div', { class: 'inbox-msg-body', text: m.body })
			]));
		});
		els.pane.appendChild(list);
		list.scrollTop = list.scrollHeight;

		if (!th.can_reply) {
			els.pane.appendChild(el('div', { class: 'inbox-pane-empty', text: th.type === 'broadcast' ? t.noReply : t.closedNote }));
			return;
		}
		var box = el('textarea', { rows: '2', maxlength: '5000', placeholder: t.reply, 'aria-label': t.reply });
		var send = button(t.send, 'inbox-btn-primary', function () {
			var body = box.value.trim();
			if (!body) { return; }
			send.disabled = true;
			api('reply', { id: th.id, body: body }).then(function () {
				openThread(th.id);
				loadList();
			}).catch(function (e) { send.disabled = false; fail(e); });
		});
		box.addEventListener('keydown', function (e) {
			if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { send.click(); }
		});
		els.pane.appendChild(el('div', { class: 'inbox-reply' }, [box, send]));
	}

	/* ---------- Compose ---------- */

	function showCompose(prefill) {
		state.openId = 0;
		state.view = 'compose';
		root.classList.add('is-thread-open');
		renderThreads();

		var to = prefill && prefill.to ? { id: prefill.to, label: prefill.label } : null;
		var toBox = el('div');
		var subject = el('input', { type: 'text', maxlength: '190', value: (prefill && prefill.subject) || '' });
		var body = el('textarea', { rows: '6', maxlength: '5000' });
		var timer;

		function drawTo() {
			clear(toBox);
			if (to) {
				toBox.appendChild(el('span', { class: 'inbox-chip' }, [
					to.label,
					state.canSearch ? el('button', { type: 'button', class: 'inbox-btn', text: '\u00D7', 'aria-label': t.cancel, onclick: function () { to = null; drawTo(); } }) : null
				]));
				return;
			}
			if (!state.canSearch) {
				toBox.appendChild(el('div', { class: 'inbox-pane-sub', text: t.noSearch }));
				return;
			}
			var results = el('div', { class: 'inbox-results', hidden: true });
			var input = el('input', {
				type: 'search', placeholder: t.findPerson, 'aria-label': t.findPerson, autocomplete: 'off',
				oninput: function (e) {
					clearTimeout(timer);
					var q = e.target.value.trim();
					if (q.length < 2) { results.hidden = true; return; }
					timer = setTimeout(function () {
						api('users', { q: q }).then(function (r) {
							clear(results);
							results.hidden = !r.users.length;
							r.users.forEach(function (u) {
								results.appendChild(el('button', { type: 'button', text: u.name, onclick: function () { to = { id: u.id, label: u.name }; drawTo(); } }));
							});
						}).catch(fail);
					}, 300);
				}
			});
			toBox.appendChild(input);
			toBox.appendChild(results);
		}
		drawTo();

		var send = button(t.send, 'inbox-btn-primary', function () {
			if (!to) { flash(t.noSearch, true); return; }
			if (!body.value.trim()) { return; }
			send.disabled = true;
			api('compose', { to: to.id, subject: subject.value.trim(), body: body.value.trim() }).then(function (r) {
				flash(t.sentOk);
				state.folder = 'sent';
				renderSide();
				loadList();
				openThread(r.id);
			}).catch(function (e) { send.disabled = false; fail(e); });
		});

		clear(els.pane);
		els.pane.appendChild(paneHead(t.newMessage));
		els.pane.appendChild(el('div', { class: 'inbox-pane-body' }, [
			el('label', {}, [t.to, toBox]),
			el('label', {}, [t.subject, subject]),
			el('label', {}, [t.message, body]),
			el('div', { class: 'inbox-actions' }, [send, button(t.cancel, '', function () { root.classList.remove('is-thread-open'); showEmptyPane(); })])
		]));
	}

	/* ---------- Settings ---------- */

	function showSettings() {
		state.openId = 0;
		state.view = 'settings';
		root.classList.add('is-thread-open');
		renderSide();
		renderThreads();

		function save() {
			api('prefs', { accept_guests: state.prefs.accept_guests ? 1 : 0, email_notify: state.prefs.email_notify ? 1 : 0 })
				.then(function () { flash(t.saved); }).catch(fail);
		}
		function check(key, label, enabled, offNote) {
			var box = el('input', {
				type: 'checkbox', checked: state.prefs[key] && enabled, disabled: !enabled,
				onchange: function (e) { state.prefs[key] = e.target.checked; save(); }
			});
			if (box.checked !== true) { box.checked = !!(state.prefs[key] && enabled); }
			return el('label', {}, [box, el('span', {}, [label, enabled ? null : el('div', { class: 'inbox-pane-sub', text: offNote })])]);
		}

		var blockedBox = el('div');
		function drawBlocked() {
			clear(blockedBox);
			if (!state.blocks.length) {
				blockedBox.appendChild(el('div', { class: 'inbox-pane-sub', text: t.noBlocked }));
				return;
			}
			state.blocks.forEach(function (b) {
				blockedBox.appendChild(el('div', { class: 'inbox-blocked' }, [
					el('span', { text: b.label }),
					button(t.unblock, '', function () {
						api('unblock', { block_id: b.id }).then(function (r) { state.blocks = r.blocks; drawBlocked(); }).catch(fail);
					})
				]));
			});
		}
		drawBlocked();

		clear(els.pane);
		els.pane.appendChild(paneHead(t.settings));
		els.pane.appendChild(el('div', { class: 'inbox-pane-body' }, [
			el('div', { class: 'inbox-checks' }, [
				check('accept_guests', t.acceptGuests, state.prefs.guests_enabled, t.acceptGuestsOff),
				check('email_notify', t.emailNotify, state.prefs.emails_enabled, t.emailNotifyOff)
			]),
			el('h4', { text: t.blocked }),
			blockedBox,
			null
		]));
	}

	/* ---------- Start ---------- */

	api('init').then(function (d) {
		state.counts = d.counts;
		state.prefs = d.prefs;
		state.canSearch = d.can_search;
		state.blocks = d.blocks;
		build();
		loadList();
		if (cfg.compose && cfg.compose.to) { showCompose(cfg.compose); }
		else if (cfg.open) { openThread(cfg.open, true); }

		// Light polling: refresh the first page of the current folder every minute.
		setInterval(function () {
			if (!document.hidden && state.page === 1 && state.view !== 'compose' && !state.q) { loadList(); }
		}, 60000);
	}).catch(function (e) {
		clear(root);
		root.appendChild(el('div', { class: 'inbox-pane-empty', text: e.message }));
	});
})();
