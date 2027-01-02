# Release block for the Product Owner's terminal: waits for staging, merges, releases to production, closes the gate again.
# Fill in the five values and the pull request text, then paste it as a whole. It stops at the first error.
(
set -e
R=nox-vobiscum/noxpoll
B=feature/TOPIC
HEAD_SHA=CANDIDATE_SHA
OPS_BRANCH=ops/noxpoll-TOPIC-staging
OPS_SHA=OPS_COMMIT_SHA
S=$(gh run list -R $R --branch $OPS_BRANCH --limit 5 --json databaseId,headSha --jq "[.[] | select(.headSha==\"$OPS_SHA\")][0].databaseId // empty")
[ -n "$S" ] || { echo "STOPP: kein Staging-Lauf gefunden"; exit 1; }
gh run watch "$S" -R $R --exit-status
echo "STAGING OK"
N=$(gh pr list -R $R --head $B --state all --limit 1 --json number --jq '.[0].number // empty')
if [ -z "$N" ]; then
  gh pr create -R $R --base main --head $B --title "TITLE" --body $'DESCRIPTION'
  sleep 5
  N=$(gh pr list -R $R --head $B --state all --limit 1 --json number --jq '.[0].number // empty')
fi
echo "PR: #$N"
[ "$(gh pr view "$N" -R $R --json state --jq .state)" = MERGED ] || gh pr merge "$N" -R $R --merge --match-head-commit $HEAD_SHA
sleep 5
SHA=$(gh pr view "$N" -R $R --json mergeCommit --jq '.mergeCommit.oid // empty')
[ -n "$SHA" ] || { echo "STOPP: PR ist nicht gemergt"; exit 1; }
echo "Release: $SHA"
trap 'gh variable set NOXPOLL_PRODUCTION_DEPLOY_ENABLED --body false -R $R; gh variable list -R $R' EXIT
gh variable set NOXPOLL_PRODUCTION_DEPLOY_ENABLED --body true -R $R
gh workflow run deploy.yml -R $R --ref main -f release_sha="$SHA" -f confirm_release_sha="$SHA"
sleep 15
ID=$(gh run list -R $R --workflow deploy.yml --limit 5 --json databaseId,headSha --jq "[.[] | select(.headSha==\"$SHA\")][0].databaseId // empty")
[ -n "$ID" ] || { echo "STOPP: kein Lauf zu dieser SHA gefunden"; exit 1; }
gh run watch "$ID" -R $R --exit-status
echo "FERTIG: Release ist durch"
)
