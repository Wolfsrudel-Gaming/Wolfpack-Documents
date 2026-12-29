/* Terminal am Hacking-PC: Anzeige der Aufgaben. Geprüft wird alles auf dem Server (app/hack.php). */
(function () {
    'use strict';
    var session = document.body.dataset.session;
    var home = 'hack.php?s=' + encodeURIComponent(session);
    var $ = function (id) { return document.getElementById(id); };

    // Rückverfolgung läuft weiter; bei 100 % holt die Seite das Ergebnis vom Server
    var bar = $('trace'), t0 = Date.now(), gone = false;
    if (bar) {
        var base = parseFloat(bar.dataset.trace), rate = parseFloat(bar.dataset.rate);
        var tick = function () {
            var v = Math.min(100, base + rate * (Date.now() - t0) / 60000);
            bar.style.width = v + '%';
            bar.className = v >= 80 ? 'hot' : (v >= 50 ? 'warm' : '');
            $('trace-n').textContent = Math.floor(v) + ' %';
            if (v >= 100 && !gone) { gone = true; setTimeout(function () { location.href = home; }, 1200); }
        };
        tick();
        setInterval(tick, 250);
    }
    var clock = $('clock');
    if (clock) {
        var left = parseInt(clock.dataset.left, 10);
        var run = function () {
            var s = Math.max(0, left - Math.floor((Date.now() - t0) / 1000));
            clock.textContent = Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2);
            clock.classList.toggle('hot', s < 60);
            if (s === 0 && !gone) { gone = true; setTimeout(function () { location.href = home; }, 1200); }
        };
        run();
        setInterval(run, 500);
    }

    document.querySelectorAll('[data-leave]').forEach(function (b) { b.addEventListener('click', function () { window.parent.postMessage({ sams: 'hackDone' }, '*'); }); });
    document.querySelectorAll('[data-submit]').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });
    // Rückfrage ohne confirm(): das gibt es im Spielfenster nicht zuverlässig
    document.querySelectorAll('[data-confirm]').forEach(function (b) {
        b.addEventListener('click', function (e) {
            if (b.dataset.armed) { return; }
            e.preventDefault();
            b.dataset.armed = '1';
            b.textContent = b.dataset.confirm + '?';
            setTimeout(function () { delete b.dataset.armed; b.textContent = 'Löschen'; }, 4000);
        });
    });
    // Doppelklick auf „Absenden“ zählt nur einmal
    document.querySelectorAll('form[method="post"]').forEach(function (f) {
        f.addEventListener('submit', function (e) { if (f.dataset.sent) { e.preventDefault(); } f.dataset.sent = '1'; });
    });

    var send = function (root, list) {
        var f = root.querySelector('form');
        if (f.dataset.sent) { return; }
        f.x.value = list.join(',');
        f.dataset.sent = '1';
        setTimeout(function () { f.submit(); }, 350);
    };

    // ------------------------------------------------------ Speicherabbild
    var m = $('matrix');
    if (m) {
        var n = +m.dataset.size, buffer = +m.dataset.buffer, goals = JSON.parse(m.dataset.goals), path = [];
        var cells = Array.prototype.slice.call(m.querySelectorAll('[data-cell]')), slots = m.querySelectorAll('.hk-buffer i'), items = m.querySelectorAll('.hk-goals li');
        var allowed = function (c) {
            if (path.indexOf(c) >= 0) { return false; }
            if (!path.length) { return c < n; }
            var last = path[path.length - 1];
            return path.length % 2 ? c % n === last % n : Math.floor(c / n) === Math.floor(last / n);
        };
        var draw = function () {
            var text = ' ' + path.map(function (c) { return cells[c].textContent; }).join(' ') + ' ', all = true;
            cells.forEach(function (b, i) { b.disabled = !allowed(i); b.classList.toggle('used', path.indexOf(i) >= 0); });
            slots.forEach(function (s, i) { s.textContent = path[i] === undefined ? '' : cells[path[i]].textContent; });
            goals.forEach(function (g, i) { var ok = text.indexOf(' ' + g.join(' ') + ' ') >= 0; items[i].classList.toggle('done', ok); all = all && ok; });
            return all;
        };
        cells.forEach(function (b, i) {
            b.addEventListener('click', function () {
                if (path.length >= buffer || !allowed(i)) { return; }
                path.push(i);
                if (draw() || path.length === buffer) { cells.forEach(function (c) { c.disabled = true; }); send(m, path); }
            });
        });
        m.querySelector('[data-reset]').addEventListener('click', function () { if (!m.querySelector('form').dataset.sent) { path = []; draw(); } });
        draw();
    }

    // --------------------------------------------------- Zertifikatskette
    var ch = $('chain');
    if (ch) {
        var links = JSON.parse(ch.dataset.links), start = JSON.parse(ch.dataset.values), states = +ch.dataset.states, max = +ch.dataset.moves;
        var svg = ch.querySelector('svg'), values = start.slice(), clicks = [], NS = 'http://www.w3.org/2000/svg';
        var pos = values.map(function (_, i) { var a = -Math.PI / 2 + i * 2 * Math.PI / values.length; return [300 + 215 * Math.cos(a), 220 + 165 * Math.sin(a)]; });
        var el = function (tag, attr, parent) { var x = document.createElementNS(NS, tag); Object.keys(attr).forEach(function (k) { x.setAttribute(k, attr[k]); }); (parent || svg).appendChild(x); return x; };
        var mk = el('marker', { id: 'arrow', viewBox: '0 0 10 10', refX: 9, refY: 5, markerWidth: 7, markerHeight: 7, orient: 'auto' }, el('defs', {}));
        el('path', { d: 'M0 0L10 5L0 10z', 'class': 'head' }, mk);
        links.forEach(function (l, i) {
            l.forEach(function (j) {
                var a = pos[i], b = pos[j], d = Math.hypot(b[0] - a[0], b[1] - a[1]), ux = (b[0] - a[0]) / d, uy = (b[1] - a[1]) / d;
                el('line', { x1: a[0] + ux * 36, y1: a[1] + uy * 36, x2: b[0] - ux * 40, y2: b[1] - uy * 40, 'marker-end': 'url(#arrow)', 'data-from': i });
            });
        });
        var nodes = pos.map(function (p, i) {
            var g = el('g', { tabindex: 0, role: 'button', 'class': 'node', transform: 'translate(' + p[0] + ' ' + p[1] + ')' });
            el('circle', { r: 34 }, g);
            el('text', { y: 9, 'class': 'val' }, g);
            el('text', { y: -42, 'class': 'name' }, g).textContent = String.fromCharCode(65 + i);
            var hot = function (on) { return function () { svg.querySelectorAll('line').forEach(function (x) { x.classList.toggle('on', on && +x.getAttribute('data-from') === i); }); }; };
            g.addEventListener('mouseenter', hot(true));
            g.addEventListener('mouseleave', hot(false));
            var turn = function () {
                if (clicks.length >= max || ch.querySelector('form').dataset.sent) { return; }
                clicks.push(i);
                [i].concat(links[i]).forEach(function (t) { values[t] = (values[t] + 1) % states; });
                show();
                if (values.every(function (v) { return v === 0; })) { send(ch, clicks); }
            };
            g.addEventListener('click', turn);
            g.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); turn(); } });
            return g;
        });
        var show = function () {
            nodes.forEach(function (g, i) { g.querySelector('.val').textContent = values[i]; g.classList.toggle('ok', values[i] === 0); g.setAttribute('aria-label', 'Zertifikat ' + String.fromCharCode(65 + i) + ', steht auf ' + values[i]); });
            $('moves').textContent = max - clicks.length;
            $('moves').classList.toggle('hot', clicks.length >= max);
        };
        ch.querySelector('[data-reset]').addEventListener('click', function () { if (!ch.querySelector('form').dataset.sent) { values = start.slice(); clicks = []; show(); } });
        show();
    }
})();
