<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Llm;

use PHPUnit\Framework\TestCase;

abstract class ServerTestCase extends TestCase
{
    protected string $directory;
    protected string $baseUrl;
    private $server;
    private array $pipes = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/multiflexi-llm-test-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, $error);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->baseUrl = 'http://'.$address;
        $this->server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__.'/fixtures/server.php'],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $this->directory.'/server.log', 'a'],
                2 => ['file', $this->directory.'/server.log', 'a'],
            ],
            $this->pipes,
            null,
            ['MOCK_CAPTURE' => $this->directory.'/requests.jsonl'],
        );
        self::assertIsResource($this->server);
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $probe = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
            if ($probe !== false) {
                fclose($probe);
                return;
            }
            usleep(20000);
        }
        self::fail('Mock server did not start: '.file_get_contents($this->directory.'/server.log'));
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->server);
        }
        foreach (glob($this->directory.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /** @return array{exit: int, stdout: string, stderr: string} */
    protected function command(array $overrides = [], bool $operations = false, ?string $inputContents = null, bool $mcpRack = false): array
    {
        $input = $this->directory.'/input.json';
        file_put_contents($input, $inputContents ?? '{"jobs":[{"id":91001,"error":"synthetic confidential input"}]}');
        $environment = array_replace([
            'LLM_BASE_URL' => $this->baseUrl.'/ok/v1',
            'LLM_API_KEY' => 'synthetic-test-token',
            'LLM_MODEL' => '',
            'LLM_SYSTEM_PROMPT' => 'Summarize the supplied synthetic data.',
            'INPUT_FILE' => $input,
            'LLM_RESPONSE_FORMAT' => 'json',
            'OUTPUT_SCHEMA_FILE' => __DIR__.'/../examples/operations.schema.json',
            'OUTPUT_FILE' => $this->directory.'/llm-output.json',
            'RESULT_FILE' => $this->directory.'/llm-report.json',
        ], $overrides);
        $command = [PHP_BINARY, __DIR__.'/../bin/multiflexi-llm'];
        if ($operations) {
            $command[] = '--operations-summary';
        }
        if ($mcpRack) {
            $command[] = '--mcprack';
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    protected function report(): \stdClass
    {
        return json_decode(file_get_contents($this->directory.'/llm-report.json'), false, 512, JSON_THROW_ON_ERROR);
    }

    protected function requests(): array
    {
        $file = $this->directory.'/requests.jsonl';
        if (!is_file($file)) {
            return [];
        }
        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
        );
    }
}
