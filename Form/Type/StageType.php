<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Form\Type;

use Doctrine\ORM\QueryBuilder;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<Stage>
 */
class StageType extends AbstractType
{
    public function __construct(
        private readonly CorePermissions $security,
        private readonly UserHelper $userHelper,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', TextType::class, [
            'label'      => 'mautomic_crm.stage.name',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('order', IntegerType::class, [
            'label'      => 'mautomic_crm.stage.order',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
        ]);

        $builder->add('probability', IntegerType::class, [
            'label'      => 'mautomic_crm.stage.probability',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control', 'min' => 0, 'max' => 100],
        ]);

        $builder->add('dayLimit', IntegerType::class, [
            'label'      => 'mautomic_crm.stage.day_limit',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control', 'min' => 1, 'max' => 3650],
            'required'   => false,
        ]);

        $builder->add('type', ChoiceType::class, [
            'label'      => 'mautomic_crm.stage.type',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'choices'    => [
                'mautomic_crm.stage.type.open' => 'open',
                'mautomic_crm.stage.type.won'  => 'won',
                'mautomic_crm.stage.type.lost' => 'lost',
            ],
        ]);

        $builder->add('allPeople', ChoiceType::class, [
            'label'      => 'mautomic_crm.stage.campaign_people',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => ['class' => 'form-control'],
            'choices'    => [
                'mautomic_crm.stage.campaign_people.primary' => false,
                'mautomic_crm.stage.campaign_people.all'     => true,
            ],
        ]);

        // The list depends on the stage: the campaign it already has must stay on it
        $builder->addEventListener(FormEvents::PRE_SET_DATA, function (FormEvent $event): void {
            $stage   = $event->getData();
            $current = $stage instanceof Stage ? $stage->getCampaign() : null;

            $event->getForm()->add('campaign', EntityType::class, [
                'class'         => Campaign::class,
                'label'         => 'mautomic_crm.stage.campaign',
                'label_attr'    => ['class' => 'control-label'],
                'attr'          => ['class' => 'form-control'],
                'required'      => false,
                'placeholder'   => 'mautomic_crm.stage.campaign.none',
                'choice_label'  => fn (Campaign $campaign): string => $campaign->isPublished()
                    ? (string) $campaign->getName()
                    : $this->translator->trans('mautomic_crm.segment.filter.unpublished', ['%name%' => $campaign->getName()]),
                'query_builder' => fn (CampaignRepository $campaigns): QueryBuilder => $this->findCampaigns($campaigns, $current),
            ]);
        });
    }

    /**
     * Published campaigns the user may see, and the current one in any case. Without it, saving the pipeline would
     * silently take the campaign off the stage.
     */
    private function findCampaigns(CampaignRepository $campaigns, ?Campaign $current): QueryBuilder
    {
        $queryBuilder = $campaigns->createQueryBuilder('c')
            ->orderBy('c.name', 'ASC')
            ->setParameter('current', (int) $current?->getId())
            ->setParameter('published', true);

        $allowed = 'c.isPublished = :published AND c.deleted IS NULL';
        if (!$this->security->isGranted('campaign:campaigns:viewother')) {
            $allowed .= ' AND c.createdBy = :user';
            $queryBuilder->setParameter('user', (int) $this->userHelper->getUser()?->getId());
        }

        return $queryBuilder->where("({$allowed}) OR c.id = :current");
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Stage::class,
        ]);
    }
}
