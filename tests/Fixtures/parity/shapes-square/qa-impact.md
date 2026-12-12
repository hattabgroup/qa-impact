# QA Impact — eef86c0..3baa39e (explicit)

**Status: COMPLETE** · 0 scenario(s) to run · 4 entry point(s) without a scenario · 4 entry point(s) reached · 2 changed symbol(s) · qa-impact @QA_IMPACT_VERSION@

> No scenario catalog is configured (`scenarios.catalogs`), so every reached entry point is listed under "Entry points without a scenario" with a question for QA.

## Scenarios to run (0)

No catalog scenario matches this change.

## Entry points without a scenario (4)

The change reaches these entry points and no catalog scenario names them. For each one, the question for QA is: **No scenario covers this entry point. Which scenario should verify it, and what is the expected outcome and its approved source?** The answer becomes a new or extended scenario.

### cron (4)

- <a id="q:ep:cron:new_square"></a>cron `new_square` — proven, 2 hop(s) · [evidence](#ep:cron:new_square)
  `Square::__construct()` changed (body changed, `app/code/Acme/Shapes/Model/Square.php:7`) and cron `new_square` reaches it in 2 hop(s), proven evidence, through its handler `NewSquare::execute()`.
- <a id="q:ep:cron:shape_area"></a>cron `shape_area` — inferred, 3 hop(s) · [evidence](#ep:cron:shape_area)
  `Square::area()` changed (body changed, `app/code/Acme/Shapes/Model/Square.php:12`) and cron `shape_area` reaches it in 3 hop(s), inferred evidence, through its handler `ShapeArea::execute()`.
- <a id="q:ep:cron:square_area"></a>cron `square_area` — inferred, 2 hop(s) · [evidence](#ep:cron:square_area)
  `Square::area()` changed (body changed, `app/code/Acme/Shapes/Model/Square.php:12`) and cron `square_area` reaches it in 2 hop(s), inferred evidence, through its handler `SquareArea::execute()`.
- <a id="q:ep:cron:square_describe"></a>cron `square_describe` — inferred, 4 hop(s) · [evidence](#ep:cron:square_describe)
  `Square::area()` changed (body changed, `app/code/Acme/Shapes/Model/Square.php:12`) and cron `square_describe` reaches it in 4 hop(s), inferred evidence, through its handler `SquareDescribe::execute()`.

## What changed

### Changed symbols (2)

| Change | Symbol | Location |
|---|---|---|
| body changed | <a id="sym:Acme\Shapes\Model\Square::__construct()"></a>`Acme\Shapes\Model\Square::__construct()` | `app/code/Acme/Shapes/Model/Square.php:7` |
| body changed | <a id="sym:Acme\Shapes\Model\Square::area()"></a>`Acme\Shapes\Model\Square::area()` | `app/code/Acme/Shapes/Model/Square.php:12` |

## Evidence: entry points reached (4)

The shortest path from each entry point down to the changed code. Every step cites the file and line that create it.

<details><summary><a id="ep:cron:new_square"></a>cron <code>new_square</code> · proven · 2 hop(s) · Acme_Shapes</summary>

1. cron → `NewSquare::execute()` — declared [crontab], proven — `app/code/Acme/Shapes/etc/crontab.xml:9`
2. `NewSquare::execute()` → `Square::__construct()` — new, proven — `app/code/Acme/Shapes/Cron/NewSquare.php:9`

</details>

<details><summary><a id="ep:cron:shape_area"></a>cron <code>shape_area</code> · inferred · 3 hop(s) · Acme_Shapes</summary>

1. cron → `ShapeArea::execute()` — declared [crontab], proven — `app/code/Acme/Shapes/etc/crontab.xml:5`
2. `ShapeArea::execute()` → `Shape::area()` — call, inferred — `app/code/Acme/Shapes/Cron/ShapeArea.php:13` (property $shape)
3. `Shape::area()` → `Square::area()` — extends, inferred — `app/code/Acme/Shapes/Model/Square.php:5`

</details>

<details><summary><a id="ep:cron:square_area"></a>cron <code>square_area</code> · inferred · 2 hop(s) · Acme_Shapes</summary>

1. cron → `SquareArea::execute()` — declared [crontab], proven — `app/code/Acme/Shapes/etc/crontab.xml:4`
2. `SquareArea::execute()` → `Square::area()` — call, inferred — `app/code/Acme/Shapes/Cron/SquareArea.php:13` (property $shape)

</details>

<details><summary><a id="ep:cron:square_describe"></a>cron <code>square_describe</code> · inferred · 4 hop(s) · Acme_Shapes</summary>

1. cron → `SquareDescribe::execute()` — declared [crontab], proven — `app/code/Acme/Shapes/etc/crontab.xml:7`
2. `SquareDescribe::execute()` → `Square::describe()` — call, inferred — `app/code/Acme/Shapes/Cron/SquareDescribe.php:13` (property $shape)
3. `Square::describe()` → `Shape::area()` — call, inferred — `app/code/Acme/Shapes/Model/Shape.php:21` ($this is a Acme\Shapes\Model\Square, which inherits describe() from Acme\Shapes\Model\Shape)
4. `Shape::area()` → `Square::area()` — extends, inferred — `app/code/Acme/Shapes/Model/Square.php:5`

</details>

## Affected modules (1)

- **With a reached entry point (1):** Acme_Shapes

## Coverage

Changed files 1 (1 php) · seeds 2 · unresolved on traced paths 0 · possible caller sites 0 · vendor: base none, head none

Catalog scenarios 0 · matched 0 · entry points without a scenario 4 · linked tests 0
