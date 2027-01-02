// Private, single-owner preview. Only the isolated editor runs in Docker.
// Run from the Laravel root with a compiled frontend and migrated .env database.
import http from 'node:http';
import { checkEditorAccess } from './editor-access.mjs';
import { spawn } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { parseEnv } from 'node:util';

const root = process.cwd();
const php = process.argv[2] || 'php';
const internal = 18532;
const policyPort = 18533;
const port = 3000;
const env = parseEnv(readFileSync('.env', 'utf8'));
const host = process.env.CODEX_PREVIEW_HOST || new URL(env.APP_URL).host;
const redis = process.argv[3];
const reverb = env.BROADCAST_CONNECTION === 'reverb' && env.REVERB_HOST === '127.0.0.1';
const children = [];
let stopping = false;
function start(args, cwd = root, command = php) {
    const child = spawn(command, args, {cwd, stdio: ['ignore', 'ignore', 'inherit']});
    child.on('error', error => { console.error(error.message); shutdown(1); });
    children.push(child);
    child.on('exit', code => { if (!stopping) shutdown(code || 1); });
}
function shutdown(code) {
    stopping = true;
    for (const child of children) child.kill();
    process.exit(code);
}
process.on('SIGINT', () => shutdown(0));
process.on('SIGTERM', () => shutdown(0));
if (!existsSync('public/build/manifest.json')) throw Error('Build the frontend before starting.');
if (redis) {
    start(['--bind', '127.0.0.1', '--port', env.REDIS_PORT || '16379', '--protected-mode', 'yes',
        '--save', '', '--appendonly', 'no', '--maxmemory', '128mb'], resolve('storage'), redis);
}
if (reverb) start(['artisan', 'reverb:start', '--host=127.0.0.1', '--port=' + env.REVERB_PORT]);
// Container starts can block the single-threaded development server for
// longer than a socket renewal. Keep authorization independently responsive.
for (const listener of [internal, policyPort]) {
    start(['-S', '127.0.0.1:' + listener, resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')], resolve('public'));
}
start(['artisan','queue:work','--sleep=2','--tries=3','--timeout=120']);
start(['artisan','schedule:work']);

function forwarded(req) {
    const name = req.headers.host;
    const local = /^(localhost|127\.0\.0\.1):3000$/.test(name)
        && !req.headers['x-forwarded-host'] && req.headers['x-forwarded-proto'] !== 'https';
    const external = !local;
    const hostname = external ? host : name;
    return {host: hostname, 'x-forwarded-host': hostname, 'x-forwarded-proto': external ? 'https' : 'http',
        'x-forwarded-port': external ? '443' : String(port)};
}

// Verify the session and workspace policy with Laravel on every request. Only
// send the portal cookie to Laravel, never to a student-controlled editor.
function access(req, target) {
    if (!sameOrigin(req)) return 403;
    return checkEditorAccess({
        port: policyPort, target, headers: {...forwarded(req), cookie: req.headers.cookie},
    });
}
function upstream(req, match, realtime = false) {
    const headers = {...req.headers};
    for (const key of Object.keys(headers)) {
        if (/^(x-forwarded-|forwarded$|proxy-)/i.test(key)) delete headers[key];
    }
    Object.assign(headers, forwarded(req));
    if (match || realtime) {
        // Generate the external base path here. Never trust client-supplied
        // forwarded headers when the editor creates its asset and socket URLs.
        if (match) headers['x-forwarded-prefix'] = match[0].slice(0, -1);
        delete headers['x-original-host'];
        delete headers.cookie;
        delete headers.authorization;
        delete headers['x-xsrf-token'];
        delete headers['x-csrf-token'];
    }
    return {host: '127.0.0.1', port: match ? Number(match[1]) : (realtime ? Number(env.REVERB_PORT) : internal),
        path: match ? req.url.slice(match[0].length - 1) : req.url, method: req.method, headers};
}
function sameOrigin(req) {
    if (!req.headers.origin) return true;
    const {host, 'x-forwarded-proto': proto} = forwarded(req);
    return req.headers.origin === proto + '://' + host;
}
const editor = /^\/ide\/(9[0-9]{3})\//;
const server = http.createServer(async (req, res) => {
    const match = req.url.match(editor);
    const status = match ? await access(req, match[1]) : 200;
    if (status !== 200) {
        res.writeHead(status, {'Cache-Control':'no-store'}).end(status === 503
            ? 'Workspace access could not be checked. Retry shortly.'
            : 'Sign in with an account that has access to this workspace.');
        return;
    }
    const upstreamRequest = http.request(upstream(req, match), response => {
        const headers = {...response.headers};
        if (match) {
            delete headers['set-cookie'];
            headers['referrer-policy'] = 'same-origin';
            if (headers.location?.startsWith('/')) headers.location = match[0] + headers.location.slice(1);
        }
        res.writeHead(response.statusCode, headers);
        response.pipe(res);
    });
    upstreamRequest.on('error', () => { if (!res.headersSent) res.writeHead(502); res.end('Portal is starting. Retry shortly.'); });
    req.pipe(upstreamRequest);
});
server.on('upgrade', async (req, socket, head) => {
    socket.on('error', () => socket.destroy());
    const match = req.url.match(editor);
    // Reverb authorizes private subscriptions through Laravel's broadcasting endpoint.
    // Only forward its client handshake, never the server-side event API.
    const realtime = reverb && env.REVERB_APP_KEY && req.url.split('?')[0] === '/app/' + env.REVERB_APP_KEY;
    const status = !req.headers.origin || !sameOrigin(req) ? 403
        : realtime ? 200 : match ? await access(req, match[1]) : 403;
    if (status !== 200) {
        const reason = status === 503 ? '503 Service Unavailable' : '403 Forbidden';
        socket.end('HTTP/1.1 ' + reason + '\r\nConnection: close\r\n\r\n');
        return;
    }
    const proxy = http.request(upstream(req, match, realtime));
    proxy.on('upgrade', (res, peer, incoming) => {
        const pairs = Object.entries(res.headers).filter(([name]) => name !== 'set-cookie');
        socket.write('HTTP/1.1 101 Switching Protocols\r\n' + pairs.map(([k,v]) => k+': '+v).join('\r\n') + '\r\n\r\n');
        if (head.length) peer.write(head);
        if (incoming.length) socket.write(incoming);
        socket.pipe(peer).pipe(socket);
        const timer = match && setInterval(async () => {
            if (await access(req, match[1]) !== 200) socket.destroy();
        }, 20000);
        socket.on('close', () => {clearInterval(timer); peer.destroy();});
        peer.on('close', () => socket.destroy());
        peer.on('error', () => socket.destroy());
    });
    proxy.on('response', r => {r.resume(); socket.destroy();});
    proxy.on('error', () => socket.destroy());
    proxy.end();
});
server.listen(port, '0.0.0.0');
