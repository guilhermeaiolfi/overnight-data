# Documentation Index

Docs describe how the code works **today**. They are not a support contract or stability guarantee — see [`../UPGRADE.md`](../UPGRADE.md).

The files linked below are the current reference material.

## Getting started

- [`quickstart.md`](./quickstart.md): First end-to-end walkthrough using definitions, mapping, bound queries, and relation loading.
- [`../CHANGELOG.md`](../CHANGELOG.md): Release history.
- [`../UPGRADE.md`](../UPGRADE.md): What docs mean, upgrade expectations, no compatibility promise.

## Overview

- [`read-write.md`](./read-write.md): What must happen on reads and writes, then where it currently lives (class and file pointers). The steps are the design; class layout can change.

## Architecture

Folder convention: [`architecture/README.md`](./architecture/README.md). Living how-it-works docs are [`read-write.md`](./read-write.md) plus the Query and ORM sections below.

Accepted lasting choices (rationale + consequences):

- [`architecture/decisions/0001-database-adapter-boundary.md`](./architecture/decisions/0001-database-adapter-boundary.md): Database adapter boundary and compilation target.
- [`architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md`](./architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md): Fetch (`LoadBranch`) vs path (`RepresentationSchema`); living detail in [`orm/representation-schema.md`](./orm/representation-schema.md).

Open designs (not done until accepted and built). Closed proposals live under [`architecture/proposals/archive/`](./architecture/proposals/archive/).

- [`architecture/proposals/0001-representation-schema-as-reusable-model.md`](./architecture/proposals/0001-representation-schema-as-reusable-model.md): Reusable shape / `query($schema)` reopen — schema model landed; reopen and `projection()` memoization remain.

## Definitions

- [`definition-api.md`](./definition-api.md): Canonical registry storage, naming rules, export, restoration, and the public definition wrappers.
- [`definition-extension-guide.md`](./definition-extension-guide.md): Extension points and the storage rules custom definition nodes must follow to round-trip through the registry.

## Mapper

- [`mapper-runtime-guide.md`](./mapper-runtime-guide.md): Mapper runtime concepts, runtime registration, recursive conversion flow, and the canonical reference for field types, representations, codecs, and the `ConversionGateway`.
- [`recursive-mapping-behavior.md`](./recursive-mapping-behavior.md): Recursive branch traversal, resolver precedence, and how mixed source and target structures are mapped.

## Query

- [`query/query-model.md`](./query/query-model.md): Root query construction, field and relation references, selections, result export, joins, and query inspection.
- [`query/expressions-and-conditions.md`](./query/expressions-and-conditions.md): Expressions, aliases, aggregates, semantic operations, and condition construction.
- [`query/grouping-ordering-pagination.md`](./query/grouping-ordering-pagination.md): Grouping, `HAVING`, sorting, and limit/offset pagination.
- [`query/bound-execution.md`](./query/bound-execution.md): Bound execution, result modes, detachment, and the data runtime.
- [`query/relation-loading.md`](./query/relation-loading.md): Structured relation selection, nested result shaping, loader-owned execution decisions, and current execution limits.

## ORM

- [`orm/foundation.md`](./orm/foundation.md): ORM foundation concepts, record-state persistence model, representation lineage, sync conflicts, and relation state.
- [`orm/persistence.md`](./orm/persistence.md): Scalar ORM persistence pipeline, command planning, affected-row validation, SQL command execution, generated primary-key merge, and write-side limits.
- [`orm/representation-schema.md`](./orm/representation-schema.md): Canonical place + provenance spec (path-as-index, Public/Implicit, expressions, assemble); flat adoption and sync boundaries.
- [`orm/writable-select-query-projections.md`](./orm/writable-select-query-projections.md): Writable `SelectQuery` projection provenance, flattened related-field updates, relation intent from queried objects, `identify()`, and current projection boundaries.
- [`orm/session-save-api.md`](./orm/session-save-api.md): `update` / `create` / `detach` / `sync` / `flush`, `SelectQuery::projection()`, nested and flat intents, and `RepresentationIntentStore`.

## Repository & Behaviors

- [`repository.md`](./repository.md): Standalone `RepositoryManager::fromRuntime()`, `CollectionReader`, `CollectionWriter`, source-aware `QueryScopePlanner`, `WriteGraph`, `FlushHooks`, `WriteValidatorInterface`, and current limitations.
- [`behaviors.md`](./behaviors.md): Built-in behaviors (`Timestamps`, `Blameable`, `SoftDeletes` + `SoftDeletePermission`, `TenantScoped`, `Slug`, `Auditable`), standalone `BuiltinBehaviors` wiring, offline builds, and optional `Slug` capabilities.
