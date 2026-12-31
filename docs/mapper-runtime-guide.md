# Mapper Runtime Guide

`ON\Data` includes scalar conversion and recursive structural mapping under `ON\Data\Mapper`.

The mapper runtime supports arrays, `stdClass`, and public-property DTOs. It also supports definition-aware scalar conversion through `->args($definition)`, ad-hoc scalar metadata through `->fieldMap(...)`, dotted-key expansion, and representation-aware conversion routed through canonical PHP values.

## Core concepts

Representations are class-based markers implementing `ON\Data\Mapper\Representation\RepresentationInterface`.

- `PhpRepresentation` is the canonical hub.
- `StorageRepresentation` describes canonical record values.
- `ON\Data\Database\DatabaseRepresentation` extends `StorageRepresentation` for raw driver values.
- `WireRepresentation` is the external-input and JSON-facing marker and extends `StorageRepresentation`.

Field types own:

- their registered names
- default conversion to canonical PHP
- default conversion from canonical PHP
- optional dialect-agnostic column storage hints via `StorageTypeProviderInterface`

Codecs own one specific `FieldType + Representation` pair.

## Database and record values

The shared `ConversionGateway::to()` handles one value at a time. Callers supply the source, value, destination and `LeafNodeResolution::fromField($field)`. The field type and representation codecs define the conversion. A column storage hint alone cannot describe an enum, custom identifier or JSON-backed object.

| Direction | Contract |
| --- | --- |
| Database to storage | Normalize raw values through the PHP hub. For example, a driver string `'42'` becomes the integer `42` for an integer field. |
| Storage to database | Bind the canonical scalar directly unless a distinct database codec is registered. |
| Storage to PHP | Materialize selected fields for each result occurrence, including any private inputs to computations. |
| PHP to storage | Encode public inputs and DTO edits before they enter persistence. |

A managed field must encode to a finite scalar or SQL `null`. Give a custom PHP object a field type or codec with a scalar encoding. Detached mapping still supports unrestricted passthrough. Direct SQL through `ON\Database` returns the driver's values.

For a `json` field, pass PHP arrays, objects or scalars. A PHP string always represents a JSON string, even when it looks like a document. Use `new ON\Data\Mapper\JsonDocument('{"b":1,"a":2}')` for pre-encoded input. The record stores `{"a":2,"b":1}`. Object keys sort recursively, arrays retain their order and `1.0` retains its fractional marker. PHP `null` means SQL NULL. Use `new JsonDocument('null')` for JSON null.

Ordinary objects materialize as associative arrays. Empty objects and objects such as `{"0":1}` use `stdClass` to keep them distinct from lists. JSON null and documents whose numbers cannot round-trip through PHP retain a `JsonDocument` with the encoded text in `$json`.

## Canonical conversion flow

Conversions between non-identical representations route through canonical PHP:

```text
source representation
    -> codec or field type toPhp()
    -> canonical PHP
    -> codec or field type fromPhp()
    -> target representation
```

Resolution order for each non-PHP side is:

```text
exact representation codec
nearest parent representation codec
field type default conversion
```

If the source and target representations are the same, the original value is returned unchanged. `null` always passes through unchanged.

## Built-in field types

Built-in handlers:

- `StringFieldType`
- `PassthroughFieldType`
- `BoolFieldType`
- `IntFieldType`
- `BigIntFieldType`
- `DecimalFieldType`
- `FloatFieldType`
- `DateFieldType`
- `BackedEnumFieldType`
- `DateTimeFieldType`
- `JsonFieldType`
- `UrlFieldType`

Default aliases:

```text
string       -> StringFieldType
text         -> PassthroughFieldType
bool         -> BoolFieldType
boolean      -> BoolFieldType
int          -> IntFieldType
integer      -> IntFieldType
primary      -> IntFieldType
smallprimary -> IntFieldType
bigint       -> BigIntFieldType
biginteger   -> BigIntFieldType
bigprimary   -> BigIntFieldType
decimal      -> DecimalFieldType
float        -> FloatFieldType
double       -> FloatFieldType
date         -> DateFieldType
datetime     -> DateTimeFieldType
timestamp    -> DateTimeFieldType
json         -> JsonFieldType
url          -> UrlFieldType
backed-enum  -> BackedEnumFieldType
```

Alias lookup is case-insensitive.

## Registration

`MapperManager` is the public registration facade for:

- mappers
- writers
- node resolvers
- field types
- field-type codecs

Register custom field types and codecs through the gateway-owned manager:

```php
use ON\Data\Mapper\ConversionGateway;

$gateway = ConversionGateway::createDefault();

$gateway
    ->getMapperManager()
    ->register(MoneyFieldType::class)
    ->register(MoneyWireCodec::class);
```

Custom representations do not need registration:

```php
use ON\Data\Mapper\Representation\WireRepresentation;

final class ApiRepresentation extends WireRepresentation
{
}
```

## Custom field type example

Implement `StorageTypeProviderInterface` alongside `FieldTypeInterface` when schema builders or migration tools need a canonical `StorageType` for the field without setting `dataType()` on every definition:

```php
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;

final class MoneyFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
    public static function getNames(): array
    {
        return ['money'];
    }

    public static function getStorageType(FieldInterface $field): StorageType
    {
        return StorageType::decimal();
    }

    public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
    {
        return (string) $value;
    }

    public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
    {
        return (string) $value;
    }
}
```

Schema builders should use an explicit `dataType()` declaration first. When the field has no explicit declaration, compile the registered handler's default:

```php
$storageType = $gateway->resolveStorageType($field); // ?StorageType
$sqlColumnType = $storageType !== null ? $dialect->compileStorageType($storageType) : null;
```

For example, a `decimal` field with `dataType('TEXT')` still returns `StorageType::decimal()` from `resolveStorageType()`. The schema builder uses the explicit `TEXT` declaration. If a custom storage codec writes a value that needs a different column type, declare that type explicitly.

SQLite compiles the default decimal type to `TEXT` to preserve the mapper's exact decimal strings. A `NUMERIC` column can convert a fractional string to a floating-point value before the mapper reads it. With `TEXT`, ordering and range comparisons use text order (for example, `'10'` sorts before `'2'`), and SQLite does not enforce decimal precision or scale.

## Custom codec example

```php
use ON\Data\Mapper\FieldTypeCodecInterface;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;

final class MoneyWireCodec implements FieldTypeCodecInterface
{
    public static function getFieldType(): string
    {
        return MoneyFieldType::class;
    }

    public static function getRepresentation(): string
    {
        return WireRepresentation::class;
    }

    public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
    {
        return $value;
    }

    public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
    {
        return $value;
    }
}
```

A codec registered for `WireRepresentation` automatically applies to child representations unless a more specific codec exists. Because `WireRepresentation` extends `StorageRepresentation`, a storage-oriented default can remain on the field type while a wire-only codec overrides just the wire-facing behavior.

## Conversion gateway

Create an empty gateway:

```php
$gateway = new ConversionGateway();
```

Create the built-in default gateway:

```php
$gateway = ConversionGateway::createDefault();
```

`map()` uses `Mapping::getDefaultGateway()` when no gateway is passed. That default is a **process-wide static**: `Mapping::setDefaultGateway()` replaces it for the whole PHP process until `resetDefaultGateway()`.

In request-isolated PHP-FPM that is usually fine. In long-lived workers (RoadRunner, FrankenPHP workers, Swoole, shared CLI daemons), do not leave a request- or tenant-specific gateway as the ambient default—pass an explicit gateway into `map()` / runtime construction, or reset after the request so the next tenant does not inherit it.

Convert values explicitly by naming the source and target representations:

```php
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;

$phpValue = $gateway->to(
    StorageRepresentation::class,
    '10',
    PhpRepresentation::class,
    LeafNodeResolution::named('id', 'int'),
);
```

## Runtime components

Each `ConversionGateway` owns one `MapperManager`:

```php
$runtime = $gateway->getMapperManager();
```

`MapperManager::createDefault($gateway)` configures and returns that same manager. It adds missing built-in components without replacing the manager or recreating cached mappers and writers. Existing field type aliases and codecs retain precedence over defaults, including registrations made before default initialization. Later explicit registrations still override earlier ones. An optional component constructor is applied through `setConstructor()`, which still rejects changes after reusable components have been created; omitting it keeps the current constructor.

`canMap($source)` checks for a mapper that accepts the source. `canWrite($target)` checks for a writer that accepts the target. `supports($source, $target)` requires both capabilities. These checks use the same component order and optional `MappingOptions` overrides as mapping and return `false` when no component matches. They inspect capabilities without constructing components or validating individual field values.

Default registered runtime components:

- mappers: `ArrayMapper`, `ObjectMapper`
- writers: `ArrayWriter`, `ObjectWriter`
- resolvers: `FieldMapNodeResolver`, `DefinitionNodeResolver`, `ReflectionPropertyNodeResolver`, `GenericNodeResolver`, `PassthroughNodeResolver`
- field types: the built-in scalar handlers listed above

Registered mappers and writers are cached reusable instances. Explicit overrides that are not registered are constructed when selected. Resolvers are constructed as needed for each mapping operation, then their chains are reused within that operation, including recursive branches and collections. Field types and codecs are static classes and are never instantiated.

Ownership follows these lifetimes:

| Owner | Creates and retains |
|---|---|
| `MapperManager` | Mappers, writers, and resolvers through the configured component constructor; cached mapper/writer instances |
| `MappingRuntime` | One operation's resolver chains, collection resolution caches, and lazily created shared helpers |
| `MappingBranch` | One branch's output state, created by its writer |
| `ConversionGateway` | Scalar conversion routes through field types and codecs |

`MappingRuntime::getSharedInstance()` shares helpers within a single mapping operation. Use it in a custom resolver when several nodes need the same service.

`MappingRuntime::convert()` owns mapping-specific conversion: it skips untyped values and mappings without representations, supplies the PHP representation for an unspecified side, and adds the failing node path to conversion errors. It delegates scalar conversion to the manager's gateway (`MapperManager::getGateway()`).

The component constructor hook still receives the requested component class and the same gateway. Registration and prepend order are unchanged. The shared-helper cache constructs its own helper instances and does not use that hook.

## Fluent mapping API

Import the helper once:

```php
use function ON\Data\Mapper\map;
```

Examples:

```php
map($dto)->to([]);

map($payload)
    ->from(WireRepresentation::class)
    ->to(UserDto::class);

map($dto)
    ->as(WireRepresentation::class)
    ->to([]);
```

Override runtime components for one mapping:

```php
map($source)
    ->mapper(CustomMapper::class)
    ->resolver(CustomNodeResolver::class)
    ->writer(CustomWriter::class)
    ->args($definition)
    ->to([]);
```

Mapper argument options (same `->args(...)` channel):

```php
use ON\Data\Mapper\Mapper\ArrayMapperOptions;
use ON\Data\Mapper\Mapper\ObjectMapperOptions;

// Disable dotted-key expansion for array sources.
map($row)->args(new ArrayMapperOptions(expandDottedKeys: false))->to([]);

// Remap nested concrete objects under stdClass (off by default).
map($row)->args(new ObjectMapperOptions(convertNestedObjects: true))->to(stdClass::class);
```

By default, `map(...)->to(stdClass::class)` still converts the **root** value into `stdClass`, and nested arrays / nested `stdClass` still recurse. Already-concrete nested objects (for example a `FileDescriptor`) stay as themselves unless `ObjectMapperOptions(convertNestedObjects: true)` is passed.

### Shallow mapping

```php
$properties = map($object, gateway: $gateway)->shallow()->to([]);
$dto = map($row)->shallow()->to(UserDto::class);
```

`shallow()` maps immediate properties or entries to the requested target. Nested arrays and objects pass through as supplied, including cyclic values. The same mode works for array, `stdClass`, and DTO targets. For DTOs, nested values must already fit the target property or constructor parameter types. Top-level field names, resolver rules, and leaf conversions still apply. With `collection()`, each item is mapped shallowly.

Object property names containing dots stay literal. For array sources, `shallow()` follows dotted paths to the supplied values and leaves those values intact. Pass `ArrayMapperOptions(expandDottedKeys: false)` through `args()` to keep those keys literal. Pass a list such as `expandDottedKeys: ['details.code']` to expand only those keys. An empty list keeps all keys literal. Dotted keys inside untouched nested arrays stay literal.

The default shallow read into an empty array uses cached class metadata for typed DTOs. It reads initialized public properties, honors `MapTo` and `Hidden`, and preserves nested object identity. A custom mapper, writer or resolver still controls the corresponding mapping.

Use `shallow(false)` to restore recursive mapping on a new builder. Direct callers of `MapperManager::map()` can set the same option with `MappingOptions::withShallow()`.

### Compiling repeated array paths

For many rows with the same keys, parse the paths once. The plan projects declared keys in declaration order. Missing keys are omitted, explicit nulls are preserved, and unrelated keys are ignored. Each call creates a fresh array. Overlapping paths follow the same merge, conflict and depth rules as ordinary expansion.

```php
use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Mapper\Support\CompiledArrayPaths;

$plan = ArrayPathExpander::compile(['author.id', 'author.name']);
$plan->expand(['author.id' => 1, 'author.name' => 'Ada']);
// ['author' => ['id' => 1, 'name' => 'Ada']]

$plan = new CompiledArrayPaths(['c0' => ['item', 'line.units']]);
$plan->expand(['c0' => 2]); // ['item' => ['line.units' => 2]]
```

Use explicit segments when source keys and destinations differ or a segment contains a literal dot. Both forms only reshape keys. They preserve the supplied values without conversion or recursive mapping.

## Mapping execution model

A mapper processes one source branch level at a time. Concrete mappers decide whether they can map a source value, enumerate its immediate children, and pass each child to `MappingBranch::write()`. The branch owns writer state, node resolution, writing, and finalization; the runtime supplies conversion and recursive dispatch.

When a child resolves as a branch, recursive dispatch flows through `MappingRuntime::mapNode()`. Mapper selection therefore happens from the branch's runtime source value, which allows hybrid trees such as array root -> object child -> array grandchild.

Recursive traversal throws `MappingException` with the current path when it revisits an object already on that path or exceeds 128 branch levels below the root. The depth limit also stops recursive PHP array references when the mapper follows them. Dotted-key expansion limits keys to 128 segments and bounds recursive merges to 128 levels from the merge root. These expansion limits also apply in shallow mode when expansion is enabled.

## Object writer behavior

Pass a class name to create an object. Pass an existing DTO or `stdClass` to update it and return the same instance.

```php
$user = map(['id' => 42, 'name' => 'Ada'])->to(User::class);
$result = map(['name' => 'Grace'])->to($user);
// $result === $user, $user->id === 42

$another = map(['id' => 43, 'name' => 'Lin'])->to($user::class);
```

An update skips the constructor and writes only supplied public properties, including explicit nulls. Omitted properties keep their values. For DTOs with dynamic properties, an update can change a dynamic property that already exists on that instance. Unknown keys still follow the configured policy. Supplied nested data follows the usual mapping rules and can replace a child object. Writes happen in order. If a later assignment fails, earlier assignments remain in place.

For `collection()`, use a class name to create a separate object for each item. The built-in object writer rejects a single target instance for a collection.

### Creating objects

- `stdClass` targets and writable DTO targets without constructor requirements are created eagerly.
- Targets with constructor parameters, readonly public properties, or readonly classes are created lazily.
- While creation is delayed, resolved child values are buffered in `ObjectWriterState`.
- Constructor parameters are matched by resolved field or property name after resolver and attribute normalization.
- Values consumed by the constructor are not written again after instantiation.
- Remaining values are applied through the normal public-property write path.
- Missing required constructor parameters throw `MappingException`.
- Readonly targets force constructor-style creation when delayed instantiation is required.

When updating an existing target, each key replaces the value it names. Use a dotted key to update one part of an existing array or child object.

```php
$user->details = ['city' => 'Rome', 'phone' => '123'];
map(['details.city' => 'Lima'])->to($user);
// ['city' => 'Lima', 'phone' => '123']

map(['details' => ['city' => 'Paris']])->to($user);
// ['city' => 'Paris']
```

The same rule applies at every depth. `authors.1.name` updates the second author in place. Supplying `authors` replaces the collection. An omitted key leaves the value alone. An explicit `null` or `[]` replaces it if the target type allows it.

Use `#[MapFrom('name')]` to accept `name` as input and `#[MapTo('name')]` to export a property as `name`. Use both on the same property for a two-way alias. Each visible output name must be unique, including aliases of uninitialized properties. Mapper rejects ambiguous outputs with `MappingException`.

Use `#[MapCollection(ItemDto::class)]` to declare the item type of a public array or iterable property, including a readonly promoted constructor property:

```php
use ON\Data\Mapper\Attribute\MapCollection;
use function ON\Data\Mapper\map;

final readonly class PostDto
{
    public function __construct(
        #[MapCollection(AuthorDto::class)]
        public array $authors,
    ) {}
}

$post = map($row)->to(PostDto::class);
```

By default, only `#[MapCollection]` is enabled, so PHPDoc `@var` and constructor `@param` list parsing and source-file scanning are skipped unless configured on the gateway. When an opt-in PHPDoc extractor is also registered after `MapCollectionAttributeExtractor`, the attribute takes precedence over docblocks.

An `array|stdClass` property, including a nullable one, uses the declared item class when the input value is an array. A `stdClass` or `null` value follows its normal mapping path.

### Collection item type extractors

For `#[MapCollection(AuthorDto::class)] public ?array $authors`, `ReflectionProperty::getType()` gives the mapper and query compiler the nullable array type. A collection item extractor in `Mapper\Metadata` reads the declaration and gives them `AuthorDto`. The query compiler uses that class to decide which fields to select for the relation. During mapping, a node resolver in `Mapper\Resolver` handles a live value. `ReflectionPropertyNodeResolver` asks `BranchTargetInferrer` for the nested target, then resolves an array of author rows as a branch that maps each row to `AuthorDto`.

By default, `ListItemTypeExtractorChain` runs only `MapCollectionAttributeExtractor`. Set `listItemTypeExtractors:` on a gateway to supply an ordered replacement—for example, to opt in to `PhpDocListItemTypeExtractor` as a fallback. Each extractor implements `ListItemTypeExtractorInterface` and receives a `ReflectionProperty`. Return a class name to answer the lookup or `null` to let the next extractor try.

```php
use ON\Data\Mapper\ConversionGateway;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Metadata\CachedListItemTypeExtractor;
use ON\Data\Mapper\Metadata\MapCollectionAttributeExtractor;
use ON\Data\Mapper\Metadata\PhpDocListItemTypeExtractor;

$gateway = ConversionGateway::createDefault(listItemTypeExtractors: [
    new MapCollectionAttributeExtractor(),
    new CachedListItemTypeExtractor(new PhpDocListItemTypeExtractor()),
]);

$post = map($row, gateway: $gateway)->to(PostDto::class);
```

By default, item type results are cached for one mapping or one query projection. The explicit decorator above reuses successful PHPDoc lookups for as long as that decorator is kept. Its default limit is 256 properties, with the oldest entry evicted when full. Make the gateway local to a job to release the decorator when the job releases the gateway. Pass the same gateway when creating a SQL runtime if you want DTO queries to use that extractor list for both projection and hydration.

### Handling unknown input keys

Choose `RejectUnknownKeysPolicy` when mapping a payload whose keys should all be used by the target DTO.

```php
use ON\Data\Mapper\Exception\UnknownMappingKeyException;
use ON\Data\Mapper\Policy\RejectUnknownKeysPolicy;
use function ON\Data\Mapper\map;

try {
    $article = map($payload)
        ->unknownKeyPolicy(RejectUnknownKeysPolicy::class)
        ->to(ArticleInput::class);
} catch (UnknownMappingKeyException $exception) {
    $path = $exception->getPath(); // For example, 'authors.0.nmae'.
}
```

The built-in DTO writer accepts constructor parameters, public instance properties, and existing mapping aliases. The reject policy throws on the first unmatched key, with its input path and the target class. Ordinary `map()` calls skip unmatched keys.

Implement `UnknownKeyPolicyInterface` to handle unmatched keys differently. Its `handle($path, $targetClass)` method can throw or return to skip the key and continue. Pass a class name to use the mapper's component constructor, or pass a policy instance to supply dependencies or inspect what it collected. A configured builder reuses the policy instance when mapped again.

The option carries into nested DTOs and collection items the mapper traverses. Arrays and `stdClass` targets accept arbitrary keys, and `shallow()` leaves nested values as supplied. Custom writers keep control over the keys they accept.

## Definition-aware resolution

When one direct `DefinitionInterface` is supplied through `->args($definition)`, the default `DefinitionNodeResolver` can derive `LeafNodeResolution` values for fields and `BranchNodeResolution` values for relations. Runtime collection cardinality can come from the relation definition, `#[MapCollection]` (or opt-in PHPDoc list metadata), or an explicit root `collection()` call.

## FieldMap support

`FieldMap` provides mapping-local scalar metadata.

```php
use ON\Data\Mapper\FieldMap;

map($payload)
    ->from(StorageRepresentation::class)
    ->fieldMap(FieldMap::fromArray([
        'id' => 'bigint',
        'amount' => 'decimal',
        'items.price' => 'decimal',
    ]))
    ->to([]);
```

`FieldMap::fromArray()` accepts either:

- `'path' => 'type'`
- `'path' => ['type' => 'type', 'nullable' => true]`

Configured paths are case-sensitive dotted paths. Numeric configured segments are rejected, but runtime numeric segments are ignored during lookup so `items.price` applies to `items.0.price`, `items.1.price`, and later list entries.

## Reflection fallback

`ReflectionPropertyNodeResolver` still infers primitive scalar properties and also infers:

- backed-enum property classes
- immutable-compatible datetime properties such as `DateTimeImmutable` and `DateTimeInterface`

Mutable concrete datetime properties such as `DateTime` are intentionally not inferred because the mapper's canonical datetime value is `DateTimeImmutable`.

## Resolver precedence

Default precedence is:

```text
custom resolver configured through ->resolver()
FieldMapNodeResolver
DefinitionNodeResolver
ReflectionPropertyNodeResolver
GenericNodeResolver
PassthroughNodeResolver
```

Definition metadata therefore still wins over reflection, while `FieldMap` wins over both for the paths it explicitly defines. `PassthroughNodeResolver` is the final fallback and preserves unchanged values when no metadata applies.

## Exact numeric behavior

`decimal` and `bigint` use normalized strings as their canonical PHP values.

- `decimal` accepts decimal strings and PHP integers, and rejects floats to avoid precision loss
- `bigint` accepts integer strings and PHP integers without coercing through platform-sized integers
- `bigprimary` is a field-type alias for mapper conversion only and does not affect collection primary-key metadata

## Current limitations

- framework container wiring is supplied by the host application
- no complete PHPDoc parsing beyond the currently supported DTO list forms
- no decimal arithmetic, scale or precision policy, or bigint arithmetic helpers
