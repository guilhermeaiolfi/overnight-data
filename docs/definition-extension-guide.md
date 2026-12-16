# Definition Extension Guide

`ON\Data` supports a class-based, object-owned extension model across both authoring (`Definitions` / `CollectionDraft`) and sealed runtime (`Registry` / `Collection`). Custom definition nodes store their own typed properties, guard mutations with `$this->assertMutable()`, and participate in versioned export/restoration through `exportState()` / `hydrateState()`.

## Plugins

Prefer a `DefinitionPlugin` subclass when you need typed extras without growing `CollectionDraft` / `Collection` / `Field` / `Relation` methods.

```php
$users->extend(SoftDeletePlugin::class, 'deleted_at');

$registry = $definitions->build();
$plugin = $registry->getCollection('users')?->getPlugin(SoftDeletePlugin::class);
$plugin?->getValue();
```

One-value plugins can be an empty `DefinitionPlugin` subclass. `extend($class, $value)` stores that plain-data payload on `value` and returns the host, so there is no nested setter or `end()`.

Omit the second argument to enter the plugin when it has typed properties or nested widgets to configure. Always call `$this->assertMutable(...)` in every mutator so the plugin enforces sealing once built into a `Registry`:

```php
final class AuditPlugin extends DefinitionPlugin
{
    private bool $enabled = false;
    private ?string $actorField = null;

    public function enabled(bool $enabled): self
    {
        $this->assertMutable('enabled');
        $this->enabled = $enabled;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function actorField(?string $actorField): self
    {
        $this->assertMutable('actorField');
        $this->actorField = $actorField;

        return $this;
    }

    public function getActorField(): ?string
    {
        return $this->actorField;
    }

    protected function exportState(): array
    {
        return [
            'enabled' => $this->enabled,
            'actorField' => $this->actorField,
        ];
    }

    protected function hydrateState(array $state): void
    {
        if (array_key_exists('enabled', $state)) {
            $this->enabled = (bool) $state['enabled'];
        }
        if (array_key_exists('actorField', $state)) {
            $this->actorField = is_string($state['actorField']) ? $state['actorField'] : null;
        }
    }
}
```

- `extend(PluginClass::class)` creates or resumes the plugin in place on a mutable authoring node (throws `SealedDefinitionException` on a sealed runtime node).
- Nested fluent `end()` returns the plugin so you can keep configuring it; plugin `end()` returns the host.
- `extend(PluginClass::class, $value)` sets `value` (validated as plain data immediately) and stays on the host.
- `getPlugin(PluginClass::class)` lazily restores and caches the instance on first access without mutating state.

Built-in plugins: `UiDefinitionPlugin` (interface + display widgets) and `CycleCollectionPlugin` (entity / repository / mapper / scope).

## Supported subclass points

You can extend the definition layer with custom subclasses of:

- `Definitions`: override `defaultCollectionClass()`, `defaultRuntimeCollectionClass()`, `defaultRegistryClass()`, and minimal build hooks `beforeGenerate(DefinitionBuildContext $context)` / `afterGenerate(DefinitionBuildContext $context)` (executed on the detached working graph).
- `Registry`: custom runtime registry subclass returned by `Definitions::defaultRegistryClass()` or restored via `MyRegistry::fromArray(...)`.
- `CollectionDraft` and `Collection`:
  - If you only need extra runtime methods on `Collection`, call `$definitions->collection('users')->runtimeClass(CustomCollection::class)` (or override `Definitions::defaultRuntimeCollectionClass()`).
  - If you also want custom fluent authoring helpers, subclass `CollectionDraft` (overriding `defaultRuntimeClass()` to return your `Collection` subclass and/or `defaultFieldClass()`) and pass it to `$definitions->collection('users', CustomCollectionDraft::class)`.
  - Passing a `CollectionInterface` class directly to `Definitions::collection()` is rejected with `InvalidDefinitionClassException` directing you to `->runtimeClass(...)`.
- `Field`
- relation definitions (`AbstractRelation` or `DefinitionNode implements RelationInterface`, optionally implementing `BuildableRelationInterface` for custom build-time field generation or cross-collection validation)
- display definitions (`RawDisplay` subclasses)
- interface definitions (`AbstractInterface` subclasses)
- `DefinitionPlugin`
- nested child `DefinitionNode` objects owned by custom definitions or plugins

## State export, restore, and sealing contract

The collection constructor creates both the field and relation maps before `hydrateState()` runs. Each map restores individual members on first access and returns the same objects on later lookups.

Stored definition nodes that round-trip through `Definitions` and `Registry` need to:

- extend `ON\Data\Support\DefinitionNode`
- implement the expected public interface (`CollectionInterface` for runtime collections, `FieldInterface`, `RelationInterface`, `DisplayInterface`, or `InterfaceInterface`; note `CollectionDraft` subclasses intentionally do **not** implement `CollectionInterface`)
- declare typed properties with their default values directly on the class
- inherit the built-in constructor
- guard every mutator with `$this->assertMutable('methodName')` so sealed runtime graphs reject mutations with `SealedDefinitionException`
- override `exportState(): array` and `hydrateState(array $state): void` when adding custom persisted properties (calling `parent::exportState()` and `parent::hydrateState($state)` when extending a concrete base class)
- use `createChild()` / `restoreChild()` on `DefinitionNode` for owned nested child nodes, keeping untouched restored payloads pending until accessed
- sanitize any untyped/array custom properties on assignment using `self::sanitizePlainData()` / `self::sanitizePlainDataArray()`

`DefinitionNode::exportDefinition()` automatically adds the `'class'` discriminator and exports attached plugins under `'extend'`. `DefinitionFactory` validates classes and constructs or restores nodes without global caches or PHP references.

## Build hooks

Both hooks run on the working copy. Inside them, `$this` and `$context->getDefinitions()` refer to the same object. Use `beforeGenerate()` to declare fields or relations and `afterGenerate()` to inspect the generated fields before validation. Configuration objects held by custom subclasses are shared, so keep mutable schema state on the definitions themselves.

`Definitions::fromArray()` calls the subclass constructor without arguments. Use optional constructor parameters if you need to restore saved source definitions. Building an existing instance preserves its constructor configuration.

## Custom relations and build steps

Built-in relations implement `ON\Data\Definition\Relation\BuildableRelationInterface`:

- `prepareForBuild(DefinitionBuildContext $context): void` — optional build-time preparation on the detached working graph (for example generating missing foreign-key fields). This method can run several times as dependencies become available. Make it idempotent.
- `validateForBuild(DefinitionBuildContext $context): void` — structural validation once all collections and generated fields are present.

Custom relations extending `AbstractRelation` inherit `BuildableRelationInterface` with non-restrictive defaults (missing keys are allowed so virtual/computed custom relations build cleanly; declared keys are still validated if present). Direct `DefinitionNode implements RelationInterface` subclasses only need to implement `BuildableRelationInterface` if they want build-time generation or validation.

## Important boundary

Implementing only `FieldInterface`, `RelationInterface`, or another public interface is not enough for `Definitions` / `Registry` restoration. If a stored node does not extend `DefinitionNode`, it cannot be exported and restored as canonical definition data.

## Plain-data rule

Serialized definition state may contain only arrays, strings, integers, floats, booleans, and `null`. Objects, closures, resources, and self-referential array cycles are rejected on assignment and on `toArray()` with `InvalidDefinitionDataException`. Typed value objects used in memory (such as `StorageType` or `SqlDefault`) must be normalized to plain arrays in `exportState()` and reconstructed in `hydrateState()`.

## Ownership rules

- Do not create orphan stored nodes and attach them later.
- Create custom collections, fields, relations, displays, interfaces, and plugins through the owning API and class-string extension points.
- Names come from owner map keys and are not mutable.
- Stored definition nodes cannot be cloned.
