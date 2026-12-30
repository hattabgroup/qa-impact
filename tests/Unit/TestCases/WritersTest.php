<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\TestCases;

use Anthropic\Client;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use QaImpact\Exception\TransientException;
use QaImpact\TestCases\AnthropicWriter;
use QaImpact\TestCases\OpenAiCompatibleWriter;
use QaImpact\TestCases\Settings;
use QaImpact\TestCases\TestCaseSet;

/**
 * The writers against recorded HTTP answers: no network, no key.
 */
final class WritersTest extends TestCase
{
    private const string ANSWER = '{"summary":"s","test_cases":[]}';

    /** @var list<RequestInterface> */
    private array $sent = [];

    public function testClaudeStreamsAStructuredAnswerWithFallbacksOn(): void
    {
        $writer = new AnthropicWriter(client: $this->anthropic(new Response(200, ['Content-Type' => 'text/event-stream'], self::stream(self::ANSWER, 'end_turn'))));

        $reply = $writer->write('system prompt', 'the digest', TestCaseSet::outputSchema());

        self::assertSame([self::ANSWER, 'claude-opus-5-5', 1200, 340], [$reply->text, $reply->model, $reply->inputTokens, $reply->outputTokens]);
        $request = $this->sent[0];
        self::assertSame('https://api.anthropic.com/v1/messages', (string) $request->getUri());
        self::assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $body = json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('claude-opus-5-5', $body['model']);
        self::assertSame('default', $body['fallbacks']);
        self::assertTrue($body['stream']);
        self::assertSame(['type' => 'adaptive'], $body['thinking']);
        self::assertSame('high', $body['output_config']['effort']);
        self::assertSame('json_schema', $body['output_config']['format']['type']);
        self::assertSame(['summary', 'test_cases'], $body['output_config']['format']['schema']['required']);
        self::assertSame('system prompt', $body['system']);
    }

    public function testARefusalOrACutOffAnswerFails(): void
    {
        foreach (['refusal' => 'Claude declined', 'max_tokens' => 'cut off'] as $stopReason => $message) {
            $writer = new AnthropicWriter(client: $this->anthropic(new Response(200, ['Content-Type' => 'text/event-stream'], self::stream('{"summ', $stopReason))));
            try {
                $writer->write('s', 'u', []);
                self::fail('No exception for ' . $stopReason);
            } catch (TransientException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testARefusalNamesItsCategoryWhenItHasOne(): void
    {
        foreach (['cyber' => 'Claude declined to write the test cases (cyber).', '' => 'Claude declined to write the test cases.'] as $category => $message) {
            $details = ['type' => 'refusal', 'category' => '' === $category ? null : $category, 'explanation' => null];
            $writer = new AnthropicWriter(client: $this->anthropic(new Response(200, ['Content-Type' => 'text/event-stream'], self::stream('', 'refusal', $details))));
            try {
                $writer->write('s', 'u', []);
                self::fail('No exception for a refusal');
            } catch (TransientException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    public function testAnApiErrorIsReported(): void
    {
        $writer = new AnthropicWriter(client: $this->anthropic(new Response(401, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}')));

        $this->expectException(TransientException::class);
        $this->expectExceptionMessage('The Claude API request failed');

        $writer->write('s', 'u', []);
    }

    public function testAnOpenAiCompatibleApiGetsTheSchema(): void
    {
        $writer = new OpenAiCompatibleWriter('https://api.example.com/v1/', 'gpt-x', 'sk-test', $this->http(
            new Response(200, [], (string) json_encode(['model' => 'gpt-x-2026', 'choices' => [['message' => ['content' => self::ANSWER], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 4]])),
        ));

        $reply = $writer->write('system prompt', 'the digest', TestCaseSet::outputSchema());

        self::assertSame([self::ANSWER, 'gpt-x-2026', 9, 4], [$reply->text, $reply->model, $reply->inputTokens, $reply->outputTokens]);
        $request = $this->sent[0];
        self::assertSame('https://api.example.com/v1/chat/completions', (string) $request->getUri());
        self::assertSame('Bearer sk-test', $request->getHeaderLine('Authorization'));
        self::assertFalse($request->hasHeader('api-key'), 'only Azure gets api-key');
        $body = json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['system', 'user'], array_column($body['messages'], 'role'));
        self::assertSame('json_schema', $body['response_format']['type']);
        self::assertTrue($body['response_format']['json_schema']['strict']);
    }

    public function testAProviderWithoutJsonSchemaGetsJsonModeWithTheSchemaInTheInstructions(): void
    {
        $writer = new OpenAiCompatibleWriter('http://localhost:11434/v1', 'llama', null, $this->http(
            new Response(400, [], '{"error":{"message":"response_format json_schema is not supported"}}'),
            new Response(200, [], (string) json_encode(['choices' => [['message' => ['content' => self::ANSWER], 'finish_reason' => 'stop']]])),
        ));

        $reply = $writer->write('system prompt', 'the digest', TestCaseSet::outputSchema());

        self::assertSame([self::ANSWER, 'llama', null], [$reply->text, $reply->model, $reply->inputTokens]);
        self::assertCount(2, $this->sent);
        self::assertFalse($this->sent[1]->hasHeader('Authorization'), 'no key, no header');
        $body = json_decode((string) $this->sent[1]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(['type' => 'json_object'], $body['response_format']);
        self::assertStringContainsString('The JSON Schema of the answer:', $body['messages'][0]['content']);
    }

    public function testOpenAiCompatibleFailuresAreReported(): void
    {
        $cases = [
            'HTTP 429: Rate limit reached' => new Response(429, [], '{"error":{"message":"Rate limit reached"}}'),
            'cut off' => new Response(200, [], (string) json_encode(['choices' => [['message' => ['content' => '{"su'], 'finish_reason' => 'length']]])),
            'declined to write the test cases: no' => new Response(200, [], (string) json_encode(['choices' => [['message' => ['content' => null, 'refusal' => 'no'], 'finish_reason' => 'stop']]])),
        ];
        foreach ($cases as $message => $response) {
            $writer = new OpenAiCompatibleWriter('https://x.openai.azure.com/openai/v1', 'gpt', 'k', $this->http($response));
            try {
                $writer->write('s', 'u', []);
                self::fail('No exception for ' . $message);
            } catch (TransientException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        self::assertSame('k', $this->sent[0]->getHeaderLine('api-key'), 'Azure');
    }

    public function testTheSettingsComeFromTheEnvironment(): void
    {
        $none = Settings::fromEnvironment([]);
        self::assertSame('QA_IMPACT_GENERATE_PASSWORD is not set.', $none->problem());
        self::assertSame(['anthropic', 'claude-opus-5-5', 'Anthropic'], [$none->provider, $none->modelName(), $none->destination()]);

        $claude = Settings::fromEnvironment(['QA_IMPACT_GENERATE_PASSWORD' => 'secret', 'ANTHROPIC_API_KEY' => 'sk-ant', 'QA_IMPACT_AI_EFFORT' => 'MAX']);
        self::assertNull($claude->problem());
        self::assertSame(['sk-ant', 'max'], [$claude->apiKey, $claude->effort]);
        self::assertInstanceOf(AnthropicWriter::class, $claude->writer());

        $local = Settings::fromEnvironment(['QA_IMPACT_GENERATE_PASSWORD' => 'secret', 'QA_IMPACT_AI_PROVIDER' => 'openai-compatible', 'QA_IMPACT_AI_BASE_URL' => 'http://ollama:11434/v1', 'ANTHROPIC_API_KEY' => 'sk-ant']);
        self::assertSame('QA_IMPACT_AI_MODEL is required with the openai-compatible provider.', $local->problem());
        self::assertNull($local->apiKey, "Anthropic's key never goes to another provider");
        self::assertSame('ollama', $local->destination());

        self::assertStringContainsString('is not one of', (string) Settings::fromEnvironment(['QA_IMPACT_GENERATE_PASSWORD' => 'x', 'QA_IMPACT_AI_PROVIDER' => 'gemini'])->problem());
    }

    private function anthropic(Response ...$responses): Client
    {
        return new Client(apiKey: 'sk-ant-test', requestOptions: ['streamingTransporter' => $this->http(...$responses), 'transporter' => $this->http(...$responses), 'maxRetries' => 0]);
    }

    private function http(Response ...$responses): HttpClient
    {
        $stack = HandlerStack::create(new MockHandler(array_values($responses)));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->sent[] = $request;
        }));

        return new HttpClient(['handler' => $stack]);
    }

    /**
     * @param array<string, string|null>|null $stopDetails
     */
    private static function stream(string $text, string $stopReason, ?array $stopDetails = null): string
    {
        $events = [
            'message_start' => ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1200, 'output_tokens' => 1]]],
            'content_block_start' => ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            'content_block_delta' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
            'content_block_stop' => ['type' => 'content_block_stop', 'index' => 0],
            'message_delta' => ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null, 'stop_details' => $stopDetails], 'usage' => ['output_tokens' => 340]],
            'message_stop' => ['type' => 'message_stop'],
        ];
        $sse = '';
        foreach ($events as $name => $data) {
            $sse .= 'event: ' . $name . "\ndata: " . json_encode($data, \JSON_THROW_ON_ERROR) . "\n\n";
        }

        return $sse;
    }
}
