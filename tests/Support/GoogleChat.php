<?php

namespace Firith\Converse\GoogleChat\Tests\Support;

use Firith\Converse\GoogleChat\Jwt;
use Firith\Converse\GoogleChat\RequestVerifier;
use Illuminate\Support\Facades\Http;

/**
 * Test helpers for the Google Chat Converse driver: signing keys, tokens, faked Google endpoints and payloads.
 */
class GoogleChat
{
    public const string PROJECT_NUMBER = '123456789012';

    public const string ENDPOINT = 'https://lumina.example/converse/assistant/google-chat';

    public const string SERVICE_ACCOUNT = 'converse-bot@lumina-chat.iam.gserviceaccount.com';

    public const string KEY_ID = 'google-test-key';

    /** @var array<string, array{private: string, certificate: string}> */
    protected static array $keys = [];

    /**
     * A cached RSA key pair with a self-signed certificate, as Google publishes them.
     *
     * @return array{private: string, certificate: string}
     */
    public static function key(string $name = 'google'): array
    {
        return static::$keys[$name] ??= static::generateKey();
    }

    /**
     * @return array{private: string, certificate: string}
     */
    protected static function generateKey(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'chat@system.gserviceaccount.com'], $key, ['digest_alg' => 'sha256']);
        $certificate = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);

        openssl_pkey_export($key, $private);
        openssl_x509_export($certificate, $certificatePem);

        return ['private' => $private, 'certificate' => $certificatePem];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    public static function token(array $claims, string $key = 'google', string $kid = self::KEY_ID): string
    {
        $input = Jwt::encodeSegment(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid]).'.'.Jwt::encodeSegment($claims);

        openssl_sign($input, $signature, static::key($key)['private'], OPENSSL_ALGO_SHA256);

        return $input.'.'.Jwt::base64UrlEncode($signature);
    }

    /**
     * Claims of the self-signed token Chat sends when the audience is the project number.
     *
     * @return array<string, mixed>
     */
    public static function projectNumberClaims(array $overrides = []): array
    {
        return [
            'iss' => RequestVerifier::CHAT_ISSUER,
            'aud' => static::PROJECT_NUMBER,
            'iat' => time(),
            'exp' => time() + 3600,
            ...$overrides,
        ];
    }

    /**
     * Claims of the Google-signed ID token sent when the audience is the endpoint URL.
     *
     * @return array<string, mixed>
     */
    public static function idTokenClaims(string $email, array $overrides = []): array
    {
        return [
            'iss' => 'https://accounts.google.com',
            'aud' => static::ENDPOINT,
            'email' => $email,
            'email_verified' => true,
            'iat' => time(),
            'exp' => time() + 3600,
            ...$overrides,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function credentials(): array
    {
        return [
            'type' => 'service_account',
            'client_email' => static::SERVICE_ACCOUNT,
            'private_key' => static::key('service-account')['private'],
            'private_key_id' => 'service-account-key',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];
    }

    /**
     * Configure the "google-chat" connection for tests.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function configure(array $overrides = []): void
    {
        config(['converse.connections.google-chat' => [
            'driver' => 'google-chat',
            'credentials' => static::credentials(),
            'audience' => static::PROJECT_NUMBER,
            'project_number' => null,
            'addon' => false,
            'commands' => [],
            ...$overrides,
        ]]);
    }

    /**
     * Fake Google's public certificates and OAuth token endpoint, plus any Chat API responses.
     *
     * @param  array<string, mixed>  $responses
     */
    public static function fakeGoogle(array $responses = []): void
    {
        Http::preventStrayRequests();

        $certificates = [static::KEY_ID => static::key()['certificate']];

        Http::fake([
            RequestVerifier::CHAT_CERTS_URL => Http::response($certificates, 200, ['Cache-Control' => 'public, max-age=3600']),
            RequestVerifier::GOOGLE_CERTS_URL => Http::response($certificates, 200, ['Cache-Control' => 'public, max-age=3600']),
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.test-token', 'expires_in' => 3599, 'token_type' => 'Bearer']),
            ...$responses,
        ]);
    }

    /**
     * A classic MESSAGE interaction event in a threaded space.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    public static function spaceMessage(array $message = []): array
    {
        $space = ['name' => 'spaces/AAAA', 'type' => 'ROOM', 'spaceType' => 'SPACE', 'displayName' => 'Lumina'];

        return [
            'type' => 'MESSAGE',
            'eventTime' => '2026-12-03T10:15:30.123456Z',
            'space' => $space,
            'user' => static::human(),
            'message' => [
                'name' => 'spaces/AAAA/messages/MMMM.MMMM',
                'sender' => static::human(),
                'createTime' => '2026-12-03T10:15:30.123456Z',
                'text' => '@Lumina Bot what is the status?',
                'argumentText' => ' what is the status?',
                'thread' => ['name' => 'spaces/AAAA/threads/TTTT'],
                'space' => $space,
                'annotations' => [[
                    'type' => 'USER_MENTION',
                    'startIndex' => 0,
                    'length' => 11,
                    'userMention' => ['user' => ['name' => 'users/app', 'displayName' => 'Lumina Bot', 'type' => 'BOT'], 'type' => 'MENTION'],
                ]],
                ...$message,
            ],
        ];
    }

    /**
     * A classic MESSAGE interaction event in a direct message with the app.
     *
     * @return array<string, mixed>
     */
    public static function directMessage(string $text = 'Hello there'): array
    {
        $space = ['name' => 'spaces/DDDD', 'type' => 'DM', 'spaceType' => 'DIRECT_MESSAGE', 'singleUserBotDm' => true];

        return [
            'type' => 'MESSAGE',
            'eventTime' => '2026-12-03T10:15:30Z',
            'space' => $space,
            'user' => static::human(),
            'message' => [
                'name' => 'spaces/DDDD/messages/NNNN.NNNN',
                'sender' => static::human(),
                'createTime' => '2026-12-03T10:15:30Z',
                'text' => $text,
                'argumentText' => $text,
                'thread' => ['name' => 'spaces/DDDD/threads/NNNN'],
                'space' => $space,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function human(): array
    {
        return ['name' => 'users/111222333', 'displayName' => 'Jane Doe', 'email' => 'jane@lumina.example', 'type' => 'HUMAN'];
    }
}
