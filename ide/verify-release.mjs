// Verify both the compiled inputs and the assembled tree before publishing it.
import { strict as assert } from 'node:assert';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync, realpathSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join, resolve, sep } from 'node:path';

const [release, work] = process.argv.slice(2).map(p => realpathSync(p));
const editor = join(release, 'lib/vscode');
const source = join(work, 'source');
const vscode = join(source, 'lib/vscode');
const digest = file => createHash('sha256').update(readFileSync(file)).digest('hex');
const manifest = dir => JSON.parse(readFileSync(join(dir, 'package.json')));
const revision = repo => execFileSync('git', ['-C', repo, 'rev-parse', 'HEAD'], {encoding:'utf8'}).trim();
const files = {};
function compare(original, shipped) {
    const name = shipped.slice(release.length + 1);
    const hash = digest(shipped);
    assert.equal(hash, digest(original), 'Build output mismatch in ' + name);
    files[name] = hash;
}
for (const [input, output] of [[join(source, 'out'), join(release, 'out')], [join(vscode, 'out-vision'), join(editor, 'out')], [join(vscode, '.build/extensions'), join(editor, 'extensions')]]) {
    for (const entry of readdirSync(output, {recursive:true, withFileTypes:true})) {
        if (!entry.isFile()) continue;
        const shipped = join(entry.parentPath, entry.name);
        compare(join(input, shipped.slice(output.length + 1)), shipped);
    }
}
for (const name of ['out/node/entry.js', 'lib/vscode/out/server-main.js', 'lib/vscode/out/vs/code/browser/workbench/workbench.js', 'lib/vscode/extensions/vision-theme/ember.json']) {
    assert.ok(files[name], 'Missing ' + name);
}
for (const e of readdirSync(release, {recursive:true, withFileTypes:true})) {
    if (!e.isSymbolicLink()) continue;
    const file = join(e.parentPath, e.name);
    assert.ok(realpathSync(file).startsWith(release + sep), 'Link outside release ' + file);
}
for (const id of ['@microsoft/copilot-sdk', '@vscode/copilot-api']) {
    assert.ok(!existsSync(join(editor, 'node_modules', id)), 'Unexpected provider dependency');
}
assert.ok(!existsSync(join(editor,'out/vs/platform/agentHost/node/agentHostMain.js')));
for (const dir of [release, editor]) {
    for (const id of Object.keys(manifest(dir).dependencies)) {
        assert.ok(existsSync(join(dir, 'node_modules', id, 'package.json')), 'Missing dependency ' + id);
    }
}
const local = JSON.parse(readFileSync(join(release, 'vision-extensions.json')));
const extensions = join(editor, 'extensions');
const external = ['ms-vscode.js-debug', 'ms-vscode.vscode-js-profile-table'];
for (const id of [...Object.keys(local), ...external]) {
    const dir = join(extensions, id);
    const pkg = manifest(dir);
    for (const entry of [pkg.main, pkg.browser].filter(Boolean)) {
        const file = resolve(dir, entry);
        assert.ok(existsSync(file) || existsSync(file + '.js'), 'Missing ' + id + ' entry ' + entry);
    }
}
const addons = ['node-pty','@vscode/sqlite3','@vscode/spdlog','@parcel/watcher','@vscode/native-watchdog','kerberos'];
const load = createRequire(join(editor, 'package.json'));
for (const id of addons) load(id);
const argon = createRequire(join(release, 'package.json'))('argon2');
const sample = 'vision.dev build check';
assert.ok(await argon.verify(await argon.hash(sample), sample));
const lockfiles = Object.fromEntries(['', 'lib/vscode/', 'lib/vscode/remote/', 'lib/vscode/build/'].map(dir => [dir + 'pnpm-lock.yaml', digest(join(source, dir, 'pnpm-lock.yaml'))]));
const report = {
    source: {server: revision(join(work, 'upstream')), editor: revision(join(work, 'upstream/lib/vscode')), vision: manifest(release).commit},
    node: process.version, distribution: digest(join(work, 'node.tar.xz')), lockfiles,
    localExtensions: Object.keys(local).length, external, testedModules: ['argon2', ...addons],
    checkedFiles: Object.keys(files).length, files,
};
writeFileSync(join(release, 'vision-build.json'), JSON.stringify(report, null, 2));
console.log('Verified', report.checkedFiles, 'files against build output and loaded', report.testedModules.length, 'native modules.');
