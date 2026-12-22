#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
case "${1:-}" in
  ''|--install) ;;
  *) echo 'usage: bash build/build-rust.sh [--install]' >&2; exit 2 ;;
esac
target=x86_64-unknown-linux-musl
out=${CARGO_TARGET_DIR:-"$PWD/rust/target"}
if [[ -z ${RUSTFLAGS:-} ]]; then
  export RUSTFLAGS="--remap-path-prefix=${CARGO_HOME:-$HOME/.cargo}=rust-deps --remap-path-prefix=$out=rust-build/target --remap-path-prefix=$PWD/rust=php_etcd_client"
fi
rustc -Vv
cargo build --locked --release --target "$target" --target-dir "$out" \
  --manifest-path rust/Cargo.toml --bin php_etcd_client
candidate="$out/$target/release/php_etcd_client"
test -x "$candidate"
headers=$(LC_ALL=C readelf -hlWd "$candidate")
grep -q 'Advanced Micro Devices X86-64' <<< "$headers"
if grep -Eq 'INTERP|NEEDED' <<< "$headers"; then
  echo 'Expected a static Linux x86-64 executable' >&2
  exit 1
fi
sha256sum rust/Cargo.lock "$candidate"
if [[ ${1:-} == --install ]]; then
  install -m 755 "$candidate" bin/php_etcd_client
  (cd bin && sha256sum php_etcd_client > php_etcd_client.sha256 && sha256sum -c php_etcd_client.sha256)
fi
