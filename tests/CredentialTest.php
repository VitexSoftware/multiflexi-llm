<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Llm;

use MultiFlexi\ConfigField;
use MultiFlexi\ConfigFields;
use MultiFlexi\CredentialProtoType\OpenAICompatibleLLM;
use MultiFlexi\CredentialState;
use PHPUnit\Framework\Attributes\DataProvider;

final class CredentialTest extends ServerTestCase
{
    public function testPrototypeCanBootstrapCoreInAFreshProcess(): void
    {
        $code = 'require '.var_export(__DIR__.'/../src/autoload.php', true).';'
            .'exit(class_exists("MultiFlexi\\\\CredentialProtoType\\\\OpenAICompatibleLLM")'
            .' && class_exists("MultiFlexi\\\\CredentialProtoType\\\\MCPRack") ? 0 : 1);';
        $process = proc_open(
            [PHP_BINARY, '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stdout.$stderr);
    }

    public static function scenarios(): array
    {
        return [
            ['ok', CredentialState::Available],
            ['busy', CredentialState::Degraded],
            ['unavailable', CredentialState::Unavailable],
            ['unauthorized', CredentialState::Misconfigured],
            ['bad-models', CredentialState::Misconfigured],
        ];
    }

    #[DataProvider('scenarios')]
    public function testHealthChecksUseLoadedCredentialValuesWithoutGeneratingTokens(string $scenario, CredentialState $state): void
    {
        // Avoid constructing the database-backed domain engine in an HTTP contract test.
        $reflection = new \ReflectionClass(OpenAICompatibleLLM::class);
        $prototype = $reflection->newInstanceWithoutConstructor();
        $fields = new ConfigFields('synthetic credential');
        $fields->addField(new ConfigField('LLM_BASE_URL', 'url', '', '', '', $this->baseUrl.'/'.$scenario.'/v1'));
        $fields->addField(new ConfigField('LLM_API_KEY', 'password', '', '', '', 'synthetic-test-token'));
        $reflection->getProperty('configFieldsProvided')->setValue($prototype, $fields);
        $result = $prototype->checkAvailability();
        self::assertSame($state, $result->state);
        self::assertCount(1, $this->requests());
        self::assertStringEndsWith('/models', $this->requests()[0]['path']);
        self::assertSame('Bearer synthetic-test-token', $this->requests()[0]['authorization']);
        self::assertNull($this->requests()[0]['body']);
        self::assertStringNotContainsString('synthetic-test-token', $result->message);
    }

    public function testRackPrototypeUsesLoadedFieldsAndNeverExecutesTools(): void
    {
        $reflection = new \ReflectionClass(\MultiFlexi\CredentialProtoType\MCPRack::class);
        $prototype = $reflection->newInstanceWithoutConstructor();
        $fields = new ConfigFields('synthetic rack');
        $fields->addField(new ConfigField('MCPRACK_BASE_URL', 'url', '', '', '', $this->baseUrl.'/rack'));
        $fields->addField(new ConfigField('MCPRACK_TOKEN', 'password', '', '', '', 'synthetic-rack-secret'));
        $reflection->getProperty('configFieldsProvided')->setValue($prototype, $fields);
        $result = $prototype->checkAvailability();
        self::assertSame(CredentialState::Available, $result->state);
        self::assertCount(4, $this->requests());
        foreach ($this->requests() as $request) {
            self::assertNotSame('tools/call', $request['body']['method']);
            self::assertSame('Bearer synthetic-rack-secret', $request['authorization']);
        }
        self::assertStringNotContainsString('synthetic-rack-secret', $result->message);
    }
}
