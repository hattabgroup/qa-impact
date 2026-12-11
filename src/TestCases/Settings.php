<?php

declare(strict_types=1);

namespace QaImpact\TestCases;

/**
 * How the dashboard generates test cases, from environment variables (docs/test-cases.md). They
 * are not options of a command, so the password and the keys never show in a process list.
 */
final readonly class Settings
{
    public const array PROVIDERS = ['anthropic', 'openai-compatible'];
    public const array EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    public function __construct(
        #[\SensitiveParameter]
        public ?string $password = null,
        public string $provider = 'anthropic',
        public ?string $model = null,
        #[\SensitiveParameter]
        public ?string $apiKey = null,
        public ?string $baseUrl = null,
        public string $effort = AnthropicWriter::DEFAULT_EFFORT,
    ) {}

    /**
     * @param array<string, string>|null $env null: the process environment
     */
    public static function fromEnvironment(?array $env = null): self
    {
        $value = static function (string $name) use ($env): ?string {
            $value = null === $env ? getenv($name) : ($env[$name] ?? false);

            return \is_string($value) && '' !== trim($value) ? trim($value) : null;
        };
        $provider = strtolower($value('QA_IMPACT_AI_PROVIDER') ?? 'anthropic');

        return new self(
            password: $value('QA_IMPACT_GENERATE_PASSWORD'),
            provider: $provider,
            model: $value('QA_IMPACT_AI_MODEL'),
            apiKey: 'anthropic' === $provider ? ($value('QA_IMPACT_AI_API_KEY') ?? $value('ANTHROPIC_API_KEY')) : $value('QA_IMPACT_AI_API_KEY'),
            baseUrl: $value('QA_IMPACT_AI_BASE_URL'),
            effort: strtolower($value('QA_IMPACT_AI_EFFORT') ?? AnthropicWriter::DEFAULT_EFFORT),
        );
    }

    /** Why the dashboard cannot generate test cases, or null when it can. */
    public function problem(): ?string
    {
        return null === $this->password ? 'QA_IMPACT_GENERATE_PASSWORD is not set.' : $this->providerProblem();
    }

    /** What is wrong with the provider settings, or null. */
    public function providerProblem(): ?string
    {
        return match (true) {
            !\in_array($this->provider, self::PROVIDERS, true) => \sprintf('QA_IMPACT_AI_PROVIDER "%s" is not one of %s.', $this->provider, implode(', ', self::PROVIDERS)),
            'openai-compatible' === $this->provider && null === $this->baseUrl => 'QA_IMPACT_AI_BASE_URL is required with the openai-compatible provider.',
            'openai-compatible' === $this->provider && null === $this->model => 'QA_IMPACT_AI_MODEL is required with the openai-compatible provider.',
            'anthropic' === $this->provider && !\in_array($this->effort, self::EFFORTS, true) => \sprintf('QA_IMPACT_AI_EFFORT "%s" is not one of %s.', $this->effort, implode(', ', self::EFFORTS)),
            default => null,
        };
    }

    /** The model name to show before generating. */
    public function modelName(): string
    {
        return $this->model ?? ('anthropic' === $this->provider ? AnthropicWriter::DEFAULT_MODEL : '?');
    }

    /** Where the report goes, for the page: "Anthropic" or the API's host. */
    public function destination(): string
    {
        return 'anthropic' === $this->provider ? 'Anthropic' : (string) (parse_url((string) $this->baseUrl, \PHP_URL_HOST) ?: $this->baseUrl);
    }

    public function writer(): Writer
    {
        return 'openai-compatible' === $this->provider
            ? new OpenAiCompatibleWriter((string) $this->baseUrl, (string) $this->model, $this->apiKey)
            : new AnthropicWriter($this->model ?? AnthropicWriter::DEFAULT_MODEL, $this->effort, $this->apiKey);
    }
}
