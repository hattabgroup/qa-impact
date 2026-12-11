<?php

declare(strict_types=1);

namespace QaImpact\Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;

/**
 * Validates documents against the JSON Schemas shipped in resources/schema/.
 */
final class SchemaAssert
{
    public const string RESULT = 'qa-impact-result.v1.json';
    public const string CATALOG = 'qa-scenarios.v1.json';
    public const string TEST_CASES = 'qa-test-cases.v1.json';

    /**
     * @param string $json a JSON document (objects must stay objects, so pass the encoded text)
     */
    public static function valid(string $schema, string $json, string $message = ''): void
    {
        $errors = self::errors($schema, $json);
        Assert::assertSame([], $errors, $message . ' ' . json_encode($errors, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<string, mixed> JSON pointer → messages; empty when valid
     */
    public static function errors(string $schema, string $json): array
    {
        $path = __DIR__ . '/../../resources/schema/' . $schema;
        $definition = json_decode((string) file_get_contents($path));
        $validator = new Validator();
        $validator->setMaxErrors(20);
        $result = $validator->validate(json_decode($json), $definition);

        $error = $result->error();

        return null === $error ? [] : (new ErrorFormatter())->format($error);
    }
}
