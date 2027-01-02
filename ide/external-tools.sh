#!/usr/bin/env bash
# These two independent debugger tools ship as upstream VSIX releases.
set -euo pipefail
dest=$1
download() {
    local repo=$1 id=$2 version=$3 digest=$4
    local file="$id.$version.vsix"
    curl -fsSL --retry 3 "https://github.com/microsoft/$repo/releases/download/v$version/$file" -o "$file"
    echo "$digest  $file" | sha256sum -c -
    unzip -q "$file" 'extension/*' -d "$id"
    jq -e --arg version "$version" --arg id "$id" '.version == $version and .publisher + "." + .name == $id' "$id/extension/package.json" >/dev/null
    mv "$id/extension" "$dest/$id"
}
download vscode-js-debug ms-vscode.js-debug 1.151.0 d2192e1dc0475330b306f637e286189981f54ab498655e746a4d81aa3758a4a1
download vscode-js-profile-visualizer ms-vscode.vscode-js-profile-table 1.0.11 a962a1e6a3baf74c9354b7f47fa96e6d6f0423a63bff55d7f976b6134a748ae9
