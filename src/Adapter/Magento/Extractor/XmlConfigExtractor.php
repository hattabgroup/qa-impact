<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Adapter\Magento\Area;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Php\ParseIssue;

/**
 * Base for Magento XML configuration readers: safe parsing (no network, no external entities),
 * line numbers, and the area taken from the file's location. Readers record raw declarations;
 * merging across modules and areas happens later, per snapshot.
 *
 * Reimplemented from Magento's public documentation; no Magento code or XSD is copied.
 */
abstract class XmlConfigExtractor implements FileExtractor
{
    /** File name inside etc/, e.g. "di.xml" */
    abstract protected function fileName(): string;

    /** Short name for the extractor id, e.g. "di" */
    abstract protected function kind(): string;

    abstract protected function version(): string;

    /** Whether etc/<area>/<file> is meaningful for this file type. */
    abstract protected function areaScoped(): bool;

    /**
     * @return list<ConfigFact>
     */
    abstract protected function read(\DOMElement $root, string $area): array;

    final public function id(): string
    {
        return 'magento-' . $this->kind() . '@' . $this->version();
    }

    public function supports(string $path): bool
    {
        return null !== $this->areaOf($path);
    }

    /** The area a file of this type declares things for, judged from its path; null when the path is not such a file. */
    protected function areaOf(string $path): ?string
    {
        return Area::ofConfigFile($path, $this->fileName(), $this->areaScoped());
    }

    final public function extract(string $content, string $commit, string $path): FileFacts
    {
        $area = $this->areaOf($path) ?? Area::GLOBAL;
        if ('' === trim($content)) {
            return FileFacts::failed([new ParseIssue('Empty XML file.', 1)]);
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new \DOMDocument();
            $loaded = $dom->loadXML($content, \LIBXML_NONET | \LIBXML_BIGLINES);
            $errors = array_values(array_filter(libxml_get_errors(), static fn(\LibXMLError $e): bool => \LIBXML_ERR_WARNING !== $e->level));
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || [] !== $errors || null === $dom->documentElement) {
            $issues = array_map(static fn(\LibXMLError $e): ParseIssue => new ParseIssue(trim($e->message), max(1, $e->line)), $errors);

            return FileFacts::failed([] !== $issues ? $issues : [new ParseIssue('Not a well-formed XML document.', 1)]);
        }

        return new FileFacts(config: $this->read($dom->documentElement, $area));
    }

    /**
     * @return list<\DOMElement>
     */
    protected static function children(\DOMElement $parent, string $name): array
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && $name === $child->localName) {
                $children[] = $child;
            }
        }

        return $children;
    }

    protected static function attribute(\DOMElement $element, string $name): string
    {
        return trim($element->getAttribute($name));
    }

    /** Class names are written with or without a leading backslash. */
    protected static function className(string $name): string
    {
        return ltrim(trim($name), '\\');
    }

    /** XML booleans as Magento reads them. Null when the attribute is absent. */
    protected static function boolean(\DOMElement $element, string $name): ?bool
    {
        if (!$element->hasAttribute($name)) {
            return null;
        }

        return \in_array(strtolower(trim($element->getAttribute($name))), ['true', '1'], true);
    }

    protected static function line(\DOMElement $element): int
    {
        return max(1, $element->getLineNo());
    }
}
