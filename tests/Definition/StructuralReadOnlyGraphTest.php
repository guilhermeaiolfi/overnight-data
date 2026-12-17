<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Database\Sql\Dialect\SqliteDialect;
use ON\Data\Database\Sql\SqlCommandCompiler;
use ON\Data\DataRuntime;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\BooleanDisplay;
use ON\Data\Definition\Display\MutableBooleanDisplay;
use ON\Data\Definition\Display\MutableRawDisplay;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\FieldMap;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Field\MutableField;
use ON\Data\Definition\Field\MutableFieldTrait;
use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Interface\MutableDropdownInterface;
use ON\Data\Definition\Interface\MutableTextareaInterface;
use ON\Data\Definition\Interface\TextareaInterface;
use ON\Data\Definition\Metadata\MetadataMap;
use ON\Data\Definition\Metadata\MutableMetadataMap;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Plugin\MutableCycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutablePluginTrait;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Relation\MutableFirstOfManyRelation;
use ON\Data\Definition\Relation\MutableHasManyRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\Definition\Relation\MutableM2MThrough;
use ON\Data\Definition\Relation\MutableRelation;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationMap;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\MapBuilder;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FieldGeneratorApplier;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Session;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Join;
use ON\Data\Query\JoinType;
use function ON\Data\Query\query;
use ON\Data\Query\Schema\ClassRepresentationSchemaCompiler;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use stdClass;
use Tests\ON\Data\Fixture\CustomCollection;
use Tests\ON\Data\Fixture\CustomDisplay;
use Tests\ON\Data\Fixture\CustomField;
use Tests\ON\Data\Fixture\CustomInterface;
use Tests\ON\Data\Fixture\CustomMutableCollection;
use Tests\ON\Data\Fixture\CustomMutableDisplay;
use Tests\ON\Data\Fixture\CustomMutableField;
use Tests\ON\Data\Fixture\CustomMutableInterface;
use Tests\ON\Data\Fixture\CustomMutableOwnedRelation;
use Tests\ON\Data\Fixture\CustomMutableRelation;
use Tests\ON\Data\Fixture\CustomOwnedRelation;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\Fixture\CustomRelationOptions;
use Tests\ON\Data\Fixture\ValuePlugin;

final class StructuralReadOnlyGraphTest extends TestCase
{
	/**
	 * @return array<string, array{0: bool}>
	 */
	public static function registryModeProvider(): array
	{
		return [
			'cold built registry' => [false],
			'warm restored registry' => [true],
		];
	}

	#[DataProvider('registryModeProvider')]
	public function testBuiltAndRestoredRuntimeGraphHydratesOnlyStructurallyReadOnlyClasses(bool $warmRestored): void
	{
		$definitions = new Definitions();
		$definitions->metadata('app.env', 'prod');

		$definitions->collection('users')
			->primaryKey('id')
			->metadata('domain', 'accounts')
			->extend(ValuePlugin::class, 'soft_deleted')
			->extend(MutableCycleCollectionPlugin::class)
				->entity(stdClass::class)
				->end()
			->field('id', 'int')->end()
			->field('name', 'string')
				->metadata('label', 'Name')
				->extend(MutableUiDefinitionPlugin::class)
					->display(MutableBooleanDisplay::class)->labelOn('Yes')->end()
					->interface(MutableTextareaInterface::class)->placeholder('Enter name')->end()
					->end()
				->end()
			->field('flag', 'string')
				->extend(MutableUiDefinitionPlugin::class)
					->display(MutableRawDisplay::class)->end()
					->interface(MutableDropdownInterface::class)->placeholder('Pick')->end()
					->end()
				->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end()
			->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->end()
			->relation('latest_post', MutableFirstOfManyRelation::class)
				->collection('posts')
				->innerKey('id')
				->outerKey('user_id')
				->end();

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author', 'users')
				->innerKey('user_id')
				->outerKey('id')
				->metadata('rel', 'author')
				->end()
			->relation('tags', MutableM2MRelation::class)
				->collection('tags')
				->innerKey('id')
				->outerKey('id')
				->through('post_tags')
					->innerKey('post_id')
					->outerKey('tag_id')
					->end()
				->end();

		$definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();

		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end();

		$definitions->collection('post_tags')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();

		$built = $definitions->build();
		$registry = $warmRestored ? Registry::fromArray($built->toArray()) : $built;

		// Root Registry is read-only
		self::assertSame(1, (new ReflectionMethod($registry, 'metadata'))->getNumberOfParameters());
		self::assertFalse(method_exists($registry, 'collection'));

		// Collection & maps are exact read-only classes (not Mutable*)
		$users = $registry->getCollection('users');
		self::assertInstanceOf(Collection::class, $users);
		self::assertSame(Collection::class, $users::class);
		self::assertNotInstanceOf(MutableDefinitionInterface::class, $users);
		self::assertSame(FieldMap::class, $users->getFields()::class);
		self::assertSame(RelationMap::class, $users->getRelations()::class);
		self::assertFalse(method_exists($users, 'table'));
		self::assertFalse(method_exists($users, 'field'));
		self::assertFalse(method_exists($users, 'relation'));
		self::assertFalse(method_exists($users, 'hasMany'));
		self::assertFalse(method_exists($users, 'hasOne'));
		self::assertFalse(method_exists($users, 'belongsTo'));
		self::assertFalse(method_exists($users, 'primaryKey'));
		self::assertFalse(method_exists($users, 'index'));
		self::assertFalse(method_exists($users, 'extend'));
		self::assertFalse(method_exists($users, 'end'));
		self::assertSame(1, (new ReflectionMethod($users, 'metadata'))->getNumberOfParameters());
		self::assertFalse(method_exists($users->getFields(), 'createOrReturn'));
		self::assertFalse(method_exists($users->getRelations(), 'createOrReturn'));

		// Plugins on Collection
		$cycle = $users->getPlugin(CycleCollectionPlugin::class);
		self::assertNotNull($cycle);
		self::assertSame(CycleCollectionPlugin::class, $cycle::class);
		self::assertNotInstanceOf(MutableDefinitionInterface::class, $cycle);
		self::assertFalse(method_exists($cycle, 'entity'));
		self::assertFalse(method_exists($cycle, 'scope'));
		self::assertFalse(method_exists($cycle, 'repository'));
		self::assertFalse(method_exists($cycle, 'mapper'));
		self::assertFalse(method_exists($cycle, 'end'));
		self::assertNull($users->getPlugin(MutableCycleCollectionPlugin::class));

		$valuePlugin = $users->getPlugin(ValuePlugin::class);
		self::assertNotNull($valuePlugin);
		self::assertSame('soft_deleted', $valuePlugin->getValue());
		self::assertFalse(method_exists($valuePlugin, 'value'));
		self::assertFalse(method_exists($valuePlugin, 'end'));

		// Field & schema methods
		$nameField = $users->getField('name');
		self::assertNotNull($nameField);
		self::assertSame(Field::class, $nameField::class);
		self::assertNotInstanceOf(MutableDefinitionInterface::class, $nameField);
		foreach ([
			'type', 'column', 'alias', 'hidden', 'autoIncrement', 'generator',
			'nullable', 'unique', 'indexed', 'numericPrecision', 'numericScale',
			'decimal', 'unsigned', 'dataType', 'default', 'defaultValue',
			'maxLength', 'filterable', 'searchable', 'sensible', 'required',
			'typecast', 'validation', 'description', 'setGeneratedFromRelation',
			'extend', 'end', 'runtimeClass',
		] as $forbiddenMethod) {
			self::assertFalse(method_exists($nameField, $forbiddenMethod), "Runtime Field should not expose {$forbiddenMethod}().");
		}
		self::assertSame(1, (new ReflectionMethod($nameField, 'metadata'))->getNumberOfParameters());

		// UI plugin & widgets
		$ui = $nameField->getPlugin(UiDefinitionPlugin::class);
		self::assertNotNull($ui);
		self::assertSame(UiDefinitionPlugin::class, $ui::class);
		self::assertNotInstanceOf(MutableDefinitionInterface::class, $ui);
		self::assertFalse(method_exists($ui, 'display'));
		self::assertFalse(method_exists($ui, 'interface'));
		self::assertFalse(method_exists($ui, 'end'));

		$boolDisplay = $ui->getDisplay();
		self::assertNotNull($boolDisplay);
		self::assertSame(BooleanDisplay::class, $boolDisplay::class);
		self::assertNotInstanceOf(MutableDefinitionInterface::class, $boolDisplay);
		self::assertFalse(method_exists($boolDisplay, 'labelOn'));
		self::assertFalse(method_exists($boolDisplay, 'type'));
		self::assertFalse(method_exists($boolDisplay, 'setOptions'));
		self::assertFalse(method_exists($boolDisplay, 'end'));

		$textareaInterface = $ui->getInterface();
		self::assertNotNull($textareaInterface);
		self::assertSame(TextareaInterface::class, $textareaInterface::class);
		self::assertNotInstanceOf(MutableDefinitionInterface::class, $textareaInterface);
		self::assertFalse(method_exists($textareaInterface, 'placeholder'));
		self::assertFalse(method_exists($textareaInterface, 'trim'));
		self::assertFalse(method_exists($textareaInterface, 'limit'));
		self::assertFalse(method_exists($textareaInterface, 'setOptions'));
		self::assertFalse(method_exists($textareaInterface, 'end'));

		$dropdown = $users->getField('flag')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertNotNull($dropdown);
		self::assertSame(DropdownInterface::class, $dropdown::class);
		self::assertFalse(method_exists($dropdown, 'choices'));
		self::assertFalse(method_exists($dropdown, 'allowOther'));
		self::assertFalse(method_exists($dropdown, 'setOptions'));

		// Relations & M2MThrough
		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);

		$author = $posts->getRelation('author');
		self::assertNotNull($author);
		self::assertSame(BelongsToRelation::class, $author::class);
		self::assertNotInstanceOf(MutableDefinitionInterface::class, $author);
		foreach ([
			'collection', 'innerKey', 'outerKey', 'nullable', 'cascade',
			'foreignKey', 'onDelete', 'onUpdate', 'exclusive', 'load',
			'loader', 'persistencePlanner', 'where', 'orderBy', 'extend',
			'end', 'resetKeyPairing', 'runtimeClass',
		] as $forbiddenMethod) {
			self::assertFalse(method_exists($author, $forbiddenMethod), "Runtime relation should not expose {$forbiddenMethod}().");
		}
		self::assertSame(1, (new ReflectionMethod($author, 'metadata'))->getNumberOfParameters());

		self::assertSame(HasManyRelation::class, $users->getRelation('posts')?->getName() !== null ? $users->getRelation('posts')::class : null);
		self::assertSame(HasOneRelation::class, $users->getRelation('profile')::class);
		self::assertSame(FirstOfManyRelation::class, $users->getRelation('latest_post')::class);

		$tags = $posts->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $tags);
		self::assertSame(M2MRelation::class, $tags::class);
		self::assertFalse(method_exists($tags, 'through'));
		self::assertFalse(method_exists($tags, 'collectionFactory'));

		$through = $tags->getThrough();
		self::assertSame(M2MThrough::class, $through::class);
		self::assertNotInstanceOf(MutableDefinitionInterface::class, $through);
		foreach (['collection', 'innerKey', 'outerKey', 'where', 'end', 'resetKeyPairing'] as $forbiddenMethod) {
			self::assertFalse(method_exists($through, $forbiddenMethod), "Runtime M2MThrough should not expose {$forbiddenMethod}().");
		}
	}

	public function testReadOnlyMetadataMapExposesNoMutatorsWhileMutableMetadataMapDoes(): void
	{
		$readOnly = new MetadataMap(['k' => 'v']);
		self::assertSame('v', $readOnly->get('k'));
		self::assertTrue($readOnly->has('k'));
		self::assertFalse(method_exists($readOnly, 'set'));
		self::assertFalse(method_exists($readOnly, 'remove'));

		$mutable = new MutableMetadataMap(['k' => 'v']);
		$mutable->set('k', 'updated');
		self::assertSame('updated', $mutable->get('k'));
		$mutable->remove('k');
		self::assertFalse($mutable->has('k'));
	}

	public function testMutableCollectionImplementsCollectionInterfaceAndIsRejectedAcrossAllRuntimeBoundaries(): void
	{
		$definitions = new Definitions();
		$draft = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$builtRegistry = $definitions->build();
		$builtUsers = $builtRegistry->getCollection('users');
		self::assertNotNull($builtUsers);

		self::assertInstanceOf(CollectionInterface::class, $draft);
		self::assertInstanceOf(Collection::class, $draft);
		self::assertInstanceOf(MutableCollection::class, $draft);
		self::assertFalse($draft->isBuilt());
		self::assertTrue($builtUsers->isBuilt());

		$builtQuery = new SelectQuery($builtUsers);
		$builtSchema = new RepresentationSchema($builtUsers);
		$queryExecutor = new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				return [];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return null;
			}

			public function iterate(SelectQuery $query): iterable
			{
				return [];
			}
		};
		$commandExecutor = new class () implements CommandExecutorInterface {
			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(0);
			}
		};
		$runtime = new DataRuntime($queryExecutor, $commandExecutor);
		$session = new Session($commandExecutor);
		$scope = new Scope('active', static fn (FieldSourceInterface $source) => x()->gt($source->field('id'), 0));
		$join = $builtQuery->join($builtUsers, name: 'other');
		$builtInsert = new InsertCommand($builtUsers, ['id' => 1]);

		$boundaries = [
			'query() helper' => static fn () => query($draft),
			'SelectQuery constructor' => static fn () => new SelectQuery($draft),
			'DataRuntime::query()' => static fn () => $runtime->query($draft),
			'SelectQuery::related()' => static fn () => $builtQuery->related($draft),
			'Join constructor' => static fn () => new Join($builtQuery, $builtQuery, $draft, JoinType::INNER, 'u2'),
			'SelectQuery::join()' => static fn () => $builtQuery->join($draft),
			'Join::preserveParentWhenScoped()' => static fn () => $join->preserveParentWhenScoped($builtUsers, $draft),
			'CollectionFieldSource constructor' => static fn () => new CollectionFieldSource($draft),
			'ScopeSet::with()' => static fn () => ScopeSet::empty()->with($draft, $scope),
			'Key constructor' => static fn () => new Key($draft, ['id' => 1]),
			'MutableCollection::getKey()' => static fn () => $draft->getKey(1),
			'MutableCollection::getKeyFromRecord()' => static fn () => $draft->getKeyFromRecord(['id' => 1]),
			'RepresentationSchema constructor' => static fn () => new RepresentationSchema($draft),
			'RepresentationSchema::forPrimaryKey()' => static fn () => RepresentationSchema::forPrimaryKey($draft),
			'RepresentationFieldSchema constructor' => static fn () => new RepresentationFieldSchema('name', $draft, 'name'),
			'RepresentationRelationSchema constructor' => static fn () => new RepresentationRelationSchema('self', $draft, 'self', $builtSchema),
			'RepresentationSource constructor' => static fn () => new RepresentationSource([], $draft, []),
			'ClassRepresentationSchemaCompiler::compile()' => static fn () => (new ClassRepresentationSchemaCompiler())->compile($draft, stdClass::class),
			'Session::identify()' => static fn () => $session->identify($draft, 1),
			'RecordState::new()' => static fn () => RecordState::new($draft, ['name' => 'Ada']),
			'RecordSnapshot constructor' => static fn () => new RecordSnapshot($draft, null, null, RecordLifecycle::NEW, [], []),
			'RecordSnapshot::new()' => static fn () => RecordSnapshot::new($draft, ['name' => 'Ada']),
			'RowTarget::collection()' => static fn () => RowTarget::collection($draft),
			'RowTarget::unique()' => static fn () => RowTarget::unique($draft, ['id' => 1]),
			'RowEffect::insert()' => static fn () => RowEffect::insert($draft, ['name' => 'Ada']),
			'InsertCommand constructor' => static fn () => new InsertCommand($draft, ['name' => 'Ada']),
			'UpdateCommand constructor' => static fn () => new UpdateCommand($draft, ['id' => 1], ['name' => 'Ada']),
			'DeleteCommand constructor' => static fn () => new DeleteCommand($draft, ['id' => 1]),
			'FieldGeneratorApplier::generate()' => static fn () => (new FieldGeneratorApplier())->generate($draft, [], When::INSERT),
			'FieldGeneratorApplier::pendingFieldNames()' => static fn () => (new FieldGeneratorApplier())->pendingFieldNames($draft, [], When::INSERT),
			'ExecutedWrite constructor' => static fn () => new ExecutedWrite(RowEffectOperation::Insert, $draft, null, [], [], [], [], $builtInsert, new CommandResult(1), false),
			'MapBuilder constructor with authoring collection' => static fn () => new MapBuilder(['id' => 1], ConversionGateway::createDefault(), arguments: [$draft]),
			'map()->args() with authoring collection' => static fn () => map(['id' => 1])->args($draft),
			'SqlCommandCompiler::selectReadback()' => static fn () => (new SqlCommandCompiler(new SqliteDialect(), ''))->selectReadback($draft, [$builtUsers->getField('id')], ['id' => 1]),
			'MutableCollection::getRegistry()' => static fn () => $draft->getRegistry(),
		];

		foreach ($boundaries as $label => $call) {
			try {
				$call();
				self::fail(sprintf('Expected UnbuiltDefinitionException for %s.', $label));
			} catch (UnbuiltDefinitionException $exception) {
				self::assertStringContainsString('build()', $exception->getMessage(), $label);
			}
		}

		self::assertSame([], $join->getPreserveParentScopeCollections());
		self::assertSame(1, $builtUsers->getKey(1)->getValue());
		self::assertSame($builtUsers, (new SelectQuery($builtUsers))->getCollection());
		self::assertSame(['id' => 1, 'name' => 'Ada'], map(['id' => '1', 'name' => 'Ada'], WireRepresentation::class)->args($builtUsers)->to([]));

		// Keyless authoring collection still throws UnbuiltDefinitionException (not PrimaryKeyNotDefinedException)
		$keylessDraft = $definitions->collection('audit_logs')->field('event', 'string')->end();

		try {
			$keylessDraft->getKey(1);
			self::fail('Expected UnbuiltDefinitionException for keyless authoring collection.');
		} catch (UnbuiltDefinitionException $exception) {
			self::assertStringContainsString('build()', $exception->getMessage());
		}
	}

	public function testBuildFromRestoredDefinitionsConvertsUntouchedPendingPluginsWidgetsThroughAndCustomChildrenToRuntimeClasses(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->extend(MutableCycleCollectionPlugin::class)->entity(stdClass::class)->end()
			->field('id', 'int')->end()
			->field('bio', 'string')
				->extend(MutableUiDefinitionPlugin::class)
					->display(MutableBooleanDisplay::class)->labelOn('Y')->end()
					->interface(MutableTextareaInterface::class)->placeholder('Bio')->end()
					->end()
				->end()
			->relation('tags', MutableM2MRelation::class)
				->collection('tags')
				->innerKey('id')
				->outerKey('id')
				->through('user_tags')
					->innerKey('user_id')
					->outerKey('tag_id')
					->end()
				->end()
			->relation('owned', CustomMutableOwnedRelation::class)
				->collection('tags')
				->innerKey('id')
				->outerKey('id')
				->options()->strategy('eager')->flags(['v' => 1])->end()
				->end();
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('user_tags')->field('user_id', 'int')->end()->field('tag_id', 'int')->end();

		// Round-trip authoring source without touching any nested plugins, widgets, through, or options before build()
		$restoredSource = Definitions::fromArray($definitions->toArray());
		$built = $restoredSource->build();
		$warm = Registry::fromArray($built->toArray());

		foreach ([$built, $warm] as $registry) {
			$users = $registry->getCollection('users');
			self::assertNotNull($users);
			self::assertSame(Collection::class, $users::class);
			self::assertSame(CycleCollectionPlugin::class, $users->getPlugin(CycleCollectionPlugin::class)::class);

			$bio = $users->getField('bio');
			self::assertNotNull($bio);
			self::assertSame(Field::class, $bio::class);
			$ui = $bio->getPlugin(UiDefinitionPlugin::class);
			self::assertNotNull($ui);
			self::assertSame(UiDefinitionPlugin::class, $ui::class);
			self::assertSame(BooleanDisplay::class, $ui->getDisplay()::class);
			self::assertSame(TextareaInterface::class, $ui->getInterface()::class);

			$tags = $users->getRelation('tags');
			self::assertInstanceOf(M2MRelation::class, $tags);
			self::assertSame(M2MRelation::class, $tags::class);
			self::assertSame(M2MThrough::class, $tags->getThrough()::class);

			$owned = $users->getRelation('owned');
			self::assertInstanceOf(CustomOwnedRelation::class, $owned);
			self::assertSame(CustomOwnedRelation::class, $owned::class);
			$options = $owned->getOptions();
			self::assertNotNull($options);
			self::assertSame(CustomRelationOptions::class, $options::class);
			self::assertSame('eager', $options->getStrategy());
			self::assertFalse(method_exists($options, 'strategy'));
		}
	}

	public function testRuntimeClassSettersRejectMutableClassesAndBareMutableRelationRequiresRuntimeClass(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');

		try {
			$users->runtimeClass(MutableCollection::class);
			self::fail('Expected MutableCollection to be rejected by runtimeClass().');
		} catch (InvalidDefinitionClassException) {
			$this->addToAssertionCount(1);
		}

		try {
			$users->field('id', 'int')->runtimeClass(MutableField::class);
			self::fail('Expected MutableField to be rejected by runtimeClass().');
		} catch (InvalidDefinitionClassException) {
			$this->addToAssertionCount(1);
		}

		try {
			$users->hasMany('posts', 'posts')->runtimeClass(MutableHasManyRelation::class);
			self::fail('Expected MutableHasManyRelation to be rejected by runtimeClass().');
		} catch (InvalidDefinitionClassException) {
			$this->addToAssertionCount(1);
		}

		$bare = new Definitions();
		$bare->collection('users')->field('id', 'int')->end()
			->relation('custom', MutableRelation::class)->collection('users')->end();

		$this->expectException(InvalidDefinitionClassException::class);
		$this->expectExceptionMessage('runtimeClass');
		$bare->build();
	}

	public function testUnguardedCustomHasManyAuthoringHelperDoesNotLeakIntoColdOrWarmRegistry(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->relation('active_posts', UnguardedActiveHasManyRelation::class)
				->collection('posts')
				->innerKey('id')
				->outerKey('user_id')
				->onlyActive()
				->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('active', 'bool')->end();

		// Cold build from live Definitions AND from restored Definitions::fromArray()
		$cold = $definitions->build();
		$rebuiltFromSource = Definitions::fromArray($definitions->toArray())->build();
		$warm = Registry::fromArray($cold->toArray());

		foreach ([$cold, $rebuiltFromSource, $warm] as $registry) {
			$relation = $registry->getCollection('users')?->getRelation('active_posts');
			self::assertInstanceOf(HasManyRelation::class, $relation);
			self::assertSame(HasManyRelation::class, $relation::class);
			self::assertNotInstanceOf(UnguardedActiveHasManyRelation::class, $relation);
			self::assertNotInstanceOf(MutableHasManyRelation::class, $relation);
			self::assertFalse(method_exists($relation, 'onlyActive'));
			self::assertFalse(method_exists($relation, 'where'));
			self::assertSame(['active' => true], $relation->getWhere());
		}
	}

	public function testWarmRestoreRejectsMutableAuthoringClassDiscriminatorsAcrossGraph(): void
	{
		$tamperedCases = [
			'mutable collection' => [
				'collections' => [
					'users' => ['class' => MutableCollection::class, 'table' => 'users'],
				],
				'access' => static fn (Registry $r) => $r->getCollection('users'),
			],
			'mutable field' => [
				'collections' => [
					'users' => [
						'class' => Collection::class,
						'fields' => ['id' => ['class' => MutableField::class, 'type' => 'int']],
					],
				],
				'access' => static fn (Registry $r) => $r->getCollection('users')?->getField('id'),
			],
			'mutable relation' => [
				'collections' => [
					'users' => [
						'class' => Collection::class,
						'relations' => ['posts' => ['class' => UnguardedActiveHasManyRelation::class]],
					],
				],
				'access' => static fn (Registry $r) => $r->getCollection('users')?->getRelation('posts'),
			],
			'mutable through' => [
				'collections' => [
					'users' => [
						'class' => Collection::class,
						'relations' => [
							'tags' => [
								'class' => M2MRelation::class,
								'through' => ['class' => MutableM2MThrough::class],
							],
						],
					],
				],
				'access' => static function (Registry $r): void {
					$rel = $r->getCollection('users')?->getRelation('tags');
					if ($rel instanceof M2MRelation) {
						$rel->getThrough();
					}
				},
			],
			'mutable plugin' => [
				'collections' => [
					'users' => [
						'class' => Collection::class,
						'extend' => [
							CycleCollectionPlugin::class => ['class' => MutableCycleCollectionPlugin::class],
						],
					],
				],
				'access' => static fn (Registry $r) => $r->getCollection('users')?->getPlugin(CycleCollectionPlugin::class),
			],
			'mutable plugin under mutable key' => [
				'collections' => [
					'users' => [
						'class' => Collection::class,
						'extend' => [
							MutableCycleCollectionPlugin::class => ['class' => MutableCycleCollectionPlugin::class],
						],
					],
				],
				'access' => static fn (Registry $r) => $r->getCollection('users')?->getPlugin(MutableCycleCollectionPlugin::class),
			],
			'mutable display' => [
				'collections' => [
					'users' => [
						'class' => Collection::class,
						'fields' => [
							'name' => [
								'class' => Field::class,
								'type' => 'string',
								'extend' => [
									UiDefinitionPlugin::class => [
										'class' => UiDefinitionPlugin::class,
										'display' => ['class' => MutableBooleanDisplay::class],
									],
								],
							],
						],
					],
				],
				'access' => static fn (Registry $r) => $r->getCollection('users')?->getField('name')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay(),
			],
			'mutable interface' => [
				'collections' => [
					'users' => [
						'class' => Collection::class,
						'fields' => [
							'name' => [
								'class' => Field::class,
								'type' => 'string',
								'extend' => [
									UiDefinitionPlugin::class => [
										'class' => UiDefinitionPlugin::class,
										'interface' => ['class' => MutableTextareaInterface::class],
									],
								],
							],
						],
					],
				],
				'access' => static fn (Registry $r) => $r->getCollection('users')?->getField('name')?->getPlugin(UiDefinitionPlugin::class)?->getInterface(),
			],
		];

		foreach ($tamperedCases as $label => $case) {
			$registry = Registry::fromArray([
				'kind' => Registry::FORMAT_KIND,
				'version' => Registry::FORMAT_VERSION,
				'collections' => $case['collections'],
			]);

			try {
				($case['access'])($registry);
				self::fail(sprintf('Expected InvalidDefinitionClassException for tampered warm cache (%s).', $label));
			} catch (InvalidDefinitionClassException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAuthoringRejectsReadOnlyClassesDirectlyAndDirectsToMutableOrRuntimeClass(): void
	{
		$definitions = new Definitions();

		try {
			$definitions->collection('users', CustomCollection::class);
			self::fail('Expected read-only collection class to be rejected in Definitions::collection().');
		} catch (InvalidDefinitionClassException $e) {
			self::assertStringContainsString('runtimeClass', $e->getMessage());
		}

		$users = $definitions->collection('users');

		try {
			$users->field('id', 'int', CustomField::class);
			self::fail('Expected read-only field class to be rejected in MutableCollection::field().');
		} catch (InvalidDefinitionClassException $e) {
			self::assertStringContainsString('runtimeClass', $e->getMessage());
		}

		try {
			$users->relation('posts', HasManyRelation::class);
			self::fail('Expected read-only relation class to be rejected in MutableCollection::relation().');
		} catch (InvalidDefinitionClassException $e) {
			self::assertStringContainsString('MutableDefinitionInterface', $e->getMessage());
		}

		try {
			$users->extend(CycleCollectionPlugin::class);
			self::fail('Expected read-only plugin class to be rejected in 1-arg extend().');
		} catch (InvalidDefinitionClassException $e) {
			self::assertStringContainsString('MutableDefinitionInterface', $e->getMessage());
		}

		$ui = $users->field('name', 'string')->extend(MutableUiDefinitionPlugin::class);

		try {
			$ui->display(BooleanDisplay::class);
			self::fail('Expected read-only display class to be rejected in display().');
		} catch (InvalidDefinitionClassException $e) {
			self::assertStringContainsString('MutableDefinitionInterface', $e->getMessage());
		}

		try {
			$ui->interface(TextareaInterface::class);
			self::fail('Expected read-only interface class to be rejected in interface().');
		} catch (InvalidDefinitionClassException $e) {
			self::assertStringContainsString('MutableDefinitionInterface', $e->getMessage());
		}
	}

	public function testReadsNeverMutateOnAuthoringOrRuntimeNodes(): void
	{
		$definitions = new Definitions();
		$draft = $definitions->collection('items')
			->primaryKey('id')
			->field('id', 'int')
				->extend(MutableUiDefinitionPlugin::class)->end()
				->end();

		$draftField = $draft->getField('id');
		self::assertInstanceOf(MutableField::class, $draftField);
		$draftUi = $draftField->getPlugin(UiDefinitionPlugin::class);
		self::assertInstanceOf(MutableUiDefinitionPlugin::class, $draftUi);

		$beforeDraft = $definitions->toArray();
		self::assertNull($draftUi->getDisplay());
		self::assertNull($draftUi->getInterface());
		self::assertFalse($draftUi->hasDisplay());
		self::assertFalse($draftUi->hasInterface());
		self::assertNull($definitions->metadata('missing.path'));
		self::assertNull($draft->metadata('missing.path'));
		self::assertNull($draftField->metadata('missing.path'));
		self::assertSame($beforeDraft, $definitions->toArray());

		$registry = $definitions->build();
		$beforeRuntime = $registry->toArray();
		$runtimeItem = $registry->getCollection('items');
		self::assertNotNull($runtimeItem);
		$runtimeField = $runtimeItem->getField('id');
		self::assertNotNull($runtimeField);
		$runtimeUi = $runtimeField->getPlugin(UiDefinitionPlugin::class);
		self::assertInstanceOf(UiDefinitionPlugin::class, $runtimeUi);

		self::assertNull($runtimeUi->getDisplay());
		self::assertNull($runtimeUi->getInterface());
		self::assertFalse($runtimeUi->hasDisplay());
		self::assertFalse($runtimeUi->hasInterface());
		self::assertNull($registry->metadata('missing.path'));
		self::assertNull($runtimeItem->metadata('missing.path'));
		self::assertNull($runtimeField->metadata('missing.path'));
		self::assertSame($beforeRuntime, $registry->toArray());
	}

	public function testCustomMutableCollectionRuntimeClassAndDefinitionsHooksWorkEndToEnd(): void
	{
		$hooksLog = [];

		$definitions = new class ($hooksLog) extends Definitions {
			/** @param list<string> $hooksLog */
			public function __construct(
				private array &$hooksLog,
			) {
				parent::__construct();
			}

			protected function defaultCollectionClass(): string
			{
				return CustomMutableCollection::class;
			}

			protected function defaultRegistryClass(): string
			{
				return StructuralTestCustomRegistry::class;
			}

			protected function beforeGenerate(DefinitionBuildContext $context): void
			{
				$this->hooksLog[] = 'before:' . ($context->getCollection('posts')?->hasField('user_id') ? 'has_fk' : 'no_fk');
				$context->getDefinitions()->metadata('build.before', true);
			}

			protected function afterGenerate(DefinitionBuildContext $context): void
			{
				$this->hooksLog[] = 'after:' . ($context->getCollection('posts')?->hasField('user_id') ? 'has_fk' : 'no_fk');
				$context->getDefinitions()->metadata('build.after', true);
				$context->getCollection('posts')?->field('generated_marker', 'string')->end();
			}
		};

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int', CustomMutableField::class)->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end();
		$definitions->collection('plain_custom_runtime', MutableCollection::class)
			->runtimeClass(CustomCollection::class)
			->field('code', 'string')->runtimeClass(CustomField::class)->end();

		$registry = $definitions->build();

		self::assertInstanceOf(StructuralTestCustomRegistry::class, $registry);
		self::assertSame(['before:no_fk', 'after:has_fk'], $hooksLog);
		self::assertTrue($registry->metadata('build.before'));
		self::assertTrue($registry->metadata('build.after'));
		self::assertTrue($registry->getCollection('posts')?->hasField('generated_marker'));
		self::assertSame(CustomCollection::class, $registry->getCollection('users')::class);
		self::assertSame(CustomCollection::class, $registry->getCollection('plain_custom_runtime')::class);
		self::assertSame(CustomField::class, $registry->getCollection('users')?->getField('id')::class);
		self::assertSame(CustomField::class, $registry->getCollection('plain_custom_runtime')?->getField('code')::class);

		// Hook edits stayed isolated from source Definitions
		self::assertNull($definitions->metadata('build.before'));
		self::assertNull($definitions->metadata('build.after'));
		self::assertFalse($definitions->getCollection('posts')?->hasField('generated_marker'));
	}

	public function testCustomExtensionsCompileToReadOnlyRuntimeClassesAndKeylessRelationsBuild(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int', MutableTaggedField::class)
				->tag('primary')
				->extend(MutableLabeledPlugin::class)
					->label('pk-plugin')
					->end()
				->extend(MutableUiDefinitionPlugin::class)
					->display(CustomMutableDisplay::class)->color('green')->end()
					->interface(CustomMutableInterface::class)->limit(16)->end()
					->end()
				->end()
			->relation('computed', MutableRelation::class)
				->runtimeClass(KeylessCustomRelation::class)
				->collection('users')
				->end()
			->relation('owned', CustomMutableOwnedRelation::class)
				->end()
			->relation('keyed', CustomMutableRelation::class)
				->collection('users')
				->innerKey('id')
				->outerKey('id')
				->end();

		$cold = $definitions->build();
		$warm = Registry::fromArray($cold->toArray());

		foreach ([$cold, $warm] as $registry) {
			$users = $registry->getCollection('users');
			self::assertNotNull($users);

			// Keyless AbstractRelation subclass and direct DefinitionNode RelationInterface build cleanly
			self::assertSame(KeylessCustomRelation::class, $users->getRelation('computed')::class);
			self::assertSame(CustomOwnedRelation::class, $users->getRelation('owned')::class);
			self::assertSame(CustomRelation::class, $users->getRelation('keyed')::class);

			// Custom field & plugin hydrate as their read-only runtime classes (no setters!)
			$field = $users->getField('id');
			self::assertInstanceOf(TaggedField::class, $field);
			self::assertSame(TaggedField::class, $field::class);
			self::assertSame('primary', $field->getTag());
			self::assertFalse(method_exists($field, 'tag'));
			self::assertFalse(method_exists($field, 'type'));

			$plugin = $field->getPlugin(LabeledPlugin::class);
			self::assertInstanceOf(LabeledPlugin::class, $plugin);
			self::assertSame(LabeledPlugin::class, $plugin::class);
			self::assertSame('pk-plugin', $plugin->getLabel());
			self::assertFalse(method_exists($plugin, 'label'));
			self::assertFalse(method_exists($plugin, 'end'));

			$ui = $field->getPlugin(UiDefinitionPlugin::class);
			self::assertSame(CustomDisplay::class, $ui?->getDisplay()::class);
			self::assertSame(CustomInterface::class, $ui?->getInterface()::class);
		}
	}

	public function testRuntimeMapsAndNodesHaveNoAssertMutableMethods(): void
	{
		foreach ([
			Collection::class,
			Field::class,
			FieldMap::class,
			RelationMap::class,
			MetadataMap::class,
			AbstractRelation::class,
			BelongsToRelation::class,
			HasManyRelation::class,
			HasOneRelation::class,
			FirstOfManyRelation::class,
			M2MRelation::class,
			M2MThrough::class,
			DefinitionPlugin::class,
			CycleCollectionPlugin::class,
			UiDefinitionPlugin::class,
			RawDisplay::class,
			BooleanDisplay::class,
			TextareaInterface::class,
		] as $runtimeClass) {
			$reflection = new ReflectionClass($runtimeClass);
			self::assertFalse($reflection->hasMethod('assertMutable'), "{$runtimeClass} should not have assertMutable().");
			self::assertFalse($reflection->hasMethod('isSealed'), "{$runtimeClass} should not have isSealed().");
			self::assertFalse($reflection->implementsInterface(MutableDefinitionInterface::class), "{$runtimeClass} must not implement MutableDefinitionInterface.");
		}
	}
}

final class StructuralTestCustomRegistry extends Registry
{
}

final class UnguardedActiveHasManyRelation extends MutableHasManyRelation
{
	public function onlyActive(): static
	{
		// Intentionally writes protected $where directly with no mutability guard.
		$this->where['active'] = true;

		return $this;
	}
}

class TaggedField extends Field
{
	protected ?string $tag = null;

	public function getTag(): ?string
	{
		return $this->tag;
	}

	protected function exportState(): array
	{
		$state = parent::exportState();
		if ($this->tag !== null) {
			$state['tag'] = $this->tag;
		}

		return $state;
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);
		$this->tag = isset($state['tag']) && is_string($state['tag']) ? $state['tag'] : null;
	}
}

final class MutableTaggedField extends TaggedField implements MutableDefinitionInterface
{
	use MutableFieldTrait;

	public function tag(?string $tag): static
	{
		$this->tag = $tag;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return TaggedField::class;
	}
}

class LabeledPlugin extends DefinitionPlugin
{
	protected ?string $label = null;

	public function getLabel(): ?string
	{
		return $this->label;
	}

	protected function exportState(): array
	{
		return $this->label !== null ? ['label' => $this->label] : [];
	}

	protected function hydrateState(array $state): void
	{
		$this->label = isset($state['label']) && is_string($state['label']) ? $state['label'] : null;
	}
}

final class MutableLabeledPlugin extends LabeledPlugin implements MutableDefinitionInterface
{
	use MutablePluginTrait;

	public function label(?string $label): static
	{
		$this->label = $label;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return LabeledPlugin::class;
	}
}

final class KeylessCustomRelation extends AbstractRelation
{
	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}
}
