#!/bin/bash

#
# This file is part of Galette (https://galette.eu).
# SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
# SPDX-License-Identifier: GPL-3.0-or-later
#

# Run the OpenID Connect conformance suite against a test instance of Galette.
# See README.md
set -euo pipefail

cd "$(dirname "$0")"

export GALETTE_TESTS=1
export CONFORMANCE_VERSION=release-v5.3.5
export CONFORMANCE_SERVER=https://localhost.emobix.co.uk:8443/
# the suite has a self-signed certificate, and no account is needed
export CONFORMANCE_DEV_MODE=1

WORK="${CONFORMANCE_WORK:-$PWD/../tests-data/conformance}"
rm -rf "$WORK/results"
mkdir -p "$WORK/results"
WORK="$(realpath "$WORK")"

SUITE="$WORK/suite-$CONFORMANCE_VERSION"
if [ ! -d "$SUITE" ]; then
    # only for the script that runs the tests; moved in place once complete
    rm -rf "$SUITE.tmp"
    git clone --quiet --depth 1 --branch "$CONFORMANCE_VERSION" \
        https://gitlab.com/openid/conformance-suite.git "$SUITE.tmp"
    mv "$SUITE.tmp" "$SUITE"
fi
# marked once installed, so that an interrupted installation is started again
if [ ! -f "$WORK/venv/.installed-$CONFORMANCE_VERSION" ]; then
    rm -rf "$WORK/venv"
    python3 -m venv "$WORK/venv"
    "$WORK/venv/bin/pip" install --quiet -r "$SUITE/scripts/requirements.txt"
    touch "$WORK/venv/.installed-$CONFORMANCE_VERSION"
fi

trap 'docker compose logs --no-color > "$WORK/results/suite.log" 2>&1; docker compose down --volumes' EXIT
docker compose up --detach --quiet-pull
php setup.php "$WORK/galette.json"

if [ $# -eq 0 ]; then
    set -- \
        'oidcc-basic-certification-test-plan[server_metadata=discovery][client_registration=static_client]' \
        'oidcc-config-certification-test-plan' \
        'oidcc-rp-initiated-logout-certification-test-plan[response_type=code][client_registration=static_client]'
fi
PLANS=()
for plan in "$@"; do
    PLANS+=("$plan" "$WORK/galette.json")
done

"$WORK/venv/bin/python" "$SUITE/scripts/run-test-plan.py" \
    --verbose \
    --export-dir "$WORK/results" \
    --expected-failures-file "$PWD/expected-failures.json" \
    --expected-skips-file "$PWD/expected-skips.json" \
    "${PLANS[@]}"
