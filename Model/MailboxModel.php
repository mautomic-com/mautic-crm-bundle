<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Model;

use Mautic\CoreBundle\Model\FormModel;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailboxRepository;
use MauticPlugin\MautomicCrmBundle\Form\Type\MailboxType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<Mailbox>
 */
class MailboxModel extends FormModel
{
    private MailboxRepository $mailboxRepository;

    #[Required]
    public function autowireMailboxModel(MailboxRepository $mailboxRepository): void
    {
        $this->mailboxRepository = $mailboxRepository;
    }

    public function getActionRouteBase(): string
    {
        return 'mautomic_crm_mailbox';
    }

    public function getPermissionBase(): string
    {
        return 'mautomic_crm:settings';
    }

    public function getRepository(): MailboxRepository
    {
        return $this->mailboxRepository;
    }

    public function getEntity($id = null): ?Mailbox
    {
        return null === $id ? new Mailbox() : parent::getEntity($id);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createForm($entity, FormFactoryInterface $formFactory, $action = null, $options = []): FormInterface
    {
        if (!$entity instanceof Mailbox) {
            throw new MethodNotAllowedHttpException(['Mailbox']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $formFactory->create(MailboxType::class, $entity, $options);
    }

    protected function dispatchEvent($action, &$entity, $isNew = false, ?Event $event = null): ?Event
    {
        return null;
    }
}
