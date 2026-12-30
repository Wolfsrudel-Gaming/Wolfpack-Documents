/* Terminal am Hacking-PC: Konsole und Editor. Befehle wertet der Server aus (app/hackshell.php), hier wird nur angezeigt. */
(function () {
    'use strict';
    var session = document.body.dataset.session;
    var home = 'hack.php?s=' + encodeURIComponent(session);
    var visit = window.SAMSGo || function (u) { location.href = u; }; // SAMSGo: Betrieb ohne Webseite
    var $ = function (id) { return document.getElementById(id); };
    var post = function (data) {
        return fetch('hack.php', { method: 'POST', body: new URLSearchParams(Object.assign({ s: session }, data)) }).then(function (r) { return r.json(); });
    };

    document.querySelectorAll('[data-leave]').forEach(function (b) { b.addEventListener('click', function () { window.parent.postMessage({ sams: 'hackDone' }, '*'); }); });
    document.querySelectorAll('[data-submit]').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });
    // Doppelklick auf „Absenden“ zählt nur einmal
    document.querySelectorAll('form[method="post"]').forEach(function (f) {
        f.addEventListener('submit', function (e) { if (f.dataset.sent) { e.preventDefault(); } f.dataset.sent = '1'; });
    });

    var top = document.querySelector('.hk-top');
    if (!top) { return; }

    // ------------------------------------------- Stand: Stufen, Rückverfolgung, Uhr
    var st, since, gone = false;
    var leave = function (ms) { if (!gone) { gone = true; setTimeout(function () { visit(home); }, ms); } };
    var state = function (x) {
        st = x;
        since = Date.now();
        Array.prototype.forEach.call($('steps').children, function (li, i) {
            li.className = st.stage > i + 1 ? 'done' : (st.stage === i + 1 ? 'on' : '');
        });
        $('changes').textContent = st.changes === null || st.changes === undefined ? '' : 'Änderungen übrig: ' + st.changes;
        tick();
    };
    var tick = function () {
        var gap = (Date.now() - since) / 1000, v = Math.min(100, st.trace + st.rate * gap / 60);
        $('trace').style.width = v + '%';
        $('trace').className = v >= 80 ? 'hot' : (v >= 50 ? 'warm' : '');
        $('trace-n').textContent = Math.floor(v) + ' %';
        var left = st.left === null || st.left === undefined ? null : Math.max(0, st.left - Math.floor(gap));
        $('clock').textContent = left === null ? '' : Math.floor(left / 60) + ':' + ('0' + left % 60).slice(-2);
        $('clock').classList.toggle('hot', left !== null && left < 60);
        if (v >= 100 || left === 0) { leave(1200); }
    };
    state(JSON.parse(top.dataset.state));
    setInterval(tick, 250);

    var con = $('con');
    if (!con) { return; }

    // -------------------------------------------------------------- Konsole
    var out = $('out'), input = $('in'), key = 'hk:' + session.slice(0, 12), mem = { out: [], hist: [] }, at = 0, busy = false;
    try { mem = JSON.parse(sessionStorage.getItem(key)) || mem; } catch (e) { /* ohne Speicher geht es auch */ }
    var keep = function () {
        mem.out = mem.out.slice(-600);
        mem.hist = mem.hist.slice(-200);
        try { sessionStorage.setItem(key, JSON.stringify(mem)); } catch (e) { /* siehe oben */ }
    };
    var draw = function (text, cls) {
        var d = document.createElement('div');
        d.textContent = text === '' ? ' ' : text;
        if (cls) { d.className = cls; }
        out.appendChild(d);
        while (out.children.length > 900) { out.removeChild(out.firstChild); }
        con.scrollTop = con.scrollHeight;
    };
    var add = function (text, cls) { mem.out.push([text, cls || '']); draw(text, cls); };
    var ready = function () {
        $('prompt').textContent = st.prompt;
        input.classList.toggle('secret', !!st.secret);
        $('line').hidden = false;
        busy = false;
        if (!ed.open || document.activeElement === document.body) { input.focus(); }
        con.scrollTop = con.scrollHeight;
        keep();
    };
    // Zeilen nacheinander, manche mit Wartezeit davor
    var print = function (lines, then) {
        var i = 0;
        var next = function () {
            while (i < lines.length) {
                var l = lines[i];
                if (l[2] && !l.seen) { l.seen = true; setTimeout(next, l[2]); return; }
                add(l[0], l[1]);
                i++;
            }
            then();
        };
        next();
    };
    var run = function (line) {
        if (busy) { return; }
        busy = true;
        add(st.prompt + ' ' + (st.secret ? '' : line), 'cmd');
        if (line && !st.secret && mem.hist[mem.hist.length - 1] !== line) { mem.hist.push(line); }
        at = mem.hist.length;
        input.value = '';
        if (line === '' && !st.secret) { ready(); return; }
        $('line').hidden = true;
        post({ a: 'cmd', x: line }).then(function (r) {
            print(r.lines, function () {
                if (!r.open) { keep(); leave(1100); return; }
                if (r.clear) { mem.out = []; out.textContent = ''; }
                state(r);
                if (r.quit) { keep(); top.querySelector('form').submit(); return; }
                if (r.go) { keep(); visit(home + '&' + new URLSearchParams(r.go)); return; }
                ready();
                if (r.edit) { ed.show(r.edit.file, r.edit.text); }
            });
        }).catch(function () { add('Keine Antwort. Bitte noch einmal.', 'bad'); ready(); });
    };

    $('line').addEventListener('submit', function (e) { e.preventDefault(); run(input.value.trim()); });
    con.addEventListener('mouseup', function () { if (!String(getSelection())) { input.focus(); } });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
            e.preventDefault();
            at = Math.max(0, Math.min(mem.hist.length, at + (e.key === 'ArrowUp' ? -1 : 1)));
            input.value = mem.hist[at] || '';
        } else if (e.key === 'Tab' && !e.shiftKey) {
            e.preventDefault();
            complete();
        } else if (e.ctrlKey && e.key.toLowerCase() === 'l') {
            e.preventDefault();
            mem.out = [];
            out.textContent = '';
            keep();
        } else if (e.ctrlKey && e.key.toLowerCase() === 'c' && !String(getSelection()) && input.selectionStart === input.selectionEnd) {
            e.preventDefault();
            if (st.secret) { run(''); } else { add(st.prompt + ' ' + input.value + '^C', 'cmd'); input.value = ''; }
        }
    });
    var complete = function () {
        var m = /^(.*?)(\S*)$/.exec(input.value), first = m[1].trim() === '', word = m[2], w = st.words || {};
        if (!word || st.secret) { return; }
        var hits = (first ? w.cmd : (w.files || []).concat(w.paths || []).concat(['~/'])).filter(function (x) { return x.indexOf(word) === 0; });
        if (!hits.length) { return; }
        var same = hits.reduce(function (a, b) { var i = 0; while (i < a.length && a[i] === b[i]) { i++; } return a.slice(0, i); });
        if (hits.length > 1 && same === word) { add(hits.join('  '), 'dim'); }
        input.value = m[1] + same + (hits.length === 1 && !/\/$/.test(same) ? ' ' : '');
    };

    // --------------------------------------------------------------- Editor
    var box = $('ed'), text = $('ed-text'), nums = $('ed-lines');
    var ed = {
        open: false, file: '', saved: '',
        show: function (file, content) {
            ed.open = true;
            ed.file = file;
            ed.saved = content;
            box.hidden = false;
            $('ed-name').textContent = file;
            $('ed-note').textContent = 'Ausführen in der Konsole: gx ' + file + ' <datei>';
            text.value = content;
            ed.lines();
            text.focus();
            text.setSelectionRange(0, 0);
            con.scrollTop = con.scrollHeight;
        },
        lines: function () {
            var n = text.value.split('\n').length;
            nums.textContent = Array.from({ length: n }, function (_, i) { return i + 1; }).join('\n');
            nums.scrollTop = text.scrollTop;
        },
        save: function () {
            var value = text.value;
            return post({ a: 'save', file: ed.file, x: value }).then(function (r) {
                if (!r.open) { leave(300); return false; }
                state(r);
                if (r.saved) { ed.saved = value; }
                $('ed-note').textContent = r.saved ? 'Gespeichert. Ausführen: gx ' + ed.file + ' <datei>' : (r.lines[0] || ['Nicht gespeichert.'])[0];
                return !!r.saved;
            }).catch(function () { $('ed-note').textContent = 'Keine Antwort. Bitte noch einmal.'; return false; });
        },
        // Schließen speichert Änderungen mit
        close: function () {
            (text.value === ed.saved ? Promise.resolve(true) : ed.save()).then(function (ok) {
                if (ok) { ed.open = false; box.hidden = true; input.focus(); }
            });
        }
    };
    $('ed-save').addEventListener('click', ed.save);
    $('ed-close').addEventListener('click', ed.close);
    text.addEventListener('input', ed.lines);
    text.addEventListener('scroll', function () { nums.scrollTop = text.scrollTop; });
    text.addEventListener('keydown', function (e) {
        var a = text.selectionStart, before = text.value.slice(0, a), line = before.slice(before.lastIndexOf('\n') + 1), add4 = '';
        if (e.key === 'Tab') {
            e.preventDefault();
            text.setRangeText('    ', a, text.selectionEnd, 'end');
        } else if (e.key === 'Enter') {
            // Einrückung mitnehmen, nach einem Doppelpunkt eine Stufe tiefer
            e.preventDefault();
            add4 = /:\s*(#.*)?$/.test(line) ? '    ' : '';
            text.setRangeText('\n' + /^ */.exec(line)[0] + add4, a, text.selectionEnd, 'end');
        } else if (e.key === 'Backspace' && a === text.selectionEnd && line && /^( {4})+$/.test(line)) {
            e.preventDefault();
            text.setRangeText('', a - 4, a, 'end');
        } else { return; }
        ed.lines();
    });
    box.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { e.preventDefault(); ed.close(); }
        if (e.ctrlKey && e.key.toLowerCase() === 's') { e.preventDefault(); ed.save(); }
    });

    // --------------------------------------------------------------- Beginn
    $('line').hidden = true;
    mem.out.forEach(function (l) { draw(l[0], l[1]); });
    at = mem.hist.length;
    var start = mem.out.length ? [] : JSON.parse(con.dataset.hello);
    if (con.dataset.note) { start.push(JSON.parse(con.dataset.note)); }
    print(start, ready);
})();
