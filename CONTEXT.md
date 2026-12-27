# Representation vocabulary

- **Selection** — a request for a value in a particular context. The same logical field name can be selected on different relations.
- **Representation schema** — the root of the tree describing a result. Each relation introduces a new level.
- **Node** — an entry in that tree. A field node identifies the output path, logical field, source and write policy. A relation node can defer its children until a source row identifies the destination.
- **Occurrence** — one displayed item. Two items may share a target record while retaining separate membership records.
- **Source path** — how a field reaches its record within one schema level. Outgoing paths preserve relation aliases. An incoming link identifies a record already selected for the current occurrence.
- **Exposed field** — a logical field a relation makes available from an intermediate record, with its source link and write permission.
- **Deferred member** — a logical name whose parent needs a row to determine the destination before resolving it.
- **Coverage** — how much of a relation a particular execution observed for one owner. A tracked projection retains that evidence.

## Proposed direct loading vocabulary

These terms describe [proposal 0006](docs/architecture/proposals/0006-record-store-transactions.md).

- **Shared state** — the logical fields, key and deletion status of one stable record. Their meaning is independent of the representation.
- **Context** — the object that owns the lifetime of a selection, either the fetch execution during assembly or a mapped DTO. Representation reads always supply a context.
- **Contextual value** — a result specific to a binding in a context, such as an ordered page, a selected winner or an expression result.
- **Transaction snapshot** — the state before the first change to an entry within a savepoint. Rollback restores it. The ORM separately keeps the mapped baseline used to detect user edits.
