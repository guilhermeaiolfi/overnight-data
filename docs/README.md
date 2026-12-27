# Documentation Index

Docs describe how the code works **today**. They are not a support contract or stability guarantee — see [`../UPGRADE.md`](../UPGRADE.md).

Begin with the [V2 runtime](./orm/v2.md#public-runtime) for new writes. Pages marked **Legacy reference** describe retired APIs and remain available for migration research only.

## Getting started

- [`quickstart.md`](./quickstart.md): First end-to-end walkthrough using definitions, mapping, bound queries, and relation loading.
- [`../CHANGELOG.md`](../CHANGELOG.md): Release history.
- [`../UPGRADE.md`](../UPGRADE.md): What docs mean, upgrade expectations, no compatibility promise.

## Overview

- [V2 migration](./orm/v2.md) covers package setup, namespace boundaries, relationship inspection and remaining compatibility work.
- [V2 implementation audit](./v2-audit.md) tracks conflicting behavior, remaining duplicate implementations and the cases each replacement must preserve.

- [`read-write.md`](./read-write.md): What must happen on reads and writes, then where it currently lives (class and file pointers). The steps are the design; class layout can change.

## Architecture

Folder convention: [`architecture/README.md`](./architecture/README.md). Living how-it-works docs are [`read-write.md`](./read-write.md) plus the Query and ORM sections below.

Accepted lasting choices (rationale + consequences):

- [`architecture/decisions/0001-database-adapter-boundary.md`](./architecture/decisions/0001-database-adapter-boundary.md): Database adapter boundary and compilation target.
- [`architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md`](./architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md): Fetch (`LoadBranch`) vs path (`RepresentationSchema`); living detail in [`orm/representation-schema.md`](./orm/representation-schema.md).

Implementation notes and open design questions. Older proposals live under [`architecture/proposals/archive/`](./architecture/proposals/archive/).

- [Reusable representation schema](./architecture/proposals/0001-representation-schema-as-reusable-model.md) describes reopening and reuse of unchanged projections.
- [Representation nodes and their sources](./architecture/proposals/0004-representation-nodes-and-sources.md) covers item identity, structural sources, computed nodes and deferred destination paths.
- [Fetching and loading shared rows](./architecture/proposals/0005-fetching-and-loading-shared-rows.md) records the implemented design for [custom loaders](./query/relation-loading.md#custom-loaders), automatic row inheritance and validation of shared results.
- [Direct loading and RecordStore transactions](./architecture/proposals/0006-record-store-transactions.md) proposes shared and contextual values, lazy snapshots and an implementation sequence beginning with nested tracking rollback.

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

- [Session and persistence](orm/v2.md) covers writable projections, hooks, transaction outcomes and the migration of existing writes.

- [`orm/representation-schema.md`](./orm/representation-schema.md): Canonical place + provenance spec (path-as-index, Public/Implicit, expressions, assemble); flat adoption and sync boundaries.

## Runtime & Behaviors

- [`behaviors.md`](./behaviors.md): Built-in behaviors (`Timestamps`, `Blameable`, `SoftDeletes` + `SoftDeletePermission`, `TenantScoped`, `Slug`, `Auditable`), standalone `BuiltinBehaviors` wiring, offline builds, and optional `Slug` capabilities.
