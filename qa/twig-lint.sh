#!/bin/sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# HTML of every tracked template under app/Views (djLint), from the project
# root: orphan tags (an unclosed or stray </div>), a button without a type,
# an interactive element inside another, and the rest of djLint's rules
# except those qa/djlint.toml turns off, each with its reason. Syntax and
# unknown filters are the unit suite's job (every template is compiled).
# Extra arguments go to djLint. Exits non-zero on any finding. Local only,
# not CI. Needs djLint (pipx install djlint, or pip install --user djlint):
# the one on PATH, else ~/.local/bin/djlint, which may not be on PATH.
set -eu
DJLINT=
for candidate in djlint "${HOME}/.local/bin/djlint"; do
	if command -v "${candidate}" >/dev/null 2>&1; then
		DJLINT=${candidate}
		break
	fi
done
if [ -z "${DJLINT}" ]; then
	echo "djlint not found: install it (pipx install djlint, or pip install --user djlint)" >&2
	exit 127
fi
version=$("${DJLINT}" --version | sed -n 's/^djlint, version //p')
files=$(git ls-files 'app/Views/*.twig' | wc -l | tr -d ' ')
echo "=== djLint ${version}, ${files} templates"
status=0
git ls-files -z 'app/Views/*.twig' | xargs -0 "${DJLINT}" --lint --configuration qa/djlint.toml "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== twig-lint: clean"
else
	echo "=== twig-lint: failed (exit ${status})" >&2
fi
exit "${status}"
