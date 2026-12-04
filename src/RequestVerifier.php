<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Verifies the bearer token Google Chat sends with every HTTP interaction event.
 *
 * @see https://developers.google.com/workspace/chat/verify-requests-from-chat
 */
class RequestVerifier
{
    public const string CHAT_ISSUER = 'chat@system.gserviceaccount.com';

    public const string CHAT_CERTS_URL = 'https://www.googleapis.com/service_accounts/v1/metadata/x509/chat@system.gserviceaccount.com';

    public const string GOOGLE_CERTS_URL = 'https://www.googleapis.com/oauth2/v1/certs';

    /** @var array<int, string> */
    protected const array GOOGLE_ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

    protected const int LEEWAY = 60;

    /**
     * @param  string  $audience  The Cloud project number or the endpoint URL configured as the token audience.
     * @param  string|null  $projectNumber  Pins Workspace add-on tokens to this project's service agent.
     */
    public function __construct(protected string $audience, protected ?string $projectNumber = null) {}

    public function verify(Request $request): bool
    {
        if ($this->audience === '') {
            return false;
        }

        $token = $request->bearerToken();

        if ($token === null || $token === '') {
            return false;
        }

        $jwt = Jwt::decode($token);

        if ($jwt === null || ($jwt['header']['alg'] ?? null) !== 'RS256') {
            return false;
        }

        $certificate = $this->certificate($this->certificatesUrl(), (string) ($jwt['header']['kid'] ?? ''));

        return $certificate !== null
            && Jwt::verifySignature($jwt['input'], $jwt['signature'], $certificate)
            && $this->validClaims($jwt['claims']);
    }

    protected function usesProjectNumber(): bool
    {
        return ctype_digit($this->audience);
    }

    protected function certificatesUrl(): string
    {
        return $this->usesProjectNumber() ? static::CHAT_CERTS_URL : static::GOOGLE_CERTS_URL;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    protected function validClaims(array $claims): bool
    {
        $now = time();
        $audiences = (array) ($claims['aud'] ?? []);

        if (! in_array($this->audience, $audiences, true)) {
            return false;
        }

        if (! is_numeric($claims['exp'] ?? null) || (int) $claims['exp'] < $now - static::LEEWAY) {
            return false;
        }

        if (is_numeric($claims['iat'] ?? null) && (int) $claims['iat'] > $now + static::LEEWAY) {
            return false;
        }

        if ($this->usesProjectNumber()) {
            return ($claims['iss'] ?? null) === static::CHAT_ISSUER;
        }

        return in_array($claims['iss'] ?? null, static::GOOGLE_ISSUERS, true)
            && ($claims['email_verified'] ?? false) === true
            && in_array($claims['email'] ?? null, $this->allowedEmails(), true);
    }

    /**
     * @return array<int, string>
     */
    protected function allowedEmails(): array
    {
        $emails = [static::CHAT_ISSUER];

        if ($this->projectNumber !== null && $this->projectNumber !== '') {
            $emails[] = "service-{$this->projectNumber}@gcp-sa-gsuiteaddons.iam.gserviceaccount.com";
        }

        return $emails;
    }

    protected function certificate(string $url, string $kid): ?string
    {
        if ($kid === '') {
            return null;
        }

        $certificates = $this->certificates($url);

        if (! isset($certificates[$kid]) && Cache::add('converse:google-chat:certs-refreshed:'.hash('sha256', $url), true, 60)) {
            $certificates = $this->certificates($url, fresh: true);
        }

        return $certificates[$kid] ?? null;
    }

    /**
     * @return array<string, string>
     */
    protected function certificates(string $url, bool $fresh = false): array
    {
        $key = 'converse:google-chat:certs:'.hash('sha256', $url);

        if (! $fresh && is_array($cached = Cache::get($key))) {
            /** @var array<string, string> $cached */
            return $cached;
        }

        try {
            $response = Http::timeout(10)->get($url)->throw();
        } catch (Throwable $throwable) {
            report($throwable);

            return [];
        }

        $certificates = array_filter((array) $response->json(), is_string(...));

        preg_match('/max-age=(\d+)/', (string) $response->header('Cache-Control'), $matches);

        Cache::put($key, $certificates, max(60, (int) ($matches[1] ?? 3600)));

        /** @var array<string, string> $certificates */
        return $certificates;
    }
}
