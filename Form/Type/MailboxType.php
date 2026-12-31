<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Mail\MailConnection;
use MauticPlugin\MautomicCrmBundle\Mail\MailException;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Apps;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Providers;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A shared mailbox in the CRM settings. With a password it is saved only when signing in to its servers works. Signing in
 * with Google or Microsoft comes after saving, because it happens on their page.
 *
 * @extends AbstractType<Mailbox>
 */
class MailboxType extends AbstractType
{
    public function __construct(
        private readonly MailConnection $connection,
        private readonly TranslatorInterface $translator,
        private readonly Providers $providers,
        private readonly Apps $apps,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventSubscriber(new FormExitSubscriber('mautomic_crm.mailbox', $options));

        $mailbox = $builder->getData();
        $before  = $mailbox instanceof Mailbox && null !== $mailbox->getId() ? self::getConnectionData($mailbox) : null;

        $this->addField($builder, 'email', EmailType::class, ['attr' => ['autocomplete' => 'off']]);
        $this->addField($builder, 'auth', ChoiceType::class, [
            'choices'  => array_combine(array_map(static fn (string $auth): string => 'mautomic_crm.mailbox.auth.'.$auth, Mailbox::AUTH), Mailbox::AUTH),
            'expanded' => true,
            'attr'     => ['class' => ''],
        ]);
        $this->addField($builder, 'newPassword', PasswordType::class, [
            'mapped'   => false,
            'required' => null === $before,
            'attr'     => ['autocomplete' => 'new-password', 'placeholder' => null === $before ? '' : 'mautomic_crm.mailbox.password.unchanged'],
        ]);
        $this->addField($builder, 'name', TextType::class, ['attr' => ['tooltip' => 'mautomic_crm.mailbox.name.tooltip']]);
        $this->addField($builder, 'username', TextType::class, ['required' => false, 'attr' => ['tooltip' => 'mautomic_crm.mailbox.username.tooltip']]);
        foreach (['imap', 'smtp'] as $kind) {
            $this->addField($builder, $kind.'Host', TextType::class);
            $this->addField($builder, $kind.'Port', IntegerType::class);
            $this->addField($builder, $kind.'Security', ChoiceType::class, [
                'choices' => array_combine(array_map(static fn (string $security): string => 'mautomic_crm.mailbox.security.'.$security, Mailbox::SECURITY), Mailbox::SECURITY),
            ]);
        }
        $this->addField($builder, 'since', DateType::class, [
            'widget'   => 'single_text',
            'disabled' => null !== $before,
            'attr'     => ['tooltip' => 'mautomic_crm.mailbox.since.tooltip'],
        ]);
        $builder->add('isPublished', YesNoButtonGroupType::class);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }
        $builder->add('buttons', FormButtonsType::class);

        // The servers of Google and Microsoft are always the same, whatever the page sends
        $builder->addEventListener(FormEvents::SUBMIT, function (FormEvent $event): void {
            $mailbox = $event->getData();
            if ($mailbox instanceof Mailbox && in_array($mailbox->getAuth(), Apps::PROVIDERS, true)) {
                $servers = $this->providers->get($mailbox);
                $mailbox->setImapHost($servers->imap['host'])->setImapPort($servers->imap['port'])->setImapSecurity($servers->imap['security'])
                    ->setSmtpHost($servers->smtp['host'])->setSmtpPort($servers->smtp['port'])->setSmtpSecurity($servers->smtp['security']);
            }
        });

        // After the validation, which has the priority 0
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($before): void {
            $this->connect($event->getForm(), $before);
        }, -10);
    }

    /**
     * @param array<string, mixed>|null $before the settings that worked, for a mailbox that exists
     */
    private function connect(FormInterface $form, ?array $before): void
    {
        $mailbox = $form->getData();
        if (!$mailbox instanceof Mailbox || !$form->isRoot() || !$form->isValid()) {
            return;
        }

        $isMoved = null !== $before && $before !== self::getConnectionData($mailbox);
        if (!$mailbox->hasPassword()) {
            $this->prepareSignIn($form, $mailbox, $isMoved, $before);

            return;
        }

        $password = (string) $form->get('newPassword')->getData();
        if ('' === $password && (null === $before || $isMoved && self::isMovedToAnotherServer($before, $mailbox))) {
            // A saved password never goes to a server that somebody has just typed in
            $form->get('newPassword')->addError(new FormError($this->translator->trans('mautomic_crm.mailbox.password.required', [], 'validators')));

            return;
        }
        if ('' === $password && !$isMoved || !$mailbox->isPublished()) {
            if ('' !== $password) {
                $this->connection->setPassword($mailbox, $password);
            }

            return;
        }

        if ('' !== $password) {
            $this->connection->setPassword($mailbox, $password);
        }
        try {
            $this->connection->test($mailbox);
        } catch (MailException $e) {
            $form->addError(new FormError($this->translator->trans($e->getMessage(), $e->getParameters())));

            return;
        }

        $mailbox->setToken(null);
        $this->forgetPositions($mailbox, $before);
    }

    /**
     * @param array<string, mixed>|null $before
     */
    private function prepareSignIn(FormInterface $form, Mailbox $mailbox, bool $isMoved, ?array $before): void
    {
        if (!$this->apps->has($mailbox->getAuth())) {
            $form->get('auth')->addError(new FormError($this->translator->trans('mautomic_crm.mailbox.auth.no_app', [], 'validators')));

            return;
        }

        $mailbox->setPassword('');
        if ($isMoved) {
            // It belongs to another account
            $mailbox->setToken(null)->clearError();
        }
        $this->forgetPositions($mailbox, $before);
    }

    /**
     * @param array<string, mixed>|null $before
     */
    private function forgetPositions(Mailbox $mailbox, ?array $before): void
    {
        if (null !== $before && [$before['imapHost'], $before['username']] !== [$mailbox->getImapHost(), $mailbox->getUsername()]) {
            $mailbox->forgetPositions();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function getConnectionData(Mailbox $mailbox): array
    {
        return [
            'auth'         => $mailbox->getAuth(),
            'username'     => $mailbox->getUsername(),
            'imapHost'     => $mailbox->getImapHost(),
            'imapPort'     => $mailbox->getImapPort(),
            'imapSecurity' => $mailbox->getImapSecurity(),
            'smtpHost'     => $mailbox->getSmtpHost(),
            'smtpPort'     => $mailbox->getSmtpPort(),
            'smtpSecurity' => $mailbox->getSmtpSecurity(),
        ];
    }

    /**
     * @param array<string, mixed> $before
     */
    private static function isMovedToAnotherServer(array $before, Mailbox $mailbox): bool
    {
        $now = self::getConnectionData($mailbox);
        foreach (['auth', 'imapHost', 'smtpHost', 'imapPort', 'smtpPort', 'imapSecurity', 'smtpSecurity'] as $setting) {
            if ($before[$setting] !== $now[$setting]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param class-string         $type
     * @param array<string, mixed> $options
     */
    private function addField(FormBuilderInterface $builder, string $name, string $type, array $options = []): void
    {
        $options['attr'] = ['class' => 'form-control'] + ($options['attr'] ?? []);
        $builder->add($name, $type, $options + [
            'label'      => 'mautomic_crm.mailbox.'.strtolower((string) preg_replace('/[A-Z]/', '_$0', $name)),
            'label_attr' => ['class' => 'control-label'],
            'required'   => true,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Mailbox::class]);
    }
}
