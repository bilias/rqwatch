#!/bin/bash
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Coverage guard (shipmonk/coverage-guard), from the project root: every
# method of app/ that the changes touch must be run by the unit suite; the
# rule and its exemptions are in qa/coverage-guard.php. The changes are those
# since BASE, the first argument, default @{upstream}: what is not pushed,
# committed or not, and new files not yet added (composer coverage-guard --
# HEAD for the uncommitted only, -- v2.2.0 since a tag). It first runs the
# unit suite with coverage (qa/unit-coverage.sh: needs pcov or Xdebug, and
# writes coverage-report/). The arguments after BASE, or all of them when the
# first starts with -, go to that phpunit run (composer coverage-guard --
# HEAD --filter FooTest): a filtered run counts only the tests it runs, so a
# changed method that only other tests run fails. Local only, not CI.
set -euo pipefail
. qa/lib.sh

base='@{upstream}'
if [[ $# -gt 0 && $1 != -* ]]; then
	base=$1
	shift
fi
if ! git rev-parse --verify --quiet "${base}" >/dev/null; then
	echo "coverage-guard: no such base: ${base} (name one: composer coverage-guard -- HEAD)" >&2
	exit 2
fi

make_workdir
patch=${WORK}/changes.patch
git diff "${base}" -- app > "${patch}"
# new files git does not track yet: git diff leaves them out
git ls-files -z --others --exclude-standard -- app > "${WORK}/untracked"
while IFS= read -r -d '' file; do
	rc=0
	# exit 1 means "they differ", which they do
	git diff --no-index -- /dev/null "${file}" >> "${patch}" || rc=$?
	[[ "${rc}" -le 1 ]] || exit "${rc}"
done < "${WORK}/untracked"

files=$(grep -c '^+++ b/' "${patch}" || true)
version=$("${PHP}" -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("shipmonk/coverage-guard");')
echo "=== Coverage guard ${version}, changes since ${base}: ${files} files of app/"
if [[ "${files}" -eq 0 ]]; then
	echo "=== Coverage guard: clean, nothing to check"
	exit 0
fi

bash qa/unit-coverage.sh "$@"

clover=$(realpath -m "${COVERAGE_OUT:-coverage-report}")/clover.xml
status=0
"${PHP}" vendor/bin/coverage-guard check "${clover}" --config qa/coverage-guard.php \
	--patch "${patch}" || status=$?
if [[ "${status}" -eq 0 ]]; then
	echo "=== Coverage guard: clean"
else
	echo "=== Coverage guard: failed (exit ${status})" >&2
fi
exit "${status}"
