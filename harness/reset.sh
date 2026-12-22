#!/usr/bin/env bash
# Wipe the local Mautic database, reinstall Mautic, install the plugin and load the CRM demo data.
# Run it before browser checks, so no data from earlier work makes them pass or fail by accident.
#
# Usage: harness/reset.sh [--no-seed]
#
# It installs whatever is checked out in the plugin now: switch branches first to review one.
# Defaults fit Mautic's DDEV setup; override with environment variables:
#   MAUTIC_URL             site URL (default: the DDEV primary URL)
#   MAUTIC_ADMIN_PASSWORD  admin password (default: Mautic's DDEV default, Maut1cR0cks!)
#   MAUTIC_DB_HOST, MAUTIC_DB_PORT, MAUTIC_DB_NAME, MAUTIC_DB_USER, MAUTIC_DB_PASSWORD (default: db, 3306, db, db, db)

set -euo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
require_mautic

SEED=1
[[ "${1:-}" == "--no-seed" ]] && SEED=0

SITE_URL="${MAUTIC_URL:-$(mautic_exec 'printf %s "${DDEV_PRIMARY_URL:-}"' 2>/dev/null || true)}"
if [[ -z "${SITE_URL}" ]]; then
    echo "ERROR: set MAUTIC_URL (no DDEV primary URL found)." >&2
    exit 1
fi
ADMIN_PASS="${MAUTIC_ADMIN_PASSWORD:-Maut1cR0cks!}"
DB_ARGS="--db_driver=pdo_mysql --db_host=${MAUTIC_DB_HOST:-db} --db_port=${MAUTIC_DB_PORT:-3306}"
DB_ARGS+=" --db_name=${MAUTIC_DB_NAME:-db} --db_user=${MAUTIC_DB_USER:-db} --db_password=${MAUTIC_DB_PASSWORD:-db}"

echo "=== Reinstalling Mautic at ${SITE_URL} ==="
mautic_exec "php bin/console doctrine:database:drop --force --if-exists"
mautic_exec "php bin/console doctrine:database:create"
mautic_exec "rm -f config/local.php"
mautic_exec "php bin/console mautic:install $(printf '%q' "${SITE_URL}") --force ${DB_ARGS} \
    --admin_firstname=Admin --admin_lastname=User --admin_username=admin \
    --admin_email=admin@mautic.local --admin_password=$(printf '%q' "${ADMIN_PASS}")"

echo ""
echo "=== Enabling the API and the local mailer ==="
# mautic:install rewrites config/local.php, so these settings are lost on every reinstall.
mautic_exec "php ${PLUGIN_REL}/harness/patch-local-config.php"
mautic_exec "rm -rf var/cache"

echo ""
echo "=== Installing the plugin ==="
mautic_exec "php bin/console mautic:plugins:reload"

if [[ ${SEED} -eq 1 ]]; then
    echo ""
    echo "=== Loading demo data ==="
    mautic_exec "php ${PLUGIN_REL}/Tests/Fixtures/seed-preview-data.php"
fi

echo ""
echo "Ready: ${SITE_URL}/s/mautomic/dashboard (login: admin)"
