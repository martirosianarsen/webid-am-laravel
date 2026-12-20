<?php

namespace Webid\Laravel;

use Closure;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * Talks to webid for the site: where its endpoints are, the sign-in address, the tokens (kept in the visitor's
 * session) and webid's APIs. Configured by the connection key alone.
 */
class Webid
{
    public const SESSION_TOKENS = 'webid.tokens';

    /** Who signed in with webid in this session and when: ['sub' => ..., 'at' => microtime]. */
    public const SESSION_SIGN_IN = 'webid.sign_in';

    /** The event a logout token carries (OpenID Connect Back-Channel Logout). */
    public const LOGOUT_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    /**
     * @param  ConnectionKey|Closure(): ConnectionKey  $key  read when first needed: a site without its key yet still starts
     */
    public function __construct(
        private ConnectionKey|Closure $key,
        private Http $http,
        private Cache $cache,
        private ?string $apiUrl = null,
        private ?string $chatUrl = null,
    ) {}

    /**
     * The chat widget's script, for <x-webid::chat />.
     */
    public function chatScriptUrl(): string
    {
        return $this->chatUrl().'/widget.js';
    }

    public function key(): ConnectionKey
    {
        if ($this->key instanceof Closure) {
            $this->key = ($this->key)();
        }

        return $this->key;
    }

    /** How long webid is not asked for its settings again after it did not answer, in seconds. */
    private const DOWN_FOR = 30;

    /**
     * webid's OpenID Connect settings (endpoints, keys), kept for an hour. When webid does not answer, the settings
     * read last time are used, and webid is left alone for half a minute: the visitors after the first do not wait.
     *
     * @return array<string, mixed>
     *
     * @throws Unreachable when webid does not answer and its settings were never read
     */
    public function discovery(): array
    {
        $name = 'webid.discovery.'.md5($this->key()->issuer);
        $settings = $this->cache->get($name);
        if (is_array($settings)) {
            return $settings;
        }
        $last = $this->cache->get($name.'.last');
        if (! $this->cache->has($name.'.down')) {
            try {
                $settings = $this->http->acceptJson()->connectTimeout(3)->timeout(5)
                    ->get($this->key()->issuer.'/.well-known/openid-configuration')->throw()->json();
                if (! is_array($settings) || ! is_string($settings['authorization_endpoint'] ?? null)) {
                    throw new UnexpectedValueException('Not webid\'s settings.');
                }
                $this->cache->put($name, $settings, 3600);
                $this->cache->forever($name.'.last', $settings);

                return $settings;
            } catch (Throwable $exception) {
                $this->cache->put($name.'.down', true, self::DOWN_FOR);
                if (! is_array($last)) {
                    throw new Unreachable($exception);
                }
            }
        }
        if (is_array($last)) {
            return $last;
        }
        throw new Unreachable;
    }

    /**
     * Where to send the visitor to sign in, with PKCE, a state and a nonce kept in the session.
     */
    public function authorizationUrl(Session $session, string $redirectUri): string
    {
        $verifier = self::random(64);
        $state = self::random(32);
        $nonce = self::random(32);
        $session->put('webid.flow', ['verifier' => $verifier, 'state' => $state, 'nonce' => $nonce]);

        return $this->discovery()['authorization_endpoint'].'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->key()->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => 'openid',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Finishes signing in: checks the state, exchanges the code for tokens and checks the ID token.
     *
     * @return array{claims: array<string, mixed>, tokens: array<string, mixed>}
     */
    public function finish(Session $session, string $code, string $state, string $redirectUri): array
    {
        $flow = $session->pull('webid.flow');
        if (! is_array($flow) || ! hash_equals((string) $flow['state'], $state)) {
            throw new UnexpectedValueException('The sign-in did not start here or has expired.');
        }
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'code_verifier' => $flow['verifier'],
        ]);
        $claims = $this->verifyIdToken((string) ($tokens['id_token'] ?? ''), (string) $flow['nonce']);
        $this->storeTokens($session, $tokens);

        return ['claims' => $claims, 'tokens' => $tokens];
    }

    /** The chat widget's token in the visitor's session: ['token' => ..., 'expires_at' => ...]. */
    public const SESSION_CHAT_TOKEN = 'webid.chat_token';

    /**
     * The token for the chat widget on the site's pages: it opens the chat and nothing else (webid's UserInfo refuses
     * it), so a script on the page cannot read the visitor's data with it. Traded for the access token on webid, kept
     * in the session for its few minutes. Null when nobody is signed in with webid or the site has no chat.
     */
    public function chatToken(Session $session): ?string
    {
        $kept = $session->get(self::SESSION_CHAT_TOKEN);
        if (is_array($kept) && ($kept['expires_at'] ?? 0) > time() + 30) {
            return $kept['token'];
        }
        $access = $this->accessToken($session);
        if ($access === null) {
            return null;
        }
        $endpoint = $this->discovery()['webid_chat_token_endpoint'] ?? $this->key()->issuer.'/oauth/chat-token';
        try {
            $response = $this->http->acceptJson()->timeout(10)->withToken($access)->post($endpoint);
        } catch (ConnectionException $exception) {
            throw new Unreachable($exception);
        }
        if (! $response->successful() || ! is_string($response->json('chat_token'))) {
            return null;
        }
        $session->put(self::SESSION_CHAT_TOKEN, ['token' => $response->json('chat_token'), 'expires_at' => time() + (int) $response->json('expires_in', 600)]);

        return $response->json('chat_token');
    }

    /**
     * The signed-in visitor's access token for webid, refreshed when it ran out. It stays on the site's server: the
     * pages get the chat token (chatToken()).
     */
    public function accessToken(Session $session): ?string
    {
        $tokens = $session->get(self::SESSION_TOKENS);
        if (! is_array($tokens)) {
            return null;
        }
        if (($tokens['expires_at'] ?? 0) > time() + 30) {
            return $tokens['access_token'];
        }
        if (empty($tokens['refresh_token'])) {
            return null;
        }
        try {
            $fresh = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
        } catch (Unreachable $exception) {
            // webid did not answer: the visitor's tokens stay, for the next try.
            throw $exception;
        } catch (RuntimeException) {
            // webid no longer gives this site the visitor's data (or the visitor disconnected it): sign in again.
            $session->forget(self::SESSION_TOKENS);

            return null;
        }
        $this->storeTokens($session, $fresh + ['id_token' => $tokens['id_token'] ?? null]);

        return $fresh['access_token'];
    }

    /**
     * Where to send the visitor to sign out of webid too, coming back to the site (null when webid has no such page
     * or does not answer). The address names the site
     * (client_id), never the ID token: that would leave the person's data in browser history and server logs. webid
     * asks the person whether to sign out of webid as well.
     */
    public function logoutUrl(string $returnTo): ?string
    {
        try {
            $endpoint = $this->discovery()['end_session_endpoint'] ?? null;
        } catch (Unreachable) {
            // Signed out of the site all the same.
            return null;
        }
        if (! is_string($endpoint)) {
            return null;
        }

        return $endpoint.'?'.http_build_query(['client_id' => $this->key()->clientId, 'post_logout_redirect_uri' => $returnTo]);
    }

    /**
     * webid's shared list of places (the site needs the "Places" service on). For example places(['parent' => 'AM-ER'])
     * or place('am-er-kentron').
     *
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    public function places(array $query = []): array
    {
        return $this->api('/v1/places', $query)['data'] ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function place(string $code): ?array
    {
        $response = $this->http->acceptJson()->timeout(10)->withToken($this->serviceToken('places'))->get($this->apiUrl().'/v1/places/'.rawurlencode($code));

        return $response->status() === 404 ? null : $response->throw()->json('data');
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function api(string $path, array $query): array
    {
        return $this->http->acceptJson()->timeout(10)->withToken($this->serviceToken('places'))->get($this->apiUrl().$path, $query)->throw()->json();
    }

    private function apiUrl(): string
    {
        return rtrim($this->apiUrl ?: $this->key()->apiUrl(), '/');
    }

    /**
     * webid's chat (its address), where the site's orders go.
     */
    public function chatUrl(): string
    {
        return rtrim($this->chatUrl ?: $this->key()->chatUrl(), '/');
    }

    /**
     * A token for the site itself (its client_id and secret), kept until shortly before it runs out.
     */
    public function serviceToken(string $scope): string
    {
        $cacheKey = 'webid.service_token.'.md5($this->key()->clientId.$scope);
        $token = $this->cache->get($cacheKey);
        if (is_string($token)) {
            return $token;
        }
        $tokens = $this->tokenRequest(['grant_type' => 'client_credentials', 'scope' => $scope]);
        $this->cache->put($cacheKey, $tokens['access_token'], max(60, (int) ($tokens['expires_in'] ?? 900) - 60));

        return $tokens['access_token'];
    }

    /**
     * @param  array<string, string>  $form
     * @return array<string, mixed>
     */
    private function tokenRequest(array $form): array
    {
        $endpoint = $this->discovery()['token_endpoint'];
        try {
            $response = $this->http->asForm()->acceptJson()->timeout(10)
                ->withBasicAuth(rawurlencode($this->key()->clientId), rawurlencode($this->key()->clientSecret))
                ->post($endpoint, $form);
        } catch (ConnectionException $exception) {
            throw new Unreachable($exception);
        }
        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw new RuntimeException('webid refused the request: '.($response->json('error_description') ?? $response->json('error') ?? $response->status()));
        }

        return $response->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyIdToken(string $jwt, string $nonce): array
    {
        $claims = $this->verified($jwt);
        if (! hash_equals($nonce, (string) ($claims['nonce'] ?? ''))) {
            throw new UnexpectedValueException('The ID token is not for this site.');
        }

        return $claims;
    }

    /**
     * A token signed by webid for this site: its signature, issuer and audience hold.
     *
     * @return array<string, mixed>
     */
    private function verified(string $jwt): array
    {
        $keys = $this->cache->remember('webid.jwks.'.md5($this->key()->issuer), 3600, fn (): array => $this->http
            ->acceptJson()->timeout(10)->get($this->discovery()['jwks_uri'])->throw()->json());
        $claims = json_decode(json_encode(JWT::decode($jwt, JWK::parseKeySet($keys))), true);
        if (($claims['iss'] ?? null) !== $this->key()->issuer || ! in_array($this->key()->clientId, (array) ($claims['aud'] ?? []), true)) {
            throw new UnexpectedValueException('The token is not for this site.');
        }

        return $claims;
    }

    /**
     * Takes webid's word that a person is signed out of this site (a logout token posted to /webid/backchannel-logout)
     * and returns that person's webid id. From then on signedOutSince() is true for the sessions they had.
     */
    public function signOut(string $logoutToken): string
    {
        $claims = $this->verified($logoutToken);
        if (! isset($claims['sub'], $claims['events'][self::LOGOUT_EVENT]) || isset($claims['nonce'])) {
            throw new UnexpectedValueException('Not a logout token.');
        }
        $this->cache->forever(self::signedOutKey((string) $claims['sub']), microtime(true));

        return (string) $claims['sub'];
    }

    /**
     * Whether webid signed this person out after the given moment (when their session here began).
     */
    public function signedOutSince(string $sub, float $since): bool
    {
        return (float) $this->cache->get(self::signedOutKey($sub), 0) > $since;
    }

    private static function signedOutKey(string $sub): string
    {
        return 'webid.signed_out.'.hash('sha256', $sub);
    }

    /**
     * @param  array<string, mixed>  $tokens
     */
    private function storeTokens(Session $session, array $tokens): void
    {
        $session->put(self::SESSION_TOKENS, [
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? null,
            'id_token' => $tokens['id_token'] ?? null,
            'expires_at' => time() + (int) ($tokens['expires_in'] ?? 900),
        ]);
        // A chat token from before (another sign-in, or older permissions) is not handed out again.
        $session->forget(self::SESSION_CHAT_TOKEN);
    }

    private static function random(int $bytes): string
    {
        return self::base64Url(random_bytes($bytes));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
