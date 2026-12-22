<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Entity;

use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use PHPUnit\Framework\TestCase;

class DealPeopleTest extends TestCase
{
    public function testPrimaryContactIsOnTheDealAndComesFirst(): void
    {
        [$marta, $tom, $ola] = [new Lead(), new Lead(), new Lead()];
        $deal                = new Deal();
        $deal->setContact($marta);
        $deal->addPerson($tom, DealContact::ROLE_CHAMPION);
        $deal->addPerson($ola, DealContact::ROLE_FINANCE);
        $deal->setContact($ola);

        $this->assertSame([$ola, $marta, $tom], $this->contacts($deal));
        $this->assertSame([true, false, false], array_map(static fn (DealContact $person): bool => $person->isPrimary(), $deal->getPeople()));
        $this->assertSame(DealContact::ROLE_FINANCE, $deal->getPerson($ola)?->getRole());
    }

    public function testSameContactIsNotAddedTwice(): void
    {
        $marta = new Lead();
        $marta->setId(7);
        $sameContact = new Lead();
        $sameContact->setId(7);

        $deal = new Deal();
        $deal->addPerson($marta, DealContact::ROLE_CHAMPION);
        $deal->setContact($sameContact);

        $this->assertCount(1, $deal->getPeople());
        $this->assertTrue($deal->getPeople()[0]->isPrimary());
        $this->assertSame(DealContact::ROLE_CHAMPION, $deal->getPeople()[0]->getRole());
    }

    public function testCloneHasItsOwnListOfTheSamePeople(): void
    {
        [$marta, $tom] = [new Lead(), new Lead()];
        $deal          = new Deal();
        $deal->setContact($marta);
        $deal->addPerson($tom, DealContact::ROLE_CHAMPION);

        $clone = clone $deal;
        $clone->removePerson($clone->getPeople()[0]);

        $this->assertSame([$tom], $this->contacts($clone));
        $this->assertSame($clone, $clone->getPeople()[0]->getDeal());
        $this->assertSame(DealContact::ROLE_CHAMPION, $clone->getPeople()[0]->getRole());
        $this->assertSame([$marta, $tom], $this->contacts($deal));
    }

    /**
     * @return Lead[]
     */
    private function contacts(Deal $deal): array
    {
        return array_map(static fn (DealContact $person): Lead => $person->getContact(), $deal->getPeople());
    }
}
