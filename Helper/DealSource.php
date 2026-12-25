<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Helper;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\UtmTag;
use Mautic\LeadBundle\Entity\UtmTagRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Where a new deal came from: the campaign that created it, or else the latest UTM tags of its primary contact.
 */
class DealSource
{
    public function __construct(
        private readonly UtmTagRepository $utmTags,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return string|null null when nothing is known
     */
    public function detect(?Lead $contact, ?string $campaignName): ?string
    {
        if (null !== $campaignName && '' !== $campaignName) {
            return mb_substr($this->translator->trans('mautomic_crm.deal.source.campaign', ['%name%' => $campaignName]), 0, 191);
        }

        if (null === $contact?->getId()) {
            return null;
        }

        $tags = $this->utmTags->createQueryBuilder('ut')
            ->where('ut.lead = :contact')
            ->andWhere("COALESCE(ut.utmSource, '') <> '' OR COALESCE(ut.utmMedium, '') <> ''")
            ->setParameter('contact', $contact->getId())
            ->orderBy('ut.dateAdded', 'DESC')
            ->addOrderBy('ut.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $tags instanceof UtmTag
            ? mb_substr(implode(' / ', array_filter([$tags->getUtmSource(), $tags->getUtmMedium()])), 0, 191)
            : null;
    }
}
