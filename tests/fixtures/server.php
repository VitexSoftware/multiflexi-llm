<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$scenario = explode('/', trim($path, '/'))[0];
$payload = file_get_contents('php://input');
file_put_contents(getenv('MOCK_CAPTURE'), json_encode([
    'path' => $path,
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'session' => $_SERVER['HTTP_MCP_SESSION_ID'] ?? '',
    'protocol' => $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '',
    'body' => $payload === '' ? null : json_decode($payload, true),
    'client' => $_SERVER['HTTP_X_MCPRACK_CLIENT'] ?? '',
])."\n", FILE_APPEND);
header('Content-Type: application/json');
if (str_starts_with($scenario, 'rack') || str_starts_with($scenario, 'agent')) {
    require __DIR__.'/mcprack.php';
    return;
}

$status = match ($scenario) {
    'unauthorized' => 401,
    'forbidden' => 403,
    'busy' => 429,
    'unavailable' => 503,
    'redirect' => 302,
    default => 200,
};
http_response_code($status);
if ($scenario === 'redirect') {
    header('Location: /ok/v1/models');
}
if ($status !== 200) {
    echo '{"error":"synthetic-test-token synthetic confidential input"}';
    return;
}
if ($scenario === 'timeout') {
    sleep(2);
}
if ($scenario === 'bad-api-json') {
    echo '{';
    return;
}
if ($scenario === 'oversized-response') {
    echo str_repeat('x', 8 * 1024 * 1024 + 1);
    return;
}
if (str_ends_with($path, '/models')) {
    echo json_encode(['data' => match ($scenario) {
        'multiple' => [['id' => 'test-model'], ['id' => 'other-model']],
        'empty-models' => [],
        'bad-models' => [['id' => 42]],
        'priced' => [['id' => 'test-model', 'pricing' => ['input' => 1.0, 'output' => 10.0, 'cacheRead' => 0.1, 'cacheWrite' => 0]]],
        default => [['id' => 'test-model']],
    }]);
    return;
}
$content = json_encode([
    'summary' => 'Job 91001 selhal. Příčina vyžaduje ověření.',
    'job_ids' => [$scenario === 'invented-id' ? 99999 : 91001],
    'recommendations' => ['Prověřte dostupnost zdrojové služby.'],
    'review_required' => $scenario !== 'unsafe-review',
], JSON_UNESCAPED_UNICODE);
if ($scenario === 'bad-output-json') {
    $content = '```json {"summary":"not JSON"} ```';
}
if ($scenario === 'bad-schema') {
    $content = '{"summary":17}';
}
if ($scenario === 'text') {
    $content = 'Synthetic text answer.';
}
if ($scenario === 'empty-output') {
    $content = '';
}
$message = ['role' => 'assistant', 'content' => $content];
if ($scenario === 'tool-call') {
    $message['tool_calls'] = [['id' => 'synthetic-tool', 'type' => 'function']];
}
if ($scenario === 'bad-choices') {
    echo '{"choices":{"message":{"content":"invalid container"}}}';
    return;
}
echo json_encode([
    'choices' => [[
        'finish_reason' => $scenario === 'truncated' ? 'length' : 'stop',
        'message' => $message,
    ]],
    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 20, 'total_tokens' => 30]
        + ($scenario === 'priced' ? ['prompt_tokens_details' => ['cached_tokens' => 4]] : []),
]);
