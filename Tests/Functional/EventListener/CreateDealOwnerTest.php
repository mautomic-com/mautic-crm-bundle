<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignContact;
use Mautic\CoreBundle\Entity\Notification;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Form\Type\CreateDealActionType;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\Form\FormFactoryInterface;

/**
 * Who gets the deals that a campaign creates, and in which currency they are.
 */
class CreateDealOwnerTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    private Pipeline $pipeline;

    private User $julia;

    private User $adam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pipeline = $this->createPipeline();
        $this->julia    = $this->createUser('julia', self::OWN);
        $this->adam     = $this->createUser('adam', self::OWN);
    }

    public function testTheOwnerOfTheContact(): void
    {
        $this->createContact('Anna')->setOwner($this->julia);
        $this->createContact('Bea')->setOwner($this->julia);
        $this->createContact('Celia')->setOwner($this->adam);
        $this->createContact('Nobodys');
        $this->runCampaign(['owner' => CreateDealActionType::CONTACT_OWNER]);

        $this->assertSame(['For Anna' => 'julia', 'For Bea' => 'julia', 'For Celia' => 'adam', 'For Nobodys' => null], $this->owners());

        // One notification for each person, however many deals there are
        $notifications = $this->notifications();
        $this->assertCount(2, $notifications);
        $this->assertSame('2 new deals', $notifications['julia']->getHeader());
        $this->assertStringContainsString('The campaign New &lt;b&gt;leads&lt;/b&gt; made you the owner.', $notifications['julia']->getMessage());
        $this->assertStringContainsString('/s/mautomic/deals">Open the deals</a>', $notifications['julia']->getMessage());
        $this->assertSame('For Celia', $notifications['adam']->getHeader());
        $this->assertMatchesRegularExpression('#/s/mautomic/deals/view/\d+">Open the deal</a>#', $notifications['adam']->getMessage());
    }

    public function testAChosenUser(): void
    {
        $this->createContact('Anna')->setOwner($this->julia);
        $this->runCampaign(['owner' => (string) $this->adam->getId()]);

        $this->assertSame(['For Anna' => 'adam'], $this->owners());
        $this->assertSame(['adam'], array_keys($this->notifications()));
    }

    public function testAnEarlierCampaignStillCreatesDealsWithoutAnOwner(): void
    {
        $this->createContact('Anna')->setOwner($this->julia);
        $this->runCampaign([]);

        $this->assertSame(['For Anna' => null], $this->owners());
        $this->assertSame([], $this->notifications());
    }

    public function testTheFormOfTheAction(): void
    {
        $this->assertSame(CreateDealActionType::CONTACT_OWNER, $this->ownerInForm([]));
        $this->assertSame(CreateDealActionType::NOBODY, $this->ownerInForm(['name' => 'From before', 'pipeline' => 1]));
        $this->assertSame((string) $this->adam->getId(), $this->ownerInForm(['name' => 'Chosen', 'pipeline' => 1, 'owner' => (string) $this->adam->getId()]));

        // The account of a chosen person can be turned off, and the campaign can still be saved
        $this->adam->setIsPublished(false);
        $this->em->persist($this->adam);
        $this->em->flush();
        $labels = fn (array $data): string => json_encode(static::getContainer()->get(FormFactoryInterface::class)->create(CreateDealActionType::class, $data)->createView()['owner']->vars['choices'], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Test, Adam', $labels(['name' => 'Chosen', 'owner' => (string) $this->adam->getId()]));
        $this->assertStringNotContainsString('Test, Adam', $labels([]));
    }

    public function testTheUsualCurrency(): void
    {
        $this->createDeal('Before', $this->pipeline, 'Lead', null, '10', 'PLN');
        $this->createContact('Anna');
        $this->runCampaign(['amount' => '100']);
        $this->assertSame('PLN', $this->em->getRepository(Deal::class)->findOneBy(['name' => 'For Anna'])?->getCurrency());
    }

    /**
     * @param array<string, mixed> $data
     */
    private function ownerInForm(array $data): mixed
    {
        return static::getContainer()->get(FormFactoryInterface::class)->create(CreateDealActionType::class, $data)->get('owner')->getData();
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function runCampaign(array $properties): void
    {
        $this->em->flush();
        $campaign = new Campaign();
        $campaign->setName('New <b>leads</b>');
        $campaign->setIsPublished(true);
        $this->em->persist($campaign);

        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Create deal');
        $event->setType('deal.create');
        $event->setEventType(Event::TYPE_ACTION);
        $event->setTriggerMode(Event::TRIGGER_MODE_IMMEDIATE);
        $event->setProperties($properties + ['name' => 'For {contactfield=firstname}', 'pipeline' => $this->pipeline->getId()]);
        $event->setOrder(1);
        $this->em->persist($event);

        foreach ($this->em->getRepository(Lead::class)->findAll() as $contact) {
            $member = new CampaignContact();
            $member->setCampaign($campaign);
            $member->setLead($contact);
            $member->setDateAdded(new \DateTime());
            $this->em->persist($member);
        }
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
        $this->em->clear();
    }

    /**
     * @return array<string, string|null> user names by the name of the deal
     */
    private function owners(): array
    {
        $owners = [];
        foreach ($this->em->getRepository(Deal::class)->findBy([], ['name' => 'ASC']) as $deal) {
            $owners[(string) $deal->getName()] = $deal->getOwner()?->getUserIdentifier();
        }

        return $owners;
    }

    /**
     * @return array<string, Notification> by the name of the user
     */
    private function notifications(): array
    {
        $notifications = [];
        foreach ($this->em->getRepository(Notification::class)->findBy(['type' => 'mautomic_crm']) as $notification) {
            $name = $notification->getUser()->getUserIdentifier();
            $this->assertArrayNotHasKey($name, $notifications);
            $notifications[$name] = $notification;
        }

        return $notifications;
    }
}
