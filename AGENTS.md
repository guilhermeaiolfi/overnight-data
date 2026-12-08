# Agent Guidance — Overnight Data (`ON\Data`)

Standalone PHP 8.3+ data-layer library (`guilhermeaiolfi/overnight-data`, zero runtime Composer dependencies) covering metadata definitions, value conversion and mapping, database-independent query modeling, relation loading, and ORM persistence.

## Design Philosophy & Craft

This library aims for a beautiful developer experience: expressive APIs backed by a robust, composable core. Working code and green tests are the minimum bar, not the goal.

- **API & DX first:** Keep public surfaces intuitive, consistent, and free of leaky internals or bolted-on flags.
- **Core over patches:** Solve problems by extending or composing core abstractions rather than adding edge-case workarounds.
- **Right code, right place:** Put every class, method, and helper where its responsibility truly belongs, with crisp separation of concerns across layers.
- **Intentional naming & structure:** Use clear, domain-accurate, consistent names and refactor awkward seams instead of working around them.
- **Clean design over legacy shims:** This package does not offer a SemVer compatibility promise (`UPGRADE.md`). Prefer fixing flawed abstractions or names directly over preserving backward-compatibility hacks.

Before wrapping up, audit your changes for API ergonomics, naming, structure, and module boundaries—not just correctness.

## Architecture & Module Boundaries

- **Namespaces:** `ON\Data\` (`src/`), `Tests\ON\Data\` (`tests/`), `Benchmarks\ON\Data\` (`benchmarks/`).
- **Core invariant:** Persistence truth is the **record**, not the PHP object (`database/query → record meaning → representation` on reads; `representation → sync → record state → flush → database` on writes). Keep representation shapes, query compilation, record state, and SQL execution cleanly separated.
- **Relation-agnostic core:** Core Query, Schema, ORM, and Database layers must stay agnostic of concrete relation types. Relation-specific read and write behavior belongs exclusively in each relation's definition, its `LoaderInterface`, and its `RelationPersistencePlannerInterface` — never via `instanceof` checks or type-specific branches in core classes. Adding a new relation type should only require implementing those three pieces, with zero core changes.
- **SQL dialect boundary:** Keep `SqlCommandExecutor`, SQL compilers, and higher layers independent of concrete dialects and database-family checks. Dialects supply engine-specific SQL, capabilities, and result normalization through `DialectInterface`. Executors run statements through the connection adapter and own error translation. Select dialects in `DialectFactory` and keep driver-specific connection behavior in the connection adapter.
- **Module map (`src/`):**
  - `Definition/` — canonical `Registry`, collection/view/field/relation definitions, and definition plugins.
  - `Mapper/` — value conversion (`ConversionGateway`, field types, representations, codecs) and recursive mapping runtime (`MapperManager`).
  - `Schema/` — `RepresentationSchema` (path + provenance model shared across Query and ORM).
  - `Query/` — database-independent `SelectQuery`, expressions, conditions, relation selection/loading, and result export.
  - `ORM/` — `Session`, `RecordState`, representation adoption/sync, relation persistence planning, and flush orchestration.
  - `Database/` — `ConnectionInterface`, PDO adapter, direct SQL compilation, and `SqlRuntimeFactory`.
  - `Support/` — small shared internal helpers (`DefinitionNode`, `Dot`).
  - Root: `DataRuntime.php`, `Key.php`.
- **Docs:** Start with [`docs/read-write.md`](docs/read-write.md) (read/write pipeline invariants) and [`docs/README.md`](docs/README.md) (living docs index). Living docs + current code win over archived proposals or ADRs under `docs/architecture/`.

## Commands

```bash
# Full CI check (PHPUnit + PHPStan + PHP-CS-Fixer dry-run)
composer check

# Individual checks
composer test
composer analyse
composer check-style
composer fix-style
composer validate --strict

# Targeted PHPUnit runs
php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml.dist tests/Path/ToTest.php
php vendor/phpunit/phpunit/phpunit --configuration phpunit.xml.dist --filter=testMethodName

# Targeted PHP-CS-Fixer run on touched files
php vendor/friendsofphp/php-cs-fixer/php-cs-fixer fix --config=.php-cs-fixer.php --path-mode=override -- path/to/File.php

# Mapping benchmarks (when changing hot paths)
composer bench:mapping
```

## Code Style & Hygiene

- PHP 8.3+, `declare(strict_types=1);` in all PHP files, zero runtime Composer dependencies.
- Enforced by `.php-cs-fixer.php`: tabs for indentation, LF line endings, alphabetically ordered imports, no unused imports, and imported short names (including in PHPDoc `@see`/type tags — avoid `\ON\Data\...` FQCNs).
- Never finish with failing `composer check` (`test`, `analyse`, `check-style`).
- Keep living docs under `docs/` and `UPGRADE.md` in sync when changing behavior or notable APIs.
