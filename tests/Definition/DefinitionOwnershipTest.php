<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\MutableBooleanDisplay;
use ON\Data\Definition\Display\MutableDisplayTrait;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\MutableField;
use ON\Data\Definition\Field\MutableFieldTrait;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Interface\AbstractInterface;
use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Interface\MutableDropdownInterface;
use ON\Data\Definition\Interface\MutableInterfaceTrait;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Plugin\MutablePluginTrait;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\TestCase;
use ReflectionReference;
use stdClass;
use Tests\ON\Data\Fixture\ValuePlugin;
use Tests\ON\Data\PlainDataAsserts;

final class DefinitionOwnershipTest extends TestCase
{
	use PlainDataAsserts;

	public function testExportedArrayHasNoPhpReferencesAndMutatingItDoesNotMutateLiveGraph(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->table('users')
			->primaryKey('id')
			->metadata('labels', ['en' => 'Users'])
			->extend(ValuePlugin::class, ['role' => 'root']);

		$users->field('id', 'int')->end();
		$email = $users->field('email', 'string')
			->column('user_email')
			->metadata('ui.hint', 'Primary email')
			->extend(MutableUiDefinitionPlugin::class)
				->display(MutableBooleanDisplay::class)->labelOn('Yes')->end()
				->interface(MutableDropdownInterface::class)
					->placeholder('Select')
					->choices(['a' => 'A'])
					->end()
				->end();

		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('user_tags')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();

		$tagsRel = $users->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->where(['active' => true])
			->through('user_tags')
				->innerKey('user_id')
				->outerKey('tag_id')
				->where(['status' => 'ok'])
				->end();

		$draftExported = $definitions->toArray();
		self::assertPlainData($draftExported);
		self::assertNoPhpReferences($draftExported);

		$registry = $definitions->build();
		$exported = $registry->toArray();
		self::assertPlainData($exported);
		self::assertNoPhpReferences($exported);

		// Mutate every layer of the exported array
		$exported['collections']['users']['table'] = 'hacked_table';
		$exported['collections']['users']['metadata']['labels']['en'] = 'Hacked';
		$exported['collections']['users']['fields']['email']['column'] = 'hacked_col';
		$exported['collections']['users']['fields']['email']['extend'][UiDefinitionPlugin::class]['interface']['choices']['a'] = 'Hacked';
		$exported['collections']['users']['relations']['tags']['where']['active'] = false;
		$exported['collections']['users']['relations']['tags']['through']['where']['status'] = 'hacked';

		$builtUsers = $registry->getCollection('users');
		$builtEmail = $builtUsers?->getField('email');
		$builtTagsRel = $builtUsers?->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $builtTagsRel);

		self::assertSame('users', $users->getTable());
		self::assertSame(['en' => 'Users'], $users->metadata('labels'));
		self::assertSame('user_email', $email->getColumn());
		$draftDropdown = $email->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(DropdownInterface::class, $draftDropdown);
		self::assertSame(['a' => 'A'], $draftDropdown->getChoices());
		self::assertSame(['active' => true], $tagsRel->getWhere());
		self::assertSame(['status' => 'ok'], $tagsRel->getThrough()->getWhere());

		self::assertSame('users', $builtUsers?->getTable());
		self::assertSame(['en' => 'Users'], $builtUsers?->metadata('labels'));
		self::assertSame('user_email', $builtEmail?->getColumn());
		$builtDropdown = $builtEmail?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(DropdownInterface::class, $builtDropdown);
		self::assertSame(['a' => 'A'], $builtDropdown->getChoices());
		self::assertSame(['active' => true], $builtTagsRel->getWhere());
		self::assertSame(['status' => 'ok'], $builtTagsRel->getThrough()->getWhere());
	}

	public function testRestoredDefinitionsAndRegistryAreCompletelyIndependentFromOriginal(): void
	{
		$original = new Definitions();
		$origUsers = $original->collection('users')->table('users')->primaryKey('id');
		$origId = $origUsers->field('id', 'int')->column('user_id');
		$origUi = $origId->extend(MutableUiDefinitionPlugin::class);
		$origDisplay = $origUi->display(MutableBooleanDisplay::class)->labelOn('Active');
		$origInterface = $origUi->interface(MutableDropdownInterface::class)->placeholder('Choose')->choices(['x' => 'X']);

		$restoredDefs = Definitions::fromArray($original->toArray());
		$restoredUsers = $restoredDefs->getCollection('users');
		self::assertNotNull($restoredUsers);

		$restoredId = $restoredUsers->getField('id');
		self::assertInstanceOf(MutableField::class, $restoredId);
		$restoredUi = $restoredId->getPlugin(UiDefinitionPlugin::class);
		self::assertNotNull($restoredUi);
		$restoredDisplay = $restoredUi->getDisplay();
		$restoredInterface = $restoredUi->getInterface();

		self::assertNotSame($origUsers, $restoredUsers);
		self::assertNotSame($origId, $restoredId);
		self::assertNotSame($origUi, $restoredUi);
		self::assertNotSame($origDisplay, $restoredDisplay);
		self::assertNotSame($origInterface, $restoredInterface);

		$restoredUsers->table('users_v2')->metadata('env', 'staging');
		$restoredId->column('id_v2');
		self::assertInstanceOf(MutableBooleanDisplay::class, $restoredDisplay);
		$restoredDisplay->labelOn('Enabled');
		self::assertInstanceOf(MutableDropdownInterface::class, $restoredInterface);
		$restoredInterface->placeholder('Pick one')->choices(['y' => 'Y']);

		self::assertSame('users', $origUsers->getTable());
		self::assertNull($origUsers->metadata('env'));
		self::assertSame('user_id', $origId->getColumn());
		self::assertSame('Active', $origDisplay->getLabelOn());
		self::assertSame('Choose', $origInterface->getPlaceholder());
		self::assertSame(['x' => 'X'], $origInterface->getChoices());

		$builtOriginal = $original->build();
		$builtRestored = $restoredDefs->build();
		self::assertSame('users', $builtOriginal->getCollection('users')?->getTable());
		self::assertSame('users_v2', $builtRestored->getCollection('users')?->getTable());
	}

	public function testCallerReferenceAliasingIsEliminatedOnAssignment(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$field = $users->field('status', 'string');
		$relation = $users->hasMany('posts', 'posts');

		$val = 'initial';
		$users->metadata('meta', ['v' => &$val]);
		$field->default(['v' => &$val]);
		$field->typecast(['v' => &$val]);
		$field->validation('required', ['required' => &$val]);
		$field->generator(UuidGenerator::class, ['v' => &$val]);
		$relation->where(['v' => &$val]);
		$relation->orderBy(['v' => &$val]);
		$users->extend(ValuePlugin::class, ['v' => &$val]);
		$dropdown = $field->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableDropdownInterface::class)
			->choices(['v' => &$val]);

		$val = 'mutated';

		self::assertSame(['v' => 'initial'], $users->metadata('meta'));
		self::assertSame(['v' => 'initial'], $field->getDefault());
		self::assertSame(['v' => 'initial'], $field->getTypecast());
		self::assertSame(['required' => 'initial'], $field->getValidationMessages());
		self::assertSame(['v' => 'initial'], $field->getGenerator()['arg']);
		self::assertSame(['v' => 'initial'], $relation->getWhere());
		self::assertSame(['v' => 'initial'], $relation->getOrderBy());
		self::assertSame(['v' => 'initial'], $users->getPlugin(ValuePlugin::class)?->getValue());
		self::assertSame(['v' => 'initial'], $dropdown->getChoices());
	}

	public function testUntouchedPayloadsPassThroughWithoutHydratingAndPreserveLazyIdentityForScopeSet(): void
	{
		$seed = new Definitions();
		$seed->collection('users')->primaryKey('id')->field('id', 'int')->end()->end();
		$raw = $seed->build()->toArray();

		// Inject untouched payloads with invalid class discriminators that would fail if eagerly hydrated
		$raw['collections']['untouched_collection'] = [
			'class' => stdClass::class,
			'table' => 'untouched',
		];
		$raw['collections']['users']['fields']['untouched_field'] = [
			'class' => stdClass::class,
			'type' => 'string',
		];
		$raw['collections']['users']['relations']['untouched_rel'] = [
			'class' => stdClass::class,
		];
		$raw['collections']['users']['extend'] = [
			'Untouched\\FakePlugin' => ['class' => stdClass::class, 'flag' => true],
		];
		$raw['legacy_section'] = ['version' => 1, 'notes' => ['kept']];

		$restored = Registry::fromArray($raw);

		// Hydrate only users and its 'id' field; untouched siblings must NOT be hydrated
		$users = $restored->getCollection('users');
		self::assertNotNull($users);
		self::assertSame($users, $restored->getCollection('users'));
		self::assertSame($users, $restored->getDefinition('users'));

		// ScopeSet relies on stable spl_object_id() identity
		$scope = new Scope('active', static function (SelectQuery $query): void {
			$query->where('id', '>', 0);
		});
		$scopeSet = ScopeSet::empty()->with($users, $scope);
		self::assertSame([$scope], $scopeSet->forCollection($restored->getCollection('users')));

		// Exporting preserves untouched payloads verbatim without hydrating them
		$exported = $restored->toArray();
		self::assertSame($raw['collections']['untouched_collection'], $exported['collections']['untouched_collection']);
		self::assertSame($raw['collections']['users']['fields']['untouched_field'], $exported['collections']['users']['fields']['untouched_field']);
		self::assertSame($raw['collections']['users']['relations']['untouched_rel'], $exported['collections']['users']['relations']['untouched_rel']);
		self::assertSame($raw['collections']['users']['extend']['Untouched\\FakePlugin'], $exported['collections']['users']['extend']['Untouched\\FakePlugin']);
		self::assertSame($raw['legacy_section'], $exported['legacy_section']);

		// Accessing the invalid untouched collection fails lazily on access
		$this->expectException(InvalidDefinitionClassException::class);
		$restored->getCollection('untouched_collection');
	}

	public function testNonCacheableAndSelfReferentialDataAreRejectedImmediatelyOnAssignment(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$field = $users->field('name', 'string');
		$relation = $users->relation('tags', MutableM2MRelation::class)->collection('tags');
		$through = $relation->through('user_tags');
		$dropdown = $field->extend(MutableUiDefinitionPlugin::class)->interface(MutableDropdownInterface::class);

		$cycle = ['a' => 1];
		$cycle['self'] = &$cycle;

		$assignments = [
			'definitions metadata object' => static fn () => $definitions->metadata('bad', new stdClass()),
			'definitions metadata cycle' => static fn () => $definitions->metadata('cycle', $cycle),
			'collection metadata closure' => static fn () => $users->metadata('cb', static fn () => null),
			'collection metadata cycle' => static fn () => $users->metadata('cycle', $cycle),
			'field metadata object' => static fn () => $field->metadata('obj', new stdClass()),
			'field default object' => static fn () => $field->default(new stdClass()),
			'field default cycle' => static fn () => $field->default($cycle),
			'field typecast object' => static fn () => $field->typecast(['fn' => static fn () => null]),
			'field validation messages object' => static fn () => $field->validation('required', ['required' => new stdClass()]),
			'field generator arg object' => static fn () => $field->generator(UuidGenerator::class, new stdClass()),
			'relation where object' => static fn () => $relation->where(['x' => new stdClass()]),
			'relation orderBy cycle' => static fn () => $relation->orderBy($cycle),
			'through where object' => static fn () => $through->where(['x' => new stdClass()]),
			'plugin value object' => static fn () => $users->extend(ValuePlugin::class, new stdClass()),
			'plugin value cycle' => static fn () => $users->extend(ValuePlugin::class, $cycle),
			'widget choices object' => static fn () => $dropdown->choices(['a' => new stdClass()]),
			'widget setOptions cycle' => static fn () => $dropdown->setOptions(['choices' => $cycle]),
		];

		foreach ($assignments as $label => $operation) {
			try {
				$operation();
				self::fail(sprintf('Expected InvalidDefinitionDataException for %s.', $label));
			} catch (InvalidDefinitionDataException) {
				$this->addToAssertionCount(1);
			}
		}

		// Untouched raw payload containing an object is still caught by Registry::toArray()
		$corrupted = Registry::fromArray([
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'broken' => [
					'class' => Collection::class,
					'metadata' => ['bad' => new stdClass()],
				],
			],
		]);

		$this->expectException(InvalidDefinitionDataException::class);
		$corrupted->toArray();
	}

	public function testFailedAssignmentsLeaveNoPartialState(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('posts')->field('title', 'string')->validation('required');
		$before = $definitions->toArray();
		foreach ([
			static fn () => $field->validation('other', ['other' => new stdClass()]),
			static fn () => $field->extend(ValuePlugin::class, new stdClass()),
		] as $assign) {
			try {
				$assign();
				self::fail('Invalid assignment was accepted.');
			} catch (InvalidDefinitionDataException) {
				self::assertSame($before, $definitions->toArray());
			}
		}
	}

	public function testRestoredMembersAreAvailableBeforeCustomHydrationAndKeepTheirIdentity(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->runtimeClass(UsersCollection::class);
		$users->field('id', 'int');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$definitions->collection('posts')->field('user_id', 'int');

		$restored = Registry::fromArray($definitions->build()->toArray());
		$users = $restored->getCollection('users');
		self::assertInstanceOf(UsersCollection::class, $users);
		self::assertSame($users->idAtHydration, $users->getField('id'));
		self::assertSame($users->postsAtHydration, $users->getRelation('posts'));
		self::assertSame($users->idAtHydration, $users->getFields()->get('id'));
		self::assertSame($users->postsAtHydration, $users->getRelations()->get('posts'));
	}

	public function testCacheCannotAdoptLiveNodesFromAnotherRegistry(): void
	{
		$source = new Definitions();
		$usersDraft = $source->collection('users')->field('id', 'int')->end();
		$usersDraft->hasOne('manager', 'users')->innerKey('id')->outerKey('id');
		$built = $source->build();
		$users = $built->getCollection('users');
		$id = $users?->getField('id');
		$manager = $users?->getRelation('manager');

		foreach ([
			$users,
			['class' => Collection::class, 'fields' => ['id' => $id]],
			['class' => Collection::class, 'relations' => ['manager' => $manager]],
		] as $payload) {
			try {
				Registry::fromArray([
					'kind' => Registry::FORMAT_KIND,
					'version' => Registry::FORMAT_VERSION,
					'collections' => ['users' => $payload],
				])->getCollection('users');
				self::fail('A cache entry must never reuse a foreign node.');
			} catch (InvalidDefinitionDataException $exception) {
				self::assertStringContainsString('must be an array', $exception->getMessage());
			}
		}
	}

	public function testTypedValuesLikeStorageTypeAndSqlDefaultStayTypedInMemoryAndNormalizeOnExport(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$uuid = StorageType::uuid();
		$now = SqlDefault::currentTimestamp();

		$field = $users->field('external_id', 'string')
			->dataType($uuid)
			->default($now);

		self::assertSame($uuid, $field->getDataType());
		self::assertSame($now, $field->getDefault());

		$exported = $definitions->build()->toArray();
		self::assertPlainData($exported);
		self::assertIsArray($exported['collections']['users']['fields']['external_id']['data_type']);
		self::assertIsArray($exported['collections']['users']['fields']['external_id']['default']);

		$restoredField = Registry::fromArray($exported)->getCollection('users')?->getField('external_id');
		self::assertNotNull($restoredField);
		self::assertInstanceOf(StorageType::class, $restoredField->getDataType());
		self::assertTrue($uuid->equals($restoredField->getDataType()));
		self::assertInstanceOf(SqlDefault::class, $restoredField->getDefault());
		self::assertTrue($now->equals($restoredField->getDefault()));
	}

	public function testCustomSubclassesAndPluginsWithTypedStateRoundTripCleanly(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');

		$users->extend(MutableAuditDefinitionPlugin::class)
			->enabled(true)
			->actorField('updated_by')
			->end();

		$field = $users->field('code', 'string', MutablePatternField::class);
		self::assertInstanceOf(MutablePatternField::class, $field);
		$field->pattern('^[A-Z0-9]+$');

		$field->extend(MutableUiDefinitionPlugin::class)
			->display(MutableBadgeDisplay::class)
				->type('badge')
				->pill(true)
				->end()
			->interface(MutableMaskedInputInterface::class)
				->mask('AAA-999')
				->end()
			->end();

		$exported = $definitions->build()->toArray();
		self::assertPlainData($exported);
		self::assertNoPhpReferences($exported);

		$restored = Registry::fromArray($exported);
		$restoredUsers = $restored->getCollection('users');
		self::assertNotNull($restoredUsers);

		$audit = $restoredUsers->getPlugin(AuditDefinitionPlugin::class);
		self::assertInstanceOf(AuditDefinitionPlugin::class, $audit);
		self::assertTrue($audit->isEnabled());
		self::assertSame('updated_by', $audit->getActorField());

		$restoredField = $restoredUsers->getField('code');
		self::assertInstanceOf(PatternField::class, $restoredField);
		self::assertSame('^[A-Z0-9]+$', $restoredField->getPattern());

		$ui = $restoredField->getPlugin(UiDefinitionPlugin::class);
		$display = $ui?->getDisplay();
		self::assertInstanceOf(BadgeDisplay::class, $display);
		self::assertTrue($display->isPill());
		self::assertSame(['pill' => true], $display->getOptions());

		$interface = $ui?->getInterface();
		self::assertInstanceOf(MaskedInputInterface::class, $interface);
		self::assertSame('AAA-999', $interface->getMask());
		self::assertSame(['mask' => 'AAA-999'], $interface->getOptions());

		self::assertSame($exported, $restored->toArray());
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	private static function assertNoPhpReferences(array $data, string $path = 'root'): void
	{
		foreach ($data as $key => $value) {
			$nestedPath = sprintf('%s[%s]', $path, (string) $key);
			self::assertNull(
				ReflectionReference::fromArrayElement($data, $key),
				sprintf('Unexpected PHP reference found in exported data at %s.', $nestedPath),
			);

			if (is_array($value)) {
				self::assertNoPhpReferences($value, $nestedPath);
			}
		}
	}
}

final class UsersCollection extends Collection
{
	public ?FieldInterface $idAtHydration = null;

	public ?RelationInterface $postsAtHydration = null;

	protected function hydrateState(array $state): void
	{
		$this->idAtHydration = $this->getFields()->get('id');
		$this->postsAtHydration = $this->getRelations()->get('posts');

		parent::hydrateState($state);
	}
}

class AuditDefinitionPlugin extends DefinitionPlugin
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

final class MutableAuditDefinitionPlugin extends AuditDefinitionPlugin implements MutableDefinitionInterface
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
		return AuditDefinitionPlugin::class;
	}
}

class PatternField extends Field
{
	protected ?string $pattern = null;

	public function getPattern(): ?string
	{
		return $this->pattern;
	}

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'pattern' => $this->pattern,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('pattern', $state)) {
			$this->pattern = is_string($state['pattern']) ? $state['pattern'] : null;
		}
	}
}

final class MutablePatternField extends PatternField implements MutableDefinitionInterface
{
	use MutableFieldTrait;

	public function pattern(?string $pattern): self
	{
		$this->pattern = $pattern;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return PatternField::class;
	}
}

class BadgeDisplay extends RawDisplay
{
	protected bool $pill = false;

	public function isPill(): bool
	{
		return $this->pill;
	}

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'pill' => $this->pill,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('pill', $state)) {
			$this->pill = (bool) $state['pill'];
		}
	}
}

final class MutableBadgeDisplay extends BadgeDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	public function pill(bool $pill): self
	{
		$this->pill = $pill;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return BadgeDisplay::class;
	}
}

class MaskedInputInterface extends AbstractInterface
{
	protected ?string $mask = null;

	public function getMask(): ?string
	{
		return $this->mask;
	}

	protected function exportState(): array
	{
		return [
			'mask' => $this->mask,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('mask', $state)) {
			$this->mask = is_string($state['mask']) ? $state['mask'] : null;
		}
	}
}

final class MutableMaskedInputInterface extends MaskedInputInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function mask(?string $mask): self
	{
		$this->mask = $mask;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return MaskedInputInterface::class;
	}
}
