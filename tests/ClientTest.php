<?php

declare(strict_types=1);

namespace Test\MultiFlexi\Llm;

use MultiFlexi\Llm\Client;
use MultiFlexi\Llm\LlmException;
use PHPUnit\Framework\Attributes\DataProvider;

final class ClientTest extends ServerTestCase
{
    public function testExplicitModelResolvesAnAmbiguousServerList(): void
    {
        $client = new Client($this->baseUrl.'/multiple/v1');
        self::assertSame('other-model', $client->resolveModel('other-model'));
        self::assertCount(1, $this->requests());
        $this->expectException(LlmException::class);
        $this->expectExceptionCode(64);
        $client->resolveModel('');
    }

    public function testMissingRequestedModelFailsInsteadOfUsingAnotherModel(): void
    {
        $this->expectException(LlmException::class);
        $this->expectExceptionCode(64);
        (new Client($this->baseUrl.'/ok/v1'))->resolveModel('missing');
    }

    public function testRedirectsDoNotForwardAuthenticationToAnotherEndpoint(): void
    {
        try {
            (new Client($this->baseUrl.'/redirect/v1', 'synthetic-test-token'))->models();
            self::fail('Redirect must fail.');
        } catch (LlmException $error) {
            self::assertSame(64, $error->getCode());
        }
        self::assertCount(1, $this->requests());
        self::assertSame('/redirect/v1/models', $this->requests()[0]['path']);
    }

    public function testTimeoutIsATransientFailure(): void
    {
        $this->expectException(LlmException::class);
        $this->expectExceptionCode(75);
        (new Client($this->baseUrl.'/timeout/v1', '', 1))->models();
    }

    public static function invalidModelLists(): array
    {
        return [['empty-models', 75], ['bad-models', 65], ['bad-api-json', 65], ['oversized-response', 65]];
    }

    #[DataProvider('invalidModelLists')]
    public function testInvalidModelListsFailExplicitly(string $scenario, int $exit): void
    {
        $this->expectException(LlmException::class);
        $this->expectExceptionCode($exit);
        (new Client($this->baseUrl.'/'.$scenario.'/v1'))->models();
    }

    public function testHeaderInjectionIsRejectedBeforeMakingARequest(): void
    {
        $this->expectException(LlmException::class);
        $this->expectExceptionCode(64);
        new Client($this->baseUrl.'/ok/v1', "token\r\nX-Injected: true");
    }
}
