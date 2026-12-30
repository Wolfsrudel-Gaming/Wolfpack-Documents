/*
 * Stellt für die Tests so viel vom FiveM-Server nach, wie server/host.js braucht: Exports, Ereignisse, Konsole, Spieler.
 * Kein Ersatz für einen Test im echten Server.
 */
'use strict';
const path = require('path');
const vm = require('vm');
const fs = require('fs');
const { EventEmitter } = require('events');

module.exports = function start(root, { convars = {}, players = {}, quiet = true } = {}) {
    const bus = new EventEmitter();
    const waiting = new Map();
    const fx = { exports: {}, commands: {}, log: [], bus };
    const colors = s => s.replace(/\^\d/g, '');
    const fakeConsole = { log: s => { fx.log.push(colors(String(s))); if (!quiet) { console.log(colors(String(s))); } } };
    const answer = (name, src, id, res) => { const k = src + ':' + id; const cb = waiting.get(k); if (cb) { waiting.delete(k); cb(res); } };
    const g = {
        GetCurrentResourceName: () => 'document_system',
        GetResourcePath: () => path.dirname(root) + '//' + path.basename(root), // FiveM liefert doppelte Schrägstriche
        GetConvar: (n, d) => (n in convars ? convars[n] : d),
        GetPlayerIdentifierByType: (src, t) => ((players[src] || {})[t] ? t + ':' + players[src][t] : null),
        GetPlayerName: src => (players[src] || {}).name || null,
        RegisterCommand: (n, fn) => { fx.commands[n] = fn; },
        exports: (n, fn) => { fx.exports[n] = fn; },
        on: (n, fn) => bus.on(n, fn),
        onNet: (n, fn) => bus.on(n, fn),
        emitNet: answer,
        TriggerLatentClientEvent: (n, src, bps, id, res) => setTimeout(() => answer(n, src, id, res), (res.gz || '').length / bps * 1000),
        console: fakeConsole, require, process, setImmediate, setTimeout, setInterval, clearTimeout, clearInterval, Buffer, URL, SharedArrayBuffer, Int32Array, Atomics,
        source: 0,
    };
    const names = Object.keys(g).filter(n => n !== 'source');
    const holder = {};
    Object.defineProperty(globalThis, 'source', { get: () => holder.source, configurable: true });
    vm.runInThisContext(`(function (${names.join(',')}) {${fs.readFileSync(path.join(root, 'server/host.js'), 'utf8')}\n})`, { filename: 'host.js' })(...names.map(n => g[n]));

    let seq = 0;
    /** Anfrage eines Spielers, wie client.lua sie schickt. */
    fx.request = (src, req) => new Promise(done => {
        const id = ++seq;
        waiting.set(src + ':' + id, done);
        holder.source = parseInt(src, 10);
        bus.emit('document_system:req', id, JSON.parse(JSON.stringify(req)));
        holder.source = null;
    });
    fx.api = (method, action, query, body) => new Promise(done => fx.exports.api(method, action, query, body, (status, text) => {
        let data = null;
        try { data = JSON.parse(text); } catch (e) { /* leer */ }
        done({ status, data, text });
    }));
    fx.command = async (line, src = 0) => { const n = fx.log.length; await fx.commands.documents(src, line.split(' ')); return fx.log.slice(n).join('\n'); };
    fx.drop = src => { holder.source = parseInt(src, 10); bus.emit('playerDropped'); holder.source = null; };
    fx.stop = () => bus.emit('onResourceStop', 'document_system');
    fx.ready = async (ms = 40000) => {
        const until = Date.now() + ms;
        while (!fx.exports.ready()) {
            if (Date.now() > until) { throw new Error('nicht bereit:\n' + fx.log.join('\n')); }
            await new Promise(r => setTimeout(r, 50));
        }
    };
    return fx;
};
