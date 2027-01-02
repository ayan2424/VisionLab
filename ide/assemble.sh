#!/usr/bin/env bash
# Assemble only artifacts produced in this build and the pinned tool inputs.
set -euo pipefail
tooling=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
source_root=$(realpath "$1")
work=$(realpath "$2")
release=$(realpath -m "$3")
revision=$4
test ! -e "$release"
mkdir -p "$(dirname "$release")"
target=$(mktemp -d "${release}.staging.XXXXXXXX")
v="$target/lib/vscode"
mkdir -p "$v/resources" "$v/out" "$target/src"
cd "$source_root"
cp LICENSE ThirdPartyNotices.txt "$target/"
cp -R src/browser "$target/src/"
cp -R out bin "$target/"
cp "$work/node-runtime/bin/node" "$target/lib/"
cp "$work/node-runtime/LICENSE" "$target/lib/LICENSE.node"
# node-gyp products are built on this machine. Do not package alternate
# platform prebuilds, object files, package manager state or intermediate C++.
runtime_files() {
    tar -C "$1" --exclude='*/prebuilds' --exclude='*/obj.target' --exclude='*/.bin' \
        --exclude='*/.pnpm-workspace-state-v1.json' --exclude='*/.modules.yaml' \
        --exclude='node_modules/.pnpm/node_modules/vscode-web' \
        --exclude='*/.pnpm/lock.yaml' --exclude='*.map' --exclude='*.o' --exclude='*.a' \
        --exclude='*/@vscode/ripgrep-universal/bin/win32-*' \
        --exclude='*/@vscode/ripgrep-universal/bin/darwin-*' \
        --exclude='*/@vscode/ripgrep-universal/bin/linux-arm*' \
        --exclude='*/@vscode/ripgrep-universal/bin/linux-ppc*' \
        --exclude='*/@vscode/ripgrep-universal/bin/linux-s390*' \
        --exclude='*/@vscode/ripgrep-universal/bin/linux-ia32' \
        --exclude='*/@microsoft/copilot-sdk*' --exclude='*/@vscode/copilot-api' \
        --exclude='*/.pnpm/@microsoft+copilot-sdk*' --exclude='*/.pnpm/@vscode+copilot-api@*' \
        -cf - node_modules | tar -C "$2" -xf -
}
runtime_files "$work/production" "$target"
jq --arg revision "$revision" '.commit=$revision | .version="4.151.0" | .name="vision-dev" | .description="vision.dev cloud IDE" | .bin={"vision-dev":"bin/vision-dev"} | del(.scripts,.devDependencies)' package.json > "$target/package.json"
cd lib/vscode
cp LICENSE.txt ThirdPartyNotices.txt "$v/"
cp -R bin "$v/"
cp -R resources/server "$v/resources/"
runtime_files remote "$v"
cp -R .build/extensions "$v/"
cp .build/vision-extensions.json "$target/"
jq --arg version "$(jq -r .version package.json)" '.version=$version | .name="vision-dev" | .type="module" | del(.nativeBuild,.copilotRuntimeVersion,.dependencies["@microsoft/copilot-sdk"],.dependencies["@vscode/copilot-api"])' remote/package.json > "$v/package.json"
jq --arg revision "$revision" --arg date "$(cat out-vision/date)" --arg version "$(jq -r .version package.json)" '.commit=$revision | .date=$date | .version=$version' product.json > "$v/product.json"
# This product uses the authenticated portal AI service. The upstream provider
# host and its sidecars are not entry points of the vision.dev server.
tar -C out-vision --exclude='*.map' --exclude='./vs/platform/agentHost' -cf - . | tar -C "$v/out" -xf -
chmod -R a+rX "$target"
"$target/lib/node" "$tooling/verify-release.mjs" "$target" "$work"
chmod 644 "$target/vision-build.json"
mv -T "$target" "$release"
