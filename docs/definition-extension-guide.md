# Definition Extension Guide

`ON\Data` supports a class-based, object-owned extension model. Custom definition nodes store their own typed properties and participate in registry export and restoration through a simple `exportState()` / `hydrateState()` contract.

## Plugins

Prefer a `DefinitionPlugin` subclass when you need typed extras without growing `Collection` / `Field` / `Relation` methods.

```php
$users->extend(SoftDeletePlugin::class, 'deleted_at');

$plugin = $users->getPlugin(SoftDeletePlugin::class);
$plugin?->getValue();
```

One-value plugins can be an empty `DefinitionPlugin` subclass. `extend($class, $value)` stores that plain-data payload on `value` and returns the host, so there is no nested setter or `end()`.

Omit the second argument to enter the plugin when it has typed properties or nested widgets to configure:

```php
final class AuditPlugin extends DefinitionPlugin
{
    private bool $enabled = false;
    private ?string $actorField = null;

    public function enabled(bool $enabled): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function actorField(?string $actorField): self
    {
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

- `extend(PluginClass::class)` creates the plugin in place on the host, the same way `display(RawDisplay::class)` and `interface(DropdownInterface::class)` create widgets.
- Nested fluent `end()` returns the plugin so you can keep configuring it; plugin `end()` returns the host.
- `extend(PluginClass::class, $value)` sets `value` (validated as plain data immediately) and stays on the host.
- A second `extend()` for the same class resumes the bound plugin instead of replacing it.
- `getPlugin(PluginClass::class)` lazily restores and caches the instance on first access.

Built-in plugins: `UiDefinitionPlugin` (interface + display widgets) and `CycleCollectionPlugin` (entity / repository / mapper / scope).

## Supported subclass points

You can extend the definition layer with custom subclasses of:

- `Registry` (for example overriding `defaultCollectionClass()`)
- `Collection` (for example overriding `defaultFieldClass()` or adding typed collection state)
- `Field`
- relation definitions (`AbstractRelation` or `DefinitionNode implements RelationInterface`)
- display definitions (`RawDisplay` subclasses)
- interface definitions (`AbstractInterface` subclasses)
- `DefinitionPlugin`
- nested child `DefinitionNode` objects owned by custom definitions or plugins

## State export and restore contract

Stored definition nodes that round-trip through `Registry` need to:

- extend `ON\Data\Support\DefinitionNode`
- implement the expected public interface (for example `CollectionInterface`, `FieldInterface`, `RelationInterface`, `DisplayInterface`, or `InterfaceInterface`)
- declare typed properties with their default values directly on the class
- inherit the built-in `final protected __construct(Registry|DefinitionNode $owner, string $name)` constructor (do not declare a custom constructor)
- override `exportState(): array` and `hydrateState(array $state): void` when adding custom persisted properties (calling `parent::exportState()` and `parent::hydrateState($state)` when extending a concrete base class)
- override `initialize(): void` only when checking constructor invariants or initializing child containers
- use `createChild()` / `restoreChild()` on `DefinitionNode` for owned nested child nodes, keeping untouched restored payloads pending until accessed
- sanitize any untyped/array custom properties on assignment using `self::sanitizePlainData()` / `self::sanitizePlainDataArray()`

`DefinitionNode::exportDefinition()` automatically adds the `'class'` discriminator and exports attached plugins under `'extend'`. The registry validates the assembled state once per collection, including custom nodes. `DefinitionFactory` validates classes and constructs or restores nodes without global caches or PHP references.

## Important boundary

Implementing only `FieldInterface`, `RelationInterface`, or another public interface is not enough for registry restoration. If a stored node does not extend `DefinitionNode`, the registry cannot persist and restore it as canonical definition data.

## Plain-data rule

Serialized definition state may contain only arrays, strings, integers, floats, booleans, and `null`. Objects, closures, resources, and self-referential array cycles are rejected on assignment and on `Registry::all()` with `InvalidDefinitionDataException`. Typed value objects used in memory (such as `StorageType` or `SqlDefault`) must be normalized to plain arrays in `exportState()` and reconstructed in `hydrateState()`.

## Ownership rules

- Do not create orphan stored nodes and attach them later.
- Create custom fields, relations, displays, interfaces, and plugins through the owning API and class-string extension points.
- Names come from owner map keys and are not mutable.
- Stored definition nodes cannot be cloned.
