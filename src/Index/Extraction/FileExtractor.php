<?php

declare(strict_types=1);

namespace QaImpact\Index\Extraction;

/**
 * Extracts facts from one file's content. Extractors are pure: the same content and path always
 * give the same facts, which is what lets the index store them once per (content, path, extractor).
 */
interface FileExtractor
{
    /** Identity and version, e.g. "magento-di@1". Bumping the version re-extracts every matching file. */
    public function id(): string;

    public function supports(string $path): bool;

    /**
     * @param string $commit revision the content was read from
     * @param string $path   repository-relative path
     */
    public function extract(string $content, string $commit, string $path): FileFacts;
}
