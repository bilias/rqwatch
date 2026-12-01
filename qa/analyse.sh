#!/bin/sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Runs PHPStan and Psalm (qa/phpstan.sh, qa/psalm.sh) once per target PHP
# version, as CI does. The target is configuration (QA_TARGET): each runs on
# the target's own PHP when installed, else on php (qa/find-php.sh), so a
# version need not be installed. QA_ANALYSE_PHP lists the
# versions, default "8.3 8.4 8.5" (keep in sync with the matrix in ci.yml;
# 8.3 is unsupported and untested but still runs, so it is still analysed).
# Every version runs even if one fails; the exit status says if any did.
# Run from the project root.
set -u

trap 'exit 130' INT TERM

status=0
for v in ${QA_ANALYSE_PHP:-8.3 8.4 8.5}; do
	case ${v} in
		[0-9]*.[0-9]*) ;;
		*) echo "analyse: not a version: ${v}" >&2; exit 2 ;;
	esac
	QA_TARGET="${v}" sh qa/phpstan.sh || status=1
	QA_TARGET="${v}" sh qa/psalm.sh || status=1
done
exit "${status}"
