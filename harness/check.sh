#!/usr/bin/env bash
# Everything CI checks, run locally: architecture, PHPStan + CS, unit + functional tests.
#
# Usage: harness/check.sh

set -uo pipefail
DIR="$(dirname "${BASH_SOURCE[0]}")"
EXIT_CODE=0

for step in check-architecture.sh lint.sh test.sh; do
    echo "################ ${step}"
    "${DIR}/${step}" || EXIT_CODE=1
    echo ""
done

if [[ ${EXIT_CODE} -eq 0 ]]; then
    echo "ALL CHECKS PASSED"
else
    echo "SOME CHECKS FAILED"
fi
exit ${EXIT_CODE}
