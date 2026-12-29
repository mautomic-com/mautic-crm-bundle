<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller\Api;

use Doctrine\Persistence\ManagerRegistry;
use Mautic\ApiBundle\Controller\CommonApiController;
use Mautic\ApiBundle\Helper\EntityResultHelper;
use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValueRepository;
use MauticPlugin\MautomicCrmBundle\Entity\StageRepository;
use MauticPlugin\MautomicCrmBundle\Form\CustomFieldValues;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * @extends CommonApiController<Deal>
 */
class DealApiController extends CommonApiController
{
    private DealFieldValueRepository $dealFieldValueRepository;

    /**
     * @var array<string, string>
     */
    private array $pendingCustomFields = [];

    public function __construct(
        CorePermissions $security,
        Translator $translator,
        EntityResultHelper $entityResultHelper,
        RouterInterface $router,
        FormFactoryInterface $formFactory,
        AppVersion $appVersion,
        RequestStack $requestStack,
        ManagerRegistry $doctrine,
        ModelFactory $modelFactory,
        EventDispatcherInterface $dispatcher,
        CoreParametersHelper $coreParametersHelper,
        DealFieldValueRepository $dealFieldValueRepository,
        private readonly StageRepository $stageRepository,
    ) {
        $dealModel = $modelFactory->getModel('mautomic_crm.deal');
        \assert($dealModel instanceof DealModel);

        $this->model                    = $dealModel;
        $this->entityClass              = Deal::class;
        $this->entityNameOne            = 'deal';
        $this->entityNameMulti          = 'mautomic_deals';
        $this->permissionBase           = 'mautomic_crm:deals';
        $this->dealFieldValueRepository = $dealFieldValueRepository;

        parent::__construct($security, $translator, $entityResultHelper, $router, $formFactory, $appVersion, $requestStack, $doctrine, $modelFactory, $dispatcher, $coreParametersHelper);
    }

    /**
     * @param Deal $entity
     */
    protected function createEntityForm($entity): FormInterface
    {
        $form = parent::createEntityForm($entity);

        $form->remove('owner');

        // Fields that aren't in the request keep their values, so a required one isn't missed when a deal is changed
        if (null !== $entity->getId()) {
            $customFields = $this->entityRequestParameters['customFields'] ?? [];
            $sent         = array_map(static fn (int|string $alias): string => CustomFieldValues::PREFIX.$alias, \is_array($customFields) ? array_keys($customFields) : []);
            foreach (array_keys($form->all()) as $name) {
                if (str_starts_with((string) $name, CustomFieldValues::PREFIX) && !\in_array((string) $name, $sent, true)) {
                    $form->remove((string) $name);
                }
            }
        }

        return $form;
    }

    /**
     * @param array<string, mixed> $parameters
     * @param Deal                 $entity
     * @param string               $action
     *
     * @return array<string, mixed>
     */
    protected function prepareParametersForBinding(Request $request, $parameters, $entity, $action): array
    {
        if (!array_key_exists('pipeline', $parameters) && $entity->getPipeline()) {
            $stage                  = empty($parameters['stage']) ? null : $this->stageRepository->find((int) $parameters['stage']);
            $parameters['pipeline'] = ($stage?->getPipeline() ?? $entity->getPipeline())->getId();
        }

        if (!array_key_exists('stage', $parameters) && $entity->getStage()) {
            $parameters['stage'] = $entity->getStage()->getId();
        }

        // $parameters already have empty values for everything the request of a new deal leaves out
        if (null === $entity->getId() && !\array_key_exists('currency', $this->entityRequestParameters)) {
            $parameters['currency'] = $entity->getCurrency();
        }

        // The form checks them, too
        $customFields = $this->entityRequestParameters['customFields'] ?? [];
        foreach (\is_array($customFields) ? $customFields : [] as $alias => $value) {
            $parameters[CustomFieldValues::PREFIX.$alias] = \is_bool($value) ? (string) (int) $value : $value;
        }

        unset($parameters['owner'], $parameters['customFields']);

        return $parameters;
    }

    /**
     * @param Deal                 $entity
     * @param FormInterface<Deal>  $form
     * @param array<string, mixed> $parameters
     * @param string               $action
     */
    protected function preSaveEntity(&$entity, $form, $parameters, $action = 'edit'): mixed
    {
        if (!empty($this->entityRequestParameters['owner'])) {
            $ownerId = (int) $this->entityRequestParameters['owner'];
            $em      = $this->doctrine->getManager();
            \assert($em instanceof \Doctrine\ORM\EntityManagerInterface);
            $owner = $em->find(User::class, $ownerId);
            if (null === $owner) {
                return $this->returnError($this->translator->trans('mautomic_crm.owner.unknown', ['%id%' => $ownerId], 'validators'), Response::HTTP_BAD_REQUEST);
            }
            $entity->setOwner($owner);
        }

        $customFields = $this->entityRequestParameters['customFields'] ?? [];
        if (\is_array($customFields)) {
            $this->pendingCustomFields = CustomFieldValues::fromForm($form, array_map(strval(...), array_keys($customFields)));
        }

        return null;
    }

    /**
     * @param Deal $entity
     */
    protected function saveEntity($entity, int $statusCode): int
    {
        $statusCode = parent::saveEntity($entity, $statusCode);

        if (!empty($this->pendingCustomFields) && $entity instanceof Deal && null !== $entity->getId()) {
            $this->dealFieldValueRepository->saveValues($entity, $this->pendingCustomFields);
            $this->pendingCustomFields = [];
        }

        return $statusCode;
    }

    protected function preSerializeEntity(object $entity, string $action = 'view'): void
    {
        if ($entity instanceof Deal && null !== $entity->getId()) {
            $values = $this->dealFieldValueRepository->getValuesForDeal((int) $entity->getId());
            $entity->setCustomFieldValues($values);
        }
    }
}
