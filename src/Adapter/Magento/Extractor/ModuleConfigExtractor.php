<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;

/**
 * app/etc/config.php: the `modules` list in load order (Magento writes it already sorted by module
 * sequence) with each module's enabled flag. Read statically, never executed.
 */
final class ModuleConfigExtractor implements FileExtractor
{
    public const string PATH = 'app/etc/config.php';

    private readonly Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

    public function id(): string
    {
        return 'magento-config@1';
    }

    public function supports(string $path): bool
    {
        return self::PATH === $path;
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        $errors = new Collecting();
        $ast = $this->parser->parse($content, $errors) ?? [];
        $modules = null;
        foreach ($ast as $statement) {
            if ($statement instanceof Stmt\Return_ && $statement->expr instanceof Expr\Array_) {
                foreach ($statement->expr->items as $item) {
                    if ($item->key instanceof Node\Scalar\String_ && 'modules' === $item->key->value && $item->value instanceof Expr\Array_) {
                        $modules = $item->value;
                    }
                }
            }
        }

        // A marker so derivation can tell "config.php without a readable module list" from "no config.php".
        $facts = [new ConfigFact('module_config', 'global', self::PATH, '', null === $modules || $errors->hasErrors() ? 'unreadable' : 'ok', [], 1)];
        if (null === $modules || $errors->hasErrors()) {
            return new FileFacts(config: $facts);
        }

        $position = 0;
        foreach ($modules->items as $item) {
            if (!$item->key instanceof Node\Scalar\String_) {
                continue;
            }
            $enabled = match (true) {
                $item->value instanceof Node\Scalar\Int_ => 0 !== $item->value->value,
                $item->value instanceof Expr\ConstFetch => 'true' === $item->value->name->toLowerString(),
                default => true,
            };
            $facts[] = new ConfigFact('module_status', 'global', $item->key->value, '', $enabled ? '1' : '0', ['position' => $position++], $item->getStartLine());
        }

        return new FileFacts(config: $facts);
    }
}
