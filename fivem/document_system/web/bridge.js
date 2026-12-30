/*
 * Seiten im Tablet ohne Webserver.
 * page.html?_s=index&p=patients steht für index.php?p=patients. Dieses Skript holt den Inhalt über den Spielserver,
 * schreibt ihn in den Rahmen und fängt danach alles ab, was sonst zu einem Webserver ginge: Formulare, fetch(), Bilder.
 * Es läuft je Seite zweimal: einmal in page.html (holen) und einmal in der geschriebenen Seite (abfangen).
 */
(function () {
    'use strict';
    if (window.SAMSLocal) { window.SAMSLocal.hook(); return; }

    var RES = location.hostname.replace(/^cfx-nui-/, '');
    var nativeFetch = window.fetch.bind(window);
    // Zustand dieses Rahmens über Seitenwechsel hinweg: {back: letzte Seite im System, page: fertige Antwort nach dem Absenden}
    var frame = {};
    try { frame = JSON.parse(window.name) || {}; } catch (e) { /* leer */ }
    var keep = function () { window.name = JSON.stringify(frame); };

    // -------------------------------------------------------------- Adressen

    /** index.php?… oder page.html?_s=index&… → {s, q, hash}; null = keine Seite des Systems */
    function parse(u) {
        var a;
        try { a = new URL(u, location.href); } catch (e) { return null; }
        if (a.origin !== location.origin) { return null; }
        var file = a.pathname.split('/').pop(), m = /^([a-z]+)\.php$/.exec(file), own = {};
        var q = a.search.slice(1).split('&').filter(function (part) {
            var x = /^_([sn])=(.*)$/.exec(part);
            if (x) { own[x[1]] = x[2]; }
            return part !== '' && !x;
        }).join('&');
        if (!m && file !== 'page.html') { return null; }
        return { s: m ? m[1] : own.s || 'index', q: q, hash: a.hash, fresh: !!own.n };
    }
    function pageUrl(p) { return 'page.html?_s=' + p.s + (p.q ? '&' + p.q : '') + (p.hash || ''); }

    function go(u) {
        var p = parse(u);
        if (!p) { outside(u); return; }
        var to = new URL(pageUrl(p), location.href);
        // Gleiche Seite mit Sprungmarke: der Browser würde nur springen, nicht neu laden
        if (to.hash && to.href.split('#')[0] === location.href.split('#')[0]) { history.replaceState(null, '', to.href); location.reload(); } else { location.href = to.href; }
    }

    // ----------------------------------------------------------- Übertragung

    function toBase64(buf) {
        var b = new Uint8Array(buf), s = '';
        for (var i = 0; i < b.length; i += 32768) { s += String.fromCharCode.apply(null, b.subarray(i, i + 32768)); }
        return btoa(s);
    }
    function unpack(b64) {
        var s = atob(b64), b = new Uint8Array(s.length);
        for (var i = 0; i < s.length; i++) { b[i] = s.charCodeAt(i); }
        return new Response(new Blob([b]).stream().pipeThrough(new DecompressionStream('gzip'))).arrayBuffer();
    }
    async function call(p, method, type, body) {
        var req = { s: p.s, q: p.q, m: method };
        if (body && body.byteLength) { req.t = type; req.b = toBase64(body); }
        var r = await nativeFetch('https://' + RES + '/http', { method: 'POST', headers: { 'Content-Type': 'application/json; charset=UTF-8' }, body: JSON.stringify(req) });
        var res = (await r.json()) || { status: 0 };
        res.data = res.gz ? await unpack(res.gz) : new ArrayBuffer(0);
        delete res.gz;
        return res;
    }
    /** Ersatz für fetch() bei Adressen des Systems. */
    window.fetch = async function (input, init) {
        var p = parse(typeof input === 'string' ? input : input.url || String(input));
        if (!p) { return nativeFetch(input, init); }
        var o = init || {}, method = String(o.method || 'GET').toUpperCase(), buf = null, type = '';
        if (o.body) {
            var rq = new Request('https://x.invalid/', { method: 'POST', body: o.body, headers: o.headers });
            buf = await rq.arrayBuffer();
            type = rq.headers.get('content-type') || '';
        }
        var res = await call(p, method, type, buf);
        if (!res.status) { throw new TypeError('Failed to fetch'); }
        return new Response(res.data.byteLength && [204, 205, 304].indexOf(res.status) < 0 ? res.data : null, { status: res.status, headers: { 'Content-Type': res.type || 'text/plain' } });
    };

    // ------------------------------------------------------------ Darstellung

    var ERRORS = {
        0: 'Keine Antwort vom Spielserver.', 400: 'Diese Anfrage ist nicht möglich.', 404: 'Diese Seite gibt es im Spiel nicht.',
        429: 'Zu viele Anfragen in kurzer Zeit. Bitte einen Moment warten.', 503: 'Das Dokumentensystem startet gerade. Bitte gleich noch einmal versuchen.'
    };
    var esc = function (s) { var d = document.createElement('i'); d.textContent = s; return d.innerHTML; };
    var shell = function (title, inner) {
        return '<!doctype html><html lang="de"><head><script src="bridge.js"></' + 'script><meta charset="utf-8"><title>' + esc(title) + '</title><link rel="stylesheet" href="assets/css/app.css"></head>'
            + '<body class="no-nav verify-page"><main class="main" style="max-width:1000px;margin:0 auto;padding:1rem">' + inner + '</main></body></html>';
    };
    function write(html) {
        document.open(); document.write(html); document.close();
    }
    function problem(status) {
        write(shell('Hinweis', '<section class="card"><h2>Seite nicht geladen</h2><p>' + esc(ERRORS[status] || 'Es ist ein Fehler aufgetreten (' + status + ').')
            + '</p><div class="btn-row"><button class="btn primary" id="again">Erneut versuchen</button><button class="btn" id="goback">Zurück</button></div></section>'));
        document.getElementById('again').onclick = function () { location.reload(); };
        document.getElementById('goback').onclick = function () { history.back(); };
    }
    /** Dateien (Fotos, PDF, Text): ein eigenes Fenster zum Öffnen oder Speichern gibt es im Spiel nicht. */
    function file(res) {
        var kind = /^image\//.test(res.type) ? 'img' : /pdf/.test(res.type) ? 'pdf' : /^text\/|json|csv/.test(res.type) ? 'text' : '';
        write(shell(res.file || 'Datei', '<div class="page-head"><div><h1>' + esc(res.file || 'Datei') + '</h1></div><div class="btn-row">'
            + (kind === 'text' ? '<button class="btn" id="copy">Text kopieren</button>' : '') + '<button class="btn" id="goback">Zurück</button></div></div><section class="card" id="view" style="text-align:center"></section>'));
        document.getElementById('goback').onclick = function () { history.back(); };
        var view = document.getElementById('view');
        if (kind === 'img') {
            var img = new Image();
            img.src = URL.createObjectURL(new Blob([res.data], { type: res.type }));
            img.style.maxWidth = '100%';
            view.appendChild(img);
        } else if (kind === 'text') {
            var pre = document.createElement('pre');
            pre.style.cssText = 'text-align:left;white-space:pre-wrap';
            pre.textContent = new TextDecoder().decode(res.data);
            view.appendChild(pre);
            document.getElementById('copy').onclick = function () { copy(pre.textContent); };
        } else if (kind === 'pdf') {
            view.textContent = 'Wird geöffnet …';
            var s = document.createElement('script');
            s.src = 'assets/vendor/pdf.min.js';
            s.onload = async function () {
                try {
                    window.pdfjsLib.GlobalWorkerOptions.workerSrc = 'assets/vendor/pdf.worker.min.js';
                    var pdf = await window.pdfjsLib.getDocument({ data: res.data }).promise;
                    view.textContent = '';
                    for (var i = 1; i <= Math.min(pdf.numPages, 60); i++) {
                        var pg = await pdf.getPage(i), vp = pg.getViewport({ scale: 1.5 }), c = document.createElement('canvas');
                        c.width = vp.width; c.height = vp.height;
                        c.style.cssText = 'max-width:100%;display:block;margin:0 auto 1rem;box-shadow:0 1px 6px rgba(0,0,0,.3)';
                        view.appendChild(c);
                        await pg.render({ canvasContext: c.getContext('2d'), viewport: vp }).promise;
                    }
                } catch (e) { view.textContent = 'Diese PDF-Datei kann im Spiel nicht angezeigt werden.'; }
            };
            document.head.appendChild(s);
        } else { view.textContent = 'Diese Datei kann im Spiel nicht geöffnet werden.'; }
    }
    function display(res) {
        if (res.outside) { problemOutside(res.outside); return; }
        if (!res.page) { problem(res.status); return; }
        // nach Weiterleitungen die Endadresse zeigen, damit „neu laden“ die richtige Seite holt
        var here = { s: res.page, q: res.query, hash: res.hash || location.hash };
        history.replaceState(null, '', pageUrl(here));
        if (res.page === 'index') { frame.back = pageUrl({ s: res.page, q: res.query }); keep(); }
        if (/^text\/html/i.test(res.type)) { write(new TextDecoder().decode(res.data)); } else { file(res); }
    }
    function problemOutside(u) {
        write(shell('Webseite', '<section class="card"><h2>Externe Webseite</h2><p>Diese Adresse lässt sich im Spiel nicht öffnen:</p><p class="mono">' + esc(u) + '</p><div class="btn-row"><button class="btn" id="copy">Adresse kopieren</button><button class="btn" id="goback">Zurück</button></div></section>'));
        document.getElementById('copy').onclick = function () { copy(u); };
        document.getElementById('goback').onclick = function () { history.back(); };
    }

    // --------------------------------------------------------- kleine Helfer

    function toast(text) {
        var t = document.createElement('div');
        t.textContent = text;
        t.style.cssText = 'position:fixed;left:50%;bottom:28px;transform:translateX(-50%);z-index:99999;background:#1f2b3a;color:#fff;padding:.6rem 1.1rem;border-radius:8px;box-shadow:0 4px 18px rgba(0,0,0,.35);max-width:80%';
        document.body.appendChild(t);
        setTimeout(function () { t.remove(); }, 4500);
    }
    function copy(text) {
        var a = document.createElement('textarea');
        a.value = text; a.style.cssText = 'position:fixed;opacity:0';
        document.body.appendChild(a); a.select();
        try { document.execCommand('copy'); toast('In die Zwischenablage kopiert.'); } catch (e) { toast('Kopieren nicht möglich.'); }
        a.remove();
    }
    function outside(u) {
        if (/^https?:/i.test(u)) { copy(u); toast('Webseiten öffnen sich im Spiel nicht. Adresse kopiert: ' + u); }
    }
    /** Rückfrage in der Seite; confirm(), alert() und prompt() des Browsers erscheinen im Spiel nicht. */
    function dialog(text, o) {
        var d = document.createElement('dialog');
        d.style.cssText = 'border:0;border-radius:10px;padding:1.3rem 1.4rem;max-width:460px;box-shadow:0 10px 40px rgba(0,0,0,.4)';
        d.innerHTML = '<form method="dialog"><p style="margin:0 0 1rem;white-space:pre-line"></p>' + (o.input ? '<input style="width:100%;margin-bottom:1rem" placeholder="https://…">' : '')
            + '<div class="btn-row" style="justify-content:flex-end">' + (o.ok ? '<button class="btn" value="">Abbrechen</button>' : '') + '<button class="btn primary" value="1">' + (o.label || 'OK') + '</button></div></form>';
        d.querySelector('p').textContent = text;
        document.body.appendChild(d);
        d.addEventListener('close', function () { var v = d.querySelector('input'); d.remove(); if (d.returnValue === '1' && o.ok) { o.ok(v ? v.value.trim() : true); } });
        d.showModal();
        (d.querySelector('input') || d.querySelector('.primary')).focus();
    }

    // ------------------------------------------------------- Seite abfangen

    var last = null;
    var agreed = null;
    window.confirm = function (msg) {
        if (agreed === msg) { agreed = null; return true; }
        var act = last;
        dialog(msg, { label: 'Ja', ok: function () {
            agreed = msg;
            if (act && act.form) { if (act.by && act.by.isConnected) { act.form.requestSubmit(act.by); } else { act.form.requestSubmit(); } } else if (act && act.el) { act.el.click(); }
            agreed = null;
        } });
        return false; // die Aktion startet nach „Ja“ erneut
    };
    window.alert = function (msg) { dialog(String(msg), {}); };
    window.print = function () { toast('Drucken geht im Spiel über „Im Spiel drucken“.'); };
    window.SAMSGo = go;

    async function submit(form, by) {
        var action = (by && by.getAttribute('formaction')) || form.getAttribute('action') || location.href;
        var p = parse(action);
        if (!p) { outside(action); return; }
        var data = new FormData(form);
        if (by && by.name) { data.append(by.name, by.value); }
        if (((by && by.getAttribute('formmethod')) || form.getAttribute('method') || 'get').toLowerCase() !== 'post') {
            p.q = new URLSearchParams(data).toString(); // wie im Browser: GET-Formulare ersetzen die Parameter
            go(pageUrl(p));
            return;
        }
        if (form.dataset.sending) { return; }
        form.dataset.sending = '1'; // Doppelklick
        document.documentElement.style.cursor = 'progress';
        var multi = /multipart/i.test((by && by.getAttribute('formenctype')) || form.enctype);
        var rq = new Request('https://x.invalid/', { method: 'POST', body: multi ? data : new URLSearchParams(data) });
        var res;
        try { res = await call(p, 'POST', rq.headers.get('content-type'), await rq.arrayBuffer()); } catch (e) { res = { status: 0 }; }
        document.documentElement.style.cursor = '';
        delete form.dataset.sending;
        if (!res.page) { if (res.outside) { outside(res.outside); } else { alert(ERRORS[res.status] || 'Fehler ' + res.status); } return; } // Eingaben bleiben stehen
        // Antwort an die nächste Seite weitergeben: ein zweiter Abruf würde Meldungen wie „Gespeichert“ verlieren
        frame.page = { page: res.page, query: res.query, hash: res.hash, status: res.status, type: res.type, file: res.file, b64: toBase64(res.data) };
        keep();
        go(pageUrl({ s: res.page, q: res.query, hash: res.hash }));
    }
    HTMLFormElement.prototype.submit = function () { submit(this, null); };

    function media(root) {
        root.querySelectorAll('[data-local-src]').forEach(function (el) {
            var p = parse(el.getAttribute('data-local-src'));
            el.removeAttribute('data-local-src');
            if (!p) { return; }
            call(p, 'GET').then(function (r) { if (r.status === 200) { el.src = URL.createObjectURL(new Blob([r.data], { type: r.type })); } }).catch(function () {});
        });
    }
    /** Dateiauswahl: zusätzlich „von einer Adresse holen“, weil das Spiel nicht überall ein Auswahlfenster öffnet. */
    function files() {
        document.querySelectorAll('input[type=file]').forEach(function (inp) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'btn small'; b.textContent = 'Datei von einer Adresse holen'; b.style.marginTop = '.35rem';
            inp.insertAdjacentElement('afterend', b);
            b.onclick = function () {
                dialog('Direkte Adresse der Datei (z. B. Bildadresse aus Discord):', { input: true, label: 'Holen', ok: async function (u) {
                    if (!u) { return; }
                    b.disabled = true;
                    try {
                        var csrf = document.querySelector('input[name=_csrf]');
                        var r = await window.fetch('index.php?p=fetch_file', { method: 'POST', body: new URLSearchParams({ url: u, _csrf: csrf ? csrf.value : '' }) });
                        var type = r.headers.get('content-type') || '';
                        if (/json/.test(type)) { toast((await r.json()).error || 'Nicht möglich.'); } else {
                            var name = (u.split(/[?#]/)[0].split('/').pop() || 'datei').slice(-80), dt = new DataTransfer();
                            dt.items.add(new File([await r.arrayBuffer()], name, { type: type }));
                            inp.files = dt.files;
                            inp.dispatchEvent(new Event('change', { bubbles: true }));
                            toast('Datei übernommen: ' + name);
                        }
                    } catch (e) { toast('Die Datei konnte nicht geholt werden.'); }
                    b.disabled = false;
                } });
            };
        });
    }
    function backButton() {
        var p = parse(location.href);
        if (p.fresh || p.s === 'index' || !frame.back || window.parent === window) { return; }
        var a = document.createElement('a');
        a.href = frame.back; a.textContent = '← Zurück zum System'; a.className = 'btn small';
        a.style.cssText = 'position:fixed;left:14px;top:12px;z-index:9999';
        document.body.appendChild(a);
    }

    function hook() {
        var st = document.createElement('style');
        st.textContent = '[data-browser-only]{display:none!important}'; // „Drucken / PDF“: im Spiel wird am Drucker gedruckt
        (document.head || document.documentElement).appendChild(st);
        window.addEventListener('click', function (e) {
            var el = e.target.closest && e.target.closest('a,button,input,summary,label,tr');
            if (!e.target.closest || !e.target.closest('dialog form[method=dialog]')) { last = { el: el }; }
            var a = e.target.closest && e.target.closest('a[target]');
            if (a) { a.removeAttribute('target'); } // neue Fenster blockiert das Spiel
        }, true);
        window.addEventListener('submit', function (e) { if (e.target.getAttribute('method') !== 'dialog') { last = { form: e.target, by: e.submitter }; } }, true);
        window.addEventListener('click', function (e) {
            var a = e.target.closest && e.target.closest('a[href]');
            if (!a || e.defaultPrevented || a.hasAttribute('download')) { return; }
            var href = a.getAttribute('href');
            if (href.charAt(0) === '#' || /^(javascript|data|blob):/i.test(href)) { return; }
            e.preventDefault();
            go(href);
        });
        window.addEventListener('submit', function (e) {
            if (e.defaultPrevented || (e.target.getAttribute('method') || '').toLowerCase() === 'dialog') { return; }
            e.preventDefault();
            submit(e.target, e.submitter);
        });
        // Netz für Skripte, die selbst zu einer .php-Adresse wechseln
        if (window.navigation && !window.navigation.samsHooked) {
            window.navigation.samsHooked = true;
            window.navigation.addEventListener('navigate', function (e) {
                if (!e.cancelable || e.hashChange || !/\.php(\?|#|$)/.test(e.destination.url)) { return; }
                e.preventDefault();
                setTimeout(function () { go(e.destination.url); });
            });
        }
        document.addEventListener('DOMContentLoaded', function () {
            media(document); files(); backButton();
            var id = decodeURIComponent(location.hash.slice(1)), el = id && document.getElementById(id);
            if (el && !(el instanceof HTMLDialogElement)) { setTimeout(function () { el.scrollIntoView(); }, 60); }
            new MutationObserver(function (list) {
                if (list.some(function (m) { return m.addedNodes.length; })) { media(document); }
            }).observe(document.body, { childList: true, subtree: true });
        });
    }
    window.SAMSLocal = { hook: hook };

    // ------------------------------------------------------------ Seite holen

    (async function () {
        var p = parse(location.href), res = null;
        if (p.fresh) { frame = {}; keep(); }
        if (frame.page) {
            var f = frame.page;
            delete frame.page; keep();
            if (f.page === p.s && (f.query || '') === p.q) {
                res = f;
                var s = atob(f.b64), b = new Uint8Array(s.length);
                for (var i = 0; i < s.length; i++) { b[i] = s.charCodeAt(i); }
                res.data = b.buffer;
            }
        }
        if (!res) { try { res = await call(p, 'GET'); } catch (e) { res = { status: 0 }; } }
        // document.open() wirkt erst, wenn page.html fertig eingelesen ist
        if (document.readyState === 'loading') { await new Promise(function (r) { document.addEventListener('DOMContentLoaded', r); }); }
        setTimeout(function () { display(res); });
    })();
})();
