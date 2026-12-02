#!/bin/sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# The GitHub workflow and Dependabot config, from the project root:
# actionlint (syntax, expressions, and the shell in run: steps, checked by
# ShellCheck when it is installed) and zizmor (security: template injection,
# credentials left to later steps, permissions, unpinned actions, the
# Dependabot cooldown). zizmor runs offline: no token, no network, so its
# four online audits (impostor-commit, known-vulnerable-actions,
# ref-confusion, stale-action-refs) are not run here; CI runs zizmor with
# them (ci.yml, job ShellCheck + zizmor). Extra arguments go to zizmor
# (--persona=auditor for its stricter findings). Exits non-zero on any
# finding. The command is local only. Needs actionlint and zizmor (pip
# install --user actionlint-py zizmor; or go install for actionlint, cargo
# install for zizmor): on PATH, else in ~/.local/bin, ~/go/bin or
# ~/.cargo/bin.
set -eu

# the first of the names in $@ that runs, as a path or a command
find_tool() {
	for candidate in "$@"; do
		if command -v "${candidate}" >/dev/null 2>&1; then
			echo "${candidate}"
			return
		fi
	done
}

ACTIONLINT=$(find_tool actionlint "${HOME}/.local/bin/actionlint" "${HOME}/go/bin/actionlint")
ZIZMOR=$(find_tool zizmor "${HOME}/.local/bin/zizmor" "${HOME}/.cargo/bin/zizmor")
if [ -z "${ACTIONLINT}" ] || [ -z "${ZIZMOR}" ]; then
	echo "actionlint or zizmor not found: install them (pip install --user actionlint-py zizmor)" >&2
	exit 127
fi

actionlint_version=$("${ACTIONLINT}" -version | head -n 1)
zizmor_version=$("${ZIZMOR}" --version | sed -n 's/^zizmor //p')

status=0
echo "=== actionlint ${actionlint_version}"
"${ACTIONLINT}" || status=$?
echo "=== zizmor ${zizmor_version}, offline:" \
	"impostor-commit, known-vulnerable-actions, ref-confusion and" \
	"stale-action-refs not run (CI runs them)"
"${ZIZMOR}" --offline --no-progress "$@" .github || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== workflow-lint: clean"
else
	echo "=== workflow-lint: failed (exit ${status})" >&2
fi
exit "${status}"
