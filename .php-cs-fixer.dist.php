<?php

declare(strict_types=1);

$finder = (new PhpCsFixer\Finder())
    // bin/qa-impact is excluded on purpose: it must stay parseable by PHP < 8.3 to print a clear version error.
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    // The Laravel fixtures are an application's source as written (Blade templates included), not the tool's code.
    ->exclude('Fixtures/laravel');

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS' => true,
        // Migration rules must target the lowest supported PHP (8.3); 8.4-only syntax would break 8.3.
        '@PHP83Migration' => true,
        'declare_strict_types' => true,
        'native_function_invocation' => ['include' => ['@compiler_optimized'], 'scope' => 'namespaced'],
        'no_unused_imports' => true,
        'ordered_imports' => true,
    ])
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/.php-cs-fixer.cache');
