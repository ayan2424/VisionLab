import http from 'node:http';

// Check every request and every socket renewal with Laravel. A timeout or
// failing policy service must never grant access or masquerade as a sign-out.
export function checkEditorAccess({port, target, headers, timeout = 15000}) {
    if (!headers.cookie || !/^9\d{3}$/.test(String(target))) return Promise.resolve(403);
    return new Promise(resolve => {
        const req = http.get({
            host: '127.0.0.1', port, path: '/editor-access/' + target,
            headers: {...headers, accept: 'application/json'},
        }, res => {
            res.on('error', () => resolve(503));
            if (res.statusCode === 200 && /^application\/json\b/i.test(res.headers['content-type'] ?? '')) {
                let body = '';
                res.setEncoding('utf8');
                res.on('data', chunk => {
                    body += chunk;
                    if (body.length > 65536) {
                        resolve(503);
                        res.destroy();
                    }
                });
                res.on('end', () => {
                    try {
                        const { workspace, slug } = JSON.parse(body);
                        resolve(Number.isSafeInteger(workspace) && workspace > 0 && typeof slug === 'string' && slug.length ? 200 : 503);
                    } catch {
                        resolve(503);
                    }
                });
            } else {
                res.resume();
                resolve([401, 403, 404].includes(res.statusCode) ? 403 : 503);
            }
        });
        req.setTimeout(timeout, () => req.destroy());
        req.on('error', () => resolve(503));
    });
}
