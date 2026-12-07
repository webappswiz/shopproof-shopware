<?php declare(strict_types=1);

namespace Shopproof\Compliance\Assistant;

/**
 * Connect sign-in for the AI assistant (decision 0060): OAuth 2.1 so Claude (web, desktop, phone)
 * and ChatGPT connect to this shop's /api/shopproof/mcp without a key or config file. The shop is
 * its own authorization server; nothing passes through Shopproof's servers.
 *
 * The AI app registers itself (dynamic client registration, RFC 7591), sends the owner to
 * /api/shopproof/oauth/authorize, which hands over to the Shopproof page in the admin, where the
 * owner signs in and presses Allow. The AI app then swaps the one-time code for tokens (PKCE S256
 * only). Access tokens last an hour, refresh tokens 90 days and are replaced on every use. Only
 * SHA-256 hashes of codes and tokens are kept (AssistantStore, kinds client, request, grant).
 *
 * Everything here is pure, so every refusal is unit tested alone. Port of the WooCommerce
 * plugin's Shopproof_Assistant_OAuth and the Shopify app's oauth.server.js.
 *
 * @phpstan-type Grant array{client: string, name: string, user: string, created: int, code: string, code_expires: int, challenge: string, redirect: string, access: string, access_expires: int, refresh: string, refresh_expires: int, previous_refresh: string, previous_refresh_expires: int}
 */
final class OAuth
{
    public const SCOPE = 'shopproof';
    public const PATH = '/api/shopproof/oauth';
    public const ACCESS_SECONDS = 3600;
    public const REFRESH_SECONDS = 7776000;
    public const CODE_SECONDS = 300;
    public const REQUEST_SECONDS = 900;
    public const MAX_CLIENTS = 50;
    public const MAX_GRANTS = 10;
    /** Sign-in requests kept at once; the oldest goes first (security review S5). */
    public const MAX_REQUESTS = 50;
    /** Longest state value an AI app may send. */
    public const MAX_STATE = 1000;

    private const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    /** Codes, access and refresh tokens: kind letter, grant id, secret. */
    private const TOKEN = '/^sps([xar])_([0-9a-f]{16})_([A-Za-z0-9_-]{43})$/';

    /**
     * Authorization server metadata (RFC 8414).
     *
     * @return array<string, mixed>
     */
    public static function serverMetadata(string $issuer): array
    {
        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'registration_endpoint' => $issuer . '/register',
            'revocation_endpoint' => $issuer . '/revoke',
            // ChatGPT asks for offline_access to get a refresh token.
            'scopes_supported' => [self::SCOPE, 'offline_access'],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
            'client_id_metadata_document_supported' => false,
        ];
    }

    /**
     * Protected resource metadata (RFC 9728).
     *
     * @return array<string, mixed>
     */
    public static function resourceMetadata(string $mcpUrl, string $issuer): array
    {
        return [
            'resource' => $mcpUrl,
            'authorization_servers' => [$issuer],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Shopproof for Shopware',
        ];
    }

    /** The WWW-Authenticate value of a 401 from the MCP endpoint. */
    public static function challenge(string $issuer): string
    {
        return 'Bearer realm="Shopproof", resource_metadata="' . $issuer . '/resource", scope="' . self::SCOPE . '"';
    }

    /**
     * The host of a redirect address, read strictly, or '' when the address is not one we accept.
     * Only plain printable ASCII, no userinfo, backslash, fragment or %-encoding, and a host of
     * letters, digits, dots and dashes (or [::1]), so PHP, browsers and the approval page all read
     * the same host (security review M2, 7 Dec 2026).
     */
    public static function redirectHost(mixed $uri): string
    {
        if (!\is_string($uri) || $uri === '' || \strlen($uri) > 500 || preg_match('/[^\x21-\x7e]|[\\\\#%]/', $uri) === 1) {
            return '';
        }
        if (preg_match('#^(https?)://([A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?|\[::1\])(?::([0-9]{1,5}))?(?:[/?][^@]*)?$#', $uri, $m) !== 1) {
            return '';
        }
        $host = strtolower($m[2]);

        return str_contains($host, '..') ? '' : $host;
    }

    /** A redirect address an AI app may register: https, or http on this computer (RFC 8252). */
    public static function redirectOk(mixed $uri): bool
    {
        $host = self::redirectHost($uri);
        if ($host === '' || !\is_string($uri)) {
            return false;
        }

        return str_starts_with($uri, 'https://') || \in_array($host, self::LOOPBACK, true);
    }

    /**
     * Exact match, except that the port of a loopback address may differ (RFC 8252).
     *
     * @param list<string> $registered
     */
    public static function redirectMatches(string $uri, array $registered): bool
    {
        if (\in_array($uri, $registered, true)) {
            return true;
        }
        $ask = parse_url($uri);
        if (!\is_array($ask) || ($ask['scheme'] ?? '') !== 'http' || !\in_array($ask['host'] ?? '', self::LOOPBACK, true)) {
            return false;
        }
        foreach ($registered as $item) {
            $reg = parse_url($item);
            if (\is_array($reg) && ($reg['scheme'] ?? '') === 'http' && ($reg['host'] ?? '') === $ask['host']
                && ($reg['path'] ?? '') === ($ask['path'] ?? '') && ($reg['query'] ?? '') === ($ask['query'] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks a registration request.
     *
     * @return array{ok: bool, error: string, description: string, name: string, redirect_uris: list<string>}
     */
    public static function registration(mixed $body): array
    {
        $fail = static fn (string $error, string $description): array => ['ok' => false, 'error' => $error, 'description' => $description, 'name' => '', 'redirect_uris' => []];
        if (!\is_array($body)) {
            return $fail('invalid_client_metadata', 'Send the client metadata as a JSON object.');
        }
        $uris = \is_array($body['redirect_uris'] ?? null) ? array_values($body['redirect_uris']) : [];
        if ($uris === [] || \count($uris) > 5) {
            return $fail('invalid_redirect_uri', 'Give between 1 and 5 redirect_uris.');
        }
        $clean = [];
        foreach ($uris as $uri) {
            if (!self::redirectOk($uri) || !\is_string($uri)) {
                return $fail('invalid_redirect_uri', 'Redirect addresses must use https, or http on localhost.');
            }
            $clean[] = $uri;
        }
        if (($body['token_endpoint_auth_method'] ?? 'none') !== 'none') {
            return $fail('invalid_client_metadata', 'Only public clients (token_endpoint_auth_method none) with PKCE are supported.');
        }
        $grants = \is_array($body['grant_types'] ?? null) ? $body['grant_types'] : ['authorization_code'];
        foreach ($grants as $grant) {
            if (!\in_array($grant, ['authorization_code', 'refresh_token'], true)) {
                return $fail('invalid_client_metadata', 'Only authorization_code and refresh_token grants are supported.');
            }
        }
        $name = \is_string($body['client_name'] ?? null) ? (string) preg_replace('/[\x00-\x1F\x7F]/u', '', strip_tags($body['client_name'])) : '';
        $name = trim($name);

        return ['ok' => true, 'error' => '', 'description' => '', 'name' => $name === '' ? 'Unnamed AI app' : mb_substr($name, 0, 60), 'redirect_uris' => $clean];
    }

    /**
     * Checks an authorization request. `redirect` is always false for an error: errors are shown
     * to the owner, never sent to the AI app's address.
     *
     * @param array<string, mixed>                                    $params
     * @param array{name: string, redirect_uris: list<string>}|null $client
     *
     * @return array{ok: bool, redirect: bool, error: string, description: string, redirect_uri: string, state: string, challenge: string}
     */
    public static function authorize(array $params, ?array $client, string $mcpUrl): array
    {
        $get = static fn (string $key): string => \is_string($params[$key] ?? null) ? $params[$key] : '';
        $out = ['ok' => false, 'redirect' => false, 'error' => '', 'description' => '', 'redirect_uri' => '', 'state' => '', 'challenge' => ''];
        if ($client === null) {
            return ['error' => 'invalid_client', 'description' => 'This AI app is not registered with this shop. Remove the connector in your AI app and add it again.'] + $out;
        }
        $uri = $get('redirect_uri');
        if ($uri === '' && \count($client['redirect_uris']) === 1) {
            $uri = $client['redirect_uris'][0];
        }
        if ($uri === '' || !self::redirectMatches($uri, $client['redirect_uris'])) {
            return ['error' => 'invalid_request', 'description' => 'The redirect address does not match the one the AI app registered.'] + $out;
        }
        // Errors are shown on the shop's own page, never sent to the app's address (security review M3).
        $out = ['redirect_uri' => $uri, 'state' => $get('state')] + $out;
        if (\strlen($out['state']) > self::MAX_STATE) {
            return ['error' => 'invalid_request', 'description' => 'The state value is too long.'] + $out;
        }
        if ($get('response_type') !== 'code') {
            return ['error' => 'unsupported_response_type', 'description' => 'Only response_type code is supported.'] + $out;
        }
        $challenge = $get('code_challenge');
        if ($get('code_challenge_method') !== 'S256' || preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge) !== 1) {
            return ['error' => 'invalid_request', 'description' => 'PKCE with code_challenge_method S256 is required.'] + $out;
        }
        $scope = trim($get('scope'));
        if ($scope !== '' && array_diff((array) preg_split('/\s+/', $scope), [self::SCOPE, 'offline_access']) !== []) {
            return ['error' => 'invalid_scope', 'description' => 'The only scopes are ' . self::SCOPE . ' and offline_access.'] + $out;
        }
        $resource = $get('resource');
        if ($resource !== '' && rtrim($resource, '/') !== rtrim($mcpUrl, '/')) {
            return ['error' => 'invalid_target', 'description' => 'This server signs in only for ' . $mcpUrl . '.'] + $out;
        }

        return ['ok' => true, 'challenge' => $challenge] + $out;
    }

    /**
     * The address that sends the browser back to the AI app.
     *
     * @param array<string, string> $params
     */
    public static function backToClient(string $uri, array $params): string
    {
        $params = array_filter($params, static fn (string $value): bool => $value !== '');

        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params, '', '&', \PHP_QUERY_RFC3986);
    }

    public static function pkceOk(string $verifier, string $challenge): bool
    {
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {
            return false;
        }

        return hash_equals(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $challenge);
    }

    /**
     * The kind (x code, a access, r refresh) and grant id a token names, or null.
     *
     * @return array{kind: string, id: string}|null
     */
    public static function parseToken(mixed $token): ?array
    {
        if (!\is_string($token) || preg_match(self::TOKEN, $token, $m) !== 1) {
            return null;
        }

        return ['kind' => $m[1], 'id' => $m[2]];
    }

    /** A token of a kind for a grant. */
    public static function token(string $kind, string $id): string
    {
        return 'sps' . $kind . '_' . $id . '_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * A new grant with a one-time code, after the owner pressed Allow.
     *
     * @param array{client: string, name: string, redirect: string, challenge: string} $request
     *
     * @return array{grant: Grant, code: string}
     */
    public static function approve(string $id, array $request, string $userId, int $now): array
    {
        $code = self::token('x', $id);

        return [
            'grant' => [
                'client' => $request['client'],
                'name' => $request['name'],
                'user' => $userId,
                'created' => $now,
                'code' => hash('sha256', $code),
                'code_expires' => $now + self::CODE_SECONDS,
                'challenge' => $request['challenge'],
                'redirect' => $request['redirect'],
                'access' => '',
                'access_expires' => 0,
                'refresh' => '',
                'refresh_expires' => 0,
                'previous_refresh' => '',
                'previous_refresh_expires' => 0,
            ],
            'code' => $code,
        ];
    }

    /**
     * Token request. Returns the answer and what to do with the grant: keep it as it was (null),
     * replace it (an array) or drop it (false, a code that was tried once and failed).
     *
     * @param array<string, string> $params form fields
     * @param Grant|null            $grant  the grant the presented code or refresh token names
     *
     * @return array{status: int, body: array<string, mixed>, grant: Grant|false|null}
     */
    public static function exchange(array $params, ?array $grant, int $now, string $mcpUrl): array
    {
        $get = static fn (string $key): string => $params[$key] ?? '';
        $fail = static fn (string $error, string $description, bool $drop = false): array => ['status' => 400, 'body' => ['error' => $error, 'error_description' => $description], 'grant' => $drop ? false : null];
        $resource = $get('resource');
        if ($resource !== '' && rtrim($resource, '/') !== rtrim($mcpUrl, '/')) {
            return $fail('invalid_target', 'This server signs in only for ' . $mcpUrl . '.');
        }
        $type = $get('grant_type');
        if ($type !== 'authorization_code' && $type !== 'refresh_token') {
            return $fail('unsupported_grant_type', 'Use authorization_code or refresh_token.');
        }
        $presented = $type === 'authorization_code' ? $get('code') : $get('refresh_token');
        $parsed = self::parseToken($presented);
        if ($grant === null || $parsed === null || $parsed['kind'] !== ($type === 'authorization_code' ? 'x' : 'r')) {
            return $fail('invalid_grant', 'The code or refresh token is unknown, used or expired. Sign in again.');
        }
        $hash = hash('sha256', $presented);
        if ($type === 'authorization_code') {
            if ($grant['code'] === '' || !hash_equals($grant['code'], $hash) || $grant['code_expires'] <= $now) {
                return $fail('invalid_grant', 'The code is unknown, used or expired. Sign in again.');
            }
            // A code works once, also when the request fails below: the grant goes.
            if ($get('client_id') !== $grant['client']) {
                return $fail('invalid_grant', 'The code was issued to another app.', true);
            }
            if ($get('redirect_uri') !== '' && $get('redirect_uri') !== $grant['redirect']) {
                return $fail('invalid_grant', 'redirect_uri does not match the authorization request.', true);
            }
            if (!self::pkceOk($get('code_verifier'), $grant['challenge'])) {
                return $fail('invalid_grant', 'code_verifier does not match the code_challenge.', true);
            }
        } else {
            if ($grant['refresh'] === '' || !hash_equals($grant['refresh'], $hash) || $grant['refresh_expires'] <= $now) {
                // A refresh token that was already swapped is shown again: someone kept a copy, so
                // the connection ends for safety (RFC 9700 4.14.2, security review S1).
                if ($grant['previous_refresh'] !== '' && hash_equals($grant['previous_refresh'], $hash) && $grant['previous_refresh_expires'] > $now) {
                    return $fail('invalid_grant', 'This refresh token was already used, so the connection was ended for safety. Sign in again.', true);
                }

                return $fail('invalid_grant', 'The refresh token is unknown, used or expired. Sign in again.');
            }
            if ($get('client_id') !== '' && $get('client_id') !== $grant['client']) {
                return $fail('invalid_grant', 'The refresh token was issued to another app.');
            }
        }
        $access = self::token('a', $parsed['id']);
        $refresh = self::token('r', $parsed['id']);

        return [
            'status' => 200,
            'body' => [
                'access_token' => $access,
                'token_type' => 'Bearer',
                'expires_in' => self::ACCESS_SECONDS,
                'refresh_token' => $refresh,
                'scope' => self::SCOPE,
            ],
            'grant' => [
                'code' => '',
                'code_expires' => 0,
                'access' => hash('sha256', $access),
                'access_expires' => $now + self::ACCESS_SECONDS,
                'refresh' => hash('sha256', $refresh),
                'refresh_expires' => $now + self::REFRESH_SECONDS,
                'previous_refresh' => $type === 'refresh_token' ? $grant['refresh'] : '',
                'previous_refresh_expires' => $type === 'refresh_token' ? $grant['refresh_expires'] : 0,
            ] + $grant,
        ];
    }

    /**
     * Whether a presented access token is the grant's current one.
     *
     * @param Grant $grant
     */
    public static function accessOk(array $grant, string $token, int $now): bool
    {
        $parsed = self::parseToken($token);

        return $parsed !== null && $parsed['kind'] === 'a' && $grant['access'] !== '' && $grant['access_expires'] > $now
            && hash_equals($grant['access'], hash('sha256', $token));
    }

    /**
     * Whether a token (access or refresh) belongs to the grant, for revocation.
     *
     * @param Grant $grant
     */
    public static function holds(array $grant, string $token): bool
    {
        $hash = hash('sha256', $token);

        return ($grant['access'] !== '' && hash_equals($grant['access'], $hash)) || ($grant['refresh'] !== '' && hash_equals($grant['refresh'], $hash));
    }

    /**
     * A stored grant with every field typed, or null.
     *
     * @return Grant|null
     */
    public static function readGrant(mixed $data): ?array
    {
        if (!\is_array($data)) {
            return null;
        }
        $s = static fn (string $key): string => \is_string($data[$key] ?? null) ? $data[$key] : '';
        $i = static fn (string $key): int => \is_int($data[$key] ?? null) ? $data[$key] : 0;

        return [
            'client' => $s('client'),
            'name' => $s('name'),
            'user' => $s('user'),
            'created' => $i('created'),
            'code' => $s('code'),
            'code_expires' => $i('code_expires'),
            'challenge' => $s('challenge'),
            'redirect' => $s('redirect'),
            'access' => $s('access'),
            'access_expires' => $i('access_expires'),
            'refresh' => $s('refresh'),
            'refresh_expires' => $i('refresh_expires'),
            'previous_refresh' => $s('previous_refresh'),
            'previous_refresh_expires' => $i('previous_refresh_expires'),
        ];
    }

    /**
     * Whether a grant can still be used: its code or its refresh token still works.
     *
     * @param Grant $grant
     */
    public static function live(array $grant, int $now): bool
    {
        return ($grant['code'] !== '' && $grant['code_expires'] > $now) || $grant['refresh_expires'] > $now;
    }
}
