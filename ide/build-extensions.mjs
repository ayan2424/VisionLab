// Run in the pinned editor checkout. Build native, browser and renderer entries
// before the workbench scans .build/extensions for browser contributions.
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { cpSync, existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';

const requireBuild = createRequire(resolve('build/package.json'));
const vsce = requireBuild('@vscode/vsce');
const output = resolve('.build/extensions');
const excluded = new Set([
    'copilot', 'github', 'github-authentication', 'microsoft-authentication',
    'tunnel-forwarding', 'prompt-basics', 'mermaid-markdown-features', 'pdf-preview',
    'vscode-api-tests', 'vscode-colorize-perf-tests', 'vscode-colorize-tests', 'vscode-test-resolver'
]);
const read = file => JSON.parse(readFileSync(file, 'utf8'));
const manifest = {};
mkdirSync(output, { recursive: true });
for (const name of readdirSync('extensions').sort()) {
    const cwd = resolve('extensions', name);
    const target = join(output, name);
    if (excluded.has(name) || !existsSync(join(cwd, 'package.json'))) continue;

    const scripts = readdirSync(cwd).filter(f => /^esbuild(?:\.\w+)?\.mts$/.test(f)).sort();
    for (const script of scripts) {
        console.log(`[extension] ${name}/${script}`);
        execFileSync(process.execPath, [script], { cwd, stdio: 'inherit' });
    }
    const pkg = read(join(cwd, 'package.json'));
    const files = await vsce.listFiles({ cwd, packageManager: vsce.PackageManager.None });
    for (const file of files) {
        if (file.endsWith('.map') || file.startsWith('node_modules/') || file === 'package.json') continue;
        cpSync(join(cwd, file), join(target, file));
    }
    if (scripts.length) {
        delete pkg.scripts;
        delete pkg.devDependencies;
        delete pkg.dependencies;
        if (pkg.main) pkg.main = pkg.main.replace('/out/', '/dist/');
    }
    for (const entry of [pkg.main, pkg.browser].filter(Boolean)) {
        const file = join(target, entry);
        if (!existsSync(file) && !existsSync(file + '.js')) throw new Error(`Missing ${name} entry ${entry}`);
    }
    mkdirSync(target, { recursive: true });
    writeFileSync(join(target, 'package.json'), JSON.stringify(pkg));
    manifest[name] = scripts;
}
// The Git extension resolves @vscode/fs-copyfile from the editor runtime.
// TypeScript is a shared dependency of the bundled language servers.
cpSync('extensions/node_modules/typescript', join(output, 'node_modules/typescript'), { recursive: true, dereference: true });
writeFileSync('.build/vision-extensions.json', JSON.stringify(manifest, null, 2));
console.log('Built', Object.keys(manifest).length, 'local extensions and themes');
