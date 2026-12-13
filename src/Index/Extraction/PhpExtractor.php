<?php

declare(strict_types=1);

namespace QaImpact\Index\Extraction;

use QaImpact\Php\PhpFileAnalyzer;
use QaImpact\Php\PhpFiles;

final class PhpExtractor implements FileExtractor
{
    public function __construct(
        private readonly PhpFiles $files = new PhpFiles(),
        private readonly PhpFileAnalyzer $analyzer = new PhpFileAnalyzer(),
    ) {}

    public function id(): string
    {
        return 'php@' . PhpFileAnalyzer::VERSION . $this->analyzer->features->suffix();
    }

    public function supports(string $path): bool
    {
        return $this->files->isPhp($path);
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        return FileFacts::fromPhp($this->analyzer->analyze($content, $commit, $path));
    }
}
