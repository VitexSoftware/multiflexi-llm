<?php

declare(strict_types=1);

namespace MultiFlexi\CredentialProtoType;

use MultiFlexi\ConfigField;
use MultiFlexi\CredentialCheckResult;
use MultiFlexi\CredentialState;
use MultiFlexi\Llm\Client;
use MultiFlexi\Llm\LlmException;

// Bootstrap core outside a parent-class autoload callback: core scans plugins.
if (!class_exists(\MultiFlexi\CredentialProtoType::class)) {
    require_once '/usr/share/php/MultiFlexi/autoload.php';
}

/**
 * SPDX-License-Identifier: MIT
 */
class OpenAICompatibleLLM extends \MultiFlexi\CredentialProtoType implements \MultiFlexi\credentialTypeInterface
{
    public static string $logo = 'OpenAICompatibleLLM.svg';

    public function __construct()
    {
        parent::__construct();
        $this->configFieldsProvided->addField(
            (new ConfigField('LLM_BASE_URL', 'url', _('LLM API URL'), _('OpenAI-compatible API base URL ending in /v1.')))
                ->setRequired(true)->setHint('http://localhost:8080/v1'),
        );
        $this->configFieldsProvided->addField(
            (new ConfigField('LLM_API_KEY', 'password', _('LLM API key'), _('Optional Bearer token. Leave empty for an unauthenticated local server.')))
                ->setRequired(false)->setValue(''),
        );
    }

    public function name(): string
    {
        return _('OpenAI-compatible LLM');
    }

    public function description(): string
    {
        return _('Endpoint and optional authentication for an OpenAI-compatible language model server.');
    }

    public function uuid(): string
    {
        return 'a09540ab-4377-41e1-a923-7ec036ebd668';
    }

    public function logo(): string
    {
        return self::$logo;
    }

    public function checkAvailability(): CredentialCheckResult
    {
        // Core discovers plugin files directly, before this package's loader is used.
        if (!class_exists(Client::class)) {
            require_once __DIR__.'/../Llm/autoload.php';
        }
        $url = (string) ($this->configFieldsProvided->getFieldByCode('LLM_BASE_URL')?->getValue() ?? '');
        $key = (string) ($this->configFieldsProvided->getFieldByCode('LLM_API_KEY')?->getValue() ?? '');
        try {
            $models = (new Client($url, $key, 5))->models();
            return new CredentialCheckResult(
                CredentialState::Available,
                sprintf(_('LLM endpoint available (%d models).'), count($models)),
                time(),
                300,
            );
        } catch (LlmException $error) {
            $state = $error->getCode() === 75
                ? ($error->httpStatus === 429 ? CredentialState::Degraded : CredentialState::Unavailable)
                : CredentialState::Misconfigured;
            return new CredentialCheckResult($state, $error->getMessage(), time(), $state === CredentialState::Misconfigured ? 300 : 60);
        }
    }
}
