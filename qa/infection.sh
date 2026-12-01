#!/bin/bash
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Infection (mutation testing) on the unit suite. It changes the app/ code
# the unit tests cover, one small mutation at a time, and reports each change
# the suite still passes ("escaped"): logic no unit test pins down. Many
# escaped mutants are harmless (equivalent code), so read the report rather
# than chase a score. Local only, not CI: a full run takes minutes and its
# output needs judgement. It runs in a copy of the working tree (copy_tree),
# because a mutant can turn a path the tests write under into a relative one
# and litter the checkout. Reports go to $INFECTION_OUT (default
# infection-report/): infection.html, infection.log, infection.json. Extra
# arguments go to infection: the files or directories to mutate, as from the
# project root, one argument each or comma separated
# (app/Utils/Helper.php,app/Inventory), or
# --git-diff-lines --git-diff-base=github/master for the lines changed since.
# Infection runs with INFECTION_MEMORY_LIMIT (default 4G: at 2G a full run,
# 12,900 mutants, ran out of memory writing infection.json).
# Needs a coverage driver, pcov or Xdebug, in the PHP it runs on (qa/lib.sh:
# 8.4's by default; Fedora's php-pecl-pcov, Remi's php84-php-pecl-pcov). Run
# from the project root.
set -euo pipefail
. qa/lib.sh

version=$("${PHP}" -r 'echo PHP_VERSION;')
# a variable, not a pipe: grep -q would close it early and pipefail fail it
modules=$("${PHP}" -m)
opts=()
if grep -qix pcov <<< "${modules}"; then
	opts+=(--initial-tests-php-options='-d pcov.enabled=1')
elif grep -qix xdebug <<< "${modules}"; then
	export XDEBUG_MODE=coverage
else
	echo "no coverage driver in ${PHP} (PHP ${version}): install pcov or Xdebug for it" >&2
	exit 1
fi

echo "=== Infection, PHP ${version}"

OUT=$(realpath -m "${INFECTION_OUT:-infection-report}")
mkdir -p "${OUT}"
ROOT=$(pwd)
make_workdir
copy_tree
# the repository, for --git-diff-* (Infection only reads it)
ln -s "${ROOT}/.git" .git

# A path to mutate is given to Infection absolute, as it is in this copy:
# 0.35 reads a relative one from its config's directory (qa/) and then matches
# it as written, so neither app/... nor ../app/... finds a file (and its
# --filter, which did, is deprecated). What is not an existing path is passed
# on as it is.
args=()
for arg in "$@"; do
	if [[ ${arg} == -* ]]; then
		args+=("${arg}")
		continue
	fi
	IFS=, read -ra paths <<< "${arg}"
	for path in "${paths[@]}"; do
		if [[ -e ${path} ]]; then
			path=$(realpath "${path}")
		fi
		args+=("${path}")
	done
done

# Infection itself holds every file's mutants: a full run outgrows a 128M
# php.ini default. The mutants' test runs are separate processes, under php.ini
status=0
"${PHP}" -d memory_limit="${INFECTION_MEMORY_LIMIT:-4G}" vendor/bin/infection -c qa/infection.json5 \
	--threads=max --dots-per-row=max \
	--logger-html="${OUT}/infection.html" --logger-text="${OUT}/infection.log" \
	--logger-json="${OUT}/infection.json" "${opts[@]}" "${args[@]}" || status=$?
echo "Infection reports: ${OUT}"
exit "${status}"
