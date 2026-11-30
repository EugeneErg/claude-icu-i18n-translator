<?php

declare(strict_types=1);

namespace EugeneErg\ClaudeIcuI18nTranslator;

use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Completion\StructuredCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Completion\TextCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcessRunnerInterface;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcRunner;
use JsonException;

use function is_array;
use function is_string;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

/**
 * The `claude` command-line tool in print mode: it signs in on its own (a Claude
 * subscription or an API key), the library never sees credentials.
 *
 * The run is locked down for translating untrusted texts: no tools, no MCP servers,
 * no slash commands, no saved session, the translation rules as the whole system
 * prompt, and an empty working directory, because without --bare the tool loads
 * hooks and MCP servers of the directory it runs in. --bare skips all of that but
 * accepts only ANTHROPIC_API_KEY, not a subscription login.
 */
final readonly class ClaudeCode implements StructuredCompletionInterface, TextCompletionInterface
{
    private string $workingDirectory;

    /**
     * @param string|null $model a model name or alias (sonnet, opus); null is the tool's default
     * @param bool $bare skip all local configuration; needs ANTHROPIC_API_KEY in the environment
     * @param string|null $workingDirectory null is an empty directory of its own in the system temp
     */
    public function __construct(
        private string|null $model = 'sonnet',
        private float $timeoutSeconds = 300.0,
        private bool $bare = false,
        private string $binary = 'claude',
        string|null $workingDirectory = null,
        private ProcessRunnerInterface $runner = new ProcRunner(),
    ) {
        $this->workingDirectory = $workingDirectory ?? self::emptyDirectory();
    }

    private static function emptyDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'claude-icu-i18n-translator';

        if (!is_dir($directory)) {
            @mkdir($directory, 0o700, true);
        }

        return $directory;
    }

    public function completeText(Prompt $prompt): string
    {
        $result = $this->run($prompt);

        if (!is_string($result['result'] ?? null)) {
            throw new InvalidResponseException('The answer has no result.');
        }

        return $result['result'];
    }

    public function completeJson(Prompt $prompt, JsonSchema $schema): array
    {
        $result = $this->run($prompt, $schema);

        if (!is_array($result['structured_output'] ?? null)) {
            // the run ended without valid structured output, e.g. the model declined
            $said = is_string($result['result'] ?? null) ? ': ' . mb_substr(trim($result['result']), 0, 300) : '.';

            throw new InvalidResponseException('No structured output' . $said);
        }

        return $result['structured_output'];
    }

    /**
     * @return non-empty-list<string>
     */
    public function command(Prompt $prompt, JsonSchema|null $schema = null): array
    {
        $command = [
            $this->binary, '-p',
            '--output-format', 'json',
            '--tools', '',
            '--strict-mcp-config',
            '--disable-slash-commands',
            '--no-session-persistence',
        ];

        if ($this->bare) {
            $command[] = '--bare';
        }

        if ($this->model !== null) {
            array_push($command, '--model', $this->model);
        }

        if ($prompt->system !== '') {
            array_push($command, '--system-prompt', $prompt->system);
        }

        if ($schema !== null) {
            array_push($command, '--json-schema', json_encode($schema->schema, JSON_THROW_ON_ERROR));
        }

        return $command;
    }

    /**
     * @return array<mixed>
     */
    private function run(Prompt $prompt, JsonSchema|null $schema = null): array
    {
        $process = $this->runner->run($this->command($prompt, $schema), $prompt->user, $this->timeoutSeconds, $this->workingDirectory);

        try {
            $result = json_decode($process->output, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new TransportException(
                "{$this->binary} exited with code {$process->exitCode}: " . mb_substr(trim($process->errorOutput . ' ' . $process->output), 0, 500),
                $process->exitCode,
                $exception,
            );
        }

        $result = is_array($result) ? $result : [];

        // failures inside the run (not logged in, rate limit) are printed as the result
        if ($process->exitCode !== 0 || ($result['is_error'] ?? false) === true) {
            $said = is_string($result['result'] ?? null) ? $result['result'] : trim($process->errorOutput);

            throw new TransportException("{$this->binary} failed: " . mb_substr($said, 0, 500), $process->exitCode);
        }

        return $result;
    }
}
