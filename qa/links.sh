#!/bin/sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Links of every tracked Markdown file (lychee), from the project root: the
# links between the repository's files, their #anchors, and the external
# pages. A link starting with / is taken from the project root, and a link to
# this repository's files on GitHub (blob/master) is checked against the
# checkout, anchors included. Answers are cached for a day in .lycheecache, so
# a second run does not ask the sites again. Extra arguments go to lychee
# (--offline for the repository's own links only). Exits non-zero on any
# broken link. Local only, not CI and not in composer static: a site that is
# down would fail it. Needs lychee (a release binary in ~/.local/bin, or
# cargo install lychee): on PATH, else in ~/.local/bin or ~/.cargo/bin.
set -eu
LYCHEE=
for candidate in lychee "${HOME}/.local/bin/lychee" "${HOME}/.cargo/bin/lychee"; do
	if command -v "${candidate}" >/dev/null 2>&1; then
		LYCHEE=${candidate}
		break
	fi
done
if [ -z "${LYCHEE}" ]; then
	echo "lychee not found: install it (a release binary from https://github.com/lycheeverse/lychee/releases in ~/.local/bin, or cargo install lychee)" >&2
	exit 127
fi
version=$("${LYCHEE}" --version | sed -n 's/^lychee //p')
files=$(git ls-files '*.md' | wc -l | tr -d ' ')
echo "=== lychee ${version}, ${files} Markdown files"
status=0
# the MaxMind license-key page needs a login: it always answers as broken
git ls-files -z '*.md' | xargs -0 "${LYCHEE}" --no-progress --cache \
	--include-fragments --root-dir "${PWD}" \
	--remap "https://github\.com/bilias/rqwatch/blob/master/(.*) file://${PWD}/\$1" \
	--exclude '^https://www\.maxmind\.com/en/accounts/' \
	"$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== lychee: clean"
else
	echo "=== lychee: failed (exit ${status})" >&2
fi
exit "${status}"
