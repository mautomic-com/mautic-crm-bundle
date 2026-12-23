<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Plugin;
use Mautic\PluginBundle\Event\PluginInstallEvent;
use Mautic\PluginBundle\Event\PluginUpdateEvent;
use MauticPlugin\MautomicCrmBundle\Entity\LostReason;
use MauticPlugin\MautomicCrmBundle\EventListener\DefaultLostReasonsSubscriber;

final class LostReasonControllerTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->em->createQuery('DELETE FROM '.LostReason::class)->execute();
    }

    public function testListIsManagedInTheSettings(): void
    {
        $page = $this->client->request('GET', '/s/mautomic-crm/settings/lost-reasons');
        $this->assertResponseIsSuccessful();
        $this->assertSame('Lost Reasons', trim($page->filter('.list-group-tabs .active a')->text()));

        $this->save('new', ['lost_reason[name]' => 'Second', 'lost_reason[order]' => '2', 'lost_reason[isPublished]' => '1']);
        $this->save('new', ['lost_reason[name]' => 'First', 'lost_reason[order]' => '1', 'lost_reason[isPublished]' => '1']);
        $this->assertSame(['First', 'Second'], $this->names());
        $this->assertSame(['First', 'Second'], $this->listed());

        $this->save('edit/'.$this->idOf('Second'), ['lost_reason[name]' => 'Zero', 'lost_reason[order]' => '0']);
        $this->assertSame(['Zero', 'First'], $this->listed());

        $this->client->request('POST', '/s/mautomic-crm/settings/lost-reasons/delete/'.$this->idOf('Zero'));
        $this->assertSame(['First'], $this->names());
    }

    public function testReasonNeedsAName(): void
    {
        $this->save('new', ['lost_reason[name]' => '']);

        $this->assertStringContainsString('Enter a reason.', (string) $this->client->getResponse()->getContent());
        $this->assertSame([], $this->names());
    }

    public function testInstallationStartsWithAList(): void
    {
        $subscriber = static::getContainer()->get(DefaultLostReasonsSubscriber::class);

        $subscriber->onInstall(new PluginInstallEvent($this->plugin('OtherBundle'), null, null));
        $this->assertSame([], $this->names());

        $subscriber->onInstall(new PluginInstallEvent($this->plugin('MautomicCrmBundle'), null, null));
        $subscriber->onInstall(new PluginInstallEvent($this->plugin('MautomicCrmBundle'), null, null));
        $this->assertSame(DefaultLostReasonsSubscriber::REASONS, $this->names());
    }

    public function testUpdateAddsTheListOnlyOnce(): void
    {
        $subscriber = static::getContainer()->get(DefaultLostReasonsSubscriber::class);

        // The user has removed every reason since; a later update must not bring them back
        $subscriber->onUpdate(new PluginUpdateEvent($this->plugin('MautomicCrmBundle'), '1.0.6-beta', null, null));
        $this->assertSame([], $this->names());

        $subscriber->onUpdate(new PluginUpdateEvent($this->plugin('MautomicCrmBundle'), '1.0.5-beta', null, null));
        $this->assertSame(DefaultLostReasonsSubscriber::REASONS, $this->names());
    }

    /**
     * @param array<string, string> $values
     */
    private function save(string $action, array $values): void
    {
        $page = $this->client->request('GET', '/s/mautomic-crm/settings/lost-reasons/'.$action);
        $this->assertResponseIsSuccessful();
        $this->client->submit($page->selectButton('Save')->form($values));
        $this->assertResponseIsSuccessful();
    }

    /**
     * @return string[]
     */
    private function names(): array
    {
        return $this->connection->fetchFirstColumn('SELECT name FROM '.MAUTIC_TABLE_PREFIX.'mautomic_lost_reasons ORDER BY reason_order');
    }

    /**
     * @return string[]
     */
    private function listed(): array
    {
        return array_map(trim(...), $this->client->request('GET', '/s/mautomic-crm/settings/lost-reasons')->filter('#lostReasonTable tbody tr td:nth-child(2) > a')->extract(['_text']));
    }

    private function idOf(string $name): int
    {
        return (int) $this->connection->fetchOne('SELECT id FROM '.MAUTIC_TABLE_PREFIX.'mautomic_lost_reasons WHERE name = ?', [$name]);
    }

    private function plugin(string $bundle): Plugin
    {
        $plugin = new Plugin();
        $plugin->setBundle($bundle);

        return $plugin;
    }
}
