<?php

declare(strict_types=1);

namespace MultiFlexi\Llm;

use Opis\JsonSchema\Exceptions\SchemaException;
use Opis\JsonSchema\Validator;

/**
 * SPDX-License-Identifier: MIT
 */
final class Application
{
    private const OPERATIONS_SUMMARY_PROMPT = "Write a concise Czech operations summary of the supplied jobs and tasks. Return JSON with summary (string), job_ids (array of integer IDs cited in the summary), recommendations (array of Czech strings), and review_required (always true). Use only source job IDs and facts. Distinguish observed errors from suspected causes. Do not claim that a failed task has been repaired. Do not execute actions.";

    public function run(bool $operationsSummary = false, bool $mcpRack = false): int
    {
        $started = microtime(true);
        $reportFile = self::env('RESULT_FILE', 'llm-report.json');
        $canReport = false;
        try {
            $inputFile = self::env('INPUT_FILE');
            $schemaFile = self::env('OUTPUT_SCHEMA_FILE');
            $format = self::env('LLM_RESPONSE_FORMAT', $schemaFile === '' ? 'text' : 'json');
            $outputFile = self::env('OUTPUT_FILE', $format === 'json' ? 'llm-output.json' : 'llm-output.txt');
            Files::assertDistinct([$inputFile, $schemaFile, $outputFile, $reportFile]);
            if (is_link($reportFile)) {
                throw new LlmException(_('RESULT_FILE must not be a symbolic link.'), 64);
            }
            $canReport = true;
            $userPrompt = self::env('LLM_PROMPT');
            $prompt = self::env('LLM_SYSTEM_PROMPT', $operationsSummary
                ? self::OPERATIONS_SUMMARY_PROMPT
                : ($userPrompt !== '' ? _('Respond to the user request clearly and accurately.') : ''));
            if ($inputFile === '' && ($operationsSummary || $userPrompt === '')) {
                throw new LlmException($operationsSummary
                    ? _('INPUT_FILE is required for operations summaries.')
                    : _('Provide LLM_PROMPT or INPUT_FILE.'), 64);
            }
            if (trim($prompt) === '' || strlen($prompt) > 65536
                || ($userPrompt !== '' && (trim($userPrompt) === '' || strlen($userPrompt) > 65536))
                || preg_match('//u', $prompt) !== 1 || preg_match('//u', $userPrompt) !== 1) {
                throw new LlmException(_('Prompts must contain nonempty UTF-8 text of at most 64 KiB. File-only jobs require LLM_SYSTEM_PROMPT.'), 64);
            }
            if (!in_array($format, ['text', 'json'], true) || ($schemaFile !== '' && $format !== 'json')) {
                throw new LlmException(_('LLM_RESPONSE_FORMAT must be text or json; a schema requires json.'), 64);
            }
            $temperature = self::env('LLM_TEMPERATURE', '0.2');
            if (!is_numeric($temperature) || !is_finite((float) $temperature) || (float) $temperature < 0 || (float) $temperature > 2) {
                throw new LlmException(_('LLM_TEMPERATURE must be a number between 0 and 2.'), 64);
            }
            $maxTokens = self::integer('LLM_MAX_TOKENS', 2048, 1, 131072);
            $timeout = self::integer('LLM_TIMEOUT', 180, 1, 3600);
            $input = $inputFile === '' ? '' : Files::read($inputFile);
            $sourceJobIds = $operationsSummary ? self::sourceJobIds($input) : [];
            if ($operationsSummary && ($schemaFile === '' || $format !== 'json')) {
                throw new LlmException(_('Operations summaries require JSON output and OUTPUT_SCHEMA_FILE.'), 64);
            }
            $validator = new Validator();
            $schema = null;
            if ($schemaFile !== '') {
                try {
                    $schemaData = json_decode(Files::read($schemaFile), false, 512, JSON_THROW_ON_ERROR);
                    if (!is_object($schemaData)) {
                        throw new LlmException(_('OUTPUT_SCHEMA_FILE must contain a JSON Schema object.'), 64);
                    }
                    $schema = $validator->loader()->loadObjectSchema($schemaData);
                } catch (\JsonException | SchemaException $error) {
                    throw new LlmException(_('OUTPUT_SCHEMA_FILE contains an invalid JSON Schema.'), 64);
                }
                $prompt .= "\n\n"._('The output must satisfy this JSON Schema:')."\n".Files::json($schemaData);
            }
            $baseUrl = self::env('LLM_BASE_URL');
            $apiKey = self::env('LLM_API_KEY');
            $requestedModel = self::env('LLM_MODEL');
            $agent = null;
            if ($mcpRack) {
                $rack = new McpRack(
                    self::env('MCPRACK_BASE_URL'), self::env('MCPRACK_TOKEN'), self::env('MCPRACK_MCP_URL'),
                    $timeout, self::boolean('MCPRACK_ALLOW_INSECURE'), self::env('MCPRACK_PRESET'),
                );
                $agent = new Agent($rack, self::env('MCPRACK_ALLOWED_TOOLS'), self::integer('MCPRACK_MAX_TOOL_CALLS', 8, 1, 64), self::env('MCPRACK_TOOL_ERRORS', 'fail'));
                if (self::boolean('MCPRACK_USE_RECOMMENDED_LLM')) {
                    $engine = $rack->recommendedEngine();
                    $baseUrl = $engine->base_url;
                    $apiKey = $engine->api_key === 'none' ? '' : $engine->api_key;
                    $requestedModel = $engine->model;
                    if (isset($engine->max_output_tokens) && $maxTokens > $engine->max_output_tokens) {
                        throw new LlmException(_('LLM_MAX_TOKENS exceeds the MCPRack recommended output budget. Lower it explicitly.'), 64);
                    }
                }
            }
            $client = new Client($baseUrl, $apiKey, $timeout, self::clientLabel());
            $model = $client->resolveModel($requestedModel);
            $response = $agent === null
                ? $client->complete($model, $prompt, $input, (float) $temperature, $maxTokens, $format === 'json', $userPrompt)
                : $agent->complete($client, $model, $prompt, $input, (float) $temperature, $maxTokens, $format === 'json', $userPrompt);
            $output = $response['content']."\n";
            if ($format === 'json') {
                try {
                    $data = json_decode($response['content'], false, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $error) {
                    throw new LlmException(_('The model output is not valid JSON.'), 65);
                }
                if ($schema !== null) {
                    try {
                        if (!$validator->validate($data, $schema)->isValid()) {
                            throw new LlmException(_('The model output does not satisfy OUTPUT_SCHEMA_FILE.'), 65);
                        }
                    } catch (SchemaException $error) {
                        throw new LlmException(_('OUTPUT_SCHEMA_FILE contains invalid or unresolved schema references.'), 64);
                    }
                }
                if ($operationsSummary
                    && (!is_object($data) || !isset($data->job_ids) || !is_array($data->job_ids)
                        || ($data->review_required ?? null) !== true
                        || !isset($data->summary) || !is_string($data->summary) || trim($data->summary) === '')) {
                    throw new LlmException(_('Operations summaries must include summary, job_ids and review_required=true.'), 65);
                }
                if ($operationsSummary) {
                    foreach ($data->job_ids as $id) {
                        if (!is_int($id) || !in_array($id, $sourceJobIds, true)) {
                            throw new LlmException(_('The summary cites a job ID that is not in the supplied export.'), 65);
                        }
                    }
                }
                $output = Files::json($data);
            }
            Files::write($outputFile, $output);
            $report = self::report('success', _('LLM output generated and validated.'));
            $report['artifacts'] = ['answer' => [$outputFile]];
            $report['model'] = $model;
            $report['metrics'] = $response['metrics'] + ['duration_seconds' => round(microtime(true) - $started, 3)];
            $cost = $client->cost($model, $response['metrics']);
            if ($cost !== null) {
                $report['metrics']['cost_usd'] = $cost;
            }
            Files::write($reportFile, Files::json($report));
            fwrite(STDOUT, _('LLM output generated and validated.')."\n");
            return 0;
        } catch (LlmException $error) {
            fwrite(STDERR, $error->getMessage()."\n");
            if ($canReport) {
                $report = self::report('error', $error->getMessage());
                $report['exit_code'] = $error->getCode();
                try {
                    Files::write($reportFile, Files::json($report));
                } catch (LlmException $reportError) {
                    fwrite(STDERR, _('Cannot write the execution report:').' '.$reportError->getMessage()."\n");
                    return 73;
                }
            }
            return $error->getCode();
        }
    }

    /**
     * Who the LLM call is attributed to in the MCPRack LLM gateway ledger
     * (X-MCPRack-Client): the MultiFlexi company and job.
     */
    public static function clientLabel(): string
    {
        $company = self::env('MULTIFLEXI_COMPANY_NAME', self::env('MULTIFLEXI_COMPANY_ID'));
        $label = 'multiflexi-llm'.($company !== '' ? '/'.$company : '');
        $job = self::env('MULTIFLEXI_JOB_ID');
        if ($job !== '') {
            $label .= '#'.$job;
        }
        return mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', '', $label), 0, 150);
    }

    public static function env(string $key, string $default = ''): string
    {
        $value = getenv($key);
        return $value === false || $value === '' ? $default : $value;
    }

    /** @return list<int> */
    private static function sourceJobIds(string $input): array
    {
        try {
            $data = json_decode($input, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new LlmException(_('The operations input must be a JSON object with a jobs array.'), 65);
        }
        if (!is_object($data) || !isset($data->jobs) || !is_array($data->jobs)) {
            throw new LlmException(_('The operations input must be a JSON object with a jobs array.'), 65);
        }
        $ids = [];
        foreach ($data->jobs as $job) {
            if (!is_object($job) || !isset($job->id) || !is_int($job->id) || $job->id < 1) {
                throw new LlmException(_('Each source job must have a positive integer ID.'), 65);
            }
            $ids[] = $job->id;
        }
        return $ids;
    }

    private static function integer(string $key, int $default, int $minimum, int $maximum): int
    {
        $value = filter_var(self::env($key, (string) $default), FILTER_VALIDATE_INT);
        if ($value === false || $value < $minimum || $value > $maximum) {
            throw new LlmException(sprintf(_('%s must be an integer between %d and %d.'), $key, $minimum, $maximum), 64);
        }
        return $value;
    }

    private static function boolean(string $key): bool
    {
        $value = filter_var(self::env($key, '0'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($value === null) {
            throw new LlmException(sprintf(_('%s must be a boolean (0 or 1).'), $key), 64);
        }
        return $value;
    }

    private static function report(string $status, string $message): array
    {
        return [
            'producer' => 'multiflexi-llm',
            'status' => $status,
            'timestamp' => gmdate('c'),
            'message' => $message,
            'artifacts' => new \stdClass(),
        ];
    }
}
