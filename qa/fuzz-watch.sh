#!/bin/bash
# one line per target: features, when new code was last reached, how far the log has got
printf '%-20s %8s  %-12s %s\n' target features 'last new at' 'log is at'
for f in fuzz-work/*/fuzz.log; do
	new=$(grep '^NEW' "$f" | tail -n 1 | sed -n 's/.*ft: \([0-9]*\) .* t: \([0-9]*\)s.*/\1 \2s/p')
	last=$(grep -E '^(NEW|REDUCE)' "$f" | tail -n 1 | sed -n 's/.* t: \([0-9]*\)s.*/\1s/p')
	# shellcheck disable=SC2086 # two words on purpose: features and time
	printf '%-20s %8s  %-12s %s\n' "$(basename "$(dirname "$f")")" ${new:-- -} "${last:--}"
done
