#!/usr/bin/php
<?php

declare(strict_types=1);

/**
 * Run only the bundled synthetic export. SPDX-License-Identifier: MIT
 */
if ($argc !== 3 || !is_dir($argv[2])) {
    fwrite(STDERR, "Usage: php run-synthetic-pilot.php <API-URL-ending-in-/v1> <existing-output-directory>\n");
    exit(64);
}

$applicationFile = __DIR__.'/../multiflexi/operations-summary.multiflexi.app.json';
if (!is_file($applicationFile)) {
    $applicationFile = '/usr/lib/multiflexi-llm/multiflexi/operations-summary.multiflexi.app.json';
}
$contents = file_get_contents($applicationFile);
if ($contents === false) {
    fwrite(STDERR, "Cannot read the operations application definition.\n");
    exit(66);
}
try {
    $definition = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $error) {
    fwrite(STDERR, "The operations application definition is invalid JSON.\n");
    exit(65);
}
$environment = getenv();
// An empty value selects the built-in operations summary instructions.
unset($environment['LLM_SYSTEM_PROMPT']);
foreach ($definition['environment'] as $key => $field) {
    if (isset($field['defval'])) {
        $environment[$key] = (string) $field['defval'];
    }
}
foreach (['LLM_MAX_TOKENS', 'LLM_TIMEOUT', 'LLM_TEMPERATURE'] as $key) {
    $value = getenv($key);
    if ($value !== false && $value !== '') {
        $environment[$key] = $value;
    }
}
$environment['LLM_BASE_URL'] = $argv[1];
$environment['LLM_MODEL'] = getenv('LLM_MODEL') === false ? '' : getenv('LLM_MODEL');
$environment['INPUT_FILE'] = __DIR__.'/operations.json';
$environment['OUTPUT_SCHEMA_FILE'] = __DIR__.'/operations.schema.json';
$environment['OUTPUT_FILE'] = realpath($argv[2]).'/llm-output.json';
$environment['RESULT_FILE'] = realpath($argv[2]).'/llm-report.json';
$executable = __DIR__.'/../bin/multiflexi-llm';
if (!is_file($executable)) {
    $executable = '/usr/bin/multiflexi-llm';
}
$process = proc_open(
    [PHP_BINARY, $executable, '--operations-summary'],
    [0 => STDIN, 1 => STDOUT, 2 => STDERR],
    $pipes,
    null,
    $environment,
);
if ($process === false) {
    fwrite(STDERR, "Cannot start the synthetic pilot.\n");
    exit(73);
}
exit(proc_close($process));
