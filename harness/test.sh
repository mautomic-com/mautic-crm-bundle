#!/usr/bin/env bash
# Run the plugin's PHPUnit tests (unit, then functional).
#
# Usage: harness/test.sh [unit|functional|all] [FILTER]
#   harness/test.sh                     # everything
#   harness/test.sh unit                # unit tests only
#   harness/test.sh all DealModelTest   # everything, filtered
#
# Functional tests use Mautic's test database (from .env.test). After adding or changing an entity,
# clear the cached test schema first: harness/test.sh does it when you pass --fresh as the first argument.

set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
require_mautic

if [[ "${1:-}" == "--fresh" ]]; then
    shift
    echo "Clearing the test cache (cached schema and container)..."
    mautic_exec "rm -rf var/cache/test"
fi

SUITE="${1:-all}"
FILTER="${2:-}"
FILTER_ARG=""
if [[ -n "${FILTER}" ]]; then
    FILTER_ARG="--filter $(printf '%q' "${FILTER}")"
fi

EXIT_CODE=0

run_suite() {
    local name="$1" dir="$2" config="$3"
    [[ -d "${PLUGIN_DIR}/Tests/${dir}" ]] || return 0
    echo "=== ${name} tests ==="
    if mautic_exec "php -d memory_limit=1G bin/phpunit ${config} ${FILTER_ARG} ${PLUGIN_REL}/Tests/${dir}/ --testdox"; then
        echo "${name} tests: PASSED"
    else
        echo "${name} tests: FAILED"
        EXIT_CODE=1
    fi
    echo ""
}

case "${SUITE}" in
    unit) run_suite Unit Unit "" ;;
    # Functional tests need -c app/phpunit.xml.dist, or they fail on a missing KERNEL_CLASS.
    functional) run_suite Functional Functional "-c app/phpunit.xml.dist" ;;
    all)
        run_suite Unit Unit ""
        run_suite Functional Functional "-c app/phpunit.xml.dist"
        ;;
    *)
        echo "Usage: $0 [--fresh] [unit|functional|all] [FILTER]" >&2
        exit 1
        ;;
esac

if [[ ${EXIT_CODE} -eq 0 ]]; then
    echo "ALL TESTS PASSED"
else
    echo "SOME TESTS FAILED"
fi
exit ${EXIT_CODE}
