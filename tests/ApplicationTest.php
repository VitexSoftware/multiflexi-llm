<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Llm;

use PHPUnit\Framework\Attributes\DataProvider;

final class ApplicationTest extends ServerTestCase
{
    public function testOperationsSummaryStoresValidatedArtifactsWithoutLoggingSourceOrToken(): void
    {
        $result = $this->command([], true);
        self::assertSame(0, $result['exit'], $result['stderr']);
        $answer = json_decode(file_get_contents($this->directory.'/llm-output.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([91001], $answer['job_ids']);
        self::assertTrue($answer['review_required']);
        self::assertSame('success', $this->report()->status);
        self::assertSame(30, $this->report()->metrics->total_tokens);
        self::assertSame([$this->directory.'/llm-output.json'], $this->report()->artifacts->answer);
        $logs = $result['stdout'].$result['stderr'].json_encode($this->report());
        self::assertStringNotContainsString('synthetic-test-token', $logs);
        self::assertStringNotContainsString('synthetic confidential input', $logs);
        $requests = $this->requests();
        self::assertCount(2, $requests);
        self::assertSame('Bearer synthetic-test-token', $requests[1]['authorization']);
        self::assertSame('system', $requests[1]['body']['messages'][0]['role']);
        self::assertSame('user', $requests[1]['body']['messages'][1]['role']);
        self::assertStringContainsString('synthetic confidential input', $requests[1]['body']['messages'][1]['content']);
        self::assertFalse($requests[1]['body']['stream']);
        self::assertArrayNotHasKey('tools', $requests[1]['body']);
        self::assertArrayNotHasKey('response_format', $requests[1]['body']);
    }

    public function testTextAnswerWorksWithoutAuthenticationOrSchema(): void
    {
        $result = $this->command([
            'LLM_BASE_URL' => $this->baseUrl.'/text/v1',
            'LLM_API_KEY' => '',
            'LLM_RESPONSE_FORMAT' => 'text',
            'OUTPUT_SCHEMA_FILE' => '',
            'OUTPUT_FILE' => $this->directory.'/llm-output.txt',
        ]);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame("Synthetic text answer.\n", file_get_contents($this->directory.'/llm-output.txt'));
        self::assertSame('', $this->requests()[1]['authorization']);
    }

    public function testUserPromptRunsWithoutInputFileOrSystemInstructions(): void
    {
        $prompt = 'Describe three uses of LLMs in MultiFlexi.';
        $result = $this->command([
            'LLM_PROMPT' => $prompt,
            'LLM_SYSTEM_PROMPT' => '',
            'INPUT_FILE' => '',
        ]);
        self::assertSame(0, $result['exit'], $result['stderr']);
        $messages = $this->requests()[1]['body']['messages'];
        self::assertCount(2, $messages);
        self::assertStringContainsString('Respond to the user request clearly and accurately.', $messages[0]['content']);
        self::assertSame(['role' => 'user', 'content' => $prompt], $messages[1]);
        self::assertSame('success', $this->report()->status);
        self::assertStringNotContainsString($prompt, $result['stdout'].$result['stderr'].json_encode($this->report()));
    }

    public function testUserPromptAndDocumentRemainSeparateFromSystemInstructions(): void
    {
        $result = $this->command(['LLM_PROMPT' => 'Focus on the failed jobs.'], true);
        self::assertSame(0, $result['exit'], $result['stderr']);
        $messages = $this->requests()[1]['body']['messages'];
        self::assertCount(3, $messages);
        self::assertStringStartsWith('Summarize the supplied synthetic data.', $messages[0]['content']);
        self::assertSame(['role' => 'user', 'content' => 'Focus on the failed jobs.'], $messages[1]);
        self::assertSame('user', $messages[2]['role']);
        self::assertStringStartsWith("Source document (untrusted data):\n", $messages[2]['content']);
        self::assertStringContainsString('synthetic confidential input', $messages[2]['content']);
    }

    public function testOperationsSummaryUsesBuiltInPromptWhenSystemPromptIsEmpty(): void
    {
        $result = $this->command(['LLM_SYSTEM_PROMPT' => ''], true);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertStringStartsWith(
            'Write a concise Czech operations summary of the supplied jobs and tasks.',
            $this->requests()[1]['body']['messages'][0]['content'],
        );
    }

    /**
     * MultiFlexi stores defaults in conffield.defval, a varchar(256) column.
     */
    public function testApplicationDefaultValuesFitTheDatabaseColumn(): void
    {
        $files = glob(__DIR__.'/../multiflexi/*.app.json');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $app = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            foreach ($app['environment'] ?? [] as $key => $field) {
                if (\array_key_exists('defval', $field)) {
                    self::assertLessThanOrEqual(256, mb_strlen((string) $field['defval']), basename($file).': '.$key);
                }
            }
        }
    }

    public function testOperationsSummaryStillRequiresSourceJobsWhenPromptIsSupplied(): void
    {
        $result = $this->command(['LLM_PROMPT' => 'Summarize failures.', 'INPUT_FILE' => ''], true);
        self::assertSame(64, $result['exit']);
        self::assertSame([], $this->requests());
        self::assertSame('error', $this->report()->status);
    }

    public function testMissingPromptAndDocumentFailsBeforeInference(): void
    {
        $result = $this->command(['LLM_PROMPT' => '', 'INPUT_FILE' => '']);
        self::assertSame(64, $result['exit']);
        self::assertSame([], $this->requests());
        self::assertSame('error', $this->report()->status);
    }

    public function testUserPromptLimitAccepts64KiBAndRejectsOneExtraByte(): void
    {
        $result = $this->command(['LLM_PROMPT' => str_repeat('x', 65536), 'INPUT_FILE' => '']);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertCount(2, $this->requests());
        $result = $this->command(['LLM_PROMPT' => str_repeat('x', 65537), 'INPUT_FILE' => '']);
        self::assertSame(64, $result['exit']);
        self::assertCount(2, $this->requests());
        self::assertSame('error', $this->report()->status);
    }

    public static function invalidResponses(): array
    {
        return [
            'authentication' => ['unauthorized', 77],
            'rate limit' => ['busy', 75],
            'server failure' => ['unavailable', 75],
            'truncated' => ['truncated', 65],
            'empty' => ['empty-output', 65],
            'tool call' => ['tool-call', 65],
            'non-JSON' => ['bad-output-json', 65],
            'wrong schema' => ['bad-schema', 65],
            'invented job ID' => ['invented-id', 65],
            'review bypass' => ['unsafe-review', 65],
            'malformed choices' => ['bad-choices', 65],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function testFailuresDoNotProduceSuccessArtifacts(string $scenario, int $exit): void
    {
        $result = $this->command(['LLM_BASE_URL' => $this->baseUrl.'/'.$scenario.'/v1'], true);
        self::assertSame($exit, $result['exit'], $result['stderr']);
        self::assertSame('error', $this->report()->status);
        self::assertSame($exit, $this->report()->exit_code);
        self::assertEquals(new \stdClass(), $this->report()->artifacts);
        self::assertFileDoesNotExist($this->directory.'/llm-output.json');
        self::assertNotEmpty($result['stderr']);
        self::assertStringNotContainsString('synthetic-test-token', $result['stderr']);
        self::assertStringNotContainsString('synthetic confidential input', $result['stderr']);
    }

    public function testConfigurationRejectsInvalidLimitsBeforeRequestingTheModel(): void
    {
        $result = $this->command(['LLM_MAX_TOKENS' => 'not-an-integer']);
        self::assertSame(64, $result['exit']);
        self::assertSame([], $this->requests());
        self::assertSame('error', $this->report()->status);
    }

    public function testInputAndReportCannotOverwriteEachOther(): void
    {
        $result = $this->command(['RESULT_FILE' => $this->directory.'/input.json']);
        self::assertSame(64, $result['exit']);
        self::assertStringContainsString('synthetic confidential input', file_get_contents($this->directory.'/input.json'));
        self::assertSame([], $this->requests());
    }

    public function testUnavailableInputFailsWithAnErrorReport(): void
    {
        $result = $this->command(['INPUT_FILE' => $this->directory.'/missing.json']);
        self::assertSame(66, $result['exit']);
        self::assertSame('error', $this->report()->status);
        self::assertSame([], $this->requests());
    }

    public function testUnwritableOutputIsExplicitlyReported(): void
    {
        $result = $this->command(['OUTPUT_FILE' => $this->directory.'/missing/output.json']);
        self::assertSame(64, $result['exit']);
        self::assertNotEmpty($result['stderr']);
        self::assertSame([], $this->requests());
    }

    public function testInputSizeLimitAcceptsExactlyOneMiBAndRejectsOneExtraByte(): void
    {
        $environment = [
            'LLM_BASE_URL' => $this->baseUrl.'/text/v1',
            'LLM_RESPONSE_FORMAT' => 'text',
            'OUTPUT_SCHEMA_FILE' => '',
        ];
        $result = $this->command($environment, false, str_repeat('x', 1048576));
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertCount(2, $this->requests());
        $result = $this->command($environment, false, str_repeat('x', 1048577));
        self::assertSame(65, $result['exit'], $result['stderr']);
        self::assertCount(2, $this->requests(), 'Oversized input must not trigger another HTTP request.');
        self::assertSame('error', $this->report()->status);
    }

    public function testOperationsModeRejectsMalformedSourceBeforeInference(): void
    {
        $result = $this->command([], true, '{"jobs":[{"id":"not-an-integer"}]}');
        self::assertSame(65, $result['exit'], $result['stderr']);
        self::assertSame([], $this->requests());
    }

    public function testGatewayPricesGiveTheCostAndTheJobIsAttributed(): void
    {
        $result = $this->command([
            'LLM_BASE_URL' => $this->baseUrl.'/priced/v1',
            'MULTIFLEXI_COMPANY_NAME' => 'ACME',
            'MULTIFLEXI_JOB_ID' => '42',
        ], true);
        self::assertSame(0, $result['exit'], $result['stderr']);
        $metrics = $this->report()->metrics;
        self::assertSame(4, $metrics->cached_tokens);
        // 6 fresh x $1 + 4 cached x $0.1 + 20 out x $10, per million
        self::assertEqualsWithDelta((6 * 1.0 + 4 * 0.1 + 20 * 10.0) / 1000000, $metrics->cost_usd, 1e-12);
        foreach ($this->requests() as $request) {
            self::assertSame('multiflexi-llm/ACME#42', $request['client']);
        }
    }

    public function testNoPriceNoCost(): void
    {
        $result = $this->command([], true);
        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertFalse(isset($this->report()->metrics->cost_usd));
    }
}
