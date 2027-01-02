#!/usr/bin/env bash
# Provision an immutable, versioned IDE store from pinned upstream releases.
# Only this builder gets write access. No student files enter its evaluation.
set -euo pipefail
volume=${1:?Pass a new Docker volume name}
[[ "$volume" =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]*$ ]] || exit 2
if docker volume inspect "$volume" >/dev/null 2>&1; then
    echo 'Use a new volume. Existing profiles may be in active use.' >&2
    exit 2
fi
catalog=$(cd "$(dirname "$0")/../ide/nix" && pwd)
work=$(mktemp -d)
echo "Nix build cache: $work"
cd "$work"
curl -fsSL --retry 3 https://releases.nixos.org/nix/nix-2.28.5/nix-2.28.5-x86_64-linux.tar.xz -o nix.txz
curl -fsSL --retry 3 https://releases.nixos.org/nixos/25.11/nixos-25.11.12484.b6018f87da91/nixexprs.tar.xz -o pkgs.txz
sha256sum -c - <<'SUMS'
2b7e9fda8e17e2143c302a700908e86698c265b5862fc7e6b805942aceef6668  nix.txz
1531c127b74b87600c5a623dd40f5061e9aeeb71cbdef8aa69b3a0a6b6a44a54  pkgs.txz
SUMS
mkdir nixpkgs bootstrap
tar -C nixpkgs --strip-components=1 -xf pkgs.txz
tar -C bootstrap --strip-components=1 -xf nix.txz
chmod -R a+rX bootstrap nixpkgs
docker volume create "$volume" >/dev/null
# The disposable builder container provides isolation for the single-user Nix
# build. Its inputs are the catalog and the verified archives, all read-only.
docker run --rm -i -v "$volume:/nix" -v "$catalog:/catalog:ro" \
    -v "$work/bootstrap:/bootstrap:ro" -v "$work/nixpkgs:/nixpkgs:ro" \
    -v /etc/ssl/certs/ca-certificates.crt:/etc/ssl/certs/ca-certificates.crt:ro \
    -e NIX_SSL_CERT_FILE=/etc/ssl/certs/ca-certificates.crt -e NIX_PATH=nixpkgs=/nixpkgs \
    -e 'NIX_CONFIG=build-users-group =
sandbox = false
max-jobs = 2
require-sigs = true' alpine sh -es <<'NIX'
cp -a /bootstrap/store /nix/
export PATH=$(echo /nix/store/*-nix-2.28.5)/bin:$PATH
nix-store --load-db < /bootstrap/.reginfo
mkdir -p /nix/vision
for profile in runtime node python php go; do
    nix-build /catalog/default.nix -A "$profile" --out-link "/nix/vision/$profile"
done
NIX
docker run --rm --network none --read-only --user 1000:1000 -v "$volume:/nix:ro" alpine sh -ec '
    for library in libgssapi_krb5.so.2 libkrb5.so.3 libcom_err.so.2; do test -f "/nix/vision/runtime/lib/$library"; done
    /nix/vision/python/bin/python3 -V
    /nix/vision/python/bin/sqlite3 --version
    /nix/vision/node/bin/node --version
    /nix/vision/php/bin/php -v
    /nix/vision/go/bin/go version
    for p in node python php go; do /nix/vision/$p/bin/git --version; done'
echo "VISIONLAB_NIX_VOLUME=$volume"
