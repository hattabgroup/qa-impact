<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use QaImpact\Index\Extraction\ConfigFact;
use QaImpact\Index\Extraction\FileExtractor;
use QaImpact\Index\Extraction\FileFacts;

/**
 * registration.php: `ComponentRegistrar::register(ComponentRegistrar::MODULE, 'Vendor_Module', __DIR__)`,
 * read statically (never executed). Records the component type, name and root directory.
 * Parse errors are left to the PHP extractor, which runs on the same file.
 */
final class RegistrationExtractor implements FileExtractor
{
    private const array TYPES = ['module', 'theme', 'library', 'language', 'setup'];

    private readonly Parser $parser;

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

    public function id(): string
    {
        return 'magento-registration@1';
    }

    public function supports(string $path): bool
    {
        return 'registration.php' === basename($path);
    }

    public function extract(string $content, string $commit, string $path): FileFacts
    {
        $errors = new Collecting();
        $ast = $this->parser->parse($content, $errors);
        if (null === $ast || $errors->hasErrors()) {
            return new FileFacts();
        }
        $ast = (new NodeTraverser(new NameResolver()))->traverse($ast);
        $directory = \dirname($path);

        $facts = [];
        foreach ((new NodeFinder())->findInstanceOf($ast, Expr\StaticCall::class) as $call) {
            if (!$call->class instanceof Node\Name || !$call->name instanceof Node\Identifier
                || 'register' !== $call->name->toLowerString()
                || 'magento\framework\component\componentregistrar' !== strtolower($call->class->toString())) {
                continue;
            }
            $args = $call->getArgs();
            $type = self::componentType($args[0]->value ?? null);
            $name = ($args[1] ?? null)?->value;
            if (null === $type || !$name instanceof Node\Scalar\String_) {
                continue;
            }
            $root = self::root($args[2]->value ?? null, $directory);
            $facts[] = new ConfigFact('registration', 'global', $name->value, '', $type, ['root' => $root], $call->getStartLine());
        }

        return new FileFacts(config: $facts);
    }

    private static function componentType(?Expr $expr): ?string
    {
        $type = match (true) {
            $expr instanceof Expr\ClassConstFetch && $expr->name instanceof Node\Identifier => strtolower($expr->name->toString()),
            $expr instanceof Node\Scalar\String_ => strtolower($expr->value),
            default => null,
        };

        return \in_array($type, self::TYPES, true) ? $type : null;
    }

    /**
     * `__DIR__` → the file's directory; `__DIR__ . '/src'` → that subdirectory. Null when computed otherwise.
     */
    private static function root(?Expr $expr, string $directory): ?string
    {
        if ($expr instanceof Node\Scalar\MagicConst\Dir) {
            return $directory;
        }
        if ($expr instanceof Expr\BinaryOp\Concat && $expr->left instanceof Node\Scalar\MagicConst\Dir && $expr->right instanceof Node\Scalar\String_) {
            $suffix = trim($expr->right->value, '/');

            return '' === $suffix ? $directory : $directory . '/' . $suffix;
        }

        return null;
    }
}
