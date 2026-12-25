<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailboxRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessage;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessageRepository;
use MauticPlugin\MautomicCrmBundle\Entity\MailThread;
use MauticPlugin\MautomicCrmBundle\Entity\MailThreadRepository;
use MauticPlugin\MautomicCrmBundle\Form\Type\MailThreadType;
use MauticPlugin\MautomicCrmBundle\Helper\ContactCreator;
use MauticPlugin\MautomicCrmBundle\Helper\RecordVisibility;
use MauticPlugin\MautomicCrmBundle\Mail\MailboxSync;
use MauticPlugin\MautomicCrmBundle\Mail\MailConnection;
use MauticPlugin\MautomicCrmBundle\Mail\MailException;
use MauticPlugin\MautomicCrmBundle\Mail\MailParser;
use MauticPlugin\MautomicCrmBundle\Mail\ReplySender;
use MauticPlugin\MautomicCrmBundle\Mail\TextFormatter;
use MauticPlugin\MautomicCrmBundle\Mail\ThreadLinker;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The shared inbox: all mail of the connected mailboxes, handled by the team conversation by conversation.
 */
class InboxController extends CommonController
{
    public const CSRF_TOKEN_ID = 'mautomic_crm_inbox';

    /** Mail servers take about 25 MB, and files grow by a third on the way */
    public const MAX_FILES_SIZE = 18874368;

    private const PAGE_SIZE    = 30;
    private const SYNC_SECONDS = 15;

    private MailboxRepository $mailboxes;

    private MailThreadRepository $threads;

    private MailMessageRepository $messages;

    private MailboxSync $sync;

    private MailConnection $connection;

    private MailParser $parser;

    private ReplySender $replySender;

    private ThreadLinker $linker;

    private TextFormatter $formatter;

    private ContactCreator $contactCreator;

    private RecordVisibility $visibility;

    private UserRepository $users;

    private NotificationModel $notifications;

    #[Required]
    public function autowireInboxController(
        MailboxRepository $mailboxes,
        MailThreadRepository $threads,
        MailMessageRepository $messages,
        MailboxSync $sync,
        MailConnection $connection,
        MailParser $parser,
        ReplySender $replySender,
        ThreadLinker $linker,
        TextFormatter $formatter,
        ContactCreator $contactCreator,
        RecordVisibility $visibility,
        UserRepository $users,
        NotificationModel $notifications,
    ): void {
        $this->mailboxes      = $mailboxes;
        $this->threads        = $threads;
        $this->messages       = $messages;
        $this->sync           = $sync;
        $this->connection     = $connection;
        $this->parser         = $parser;
        $this->replySender    = $replySender;
        $this->linker         = $linker;
        $this->formatter      = $formatter;
        $this->contactCreator = $contactCreator;
        $this->visibility     = $visibility;
        $this->users          = $users;
        $this->notifications  = $notifications;
    }

    public function indexAction(Request $request, int $page = 1): Response
    {
        $this->checkAccess();

        $show   = $this->getShown($request);
        $search = mb_substr(trim((string) $request->query->get('search')), 0, 200);
        $userId = (int) $this->user->getId();
        $page   = max(1, $page);
        $query  = array_filter(['show' => MailThreadRepository::SHOW[0] === $show ? '' : $show, 'search' => $search]);
        $found  = $this->threads->findForInbox($show, $userId, $search, $page, self::PAGE_SIZE);

        return $this->delegateView([
            'viewParameters' => [
                'threads'    => $found,
                'pages'      => (int) ceil(count($found) / self::PAGE_SIZE),
                'page'       => $page,
                'show'       => $show,
                'search'     => $search,
                'query'      => $query,
                'counts'     => $this->threads->countOpen($userId),
                'mailboxes'  => $this->mailboxes->findPublished(),
                'canConnect' => $this->security->isGranted('mautomic_crm:settings:create'),
            ],
            'contentTemplate' => '@MautomicCrm/Inbox/index.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_mautomic_crm_inbox_index',
                'mauticContent' => 'mautomic_crm_inbox',
                'route'         => $this->generateUrl('mautic_mautomic_crm_inbox_index', ['page' => $page] + $query),
            ],
        ]);
    }

    public function viewAction(Request $request, int $threadId): Response
    {
        $this->checkAccess();
        $thread = $this->getThread($threadId);

        if (!$thread->isRead()) {
            $thread->setRead(true);
            $this->threads->saveEntity($thread);
        }

        return $this->show($thread);
    }

    /**
     * Reads the mailboxes now. The page of the inbox asks for it, so a new message shows up without cron, too.
     */
    public function syncAction(Request $request): JsonResponse
    {
        $this->checkAccess();
        if (!$this->isTokenValid($request)) {
            return new JsonResponse(['new' => 0, 'more' => false], Response::HTTP_BAD_REQUEST);
        }

        // Other pages of this person wait for the session, and a mail server can be slow
        $request->getSession()->save();

        $new   = 0;
        $start = time();
        foreach ($this->mailboxes->findPublished() as $mailbox) {
            $left = self::SYNC_SECONDS - (time() - $start);
            if ($left > 0) {
                $new += (int) $this->sync->sync($mailbox, $left);
            }
        }

        return new JsonResponse(['new' => $new, 'more' => $new > 0 && time() - $start >= self::SYNC_SECONDS]);
    }

    /**
     * Marks conversations as done, or opens them again.
     */
    public function statusAction(Request $request): RedirectResponse
    {
        $this->checkAccess();
        $isOpen = MailThread::OPEN === $request->request->get('status');
        $ids    = array_map(intval(...), $request->request->all('ids'));

        if ($this->isTokenValid($request) && [] !== $ids) {
            foreach ($this->threads->findBy(['id' => $ids]) as $thread) {
                $thread->setOpen($isOpen)->setRead(true);
                $this->threads->saveEntity($thread);
            }
            $this->addFlashMessage($isOpen ? 'mautomic_crm.inbox.opened' : 'mautomic_crm.inbox.finished', ['%count%' => count($ids)]);
        }

        $back = array_filter(['show' => $this->getShown($request), 'search' => (string) $request->query->get('search')]);

        return $this->redirectToRoute('mautic_mautomic_crm_inbox_index', $back);
    }

    /**
     * Saves who handles a conversation, and its deal.
     */
    public function saveAction(Request $request, int $threadId): RedirectResponse
    {
        $this->checkAccess();
        $thread = $this->getThread($threadId);
        $owner  = $thread->getOwner();
        $form   = $this->createThreadForm($thread);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->threads->saveEntity($thread);
            if (null !== $thread->getOwner() && $thread->getOwner() !== $owner && $thread->getOwner()->getId() !== $this->user->getId()) {
                $this->notify($thread, $thread->getOwner());
            }
            $this->addFlashMessage('mautomic_crm.inbox.saved');
        } else {
            $this->addFlashMessage('mautomic_crm.inbox.not_saved', [], FlashBag::LEVEL_ERROR);
        }

        return $this->backToThread($thread);
    }

    public function replyAction(Request $request, int $threadId): Response
    {
        $this->checkAccess();
        $thread = $this->getThread($threadId);
        $text   = trim(str_replace("\r\n", "\n", (string) $request->request->get('text')));
        $cc     = preg_split('/[\s,;]+/', (string) $request->request->get('cc'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $files  = array_values(array_filter($request->files->all('files'), static fn (mixed $file): bool => $file instanceof UploadedFile));

        // PHP throws away the whole form, with its token, when it is larger than post_max_size
        $isTooLarge = 0 === $request->request->count() && (int) $request->server->get('CONTENT_LENGTH') > 0
            || [] !== array_filter($files, static fn (UploadedFile $file): bool => !$file->isValid())
            || array_sum(array_map(static fn (UploadedFile $file): int => $file->isValid() ? (int) $file->getSize() : 0, $files)) > self::MAX_FILES_SIZE;
        $wrong = array_filter($cc, static fn (string $address): bool => false === filter_var($address, FILTER_VALIDATE_EMAIL));

        $error = match (true) {
            $isTooLarge                    => ['mautomic_crm.inbox.reply.too_large', []],
            !$this->isTokenValid($request) => ['mautomic_crm.import.expired', []],
            '' === $text                   => ['mautomic_crm.inbox.reply.empty', []],
            false === filter_var($this->replySender->getRecipient($thread)['email'], FILTER_VALIDATE_EMAIL) => ['mautomic_crm.inbox.reply.no_address', []],
            [] !== $wrong                  => ['mautomic_crm.inbox.reply.wrong_cc', ['%address%' => implode(', ', $wrong)]],
            default                        => null,
        };

        if (null === $error) {
            try {
                $this->replySender->send($thread, $this->user, $text, $cc, $files);
            } catch (MailException $e) {
                $error = ['mautomic_crm.inbox.reply.failed', ['%error%' => $this->translator->trans($e->getMessage(), $e->getParameters())]];
            }
        }

        if (null !== $error) {
            $this->addFlashMessage($error[0], $error[1], FlashBag::LEVEL_ERROR);

            // With the text, so that nobody has to write it again
            return $this->show($thread, ['text' => $text, 'cc' => implode(', ', $cc)]);
        }

        $isDone = '1' === $request->request->get('done');
        if ($isDone) {
            $thread->setOpen(false);
            $this->threads->saveEntity($thread);
        }
        $this->addFlashMessage($isDone ? 'mautomic_crm.inbox.reply.sent_done' : 'mautomic_crm.inbox.reply.sent', ['%name%' => $thread->getPersonName()]);

        return $isDone ? $this->redirectToRoute('mautic_mautomic_crm_inbox_index') : $this->backToThread($thread);
    }

    /**
     * Creates a contact from the sender.
     */
    public function contactAction(Request $request, int $threadId): RedirectResponse
    {
        $this->checkAccess();
        $thread = $this->getThread($threadId);
        if (!$this->security->isGranted('lead:leads:create')) {
            $this->throwAccessDenied();
        }

        if ($this->isTokenValid($request) && null !== $this->findOrCreateContact($thread)) {
            $this->addFlashMessage('mautomic_crm.inbox.contact.added', ['%name%' => $thread->getPersonName()]);
        }

        return $this->backToThread($thread);
    }

    /**
     * Opens the form of a new deal with the person and the subject. Saving it links the conversation.
     */
    public function dealAction(Request $request, int $threadId): RedirectResponse
    {
        $this->checkAccess();
        $thread = $this->getThread($threadId);
        if (!$this->visibility->canCreate('deals')) {
            $this->throwAccessDenied();
        }
        if (!$this->isTokenValid($request)) {
            return $this->backToThread($thread);
        }

        $contact = $this->security->isGranted('lead:leads:create') ? $this->findOrCreateContact($thread) : $thread->getContact();

        return $this->redirectToRoute('mautic_mautomic_crm_deal_action', array_filter([
            'objectAction' => 'new',
            'contactId'    => $contact?->getId(),
            'threadId'     => $thread->getId(),
        ]));
    }

    /**
     * Reads an attachment from the mailbox. The CRM keeps only its name.
     */
    public function attachmentAction(int $messageId, int $number): Response
    {
        $message = $this->messages->find($messageId);
        if (!$message instanceof MailMessage) {
            throw $this->createNotFoundException();
        }
        $deal = $message->getThread()->getDeal();
        if (!$this->hasAccess() && (null === $deal || !$this->visibility->canOpen('deals', $deal))) {
            $this->throwAccessDenied();
        }

        $file = null;
        if (null !== $message->getFolder() && null !== $message->getUid()) {
            try {
                $client = $this->connection->openImap($message->getMailbox());
                try {
                    $client->open($message->getFolder());
                    $mail = $this->parser->parse((string) $client->fetch($message->getUid()));
                    $file = $mail->attachments[$number] ?? null;
                    // The server can give the numbers to other messages
                    $isSame = null === $mail->id || $mail->id === $message->getMessageId();
                } finally {
                    $client->close();
                }
            } catch (MailException) {
                $isSame = false;
            }
        }

        if (null === $file || !$isSame) {
            $this->addFlashMessage('mautomic_crm.inbox.attachment.gone', [], FlashBag::LEVEL_ERROR);

            return $this->hasAccess()
                ? $this->backToThread($message->getThread())
                : $this->redirectToRoute('mautic_mautomic_crm_deal_action', ['objectAction' => 'view', 'objectId' => $deal?->getId()]);
        }

        // Always saved, never shown by the browser: a file from a stranger can't act on behalf of the user in Mautic
        $fallback = (string) preg_replace('/[^\x20-\x7e]|[%\/\\\\]/', '_', $file['name']);

        return new Response($file['content'], Response::HTTP_OK, [
            'Content-Type'           => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
            'Content-Disposition'    => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file['name'], $fallback),
        ]);
    }

    /**
     * @param array{text: string, cc: string}|null $draft what somebody wrote, when it could not be sent
     */
    private function show(MailThread $thread, ?array $draft = null): Response
    {
        $contact = $thread->getContact();
        $deal    = $thread->getDeal();

        return $this->delegateView([
            'viewParameters' => [
                'thread'     => $thread,
                'messages'   => array_map(fn (MailMessage $message): array => [
                    'message' => $message,
                    'text'    => $this->formatter->toHtml($message->getNewText()),
                    'quote'   => $this->formatter->toHtml($message->getQuotedText()),
                ], $this->messages->findByThread($thread)),
                'form'             => $this->createThreadForm($thread)->createView(),
                'recipient'        => $this->replySender->getRecipient($thread),
                'draft'            => $draft ?? ['text' => '', 'cc' => implode(', ', $this->replySender->getCc($thread))],
                'canOpenContact'   => null !== $contact && $this->security->hasEntityAccess('lead:leads:viewown', 'lead:leads:viewother', $contact->getPermissionUser()),
                'canOpenDeal'      => null !== $deal && $this->visibility->canOpen('deals', $deal),
                'canCreateContact' => $this->security->isGranted('lead:leads:create'),
                'canCreateDeal'    => $this->visibility->canCreate('deals'),
                'canCreateTask'    => $this->visibility->canCreate('tasks'),
                'maxFilesSize'     => self::MAX_FILES_SIZE,
            ],
            'contentTemplate' => '@MautomicCrm/Inbox/thread.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_mautomic_crm_inbox_index',
                'mauticContent' => 'mautomic_crm_inbox',
                'route'         => $this->getThreadUrl($thread),
            ],
        ]);
    }

    private function createThreadForm(MailThread $thread): FormInterface
    {
        $people = [];
        foreach ($this->users->findBy(['isPublished' => true]) as $user) {
            $role = $user->getRole();
            // Only those who can open the inbox, and whoever has it now
            if ($user === $thread->getOwner() || true === $role?->isAdmin() || in_array('enable', $role?->getRawPermissions()['mautomic_crm:inbox'] ?? [], true)) {
                $people[] = $user;
            }
        }
        usort($people, static fn (User $a, User $b): int => strnatcasecmp((string) $a->getName(), (string) $b->getName()));

        return $this->createForm(MailThreadType::class, $thread, [
            'people' => $people,
            'action' => $this->generateUrl('mautic_mautomic_crm_inbox_save', ['threadId' => $thread->getId()]),
        ]);
    }

    private function findOrCreateContact(MailThread $thread): ?Lead
    {
        $email   = $thread->getPersonEmail();
        $contact = $thread->getContact() ?? $this->linker->findContact($email);
        if (null === $contact && false !== filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $name    = $thread->hasPersonName() && !str_contains($thread->getPersonName(), '@') ? explode(' ', $thread->getPersonName(), 2) : [];
            $contact = $this->contactCreator->create($this->user, $email, $name[0] ?? null, $name[1] ?? null);
        }
        if (null === $contact) {
            return null;
        }

        foreach ([$thread, ...$this->threads->findWithoutContact($email)] as $same) {
            if (null === $same->getContact()) {
                $same->setContact($contact);
                $this->linker->link($same);
                $this->threads->saveEntity($same);
            }
        }

        return $contact;
    }

    private function notify(MailThread $thread, User $owner): void
    {
        $locale = $owner->getLocale() ?: null;
        $this->notifications->addNotification(
            sprintf(
                '%s <a href="%s">%s</a>',
                htmlspecialchars($this->translator->trans('mautomic_crm.inbox.assigned', ['%user%' => $this->user->getName()], null, $locale)),
                $this->getThreadUrl($thread, UrlGeneratorInterface::ABSOLUTE_URL),
                htmlspecialchars($this->translator->trans('mautomic_crm.inbox.assigned.open', [], null, $locale))
            ),
            'mautomic_crm',
            false,
            htmlspecialchars($thread->getSubject()),
            'ri-mail-line',
            null,
            $owner,
        );
    }

    private function getShown(Request $request): string
    {
        $show = (string) $request->query->get('show');

        return in_array($show, MailThreadRepository::SHOW, true) ? $show : MailThreadRepository::SHOW[0];
    }

    private function getThread(int $threadId): MailThread
    {
        return $this->threads->find($threadId) ?? throw $this->createNotFoundException();
    }

    private function getThreadUrl(MailThread $thread, int $type = UrlGeneratorInterface::ABSOLUTE_PATH): string
    {
        return $this->generateUrl('mautic_mautomic_crm_inbox_view', ['threadId' => $thread->getId()], $type);
    }

    private function backToThread(MailThread $thread): RedirectResponse
    {
        return $this->redirect($this->getThreadUrl($thread));
    }

    private function hasAccess(): bool
    {
        return (bool) $this->security->isGranted('mautomic_crm:inbox:enable');
    }

    private function checkAccess(): void
    {
        if (!$this->hasAccess()) {
            $this->throwAccessDenied();
        }
    }

    private function isTokenValid(Request $request): bool
    {
        return $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'));
    }
}
