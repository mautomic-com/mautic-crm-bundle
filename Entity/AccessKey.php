<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\UserBundle\Entity\User;

/**
 * Lets an assistant read the CRM as a person. Only a hash of the key is saved, so nobody can read it here.
 */
class AccessKey
{
    private ?int $id = null;

    private \DateTimeInterface $addedAt;

    private ?\DateTimeInterface $lastUsedAt = null;

    public function __construct(
        private User $user,
        private string $name,
        private string $hash,
        private \DateTimeInterface $expiresAt,
    ) {
        $this->addedAt = new \DateTime();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_access_keys')
            ->setCustomRepositoryClass(AccessKeyRepository::class)
            ->addUniqueConstraint(['hash'], 'mautomic_access_key_uniq');

        $builder->addId();

        $builder->createManyToOne('user', User::class)
            ->addJoinColumn('user_id', 'id', false, false, 'CASCADE')
            ->build();

        $builder->addNamedField('name', 'string', 'name');
        $builder->addNamedField('hash', 'string', 'hash');
        $builder->addNamedField('addedAt', 'datetime', 'added_at');
        $builder->addNamedField('expiresAt', 'datetime', 'expires_at');
        $builder->addNamedField('lastUsedAt', 'datetime', 'last_used_at', true);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getAddedAt(): \DateTimeInterface
    {
        return $this->addedAt;
    }

    public function getExpiresAt(): \DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new \DateTime();
    }

    public function getLastUsedAt(): ?\DateTimeInterface
    {
        return $this->lastUsedAt;
    }
}
