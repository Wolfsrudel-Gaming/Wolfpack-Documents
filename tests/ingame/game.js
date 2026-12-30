/*
 * Spielt das Tablet im Browser nach: die echte Oberfläche von document_tablet (web/), die Seiten von document_system
 * und dahinter server/host.js mit PHP im nachgestellten Spielserver (fxserver.js). Kein Webserver, kein Internet.
 */
'use strict';
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');
const start = require('./fxserver.js');
const ROOT = path.resolve(__dirname, '../..');
const MIME = { html: 'text/html; charset=utf-8', js: 'application/javascript; charset=utf-8', css: 'text/css; charset=utf-8', svg: 'image/svg+xml', png: 'image/png', jpg: 'image/jpeg', webp: 'image/webp', woff2: 'font/woff2' };

module.exports = async function game({ dist = path.join(ROOT, 'dist'), convars, keepData = false } = {}) {
    const root = path.join(dist, 'document_system');
    if (!keepData) { fs.rmSync(path.join(root, 'data'), { recursive: true, force: true }); }
    const players = { 1: { license: 'aaa', discord: '111111111111111111', name: 'Ada' }, 2: { license: 'bbb', discord: '222222222222222222', name: 'Bert' } };
    const fx = start(root, { players, convars });
    await fx.ready();
    const browser = await chromium.launch();
    const G = { fx, browser, problems: [], sent: [], stray: [] };

    /** Ein Spieler mit eigenem Spiel-Fenster. */
    G.join = async src => {
        const ctx = await browser.newContext({ viewport: { width: 1600, height: 900 } });
        ctx.setDefaultTimeout(6000);
        const page = await ctx.newPage();
        const P = { page, src, nui: [], token: null };
        const cors = { 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': '*' };
        const file = (route, base) => {
            const p = decodeURIComponent(new URL(route.request().url()).pathname);
            const f = path.join(base, p);
            if (!fs.existsSync(f) || !fs.statSync(f).isFile()) { G.problems.push('404 ' + route.request().url()); return route.fulfill({ status: 404, body: '' }); }
            return route.fulfill({ status: 200, contentType: MIME[f.split('.').pop()] || 'application/octet-stream', headers: cors, body: fs.readFileSync(f) });
        };
        const launch = async () => { const r = await fx.api('POST', 'tablet_launch', '', JSON.stringify({ token: P.token })); return r.data; };
        await ctx.route('**/*', async route => {
            const rq = route.request(), u = new URL(rq.url());
            if (rq.method() === 'OPTIONS') { return route.fulfill({ status: 204, headers: cors }); }
            if (u.hostname === 'cfx-nui-document_tablet') { return file(route, path.join(ROOT, 'fivem/document_tablet')); }
            if (u.hostname === 'cfx-nui-document_system') { return file(route, root); }
            const json = d => route.fulfill({ status: 200, contentType: 'application/json', headers: cors, body: JSON.stringify(d) });
            if (u.hostname === 'document_system' && u.pathname === '/http') {
                const req = rq.postDataJSON();
                G.sent.push(req);
                return json(await fx.request(src, req));
            }
            if (u.hostname === 'document_tablet') {
                const name = u.pathname.slice(1), d = rq.postDataJSON();
                P.nui.push({ name, d });
                if (name === 'login') {
                    const r = await fx.api('POST', 'tablet_login', '', JSON.stringify({ ...d, license: players[src].license, player: players[src].name }));
                    if (r.data.status !== 'ok') { return json(r.data); }
                    P.token = r.data.token;
                    const l = await launch();
                    return json({ status: 'ok', user: r.data.user, url: l.url, origin: l.origin });
                }
                return json(true);
            }
            if (!/^(data|blob):/.test(rq.url())) { G.stray.push(rq.url()); }
            return route.abort();
        });
        page.on('pageerror', e => G.problems.push('Skriptfehler: ' + e.message));
        page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) { G.problems.push('Konsole: ' + m.text()); } });
        await page.goto('https://cfx-nui-document_tablet/web/index.html');
        P.send = d => page.evaluate(x => window.postMessage(x, '*'), d);
        /** Rahmen mit fertig geschriebener Seite */
        P.frame = async (id = 'frame', want = null, fresh = false) => {
            const h = await page.waitForSelector('#' + id);
            for (let i = 0; i < 300; i++) {
                const f = await h.contentFrame();
                const ok = f && await f.evaluate(([w, n]) => document.readyState === 'complete' && !document.getElementById('s') && document.body && !(n && window.testSeen)
                    && (!w || (location.search + location.hash).includes(w)) && (window.testSeen = true), [want, fresh]).catch(() => false);
                if (ok) { return f; }
                await page.waitForTimeout(50);
            }
            throw new Error('Seite kam nicht: ' + want + ' statt ' + page.frames().map(f => f.url()).join(' '));
        };
        /** Auf die nächste Seite warten, auch wenn die Adresse gleich bleibt (z. B. nach dem Speichern) */
        P.next = (id, want) => P.frame(id, want, true);
        return P;
    };
    G.stop = async () => { fx.stop(); await browser.close(); };
    return G;
};
