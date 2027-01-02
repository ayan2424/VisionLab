#!/usr/bin/env bash
set -euo pipefail
node_root=$1
export PATH="$node_root/bin:$PATH"
for mod in ../../../production/node_modules/argon2 remote/node_modules/{node-pty,@vscode/sqlite3,@vscode/spdlog,@parcel/watcher,@vscode/native-watchdog,kerberos,@vscode/deviceid}; do
    echo "Compiling $mod"
    (cd "$mod" && node "$node_root/lib/node_modules/npm/node_modules/node-gyp/bin/node-gyp.js" rebuild --jobs=3 --nodedir="$node_root")
done
