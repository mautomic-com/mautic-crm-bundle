<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Controller;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\UserBundle\Security\UserTokenSetter;
use MauticPlugin\MautomicCrmBundle\Entity\AccessKeyRepository;
use MauticPlugin\MautomicCrmBundle\Helper\AccessKeys;
use MauticPlugin\MautomicCrmBundle\Helper\CrmSettings;
use MauticPlugin\MautomicCrmBundle\Mcp\Server;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * The address for assistants such as Claude. It is public for Mautic, and opens only with a key of a person.
 *
 * Mautic keeps whoever is logged in on public pages in the session. So the person of the key is logged in only while the
 * question is answered: otherwise the key would open all of Mautic.
 */
final class McpController
{
    private const REQUESTS_PER_MINUTE = 120;

    private const LARGEST_REQUEST = 100_000;

    public function __construct(
        private readonly CrmSettings $settings,
        private readonly AccessKeys $keys,
        private readonly AccessKeyRepository $keyRepository,
        private readonly Server $server,
        private readonly UserTokenSetter $userTokenSetter,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly CoreParametersHelper $parameters,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function handleAction(Request $request): Response
    {
        if (!$this->settings->isAssistantOn()) {
            return self::respond(Server::fail(null, -32000, 'Access for assistants is turned off in the CRM settings.', Response::HTTP_FORBIDDEN));
        }

        // A page in a browser has no business here
        $origin = $request->headers->get('Origin');
        if (null !== $origin && $origin !== $request->getSchemeAndHttpHost()) {
            return self::respond(Server::fail(null, -32000, 'This origin is not allowed.', Response::HTTP_FORBIDDEN));
        }

        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }

        $key = 1 === preg_match('/^Bearer\s+(\S+)$/i', (string) $request->headers->get('Authorization'), $match) ? $this->keys->find($match[1]) : null;
        if (null === $key) {
            return self::respond(
                Server::fail(null, -32000, 'The key is missing, wrong or no longer valid. Make a new one in Mautic: CRM > Dashboard > Ask Claude.', Response::HTTP_UNAUTHORIZED),
                ['WWW-Authenticate' => 'Bearer realm="Mautomic CRM"'.(isset($match[1]) ? ', error="invalid_token"' : '')]
            );
        }

        $limit = (new RateLimiterFactory(
            ['id' => 'mautomic_crm_mcp', 'policy' => 'fixed_window', 'limit' => self::REQUESTS_PER_MINUTE, 'interval' => '1 minute'],
            new CacheStorage($this->cache)
        ))->create((string) $key->getId())->consume();
        if (!$limit->isAccepted()) {
            return self::respond(
                Server::fail(null, -32000, 'Too many requests. Try again in a minute.', Response::HTTP_TOO_MANY_REQUESTS),
                ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())]
            );
        }

        $body = $request->getContent();
        if (strlen($body) > self::LARGEST_REQUEST) {
            return self::respond(Server::fail(null, -32600, 'The request is too large.', Response::HTTP_REQUEST_ENTITY_TOO_LARGE));
        }
        $message = json_decode($body, true);
        if (null === $message) {
            return self::respond(Server::fail(null, -32700, 'The request is not valid JSON.'));
        }

        $this->keyRepository->markUsed($key);

        $before = $this->tokenStorage->getToken();
        $zone   = date_default_timezone_get();
        // Without this a person who is logged in in the same browser would turn into the person of the key
        $this->tokenStorage->setToken(null);
        try {
            $this->userTokenSetter->setUser((int) $key->getUser()->getId());
            date_default_timezone_set($key->getUser()->getTimezone() ?: $this->parameters->get('default_timezone') ?: 'UTC');

            return self::respond($this->server->handle($message, $request->headers));
        } finally {
            $this->tokenStorage->setToken($before);
            date_default_timezone_set($zone);
        }
    }

    /**
     * @param array{int, array<string, mixed>|null} $answer
     * @param array<string, string>                 $headers
     */
    private static function respond(array $answer, array $headers = []): Response
    {
        [$status, $body] = $answer;
        $headers += ['Cache-Control' => 'no-store'];
        if (null === $body) {
            return new Response('', $status, $headers);
        }

        $response = new JsonResponse(null, $status, $headers);
        $response->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);

        return $response->setData($body);
    }
}
