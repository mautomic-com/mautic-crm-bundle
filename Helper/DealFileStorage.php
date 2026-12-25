<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealFile;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Keeps the files of deals on disk, one folder per deal, outside Mautic's public media folder.
 *
 * Files have a random name without an extension, so a web server that reaches them by mistake can't run them.
 */
class DealFileStorage
{
    /** Servers and browsers run these, so the settings don't accept them at all */
    public const FORBIDDEN_TYPES = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps', 'inc', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'asp', 'aspx', 'jsp', 'jspx',
        'htaccess', 'exe', 'com', 'bat', 'cmd', 'msi', 'scr', 'vbs', 'ps1', 'jar', 'js', 'mjs', 'html', 'htm', 'xhtml', 'shtml', 'svg', 'swf',
    ];

    public function __construct(
        private readonly CoreParametersHelper $parameters,
        private readonly CrmSettings $settings,
        private readonly EntityManagerInterface $em,
        private readonly UserHelper $userHelper,
    ) {
    }

    /**
     * Why this file can't be added, as a message to translate, or null when it can.
     *
     * @return array{string, array<string, string>}|null
     */
    public function getError(UploadedFile $file): ?array
    {
        $name  = $file->getClientOriginalName();
        $limit = $this->settings->getMaxFileSize();

        if (\in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($file->isValid() && $file->getSize() > $limit)) {
            return ['mautomic_crm.deal.file.too_large', ['%name%' => $name, '%size%' => self::formatSize($limit)]];
        }

        if (!$file->isValid()) {
            return ['mautomic_crm.deal.file.failed', ['%name%' => $name]];
        }

        $type = strtolower($file->getClientOriginalExtension());
        if (!\in_array($type, $this->settings->getFileTypes(), true) || \in_array($type, self::FORBIDDEN_TYPES, true)) {
            return ['mautomic_crm.deal.file.type_not_allowed', ['%name%' => $name, '%types%' => implode(', ', $this->settings->getFileTypes())]];
        }

        return null;
    }

    public function add(Deal $deal, UploadedFile $file): DealFile
    {
        $size   = (int) $file->getSize();
        $stored = bin2hex(random_bytes(20));
        $file->move($this->getFolder((int) $deal->getId()), $stored);

        // The name is a column of 191 characters; keep the end, which has the extension
        $record = new DealFile($deal, mb_substr($file->getClientOriginalName(), -191), $stored, $size, new \DateTime(), $this->userHelper->getUser());
        $this->em->persist($record);
        $this->em->flush();

        return $record;
    }

    public function getPath(DealFile $file): string
    {
        return $this->getFolder((int) $file->getDeal()->getId()).'/'.$file->getStored();
    }

    public function delete(DealFile $file): void
    {
        $path = $this->getPath($file);
        $this->em->remove($file);
        $this->em->flush();
        (new Filesystem())->remove($path);
    }

    public function deleteOfDeal(int $dealId): void
    {
        if ($dealId > 0) {
            (new Filesystem())->remove($this->getFolder($dealId));
        }
    }

    public static function formatSize(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 * 1024 => str_replace('.0', '', number_format($bytes / 1024 / 1024, 1, '.', '')).' MB',
            $bytes >= 1024        => round($bytes / 1024).' KB',
            default               => $bytes.' B',
        };
    }

    private function getFolder(int $dealId): string
    {
        return rtrim((string) $this->parameters->get('mautomic_crm_files_dir'), '/').'/'.$dealId;
    }
}
