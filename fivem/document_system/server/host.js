/*
 * Wolfpack Documents ohne Webseite: Hauptteil im FiveM-Server.
 * Nimmt Seitenaufrufe der Spieler und Aufrufe der Resource document_tablet an und gibt sie an den Arbeits-Thread
 * (worker.js) weiter. Erledigt außerdem Zeitplan, Sicherung, Konsolenbefehle und Anfragen nach außen (Discord, Fotos).
 */
'use strict';
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { Worker, MessageChannel } = require('worker_threads');

const RES = GetCurrentResourceName();
const ROOT = path.resolve(GetResourcePath(RES));
const DATA = path.join(ROOT, 'data');
const PAGES = ['index', 'tablet', 'doc', 'share', 'verify', 'portal', 'legal', 'bench', 'forge', 'hack'];
const HANG_MS = 60000;      // so lange darf eine Anfrage höchstens dauern
const MAX_WAITING = 6;      // gleichzeitig offene Anfragen je Spieler
const RATE = 8, BURST = 40; // Seitenaufrufe je Spieler und Sekunde
const MAX_BODY = 11 * 1024 * 1024;

const say = (text, color = '^5') => console.log(`${color}[${RES}]^7 ${text}`);
const later = fn => setImmediate(fn); // Antworten an Lua immer aus dem Takt der Resource heraus

let worker = null;
let ready = false;
let stopping = false;
let restarts = 0;
let startError = '';
let info = {};
let current = null;
let dirty = true;
let seq = 0;
const queues = { api: [], web: [] }; // Spielserver-Aufrufe haben Vorrang vor Seiten
const players = new Map();
const stats = { count: 0, ms: 0, slow: 0 };

// ------------------------------------------------------------------ Aufträge

function next() {
    if (current || !ready) { return; }
    const job = queues.api.shift() || queues.web.shift();
    if (!job) { return; }
    current = job;
    job.started = Date.now();
    worker.postMessage(job.msg);
}

function finish(job, res) {
    if (current === job) { current = null; }
    if (job.timer) { clearTimeout(job.timer); }
    later(() => { try { job.done(res); } catch (e) { say('Antwort nicht zustellbar: ' + e.message, '^3'); } });
}

function ask(queue, msg) {
    return new Promise(done => {
        msg.id = ++seq;
        queues[queue].push({ msg, done });
        next();
    });
}

function failAll(res) {
    if (current) { finish(current, res); }
    for (const q of Object.values(queues)) { while (q.length) { finish(q.shift(), res); } }
}

function startWorker() {
    ready = false;
    const channel = new MessageChannel();
    const flag = new Int32Array(new SharedArrayBuffer(4));
    channel.port1.on('message', async req => {
        const res = await outsideRequest(req);
        channel.port1.postMessage({ ...res, id: req.id });
        Atomics.store(flag, 0, 1);
        Atomics.notify(flag, 0);
    });
    channel.port1.unref();
    let w;
    try {
        w = new Worker(fs.readFileSync(path.join(ROOT, 'server', 'worker.js'), 'utf8'), {
            eval: true, name: RES, transferList: [channel.port2],
            workerData: { root: ROOT, origin: 'https://cfx-nui-' + RES, timezone: GetConvar('documents_timezone', 'Europe/Berlin'),
                env: { DISCORD_BOT_TOKEN: GetConvar('documents_discord_bot_token', ''), DISCORD_GUILD_ID: GetConvar('documents_discord_guild_id', '') }, http: channel.port2, flag },
        });
    } catch (e) {
        startError = 'keine Freigabe für einen eigenen Arbeits-Thread';
        say('FiveM erlaubt dieser Resource noch keinen eigenen Arbeits-Thread. Ohne ihn würde jeder Seitenaufruf den Spielserver kurz anhalten.', '^1');
        say(`Bitte in der server.cfg VOR "ensure ${RES}" eintragen und den Server neu starten:`, '^1');
        console.log(`^2    add_unsafe_worker_permission "${RES}"^7`);
        say('(Meldung von FiveM: ' + e.message + ')');
        return;
    }
    worker = w;
    w.on('message', m => {
        if (worker !== w) { return; }
        if (m.log) { say(m.text, '^1'); return; }
        if (m.failed) { startError = m.failed; say('Start fehlgeschlagen: ' + m.failed, '^1'); return; }
        if (m.ready) { setup(m.ms); return; }
        const job = current;
        if (!job || job.msg.id !== m.id) { return; }
        stats.count++; stats.ms += m.ms;
        if (m.ms > 1000) { stats.slow++; }
        finish(job, m.res);
        next();
    });
    w.on('error', e => say('Arbeits-Thread abgestürzt: ' + ((e && e.stack) || e), '^1'));
    w.on('exit', () => {
        if (worker !== w) { return; }
        worker = null; ready = false;
        failAll({ status: 503 });
        if (stopping) { return; }
        restarts++;
        const wait = Math.min(60, 2 ** Math.min(6, restarts));
        say(`Arbeits-Thread beendet, Neustart in ${wait} s. Spieler müssen sich danach neu anmelden.`, '^3');
        setTimeout(startWorker, wait * 1000);
    });
}

/** Datenbank anlegen oder aktualisieren, dann freigeben. */
async function setup(bootMs) {
    const keyFile = path.join(DATA, 'api.key');
    if (!fs.existsSync(keyFile)) { fs.writeFileSync(keyFile, crypto.randomBytes(32).toString('hex'), { mode: 0o600 }); }
    ready = true;
    const done = ask('api', { kind: 'cmd', name: 'setup', args: { key: fs.readFileSync(keyFile, 'utf8').trim() } });
    ready = false; // Spieler warten, bis die Datenbank steht
    const r = await done;
    if (!r.ok) {
        startError = r.error || 'unbekannter Fehler';
        say('Datenbank konnte nicht vorbereitet werden: ' + startError, '^1');
        say(`Einzelheiten: ${RES}/data/storage/logs/`, '^1');
        return;
    }
    (r.log || []).filter(l => r.users || !l.startsWith('→')).forEach(l => say(l)); // erste Einrichtung: nicht jede Tabelle melden
    info = r;
    startError = '';
    ready = true;
    setTimeout(() => { if (ready) { restarts = 0; } }, 300000);
    say(`Version ${r.version} bereit – ohne Webseite, PHP ${r.php}, Start in ${(bootMs / 1000).toFixed(1)} s.`, '^2');
    if (!r.users) {
        say('Es gibt noch kein Konto. Hauptadministrator in dieser Konsole anlegen:', '^3');
        console.log('^2    documents admin <Benutzername> <Name>^7');
    }
    next();
}

setInterval(() => {
    // Hängt eine Anfrage, den Thread neu starten statt alle warten zu lassen
    if (current && Date.now() - current.started > HANG_MS && worker) {
        say('Anfrage hängt (' + (current.msg.page || current.msg.action || current.msg.name) + ') – Arbeits-Thread wird neu gestartet.', '^1');
        worker.terminate();
    }
}, 5000);

// ------------------------------------------------------------------ Aufrufe der Resource document_tablet

/** api(method, action, query, body, cb): wie api.php auf dem Webserver. cb(status, text) */
exports('api', (method, action, query, body, cb) => {
    if (typeof cb !== 'function') { return; }
    if (!worker || startError) { later(() => cb(0, '')); return; }
    if (method === 'POST') { dirty = true; }
    ask('api', { kind: 'api', method: method === 'POST' ? 'POST' : 'GET', action: String(action), query: String(query || ''), body: body ? String(body) : '' })
        .then(r => cb(r.status || 500, r.body || ''));
});

/** Adresse einer öffentlichen Seite (Bürgerportal, Echtheitsprüfung) für das Tablet. */
exports('page', name => (ready && ['portal', 'verify', 'legal'].includes(name)
    ? { url: `https://cfx-nui-${RES}/web/page.html?_s=${name}&_n=1`, origin: `https://cfx-nui-${RES}` } : null));

exports('ready', () => ready);

// ------------------------------------------------------------------ Seiten der Spieler

/** Pseudo-Adresse aus der Lizenz: Bremsen gegen Durchprobieren wirken je Spieler, echte IP-Adressen werden nie gespeichert. */
function pseudoAddr(license) {
    const h = crypto.createHash('sha256').update('documents:' + license).digest('hex');
    return 'fd00:' + h.slice(0, 28).match(/.{4}/g).join(':');
}

function player(src) {
    let p = players.get(src);
    if (!p) {
        const license = GetPlayerIdentifierByType(src, 'license') || 'src:' + src;
        const discord = String(GetPlayerIdentifierByType(src, 'discord') || '').replace(/\D/g, '');
        p = { key: src, addr: pseudoAddr(license), discord, name: String(GetPlayerName(src) || '').slice(0, 60), tokens: BURST, at: Date.now(), waiting: 0 };
        players.set(src, p);
    }
    const now = Date.now();
    p.tokens = Math.min(BURST, p.tokens + (now - p.at) / 1000 * RATE);
    p.at = now;
    return p;
}

onNet('document_system:req', async (id, req) => {
    const src = String(source);
    if (!Number.isInteger(id) || !req || typeof req !== 'object') { return; }
    const reply = res => {
        if (!players.has(src)) { return; }
        if (res.gz && res.gz.length > 8000) { TriggerLatentClientEvent('document_system:res', src, 512000, id, res); } else { emitNet('document_system:res', src, id, res); }
    };
    const p = player(src);
    const str = v => (typeof v === 'string' ? v : '');
    const page = str(req.s), query = str(req.q), body = str(req.b);
    if (!PAGES.includes(page) || query.length > 8000 || body.length > MAX_BODY) { return reply({ status: 400 }); }
    if (p.tokens < 1 || p.waiting >= MAX_WAITING) { return reply({ status: 429 }); }
    if (startError) { return reply({ status: 503 }); }
    p.tokens--; p.waiting++;
    const method = req.m === 'POST' ? 'POST' : 'GET';
    if (method === 'POST') { dirty = true; }
    const res = await ask('web', { kind: 'web', page, query, method, type: str(req.t).replace(/[\r\n]/g, '').slice(0, 200), body,
        player: { key: src, addr: p.addr, discord: p.discord, name: p.name } });
    p.waiting--;
    reply(res);
});

on('playerDropped', () => {
    const src = String(source);
    players.delete(src);
    if (worker) { worker.postMessage({ kind: 'drop', key: src }); }
});

// ------------------------------------------------------------------ Anfragen nach außen

const net = require('net');
const dns = require('dns');
const internal = new net.BlockList();
[['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.168.0.0', 16],
    ['198.18.0.0', 15], ['224.0.0.0', 3]].forEach(([a, n]) => internal.addSubnet(a, n));
[['::', 127], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8], ['64:ff9b::', 96]].forEach(([a, n]) => internal.addSubnet(a, n, 'ipv6'));
const isInternal = (address, family) => internal.check(address, family === 6 ? 'ipv6' : 'ipv4');

/** Nur öffentliche Ziele: sonst könnte ein Spieler über eine Foto-Adresse Dienste im Netz des Servers ansprechen. */
function publicLookup(host, options, cb) {
    dns.lookup(host, { ...options, all: true }, (e, list) => {
        if (e) { return cb(e); }
        const ok = list.filter(a => !isInternal(a.address, a.family));
        if (!ok.length) { return cb(new Error('interne Adresse nicht erlaubt')); }
        return options.all ? cb(null, ok) : cb(null, ok[0].address, ok[0].family);
    });
}

function outsideRequest(req) {
    return new Promise(resolve => {
        const fail = error => resolve({ status: 0, body: '', location: '', error });
        let url;
        try { url = new URL(req.url); } catch (e) { return fail('ungültige Adresse'); }
        if (!['http:', 'https:'].includes(url.protocol)) { return fail('ungültige Adresse'); }
        const host = url.hostname.replace(/^\[|\]$/g, '');
        const literal = net.isIP(host);
        if (literal && isInternal(host, literal)) { return fail('interne Adresse nicht erlaubt'); }
        const headers = {};
        (req.headers || []).forEach(h => { const i = h.indexOf(':'); if (i > 0) { headers[h.slice(0, i).trim()] = h.slice(i + 1).trim(); } });
        const body = Buffer.from(req.body || '', 'base64');
        if (body.length) { headers['Content-Length'] = body.length; }
        const timeout = Math.min(15, req.timeout || 5) * 1000;
        const r = require(url.protocol === 'https:' ? 'https' : 'http').request(url, { method: req.method || 'GET', headers, lookup: publicLookup, timeout }, res => {
            const parts = [];
            let size = 0;
            res.on('data', d => { size += d.length; if (size > 3 * 1024 * 1024) { r.destroy(new Error('Datei zu groß')); } else { parts.push(d); } });
            res.on('end', () => {
                let location = '';
                try { location = res.headers.location ? new URL(res.headers.location, url).href : ''; } catch (e) { /* unbrauchbar */ }
                resolve({ status: res.statusCode, body: Buffer.concat(parts).toString('base64'), location, error: '' });
            });
            res.on('error', e => fail(e.message));
        });
        const timer = setTimeout(() => r.destroy(new Error('Zeitüberschreitung')), timeout);
        r.on('close', () => clearTimeout(timer));
        r.on('error', e => fail(e.message));
        r.end(body);
    });
}

// ------------------------------------------------------------------ Zeitplan

const service = (name, args) => ask('api', { kind: 'cmd', name, args });

setInterval(async () => {
    if (!ready) { return; }
    const r = await service('cron');
    (r.log || []).forEach(l => say(l));
    if (!r.ok) { say('Zeitplan: ' + (r.error || 'Fehler'), '^3'); }
    if (!current && !queues.web.length) { await ask('api', { kind: 'renew' }); }
}, 60000);

setInterval(async () => {
    if (!ready || !dirty) { return; }
    dirty = false;
    const r = await service('flush'); // Discord-Nachrichten zeitnah senden, wenn jemand gearbeitet hat
    if (r.sent >= 5) { dirty = true; }
}, 15000);

/** Tägliche Sicherung: sobald die jüngste älter als 24 Stunden ist. */
async function dailyBackup() {
    if (!ready || !info.users) { return; }
    const dir = path.join(DATA, 'storage', 'backups');
    const newest = fs.existsSync(dir) ? Math.max(0, ...fs.readdirSync(dir).filter(f => f.endsWith('.gz')).map(f => fs.statSync(path.join(dir, f)).mtimeMs)) : 0;
    if (Date.now() - newest < 24 * 3600 * 1000) { return; }
    const r = await service('backup', { tag: 'taeglich' });
    say(r.ok ? 'Tägliche Sicherung: ' + r.file : 'Sicherung fehlgeschlagen: ' + r.error, r.ok ? '^5' : '^1');
}
setInterval(dailyBackup, 30 * 60000);
setTimeout(dailyBackup, 5 * 60000);

// ------------------------------------------------------------------ Serverkonsole

RegisterCommand('documents', async (src, args) => {
    if (src !== 0) { return; } // Einmalpasswörter nur in der Konsole
    const [what, name, ...rest] = args;
    if (what === 'admin' || what === 'reset' || what === 'backup') {
        if (!ready) { return say('Das System ist noch nicht bereit. ' + startError, '^3'); }
        if (what !== 'backup' && !name) { return say(`So geht es: documents ${what} <Benutzername>${what === 'admin' ? ' <Name>' : ''}`, '^3'); }
        const r = await service(what, { username: name, name: rest.join(' ') });
        if (!r.ok) { return say(r.error, '^1'); }
        if (what === 'backup') { return say(`Gesichert: ${RES}/data/storage/backups/${r.file}`, '^2'); }
        if (what === 'admin') { info.users = (info.users || 0) + 1; }
        say(`Benutzername: ${r.username}   Einmalpasswort: ${r.password}`, '^2');
        return say('Damit im Spiel am DocumentTablet anmelden. Beim ersten Mal wird ein eigenes Passwort festgelegt.');
    }
    if (what === '2fa') {
        if (!ready) { return say('Das System ist noch nicht bereit. ' + startError, '^3'); }
        const r = await service('twofa', { mode: name || '' });
        return r.ok ? say('Zwei-Faktor-Anmeldung: ' + r.label, '^2') : say(r.error, '^1');
    }
    if (what === 'status') {
        say(ready ? `bereit, Version ${info.version}` : 'nicht bereit: ' + (startError || 'startet noch'), ready ? '^2' : '^3');
        return say(`Anfragen: ${stats.count}, im Schnitt ${stats.count ? Math.round(stats.ms / stats.count) : 0} ms, über 1 s: ${stats.slow}, wartend: ${queues.api.length + queues.web.length}, Speicher (ganzer Server): ${Math.round(process.memoryUsage().rss / 1048576)} MB`);
    }
    say('Befehle: documents admin <Benutzername> <Name> · documents reset <Benutzername> · documents 2fa <Wert> · documents status · documents backup');
}, true);

// ------------------------------------------------------------------ Start

on('onResourceStop', name => {
    if (name !== RES) { return; }
    stopping = true;
    if (worker) { worker.terminate(); }
});

(() => {
    if (parseInt(process.versions.node, 10) < 22) {
        startError = 'FiveM-Server zu alt';
        return say(`Diese Resource braucht Node 22 (gefunden: ${process.versions.node}). Bitte die FiveM-Serverdateien auf die empfohlene Version aktualisieren.`, '^1');
    }
    if (!fs.existsSync(path.join(ROOT, 'system')) || !fs.existsSync(path.join(ROOT, 'runtime'))) {
        startError = 'unvollständig';
        return say('Die Ordner system/ und runtime/ fehlen. Bitte das fertige Paket verwenden (nicht den Ordner aus dem Quelltext).', '^1');
    }
    for (const d of ['', 'storage', 'storage/logs', 'storage/backups', 'sessions']) { fs.mkdirSync(path.join(DATA, d), { recursive: true }); }
    startWorker();
})();
