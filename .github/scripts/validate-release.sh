#!/usr/bin/env bash
set -euo pipefail

fail() {
  echo "$1" >&2
  exit 1
}

case "${1:-}" in
  inputs)
    [[ "$RELEASE_COMMIT" =~ ^[[:xdigit:]]{40}$ ]] || fail "Invalid commit SHA."
    case "${VALIDATION_MODE:-release}" in
      release)
        [[ "${RELEASE_COMMIT,,}" == "$GITHUB_SHA" ]] || fail "Commit does not match the selected ref."
        [[ -z "${ROLLBACK_REASON:-}" ]] || fail "A rollback reason is only allowed in rollback mode."
        ;;
      rollback)
        [[ "${VALIDATION_ONLY:-}" == true ]] || fail "Rollback mode is validation only."
        [[ "${GITHUB_REF:-}" == refs/heads/master ]] || fail "Rollback validation must run from master."
        reason="${ROLLBACK_REASON:-}"
        [[ "${#reason}" -ge 10 && "${#reason}" -le 500 ]] \
          || fail "Rollback reason must be 10 to 500 characters."
        [[ "$reason" =~ [^[:space:]] && ! "$reason" =~ [[:cntrl:]] ]] \
          || fail "Rollback reason must be a single line of text."
        [[ "${RELEASE_COMMIT,,}" != "$GITHUB_SHA" ]] || fail "Rollback target must be an older commit."
        ;;
      *) fail "Invalid validation mode." ;;
    esac
    [[ "$CI_RUN_ID" =~ ^[1-9][0-9]{0,19}$ ]] || fail "Invalid CI run ID."
    registry="ghcr.io/${GITHUB_REPOSITORY,,}"
    for image in backend frontend report-worker; do
      case "$image" in
        backend) reference="$BACKEND_IMAGE" ;;
        frontend) reference="$FRONTEND_IMAGE" ;;
        report-worker) reference="$WORKER_IMAGE" ;;
      esac
      prefix="$registry/$image@sha256:"
      [[ "$reference" == "$prefix"* ]] || fail "Invalid $image image repository."
      digest="${reference#"$prefix"}"
      [[ "$digest" =~ ^[a-f0-9]{64}$ ]] || fail "Invalid $image image digest."
    done
    ;;
  rollback)
    [[ "${VALIDATION_MODE:-release}" == rollback && "${VALIDATION_ONLY:-}" == true ]] \
      || fail "Rollback ancestry checks require validation-only rollback mode."
    tip="$(gh api "repos/$GITHUB_REPOSITORY/git/ref/heads/master" | jq -er '.object.sha')"
    [[ "$tip" == "$GITHUB_SHA" ]] || fail "Validation must use the current master tip; retry from master."
    comparison="$(gh api "repos/$GITHUB_REPOSITORY/compare/${RELEASE_COMMIT,,}...$GITHUB_SHA")"
    jq -e --arg target "${RELEASE_COMMIT,,}" \
      '.status == "ahead" and .ahead_by > 0 and .base_commit.sha == $target
       and .merge_base_commit.sha == $target' \
      <<< "$comparison" > /dev/null || fail "Rollback target is not an older ancestor of master."
    ;;
  run)
    run="$(gh api "repos/$GITHUB_REPOSITORY/actions/runs/$CI_RUN_ID")"
    attempt="$(jq -er \
      --arg id "$CI_RUN_ID" --arg repo "${GITHUB_REPOSITORY,,}" --arg sha "${RELEASE_COMMIT,,}" \
      'select((.id | tostring) == $id and (.repository.full_name | ascii_downcase) == $repo
        and .path == ".github/workflows/ci.yml" and .event == "push"
        and .head_sha == $sha and .status == "completed" and .conclusion == "success"
        and (.run_attempt | type == "number" and . >= 1 and floor == .))
       | .run_attempt | tostring' <<< "$run")" || fail "Selected CI run is not an eligible successful run."
    [[ "$attempt" =~ ^[1-9][0-9]*$ ]] || fail "Invalid CI run attempt."
    name="release-images-$CI_RUN_ID-$attempt"
    artifacts="$(gh api --paginate --slurp "repos/$GITHUB_REPOSITORY/actions/runs/$CI_RUN_ID/artifacts?per_page=100")"
    jq -e --arg name "$name" \
      '[.[] | .artifacts[] | select(.name == $name)] | length == 1 and .[0].expired == false' \
      <<< "$artifacts" > /dev/null || fail "Release artifact is missing, expired or ambiguous."
    printf 'name=%s\n' "$name" >> "$GITHUB_OUTPUT"
    ;;
  manifest)
    jq -se \
      --arg commit "${RELEASE_COMMIT,,}" --arg backend "$BACKEND_IMAGE" \
      --arg frontend "$FRONTEND_IMAGE" --arg worker "$WORKER_IMAGE" \
      'length == 1 and (.[0] | type == "object" and .commit == $commit and
       .images.backend == $backend and .images.frontend == $frontend and
       .images.report_worker == $worker)' "$MANIFEST" > /dev/null \
      || fail "Release manifest does not match the supplied inputs."
    ;;
  *) fail "Unknown validation step." ;;
esac
