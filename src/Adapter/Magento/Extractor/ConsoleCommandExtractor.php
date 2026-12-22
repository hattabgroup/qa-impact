<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;
use QaImpact\Php\Ast\PhpAst;

/**
 * The name a Symfony console command class gives itself, read statically. Fact `console_command`,
 * subject the class, value the name, data source:
 *
 *   attribute   `#[AsCommand(name: 'x')]` (or its first argument)
 *   property    `protected static $defaultName = 'x';`
 *   method      `$this->setName('x')` (or a constant of the class), in configure() first
 *
 * Which classes are commands is di.xml's business (Magento's CommandListInterface); this only names
 * them. Only files that mention one of the three are parsed. Parse errors are left to the PHP
 * extractor.
 */
final class ConsoleCommandExtractor implements FileExtractor
{
    public const string FACT = 'console_command';

    public function id(): string
    {
        return 'magento-console-command@1';
    }

    public function supports(string $path): bool
    {
        return 'php' === strtolower(pathinfo($path, \PATHINFO_EXTENSION));
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        if (false === stripos($content, 'setname') && false === stripos($content, 'defaultname') && false === stripos($content, 'ascommand')) {
            return new FileFacts();
        }
        $ast = PhpAst::parse($content, $path);
        if (!$ast->ok()) {
            return new FileFacts();
        }
        $collector = new class extends NodeVisitorAbstract {
            private const string AS_COMMAND = 'symfony\component\console\attribute\ascommand';

            /** @var list<ConfigFact> */
            public array $facts = [];

            public function enterNode(Node $node): null
            {
                if ($node instanceof Stmt\Class_ && null !== $node->namespacedName) {
                    $fact = self::nameOf($node, $node->namespacedName->toString());
                    if (null !== $fact) {
                        $this->facts[] = $fact;
                    }
                }

                return null;
            }

            private static function nameOf(Stmt\Class_ $class, string $name): ?ConfigFact
            {
                $constants = [];
                foreach ($class->getConstants() as $group) {
                    foreach ($group->consts as $const) {
                        if ($const->value instanceof String_) {
                            $constants[strtolower($const->name->toString())] = $const->value->value;
                        }
                    }
                }
                $found = [];
                foreach ($class->attrGroups as $group) {
                    foreach ($group->attrs as $attribute) {
                        $attributeName = strtolower(ltrim($attribute->name->toString(), '\\'));
                        if (self::AS_COMMAND === $attributeName) {
                            foreach ($attribute->args as $i => $arg) {
                                if ((null === $arg->name && 0 === $i) || 'name' === $arg->name?->toString()) {
                                    $found['attribute'] ??= [self::string($arg->value, $constants), $attribute->getStartLine()];
                                }
                            }
                        }
                    }
                }
                foreach ($class->getProperties() as $property) {
                    foreach ($property->props as $prop) {
                        if ('defaultname' === $prop->name->toLowerString() && $property->isStatic() && null !== $prop->default) {
                            $found['property'] ??= [self::string($prop->default, $constants), $prop->getStartLine()];
                        }
                    }
                }
                foreach ($class->getMethods() as $method) {
                    $calls = (new NodeFinder())->find($method->stmts ?? [], static fn(Node $n): bool => $n instanceof Expr\MethodCall && $n->name instanceof Node\Identifier
                        && 'setname' === $n->name->toLowerString() && self::isThis($n->var) && isset($n->args[0]) && $n->args[0] instanceof Node\Arg);
                    foreach ($calls as $call) {
                        \assert($call instanceof Expr\MethodCall && $call->args[0] instanceof Node\Arg);
                        $key = 'configure' === $method->name->toLowerString() ? 'configure' : 'method';
                        $found[$key] ??= [self::string($call->args[0]->value, $constants), $call->getStartLine()];
                    }
                }
                foreach (['attribute' => 'attribute', 'property' => 'property', 'configure' => 'method', 'method' => 'method'] as $key => $source) {
                    if (isset($found[$key]) && null !== $found[$key][0] && '' !== trim($found[$key][0])) {
                        // `name|alias`: the first name.
                        $command = explode('|', trim($found[$key][0]))[0];
                        if ('' !== $command) {
                            return new ConfigFact(ConsoleCommandExtractor::FACT, 'global', $name, '', $command, ['source' => $source], $found[$key][1]);
                        }
                    }
                }

                return null;
            }

            /** @param array<string, string> $constants */
            private static function string(Expr $expr, array $constants): ?string
            {
                if ($expr instanceof String_) {
                    return $expr->value;
                }
                if ($expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name && \in_array($expr->class->toLowerString(), ['self', 'static'], true)
                    && $expr->name instanceof Node\Identifier) {
                    return $constants[$expr->name->toLowerString()] ?? null;
                }

                return null;
            }

            private static function isThis(Expr $expr): bool
            {
                return $expr instanceof Expr\Variable && 'this' === $expr->name;
            }
        };
        (new NodeTraverser($collector))->traverse($ast->stmts);

        return new FileFacts(config: $collector->facts);
    }
}
