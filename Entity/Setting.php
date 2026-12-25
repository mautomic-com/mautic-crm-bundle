<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * One setting of the CRM. Read and write them through Helper\CrmSettings, which knows their defaults.
 *
 * They are in the database and not in Mautic's configuration file, so a change works at once, without clearing the cache.
 */
class Setting
{
    private ?int $id = null;

    /**
     * @param string $value JSON
     */
    public function __construct(
        private string $name,
        private string $value,
    ) {
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_settings')
            ->setCustomRepositoryClass(SettingRepository::class)
            ->addUniqueConstraint(['name'], 'mautomic_setting_name_uniq');

        $builder->addId();
        $builder->addNamedField('name', 'string', 'name');
        $builder->addNamedField('value', 'text', 'value');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): mixed
    {
        return json_decode($this->value, true, 512, JSON_THROW_ON_ERROR);
    }

    public function setValue(mixed $value): void
    {
        $this->value = json_encode($value, JSON_THROW_ON_ERROR);
    }
}
