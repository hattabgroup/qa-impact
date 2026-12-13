<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Extractor;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Php\Ast\PhpAst;

/**
 * Artisan commands: classes that name a command (`$signature`, `$name`, `#[AsCommand]`), whether
 * or not they extend Illuminate\Console\Command (the derivation checks the hierarchy), and
 * `Artisan::command()` closures. See LaravelFacts::COMMAND.
 *
 * @internal
 */
final class CommandCollector extends NodeVisitorAbstract
{
    private const string AS_COMMAND = 'symfony\component\console\attribute\ascommand';
    private const array ARTISAN = ['artisan', 'illuminate\support\facades\artisan'];

    /** @var list<ConfigFact> */
    public array $facts = [];

    /**
     * The command name in a signature, as Laravel's console Parser reads it: up to the first space.
     */
    public static function nameOf(string $signature): string
    {
        return 1 === preg_match('/[^\s]+/', $signature, $m) ? $m[0] : '';
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Stmt\Class_ && null !== $node->namespacedName) {
            $this->commandClass($node, $node->namespacedName->toString());
        } elseif ($node instanceof Expr\StaticCall && !$node->isFirstClassCallable() && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier
            && 'command' === $node->name->toLowerString() && \in_array(strtolower($node->class->toString()), self::ARTISAN, true)) {
            $this->closureCommand($node);
        }

        return null;
    }

    /**
     * Laravel's Command takes `$signature` first, then `$name`, then the name of `#[AsCommand]`
     * (Symfony's default name). A class that names none is not a command (an abstract base, say).
     */
    private function commandClass(Stmt\Class_ $class, string $name): void
    {
        $sources = [];
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                $key = $prop->name->toLowerString();
                if (('signature' === $key || 'name' === $key) && null !== $prop->default && !$property->isStatic()) {
                    $sources[$key] = [Values::string($prop->default), $prop->getStartLine()];
                }
            }
        }
        foreach ($class->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (self::AS_COMMAND === strtolower($attribute->name->toString())) {
                    $value = Values::string(Values::arg($attribute->args, 0, 'name')?->value);
                    // `name|alias`; a leading `|` hides the command.
                    $parts = null === $value ? [] : array_values(array_filter(explode('|', $value), static fn(string $p): bool => '' !== $p));
                    $sources['attribute'] = [null === $value ? null : ($parts[0] ?? ''), $attribute->getStartLine()];
                }
            }
        }
        foreach (['signature', 'name', 'attribute'] as $source) {
            if (!isset($sources[$source])) {
                continue;
            }
            [$value, $line] = $sources[$source];
            $command = null === $value ? '' : ('signature' === $source ? self::nameOf($value) : trim($value));
            $this->facts[] = new ConfigFact(LaravelFacts::COMMAND, '*', $name, $command, 'signature' === $source ? (string) $value : $command, array_filter([
                'source' => $source,
                'extends' => $class->extends?->toString(),
                'abstract' => $class->isAbstract() ?: null,
                'name_dynamic' => null === $value || '' === $command ?: null,
            ], static fn(mixed $v): bool => null !== $v), $line);

            return;
        }
    }

    /** `Artisan::command('mail:send {user}', function (string $user) { … })` */
    private function closureCommand(Expr\StaticCall $call): void
    {
        $args = Values::args($call);
        $signature = Values::string(Values::arg($args, 0, 'signature')?->value);
        $callback = Values::arg($args, 1, 'callback')?->value;
        $symbol = $callback instanceof Expr\Closure || $callback instanceof Expr\ArrowFunction ? PhpAst::closureName($callback) : null;
        $command = null === $signature ? '' : self::nameOf($signature);
        $this->facts[] = new ConfigFact(LaravelFacts::COMMAND, '*', null === $symbol ? '' : (string) $symbol, $command, (string) $signature, array_filter([
            'source' => 'closure',
            'name_dynamic' => '' === $command ?: null,
        ], static fn(mixed $v): bool => null !== $v), $call->getStartLine());
    }
}
