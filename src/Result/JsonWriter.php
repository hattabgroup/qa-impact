<?php

declare(strict_types=1);

namespace QaImpact\Result;

use QaImpact\Exception\InvalidInputException;
use QaImpact\Report\MarkdownRenderer;
use QaImpact\Support\Json;

/**
 * Writes the result document and the report rendered from it. The Markdown is rendered from the
 * decoded JSON only, never from in-memory objects, so the two can never disagree.
 */
final class JsonWriter
{
    public const string JSON_FILE = 'qa-impact.json';
    public const string MARKDOWN_FILE = 'qa-impact.md';

    public static function encode(AnalysisResult $result): string
    {
        return Json::encode($result->toArray());
    }

    /**
     * @return array{json: string, markdown: string} the written paths
     */
    public static function write(AnalysisResult $result, string $directory): array
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidInputException(\sprintf('Cannot create the output directory %s.', $directory));
        }
        $json = self::encode($result);
        $document = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($document));

        $paths = ['json' => rtrim($directory, '/') . '/' . self::JSON_FILE, 'markdown' => rtrim($directory, '/') . '/' . self::MARKDOWN_FILE];
        foreach ([$paths['json'] => $json, $paths['markdown'] => (new MarkdownRenderer())->render($document)] as $path => $content) {
            if (false === @file_put_contents($path, $content)) {
                throw new InvalidInputException(\sprintf('Cannot write %s.', $path));
            }
        }

        return $paths;
    }
}
