<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Exceptions\DriverException;

/**
 * Issues app-authenticated access tokens for the Google Chat API from a service account key.
 */
class ServiceAccount
{
    public const string SCOPE = 'https://www.googleapis.com/auth/chat.bot';

    protected const string DEFAULT_TOKEN_URI = 'https://oauth2.googleapis.com/token';

    protected const int LIFETIME = 3600;

    /**
     * @param  array{client_email?: string, private_key?: string, private_key_id?: string, project_id?: string, token_uri?: string}  $key
     */
    public function __construct(protected array $key) {}

    /**
     * Build a service account from a key file path, a JSON string or a decoded array.
     *
     * Relative key file paths are resolved from the application's base path.
     *
     * @param  array<string, mixed>|string|null  $credentials
     */
    public static function from(array|string|null $credentials): self
    {
        if (is_string($credentials) && ! str_starts_with(ltrim($credentials), '{')) {
            $path = static::resolvePath($credentials);

            $credentials = $path === null ? null : (string) file_get_contents($path);
        }

        if (is_string($credentials)) {
            $credentials = json_decode($credentials, true);
        }

        if (! is_array($credentials) || ($credentials['client_email'] ?? '') === '' || ($credentials['private_key'] ?? '') === '') {
            throw new DriverException('The Google Chat connection needs service account credentials with a [client_email] and [private_key].');
        }

        /** @var array{client_email: string, private_key: string, private_key_id?: string, project_id?: string, token_uri?: string} $credentials */
        return new self($credentials);
    }

    /**
     * Find a key file by absolute path or relative to the application's base path.
     */
    public static function resolvePath(string $path): ?string
    {
        $path = trim($path);

        if ($path === '') {
            return null;
        }

        foreach ([$path, base_path($path)] as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function email(): string
    {
        return (string) ($this->key['client_email'] ?? '');
    }

    public function projectId(): ?string
    {
        $projectId = (string) ($this->key['project_id'] ?? '');

        return $projectId === '' ? null : $projectId;
    }

    /**
     * Get a cached access token, requesting a new one when it is about to expire.
     */
    public function accessToken(): string
    {
        $cacheKey = 'converse:google-chat:token:'.hash('sha256', $this->email().'|'.static::SCOPE);

        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        [$token, $expiresIn] = $this->requestToken();

        Cache::put($cacheKey, $token, max(1, $expiresIn - 60));

        return $token;
    }

    /**
     * @return array{0: string, 1: int}
     */
    protected function requestToken(): array
    {
        $tokenUri = (string) ($this->key['token_uri'] ?? static::DEFAULT_TOKEN_URI);

        try {
            $response = Http::asForm()
                ->timeout(30)
                ->post($tokenUri, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $this->assertion($tokenUri),
                ])
                ->throw();
        } catch (RequestException $requestException) {
            throw new DriverException(sprintf(
                'Google rejected the service account [%s] with status [%d] and error [%s].',
                $this->email(),
                $requestException->response->status(),
                (string) $requestException->response->json('error_description', $requestException->response->json('error', 'unknown error')),
            ));
        } catch (ConnectionException $connectionException) {
            throw new DriverException('Unable to reach the Google token endpoint: '.$connectionException->getMessage());
        }

        $token = (string) $response->json('access_token', '');

        if ($token === '') {
            throw new DriverException('Google did not return an access token for the service account ['.$this->email().'].');
        }

        return [$token, (int) $response->json('expires_in', static::LIFETIME)];
    }

    protected function assertion(string $audience): string
    {
        $now = time();

        $header = array_filter([
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => $this->key['private_key_id'] ?? null,
        ]);

        $claims = [
            'iss' => $this->email(),
            'scope' => static::SCOPE,
            'aud' => $audience,
            'iat' => $now,
            'exp' => $now + static::LIFETIME,
        ];

        $input = Jwt::encodeSegment($header).'.'.Jwt::encodeSegment($claims);

        $privateKey = openssl_pkey_get_private((string) ($this->key['private_key'] ?? ''));

        if ($privateKey === false || ! openssl_sign($input, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new DriverException('The Google Chat service account private key could not sign a token.');
        }

        return $input.'.'.Jwt::base64UrlEncode($signature);
    }
}
