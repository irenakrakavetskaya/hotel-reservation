#!/usr/bin/env bash
set -euo pipefail

[[ $# == 3 && -f "$1" ]] || {
  echo "Usage: bash verify-proxy.sh RECORD BACKEND_IMAGE PROXY_IMAGE" >&2
  exit 1
}
record="$1"
backend="$2"
proxy="$3"
script_dir="$(cd "$(dirname "$0")" && pwd)"
python3 "$script_dir/recovery-metadata.py" json "$record"
repository="irenakrakavetskaya/hotel-reservation"
prefix="ghcr.io/$repository"
digest='[a-f0-9]{64}'
[[ "$backend" =~ ^$prefix/backend@sha256:$digest$ ]] \
  || { echo "Invalid backend digest reference." >&2; exit 1; }
[[ "$proxy" =~ ^$prefix/staging-proxy@sha256:$digest$ ]] \
  || { echo "Invalid staging proxy digest reference." >&2; exit 1; }
jq -se --arg backend "$backend" --arg proxy "$proxy" '
  length == 1 and (.[0] |
    type == "object" and
    (keys | sort) == (["format","source_commit","context_commit","backend_image","proxy_image","nginx_image","platform","build_args","sha256"] | sort) and
    .format == 1 and
    (.source_commit | type == "string" and test("^[a-f0-9]{40}$")) and
    .context_commit == .source_commit and
    .backend_image == $backend and .proxy_image == $proxy and
    .nginx_image == "nginx:1.27-alpine@sha256:65645c7bb6a0661892a8b03b89d0743208a18dd2f3f17a54ef4b76fb8e2f2a10" and
    .platform == "linux/amd64" and
    .build_args == {BACKEND_IMAGE:$backend, NGINX_IMAGE:.nginx_image} and
    (.sha256 | type == "object" and (keys | sort) == ["dockerfile","dockerignore","nginx_config","routes"] and
      all(.[]; type == "string" and test("^[a-f0-9]{64}$"))))
' "$record" > /dev/null || { echo "Invalid staging proxy record." >&2; exit 1; }
commit="$(jq -er '.source_commit' "$record")"
command -v gh > /dev/null || { echo "GitHub CLI is required to verify proxy provenance." >&2; exit 1; }
gh attestation verify "oci://$proxy" \
  --repo "$repository" \
  --signer-workflow "$repository/.github/workflows/ci.yml" \
  --source-digest "$commit" \
  --predicate-type 'https://hotel-reservation.example/staging-proxy/v1' \
  --format json \
  | jq -e --slurpfile expected "$record" \
    'type == "array" and any(.[]; .verificationResult.statement.predicate == $expected[0])' > /dev/null \
  || { echo "Staging proxy provenance verification failed." >&2; exit 1; }
echo "Staging proxy provenance verified."
