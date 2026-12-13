<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\Laravel\LaravelAdapter;
use QaImpact\Tests\Support\AdapterContractTestCase;
use QaImpact\Tests\Support\LaravelSkeleton;
use QaImpact\Tests\Support\TempGitRepo;

#[RequiresPhpExtension('pdo_sqlite')]
final class LaravelAdapterContractTest extends AdapterContractTestCase
{
    protected function adapter(): FrameworkAdapter
    {
        return new LaravelAdapter();
    }

    protected function project(): TempGitRepo
    {
        $repo = LaravelSkeleton::modern();
        $repo->commit('v1');

        return $repo;
    }
}
