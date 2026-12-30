<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

use Anthropic\Beta\Messages\BetaFallbackBlock;
use Anthropic\Beta\Messages\BetaOutputConfig\Effort;
use Anthropic\Beta\Messages\BetaRefusalStopDetails;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Lib\Streaming\MessageAccumulator;
use GuzzleHttp\Client as HttpClient;
use QaImpact\Exception\TransientException;

/**
 * Claude, through Anthropic's official PHP SDK. The answer streams, so a long one does not hit an
 * HTTP timeout; structured outputs hold it to the schema. When Claude declines for policy reasons,
 * the API retries on its default fallback model (server-side fallbacks).
 */
final readonly class AnthropicWriter implements Writer
{
    public const string DEFAULT_MODEL = 'claude-opus-5-5';
    public const string DEFAULT_EFFORT = 'high';
    private const int MAX_TOKENS = 128_000;
    private const string FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private Client $client;

    /**
     * @param string|null $apiKey null: the SDK's own lookup (ANTHROPIC_API_KEY, ANTHROPIC_AUTH_TOKEN, an `ant auth login` profile)
     * @param Client|null $client for tests
     */
    public function __construct(
        private string $model = self::DEFAULT_MODEL,
        private string $effort = self::DEFAULT_EFFORT,
        #[\SensitiveParameter]
        ?string $apiKey = null,
        ?Client $client = null,
    ) {
        $this->client = $client ?? new Client(apiKey: $apiKey, requestOptions: [
            // A stalled stream fails after 5 minutes without data, instead of hanging.
            'streamingTransporter' => new HttpClient(['stream' => true, 'connect_timeout' => 30, 'read_timeout' => 300]),
        ]);
    }

    public function provider(): string
    {
        return 'anthropic';
    }

    public function write(string $system, string $user, array $schema): WriterReply
    {
        try {
            $stream = $this->client->beta->messages->createStream(
                maxTokens: self::MAX_TOKENS,
                messages: [['role' => 'user', 'content' => $user]],
                model: $this->model,
                fallbacks: 'default',
                outputConfig: ['effort' => Effort::tryFrom($this->effort) ?? Effort::HIGH, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                system: $system,
                thinking: ['type' => 'adaptive'],
                betas: [self::FALLBACK_BETA],
            );
            $accumulator = MessageAccumulator::forBetaMessages();
            foreach ($stream as $event) {
                $accumulator->accumulate($event);
            }
            $message = $accumulator->message();
        } catch (AnthropicException $e) {
            throw new TransientException('The Claude API request failed: ' . trim(str_replace(\PHP_EOL, ' ', $e->getMessage())), $e);
        }

        if ('refusal' === $message->stopReason) {
            // Since SDK 1.25, other stop reasons have details too, without a category.
            $category = $message->stopDetails instanceof BetaRefusalStopDetails ? $message->stopDetails->category : null;
            throw new TransientException('Claude declined to write the test cases' . (null === $category ? '.' : \sprintf(' (%s).', $category)));
        }
        if ('max_tokens' === $message->stopReason) {
            throw new TransientException('The answer was cut off at the output limit. The report is too large for one answer.');
        }

        // After a fallback, only the text of the model that took over counts.
        $text = '';
        foreach ($message->content as $block) {
            if ($block instanceof BetaFallbackBlock) {
                $text = '';
            } elseif ($block instanceof BetaTextBlock) {
                $text .= $block->text;
            }
        }

        return new WriterReply($text, $message->model, $message->usage->inputTokens, $message->usage->outputTokens);
    }
}
