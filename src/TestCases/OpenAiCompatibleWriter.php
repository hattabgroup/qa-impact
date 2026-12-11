<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use QaImpact\Exception\TransientException;

/**
 * Any API that speaks OpenAI's Chat Completions: OpenAI, Google Gemini's OpenAI endpoint,
 * OpenRouter, Azure OpenAI, or a local model served by Ollama, vLLM or LM Studio.
 *
 * It asks for an answer matching the JSON Schema (response_format json_schema). A provider that
 * rejects that gets the request again in plain JSON mode, with the schema in the instructions.
 */
final readonly class OpenAiCompatibleWriter implements Writer
{
    private ClientInterface $http;

    /**
     * @param string $baseUrl such as https://api.openai.com/v1 or http://localhost:11434/v1
     */
    public function __construct(
        private string $baseUrl,
        private string $model,
        #[\SensitiveParameter]
        private ?string $apiKey = null,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new HttpClient(['connect_timeout' => 30, 'timeout' => 900]);
    }

    public function provider(): string
    {
        return 'openai-compatible';
    }

    public function write(string $system, string $user, array $schema): WriterReply
    {
        $request = [
            'model' => $this->model,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'test_cases', 'strict' => true, 'schema' => $schema]],
        ];
        try {
            $answer = $this->post($request);
        } catch (BadResponseException $e) {
            if (400 !== $e->getResponse()->getStatusCode()) {
                throw self::failed($e);
            }
            $request['messages'][0]['content'] = $system . "\n\nThe JSON Schema of the answer:\n" . json_encode($schema, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
            $request['response_format'] = ['type' => 'json_object'];
            try {
                $answer = $this->post($request);
            } catch (GuzzleException $e) {
                throw self::failed($e);
            }
        } catch (GuzzleException $e) {
            throw self::failed($e);
        }

        $choice = \is_array($answer['choices'][0] ?? null) ? $answer['choices'][0] : [];
        $message = \is_array($choice['message'] ?? null) ? $choice['message'] : [];
        if (\is_string($message['refusal'] ?? null) && '' !== $message['refusal']) {
            throw new TransientException('The model declined to write the test cases: ' . $message['refusal']);
        }
        if ('length' === ($choice['finish_reason'] ?? null)) {
            throw new TransientException('The answer was cut off at the output limit. The report is too large for one answer, or the model has a small output limit.');
        }
        if (!\is_string($message['content'] ?? null)) {
            throw new TransientException('The API answered without a message.');
        }
        $usage = \is_array($answer['usage'] ?? null) ? $answer['usage'] : [];

        return new WriterReply(
            $message['content'],
            \is_string($answer['model'] ?? null) ? $answer['model'] : $this->model,
            \is_int($usage['prompt_tokens'] ?? null) ? $usage['prompt_tokens'] : null,
            \is_int($usage['completion_tokens'] ?? null) ? $usage['completion_tokens'] : null,
        );
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<mixed>
     */
    private function post(array $request): array
    {
        $headers = ['Accept' => 'application/json'];
        if (null !== $this->apiKey && '' !== $this->apiKey) {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
            if (str_ends_with((string) parse_url($this->baseUrl, \PHP_URL_HOST), '.azure.com')) {
                $headers['api-key'] = $this->apiKey;
            }
        }
        $response = $this->http->request('POST', rtrim($this->baseUrl, '/') . '/chat/completions', ['headers' => $headers, 'json' => $request]);
        $answer = json_decode((string) $response->getBody(), true);
        if (!\is_array($answer)) {
            throw new TransientException('The API did not answer with JSON.');
        }

        return $answer;
    }

    private static function failed(GuzzleException $e): TransientException
    {
        $detail = $e->getMessage();
        if ($e instanceof BadResponseException) {
            $body = json_decode((string) $e->getResponse()->getBody(), true);
            $error = \is_array($body) && \is_array($body['error'] ?? null) ? ($body['error']['message'] ?? null) : null;
            $detail = \sprintf('HTTP %d%s', $e->getResponse()->getStatusCode(), \is_string($error) ? ': ' . $error : '');
        }

        return new TransientException('The API request failed: ' . $detail, $e);
    }
}
