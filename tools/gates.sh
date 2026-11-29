#!/usr/bin/env bash
# The gates, at three levels (CONTRIBUTING.md, "Gates: Three Levels"), and the one list of
# suites every runner takes them from (CI's jobs, scripts/deploy.sh, scripts/deploy-dev.sh):
#
#   tools/gates.sh quick [db-test ...]   while working: every suite that needs no database
#                                        server (the light group), and only the database
#                                        test files named (google-series, undo, ...).
#   tools/gates.sh merge [--since REF]   after a merge: every suite, side by side. With
#                                        --since, also the mutations aimed at files changed
#                                        since REF and, when the repeating-event engine or
#                                        the Google write path changed, one seed per mode.
#   tools/gates.sh full                  before a push to main: every suite, the oracle
#                                        probes, one recorded seed and one fresh seed in
#                                        each harness mode as shipped, and the whole
#                                        mutation list. Everything that can runs at once.
#   tools/gates.sh run NAME ...          the suites named, or every suite of a group named
#                                        (php, node, release, light, db, mutations, probes, live).
#   tools/gates.sh seed MODE [CASES]     the recorded seed in one harness mode (local,
#                                        google, interleave) at CI's count unless CASES.
#   tools/gates.sh list [NAME ...]       the suites a run of those names would start.
#
# BC_TEST_DB (host:port, default 127.0.0.1:3306), BC_TEST_DB_USER and BC_TEST_DB_PASS as
# the suites read them. GATES_LOG is where each gate's output goes (default: a new temp
# folder, printed first). GATES_SEED fixes the fresh seed (default: drawn, and printed).
# GATES_MUTATION_JOBS is how many mutation runs go at once (default 8).
# GATES_INTERLEAVE_SHARDS is how many shards an interleaving seed runs on (default: the
# logical CPUs, at most 8).
# Exit status 0 only when every gate passed; a gate that did not finish has not passed.
set -u
cd "$(dirname "$0")/.." || exit 1
LEVEL="${1:-}"
case "$LEVEL" in
  quick | merge | full | run | seed | list) shift ;;
  *) sed -n '2,28p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
export BC_TEST_DB="${BC_TEST_DB:-127.0.0.1:3306}"
LOG="${GATES_LOG:-$(mktemp -d "${TMPDIR:-/tmp}/bc-gates.XXXXXX")}"
mkdir -p "$LOG"
RECORDED=7
# A harness seed's random cases in the local and Google modes: CI's count (300 with every fixed case, by the owner's
# decision of 2026-11-10, docs/design/decisions.md "CI's harness seeds run 300 cases"), and the long count the local
# gates keep for merge --since and full, before a push.
CI_CASES=300
LONG_CASES=1000
# The interleaving mode runs 300 everywhere.
INTERLEAVE_CASES=300
# The zones the smoke suite runs in, for every runner: west and east of UTC, UTC itself, a half-hour offset, and a
# southern-hemisphere DST zone past +12. It once passed only in Pacific time, which hid all-day events moving a day for
# anyone east of their event's zone.
SMOKE_ZONES="America/Los_Angeles UTC Europe/Berlin Asia/Kolkata Asia/Tokyo Pacific/Auckland"
# The mutation runs at once: as many as the test database server has CPUs to take them (the server is where they wait),
# beside the seeds the full level starts with them. GATES_MUTATION_JOBS overrides it.
MUTATION_JOBS="${GATES_MUTATION_JOBS:-8}"
# The interleaving seed's shards: the logical CPUs, at most 8 (README, Interleaving: Shards; past 8 the database server
# is the wait, not the processes). GATES_INTERLEAVE_SHARDS overrides it; 1 runs it in one process.
CORES="$(sysctl -n hw.logicalcpu 2>/dev/null || nproc 2>/dev/null || echo 4)"
INTERLEAVE_SHARDS="${GATES_INTERLEAVE_SHARDS:-$(( CORES < 8 ? CORES : 8 ))}"
FRESH="${GATES_SEED:-$(( (RANDOM * 32768 + RANDOM) % 90000 + 10000 ))}"
FAILED=0
PIDS=()
NAMES=()
WANT=""
LISTING=0

# start <name> <command...>: run a gate in the background, its output in $LOG/<name>.txt.
start() {
  local name="$1"; shift
  if [ "$LISTING" = 1 ]; then echo "$name: $*"; return; fi
  ( "$@" >> "$LOG/$name.txt" 2>&1 ) &
  PIDS+=("$!")
  NAMES+=("$name")
}

# settle: wait for every started gate and print one line each; a failed one also shows its last lines.
settle() {
  local i status last
  for i in "${!PIDS[@]}"; do
    wait "${PIDS[$i]}"
    status=$?
    last="$(grep -E 'passed|failed|failing check|ok \(|missed|match|immutable' "$LOG/${NAMES[$i]}.txt" 2>/dev/null | tail -1 | cut -c1-140)"
    if [ "$status" -eq 0 ]; then
      echo "ok    ${NAMES[$i]}: $last"
    else
      echo "FAIL  ${NAMES[$i]} (exit $status): $last  [$LOG/${NAMES[$i]}.txt]"
      tail -30 "$LOG/${NAMES[$i]}.txt" 2>/dev/null | sed 's/^/      /'
      FAILED=1
    fi
  done
  PIDS=()
  NAMES=()
}

# suite <name> <groups> <command...>: one entry of the list, started when its name or one of its groups is wanted.
suite() {
  local name="$1" groups="$2" g; shift 2
  for g in "$name" $groups; do
    case " $WANT " in
      *" $g "*) start "$name" "$@"; return ;;
    esac
  done
}

# The one list of suites. Groups say what a suite needs: php (PHP and Composer's libraries), node, release (PHP and
# Python, the signer checks), db (a database server); light is every suite that needs no database server.
suites() {
  suite unit php\ light php server/tests/run.php
  suite google-probe php\ light php tools/google-probe/test.php
  suite google-replay php\ light php tools/google-probe/replay-test.php
  suite google-access php\ light php tools/google-probe/access-test.php
  suite deploy-security php\ light bash scripts/tests/deploy-security.sh
  local zone
  for zone in $SMOKE_ZONES; do
    suite "smoke-${zone##*/}" node\ light env TZ="$zone" node web/tests/smoke.mjs
  done
  suite static node\ light node --experimental-vm-modules web/tests/static.mjs
  suite mcp node\ light node tools/mcp/test.mjs
  suite ci-pins node\ light node scripts/check-ci-pins.mjs
  suite vendor node\ light node scripts/vendor.mjs --verify
  suite dependency-watch node\ light node scripts/tests/dependency-watch.mjs
  suite release-manifest node\ light node scripts/tests/release-manifest.mjs
  suite release-notes node\ light node scripts/tests/release-notes.mjs
  suite release-security release\ light bash scripts/tests/release-security.sh
  suite db db php server/tests/db/run.php
  suite mutations mutations php tools/edit-harness/mutations/run.php --jobs "$MUTATION_JOBS"
  suite oracle-probes probes ./tools/edit-harness/run.sh --interleave --oracle-probes
  # The live group: opt-in checks against services set up for them alone. No level, CI job or deploy runs them; run
  # one by name. Each refuses to start without what it needs.
  # Needs BC_RESOURCE_DSN, an empty disposable database named bc_phase6 on 127.0.0.1, and starts a php -S server.
  suite resources-live live php server/tests/resources-live.php
  # Needs BC_FILES_TEST_DSN, an empty disposable database named bc_files_security on 127.0.0.1, and starts a php -S server.
  suite files-live live php server/tests/files-live.php
  # Needs Docker: a disposable MariaDB, IMAP server and loopback SMTP sink, in containers it makes and removes.
  suite mail-live live bash scripts/tests/mail-security-live.sh
  # Needs root in a disposable Linux container (BC_FILES_DISPOSABLE_CONTAINER=1, the code at /code): it makes Linux users.
  suite files-linux live bash scripts/tests/files-linux.sh
}

# want <names...>: start every suite of the list those names select.
want() {
  WANT="$*"
  suites
}

harness() { # harness <name> <args...>: one harness run, its findings beside its log
  local name="$1"; shift
  start "$name" ./tools/edit-harness/run.sh "$@" --quiet --findings "$LOG/$name.json"
}

# seed_run <mode> <seed> <cases> [extra args...]: one harness seed in one mode, as shipped (whole-series undo on
# Google off), the fixed cases included.
seed_run() {
  local mode="$1" s="$2" n="$3"; shift 3
  case "$mode" in
    local) harness "local-$s" --seed "$s" --cases "$n" --fixed --shards 4 ;;
    google) harness "google-$s" --google --seed "$s" --cases "$n" --fixed --shards 4 --series-undo off ;;
    interleave) harness "interleave-$s" --interleave --seed "$s" --cases "$INTERLEAVE_CASES" --fixed --no-shrink --series-undo off --shards "$INTERLEAVE_SHARDS" "$@" ;;
    *) echo "gates: no harness mode $mode (local, google, interleave)" >&2; exit 2 ;;
  esac
}

# One seed in each mode at the long count (seeds <seed> [extra interleave args...]).
seeds() {
  local s="$1"; shift
  seed_run local "$s" "$LONG_CASES"
  seed_run google "$s" "$LONG_CASES"
  seed_run interleave "$s" "$LONG_CASES" "$@"
}

# The ids of the mutations aimed at a file changed since REF, comma separated.
mutations_since() {
  git diff --name-only "$1"...HEAD > "$LOG/changed.txt" 2>/dev/null
  php -r '$changed = array_flip(file($argv[2], FILE_IGNORE_NEW_LINES)); $ids = []; foreach (require $argv[1] as $m) { if (isset($changed[$m["file"]])) { $ids[] = $m["id"]; } } echo implode(",", $ids);' \
    tools/edit-harness/mutations/list.php "$LOG/changed.txt"
}

# Whether the repeating-event engine, the Google write path or the harness itself changed since REF: a file the
# mutation list is aimed at (its files say what the engine is), anything in the series model's or CalDAV's folder, the
# harness, or the Google stand-in.
engine_changed() {
  git diff --name-only "$1"...HEAD > "$LOG/changed.txt" 2>/dev/null
  php -r '$engine = []; foreach (require $argv[1] as $m) { $engine[$m["file"]] = true; } foreach (file($argv[2], FILE_IGNORE_NEW_LINES) as $f) { if (isset($engine[$f]) || preg_match("~^(server/src/Domain/Series/|server/src/Dav/|tools/edit-harness/|tools/google-probe/lib/FakeGoogle)~", $f)) { exit(0); } } exit(1);' \
    tools/edit-harness/mutations/list.php "$LOG/changed.txt"
}

if [ "$LEVEL" = list ]; then
  LISTING=1
  want "${@:-light db mutations probes live}"
  exit 0
fi
echo "gates: $LEVEL on $(git log -1 --format=%h 2>/dev/null || echo 'a tree without history'), logs in $LOG"
case "$LEVEL" in
  quick)
    want light
    for t in "$@"; do
      start "db-$t" env BC_TEST_ONLY="$t" BC_TEST_JOBS=1 php server/tests/db/run.php
    done
    settle
    ;;
  merge)
    SINCE=""
    [ "${1:-}" = "--since" ] && SINCE="${2:-}"
    want light db
    settle
    if [ -n "$SINCE" ]; then
      IDS="$(mutations_since "$SINCE")"
      [ -n "$IDS" ] && start mutations php tools/edit-harness/mutations/run.php --only "$IDS" --jobs "$MUTATION_JOBS"
      engine_changed "$SINCE" && seeds "$RECORDED"
      settle
    fi
    ;;
  full)
    want light db
    settle
    want probes mutations
    seeds "$RECORDED"
    settle
    echo "fresh seed: $FRESH"
    seeds "$FRESH" --flips 0.35 --day-shapes 0.35
    settle
    ;;
  run)
    [ "$#" -gt 0 ] || { echo "gates: run needs a suite or group name (tools/gates.sh list shows them)" >&2; exit 2; }
    want "$@"
    [ "${#PIDS[@]}" -gt 0 ] || { echo "gates: nothing in the list is called $*" >&2; exit 2; }
    settle
    ;;
  seed)
    seed_run "${1:-}" "$RECORDED" "${2:-$CI_CASES}"
    settle
    ;;
esac
[ "$FAILED" -eq 0 ] && echo "gates: all passed" || echo "gates: FAILED"
exit "$FAILED"
