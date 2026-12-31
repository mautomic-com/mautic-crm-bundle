<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MautomicCrmBundle\Entity\Mailbox;
use MauticPlugin\MautomicCrmBundle\Entity\MailMessage;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\AccessTokens;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Apps;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Provider;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Providers;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\Token;
use MauticPlugin\MautomicCrmBundle\Mail\OAuth\TokenClient;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\MailTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\RecordsTrait;
use MauticPlugin\MautomicCrmBundle\Tests\Functional\UsersTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Signing in with Google and Microsoft. Their pages are played by this test, and their mail servers by ours.
 */
final class MailboxSignInTest extends MauticMysqlTestCase
{
    use MailTrait;
    use RecordsTrait;
    use UsersTrait;

    private const APPS     = '/s/mautomic-crm/settings/mailbox-apps';
    private const MAILBOX  = '/s/mautomic-crm/settings/mailboxes';
    private const CALLBACK = '/s/mautomic-crm/mailbox-signed-in';

    /** @var array<int, array<string, string>> what the CRM asked the provider for */
    private array $requests = [];

    /** @var array<int, array{int, array<string, mixed>}> what the provider answers, one after the other */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startMailServer();
        $this->setAccess('access-1');

        // The real addresses, but our mail server
        $server = static fn (int $port): array => ['host' => '127.0.0.1', 'port' => $port, 'security' => Mailbox::NONE];
        static::getContainer()->set(Providers::class, new class(static::getContainer()->get(Apps::class), $server($this->mailPorts['imap']), $server($this->mailPorts['smtp'])) extends Providers {
            /**
             * @param array{host: string, port: int, security: string} $imap
             * @param array{host: string, port: int, security: string} $smtp
             */
            public function __construct(Apps $apps, private readonly array $imap, private readonly array $smtp)
            {
                parent::__construct($apps);
            }

            public function get(Mailbox $mailbox): Provider
            {
                $real = parent::get($mailbox);

                return new Provider($real->authorizeUrl, $real->tokenUrl, $real->scopes, $real->mailScope, $real->parameters, $this->imap, $this->smtp);
            }
        });

        static::getContainer()->set(TokenClient::class, new TokenClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            parse_str((string) $options['body'], $body);
            $this->requests[] = ['url' => $method.' '.$url] + $body;
            [$status, $answer] = array_shift($this->answers) ?? $this->fail('Nobody expected a request to '.$url);

            return new MockResponse(json_encode($answer, JSON_THROW_ON_ERROR), ['http_code' => $status]);
        })));
    }

    protected function beforeTearDown(): void
    {
        $this->stopMailServer();
    }

    public function testMailboxIsConnectedWithoutAPassword(): void
    {
        $this->submitApps(['google_id' => 'google-id', 'google_secret' => 'google-secret']);
        $page = $this->submitMailbox(['mailbox[auth]' => 'google', 'mailbox[imapHost]' => 'evil.test', 'mailbox[smtpHost]' => 'evil.test']);
        // A token never goes to a server that somebody types in
        $mailbox = $this->getMailbox();
        $this->assertSame(['127.0.0.1', '127.0.0.1', ''], [$mailbox->getImapHost(), $mailbox->getSmtpHost(), $mailbox->getPassword()]);
        $this->assertStringContainsString('One more step: sign in with Google as sales@example.com.', $page->filter('#mailbox-sign-in')->text());

        $query = $this->start($page, 'https://accounts.google.com/o/oauth2/v2/auth?');
        $this->assertSame(['google-id', 'code', 'openid email https://mail.google.com/', 'S256', 'sales@example.com', 'offline', 'consent'], [$query['client_id'], $query['response_type'], $query['scope'], $query['code_challenge_method'], $query['login_hint'], $query['access_type'], $query['prompt']]);
        $this->assertStringEndsWith(self::CALLBACK, $query['redirect_uri']);
        $this->assertStringNotContainsString('google-secret', implode(' ', $query));

        $this->answers[] = [200, $this->getTokens()];
        $page            = $this->client->request('GET', self::CALLBACK, ['state' => $query['state'], 'code' => 'the-code']);
        $this->assertStringContainsString('Mailbox connected.', $page->text());

        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame(['POST https://oauth2.googleapis.com/token', 'authorization_code', 'the-code', 'google-id', 'google-secret', $query['redirect_uri']], [$request['url'], $request['grant_type'], $request['code'], $request['client_id'], $request['client_secret'], $request['redirect_uri']]);
        $this->assertSame($query['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '='));

        $mailbox = $this->getMailbox();
        $this->assertStringNotContainsString('access-1', (string) $mailbox->getToken());
        $page = $this->client->request('GET', self::MAILBOX.'/edit/'.$mailbox->getId());
        $this->assertStringContainsString('Connected as sales@example.com.', $page->filter('#mailbox-sign-in')->text());
        foreach (['access-1', 'refresh-1', 'google-secret', (string) $mailbox->getToken()] as $secret) {
            $this->assertStringNotContainsString($secret, $page->html());
        }

        // Reading and answering work with the token alone
        $this->putMail(1, 'q1@client.test', 'anna@client.test', 'Question', 'How much?');
        $this->assertSame(1, $this->sync($mailbox));
        $form = $this->client->request('GET', '/s/mautomic/inbox/conversation/'.$this->threads()['Question']->getId())->filter('#thread-reply')->form();
        $this->client->submit($form, ['text' => '100']);
        $this->assertSame(['anna@client.test'], $this->sentMail()['to'] ?? null);
        // Google and Microsoft put a copy into the folder with sent messages by themselves
        $this->assertSame([], glob($this->mailFolder.'/Sent/*.eml') ?: []);
        $this->assertCount(1, $this->requests);
    }

    public function testAnswerOfTheProviderCountsOnce(): void
    {
        $mailbox = $this->createTokenMailbox(null);
        $url     = self::MAILBOX.'/edit/'.$mailbox->getId();

        // Nobody has asked for it
        $this->assertExpired(['state' => '', 'code' => 'the-code']);

        // A wrong answer ends the attempt, so nobody can guess
        $query = $this->start($this->client->request('GET', $url));
        $this->assertExpired(['state' => 'wrong', 'code' => 'the-code']);
        $this->assertExpired(['state' => $query['state'], 'code' => 'the-code']);

        // Now it is for another mailbox
        $query = $this->start($this->client->request('GET', $url));
        $this->em->getConnection()->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX."mautomic_mailboxes SET email = 'other@example.com'");
        $this->em->clear();
        $this->assertExpired(['state' => $query['state'], 'code' => 'the-code']);

        $this->client->request('POST', '/s/mautomic-crm/settings/mailbox-sign-in/'.$mailbox->getId(), ['_token' => 'wrong']);
        $this->assertStringContainsString('Sign in again.', (string) $this->client->getResponse()->getContent());
        $this->assertSame([], $this->requests);
        $this->assertNull($this->getMailbox()->getToken());
    }

    /**
     * @param array<string, string>                 $query
     * @param array{int, array<string, mixed>}|null $answer
     */
    #[DataProvider('getFailures')]
    public function testMailboxIsNotConnected(array $query, ?array $answer, string $message, string $file = ''): void
    {
        $mailbox = $this->createTokenMailbox(null);
        $start   = $this->start($this->client->request('GET', self::MAILBOX.'/edit/'.$mailbox->getId()));
        if (null !== $answer) {
            // An access token that doesn't work is renewed once, to be sure
            $this->answers = [$answer, [200, ['access_token' => 'wrong-2', 'expires_in' => 3599]]];
        }
        if ('' !== $file) {
            touch($this->mailFolder.'/'.$file);
        }

        $page = $this->client->request('GET', self::CALLBACK, $query + ['state' => $start['state']]);
        $this->assertStringContainsString($message, $page->text());
        $this->assertCount(1, $page->filter('#mailbox-sign-in'));
        $this->assertNull($this->getMailbox()->getToken());
    }

    /**
     * @return iterable<string, array<int, mixed>>
     */
    public static function getFailures(): iterable
    {
        $tokens = ['access_token' => 'access-1', 'expires_in' => 3599, 'refresh_token' => 'refresh-1'];
        $idOf   = static fn (string $email): string => 'x.'.rtrim(strtr(base64_encode((string) json_encode(['email' => $email])), '+/', '-_'), '=').'.x';

        yield 'not allowed' => [['error' => 'access_denied'], null, 'the access was not allowed'];
        yield 'error of the provider' => [['error' => 'server_error', 'error_description' => 'Try later'], null, 'Try later'];
        yield 'permission left out' => [['code' => 'c'], [200, ['scope' => 'openid email'] + $tokens], 'The permission to read and send email is missing.'];
        yield 'wrong secret' => [['code' => 'c'], [401, ['error' => 'invalid_client', 'error_description' => 'Unauthorized']], 'its ID or secret is wrong'];
        yield 'no refresh token' => [['code' => 'c'], [200, array_diff_key($tokens, ['refresh_token' => 1])], 'did not let the CRM sign in'];
        yield 'not JSON' => [['code' => 'c'], [502, []], 'HTTP 502'];
        yield 'another account' => [['code' => 'c'], [200, ['access_token' => 'of-boss', 'id_token' => $idOf('Boss@example.com')] + $tokens], 'You signed in as boss@example.com, but the mailbox is sales@example.com.'];
        yield 'IMAP is off' => [['code' => 'c'], [200, ['access_token' => 'no-imap', 'id_token' => $idOf('sales@example.com')] + $tokens], 'IMAP may be turned off'];
        yield 'SMTP is off' => [['code' => 'c'], [200, $tokens], 'turns on Authenticated SMTP', 'smtp-off'];
    }

    public function testTokenIsRenewed(): void
    {
        $mailbox = $this->createTokenMailbox(new Token('access-1', time() - 5, 'refresh-1', 'sales@example.com'), Mailbox::MICROSOFT);
        $this->putMail(1, 'a@client.test', 'a@client.test', 'Hello', 'Hi');
        $this->setAccess('access-2');
        $this->answers[] = [200, ['access_token' => 'access-2', 'expires_in' => 3599, 'refresh_token' => 'refresh-2']];
        $this->assertSame(1, $this->sync($mailbox));
        $this->assertSame(['POST https://login.microsoftonline.com/common/oauth2/v2.0/token', 'refresh_token', 'refresh-1'], [$this->requests[0]['url'], $this->requests[0]['grant_type'], $this->requests[0]['refresh_token']]);
        $this->assertSame(0, $this->sync($mailbox));
        $this->assertCount(1, $this->requests);

        // Withdrawn before its time. The new one comes with no refresh token, so the last one stays
        $this->setAccess('access-3');
        $this->answers = [[200, ['access_token' => 'access-3', 'expires_in' => 0]], [200, ['access_token' => 'access-3', 'expires_in' => 3599]]];
        $this->assertSame(0, $this->sync($mailbox));
        $this->assertSame(0, $this->sync($mailbox));
        $this->assertSame(['refresh-2', 'refresh-2'], [$this->requests[1]['refresh_token'], $this->requests[2]['refresh_token']]);
        $this->assertSame('sales@example.com', static::getContainer()->get(AccessTokens::class)->getAccount($this->getMailbox()));
    }

    public function testNewSignInIsNotOverwrittenByAnOldToken(): void
    {
        $this->createTokenMailbox(new Token('access-1', time() - 5, 'refresh-1'));
        $mailbox = $this->getMailbox();
        $tokens  = static::getContainer()->get(AccessTokens::class);

        // Somebody signs in while the inbox is being read
        $new = (new Mailbox())->setAuth(Mailbox::GOOGLE);
        $tokens->set($new, new Token('access-new', time() + 3599, 'refresh-new'));
        $this->em->getConnection()->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'mautomic_mailboxes SET token = ?', [$new->getToken()]);

        $this->answers[] = [200, ['access_token' => 'access-2', 'expires_in' => 3599]];
        $this->assertSame('access-2', $tokens->get($mailbox));
        $this->em->persist($mailbox);
        $this->em->flush();
        $this->assertSame($new->getToken(), $this->getMailbox()->getToken());
    }

    public function testAccessHasEnded(): void
    {
        $mailbox = $this->createTokenMailbox(new Token('access-1', time() + 3599, 'refresh-1'));
        $this->putMail(1, 'a@client.test', 'a@client.test', 'Hello', 'Hi');
        $this->sync($mailbox);

        $this->setAccess('nothing');
        $this->answers = [[400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']]];
        $this->sync($mailbox);
        $this->assertStringContainsString('its access has ended', $this->client->request('GET', '/s/mautomic/inbox')->filter('.alert-warning')->text());
        $this->assertSame(1, $this->em->getRepository(MailMessage::class)->count([]));

        $page = $this->client->request('GET', self::MAILBOX.'/edit/'.$mailbox->getId());
        $this->assertStringContainsString('Sign in with Google again.', $page->filter('#mailbox-sign-in')->text());
        $query           = $this->start($page);
        $this->setAccess('access-1');
        $this->answers[] = [200, $this->getTokens()];
        $this->client->request('GET', self::CALLBACK, ['state' => $query['state'], 'code' => 'c']);
        $this->assertNull($this->getMailbox()->getError());
        $this->assertSame(0, $this->sync($mailbox));
    }

    public function testChangingTheWayToSignIn(): void
    {
        $mailbox = $this->createMailbox();
        $url     = self::MAILBOX.'/edit/'.$mailbox->getId();
        $page    = $this->submitMailbox(['mailbox[auth]' => 'google'], $url);
        $this->assertStringContainsString('This way to sign in needs an app first.', $page->html());
        $this->assertTrue($this->getMailbox()->hasPassword());

        static::getContainer()->get(Apps::class)->save(Mailbox::GOOGLE, 'google-id', 'google-secret');
        $this->submitMailbox(['mailbox[auth]' => 'google'], $url);
        $this->assertSame(['google', '', null], [$this->getMailbox()->getAuth(), $this->getMailbox()->getPassword(), $this->getMailbox()->getToken()]);

        // The token is for one account
        $this->saveToken(new Token('access-1', time() + 3599, 'refresh-1'));
        $this->submitMailbox(['mailbox[name]' => 'Team'], $url);
        $this->assertNotNull($this->getMailbox()->getToken());
        $this->submitMailbox(['mailbox[username]' => 'other@example.com'], $url);
        $this->assertNull($this->getMailbox()->getToken());

        // Back to a password, which is gone
        $this->submitMailbox(['mailbox[username]' => 'sales@example.com'], $url);
        $this->saveToken(new Token('access-1', time() + 3599, 'refresh-1'));
        $page = $this->submitMailbox(['mailbox[auth]' => 'password'], $url);
        $this->assertStringContainsString('Enter the password.', $page->html());
        $servers = ['mailbox[imapPort]' => (string) $this->mailPorts['imap'], 'mailbox[smtpPort]' => (string) $this->mailPorts['smtp']];
        $this->submitMailbox(['mailbox[auth]' => 'password', 'mailbox[newPassword]' => 'secret'] + $servers, $url);
        $this->assertSame(['password', null], [$this->getMailbox()->getAuth(), $this->getMailbox()->getToken()]);
    }

    public function testAppsKeepTheirSecret(): void
    {
        $this->submitApps(['google_id' => 'google-id', 'google_secret' => 'google-secret', 'microsoft_id' => 'ms-id', 'microsoft_secret' => 'ms-secret', 'microsoft_tenant' => 'example.com']);
        $page = $this->client->request('GET', self::APPS);
        $this->assertStringNotContainsString('-secret"', str_replace(['_secret"'], '', $page->html()));
        $this->assertStringNotContainsString('google-secret', (string) json_encode(static::getContainer()->get(CrmSettings::class)->all()));

        // An empty field keeps the secret, but not for another app
        $this->submitApps([]);
        $app = static::getContainer()->get(Apps::class)->get(Mailbox::MICROSOFT);
        $this->assertSame(['ms-id', 'ms-secret', 'example.com'], [$app->id, $app->secret, $app->tenant]);
        $this->assertStringContainsString('Enter the secret that belongs to this ID.', $this->submitApps(['google_id' => 'other'])->html());
        $this->assertStringContainsString('Enter the ID or the domain of the tenant', $this->submitApps(['microsoft_tenant' => '../evil'])->html());
        $this->assertSame('google-id', static::getContainer()->get(Apps::class)->getId(Mailbox::GOOGLE));

        $this->submitApps(['google_id' => '']);
        $this->assertFalse(static::getContainer()->get(Apps::class)->has(Mailbox::GOOGLE));
        $this->assertTrue(static::getContainer()->get(Apps::class)->has(Mailbox::MICROSOFT));
    }

    public function testOnlyPeopleWithPermissionConnectMailboxes(): void
    {
        $mailbox = $this->createTokenMailbox(null);
        $this->loginAs($this->createUser('salesperson', self::OWN));
        foreach ([['GET', self::APPS], ['POST', self::APPS], ['POST', '/s/mautomic-crm/settings/mailbox-sign-in/'.$mailbox->getId()], ['GET', self::CALLBACK]] as [$method, $url]) {
            $this->client->request($method, $url);
            $this->assertResponseStatusCodeSame(403);
        }
    }

    private function setAccess(string $token): void
    {
        file_put_contents($this->mailFolder.'/access', $token);
    }

    /**
     * @return array<string, string|int>
     */
    private function getTokens(): array
    {
        return [
            'access_token'  => 'access-1',
            'expires_in'    => 3599,
            'refresh_token' => 'refresh-1',
            'scope'         => 'openid https://www.googleapis.com/auth/userinfo.email https://mail.google.com/',
            'id_token'      => 'x.'.rtrim(strtr(base64_encode((string) json_encode(['email' => 'sales@example.com'])), '+/', '-_'), '=').'.x',
        ];
    }

    private function createTokenMailbox(?Token $token, string $auth = Mailbox::GOOGLE): Mailbox
    {
        static::getContainer()->get(Apps::class)->save($auth, 'the-id', 'the-secret');
        $mailbox = $this->createMailbox()->setAuth($auth)->setPassword('');
        if (null !== $token) {
            static::getContainer()->get(AccessTokens::class)->set($mailbox, $token);
        }
        $this->em->persist($mailbox);
        $this->em->flush();

        return $mailbox;
    }

    private function saveToken(Token $token): void
    {
        $mailbox = $this->getMailbox();
        static::getContainer()->get(AccessTokens::class)->set($mailbox, $token);
        $this->em->persist($mailbox);
        $this->em->flush();
    }

    private function getMailbox(): Mailbox
    {
        $this->em->clear();
        $mailbox = $this->em->getRepository(Mailbox::class)->findOneBy([]);
        $this->assertInstanceOf(Mailbox::class, $mailbox);

        return $mailbox;
    }

    /**
     * @param array<string, string> $values
     */
    private function submitApps(array $values): Crawler
    {
        $names = array_map(static fn (string $name): string => "mail_apps[{$name}]", array_keys($values));
        $page  = $this->client->request('GET', self::APPS);

        return $this->client->submit($page->selectButton('Save')->form(), array_combine($names, $values));
    }

    /**
     * @param array<string, string> $values
     */
    private function submitMailbox(array $values, string $url = self::MAILBOX.'/new'): Crawler
    {
        $this->em->clear();
        $page = $this->client->request('GET', $url);
        if (str_ends_with($url, '/new')) {
            $values += ['mailbox[email]' => 'sales@example.com', 'mailbox[name]' => 'Sales'];
        }

        return $this->client->submit($page->selectButton('Save')->form(), $values);
    }

    /**
     * @return array<string, string> what the page of the provider gets
     */
    private function start(Crawler $page, string $address = 'https://accounts.google.com/'): array
    {
        $this->client->followRedirects(false);
        $this->client->submit($page->filter('#mailbox-sign-in')->form());
        $this->client->followRedirects(true);
        $url = (string) $this->client->getResponse()->headers->get('Location');
        $this->assertStringStartsWith($address, $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @param array<string, string> $query
     */
    private function assertExpired(array $query): void
    {
        $this->assertStringContainsString('This took too long', $this->client->request('GET', self::CALLBACK, $query)->text());
    }
}
