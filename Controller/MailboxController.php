<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\AccessTokens;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Apps;
use Symfony\Component\Form\Form;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

class MailboxController extends AbstractStandardFormController
{
    private Apps $apps;

    private AccessTokens $tokens;

    /** A saved mailbox in which somebody has to sign in with Google or Microsoft next */
    private ?Mailbox $toSignIn = null;

    #[Required]
    public function autowireMailboxController(Apps $apps, AccessTokens $tokens): void
    {
        $this->apps   = $apps;
        $this->tokens = $tokens;
    }

    protected function getTemplateBase(): string
    {
        return '@MautomicCrm/Mailbox';
    }

    protected function getModelName(): string
    {
        return 'mautomic_crm.mailbox';
    }

    protected function getIndexRoute(): string
    {
        return 'mautic_mautomic_crm_mailbox_index';
    }

    protected function getActionRoute(): string
    {
        return 'mautic_mautomic_crm_mailbox_action';
    }

    protected function getPermissionBase(): string
    {
        return 'mautomic_crm:settings';
    }

    protected function getDefaultOrderColumn(): string
    {
        return 'name';
    }

    public function indexAction(Request $request, int $page = 1): Response
    {
        return parent::indexStandard($request, $page);
    }

    public function newAction(Request $request): JsonResponse|Response
    {
        return parent::newStandard($request);
    }

    public function editAction(Request $request, int|string $objectId, bool $ignorePost = false): JsonResponse|Response
    {
        return parent::editStandard($request, $objectId, $ignorePost);
    }

    public function deleteAction(Request $request, int|string $objectId): JsonResponse|RedirectResponse
    {
        return parent::deleteStandard($request, $objectId);
    }

    public function batchDeleteAction(Request $request): JsonResponse|RedirectResponse
    {
        return parent::batchDeleteStandard($request);
    }

    protected function afterEntitySave($entity, Form $form, $action, $pass = null): void
    {
        $this->toSignIn = $entity instanceof Mailbox && $entity->needsSignIn() ? $entity : null;
    }

    /**
     * @param array<string, mixed> $args
     * @param string               $action
     *
     * @return array<string, mixed>
     */
    protected function getPostActionRedirectArguments(array $args, $action): array
    {
        if (null === $this->toSignIn) {
            return $args;
        }

        // Back to the mailbox, where the button to sign in is
        return [
            'returnUrl'       => $this->generateUrl($this->getActionRoute(), ['objectAction' => 'edit', 'objectId' => $this->toSignIn->getId()]),
            'viewParameters'  => ['objectId' => $this->toSignIn->getId(), 'ignorePost' => true],
            'contentTemplate' => static::class.'::editAction',
        ] + $args;
    }

    /**
     * @param array<string, mixed> $args
     * @param string               $action
     *
     * @return array<string, mixed>
     */
    protected function getViewArguments(array $args, $action): array
    {
        if (in_array($action, ['new', 'edit'], true)) {
            $mailbox                           = $args['viewParameters']['entity'];
            $args['viewParameters']['apps']    = array_combine(Apps::PROVIDERS, array_map($this->apps->has(...), Apps::PROVIDERS));
            $args['viewParameters']['account'] = $mailbox->hasPassword() ? null : $this->tokens->getAccount($mailbox);
        }

        return $args;
    }
}
