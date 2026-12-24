#!/bin/bash
# Which failures of `composer update` tools/ci.sh repeats (composer_update), with composer and sleep replaced.
set -euo pipefail

eval "$(sed -n '/^composer_update() {$/,/^}$/p' "$(dirname "${BASH_SOURCE[0]}")/../../ci.sh")"
sleep() { :; }

# check <exit codes of composer, call by call> <expected exit code> <expected calls>
check() {
	local codes calls=0 rc=0
	read -r -a codes <<<"$1"
	composer() {
		calls=$((calls + 1))
		return "${codes[calls - 1]}"
	}
	composer_update >/dev/null 2>&1 || rc=$?
	if [ "$rc $calls" != "$2 $3" ]; then
		echo "ci-test FAIL: composer exits $1: exit $rc after $calls calls, expected exit $2 after $3" >&2
		exit 1
	fi
}

check "0" 0 1
check "100 100 0" 0 3
check "100 100 100 0" 100 3
check "2 0" 2 1
echo "ci-test PASSED"
