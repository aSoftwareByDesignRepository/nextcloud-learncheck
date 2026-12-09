#!/usr/bin/env bash
# LearnCheck end-to-end API smoke: full learner pipeline against the
# running dev instance. Run from nextcloud-dev/nextcloud:
#   bash apps/learncheck/tests/e2e/api-smoke.sh
# Env: LRC_USER (default lrc_smoke) LRC_PASS BASE (default http://localhost/apps/learncheck/api/v1)
set -euo pipefail

if [ -z "${BASE:-}" ] && [ -n "${SITE:-}" ]; then BASE="${SITE%/}/api/v1"; fi
BASE="${BASE:-http://localhost/apps/learncheck/api/v1}"
SITE="${SITE:-${BASE%/api/v1}}"
U="${LRC_USER:-lrc_smoke}"; P="${LRC_PASS:-lrc-smoke-pass-1}"
AUTH="${U}:${P}"; H="OCS-APIREQUEST: true"; CT="Content-Type: application/json"
PASS=0; FAIL=0

req() { curl -s -u "$AUTH" -H "$H" -H "$CT" "$@"; }
check() { # $1 label, $2 haystack, $3 needle
	if grep -q "$3" <<<"$2"; then PASS=$((PASS+1)); echo "  ok  $1";
	else FAIL=$((FAIL+1)); echo "  FAIL $1 — expected '$3' in: ${2:0:300}"; fi
}

echo "== course + publish"
R=$(req -X POST "$BASE/courses" -d '{"title":"E2E Course","description":"smoke"}')
CID=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["course"]["id"])')
check "course created" "$R" "\"id\":$CID"
R=$(req -X PUT "$BASE/courses/$CID" -d '{"published":true}')
check "course published" "$R" '"published":true'

echo "== pool + question + module"
R=$(req -X POST "$BASE/courses/$CID/pools" -d '{"title":"P1"}')
PID=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["pool"]["id"])')
check "pool created" "$R" "\"id\":$PID"
R=$(req -X POST "$BASE/pools/$PID/questions" -d '{"type":"single","stem":"2+2?","payload":{"options":[{"id":"a","text":"4","correct":true},{"id":"b","text":"5","correct":false}]}}')
QID=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["question"]["id"])')
check "question created" "$R" "\"type\":\"single\""
R=$(req -X POST "$BASE/courses/$CID/modules" -d "{\"title\":\"Quiz\",\"kind\":\"quiz\",\"payload\":{\"pool_id\":$PID,\"pass_percent\":50,\"question_count\":1}}")
MID=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["module"]["id"])')
check "module created" "$R" "\"kind\":\"quiz\""

echo "== attempt lifecycle"
R=$(req -X POST "$BASE/modules/$MID/attempts" -d '{"request_id":"e2e-'"$(date +%s)"'"}')
AID=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["attempt"]["id"])')
check "attempt started" "$R" '"state":"in_progress"'
R=$(req "$BASE/attempts/$AID")
check "served payload hides answers" "$R" '"options":\[{"id":"a","text":"4"}'
R=$(req -X POST "$BASE/attempts/$AID/responses" -d "{\"question_id\":$QID,\"answer\":{\"option_id\":\"a\"}}")
check "correct answer scores" "$R" '"correct":true'
R=$(req -X POST "$BASE/attempts/$AID/submit")
check "submit passes" "$R" '"passed":true'
R=$(req -X POST "$BASE/attempts/$AID/submit")
check "resubmit idempotent" "$R" '"state":"submitted"'

echo "== completion + obligations"
R=$(req "$BASE/courses/$CID/completion")
check "completion issued" "$R" '"completed":true'
R=$(req -X POST "$BASE/assignments" -d "{\"course_id\":$CID,\"targets\":[]}")
check "empty targets 422" "$R" 'validation_failed'
R=$(req -X POST "$BASE/assignments" -d "{\"course_id\":$CID,\"targets\":[{\"target_type\":\"user\",\"target_id\":\"$U\"}]}")
ASG=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["assignment"]["id"])')
R=$(req "$BASE/assignments/$ASG/matrix")
check "prior completion satisfies obligation" "$R" '"status":"done"'

echo "== gamification + reporting"
R=$(req "$BASE/me/stats")
check "xp ledger grew" "$R" '"xp":[1-9]'
R=$(req "$BASE/courses/$CID/readiness")
check "readiness returns" "$R" '"readiness"'
R=$(req "$BASE/pools/$PID/health")
check "pool health per-question" "$R" "\"question_id\":$QID"
R=$(req -o /tmp/lrc-gdpr.json "$BASE/me/export")
check "gdpr export" "$(cat /tmp/lrc-gdpr.json)" '"exported_at"'
R=$(req "$BASE/me/transcript")
check "transcript" "$R" '"attempts"'

echo "== public share"
R=$(req -X POST "$BASE/pools/$PID/shares" -d '{}')
TOK=$(echo "$R" | python3 -c 'import sys,json;print(json.load(sys.stdin)["token"])')
check "share minted" "$R" '"token"'
R=$(curl -s "$SITE/s/$TOK/questions?client_uuid=e2e-anon-uuid-1")
check "public questions" "$R" "\"question_id\":$QID"
sleep 1.1
R=$(curl -s -X POST "$SITE/s/$TOK/answer" -H "$CT" \
	-d "{\"question_id\":$QID,\"answer\":{\"option_id\":\"a\"},\"client_uuid\":\"e2e-anon-uuid-1\"}")
check "anon answer" "$R" '"correct":true'
R=$(curl -s -X POST "$SITE/s/$TOK/answer" -H "$CT" \
	-d "{\"question_id\":$QID,\"answer\":{\"option_id\":\"b\"},\"client_uuid\":\"e2e-anon-uuid-1\"}")
check "anon dedupe" "$R" '"deduplicated":true'

echo ""
echo "RESULT: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
