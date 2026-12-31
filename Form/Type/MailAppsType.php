<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Apps;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The apps of the company at Google and Microsoft. The data are the IDs and the tenant; a saved secret is never in the form.
 *
 * @extends AbstractType<array<string, string|null>>
 */
class MailAppsType extends AbstractType
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $saved = (array) $builder->getData();
        foreach (Apps::PROVIDERS as $provider) {
            $builder->add($provider.'_id', TextType::class, $this->getOptions($provider.'_id', [new Regex(['pattern' => '/^[\x21-\x7e]+$/', 'message' => 'mautomic_crm.mail_apps.id.invalid']), new Length(['max' => 191])]));
            $builder->add($provider.'_secret', PasswordType::class, $this->getOptions($provider.'_secret', [new Length(['max' => 1000])], [
                'autocomplete' => 'new-password',
                'placeholder'  => empty($saved[$provider.'_id']) ? '' : 'mautomic_crm.mailbox.password.unchanged',
            ]));
        }
        $builder->add(Mailbox::MICROSOFT.'_tenant', TextType::class, $this->getOptions(Mailbox::MICROSOFT.'_tenant', [new Regex(['pattern' => '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', 'message' => 'mautomic_crm.mail_apps.tenant.invalid']), new Length(['max' => 191])]));

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($saved): void {
            $form = $event->getForm();
            foreach (Apps::PROVIDERS as $provider) {
                $id = $form->get($provider.'_id')->getData();
                // The secret belongs to its ID
                if (null !== $id && null === $form->get($provider.'_secret')->getData() && $id !== ($saved[$provider.'_id'] ?? null)) {
                    $form->get($provider.'_secret')->addError(new FormError($this->translator->trans('mautomic_crm.mail_apps.secret.required', [], 'validators')));
                }
            }
        }, -10);
    }

    /**
     * @param \Symfony\Component\Validator\Constraint[] $constraints
     * @param array<string, string>                     $attributes
     *
     * @return array<string, mixed>
     */
    private function getOptions(string $name, array $constraints, array $attributes = []): array
    {
        return [
            'label'       => 'mautomic_crm.mail_apps.'.$name,
            'label_attr'  => ['class' => 'control-label'],
            'attr'        => ['class' => 'form-control', 'autocomplete' => 'off', ...$attributes],
            'required'    => false,
            'constraints' => $constraints,
        ];
    }

    public function getBlockPrefix(): string
    {
        return 'mail_apps';
    }
}
