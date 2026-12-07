# acme-shop: a synthetic project to try QA Impact on

`build.sh` creates a small Magento-shaped Git repository. It has four modules and no Magento code. Every build gives the same commits, so your report can be compared with the expected one exactly.

```
examples/acme-shop/build.sh /tmp/acme
qa-impact analyze --repo=/tmp/acme --base=v1 --head=v2 --out=/tmp/out      # exit code 0
```

`v2` changes the body of `PriceCalculator::calculate()`. The report (see [expected/qa-impact.md](expected/qa-impact.md)) has:

- **1 scenario to run:** `CART-001` from the catalog `qa/cart.yml`. It names the REST route `POST /V1/acme/cart/items`, which reaches the change through two di.xml preferences.
- **3 entry points without a scenario**, each with a question for QA:
  - the SOAP operation for the same service (Magento serves every `webapi.xml` service over SOAP too);
  - the storefront controller `acme_cart/index/add`;
  - the cron job `acme_sales_reprice`.
- **1 possible caller it could not prove:** `Notifier::priceChanged()` calls `calculate()` on a parameter without a type.

The cron job `acme_reports_daily` doesn't use the calculator, so it isn't in the report.

## Checking your result

The `run` and `tool` sections differ between runs and versions. Everything else must match:

```
diff <(jq -S 'del(.run, .tool)' /tmp/out/qa-impact.json) <(jq -S 'del(.run, .tool)' /tmp/acme/expected/qa-impact.json)
```

No output means your result matches. `tests/Integration/Examples/AcmeShopExampleTest.php` runs the same check in the tool's CI.

## Updating the expected report

When a change to QA Impact changes this report on purpose, regenerate it from the repository root and commit it together with the change:

```
rm -rf /tmp/acme && examples/acme-shop/build.sh /tmp/acme
SOURCE_DATE_EPOCH=1768208400 bin/qa-impact analyze --repo=/tmp/acme --base=v1 --head=v2 --out=examples/acme-shop/expected
```

`SOURCE_DATE_EPOCH` is the date of `v2`, so the report's date doesn't change.
