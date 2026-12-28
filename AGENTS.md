# Agent Guidance — Overnight Data (`ON\Data`)

Standalone PHP 8.3+ data-layer library (`guilhermeaiolfi/overnight-data`, ON\Database as its sole runtime package) covering metadata definitions, value conversion and mapping, database-independent query modeling, relation loading, and ORM persistence.

## Design Philosophy & Craft

This library aims for a beautiful developer experience: expressive APIs backed by a robust, composable core. Working code and green tests are the minimum bar, not the goal.

- **API & DX first:** Keep public surfaces intuitive, consistent, and free of leaky internals or bolted-on flags.
- **Core over patches:** Solve problems by extending or composing core abstractions rather than adding edge-case workarounds.
- **Architectural limitations are bugs.** Report the limitation, a concrete example and the affected contract as soon as you find it. Fix the underlying design within scope. A workaround requires explicit user approval before implementation. Record each approved workaround in the relevant developer guide with the rationale, affected code, and conditions for removing it. Report any unfinished architectural goals even when the public API works and tests pass.
- **Right code, right place:** Put every class, method, and helper where its responsibility truly belongs, with crisp separation of concerns across layers.
- **Intentional naming & structure:** Use clear, domain-accurate, consistent names and refactor awkward seams instead of working around them.
- **Clean design over legacy shims:** This package does not offer a SemVer compatibility promise. Prefer fixing flawed abstractions or names directly over preserving backward-compatibility hacks.
- **Finish the migration:** When replacing an implementation, inventory its callers and branches first. Migrate each one, delete the superseded code and report any remaining paths with the reason each still exists. Test observable behavior across entry points. Avoid tests that require specific helpers, source strings or private caches.

Before wrapping up, audit your changes for API ergonomics, naming, structure, and module boundaries—not just correctness.

## Architecture & Module Boundaries

- **Namespaces:** `ON\Data\` (`src/`), `Tests\ON\Data\` (`tests/`), `Benchmarks\ON\Data\` (`benchmarks/`).
- **Core invariant:** Persistence truth is the **record**, not the PHP object (`database/query → record meaning → representation` on reads; `representation → sync → record state → flush → database` on writes). Keep representation shapes, query compilation, record state, and SQL execution cleanly separated.
- **Representation ownership:** Mapper owns mapped PHP property discovery, mapping attributes, shallow reads, type checks, conversion and in-place assignment. Extend Mapper for missing mapping operations. Keep arbitrary PHP value snapshots and defensive copying independent of mapping semantics.
- **Record boundary:** Record owns canonical logical fields, identity, indexes, coverage and weak context bindings. Context-free reads access canonical fields only. Contextual reads delegate exclusively to `RecordContextInterface`. Keep projection paths, computation evaluation, mapped objects, loader scratch state and ORM policy outside Record. Record must not depend on Mapper, Query, ORM or concrete Schema nodes.
- **Projection ownership:** Schema defines paths, provenance and computation contracts. Query selects paths, owns loader state and implements projection contexts. ORM owns managed attachment, edit baselines, synchronization and confirmed publication. Replace immutable context bindings through RecordStore for atomic rollback. Keep one attachment mechanism for writable queries, adoption, manual loads and created objects after commit. Verify all four when changing it.
- **Dependency direction:** Query and ORM consume Schema, Record and Mapper. ORM may consume Query result contracts. Query integrates with ORM through Query-owned interfaces. Mapper and Schema must not depend on Query or ORM. Keep shared technical primitives free of caller-specific vocabulary, policy and exceptions.
- **Relation-agnostic core:** Core Query, Schema, ORM, and Database layers must stay agnostic of concrete relation types. Relation-specific read and write behavior belongs exclusively in each relation's definition, its `LoaderInterface`, and its `RelationPlannerInterface` — never via `instanceof` checks or type-specific branches in core classes. Adding a new relation type should only require implementing those three pieces, with zero core changes.
- **Logical fields and physical columns:** Public domain inputs, records, keys, indexes, coverage, change sets, relation plans, ORM commands, outcomes, hooks, authorization, provisional values and publication use logical fields exclusively. Physical names belong to definition metadata, explicitly physical SQL expressions (including translated predicates) and database translation/execution. Translate each way once at that boundary. Keep name mapping separate from value conversion. Never guess a name's namespace, accept column fallbacks or forward unknown fields. Keep only declared fields from wildcard results.
- **Column ownership** Each column maps to one logical field per collection. Reject duplicate mappings during build and cache restoration. Use projection aliases for alternate names. Resolve writes and permissions against the underlying field and reject conflicting assignments before storage conversion. Exercise renamed fields, overlapping field and column names, and writable projection aliases in boundary tests.
- **SQL dialect boundary** Keep ORM execution and translation independent of drivers. Use ON\Database for connections, dialect capabilities, DML compilation and result normalization.
- **Module map (`src/`):**
  - `Definition/` — canonical `Registry`, collection/view/field/relation definitions, and definition plugins.
  - `Mapper/` — value conversion, mapped PHP property access and recursive mapping.
  - `Schema/` — representation paths, provenance and computation contracts.
  - `Query/` — query modeling, execution planning, relation loading, projection contexts and result export.
  - `Record/` — canonical logical fields, identity, indexes, coverage, value references, weak context bindings and atomic state changes.
  - `ORM/` — managed attachment, edit baselines, synchronization, persistence planning, flush and reconciliation.
  - `Database/` — logical query translation, schema integration and `SqlRuntimeFactory`. ON\Database owns connections, dialects and physical query execution.
  - `Support/` — shared internal technical primitives, including bounded structural value operations.
  - Root: `DataRuntime.php`, `Key.php`.
- **Docs:** Start with [the documentation index](docs/README.md). Keep guides focused on current developer usage.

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
- Keep living docs under `docs/` in sync when changing behavior or notable APIs.
