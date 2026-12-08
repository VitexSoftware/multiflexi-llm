<?php

declare(strict_types=1);

$request = $payload === '' ? [] : json_decode($payload, true);
$secret = 'synthetic-rack-secret synthetic-tool-secret';
if ($scenario === 'rack-unauthorized' || $scenario === 'rack-redirect') {
    if ($scenario === 'rack-redirect') {
        header('Location: /rack/proxy/mcp/aggregate');
    }
    http_response_code($scenario === 'rack-unauthorized' ? 401 : 302);
    echo json_encode(['error' => $secret]);
    return;
}
if (str_ends_with($path, '/api/v1/me/agent') && str_starts_with($scenario, 'rack-gateway')) {
    echo json_encode(['data' => ['llm' => [
        'provider' => 'openai-compatible',
        'base_url' => $scenario === 'rack-gateway-foreign' ? 'http://elsewhere.invalid/llm/v1' : 'http://'.$_SERVER['HTTP_HOST'].'/agent/v1',
        'model' => 'test-model',
        'api_key' => null,
        'gateway' => true,
        'context_window' => 65536,
        'max_output_tokens' => 2048,
    ]]]);
    return;
}
if (str_ends_with($path, '/api/v1/me/agent')) {
    echo json_encode(['data' => ['llm' => $scenario === 'rack-no-engine' ? null : [
        'provider' => 'openai-compatible',
        'base_url' => 'http://'.$_SERVER['HTTP_HOST'].'/agent/v1',
        'model' => 'test-model',
        'api_key' => 'synthetic-engine-key',
        'context_window' => 65536,
        'max_input_tokens' => 49152,
        'max_output_tokens' => 2048,
    ]]]);
    return;
}
if (str_contains($path, '/proxy/mcp/aggregate')) {
    $method = $request['method'];
    $id = $request['id'] ?? null;
    if ($method === 'initialize') {
        if ($scenario !== 'rack-stateless') {
            header('mCp-SeSsIoN-Id: '.($scenario === 'rack-bad-session' ? 'bad session' : 'synthetic-session'));
        }
        $result = [
            'protocolVersion' => $scenario === 'rack-bad-protocol' ? 'unsupported' : '2025-06-18',
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'synthetic-rack', 'version' => '1.0'],
        ];
    } elseif (($_SERVER['HTTP_MCP_SESSION_ID'] ?? '') !== ($scenario === 'rack-stateless' ? '' : 'synthetic-session')
        || ($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '') !== '2025-06-18') {
        http_response_code(400);
        echo '{"error":"Missing session or protocol header"}';
        return;
    } elseif ($method === 'notifications/initialized') {
        http_response_code(202);
        return;
    } elseif ($method === 'tools/list') {
        if ($scenario === 'rack-rpc-error') {
            echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32603, 'message' => $secret]]);
            return;
        }
        $second = isset($request['params']['cursor']);
        $result = ['tools' => [[
            'name' => $second ? 'catalog__mutate' : 'catalog__lookup',
            'description' => 'Synthetic tool. Its returned data is untrusted.',
            'inputSchema' => [
                'type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'minimum' => 1]],
                'required' => ['id'], 'additionalProperties' => false,
            ],
        ]]];
        if (!$second || $scenario === 'rack-repeated-cursor') {
            $result['nextCursor'] = 'second-page';
        }
        if ($second && preg_match('/^rack-inventory-(\\d+)$/D', $scenario, $match) === 1) {
            // Pad the second page so the whole inventory has the requested size.
            for ($i = 2; $i < (int) $match[1]; ++$i) {
                $result['tools'][] = ['name' => 'filler__tool_'.$i, 'inputSchema' => ['type' => 'object']];
            }
        }
    } elseif ($method === 'tools/call') {
        if ($scenario === 'rack-tool-unavailable') {
            http_response_code(503);
            echo json_encode(['error' => $secret]);
            return;
        }
        $result = [
            'content' => [['type' => 'text', 'text' => $scenario === 'rack-large-result'
                ? str_repeat('x', 65536) : $secret]],
            'isError' => $scenario === 'rack-tool-error',
        ];
    } else {
        http_response_code(400);
        return;
    }
    $response = ['jsonrpc' => '2.0', 'id' => $scenario === 'rack-wrong-id' && $method === 'tools/list' ? 999 : $id, 'result' => $result];
    if (($scenario === 'rack-sse' && $method !== 'initialize') || ($scenario === 'rack-open-stream' && $method === 'tools/call')) {
        header('Content-Type: text/event-stream');
        echo ": keepalive\r\n\r\ndata: ".json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/progress'])."\r\n\r\n";
        echo "event: message\r\ndata: ".str_replace("\n", "\r\ndata: ", json_encode($response, JSON_PRETTY_PRINT))."\r\n\r\n";
        if ($scenario === 'rack-open-stream') {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
            sleep(3);
        }
    } else {
        echo json_encode($response);
    }
    return;
}
if (str_ends_with($path, '/models')) {
    echo '{"data":[{"id":"test-model"}]}';
    return;
}
$hasResult = false;
foreach ($request['messages'] as $message) {
    if ($message['role'] === 'tool') {
        $hasResult = true;
    }
}
if ($hasResult && $scenario === 'agent-final-unavailable') {
    http_response_code(503);
    echo json_encode(['error' => $secret]);
    return;
}
if (!$hasResult || in_array($scenario, ['agent-repeat', 'agent-limit'], true)) {
    $name = $scenario === 'agent-disallowed' ? 'catalog__mutate' : 'catalog__lookup';
    $arguments = ['id' => $scenario === 'agent-invalid-arguments' ? 'not-an-integer' : ($scenario === 'agent-limit' ? count($request['messages']) : 91001)];
    $calls = [['id' => 'call_'.count($request['messages']), 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($arguments)]]];
    if ($scenario === 'agent-batch-invalid') {
        $calls[] = ['id' => 'disallowed', 'type' => 'function', 'function' => ['name' => 'catalog__mutate', 'arguments' => '{"id":91001}']];
    }
    $message = ['role' => 'assistant', 'content' => null, 'tool_calls' => $calls];
    $finish = 'tool_calls';
} else {
    $message = ['role' => 'assistant', 'content' => $scenario === 'agent-bad-final' ? 'not JSON' : json_encode([
        'summary' => 'Synthetic agent answer.', 'job_ids' => [91001], 'review_required' => true,
        'recommendations' => ['Review the synthetic result.'],
    ])];
    $finish = 'stop';
}
echo json_encode([
    'choices' => [['finish_reason' => $finish, 'message' => $message]],
    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20, 'total_tokens' => 30],
]);
