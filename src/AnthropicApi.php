<?php

declare(strict_types=1);

namespace EugeneErg\ClaudeIcuI18nTranslator;

use EugeneErg\LlmIcuI18nTranslator\Completion\JsonSchema;
use EugeneErg\LlmIcuI18nTranslator\Completion\Prompt;
use EugeneErg\LlmIcuI18nTranslator\Completion\StructuredCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Completion\TextCompletionInterface;
use EugeneErg\LlmIcuI18nTranslator\Exceptions\InvalidResponseException;
use EugeneErg\LlmIcuI18nTranslator\Http\HttpJsonClient;
use JsonException;
use SensitiveParameter;

use function is_array;
use function is_string;

use const JSON_THROW_ON_ERROR;

/**
 * The Anthropic Messages API. The schema goes as output_config.format, so the
 * answer is constrained to it by the API itself.
 */
final readonly class AnthropicApi implements StructuredCompletionInterface, TextCompletionInterface
{
    public const DEFAULT_URL = 'https://api.anthropic.com';

    public const DEFAULT_MODEL = 'claude-sonnet-5-6';

    public const API_VERSION = '2023-06-01';

    /**
     * @param int<1, max> $maxTokens the longest answer; a batch cut off by it is asked again text by text
     * @param array<string, mixed> $options merged into the request body, e.g. ['temperature' => 0]
     */
    public function __construct(
        private HttpJsonClient $http,
        #[SensitiveParameter]
        private string $apiKey,
        private string $model = self::DEFAULT_MODEL,
        private int $maxTokens = 8192,
        private array $options = [],
        private string $baseUrl = self::DEFAULT_URL,
    ) {
    }

    public function completeText(Prompt $prompt): string
    {
        return $this->ask($prompt);
    }

    public function completeJson(Prompt $prompt, JsonSchema $schema): array
    {
        $text = $this->ask($prompt, ['type' => 'json_schema', 'schema' => $schema->schema]);

        try {
            $decoded = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidResponseException('The model answered with invalid JSON.', previous: $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidResponseException('The model answered with a JSON scalar.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed>|null $format
     */
    private function ask(Prompt $prompt, array|null $format = null): string
    {
        $body = [
            'model' => $this->model,
            'max_tokens' => $this->maxTokens,
            'messages' => [['role' => 'user', 'content' => $prompt->user]],
        ] + $this->options;

        if ($prompt->system !== '') {
            $body['system'] = $prompt->system;
        }

        if ($format !== null) {
            $config = is_array($body['output_config'] ?? null) ? $body['output_config'] : [];
            $body['output_config'] = ['format' => $format] + $config;
        }

        $answer = $this->http->post(rtrim($this->baseUrl, '/') . '/v1/messages', $body, [
            'x-api-key' => $this->apiKey,
            'anthropic-version' => self::API_VERSION,
        ]);

        match ($answer['stop_reason'] ?? null) {
            'refusal' => throw new InvalidResponseException('The model refused to answer.'),
            'max_tokens' => throw new InvalidResponseException('The answer was cut off by max_tokens; send smaller batches or raise it.'),
            default => null,
        };

        $text = '';

        foreach (is_array($answer['content'] ?? null) ? $answer['content'] : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        if ($text === '') {
            throw new InvalidResponseException('The answer has no text.');
        }

        return $text;
    }
}
