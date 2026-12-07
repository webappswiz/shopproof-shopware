<?php declare(strict_types=1);

namespace Shopproof\Compliance\Controller;

use Shopproof\Compliance\Assistant\AssistantStore;
use Shopproof\Compliance\Assistant\OAuth;
use Shopproof\Compliance\ProofLog\ProofLog;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Connect sign-in for the AI assistant (decision 0060). The public OAuth endpoints an AI app such
 * as Claude or ChatGPT calls under /api/shopproof/oauth, and the admin API behind the approval
 * page (Extensions > Shopproof, opened at #/shopproof/overview/connect/<request>).
 *
 * Nothing here contacts another server: the AI app calls in. Only a user who may change
 * Shopproof's settings can allow an app, and the app then acts with that user's rights, read again
 * on every call.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
final class OAuthController extends AbstractController
{
    private const CORS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'authorization, content-type, mcp-protocol-version',
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
    ];

    public function __construct(
        private readonly AssistantStore $store,
        private readonly ProofLog $log,
    ) {
    }

    #[Route(path: OAuth::PATH . '/.well-known/oauth-authorization-server', name: 'api.shopproof.oauth.server', defaults: ['auth_required' => false], methods: ['GET'])]
    #[Route(path: OAuth::PATH . '/.well-known/openid-configuration', name: 'api.shopproof.oauth.openid', defaults: ['auth_required' => false], methods: ['GET'])]
    public function server(Request $request): JsonResponse
    {
        return self::reply(OAuth::serverMetadata(self::issuer($request)));
    }

    #[Route(path: OAuth::PATH . '/resource', name: 'api.shopproof.oauth.resource', defaults: ['auth_required' => false], methods: ['GET'])]
    public function resource(Request $request): JsonResponse
    {
        return self::reply(OAuth::resourceMetadata(self::mcpUrl($request), self::issuer($request)));
    }

    #[Route(path: OAuth::PATH . '/{any}', name: 'api.shopproof.oauth.preflight', requirements: ['any' => '.+'], defaults: ['auth_required' => false], methods: ['OPTIONS'])]
    public function preflight(): Response
    {
        return new Response('', 204, self::CORS);
    }

    #[Route(path: OAuth::PATH . '/register', name: 'api.shopproof.oauth.register', defaults: ['auth_required' => false], methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        if (!$this->store->switches()['on']) {
            return self::off();
        }
        $raw = (string) $request->getContent();
        $checked = OAuth::registration(\strlen($raw) <= 16384 ? json_decode($raw, true) : null);
        if (!$checked['ok']) {
            return self::reply(['error' => $checked['error'], 'error_description' => $checked['description']], 400);
        }
        $id = $this->store->saveClient($checked['name'], $checked['redirect_uris'], time());

        return self::reply([
            'client_id' => $id,
            'client_id_issued_at' => time(),
            'client_name' => $checked['name'],
            'redirect_uris' => $checked['redirect_uris'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => OAuth::SCOPE,
        ], 201);
    }

    /**
     * Checks the request, keeps it 15 minutes and sends the owner to the approval page. Closed while
     * the connection is off (security review S2). Errors are shown here as plain text and never
     * sent to the app's address (security review M3).
     */
    #[Route(path: OAuth::PATH . '/authorize', name: 'api.shopproof.oauth.authorize', defaults: ['auth_required' => false], methods: ['GET'])]
    public function authorize(Request $request): Response
    {
        if (!$this->store->switches()['on']) {
            return self::text(403, self::OFF);
        }
        $params = $request->query->all();
        $clientId = \is_string($params['client_id'] ?? null) ? $params['client_id'] : '';
        $checked = OAuth::authorize($params, $this->store->client($clientId), self::mcpUrl($request));
        if (!$checked['ok']) {
            return self::text(400, $checked['description']);
        }
        $client = $this->store->client($clientId);
        $id = $this->store->saveRequest([
            'client' => $clientId,
            'name' => $client['name'] ?? '',
            'redirect' => $checked['redirect_uri'],
            'state' => $checked['state'],
            'challenge' => $checked['challenge'],
        ], time());

        return new RedirectResponse(
            $request->getSchemeAndHttpHost() . $request->getBasePath() . '/admin#/shopproof/overview/connect/' . $id,
            302,
            ['Cache-Control' => 'no-store']
        );
    }

    #[Route(path: OAuth::PATH . '/token', name: 'api.shopproof.oauth.token', defaults: ['auth_required' => false], methods: ['POST'])]
    public function token(Request $request): JsonResponse
    {
        if (!$this->store->switches()['on']) {
            return self::off();
        }
        $params = self::fields($request);
        $presented = ($params['grant_type'] ?? '') === 'refresh_token' ? ($params['refresh_token'] ?? '') : ($params['code'] ?? '');
        $parsed = OAuth::parseToken($presented);
        $found = $parsed !== null ? $this->store->grant($parsed['id']) : null;
        $now = time();
        $out = OAuth::exchange($params, $found['grant'] ?? null, $now, self::mcpUrl($request));
        if ($parsed !== null && $found !== null) {
            if ($out['grant'] === false) {
                $this->store->removeGrant($parsed['id']);
            } elseif (\is_array($out['grant']) && !$this->store->replaceGrant($parsed['id'], $found['raw'], $out['grant'])) {
                // Another request used the same code or refresh token first.
                return self::reply(['error' => 'invalid_grant', 'error_description' => 'The code or refresh token was already used. Sign in again.'], 400);
            }
        }

        return self::reply($out['body'], $out['status']);
    }

    #[Route(path: OAuth::PATH . '/revoke', name: 'api.shopproof.oauth.revoke', defaults: ['auth_required' => false], methods: ['POST'])]
    public function revoke(Request $request): JsonResponse
    {
        $token = self::fields($request)['token'] ?? '';
        $parsed = OAuth::parseToken($token);
        $found = $parsed !== null ? $this->store->grant($parsed['id']) : null;
        if ($parsed !== null && $found !== null && OAuth::holds($found['grant'], $token)) {
            $this->store->removeGrant($parsed['id']);
        }

        return self::reply([]);
    }

    /** What the approval page shows. */
    #[Route(
        path: '/api/_action/shopproof/oauth/request/{id}',
        name: 'api.action.shopproof.oauth.request',
        requirements: ['id' => '[0-9a-f]{32}'],
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system_config:read']],
        methods: ['GET']
    )]
    public function request(string $id): JsonResponse
    {
        $request = $this->store->request($id, time());
        if ($request === null) {
            return new JsonResponse(['error' => 'expired'], 404);
        }
        $switches = $this->store->switches();

        return new JsonResponse([
            'name' => $request['name'],
            // The host from the same strict reading the registration used (security review M2).
            'returnsTo' => OAuth::redirectHost($request['redirect']),
            'on' => $switches['on'],
            'changes' => $switches['changes'],
            'details' => $switches['details'],
        ]);
    }

    /** The owner's Allow or Do not allow. Returns the address that sends the browser back. */
    #[Route(
        path: '/api/_action/shopproof/oauth/request/{id}',
        name: 'api.action.shopproof.oauth.answer',
        requirements: ['id' => '[0-9a-f]{32}'],
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system_config:update']],
        methods: ['POST']
    )]
    public function answer(string $id, Request $request, Context $context): JsonResponse
    {
        $source = $context->getSource();
        $user = $source instanceof AdminApiSource ? $source->getUserId() : null;
        $signIn = $this->store->request($id, time(), true);
        if ($signIn === null || $user === null) {
            return new JsonResponse(['error' => $user === null ? 'user' : 'expired'], 400);
        }
        $issuer = self::issuer($request);
        if (!$request->request->getBoolean('allow')) {
            return new JsonResponse(['redirect' => OAuth::backToClient($signIn['redirect'], [
                'error' => 'access_denied',
                'error_description' => 'The shop owner did not allow the connection.',
                'state' => $signIn['state'],
                'iss' => $issuer,
            ])]);
        }
        $before = $this->store->switches();
        if (!$before['on']) {
            // Allow never turns the connection on (security review S2).
            return new JsonResponse(['error' => 'off'], 400);
        }
        $changes = $request->request->getBoolean('changes');
        $details = $request->request->getBoolean('details');
        // The two switches are as the owner chose there; the connection itself stays on.
        $this->store->saveSwitches(true, $changes, $details);
        $after = $this->store->switches();
        if ($after !== $before && !$this->log->append('assistant', ['by' => 'owner', 'switches' => $after])) {
            $this->store->saveSwitches($before['on'], $before['changes'], $before['details']);

            return new JsonResponse(['error' => 'log'], 500);
        }
        $grantId = bin2hex(random_bytes(8));
        $made = OAuth::approve($grantId, $signIn, $user, time());
        $this->store->addGrant($grantId, $made['grant'], time());

        return new JsonResponse(['redirect' => OAuth::backToClient($signIn['redirect'], [
            'code' => $made['code'],
            'state' => $signIn['state'],
            'iss' => $issuer,
        ])]);
    }

    #[Route(
        path: '/api/_action/shopproof/assistant/apps/{id}',
        name: 'api.action.shopproof.assistant.apps.remove',
        requirements: ['id' => '[0-9a-f]{16}'],
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system_config:update']],
        methods: ['DELETE']
    )]
    public function removeApp(string $id): JsonResponse
    {
        return new JsonResponse(['removed' => $this->store->removeGrant($id)]);
    }

    private const OFF = 'The AI assistant connection is turned off in this shop. Turn it on in the Shopware admin under Extensions > Shopproof > AI assistant, then start again from your AI app.';

    private static function off(): JsonResponse
    {
        return self::reply(['error' => 'access_denied', 'error_description' => self::OFF], 403);
    }

    /** A plain text answer the owner reads in the browser; never framed. */
    private static function text(int $status, string $message): Response
    {
        return new Response($message, $status, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
        ]);
    }

    public static function issuer(Request $request): string
    {
        return $request->getSchemeAndHttpHost() . $request->getBasePath() . OAuth::PATH;
    }

    private static function mcpUrl(Request $request): string
    {
        return $request->getSchemeAndHttpHost() . $request->getBasePath() . AssistantController::PATH;
    }

    /**
     * Form fields of a token or revoke request as plain strings (form encoded, or JSON as some
     * clients send).
     *
     * @return array<string, string>
     */
    private static function fields(Request $request): array
    {
        $out = [];
        $raw = (string) $request->getContent();
        $json = str_contains((string) $request->headers->get('Content-Type', ''), 'json') && \strlen($raw) <= 8192 ? json_decode($raw, true) : null;
        foreach (\is_array($json) ? $json : $request->request->all() as $key => $value) {
            if (\is_string($key) && \is_string($value)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param array<mixed> $body
     */
    private static function reply(array $body, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($body === [] ? new \stdClass() : $body, $status, self::CORS);
        $response->setEncodingOptions(\JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return $response;
    }
}
