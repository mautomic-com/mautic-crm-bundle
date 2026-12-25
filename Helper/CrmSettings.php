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

    private const DEFAULTS = [
        self::FILE_TYPES    => ['pdf', 'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'csv', 'ppt', 'pptx', 'odp', 'txt', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'zip', 'eml', 'msg'],
        self::FILE_MAX_SIZE => 10,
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
