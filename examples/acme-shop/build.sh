#!/usr/bin/env bash
# Builds "acme-shop", a small synthetic Magento-shaped Git repository to try QA Impact on.
# It contains no Magento code. The commits are deterministic: every build has the same SHAs.
#
#   examples/acme-shop/build.sh /tmp/acme
#   qa-impact analyze --repo=/tmp/acme --base=v1 --head=v2 --out=/tmp/out
#
# v1 → v2 changes the body of Acme\Pricing\Model\PriceCalculator::calculate(). QA Impact traces it to:
#   REST POST /V1/acme/cart/items     covered by the scenario CART-001 in qa/cart.yml
#   SOAP CartItemManagementInterface  no scenario: Magento serves every webapi.xml service over SOAP too
#   frontend acme_cart/index/add      no scenario
#   cron acme_sales_reprice           no scenario
# and reports one call it cannot prove (Acme\Cart\Model\Notifier: an untyped $calculator).
# The cron job acme_reports_daily does not use the calculator and is not listed.
#
# The commit after v2 adds expected/: the report QA Impact produces for v1..v2 (see README.md).
set -euo pipefail

usage="usage: $0 <new directory>"
target=${1:?$usage}
if [ -e "$target" ] && [ -n "$(ls -A "$target" 2>/dev/null)" ]; then
  echo "$target exists and is not empty" >&2
  exit 2
fi
here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "$target"
cd "$target"

export GIT_AUTHOR_NAME="Acme Shop" GIT_AUTHOR_EMAIL="shop@example.com"
export GIT_COMMITTER_NAME="Acme Shop" GIT_COMMITTER_EMAIL="shop@example.com"
export GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null
g() { git -c init.defaultBranch=main -c commit.gpgSign=false -c tag.gpgSign=false -c core.autocrlf=false -c core.fileMode=true "$@"; }
commit() { # commit <date> <message>
  g add -A
  GIT_AUTHOR_DATE="$1" GIT_COMMITTER_DATE="$1" g commit -q -m "$2"
}
file() { # file <path>, contents from stdin
  mkdir -p "$(dirname "$1")"
  cat > "$1"
  chmod 0644 "$1"
}
registration() { # registration <module>
  file "app/code/${1/_//}/registration.php" <<PHP
<?php

use Magento\\Framework\\Component\\ComponentRegistrar;

ComponentRegistrar::register(ComponentRegistrar::MODULE, '$1', __DIR__);
PHP
}
module() { # module <module> [module it loads after]
  local sequence=""
  if [ -n "${2:-}" ]; then sequence=$'\n        <sequence>\n            <module name="'"$2"$'"/>\n        </sequence>\n    '; fi
  file "app/code/${1/_//}/etc/module.xml" <<XML
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:Module/etc/module.xsd">
    <module name="$1">$sequence</module>
</config>
XML
}
crontab() { # crontab <module> <job> <class>
  file "app/code/${1/_//}/etc/crontab.xml" <<XML
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Cron:etc/crontab.xsd">
    <group id="default">
        <job name="$2" instance="$3" method="execute">
            <schedule>0 * * * *</schedule>
        </job>
    </group>
</config>
XML
}

g init -q

# --- The project ---------------------------------------------------------------------------------
file composer.json <<'JSON'
{
    "name": "acme/shop",
    "description": "A synthetic Magento-shaped project for trying QA Impact",
    "license": "MIT"
}
JSON
file vendor/autoload.php <<'PHP'
<?php
PHP
file app/etc/config.php <<'PHP'
<?php
return [
    'modules' => [
        'Acme_Pricing' => 1,
        'Acme_Cart' => 1,
        'Acme_Sales' => 1,
        'Acme_Reports' => 1,
    ],
];
PHP
file qa-impact.yml <<'YAML'
scenarios:
  catalogs: [qa/cart.yml]
YAML
file qa/cart.yml <<'YAML'
version: 1
scenarios:
  - id: CART-001
    title: A customer adds a product to the cart through the API
    owner: team-cart
    priority: critical
    entry_points:
      - rest: "POST /V1/acme/cart/items"
    steps:
      - "Call POST /V1/acme/cart/items with the SKU of a simple product"
      - "Read the cart"
    expected:
      - outcome: "The cart has the product at its calculated price"
        source: { type: qa-lead, ref: "acme-shop example" }
YAML
file README.md <<'MD'
# acme-shop

A small synthetic Magento-shaped project for trying [QA Impact](https://github.com/hattabgroup/qa-impact). It contains no Magento code.

```
qa-impact analyze --repo=. --base=v1 --head=v2
```

`expected/` holds the report for `v1..v2`.
MD

# --- Acme_Pricing: the code that changes in v2 ---------------------------------------------------
registration Acme_Pricing
module Acme_Pricing
file app/code/Acme/Pricing/Api/PriceCalculatorInterface.php <<'PHP'
<?php

namespace Acme\Pricing\Api;

interface PriceCalculatorInterface
{
    public function calculate(string $sku, int $quantity): int;
}
PHP
file app/code/Acme/Pricing/Model/PriceCalculator.php <<'PHP'
<?php

namespace Acme\Pricing\Model;

use Acme\Pricing\Api\PriceCalculatorInterface;

class PriceCalculator implements PriceCalculatorInterface
{
    /** Prices are in cents. */
    public function calculate(string $sku, int $quantity): int
    {
        return 1000 * $quantity;
    }
}
PHP
file app/code/Acme/Pricing/etc/di.xml <<'XML'
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
    <preference for="Acme\Pricing\Api\PriceCalculatorInterface" type="Acme\Pricing\Model\PriceCalculator"/>
</config>
XML

# --- Acme_Cart: a REST route and a storefront controller use the calculator ----------------------
registration Acme_Cart
module Acme_Cart Acme_Pricing
file app/code/Acme/Cart/Api/CartItemManagementInterface.php <<'PHP'
<?php

namespace Acme\Cart\Api;

interface CartItemManagementInterface
{
    /** Adds a product and returns the line total in cents. */
    public function add(string $sku, int $quantity): int;
}
PHP
file app/code/Acme/Cart/Model/CartItemManagement.php <<'PHP'
<?php

namespace Acme\Cart\Model;

use Acme\Cart\Api\CartItemManagementInterface;
use Acme\Pricing\Api\PriceCalculatorInterface;

class CartItemManagement implements CartItemManagementInterface
{
    public function __construct(private PriceCalculatorInterface $calculator)
    {
    }

    public function add(string $sku, int $quantity): int
    {
        return $this->calculator->calculate($sku, $quantity);
    }
}
PHP
file app/code/Acme/Cart/Model/Notifier.php <<'PHP'
<?php

namespace Acme\Cart\Model;

class Notifier
{
    /** $calculator has no type, so QA Impact cannot prove which calculate() this calls. */
    public function priceChanged($calculator, string $sku): string
    {
        return sprintf('%s now costs %d', $sku, $calculator->calculate($sku, 1));
    }
}
PHP
file app/code/Acme/Cart/Controller/Index/Add.php <<'PHP'
<?php

namespace Acme\Cart\Controller\Index;

use Acme\Cart\Model\CartItemManagement;

class Add
{
    public function __construct(private CartItemManagement $items)
    {
    }

    public function execute(): int
    {
        return $this->items->add('acme-mug', 1);
    }
}
PHP
file app/code/Acme/Cart/etc/di.xml <<'XML'
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:ObjectManager/etc/config.xsd">
    <preference for="Acme\Cart\Api\CartItemManagementInterface" type="Acme\Cart\Model\CartItemManagement"/>
</config>
XML
file app/code/Acme/Cart/etc/webapi.xml <<'XML'
<?xml version="1.0"?>
<routes xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:module:Magento_Webapi:etc/webapi.xsd">
    <route url="/V1/acme/cart/items" method="POST">
        <service class="Acme\Cart\Api\CartItemManagementInterface" method="add"/>
        <resources>
            <resource ref="anonymous"/>
        </resources>
    </route>
</routes>
XML
file app/code/Acme/Cart/etc/frontend/routes.xml <<'XML'
<?xml version="1.0"?>
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="urn:magento:framework:App/etc/routes.xsd">
    <router id="standard">
        <route id="acme_cart" frontName="acme_cart">
            <module name="Acme_Cart"/>
        </route>
    </router>
</config>
XML

# --- Acme_Sales: a cron job uses the calculator ---------------------------------------------------
registration Acme_Sales
module Acme_Sales Acme_Pricing
file app/code/Acme/Sales/Cron/Reprice.php <<'PHP'
<?php

namespace Acme\Sales\Cron;

use Acme\Pricing\Api\PriceCalculatorInterface;

class Reprice
{
    public function __construct(private PriceCalculatorInterface $calculator)
    {
    }

    public function execute(): void
    {
        $this->calculator->calculate('acme-mug', 1);
    }
}
PHP
crontab Acme_Sales acme_sales_reprice 'Acme\Sales\Cron\Reprice'

# --- Acme_Reports: a cron job that does not use the calculator ------------------------------------
registration Acme_Reports
module Acme_Reports
file app/code/Acme/Reports/Cron/Daily.php <<'PHP'
<?php

namespace Acme\Reports\Cron;

class Daily
{
    public function execute(): array
    {
        return ['orders' => 0];
    }
}
PHP
crontab Acme_Reports acme_reports_daily 'Acme\Reports\Cron\Daily'

commit "2026-01-05T09:00:00Z" "v1: cart, pricing, sales and reports modules"
g tag v1

# --- v2: a 10% discount from 10 items --------------------------------------------------------------
file app/code/Acme/Pricing/Model/PriceCalculator.php <<'PHP'
<?php

namespace Acme\Pricing\Model;

use Acme\Pricing\Api\PriceCalculatorInterface;

class PriceCalculator implements PriceCalculatorInterface
{
    /** Prices are in cents. */
    public function calculate(string $sku, int $quantity): int
    {
        $total = 1000 * $quantity;

        return $quantity >= 10 ? intdiv($total * 90, 100) : $total;
    }
}
PHP
commit "2026-01-12T09:00:00Z" "v2: 10% discount from 10 items"
g tag v2

# --- The expected report for v1..v2 ---------------------------------------------------------------
if [ -d "$here/expected" ]; then
  mkdir -p expected
  for f in "$here"/expected/*; do file "expected/$(basename "$f")" < "$f"; done
  commit "2026-01-12T09:30:00Z" "The expected QA Impact report for v1..v2"
fi

echo "Built $(pwd): v1 $(g rev-parse --short v1), v2 $(g rev-parse --short v2)"
