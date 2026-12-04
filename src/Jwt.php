<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat;

/**
 * Minimal RS256 JSON Web Token helpers, so the driver needs no extra dependency.
 */
class Jwt
{
    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function encodeSegment(array $data): string
    {
        return static::base64UrlEncode(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Split a compact token into its decoded parts without checking the signature.
     *
     * @return array{header: array<string, mixed>, claims: array<string, mixed>, input: string, signature: string}|null
     */
    public static function decode(string $token): ?array
    {
        $segments = explode('.', $token);

        if (count($segments) !== 3) {
            return null;
        }

        $header = json_decode((string) static::base64UrlDecode($segments[0]), true);
        $claims = json_decode((string) static::base64UrlDecode($segments[1]), true);
        $signature = static::base64UrlDecode($segments[2]);

        if (! is_array($header) || ! is_array($claims) || $signature === null || $signature === '') {
            return null;
        }

        return [
            'header' => $header,
            'claims' => $claims,
            'input' => $segments[0].'.'.$segments[1],
            'signature' => $signature,
        ];
    }

    public static function verifySignature(string $input, string $signature, string $certificate): bool
    {
        $key = openssl_pkey_get_public($certificate);

        return $key !== false && openssl_verify($input, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }
}
