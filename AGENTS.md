# Agent Guidance — Overnight Data (`ON\Data`)

Standalone PHP 8.3+ data-layer library (`guilhermeaiolfi/overnight-data`, `ON\Database` and the PSR-11 container interfaces) covering metadata definitions, value conversion and mapping, database-independent query modeling, relation loading, policies, behaviors, and ORM persistence.

## Design & API Standards

Expressive developer experience backed by a small, composable core. Working code and green tests are the minimum bar, not the goal.

- **Question the core model first:** Whenever a bug fix or feature pushes toward another special case, narrow helper, flag, or multi-step cleanup workaround, stop and ask: *"Why does the core model make all of these special cases necessary in the first place?"* Fix the underlying abstraction instead of stacking local patches.
- **Architectural limitations are bugs:** Report the limitation, a concrete example, and the affected contract as soon as you find it, and fix the underlying design within scope. Never ship a workaround without explicit user approval; record any approved workaround in the relevant developer guide with its rationale, affected code, and removal condition. Report unfinished architectural goals even when tests pass.
- **Consistent `get*` getter naming:** Use the `get*` prefix for getters across the codebase (e.g. `getCommands()`, `getOutcomes()`, `getRecordAliases()`, `getValues()`) instead of mixing `get*` in some modules with bare noun readers in others.
- **Composable primitives over method proliferation:** Avoid narrow, single-purpose methods for every query or lifecycle variation (e.g. proliferating `findUnique()` / `findMatchingUnique()` / `findBy()` / `effectiveRecords()`, slicing helpers like `preparePendingCommands()`, or 4–5-word lifecycle methods like `flushReadyCoverageMarks()`, `clearStagedState()`, `seedCommittedRelationBaselines()`, `rebindPendingAliases()`, `releaseReservations()`). When multiple methods look nearly alike or names grow long, design a flexible, composable primitive (filterable collections, query/criteria objects, `ConditionList`, atomic scoped state) covering current and future needs.
- **Domain objects own their behavior:** Place behavior on the owning domain or value object (`Collection`, `Key`, `Record`, `ConditionList`) rather than scattering procedural helper bags (e.g. `ORM/Support/functions.php` wrappers like `collectionPrimaryKey()`) or raw-array translators (like `identityWhere()`).
- **Clean extension contracts:** Developer-facing extension points (`RelationPlannerInterface`, `LoaderInterface`, hooks) must express only domain intent — never leak internal core mechanics (provisional alias resolution like `canonical()`, manual `$mutation->contribution()` / `->realizes()` tagging, or intra-round coverage-mark wiring) onto extension authors.
- **Clean design over legacy shims:** This package has no SemVer compatibility promise. Fix flawed abstractions and names directly instead of preserving backward-compatibility hacks.
- **Finish the migration:** When replacing an implementation, inventory its callers and branches first, migrate each one, delete superseded code, and report any remaining paths with the reason each remains. Test observable behavior across entry points rather than private helpers, source strings, or internal caches.

Before wrapping up, audit your diff for API ergonomics, naming consistency, core simplicity, and module boundaries — not just correctness.

## Architecture & Boundaries

- **Core invariant:** `Record` owns database truth in logical fields and canonical `StorageRepresentation` scalars. `RecordRepresentation` owns the materialized PHP view and edit baseline of one occurrence. `Mapper` converts individual values and `ORM` persists them.
- **Dependency direction:** `Query` and `ORM` consume `Schema`, `Record`, and `Mapper`. `ORM` may consume `Query` result contracts; `Query` integrates with `ORM` only through `Query`-owned interfaces. `Mapper` and `Schema` must not depend on `Query` or `ORM`. `Record` must not depend on `Mapper`, `Query`, `ORM`, or concrete `Schema` nodes. `Support` stays free of caller-specific vocabulary, policy, and exceptions.
- **Layer invariants:**
  - `Mapper` owns mapped PHP property discovery, mapping attributes, shallow reads, type checks, conversion, and in-place assignment. Keep `ConversionGateway::to()` generic. Normalize raw `ON\Data\Database\DatabaseRepresentation` values to `StorageRepresentation` using the runtime gateway and field definition. Only a different database codec requires conversion on the way back. Direct `ON\Database` callers keep raw rows.
  - `Record` fields, internal keys, indexes, relation endpoints, resolved assignments, commands, and outcomes use only finite `int|float|string|bool|null` values. Missing fields differ from SQL null. Compare strictly with `===` and use `ValueRef::equals()` for unresolved dependencies. Convert public PHP inputs once. Keep aliases, DTOs, computation evaluation, gateways, and ORM policy outside records.
  - Materialize selected PHP fields and pure computations once per occurrence in `Query\Result\RecordRepresentation` alongside source records, expressions and relation slices. Keep mutable objects isolated across occurrences. Compare replacements with that immutable observation. Keep ignored DTO membership in the session tracker. Convert replacements to canonical storage values before deciding which fields to persist.
  - `ORM` keeps one attachment mechanism across writable queries, adoption, manual loads, and created objects after commit — verify all four when changing it.
- **Extract behaviors from the core:** If public hooks can fully implement a feature, implement it as a behavior outside the ORM core. Apply this rule to existing code as well as new features. When the library provides the feature, ship it as a built-in behavior under `Behavior/` and preserve its existing activation rules. Remove the corresponding core branches. Built-ins must use the same public hooks as application behaviors. If a hook is insufficient, identify the missing lifecycle capability and design it around domain intent.
- **Keep builds independent of runtime services:** Static `define()` and `validate()` receive `Definitions`, a nullable `Collection` and plain options. Register collection defaults with `CollectionHook::Define` so later collections participate. Use constructor injection for runtime dependencies. Accept PSR-11 containers at runtime and provide a standalone default.
- **One behavior API:** Subscribe public instance methods with `#[On(...)]` for read and write hooks. Keep the two-argument subject and scope contract. The container owns service lifetimes. Store operation state in shared hook metadata and read options from the current scope.
- **Relation-agnostic core:** Core `Query`, `Schema`, `ORM`, and `Database` layers should stay agnostic of concrete relation types — avoid `instanceof` checks or type-specific branches for concrete relations in core classes (prefer capability interfaces where needed). Relation-specific read and write behavior belongs in each relation's definition, its `LoaderInterface`, and its `RelationPlannerInterface`, so adding a new relation type requires zero core changes.
- **Logical fields vs. physical columns:** Everything above the database boundary — domain inputs, records, keys, indexes, coverage, plans, commands, outcomes, hooks, and authorization — uses logical field names exclusively. Physical column names belong only to definition metadata, explicitly physical SQL expressions (including translated predicates), and `Database/` translation/execution. Translate once each way at that boundary, keep name mapping separate from value conversion, and never guess namespaces, accept column fallbacks, forward unknown fields, or retain undeclared wildcard columns.
- **Column ownership:** Each physical column maps to one logical field per collection; reject duplicate mappings during build and cache restoration. Use projection aliases for alternate names, resolve writes and permissions against the underlying field, reject conflicting assignments before storage conversion, and exercise renamed fields, overlapping field/column names, and writable projection aliases in boundary tests.
- **SQL dialect boundary:** Keep ORM execution and translation driver-independent. Delegate connections, dialect capabilities, DML compilation, and result normalization to `ON\Database`.

## Module Map

Namespaces: `ON\Data\` (`src/`), `Tests\ON\Data\` (`tests/`), `Benchmarks\ON\Data\` (`benchmarks/`).

- `Definition/` — canonical `Registry`, `DefinitionNode`, collection/view/field/relation definitions, and definition plugins.
- `Mapper/` — value conversion, mapped PHP property access, and recursive mapping.
- `Schema/` — representation paths, provenance, and computation contracts.
- `Query/` — query modeling, execution planning, relation loading, result representations, and result export.
- `Record/` — canonical logical fields, identity, indexes, coverage, value references, and atomic state changes.
- `ORM/` — managed attachment, edit baselines, synchronization, persistence planning, flush, and reconciliation.
- `Database/` — logical query translation, schema integration, and `SqlRuntimeFactory`.
- `Behavior/` — built-in write/query behaviors (timestamps, soft deletes, tenancy, blameable, slugs, auditing) and behavior resolution.
- `Operation/` — operation contexts, actions, query scope planning, and read-operation authorization/execution.
- `Policy/` — collection authorization policies, resolution, and gate enforcement.
- `Support/` — shared internal technical primitives (service resolution).
- Root: `DataRuntime.php`, `DataRuntimeProvider.php`, `Key.php`.

## Checkpoints & Hygiene

- **Checkpoints:** At the end of each functional step, review `git diff`, run `composer check` (never finish PHP changes with a failing check), and commit interdependent code and tests together locally while excluding unrelated changes. Report the commit hash and verification results; leave push, PR, and merge for explicit requests.
- **Code style:** `declare(strict_types=1);` in all PHP files. Enforced by `.php-cs-fixer.php`: tabs for indentation, LF line endings, alphabetically ordered imports, no unused imports, and imported short names (including in PHPDoc `@see`/type tags — avoid `\ON\Data\...` FQCNs).
- **Docs:** Start with [the documentation index](docs/README.md). Keep guides focused on current developer usage and in sync when changing behavior or notable APIs.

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
