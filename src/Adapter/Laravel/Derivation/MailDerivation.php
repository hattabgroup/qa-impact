<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Laravel\Derivation;

use QaImpact\Index\Derived\DerivedEdge;
use QaImpact\Index\Derived\DerivedFacts;
use QaImpact\Index\SnapshotView;
use QaImpact\Model\Strength;
use QaImpact\Php\SymbolId;

/**
 * Mail and notifications (v0.2 stage L5.5): `mail_notification` edges from the code that creates a
 * mailable or a notification (`new InvoicePaid($invoice)`) to the methods Laravel calls to build
 * it: a mailable's `build()`, `envelope()`, `content()`, `attachments()` and `headers()`; a
 * notification's `via()` and `to*()` (`toMail()`, `toArray()` …). Inferred: the object is created
 * to be sent (`Mail::to()->send()`, `$user->notify()`, `Notification::send()`), which is not read.
 * Each method is the class's own, declared or inherited. Calls under tests/ are left out.
 */
final class MailDerivation
{
    public const string KIND = 'mail_notification';
    private const string MAILABLE = 'illuminate\mail\mailable';
    private const string NOTIFICATION = 'illuminate\notifications\notification';
    private const array MAILABLE_METHODS = ['build', 'envelope', 'content', 'attachments', 'headers'];
    private const string TESTS = 'tests/';

    public static function derive(SnapshotView $view, ClassChain $chain): DerivedFacts
    {
        $sites = [];
        foreach ($chain->subclassesOf([self::MAILABLE => true, self::NOTIFICATION => true]) as $key => $class) {
            $methods = self::methods($view, $chain, $class, $chain->extends($key, self::MAILABLE));
            if ([] !== $methods) {
                $sites[SymbolId::method($class, '__construct')->key] = [$class, $methods];
            }
        }

        $edges = [];
        foreach ([] === $sites ? [] : $view->edgesTo(['new'], array_keys($sites)) as $new) {
            if (str_starts_with($new['path'], self::TESTS)) {
                continue;
            }
            [$class, $methods] = $sites[$new['dst_key']];
            foreach ($methods as $method) {
                $edges[$new['src_key'] . "\0" . $method->key] ??= new DerivedEdge(SymbolId::fromStored($new['src_key'], $new['src_display']), $method, self::KIND, Strength::Inferred, 'new ' . $class, '*', $new['path'], $new['line']);
            }
        }
        ksort($edges, \SORT_STRING);

        return new DerivedFacts(array_values($edges), [], [], []);
    }

    /**
     * The build methods the class declares or inherits from the project's own base classes.
     *
     * @return list<SymbolId>
     */
    private static function methods(SnapshotView $view, ClassChain $chain, string $class, bool $mailable): array
    {
        $names = [];
        foreach ($chain->ancestry($class) as $link) {
            foreach ($view->symbolsWithPrefix(strtolower($link) . '::', ['method']) as $symbol) {
                $name = substr($symbol['display'], (int) strrpos($symbol['display'], '::') + 2, -2);
                $builds = $mailable ? \in_array(strtolower($name), self::MAILABLE_METHODS, true) : 'via' === strtolower($name) || 1 === preg_match('/^to[A-Z]/', $name);
                if ($builds) {
                    $names[strtolower($name)] ??= $name;
                }
            }
        }
        ksort($names);

        return array_values(array_map(static fn(string $name): SymbolId => SymbolId::method($class, $name), $names));
    }
}
