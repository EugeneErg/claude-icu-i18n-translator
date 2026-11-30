<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\ClaudeIcuI18nTranslator\ClaudeCode;
use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\TransportException;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcessResult;
use EugeneErg\LlmIcuI18nTranslator\Process\ProcessRunnerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
final class ClaudeCodeTest extends TestCase
{
    private static function model(int $exitCode, string $output, string $errorOutput = ''): ClaudeCode
    {
        $runner = self::createStub(ProcessRunnerInterface::class);
        $runner->method('run')->willReturn(new ProcessResult($exitCode, $output, $errorOutput));

        return new ClaudeCode(workingDirectory: '/tmp', runner: $runner);
    }

    #[Test]
    public function theRunIsLockedDown(): void
    {
        $command = (new ClaudeCode())->command(new Prompt('rules', 'task'), new JsonSchema('s', ['type' => 'object']));

        $this->assertSame([
            'claude', '-p',
            '--output-format', 'json',
            '--tools', '',
            '--strict-mcp-config',
            '--disable-slash-commands',
            '--no-session-persistence',
            '--model', 'sonnet',
            '--system-prompt', 'rules',
            '--json-schema', '{"type":"object"}',
        ], $command);
    }

    #[Test]
    public function optionsChangeTheCommand(): void
    {
        $command = (new ClaudeCode(model: null, bare: true, binary: '/opt/claude'))->command(new Prompt('', 'task'));

        $this->assertSame('/opt/claude', $command[0]);
        $this->assertContains('--bare', $command);
        $this->assertNotContains('--model', $command);
        $this->assertNotContains('--system-prompt', $command);
        $this->assertNotContains('--json-schema', $command);
    }

    #[Test]
    public function theTaskGoesThroughStdinInAnEmptyDirectory(): void
    {
        $runner = $this->createMock(ProcessRunnerInterface::class);
        $runner->expects($this->once())
            ->method('run')
            ->with(self::isList(), 'task with untrusted texts', 30.0, '/srv/empty')
            ->willReturn(new ProcessResult(0, '{"type":"result","is_error":false,"structured_output":{"a":1}}', ''));

        $model = new ClaudeCode(timeoutSeconds: 30.0, workingDirectory: '/srv/empty', runner: $runner);

        $this->assertSame(['a' => 1], $model->completeJson(new Prompt('rules', 'task with untrusted texts'), new JsonSchema('s', [])));
    }

    #[Test]
    public function textIsTheResult(): void
    {
        $this->assertSame('Привет', self::model(0, '{"is_error":false,"result":"Привет"}')->completeText(new Prompt('', 'Hi')));
    }

    #[Test]
    public function textWithoutAResultFails(): void
    {
        $this->expectException(InvalidResponseException::class);

        self::model(0, '{"is_error":false}')->completeText(new Prompt('', 'Hi'));
    }

    #[Test]
    public function aMissingStructuredOutputSaysWhy(): void
    {
        $this->expectException(InvalidResponseException::class);
        $this->expectExceptionMessage('No structured output: I cannot translate this.');

        self::model(0, '{"is_error":false,"result":" I cannot translate this. "}')->completeJson(new Prompt('', 'x'), new JsonSchema('s', []));
    }

    #[Test]
    public function aMissingStructuredOutputWithoutWords(): void
    {
        $this->expectException(InvalidResponseException::class);
        $this->expectExceptionMessage('No structured output.');

        self::model(0, '{"is_error":false}')->completeJson(new Prompt('', 'x'), new JsonSchema('s', []));
    }

    #[Test]
    public function aFailedRunIsATransportError(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('claude failed: Not logged in. Run /login');

        self::model(1, '{"is_error":true,"result":"Not logged in. Run /login"}')->completeText(new Prompt('', 'x'));
    }

    #[Test]
    public function anErrorFlagIsAFailureEvenWithCodeZero(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('claude failed: rate limited');

        self::model(0, '{"is_error":true,"result":"rate limited"}', '')->completeText(new Prompt('', 'x'));
    }

    #[Test]
    public function aNonZeroCodeWithoutAResultShowsStderr(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('claude failed: boom');

        self::model(3, '[]', "boom\n")->completeText(new Prompt('', 'x'));
    }

    #[Test]
    public function outputThatIsNotJsonIsATransportError(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('claude exited with code 2: error: unknown option --tools');

        self::model(2, '', 'error: unknown option --tools')->completeText(new Prompt('', 'x'));
    }

    #[Test]
    public function theDefaultDirectoryIsCreatedInTheSystemTemp(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'claude-icu-i18n-translator';
        @rmdir($directory);

        $runner = $this->createMock(ProcessRunnerInterface::class);
        $runner->expects($this->once())
            ->method('run')
            ->with(self::anything(), self::anything(), self::anything(), $directory)
            ->willReturn(new ProcessResult(0, '{"result":"ok"}', ''));

        (new ClaudeCode(runner: $runner))->completeText(new Prompt('', 'x'));
        $this->assertDirectoryExists($directory);
    }
}
