<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use MauticPlugin\MautomicCrmBundle\Entity\SettingRepository;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Settings of the CRM with their defaults.
 */
final class CrmSettings implements ResetInterface
{
    public const FILE_TYPES    = 'file_types';
    public const FILE_MAX_SIZE = 'file_max_size';

    /** Whether AI assistants may read the CRM with a key of a person */
    public const ASSISTANT = 'assistant';

    /** What people chose in imports for names that aren't in Mautic: name in small letters => ID, 0 is nobody */
    public const IMPORT_USERS  = 'import_users';
    public const IMPORT_STAGES = 'import_stages';

    /** Apps for signing in to mailboxes, see Mail\OAuth\Apps */
    public const MAIL_APPS = 'mail_apps';

    private const DEFAULTS = [
        self::FILE_TYPES    => ['pdf', 'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'csv', 'ppt', 'pptx', 'odp', 'txt', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'zip', 'eml', 'msg'],
        self::FILE_MAX_SIZE => 10,
        self::ASSISTANT     => false,
        self::IMPORT_USERS  => [],
        self::IMPORT_STAGES => [],
        self::MAIL_APPS     => [],
    ];

    /** @var array<string, mixed>|null */
    private ?array $values = null;

    public function __construct(
        private readonly SettingRepository $repository,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values ??= $this->repository->getValues() + self::DEFAULTS;
    }

    /**
     * @param array<string, mixed> $values only the ones to change
     */
    public function save(array $values): void
    {
        $this->repository->saveValues(array_intersect_key($values, self::DEFAULTS));
        $this->values = null;
    }

    public function isAssistantOn(): bool
    {
        return (bool) $this->all()[self::ASSISTANT];
    }

    /**
     * @return array<array-key, int>
     */
    public function getImportUsers(): array
    {
        return array_map(intval(...), (array) $this->all()[self::IMPORT_USERS]);
    }

    /**
     * @return array<array-key, int>
     */
    public function getImportStages(): array
    {
        return array_map(intval(...), (array) $this->all()[self::IMPORT_STAGES]);
    }

    /**
     * @return array<string, array{id: string, secret: string, tenant: string}> provider => app, with the secret encrypted
     */
    public function getMailApps(): array
    {
        return (array) $this->all()[self::MAIL_APPS];
    }

    /**
     * @return string[] extensions in small letters, without a dot
     */
    public function getFileTypes(): array
    {
        return array_map(strval(...), (array) $this->all()[self::FILE_TYPES]);
    }

    /**
     * The largest file in bytes: the setting, or the limit of the server when it is lower.
     */
    public function getMaxFileSize(): int
    {
        return (int) min((int) $this->all()[self::FILE_MAX_SIZE] * 1024 * 1024, UploadedFile::getMaxFilesize());
    }

    public function reset(): void
    {
        $this->values = null;
    }
}
