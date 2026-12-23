<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\EventListener;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignContact;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealContact;
use MauticPlugin\MautomicCrmBundle\Entity\Pipeline;
use MauticPlugin\MautomicCrmBundle\Entity\Stage;
use MauticPlugin\MautomicCrmBundle\Event\DealStageChangedEvent;
use MauticPlugin\MautomicCrmBundle\MautomicCrmEvents;
use MauticPlugin\MautomicCrmBundle\Model\DealModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Runs real campaigns: "Deal stage changed", then "Send email".
 */
class CampaignStageDecisionTest extends MauticMysqlTestCase
{
    /** @var array<string, Stage> */
    private array $stages = [];

    private Lead $primary;

    private Lead $second;

    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();

        $pipeline = new Pipeline();
        $pipeline->setName('New business');
        foreach (['Qualified', 'Proposal', 'Won'] as $order => $name) {
            $stage = new Stage();
            $stage->setName($name);
            $stage->setOrder($order);
            $stage->setType('Won' === $name ? 'won' : 'open');
            $pipeline->addStage($stage);
            $this->stages[$name] = $stage;
        }
        $this->em->persist($pipeline);

        $this->primary = $this->createContact('primary@example.com');
        $this->second  = $this->createContact('second@example.com');

        $this->deal = new Deal();
        $this->deal->setName('Website rebuild');
        $this->deal->setPipeline($pipeline);
        $this->deal->setStage($this->stages['Qualified']);
        $this->deal->setContact($this->primary);
        $this->deal->addPerson($this->second, DealContact::ROLE_CHAMPION);
        $this->em->persist($this->deal);
        $this->em->flush();
    }

    #[DataProvider('routeProvider')]
    public function testThePrimaryContactFollowsTheYesPath(string $route): void
    {
        $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId()]);

        $this->move('Proposal', $route);

        $this->assertSame(['primary@example.com'], $this->getRecipients());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routeProvider(): iterable
    {
        yield 'board' => ['board'];
        yield 'form' => ['form'];
        yield 'API' => ['api'];
        yield 'campaign or other code' => ['model'];
    }

    public function testAnotherStageDoesNothing(): void
    {
        $campaign = $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId()]);

        $this->move('Won');

        $this->assertSame([], $this->getRecipients());
        $this->assertSame(0, $this->countLogs($campaign));

        // The contact is still waiting for the decision
        $this->move('Proposal');
        $this->assertSame(['primary@example.com'], $this->getRecipients());
    }

    public function testThePreviousStageCanBeChosen(): void
    {
        $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId(), 'from_stage' => $this->stages['Won']->getId()]);

        $this->move('Proposal');
        $this->assertSame([], $this->getRecipients());

        $this->move('Won');
        $this->move('Proposal');
        $this->assertSame(['primary@example.com'], $this->getRecipients());
    }

    public function testAllPeopleOnTheDealCanBeIncluded(): void
    {
        $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId(), 'all_people' => 1]);

        $this->move('Proposal');

        $this->assertSame(['primary@example.com', 'second@example.com'], $this->getRecipients());
    }

    public function testOnlyContactsOfTheCampaignAreAffected(): void
    {
        $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId(), 'all_people' => 1], [$this->second]);

        $this->move('Proposal');

        $this->assertSame(['second@example.com'], $this->getRecipients());
    }

    public function testAnActionCanWaitAfterTheDecision(): void
    {
        $campaign = $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId()], null, 3);

        $this->move('Proposal');

        $this->assertSame([], $this->getRecipients());
        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['campaign' => $campaign->getId(), 'isScheduled' => true]);
        $this->assertCount(1, $logs);
        $this->assertSame((new \DateTime('+3 days'))->format('Y-m-d'), $logs[0]->getTriggerDate()->format('Y-m-d'));
    }

    public function testItWorksForAUserWhoBlockedTrackingInTheirBrowser(): void
    {
        $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId()]);
        $this->client->getCookieJar()->set(new Cookie('Blocked-Tracking', '1'));

        $this->move('Proposal');

        $this->assertSame(['primary@example.com'], $this->getRecipients());
    }

    public function testAStageChangedMeanwhileWaitsForItsTurn(): void
    {
        $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId(), 'all_people' => 1]);
        $this->createCampaign(['to_stage' => $this->stages['Won']->getId()]);

        // Stands for a campaign that moves the deal on: it happens while the first change is being handled
        $moved = false;
        static::getContainer()->get(EventDispatcherInterface::class)->addListener(
            MautomicCrmEvents::ON_CAMPAIGN_DEAL_STAGE_CHANGED,
            function () use (&$moved): void {
                if (!$moved) {
                    $moved = true;
                    $this->move('Won', 'model');
                }
            }
        );
        $this->move('Proposal', 'model');

        $this->assertSame(['primary@example.com', 'primary@example.com', 'second@example.com'], $this->getRecipients());
    }

    public function testAFailingCampaignDoesNotStopTheDeal(): void
    {
        $this->createCampaign(['to_stage' => $this->stages['Proposal']->getId()]);
        static::getContainer()->get(EventDispatcherInterface::class)->addListener(
            MautomicCrmEvents::ON_CAMPAIGN_DEAL_STAGE_CHANGED,
            static fn () => throw new \RuntimeException('Broken campaign'),
            100
        );

        $this->move('Proposal', 'model');

        $this->em->clear();
        $this->assertSame('Proposal', $this->em->find(Deal::class, $this->deal->getId())?->getStage()?->getName());
        $this->assertSame([], $this->getRecipients());
    }

    public function testEveryStageChangeIsAnnouncedOnce(): void
    {
        $changes = [];
        static::getContainer()->get(EventDispatcherInterface::class)->addListener(
            MautomicCrmEvents::DEAL_STAGE_CHANGED,
            static function (DealStageChangedEvent $event) use (&$changes): void {
                $changes[] = $event->getChange()->getFromName().' > '.$event->getChange()->getToName();
            }
        );

        $this->move('Proposal', 'model');
        $this->deal->setName('Renamed');
        static::getContainer()->get(DealModel::class)->saveEntity($this->deal);

        $this->assertSame(['Qualified > Proposal'], $changes);
    }

    public function testTheBuilderAsksForTheStage(): void
    {
        $this->setCsrfHeader();
        $url = '/s/campaigns/events/new?campaignId=mautic_1&type=deal.stage_changed&eventType=decision&anchor=leadsource&anchorEventType=source&campaignId=mautic_1';
        $this->client->xmlHttpRequest('GET', $url);
        $this->assertResponseIsSuccessful();
        $html = (string) (json_decode((string) $this->client->getResponse()->getContent(), true)['newContent'] ?? '');
        $form = (new Crawler($html, 'https://localhost'))->filter('form[name=campaignevent]');

        $this->assertSame(
            ['Choose a stage', 'New business > Qualified', 'New business > Proposal', 'New business > Won'],
            $form->filter('select[name="campaignevent[properties][to_stage]"] option')->each(static fn (Crawler $option): string => trim($option->text()))
        );
        $this->assertSame('Any stage', trim($form->filter('select[name="campaignevent[properties][from_stage]"] option')->first()->text()));
        $this->assertCount(2, $form->filter('input[name="campaignevent[properties][all_people]"]'));
    }

    private function move(string $stage, string $route = 'board'): void
    {
        $id      = $this->deal->getId();
        $stageId = $this->stages[$stage]->getId();

        if ('model' === $route) {
            $this->deal->setStage($this->em->find(Stage::class, $stageId));
            static::getContainer()->get(DealModel::class)->saveEntity($this->deal);

            return;
        }

        if ('board' === $route) {
            $this->setCsrfHeader();
            $this->client->xmlHttpRequest('POST', "/s/mautomic/deals/{$id}/stage", ['stageId' => $stageId]);
        } elseif ('api' === $route) {
            $this->client->request('PATCH', "/api/mautomic/deals/{$id}/edit", ['stage' => $stageId]);
        } else {
            $form = $this->client->request('GET', '/s/mautomic/deals/edit/'.$id)->selectButton('Save')->form();
            $form['deal[stage]']->setValue((string) $stageId);
            $this->client->submit($form);
        }
        $this->assertResponseIsSuccessful();
    }

    /**
     * @param array<string, mixed> $decision
     * @param Lead[]|null          $contacts everyone on the deal by default
     */
    private function createCampaign(array $decision, ?array $contacts = null, int $waitDays = 0): Campaign
    {
        $email = new Email();
        $email->setName('Any questions about the proposal?');
        $email->setSubject('Any questions about the proposal?');
        $email->setCustomHtml('<html><body>Hello</body></html>');
        $email->setEmailType('template');
        $email->setIsPublished(true);
        $this->em->persist($email);

        $campaign = new Campaign();
        $campaign->setName('Proposal follow-up');
        $campaign->setIsPublished(true);
        $campaign->setPublishUp(new \DateTime('-1 day'));
        $this->em->persist($campaign);
        $this->em->flush();

        $stageChanged = new Event();
        $stageChanged->setCampaign($campaign);
        $stageChanged->setName('Stage changed');
        $stageChanged->setType('deal.stage_changed');
        $stageChanged->setEventType(Event::TYPE_DECISION);
        $stageChanged->setProperties($decision);
        $stageChanged->setOrder(1);
        $this->em->persist($stageChanged);

        $send = new Event();
        $send->setCampaign($campaign);
        $send->setParent($stageChanged);
        $send->setDecisionPath(Event::PATH_ACTION);
        $send->setName('Send email');
        $send->setType('email.send');
        $send->setEventType(Event::TYPE_ACTION);
        $send->setChannel('email');
        $send->setChannelId($email->getId());
        $send->setProperties(['email' => $email->getId(), 'email_type' => 'transactional']);
        $send->setTriggerMode(0 === $waitDays ? Event::TRIGGER_MODE_IMMEDIATE : Event::TRIGGER_MODE_INTERVAL);
        if (0 !== $waitDays) {
            $send->setTriggerInterval($waitDays);
            $send->setTriggerIntervalUnit('d');
        }
        $send->setOrder(2);
        $this->em->persist($send);
        $stageChanged->addChild($send);

        foreach ($contacts ?? [$this->primary, $this->second] as $contact) {
            $member = new CampaignContact();
            $member->setCampaign($campaign);
            $member->setLead($contact);
            $member->setDateAdded(new \DateTime());
            $this->em->persist($member);
        }
        $this->em->flush();

        return $campaign;
    }

    private function createContact(string $email): Lead
    {
        $contact = new Lead();
        $contact->setFirstname('Test');
        $contact->setEmail($email);
        $this->em->persist($contact);

        return $contact;
    }

    private function countLogs(Campaign $campaign): int
    {
        return $this->em->getRepository(LeadEventLog::class)->count(['campaign' => $campaign->getId()]);
    }

    /**
     * @return string[] sorted, from the emails Mautic recorded as sent
     */
    private function getRecipients(): array
    {
        return $this->connection->fetchFirstColumn('SELECT email_address FROM '.MAUTIC_TABLE_PREFIX.'email_stats ORDER BY email_address');
    }
}
