<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Service\FlashBag;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Form\Type\MailAppsType;
use MauticPlugin\MautomicCrmBundle\Mail\MailConnection;
use MauticPlugin\MautomicCrmBundle\Mail\MailException;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\AccessTokens;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Apps;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\SignIn;
use MauticPlugin\MautomicCrmBundle\Model\MailboxModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Signs in to a mailbox with Google or Microsoft, and keeps the apps this needs.
 */
class MailboxSignInController extends CommonController
{
    public const CSRF_TOKEN_ID = 'mautomic_crm_mailbox_sign_in';

    private MailboxModel $mailboxes;

    private SignIn $signIn;

    private Apps $apps;

    private AccessTokens $tokens;

    private MailConnection $connection;

    #[Required]
    public function autowireMailboxSignInController(MailboxModel $mailboxes, SignIn $signIn, Apps $apps, AccessTokens $tokens, MailConnection $connection): void
    {
        $this->mailboxes  = $mailboxes;
        $this->signIn     = $signIn;
        $this->apps       = $apps;
        $this->tokens     = $tokens;
        $this->connection = $connection;
    }

    public function appsAction(Request $request): Response
    {
        $this->checkAccess();

        $saved = ['microsoft_tenant' => $this->apps->has(Mailbox::MICROSOFT) ? $this->apps->getTenant(Mailbox::MICROSOFT) : null];
        foreach (Apps::PROVIDERS as $provider) {
            $saved[$provider.'_id'] = $this->apps->getId($provider);
        }
        $form = $this->createForm(MailAppsType::class, $saved, ['action' => $this->generateUrl('mautic_mautomic_crm_mail_apps')]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            foreach (Apps::PROVIDERS as $provider) {
                $this->apps->save(
                    $provider,
                    $form->get($provider.'_id')->getData(),
                    $form->get($provider.'_secret')->getData(),
                    $form->has($provider.'_tenant') ? $form->get($provider.'_tenant')->getData() : null
                );
            }
            $this->addFlashMessage('mautomic_crm.settings.saved');

            return $this->redirectToRoute('mautic_mautomic_crm_mail_apps');
        }

        $uri = $this->signIn->getRedirectUri();

        return $this->delegateView([
            'viewParameters' => [
                'form'        => $form->createView(),
                'redirectUri' => $uri,
                'isSecure'    => str_starts_with($uri, 'https://') || 'localhost' === parse_url($uri, PHP_URL_HOST),
            ],
            'contentTemplate' => '@MautomicCrm/Mailbox/apps.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautomic_crm_settings',
                'mauticContent' => 'mautomic_crm_settings',
                'route'         => $this->generateUrl('mautic_mautomic_crm_mail_apps'),
            ],
        ]);
    }

    public function startAction(Request $request, int $objectId): Response
    {
        $this->checkAccess();

        $mailbox = $this->mailboxes->getEntity($objectId);
        if (!$mailbox instanceof Mailbox || $mailbox->hasPassword()) {
            return $this->notFound();
        }
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            return $this->fail('mautomic_crm.mailbox.sign_in.expired', $mailbox);
        }

        try {
            return $this->redirect($this->signIn->start($request->getSession(), $mailbox));
        } catch (MailException $e) {
            return $this->fail($e->getMessage(), $mailbox, $e->getParameters());
        }
    }

    /**
     * Google or Microsoft sends people here.
     */
    public function finishAction(Request $request): Response
    {
        $this->checkAccess();

        $attempt = $this->signIn->takeAttempt($request->getSession(), $request->query->getString('state'));
        $mailbox = null === $attempt ? null : $this->mailboxes->getEntity($attempt['mailbox']);
        // Somebody can have changed the mailbox in the meantime
        if (!$mailbox instanceof Mailbox || [$mailbox->getAuth(), $mailbox->getUsername()] !== [$attempt['auth'], $attempt['username']]) {
            return $this->fail('mautomic_crm.mailbox.sign_in.expired');
        }

        $code = $request->query->getString('code');
        if ('' === $code) {
            $isRefused = 'access_denied' === $request->query->getString('error');

            return $this->fail($isRefused ? 'mautomic_crm.mailbox.sign_in.refused' : MailException::OAUTH, $mailbox, [
                '%server%' => (string) $mailbox->getImapHost(),
                '%detail%' => mb_substr($request->query->getString('error_description') ?: $request->query->getString('error'), 0, 300),
            ]);
        }

        $before  = $mailbox->getToken();
        $account = null;
        try {
            $token   = $this->signIn->finish($mailbox, $attempt, $code);
            $account = $token->account;
            $this->tokens->set($mailbox, $token);
            $this->connection->test($mailbox);
        } catch (MailException $e) {
            // Whoever was signed in before stays
            $mailbox->setToken($before);
            if (MailException::TOKEN === $e->getMessage() && null !== $account && $account !== mb_strtolower((string) $mailbox->getUsername())) {
                return $this->fail('mautomic_crm.mailbox.sign_in.account', $mailbox, ['%account%' => $account, '%email%' => (string) $mailbox->getUsername()]);
            }

            return $this->fail($e->getMessage(), $mailbox, $e->getParameters());
        }

        $mailbox->clearError();
        $this->mailboxes->saveEntity($mailbox);
        $this->addFlashMessage('mautomic_crm.mailbox.notice.created');

        return $this->redirectToRoute('mautic_mautomic_crm_mailbox_index');
    }

    /**
     * @param array<string, string> $parameters
     */
    private function fail(string $message, ?Mailbox $mailbox = null, array $parameters = []): Response
    {
        $this->addFlashMessage($message, $parameters, FlashBag::LEVEL_ERROR, 'messages');

        return null === $mailbox
            ? $this->redirectToRoute('mautic_mautomic_crm_mailbox_index')
            : $this->redirectToRoute('mautic_mautomic_crm_mailbox_action', ['objectAction' => 'edit', 'objectId' => $mailbox->getId()]);
    }

    private function checkAccess(): void
    {
        if (!$this->security->isGranted('mautomic_crm:settings:edit')) {
            $this->throwAccessDenied();
        }
    }
}
