/*
 * Fälscherwerkbank: elf Handgriffe an dem echten, ausgefüllten Dokument. Die Seite misst nur (wo der Stempel sitzt, wie der
 * Schnitt läuft …), bewertet wird auf dem Server (app/forgery_bench.php). Von dort kommen auch die sichtbaren Fehler zurück.
 *
 * Bühne 1600 × 900. Unten die Leinwand „low“ (Leuchttisch, Bögen), darüber das Dokument als HTML, oben die Leinwand „top“ (Werkzeug).
 * Jeder Handgriff liefert { hint, tick(dt), low(c), top(c), down(), move(), up(), wheel(d) } und ruft am Ende finish(messwerte).
 */
(function () {
    'use strict';
    const $ = id => document.getElementById(id);
    const plan = JSON.parse($('plan').textContent), session = document.body.dataset.session, version = document.body.dataset.v;
    const W = 1600, H = 900, MM = 96 / 25.4, { PI, sin, cos, abs, min, max, hypot, round, floor, random, atan2 } = Math;
    const clamp = (x, a = 0, b = 1) => x < a ? a : x > b ? b : x, mix = (a, b, t) => a + (b - a) * t, ease = t => t * t * (3 - 2 * t);
    const stage = $('stage'), low = $('low').getContext('2d'), top = $('top').getContext('2d');
    const send = body => fetch('bench.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ s: session }, body)) }).then(r => r.json());
    const tell = what => { if (window.parent !== window) { window.parent.postMessage({ sams: what }, '*'); } };

    // ------------------------------------------------------------------ Bühne
    let k = 1, px = 1;
    function fit() {
        k = min(innerWidth / W, innerHeight / H);
        px = min(2.5, k * (devicePixelRatio || 1));
        stage.style.transform = 'translate(' + (innerWidth - W * k) / 2 + 'px,' + (innerHeight - H * k) / 2 + 'px) scale(' + k + ')';
        [low, top].forEach(c => { c.canvas.width = round(W * px); c.canvas.height = round(H * px); });
    }
    addEventListener('resize', fit);
    fit();

    const images = {};
    const img = n => {
        if (!images[n]) { images[n] = new Image(); images[n].src = 'assets/img/bench/' + n + '.webp?v=' + version; }
        return images[n].complete && images[n].naturalWidth ? images[n] : null;
    };
    ['lightbox', 'ink_c', 'ink_m', 'ink_y', 'ink_k', 'ink_w', 'dropper', 'bowl', 'rod', 'squeegee', 'scalpel', 'ruler', 'stamp', 'inkpad', 'pen', 'heatgun', 'loupe', 'tweezers', 'spreader', 'laminator', 'knob', 'roller'].forEach(img);
    /** Bild zeichnen: (ax, ay) ist der Ankerpunkt im Bild als Bruchteil, er liegt danach auf (x, y). */
    function sprite(c, n, x, y, w, ax = .5, ay = .5, rot = 0, alpha = 1) {
        const i = img(n);
        if (!i) { return; }
        const h = w * i.naturalHeight / i.naturalWidth;
        c.save(); c.globalAlpha *= alpha; c.translate(x, y); c.rotate(rot); c.drawImage(i, -ax * w, -ay * h, w, h); c.restore();
    }

    // ----------------------------------------------------------------- Klang (alles im Browser erzeugt)
    let audio = null, muted = false, noise = null;
    const loops = {};
    try { muted = localStorage.getItem('bench-mute') === '1'; } catch (e) { /* gesperrt */ }
    function sound() {
        if (muted) { return null; }
        if (!audio) {
            const A = window.AudioContext || window.webkitAudioContext;
            if (!A) { return null; }
            audio = new A();
            noise = audio.createBuffer(1, audio.sampleRate * 2, audio.sampleRate);
            const d = noise.getChannelData(0);
            for (let i = 0; i < d.length; i++) { d[i] = random() * 2 - 1; }
        }
        if (audio.state === 'suspended') { audio.resume(); }
        return audio;
    }
    /** Rauschstoß: Tonhöhe, Lautstärke, Dauer. */
    function hiss(f, v, d, type = 'bandpass', to = f) {
        const a = sound(); if (!a) { return; }
        const s = a.createBufferSource(), g = a.createGain(), b = a.createBiquadFilter(), t = a.currentTime;
        s.buffer = noise; s.loop = true; b.type = type; b.frequency.setValueAtTime(f, t); b.frequency.exponentialRampToValueAtTime(max(30, to), t + d); b.Q.value = .8;
        g.gain.setValueAtTime(v, t); g.gain.exponentialRampToValueAtTime(.0001, t + d);
        s.connect(b); b.connect(g); g.connect(a.destination); s.start(t, random()); s.stop(t + d + .02);
    }
    function tone(f, v, d, to = f, type = 'sine') {
        const a = sound(); if (!a) { return; }
        const o = a.createOscillator(), g = a.createGain(), t = a.currentTime;
        o.type = type; o.frequency.setValueAtTime(f, t); o.frequency.exponentialRampToValueAtTime(max(20, to), t + d);
        g.gain.setValueAtTime(v, t); g.gain.exponentialRampToValueAtTime(.0001, t + d);
        o.connect(g); g.connect(a.destination); o.start(t); o.stop(t + d + .02);
    }
    /** Dauergeräusch, v = 0 blendet aus. */
    function hum(n, v, f = 800, type = 'bandpass') {
        const a = v > 0 ? sound() : audio; if (!a) { return; }
        let l = loops[n];
        if (!l) {
            if (v <= 0) { return; }
            const s = a.createBufferSource(), g = a.createGain(), b = a.createBiquadFilter();
            s.buffer = noise; s.loop = true; b.type = type; g.gain.value = 0;
            s.connect(b); b.connect(g); g.connect(a.destination); s.start();
            l = loops[n] = { g, b };
        }
        l.g.gain.setTargetAtTime(muted ? 0 : v, a.currentTime, .04);
        l.b.frequency.setTargetAtTime(f, a.currentTime, .05);
    }
    const quiet = () => Object.keys(loops).forEach(n => hum(n, 0));
    const snd = { paper: () => hiss(2600, .16, .22, 'highpass', 5200), thud: () => { tone(120, .5, .16, 50); hiss(300, .3, .09, 'lowpass'); }, click: () => { tone(1900, .06, .04); hiss(3400, .1, .03); }, drop: () => tone(900, .13, .12, 1900), good: () => { tone(660, .09, .16); setTimeout(() => tone(990, .09, .22), 90); }, bad: () => tone(190, .15, .3, 120, 'triangle'), pop: () => tone(520, .12, .07, 900), rip: () => hiss(1500, .35, .3, 'bandpass', 600) };

    // ------------------------------------------------------------------ Hand: Maus, Zittern, Luft anhalten
    const mouse = { x: 800, y: 500, down: false, dx: 0, dy: 0, speed: 0 };
    const hand = { x: 800, y: 500, breath: 1, hold: false, out: 0 };
    let clock = 0, shakeScale = 1;
    function tremor(dt) {
        const free = hand.hold && hand.breath > 0 && hand.out <= 0;
        if (free) { hand.breath = max(0, hand.breath - dt / max(1.2, 3.2 - .6 * plan.gap)); if (!hand.breath) { hand.out = 2.6; } } else { hand.breath = min(1, hand.breath + dt / 5); hand.out = max(0, hand.out - dt); }
        const a = plan.shake * shakeScale * (free ? min(.85, .22 + .2 * plan.gap) : hand.out > 0 ? 1.7 : 1) * 3.1;
        const t = clock;
        hand.x = mouse.x + a * (sin(t * 5.3) * .5 + sin(t * 9.7 + 1.3) * .5 + sin(t * 23 + 2.1) * .32 + sin(t * 2.1 + .4) * .7);
        hand.y = mouse.y + a * (cos(t * 4.7 + .8) * .5 + sin(t * 11.3 + 2.6) * .5 + cos(t * 26 + .3) * .32 + sin(t * 1.7 + 1.9) * .7);
        const b = $('breath');
        b.firstElementChild.style.transform = 'scaleX(' + hand.breath.toFixed(3) + ')';
        b.className = hand.out > 0 ? 'out' : '';
    }

    // -------------------------------------------------------------- Dokumente
    const work = $('work'), ref = $('ref'), sheet = work.querySelector('.doc'), paper = sheet.querySelector('.paper'), refPaper = ref.querySelector('.paper');
    const size = { w: paper.offsetWidth, h: paper.offsetHeight }, refSize = { w: refPaper.offsetWidth, h: refPaper.offsetHeight };
    const card = plan.card;
    if (card) { [work, ref].forEach(e => e.style.setProperty('--round', '3.2mm')); }
    const at = { work: { x: 600, y: 470, s: 1, r: 0 }, ref: { x: 1390, y: 330, s: 1, r: 2 } };
    function place(name, o) {
        const el = name === 'work' ? work : ref, d = name === 'work' ? size : refSize, p = Object.assign(at[name], o);
        el.style.transform = 'translate(' + p.x + 'px,' + p.y + 'px) rotate(' + p.r + 'deg) scale(' + p.s + ') translate(' + -d.w / 2 + 'px,' + -d.h / 2 + 'px)';
    }
    const home = () => place('work', { x: 620, y: 508, s: min(760 / size.w, 736 / size.h), r: 0 });
    /** Punkt auf dem Dokument (mm von links oben) → Bühne */
    const onDoc = (mx, my) => ({ x: at.work.x + (mx * MM - size.w / 2) * at.work.s, y: at.work.y + (my * MM - size.h / 2) * at.work.s });
    const mm = () => MM * at.work.s; // Bühnenpunkte je Millimeter auf dem Werkstück
    const box = () => ({ x: at.work.x - size.w * at.work.s / 2, y: at.work.y - size.h * at.work.s / 2, w: size.w * at.work.s, h: size.h * at.work.s });
    /** Rechteck eines Elements im Werkstück in Bühnenkoordinaten */
    function rectOf(el) { const r = el.getBoundingClientRect(), s = stage.getBoundingClientRect(); return { x: (r.left - s.left) / k, y: (r.top - s.top) / k, w: r.width / k, h: r.height / k }; }
    function putRef() {
        const s = min(400 / refSize.w, ($('note').offsetTop - 84 - 52) / refSize.h);
        place('ref', { x: 1360, y: 84 + refSize.h * s / 2, s, r: 1.8 });
        const t = $('ref-tag');
        t.textContent = plan.original ? 'Original' : 'Andruck vom Rechner';
        t.style.left = '1360px'; t.style.top = (74 + refSize.h * s) + 'px';
    }
    const show = (name, on) => { (name === 'work' ? work : ref).hidden = !on; if (name === 'ref') { $('ref-tag').hidden = !on; } };
    const flags = new Set(plan.steps.slice(plan.done.length).map(s => ({ print: 'pre-print', stamp: 'pre-stamp', sign: 'pre-sign', photo: 'pre-photo', foil: 'pre-foil' })[s.key]).filter(Boolean));
    if (plan.done.some(d => d.key === 'laminate')) { flags.add('laminated'); }
    let fx = plan.fx;
    function dress() {
        sheet.className = 'doc forged bench ' + fx.cls + ' ' + Array.from(flags).join(' ');
        sheet.style.cssText = fx.style;
        $('fx-filter').innerHTML = fx.filter;
        let o = paper.querySelector('.fx-over');
        if (!o) { o = document.createElement('div'); o.className = 'fx-over'; paper.insertBefore(o, paper.firstChild); }
        o.innerHTML = fx.over;
        work.classList.toggle('cutout', fx.cls.indexOf('fx-cut') >= 0); // beschnitten: Schatten folgt der Schnittkante
    }

    // ------------------------------------------------------------ Kopf, Zettel, Knöpfe
    const slug = w => 'w-' + w.replace(/ /g, '-');
    function list(current) {
        const ol = $('list');
        ol.textContent = '';
        plan.steps.forEach((s, i) => {
            const li = document.createElement('li'), a = document.createElement('span'), d = plan.done[i];
            a.textContent = s.name; li.appendChild(a);
            if (d) { const b = document.createElement('b'); b.textContent = d.word; b.className = slug(d.word); li.appendChild(b); li.className = 'done'; } else if (i === current) { li.className = 'on'; }
            ol.appendChild(li);
        });
        $('rank').textContent = !plan.experience ? '' : 'Erfahrung: ' + plan.rankName + (plan.gap ? '. Für „' + plan.level + '“ solltest du mindestens „' + plan.needName + '“ sein.' : '');
    }
    function button(id, label, fn, enabled = true) {
        const b = $(id);
        b.hidden = !label; b.textContent = label || ''; b.disabled = !enabled;
        b.onclick = fn ? () => { snd.click(); fn(); } : null;
    }
    const hint = t => { if ($('hint').textContent !== t) { $('hint').textContent = t; } };
    let wordTimer = 0;
    function word(text, cls, ms = 1250) {
        const w = $('word');
        w.textContent = text; w.className = 'show ' + cls;
        clearTimeout(wordTimer);
        wordTimer = setTimeout(() => { w.className = cls; }, ms);
    }

    // ------------------------------------------------------------------ Ablauf
    let index = plan.done.length, game = null, busy = false;
    function start() {
        const s = plan.steps[index];
        list(index);
        if (!s) { inspect(); return; }
        stage.classList.remove('free');
        $('count').textContent = 'Handgriff ' + (index + 1) + ' von ' + plan.steps.length + ' · ' + plan.level;
        $('title').textContent = s.name;
        button('go'); button('second');
        hand.breath = 1; hand.out = 0; shakeScale = 1;
        ['lens', 'fly'].forEach(id => { const e = $(id); if (e) { e.remove(); } });
        show('work', true); show('ref', true); work.classList.remove('bare'); 
        home(); putRef(); dress();
        $('breath').hidden = ['paper', 'ink', 'print', 'laminate', 'dry'].indexOf(s.key) >= 0;
        game = GAMES[s.key](s.p);
        hint(game.hint);
        busy = false;
    }
    /** Messwerte abgeben. */
    function finish(raw, png) {
        if (busy) { return; }
        busy = true; mouse.down = false; quiet();
        button('go'); button('second');
        const i = index;
        const go = () => send({ a: 'step', i, r: raw, png: png || '' }).then(r => {
            if (r.wait && !r.ok) { setTimeout(go, r.wait + 50); return; }
            if (!r.ok) { if (r.gone) { lost(); } else { location.reload(); } return; }
            const s = plan.steps[i];
            plan.done.push({ key: s.key, score: r.score, word: r.word });
            plan.wait = r.wait; plan.since = performance.now();
            fx = r.fx;
            flags.delete({ print: 'pre-print', stamp: 'pre-stamp', sign: 'pre-sign', photo: 'pre-photo', foil: 'pre-foil' }[s.key]);
            if (s.key === 'laminate') { flags.add('laminated'); }
            if (s.key === 'sign' && png) { signed(png); }
            game && game.after && game.after();
            if (!game || !game.keep) { dress(); }
            word(r.word, slug(r.word));
            (r.score >= .66 ? snd.good : snd.bad)();
            list(-1);
            setTimeout(() => { index++; start(); }, 1500);
        }).catch(() => { hint('Keine Verbindung, neuer Versuch …'); setTimeout(go, 2500); });
        go();
    }
    /** Nachgezogene Unterschrift ins Dokument setzen. */
    function signed(png) {
        const el = paper.querySelector('.sig-area .sig-img, .sig-area .sig-font, .us-sig-area .sig-img, .us-sig-area .sig-font, .idc-sig .sig-img, .idc-sig .sig-font, [class*=sigarea] .sig-img, [class*=sigarea] .sig-font');
        if (!el) { return; }
        const i = document.createElement('img');
        i.className = 'sig-img'; i.src = png; i.alt = ''; i.style.transform = el.style.transform;
        el.replaceWith(i);
    }
    function lost() {
        stage.classList.add('free'); game = null; quiet();
        $('end').hidden = false;
        $('end').innerHTML = '<h2>Zu lange gebraucht</h2><p>Hier geht es nicht mehr weiter.</p>';
        const b = document.createElement('button'); b.type = 'button'; b.textContent = 'Weggehen'; b.onclick = () => leave('forgeFailed'); $('end').appendChild(b);
    }
    const leave = what => { quiet(); if (plan.test) { (window.SAMSGo || (u => { location.href = u; }))(plan.back); } else { tell(what); } };

    /** Alles fertig: unter der Lupe ansehen, bis die Farbe trocken ist. */
    function inspect() {
        busy = false; stage.classList.remove('free');
        $('count').textContent = plan.level; $('title').textContent = 'Fertig. Sieh es dir an.';
        button('go'); button('second'); $('breath').hidden = true;
        show('work', true); show('ref', true); home(); putRef(); dress();
        const lens = makeLens(2.4);
        const left = () => max(0, ceilSec((plan.wait || 0) - (performance.now() - (plan.since || 0)) / 1000));
        let shown = -1;
        game = {
            hint: '', tick() {
                lens.move(mouse.x, mouse.y);
                const l = left();
                if (l !== shown) {
                    shown = l;
                    hint(l ? 'Die Farbe braucht noch ' + l + ' Sekunden. Vergleich dein Stück so lange mit der Vorlage.' : 'Vergleich dein Stück mit der Vorlage. Was dir auffällt, fällt auch der Polizei auf.');
                    button('go', l ? 'Trocknet noch ' + l + ' s' : 'Stück einstecken', done, !l);
                }
            }, top(c) { lens.draw(c); },
        };
        hint(game.hint);
        function done() {
            button('go', 'Moment …', null, false);
            send({ a: 'finish' }).then(r => {
                if (r.wait) { plan.wait = r.wait / 1000; plan.since = performance.now(); shown = -1; return; }
                if (!r.ok) { lost(); return; }
                result(r);
            }).catch(() => { shown = -1; });
        }
    }
    const ceilSec = x => Math.ceil(x - .01);
    function result(r) {
        game = null; stage.classList.add('free'); button('go'); quiet();
        const l = $('lens'); if (l) { l.remove(); }
        const e = $('end'), add = (tag, text, cls) => { const n = document.createElement(tag); if (text) { n.textContent = text; } if (cls) { n.className = cls; } e.appendChild(n); return n; };
        e.textContent = ''; e.hidden = false;
        (r.good ? snd.good : snd.bad)();
        const q = r.quality;
        add('h2', r.good ? (q >= 85 ? 'Kaum zu unterscheiden' : q >= 60 ? 'Geht auf den ersten Blick durch' : 'Sieht man, wenn man hinsieht') : 'Unbrauchbar');
        add('p', r.good ? 'Qualität ' + q + ' %' : 'Qualität ' + q + ' %, nötig wären ' + r.min + ' %. Das Material ist weg.');
        if (!r.good && plan.gap) { add('p', 'Dir fehlt die Übung. Fang mit leichteren Dokumenten an und arbeite dich hoch.'); }
        if (r.experience) {
            const x = r.xp, bar = add('div', '', 'xp'), i = document.createElement('i');
            bar.appendChild(i);
            requestAnimationFrame(() => requestAnimationFrame(() => { i.style.width = (x.next ? clamp((x.points - x.from) / (x.next - x.from)) * 100 : 100) + '%'; }));
            add('p', 'Erfahrung +' + x.gain + ' · ' + x.rank + (x.next ? ' (' + x.points + ' von ' + x.next + ')' : ''));
            if (x.up) { add('p', 'Neuer Rang: ' + x.rank, 'up'); }
        }
        const b = add('button', plan.test ? 'Zurück zur Verwaltung' : r.good ? 'Mitnehmen' : 'Wegwerfen');
        b.type = 'button'; b.onclick = () => leave(r.good ? 'forgeDone' : 'forgeFailed');
    }

    // ------------------------------------------------------------------ Eingaben
    const spot = e => { const s = stage.getBoundingClientRect(); return { x: (e.clientX - s.left) / k, y: (e.clientY - s.top) / k }; };
    function track(e) {
        const p = spot(e);
        mouse.dx = p.x - mouse.x; mouse.dy = p.y - mouse.y; mouse.x = p.x; mouse.y = p.y;
    }
    const onUi = e => e.target.closest('button, #end, #ask');
    stage.addEventListener('pointerdown', e => {
        if (onUi(e) || e.button > 0) { return; }
        sound(); track(e);
        if (busy || !game) { return; }
        mouse.down = true; tremor(0);
        try { stage.setPointerCapture(e.pointerId); } catch (x) { /* Finger schon weg */ }
        if (game.down) { game.down(); }
    });
    stage.addEventListener('pointermove', e => { track(e); if (!busy && game && game.move) { tremor(0); game.move(); } });
    const release = () => { if (mouse.down) { mouse.down = false; if (!busy && game && game.up) { game.up(); } } };
    stage.addEventListener('pointerup', release);
    stage.addEventListener('pointercancel', release);
    stage.addEventListener('wheel', e => { e.preventDefault(); if (!busy && game && game.wheel) { game.wheel(e.deltaY > 0 ? 1 : -1); } }, { passive: false });
    addEventListener('keydown', e => {
        if (e.key === 'Shift') { hand.hold = true; }
        if (!busy && game && game.wheel && 'qQeE'.indexOf(e.key) >= 0) { game.wheel(/e/i.test(e.key) ? 1 : -1); }
        if (e.key === 'Escape') { e.preventDefault(); $('leave').click(); }
    });
    addEventListener('keyup', e => { if (e.key === 'Shift') { hand.hold = false; } });
    $('mute').onclick = () => { muted = !muted; try { localStorage.setItem('bench-mute', muted ? '1' : '0'); } catch (e) { /* gesperrt */ } muteLabel(); if (muted) { quiet(); } };
    const muteLabel = () => { $('mute').textContent = muted ? 'Ton an' : 'Ton aus'; $('mute').setAttribute('aria-pressed', String(muted)); };
    muteLabel();
    $('leave').onclick = () => { if ($('end').hidden) { $('ask').hidden = !$('ask').hidden; stage.classList.toggle('free', !$('ask').hidden); } };
    $('ask-no').onclick = () => { $('ask').hidden = true; stage.classList.remove('free'); };
    $('ask-yes').onclick = () => leave('forgeCancel');

    let before = performance.now();
    function frame(now) {
        const dt = min(.05, (now - before) / 1000);
        before = now; clock += dt;
        const paused = !$('ask').hidden;
        mouse.speed = mix(mouse.speed, hypot(mouse.dx, mouse.dy) / max(dt, .008), .4); mouse.dx = mouse.dy = 0;
        [low, top].forEach(c => { c.setTransform(px, 0, 0, px, 0, 0); c.clearRect(0, 0, W, H); });
        if (stage.style.cursor) { stage.style.cursor = ''; }
        tremor(dt);
        if (game) {
            if (game.tick && !busy && !paused) { game.tick(dt); }
            if (game && game.low) { game.low(low); }
            if (game && game.top) { game.top(top); }
        }
        requestAnimationFrame(frame);
    }

    // -------------------------------------------------------------- Hilfen fürs Zeichnen
    const canvas = (w, h) => { const c = document.createElement('canvas'); c.width = max(1, round(w)); c.height = max(1, round(h)); return c; };
    const rgb = (c, a = 1) => 'rgba(' + round(c[0]) + ',' + round(c[1]) + ',' + round(c[2]) + ',' + a + ')';
    const dice = seed => () => { seed = seed * 16807 % 2147483647; return (seed - 1) / 2147483646; };
    function round4(c, x, y, w, h, r) { c.beginPath(); c.moveTo(x + r, y); c.arcTo(x + w, y, x + w, y + h, r); c.arcTo(x + w, y + h, x, y + h, r); c.arcTo(x, y + h, x, y, r); c.arcTo(x, y, x + w, y, r); c.closePath(); }
    function label(c, t, x, y, size = 17, color = '#f1e7d2', align = 'center') { c.save(); c.font = '600 ' + size + 'px "Segoe UI", system-ui, sans-serif'; c.textAlign = align; c.textBaseline = 'middle'; c.shadowColor = 'rgba(0,0,0,.8)'; c.shadowBlur = 5; c.fillStyle = color; c.fillText(t, x, y); c.restore(); }
    function ring(c, x, y, r, f, color = '#f0c673') { c.save(); c.lineWidth = 7; c.strokeStyle = 'rgba(20,14,8,.6)'; c.beginPath(); c.arc(x, y, r, 0, 2 * PI); c.stroke(); c.strokeStyle = color; c.beginPath(); c.arc(x, y, r, -PI / 2, -PI / 2 + 2 * PI * clamp(f)); c.stroke(); c.restore(); }
    const inside = (p, x, y, w, h) => p.x >= x && p.x <= x + w && p.y >= y && p.y <= y + h;
    /** Drehknopf, der sich mit der Maus am Rand greifen lässt. */
    function dial(x, y, r, turn) {
        let last = null, a = 0;
        return {
            x, y, get a() { return a; }, set a(v) { a = v; },
            hit: () => hypot(mouse.x - x, mouse.y - y) < r * 1.25,
            grab() { last = atan2(mouse.y - y, mouse.x - x); },
            move() { if (last === null) { return; } const n = atan2(mouse.y - y, mouse.x - x); let d = n - last; if (d > PI) { d -= 2 * PI; } if (d < -PI) { d += 2 * PI; } last = n; a += d; turn(d); },
            drop() { last = null; }, get held() { return last !== null; },
            draw(c) { sprite(c, 'knob', x, y, r * 2.56, .5, .5, a); },
        };
    }
    /** Lupe: vergrößerter Ausschnitt des Werkstücks unter dem Glas. */
    function makeLens(zoom, radius = 150) {
        const d = document.createElement('div');
        d.id = 'lens'; d.style.width = d.style.height = radius * 2 + 'px';
        const p = document.createElement('div');
        p.className = 'piece'; p.appendChild(sheet.cloneNode(true)); d.appendChild(p); $('docs').appendChild(d);
        const L = {
            x: 0, y: 0, r: radius, zoom,
            move(x, y) {
                L.x = x; L.y = y;
                const b = box(), s = at.work.s * zoom;
                d.style.left = x - radius + 'px'; d.style.top = y - radius + 'px';
                d.hidden = false;
                p.style.transform = 'translate(' + (radius - (x - b.x) * zoom) + 'px,' + (radius - (y - b.y) * zoom) + 'px) scale(' + s + ')';
            },
            /** Bühnenpunkt → Punkt im Glas */
            see: (x, y) => ({ x: L.x + (x - L.x) * zoom, y: L.y + (y - L.y) * zoom }),
            draw(c) { c.save(); c.fillStyle = 'rgba(255,255,255,.05)'; c.beginPath(); c.arc(L.x, L.y, radius, 0, 2 * PI); c.fill(); c.restore(); sprite(c, 'loupe', L.x, L.y, radius * 704 / 194, .3818, .3818); },
        };
        return L;
    }

    // ================================================================== Handgriffe
    const GAMES = {

        // ---------------------------------------------------- Papier: Bögen auf dem Leuchttisch mit dem Original vergleichen
        paper(p) {
            show('work', false); show('ref', false);
            const w = card ? 300 : 262, h = card ? 190 : 371, light = { x: 100, y: 208, w: 700, h: 530 }, L = { x: 275, y: 473 }, R = { x: 625, y: 473 }, tray = card ? { x: 880, y: 370, w: 250, h: 210 } : { x: 880, y: 290, w: 250, h: 370 };
            const marks = [
                (c, s) => { c.beginPath(); for (let i = 0; i < 10; i++) { const r = i % 2 ? 24 * s : 60 * s, a = i * PI / 5 - PI / 2; c.lineTo(cos(a) * r, sin(a) * r); } c.closePath(); c.fill(); c.beginPath(); c.arc(0, 0, 76 * s, 0, 2 * PI); c.lineWidth = 7 * s; c.stroke(); },
                (c, s) => { c.beginPath(); c.moveTo(-54 * s, -62 * s); c.lineTo(54 * s, -62 * s); c.lineTo(54 * s, 4 * s); c.quadraticCurveTo(50 * s, 52 * s, 0, 78 * s); c.quadraticCurveTo(-50 * s, 52 * s, -54 * s, 4 * s); c.closePath(); c.lineWidth = 9 * s; c.stroke(); c.fillRect(-8 * s, -46 * s, 16 * s, 96 * s); c.fillRect(-40 * s, -20 * s, 80 * s, 16 * s); },
                (c, s) => { c.lineWidth = 10 * s; for (let j = -2; j <= 2; j++) { c.beginPath(); for (let x = -76; x <= 76; x += 4) { c.lineTo(x * s, (j * 30 + sin(x / 15) * 11) * s); } c.stroke(); } },
                (c, s) => { c.beginPath(); for (let i = 0; i < 16; i++) { const r = i % 2 ? 16 * s : (i % 4 ? 48 : 78) * s, a = i * PI / 8 - PI / 2; c.lineTo(cos(a) * r, sin(a) * r); } c.closePath(); c.fill(); },
            ];
            const bake = (s, lit) => {
                const c = canvas(w * 2, h * 2), g = c.getContext('2d'), z = dice(s.grain + 11), t = s.tone;
                g.scale(2, 2);
                g.fillStyle = lit ? rgb(t.map(v => min(255, v + 6))) : rgb(t.map(v => v - 6)); g.fillRect(0, 0, w, h);
                for (let i = 0; i < 1500; i++) { const v = z() * (lit ? .055 : .03); g.fillStyle = z() > .5 ? 'rgba(255,255,255,' + v + ')' : 'rgba(110,90,60,' + v + ')'; g.fillRect(z() * w, z() * h, 1 + z() * 5, 1 + z() * 3); }
                g.save(); g.translate(w * .5, h * .5); g.filter = 'blur(1.6px)'; g.globalAlpha = lit ? .34 : .035; g.fillStyle = g.strokeStyle = 'rgb(112,98,74)'; marks[s.mark](g, s.scale * (card ? .92 : 1.15)); g.restore();
                g.lineWidth = .9; g.globalAlpha = lit ? .85 : .3;
                for (let i = 0; i < s.fibres; i++) { const x = z() * w, y = z() * h, a = z() * 7; g.strokeStyle = ['#b8332c', '#2f59b5', '#2c8a4a'][i % 3]; g.beginPath(); g.moveTo(x, y); g.quadraticCurveTo(x + cos(a) * 6 + 3, y + sin(a) * 6, x + cos(a) * 12, y + sin(a) * 12); g.stroke(); }
                return c;
            };
            const orig = { spec: p.orig, x: L.x, y: L.y, fixed: 1 }, list = p.sheets.map((s, i) => ({ i, spec: s, x: 1300 + (i % 2) * 90, y: (card ? 190 : 270) + i * (card ? 76 : 48), r: (i * 37 % 9 - 4) / 100 }));
            [orig, ...list].forEach(s => { s.on = bake(s.spec, true); s.off = bake(s.spec, false); s.home = [s.x, s.y]; });
            let held = null, gx = 0, gy = 0, chosen = null;
            const draw = (c, s) => {
                const lit = inside({ x: s.x, y: s.y }, light.x, light.y, light.w, light.h) && s !== held;
                c.save(); c.translate(s.x, s.y); c.rotate(lit ? 0 : s.r || 0);
                c.shadowColor = 'rgba(0,0,0,' + (lit ? .12 : .5) + ')'; c.shadowBlur = s === held ? 26 : 7; c.shadowOffsetX = s === held ? 12 : 2; c.shadowOffsetY = s === held ? 16 : 3;
                c.fillStyle = '#fff';
                if (card) { round4(c, -w / 2, -h / 2, w, h, 12); c.fill(); c.shadowColor = 'transparent'; c.clip(); } else { c.fillRect(-w / 2, -h / 2, w, h); c.shadowColor = 'transparent'; }
                c.drawImage(lit ? s.on : s.off, -w / 2, -h / 2, w, h);
                c.restore();
            };
            return {
                hint: card ? 'Leg die Rohlinge auf den Leuchttisch und vergleiche Ton, Wasserzeichen und Fasern mit dem Original. Den richtigen legst du auf die Arbeitsfläche.' : 'Leg die Bögen auf den Leuchttisch und vergleiche Ton, Wasserzeichen und Fasern mit dem Original. Den richtigen legst du auf die Arbeitsfläche.',
                down() { for (const s of list.slice().reverse()) { if (inside(mouse, s.x - w / 2, s.y - h / 2, w, h)) { held = s; gx = s.x - mouse.x; gy = s.y - mouse.y; list.splice(list.indexOf(s), 1); list.push(s); snd.paper(); return; } } },
                up() {
                    if (!held) { return; }
                    const s = held; held = null; snd.paper();
                    if (inside(s, tray.x, tray.y, tray.w, tray.h)) { chosen = s; finish({ pick: s.i }); return; }
                    if (inside(s, light.x, light.y, light.w, light.h)) { list.forEach(o => { if (o !== s && abs(o.x - R.x) < 40 && abs(o.y - R.y) < 40) { [o.x, o.y] = o.home; } }); s.x = R.x; s.y = R.y; }
                },
                tick() { if (held) { held.x = mouse.x + gx; held.y = mouse.y + gy; } },
                low(c) {
                    sprite(c, 'lightbox', 450, 473, 827);
                    c.save(); c.setLineDash([14, 10]); c.lineWidth = 3; c.strokeStyle = held && inside(held, tray.x, tray.y, tray.w, tray.h) ? '#f0c673' : 'rgba(240,226,190,.6)'; round4(c, tray.x, tray.y, tray.w, tray.h, 10); c.stroke(); c.restore();
                    label(c, 'Arbeitsfläche', tray.x + tray.w / 2, tray.y + tray.h / 2 - 12, 22); label(c, 'Den richtigen hierher', tray.x + tray.w / 2, tray.y + tray.h / 2 + 18, 17);
                    draw(c, orig); list.forEach(s => draw(c, s));
                    label(c, plan.original ? 'Original' : 'Muster', L.x, L.y + h / 2 + 24, 18, '#3a3020');
                },
                top(c) { pointer(held); },
                keep: true, after() { if (chosen) { chosen.x = tray.x + tray.w / 2; chosen.y = tray.y + tray.h / 2; } },
            };
        },

        // ---------------------------------------------------- Farbe: tropfenweise mischen, rühren, auf dem Streifen vergleichen
        ink(p) {
            show('work', false); show('ref', false);
            const inks = [['ink_c', [0, 160, 215]], ['ink_m', [215, 20, 122]], ['ink_y', [246, 200, 10]], ['ink_k', [24, 25, 28]], ['ink_w', [235, 240, 244]]].map(([n, c], i) => ({ n, c, i, x: 700 + i * 118, y: 292 }));
            const bowl = { x: 400, y: 570, rx: 208, ry: 176 }, strip = { x: 770, y: 452, w: 420, h: 318 };
            const a = [0, 0, 0, 0];
            let mixed = 1, shown = [255, 255, 255], pour = null, wait = 0, drops = [], blobs = [], strokes = [], cur = null, swirl = 0, eye = '', count = 0;
            const value = () => { const r = [255, 255, 255]; plan.inks.forEach((t, i) => t.forEach((v, j) => { r[j] *= Math.pow(v, a[i]); })); return r; };
            const wet = c => c.map(v => v * .86); // nass wirkt die Farbe dunkler
            const lab = c => { const l = c.map(v => (v /= 255) <= .04045 ? v / 12.92 : Math.pow((v + .055) / 1.055, 2.4)), f = t => t > .008856 ? Math.cbrt(t) : 7.787 * t + 16 / 116, x = f((.4124 * l[0] + .3576 * l[1] + .1805 * l[2]) / .95047), y = f(.2126 * l[0] + .7152 * l[1] + .0722 * l[2]), z = f((.0193 * l[0] + .1192 * l[1] + .9505 * l[2]) / 1.08883); return [116 * y - 16, 500 * (x - y), 200 * (y - z)]; };
            /** Geschultes Auge: Ab dem empfohlenen Rang sieht man, was fehlt. */
            const judge = c => {
                if (plan.gap || (plan.experience && !plan.rank)) { return ''; }
                const t = lab(p.target), g = lab(c), d = [g[0] - t[0], g[1] - t[1], g[2] - t[2]];
                if (hypot(...d) < 5) { return 'Das passt.'; }
                const i = d.map(abs).indexOf(max(...d.map(abs)));
                return ['Zu ' + (d[0] > 0 ? 'hell' : 'dunkel'), 'Zu ' + (d[1] > 0 ? 'rötlich' : 'grünlich'), 'Zu ' + (d[2] > 0 ? 'gelblich' : 'bläulich')][i] + '.';
            };
            const done = () => finish({ a });
            return {
                hint: 'Flasche anklicken und halten: tropft in die Schale. In der Schale rühren. Mit dem Pinsel auf den Streifen streichen und mit dem Original vergleichen.',
                down() {
                    pour = inks.find(i => inside(mouse, i.x - 52, i.y - 104, 104, 208)) || null; wait = 0;
                    if (inside(mouse, strip.x, strip.y, strip.w, strip.h) && count) { cur = { p: [[mouse.x, mouse.y]], c: shown.slice(), t: 0 }; strokes.push(cur); if (strokes.length > 7) { strokes.shift(); } }
                },
                up() { pour = null; if (cur) { cur.done = 1; cur = null; button('go', 'Farbe übernehmen', done); } hum('stir', 0); },
                move() { if (cur && inside(mouse, strip.x, strip.y, strip.w, strip.h)) { cur.p.push([mouse.x, mouse.y]); if (random() < .3) { hiss(1800, .05, .08); } } },
                tick(dt) {
                    if (pour) {
                        wait -= dt;
                        if (wait <= 0) { wait = .42; drops.push({ i: pour.i, y: 350, v: 0, x: bowl.x + (random() - .5) * 60 }); }
                    }
                    drops = drops.filter(d => {
                        d.v += 2600 * dt; d.y += d.v * dt;
                        if (d.y < bowl.y - 20) { return true; }
                        if (d.i === 4) { a.forEach((v, i) => { a[i] = v * .9; }); } else { a[d.i] = min(30, a[d.i] + 1); count++; }
                        blobs.push({ x: d.x, y: bowl.y - 10 + random() * 40, r: 16, c: inks[d.i].c, a: 1 }); if (blobs.length > 26) { blobs.shift(); }
                        mixed = max(0, mixed - .3); snd.drop();
                        return false;
                    });
                    const dx = (mouse.x - bowl.x) / bowl.rx, dy = (mouse.y - bowl.y) / bowl.ry, stir = mouse.down && !pour && !cur && dx * dx + dy * dy < 1.1;
                    if (stir) {
                        const s = clamp(mouse.speed / 900); swirl += s * dt * 7; mixed = min(1, mixed + s * dt * .95);
                        blobs.forEach(b => { b.a -= s * dt * 1.1; b.r += s * dt * 60; const r = .9 * s * dt * 3, x = b.x - bowl.x, y = b.y - bowl.y; b.x = bowl.x + x * cos(r) - y * sin(r); b.y = bowl.y + x * sin(r) + y * cos(r); });
                        blobs = blobs.filter(b => b.a > 0);
                    }
                    hum('stir', stir ? clamp(mouse.speed / 900) * .1 : 0, 500);
                    const v = value(); shown = shown.map((c, i) => mix(c, v[i], min(1, dt * 6 * mixed * mixed)));
                    strokes.forEach(s => { if (s.done && s.t < 1) { s.t = min(1, s.t + dt / 1.3); if (s.t === 1) { eye = judge(s.c); } } });
                },
                low(c) {
                    sprite(c, 'bowl', bowl.x + 4, bowl.y + 12, 640 * .92, .5, .5);
                    if (count) {
                        const f = clamp(count / 9, .35, 1), rx = bowl.rx * mix(.62, 1, f), ry = bowl.ry * mix(.62, 1, f), col = wet(shown);
                        c.save(); c.beginPath(); c.ellipse(bowl.x, bowl.y, rx, ry, 0, 0, 2 * PI); c.shadowColor = 'rgba(0,0,0,.35)'; c.shadowBlur = 8;
                        const g = c.createRadialGradient(bowl.x - rx * .3, bowl.y - ry * .4, 10, bowl.x, bowl.y, rx); g.addColorStop(0, rgb(col.map(v => v + (255 - v) * .1))); g.addColorStop(.75, rgb(col)); g.addColorStop(1, rgb(col.map(v => v * .72))); c.fillStyle = g; c.fill(); c.shadowColor = 'transparent'; c.clip();
                        blobs.forEach(b => { const q = c.createRadialGradient(b.x, b.y, 0, b.x, b.y, b.r); q.addColorStop(0, rgb(b.c, .85 * b.a)); q.addColorStop(.7, rgb(b.c, .5 * b.a)); q.addColorStop(1, rgb(b.c, 0)); c.fillStyle = q; c.fillRect(b.x - b.r, b.y - b.r, b.r * 2, b.r * 2); });
                        c.lineWidth = 3; c.strokeStyle = 'rgba(255,255,255,.12)'; for (let i = 0; i < 3; i++) { c.beginPath(); c.ellipse(bowl.x, bowl.y, rx * (.3 + i * .22), ry * (.3 + i * .22), 0, swirl + i, swirl + i + 1.9); c.stroke(); }
                        c.fillStyle = 'rgba(255,255,255,.35)'; c.beginPath(); c.ellipse(bowl.x - rx * .42, bowl.y - ry * .5, rx * .2, ry * .07, -.5, 0, 2 * PI); c.fill(); c.restore();
                    }
                    inks.forEach(i => sprite(c, i.n, i.x + 6, i.y, 152, .46, .53, 0, pour && pour.i === i.i ? .75 : 1));
                    // Streifen: links der Ton vom Original, rechts die eigenen Striche
                    c.save(); c.shadowColor = 'rgba(0,0,0,.5)'; c.shadowBlur = 12; c.shadowOffsetY = 4; c.fillStyle = '#f7f4ea'; c.fillRect(strip.x, strip.y, strip.w, strip.h); c.restore();
                    c.save(); c.beginPath(); c.rect(strip.x, strip.y, strip.w, strip.h); c.clip();
                    c.fillStyle = rgb(p.target); for (let i = 0; i < 4; i++) { c.fillRect(strip.x + 22, strip.y + 24 + i * 74, strip.w - 44, 26); }
                    strokes.forEach(s => { c.strokeStyle = rgb(s.c.map((v, i) => mix(wet(s.c)[i], v, ease(s.t)))); c.lineCap = c.lineJoin = 'round'; c.lineWidth = 34; c.beginPath(); s.p.forEach((q, i) => c[i ? 'lineTo' : 'moveTo'](q[0], q[1])); if (s.p.length === 1) { c.lineTo(s.p[0][0] + 1, s.p[0][1]); } c.stroke(); if (s.t < 1) { c.strokeStyle = 'rgba(255,255,255,' + .22 * (1 - s.t) + ')'; c.lineWidth = 7; c.translate(-4, -8); c.stroke(); c.translate(4, 8); } });
                    c.restore();
                    label(c, 'Farbbalken vom Original. Streich daneben, nass wirkt dunkler.', strip.x + strip.w / 2, strip.y - 18, 16);
                    if (eye) { label(c, eye, strip.x + 110, strip.y + strip.h + 32, 21, '#f0c673'); }
                },
                top(c) {
                    if (pour) { sprite(c, 'dropper', bowl.x, 350, 84, .5, .985); }
                    drops.forEach(d => { c.fillStyle = rgb(inks[d.i].c); c.beginPath(); c.ellipse(d.x, d.y, 7, 11, 0, 0, 2 * PI); c.fill(); });
                    const dx = (mouse.x - bowl.x) / bowl.rx, dy = (mouse.y - bowl.y) / bowl.ry;
                    if (!pour && dx * dx + dy * dy < 1.25) { sprite(c, 'rod', mouse.x, mouse.y, 380, .068, .932); } else if (inside(mouse, strip.x, strip.y, strip.w, strip.h)) { brush(c, count ? wet(shown) : null); } else { pointer(pour); }
                },
            };
        },

        // ---------------------------------------------------- Druck: Magenta- und Gelbplatte mit Stellschrauben auf Deckung bringen, dann rakeln
        print(p) {
            const off = [p.m[0], p.m[1], p.y[0], p.y[1]], per = (card ? 1.1 : 3) / (2 * PI), b0 = card ? { x: 690, y: 555, s: min(700 / size.w, 540 / size.h) } : { x: 690, y: 555, s: 560 / size.h };
            place('work', b0);
            flags.delete('pre-print'); flags.add('fx-reg');
            const id = 'fxlive';
            const filter = () => { const q = off.map(v => (v * MM).toFixed(2)); return '<svg width="0" height="0" style="position:absolute"><filter id="' + id + '" x="0" y="0" width="1" height="1" color-interpolation-filters="sRGB"><feColorMatrix in="SourceGraphic" values="1 0 0 0 0 0 0 0 0 1 0 0 0 0 1 0 0 0 1 0" result="c"/><feOffset in="SourceGraphic" dx="' + q[0] + '" dy="' + q[1] + '"/><feColorMatrix values="0 0 0 0 1 0 1 0 0 0 0 0 0 0 1 0 0 0 1 0" result="m"/><feOffset in="SourceGraphic" dx="' + q[2] + '" dy="' + q[3] + '"/><feColorMatrix values="0 0 0 0 1 0 0 0 0 1 0 0 1 0 0 0 0 0 1 0" result="y"/><feBlend in="m" in2="c" mode="multiply" result="a"/><feBlend in="y" in2="a" mode="multiply"/><feComposite in2="SourceAlpha" operator="in"/></filter></svg>'; };
            const live = () => { $('fx-filter').innerHTML = fx.filter.replace(/<svg[\s\S]*<\/svg>/, '') + filter(); sheet.style.setProperty('--fx-reg', 'url(#' + id + ')'); };
            dress(); live();
            const names = ['Magenta ↔', 'Magenta ↕', 'Gelb ↔', 'Gelb ↕'], knobs = names.map((n, i) => dial(112 + (i % 2) * 132, 500 + (i > 1 ? 170 : 0), 44, d => { if (phase) { return; } off[i] = clamp(off[i] + d * per, -9, 9); live(); if (abs(d) > .02) { hum('screw', .03, 2400); } }));
            let phase = 0, y = 0, v = [], lastY = 0, t = 0;
            const B = box(), topY = B.y - 34, endY = B.y + B.h + 24;
            y = topY;
            const mask = () => { const q = clamp((y - B.y) / B.h) * 100, m = 'linear-gradient(#000 ' + q + '%, rgba(0,0,0,.34) ' + (q + .6) + '%)'; paper.style.webkitMaskImage = paper.style.maskImage = m; };
            mask();
            const mark = (c, x, yy) => { // Passermarke stark vergrößert
                const z = card ? 30 : 11;
                c.save(); c.beginPath(); c.arc(x, yy, 96, 0, 2 * PI); c.fillStyle = '#fbfaf5'; c.fill(); c.clip(); c.globalCompositeOperation = 'multiply'; c.lineWidth = 3;
                [['#00a6da', 0, 0], ['#e0157f', off[0], off[1]], ['#f5cd00', off[2], off[3]]].forEach(([col, dx, dy]) => { c.strokeStyle = col; c.beginPath(); c.arc(x + dx * z, yy + dy * z, 28, 0, 2 * PI); c.moveTo(x + dx * z - 58, yy + dy * z); c.lineTo(x + dx * z + 58, yy + dy * z); c.moveTo(x + dx * z, yy + dy * z - 58); c.lineTo(x + dx * z, yy + dy * z + 58); c.stroke(); });
                c.restore(); c.save(); c.lineWidth = 9; c.strokeStyle = '#c8a55b'; c.shadowColor = 'rgba(0,0,0,.6)'; c.shadowBlur = 10; c.shadowOffsetY = 4; c.beginPath(); c.arc(x, yy, 98, 0, 2 * PI); c.stroke(); c.restore();
            };
            return {
                hint: 'Dreh an den Stellschrauben (ziehen oder Mausrad), bis alle Farben genau übereinander liegen. Dann zieh die Rakel in einem gleichmäßigen Zug nach unten.',
                down() { const n = knobs.find(q => q.hit()); if (n && !phase) { n.grab(); return; } if (abs(mouse.y - y) < 60 && abs(mouse.x - B.x - B.w / 2) < B.w / 2 + 40) { phase = 1; lastY = mouse.y; } },
                move() { knobs.forEach(q => q.move()); },
                up() { knobs.forEach(q => q.drop()); hum('screw', 0); if (phase === 1) { phase = 2; } },
                wheel(d) { const n = knobs.findIndex(q => q.hit()); if (n >= 0 && !phase) { knobs[n].a += d * .17; off[n] = clamp(off[n] + d * .17 * per, -9, 9); live(); hiss(2600, .05, .03); } },
                tick(dt) {
                    if (phase !== 1 || !mouse.down) { if (phase === 2) { hum('pull', 0); } if (phase === 2 && mouse.down && abs(mouse.y - y) < 80) { phase = 1; lastY = mouse.y; } if (phase === 2) { t += dt; v.push(0); } return; }
                    const want = mouse.y - lastY; lastY = mouse.y;
                    const step = max(0, min(want, 1500 * dt)); y += step; t += dt;
                    if (y > B.y && y < B.y + B.h) { v.push(step / dt); }
                    hum('pull', clamp(step / dt / 900) * .16, 420 + step / dt * .5); mask();
                    if (y >= endY) {
                        // gleitendes Mittel, damit einzelne Mausmeldungen nicht zählen
                        const s = []; for (let i = 0; i + 6 <= v.length; i += 3) { s.push(v.slice(i, i + 6).reduce((x, q) => x + q, 0) / 6); }
                        const m = s.reduce((x, q) => x + q, 0) / max(1, s.length), sd = Math.sqrt(s.reduce((x, q) => x + (q - m) * (q - m), 0) / max(1, s.length));
                        paper.style.webkitMaskImage = paper.style.maskImage = '';
                        finish({ m: [off[0], off[1]], y: [off[2], off[3]], cv: s.length < 4 ? 1.2 : sd / max(1, m) + (t < .5 ? .5 : 0), t });
                    }
                },
                low(c) { c.save(); c.fillStyle = '#a57a45'; c.shadowColor = 'rgba(0,0,0,.6)'; c.shadowBlur = 16; c.shadowOffsetY = 6; const q = 26; c.fillRect(B.x - q, B.y - q, B.w + q * 2, q); c.fillRect(B.x - q, B.y + B.h, B.w + q * 2, q); c.fillRect(B.x - q, B.y, q, B.h); c.fillRect(B.x + B.w, B.y, q, B.h); c.restore(); },
                top(c) {
                    mark(c, 178, 290);
                    label(c, 'Passermarke', 178, 408, 16);
                    knobs.forEach((q, i) => { q.draw(c); label(c, names[i], q.x, q.y + 66, 16); });
                    sprite(c, 'squeegee', B.x + B.w / 2, y, (B.w + 40) * 810 / 750, .5, .72);
                    if (!phase) { label(c, 'Rakel hier nach unten ziehen', B.x + B.w + 160, y + 4, 16); }
                    pointer(mouse.down);
                },
                after() { flags.delete('fx-reg'); $('fx-filter').innerHTML = ''; },
            };
        },

        // ---------------------------------------------------- Zuschneiden: Skalpell am Stahllineal entlang
        cut(p) {
            const sc = card ? min(720 / size.w, 600 / size.h) : 670 / size.h;
            place('work', { x: 620, y: 512, s: sc }); work.classList.add('bare');
            const B = box(), q = mm(), bleed = card ? 34 : 24, order = p.sides === 4 ? [3, 0, 1, 2] : [0, 1];
            // Seite: Start, Richtung, Außenseite
            const side = [
                { a: [B.x + B.w, B.y], d: [0, 1], n: [1, 0], l: B.h }, { a: [B.x + B.w, B.y + B.h], d: [-1, 0], n: [0, 1], l: B.w }, { a: [B.x, B.y + B.h], d: [0, -1], n: [-1, 0], l: B.h }, { a: [B.x, B.y], d: [1, 0], n: [0, -1], l: B.w }];
            const cuts = {}, drops = [];
            let n = 0, path = null, cutting = false, s = 0, slip = 0, dev = 0, over = 0;
            const cur = () => side[order[n]];
            const climb = 34 - plan.gap * 5;
            const local = o => { const S = cur(); return [(o.x - S.a[0]) * S.d[0] + (o.y - S.a[1]) * S.d[1], (o.x - S.a[0]) * S.n[0] + (o.y - S.a[1]) * S.n[1]]; };
            const world = (S, a, b) => [S.a[0] + S.d[0] * a + S.n[0] * b, S.a[1] + S.d[1] * a + S.n[1] * b];
            shakeScale = card ? .8 : .9;
            const poly = c => { c.beginPath(); c.rect(B.x - bleed, B.y - bleed, B.w + bleed * 2, B.h + bleed * 2); };
            return {
                hint: 'Setz am Ring an und zieh das Skalpell am Lineal entlang bis ans Ende. Leicht gegen das Lineal drücken hilft, zu fest rutscht die Klinge ab.',
                down() { if (!cur()) { return; } const [a, b] = local(hand); cutting = abs(a - s) < 36 && abs(b) < 40; if (cutting && !path) { path = [[0, clamp(b, -8, 3)]]; dev = clamp(b, -8, 3); } },
                up() { cutting = false; hum('cut', 0); },
                tick(dt) {
                    if (!cutting) { hum('cut', 0); return; }
                    const S = cur(), [a, b] = local(hand);
                    if (a < s - 40) { return; }
                    const fast = mouse.speed > 1100 ? (mouse.speed - 1100) / 260 : 0;
                    // Das Lineal liegt außen: Dagegen drücken führt die Klinge, zu fest klettert sie darüber
                    if (b > climb && !over) { over = .5; slip = -(5 + random() * 7) * (1 + plan.gap * .3); snd.rip(); }
                    over = max(0, over - dt); slip *= Math.pow(.05, dt);
                    const want = min(b, 1.2) + slip + (random() - .5) * fast;
                    dev = mix(dev, clamp(want, -30, 14), min(1, dt * 26));
                    const to = min(S.l, max(s, a));
                    if (to > s + 1.5 || to >= S.l) { s = to; path.push([s, dev]); }
                    hum('cut', clamp(mouse.speed / 700) * .13, 3200);
                    if (s >= S.l - 6) {
                        const d = []; let j = 0;
                        for (let i = 0; i < 40; i++) { const x = i / 39 * S.l; while (j < path.length - 2 && path[j + 1][0] < x) { j++; } const u = path[j], w = path[min(j + 1, path.length - 1)], f = w[0] > u[0] ? clamp((x - u[0]) / (w[0] - u[0])) : 0; d.push(+(mix(u[1], w[1], f) / q).toFixed(3)); }
                        cuts[order[n]] = { d, path }; drops.push({ i: order[n], t: 0 }); path = null; s = 0; cutting = mouse.down = false; hum('cut', 0); snd.paper();
                        if (++n >= order.length) { finish({ sides: [0, 1, 2, 3].slice(0, p.sides).map(i => cuts[i].d) }); }
                    }
                },
                low(c) {
                    drops.forEach(d => { d.t = min(1, d.t + .03); });
                    c.save(); c.shadowColor = 'rgba(0,0,0,.5)'; c.shadowBlur = 16; c.shadowOffsetY = 5; c.fillStyle = '#f6f4ec';
                    const e = i => cuts[i] ? 0 : bleed; c.fillRect(B.x - e(2), B.y - e(3), B.w + e(2) + e(0), B.h + e(3) + e(1)); c.restore();
                    drops.forEach(d => { if (d.t >= 1) { return; } const S = side[d.i], [x, y] = world(S, 0, 0), m = ease(d.t); c.save(); c.globalAlpha = 1 - m; c.translate(S.n[0] * 60 * m, S.n[1] * 60 * m + 20 * m); c.fillStyle = '#f6f4ec'; const [x2, y2] = world(S, S.l, bleed); c.fillRect(min(x, x2), min(y, y2), abs(x2 - x), abs(y2 - y)); c.restore(); });
                },
                top(c) {
                    // Schnittmarken
                    c.save(); c.strokeStyle = 'rgba(30,30,30,.8)'; c.lineWidth = 1.4;
                    [[0, 0, -1, -1, 2, 3], [1, 0, 1, -1, 0, 3], [0, 1, -1, 1, 2, 1], [1, 1, 1, 1, 0, 1]].forEach(([x, y, sx, sy, h, v]) => { const X = B.x + B.w * x, Y = B.y + B.h * y; c.beginPath(); if (!cuts[h]) { c.moveTo(X + sx * 5, Y); c.lineTo(X + sx * (bleed - 3), Y); } if (!cuts[v]) { c.moveTo(X, Y + sy * 5); c.lineTo(X, Y + sy * (bleed - 3)); } c.stroke(); }); c.restore();
                    Object.keys(cuts).concat(path ? ['now'] : []).forEach(i => { const S = i === 'now' ? cur() : side[i], P = i === 'now' ? path : cuts[i].path; c.save(); c.lineWidth = i === 'now' ? 2 : 1.5; c.strokeStyle = 'rgba(20,32,28,.85)'; c.beginPath(); P.forEach((o, j) => { const w = world(S, o[0], o[1]); c[j ? 'lineTo' : 'moveTo'](w[0], w[1]); }); c.stroke(); c.restore(); });
                    const S = cur(); if (!S) { return; }
                    const m = world(S, S.l / 2, 3), rot = atan2(S.d[1], S.d[0]), len = max(S.l + 90, 560) * 1080 / 1032;
                    c.save(); c.translate(m[0], m[1]); c.rotate(rot); c.scale(1, S.d[0] * S.n[1] - S.d[1] * S.n[0] > 0 ? -1 : 1); sprite(c, 'ruler', 0, 0, len, .5, .82); c.restore();
                    if (!cutting) { const [x, y] = world(S, s, path ? dev : 0); ring(c, x, y, 17 + 3 * sin(clock * 5), 1); c.save(); c.strokeStyle = '#f0c673'; c.lineWidth = 4; c.lineCap = 'round'; c.translate(x + S.d[0] * 34, y + S.d[1] * 34); c.rotate(rot); c.globalAlpha = .5 + .5 * sin(clock * 5); c.beginPath(); c.moveTo(0, 0); c.lineTo(34, 0); c.moveTo(24, -9); c.lineTo(34, 0); c.lineTo(24, 9); c.stroke(); c.restore(); }
                    const pt = cutting ? world(S, s, dev) : [hand.x, hand.y];
                    sprite(c, 'scalpel', pt[0], pt[1], 380, .057, .943);
                },
            };
        },

        // ---------------------------------------------------- Stempeln: Kissen, Lage, Winkel, Druck
        stamp(p) {
            const el = paper.querySelector('.sig-stamp, .idc-seal');
            flags.delete('pre-stamp'); dress();
            home();
            const e0 = rectOf(el), z = card ? 1.35 : min(2.05, 360 / max(e0.h, 1), 480 / max(e0.w, 1)), s = at.work.s * z;
            const cx = (e0.x + e0.w / 2 - at.work.x) / at.work.s, cy = (e0.y + e0.h / 2 - at.work.y) / at.work.s;
            place('work', { s, x: 690 - cx * s, y: 470 - cy * s });
            const T = rectOf(el), C = { x: T.x + T.w / 2, y: T.y + T.h / 2 }, q = mm(), roundish = T.w < T.h * 1.3, R = roundish ? T.w / 2 : 0;
            const base = el.style.cssText; let imprint = null;
            el.style.visibility = 'hidden';
            let rot = p.r, ink = 0, press = 0, slip = 0, from = null, state = 'idle', pad = 0;
            const PAD = { x: 170, y: 690, w: 300 }, inPad = () => abs(mouse.x - PAD.x) < 130 && abs(mouse.y - PAD.y) < 100;
            const guide = !plan.gap && (plan.lead > 0 || plan.tol > 1.1);
            shakeScale = 1.3;
            return {
                hint: 'Drück den Stempel ins Kissen, dreh ihn mit dem Mausrad (oder Q und E) gerade und setz ihn dort auf, wo er auf der Vorlage sitzt. Halten = Druck aufbauen.',
                wheel(d) { if (state === 'idle') { rot = clamp(rot + d * 1.5, -180, 180); hiss(1600, .03, .03); } },
                down() { if (inPad()) { state = 'pad'; pad = 0; snd.thud(); return; } if (ink > .05) { state = 'press'; press = 0; slip = 0; from = { x: hand.x, y: hand.y, mx: mouse.x, my: mouse.y }; hiss(300, .2, .08, 'lowpass'); } else { hint('Der Stempel ist trocken. Drück ihn erst ins Kissen.'); } },
                tick(dt) {
                    if (state === 'pad') { pad = min(1, pad + dt * 1.6); ink = min(1.9, ink + dt * 1.15); }
                    if (state === 'press') { press = min(2, press + dt * 1.05); slip = max(slip, hypot(mouse.x - from.mx, mouse.y - from.my) * .45 + plan.shake * 1.2 * press); }
                },
                up() {
                    if (state === 'pad') { state = 'idle'; return; }
                    if (state !== 'press') { return; }
                    state = 'done'; snd.thud();
                    const x = (from.x - C.x) / q, y = (from.y - C.y) / q, f = ink * press;
                    el.style.cssText = base; imprint = 1;
                    fx = Object.assign({}, fx, { cls: fx.cls + ' fx-stamp', style: fx.style + '--fx-stamp:translate(' + x + 'mm,' + y + 'mm) rotate(' + rot + 'deg);--fx-stamp-o:' + clamp(f, .18, 1) + ';--fx-stamp-b:' + (max(0, f - 1.15) * .9 + max(0, .7 - f) * .5) + 'px;--fx-slip:' + min(4, slip / q) + 'mm;' });
                    dress();
                    finish({ x, y, r: rot, ink, press, slip: slip / q });
                },
                low(c) { sprite(c, 'inkpad', PAD.x, PAD.y, PAD.w); },
                top(c) {
                    label(c, ink < .15 ? 'Stempel: trocken' : ink < .75 ? 'Stempel: zu wenig Farbe' : ink < 1.25 ? 'Stempel: gut eingefärbt' : 'Stempel: tropft fast', PAD.x, PAD.y - 128, 18, ink < .15 || ink > 1.25 ? '#ffb072' : ink < .75 ? '#f1d176' : '#8fe09f');
                    if (guide && !imprint) { c.save(); c.strokeStyle = 'rgba(70,70,80,.45)'; c.lineWidth = 1.5; c.setLineDash([5, 6]); if (roundish) { c.beginPath(); c.arc(C.x, C.y, R, 0, 2 * PI); c.stroke(); } else { c.strokeRect(T.x, T.y, T.w, T.h); } c.restore(); }
                    if (state === 'done') { return; }
                    const h = state === 'press' ? from : hand, down = state === 'press' || state === 'pad';
                    // Kante der Stempelplatte mit Kerbe, die nach oben zeigt
                    c.save(); c.translate(h.x, h.y); c.rotate(rot * PI / 180); c.lineWidth = 2.5; c.strokeStyle = 'rgba(125,31,34,.95)'; c.fillStyle = 'rgba(125,31,34,.12)'; c.beginPath(); if (roundish) { c.arc(0, 0, R, 0, 2 * PI); } else { c.rect(-T.w / 2, -T.h / 2, T.w, T.h); } c.fill(); c.stroke(); c.fillStyle = '#e8442e'; const t = roundish ? R : T.h / 2; c.beginPath(); c.moveTo(-9, -t - 12); c.lineTo(9, -t - 12); c.lineTo(0, -t + 1); c.fill(); c.restore();
                    const w = (roundish ? max(R * 2, 90) : min(T.w * .8, 230)) * 403 / 248;
                    sprite(c, 'stamp', h.x, h.y - (down ? 2 : 26), w * (down ? .97 : 1.02), .475, .72, 0, down ? .95 : .62);
                    if (state === 'press') { ring(c, h.x, h.y, 60, press / 1.6, press * ink < .7 ? '#f1d176' : press * ink < 1.15 ? '#8fe09f' : '#ff8c7e'); }
                },
            };
        },

        // ---------------------------------------------------- Unterschrift: auf dem Leuchttisch nachziehen
        sign(p) {
            show('work', false);
            const X = 150, Y = 306, S = .88, box2 = { w: 1000, h: 280 }, tpl = canvas(1000, 280), cells = [];
            /** Vorlage ins Feld einpassen, blass durchscheinen lassen und die Kästchen mit Tinte für die Bewertung merken. */
            const template = (src, w, h) => {
                const c = canvas(w, h), g = c.getContext('2d', { willReadFrequently: true }); src(g);
                const d = g.getImageData(0, 0, c.width, c.height).data, dark = (x, y) => { const i = (y * c.width + x) * 4; return d[i + 3] > 90 && d[i] + d[i + 1] + d[i + 2] < 620; };
                let x0 = w, y0 = h, x1 = 0, y1 = 0;
                for (let y = 0; y < c.height; y++) { for (let x = 0; x < c.width; x++) { if (dark(x, y)) { x0 = min(x0, x); x1 = max(x1, x); y0 = min(y0, y); y1 = max(y1, y); } } }
                if (x1 <= x0 || y1 <= y0) { return; }
                const f = min(900 / (x1 - x0), 236 / (y1 - y0)), ox = 500 - (x0 + x1) / 2 * f, oy = 140 - (y0 + y1) / 2 * f, seen = new Set(), t = tpl.getContext('2d');
                for (let y = y0; y <= y1; y++) { for (let x = x0; x <= x1; x++) { if (dark(x, y)) { seen.add(floor((oy + y * f) / 8) * 125 + clamp(floor((ox + x * f) / 8), 0, 124)); } } }
                cells.push(...seen);
                t.filter = 'blur(.8px)'; t.globalAlpha = .36; t.drawImage(c, ox, oy, w * f, h * f);
            };
            if (p.png) { const i = new Image(); i.onload = () => template(g => g.drawImage(i, 0, 0), i.naturalWidth, i.naturalHeight); i.src = p.png; } else {
                const probe = document.createElement('span'); probe.className = 'sig-font'; stage.appendChild(probe); const face = getComputedStyle(probe).fontFamily; probe.remove();
                const draw = () => template(g => { g.font = '150px ' + face; g.textBaseline = 'middle'; g.fillStyle = '#26345f'; g.fillText(p.name, 60, 130); }, 1700, 260);
                document.fonts.load('150px ' + face, p.name).then(draw, draw);
            }
            const ink = canvas(2000, 560), n = ink.getContext('2d');
            n.scale(2, 2); n.lineCap = n.lineJoin = 'round'; n.strokeStyle = n.fillStyle = '#13235a';
            let strokes = [], cur = null, t0 = 0, t1 = 0, real = false, width = 5;
            shakeScale = 1.15;
            const pt = () => [(hand.x - X) / S, (hand.y - Y) / S];
            const clear = () => { n.clearRect(0, 0, 1000, 280); strokes = []; t0 = t1 = 0; };
            const over = () => {
                const out = canvas(600, 168), o = out.getContext('2d'); o.drawImage(ink, 0, 0, 600, 168);
                finish({ m: cells, s: strokes.map(s => s.map(q => [+q[0].toFixed(1), +q[1].toFixed(1)])), ms: t1 - t0 }, out.toDataURL('image/png'));
            };
            const practise = () => { real = false; hint('Übungsblatt: Zieh die Unterschrift ein paar Mal nach, bis der Schwung sitzt. Zögern sieht man ihr später an.'); button('second', 'Neues Übungsblatt', clear); button('go', 'Jetzt aufs Dokument', () => { real = true; clear(); hint('Jetzt gilt es: in einem Schwung nachziehen. Einen zweiten Versuch gibt es nicht.'); button('second'); button('go', 'Fertig', over, false); }); };
            practise();
            const G = {
                hint: $('hint').textContent,
                down() { if (!inside(mouse, X, Y - 30, box2.w * S, box2.h * S + 60)) { return; } if (!t0) { t0 = performance.now(); } cur = [pt()]; strokes.push(cur); width = 5; n.beginPath(); n.arc(cur[0][0], cur[0][1], 2.4, 0, 2 * PI); n.fill(); },
                tick(dt) {
                    if (!cur) { hum('pen', 0); return; }
                    const q = pt(), l = cur[cur.length - 1], d = hypot(q[0] - l[0], q[1] - l[1]);
                    if (d < .6) { hum('pen', 0); return; }
                    const v = d / max(dt, .008); width = mix(width, clamp(8.4 - v / 420, 2.6, 8), .3);
                    n.lineWidth = width; n.beginPath(); n.moveTo(l[0], l[1]); n.lineTo(q[0], q[1]); n.stroke();
                    cur.push(q); t1 = performance.now(); hum('pen', clamp(v / 1800) * .09, 2600);
                },
                up() { if (cur) { cur = null; hum('pen', 0); if (real) { button('go', 'Fertig', over); } } },
                low(c) {
                    const li = img('lightbox'); if (li) { const lw = 1150, half = 270, sh = half * li.naturalWidth / lw; c.drawImage(li, 0, 0, li.naturalWidth, sh, 15, 165, lw, half); c.drawImage(li, 0, li.naturalHeight - sh, li.naturalWidth, sh, 15, 165 + half, lw, half); }
                    c.save(); c.fillStyle = 'rgba(253,251,244,.9)'; c.shadowColor = 'rgba(0,0,0,.3)'; c.shadowBlur = 10; c.fillRect(X - 14, Y - 44, box2.w * S + 28, box2.h * S + 88); c.restore();
                    c.drawImage(tpl, X, Y, box2.w * S, box2.h * S);
                    c.strokeStyle = 'rgba(60,60,60,.35)'; c.lineWidth = 1.5; c.beginPath(); c.moveTo(X + 20, Y + box2.h * S + 20); c.lineTo(X + box2.w * S - 20, Y + box2.h * S + 20); c.stroke();
                    c.drawImage(ink, X, Y, box2.w * S, box2.h * S);
                    label(c, real ? 'Das echte Blatt' : 'Übungsblatt', X + 90, Y - 24, 17, real ? '#a81c12' : '#5a5140');
                },
                top(c) { sprite(c, 'pen', hand.x, hand.y - (cur ? 0 : 5), 400, .052, .948); },
            };
            return G;
        },

        // ---------------------------------------------------- Mikroschrift: Lücken mit der Lupe finden und schließen
        micro(p) {
            const lens = makeLens(card ? 3.4 : 5), q = () => mm(), text = 'SAN ANDREAS · ECHT · '.repeat(6), gapMm = [2.6, 1.9, 1.4], u = card ? .55 : 1;
            const spots = p.spots.map(s => ({ x: (.08 + .84 * s[0]) * size.w / MM, y: (.12 + .76 * s[1]) * size.h / MM, w: gapMm[s[2]] * u, ink: [], done: false }));
            let at2 = null, cur = null; const res = spots.map(() => [0, 9]);
            const line = 26 * u;
            const over = () => finish({ f: res });
            const left = () => spots.filter(s => !s.done).length;
            const bar = () => button('go', left() ? 'Reicht so (' + left() + ' offen)' : 'Fertig', over);
            bar();
            const drawLine = (c, s, z) => { // z: Bühnenpunkte je mm, c steht im Mittelpunkt der Stelle
                const h = .62 * u * z;
                c.save(); c.font = '700 ' + h * 1.35 + 'px Arial'; c.textBaseline = 'middle'; c.textAlign = 'center'; c.fillStyle = '#51647e'; c.beginPath(); c.rect(-line / 2 * z, -h * 2, line * z, h * 4); c.clip(); c.fillText(text, 0, 0); c.restore();
                c.fillStyle = '#f7f6f1'; c.fillRect(-s.w / 2 * z, -h, s.w * z, h * 2);
                c.strokeStyle = 'rgba(81,100,126,.45)'; c.lineWidth = max(.4, h * .08); c.setLineDash([h * .5, h * .5]); c.strokeRect(-s.w / 2 * z, -h * .52, s.w * z, h * 1.04); c.setLineDash([]);
            };
            const G = {
                hint: 'Fahr mit der Lupe über das Blatt und such die feinen Zeilen. Wo eine Lücke ist, klick sie an und zieh sie mit der feinen Feder von links nach rechts zu.',
                down() {
                    if (at2) { cur = []; at2.ink.push(cur); return; }
                    const s = spots.find(o => { const e = onDoc(o.x, o.y); return !o.done && hypot(e.x - mouse.x, e.y - mouse.y) < 40; });
                    if (s) { at2 = s; const e = onDoc(s.x, s.y); lens.move(e.x, e.y); snd.click(); hint('Ruhig ziehen. Loslassen, wenn die Lücke zu ist.'); shakeScale = card ? 1 : 1.25; }
                },
                up() {
                    if (!at2 || !cur) { return; }
                    const s = at2, z = q() * lens.zoom, bins = new Array(24).fill(0); let dev = 0, n = 0;
                    s.ink.forEach(l => { for (let i = 1; i < l.length; i++) { for (let f = 0; f <= 1; f += .1) { const x = mix(l[i - 1][0], l[i][0], f) / z, y = mix(l[i - 1][1], l[i][1], f) / z, b = floor((x / s.w + .5) * 24); dev += abs(y) / (.62 * u) + max(0, abs(x) - s.w / 2) / (.62 * u) * .7; n++; if (b >= 0 && b < 24 && abs(y) < .75 * u) { bins[b] = 1; } } } });
                    cur = null; hum('pen', 0);
                    const cover = bins.reduce((a, b) => a + b, 0) / 24;
                    if (cover > .5) { res[spots.indexOf(s)] = [cover, dev / max(1, n)]; s.done = true; const score = cover - max(0, dev / max(1, n) - .25); setTimeout(() => { at2 = null; shakeScale = 1; hint(G.hint); bar(); }, 420); (score > .7 ? snd.good : snd.bad)(); }
                },
                tick() {
                    if (!at2) { lens.move(mouse.x, mouse.y); return; }
                    if (cur && mouse.down) { const o = [hand.x - lens.x, hand.y - lens.y], l = cur[cur.length - 1]; if (!l || hypot(o[0] - l[0], o[1] - l[1]) > 1.2) { cur.push(o); hum('pen', .05, 3400); } }
                },
                top(c) {
                    spots.forEach(s => { const e = onDoc(s.x, s.y); c.save(); c.translate(e.x, e.y); if (hypot(e.x - lens.x, e.y - lens.y) > lens.r - 6) { drawLine(c, s, q()); } c.restore(); });
                    c.save(); c.beginPath(); c.arc(lens.x, lens.y, lens.r, 0, 2 * PI); c.clip();
                    spots.forEach(s => {
                        const e = onDoc(s.x, s.y), o = lens.see(e.x, e.y);
                        if (hypot(o.x - lens.x, o.y - lens.y) > lens.r + line / 2 * q() * lens.zoom) { return; }
                        c.save(); c.translate(o.x, o.y); drawLine(c, s, q() * lens.zoom);
                        c.strokeStyle = '#51647e'; c.lineCap = c.lineJoin = 'round'; c.lineWidth = .8 * u * q() * lens.zoom; s.ink.forEach(l => { c.beginPath(); l.forEach((v, i) => c[i ? 'lineTo' : 'moveTo'](v[0], v[1])); c.stroke(); }); c.restore();
                    });
                    c.restore();
                    lens.draw(c);
                    if (at2) { sprite(c, 'pen', hand.x, hand.y, 330, .052, .948); }
                },
            };
            return G;
        },

        // ---------------------------------------------------- Trocknen: Heißluft gleichmäßig führen
        dry() {
            const B = box(), cols = 8, rows = 11, heat = new Array(88).fill(0), cw = B.w / cols, ch = B.h / rows, rad = (cw + ch) * .62;
            let on = false, smoke = [], drops = [];
            const map = canvas(cols, rows).getContext('2d'), z = dice(77); for (let i = 0; i < 160; i++) { drops.push([z(), z(), 2 + z() * 5]); }
            const state = () => heat.filter(h => h < .55).length;
            const G = {
                hint: 'Halten = Heißluft an. Führ die Düse gleichmäßig über das Blatt, bis es nirgends mehr glänzt. Wer zu lange auf einer Stelle bleibt, brennt sie an.',
                down() { on = true; },
                up() { on = false; hum('gun', 0); if (heat.some(h => h > .1)) { button('go', 'Trocken genug', () => finish({ g: heat.map(h => +h.toFixed(2)) })); } },
                tick(dt) {
                    hum('gun', on ? .16 : 0, 900, 'lowpass');
                    if (on) { for (let i = 0; i < 88; i++) { const x = B.x + (i % cols + .5) * cw, y = B.y + (floor(i / cols) + .5) * ch, d = hypot(x - hand.x, y - hand.y) / rad; heat[i] = min(4, heat[i] + dt * 2.3 * Math.exp(-d * d * 1.6)); if (heat[i] > 1.6 && random() < dt * 5) { smoke.push({ x, y, t: 0 }); } } }
                    smoke = smoke.filter(s => (s.t += dt) < 1.4);
                    if (!state() && !on) { finish({ g: heat.map(h => +h.toFixed(2)) }); }
                },
                top(c) {
                    c.save(); c.beginPath(); c.rect(B.x, B.y, B.w, B.h); c.clip();
                    // Nässe und Brandflecken als kleines Bild, weich hochgezogen
                    const m = map.createImageData(cols, rows);
                    heat.forEach((h, i) => { const wetness = clamp(1 - h / .55), b = clamp((h - 1.35) / 1.4); m.data.set(b > 0 ? [mix(196, 70, b), mix(146, 38, b), mix(86, 14, b), 225 * Math.sqrt(b)] : [120, 160, 205, 80 * wetness], i * 4); });
                    map.putImageData(m, 0, 0); c.imageSmoothingEnabled = true; c.imageSmoothingQuality = 'high'; c.globalCompositeOperation = 'multiply'; c.drawImage(map.canvas, B.x, B.y, B.w, B.h); c.globalCompositeOperation = 'source-over';
                    drops.forEach(d => { const i = min(87, floor(d[1] * rows) * cols + floor(d[0] * cols)), w = clamp(1 - heat[i] / .55); if (w > 0) { c.fillStyle = 'rgba(255,255,255,' + .55 * w + ')'; c.beginPath(); c.ellipse(B.x + d[0] * B.w, B.y + d[1] * B.h, d[2] * 1.7, d[2] * .7, -.5, 0, 2 * PI); c.fill(); } });
                    c.restore();
                    smoke.forEach(s => { c.fillStyle = 'rgba(210,205,195,' + .22 * (1 - s.t / 1.4) + ')'; c.beginPath(); c.arc(s.x + sin(s.t * 5) * 8, s.y - s.t * 70, 12 + s.t * 26, 0, 2 * PI); c.fill(); });
                    if (on) { const g = c.createRadialGradient(hand.x, hand.y, 5, hand.x, hand.y, rad); g.addColorStop(0, 'rgba(255,150,60,' + (.16 + .04 * sin(clock * 30)) + ')'); g.addColorStop(1, 'rgba(255,120,40,0)'); c.fillStyle = g; c.beginPath(); c.arc(hand.x, hand.y, rad, 0, 2 * PI); c.fill(); }
                    sprite(c, 'heatgun', hand.x + 22, hand.y + (on ? sin(clock * 60) : 0), 520, .055, .218);
                    const n = state(); label(c, n ? 'Noch feucht: ' + round(n / .88) + ' %' : 'Trocken', B.x - 110, B.y + 30, 18);
                },
            };
            return G;
        },

        // ---------------------------------------------------- Lichtbild: mit der Pinzette ins Feld setzen
        photo(p) {
            const el = paper.querySelector('.idc-photo:not(.ghost)');
            flags.delete('pre-photo'); dress();
            const T = rectOf(el), C = { x: T.x + T.w / 2, y: T.y + T.h / 2 }, q = mm();
            // Kopie des Bildes, die an der Pinzette hängt; das Feld auf der Karte bleibt leer
            const fly = document.createElement('div'), copy = el.cloneNode(true), holder = document.createElement('div');
            fly.id = 'fly'; fly.className = 'piece bare'; holder.className = 'paper idcard idc'; holder.style.cssText = 'background:none;overflow:visible;border-radius:0;width:' + el.offsetWidth + 'px;height:' + el.offsetHeight + 'px;min-height:0';
            copy.style.left = copy.style.top = '0'; holder.appendChild(copy); fly.appendChild(holder); $('docs').appendChild(fly);
            flags.add('pre-photo'); dress();
            let rot = p.r, stick = 0, pos = { x: 1040, y: 600 }, fixed = null, turned = 0;
            shakeScale = 1.2;
            const put = () => { fly.style.transform = 'translate(' + pos.x + 'px,' + pos.y + 'px) rotate(' + rot + 'deg) scale(' + at.work.s * (fixed ? 1 : 1.03) + ') translate(' + -el.offsetWidth / 2 + 'px,' + -el.offsetHeight / 2 + 'px)'; fly.style.filter = 'drop-shadow(0 ' + (fixed ? 1 : 6) + 'px ' + (fixed ? 1 : 7) + 'px rgba(0,0,0,.5))'; };
            put();
            return {
                hint: 'Dreh das Lichtbild mit dem Mausrad (oder Q und E) gerade und setz es genau ins Feld. Halten zum Andrücken, der Kleber zieht sofort an.',
                wheel(d) { if (!fixed) { rot = clamp(rot + d * .8, -45, 45); turned = 1; hiss(1800, .03, .03); } },
                down() { if (hypot(hand.x - C.x, hand.y - C.y) < 220) { fixed = { x: hand.x, y: hand.y }; stick = 0; snd.paper(); } },
                up() { if (fixed && stick < 1) { fixed = null; stick = 0; hint('Zu kurz. Halt es fest, bis der Kleber zieht.'); } },
                tick(dt) {
                    pos = fixed || { x: mix(pos.x, hand.x, min(1, dt * 20)), y: mix(pos.y, hand.y, min(1, dt * 20)) };
                    if (fixed) { stick += dt / .7; if (stick >= 1) { put(); snd.thud(); finish({ x: (pos.x - C.x) / q, y: (pos.y - C.y) / q, r: rot }); return; } }
                    put();
                },
                after() { fly.remove(); },
                top(c) { if (busy) { return; } sprite(c, 'tweezers', pos.x + T.w * .4, pos.y - T.h * .3, 330, .115, .885); if (fixed) { ring(c, pos.x, pos.y, 42, stick, '#8fe09f'); } },
            };
        },

        // ---------------------------------------------------- Hologrammfolie: auflegen, Blasen hinausschieben
        foil(p) {
            const B = box(), foil = new Image(); foil.src = 'assets/img/card/sheet1.webp?v=' + version;
            let rot = p.r, laid = null, bubbles = [], pos = { x: 1010, y: 620 }, last = null, gone = 0;
            const C = { x: B.x + B.w / 2, y: B.y + B.h / 2 }, q = mm(), tool = { w: 250 };
            shakeScale = 1.1;
            const over = () => finish({ x: (laid.x - C.x) / q, y: (laid.y - C.y) / q, r: rot, b: bubbles.map(b => [(b.x - B.x) / B.w * 100, (b.y - B.y) / B.h * 100, b.r / B.w * 100]) });
            const film = (c, x, y, a) => {
                c.save(); c.translate(x, y); c.rotate(rot * PI / 180); round4(c, -B.w / 2 - 6, -B.h / 2 - 6, B.w + 12, B.h + 12, 26); c.shadowColor = 'rgba(0,0,0,' + (laid ? .15 : .45) + ')'; c.shadowBlur = laid ? 3 : 22; c.shadowOffsetY = laid ? 1 : 14; c.fillStyle = 'rgba(225,240,250,.12)'; c.fill(); c.shadowColor = 'transparent'; c.clip();
                c.globalAlpha = a; if (foil.complete && foil.naturalWidth) { c.drawImage(foil, -B.w / 2 - 6, -B.h / 2 - 6, B.w + 12, B.h + 12); }
                const s = (x + y + mouse.x * .3) / 260 % 1, g = c.createLinearGradient(-B.w / 2, -B.h / 2, B.w / 2, B.h / 2); ['rgba(255,120,190,', 'rgba(255,230,120,', 'rgba(120,235,190,', 'rgba(120,170,255,', 'rgba(220,130,255,'].forEach((f, i) => g.addColorStop(clamp((i / 5 + s) % 1), f + '.17)')); c.globalAlpha = 1; c.fillStyle = g; c.fillRect(-B.w / 2 - 6, -B.h / 2 - 6, B.w + 12, B.h + 12);
                c.strokeStyle = 'rgba(255,255,255,.65)'; c.lineWidth = 2; round4(c, -B.w / 2 - 6, -B.h / 2 - 6, B.w + 12, B.h + 12, 26); c.stroke(); c.restore();
            };
            const G = {
                hint: 'Dreh die Folie mit dem Mausrad (oder Q und E) gerade und leg sie deckungsgleich auf die Karte. Ein Klick, und sie klebt.',
                wheel(d) { if (!laid) { rot = clamp(rot + d * .7, -45, 45); hiss(2400, .03, .03); } },
                down() {
                    if (laid) { last = { x: mouse.x, y: mouse.y }; return; }
                    if (hypot(hand.x - C.x, hand.y - C.y) > 260) { return; }
                    laid = { x: hand.x, y: hand.y }; snd.paper();
                    const z = dice(p.seed);
                    for (let i = 0; i < p.bubbles; i++) { bubbles.push({ x: B.x + B.w * (.14 + .72 * z()), y: B.y + B.h * (.16 + .68 * z()), r: 7 + z() * 10 }); }
                    hint('Jetzt streich die Luftblasen mit dem Rakel zum Rand hinaus. Langsam, sonst reißen sie auseinander.');
                    button('go', 'Reicht so', over); mouse.down = false;
                },
                up() { last = null; hum('rub', 0); },
                tick(dt) {
                    if (!laid) { pos = { x: mix(pos.x, hand.x, min(1, dt * 16)), y: mix(pos.y, hand.y, min(1, dt * 16)) }; return; }
                    if (!mouse.down || !last) { return; }
                    const dx = mouse.x - last.x, dy = mouse.y - last.y, d = hypot(dx, dy), v = d / max(dt, .008);
                    if (d < 1) { hum('rub', 0); return; }
                    const nx = dx / d, ny = dy / d; hum('rub', clamp(v / 900) * .12, 1400);
                    const born = [];
                    bubbles.forEach(b => {
                        // Lage zur Kante: quer zur Bewegung innerhalb der Breite, davor knapp vor dem Filz
                        const rx = b.x - last.x, ry = b.y - last.y, along = rx * nx + ry * ny, side = abs(rx * -ny + ry * nx);
                        if (side > tool.w / 2 || along < -4 || along > d + b.r + 6) { return; }
                        const push = d + b.r + 6 - along; b.x += nx * push * .92; b.y += ny * push * .92;
                        if (v > 1250 && b.r > 7 && random() < .25) { b.r *= .72; born.push({ x: b.x - ny * b.r * 2.4, y: b.y + nx * b.r * 2.4, r: b.r }); }
                    });
                    bubbles = bubbles.concat(born).filter(b => { const out = b.x < B.x + 6 || b.x > B.x + B.w - 6 || b.y < B.y + 6 || b.y > B.y + B.h - 6; if (out) { snd.pop(); gone++; } return !out; });
                    last = { x: mouse.x, y: mouse.y };
                    if (!bubbles.length) { over(); }
                },
                top(c) {
                    film(c, laid ? laid.x : pos.x, laid ? laid.y : pos.y, laid ? .3 : .5);
                    bubbles.forEach(b => { const g = c.createRadialGradient(b.x - b.r * .3, b.y - b.r * .35, 1, b.x, b.y, b.r); g.addColorStop(0, 'rgba(255,255,255,.9)'); g.addColorStop(.45, 'rgba(255,255,255,.16)'); g.addColorStop(.82, 'rgba(20,30,50,.3)'); g.addColorStop(.95, 'rgba(255,255,255,.7)'); g.addColorStop(1, 'rgba(255,255,255,0)'); c.fillStyle = g; c.beginPath(); c.arc(b.x, b.y, b.r, 0, 2 * PI); c.fill(); });
                    if (laid) { if (last) { G.a = atan2(mouse.y - (G.ly || mouse.y), mouse.x - (G.lx || mouse.x)); } const d = hypot(mouse.x - (G.lx || 0), mouse.y - (G.ly || 0)); if (d > 14) { const t = atan2(mouse.y - G.ly, mouse.x - G.lx) - PI / 2; let e = t - (G.rot || 0); while (e > PI) { e -= 2 * PI; } while (e < -PI) { e += 2 * PI; } G.rot = (G.rot || 0) + e * .35; G.lx = mouse.x; G.ly = mouse.y; } sprite(c, 'spreader', mouse.x, mouse.y, tool.w * 442 / 374, .5, .86, G.rot || 0); label(c, 'Blasen: ' + bubbles.length, B.x - 80, B.y + 40, 18); } else { sprite(c, 'tweezers', pos.x + B.w * .46, pos.y - B.h * .42, 330, .115, .885); }
                },
            };
            G.lx = 0; G.ly = 0;
            return G;
        },

        // ---------------------------------------------------- Laminieren: Temperatur halten, während das Gerät einzieht
        laminate(p) {
            const s = min(500 / size.w, 330 / size.h), D = { x: 620, y: 350, w: 900 }, f = D.w / 999, slot = { x: D.x - 3.4 * 27 * f, y: D.y + (4.1 - .02) * 27 * f }, panel = { x: D.x + 12.2 * 27 * f, y: D.y + .9 * 27 * f };
            let set = 90, temp = 24, state = 'free', pos = { x: 420, y: 715 }, grab = null, feed = 0, next = 2, wind = 0, t = [], acc = 0, hot = 0;
            show('ref', false);
            const hgt = size.h * s, knob = dial(panel.x, panel.y + 46, 40, d => { set = clamp(set + d * 14, 40, 190); });
            knob.a = -1.2;
            const put = () => { place('work', { x: pos.x, y: pos.y, s }); };
            put();
            return {
                hint: 'Dreh die Heizung in den Bereich, der auf der Folie steht, und schieb die Karte dann in den Schlitz. Halt die Temperatur, bis sie durch ist: zu kalt wird sie milchig, zu heiß wellig.',
                wheel(d) { set = clamp(set + d * 2.5, 40, 190); knob.a += d * .18; },
                down() { if (knob.hit()) { knob.grab(); return; } if (state === 'free' && inside(mouse, pos.x - size.w * s / 2, pos.y - hgt / 2, size.w * s, hgt)) { grab = [pos.x - mouse.x, pos.y - mouse.y]; snd.paper(); } },
                move() { knob.move(); },
                up() { knob.drop(); grab = null; },
                tick(dt) {
                    next -= dt; if (next < 0) { next = 1.4 + random() * 1.8; wind = (random() - .5) * 2 * (10 + 5 * plan.gap); }
                    const load = state === 'feed' ? -9 * sin(clamp(feed) * PI) : 0;
                    temp += (set + (state === 'feed' ? wind + load : 0) - temp) * min(1, dt / (state === 'feed' ? 1.15 : .7));
                    hum('lam', .035, 180, 'lowpass');
                    if (grab) {
                        pos.x = mix(pos.x, mouse.x + grab[0], .5); pos.y = max(slot.y + hgt / 2 + 4, mix(pos.y, mouse.y + grab[1], .5));
                        if (abs(pos.x - slot.x) < 70 && pos.y < slot.y + hgt / 2 + 16) { state = 'feed'; grab = null; tone(420, .08, .3, 300, 'triangle'); hint('Halt die Temperatur zwischen ' + p.lo + ' und ' + p.hi + ' Grad, bis die Karte durch ist.'); }
                    }
                    if (state === 'feed') {
                        feed += dt / 9; pos.x = mix(pos.x, slot.x, .1); pos.y = slot.y + hgt / 2 - feed * (hgt + 30);
                        acc += dt; if (acc > .06) { acc = 0; t.push(round(temp * 10) / 10); }
                        if (temp > p.hi + 8) { hot = min(1, hot + dt); }
                        // Was schon im Gerät ist, sieht man nicht mehr
                        const c = clamp((slot.y - (pos.y - hgt / 2)) / hgt) * 100; work.style.clipPath = 'inset(' + c + '% -5% -5% -5%)';
                        if (feed >= 1) { state = 'out'; finish({ t }); }
                    }
                    put();
                },
                after() { work.style.clipPath = ''; },
                top(c) {
                    sprite(c, 'laminator', D.x, D.y, D.w);
                    const ok = temp >= p.lo && temp <= p.hi;
                    c.save(); c.fillStyle = '#0b0f0c'; round4(c, panel.x - 84, panel.y - 96, 168, 74, 6); c.fill(); c.font = '700 46px "Courier New", monospace'; c.textAlign = 'center'; c.textBaseline = 'middle'; c.fillStyle = temp > p.hi ? '#ff6a4d' : ok ? '#7dff9b' : '#8ec7ff'; c.shadowColor = c.fillStyle; c.shadowBlur = 10; c.fillText(round(temp) + '°C', panel.x, panel.y - 58); c.restore();
                    knob.draw(c);
                    c.save(); c.translate(1010, 700); c.rotate(-.05); c.fillStyle = '#e9eef2'; c.shadowColor = 'rgba(0,0,0,.5)'; c.shadowBlur = 10; c.shadowOffsetY = 4; c.fillRect(-120, -62, 240, 124); c.shadowColor = 'transparent'; c.fillStyle = '#2f7fc0'; c.fillRect(-120, -62, 240, 32); c.restore();
                    c.save(); c.translate(1010, 700); c.rotate(-.05); c.textAlign = 'center'; c.fillStyle = '#fff'; c.font = '700 18px "Segoe UI", sans-serif'; c.fillText('LAMINIERFOLIE', 0, -40); c.fillStyle = '#1d2a36'; c.font = '700 30px "Segoe UI", sans-serif'; c.fillText(p.lo + ' bis ' + p.hi + ' °C', 0, 12); c.font = '16px "Segoe UI", sans-serif'; c.fillText('Gleichmäßig einziehen', 0, 42); c.restore();
                    pointer(mouse.down);
                },
            };
        },
    };

    /** Freie Hand: gewöhnlicher Mauszeiger, sonst führt die Maus das Werkzeug. */
    function pointer(closed) { stage.style.cursor = closed ? 'grabbing' : 'grab'; }
    function brush(c, col) {
        c.save(); c.translate(mouse.x, mouse.y); c.rotate(.55); c.shadowColor = 'rgba(0,0,0,.5)'; c.shadowBlur = 9; c.shadowOffsetX = 9; c.shadowOffsetY = 9;
        c.fillStyle = '#c9a36a'; round4(c, -8, -230, 16, 170, 8); c.fill(); c.fillStyle = '#b8bcc2'; c.fillRect(-14, -66, 28, 34); c.shadowColor = 'transparent';
        c.fillStyle = col ? rgb(col) : '#4a3524'; c.beginPath(); c.moveTo(-15, -33); c.lineTo(15, -33); c.quadraticCurveTo(17, -8, 6, 6); c.lineTo(-10, 6); c.quadraticCurveTo(-18, -10, -15, -33); c.fill(); c.restore();
    }

    plan.since = performance.now();
    requestAnimationFrame(frame);
    (document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve()).then(start);
})();
