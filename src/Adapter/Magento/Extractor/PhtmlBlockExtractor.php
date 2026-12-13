<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Php\Ast\PhpAst;

/**
 * Blocks a template creates in its PHP code, read statically. Facts `phtml_block`, with the block
 * class as subject:
 *
 *   `$block->getLayout()->createBlock(\Vendor\Module\Block\Widget\Dob::class)`   value ""
 *   `...->createBlock('Vendor\Module\Block\X')->setTemplate('Vendor_Module::x.phtml')`   value = the template
 *
 * Only a class written as `X::class` or as a string literal is read, and only a setTemplate()
 * chained on the createBlock() call itself. Only templates that mention `createBlock` are parsed;
 * a template PHP cannot parse yields no facts.
 */
final class PhtmlBlockExtractor implements FileExtractor
{
    public function id(): string
    {
        return 'magento-phtml-block@1';
    }

    public function supports(string $path): bool
    {
        return 'phtml' === strtolower(pathinfo($path, \PATHINFO_EXTENSION));
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        if (false === stripos($content, 'createblock')) {
            return new FileFacts();
        }
        $ast = PhpAst::parse($content, $path);
        if (!$ast->ok()) {
            return new FileFacts();
        }
        $collector = new class extends NodeVisitorAbstract {
            /** @var list<ConfigFact> */
            public array $facts = [];

            /** @var array<int, string> createBlock() call (object id) → template set on it */
            private array $templates = [];

            public function enterNode(Node $node): null
            {
                if (!$node instanceof Expr\MethodCall || !$node->name instanceof Node\Identifier) {
                    return null;
                }
                $name = $node->name->toLowerString();
                if ('settemplate' === $name) {
                    $template = self::literal($node);
                    // The outer call is visited first: remember the template for the createBlock() below it.
                    for ($inner = $node->var; null !== $template && $inner instanceof Expr\MethodCall; $inner = $inner->var) {
                        if ($inner->name instanceof Node\Identifier && 'createblock' === $inner->name->toLowerString()) {
                            $this->templates[spl_object_id($inner)] ??= $template;
                            break;
                        }
                    }
                } elseif ('createblock' === $name) {
                    $class = self::blockClass($node);
                    if (null !== $class) {
                        $template = $this->templates[spl_object_id($node)] ?? '';
                        // The line of `createBlock`, not of the start of a multi-line chain.
                        $this->facts[] = new ConfigFact('phtml_block', 'global', $class, '', $template, [], $node->name->getStartLine());
                    }
                }

                return null;
            }

            private static function literal(Expr\MethodCall $call): ?string
            {
                $arg = $call->args[0] ?? null;
                if ($arg instanceof Node\Arg && $arg->value instanceof String_ && '' !== trim($arg->value->value)) {
                    return trim($arg->value->value);
                }

                return null;
            }

            private static function blockClass(Expr\MethodCall $call): ?string
            {
                $arg = $call->args[0] ?? null;
                if (!$arg instanceof Node\Arg) {
                    return null;
                }
                $value = $arg->value;
                if ($value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name
                    && $value->name instanceof Node\Identifier && 'class' === $value->name->toLowerString()) {
                    $class = $value->class->toString();
                } elseif ($value instanceof String_) {
                    $class = ltrim(trim($value->value), '\\');
                } else {
                    return null;
                }

                return 1 === preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/', $class) ? $class : null;
            }
        };
        // PhpAst resolved the names first: the collector reads a call's arguments before a shared traversal would resolve them.
        (new NodeTraverser($collector))->traverse($ast->stmts);

        return new FileFacts(config: $collector->facts);
    }
}
