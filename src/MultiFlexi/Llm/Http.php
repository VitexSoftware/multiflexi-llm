<?php

declare(strict_types=1);

namespace MultiFlexi\Llm;

/**
 * SPDX-License-Identifier: MIT
 */
final class Http
{
    public static function assertUrl(string $url, string $setting): void
    {
        $parts = parse_url($url);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new LlmException(sprintf(_('%s must be an HTTP(S) URL without credentials, query or fragment.'), $setting), 64);
        }
    }

    /** @return array{body: string, headers: array<string, string>} */
    public static function request(
        string $url,
        string $method,
        array $headers,
        ?array $payload,
        int $timeout,
        string $service,
        array $accepted = [200],
        ?\Closure $streamComplete = null,
    ): array {
        if (!function_exists('curl_init')) {
            throw new LlmException(_('The PHP curl extension is required.'), 64);
        }
        $body = '';
        $responseHeaders = [];
        $tooLarge = false;
        $complete = false;
        $handle = curl_init($url);
        if ($handle === false) {
            throw new LlmException(sprintf(_('Cannot initialize the %s HTTP client.'), $service), 64);
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            // Never forward job data or credentials through ambient proxies.
            CURLOPT_PROXY => '',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge, &$complete, &$responseHeaders, $streamComplete): int {
                if (strlen($body) + strlen($chunk) > 8 * 1024 * 1024) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                if ($streamComplete !== null
                    && str_starts_with(strtolower($responseHeaders['content-type'] ?? ''), 'text/event-stream')
                    && $streamComplete($body)) {
                    $complete = true;
                    return 0;
                }
                return strlen($chunk);
            },
        ]);
        if ($payload !== null) {
            try {
                curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
            } catch (\JsonException $error) {
                throw new LlmException(_('The request contains invalid UTF-8 or JSON data.'), 64);
            }
        }
        $result = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        unset($handle);
        if ($tooLarge) {
            throw new LlmException(sprintf(_('The %s response exceeds the 8 MiB limit.'), $service), 65);
        }
        if ($result === false && !$complete) {
            $tlsError = in_array($errno, [35, 51, 58, 59, 60, 77, 82, 83], true);
            throw new LlmException(
                sprintf($tlsError ? _('%s TLS verification failed.') : _('%s connection failed or timed out.'), $service),
                $tlsError ? 64 : 75,
            );
        }
        if ($status === 401 || $status === 403) {
            throw new LlmException(sprintf(_('%s authentication failed. Check credentials and token scopes.'), $service), 77, $status);
        }
        if (in_array($status, [408, 425, 429], true) || $status >= 500) {
            throw new LlmException(sprintf(_('%s temporarily unavailable (HTTP %d).'), $service, $status), 75, $status);
        }
        if (!in_array($status, $accepted, true)) {
            throw new LlmException(sprintf(_('Unexpected %s response (HTTP %d). Check the configured endpoint.'), $service, $status), 64);
        }
        return ['body' => $body, 'headers' => $responseHeaders];
    }
}
