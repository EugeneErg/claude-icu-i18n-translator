<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\ClaudeIcuI18nTranslator\AnthropicApi;
use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Http\HttpJsonClient;
use EugeneErg\LlmIcuI18nTranslator\Http\RetryPolicy;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use Tests\Fakes\FakeHttpClient;

/**
 * @internal
 */
final class AnthropicApiTest extends TestCase
{
    /**
     * @return array<mixed>
     */
    private static function answer(string $text): array
    {
        return ['type' => 'message', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function api(FakeHttpClient $http, array $options = []): AnthropicApi
    {
        $factory = new Psr17Factory();

        return new AnthropicApi(
            new HttpJsonClient($http, $factory, $factory, RetryPolicy::none()),
            'sk-ant-1',
            'claude-test',
            1000,
            $options,
            'https://api.test/',
        );
    }

    #[Test]
    public function structuredRequestUsesOutputConfig(): void
    {
        $http = new FakeHttpClient([FakeHttpClient::json(self::answer('{"a":"b"}'))]);

        $result = self::api($http, ['temperature' => 0, 'output_config' => ['effort' => 'low']])
            ->completeJson(new Prompt('rules', 'task'), new JsonSchema('thing', ['type' => 'object']));

        $this->assertSame(['a' => 'b'], $result);
        $request = $http->requests[0];
        $this->assertSame('https://api.test/v1/messages', (string) $request->getUri());
        $this->assertSame('sk-ant-1', $request->getHeaderLine('x-api-key'));
        $this->assertSame('2023-06-01', $request->getHeaderLine('anthropic-version'));
        $this->assertSame([
            'model' => 'claude-test',
            'max_tokens' => 1000,
            'messages' => [['role' => 'user', 'content' => 'task']],
            'temperature' => 0,
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => ['type' => 'object']], 'effort' => 'low'],
            'system' => 'rules',
        ], $http->body());
    }

    #[Test]
    public function textRequestJoinsTextBlocks(): void
    {
        $http = new FakeHttpClient([FakeHttpClient::json(['stop_reason' => 'end_turn', 'content' => [
            ['type' => 'thinking', 'thinking' => 'hmm'],
            ['type' => 'text', 'text' => 'При'],
            ['type' => 'text', 'text' => 'вет'],
            'garbage',
        ]])]);

        $this->assertSame('Привет', self::api($http)->completeText(new Prompt('', 'Hi')));
        $this->assertSame(['model' => 'claude-test', 'max_tokens' => 1000, 'messages' => [['role' => 'user', 'content' => 'Hi']]], $http->body());
    }

    #[Test]
    public function defaultsAreTheOfficialApiAndSonnet(): void
    {
        $http = new FakeHttpClient([FakeHttpClient::json(self::answer('ok'))]);
        $factory = new Psr17Factory();

        (new AnthropicApi(new HttpJsonClient($http, $factory, $factory), 'key'))->completeText(new Prompt('', 'x'));

        $this->assertSame('https://api.anthropic.com/v1/messages', (string) $http->requests[0]->getUri());
        $this->assertSame('claude-sonnet-5-6', $http->body()['model']);
        $this->assertSame(8192, $http->body()['max_tokens']);
    }

    /**
     * @param array<mixed> $answer
     */
    #[DataProvider('provideBadAnswersAreInvalidResponsesCases')]
    #[Test]
    public function badAnswersAreInvalidResponses(array $answer, string $message): void
    {
        $this->expectException(InvalidResponseException::class);
        $this->expectExceptionMessage($message);

        self::api(new FakeHttpClient([FakeHttpClient::json($answer)]))->completeJson(new Prompt('', 'x'), new JsonSchema('t', []));
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function provideBadAnswersAreInvalidResponsesCases(): iterable
    {
        yield 'refusal' => [['stop_reason' => 'refusal', 'content' => []], 'refused'];

        yield 'cut off' => [['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"a":']]], 'cut off by max_tokens'];

        yield 'no text' => [['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => '...']]], 'no text'];

        yield 'no content' => [['type' => 'error'], 'no text'];

        yield 'not json' => [self::answer('{"a":'), 'invalid JSON'];

        yield 'scalar' => [self::answer('"a"'), 'JSON scalar'];
    }

    /**
     * A stack trace of an error must not show the key.
     */
    #[Test]
    public function theKeyIsHiddenInStackTraces(): void
    {
        $parameter = (new ReflectionMethod(AnthropicApi::class, '__construct'))->getParameters()[1];

        $this->assertSame('apiKey', $parameter->getName());
        $this->assertCount(1, $parameter->getAttributes(SensitiveParameter::class));
    }
}
