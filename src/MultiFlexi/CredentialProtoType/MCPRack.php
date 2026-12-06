<?php

declare(strict_types=1);

namespace MultiFlexi\CredentialProtoType;

use MultiFlexi\ConfigField;
use MultiFlexi\CredentialCheckResult;
use MultiFlexi\CredentialState;
use MultiFlexi\Llm\LlmException;
use MultiFlexi\Llm\McpRack as RackClient;

// Bootstrap core outside a parent-class autoload callback: core scans plugins.
if (!class_exists(\MultiFlexi\CredentialProtoType::class)) {
    require_once '/usr/share/php/MultiFlexi/autoload.php';
}

/**
 * SPDX-License-Identifier: MIT
 */
class MCPRack extends \MultiFlexi\CredentialProtoType implements \MultiFlexi\credentialTypeInterface
{
    public static string $logo = 'OpenAICompatibleLLM.svg';

    public function __construct()
    {
        parent::__construct();
        $this->configFieldsProvided->addField(
            (new ConfigField('MCPRACK_BASE_URL', 'url', _('MCPRack URL'), _('Rack base URL, without /proxy/mcp/aggregate.')))
                ->setRequired(true),
        );
        $this->configFieldsProvided->addField(
            (new ConfigField('MCPRACK_TOKEN', 'password', _('MCPRack token'), _('API token or existing OAuth access token. Never reuse it as the LLM API key.')))
                ->setRequired(false)->setValue(''),
        );
        $this->configFieldsProvided->addField(
            (new ConfigField('MCPRACK_MCP_URL', 'password', _('Aggregate relay URL'), _('Optional full aggregate URI, including its secret signed path token.')))
                ->setRequired(false)->setValue(''),
        );
        $this->configFieldsProvided->addField(
            (new ConfigField('MCPRACK_ALLOW_INSECURE', 'bool', _('Allow private HTTP'), _('Permit non-loopback HTTP only on a trusted private deployment.')))
                ->setRequired(false)->setValue('0'),
        );
    }

    public function name(): string
    {
        return _('MCPRack');
    }

    public function description(): string
    {
        return _('Aggregated MCP tools and optional recommended LLM discovery through MCPRack.');
    }

    public function uuid(): string
    {
        return '87a9fe39-9fb2-4f78-b7ef-09685cc9fbd3';
    }

    public function logo(): string
    {
        return self::$logo;
    }

    public function checkAvailability(): CredentialCheckResult
    {
        if (!class_exists(RackClient::class)) {
            require_once __DIR__.'/../Llm/autoload.php';
        }
        $value = fn (string $key): string => (string) ($this->configFieldsProvided->getFieldByCode($key)?->getValue() ?? '');
        try {
            $insecure = filter_var($value('MCPRACK_ALLOW_INSECURE'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($insecure === null) {
                throw new LlmException(_('MCPRACK_ALLOW_INSECURE must be a boolean.'), 64);
            }
            $tools = (new RackClient($value('MCPRACK_BASE_URL'), $value('MCPRACK_TOKEN'), $value('MCPRACK_MCP_URL'), 40, $insecure))->tools();
            if ($tools === []) {
                throw new LlmException(_('MCPRack has no aggregate tools available. Check selections and permissions.'), 64);
            }
            return new CredentialCheckResult(CredentialState::Available, sprintf(_('MCPRack available (%d tools).'), count($tools)), time(), 300);
        } catch (LlmException $error) {
            $state = $error->getCode() === 75
                ? ($error->httpStatus === 429 ? CredentialState::Degraded : CredentialState::Unavailable)
                : CredentialState::Misconfigured;
            return new CredentialCheckResult($state, $error->getMessage(), time(), $state === CredentialState::Misconfigured ? 300 : 60);
        }
    }
}
