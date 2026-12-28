<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\UserBundle\Entity\UserRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Import;
use MauticPlugin\MautomicCrmBundle\Entity\ImportRepository;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Import\ImportOptions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * "Move from HubSpot": deals, people, tasks and notes in the right order, and how far each of them is.
 */
class HubSpotController extends CommonController
{
    private ImportRepository $imports;

    private CrmSettings $settings;

    private UserRepository $users;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireHubSpotController(ImportRepository $imports, CrmSettings $settings, UserRepository $users, RecordVisibility $visibility): void
    {
        $this->imports    = $imports;
        $this->settings   = $settings;
        $this->users      = $users;
        $this->visibility = $visibility;
    }

    public function indexAction(Request $request): Response
    {
        if (!$this->security->isGranted('mautomic_crm:settings:edit')) {
            $this->throwAccessDenied();
        }

        $users = [];
        foreach ($this->users->findBy(['isPublished' => true]) as $user) {
            $users[(int) $user->getId()] = (string) $user->getName();
        }
        asort($users, SORT_NATURAL | SORT_FLAG_CASE);

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(ImportController::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
                $this->savePeople($request->request->all('people'), $users);
                $this->addFlashMessage('mautomic_crm.hubspot.people.saved');
            } else {
                $this->addFlashMessage('mautomic_crm.import.expired', [], FlashBag::LEVEL_ERROR);
            }

            return $this->redirectToRoute('mautic_mautomic_crm_hubspot');
        }

        $imports = [];
        foreach (['deals', 'tasks', 'notes'] as $type) {
            $imports[$type] = $this->imports->findHubSpot($type);
        }

        return $this->delegateView([
            'viewParameters' => [
                'steps'  => array_map($this->getProgress(...), $imports, array_keys($imports)),
                'people' => $this->getPeople(array_merge(...array_values($imports))),
                'users'  => $users,
            ],
            'contentTemplate' => '@MautomicCrm/Settings/hubspot.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautomic_crm_settings',
                'mauticContent' => 'mautomic_crm_settings',
                'route'         => $this->generateUrl('mautic_mautomic_crm_hubspot'),
            ],
        ]);
    }

    /**
     * @param Import[] $imports the newest first
     *
     * @return array{type: string, latest: Import|null, imported: int, canImport: bool}
     */
    private function getProgress(array $imports, string $type): array
    {
        $created = 0;
        $latest  = 0;
        foreach ($imports as $import) {
            $created += $import->getCreated();
            // The same file again creates nothing, but its deals are here
            $latest = max($latest, $import->getCreated() + $import->getUpdated());
        }

        return [
            'type'      => $type,
            'latest'    => $imports[0] ?? null,
            'imported'  => max($created, $latest),
            'canImport' => $this->visibility->canCreate($type),
        ];
    }

    /**
     * @param Import[] $imports
     *
     * @return list<array{name: string, id: int}> everybody from the files, and who it is now
     */
    private function getPeople(array $imports): array
    {
        $chosen = $this->settings->getImportUsers();
        $people = [];
        foreach ($imports as $import) {
            foreach ($import->getOptions()->people as $key => $person) {
                $people[$key] ??= ['name' => $person['name'], 'id' => $chosen[$key] ?? $person['id']];
            }
        }
        usort($people, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $people;
    }

    /**
     * @param array<mixed>       $people
     * @param array<int, string> $users
     */
    private function savePeople(array $people, array $users): void
    {
        $chosen = $this->settings->getImportUsers();
        foreach ($people as $person) {
            if (is_array($person) && is_string($person['name'] ?? null) && is_string($person['id'] ?? null)) {
                $id                                          = (int) $person['id'];
                $chosen[ImportOptions::key($person['name'])] = isset($users[$id]) ? $id : 0;
            }
        }
        $this->settings->save([CrmSettings::IMPORT_USERS => $chosen]);
    }
}
