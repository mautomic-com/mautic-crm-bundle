<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\AccessKey;
use MauticPlugin\MautomicCrmBundle\Entity\AccessKeyRepository;

/**
 * Personal keys for assistants. They open nothing but the address for assistants.
 */
final class AccessKeys
{
    /** How long a key can work, in days */
    public const LIFETIMES = [30, 90, 365];

    /** Shows what the key is for when somebody finds it, also to tools that look for lost secrets */
    private const PREFIX = 'mautomic_crm_';

    public function __construct(
        private readonly AccessKeyRepository $repository,
    ) {
    }

    /**
     * @return string the key, which can't be read again
     */
    public function create(User $user, string $name, int $days): string
    {
        $key = self::PREFIX.bin2hex(random_bytes(32));
        $this->repository->saveEntity(new AccessKey($user, $name, self::hash($key), new \DateTime("+{$days} days")));

        return $key;
    }

    /**
     * @return AccessKey|null null when the key is wrong, too old, or of a user who can't log in any more
     */
    public function find(string $key): ?AccessKey
    {
        $found = str_starts_with($key, self::PREFIX) ? $this->repository->findOneBy(['hash' => self::hash($key)]) : null;

        return null !== $found && !$found->isExpired() && $found->getUser()->isPublished() ? $found : null;
    }

    /**
     * The key is long and random, so it needs no slow hash like a password.
     */
    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
