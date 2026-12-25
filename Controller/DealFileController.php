<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealFile;
use MauticPlugin\MautomicCrmBundle\Entity\DealFileRepository;
use MauticPlugin\MautomicCrmBundle\Helper\DealFileStorage;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Files of a deal: add, download, delete.
 */
class DealFileController extends CommonController
{
    public const CSRF_TOKEN_ID = 'mautomic_crm_deal_file';

    private DealModel $dealModel;

    private DealFileRepository $files;

    private DealFileStorage $storage;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireDealFileController(DealModel $dealModel, DealFileRepository $files, DealFileStorage $storage, RecordVisibility $visibility): void
    {
        $this->dealModel  = $dealModel;
        $this->files      = $files;
        $this->storage    = $storage;
        $this->visibility = $visibility;
    }

    public function addAction(Request $request, int $dealId): RedirectResponse
    {
        $deal = $this->getEditableDeal($dealId);

        // PHP throws away the whole form, with its token, when it is larger than post_max_size
        if (0 === $request->request->count() && (int) $request->server->get('CONTENT_LENGTH') > 0) {
            return $this->backToDeal($deal, 'mautomic_crm.deal.file.all_too_large', [], FlashBag::LEVEL_ERROR);
        }

        if (!$this->isTokenValid($request)) {
            return $this->backToDeal($deal, 'mautomic_crm.deal.file.expired', [], FlashBag::LEVEL_ERROR);
        }

        $added = [];
        foreach ($request->files->all('files') as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }

            $error = $this->storage->getError($file);
            if (null === $error) {
                try {
                    $added[] = $this->storage->add($deal, $file)->getName();
                } catch (FileException|IOException) {
                    $error = ['mautomic_crm.deal.file.failed', ['%name%' => $file->getClientOriginalName()]];
                }
            }

            if (null !== $error) {
                $this->addFlashMessage($error[0], $error[1], FlashBag::LEVEL_ERROR);
            }
        }

        return [] === $added
            ? $this->redirectToDeal($deal)
            : $this->backToDeal($deal, 'mautomic_crm.deal.file.added', ['%name%' => implode(', ', $added)]);
    }

    public function downloadAction(int $dealId, int $fileId): BinaryFileResponse
    {
        $file = $this->getFile($dealId, $fileId);
        if (!$this->visibility->canOpen('deals', $file->getDeal())) {
            $this->throwAccessDenied();
        }

        $path = $this->storage->getPath($file);
        if (!is_file($path)) {
            throw $this->createNotFoundException();
        }

        // Always saved, never shown by the browser: a document can't act on behalf of the user in Mautic
        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'], false);
        $fallback = preg_replace('/[^\x20-\x7e]|[%\/\\\\]/', '_', $file->getName());
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, str_replace(['/', '\\'], '_', $file->getName()), (string) $fallback));

        return $response;
    }

    public function deleteAction(Request $request, int $dealId, int $fileId): RedirectResponse
    {
        $deal = $this->getEditableDeal($dealId);
        $file = $this->getFile($dealId, $fileId);

        if (!$this->isTokenValid($request)) {
            return $this->backToDeal($deal, 'mautomic_crm.deal.file.expired', [], FlashBag::LEVEL_ERROR);
        }

        $this->storage->delete($file);

        return $this->backToDeal($deal, 'mautomic_crm.deal.file.deleted', ['%name%' => $file->getName()]);
    }

    private function isTokenValid(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'));
    }

    private function getEditableDeal(int $dealId): Deal
    {
        $deal = $this->dealModel->getEntity($dealId);
        if (null === $deal) {
            throw $this->createNotFoundException();
        }

        if (!$this->visibility->canChange('deals', $deal)) {
            $this->throwAccessDenied();
        }

        return $deal;
    }

    private function getFile(int $dealId, int $fileId): DealFile
    {
        return $this->files->findOneBy(['id' => $fileId, 'deal' => $dealId]) ?? throw $this->createNotFoundException();
    }

    private function redirectToDeal(Deal $deal): RedirectResponse
    {
        return $this->redirectToRoute('mautic_mautomic_crm_deal_action', ['objectAction' => 'view', 'objectId' => $deal->getId()]);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function backToDeal(Deal $deal, string $message, array $parameters = [], string $level = FlashBag::LEVEL_NOTICE): RedirectResponse
    {
        $this->addFlashMessage($message, $parameters, $level);

        return $this->redirectToDeal($deal);
    }
}
