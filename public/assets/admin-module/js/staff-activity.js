/*
 * The activity button of the admin and the partner portals (App\StaffActivity, partials/staff-activity).
 *
 * One tab asks, the others listen: colleagues keep many tabs open all day and the server is small. A tab
 * that already has the answer is told "same". What is urgent rings on any page until somebody takes it.
 */
(function () {
    'use strict';
    var C = window.SA_CFG, root = document.querySelector('[data-sa]');
    if (!C || !root || window.StaffActivity) return;
    // A page inside a tab of a workspace (admin, portals): the workspace itself has the button.
    if (window.__edFramed || document.documentElement.classList.contains('pi-framed')) { root.remove(); return; }

    var T = C.t, KEY = 'sa.' + C.panel + '.' + C.who + '.', ME = Math.random().toString(36).slice(2);
    var data = null, offset = 0, open = false, fails = 0, stopped = false, picks = {}, drafts = {}, busy = {}, silencedUntil = 0, timer = null;

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; }); }
    function get(store, k, d) { try { var v = window[store].getItem(KEY + k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } }
    function put(store, k, v) { try { window[store].setItem(KEY + k, JSON.stringify(v)); } catch (e) {} }
    function now() { return Date.now() + offset; }
    function all() { return data ? [].concat(data.groups.now, data.groups.progress, data.groups.later) : []; }
    function find(id) { return all().filter(function (l) { return l.id === id; })[0]; }

    /* ------------------------------------------------------------ the button and the panel */
    root.innerHTML =
        '<button type="button" class="sa-fab" data-sa-open aria-haspopup="dialog" aria-expanded="false" title="' + esc(T.title) + '"><i class="bi bi-lightning-charge-fill" aria-hidden="true"></i><b></b><span></span></button>' +
        '<div class="sa-shade" data-sa-close hidden></div>' +
        '<section class="sa-panel" role="dialog" aria-label="' + esc(T.title) + '" tabindex="-1" hidden>' +
        '<div class="sa-head"><h2>' + esc(T.title) + '</h2><button type="button" data-sa-sound></button><button type="button" data-sa-close title="' + esc(T.close) + '" aria-label="' + esc(T.close) + '"><i class="bi bi-x-lg"></i></button></div>' +
        '<div class="sa-body"></div><div class="sa-ask" hidden><div class="sa-chips"></div><form><input type="text" maxlength="300" autocomplete="off" enterkeyhint="send" placeholder="' + esc(T.askHint) + '" aria-label="' + esc(T.ask) + '"><button type="submit" title="' + esc(T.ask) + '" aria-label="' + esc(T.ask) + '"><i class="bi bi-send-fill" aria-hidden="true"></i></button></form></div></section><div class="sa-said" role="status" aria-live="polite"></div>';
    var fab = root.querySelector('.sa-fab'), panel = root.querySelector('.sa-panel'), shade = root.querySelector('.sa-shade'), body = root.querySelector('.sa-body'), said = root.querySelector('.sa-said');
    var opener = null;

    function show(on) {
        if (on === open) return;
        open = on;
        panel.hidden = !on; shade.hidden = !on;
        fab.setAttribute('aria-expanded', on ? 'true' : 'false');
        if (on) {
            // Looking at it: quiet for a minute.
            silencedUntil = Date.now() + 60000; ring();
            opener = document.activeElement;
            draw(); panel.focus({preventScroll: true}); offer();
            if (!C.board) load(); else if (window.SA_REFRESH) window.SA_REFRESH();
        } else if (opener && opener.focus) opener.focus({preventScroll: true});
    }

    function clock(ms) {
        var s = Math.max(0, Math.round(ms / 1000));
        if (s < 3600) return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
        return span(ms);
    }
    function span(ms) {
        var m = Math.max(0, Math.floor(ms / 60000));
        if (m < 60) return m + ' ' + T.min;
        if (m < 48 * 60) return Math.floor(m / 60) + ' h' + (m < 600 && m % 60 ? ' ' + String(m % 60).padStart(2, '0') : '');
        return Math.floor(m / 1440) + ' ' + (document.documentElement.lang.slice(0, 2) === 'fr' ? 'j' : 'd');
    }
    function side(l) {
        if (l.count) return '<span class="sa-count">' + l.count + '</span>' + (l.tag ? '<small>' + esc(l.tag) + '</small>' : '');
        if (l.by) {
            var left = new Date(l.by).getTime() - now();
            return left > 0 ? esc(clock(left)) + '<small>' + esc(l.by_text || '') + '</small>' : esc(span(-left)) + '<small>' + esc(T.overdue) + '</small>';
        }
        return l.since ? esc(span(now() - new Date(l.since).getTime())) + '<small>' + esc(T.ago) + '</small>' : '';
    }
    function hot(l) { return !!l.by && new Date(l.by).getTime() - now() < 90000; }

    function buttons(l) {
        var html = (l.actions || []).map(function (a, i) {
            if (a.tel) return '<a href="tel:' + esc(a.tel) + '"><i class="bi bi-telephone"></i>' + esc(a.label) + '</a>';
            if (a.href) return '<a href="' + esc(a.href) + '" data-sa-go>' + esc(a.label) + '</a>';
            if (a.write) {
                var list = 'sa-q-' + String(l.id).replace(/[^A-Za-z0-9_-]/g, '-');
                return '<form class="sa-write" data-sa-write="' + i + '" data-id="' + esc(l.id) + '"><input type="text" maxlength="900" autocomplete="off" list="' + list + '" value="' + esc(drafts[l.id] || '') + '" placeholder="' + esc(a.write.hint) + '" aria-label="' + esc(a.write.hint) + '"' + (busy[l.id] ? ' disabled' : '') + '>' +
                    '<datalist id="' + list + '">' + (a.write.quick || []).map(function (q) { return '<option value="' + esc(q) + '"></option>'; }).join('') + '</datalist>' +
                    '<button type="submit" class="is-main"' + (busy[l.id] ? ' disabled' : '') + '>' + esc(a.label) + '</button></form>';
            }
            var pick = '';
            if (a.pick) {
                var chosen = picks[l.id] || a.pick.value;
                pick = '<select data-sa-pick="' + esc(l.id) + '" aria-label="' + esc(a.label) + '">' + a.pick.options.map(function (o) {
                    return '<option value="' + esc(o.v) + '"' + (String(o.v) === String(chosen) ? ' selected' : '') + '>' + esc(o.t) + '</option>';
                }).join('') + '</select>';
            }
            return '<button type="button" class="' + (a.main ? 'is-main' : '') + '" data-sa-act="' + i + '" data-id="' + esc(l.id) + '"' + (busy[l.id] ? ' disabled' : '') + '>' + esc(a.label) + '</button>' + pick;
        }).join('');
        if (l.taken) {
            html += l.taken.mine
                ? '<span class="sa-who"><i class="bi bi-person-check"></i>' + esc(T.mine) + '</span><button type="button" class="sa-take" data-sa-take="0" data-id="' + esc(l.id) + '">' + esc(T.drop) + '</button>'
                : '<span class="sa-who"><i class="bi bi-person-check"></i>' + esc(T.theirs.replace('{name}', l.taken.by)) + '</span><button type="button" class="sa-take" data-sa-take="2" data-id="' + esc(l.id) + '">' + esc(T.over) + '</button>';
        } else if (l.can_take) {
            html += '<button type="button" class="sa-take" data-sa-take="1" data-id="' + esc(l.id) + '"><i class="bi bi-hand-index-thumb"></i>' + esc(T.take) + '</button>';
        }
        return html ? '<div class="sa-do">' + html + '</div>' : '';
    }
    function row(l, group) {
        var ringing = data.ring.indexOf(l.id) >= 0;
        var title = l.url ? '<a class="sa-title" href="' + esc(l.url) + '" data-sa-go>' + esc(l.title) + '</a>' : '<span class="sa-title">' + esc(l.title) + '</span>';
        var text = [l.money_text, l.text].filter(Boolean).join(' · ');
        return '<div class="sa-line' + (group === 'now' ? ' is-now' : '') + (ringing ? ' is-ringing' : '') + '"><i class="bi ' + esc(l.icon) + '" aria-hidden="true"></i>' + title +
            '<div class="sa-side' + (hot(l) ? ' is-hot' : '') + '" data-sa-time="' + esc(l.id) + '">' + side(l) + '</div>' +
            (text ? '<div class="sa-text">' + esc(text) + '</div>' : '') + buttons(l) + '</div>';
    }
    function draw() {
        paintButton();
        if (!open) return;
        // Somebody is choosing in a list or writing an answer: not from under their finger.
        if (document.activeElement && /^(SELECT|INPUT)$/.test(document.activeElement.tagName) && body.contains(document.activeElement)) return;
        if (!data) { body.innerHTML = '<div class="sa-clear"><span class="spinner-border spinner-border-sm" role="status"></span></div>'; return; }
        var had = document.activeElement && body.contains(document.activeElement) ? [].indexOf.call(body.querySelectorAll('a,button'), document.activeElement) : -1;
        var html = answerHtml();
        if (fails > 1) html += '<div class="sa-note is-off"><span><i class="bi bi-wifi-off"></i> ' + esc(T.offline) + '</span></div>';
        if (data.gap) html += '<div class="sa-note is-off"><span><i class="bi bi-exclamation-triangle"></i> ' + esc(T.gap) + '</span></div>';
        if (data.ring.length && !muted() && !awake()) html += '<div class="sa-note"><span>' + esc(T.soundAsk) + '</span><span class="sa-do" style="margin:0"><button type="button" class="is-main" data-sa-wake>' + esc(T.turnOn) + '</button></span></div>';
        var hidden = get('localStorage', 'hidden', []);
        var tips = (data.tips || []).filter(function (t) { return hidden.indexOf(t.id) < 0; });
        [['now', T.now], ['progress', T.progress], ['later', T.later]].forEach(function (g) {
            var above = answer && !answer.waiting ? answer.lines : []; // already under the answer
            var rows = data.groups[g[0]].filter(function (l) { return above.indexOf(l.id) < 0; });
            if (g[0] === 'progress' && tips.length) html += tips.map(tipHtml).join('');
            if (!rows.length) return;
            html += '<div class="sa-group"><span>' + esc(g[1]) + '</span><small>' + rows.length + '</small></div>' + rows.map(function (l) { return row(l, g[0]); }).join('');
        });
        if (!all().length && !data.gap) html = html + '<div class="sa-clear"><i class="bi bi-check2-circle"></i><b>' + esc(T.clear) + '</b>' + esc(T.clearText) + '</div>';
        var top = body.scrollTop;
        body.innerHTML = html;
        body.scrollTop = top;
        if (had >= 0) { var again = body.querySelectorAll('a,button')[had]; (again || panel).focus({preventScroll: true}); }
        paintSound();
    }
    function tipHtml(t) {
        var act = (t.actions || []).map(function (a, i) {
            return a.tel ? '<a href="tel:' + esc(a.tel) + '"><i class="bi bi-telephone"></i>' + esc(a.label) + '</a>' : '<button type="button" class="is-main" data-sa-act="' + i + '" data-id="' + esc(t.id) + '" data-tip="1"' + (busy[t.id] ? ' disabled' : '') + '>' + esc(a.label) + '</button>';
        }).join('') + (t.url ? '<a href="' + esc(t.url) + '" data-sa-go>' + esc(T.open) + '</a>' : '');
        return '<div class="sa-tip"><i class="bi ' + esc(t.icon) + '" aria-hidden="true"></i><div><b>' + esc(T.noticed) + '.</b> ' + esc(t.text) + (act ? '<div class="sa-do">' + act + '</div>' : '') + '</div>' +
            '<button type="button" data-sa-hide="' + esc(t.id) + '" title="' + esc(T.hide) + '" aria-label="' + esc(T.hide) + '"><i class="bi bi-x"></i></button></div>';
    }
    function paintButton() {
        if (!data) return;
        var n = data.count;
        fab.querySelector('b').textContent = n ? (n > 99 ? '99+' : n) : '';
        fab.setAttribute('aria-label', T.title + (n ? ': ' + T.need.replace('{n}', n) : ''));
        fab.classList.toggle('is-ringing', data.ring.length > 0);
        // The admin's own bars say the same number.
        var total = data.total == null ? n : data.total;
        document.querySelectorAll('[data-sa-total]').forEach(function (el) {
            var says = el.querySelector('[data-sa-says]');
            if (says) says.textContent = total ? T.lookAt.replace('{count}', total) : T.nothing;
            el.classList.toggle('has', total > 0);
        });
        document.querySelectorAll('[data-sa-now]').forEach(function (el) { el.textContent = n > 99 ? '99+' : n; el.hidden = !n; });
        tick();
    }
    function tick() {
        if (!data) return;
        var first = data.ring.map(find).filter(function (l) { return l && l.by; }).map(function (l) { return new Date(l.by).getTime() - now(); }).sort(function (a, b) { return a - b; })[0];
        fab.querySelector('span').textContent = first > 0 && first < 3600000 ? clock(first) : '';
        if (!open) return;
        root.querySelectorAll('[data-sa-time]').forEach(function (el) {
            var l = find(el.dataset.saTime);
            if (l) { el.innerHTML = side(l); el.classList.toggle('is-hot', hot(l)); }
        });
    }
    setInterval(function () { if (!document.hidden) tick(); }, 1000);

    /* ------------------------------------------------------------ sound */
    var ctx = null, loop = null, quiet = C.board && !C.rings;
    function muted() { return get('localStorage', 'mute', false); }
    function awake() { return !!ctx && ctx.state === 'running'; }
    function wake() { try { ctx = ctx || new (window.AudioContext || window.webkitAudioContext)(); ctx.resume(); } catch (e) {} }
    document.addEventListener('pointerdown', function () { if (!awake()) wake(); });
    document.addEventListener('keydown', function () { if (!awake()) wake(); });
    function beep(tones) {
        if (!awake() || muted()) return;
        tones.forEach(function (hz, i) {
            var at = ctx.currentTime + i * .2, o = ctx.createOscillator(), g = ctx.createGain();
            o.type = 'triangle'; o.frequency.value = hz;
            g.gain.setValueAtTime(.0001, at); g.gain.exponentialRampToValueAtTime(.4, at + .02); g.gain.exponentialRampToValueAtTime(.0001, at + .18);
            o.connect(g).connect(ctx.destination); o.start(at); o.stop(at + .2);
        });
        if (navigator.vibrate) { try { navigator.vibrate([200, 100, 200]); } catch (e) {} }
    }
    /* Rings in one tab only: the one that asks. The orders board has its own sound for new orders. */
    function ring() {
        var on = !!data && data.ring.length > 0 && !quiet && holds() && Date.now() > silencedUntil;
        if (on && !loop) { beep([880, 1320, 880]); loop = setInterval(function () { if (Date.now() > silencedUntil) beep([880, 1320, 880]); }, 2200); }
        if (!on && loop) { clearInterval(loop); loop = null; }
    }
    function chimes() {
        var heard = get('localStorage', 'heard', null), ids = data.ring.concat(data.chime);
        var fresh = heard === null ? [] : ids.filter(function (id) { return heard.indexOf(id) < 0; });
        put('localStorage', 'heard', ids.concat((heard || []).filter(function (id) { return ids.indexOf(id) < 0; })).slice(0, 200));
        if (!fresh.length || (!holds() && !C.board)) return;
        var lines = fresh.map(find).filter(Boolean);
        if (!lines.length) return;
        said.textContent = lines[0].title;
        if (quiet && fresh.every(function (id) { return data.ring.indexOf(id) >= 0; })) return;
        beep([660, 990]);
        if (document.hidden && 'Notification' in window && Notification.permission === 'granted') {
            try { new Notification(lines[0].title, {body: lines[0].text || '', tag: 'sa-' + lines[0].id}); } catch (e) {}
        }
    }
    function paintSound() {
        var b = root.querySelector('[data-sa-sound]'), off = muted();
        b.innerHTML = '<i class="bi ' + (off ? 'bi-volume-mute' : 'bi-volume-up') + '"></i>';
        b.title = off ? T.soundOff : T.soundOn; b.setAttribute('aria-label', b.title); b.setAttribute('aria-pressed', off ? 'false' : 'true');
    }
    paintSound();

    /* ------------------------------------------------------------ one tab asks, the others listen */
    var wire = null;
    try { wire = new BroadcastChannel('sa.' + C.panel + '.' + C.who); } catch (e) {}
    if (wire) wire.onmessage = function (e) {
        var m = e.data || {};
        if (m.what === 'lines') take(m.data, false);
        if (m.what === 'hello' && data && holds()) wire.postMessage({what: 'lines', data: data});
        if (m.what === 'again' && holds() && !C.board) load(true);
    };
    function lease() { return get('localStorage', 'lease', null); }
    function holds() { var l = lease(); return !!l && l.id === ME && l.until > Date.now(); }
    function mayAsk() {
        var l = lease();
        // Nobody else, or a tab in the background while this one is looked at.
        return !wire || !l || l.id === ME || l.until < Date.now() || (l.hidden && !document.hidden);
    }
    function hold(ms) { put('localStorage', 'lease', {id: ME, until: Date.now() + ms, hidden: document.hidden}); }
    window.addEventListener('pagehide', function () { if (holds()) { try { localStorage.removeItem(KEY + 'lease'); } catch (e) {} } });

    function pause() {
        if (document.hidden) return 30000;
        // Something is moving: closer together. A quiet hour: further apart.
        return data && (data.groups.now.length || data.groups.progress.length) ? 12000 : 20000;
    }
    function plan(ms) { clearTimeout(timer); if (!stopped && !C.board) timer = setTimeout(load, ms || pause()); }

    function load(fresh) {
        if (stopped || C.board) return Promise.resolve();
        if (fresh !== true && !mayAsk()) { plan(); return Promise.resolve(); }
        hold(pause() + 20000);
        clearTimeout(timer);
        return fetch(C.feed + '?v=' + encodeURIComponent(data ? data.v : '') + (fresh === true ? '&fresh=1' : ''), {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin', cache: 'no-store'})
            .then(function (r) {
                // Signed out, or no longer allowed: the page itself says so at the next click.
                if (r.status === 401 || r.status === 403 || r.status === 419 || r.redirected) { gone(); throw new Error('out'); }
                if (!r.ok) throw new Error('busy');
                return r.json();
            })
            .then(function (d) { fails = 0; take(d, true); })
            .catch(function () { fails++; if (fails === 2) draw(); })
            .finally(function () { plan(fails ? Math.min(120000, 12000 * Math.pow(2, fails)) : 0); });
    }

    /* No answer from here any more: pages that lean on it go back to asking by themselves. */
    function gone() { stopped = true; if (loop) { clearInterval(loop); loop = null; } window.StaffActivity = null; }

    function take(d, tell) {
        if (!d) return;
        if (d.off) { gone(); root.remove(); return; }
        offset = new Date(d.time).getTime() - Date.now();
        if (d.same) { if (data) { ring(); if (open && fails === 0) tick(); } return; }
        data = d;
        put('sessionStorage', 'last', {at: Date.now(), data: d});
        if (tell && wire) wire.postMessage({what: 'lines', data: d});
        chimes(); ring(); draw();
        document.dispatchEvent(new CustomEvent('sa:lines', {detail: d}));
    }

    /* ------------------------------------------------------------ Ask E-Ride */
    var ask = root.querySelector('.sa-ask'), answer = null, asked = 0;
    /* The questions this person can ask: read once, when the panel is first opened. */
    function offer() {
        var kept = get('sessionStorage', 'offer', null);
        if (kept && Date.now() - kept.at < 600000) return paintAsk(kept.d);
        fetch(C.ask, {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin', cache: 'no-store'})
            .then(function (r) { if (!r.ok || r.redirected) throw new Error('no'); return r.json(); })
            .then(function (d) { put('sessionStorage', 'offer', {at: Date.now(), d: d}); paintAsk(d); }).catch(function () {});
    }
    function paintAsk(d) {
        ask.querySelector('.sa-chips').innerHTML = d.quick.map(function (q) { return '<button type="button" data-sa-ask="' + esc(q.id) + '">' + esc(q.label) + '</button>'; }).join('');
        ask.querySelector('form').hidden = !d.free;
        ask.hidden = !d.quick.length && !d.free;
    }
    function question(sent, words) {
        var mine = ++asked, stop = window.AbortController ? new AbortController() : null, late = setTimeout(function () { if (stop) stop.abort(); }, 45000);
        if (answer && !answer.waiting && sent.question) sent.before = {q: answer.q, a: answer.reply};
        answer = {q: words, waiting: true, lines: [], pages: []};
        paintAnswer();
        fetch(C.ask, {method: 'POST', credentials: 'same-origin', signal: stop ? stop.signal : undefined, headers: {'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, body: JSON.stringify(sent)})
            .then(function (r) { if (!r.ok || r.redirected) throw new Error(r.redirected || r.status === 401 || r.status === 419 ? 'out' : r.status === 429 ? 'many' : 'no'); return r.json(); })
            .then(function (d) { if (mine === asked && answer) { answer = d; said.textContent = d.reply; } })
            .catch(function (e) { if (mine === asked && answer) answer = {q: words, reply: {out: T.askOut, many: T.askMany}[e.message] || T.askFailed, lines: [], pages: [], failed: true}; })
            .finally(function () { clearTimeout(late); if (mine === asked) paintAnswer(); });
    }
    function paintAnswer() {
        ask.querySelector('form button').disabled = !!(answer && answer.waiting);
        draw(); body.scrollTop = 0;
    }
    function answerHtml() {
        if (!answer) return '';
        var html = '<div class="sa-answer"><div class="sa-q"><b>' + esc(answer.q) + '</b><button type="button" data-sa-back title="' + esc(T.back) + '" aria-label="' + esc(T.back) + '"><i class="bi bi-x"></i></button></div>';
        if (answer.waiting) return html + '<p class="sa-wait"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ' + esc(T.asking) + '</p></div>';
        html += '<p>' + esc(answer.reply) + '</p>' + (answer.pages.length ? '<div class="sa-do">' + answer.pages.map(function (p) { return '<a href="' + esc(p.url) + '" data-sa-go>' + esc(p.label) + '</a>'; }).join('') + '</div>' : '') + '</div>';
        ['now', 'progress', 'later'].forEach(function (g) {
            html += data.groups[g].filter(function (l) { return answer.lines.indexOf(l.id) >= 0; }).map(function (l) { return row(l, g); }).join('');
        });
        return html;
    }
    ask.addEventListener('click', function (e) {
        var b = e.target.closest('[data-sa-ask]');
        if (b && !(answer && answer.waiting)) question({quick: b.dataset.saAsk}, b.textContent);
    });
    ask.querySelector('form').addEventListener('submit', function (e) {
        e.preventDefault();
        var f = this.querySelector('input'), words = f.value.trim();
        if (!words || (answer && answer.waiting)) return f.focus();
        f.value = '';
        question({question: words}, words);
    });

    /* ------------------------------------------------------------ doing */
    function post(url, sent) {
        return fetch(url, {method: 'POST', credentials: 'same-origin', headers: {'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, body: JSON.stringify(sent || {})})
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { d._ok = r.ok && d.ok !== false; return d; }); });
    }
    function say(text) {
        said.textContent = text;
        var toast = window.partnerToast || window.hotelToast || window.busToast;
        if (toast) return toast(text);
        if (window.toastr) return window.toastr.info(text);
    }
    function again() {
        if (C.board) { if (window.SA_REFRESH) window.SA_REFRESH(); return; }
        load(true);
    }
    function run(l, a, isTip) {
        var sent = {};
        for (var k in a.body || {}) sent[k] = a.body[k];
        if (a.write) sent[a.write.name] = (drafts[l.id] || '').trim();
        if (a.pick) sent[a.pick.name] = isNaN(picks[l.id] || a.pick.value) ? (picks[l.id] || a.pick.value) : Number(picks[l.id] || a.pick.value);
        busy[l.id] = true; silencedUntil = Date.now() + 5000; ring(); draw();
        post(a.url, sent).then(function (d) {
            say(d._ok ? T.done : (d.message || T.failed));
            if (d._ok && isTip) hideTip(l.id);
            if (d._ok) delete drafts[l.id];
        }).catch(function () { say(T.failed); }).finally(function () { delete busy[l.id]; again(); draw(); });
    }
    function hideTip(id) {
        var h = get('localStorage', 'hidden', []);
        put('localStorage', 'hidden', [id].concat(h).slice(0, 60)); draw();
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-sa-open]');
        if (b) { e.preventDefault(); show(!open); }
    });
    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-sa-close],[data-sa-act],[data-sa-take],[data-sa-hide],[data-sa-sound],[data-sa-wake],[data-sa-go],[data-sa-back]');
        if (!b) return;
        var d = b.dataset;
        if ('saClose' in d) return show(false);
        if ('saBack' in d) { asked++; answer = null; return paintAnswer(); }
        if ('saSound' in d) { put('localStorage', 'mute', !muted()); wake(); paintSound(); if (!muted()) setTimeout(function () { beep([660, 990]); }, 60); return; }
        if ('saWake' in d) { wake(); if ('Notification' in window && Notification.permission === 'default') Notification.requestPermission(); setTimeout(draw, 200); return; }
        if ('saHide' in d) return hideTip(d.saHide);
        if ('saGo' in d) {
            if (e.ctrlKey || e.metaKey || e.shiftKey) return;
            // In the admin workspace a page opens in its own tab, and the others stay.
            if (window.ED_DESK && window.ED_DESK.open) { e.preventDefault(); window.ED_DESK.open(b.href); }
            show(false);
            return;
        }
        if ('saAct' in d) {
            var from = d.tip ? (data.tips || []).filter(function (t) { return t.id === d.id; })[0] : find(d.id);
            if (from && !busy[d.id]) run(from, from.actions[+d.saAct], !!d.tip);
            return;
        }
        if ('saTake' in d) {
            b.disabled = true;
            post(C.claim, {item: d.id, on: d.saTake !== '0', over: d.saTake === '2'}).then(function (r) { if (!r._ok) say(r.message || T.failed); }).catch(function () { say(T.failed); }).finally(again);
        }
    });
    root.addEventListener('input', function (e) { var f = e.target.closest('[data-sa-write]'); if (f) drafts[f.dataset.id] = e.target.value; });
    root.addEventListener('submit', function (e) {
        var f = e.target.closest('[data-sa-write]');
        if (!f) return;
        e.preventDefault();
        var l = find(f.dataset.id), field = f.querySelector('input');
        drafts[f.dataset.id] = field.value;
        if (!l || busy[l.id]) return;
        if (!field.value.trim()) return field.focus();
        field.blur();
        run(l, l.actions[+f.dataset.saWrite], false);
    });
    root.addEventListener('change', function (e) { if (e.target.dataset.saPick) { picks[e.target.dataset.saPick] = e.target.value; e.target.blur(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && open) { e.stopPropagation(); show(false); } });
    document.addEventListener('mousedown', function (e) { if (open && !root.contains(e.target) && !(e.target.closest && e.target.closest('[data-sa-open]')) && window.innerWidth >= 900) show(false); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden && !C.board) { if (mayAsk()) load(); } else if (holds()) hold(50000); });
    window.addEventListener('online', function () { fails = 0; load(); });

    window.StaffActivity = {
        /* The orders board reads its own feed and hands the lines over. */
        feed: function (d) { hold(28000); fails = 0; take(d, true); },
        version: function () { return data ? data.v : ''; },
        /* The last answer, for a page that shows part of it by itself (the paper sheet alarm). */
        last: function () { return data; },
        failing: function () { return fails > 1; },
        /* The page that asks for this window got no answer. */
        failed: function () { fails++; if (fails === 2) draw(); },
        refresh: again,
        taken: function (id) { var l = find(id); return l && l.taken ? l.taken : null; },
        open: function () { show(true); }
    };

    // The next page of the same tab starts with what the last one knew.
    var last = get('sessionStorage', 'last', null);
    if (last && last.data && Date.now() - last.at < 60000) take(last.data, false);
    if (!C.board) {
        if (last && Date.now() - last.at < 6000) plan(6000);
        else if (mayAsk()) setTimeout(load, 250);
        else { wire.postMessage({what: 'hello'}); setTimeout(function () { if (!data) load(true); }, 900); plan(); }
    }
})();
