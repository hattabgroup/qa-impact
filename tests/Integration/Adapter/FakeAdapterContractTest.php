<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Tests\Support\AdapterContractTestCase;
use QaImpact\Tests\Support\FakeAdapter;
use QaImpact\Tests\Support\TempGitRepo;

/** The reference adapter passes the contract, so the suite asks nothing Magento-specific. */
#[RequiresPhpExtension('pdo_sqlite')]
final class FakeAdapterContractTest extends AdapterContractTestCase
{
    protected function adapter(): FrameworkAdapter
    {
        return FakeAdapter::reference();
    }

    protected function project(): TempGitRepo
    {
        $repo = FakeAdapter::writeProject(TempGitRepo::create());
        $repo->commit('v1');

        return $repo;
    }
}
