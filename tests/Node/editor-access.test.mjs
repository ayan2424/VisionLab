import { test } from 'node:test';
import assert from 'node:assert/strict';
import { once } from 'node:events';
import http from 'node:http';
import { checkEditorAccess } from '../../scripts/editor-access.mjs';

async function listener(t, respond) {
    const server = http.createServer(respond);
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    t.after(() => { server.close(); server.closeAllConnections(); });
    return server.address().port;
}
const headers = {cookie:'session=sample'};

test('only a current JSON policy decision authorizes the workspace', async t => {
    let calls = 0;
    const port = await listener(t, (req, res) => {
        calls++;
        assert.equal(req.url, '/editor-access/9001');
        assert.equal(req.headers.cookie, headers.cookie);
        assert.equal(req.headers.accept, 'application/json');
        res.writeHead(calls === 1 ? 200 : 403, {'Content-Type':'application/json; charset=UTF-8'});
        res.end(JSON.stringify({workspace:42,slug:'example'}));
    });
    const request = {port, target:'9001', headers};
    assert.equal(await checkEditorAccess({...request, headers:{}}), 403);
    assert.equal(await checkEditorAccess({...request, target:'8999'}), 403);
    assert.equal(calls, 0);
    assert.equal(await checkEditorAccess(request), 200);
    assert.equal(await checkEditorAccess(request), 403);
});

test('rejects invalid sessions and distinguishes service outages from denials', async t => {
    for (const [httpStatus, expected] of [[401,403],[403,403],[404,403],[429,503],[500,503],[302,503],[200,503]]) {
        const port = await listener(t, (_,res) => res.writeHead(httpStatus).end('<html>login</html>'));
        assert.equal(await checkEditorAccess({port, target:9001, headers}), expected);
    }
    for (const body of ['{', '{}', 'null', '{"workspace":1}', 'x'.repeat(70000)]) {
        const port = await listener(t, (_,res) => res.writeHead(200, {'Content-Type':'application/json'}).end(body));
        assert.equal(await checkEditorAccess({port, target:9001, headers}), 503);
    }
});

test('slow or interrupted access checks never open the editor', async t => {
    for (const respond of [() => {}, req => req.socket.destroy()]) {
        const port = await listener(t, respond);
        assert.equal(await checkEditorAccess({port, target:9001, headers, timeout:100}), 503);
    }
});
