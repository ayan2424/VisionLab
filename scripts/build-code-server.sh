#!/usr/bin/env bash
# Build the Linux x64 vision.dev source fork. Never mutate an installed editor.
set -euo pipefail
started=$SECONDS
root=$(cd "$(dirname "$0")/.." && pwd)
dest=$(realpath -m "${1:?Usage: scripts/build-code-server.sh NEW_RELEASE_DIRECTORY}")
test ! -e "$dest" || { echo "Choose an unused release directory." >&2; exit 1; }
test "$(node -p 'process.versions.node')" = 24.22.3
test "$(pnpm -v)" = 12.26.0
test "$(uname -sm)" = 'Linux x86_64'
work=$(mktemp -d "${TMPDIR:-/tmp}/vision-build.XXXXXXXX")
echo "Build files and dependency cache: $work"
cd "$work"
stage() {
    printf '[%s] +%ss  %s\n' "$(date -u +%FT%TZ)" "$((SECONDS - started))" "$1" | tee -a "$work/build.log"
}
stage "Fetch and verify upstream sources"
server=65ea9ef6762a592e3cf1bf0d5ca810d8d86b86f4
editor=b0a88f1ae0e77a6c2f8c67a67ff4f514ab307a97
git clone --depth 1 --branch v4.151.0 https://github.com/coder/code-server.git upstream
test "$(git -C upstream rev-parse HEAD)" = "$server"
test "$(git -C upstream rev-parse HEAD:lib/vscode)" = "$editor"
git -C upstream/lib/vscode init -q
git -C upstream/lib/vscode fetch --depth 1 https://github.com/microsoft/vscode.git "$editor"
git -C upstream/lib/vscode checkout --detach FETCH_HEAD
test "$(git -C upstream/lib/vscode rev-parse HEAD)" = "$editor"

# Complete maintained source files take precedence over unchanged upstream
# files. Do not run upstream's postinstall, quilt series or product reset.
mkdir source
cp -R "$root/ide/source/." source/
git -C upstream archive HEAD | tar --skip-old-files -xf - -C source
git -C upstream/lib/vscode archive HEAD | tar --skip-old-files -xf - -C source/lib/vscode
export BUILD_SOURCEVERSION
BUILD_SOURCEVERSION=$(cd "$root/ide/source" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha1sum | cut -d' ' -f1)
export SOURCE_DATE_EPOCH
SOURCE_DATE_EPOCH=$(git -C upstream/lib/vscode log -1 --format=%ct)
stage "Fetch Node.js binary and headers"
mkdir node-runtime production
curl -fsSL --retry 3 https://nodejs.org/dist/v24.22.3/node-v24.22.3-linux-x64.tar.xz -o node.tar.xz
echo '4f2b175a6d53a5c617a80dba2676238a0688cef28c6da4eba35c7d844e66fcfb  node.tar.xz' | sha256sum -c -
tar -C node-runtime --strip-components=1 -xJf node.tar.xz
export PATH="$work/node-runtime/bin:$PATH"
stage "Install locked production dependencies"
cp source/{package.json,pnpm-lock.yaml,pnpm-workspace.yaml} production/
install=(install --ignore-scripts --frozen-lockfile --store-dir="$work/store")
(cd production && pnpm "${install[@]}" --prod)
cd source/lib/vscode
(cd remote && pnpm --filter . "${install[@]}" --prod)
# Build against the release Node ABI. The editor and server compile independently.
(
    stage "Compile native Node modules"
    bash "$root/ide/build-native.sh" "$work/node-runtime" > "$work/native.log" 2>&1 || { tail -40 "$work/native.log" >&2; exit 1; }
    stage "Native Node modules compiled"
) &
native_pid=$!
stage "Compile vision.dev server"
(cd ../.. && pnpm "${install[@]}" && node_modules/.bin/tsc --sourceMap false)
stage "Install locked workbench and extension dependencies"
pnpm --filter . --filter ./extensions --filter './extensions/**' \
    --filter '!./extensions/copilot' --filter '!./extensions/copilot/**' \
    --filter '!./extensions/mermaid-markdown-features' --filter '!./extensions/pdf-preview' \
    --filter '!./extensions/github*' --filter '!./extensions/microsoft-authentication' \
    --filter '!./extensions/tunnel-forwarding' --filter '!./extensions/vscode-*' "${install[@]}"
(cd build && pnpm --filter . "${install[@]}")
cp node_modules/@vscode/codicons/dist/codicon.ttf src/vs/base/browser/ui/codicons/codicon/
stage "Check workbench and server types"
GOMAXPROCS=3 GOMEMLIMIT=3200MiB node_modules/.bin/tsc -p src/tsconfig.vision.json --noEmit
stage "Build bundled extensions from source"
node "$root/ide/build-extensions.mjs"
stage "Verify external JavaScript debugging tools"
(cd "$work" && bash "$root/ide/external-tools.sh" "$work/source/lib/vscode/.build/extensions")
stage "Bundle server-web workbench"
mkdir -p out-build
date -u -d "@$SOURCE_DATE_EPOCH" +%FT%T.000Z >out-build/date
GOMAXPROCS=4 node --max-old-space-size=5400 build/next/index.ts bundle --target server-web --minify --nls --out out-vision
wait "$native_pid"
stage "Assemble and check release"
bash "$root/ide/assemble.sh" "$work/source" "$work" "$dest" "$BUILD_SOURCEVERSION"
stage "Built vision.dev $BUILD_SOURCEVERSION"
echo "Release directory: $dest"
