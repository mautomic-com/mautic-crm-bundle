<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealField;
use MauticPlugin\MautomicCrmBundle\Entity\DealFieldValue;
use MauticPlugin\MautomicCrmBundle\Entity\Note;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class DealPageTest extends MauticMysqlTestCase
{
    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();

        $pipeline = new Pipeline();
        $pipeline->setName('Sales Pipeline');
        $pipeline->setIsPublished(true);
        $this->em->persist($pipeline);

        $stage = new Stage();
        $stage->setName('Qualification');
        $stage->setPipeline($pipeline);
        $stage->setOrder(1);
        $stage->setProbability(25);
        $stage->setType('open');
        $pipeline->addStage($stage);
        $this->em->persist($stage);

        $this->deal = new Deal();
        $this->deal->setName('Website redesign');
        $this->deal->setPipeline($pipeline);
        $this->deal->setStage($stage);
        $this->deal->setIsPublished(true);
        $this->em->persist($this->deal);

        foreach (['contract' => 'Contract Number', 'region' => 'Sales Region'] as $alias => $label) {
            $field = new DealField();
            $field->setLabel($label);
            $field->setAlias($alias);
            $field->setType('text');
            $field->setIsPublished(true);
            $this->em->persist($field);
        }

        $this->em->flush();
    }

    public function testSummaryShowsTheKeyFacts(): void
    {
        $contact = new Lead();
        $contact->setFirstname('Anna');
        $contact->setLastname('Nowak');
        $this->em->persist($contact);

        $company = new Company();
        $company->setName('Acme');
        $this->em->persist($company);

        $owner = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $owner);

        $this->deal->setAmount('12500.50');
        $this->deal->setCurrency('EUR');
        $this->deal->setCloseDate(new \DateTime('2027-03-15'));
        $this->deal->setOwner($owner);
        $this->deal->setContact($contact);
        $this->deal->setCompany($company);
        $this->em->persist($this->deal);
        $this->em->flush();

        $page = $this->openDeal();

        $this->assertSame(
            ['12,500.50 EUR', '2027-03-15', $owner->getName(), 'Anna Nowak', 'Acme'],
            $page->filter('#deal-summary dd')->each(static fn (Crawler $value): string => trim($value->text()))
        );
    }

    public function testDealWithOnlyRequiredFieldsListsNoEmptyFields(): void
    {
        $page = $this->openDeal();

        $this->assertSame(['-', '-', '-', '-', '-'], $page->filter('#deal-summary dd')->each(static fn (Crawler $value): string => trim($value->text())));

        $about = $page->filter('#deal-about');
        $this->assertStringContainsString('Sales Pipeline', $about->text());
        $this->assertStringNotContainsString('Contract Number', $about->text());
        $this->assertCount(0, $about->filter('.crm-about__description'));
    }

    public function testAboutShowsDescriptionAndFilledCustomFields(): void
    {
        $field = $this->em->getRepository(DealField::class)->findOneBy(['alias' => 'contract']);
        $value = new DealFieldValue();
        $value->setDeal($this->deal);
        $value->setField($field);
        $value->setValue('0');
        $this->em->persist($value);
        $this->deal->setDescription('New site <script>alert(1)</script>before summer');
        $this->em->persist($this->deal);
        $this->em->flush();

        $about = $this->openDeal()->filter('#deal-about');

        $this->assertStringContainsString('before summer', $about->filter('.crm-about__description')->text());
        $this->assertCount(0, $about->filter('script'));
        $this->assertStringContainsString('Contract Number', $about->text());
        $this->assertStringNotContainsString('Sales Region', $about->text());
    }

    public function testNoteActionsAreNeutralIconsWithNames(): void
    {
        $note = new Note();
        $note->setText('Budget confirmed');
        $note->setType('call');
        $note->setDeal($this->deal);
        $note->setIsPublished(true);
        $this->em->persist($note);
        $this->em->flush();

        $notes = $this->openDeal()->filter('#deal-timeline');

        $this->assertStringContainsString('Budget confirmed', $notes->filter('article[data-type="note"]')->text());
        $this->assertSame(['Edit Note', 'Delete Note'], $notes->filter('.crm-note__actions a')->extract(['aria-label']));
        $this->assertCount(0, $notes->filter('.btn-danger'));
    }

    public function testStagesAreNotClickableWithoutEditPermission(): void
    {
        $html = self::getContainer()->get(Environment::class)->render('@MautomicCrm/Deal/_stages.html.twig', [
            'item'           => $this->deal,
            'pipelineStages' => $this->deal->getPipeline()->getStages()->toArray(),
            'canEdit'        => false,
        ]);
        $bar = new Crawler($html);

        $this->assertSame('Qualification', trim($bar->filter('[aria-current="step"]')->text()));
        $this->assertCount(0, $bar->filter('form, button'));
    }

    private function openDeal(): Crawler
    {
        $page = $this->client->request('GET', '/s/mautomic/deals/view/'.$this->deal->getId());
        $this->assertTrue($this->client->getResponse()->isOk());

        return $page;
    }
}
