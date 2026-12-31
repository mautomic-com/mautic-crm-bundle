<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Unit\Mail;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Apps;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Providers;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\SignIn;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\TokenClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SignInTest extends TestCase
{
    /**
     * Behind a proxy that ends HTTPS, Mautic can think that it is open over HTTP.
     */
    #[DataProvider('getAddresses')]
    public function testRedirectAddress(string $site, string $expected): void
    {
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn('http://crm.example.com/back');
        $parameters = $this->createMock(CoreParametersHelper::class);
        $parameters->method('get')->with('site_url')->willReturn($site);
        $signIn = new SignIn($this->createMock(Apps::class), $this->createMock(Providers::class), $this->createMock(TokenClient::class), $urls, $parameters);

        $this->assertSame($expected, $signIn->getRedirectUri());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getAddresses(): iterable
    {
        yield 'https in the settings' => ['https://crm.example.com', 'https://crm.example.com/back'];
        yield 'http in the settings' => ['http://crm.example.com', 'http://crm.example.com/back'];
        yield 'another address' => ['https://other.example.com', 'http://crm.example.com/back'];
        yield 'none' => ['', 'http://crm.example.com/back'];
    }
}
