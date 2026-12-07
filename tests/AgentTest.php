<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Llm;

use PHPUnit\Framework\Attributes\DataProvider;

final class AgentTest extends ServerTestCase
{
    private function environment(string $agent = 'agent', string $rack = 'rack'): array
    {
        return [
            'LLM_BASE_URL' => $this->baseUrl.'/'.$agent.'/v1',
            'LLM_API_KEY' => 'synthetic-configured-llm-key',
            'MCPRACK_BASE_URL' => $this->baseUrl.'/'.$rack,
            'MCPRACK_TOKEN' => 'synthetic-rack-secret',
            'MCPRACK_ALLOWED_TOOLS' => '["catalog__lookup"]',
            'LLM_PROMPT' => 'Look up synthetic record 91001 and summarize it.',
        ];
    }

    private function toolCalls(): array
    {
        return array_values(array_filter($this->requests(), static fn (array $r): bool => ($r['body']['method'] ?? '') === 'tools/call'));
    }

    public function testPromptOnlyJobUsesAllowedToolsAndPreservesFinalValidation(): void
    {
        $result = $this->command($this->environment() + ['INPUT_FILE' => ''], false, null, true);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('success', $this->report()->status);
        self::assertSame(1, $this->report()->metrics->tool_calls);
        self::assertSame(2, $this->report()->metrics->llm_requests);
        self::assertSame(60, $this->report()->metrics->total_tokens);
        self::assertSame('Synthetic agent answer.', json_decode(file_get_contents($this->directory.'/llm-output.json'))->summary);
        self::assertCount(1, $this->toolCalls());
        self::assertSame(['id' => 91001], $this->toolCalls()[0]['body']['params']['arguments']);
        $chats = array_values(array_filter($this->requests(), static fn (array $r): bool => str_ends_with($r['path'], '/chat/completions')));
        self::assertCount(2, $chats);
        foreach ($chats as $chat) {
            self::assertSame(['catalog__lookup'], array_column(array_column($chat['body']['tools'], 'function'), 'name'));
            self::assertSame('Bearer synthetic-configured-llm-key', $chat['authorization']);
        }
        self::assertSame('tool', end($chats[1]['body']['messages'])['role']);
        self::assertStringContainsString('synthetic-tool-secret', end($chats[1]['body']['messages'])['content']);
        self::assertStringNotContainsString('synthetic-tool-secret', file_get_contents($this->directory.'/llm-report.json').$result['stdout'].$result['stderr']);
        self::assertEmpty(array_filter($this->requests(), static fn (array $r): bool => str_ends_with($r['path'], '/api/v1/me/agent')));
    }

    public function testDiscoveryOptInUsesAdvertisedEngineWithoutForwardingRackToken(): void
    {
        $environment = array_replace($this->environment(), [
            'MCPRACK_USE_RECOMMENDED_LLM' => '1',
            'LLM_BASE_URL' => 'invalid ignored URL', 'LLM_MODEL' => 'ignored model',
        ]);
        $result = $this->command($environment, true, null, true);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('test-model', $this->report()->model);
        $discovery = 0;
        foreach ($this->requests() as $request) {
            if (str_starts_with($request['path'], '/agent/')) {
                self::assertSame('Bearer synthetic-engine-key', $request['authorization']);
            } else {
                self::assertSame('Bearer synthetic-rack-secret', $request['authorization']);
                if (str_ends_with($request['path'], '/api/v1/me/agent')) {
                    ++$discovery;
                }
            }
        }
        self::assertSame(1, $discovery);
    }

    public static function failures(): array
    {
        return [
            ['agent-disallowed', 'rack', 65, 0],
            ['agent-invalid-arguments', 'rack', 65, 0],
            ['agent-batch-invalid', 'rack', 65, 0],
            ['agent-repeat', 'rack', 65, 1],
            ['agent-limit', 'rack', 65, 1],
            ['agent', 'rack-tool-error', 65, 1],
            ['agent', 'rack-tool-unavailable', 65, 1],
            ['agent', 'rack-large-result', 65, 1],
            ['agent-final-unavailable', 'rack', 65, 1],
            ['agent-bad-final', 'rack', 65, 1],
            ['agent', 'rack-unauthorized', 77, 0],
        ];
    }

    #[DataProvider('failures')]
    public function testUnsafeOrIncompleteAgentRunsFailWithoutRetriedSideEffects(string $agent, string $rack, int $exit, int $calls): void
    {
        $result = $this->command($this->environment($agent, $rack) + ['MCPRACK_MAX_TOOL_CALLS' => $agent === 'agent-repeat' ? '8' : '1'], false, null, true);
        self::assertSame($exit, $result['exit'], $result['stderr']);
        self::assertSame('error', $this->report()->status);
        self::assertSame($exit, $this->report()->exit_code);
        self::assertCount($calls, $this->toolCalls());
        self::assertFileDoesNotExist($this->directory.'/llm-output.json');
        self::assertStringNotContainsString('synthetic-rack-secret', $result['stderr']);
        self::assertStringNotContainsString('synthetic-tool-secret', $result['stderr']);
        if ($agent === 'agent-repeat') {
            self::assertStringContainsString('repeated', $result['stderr']);
        }
    }

    public static function reportedToolErrors(): array
    {
        return [['rack-tool-error', 'synthetic-tool-secret'], ['rack-large-result', '64 KiB agent limit']];
    }

    #[DataProvider('reportedToolErrors')]
    public function testReportModeReturnsToolErrorsToTheLlmAndContinues(string $rack, string $expected): void
    {
        $result = $this->command($this->environment('agent', $rack) + ['MCPRACK_TOOL_ERRORS' => 'report'], false, null, true);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('success', $this->report()->status);
        self::assertSame(1, $this->report()->metrics->tool_calls);
        self::assertSame(1, $this->report()->metrics->tool_errors);
        self::assertCount(1, $this->toolCalls());
        $chats = array_values(array_filter($this->requests(), static fn (array $r): bool => str_ends_with($r['path'], '/chat/completions')));
        $toolMessage = end($chats[1]['body']['messages']);
        self::assertSame('tool', $toolMessage['role']);
        self::assertStringContainsString('isError', $toolMessage['content']);
        self::assertStringContainsString($expected, $toolMessage['content']);
        self::assertStringNotContainsString('synthetic-tool-secret', file_get_contents($this->directory.'/llm-report.json'));
    }

    public static function invalidConfiguration(): array
    {
        return [
            ['MCPRACK_ALLOWED_TOOLS', ''], ['MCPRACK_ALLOWED_TOOLS', '["*"]'],
            ['MCPRACK_ALLOWED_TOOLS', '["missing__tool"]'], ['MCPRACK_ALLOWED_TOOLS', '{"catalog__lookup":true}'],
            ['MCPRACK_ALLOWED_TOOLS', '["catalog__lookup","catalog__lookup"]'],
            ['MCPRACK_MAX_TOOL_CALLS', '0'], ['MCPRACK_MAX_TOOL_CALLS', '65'],
            ['MCPRACK_TOOL_ERRORS', 'ignore'],
            ['MCPRACK_USE_RECOMMENDED_LLM', 'perhaps'], ['MCPRACK_ALLOW_INSECURE', 'perhaps'],
        ];
    }

    #[DataProvider('invalidConfiguration')]
    public function testAgentConfigurationFailsClosed(string $name, string $value): void
    {
        $result = $this->command(array_replace($this->environment(), [$name => $value]), false, null, true);
        self::assertSame(64, $result['exit'], $result['stderr']);
        self::assertSame([], $this->toolCalls());
        self::assertFileDoesNotExist($this->directory.'/llm-output.json');
    }

    public function testRecommendedBudgetIsNotSilentlyClamped(): void
    {
        $result = $this->command($this->environment() + ['MCPRACK_USE_RECOMMENDED_LLM' => '1', 'LLM_MAX_TOKENS' => '2049'], false, null, true);
        self::assertSame(64, $result['exit'], $result['stderr']);
        self::assertStringContainsString('budget', $result['stderr']);
        self::assertCount(1, $this->requests());
        self::assertSame([], $this->toolCalls());
    }

    public function testNonAgentModeStillRejectsToolCallsAndNeverContactsRack(): void
    {
        $result = $this->command($this->environment());
        self::assertSame(65, $result['exit']);
        self::assertSame([], $this->toolCalls());
        self::assertCount(2, $this->requests());
        foreach ($this->requests() as $request) {
            self::assertStringStartsWith('/agent/v1/', $request['path']);
            self::assertArrayNotHasKey('tools', $request['body'] ?? []);
        }
    }
}
