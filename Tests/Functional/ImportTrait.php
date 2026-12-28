<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional;

use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Uploads a file, looks at the preview and imports it, for functional tests.
 */
trait ImportTrait
{
    private string $folder;

    /**
     * Before parent::setUp().
     */
    private function setUpImport(): void
    {
        $this->folder                                 = sys_get_temp_dir().'/crm-imports-'.bin2hex(random_bytes(4));
        $this->configParams['mautomic_crm_files_dir'] = $this->folder;
    }

    private function removeImportFolder(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    private function upload(string $csv, string $type = 'deals', bool $isHubSpot = false): Crawler
    {
        $this->em->clear();
        $page  = $this->client->request('GET', '/s/mautomic/imports/'.$type.($isHubSpot ? '?hubspot=1' : ''));
        $this->assertResponseIsSuccessful();
        $path = (string) tempnam(sys_get_temp_dir(), 'crm');
        file_put_contents($path, $csv);

        $this->client->followRedirects(false);
        $this->client->request('POST', (string) $page->filter('#import-upload')->attr('action'), ['_token' => $page->filter('#import-upload [name=_token]')->attr('value')], ['file' => new UploadedFile($path, 'export.csv', 'text/csv', null, true)]);
        $page = $this->client->followRedirect();
        $this->client->followRedirects(true);
        $this->assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @param string $task the button: update or import
     */
    private function send(Form $form, string $task): Crawler
    {
        return $this->client->request('POST', $form->getUri(), ['task' => $task] + $form->getPhpValues());
    }

    /**
     * Clicks Import and does what the page with the progress does.
     */
    private function import(Crawler $page): Crawler
    {
        $form = $page->filter('#import-options')->form();
        $page = $this->send($form, 'import');
        $this->assertSame('running', $page->filter('#import-result')->attr('data-status'));

        $this->setCsrfHeader();
        $this->client->request('POST', $form->getUri().'/run', ['_token' => $form['_token']->getValue()]);
        $this->assertResponseIsSuccessful();
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertTrue($answer['done'], (string) $this->client->getResponse()->getContent());
        $this->assertSame($answer['total'], $answer['processed']);

        return $this->client->request('GET', $form->getUri());
    }

    /**
     * @return string[]
     */
    private function counts(Crawler $page): array
    {
        return $page->filter('.crm-import__counts dd')->each(static fn (Crawler $count): string => $count->text());
    }

    /**
     * @return array<string, Deal>
     */
    private function deals(): array
    {
        $this->em->clear();
        $deals = [];
        foreach ($this->em->getRepository(Deal::class)->findBy([], ['id' => 'ASC']) as $deal) {
            $deals[(string) $deal->getName()] = $deal;
        }

        return $deals;
    }

    private function download(?string $url): string
    {
        $this->client->request('GET', (string) $url);
        $this->assertResponseIsSuccessful();

        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);

        return $response->getFile()->getContent();
    }
}
