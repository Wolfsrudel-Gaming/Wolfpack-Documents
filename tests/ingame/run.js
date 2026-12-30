/*
 * Test des Betriebs ohne Webseite: Tablet, Seiten, Formulare, Dateien, Spielertrennung, Konsole, Neustart.
 *   bin/ingame/build && node tests/ingame/run.js [ausgabeordner für bilder]
 */
'use strict';
const fs = require('fs');
const path = require('path');
const zlib = require('zlib');
const start = require('./fxserver.js');
const threads = require('worker_threads');
const http = require('http');

// Arbeits-Thread merken (für den Absturz-Test) und eine Internetadresse nachstellen
const RealWorker = threads.Worker;
const live = { worker: null, forbid: false };
threads.Worker = class extends RealWorker { constructor(...a) { if (live.forbid) { throw new Error('unsafe worker permission'); } super(...a); live.worker = this; } };
const realRequest = http.request;
http.request = function (url, options, cb) {
    if (!/^bilder\.example$/.test(url.hostname || '')) { return realRequest.apply(this, arguments); }
    const { PassThrough } = require('stream');
    const rq = new PassThrough(), rs = new PassThrough();
    rs.statusCode = url.pathname === '/foto.png' ? 200 : 404; rs.headers = {};
    rq.on('finish', () => { cb(rs); rs.end(PNG); });
    return rq;
};
const game = require('./game.js');
const shots = process.argv[2] || '';
let n = 0, bad = 0;
const ok = (c, m, extra = '') => { n++; if (!c) { bad++; console.log('FEHLER: ' + m, extra); } };
const html = r => (r.gz ? zlib.gunzipSync(Buffer.from(r.gz, 'base64')).toString() : '');
const flash = f => f.evaluate(() => [...document.querySelectorAll('.flash')].map(x => x.textContent.trim()).join(' | '));
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAIAAAACUFjqAAAAEklEQVR4nGP4z8CAB+GTG8HSALfKY52fTcuYAAAAAElFTkSuQmCC', 'base64');

(async () => {
    const G = await game();
    const { fx } = G;
    const shot = async (P, name) => { if (shots) { await P.page.screenshot({ path: path.join(shots, name + '.png') }); } };

    // ---------------------------------------------------------------- Konsole
    ok(/Es gibt noch kein Konto/.test(fx.log.join('\n')), 'Hinweis auf das erste Konto');
    ok(!/0001_initial/.test(fx.log.join('\n')), 'erste Einrichtung zählt nicht jede Tabelle auf');
    const pw = ((await fx.command('admin chef Ada Admin')).match(/Einmalpasswort: (\S+)/) || [])[1];
    ok(!!pw, 'Administrator in der Konsole angelegt');
    ok(/existiert bereits/.test(await fx.command('admin chef X')), 'doppelter Name abgelehnt');
    ok((await fx.command('admin boese X', 1)) === '', 'Befehl aus dem Spiel wird ignoriert');
    ok(/ausgeschaltet/.test(await fx.command('2fa off')), 'Zwei-Faktor-Anmeldung per Konsole aus');

    // --------------------------------------------------------------- Anmeldung
    const P = await G.join('1');
    await P.send({ action: 'openTablet', loggedIn: false });
    await P.page.fill('input[name=username]', 'chef');
    await P.page.fill('input[name=password]', 'falsch-falsch');
    await P.page.click('#login-btn');
    await P.page.waitForSelector('#login-error:not(.hidden)');
    ok(true, 'falsches Passwort');
    await P.page.fill('input[name=password]', pw);
    await P.page.click('#login-btn');
    let f = await P.frame('frame', 'password_change');
    await f.fill('[name=old]', pw); await f.fill('[name=new]', 'Ein-langes-Passwort-1'); await f.fill('[name=new2]', 'Ein-langes-Passwort-1');
    await f.click('main form button');
    f = await P.frame('frame', 'p=dashboard');
    ok(/Passwort wurde geändert/.test(await flash(f)), 'Meldung nach dem Speichern bleibt erhalten');
    ok(!(await f.evaluate(() => document.body.textContent.includes('Pflichtangaben'))), 'keine Erinnerung an Pflichtangaben für Webseiten');
    ok(!(await f.$('a[href*="p=servers"]')), 'Menü ohne „Spielserver“');
    await shot(P, '1-uebersicht');

    const click = async (sel, want) => { await f.click(sel); f = await P.frame('frame', want); };
    const open = async (q, want) => { await f.evaluate(u => window.SAMSGo(u), 'index.php?' + q); f = await P.frame('frame', want || q); };

    // ------------------------------------------------------------------ Akte
    await open('p=patient_edit');
    await f.evaluate(() => { const s = (k, v) => { const e = document.querySelector('main [name="' + k + '"]'); if (e) { e.value = v; } }; s('last_name', 'Müller'); s('first_name', 'Änne'); s('birthdate', '1990-05-04'); s('dob', '1990-05-04'); });
    await f.click('main form .form-actions button.primary');
    f = await P.frame('frame', 'p=patient&');
    ok(/Müller/.test(await f.evaluate(() => document.querySelector('main').innerText)), 'Akte angelegt, Umlaute stimmen', await flash(f));
    const patient = (await f.evaluate(() => location.search)).match(/id=(\d+)/)[1];

    // Suche: GET-Formular mit Umlaut und Sonderzeichen
    await open('p=patients');
    await f.fill('main form[method=get] input[name=q], main form:not([method=post]) input[name=q]', 'Müller & Söhne?');
    await f.press('main form input[name=q]', 'Enter');
    f = await P.frame('frame', 'q=M');
    ok((await f.inputValue('main form input[name=q]')) === 'Müller & Söhne?', 'GET-Formular mit Sonderzeichen');
    await open('p=patients');
    await f.click('main table tbody tr'); f = await P.frame('frame', 'p=patient&');
    ok(true, 'Zeile anklicken öffnet die Akte');
    await f.evaluate(() => history.back()); f = await P.frame('frame', 'p=patients');
    ok(true, 'Zurück im Verlauf');

    // ---------------------------------------------------------------- Anhänge
    await open('p=patient&id=' + patient);
    await f.setInputFiles('.att-upload input[type=file]', { name: 'röntgen.png', mimeType: 'image/png', buffer: PNG });
    await f.fill('.att-upload input[name=title]', 'Röntgen „links“');
    await f.evaluate(() => { const b = document.querySelector('.att-upload button.primary, .att-upload .form-actions button, .att-upload button:not([type=button])'); b.click(); });
    f = await P.next('frame', 'p=patient');
    ok(/Röntgen „links“/.test(await f.textContent('.att-grid').catch(() => '')), 'Bild hochgeladen', f.url() + ' ' + (await f.evaluate(() => document.body.innerText)).slice(0, 700));
    await f.waitForFunction(() => { const i = document.querySelector('.att-thumb img'); return i && i.src.startsWith('blob:') && i.naturalWidth > 0; }, null, { timeout: 5000 }).catch(() => ok(false, 'Vorschaubild geladen'));
    const pdf = Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF');
    await f.setInputFiles('.att-upload input[type=file]', { name: 'befund.pdf', mimeType: 'application/pdf', buffer: Buffer.concat([pdf, Buffer.alloc(300000, ' ')]) });
    await f.fill('.att-upload input[name=title]', 'Befund PDF');
    await f.evaluate(() => { document.querySelector('.att-upload button:not([type=button])').click(); });
    f = await P.next('frame', 'p=patient');
    ok(/Befund PDF/.test(await f.textContent('.att-grid')), 'PDF mit 300 KB hochgeladen', await flash(f));
    await f.evaluate(() => [...document.querySelectorAll('.att-thumb')].find(a => a.querySelector('.att-pdf')).click());
    f = await P.frame('frame', 'p=attachment');
    ok(await f.waitForSelector('#view canvas', { timeout: 8000 }).then(() => true, () => false), 'PDF wird im Tablet angezeigt');
    await f.click('#goback'); f = await P.frame('frame', 'p=patient&');
    await f.evaluate(() => [...document.querySelectorAll('.att-thumb')].find(a => a.querySelector('img')).click());
    f = await P.frame('frame', 'p=attachment');
    ok(await f.waitForFunction(() => { const i = document.querySelector('#view img'); return i && i.naturalWidth === 10; }, null, { timeout: 5000 }).then(() => true, () => false), 'Bild wird im Tablet angezeigt');
    await f.click('#goback'); f = await P.frame('frame', 'p=patient&');

    // ------------------------------------------------------------ Rückfragen
    const del = () => f.evaluate(() => { const a = document.querySelectorAll('.att figcaption button.btn-icon'); a[0].click(); return a.length; });
    const before = await del();
    await f.waitForSelector('dialog[open]');
    ok(before === 2, 'zwei Anhänge vor dem Löschen');
    await f.click('dialog[open] button[value=""]'); await P.page.waitForTimeout(250);
    ok((await f.$$('.att')).length === 2, 'Abbrechen löscht nichts');
    await del(); await f.click('dialog[open] button[value="1"]'); f = await P.next('frame', 'p=patient');
    ok((await f.$$('.att')).length === 1, 'Nach „Ja“ gelöscht', await flash(f));

    // --------------------------------------------------- Drucker und Dokument
    const issue = await fx.api('GET', 'game_config', '');
    ok(issue.status === 200 && issue.data, 'Aufruf der Resource document_tablet kommt an', issue.status + ' ' + issue.text);
    await open('p=document_new&patient=' + patient);
    const type = await f.evaluate(() => [...document.querySelectorAll('a[href*="type="]')].map(a => a.getAttribute('href')).find(h => /type=attest\b/.test(h)));
    await f.evaluate(u => window.SAMSGo(u), type); f = await P.frame('frame', 'type=');
    await f.evaluate(() => document.querySelectorAll('main form [required]').forEach(e => { if (!e.value && e.type !== 'file') { if (e.tagName === 'SELECT') { e.selectedIndex = Math.min(1, e.options.length - 1); } else if (e.type === 'date') { e.value = '2027-01-05'; } else if (e.type === 'number') { e.value = '1'; } else { e.value = 'Test'; } } }));
    const pid = await f.$('main form [name=patient_id]');
    if (pid) { await f.evaluate(id => { const e = document.querySelector('main form [name=patient_id]'); e.value = id; e.dispatchEvent(new Event('change', { bubbles: true })); }, patient); }
    const cv = await f.$('main form canvas');
    if (cv) { // mit der Maus unterschreiben
        await cv.scrollIntoViewIfNeeded();
        const b = await cv.boundingBox(), m = P.page.mouse;
        await m.move(b.x + 20, b.y + b.height / 2); await m.down();
        for (let i = 1; i < 12; i++) { await m.move(b.x + 20 + i * 14, b.y + b.height / 2 + (i % 2 ? 14 : -14)); }
        await m.up();
    }
    await f.evaluate(() => document.querySelector('button[name=action][value=issue]').click());
    await f.waitForSelector('dialog[open]', { timeout: 4000 }).then(() => f.click('dialog[open] button[value="1"]'), () => {});
    f = await P.next('frame', 'p=document');
    ok(/p=document&/.test(f.url()), 'Dokument ausgestellt', f.url() + ' ' + await flash(f));
    await f.evaluate(() => document.querySelector('.doc-page, .sheet, .paper') && 1);
    const text = await f.evaluate(() => document.body.innerText);
    ok(/Echtheitsprüfung“/.test(text) && !/cfx-nui/.test(text), 'Dokument nennt den Weg im Spiel statt einer Webadresse', (text.match(/.{0,60}Echtheit.{0,80}/g) || []).join(' // '));
    ok(await f.evaluate(() => { const q = document.querySelector('[data-qr]'); return q && !/https?:/.test(q.dataset.qr) && q.dataset.qr.length > 5; }), 'QR-Code enthält nur den Prüfcode');
    const code = await f.evaluate(() => document.querySelector('[data-qr]').dataset.qr);
    await shot(P, '2-dokument');

    // ----------------------------------------------- Drucken, Abholen, Klemmbrett
    const post = (where, data) => f.evaluate(async ([w, d]) => {
        const page = await (await fetch(w)).text();
        const csrf = new DOMParser().parseFromString(page, 'text/html').querySelector('input[name=_csrf]').value;
        const r = await fetch(w, { method: 'POST', body: new URLSearchParams({ ...d, _csrf: csrf }) });
        return { status: r.status, text: await r.text() };
    }, [where, data]);
    await post('index.php?p=printers', { action: 'save', name: 'Drucker Empfang', x: '300.5', y: '-580.1', z: '43.2', heading: '70', active: '1' });
    await f.evaluate(() => location.reload()); f = await P.next('frame', 'p=document');
    await f.click('.print-form button.primary'); f = await P.next('frame', 'p=document');
    ok(P.nui.some(x => x.name === 'printQueued' && x.d.printer === 'Drucker Empfang'), 'Druckauftrag wird im Spiel gemeldet', await flash(f));
    const printer = (await fx.api('GET', 'printers', '')).data.printers[0];
    const jobs = (await fx.api('POST', 'printer_jobs', '', JSON.stringify({ printer_id: printer.id, token: P.token }))).data.jobs;
    const item = (await fx.api('POST', 'job_pickup', '', JSON.stringify({ printer_id: printer.id, job_id: (jobs[0] || {}).id, token: P.token, player: 'Ada', license: 'license:aaa' }))).data;
    ok(item.ok && item.metadata, 'Ausdruck am Drucker abgeholt', JSON.stringify([item, printer, jobs]) + await flash(f));
    const sheet = (await fx.api('POST', 'document_item', '', JSON.stringify({ token: item.metadata.sams_token, variant: item.metadata.sams_variant }))).data;
    ok(/page\.html\?_s=doc&/.test(sheet.url || ''), 'Blatt öffnet eine Seite aus der Resource', JSON.stringify([item.metadata, sheet]));
    const R = await G.join('2');
    await R.send({ action: 'viewDocument', url: sheet.url, signing: sheet.signing, label: 'Attest' });
    const v = await R.frame('v-frame', '_s=doc');
    ok(/Müller/.test(await v.evaluate(() => document.body.innerText)), 'Blatt auf dem Klemmbrett eines anderen Spielers');
    await shot(R, '5-klemmbrett');
    await R.send({ action: 'closeDocument' });

    // ------------------------------------------------ Fälschen und Systemeinbruch
    await post('index.php?p=forgery', { action: 'settings', enabled: '1', 'lv[easy][original]': '0', 'lv[easy][checks]': '2', 'lv[easy][duration]': '30', 'tl[schreiben]': 'easy', 'tl[attest]': 'medium' });
    await post('index.php?p=forgery', { action: 'site', name: 'Keller', x: '105.2', y: '-1940.5', z: '20.8', heading: '45', prop_model: 'prop_laptop_01a', active: '1' });
    const site = ((await fx.api('GET', 'game_config', '')).data.forgery.sites || [])[0] || {};
    const forge = (await fx.api('POST', 'forge_start', '', JSON.stringify({ site_id: site.id, level: 'easy', bench: true, originals: [], license: 'license:bbb', player: 'Bert', character: 'char1:bbb' }))).data;
    ok(forge.ok && /_s=forge&/.test(forge.url), 'Fälscherrechner startet', JSON.stringify(forge));
    await R.send({ action: 'openForge', url: forge.url, origin: 'https://cfx-nui-document_system', wide: true });
    let w = await R.frame('forge-frame', '_s=forge');
    const pick = async name => {
        const sends = await w.evaluate(n => { const s = document.querySelector('select[name=' + n + ']'); if (!s || s.value) { return false; } s.selectedIndex = 1; s.dispatchEvent(new Event('change', { bubbles: true })); return true; }, name);
        if (sends) { w = await R.next('forge-frame'); }
    };
    await pick('f'); await pick('type');
    ok(await w.evaluate(() => !!document.querySelector('button[value=preview]')), 'Behörde und Dokument gewählt (Formular sendet sich selbst ab)');
    await shot(R, '6-faelscher');
    await w.click('[data-cancel]');
    for (let i = 0; i < 40 && !R.nui.some(x => x.name === 'forgeCancel'); i++) { await R.page.waitForTimeout(50); }
    ok(R.nui.some(x => x.name === 'forgeCancel'), 'Abbrechen erreicht das Spiel');
    await post('index.php?p=hacks', { action: 'settings', enabled: '1' });

    // ------------------------------------------------------ Echtheitsprüfung
    await f.evaluate(() => document.querySelector('a[href*="_s=verify"]').click()); f = await P.frame('frame', '_s=verify');
    await f.fill('form input[type=text], form input[name=c], form input:not([type=hidden])', code);
    await f.press('form input:not([type=hidden])', 'Enter'); f = await P.next('frame', 'c=');
    ok(/echt|gültig|hinterlegt/i.test(await f.evaluate(() => document.body.innerText)), 'Echtheitsprüfung im Spiel');
    await shot(P, '3-echtheit');
    await f.click('text=← Zurück zum System'); f = await P.frame('frame', '_s=index');
    ok(true, 'Zurück aus der Echtheitsprüfung');

    // ------------------------------------------------------------ Klemmbrett
    const token = await fx.api('GET', 'printers', '');
    ok(token.status === 200 && Array.isArray(token.data.printers), 'Druckerliste für das Spiel');

    // ---------------------------------------------------- fetch() und Kleinkram
    ok(await f.evaluate(async () => (await fetch('index.php?p=ping')).ok), 'fetch() auf Seiten des Systems');
    const js = await f.evaluate(async () => { const r = await fetch('index.php?p=fetch_file', { method: 'POST', body: new URLSearchParams({ url: 'http://127.0.0.1:22/x.png', _csrf: document.querySelector('input[name=_csrf]').value }) }); return r.json(); });
    ok(/interne Adresse/.test(js.error || ''), 'Datei von interner Adresse wird abgelehnt', JSON.stringify(js));
    const pic = await f.evaluate(async () => { const r = await fetch('index.php?p=fetch_file', { method: 'POST', body: new URLSearchParams({ url: 'http://bilder.example/foto.png', _csrf: document.querySelector('input[name=_csrf]').value }) }); return [r.headers.get('content-type'), (await r.arrayBuffer()).byteLength]; });
    ok(pic[0] === 'image/png' && pic[1] === PNG.length, 'Bild von einer Internetadresse geholt', JSON.stringify(pic));
    await f.evaluate(() => { location.href = 'index.php?p=profile'; }); f = await P.frame('frame', 'p=profile');
    ok(true, 'Skript, das selbst zu einer .php-Adresse wechselt, wird umgelenkt');
    await open('p=system');
    ok(/ohne Webseite in der Resource/.test(await f.evaluate(() => document.body.innerText)) && !(await f.$('text=Auto-Update')), 'Systemseite erklärt den Betrieb');
    await f.click('button[value=backup]'); f = await P.next('frame', 'p=system');
    ok(fs.readdirSync(path.join(__dirname, '../../dist/document_system/data/storage/backups')).some(x => /\.sqlite\.gz$/.test(x)), 'Sicherung aus dem Tablet', await flash(f));

    // ------------------------------------------ Absturz des Threads, Zeitplan
    live.worker.terminate();
    await new Promise(r => setTimeout(r, 300));
    ok(!fx.exports.ready() && (await fx.request('2', { s: 'verify', q: '', m: 'GET' })).status === 200, 'Eine Anfrage während des Neustarts wird danach beantwortet');
    const again = (await fx.api('POST', 'tablet_launch', '', JSON.stringify({ token: P.token }))).data;
    await P.send({ action: 'openTablet', loggedIn: true, url: again.url, origin: again.origin, user: { name: 'Ada Admin' } });
    f = await P.frame('frame', 'p=dashboard');
    ok(true, 'Nach einem Absturz öffnet das Tablet ohne neue Anmeldung');

    // ---------------------------------------------------- Spieler sind getrennt
    let r = await fx.request('2', { s: 'index', q: 'p=patients', m: 'GET' });
    ok(r.page === 'index' && /p=login/.test(r.query), 'Zweiter Spieler ist nicht angemeldet');
    for (const s of ['api', 'integration', 'install', 'health', '../bin/host', 'hooks/github', '']) { r = await fx.request('2', { s, q: '', m: 'GET' }); ok(r.status === 400 && !r.gz, 'gesperrte Seite: ' + s); }
    r = await fx.request('2', { s: 'portal', q: 'page=home', m: 'GET' });
    ok(/Bert/.test(html(r)) && !/Ada/.test(html(r)), 'Bürgerportal erkennt den Spieler ohne Anmeldung');
    ok(!/Set-Cookie|SAMSSESSID/i.test(JSON.stringify(r)), 'Sitzung bleibt auf dem Server');
    const many = await Promise.all(Array.from({ length: 12 }, () => fx.request('2', { s: 'verify', q: '', m: 'GET' })));
    ok(many.filter(x => x.status === 200).length === 6 && many.filter(x => x.status === 429).length === 6, 'Höchstens 6 offene Anfragen je Spieler');
    ok((await fx.request('2', { s: 'verify', q: 'x'.repeat(9000), m: 'GET' })).status === 400, 'überlange Anfrage abgelehnt');
    const D = path.join(__dirname, '../../dist/document_system/data');
    const db = fs.readFileSync(path.join(D, 'documents.sqlite')).toString('latin1');
    ok(/fd00:/.test(db), 'Protokoll nennt Pseudo-Adressen statt echter IP-Adressen');
    fx.drop('1');
    r = await fx.request('1', { s: 'index', q: 'p=patients', m: 'GET' });
    ok(/p=login/.test(r.query), 'Nach dem Verlassen des Servers ist die Anmeldung weg');

    // ------------------------------------------------- Bürgerportal im Tablet
    const Q = await G.join('2');
    const pg = fx.exports.page('portal');
    await Q.send({ action: 'openTablet', loggedIn: true, url: pg.url, origin: pg.origin });
    const g = await Q.frame('frame', '_s=portal');
    ok(/Bert/.test(await g.evaluate(() => document.body.innerText)) && !(await g.$('text=← Zurück zum System')), 'Bürgerportal im Tablet');
    ok(await Q.page.evaluate(() => document.getElementById('btn-logout').classList.contains('hidden')), 'Bürgerportal ohne „Abmelden“');
    ok(fx.exports.page('index') === null, 'nur öffentliche Seiten ohne Anmeldung');
    await shot(Q, '4-buergerportal');

    ok(G.stray.length === 0, 'keine einzige Anfrage an fremde Adressen', G.stray.join(' '));
    const problems = [...new Set(G.problems)].filter(x => !/autofocus/i.test(x));
    ok(problems.length === 0, 'keine Skriptfehler', problems.join('\n'));
    console.log((await fx.command('status')).split('\n').pop());
    await G.stop();
    live.forbid = true;
    const no = start(path.join(__dirname, '../../dist/document_system'), {});
    await new Promise(r => setTimeout(r, 50));
    ok(/add_unsafe_worker_permission "document_system"/.test(no.log.join('\n')) && !no.exports.ready(), 'Ohne Freigabe steht die nötige Zeile in der Konsole');
    ok((await no.api('GET', 'printers', '')).status === 0 && (await no.request('9', { s: 'verify', q: '', m: 'GET' })).status === 503, 'Ohne Freigabe hängt nichts');
    const log = path.join(D, 'storage/logs');
    const entries = fs.readdirSync(log).flatMap(x => fs.readFileSync(path.join(log, x), 'utf8').split('\n')).filter(Boolean);
    ok(entries.length === 0, 'keine Fehler im Protokoll', entries.slice(0, 5).join('\n'));
    console.log(`Betrieb ohne Webseite: ${n} Prüfungen, ${bad} fehlgeschlagen`);
    process.exit(bad ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
