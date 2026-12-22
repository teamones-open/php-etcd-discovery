#!/usr/bin/env bash
# Run only disposable, loopback-only fixtures. No published ports or host data.
set -euo pipefail
cd "$(dirname "$0")/.."
image=${1:?Usage: bash build/check-etcd-sidecar.sh LOCAL_IMAGE [ABSOLUTE_BINARY]}
etcd=${ETCD_IMAGE:-quay.io/coreos/etcd:v3.5.17}
export MSYS_NO_PATHCONV=1
tag="etcd-check-$$-$RANDOM-$RANDOM"
label="teamones.fixture=$tag"
cleanup() {
  local ids
  ids=$(docker ps -aq --filter "label=$label") || return 1
  if [[ -n "$ids" ]]; then docker rm -fv $ids >/dev/null; fi
  [[ -z "$(docker ps -aq --filter "label=$label")" ]] || return 1
  echo 'fixture containers=0'
}
trap cleanup EXIT
net=none
for port in 2379 2381; do
  addr="http://127.0.0.1:$port"
  peer="http://127.0.0.1:$((port+1))"
  id=$(docker run -d --pull=never --network "$net" --label "$label" --read-only \
    --tmpfs /data:rw,size=96m --entrypoint /usr/local/bin/etcd "$etcd" \
    --name=node --data-dir=/data/node --listen-client-urls="$addr" --advertise-client-urls="$addr" \
    --listen-peer-urls="$peer" --initial-advertise-peer-urls="$peer" --initial-cluster="node=$peer" \
    --initial-cluster-token="$tag-$port" --log-level=warn)
  docker exec "$id" /usr/local/bin/etcdctl --endpoints="$addr" --command-timeout=5s endpoint health
  if [[ $net == none ]]; then net="container:$id"; fi
done
dest=/app/vendor/teamones/etcd-discovery/bin/php_etcd_client
mount=()
if [[ -n ${SIDECAR_VENDOR:-} ]]; then
  mount+=(--mount "type=bind,source=$SIDECAR_VENDOR,target=/app/vendor,readonly")
fi
if [[ -n ${2:-} ]]; then
  mount+=(--mount "type=bind,source=$2,target=$dest,readonly")
fi
docker run --pull=never -i --rm --label "$label" --read-only --network "$net" \
  --tmpfs /tmp:rw,mode=1777,size=32m "${mount[@]}" -e SIDECAR_FIXTURE=isolated \
  --entrypoint "${SIDECAR_PHP:-/app/bin/php}" "$image" < tests/integration/etcd_sidecar.php
