<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Llm;

use MultiFlexi\Llm\LlmException;
use MultiFlexi\Llm\McpRack;
use PHPUnit\Framework\Attributes\DataProvider;

final class McpRackTest extends ServerTestCase
{
    public static function transports(): array
    {
        return [['rack'], ['rack-sse'], ['rack-stateless']];
    }

    #[DataProvider('transports')]
    public function testInitializationPaginationAndToolCall(string $scenario): void
    {
        $rack = new McpRack($this->baseUrl.'/'.$scenario, 'synthetic-rack-secret');
        self::assertSame(['catalog__lookup', 'catalog__mutate'], array_keys($rack->tools()));
        self::assertFalse($rack->call('catalog__lookup', (object) ['id' => 91001])->isError);
        $requests = $this->requests();
        self::assertSame(['initialize', 'notifications/initialized', 'tools/list', 'tools/list', 'tools/call'], array_column(array_column($requests, 'body'), 'method'));
        self::assertSame([1, 2, 3, 4], array_values(array_filter(array_column(array_column($requests, 'body'), 'id'))));
        self::assertSame('second-page', $requests[3]['body']['params']['cursor']);
        foreach ($requests as $index => $request) {
            self::assertSame('Bearer synthetic-rack-secret', $request['authorization']);
            self::assertSame($index === 0 || $scenario === 'rack-stateless' ? '' : 'synthetic-session', $request['session']);
            self::assertSame($index === 0 ? '' : '2025-06-18', $request['protocol']);
        }
    }

    public function testSseResultCompletesWithoutWaitingForStreamClosure(): void
    {
        $rack = new McpRack($this->baseUrl.'/rack-open-stream', '', '', 1);
        $rack->tools();
        $start = microtime(true);
        self::assertFalse($rack->call('catalog__lookup', (object) ['id' => 91001])->isError);
        self::assertLessThan(1.0, microtime(true) - $start);
    }

    public function testSignedAggregateUriDoesNotNeedABearerButDiscoveryDoes(): void
    {
        $rack = new McpRack($this->baseUrl.'/rack', '', $this->baseUrl.'/rack/proxy/mcp/aggregate/signed-secret');
        self::assertCount(2, $rack->tools());
        foreach ($this->requests() as $request) {
            self::assertSame('', $request['authorization']);
            self::assertStringEndsWith('/signed-secret', $request['path']);
        }
        $this->expectException(LlmException::class);
        $this->expectExceptionCode(64);
        $rack->recommendedEngine();
    }

    public static function failures(): array
    {
        return [
            ['rack-unauthorized', 77], ['rack-redirect', 64], ['rack-rpc-error', 65],
            ['rack-bad-protocol', 65], ['rack-bad-session', 65], ['rack-wrong-id', 65], ['rack-repeated-cursor', 65],
        ];
    }

    #[DataProvider('failures')]
    public function testProtocolErrorsAreExplicitAndDoNotLeakServerMessages(string $scenario, int $code): void
    {
        try {
            (new McpRack($this->baseUrl.'/'.$scenario, 'synthetic-rack-secret'))->tools();
            self::fail('Expected MCP failure.');
        } catch (LlmException $error) {
            self::assertSame($code, $error->getCode());
            self::assertStringNotContainsString('synthetic-rack-secret', $error->getMessage());
            self::assertStringNotContainsString('synthetic-tool-secret', $error->getMessage());
        }
        self::assertEmpty(array_filter($this->requests(), static fn (array $r): bool => ($r['body']['method'] ?? '') === 'tools/call'));
    }

    public function testPresetSelectsItsOwnAggregate(): void
    {
        $rack = new McpRack($this->baseUrl.'/rack', 'synthetic-rack-secret', '', 180, false, '7');
        self::assertCount(2, $rack->tools());
        foreach ($this->requests() as $request) {
            self::assertStringEndsWith('/proxy/mcp/aggregate/p/7', $request['path']);
        }
        $signed = new McpRack($this->baseUrl.'/rack', '', $this->baseUrl.'/rack/proxy/mcp/aggregate/signed-secret', 180, false, '7');
        self::assertCount(2, $signed->tools());
        self::assertStringEndsWith('/proxy/mcp/aggregate/signed-secret/p/7', $this->requests()[array_key_last($this->requests())]['path']);
    }

    public static function invalidAggregates(): array
    {
        return [
            ['/rack/proxy/mcp/aggregate/', ''], ['/rack/proxy/mcp/aggregate/a/b', ''], ['/rack/proxy/mcp/aggregate/p/0', ''],
            ['/rack/proxy/mcp/aggregate/p/x', ''], ['/rack/proxy/mcp/aggregate/p/3', '4'], ['/rack/proxy/mcp/aggregate', 'abc'],
            ['/rack/proxy/mcp/aggregate', '0'], ['/rack/proxy/mcp/aggregateX', ''],
        ];
    }

    #[DataProvider('invalidAggregates')]
    public function testOnlyTheAggregateWithTokenAndPresetIsAccepted(string $path, string $preset): void
    {
        $this->expectException(LlmException::class);
        $this->expectExceptionCode(64);
        new McpRack($this->baseUrl.'/rack', 'synthetic-rack-secret', $this->baseUrl.$path, 180, false, $preset);
    }

    public function testPresetInTheUrlIsAccepted(): void
    {
        self::assertInstanceOf(McpRack::class, new McpRack($this->baseUrl.'/rack', 'x', $this->baseUrl.'/rack/proxy/mcp/aggregate/p/12'));
        self::assertInstanceOf(McpRack::class, new McpRack($this->baseUrl.'/rack', 'x', $this->baseUrl.'/rack/proxy/mcp/aggregate/tok/p/12'));
    }

    public function testBearerCannotBeForwardedToADifferentAggregateOrigin(): void
    {
        $this->expectException(LlmException::class);
        $this->expectExceptionCode(64);
        new McpRack($this->baseUrl.'/rack', 'synthetic-rack-secret', 'http://127.0.0.1:1/proxy/mcp/aggregate');
    }

    public function testRemoteHttpRequiresExplicitInsecureOptIn(): void
    {
        try {
            new McpRack('http://192.0.2.1', 'synthetic-rack-secret');
            self::fail('Expected insecure transport rejection.');
        } catch (LlmException $error) {
            self::assertSame(64, $error->getCode());
        }
        self::assertInstanceOf(McpRack::class, new McpRack('http://192.0.2.1', 'synthetic-rack-secret', '', 180, true));
        self::assertSame([], $this->requests());
    }

    public function testInventoryLimitIs256Tools(): void
    {
        self::assertCount(256, (new McpRack($this->baseUrl.'/rack-inventory-256', 'synthetic-rack-secret'))->tools());
        try {
            (new McpRack($this->baseUrl.'/rack-inventory-257', 'synthetic-rack-secret'))->tools();
            self::fail('A 257-tool inventory must be rejected.');
        } catch (LlmException $error) {
            self::assertSame(65, $error->getCode());
            self::assertStringContainsString('256', $error->getMessage());
        }
    }

    public function testToolErrorIsReturnedOnlyWhenRequested(): void
    {
        $rack = new McpRack($this->baseUrl.'/rack-tool-error', 'synthetic-rack-secret');
        self::assertTrue($rack->call('catalog__lookup', (object) ['id' => 91001], true)->isError);
        $this->expectException(LlmException::class);
        $rack->call('catalog__lookup', (object) ['id' => 91001]);
    }

    public function testGatewayEngineUsesTheMcpRackTokenOnItsOwnOriginOnly(): void
    {
        $engine = (new McpRack($this->baseUrl.'/rack-gateway', 'synthetic-rack-token'))->recommendedEngine();
        self::assertSame('synthetic-rack-token', $engine->api_key);
        $this->expectException(LlmException::class);
        $this->expectExceptionCode(64);
        (new McpRack($this->baseUrl.'/rack-gateway-foreign', 'synthetic-rack-token'))->recommendedEngine();
    }
}
