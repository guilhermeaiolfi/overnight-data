<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionDraft;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\BooleanDisplay;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Interface\TextareaInterface;
use ON\Data\Definition\Metadata\MetadataMap;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomCollection;
use Tests\ON\Data\Fixture\CustomCollectionDraft;
use Tests\ON\Data\Fixture\CustomDisplay;
use Tests\ON\Data\Fixture\CustomField;
use Tests\ON\Data\Fixture\CustomInterface;
use Tests\ON\Data\Fixture\CustomOwnedRelation;
use Tests\ON\Data\Fixture\CustomRelation;

final class SealedRuntimeGraphTest extends TestCase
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
	public function testEveryMutationAcrossRuntimeGraphThrowsSealedDefinitionException(bool $warmRestored): void
	{
		$definitions = new Definitions();
		$definitions->metadata('app.env', 'prod');

		$definitions->collection('users')
			->primaryKey('id')
			->metadata('domain', 'accounts')
			->extend(CycleCollectionPlugin::class)
				->entity(stdClass::class)
				->end()
			->field('id', 'int')->end()
			->field('name', 'string')
				->metadata('label', 'Name')
				->extend(UiDefinitionPlugin::class)
					->display(BooleanDisplay::class)->labelOn('Yes')->end()
					->interface(TextareaInterface::class)->placeholder('Enter name')->end()
					->end()
				->end()
			->field('flag', 'string')
				->extend(UiDefinitionPlugin::class)
					->display(RawDisplay::class)->end()
					->interface(DropdownInterface::class)->placeholder('Pick')->end()
					->end()
				->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end()
			->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->end()
			->relation('latest_post', FirstOfManyRelation::class)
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
			->relation('tags', M2MRelation::class)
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

		// Root Registry metadata mutations (including explicit null 2nd arg)
		$this->assertSealed(static fn () => $registry->metadata('app.env', 'dev'));
		$this->assertSealed(static fn () => $registry->metadata('app.env', null));
		$this->assertSealed(static fn () => $registry->metadata('new.key', null));

		// Collection & maps
		$users = $registry->getCollection('users');
		self::assertInstanceOf(Collection::class, $users);
		$this->assertSealed(static fn () => $users->metadata('domain', 'other'));
		$this->assertSealed(static fn () => $users->metadata('domain', null));
		$this->assertSealed(static fn () => $users->extend(CycleCollectionPlugin::class));
		$this->assertSealed(static fn () => $users->getFields()->createOrReturn('extra', Field::class, 'string'));
		$this->assertSealed(static fn () => $users->getRelations()->createOrReturn('extra', HasOneRelation::class));

		// Plugin on Collection
		$cycle = $users->getPlugin(CycleCollectionPlugin::class);
		self::assertInstanceOf(CycleCollectionPlugin::class, $cycle);
		$this->assertSealed(static fn () => $cycle->entity('OtherEntity'));
		$this->assertSealed(static fn () => $cycle->scope('OtherScope'));
		$this->assertSealed(static fn () => $cycle->repository('OtherRepo'));
		$this->assertSealed(static fn () => $cycle->mapper('OtherMapper'));

		// Field mutations (every setter + 2-arg metadata + extend)
		$nameField = $users->getField('name');
		self::assertInstanceOf(Field::class, $nameField);
		$this->assertSealed(static fn () => $nameField->type('int'));
		$this->assertSealed(static fn () => $nameField->column('full_name'));
		$this->assertSealed(static fn () => $nameField->alias('fullName'));
		$this->assertSealed(static fn () => $nameField->hidden(true));
		$this->assertSealed(static fn () => $nameField->autoIncrement(true));
		$this->assertSealed(static fn () => $nameField->generator(UuidGenerator::class));
		$this->assertSealed(static fn () => $nameField->nullable(true));
		$this->assertSealed(static fn () => $nameField->unique(true));
		$this->assertSealed(static fn () => $nameField->indexed(true));
		$this->assertSealed(static fn () => $nameField->numericPrecision(10));
		$this->assertSealed(static fn () => $nameField->numericScale(2));
		$this->assertSealed(static fn () => $nameField->unsigned(true));
		$this->assertSealed(static fn () => $nameField->dataType('varchar'));
		$this->assertSealed(static fn () => $nameField->default('anon'));
		$this->assertSealed(static fn () => $nameField->defaultValue('anon'));
		$this->assertSealed(static fn () => $nameField->maxLength(50));
		$this->assertSealed(static fn () => $nameField->filterable(false));
		$this->assertSealed(static fn () => $nameField->searchable(true));
		$this->assertSealed(static fn () => $nameField->sensible(true));
		$this->assertSealed(static fn () => $nameField->required(true));
		$this->assertSealed(static fn () => $nameField->typecast('string'));
		$this->assertSealed(static fn () => $nameField->validation('required', ['required' => 'Required']));
		$this->assertSealed(static fn () => $nameField->description('Updated'));
		$this->assertSealed(static fn () => $nameField->setGeneratedFromRelation('rel'));
		$this->assertSealed(static fn () => $nameField->metadata('label', 'Other'));
		$this->assertSealed(static fn () => $nameField->metadata('label', null));
		$this->assertSealed(static fn () => $nameField->extend(UiDefinitionPlugin::class));

		// UI plugin and Display/Interface widgets (including setOptions)
		$ui = $nameField->getPlugin(UiDefinitionPlugin::class);
		self::assertInstanceOf(UiDefinitionPlugin::class, $ui);
		$this->assertSealed(static fn () => $ui->display(RawDisplay::class));
		$this->assertSealed(static fn () => $ui->interface(TextareaInterface::class));

		$boolDisplay = $ui->getDisplay();
		self::assertInstanceOf(BooleanDisplay::class, $boolDisplay);
		$this->assertSealed(static fn () => $boolDisplay->labelOn('True'));
		$this->assertSealed(static fn () => $boolDisplay->labelOff('False'));
		$this->assertSealed(static fn () => $boolDisplay->type('custom'));
		$this->assertSealed(static fn () => $boolDisplay->setOptions(['labelOn' => 'X']));

		$textareaInterface = $ui->getInterface();
		self::assertInstanceOf(TextareaInterface::class, $textareaInterface);
		$this->assertSealed(static fn () => $textareaInterface->placeholder('Other'));
		$this->assertSealed(static fn () => $textareaInterface->trim(true));
		$this->assertSealed(static fn () => $textareaInterface->limit(500));
		$this->assertSealed(static fn () => $textareaInterface->setOptions(['placeholder' => 'X']));

		$flagField = $users->getField('flag');
		self::assertInstanceOf(Field::class, $flagField);
		$flagUi = $flagField->getPlugin(UiDefinitionPlugin::class);
		self::assertInstanceOf(UiDefinitionPlugin::class, $flagUi);
		$dropdown = $flagUi->getInterface();
		self::assertInstanceOf(DropdownInterface::class, $dropdown);
		$this->assertSealed(static fn () => $dropdown->allowOther(true));
		$this->assertSealed(static fn () => $dropdown->setOptions(['allowOther' => true]));

		// Lazily restored sibling collection ('posts') and all relation types + M2MThrough
		$posts = $registry->getCollection('posts');
		self::assertInstanceOf(Collection::class, $posts);

		$author = $posts->getRelation('author');
		self::assertInstanceOf(BelongsToRelation::class, $author);
		$this->assertSealed(static fn () => $author->collection('profiles'));
		$this->assertSealed(static fn () => $author->innerKey('other_id'));
		$this->assertSealed(static fn () => $author->outerKey('other_id'));
		$this->assertSealed(static fn () => $author->nullable(true));
		$this->assertSealed(static fn () => $author->cascade(false));
		$this->assertSealed(static fn () => $author->foreignKey(false));
		$this->assertSealed(static fn () => $author->onDelete(ForeignKeyAction::CASCADE));
		$this->assertSealed(static fn () => $author->onUpdate(ForeignKeyAction::CASCADE));
		$this->assertSealed(static fn () => $author->exclusive(true));
		$this->assertSealed(static fn () => $author->load('eager'));
		$this->assertSealed(static fn () => $author->loader(HasManyLoader::class));
		$this->assertSealed(static fn () => $author->where(['active' => 1]));
		$this->assertSealed(static fn () => $author->orderBy(['id' => 'DESC']));
		$this->assertSealed(static fn () => $author->metadata('rel', 'changed'));
		$this->assertSealed(static fn () => $author->metadata('rel', null));
		$this->assertSealed(static fn () => $author->extend(UiDefinitionPlugin::class));

		$hasMany = $users->getRelation('posts');
		self::assertInstanceOf(HasManyRelation::class, $hasMany);
		$this->assertSealed(static fn () => $hasMany->innerKey('other'));

		$hasOne = $users->getRelation('profile');
		self::assertInstanceOf(HasOneRelation::class, $hasOne);
		$this->assertSealed(static fn () => $hasOne->outerKey('other'));

		$firstOfMany = $users->getRelation('latest_post');
		self::assertInstanceOf(FirstOfManyRelation::class, $firstOfMany);
		$this->assertSealed(static fn () => $firstOfMany->orderBy(['id' => 'ASC']));

		$tags = $posts->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $tags);
		$this->assertSealed(static fn () => $tags->through('other_pivot'));

		$through = $tags->getThrough();
		self::assertInstanceOf(M2MThrough::class, $through);
		$this->assertSealed(static fn () => $through->collection('other_pivot'));
		$this->assertSealed(static fn () => $through->innerKey('other'));
		$this->assertSealed(static fn () => $through->outerKey('other'));
		$this->assertSealed(static fn () => $through->where(['active' => 1]));
		$this->assertSealed(static fn () => $through->resetKeyPairing());
	}

	public function testSealedMetadataMapRejectsSetAndRemove(): void
	{
		$map = new MetadataMap(['k' => 'v'], true);
		self::assertSame('v', $map->get('k'));
		self::assertTrue($map->has('k'));

		$this->assertSealed(static fn () => $map->set('k', 'new'));
		$this->assertSealed(static fn () => $map->remove('k'));
	}

	public function testReadsNeverMutateOnDraftOrSealedNodes(): void
	{
		$definitions = new Definitions();
		$draft = $definitions->collection('items')
			->primaryKey('id')
			->field('id', 'int')
				->extend(UiDefinitionPlugin::class)->end()
				->end();

		$draftField = $draft->getField('id');
		self::assertInstanceOf(Field::class, $draftField);
		$draftUi = $draftField->getPlugin(UiDefinitionPlugin::class);
		self::assertInstanceOf(UiDefinitionPlugin::class, $draftUi);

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

	public function testCustomCollectionDraftRuntimeClassAndDefinitionsHooksWorkEndToEnd(): void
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
				return CustomCollectionDraft::class;
			}

			protected function defaultRegistryClass(): string
			{
				return SealedTestCustomRegistry::class;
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
			->field('id', 'int', CustomField::class)->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end();
		$definitions->collection('plain_custom_runtime', CollectionDraft::class)
			->runtimeClass(CustomCollection::class)
			->field('code', 'string')->end();

		$registry = $definitions->build();

		self::assertInstanceOf(SealedTestCustomRegistry::class, $registry);
		self::assertSame(['before:no_fk', 'after:has_fk'], $hooksLog);
		self::assertTrue($registry->metadata('build.before'));
		self::assertTrue($registry->metadata('build.after'));
		self::assertTrue($registry->getCollection('posts')?->hasField('generated_marker'));
		self::assertInstanceOf(CustomCollection::class, $registry->getCollection('users'));
		self::assertInstanceOf(CustomCollection::class, $registry->getCollection('plain_custom_runtime'));

		// Hook edits stayed isolated from source Definitions
		self::assertNull($definitions->metadata('build.before'));
		self::assertNull($definitions->metadata('build.after'));
		self::assertFalse($definitions->getCollection('posts')?->hasField('generated_marker'));
	}

	public function testPassingRuntimeCollectionClassToDefinitionsCollectionThrowsHelpfulError(): void
	{
		$definitions = new Definitions();

		$this->expectException(InvalidDefinitionClassException::class);
		$this->expectExceptionMessage('runtimeClass');
		$definitions->collection('users', CustomCollection::class);
	}

	public function testCustomExtensionsGuardMutationsAndKeylessCustomRelationsAreAllowed(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int', GuardedCustomField::class)
				->tag('primary')
				->extend(GuardedCustomPlugin::class)
					->label('pk-plugin')
					->end()
				->extend(UiDefinitionPlugin::class)
					->display(CustomDisplay::class)->color('green')->end()
					->interface(CustomInterface::class)->limit(16)->end()
					->end()
				->end()
			->relation('computed', KeylessCustomRelation::class)
				->collection('users')
				->end()
			->relation('owned', CustomOwnedRelation::class)
				->end()
			->relation('keyed', CustomRelation::class)
				->collection('users')
				->innerKey('id')
				->outerKey('id')
				->end();

		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		self::assertNotNull($users);

		// Both keyless AbstractRelation subclass and direct DefinitionNode RelationInterface build cleanly
		self::assertInstanceOf(KeylessCustomRelation::class, $users->getRelation('computed'));
		self::assertInstanceOf(CustomOwnedRelation::class, $users->getRelation('owned'));
		self::assertInstanceOf(CustomRelation::class, $users->getRelation('keyed'));

		// Custom field & plugin using protected assertMutable() are guarded once sealed
		$field = $users->getField('id');
		self::assertInstanceOf(GuardedCustomField::class, $field);
		self::assertSame('primary', $field->getTag());
		$this->assertSealed(static fn () => $field->tag('mutated'));

		$plugin = $field->getPlugin(GuardedCustomPlugin::class);
		self::assertInstanceOf(GuardedCustomPlugin::class, $plugin);
		self::assertSame('pk-plugin', $plugin->getLabel());
		$this->assertSealed(static fn () => $plugin->label('mutated'));

		// Warm-restored custom extensions remain sealed as well
		$restored = Registry::fromArray($registry->toArray());
		$restoredField = $restored->getCollection('users')?->getField('id');
		self::assertInstanceOf(GuardedCustomField::class, $restoredField);
		self::assertSame('primary', $restoredField->getTag());
		$this->assertSealed(static fn () => $restoredField->tag('mutated'));
	}

	private function assertSealed(callable $mutation): void
	{
		try {
			$mutation();
			self::fail('Expected SealedDefinitionException to be thrown.');
		} catch (SealedDefinitionException) {
			$this->addToAssertionCount(1);
		}
	}
}

final class SealedTestCustomRegistry extends Registry
{
}

final class GuardedCustomField extends Field
{
	private ?string $tag = null;

	public function tag(?string $tag): static
	{
		$this->assertMutable('tag');
		$this->tag = $tag;

		return $this;
	}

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

final class GuardedCustomPlugin extends DefinitionPlugin
{
	private ?string $label = null;

	public function label(?string $label): static
	{
		$this->assertMutable('label');
		$this->label = $label;

		return $this;
	}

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

final class KeylessCustomRelation extends AbstractRelation
{
	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}
}
