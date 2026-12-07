<?php

declare(strict_types=1);

namespace MultiFlexi\Llm;

use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Validator;

/**
 * SPDX-License-Identifier: MIT
 */
final class Agent
{
    private array $allowed;
    private bool $toolAttempted = false;

    public function __construct(private McpRack $rack, string $allowlist, private int $maxCalls = 8, private string $toolErrors = 'fail')
    {
        if (!in_array($toolErrors, ['fail', 'report'], true)) {
            throw new LlmException(_('MCPRACK_TOOL_ERRORS must be fail or report.'), 64);
        }
        try {
            $allowed = json_decode($allowlist, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new LlmException(_('MCPRACK_ALLOWED_TOOLS must be a nonempty JSON array of exact tool names.'), 64);
        }
        if (!is_array($allowed) || $allowed === [] || count($allowed) > 256) {
            throw new LlmException(_('MCPRACK_ALLOWED_TOOLS must list 1 to 256 exact tool names.'), 64);
        }
        foreach ($allowed as $name) {
            if (!is_string($name) || preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $name) !== 1) {
                throw new LlmException(_('MCPRACK_ALLOWED_TOOLS contains an invalid name. Wildcards are not supported.'), 64);
            }
        }
        if (count(array_unique($allowed)) !== count($allowed) || $maxCalls < 1 || $maxCalls > 64) {
            throw new LlmException(_('MCPRack requires unique allowed tool names and a call limit between 1 and 64.'), 64);
        }
        $this->allowed = $allowed;
    }

    /** @return array{content: string, metrics: array<string, int|float>} */
    public function complete(Client $client, string $model, string $prompt, string $input, float $temperature, int $maxTokens, bool $json, string $userPrompt): array
    {
        $this->toolAttempted = false;
        try {
            return $this->run($client, $model, $prompt, $input, $temperature, $maxTokens, $json, $userPrompt);
        } catch (LlmException $error) {
            if ($this->toolAttempted && $error->getCode() === 75) {
                throw new LlmException(_('Agent request failed after a tool submission. Automatic retry is unsafe; review tool side effects before rerunning.').' '.$error->getMessage(), 65);
            }
            throw $error;
        }
    }

    private function run(Client $client, string $model, string $prompt, string $input, float $temperature, int $maxTokens, bool $json, string $userPrompt): array
    {
        $inventory = $this->rack->tools();
        $validator = new Validator();
        $tools = [];
        $schemas = [];
        foreach ($this->allowed as $name) {
            if (!isset($inventory[$name])) {
                throw new LlmException(_('An allowed MCPRack tool is unavailable. Check the RunTemplate allowlist and rack selection.'), 64);
            }
            $tool = $inventory[$name];
            try {
                $schemas[$name] = $validator->loader()->loadObjectSchema($tool->inputSchema);
            } catch (SchemaException $error) {
                throw new LlmException(_('An MCPRack tool has an invalid input schema.'), 65);
            }
            $tools[] = ['type' => 'function', 'function' => [
                'name' => $name, 'description' => $tool->description ?? '',
                'parameters' => $tool->inputSchema,
            ]];
        }
        $messages = Client::messages($prompt, $input, $json, $userPrompt, true);
        $metrics = [];
        $calls = 0;
        $toolErrors = 0;
        $seenIds = [];
        $seenCalls = [];
        for ($turn = 0; $turn <= $this->maxCalls; ++$turn) {
            if (strlen(Files::json(['messages' => $messages, 'tools' => $tools])) > 1024 * 1024) {
                throw new LlmException(_('The MCPRack agent conversation exceeds the 1 MiB limit.'), 65);
            }
            $response = $client->chat($model, $messages, $temperature, $maxTokens, $tools);
            foreach (Client::metrics($response) as $key => $value) {
                $metrics[$key] = ($metrics[$key] ?? 0) + $value;
            }
            $choice = isset($response->choices) && is_array($response->choices) && count($response->choices) === 1
                ? $response->choices[0] : null;
            if (!is_object($choice) || ($choice->finish_reason ?? null) !== 'tool_calls') {
                $answer = Client::answer($response);
                $answer['metrics'] = $metrics + ['tool_calls' => $calls, 'tool_errors' => $toolErrors, 'llm_requests' => $turn + 1];
                return $answer;
            }
            $message = $choice->message ?? null;
            if (!$message instanceof \stdClass || ($message->role ?? null) !== 'assistant'
                || !isset($message->tool_calls) || !is_array($message->tool_calls) || $message->tool_calls === []
                || !empty($message->refusal) || !empty($message->function_call)
                || (isset($message->content) && !is_string($message->content))) {
                throw new LlmException(_('The LLM returned invalid agent tool calls.'), 65);
            }
            if ($calls + count($message->tool_calls) > $this->maxCalls) {
                throw new LlmException(_('MCPRACK_MAX_TOOL_CALLS exhausted before a final answer.'), 65);
            }
            $pending = [];
            // Validate the entire batch before executing any side effects.
            foreach ($message->tool_calls as $call) {
                if (!$call instanceof \stdClass || ($call->type ?? null) !== 'function'
                    || !isset($call->id, $call->function->name, $call->function->arguments)
                    || !is_string($call->id) || preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $call->id) !== 1
                    || !is_string($call->function->name) || !isset($schemas[$call->function->name])
                    || !is_string($call->function->arguments) || strlen($call->function->arguments) > 65536
                    || isset($seenIds[$call->id])) {
                    throw new LlmException(_('The LLM requested a disallowed, duplicate or malformed MCPRack tool call.'), 65);
                }
                try {
                    $arguments = json_decode($call->function->arguments, false, 512, JSON_THROW_ON_ERROR);
                    if (!$arguments instanceof \stdClass || !$validator->validate($arguments, $schemas[$call->function->name])->isValid()) {
                        throw new LlmException(_('The LLM tool arguments do not satisfy the MCPRack input schema.'), 65);
                    }
                } catch (\JsonException | SchemaException $error) {
                    throw new LlmException(_('The LLM tool arguments or MCPRack schema references are invalid.'), 65);
                }
                $signature = hash('sha256', $call->function->name."\n".Files::json($arguments));
                if (isset($seenCalls[$signature])) {
                    throw new LlmException(_('The LLM repeated an MCPRack tool call. No duplicate execution was attempted.'), 65);
                }
                $seenIds[$call->id] = true;
                $seenCalls[$signature] = true;
                $pending[] = [$call, $arguments];
            }
            $messages[] = ['role' => 'assistant', 'content' => $message->content ?? null, 'tool_calls' => $message->tool_calls];
            foreach ($pending as [$call, $arguments]) {
                $this->toolAttempted = true;
                $report = $this->toolErrors === 'report';
                $raw = $this->rack->call($call->function->name, $arguments, $report);
                $result = Files::json($raw);
                if (($raw->isError ?? false) !== false) {
                    // Report mode only: the LLM sees the error and may continue; the tool is never retried here.
                    ++$toolErrors;
                } elseif (strlen($result) > 65536) {
                    if (!$report) {
                        throw new LlmException(_('An MCPRack tool result exceeds the 64 KiB agent limit.'), 65);
                    }
                    ++$toolErrors;
                    $result = Files::json(['isError' => true, 'error' => 'Tool result exceeds the 64 KiB agent limit and was discarded. Narrow the request (filters, limits, fewer fields).']);
                }
                $messages[] = ['role' => 'tool', 'tool_call_id' => $call->id, 'content' => $result];
                ++$calls;
            }
        }
        throw new LlmException(_('The MCPRack agent did not produce a final answer within its call budget.'), 65);
    }
}
