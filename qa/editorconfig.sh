#!/bin/sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Whitespace of every tracked file against .editorconfig (editorconfig-checker),
# from the project root: tabs where the file type uses them, LF, a final
# newline, no trailing whitespace. A line without tabs may start with one
# space (block comment text); after tabs, spaces only align. Not checked, in
# qa/editorconfig-checker.json: copies kept as upstream (Chart.js, the Chart
# model) and byte-exact test data (fuzz seeds, fixtures, mails), plus
# composer.lock and LICENSE. Extra arguments go to the checker. Exits non-zero
# on any finding. Local only, not CI. Needs editorconfig-checker (pip install
# --user editorconfig-checker gives "ec"; go install gives
# "editorconfig-checker"): on PATH, else in ~/.local/bin or ~/go/bin.
set -eu
EC=
for candidate in editorconfig-checker ec "${HOME}/.local/bin/editorconfig-checker" \
	"${HOME}/.local/bin/ec" "${HOME}/go/bin/editorconfig-checker"; do
	if command -v "${candidate}" >/dev/null 2>&1; then
		EC=${candidate}
		break
	fi
done
if [ -z "${EC}" ]; then
	echo "editorconfig-checker not found: install it (pip install --user editorconfig-checker)" >&2
	exit 127
fi
version=$("${EC}" -version)
files=$(git ls-files | wc -l | tr -d ' ')
echo "=== editorconfig-checker ${version}, ${files} files"
status=0
git ls-files -z | xargs -0 "${EC}" -config qa/editorconfig-checker.json "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== editorconfig-checker: clean"
else
	echo "=== editorconfig-checker: failed (exit ${status})" >&2
fi
exit "${status}"
