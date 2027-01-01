#!/usr/bin/env bash
set -euo pipefail
# Create an immutable release from the two freshly compiled source trees.
# The matching Linux distribution supplies the Node ABI, third-party dependencies
# and language extensions. Neither of its editor/server output trees is used.
source_root=$(realpath "$1")
deps=$(realpath "$2")
target=$(realpath -m "$3")
revision=$4
test ! -e "$target"
mkdir -p "$target/lib/vscode/extensions"
v="$target/lib/vscode"
cd "$source_root"
cp LICENSE ThirdPartyNotices.txt "$target/"
cp -R src/browser "$target/browser"
mkdir -p "$target/src"
mv "$target/browser" "$target/src/"
cp -R out bin "$target/"
cp -R "$deps/node_modules" "$target/"
cp "$deps/lib/node" "$target/lib/"
jq --arg revision "$revision" '.commit=$revision | .version="4.151.0" | .name="vision-dev" | .description="vision.dev cloud IDE" | .bin={"vision-dev":"bin/vision-dev"} | del(.scripts,.devDependencies)' package.json > "$target/package.json"
cd lib/vscode
cp LICENSE.txt ThirdPartyNotices.txt "$v/"
cp -R bin "$v/"
mkdir -p "$v/resources"
cp -R resources/server "$v/resources/"
cp -R "$deps/lib/vscode/node_modules" "$v/"
for directory in "$deps/lib/vscode/extensions/"*; do
    case "$(basename "$directory")" in
        copilot|github|github-authentication|microsoft-authentication|tunnel-forwarding|prompt-basics|mermaid-markdown-features|pdf-preview|ms-vscode.js-debug-companion) continue ;;
    esac
    cp -R "$directory" "$v/extensions/"
done
cp -R extensions/vision-theme "$v/extensions/"
jq '.name="vision-dev" | del(.scripts,.devDependencies)' "$deps/lib/vscode/package.json" > "$v/package.json"
jq --arg revision "$revision" --arg date "$(cat out-vision/date)" --arg version "$(jq -r .version package.json)" '.commit=$revision | .date=$date | .version=$version' product.json > "$v/product.json"
mkdir "$v/out"
tar -C out-vision --exclude='*.map' -cf - . | tar -C "$v/out" -xf -
test -s "$v/out/vs/code/browser/workbench/workbench.js"
test -s "$v/out/server-main.js"
test -s "$target/out/node/entry.js"
chmod -R a+rX "$target"
