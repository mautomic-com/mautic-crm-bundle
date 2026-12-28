<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use MauticPlugin\MautomicCrmBundle\Model\NoteModel;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class NoteController extends AbstractStandardFormController
{
    use PrefillTrait;

    private NoteModel $noteModel;

    private DealModel $dealModel;

    private RecordVisibility $visibility;

    #[Required]
    public function autowireNoteController(
        NoteModel $noteModel,
        DealModel $dealModel,
        RecordVisibility $visibility,
    ): void {
        $this->noteModel = $noteModel;
        $this->dealModel = $dealModel;
        $this->visibility = $visibility;
    }

    protected function getTemplateBase(): string
    {
        return '@MautomicCrm/Note';
    }

    protected function getModelName(): string
    {
        return 'mautomic_crm.note';
    }

    protected function getIndexRoute(): string
    {
        return 'mautic_mautomic_crm_note_action';
    }

    protected function getActionRoute(): string
    {
        return 'mautic_mautomic_crm_note_action';
    }

    protected function getPermissionBase(): string
    {
        return 'mautomic_crm:notes';
    }

    public function newAction(Request $request): JsonResponse|RedirectResponse|Response
    {
        if (!$this->checkActionPermission('new')) {
            $this->throwAccessDenied();
        }

        $entity = $this->noteModel->getEntity();
        \assert($entity instanceof Note);

        $dealId = (int) $request->query->get('dealId', '0');
        $origin = $this->getOrigin();
        $this->prefill($entity, $origin);

        if ($dealId > 0) {
            $deal = $this->dealModel->getEntity($dealId);
            if ($deal instanceof Deal && $this->visibility->canOpen('deals', $deal)) {
                $entity->setDeal($deal);
                if (null !== $deal->getContact()) {
                    $entity->setContact($deal->getContact());
                }
            }
        }

        $action = $this->generateUrl('mautic_mautomic_crm_note_action', ['objectAction' => 'new'] + $this->getOriginParameters($origin));
        $form   = $this->noteModel->createForm($entity, $this->formFactory, $action);

        if (Request::METHOD_POST === $request->getMethod()) {
            if (!$cancelled = $this->isFormCancelled($form)) {
                if ($this->isFormValid($form)) {
                    $this->noteModel->saveEntity($entity);

                    return null === $origin ? $this->redirectToDeal($entity, $dealId) : $this->redirect($this->getOriginUrl($origin));
                }
            }

            if ($cancelled) {
                return null === $origin ? $this->redirectToDeal($entity, $dealId) : $this->redirect($this->getOriginUrl($origin));
            }
        }

        return $this->delegateView([
            'viewParameters' => [
                'form'   => $form->createView(),
                'entity' => $entity,
            ],
            'contentTemplate' => '@MautomicCrm/Note/form.html.twig',
            'passthroughVars' => [
                'mauticContent' => 'mautomic_crm_note',
                'route'         => $action,
            ],
        ]);
    }

    public function editAction(Request $request, int|string $objectId, bool $ignorePost = false): JsonResponse|RedirectResponse|Response
    {
        $entity = $this->noteModel->getEntity((int) $objectId);

        if (null === $entity) {
            return $this->postActionRedirect([
                'returnUrl'       => $this->generateUrl('mautic_mautomic_crm_deal_index'),
                'contentTemplate' => '@MautomicCrm/Deal/index.html.twig',
            ]);
        }

        if (!$this->visibility->canChange('notes', $entity)) {
            $this->throwAccessDenied();
        }

        $dealId = (int) $request->query->get('dealId', '0');
        $action = $this->generateUrl('mautic_mautomic_crm_note_action', [
            'objectAction' => 'edit',
            'objectId'     => $objectId,
        ]);
        $form = $this->noteModel->createForm($entity, $this->formFactory, $action);

        if (Request::METHOD_POST === $request->getMethod() && !$ignorePost) {
            if (!$cancelled = $this->isFormCancelled($form)) {
                if ($this->isFormValid($form)) {
                    $this->noteModel->saveEntity($entity);

                    return $this->redirectToDeal($entity, $dealId);
                }
            }

            if ($cancelled) {
                return $this->redirectToDeal($entity, $dealId);
            }
        }

        return $this->delegateView([
            'viewParameters' => [
                'form'   => $form->createView(),
                'entity' => $entity,
            ],
            'contentTemplate' => '@MautomicCrm/Note/form.html.twig',
            'passthroughVars' => [
                'mauticContent' => 'mautomic_crm_note',
                'route'         => $action,
            ],
        ]);
    }

    public function deleteAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse
    {
        $entity = $this->noteModel->getEntity((int) $objectId);

        $dealId = (int) $request->query->get('dealId', '0');

        if (null !== $entity && !$this->visibility->canDelete('notes', $entity)) {
            $this->throwAccessDenied();
        }

        // Only after a click on the button: a link must never delete anything
        if (null !== $entity && $request->isMethod(Request::METHOD_POST)) {
            $this->noteModel->deleteEntity($entity);
        }

        return $this->redirectToDeal($entity, $dealId);
    }

    private function redirectToDeal(?Note $entity, int $dealId): RedirectResponse
    {
        $resolvedDealId = $dealId;

        if ($resolvedDealId < 1 && null !== $entity && null !== $entity->getDeal()) {
            $resolvedDealId = (int) $entity->getDeal()->getId();
        }

        if ($resolvedDealId > 0) {
            return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_action', [
                'objectAction' => 'view',
                'objectId'     => $resolvedDealId,
            ]));
        }

        return $this->redirect($this->generateUrl('mautic_mautomic_crm_deal_index'));
    }
}
