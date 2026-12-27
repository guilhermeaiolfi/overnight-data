# Overnight Data developer guides

Start with the [quickstart](quickstart.md) to define collections, run a query and save an edit. See [Composer setup](orm/session.md#installation) for application dependencies.

## Define and map data

- [Definitions](definition-api.md) covers collections, fields, keys and registry caching.
- [Definition extensions](definition-extension-guide.md) explains how to register custom metadata, relation loaders and write planners.
- [Mapping and conversion](mapper-runtime-guide.md) covers DTOs, field types, codecs and custom mappers.
- [Recursive mapping](recursive-mapping-behavior.md) explains nested arrays, objects and resolver precedence.

## Query data

- [Build a query](query/query-model.md)
- [Write expressions and conditions](query/expressions-and-conditions.md)
- [Group, sort and paginate](query/grouping-ordering-pagination.md)
- [Fetch arrays and objects](query/bound-execution.md)
- [Load relations and write custom loaders](query/relation-loading.md)

## Save changes

- [Sessions and persistence](orm/session.md) covers writable queries, explicit writes, relation edits, hooks and transaction outcomes.
- [Representation schemas](orm/representation-schema.md) explains how selected properties map to fields and how to reuse a projection.
- [Built-in behaviors](behaviors.md) covers timestamps, attribution, soft deletion, tenancy, slugs and auditing.
