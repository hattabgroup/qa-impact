<?php

declare(strict_types=1);

namespace QaImpact\Index\Extraction;

use QaImpact\Php\PhpFileAnalyzer;

final class PhpExtractor implements FileExtractor
{
    public function __construct(private readonly PhpFileAnalyzer $analyzer = new PhpFileAnalyzer()) {}

    public function id(): string
    {
        return 'php@' . PhpFileAnalyzer::VERSION;
    }

    public function supports(string $path): bool
    {
        return 'php' === strtolower(pathinfo($path, \PATHINFO_EXTENSION));
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        return FileFacts::fromPhp($this->analyzer->analyze($content, $commit, $path));
    }
}
