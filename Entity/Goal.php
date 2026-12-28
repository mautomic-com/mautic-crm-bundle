<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\UserBundle\Entity\User;

/**
 * How much a person should win in every month, quarter or year, from one month on until their next goal.
 */
class Goal
{
    /** Period => its months */
    public const PERIODS = ['month' => 1, 'quarter' => 3, 'year' => 12];

    private ?int $id = null;

    /** Zero ends the goal. */
    private string $amount = '0';

    private string $currency = '';

    private string $period = 'month';

    /**
     * @param \DateTimeInterface $since the first day of a month
     */
    public function __construct(private User $user, private \DateTimeInterface $since)
    {
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_goals')
            ->setCustomRepositoryClass(GoalRepository::class)
            ->addUniqueConstraint(['user_id', 'since'], 'mautomic_goal_uniq');

        $builder->addId();

        $builder->createManyToOne('user', User::class)
            ->addJoinColumn('user_id', 'id', false, false, 'CASCADE')
            ->build();

        $builder->addNamedField('since', 'date', 'since');
        $builder->createField('amount', 'decimal')->precision(15)->scale(2)->build();
        $builder->addNamedField('currency', 'string', 'currency');
        $builder->addNamedField('period', 'string', 'period');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getSince(): \DateTimeInterface
    {
        return $this->since;
    }

    public function getAmount(): string
    {
        return $this->amount;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getPeriod(): string
    {
        return $this->period;
    }

    public function set(string $amount, string $currency, string $period): self
    {
        $this->amount   = $amount;
        $this->currency = $currency;
        $this->period   = $period;

        return $this;
    }

    /**
     * The part of the goal for one month.
     */
    public function getMonthly(): float
    {
        return (float) $this->amount / (self::PERIODS[$this->period] ?? 1);
    }
}
