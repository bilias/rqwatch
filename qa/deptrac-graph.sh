#!/bin/sh

# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

# Layer graphs (deptrac), from the project root, into deptrac-report/:
# layers.svg has every layer, layers-core.svg hides the entry points
# (Controllers, Api, Console), which use nearly every other layer. An arrow
# is a use between layers, with its count; a red one goes upward, counting
# only those uses: the graphs read qa/deptrac.yaml without its
# skip_violations, which deptrac draws as allowed. Needs Graphviz (dot). It runs on $PHP if set,
# else on the default version's PHP when installed, else on php
# (qa/find-php.sh). Local only (composer deptrac-graph), not CI.
set -eu

. qa/find-php.sh
php_default

if ! command -v dot >/dev/null 2>&1; then
	echo "deptrac-graph: no dot on PATH; install Graphviz (dnf install graphviz)" >&2
	exit 2
fi

mkdir -p deptrac-report
# the copies sit in qa/ next to qa/deptrac.yaml: its paths are relative
all=qa/.deptrac-graph.yaml
core=qa/.deptrac-graph-core.yaml
trap 'rm -f "${all}" "${core}"' EXIT
sed '/^  skip_violations:/,/^  formatters:/{/^  formatters:/!d;}' qa/deptrac.yaml > "${all}"
if grep -q '^  skip_violations:' "${all}"; then
	echo "deptrac-graph: skip_violations not followed by formatters in qa/deptrac.yaml" >&2
	exit 2
fi
printf '%s\n' 'imports:' '  - .deptrac-graph.yaml' 'deptrac:' '  formatters:' \
	'    graphviz:' '      hidden_layers: [Controllers, Api, Console]' > "${core}"

# deptrac exits non-zero on the upward uses; the graph is the output
status=0
for view in layers:"${all}" layers-core:"${core}"; do
	name=${view%%:*}
	config=${view#*:}
	rm -f "deptrac-report/${name}.svg"
	"${PHP}" vendor/bin/deptrac analyse --config-file="${config}" --cache-file=qa/.deptrac.cache --no-progress \
		--formatter=graphviz-image --output="deptrac-report/${name}.svg" >/dev/null || true
	if [ -s "deptrac-report/${name}.svg" ]; then
		echo "=== deptrac-report/${name}.svg"
	else
		status=1
	fi
done
exit "${status}"
