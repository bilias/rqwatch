#!/bin/bash
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Coverage-guided fuzzing of the parsers of sender-controlled data with
# nikic/php-fuzzer. Local only, not CI. One target per file in qa/fuzz/
# (TARGET is its name without .php); it gets random inputs grown from its
# seeds (qa/fuzz/seeds/TARGET/) and reports an Error, a PHP notice or
# warning, or a run over 3 seconds, as a crash.
#
#   qa/fuzz.sh [all [MINUTES]]            fuzz every target, FUZZ_JOBS at a time
#   qa/fuzz.sh TARGET [MINUTES]           fuzz, default 10 minutes
#   qa/fuzz.sh TARGET run-single FILE     run one input, print its trace
#   qa/fuzz.sh TARGET minimize-crash FILE shrink a crashing input
#
# Everything is written under fuzz-work/TARGET/ (ignored): the grown corpus
# (corpus/, kept between runs), crash-HASH.txt and minimized-HASH.txt (one
# per step: the newest is the smallest). One bug can leave many crash files.
# A crash becomes a unit test case with its fix; the corpus is not committed.
#
# Every target: the files of qa/fuzz/ with seeds, each fuzzed by a run of
# this script of its own (one PHP process, one core), FUZZ_JOBS of them at a
# time (default 5). What a run prints goes to fuzz-work/TARGET/run.log and
# is printed whole when the run ends; the last lines say how each target
# ended. Ctrl-C stops every run. Needs bash 5.1 (wait -p), setsid and pkill.
#
# The tool is installed on first use into .php-fuzzer/ (ignored) from git,
# at FUZZER_COMMIT: v0.0.11 plus upstream's PHP 8.5 change (42a80bf, a cast
# in its mutator silenced; v0.0.11 ran clean on PHP 8.5.13 too, Nov 28
# 2026). Not the release phar, which is v0.0.11; not composer.json, whose
# nikic/php-parser it would share (its own dependencies resolve when it is
# installed). To update: change FUZZER_COMMIT and rm -rf .php-fuzzer. Runs
# with $PHP (default php); needs pcntl for the timeout. Run from the
# project root.
set -euo pipefail
. qa/lib.sh

FUZZER_DIR=.php-fuzzer
FUZZER_REPO=https://github.com/nikic/PHP-Fuzzer.git
FUZZER_COMMIT=23e440d79d353d5f42c9e41a50f7b4f930b85c00
FUZZ_JOBS="${FUZZ_JOBS:-5}"

usage() {
	sed -n 's/^#   //p' "$0" >&2
	exit 2
}

all=0
if [[ $# -eq 0 ]] || [[ "$1" == all ]]; then
	all=1
	[[ $# -le 2 ]] || usage
	minutes=${2:-10}
	[[ "${minutes}" =~ ^[1-9][0-9]*$ ]] || usage
	if ! [[ "${FUZZ_JOBS}" =~ ^[1-9][0-9]*$ ]]; then
		echo "FUZZ_JOBS must be a positive number" >&2
		exit 2
	fi
else
	name=$(basename "$1" .php)
	target=$(realpath "qa/fuzz/${name}.php")
	[[ -f "${target}" ]] || { echo "no target qa/fuzz/${name}.php" >&2; exit 2; }
	shift
fi

if [[ ! -f "${FUZZER_DIR}/bin/php-fuzzer" ]]; then
	git clone --quiet "${FUZZER_REPO}" "${FUZZER_DIR}"
	git -C "${FUZZER_DIR}" checkout --quiet "${FUZZER_COMMIT}"
	composer install --working-dir="${FUZZER_DIR}" --no-dev --no-interaction --no-progress
fi
head=$(git -C "${FUZZER_DIR}" rev-parse HEAD)
if [[ "${head}" != "${FUZZER_COMMIT}" ]]; then
	echo "${FUZZER_DIR} is not at ${FUZZER_COMMIT}: rm -rf ${FUZZER_DIR} to reinstall" >&2
	exit 1
fi
fuzzer=$(realpath "${FUZZER_DIR}/bin/php-fuzzer")

# pid => target of the runs under way, and target => exit status of the ended
declare -A RUNNING=() ENDED=()

# waits for one run to end and prints what it printed
reap() {
	local pid='' status=0 name
	wait -n -p pid || status=$?
	[[ -n "${pid}" ]] || return 0
	name=${RUNNING[${pid}]}
	unset "RUNNING[${pid}]"
	ENDED[${name}]=${status}
	cat "fuzz-work/${name}/run.log"
}

# each run leads a session of its own (setsid), which is what is stopped:
# timeout puts PHP in a process group of its own
stop_all() {
	local pid
	trap '' INT TERM
	for pid in "${!RUNNING[@]}"; do
		pkill -TERM -s "${pid}" || true
	done
	echo "=== interrupted: ${#RUNNING[@]} run(s) stopped" >&2
	exit 130
}

fuzz_all() {
	local minutes=$1 dir name failed=0
	local -a names=()
	if [[ ${BASH_VERSINFO[0]} -lt 5 ]] || { [[ ${BASH_VERSINFO[0]} -eq 5 ]] && [[ ${BASH_VERSINFO[1]} -lt 1 ]]; }; then
		echo "fuzzing every target needs bash 5.1, this is ${BASH_VERSION}" >&2
		exit 1
	fi
	shopt -s nullglob
	for dir in qa/fuzz/seeds/*/; do
		name=$(basename "${dir}")
		if [[ -f "qa/fuzz/${name}.php" ]]; then
			names+=("${name}")
		fi
	done
	if [[ ${#names[@]} -eq 0 ]]; then
		echo "no target with seeds in qa/fuzz/" >&2
		exit 2
	fi
	echo "=== fuzzing ${#names[@]} targets for ${minutes} minute(s) each, ${FUZZ_JOBS} at a time"
	trap stop_all INT TERM
	for name in "${names[@]}"; do
		while [[ ${#RUNNING[@]} -ge ${FUZZ_JOBS} ]]; do
			reap
		done
		mkdir -p "fuzz-work/${name}"
		setsid "$0" "${name}" "${minutes}" > "fuzz-work/${name}/run.log" 2>&1 &
		RUNNING[$!]=${name}
	done
	while [[ ${#RUNNING[@]} -gt 0 ]]; do
		reap
	done
	trap - INT TERM
	echo "=== ${#names[@]} targets, ${minutes} minute(s) each:"
	for name in "${names[@]}"; do
		if [[ ${ENDED[${name}]} -eq 0 ]]; then
			echo "    ok      ${name}"
		else
			failed=$((failed + 1))
			echo "    FAILED  ${name} (exit ${ENDED[${name}]}): fuzz-work/${name}/run.log, fuzz.log"
		fi
	done
	if [[ ${failed} -gt 0 ]]; then
		echo "=== ${failed} of ${#names[@]} targets failed" >&2
		exit 1
	fi
	echo "=== no crash in ${#names[@]} targets"
}

if [[ ${all} -eq 1 ]]; then
	fuzz_all "${minutes}"
	exit 0
fi

work="fuzz-work/${name}"
mkdir -p "${work}/corpus"
# coverage drivers off: the fuzzer instruments the code itself
run() {
	(cd "${work}" && XDEBUG_MODE=off "${PHP}" -d pcov.enabled=0 "${fuzzer}" "$@")
}

case ${1:-} in
	run-single|minimize-crash)
		[[ $# -eq 2 ]] || usage
		input=$(realpath "$2")
		run "$1" "${target}" "${input}"
		exit
		;;
	''|*[!0-9]*)
		[[ $# -eq 0 ]] || usage
		minutes=10
		;;
	*)
		[[ $# -eq 1 ]] || usage
		minutes=$1
		;;
esac

# seeds join the corpus kept from earlier runs
cp "qa/fuzz/seeds/${name}/"* "${work}/corpus/"
echo "=== fuzzing ${name} for ${minutes} minute(s); progress in ${work}/fuzz.log"
status=0
(cd "${work}" && XDEBUG_MODE=off timeout "${minutes}m" "${PHP}" -d pcov.enabled=0 "${fuzzer}" fuzz "${target}" corpus) \
	> "${work}/fuzz.log" 2>&1 || status=$?
# timeout's 124 is the run's normal end
[[ ${status} -eq 124 ]] && status=0
tail -n 3 "${work}/fuzz.log"
shopt -s nullglob
crashes=("${work}"/crash-*.txt)
if [[ ${#crashes[@]} -gt 0 ]]; then
	echo "=== ${#crashes[@]} crash file(s) in ${work}/ (full output in fuzz.log)" >&2
	exit 1
fi
if grep -q 'CORPUS CRASH' "${work}/fuzz.log"; then
	echo "=== a corpus input crashes (fuzz.log): fixed code, or remove that file" >&2
	exit 1
fi
# PHP itself died (a C extension's segfault): no crash file, and the input is lost
if [[ ${status} -ne 0 ]]; then
	echo "=== the fuzzer stopped early (exit ${status}): see ${work}/fuzz.log" >&2
	exit 1
fi
echo "=== ${name}: no crash in ${minutes} minute(s)"
