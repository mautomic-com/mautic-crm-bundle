#!/usr/bin/env bash
# Static analysis and coding standards for the plugin only, with Mautic's own configuration.
#
# Usage: harness/lint.sh [--fix]
#   harness/lint.sh         # PHPStan (level 6) + PHP CS Fixer dry run
#   harness/lint.sh --fix   # PHPStan + apply the CS fixes

set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
require_mautic

EXIT_CODE=0

echo "=== PHPStan (level 6) ==="
ensure_test_container
# The plugin's phpstan.neon includes Mautic's and ignores baseline entries that can't match when only the plugin is analysed.
if mautic_exec "php -d memory_limit=1G bin/phpstan analyse -c ${PLUGIN_REL}/phpstan.neon ${PLUGIN_REL} --no-progress"; then
    echo "PHPStan: PASSED"
else
    echo "PHPStan: FAILED"
    echo "If it says the container XML does not exist, run: rm -rf var/cache/test (in the Mautic root) and retry."
    EXIT_CODE=1
fi
echo ""

if [[ "${1:-}" == "--fix" ]]; then
    echo "=== PHP CS Fixer (fix) ==="
    mautic_exec "bin/php-cs-fixer fix ${PLUGIN_REL} --config=.php-cs-fixer.php" || EXIT_CODE=1
else
    echo "=== PHP CS Fixer (dry run) ==="
    if mautic_exec "bin/php-cs-fixer fix ${PLUGIN_REL} --dry-run --diff --config=.php-cs-fixer.php --using-cache=no"; then
        echo "CS: PASSED"
    else
        echo "CS: FAILED (run harness/lint.sh --fix)"
        EXIT_CODE=1
    fi
fi
echo ""

if [[ ${EXIT_CODE} -eq 0 ]]; then
    echo "ALL LINT CHECKS PASSED"
else
    echo "SOME LINT CHECKS FAILED"
fi
exit ${EXIT_CODE}
