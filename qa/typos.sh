#!/bin/sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Spelling of every tracked file (typos), from the project root: code,
# comments, docs, CHANGELOG and release notes. The exceptions, each with its
# reason, are in qa/typos.toml. Extra arguments go to typos (--format brief,
# or --write-changes to fix what it can). Exits non-zero on any finding.
# Local only, not CI. Needs typos (pip install --user typos, or cargo install
# typos-cli): the one on PATH, else ~/.local/bin/typos, else
# ~/.cargo/bin/typos, which may not be on PATH.
set -eu
TYPOS=
for candidate in typos "${HOME}/.local/bin/typos" "${HOME}/.cargo/bin/typos"; do
	if command -v "${candidate}" >/dev/null 2>&1; then
		TYPOS=${candidate}
		break
	fi
done
if [ -z "${TYPOS}" ]; then
	echo "typos not found: install it (pip install --user typos, or cargo install typos-cli)" >&2
	exit 127
fi
version=$("${TYPOS}" --version | sed -n 's/^typos-cli //p')
files=$(git ls-files | wc -l | tr -d ' ')
echo "=== typos ${version}, ${files} files"
status=0
# --force-exclude: qa/typos.toml's exclusions apply to files named on the command line too
git ls-files -z | xargs -0 "${TYPOS}" --force-exclude --config qa/typos.toml "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== typos: clean"
else
	echo "=== typos: failed (exit ${status})" >&2
fi
exit "${status}"
