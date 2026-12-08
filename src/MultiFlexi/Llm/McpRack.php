<?php

declare(strict_types=1);

namespace MultiFlexi\Llm;

/**
 * SPDX-License-Identifier: MIT
 */
final class McpRack
{
    private string $baseUrl;
    private string $mcpUrl;
    private ?string $session = null;
    private ?string $protocol = null;
    private int $nextId = 1;

    public function __construct(string $baseUrl, private string $token = '', string $mcpUrl = '', private int $timeout = 180, bool $allowInsecure = false, string $preset = '')
    {
        Http::assertUrl($baseUrl, 'MCPRACK_BASE_URL');
        $this->baseUrl = rtrim($baseUrl, '/');
        $aggregate = $this->baseUrl.'/proxy/mcp/aggregate';
        $this->mcpUrl = $mcpUrl === '' ? $aggregate : $mcpUrl;
        Http::assertUrl($this->mcpUrl, 'MCPRACK_MCP_URL');
        // The aggregate, optionally with a signed path token and/or a preset
        // (a named server subset with its own aggregate: .../p/<id>).
        $tail = $this->mcpUrl === $aggregate ? '' : (str_starts_with($this->mcpUrl, $aggregate.'/') ? substr($this->mcpUrl, strlen($aggregate)) : null);
        if ($tail === null || preg_match('~^(?:/(?!p/)[^/]+)?(?:/p/[1-9][0-9]{0,8})?$~D', $tail) !== 1) {
            throw new LlmException(_('MCPRACK_MCP_URL must be the aggregate relay on MCPRACK_BASE_URL, optionally with a signed path token and a preset.'), 64);
        }
        if ($preset !== '') {
            if (preg_match('/^[1-9][0-9]{0,8}$/D', $preset) !== 1) {
                throw new LlmException(_('MCPRACK_PRESET must be the numeric id of an MCPRack preset.'), 64);
            }
            if (str_contains($tail, '/p/')) {
                throw new LlmException(_('Set the preset either in MCPRACK_MCP_URL or in MCPRACK_PRESET, not in both.'), 64);
            }
            $this->mcpUrl .= '/p/'.$preset;
        }
        $parts = parse_url($this->baseUrl);
        if (!$allowInsecure && $parts['scheme'] !== 'https'
            && !in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw new LlmException(_('MCPRack requires HTTPS or loopback. Set MCPRACK_ALLOW_INSECURE=1 only for a trusted private HTTP deployment.'), 64);
        }
        if (preg_match('/[\x00-\x20\x7f]/', $token) === 1) {
            throw new LlmException(_('MCPRACK_TOKEN contains invalid Bearer token characters.'), 64);
        }
        if ($timeout < 1 || $timeout > 3600) {
            throw new LlmException(_('LLM_TIMEOUT must be between 1 and 3600 seconds.'), 64);
        }
    }

    public function recommendedEngine(): \stdClass
    {
        if ($this->token === '') {
            throw new LlmException(_('MCPRack LLM discovery requires MCPRACK_TOKEN with config:read scope.'), 64);
        }
        $response = Http::request($this->baseUrl.'/api/v1/me/agent', 'GET', $this->headers(), null, $this->timeout, 'MCPRack');
        $data = self::decode($response['body']);
        $engine = $data->data->llm ?? null;
        $gateway = $engine instanceof \stdClass && ($engine->gateway ?? false) === true;
        if (!$engine instanceof \stdClass || ($engine->provider ?? null) !== 'openai-compatible'
            || !isset($engine->base_url, $engine->model)
            || !is_string($engine->base_url) || !is_string($engine->model) || trim($engine->model) === ''
            || (!$gateway && (!isset($engine->api_key) || !is_string($engine->api_key))) || isset($data->error)) {
            throw new LlmException(_('MCPRack does not advertise a valid OpenAI-compatible LLM.'), 64);
        }
        if ($gateway) {
            // The MCPRack LLM gateway has no shared key: it accepts MCPRACK_TOKEN
            // itself (scope llm:access), which must therefore stay on MCPRack's origin.
            if (self::origin($engine->base_url) !== self::origin($this->baseUrl)) {
                throw new LlmException(_('MCPRack advertises its LLM gateway outside its own address; MCPRACK_TOKEN is not sent there.'), 64);
            }
            $engine->api_key = $this->token;
        }
        foreach (['context_window', 'max_input_tokens', 'max_output_tokens'] as $name) {
            if (isset($engine->{$name}) && (!is_int($engine->{$name}) || $engine->{$name} < 1)) {
                throw new LlmException(_('MCPRack advertises invalid LLM token limits.'), 64);
            }
        }
        return $engine;
    }

    /** @return array<string, \stdClass> */
    public function tools(): array
    {
        $tools = [];
        $cursor = null;
        $seen = [];
        for ($page = 0; $page < 16; ++$page) {
            $result = $this->rpc('tools/list', $cursor === null ? [] : ['cursor' => $cursor]);
            if (!isset($result->tools) || !is_array($result->tools)) {
                throw new LlmException(_('MCPRack returned an invalid tool list.'), 65);
            }
            foreach ($result->tools as $tool) {
                if (!$tool instanceof \stdClass || !isset($tool->name, $tool->inputSchema)
                    || !is_string($tool->name) || preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $tool->name) !== 1
                    || !$tool->inputSchema instanceof \stdClass || ($tool->inputSchema->type ?? null) !== 'object'
                    || (isset($tool->description) && !is_string($tool->description))
                    || isset($tools[$tool->name])) {
                    throw new LlmException(_('MCPRack returned an invalid or duplicate tool definition.'), 65);
                }
                $tools[$tool->name] = $tool;
                if (count($tools) > 256) {
                    throw new LlmException(_('MCPRack tool inventory exceeds the 256-tool limit.'), 65);
                }
            }
            $cursor = $result->nextCursor ?? null;
            if ($cursor === null) {
                return $tools;
            }
            if (!is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
                throw new LlmException(_('MCPRack returned an invalid or repeated pagination cursor.'), 65);
            }
            $seen[$cursor] = true;
        }
        throw new LlmException(_('MCPRack tool pagination exceeds the 16-page limit.'), 65);
    }

    /**
     * Execute one tool. With $returnToolErrors a result flagged isError is
     * returned to the caller (to be shown to the LLM) instead of failing.
     */
    public function call(string $name, \stdClass $arguments, bool $returnToolErrors = false): \stdClass
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
        if (($result->isError ?? false) !== false && !$returnToolErrors) {
            throw new LlmException(_('An MCPRack tool reported an execution error. No tool retry was attempted.'), 65);
        }
        if (!isset($result->content) || !is_array($result->content)) {
            throw new LlmException(_('MCPRack returned an invalid tool result.'), 65);
        }
        return $result;
    }

    private function rpc(string $method, array $params): \stdClass
    {
        if ($this->protocol === null) {
            $initialized = $this->send('initialize', [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'multiflexi-llm', 'version' => '0.1.1'],
            ]);
            $version = $initialized->protocolVersion ?? null;
            if (!in_array($version, ['2025-06-18', '2025-03-26'], true)
                || !isset($initialized->capabilities->tools) || !is_object($initialized->capabilities->tools)) {
                throw new LlmException(_('MCPRack negotiated an unsupported MCP protocol or lacks tool capability.'), 65);
            }
            $this->protocol = $version;
            Http::request($this->mcpUrl, 'POST', $this->headers(), [
                'jsonrpc' => '2.0', 'method' => 'notifications/initialized',
            ], $this->timeout, 'MCPRack', [200, 202, 204]);
        }
        return $this->send($method, $params);
    }

    private function send(string $method, array $params): \stdClass
    {
        $id = $this->nextId++;
        $response = Http::request($this->mcpUrl, 'POST', $this->headers(), [
            'jsonrpc' => '2.0', 'id' => $id, 'method' => $method,
            'params' => $params === [] ? new \stdClass() : $params,
        ], $this->timeout, 'MCPRack', [200], static fn (string $body): bool => self::sseResponse($body, $id) !== null);
        if ($method === 'initialize' && isset($response['headers']['mcp-session-id'])) {
            $session = $response['headers']['mcp-session-id'];
            if ($session === '' || strlen($session) > 256 || preg_match('/[\x00-\x20\x7f]/', $session) === 1) {
                throw new LlmException(_('MCPRack returned an invalid session identifier.'), 65);
            }
            $this->session = $session;
        }
        $contentType = strtolower(explode(';', $response['headers']['content-type'] ?? '')[0]);
        $message = match ($contentType) {
            'application/json' => self::decode($response['body']),
            'text/event-stream' => self::sseResponse($response['body'], $id),
            default => throw new LlmException(_('MCPRack returned an unsupported MCP content type.'), 65),
        };
        if (!$message instanceof \stdClass || ($message->jsonrpc ?? null) !== '2.0' || ($message->id ?? null) !== $id) {
            throw new LlmException(_('MCPRack returned an invalid or unmatched JSON-RPC response.'), 65);
        }
        if (property_exists($message, 'error')) {
            throw new LlmException(_('MCPRack returned a JSON-RPC error. No tool retry was attempted.'), 65);
        }
        if (!isset($message->result) || !$message->result instanceof \stdClass) {
            throw new LlmException(_('MCPRack returned an invalid JSON-RPC result.'), 65);
        }
        return $message->result;
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return $scheme.'://'.strtolower($parts['host']).':'.$port;
    }

    private function headers(): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream'];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer '.$this->token;
        }
        if ($this->session !== null) {
            $headers[] = 'Mcp-Session-Id: '.$this->session;
        }
        if ($this->protocol !== null) {
            $headers[] = 'MCP-Protocol-Version: '.$this->protocol;
        }
        return $headers;
    }

    private static function decode(string $body): \stdClass
    {
        try {
            $data = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new LlmException(_('MCPRack returned invalid JSON.'), 65);
        }
        if (!$data instanceof \stdClass) {
            throw new LlmException(_('MCPRack returned an invalid response object.'), 65);
        }
        return $data;
    }

    private static function sseResponse(string $body, int $id): ?\stdClass
    {
        $events = preg_split('/\n\n/', str_replace(["\r\n", "\r"], "\n", $body));
        // The last event is incomplete until its terminating blank line arrives.
        array_pop($events);
        foreach ($events as $event) {
            $data = [];
            foreach (explode("\n", $event) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $data[] = preg_replace('/^ /', '', substr($line, 5));
                }
            }
            if ($data !== []) {
                $message = self::decode(implode("\n", $data));
                if (($message->id ?? null) === $id) {
                    return $message;
                }
            }
        }
        return null;
    }
}
