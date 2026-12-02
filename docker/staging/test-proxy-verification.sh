#!/usr/bin/env bash
set -euo pipefail

dir="$(cd "$(dirname "$0")" && pwd)"
tmp="$(mktemp -d)"
trap 'rm -f -- "$tmp/record" "$tmp/gh" "$tmp/duplicate"; rmdir -- "$tmp"' EXIT
export PATH="$tmp:$PATH"
export RECORD="$tmp/record"
backend="ghcr.io/irenakrakavetskaya/hotel-reservation/backend@sha256:$(printf 'a%.0s' {1..64})"
proxy="ghcr.io/irenakrakavetskaya/hotel-reservation/staging-proxy@sha256:$(printf 'b%.0s' {1..64})"
hash="$(printf 'c%.0s' {1..64})"
nginx='nginx:1.27-alpine@sha256:65645c7bb6a0661892a8b03b89d0743208a18dd2f3f17a54ef4b76fb8e2f2a10'
jq -n --arg backend "$backend" --arg proxy "$proxy" --arg nginx "$nginx" --arg hash "$hash" \
  '{format:1,source_commit:"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",context_commit:"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
    backend_image:$backend,proxy_image:$proxy,nginx_image:$nginx,platform:"linux/amd64",
    build_args:{BACKEND_IMAGE:$backend,NGINX_IMAGE:$nginx},
    sha256:{dockerfile:$hash,dockerignore:$hash,nginx_config:$hash,routes:$hash}}' > "$RECORD"
cat > "$tmp/gh" <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
[[ "$*" == *'--signer-workflow irenakrakavetskaya/hotel-reservation/.github/workflows/ci.yml'* ]]
[[ "$*" == *'--source-digest aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'* ]]
[[ "${REJECT_ATTESTATION:-}" != true ]] || exit 1
if [[ "${BAD_PREDICATE:-}" == true ]]; then
  printf '[{"verificationResult":{"statement":{"predicate":{}}}}]\n'
else
  jq -n --slurpfile record "$RECORD" '[{verificationResult:{statement:{predicate:$record[0]}}}]'
fi
EOF
chmod 700 "$tmp/gh"
expect_failure() {
  if "$@" > /dev/null 2>&1; then
    echo "Expected proxy verification to fail." >&2
    exit 1
  fi
}
bash "$dir/verify-proxy.sh" "$RECORD" "$backend" "$proxy"
expect_failure bash "$dir/verify-proxy.sh" "$RECORD" "$backend" "${proxy%@*}:latest"
expect_failure bash "$dir/verify-proxy.sh" "$RECORD" "$proxy" "$proxy"
expect_failure env REJECT_ATTESTATION=true bash "$dir/verify-proxy.sh" "$RECORD" "$backend" "$proxy"
expect_failure env BAD_PREDICATE=true bash "$dir/verify-proxy.sh" "$RECORD" "$backend" "$proxy"
sed 's/"format": 1/"format": 2, "format": 1/' "$RECORD" > "$tmp/duplicate"
expect_failure bash "$dir/verify-proxy.sh" "$tmp/duplicate" "$backend" "$proxy"
echo "Staging proxy validation tests passed."
