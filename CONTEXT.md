# Representation vocabulary

- **Selection** — a request for a value in a particular context. The same logical field name can be selected on different relations.
- **Representation schema** — the root of the tree describing a result. Each relation introduces a new level.
- **Node** — an entry in that tree. A field node identifies the output path, logical field, source and write policy. A relation node can defer its children until a source row identifies the destination.
- **Occurrence** — one displayed item. Two items may share a target record while retaining separate membership records.
- **Source path** — how a field reaches its record within one schema level. Outgoing paths preserve relation aliases. An incoming link identifies a record already selected for the current occurrence.
- **Exposed field** — a logical field a relation makes available from an intermediate record, with its source link and write permission.
- **Deferred member** — a logical name whose parent needs a row to determine the destination before resolving it.
- **Coverage** — how much of a relation a particular execution observed for one owner. A tracked projection retains that evidence.
