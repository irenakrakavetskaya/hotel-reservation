#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
script="$root/.github/scripts/validate-release.sh"
tmp="$(mktemp -d)"
trap 'rm -f -- "$tmp/gh" "$tmp/output" "$tmp/manifest.json"; rmdir -- "$tmp"' EXIT

cat > "$tmp/gh" <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
[[ "${GH_FAIL:-}" != true ]] || exit 1
case "$*" in
  *'/artifacts?per_page=100') printf '%s\n' "$ARTIFACT_RESPONSE" ;;
  *'/git/ref/heads/master') printf '%s\n' "$TIP_RESPONSE" ;;
  *'/compare/'*) printf '%s\n' "$COMPARE_RESPONSE" ;;
  *) printf '%s\n' "$RUN_RESPONSE" ;;
esac
EOF
chmod +x "$tmp/gh"
export PATH="$tmp:$PATH"
export GITHUB_REPOSITORY="Example/Hotel"
export GITHUB_SHA="aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
export RELEASE_COMMIT="$GITHUB_SHA"
export CI_RUN_ID="123"
export BACKEND_IMAGE="ghcr.io/example/hotel/backend@sha256:$(printf 'b%.0s' {1..64})"
export FRONTEND_IMAGE="ghcr.io/example/hotel/frontend@sha256:$(printf 'c%.0s' {1..64})"
export WORKER_IMAGE="ghcr.io/example/hotel/report-worker@sha256:$(printf 'd%.0s' {1..64})"
export GITHUB_OUTPUT="$tmp/output"
export MANIFEST="$tmp/manifest.json"
export RUN_RESPONSE
RUN_RESPONSE="$(jq -n --arg sha "$GITHUB_SHA" \
  '{id:123, repository:{full_name:"Example/Hotel"}, path:".github/workflows/ci.yml",
    event:"push", head_sha:$sha, status:"completed", conclusion:"success", run_attempt:2}')"
export ARTIFACT_RESPONSE='[{"artifacts":[{"name":"release-images-123-2","expired":false}]}]'
export GITHUB_REF=refs/heads/master
export VALIDATION_ONLY=true
export VALIDATION_MODE=release
jq -n --arg commit "$GITHUB_SHA" --arg backend "$BACKEND_IMAGE" \
  --arg frontend "$FRONTEND_IMAGE" --arg worker "$WORKER_IMAGE" \
  '{commit:$commit, images:{backend:$backend,frontend:$frontend,report_worker:$worker}}' > "$MANIFEST"

expect_failure() {
  if "$@" > /dev/null 2>&1; then
    echo "Expected failure: $*" >&2
    exit 1
  fi
}

bash "$script" inputs
env RELEASE_COMMIT=AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA bash "$script" inputs
bash "$script" run
grep -qx 'name=release-images-123-2' "$GITHUB_OUTPUT"
bash "$script" manifest

expect_failure env RELEASE_COMMIT=invalid bash "$script" inputs
expect_failure env RELEASE_COMMIT=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb bash "$script" inputs
expect_failure env CI_RUN_ID='123;echo unsafe' bash "$script" inputs
expect_failure env BACKEND_IMAGE="$FRONTEND_IMAGE" bash "$script" inputs
expect_failure env WORKER_IMAGE="ghcr.io/other/hotel/report-worker@sha256:$(printf 'd%.0s' {1..64})" bash "$script" inputs
expect_failure env FRONTEND_IMAGE="${FRONTEND_IMAGE%?}G" bash "$script" inputs
expect_failure env GH_FAIL=true bash "$script" run
expect_failure env RUN_RESPONSE="$(jq '.id=124' <<< "$RUN_RESPONSE")" bash "$script" run
expect_failure env RUN_RESPONSE="$(jq '.repository.full_name="other/hotel"' <<< "$RUN_RESPONSE")" bash "$script" run
expect_failure env RUN_RESPONSE="$(jq '.path=".github/workflows/other.yml"' <<< "$RUN_RESPONSE")" bash "$script" run
expect_failure env RUN_RESPONSE="$(jq '.event="pull_request"' <<< "$RUN_RESPONSE")" bash "$script" run
expect_failure env RUN_RESPONSE="$(jq '.head_sha="wrong"' <<< "$RUN_RESPONSE")" bash "$script" run
expect_failure env RUN_RESPONSE="$(jq '.conclusion="failure"' <<< "$RUN_RESPONSE")" bash "$script" run
expect_failure env RUN_RESPONSE="$(jq '.status="in_progress"' <<< "$RUN_RESPONSE")" bash "$script" run
expect_failure env RUN_RESPONSE="$(jq '.run_attempt=0' <<< "$RUN_RESPONSE")" bash "$script" run
expect_failure env ARTIFACT_RESPONSE='not json' bash "$script" run
expect_failure env ARTIFACT_RESPONSE='[{"artifacts":[]}]' bash "$script" run
expect_failure env ARTIFACT_RESPONSE='[{"artifacts":[{"name":"release-images-123-1","expired":false}]}]' bash "$script" run
expect_failure env ARTIFACT_RESPONSE='[{"artifacts":[{"name":"release-images-123-2","expired":true}]}]' bash "$script" run
expect_failure env ARTIFACT_RESPONSE='[{"artifacts":[{"name":"release-images-123-2","expired":false},{"name":"release-images-123-2","expired":false}]}]' bash "$script" run
expect_failure env BACKEND_IMAGE="$FRONTEND_IMAGE" bash "$script" manifest
expect_failure env FRONTEND_IMAGE="$BACKEND_IMAGE" bash "$script" manifest
expect_failure env WORKER_IMAGE="$BACKEND_IMAGE" bash "$script" manifest
expect_failure env RELEASE_COMMIT=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb bash "$script" manifest
expect_failure env VALIDATION_MODE=unknown bash "$script" inputs
expect_failure env ROLLBACK_REASON='unwanted reason' bash "$script" inputs
export VALIDATION_MODE=rollback
export ROLLBACK_REASON='Recover earlier tested release'
export RELEASE_COMMIT=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
export TIP_RESPONSE
TIP_RESPONSE="$(jq -n --arg sha "$GITHUB_SHA" '{object:{sha:$sha}}')"
export COMPARE_RESPONSE
COMPARE_RESPONSE="$(jq -n --arg sha "$RELEASE_COMMIT" \
  '{status:"ahead",ahead_by:1,base_commit:{sha:$sha},merge_base_commit:{sha:$sha}}')"
bash "$script" inputs
bash "$script" rollback
export RUN_RESPONSE
RUN_RESPONSE="$(jq --arg sha "$RELEASE_COMMIT" '.head_sha=$sha' <<< "$RUN_RESPONSE")"
bash "$script" run
expect_failure env VALIDATION_ONLY=false bash "$script" inputs
expect_failure env GITHUB_REF=refs/heads/other bash "$script" inputs
expect_failure env ROLLBACK_REASON=short bash "$script" inputs
expect_failure env ROLLBACK_REASON=$'a reason\nwith newline' bash "$script" inputs
expect_failure env RELEASE_COMMIT="$GITHUB_SHA" bash "$script" inputs
expect_failure env TIP_RESPONSE='{"object":{"sha":"wrong"}}' bash "$script" rollback
expect_failure env COMPARE_RESPONSE="$(jq '.status="diverged"' <<< "$COMPARE_RESPONSE")" bash "$script" rollback
expect_failure env COMPARE_RESPONSE="$(jq '.merge_base_commit.sha="wrong"' <<< "$COMPARE_RESPONSE")" bash "$script" rollback
expect_failure env RUN_RESPONSE="$(jq --arg sha "$GITHUB_SHA" '.head_sha=$sha' <<< "$RUN_RESPONSE")" bash "$script" run
export VALIDATION_MODE=release
export RELEASE_COMMIT="$GITHUB_SHA"
expect_failure env MANIFEST="$tmp/missing.json" bash "$script" manifest
printf '{}\n' >> "$MANIFEST"
expect_failure bash "$script" manifest
printf 'Release validation tests passed.\n'
