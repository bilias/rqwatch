# shellcheck shell=sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# The target PHP version of every Psalm run (qa/psalm.sh, qa/psalm-taint.sh,
# qa/taint-selftest.sh), for --php-version; sourced, not run, from the project
# root. Sets $target to QA_TARGET=X.Y, or else to phpVersion in qa/psalm.xml.

if [ -n "${QA_TARGET:-}" ]; then
	case ${QA_TARGET} in
		[0-9]*.[0-9]*) ;;
		*) echo "${0##*/}: QA_TARGET is not a version: ${QA_TARGET}" >&2; exit 2 ;;
	esac
	target=${QA_TARGET}
else
	target=$(sed -n 's/^\tphpVersion="\([0-9.]*\)"$/\1/p' qa/psalm.xml)
	if [ -z "${target}" ]; then
		echo "${0##*/}: no phpVersion in qa/psalm.xml" >&2
		exit 2
	fi
fi
