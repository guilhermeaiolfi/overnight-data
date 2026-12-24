<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\BooleanDisplay;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\FieldMap;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\GeneratorDefinitionArgInterface;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Plugin\CyclePlugin;
use ON\Data\Definition\Plugin\UiPlugin;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Relation\RelationMap;
use ON\Data\Definition\Widget\Dropdown;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\MappingOptions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Relation\Planning\HasManyPlanner;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\Join;
use ON\Data\Query\JoinType;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use ON\Data\Query\Schema\ClassRepresentationSchemaCompiler;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use ON\Data\Schema\SchemaFields;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\UserInputDto;
use Tests\ON\Data\Fixture\ValuePlugin;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

final class SealedRuntimeGraphTest extends TestCase
{
	public function testBuiltGraphThrowsSealedDefinitionExceptionAcrossAllMutators(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->metadata('tier', 'core')
			->extend(CyclePlugin::class)->entity('UserEntity')->end()
			->field('id', 'int')->autoIncrement(true)->end()
			->field('status', 'string')
				->metadata('group', 'flags')
				->extend(ValuePlugin::class, 'v1')
				->extend(UiPlugin::class)
					->display(BooleanDisplay::class)->labelOn('Yes')->end()
					->widget(Dropdown::class)->choices(['a' => 'A'])->end()
					->end()
				->end()
			->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end();

		$users->relation('custom_posts', SealedPostsRelation::class)
			->metadata('query.loader', HasManyLoader::class)
			->metadata('orm.planner', HasManyPlanner::class)
			->collection('posts')
			->innerKey('id')
			->outerKey('user_id')
			->end();

		$definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end()
			->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
				->through('post_tags')->innerKey('post_id')->outerKey('tag_id')->end();

		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('post_tags')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();

		$registry = $definitions->build();

		$builtUsers = $registry->getCollection('users');
		$builtPosts = $registry->getCollection('posts');
		self::assertInstanceOf(Collection::class, $builtUsers);
		self::assertInstanceOf(Collection::class, $builtPosts);

		$fieldMap = $builtUsers->getFields();
		$relationMap = $builtUsers->getRelations();
		self::assertInstanceOf(FieldMap::class, $fieldMap);
		self::assertInstanceOf(RelationMap::class, $relationMap);

		$status = $builtUsers->getField('status');
		self::assertInstanceOf(Field::class, $status);

		$hasOne = $builtUsers->getRelation('profile');
		$hasMany = $builtUsers->getRelation('posts');
		$customPosts = $builtUsers->getRelation('custom_posts');
		$belongsTo = $builtPosts->getRelation('author');
		$m2m = $builtPosts->getRelation('tags');
		self::assertInstanceOf(HasOneRelation::class, $hasOne);
		self::assertInstanceOf(HasManyRelation::class, $hasMany);
		self::assertInstanceOf(SealedPostsRelation::class, $customPosts);
		self::assertInstanceOf(BelongsToRelation::class, $belongsTo);
		self::assertInstanceOf(M2MRelation::class, $m2m);

		$through = $m2m->getThrough();
		self::assertInstanceOf(M2MThrough::class, $through);

		$valuePlugin = $status->getPlugin(ValuePlugin::class);
		$cyclePlugin = $builtUsers->getPlugin(CyclePlugin::class);
		$uiPlugin = $status->getPlugin(UiPlugin::class);
		self::assertInstanceOf(ValuePlugin::class, $valuePlugin);
		self::assertInstanceOf(CyclePlugin::class, $cyclePlugin);
		self::assertInstanceOf(UiPlugin::class, $uiPlugin);

		$display = $uiPlugin->getDisplay();
		$widget = $uiPlugin->getWidget();
		self::assertInstanceOf(BooleanDisplay::class, $display);
		self::assertInstanceOf(Dropdown::class, $widget);

		$spyGenerator = new SealedSpyGenerator();

		$mutations = [
			'Collection::table' => fn () => $builtUsers->table('other'),
			'Collection::database' => fn () => $builtUsers->database('other'),
			'Collection::primaryKey' => fn () => $builtUsers->primaryKey('status'),
			'Collection::index' => fn () => $builtUsers->index('status'),
			'Collection::unique' => fn () => $builtUsers->unique('status'),
			'Collection::field' => fn () => $builtUsers->field('new_col', 'string'),
			'Collection::relation' => fn () => $builtUsers->relation('other', HasManyRelation::class),
			'Collection::hasMany' => fn () => $builtUsers->hasMany('other', 'posts'),
			'Collection::hasOne' => fn () => $builtUsers->hasOne('other', 'profiles'),
			'Collection::belongsTo' => fn () => $builtUsers->belongsTo('other', 'users'),
			'Collection::manyToMany' => fn () => $builtUsers->manyToMany('other', 'tags'),
			'Collection::metadata' => fn () => $builtUsers->metadata('tier', 'edge'),
			'Collection::removeMetadata' => fn () => $builtUsers->removeMetadata('tier'),
			'Collection::policy' => fn () => $builtUsers->policy(AllowAllPolicy::class),
			'Collection::use' => fn () => $builtUsers->use(SealedNoopBehavior::class),
			'Collection::without' => fn () => $builtUsers->without(SealedNoopBehavior::class),
			'Collection::extend' => fn () => $builtUsers->extend(ValuePlugin::class),
			'Collection::setFileDefinitionLocation' => fn () => $builtUsers->setFileDefinitionLocation('file.php'),
			'Collection::end' => fn () => $builtUsers->end(),
			'Collection::getDefinitions' => fn () => $builtUsers->getDefinitions(),
			'FieldMap::createOrReturn' => fn () => $fieldMap->createOrReturn('extra'),
			'RelationMap::createOrReturn' => fn () => $relationMap->createOrReturn('extra'),
			'Field::type' => fn () => $status->type('text'),
			'Field::column' => fn () => $status->column('state'),
			'Field::nullable' => fn () => $status->nullable(true),
			'Field::required' => fn () => $status->required(true),
			'Field::sensible' => fn () => $status->sensible(true),
			'Field::validation' => fn () => $status->validation('required'),
			'Field::decimal' => fn () => $status->decimal(10, 2),
			'Field::default' => fn () => $status->default('open'),
			'Field::autoIncrement' => fn () => $status->autoIncrement(false),
			'Field::metadata' => fn () => $status->metadata('group', 'other'),
			'Field::removeMetadata' => fn () => $status->removeMetadata('group'),
			'Field::extend' => fn () => $status->extend(UiPlugin::class),
			'Field::generator' => fn () => $status->generator($spyGenerator),
			'BelongsToRelation::nullable' => fn () => $belongsTo->nullable(false),
			'HasOneRelation::exclusive' => fn () => $hasOne->exclusive(true),
			'HasManyRelation::where' => fn () => $hasMany->where(['active' => true]),
			'SealedPostsRelation::forceWhere' => fn () => $customPosts->forceWhere(['active' => true]),
			'SealedPostsRelation::forceRawSet' => fn () => $customPosts->forceRawSet('custom_key', 'x'),
			'M2MRelation::through' => fn () => $m2m->through('other_pivot'),
			'M2MThrough::innerKey' => fn () => $through->innerKey('other_id'),
			'M2MThrough::outerKey' => fn () => $through->outerKey('other_tag_id'),
			'M2MThrough::where' => fn () => $through->where(['active' => 1]),
			'DefinitionPlugin::value' => fn () => $valuePlugin->value('v2'),
			'CyclePlugin::entity' => fn () => $cyclePlugin->entity('OtherEntity'),
			'UiPlugin::display' => fn () => $uiPlugin->display(RawDisplay::class),
			'UiPlugin::widget' => fn () => $uiPlugin->widget(Dropdown::class),
			'RawDisplay::type' => fn () => $display->type('text'),
			'BooleanDisplay::labelOn' => fn () => $display->labelOn('True'),
			'Dropdown::choices' => fn () => $widget->choices(['b' => 'B']),
			'WidgetOptionsTrait::setOptions' => fn () => $widget->setOptions(['allow_other' => false]),
		];

		foreach ($mutations as $label => $mutation) {
			try {
				$mutation();
				self::fail(sprintf('Expected SealedDefinitionException for %s.', $label));
			} catch (SealedDefinitionException) {
			}
		}

		self::assertFalse($spyGenerator->called, 'Field::generator() must reject sealed fields before calling getDefinitionArg().');
	}

	public function testDefaultRawDisplayMemoizesOnBuiltAndUnbuiltWithoutChangingExport(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('users')->field('role', 'string');
		$ui = $field->extend(UiPlugin::class)
			->widget(Dropdown::class)->choices(['a' => 'A'])->end();

		// Reading getDisplay() while unbuilt must not serialize or block configuring display() afterward.
		$fallbackAuthoring = $ui->getDisplay();
		self::assertSame($fallbackAuthoring, $ui->getDisplay());
		self::assertFalse($ui->hasDisplay());

		$registry = $definitions->build();
		$beforeExport = $registry->toArray();

		$builtUi = $registry->getCollection('users')?->getField('role')?->getPlugin(UiPlugin::class);
		self::assertNotNull($builtUi);
		self::assertFalse($builtUi->hasDisplay());

		$builtDisplay = $builtUi->getDisplay();
		self::assertInstanceOf(RawDisplay::class, $builtDisplay);
		self::assertSame($builtDisplay, $builtUi->getDisplay());
		self::assertSame($beforeExport, $registry->toArray());

		try {
			$builtDisplay->type('badge');
			self::fail('Expected default RawDisplay from sealed plugin to reject mutation.');
		} catch (SealedDefinitionException) {
		}

		// And authoring display() remains unblocked if configured after getDisplay().
		$ui->display(BooleanDisplay::class)->labelOn('Active')->end();
		$rebuilt = $definitions->build();
		self::assertInstanceOf(
			BooleanDisplay::class,
			$rebuilt->getCollection('users')?->getField('role')?->getPlugin(UiPlugin::class)?->getDisplay(),
		);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testRuntimeEntryPointsRejectUnbuiltAuthoringDefinitions(): void
	{
		$definitions = new Definitions();
		$unbuiltUsers = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();

		$registry = $definitions->build();
		$builtUsers = $registry->getCollection('users');
		$builtPosts = $registry->getCollection('posts');
		self::assertNotNull($builtUsers);
		self::assertNotNull($builtPosts);

		$builtQuery = new SelectQuery($builtUsers);
		$builtPostsSchema = new RepresentationSchema($builtPosts);
		$unbuiltField = $unbuiltUsers->getField('id');
		self::assertNotNull($unbuiltField);

		$session = new Session(SqliteMemoryHarness::create()->sql);
		$schemaCompiler = new ClassRepresentationSchemaCompiler();
		$scope = new Scope('active', static fn () => throw new LogicException('unused'));
		$gateway = ConversionGateway::createDefault();

		$entryPoints = [
			'Collection::getKey' => fn () => $unbuiltUsers->getKey(1),
			'Collection::getKeyFromRecord' => fn () => $unbuiltUsers->getKeyFromRecord(['id' => 1]),
			'Collection::getRegistry' => fn () => $unbuiltUsers->getRegistry(),
			'Key::__construct' => fn () => new Key($unbuiltUsers, ['id' => 1]),
			'SelectQuery::__construct' => fn () => new SelectQuery($unbuiltUsers),
			'SelectQuery::join' => fn () => $builtQuery->join($unbuiltUsers, JoinType::INNER, 'u'),
			'Join::__construct' => fn () => new Join($builtQuery, $builtQuery, $unbuiltUsers, JoinType::INNER, 'u'),
			'ScopeSet::with' => fn () => (new ScopeSet())->with($unbuiltUsers, $scope),
			'ScopeSet::forCollection' => fn () => (new ScopeSet())->forCollection($unbuiltUsers),
			'RepresentationSchema::__construct' => fn () => new RepresentationSchema($unbuiltUsers),
			'RepresentationSource::__construct' => fn () => new RepresentationSource([], $unbuiltUsers, []),
			'RepresentationFieldSchema::__construct' => fn () => new RepresentationFieldSchema('name', $unbuiltUsers, 'name'),
			'RepresentationRelationSchema::__construct' => fn () => new RepresentationRelationSchema('posts', $unbuiltUsers, 'posts', $builtPostsSchema),
			'SchemaFields::defaultFields' => fn () => SchemaFields::defaultFields($unbuiltUsers),
			'ClassRepresentationSchemaCompiler::compile' => fn () => $schemaCompiler->compile($unbuiltUsers, UserInputDto::class),
			'Session::identify' => fn () => $session->identify($unbuiltUsers, 1),
			'Session::query' => fn () => $session->query($unbuiltUsers),
			'Session::create' => fn () => $session->create(['name' => 'Ada'], $unbuiltUsers),
			'Session::update' => fn () => $session->update(['id' => 1, 'name' => 'Ada'], $unbuiltUsers),
			'Session::load' => fn () => $session->load($unbuiltUsers, ['id' => 1]),
			'GenerationContext::__construct (collection)' => fn () => new GenerationContext($unbuiltUsers, $unbuiltField, [], When::INSERT),
			'GenerationContext::__construct (field parent)' => fn () => new GenerationContext($builtUsers, $unbuiltField, [], When::INSERT),
			'MappingOptions::__construct' => fn () => new MappingOptions($gateway, arguments: [$unbuiltUsers]),
			'MappingOptions::withArguments' => fn () => (new MappingOptions($gateway))->withArguments([$unbuiltUsers]),
			'OperationContext::__construct' => fn () => new OperationContext($unbuiltUsers, Action::List),
			'PolicyResolver::forCollection' => fn () => (new PolicyResolver())->forCollection($unbuiltUsers),
			'BehaviorResolver::has' => fn () => BehaviorResolver::has($unbuiltUsers, SealedNoopBehavior::class),
			'BehaviorResolver::forCollection' => fn () => (new BehaviorResolver())->forCollection($unbuiltUsers),
			'BehaviorResolver::operationFor' => fn () => (new BehaviorResolver())->operationFor($unbuiltUsers, Action::List),
			'BehaviorResolver::registerForCollection' => fn () => (new BehaviorResolver())->registerForCollection($unbuiltUsers, SealedNoopBehavior::class),
		];

		foreach ($entryPoints as $label => $call) {
			try {
				$call();
				self::fail(sprintf('Expected UnbuiltDefinitionException for %s.', $label));
			} catch (UnbuiltDefinitionException) {
			}
		}

		// Built definitions work cleanly when passed to runtime types.
		self::assertInstanceOf(EntityRef::class, $session->identify($builtUsers, 1));
	}
}

final class SealedPostsRelation extends HasManyRelation
{
	/**
	 * @param array<array-key, mixed> $where
	 */
	public function forceWhere(array $where): self
	{
		return $this->where($where);
	}

	public function forceRawSet(string $key, mixed $value): self
	{
		return $this->set($key, $value);
	}
}

final class SealedSpyGenerator implements PhpFieldGeneratorInterface, GeneratorDefinitionArgInterface
{
	public bool $called = false;

	public function generate(GenerationContext $context): mixed
	{
		return null;
	}

	public function getDefinitionArg(): mixed
	{
		$this->called = true;

		return 'spy';
	}
}

final class SealedNoopBehavior extends Behavior
{
}
