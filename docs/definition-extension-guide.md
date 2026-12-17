# Definition Extension Guide

`ON\Data` supports a class-based, object-owned extension model built on **structurally read-only runtime base classes** and **mutable authoring subclasses** implementing `MutableDefinitionInterface`. Custom definition nodes share typed `protected` state and getters on their read-only base class, put fluent setters on their mutable authoring subclass, and participate in versioned export/restoration through `exportState()` / `hydrateState()`. No per-method mutability guards are needed—built registries hydrate only read-only runtime classes.

## Plugins

Prefer a `DefinitionPlugin` subclass when you need typed extras without growing `Collection` / `Field` / `Relation` methods.

### Single-value plugins

One-value plugins need only an empty `DefinitionPlugin` subclass—no mutable subclass is required:

```php
final class SoftDeletePlugin extends DefinitionPlugin
{
}

$users->extend(SoftDeletePlugin::class, 'deleted_at');

$registry = $definitions->build();
$plugin = $registry->getCollection('users')?->getPlugin(SoftDeletePlugin::class);
$plugin?->getValue(); // 'deleted_at'
```

`extend($class, $value)` validates the plain-data payload immediately, stores it on the read-only plugin, and returns the host.

### Multi-property plugins (read-only base + mutable subclass)

When a plugin has typed properties or nested widgets, put the state, getters, `exportState()`, and `hydrateState()` on a read-only `DefinitionPlugin` subclass, and add fluent setters on a mutable subclass implementing `MutableDefinitionInterface` with `MutablePluginTrait`:

```php
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Plugin\MutablePluginTrait;

class AuditPlugin extends DefinitionPlugin
{
    protected bool $enabled = false;
    protected ?string $actorField = null;

    public function isEnabled(): bool
    {
        return $this->enabled;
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

final class MutableAuditPlugin extends AuditPlugin implements MutableDefinitionInterface
{
    use MutablePluginTrait;

    public function enabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function actorField(?string $actorField): self
    {
        $this->actorField = $actorField;

        return $this;
    }

    protected function defaultRuntimeClass(): string
    {
        return AuditPlugin::class;
    }
}
```

- Author via `$users->extend(MutableAuditPlugin::class)->enabled(true)->actorField('updated_by')->end()`.
- Read at runtime via `$registry->getCollection('users')?->getPlugin(AuditPlugin::class)`—returns read-only `AuditPlugin` (no setters, no `end()`).
- Nested fluent `end()` returns the mutable plugin so you can keep configuring it; plugin `end()` returns the host.
- `getPlugin(RuntimePluginClass::class)` lazily restores and caches the instance on first access without mutating state.

Built-in plugins: `UiDefinitionPlugin` / `MutableUiDefinitionPlugin` (interface + display widgets) and `CycleCollectionPlugin` / `MutableCycleCollectionPlugin` (entity / repository / mapper / scope).

## Supported subclass points

You can choose the minimal extension style that matches your needs:

### 1. Authoring-only helpers (no extra runtime class needed)

Subclass a built-in mutable class (`MutableCollection`, `MutableField`, `MutableHasManyRelation`, etc.) to add fluent authoring helpers that configure inherited protected state. It inherits the built-in read-only runtime class automatically and never leaks into the built `Registry`:

```php
use ON\Data\Definition\Relation\MutableHasManyRelation;

final class ActiveHasManyRelation extends MutableHasManyRelation
{
    public function onlyActive(): static
    {
        $this->where['active'] = true;

        return $this;
    }
}

$users->relation('active_posts', ActiveHasManyRelation::class)
    ->collection('posts')
    ->innerKey('id')
    ->outerKey('user_id')
    ->onlyActive()
    ->end();

// In the built Registry (cold or warm), $users->getRelation('active_posts') is read-only HasManyRelation
// with getWhere() === ['active' => true] and no onlyActive() or where() setter.
```

### 2. Runtime-only subclasses (no extra authoring class needed)

Subclass a read-only runtime class (`Collection`, `Field`, `AbstractRelation`, `RawDisplay`, `AbstractInterface`) and select it explicitly via `->runtimeClass(...)` (or `Definitions::defaultRuntimeCollectionClass()`):

```php
$definitions->collection('users')->runtimeClass(CustomCollection::class)
    ->field('id', 'int')->runtimeClass(CustomField::class)->end()
    ->relation('computed', MutableRelation::class)->runtimeClass(KeylessCustomRelation::class)->end();
```

Passing a read-only runtime class directly to `Definitions::collection()`, `MutableCollection::field()`, `MutableCollection::relation()`, `MutableUiDefinitionPlugin::display()`, or `interface()` is rejected with `InvalidDefinitionClassException` directing you to use a mutable authoring subclass or `->runtimeClass(...)`.

### 3. Stateful custom extensions (both authoring setters and runtime getters)

- **Collections:** Put shared state/getters in a trait used by `CustomCollection extends Collection` and `CustomMutableCollection extends MutableCollection` (overriding `defaultRuntimeClass(): string` to return `CustomCollection::class`).
- **Fields:** Subclass `Field` with `protected` state and getters, then create `MutableCustomField extends CustomField implements MutableDefinitionInterface` using `MutableFieldTrait` and returning `CustomField::class` from `defaultRuntimeClass()`.
- **Relations:** Subclass `AbstractRelation` (or a built-in relation like `HasManyRelation`), then create a mutable subclass using `MutableRelationTrait` (and implementing `MutableDefinitionInterface` + `BuildableRelationInterface`), returning your runtime class from `defaultRuntimeClass()`.
- **Displays / Interfaces:** Subclass `RawDisplay` (or `AbstractInterface`), then create a mutable subclass using `MutableDisplayTrait` (or `MutableInterfaceTrait`) and returning your runtime class from `defaultRuntimeClass()`.
- **Definitions & Registry:** Override `Definitions::defaultCollectionClass()`, `defaultRuntimeCollectionClass()`, `defaultRegistryClass()`, and build hooks `beforeGenerate(DefinitionBuildContext $context)` / `afterGenerate(DefinitionBuildContext $context)`. Custom `Registry` subclasses are restored via `MyRegistry::fromArray(...)`.

## State export, restore, and runtime conversion contract

The collection constructor creates both the field and relation maps before `hydrateState()` runs. Each map restores individual members on first access and returns the same objects on later lookups.

Stored definition nodes that round-trip through `Definitions` and `Registry` need to:

- extend `ON\Data\Support\DefinitionNode`
- implement the expected public interface (`CollectionInterface`, `FieldInterface`, `RelationInterface`, `DisplayInterface`, or `InterfaceInterface`)
- keep runtime base classes structurally read-only (getters only, no setters, no `MutableDefinitionInterface`)
- implement `MutableDefinitionInterface` on authoring subclasses and return a concrete read-only runtime class from `getRuntimeClass()` / `defaultRuntimeClass()`
- declare typed `protected` properties with their default values directly on the read-only base class
- inherit the built-in constructor
- override `exportState(): array` and `hydrateState(array $state): void` when adding custom persisted properties (calling `parent::exportState()` and `parent::hydrateState($state)` when extending a concrete base class)
- use `createChild()` / `restoreChild()` / `exportRuntimeChild()` on `DefinitionNode` for owned nested child nodes, keeping untouched restored payloads pending until accessed and ensuring `exportRuntimeState()` converts nested children to their read-only runtime classes
- sanitize any untyped/array custom properties on assignment using `self::sanitizePlainData()` / `self::sanitizePlainDataArray()`

`DefinitionNode::exportDefinition()` adds the `'class'` discriminator and exports attached plugins under `'extend'`. `DefinitionNode::exportRuntimeDefinition()` resolves every node's runtime class recursively (including attached plugins and owned children) during `Definitions::build()`. `DefinitionFactory` enforces authoring vs read-only runtime class boundaries without global caches or PHP references.

## Build hooks

Both hooks run on the working copy. Inside them, `$this` and `$context->getDefinitions()` refer to the same object. Use `beforeGenerate()` to declare fields or relations and `afterGenerate()` to inspect the generated fields before validation. Configuration objects held by custom subclasses are shared, so keep mutable schema state on the definitions themselves.

`Definitions::fromArray()` calls the subclass constructor without arguments. Use optional constructor parameters if you need to restore saved source definitions. Building an existing instance preserves its constructor configuration.

## Custom relations and build steps

Mutable relations implement `ON\Data\Definition\Relation\BuildableRelationInterface`:

- `prepareForBuild(DefinitionBuildContext $context): void` — optional build-time preparation on the detached working graph (for example generating missing foreign-key fields). This method can run several times as dependencies become available. Make it idempotent.
- `validateForBuild(DefinitionBuildContext $context): void` — structural validation once all collections and generated fields are present.

Custom authoring relations using `MutableRelationTrait` inherit non-restrictive defaults (missing keys are allowed so virtual/computed custom relations build cleanly; declared keys are still validated if present). Direct `DefinitionNode implements RelationInterface, MutableDefinitionInterface` subclasses only need to implement `BuildableRelationInterface` if they want build-time generation or validation.

## Important boundary

Implementing only `FieldInterface`, `RelationInterface`, or another public interface is not enough for `Definitions` / `Registry` restoration. If a stored node does not extend `DefinitionNode`, it cannot be exported and restored as canonical definition data.

## Plain-data rule

Serialized definition state may contain only arrays, strings, integers, floats, booleans, and `null`. Objects, closures, resources, and self-referential array cycles are rejected on assignment and on `toArray()` with `InvalidDefinitionDataException`. Typed value objects used in memory (such as `StorageType` or `SqlDefault`) must be normalized to plain arrays in `exportState()` and reconstructed in `hydrateState()`.

## Ownership rules

- Do not create orphan stored nodes and attach them later.
- Create custom collections, fields, relations, displays, interfaces, and plugins through the owning API and class-string extension points.
- Names come from owner map keys and are not mutable.
- Stored definition nodes cannot be cloned.
