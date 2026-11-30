#!/bin/bash
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# How far the fuzz runs have got (qa/fuzz.sh), one line per target, from
# fuzz-work/TARGET/fuzz.log: the features reached, when new code was last
# reached (the last NEW line) and how far the log is (its last line). A
# target is stalled while "last new at" stays and "log is at" goes on; "-"
# is a log without such a line. A log may be an earlier run's: this reads
# what is there. Run from the project root.
# Usage: qa/fuzz-watch.sh        (watch -n 10 qa/fuzz-watch.sh to follow)
set -euo pipefail
shopt -s nullglob

printf '%-20s %8s  %-12s %s\n' target features 'last new at' 'log is at'
for log in fuzz-work/*/fuzz.log; do
	dir=$(dirname "${log}")
	name=$(basename "${dir}")
	new=$(sed -n 's/^NEW .*ft: \([0-9]*\) .* t: \([0-9]*\)s.*/\1 \2s/p' "${log}" | tail -n 1)
	last=$(sed -n 's/^[A-Z]* *run: .* t: \([0-9]*\)s.*/\1s/p' "${log}" | tail -n 1)
	read -r features at <<< "${new:-- -}"
	printf '%-20s %8s  %-12s %s\n' "${name}" "${features}" "${at}" "${last:--}"
done
