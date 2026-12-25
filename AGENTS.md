# Agent Guidance — Overnight Data (`ON\Data`)

Standalone PHP 8.3+ data-layer library (`guilhermeaiolfi/overnight-data`, ON\Database as its sole runtime package) covering metadata definitions, value conversion and mapping, database-independent query modeling, relation loading, and ORM persistence.

## Design Philosophy & Craft

This library aims for a beautiful developer experience: expressive APIs backed by a robust, composable core. Working code and green tests are the minimum bar, not the goal.

- **API & DX first:** Keep public surfaces intuitive, consistent, and free of leaky internals or bolted-on flags.
- **Core over patches:** Solve problems by extending or composing core abstractions rather than adding edge-case workarounds.
- **Architectural limitations are bugs.** Report the limitation, a concrete example and the affected contract as soon as you find it. Fix the underlying design within scope. A workaround requires explicit user approval before implementation. Record each approved workaround in the living architecture documentation with the rationale, affected code, and conditions for removing it. Report any unfinished architectural goals even when the public API works and tests pass.
- **Right code, right place:** Put every class, method, and helper where its responsibility truly belongs, with crisp separation of concerns across layers.
- **Intentional naming & structure:** Use clear, domain-accurate, consistent names and refactor awkward seams instead of working around them.
- **Clean design over legacy shims:** This package does not offer a SemVer compatibility promise (`UPGRADE.md`). Prefer fixing flawed abstractions or names directly over preserving backward-compatibility hacks.

Before wrapping up, audit your changes for API ergonomics, naming, structure, and module boundaries—not just correctness.

## Architecture & Module Boundaries

- **Namespaces:** `ON\Data\` (`src/`), `Tests\ON\Data\` (`tests/`), `Benchmarks\ON\Data\` (`benchmarks/`).
- **Core invariant:** Persistence truth is the **record**, not the PHP object (`database/query → record meaning → representation` on reads; `representation → sync → record state → flush → database` on writes). Keep representation shapes, query compilation, record state, and SQL execution cleanly separated.
- **Relation-agnostic core:** Core Query, Schema, ORM, and Database layers must stay agnostic of concrete relation types. Relation-specific read and write behavior belongs exclusively in each relation's definition, its `LoaderInterface`, and its `RelationPlannerInterface` — never via `instanceof` checks or type-specific branches in core classes. Adding a new relation type should only require implementing those three pieces, with zero core changes.
- **Logical fields and physical columns:** Public domain inputs, records, keys, indexes, coverage, change sets, relation plans, ORM commands, outcomes, hooks, authorization, provisional values and publication use logical fields exclusively. Physical names belong to definition metadata, explicitly physical SQL expressions (including translated predicates) and database translation/execution. Translate each way once at that boundary. Keep name mapping separate from value conversion. Never guess a name's namespace, accept column fallbacks or forward unknown fields. Keep only declared fields from wildcard results.
- **Shared columns:** Compare aliases in canonical PHP before storage conversion or any lossy collapse. Reject conflicting assignments. Aliases share one value and must have compatible conversion. Account for every alias in authorization, behavior guards and result decoding. Exercise renamed fields, overlapping field/column names and shared aliases in boundary tests.
- **SQL dialect boundary** Keep ORM execution and translation independent of drivers. Use ON\Database for connections, dialect capabilities, DML compilation and result normalization.
- **Module map (`src/`):**
  - `Definition/` — canonical `Registry`, collection/view/field/relation definitions, and definition plugins.
  - `Mapper/` — value conversion (`ConversionGateway`, field types, representations, codecs) and recursive mapping runtime (`MapperManager`).
  - `Schema/` — `RepresentationSchema` (path + provenance model shared across Query and ORM).
  - `Query/` — database-independent `SelectQuery`, expressions, conditions, relation selection/loading, and result export.
  - `Record/` — shared record identity, indexes, coverage and value references.
  - `ORM/` — `Persistence\Session`, representation adoption/sync, relation persistence planning, and flush orchestration.
  - `Database/` — logical query translation, schema integration and `SqlRuntimeFactory`. ON\Database owns connections, dialects and physical query execution.
  - `Support/` — small shared internal helpers (`DefinitionNode`, `Dot`).
  - Root: `DataRuntime.php`, `Key.php`.
- **Docs:** Start with [`docs/read-write.md`](docs/read-write.md) (read/write pipeline invariants) and [`docs/README.md`](docs/README.md) (living docs index). Living docs + current code win over archived proposals or ADRs under `docs/architecture/`.

## V2 migration checkpoints

On the V2 branch, review the diff and run `composer check` at the end of each functional step. Commit that step locally before starting the next one. Keep interdependent code and tests together, exclude unrelated changes, and report the commit hash and verification results. Leave push and merge for explicit requests.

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

- PHP 8.3+, `declare(strict_types=1);` in all PHP files, keep ON\Database as the sole runtime package dependency.
- Enforced by `.php-cs-fixer.php`: tabs for indentation, LF line endings, alphabetically ordered imports, no unused imports, and imported short names (including in PHPDoc `@see`/type tags — avoid `\ON\Data\...` FQCNs).
- Never finish with failing `composer check` (`test`, `analyse`, `check-style`).
- Keep living docs under `docs/` and `UPGRADE.md` in sync when changing behavior or notable APIs.
