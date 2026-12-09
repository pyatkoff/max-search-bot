set -euo pipefail
[[ "$PR_NUMBER" =~ ^[1-9][0-9]{0,8}$ && "$SOURCE_SHA" =~ ^[a-f0-9]{40}$ && "$CORE_SHA" =~ ^[a-f0-9]{40}$ ]]
repo="repos/$GITHUB_REPOSITORY"
test "$(gh api "$repo/git/ref/heads/main" --jq .object.sha)" = "$CORE_SHA"
gh api "$repo/pulls/$PR_NUMBER" | jq -e --arg repo "$GITHUB_REPOSITORY" \
  --arg base "$CORE_SHA" --arg source "$SOURCE_SHA" '
    .state=="open" and .draft==false and .mergeable==true
    and .head.repo.full_name==$repo and .head.sha==$source
    and .base.repo.full_name==$repo and .base.ref=="main" and .base.sha==$base' >/dev/null
check() {
  local workflow="$1" required="$2" run
  run="$(gh api "$repo/actions/workflows/$workflow/runs?event=pull_request&head_sha=$SOURCE_SHA&per_page=100" |
    jq -er --arg repo "$GITHUB_REPOSITORY" --arg base "$CORE_SHA" --arg source "$SOURCE_SHA" \
      --argjson pr "$PR_NUMBER" '
        select(.total_count == (.workflow_runs|length)) | [.workflow_runs[]
        | select(.head_sha==$source and .head_repository.full_name==$repo and .event=="pull_request"
          and any(.pull_requests[]; .number==$pr and .base.sha==$base and .head.sha==$source))]
        | sort_by(.id) | last | select(.status=="completed" and .conclusion=="success") | .id')"
  gh api "$repo/actions/runs/$run/jobs?filter=latest&per_page=100" |
    jq -e --arg required "$required" '
    .total_count == (.jobs|length) and
    ([.jobs[] | select(.name==$required)] | length==1 and all(.[]; .conclusion=="success"))' >/dev/null
  printf 'Verified %s run %s, job %s\n' "$workflow" "$run" "$required"
}
check retired-domain-guard.yml guard
check regression-tests.yml regression
check regression-tests.yml 'required / manager'
check workspace-v2-visual-qa.yml screenshots
