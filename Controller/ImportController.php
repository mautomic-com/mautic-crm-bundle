<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use MauticPlugin\MautomicCrmBundle\Entity\DealRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Import;
use MauticPlugin\MautomicCrmBundle\Entity\ImportRepository;
use MauticPlugin\MautomicCrmBundle\Entity\PipelineRepository;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Helper\DealFileStorage;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Import\ImportException;
use MauticPlugin\MautomicCrmBundle\Import\ImportOptions;
use MauticPlugin\MautomicCrmBundle\Import\ImportRunner;
use MauticPlugin\MautomicCrmBundle\Import\Records;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Import of deals, tasks and notes: upload, preview, import, report.
 */
class ImportController extends CommonController
{
    public const CSRF_TOKEN_ID = 'mautomic_crm_import';

    /** One request saves rows for this long; the page asks again until all are done. */
    private const SECONDS = 4;

    private const LATEST = 10;

    /** Rows to look for an example of every column */
    private const EXAMPLE_ROWS = 50;

    private ImportRunner $runner;

    private ImportRepository $imports;

    private Records $records;

    private PipelineRepository $pipelines;

    private UserRepository $users;

    private DealRepository $deals;

    private CrmSettings $settings;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireImportController(
        ImportRunner $runner,
        ImportRepository $imports,
        Records $records,
        PipelineRepository $pipelines,
        UserRepository $users,
        DealRepository $deals,
        CrmSettings $settings,
        RecordVisibility $visibility,
    ): void {
        $this->runner        = $runner;
        $this->imports       = $imports;
        $this->records       = $records;
        $this->pipelines     = $pipelines;
        $this->users         = $users;
        $this->deals = $deals;
        $this->settings      = $settings;
        $this->visibility    = $visibility;
    }

    public function indexAction(Request $request, string $type): Response
    {
        $this->checkAccess($type);

        $isHubSpot = $request->query->getBoolean('hubspot');
        if ($isHubSpot && !$this->security->isGranted('mautomic_crm:settings:edit')) {
            $this->throwAccessDenied();
        }
        if ($request->isMethod('POST')) {
            return $this->upload($request, $type, $isHubSpot);
        }

        return $this->delegateView([
            'viewParameters' => [
                'type'      => $type,
                'isHubSpot' => $isHubSpot,
                'fields'    => $this->runner->getImporter($type)->getFields($isHubSpot),
                'maxSize'   => DealFileStorage::formatSize((int) UploadedFile::getMaxFilesize()),
                'imports'   => array_filter($this->imports->findLatest((int) $this->user->getId(), self::LATEST), static fn (Import $import): bool => $type === $import->getType()),
            ],
            'contentTemplate' => '@MautomicCrm/Import/index.html.twig',
            'passthroughVars' => [
                'activeLink'    => $this->getActiveLink($type),
                'mauticContent' => 'mautomic_crm_import',
                'route'         => $this->generateUrl('mautic_mautomic_crm_import_index', ['type' => $type] + ($isHubSpot ? ['hubspot' => 1] : [])),
            ],
        ]);
    }

    /**
     * Before the import: the preview. During it: the progress. After it: the report.
     */
    public function viewAction(Request $request, int $importId): Response
    {
        $import = $this->getImport($importId);

        if ($request->isMethod('POST') && Import::STATUS_NEW === $import->getStatus()) {
            if (!$this->isTokenValid($request)) {
                return $this->back($import, 'mautomic_crm.import.expired');
            }

            if ('import' === $request->request->get('task')) {
                if ($import->getOptions()->isHubSpot) {
                    // Step 2 of the move shows them
                    $import->setOptions($import->getOptions()->with(['people' => $this->runner->preview($import)->people]));
                }
                \assert($this->user instanceof User);
                $import->setAddedBy($this->user);
                $this->imports->saveEntity($import);
                $this->imports->start($import);
            } else {
                $this->saveOptions($request, $import);
            }

            return $this->back($import);
        }

        $parameters = ['import' => $import, 'options' => $import->getOptions()];
        if (Import::STATUS_NEW === $import->getStatus()) {
            try {
                $parameters += $this->getPreviewParameters($import);
            } catch (ImportException $e) {
                $this->addFlashMessage($this->translator->trans($e->getMessage(), $e->parameters), [], FlashBag::LEVEL_ERROR, null);

                return $this->redirectToRoute('mautic_mautomic_crm_import_index', ['type' => $import->getType()]);
            }
        } else {
            $parameters['hasSkippedFile'] = $this->runner->hasSkippedFile($import);
        }

        return $this->delegateView([
            'viewParameters'  => $parameters,
            'contentTemplate' => Import::STATUS_NEW === $import->getStatus() ? '@MautomicCrm/Import/preview.html.twig' : '@MautomicCrm/Import/result.html.twig',
            'passthroughVars' => [
                'activeLink'    => $this->getActiveLink($import->getType()),
                'mauticContent' => 'mautomic_crm_import',
                'route'         => $this->generateUrl('mautic_mautomic_crm_import_file', ['importId' => $importId]),
            ],
        ]);
    }

    /**
     * Imports some rows. The page calls it again and again; without the page the command mautomic:import does the same.
     * Only for whoever started the import, as the records are theirs. Others see how far it is.
     */
    public function runAction(Request $request, int $importId): JsonResponse
    {
        $import = $this->getImport($importId);
        if (!$this->isTokenValid($request)) {
            return new JsonResponse(['error' => $this->translator->trans('mautomic_crm.import.expired', [], 'flashes')], Response::HTTP_FORBIDDEN);
        }

        $isRun = false;
        if (Import::STATUS_RUNNING === $import->getStatus() && $import->getAddedBy() === (int) $this->user->getId()) {
            try {
                $isRun = $this->runner->run($import, self::SECONDS);
            } catch (ImportException $e) {
                return new JsonResponse(['error' => $this->translator->trans($e->getMessage(), $e->parameters)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $import = $this->imports->reload($importId) ?? throw $this->createNotFoundException();
        }

        return new JsonResponse([
            'isRun'     => $isRun,
            'done'      => Import::STATUS_DONE === $import->getStatus(),
            'processed' => $import->getProcessed(),
            'total'     => $import->getTotal(),
        ]);
    }

    public function skippedAction(int $importId): Response
    {
        $import = $this->getImport($importId);
        $name   = pathinfo($import->getName(), PATHINFO_FILENAME).'-'.$this->translator->trans('mautomic_crm.import.skipped_file').'.csv';
        $header = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, str_replace(['/', '\\'], '_', $name), (string) preg_replace('/[^\x20-\x7e]|[%\/\\\\]/', '_', $name));

        if (Import::STATUS_NEW === $import->getStatus()) {
            $response = new StreamedResponse(function () use ($import): void {
                $output = fopen('php://output', 'w');
                if (false !== $output) {
                    $this->runner->preview($import, $output);
                    fclose($output);
                }
            });
        } elseif ($this->runner->hasSkippedFile($import)) {
            $response = new BinaryFileResponse($this->runner->getSkippedPath($import), public: false);
        } else {
            throw $this->createNotFoundException();
        }

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $header);

        return $response;
    }

    public function deleteAction(Request $request, int $importId): RedirectResponse
    {
        $import = $this->getImport($importId);
        if (!$this->isTokenValid($request)) {
            return $this->back($import, 'mautomic_crm.import.expired');
        }

        $this->runner->delete($import);

        return $import->getOptions()->isHubSpot
            ? $this->redirectToRoute('mautic_mautomic_crm_hubspot')
            : $this->redirectToRoute('mautic_mautomic_crm_import_index', ['type' => $import->getType()]);
    }

    private function upload(Request $request, string $type, bool $isHubSpot): RedirectResponse
    {
        $route  = ['type' => $type] + ($isHubSpot ? ['hubspot' => 1] : []);
        $upload = $request->files->get('file');
        $user   = $this->user;
        try {
            // PHP throws away the whole form, with its token, when it is larger than post_max_size
            if ((0 === $request->request->count() && (int) $request->server->get('CONTENT_LENGTH') > 0) || ($upload instanceof UploadedFile && UPLOAD_ERR_INI_SIZE === $upload->getError())) {
                throw new ImportException('mautomic_crm.import.error.too_large', ['%size%' => DealFileStorage::formatSize((int) UploadedFile::getMaxFilesize())]);
            }
            if (!$this->isTokenValid($request)) {
                $this->addFlashMessage('mautomic_crm.import.expired', [], FlashBag::LEVEL_ERROR);

                return $this->redirectToRoute('mautic_mautomic_crm_import_index', $route);
            }
            if (!$upload instanceof UploadedFile || !$upload->isValid() || !$user instanceof User) {
                throw new ImportException('mautomic_crm.import.error.no_file');
            }

            $import = $this->runner->add($type, $upload, new ImportOptions(
                pipeline: $this->pipelines->getDefaultPipeline()?->getId(),
                currency: $this->deals->getUsualCurrency() ?? '',
                stages: $this->settings->getImportStages(),
                users: $this->settings->getImportUsers(),
                isHubSpot: $isHubSpot,
                timeZone: $user->getTimezone() ?: $this->coreParametersHelper->getDefaultTimezone(),
            ), $user);
        } catch (ImportException $e) {
            $this->addFlashMessage($this->translator->trans($e->getMessage(), $e->parameters), [], FlashBag::LEVEL_ERROR, null);

            return $this->redirectToRoute('mautic_mautomic_crm_import_index', $route);
        }

        return $this->back($import);
    }

    private function saveOptions(Request $request, Import $import): void
    {
        $post    = $request->request;
        $options = $import->getOptions();
        $known   = $this->runner->getImporter($import->getType())->getFields($options->isHubSpot);
        $mapping = array_filter($post->all('mapping'), static fn (mixed $field): bool => is_string($field) && isset($known[$field]));
        $choices = ['stages' => $options->stages, 'users' => $options->users];
        foreach (array_keys($choices) as $kind) {
            foreach ($post->all($kind) as $choice) {
                if (!is_array($choice) || !is_string($choice['name'] ?? null) || !is_string($choice['id'] ?? null)) {
                    continue;
                }

                $key = ImportOptions::key($choice['name']);
                if (ctype_digit($choice['id'])) {
                    $choices[$kind][$key] = (int) $choice['id'];
                } else {
                    unset($choices[$kind][$key]);
                }
            }
        }

        $import->setOptions($options->with([
            // The same field twice makes no sense, the first column has it
            'mapping'    => array_unique($mapping),
            'pipeline'   => $post->getInt('pipeline') ?: $options->pipeline,
            'currency'   => mb_substr(strtoupper(trim($post->getString('currency', (string) $options->currency))), 0, 3),
            'isDayFirst' => 'month' !== $post->get('dates'),
            'timeZone'   => in_array($post->get('timeZone'), $this->getTimeZones($options), true) ? $post->get('timeZone') : $options->timeZone,
        ] + $choices));
        $this->imports->saveEntity($import);

        // The next file has the same names
        $this->settings->save([CrmSettings::IMPORT_STAGES => $choices['stages'], CrmSettings::IMPORT_USERS => $choices['users']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getPreviewParameters(Import $import): array
    {
        $file     = $this->runner->getFile($import);
        $importer = $this->runner->getImporter($import->getType());
        $fields   = $importer->getFields($import->getOptions()->isHubSpot);
        $examples = [];
        $read     = 0;
        foreach ($file->read() as ['values' => $values]) {
            foreach ($values as $column => $value) {
                if ('' !== $value) {
                    $examples[$column] ??= $value;
                }
            }
            if (++$read >= self::EXAMPLE_ROWS) {
                break;
            }
        }

        $users = [];
        foreach ($this->users->findBy(['isPublished' => true]) as $user) {
            $users[(int) $user->getId()] = (string) $user->getName();
        }
        asort($users, SORT_NATURAL | SORT_FLAG_CASE);

        $missing = array_diff($importer->getRequiredFields(), $import->getOptions()->mapping);

        return [
            'preview'   => $this->runner->preview($import),
            'headers'   => $file->getHeaders(),
            'examples'  => $examples,
            'fields'    => $fields,
            'missing'   => array_intersect_key($fields, array_flip($missing)),
            'hasId'     => [] !== array_intersect(['external_id', 'id'], $import->getOptions()->mapping),
            'stages'    => 'deals' === $import->getType() ? $this->records->getStages() : [],
            'pipelines' => 'deals' === $import->getType() ? $this->pipelines->getChoices() : [],
            'users'     => $users,
            'timeZones' => $this->getTimeZones($import->getOptions()),
        ];
    }

    /**
     * @return string[] also the zone of the user when it has an old name
     */
    private function getTimeZones(ImportOptions $options): array
    {
        return array_values(array_unique([...\DateTimeZone::listIdentifiers(), $options->getTimeZone()->getName()]));
    }

    private function getImport(int $importId): Import
    {
        $import = $this->imports->find($importId) ?? throw $this->createNotFoundException();
        $isShared = $import->getOptions()->isHubSpot && $this->security->isGranted('mautomic_crm:settings:edit');
        if ($import->getAddedBy() !== (int) $this->user->getId() && !$this->user->isAdmin() && !$isShared) {
            $this->throwAccessDenied();
        }
        $this->checkAccess($import->getType());

        return $import;
    }

    private function checkAccess(string $type): void
    {
        if (!$this->visibility->canCreate($type)) {
            $this->throwAccessDenied();
        }
    }

    private function isTokenValid(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'));
    }

    private function back(Import $import, ?string $error = null): RedirectResponse
    {
        if (null !== $error) {
            $this->addFlashMessage($error, [], FlashBag::LEVEL_ERROR);
        }

        return $this->redirectToRoute('mautic_mautomic_crm_import_file', ['importId' => $import->getId()]);
    }

    private function getActiveLink(string $type): string
    {
        return 'tasks' === $type ? '#mautic_mautomic_crm_task_index' : '#mautic_mautomic_crm_deal_index';
    }
}
