#!/usr/bin/env bash
# Exercise the release against the exact read-only runtime and Nix store.
set -euo pipefail
release=$(realpath "${1:?Pass the assembled release directory}")
store=${2:?Pass the Nix volume name}
image=${3:-node:24.22.3-trixie-slim}
[[ "$store" =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]*$ ]]
docker volume inspect "$store" >/dev/null
docker run --rm -i --network none --user 1000:1000 --read-only --cap-drop ALL \
    --security-opt no-new-privileges --tmpfs /tmp:rw,noexec,size=128m \
    -e HOME=/tmp -e LD_LIBRARY_PATH=/nix/vision/runtime/lib \
    -v "$store:/nix:ro" -v "$release:/opt/code-server:ro" -w /opt/code-server/lib/vscode \
    --entrypoint /opt/code-server/lib/node "$image" --input-type=commonjs - <<'JS'
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { source, testedModules } = require('../../vision-build.json');
const version = execFileSync('../../bin/vision-dev', ['--version'], {encoding:'utf8'});
assert.ok(version.includes(source.vision));
for (const id of testedModules) {
    require(id);
    console.log(id, 'loaded');
}
const db = new (require('@vscode/sqlite3').Database)(':memory:');
db.get('SELECT 6 * 7 AS answer', (err, row) => {
    assert.ifError(err);
    assert.equal(row.answer, 42);
    db.close();
    console.log('SQLite query passed');
});
const term = require('node-pty').spawn('/bin/sh', ['-c', 'printf "vision-terminal-ok"'], {cwd:'/tmp'});
const limit = setTimeout(() => { term.kill(); throw Error('Terminal timed out'); }, 10000);
let output = '';
term.onData(chunk => output += chunk);
term.onExit(({exitCode}) => {
    clearTimeout(limit);
    assert.equal(exitCode, 0);
    assert.match(output, /vision-terminal-ok/);
    console.log('Terminal passed', source.vision);
});
JS
