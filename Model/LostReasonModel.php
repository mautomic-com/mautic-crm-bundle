<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Model;

use Mautic\CoreBundle\Model\FormModel;
use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\Entity\LostReasonRepository;
use MauticPlugin\MautomicCrmBundle\Form\Type\LostReasonType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<LostReason>
 */
class LostReasonModel extends FormModel
{
    private LostReasonRepository $lostReasonRepository;

    #[Required]
    public function autowireLostReasonModel(LostReasonRepository $lostReasonRepository): void
    {
        $this->lostReasonRepository = $lostReasonRepository;
    }

    public function getActionRouteBase(): string
    {
        return 'mautomic_crm_lost_reason';
    }

    public function getPermissionBase(): string
    {
        return 'mautomic_crm:settings';
    }

    public function getRepository(): LostReasonRepository
    {
        return $this->lostReasonRepository;
    }

    public function getEntity($id = null): ?LostReason
    {
        if (null === $id) {
            return new LostReason();
        }

        return parent::getEntity($id);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createForm($entity, FormFactoryInterface $formFactory, $action = null, $options = []): FormInterface
    {
        if (!$entity instanceof LostReason) {
            throw new MethodNotAllowedHttpException(['LostReason']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $formFactory->create(LostReasonType::class, $entity, $options);
    }

    protected function dispatchEvent($action, &$entity, $isNew = false, ?Event $event = null): ?Event
    {
        return null;
    }
}
