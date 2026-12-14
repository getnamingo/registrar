#!/usr/bin/env bash
# No root, packages, network, database or services are needed.
set -euo pipefail
root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
export TMPDIR="$work"
export MOCK_LOG="$work/child.log"
die() { printf '%s\n' "$*" >&2; exit 1; }
check() { "$@" || die "FAIL: $*"; }

# Source just the new pure dispatch helpers; the legacy scripts run on sourcing.
for action in install upgrade; do
    script="$root/docs/$action.sh"
    check bash -n "$script"
    check bash "$script" --help
    awk '/^run_namingo_one\(\) \($/{copy=1} copy{print} copy && /^\)$/{exit}' "$script" >"$work/$action.helper"
done
check cmp "$work/install.helper" "$work/upgrade.helper"
source "$work/install.helper"
awk '/^select_upgrade_platform\(\) \{$/{copy=1} copy{print} copy && /^\}$/{exit}' \
    "$root/docs/upgrade.sh" >"$work/select.helper"
source "$work/select.helper"

check test "$(select_upgrade_platform auto 1 0)" = one
check test "$(select_upgrade_platform auto 0 1)" = legacy
check test "$(select_upgrade_platform auto 0 0)" = legacy
check test "$(select_upgrade_platform one 1 1)" = one
check test "$(select_upgrade_platform legacy 1 1)" = legacy
if (select_upgrade_platform auto 1 1); then die "Ambiguous layouts were accepted."; fi

# Mock the online entry point; verify forwarding and propagation of child errors.
curl() {
    local expected="https://raw.githubusercontent.com/getnamingo/reseller/main/deploy/$MOCK_ACTION.sh"
    [[ $4 == "$expected" && $5 == -o ]] || die "Unexpected download arguments: $*"
    cat >"$6" <<'CHILD'
#!/usr/bin/env bash
printf '%s\n' "$@" >"$MOCK_LOG"
exit "${MOCK_STATUS:-0}"
CHILD
}
export MOCK_ACTION=install
run_namingo_one install /dev/fd/63 --dev
check test "$(cat "$MOCK_LOG")" = $'--registrar\n--dev'
export MOCK_ACTION=upgrade
run_namingo_one upgrade /dev/fd/63
check test "$(cat "$MOCK_LOG")" = --registrar

export MOCK_STATUS=23
set +e
run_namingo_one upgrade /dev/fd/63
status=$?
set -e
check test "$status" = 23
unset MOCK_STATUS
if (run_namingo_one upgrade /dev/fd/63 local); then die "Local mode accepted an unsaved script."; fi
if compgen -G "$work/namingo-one-*" >/dev/null; then die "Temporary launcher leaked."; fi

printf 'PASS: Namingo One dispatcher checks\n'
