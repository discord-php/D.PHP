<?php

declare(strict_types=1);

/*
 * This file is a part of the D.PHP project.
 *
 * Copyright (c) 2020-present David Cole <david.cole1340@gmail.com>
 *
 * This source file is subject to the GNU Affero General Public License v3.0 or later
 * that is bundled with this source code in the LICENSE.md file.
 */

namespace DPHP\Studio;

use InvalidArgumentException;
use JsonException;

/**
 * Interoperable URL share-link codec shared between DiscordPHP.org Web Studio and D.PHP.
 *
 * Wire format:
 *   - `#state=v1.<base64url(gzdeflate(utf8-json))>` (raw deflate; matches browser CompressionStream('deflate-raw'))
 *   - `#state=v1u.<base64url(utf8-json)>` (uncompressed fallback; also accepts legacy `j1.`)
 */
final class ShareLinkCodec
{
    public const DEFAULT_BASE_URL = 'https://discordphp.org/studio.html';
    public const MAX_TOKEN_LENGTH = 65536;
    public const MAX_DECOMPRESSED_BYTES = 65536;
    public const DISCORD_LINK_BUTTON_MAX_URL = 512;

    private string $baseUrl;

    public function __construct(?string $baseUrl = null)
    {
        $resolved = trim((string) ($baseUrl ?? self::DEFAULT_BASE_URL));
        $this->baseUrl = $resolved !== '' ? $resolved : self::DEFAULT_BASE_URL;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Encode a standard Discord message JSON payload into a `v1.` or `v1u.` token.
     *
     * @param array<string, mixed>|CanonicalPayload $payload
     */
    public function encodeToken(array|CanonicalPayload $payload): string
    {
        $data = $payload instanceof CanonicalPayload ? $payload->toArray() : $payload;

        try {
            $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('Could not JSON-encode payload for share link: '.$error->getMessage(), 0, $error);
        }

        if (strlen($json) > self::MAX_DECOMPRESSED_BYTES) {
            throw new InvalidArgumentException('Payload exceeds maximum share-link size of '.self::MAX_DECOMPRESSED_BYTES.' bytes.');
        }

        $uncompressedToken = 'v1u.'.self::base64UrlEncode($json);

        $deflated = gzdeflate($json, 9);
        if ($deflated !== false) {
            $compressedToken = 'v1.'.self::base64UrlEncode($deflated);
            if (strlen($compressedToken) < strlen($uncompressedToken)) {
                return $compressedToken;
            }
        }

        return $uncompressedToken;
    }

    /**
     * Build a full Web Studio share URL (`<baseUrl>#state=<token>`).
     *
     * @param array<string, mixed>|CanonicalPayload $payload
     */
    public function encodeUrl(array|CanonicalPayload $payload, ?string $baseUrl = null): string
    {
        $base = rtrim(trim($baseUrl ?? $this->baseUrl), '#');

        return $base.'#state='.$this->encodeToken($payload);
    }

    public function fitsDiscordLinkButton(string $url): bool
    {
        return strlen($url) <= self::DISCORD_LINK_BUTTON_MAX_URL;
    }

    /**
     * Decode a Studio share URL (`#state=`, `?state=`, `?data=`) or bare token (`v1.`, `v1u.`, `j1.`).
     *
     * @return array<string, mixed>
     */
    public function decode(string $urlOrToken): array
    {
        $token = $this->extractToken($urlOrToken);
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            throw new InvalidArgumentException('Share token is empty or exceeds maximum length.');
        }

        $dotPos = strpos($token, '.');
        if ($dotPos === false) {
            throw new InvalidArgumentException('Share token is missing version prefix (expected v1. or v1u.).');
        }

        $prefix = substr($token, 0, $dotPos);
        $encoded = substr($token, $dotPos + 1);
        $binary = self::base64UrlDecode($encoded);

        if ($prefix === 'v1') {
            $json = @gzinflate($binary, self::MAX_DECOMPRESSED_BYTES);
            if ($json === false) {
                throw new InvalidArgumentException('Could not decompress share token (corrupt deflate stream or exceeds 64 KiB cap).');
            }
        } elseif ($prefix === 'v1u' || $prefix === 'j1') {
            if (strlen($binary) > self::MAX_DECOMPRESSED_BYTES) {
                throw new InvalidArgumentException('Share token payload exceeds 64 KiB cap.');
            }
            $json = $binary;
        } else {
            throw new InvalidArgumentException("Unsupported share token version '{$prefix}'.");
        }

        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException('Decoded share token is not valid JSON: '.$error->getMessage(), 0, $error);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Decoded share token must be a JSON object.');
        }

        return $decoded;
    }

    public function extractToken(string $urlOrToken): string
    {
        $trimmed = trim($urlOrToken);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/^(?:v1|v1u|j1)\.[A-Za-z0-9\-_]+$/', $trimmed) === 1) {
            return $trimmed;
        }

        $parts = parse_url($trimmed);
        if (is_array($parts)) {
            foreach (['fragment', 'query'] as $segment) {
                if (! isset($parts[$segment]) || $parts[$segment] === '') {
                    continue;
                }
                parse_str($parts[$segment], $params);
                foreach (['state', 'data'] as $key) {
                    if (isset($params[$key]) && is_string($params[$key]) && trim($params[$key]) !== '') {
                        return trim($params[$key]);
                    }
                }
            }
        }

        if (preg_match('/(?:[#?&](?:state|data)=)([A-Za-z0-9\-_.%]+)/', $trimmed, $matches) === 1) {
            return rawurldecode($matches[1]);
        }

        throw new InvalidArgumentException('Could not locate #state= or ?state= share token in input.');
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): string
    {
        if ($encoded === '' || preg_match('/^[A-Za-z0-9\-_]+$/', $encoded) !== 1) {
            throw new InvalidArgumentException('Share token contains invalid base64url characters.');
        }

        $padded = strtr($encoded, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder !== 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Could not base64url-decode share token.');
        }

        return $decoded;
    }
}
