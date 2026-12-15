<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use QaImpact\Change\ChangeStatus;
use QaImpact\Support\Json;

final class JsonTest extends TestCase
{
    /**
     * Json::encode used to normalise through json_decode(json_encode($data)), which held the
     * encoded document and a decoded copy at once. The output must stay byte-identical.
     */
    #[DataProvider('documents')]
    public function testEncodesLikeTheEncodeDecodeRoundTrip(mixed $data): void
    {
        self::assertSame(self::roundTrip($data), Json::encode($data));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function documents(): iterable
    {
        $serializable = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['b' => [1, 2], 'a' => new \ArrayObject(), 'nested' => new class implements \JsonSerializable {
                    public function jsonSerialize(): mixed
                    {
                        return [3 => 'sparse', 4 => 'keys'];
                    }
                }];
            }
        };
        $public = new class {
            public string $visible = 'yes';
            /** @var list<string> */
            public array $empty = [];
            private string $hidden = 'no';

            public function hidden(): string
            {
                return $this->hidden;
            }
        };

        yield 'scalars' => [['int' => 1, 'float' => 1.0, 'tiny' => 0.1, 'negative zero' => -0.0, 'big' => 1e25, 'true' => true, 'null' => null, 'string' => 'a/b "c" ü €']];
        yield 'empty object and list stay distinct' => [['object' => (object) [], 'list' => [], 'nested' => ['x' => (object) ['y' => []]]]];
        yield 'lists of scalars stay on one line' => [['ranges' => [[1, 2], [3, 4]], 'tags' => ['a', null, 2.5]]];
        yield 'non-list arrays are objects' => [[1 => 'a', 2 => 'b', 'z' => [0 => 'x', 2 => 'y']]];
        yield 'json serializable and enums' => [['value' => $serializable, 'status' => ChangeStatus::Renamed, 'statuses' => [ChangeStatus::Added, ChangeStatus::Deleted]]];
        yield 'public properties only' => [['object' => $public]];
        yield 'invalid utf-8 is substituted' => [['bad' => "a\xB1b", "k\xB1" => 'v']];
        yield 'top-level list' => [[['a' => 1], ['a' => 2]]];
        yield 'top-level scalar' => ['text'];

        foreach (glob(\dirname(__DIR__, 2) . '/Fixtures/parity/*/qa-impact.json') ?: [] as $path) {
            $decoded = json_decode((string) file_get_contents($path), false, 512, \JSON_THROW_ON_ERROR);
            yield 'fixture ' . basename(\dirname($path)) => [$decoded];
        }
    }

    public function testRefusesWhatJsonEncodeRefuses(): void
    {
        $this->expectException(\JsonException::class);

        Json::encode(['value' => \NAN]);
    }

    /** The previous implementation, as the reference. */
    private static function roundTrip(mixed $data): string
    {
        $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR;
        $normalised = json_decode(json_encode($data, $flags), false, 512, \JSON_THROW_ON_ERROR);

        return Json::encode($normalised);
    }
}
