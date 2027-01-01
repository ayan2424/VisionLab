#!/usr/bin/env bash
# Build the Linux x64 vision.dev source fork. Never mutate an installed editor.
set -euo pipefail
root=$(cd "$(dirname "$0")/.." && pwd)
dest=$(realpath -m "${1:?Usage: scripts/build-code-server.sh NEW_RELEASE_DIRECTORY}")
test ! -e "$dest" || { echo "Choose an unused release directory." >&2; exit 1; }
test "$(node -p 'process.versions.node')" = 24.22.3
test "$(pnpm -v)" = 12.26.0
test "$(uname -sm)" = 'Linux x86_64'
work=$(mktemp -d "${TMPDIR:-/tmp}/vision-build.XXXXXXXX")
echo "Build files and dependency cache: $work"
cd "$work"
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
mkdir base
curl -fsSL --retry 3 https://github.com/coder/code-server/releases/download/v4.151.0/code-server-4.151.0-linux-amd64.tar.gz -o dependencies.tgz
echo '91df6a8166151ff511b353a9e6b55eb07ac510c72f22d1ec2b6283e97a3bdd1a  dependencies.tgz' | sha256sum -c -
tar -C base --strip-components=1 -xzf dependencies.tgz
cd source
pnpm install --ignore-scripts --frozen-lockfile --store-dir="$work/store"
node_modules/.bin/tsc --sourceMap false
cd lib/vscode
pnpm --filter . install --ignore-scripts --frozen-lockfile --store-dir="$work/store"
(cd build && pnpm --filter . install --ignore-scripts --frozen-lockfile --store-dir="$work/store")
cp node_modules/@vscode/codicons/dist/codicon.ttf src/vs/base/browser/ui/codicons/codicon/
GOMAXPROCS=3 GOMEMLIMIT=3200MiB node_modules/.bin/tsc -p src/tsconfig.vision.json --noEmit
mkdir -p .build/extensions out-build
date -u -d "@$SOURCE_DATE_EPOCH" +%FT%T.000Z >out-build/date
GOMAXPROCS=4 node --max-old-space-size=5400 build/next/index.ts bundle --target server-web --minify --nls --out out-vision
bash "$root/ide/assemble.sh" "$work/source" "$work/base" "$dest" "$BUILD_SOURCEVERSION"
echo "Built vision.dev $BUILD_SOURCEVERSION in $dest"
