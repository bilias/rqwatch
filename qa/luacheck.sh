#!/bin/sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# The Rspamd Lua rules of every tracked .lua file (luacheck), from the project
# root: the contrib rules (contrib/rspamd/lua.local.d) and the e2e fixture.
# It finds an undefined or misspelt variable, an unused one, a variable
# shadowed or set and never read, unreachable code; settings in
# qa/luacheckrc. Extra arguments go to luacheck. Exits non-zero on any
# finding. Local only, not CI.
# It runs a native luacheck that starts (the distribution's lua-check or
# luacheck package, or luarocks install --local luacheck: on PATH, else in
# ~/.luarocks/bin or ~/.local/bin). Lua 5.5 cannot load luacheck 1.2.0 (it
# assigns to a for loop's variable, read-only since 5.5), and Fedora 45 has
# no other Lua interpreter: without a native one that starts it runs
# luacheck's own image ($IMAGE, Lua 5.4) with Podman, on a copy of the files
# mounted read-only, so the checkout keeps its SELinux labels.
set -eu
IMAGE=ghcr.io/lunarmodules/luacheck:v1.2.0

LUACHECK=
for candidate in luacheck "${HOME}/.luarocks/bin/luacheck" "${HOME}/.local/bin/luacheck"; do
	if command -v "${candidate}" >/dev/null 2>&1 && "${candidate}" --version >/dev/null 2>&1; then
		LUACHECK=${candidate}
		break
	fi
done

files=$(git ls-files '*.lua' | wc -l | tr -d ' ')
status=0
if [ -n "${LUACHECK}" ]; then
	version=$("${LUACHECK}" --version | sed -n 's/^Luacheck: //p')
	echo "=== luacheck ${version}, ${files} files"
	git ls-files -z '*.lua' | xargs -0 "${LUACHECK}" --config qa/luacheckrc --codes "$@" || status=$?
elif command -v podman >/dev/null 2>&1; then
	copy=$(mktemp -d)
	trap 'rm -rf "${copy}"' EXIT
	git ls-files -z '*.lua' | tar -cf - --null -T - | tar -xf - -C "${copy}"
	# the settings from disk: untracked too, when they are being changed
	mkdir -p "${copy}/qa"
	cp qa/luacheckrc "${copy}/qa/"
	echo "=== luacheck ${IMAGE##*:} (container ${IMAGE}), ${files} files"
	git ls-files -z '*.lua' | xargs -0 podman run --rm -v "${copy}:/data:ro,Z" "${IMAGE}" \
		--config qa/luacheckrc --codes "$@" || status=$?
else
	echo "no luacheck that starts, and no podman: install luacheck for Lua 5.4 or older," \
		"or podman to run ${IMAGE}" >&2
	exit 127
fi
if [ "${status}" -eq 0 ]; then
	echo "=== luacheck: clean"
else
	echo "=== luacheck: failed (exit ${status})" >&2
fi
exit "${status}"
