/*
 * Arbeits-Thread: führt das Dokumentensystem (PHP als WebAssembly) aus, eine Anfrage nach der anderen.
 * Läuft getrennt vom Spielserver-Takt, damit Seitenaufrufe keine Ruckler verursachen.
 * Aufträge kommen von host.js: api (Spielserver-Skripte), web (Seiten im Tablet), cmd (Wartung), drop (Spieler weg).
 */
'use strict';
const { parentPort, workerData, receiveMessageOnPort } = require('worker_threads');
const fs = require('fs');
const path = require('path');
const zlib = require('zlib');
const vm = require('vm');

const { root, origin, timezone, env: extraEnv, http, flag } = workerData;
const APP_URL = origin + '/web';
// Seiten, die ein Spieler aufrufen darf. api, integration, install und Wartung gehören nicht dazu.
const PAGES = ['index', 'tablet', 'doc', 'share', 'verify', 'portal', 'legal', 'bench', 'forge', 'hack'];
const RENEW_AFTER = 1000; // PHP gibt nicht jeden Speicher zurück: danach in einer ruhigen Sekunde neu aufsetzen
const EXTENSIONS = ['zlib', 'mbstring', 'gd', 'sqlite', 'pdo-sqlite'];

let php = null;
let served = 0;
let apiKey = '';
const out = { buf: Buffer.alloc(1 << 20), len: 0 };
let err = [];
let input = null;
let pos = 0;
const jars = new Map(); // Cookies je Spieler (nur hier, der Spieler bekommt sie nie zu sehen)
const cache = {};

function runtimeFile(name) {
    return cache[name] || (cache[name] = fs.readFileSync(path.join(root, 'runtime', name)));
}

function loadPhp() {
    const module = { exports: {} };
    const src = runtimeFile('php8.3-cgi-node.js').toString('utf8');
    const wrap = vm.runInThisContext('(function (exports, require, module, __filename, __dirname) {' + src + '\n})', { filename: 'php8.3-cgi-node.js' });
    wrap(module.exports, require, module, path.join(root, 'runtime', 'php8.3-cgi-node.js'), path.join(root, 'runtime'));
    return module.exports.default || module.exports;
}

/** Ordner in den Arbeitsspeicher von PHP kopieren (schneller als einzelne Dateizugriffe, vor allem unter Windows). */
function copyIn(FS, from, to) {
    FS.mkdirTree(to);
    for (const e of fs.readdirSync(from, { withFileTypes: true })) {
        const a = path.join(from, e.name);
        const b = to + '/' + e.name;
        if (e.isDirectory()) { copyIn(FS, a, b); } else if (e.isFile()) { FS.writeFile(b, fs.readFileSync(a)); }
    }
}

/** Anfrage nach außen: Der Hauptteil erledigt sie, PHP wartet so lange. */
function outside(request) {
    const id = Math.random().toString(36).slice(2);
    const until = Date.now() + (Math.min(15, request.timeout || 5) + 2) * 1000;
    Atomics.store(flag, 0, 0);
    http.postMessage({ ...request, id });
    for (;;) {
        const m = receiveMessageOnPort(http);
        if (m && m.message.id === id) { return m.message; }
        if (m) { continue; } // verspätete Antwort auf eine frühere Anfrage
        const left = until - Date.now();
        if (left <= 0) { return { status: 0, body: '', location: '', error: 'Zeitüberschreitung' }; }
        Atomics.wait(flag, 0, 0, left);
        Atomics.store(flag, 0, 0);
    }
}

function httpDevice(FS) {
    let sent = [];
    let answer = null;
    const dev = FS.makedev(80, 0);
    FS.registerDevice(dev, {
        open() { sent = []; answer = null; },
        write(stream, buffer, offset, length) { sent.push(Buffer.from(buffer.subarray(offset, offset + length))); return length; },
        read(stream, buffer, offset, length) {
            if (!answer) {
                let res;
                try { res = outside(JSON.parse(Buffer.concat(sent).toString('utf8'))); } catch (e) { res = { status: 0, error: String(e.message || e) }; }
                answer = Buffer.from(JSON.stringify(res));
            }
            const n = Math.min(length, answer.length);
            buffer.set(answer.subarray(0, n), offset);
            answer = answer.subarray(n);
            return n;
        },
    });
    FS.mkdev('/dev/hosthttp', dev);
}

const putenv = (k, v) => php.ccall('wasm_sapi_cgi_putenv', 'number', ['string', 'string'], [k, String(v)]);

async function boot() {
    const libs = fs.readdirSync(path.join(root, 'runtime')).filter(f => f.endsWith('.so'));
    const make = loadPhp();
    const args = {
        persist: [],
        stdin: () => (input && pos < input.length ? input[pos++] : null),
        stdout: x => {
            if (out.len === out.buf.length) { const b = Buffer.alloc(out.buf.length * 2); out.buf.copy(b); out.buf = b; }
            out.buf[out.len++] = x;
        },
        stderr: x => { if (err.length < 4000) { err.push(x); } },
        locateFile: f => {
            f = path.basename(f);
            if (f === 'libxml2.so') { return 'data:,'; } // XML wird nicht gebraucht
            return path.join(root, 'runtime', f.endsWith('.wasm') ? 'php8.3-cgi.wasm' : f);
        },
    };
    php = await make(args);
    await php.ccall('pib_storage_init', 'number', [], [], { async: true });
    const FS = php.FS;
    const NODEFS = FS.filesystems.NODEFS;
    // Geschriebenes wirklich auf die Platte bringen: Schutz der Datenbank bei Stromausfall
    NODEFS.stream_ops.fsync = stream => { try { fs.fsyncSync(stream.nfd); } catch (e) { /* z. B. nur gelesene Datei */ } return 0; };
    FS.mkdirTree('/preload');
    for (const f of libs) { FS.writeFile('/preload/' + f, runtimeFile(f)); }
    copyIn(FS, path.join(root, 'system'), '/srv');
    FS.mkdirTree('/data');
    FS.mount(NODEFS, { root: path.join(root, 'data') }, '/data');
    httpDevice(FS);
    FS.writeFile('/php.ini', EXTENSIONS.map(e => 'extension=/preload/php8.3-' + e + '.so').concat([
        'memory_limit=256M', 'max_execution_time=0', 'post_max_size=12M', 'upload_max_filesize=8M', 'expose_php=0',
        'display_errors=0', 'log_errors=1', 'error_log=/data/storage/logs/php.log', 'cgi.force_redirect=0', 'zend.assertions=-1',
        'session.save_path=/data/sessions', 'session.gc_maxlifetime=43200', 'session.use_strict_mode=1',
    ]).join('\n') + '\n');
    putenv('PHPRC', '/php.ini');
    putenv('PHP_INI_SCAN_DIR', '/config');
    await php.ccall('wasm_sapi_cgi_init', 'number', [], [], { async: true });
    served = 0;
}

/** Ein Skript ausführen. env muss jede anfragebezogene Variable setzen, weil PHP alte Werte sonst behält. */
async function run(file, o) {
    if (!php) { await boot(); }
    out.len = 0; err = []; pos = 0;
    input = o.body && o.body.length ? o.body : null;
    const name = '/' + path.posix.basename(file);
    const player = o.player || {};
    const env = {
        ...extraEnv, SAMS_HOST: 'fivem', DB_DRIVER: 'sqlite', DB_SQLITE_PATH: '/data/documents.sqlite', STORAGE_PATH: '/data/storage',
        APP_URL, APP_TIMEZONE: timezone, API_KEY: apiKey, SAMS_PLAYER_ID: player.discord || '', SAMS_PLAYER_NAME: player.name || '',
        SAMS_HOST_CMD: o.cmd || '', SAMS_HOST_ARGS: o.args || '', HTTP_X_API_KEY: o.key || '',
        REQUEST_METHOD: o.method || 'GET', REMOTE_ADDR: player.addr || '127.0.0.1', HTTP_HOST: origin.replace('https://', ''), HTTPS: 'on',
        DOCUMENT_ROOT: '/srv/public', SCRIPT_FILENAME: '/srv/' + file, PATH_TRANSLATED: '/srv/' + file, SCRIPT_NAME: name, PHP_SELF: name,
        QUERY_STRING: o.query || '', REQUEST_URI: name + (o.query ? '?' + o.query : ''), HTTP_COOKIE: o.cookie || '', REDIRECT_STATUS: '200',
        CONTENT_TYPE: input ? o.type || 'application/x-www-form-urlencoded' : '', CONTENT_LENGTH: input ? input.length : 0,
        HTTP_USER_AGENT: 'DocumentTablet', HTTP_ACCEPT_LANGUAGE: '', SERVER_PROTOCOL: 'HTTP/1.1', GATEWAY_INTERFACE: 'CGI/1.1', SERVER_SOFTWARE: 'document_system',
    };
    for (const k in env) { putenv(k, env[k]); }
    try {
        await php.ccall('wasm_sapi_cgi_main', 'number', ['number', 'number'], [0, 0], { async: true });
    } catch (e) {
        php = null; // Laufzeit ist nach einem Absturz unbrauchbar: beim nächsten Aufruf neu
        throw e;
    }
    served++;
    const raw = Buffer.from(out.buf.subarray(0, out.len));
    const cut = raw.indexOf('\r\n\r\n');
    if (cut < 0) { throw new Error('PHP ohne Antwort: ' + Buffer.from(err).toString().slice(0, 500)); }
    const headers = raw.subarray(0, cut).toString('utf8').split('\r\n').map(l => { const i = l.indexOf(':'); return [l.slice(0, i).toLowerCase(), l.slice(i + 1).trim()]; });
    const get = n => (headers.find(h => h[0] === n) || [])[1] || '';
    return { status: parseInt(get('status'), 10) || 200, get, cookies: headers.filter(h => h[0] === 'set-cookie').map(h => h[1]), body: raw.subarray(cut + 4) };
}

// ------------------------------------------------------------------ Seiten

const PAGE_RE = PAGES.join('|');
const ABS = APP_URL.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '/';
const ATTR = new RegExp('(\\s(?:href|action|formaction)=["\'])(?:' + ABS + ')?(' + PAGE_RE + ')\\.php(\\?)?', 'g');
const SCRIPT_NAV = new RegExp('(location(?:\\.href)?\\s*=\\s*(?:\'|"|&#0?39;|&quot;))(?:' + ABS + ')?(' + PAGE_RE + ')\\.php(\\?)?', 'g');
const MEDIA = new RegExp('\\ssrc=(["\'])(?:' + ABS + ')?((?:' + PAGE_RE + ')\\.php)', 'g');
const LINK = new RegExp(ABS + '(' + PAGE_RE + ')\\.php(\\?)?', 'g');
const toPage = (m, before, name, q) => before + 'page.html?_s=' + name + (q ? '&' : '');

/** Adressen *.php gibt es im Spiel nicht: auf page.html umschreiben, das die Seite über den Spielserver holt. */
function rewriteHtml(html) {
    html = html.replace(ATTR, toPage).replace(SCRIPT_NAV, toPage).replace(MEDIA, ' data-local-src=$1$2');
    const tag = '<script src="bridge.js"></script>';
    const head = html.search(/<head[^>]*>/i);
    if (head >= 0) { const end = html.indexOf('>', head) + 1; return html.slice(0, end) + tag + html.slice(end); }
    return html.replace(/^\s*(<!doctype[^>]*>)?/i, m => (m || '<!doctype html>') + tag);
}

/** Dieselbe Umschreibung für Adressen in Antworten an die Resource document_tablet. */
const rewriteLinks = text => text.replace(LINK, (m, name, q) => APP_URL + '/page.html?_s=' + name + (q ? '&' : ''));

function cookieHeader(jar) {
    return [...jar].map(([k, v]) => k + '=' + v).join('; ');
}

async function web(job) {
    let { page, query, method, type, body } = job;
    let jar = jars.get(job.player.key);
    if (!jar) { jars.set(job.player.key, jar = new Map()); }
    let hash = '';
    for (let hop = 0; hop < 6; hop++) {
        if (!PAGES.includes(page)) { return { status: 404 }; }
        const r = await run('public/' + page + '.php', { method, query, type, body, cookie: cookieHeader(jar), player: job.player });
        for (const c of r.cookies) {
            const [, k, v] = /^([^=;\s]+)=([^;]*)/.exec(c) || [];
            if (k) { if (v === '' || v === 'deleted') { jar.delete(k); } else { jar.set(k, v); } }
        }
        const to = r.get('location');
        if (r.status >= 300 && r.status < 400 && to) {
            const u = new URL(to, APP_URL + '/' + page + '.php');
            if (u.origin !== origin) { return { status: 200, outside: u.href }; }
            page = (/([a-z]+)\.php$/.exec(u.pathname) || [, 'index'])[1];
            query = u.search.slice(1);
            hash = u.hash;
            method = 'GET'; body = null; type = '';
            continue;
        }
        const ctype = r.get('content-type') || 'text/html';
        const isHtml = r.body.length > 0 && /^text\/html/i.test(ctype);
        const data = isHtml ? Buffer.from(rewriteHtml(r.body.toString('utf8'))) : r.body;
        const file = /filename="([^"]*)"/.exec(r.get('content-disposition'));
        return { status: r.status, type: ctype, page, query, hash, file: file ? file[1] : '', gz: zlib.gzipSync(data, { level: 5 }).toString('base64') };
    }
    return { status: 508 };
}

async function cmd(name, args) {
    const r = await run('bin/host.php', { cmd: name, args: JSON.stringify(args || {}) });
    try { return JSON.parse(r.body.toString('utf8')); } catch (e) { throw new Error('Unlesbare Antwort: ' + r.body.toString('utf8').slice(0, 300)); }
}

async function handle(job) {
    switch (job.kind) {
        case 'api': {
            const query = 'action=' + encodeURIComponent(job.action) + (job.query ? '&' + job.query : '');
            const r = await run('public/api.php', { method: job.method, query, type: 'application/json', body: job.body ? Buffer.from(job.body) : null, key: apiKey });
            return { status: r.status, body: rewriteLinks(r.body.toString('utf8')) };
        }
        case 'web': return web({ ...job, body: job.body ? Buffer.from(job.body, 'base64') : null });
        case 'cmd': {
            const r = await cmd(job.name, job.args);
            if (job.name === 'setup' && r.ok) { apiKey = r.key || job.args.key; delete r.key; }
            return r;
        }
        case 'renew': if (served >= RENEW_AFTER) { php = null; await boot(); return { renewed: true }; } return {};
    }
    return {};
}

let chain = Promise.resolve();
parentPort.on('message', job => {
    if (job.kind === 'drop') { jars.delete(job.key); return; }
    chain = chain.then(async () => {
        const t = Date.now();
        let res;
        try { res = await handle(job); } catch (e) {
            res = { status: 500, ok: false, error: String((e && e.message) || e) };
            parentPort.postMessage({ log: 'error', text: job.kind + ' ' + (job.page || job.action || job.name || '') + ': ' + String((e && e.stack) || e) });
        }
        parentPort.postMessage({ id: job.id, res, ms: Date.now() - t });
    });
});

(async () => {
    const probe = path.join(root, 'data', '.schreibtest');
    fs.writeFileSync(probe, 'ok');
    fs.unlinkSync(probe);
    const t = Date.now();
    await boot();
    parentPort.postMessage({ ready: true, ms: Date.now() - t });
})().catch(e => parentPort.postMessage({ failed: String((e && e.stack) || e) }));
