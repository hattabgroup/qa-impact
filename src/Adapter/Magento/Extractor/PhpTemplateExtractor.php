<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;

/**
 * Templates a block class sets in PHP, read statically. Facts `php_template`, with the class as subject:
 *
 *   name ""         `protected $_template = 'Vendor_Module::path.phtml';` (data kind "property"). A
 *                   `$_template` declared without a string default records value "": it stops a
 *                   parent's default from applying to this class.
 *   name = method   `->setTemplate('…')` or `$this->_template = '…'` with a string literal inside that
 *                   method (data kind "method"; data this: whether it sets the class's own template).
 *
 * Only files that mention `_template` or `setTemplate` are parsed. Parse errors are left to the PHP
 * extractor, which runs on the same file.
 */
final class PhpTemplateExtractor implements FileExtractor
{
    private readonly Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

    public function id(): string
    {
        return 'magento-php-template@1';
    }

    public function supports(string $path): bool
    {
        return 'php' === strtolower(pathinfo($path, \PATHINFO_EXTENSION));
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        if (false === stripos($content, '_template') && false === stripos($content, 'settemplate')) {
            return new FileFacts();
        }
        $errors = new Collecting();
        $ast = $this->parser->parse($content, $errors);
        if (null === $ast || $errors->hasErrors()) {
            return new FileFacts();
        }
        $collector = new class extends NodeVisitorAbstract {
            /** @var list<ConfigFact> */
            public array $facts = [];

            private ?string $class = null;

            private ?string $method = null;

            /** @var list<array{?string, ?string}> enclosing class and method of each class being visited */
            private array $outer = [];

            public function enterNode(Node $node): null
            {
                if ($node instanceof Stmt\Class_) {
                    $this->outer[] = [$this->class, $this->method];
                    $this->class = null === $node->namespacedName ? null : $node->namespacedName->toString();
                    $this->method = null;
                } elseif ($node instanceof Stmt\ClassMethod) {
                    $this->method = $node->name->toString();
                } elseif (null === $this->class) {
                    return null;
                } elseif ($node instanceof Stmt\Property && null === $this->method) {
                    foreach ($node->props as $property) {
                        if ('_template' === $property->name->toString()) {
                            $value = $property->default instanceof String_ ? $property->default->value : '';
                            $this->facts[] = new ConfigFact('php_template', 'global', $this->class, '', $value, ['kind' => 'property'], $property->getStartLine());
                        }
                    }
                } elseif (null !== $this->method && $node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier
                    && 'settemplate' === $node->name->toLowerString() && isset($node->args[0]) && $node->args[0] instanceof Node\Arg && $node->args[0]->value instanceof String_) {
                    $this->method($node->args[0]->value->value, self::isThis($node->var), $node->getStartLine());
                } elseif (null !== $this->method && $node instanceof Expr\Assign && $node->var instanceof Expr\PropertyFetch && self::isThis($node->var->var)
                    && $node->var->name instanceof Node\Identifier && '_template' === $node->var->name->toString() && $node->expr instanceof String_) {
                    $this->method($node->expr->value, true, $node->getStartLine());
                }

                return null;
            }

            public function leaveNode(Node $node): null
            {
                if ($node instanceof Stmt\Class_) {
                    [$this->class, $this->method] = array_pop($this->outer) ?? [null, null];
                } elseif ($node instanceof Stmt\ClassMethod) {
                    $this->method = null;
                }

                return null;
            }

            private function method(string $template, bool $this_, int $line): void
            {
                if ('' !== trim($template)) {
                    \assert(null !== $this->class && null !== $this->method);
                    $this->facts[] = new ConfigFact('php_template', 'global', $this->class, $this->method, trim($template), ['kind' => 'method', 'this' => $this_], $line);
                }
            }

            private static function isThis(Expr $expr): bool
            {
                return $expr instanceof Expr\Variable && 'this' === $expr->name;
            }
        };
        (new NodeTraverser(new NameResolver(), $collector))->traverse($ast);

        return new FileFacts(config: $collector->facts);
    }
}
