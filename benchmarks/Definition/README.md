# Registry performance

Run `composer bench:definition` for a table or `php benchmark/definition_registry_bench.php --json` for machine-readable results.
Compare revisions on the same machine with the same PHP build and OPcache settings. Timings are diagnostic and have no CI threshold.

The small fixture has six collections. The large fixture repeats it ten times and links the modules.
Both exercise generated and explicit foreign keys, a composite primary key, many-to-many relations, indexes, validation, generators, nested metadata and UI plugins.

| Stage | Work per operation |
| --- | --- |
| `author_build` | Declare the schema on `Definitions` and compile an independent sealed `Registry` via `build()`, including generated fields and cross-collection validation. |
| `export_array` | Export a built `Registry` with `toArray()`, including versioned envelope and plain-data checks. |
| `cache_generate` | Render PHP source with `var_export()`. File writes are outside the timer. |
| `cache_load` | Load a temporary PHP cache file with `require`. The report indicates whether OPcache cached that file. |
| `restore_warm` | Warm-restore a sealed `Registry` from the already loaded array via `Registry::fromArray()`. |
| `first_access` | Resolve a collection and field on a fresh registry and read three field properties. |
| `repeated_lookup` | Read field, relation, metadata and plugin values across six previously visited targets. |

The runner warms each operation, then reports the median of nine samples in microseconds per operation.
It batches 100 restores, 20 first accesses and 1,000 repeated lookups per sample. Other stages run once per sample.
First access gets a separate, untouched registry for every lookup. The runner prepares these before starting the timer.
All reads use a PHP cache file round-trip to detach the array from the author's references.
The runner checks equality with the export and verifies that the loaded array stays free of PHP references.

Peak delta and retained bytes describe one separate invocation, measured above the live PHP heap after setup and cycle collection.
The result stays live during measurement. Uncollected cycles may contribute to the retained size.
The repeated lookup memory probe uses the first target. All stages share one CLI process, so these figures exclude PHP startup and class loading.
For a cache hit, consider file loading, restoration and first access together. Short operations include loop and callable overhead.
