<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\DomCrawler\Crawler;

class SettingsControllerTest extends MauticMysqlTestCase
{
    use UsersTrait;

    private const URL = '/s/mautomic-crm/settings';

    public function testSaveSettings(): void
    {
        $this->submit(['file_types' => '.PDF, dwg pdf', 'file_max_size' => '3']);

        $settings = static::getContainer()->get(CrmSettings::class);
        $this->assertSame(['pdf', 'dwg'], $settings->getFileTypes());
        $this->assertLessThanOrEqual(3 * 1024 * 1024, $settings->getMaxFileSize());
        $this->assertSame('pdf, dwg', $this->client->request('GET', self::URL)->filter('#crm_settings_file_types')->attr('value'));
    }

    public function testDangerousTypesAreRefused(): void
    {
        $page = $this->submit(['file_types' => 'pdf, php, html']);

        $this->assertStringContainsString('could run them: php, html', $page->text());
        $this->assertNotContains('php', static::getContainer()->get(CrmSettings::class)->getFileTypes());
    }

    public function testOnlyPeopleWithPermissionChangeSettings(): void
    {
        // Enough to work with deals, and until 1.0.10 also to delete custom fields
        $this->loginAs($this->createUser('julia', ['mautomic_crm:deals' => ['full']]));
        foreach ([self::URL, self::URL.'/deal-fields', self::URL.'/lost-reasons'] as $url) {
            $this->client->request('GET', $url);
            $this->assertSame(403, $this->client->getResponse()->getStatusCode(), $url);
        }

        $this->loginAs($this->createUser('manager', ['mautomic_crm:settings' => ['full']]));
        foreach ([self::URL, self::URL.'/deal-fields', self::URL.'/lost-reasons', self::URL.'/deal-fields/new'] as $url) {
            $this->client->request('GET', $url);
            $this->assertSame(200, $this->client->getResponse()->getStatusCode(), $url);
        }
    }

    public function testPermissionsHaveNamesOnTheRolePage(): void
    {
        $page = $this->client->request('GET', '/s/roles/new')->text();

        $this->assertStringContainsString('Deals - User has access to', $page);
        $this->assertStringContainsString('CRM settings - User has access to', $page);
        $this->assertStringNotContainsString('mautomic_crm.permissions', $page);
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(array $values): Crawler
    {
        $form = $this->client->request('GET', self::URL)->filter('form[name="crm_settings"]')->form();
        foreach ($values as $name => $value) {
            $form["crm_settings[{$name}]"] = $value;
        }

        return $this->client->submit($form);
    }
}
