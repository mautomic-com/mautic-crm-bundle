<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<Setting>
 */
class SettingRepository extends CommonRepository
{
    public function getTableAlias(): string
    {
        return 'cs';
    }

    /**
     * @return array<string, mixed> name => value, without settings nobody has changed
     */
    public function getValues(): array
    {
        $values = [];
        foreach ($this->findAll() as $setting) {
            $values[$setting->getName()] = $setting->getValue();
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function saveValues(array $values): void
    {
        foreach ($values as $name => $value) {
            $setting = $this->findOneBy(['name' => $name]) ?? new Setting($name, 'null');
            $setting->setValue($value);
            $this->getEntityManager()->persist($setting);
        }

        $this->getEntityManager()->flush();
    }
}
