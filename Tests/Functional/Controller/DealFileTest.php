<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Deal;
use MauticPlugin\MautomicCrmBundle\Entity\DealFile;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Helper\DealFileStorage;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class DealFileTest extends MauticMysqlTestCase
{
    use RecordsTrait;
    use UsersTrait;

    private string $folder;

    private Deal $deal;

    protected function setUp(): void
    {
        $this->folder                               = sys_get_temp_dir().'/crm-files-'.bin2hex(random_bytes(4));
        $this->configParams['mautomic_crm_files_dir'] = $this->folder;
        parent::setUp();

        $this->deal = $this->createDeal('Website', $this->createPipeline());
        $this->em->flush();
    }

    protected function beforeTearDown(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    public function testAddDownloadAndDelete(): void
    {
        $page = $this->upload(['Ofertą "v2".pdf' => 'the quote', 'notes.txt' => 'some notes']);

        $this->assertStringContainsString('Files (2)', $page->filter('#deal-files h4')->text());
        $this->assertStringContainsString('9 B · Admin User ·', $page->filter('#deal-files')->text());
        $this->assertCount(2, $page->filter('#deal-timeline [data-type="file"]'));

        $file = $this->file('Ofertą "v2".pdf');
        $path = static::getContainer()->get(DealFileStorage::class)->getPath($file);
        $this->assertStringStartsWith($this->folder.'/'.$this->deal->getId().'/', $path);
        $this->assertSame('', pathinfo($path, PATHINFO_EXTENSION));

        $this->client->request('GET', $this->url($file));
        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame('the quote', $response->getFile()->getContent());
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString("filename*=utf-8''Ofert%C4%85", (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));

        $page = $this->client->request('GET', $this->dealUrl());
        $this->client->submit($page->filter('#deal-files form[action="'.$this->url($file).'/delete"]')->form());
        $this->assertFileDoesNotExist($path);
        $this->assertCount(1, $this->em->getRepository(DealFile::class)->findAll());
    }

    public function testFilesOfOtherTypesAndLargeOnesAreRefused(): void
    {
        static::getContainer()->get(CrmSettings::class)->save([CrmSettings::FILE_MAX_SIZE => 1]);

        $page = $this->upload(['shell.php' => '<?php', 'noextension' => 'x', 'big.pdf' => str_repeat('x', 1024 * 1024 + 1), 'good.pdf' => 'x']);

        $this->assertStringContainsString('shell.php was not added: files of this type are not allowed. Allowed: pdf, doc', $page->text());
        $this->assertStringContainsString('noextension was not added', $page->text());
        $this->assertStringContainsString('big.pdf was not added: it is larger than 1 MB', $page->text());
        $this->assertSame(['good.pdf'], array_map(static fn (DealFile $file): string => $file->getName(), $this->em->getRepository(DealFile::class)->findAll()));
        $this->assertCount(1, glob($this->folder.'/*/*') ?: []);
    }

    public function testAFormWithoutItsTokenAddsNothing(): void
    {
        $page = $this->post('wrong', [$this->createUpload('a.pdf', 'x')]);

        $this->assertStringContainsString('open for too long', $page->text());

        $this->assertCount(0, $this->em->getRepository(DealFile::class)->findAll());
    }

    public function testFilesNeedAccessToTheDeal(): void
    {
        $this->upload(['quote.pdf' => 'secret']);
        $file  = $this->file('quote.pdf');
        $other = $this->createDeal('Deal of Julia', $this->deal->getPipeline(), 'Lead', $julia = $this->createUser('julia', self::OWN));
        $this->em->flush();

        $this->loginAs($julia);
        $this->client->request('GET', $this->url($file));
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/s/mautomic/deals/'.$other->getId().'/files/'.$file->getId());
        $this->assertSame(404, $this->client->getResponse()->getStatusCode(), 'Another deal in the address changes nothing.');
        $this->client->request('POST', $this->dealFilesUrl(), [], ['files' => [$this->createUpload('a.pdf', 'x')]]);
        $this->assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->loginAs($this->createUser('viewer', ['mautomic_crm:deals' => ['viewown', 'viewother']]));
        $page = $this->client->request('GET', $this->dealUrl());
        $this->assertCount(1, $page->filter('.crm-file'));
        $this->assertCount(0, $page->filter('#deal-files form'), 'Whoever only views the deal can only download.');
        $this->client->request('GET', $this->url($file));
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->logoutUser();
        $this->client->followRedirects(false);
        $this->client->request('GET', $this->url($file));
        $this->assertTrue($this->client->getResponse()->isRedirect());
        $this->assertStringContainsString('/s/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testDeletingTheDealDeletesItsFiles(): void
    {
        $this->upload(['one.pdf' => 'x']);
        $second = $this->createDeal('Second', $this->deal->getPipeline());
        $this->em->flush();
        $first    = $this->folder.'/'.$this->deal->getId();
        $secondId = $second->getId();
        $this->assertDirectoryExists($first);
        (new Filesystem())->dumpFile($this->folder.'/'.$second->getId().'/file', 'x');

        $this->client->request('POST', '/s/mautomic/deals/delete/'.$this->deal->getId());
        $this->assertDirectoryDoesNotExist($first);

        $this->client->request('POST', '/s/mautomic/deals/batchDelete?ids='.json_encode([$secondId]));
        $this->assertDirectoryDoesNotExist($this->folder.'/'.$secondId);
    }

    /**
     * @param array<string, string> $contents name => content
     */
    private function upload(array $contents): Crawler
    {
        $token = $this->client->request('GET', $this->dealUrl())->filter('#deal-file-add input[name="_token"]')->attr('value');
        $files = array_map($this->createUpload(...), array_keys($contents), $contents);

        return $this->post($token, $files);
    }

    /**
     * @param UploadedFile[] $files
     */
    private function post(string $token, array $files): Crawler
    {
        // The test client can't follow a redirect of a request with files by itself
        $this->client->followRedirects(false);
        $this->client->request('POST', $this->dealFilesUrl(), ['_token' => $token], ['files' => $files]);
        $this->client->followRedirects();

        return $this->client->followRedirect();
    }

    private function createUpload(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'crm');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function file(string $name): DealFile
    {
        $file = $this->em->getRepository(DealFile::class)->findOneBy(['name' => $name]);
        $this->assertInstanceOf(DealFile::class, $file);

        return $file;
    }

    private function url(DealFile $file): string
    {
        return $this->dealFilesUrl().'/'.$file->getId();
    }

    private function dealFilesUrl(): string
    {
        return '/s/mautomic/deals/'.$this->deal->getId().'/files';
    }

    private function dealUrl(): string
    {
        return '/s/mautomic/deals/view/'.$this->deal->getId();
    }
}
