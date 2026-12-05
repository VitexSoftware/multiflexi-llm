# MultiFlexi LLM

Run a saved prompt or process UTF-8 text or JSON files using an OpenAI-compatible language model.
Save the answer as an artifact and keep the execution report separate.

This is the initial **0.1.0** implementation. Jenkins has published the Trixie
testing package **0.1.0.2~trixie**. No deployment to an existing installation or
production-repository release has been performed.

## Applications

- **LLM File Processor**: run a configured user prompt without a file, or use
  your own instructions to summarize, classify, translate, or extract file data.
- **LLM Operations Summary**: generate Czech recommendations from an explicit
  export with a `jobs` array. The processor rejects invented job IDs and requires
  `review_required=true`. It does not query a production database or API.

The `OpenAICompatibleLLM` credential prototype provides `LLM_BASE_URL` and the
optional password field `LLM_API_KEY`. Its health check calls `/models` without
generating tokens. HTTP 429 means degraded, network/5xx failures mean unavailable,
and authentication/configuration failures mean misconfigured.

## Requirements

PHP 8.1+, curl, Opis JSON Schema 2.6+, and MultiFlexi core 2.12+ for credentials.
The standalone processor loads core lazily; processing files does not construct
database-backed MultiFlexi objects.

Use your distribution's packages or `composer install` for development. Debian
packages use static autoloaders and never run Composer during installation.

## Synthetic pilot

From the project root, create a private output directory and run:

```bash
mkdir -m 700 -p build/pilot
php examples/run-synthetic-pilot.php \
  http://10.11.182.105:8080/v1 build/pilot
```

Only the bundled synthetic jobs and tasks are sent. The result is
`build/pilot/llm-output.json`; `build/pilot/llm-report.json` records status,
the selected model, elapsed time and available token counts.

Read `/v1/models` to discover the model ID. A GGUF filename is not inherently an
API ID. The processor selects the sole published model when `LLM_MODEL` is empty
and fails rather than silently choosing when multiple models exist.

## Configure a job

| Variable | Default / requirement |
| --- | --- |
| `LLM_BASE_URL` | Required HTTP(S) base URL ending in `/v1` |
| `LLM_API_KEY` | Optional Bearer token |
| `LLM_MODEL` | Required if the server lists multiple models |
| `LLM_SYSTEM_PROMPT` | System instructions, at most 64 KiB; required for file-only jobs |
| `LLM_PROMPT` | Optional default user request saved in the RunTemplate, at most 64 KiB |
| `INPUT_FILE` | Nonempty UTF-8 file, at most 1 MiB; optional with `LLM_PROMPT` in generic mode |
| `LLM_TEMPERATURE` | `0.2`, range 0–2 |
| `LLM_MAX_TOKENS` | `2048`, range 1–131072; server limits still apply |
| `LLM_TIMEOUT` | `180` seconds per HTTP request, range 1–3600 |
| `LLM_RESPONSE_FORMAT` | `text`, or `json` when a schema is provided |
| `OUTPUT_SCHEMA_FILE` | Optional local JSON Schema object, at most 1 MiB |
| `OUTPUT_FILE` | `llm-output.txt`, or `llm-output.json` in JSON mode |
| `RESULT_FILE` | `llm-report.json` |

The imported generic application explicitly defaults to text mode. Set both
`LLM_RESPONSE_FORMAT=json` and `OUTPUT_FILE=llm-output.json` for structured output.
The operations application already supplies those values and the bundled schema.
It uses a 4096-token budget and a 300-second timeout. Reasoning models can consume
the token budget before producing an answer; increase the budget if generation
is truncated. The synthetic helper accepts `LLM_MAX_TOKENS`, `LLM_TIMEOUT` and
`LLM_TEMPERATURE` overrides.
Keep artifact basenames unchanged in MultiFlexi, or update the app's artifact
patterns along with your custom output names.

```bash
export LLM_BASE_URL=http://10.11.182.105:8080/v1
export LLM_SYSTEM_PROMPT='Summarize the supplied synthetic data in Czech.'
export INPUT_FILE="$PWD/examples/operations.json"
export OUTPUT_FILE="$PWD/build/pilot/llm-output.txt"
export RESULT_FILE="$PWD/build/pilot/llm-report.json"
php bin/multiflexi-llm
```

Set `LLM_PROMPT` in a RunTemplate to reuse a specific default request on each run.
It is a user message, not an alias for `LLM_SYSTEM_PROMPT`. With both a prompt
and file, the processor sends the request and labelled source document in
separate user messages. With no `LLM_PROMPT`, existing file-based jobs behave as
before. The operations application still requires its source export.

The generic processor can run a prompt alone. If system instructions are
omitted, it uses the built-in instruction to respond clearly and accurately:

```bash
mkdir -m 700 -p build/pilot
env LLM_BASE_URL=http://10.11.182.105:8080/v1 \
  LLM_PROMPT='Describe three practical uses of LLMs in MultiFlexi.' \
  LLM_SYSTEM_PROMPT='' INPUT_FILE='' OUTPUT_SCHEMA_FILE='' \
  LLM_RESPONSE_FORMAT=text OUTPUT_FILE="$PWD/build/pilot/llm-output.txt" \
  RESULT_FILE="$PWD/build/pilot/llm-report.json" \
  php bin/multiflexi-llm
```

For a real daily workflow, have an authorized upstream application export
company-scoped job/task data. Map its artifact to `INPUT_FILE` through the
existing MultiFlexi job-chaining mechanism. Have a separate application deliver
the summary after review. This package does not implement that export or send mail.

## Error handling and safety

Exit codes: **0** success, **64** configuration, **65** invalid data/answer,
**66** unreadable input/schema, **73** write failure, **75** transient service
failure, **77** authentication failure. Only 75 is declared retryable.

No automatic retries, cloud fallback, redirects, proxy use, shell execution or
tool calls. TLS verification stays enabled. Prefer HTTPS; plain HTTP is only
appropriate on an isolated trusted network.

JSON is requested through instructions and always parsed/validated locally;
no provider-specific `response_format` support is assumed. Truncation, refusals,
tool calls, empty answers and invalid JSON are failures, never partial successes.
Output and report files are written atomically with private permissions.
Unsafe path collisions fail before inference; no error report is written when
doing so could overwrite an input or schema.
Use a fresh working directory per job. When you reuse a directory, a failed run
does not replace an older answer; always check the current report's status.

Prompts, source documents, tokens and answers are not printed or included in the
execution report. The **answer artifact may contain sensitive data**. Apply normal
MultiFlexi access and retention rules. Source text is separated from system
instructions, but prompt isolation is not a guarantee against hallucinations.
Human review is still required before downstream business changes.

An operations job succeeds when its summary is generated, not when its source
incidents are resolved. A credential check confirms model discovery, not full
inference capacity or compatibility with every optional OpenAI feature.

## Tests and package

```bash
composer test
composer lint
dpkg-buildpackage -us -uc -b
```

Tests start isolated loopback HTTP servers and exercise successful CLI output,
authentication failures, timeouts, model selection, schema validation, source-ID
validation, and credential health states. They do not require the real LLM.

The Debian package imports application definitions and synchronizes credential
prototypes during configuration. Build/publish it into the repository used by
the target host; never mix testing and production dependencies.

Detailed MultiFlexi documentation: `multiflexi-doc-en/source/integrations/llm.rst`.

## Jenkins CI

`debian/Jenkinsfile` follows the canonical BuildImages test template. The initial
matrix builds **Debian 13 (Trixie)** only: its PHP 8.4 / PHPUnit 11 environment
passes the suite and its testing APT repository supplies the required core and
Opis packages. Older suites are not enabled because of the PHPUnit >= 10 build
requirement. Forky remains disabled.

Builds use node-local checkout/mirror/build directories, not the shared NFS
workspace. The single package needs no install ordering. A successful build
archives its packages and follows the canonical Aptly publication step.
The build installs the unchanged `debian/control` build dependencies with
`apt-get build-dep .` and runs `debuild` directly. This avoids the pbuilder
aptitude resolver's loop on the versioned `php-cli` dependency when the image
already has a concrete PHP CLI provider. The dependency/build step has a
20-minute Jenkins timeout.

The SCM job is `Foregin/multiflexi-llm`, tracking the public
`VitexSoftware/multiflexi-llm` repository's `main` branch and
`debian/Jenkinsfile`. GitHub push events trigger it. Registration in the
`Foregin/ADD deb2repo` upstream list schedules the repository rebuild after
successful builds. These pipelines use the testing package repository; they
are not a production release pipeline. Build #2 passed all 34 tests and the
package installation test; its successful upstream repository rebuild published
`multiflexi-llm_0.1.0.2~trixie_all.deb` to the testing APT repository.
