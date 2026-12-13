<?php

declare(strict_types=1);

namespace QaImpact\Tests\Integration\Adapter;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use QaImpact\Adapter\FrameworkAdapter;
use QaImpact\Adapter\Magento\MagentoAdapter;
use QaImpact\Tests\Support\AcmeGreetingFixture;
use QaImpact\Tests\Support\AdapterContractTestCase;
use QaImpact\Tests\Support\TempGitRepo;

#[RequiresPhpExtension('pdo_sqlite')]
#[RequiresPhpExtension('dom')]
final class MagentoAdapterContractTest extends AdapterContractTestCase
{
    protected function adapter(): FrameworkAdapter
    {
        return new MagentoAdapter();
    }

    protected function project(): TempGitRepo
    {
        return AcmeGreetingFixture::create();
    }
}
