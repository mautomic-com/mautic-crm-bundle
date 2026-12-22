#!/usr/bin/env bash
# Structural checks: the plugin follows the Mautic patterns described in docs/architecture.md.
# Needs no Mautic installation, so CI runs it as is.
#
# Usage: harness/check-architecture.sh

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

EXIT_CODE=0
fail() {
    echo "FAIL: $1"
    EXIT_CODE=1
}

grep -q 'extends PluginBundleBase' MautomicCrmBundle.php \
    || fail "MautomicCrmBundle.php must extend Mautic\\PluginBundle\\Bundle\\PluginBundleBase."
grep -q '"type": "mautic-plugin"' composer.json \
    || fail "composer.json \"type\" must be \"mautic-plugin\"."
[[ -f Config/config.php ]] || fail "Config/config.php is missing (routes, menu, API routes)."
[[ -f Config/services.php ]] || fail "Config/services.php is missing (Symfony DI)."
[[ -f DependencyInjection/MautomicCrmExtension.php ]] \
    || fail "DependencyInjection/MautomicCrmExtension.php is missing: without it Mautic never loads Config/services.php and no service exists."
[[ -f Translations/en_US/messages.ini ]] || fail "Translations/en_US/messages.ini is missing."

for file in Entity/*.php; do
    case "${file}" in *Repository.php) continue ;; esac
    grep -q 'function loadMetadata' "${file}" \
        || fail "${file}: add public static function loadMetadata(ORM\\ClassMetadata \$metadata): void using ClassMetadataBuilder (no ORM attributes)."
    grep -q "setTable('mautomic_" "${file}" \
        || fail "${file}: loadMetadata() must call \$builder->setTable('mautomic_...'); every plugin table starts with mautomic_."
done

for file in Entity/*Repository.php; do
    grep -q 'extends CommonRepository' "${file}" \
        || fail "${file}: must extend Mautic\\CoreBundle\\Entity\\CommonRepository."
    grep -q 'function getTableAlias' "${file}" \
        || fail "${file}: must implement getTableAlias(): string."
done

for file in Model/*Model.php; do
    entity="$(basename "${file}" Model.php)"
    # Only entity models must be FormModels; ForecastModel, for one, is a read-only query service.
    [[ -f "Entity/${entity}.php" ]] || continue
    grep -q 'extends FormModel' "${file}" \
        || fail "${file}: an entity model must extend Mautic\\CoreBundle\\Model\\FormModel."
    grep -q 'function getPermissionBase' "${file}" \
        || fail "${file}: must implement getPermissionBase(): string (mautomic_crm:<group>)."
done

grep -q 'extends AbstractPermissions' Security/Permissions/MautomicCrmPermissions.php 2>/dev/null \
    || fail "Security/Permissions/MautomicCrmPermissions.php must exist and extend Mautic\\CoreBundle\\Security\\Permissions\\AbstractPermissions."

if [[ ${EXIT_CODE} -eq 0 ]]; then
    echo "All architecture checks passed"
fi
exit ${EXIT_CODE}
