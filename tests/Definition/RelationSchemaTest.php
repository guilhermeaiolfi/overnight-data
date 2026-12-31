<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\CollectionContributorInterface;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationDefinition;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Definition\Relation\ResolvesRelationSchema;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\RelationCoverage;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RelationSchemaTest extends TestCase
{
	#[TestWith(['hasMany', 'string'])]
	#[TestWith(['hasOne', 'bool'])]
	#[TestWith(['hasMany', 'bigint'])]
	#[TestWith(['hasMany', 'customCode'])]
	public function testBuildRejectsIncompatibleLogicalKeysEvenWithoutAForeignKey(string $method, string $type): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('owner', $type)->column('owner_id');
		$users->{$method}('posts', 'posts')->innerKey('id')->outerKey('owner')->foreignKey(false);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Relation users.posts expects users.id (int) to match posts.owner ({$type}).");
		$definitions->build();
	}

	public function testBuildChecksEveryComponentOfACompositeKey(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('region', 'code')->field('region', 'integer')->end()->field('code', 'string')->end();
		$definitions->collection('posts')->field('region', 'int')->end()->field('author', 'int');
		$users->hasMany('posts', 'posts')->innerKey(['region', 'code'])->outerKey(['region', 'author']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('users.code (string) to match posts.author (int)');
		$definitions->build();
	}

	#[TestWith(['user', 'string', 'users.id (int) to match links.user (string)'])]
	#[TestWith(['tag', 'int', 'links.tag (int) to match tags.code (string)'])]
	public function testPivotKeysAreCheckedAgainstTheirOwnEndpoints(string $key, string $type, string $message): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('tags')->primaryKey('code')->field('code', 'string');
		$links = $definitions->collection('links')->primaryKey('user', 'tag')->field('user', 'integer')->end()->field('tag', 'string')->end();
		$users->manyToMany('tags', 'tags')->innerKey('id')->outerKey('code')
			->through('links')->innerKey('user')->outerKey('tag');
		self::assertTrue($definitions->build()->hasCollection('links'));

		$links->field($key)->type($type);
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($message);
		$definitions->build();
	}

	public function testBuildChecksAllDeclaredMorphTargets(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'integer');
		$definitions->collection('videos')->primaryKey('id')->field('id', 'string');
		$comments = $definitions->collection('comments')->field('kind', 'string')->end()->field('subjectId', 'int')->end();
		$comments->relation('subject', MorphToRelation::class)->discriminator('kind')->innerKey('subjectId')
			->targets(['post' => 'posts', 'video' => 'videos']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('comments.subjectId (int) to match videos.id (string)');
		$definitions->build();
	}

	public function testRestoredRelationsRejectIncompatibleKeysWhenResolved(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('posts')->field('owner', 'int');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner');
		$payload = $definitions->build()->toArray();
		$payload['collections']['posts']['fields']['owner']['values']['type'] = 'string';
		$registry = Registry::fromArray($payload);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('users.id (int) to match posts.owner (string)');
		$registry->getCollection('users')->getRelation('posts')->getRelationPath()->fixedStep();
	}

	public function testDynamicExtensionChecksKeysWhenTheRowSelectsATarget(): void
	{
		$definitions = new Definitions();
		$definitions->collection('videos')->primaryKey('id')->field('id', 'string');
		$comments = $definitions->collection('comments')->primaryKey('id')->field('id', 'int')->end()
			->field('kind', 'string')->end()->field('subjectId', 'int')->end();
		$comments->relation('subject', DynamicSubject::class)->innerKey('subjectId');
		$path = $definitions->build()->getCollection('comments')->getRelation('subject')->getRelationPath();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('comments.subjectId (int) to match videos.id (string)');
		$path->resolveStep(0, ['kind' => 'videos', 'subjectId' => 10]);
	}

	public function testAnExtensionCanContributeAnInternalCollectionOrReuseAnExplicitOne(): void
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->relation('translations', TranslationLookup::class)->collection('translations')->innerKey('id')->outerKey('postId');
		$implicit = $definitions->build();
		self::assertFalse($definitions->hasCollection('translations'));
		self::assertSame($implicit->resolveCollection('translations'), $implicit->getCollection('posts')->getRelation('translations')->resolveSchema()->target);
		self::assertFalse($implicit->hasDefinition('translations'));
		self::assertNull($implicit->getDefinition('translations'));
		self::assertTrue($implicit->resolveCollection('translations')->isGenerated());
		self::assertTrue($implicit->resolveCollection('translations')->hasField('locale'));

		$definitions->collection('translations')->primaryKey('code')->field('code', 'string')->end()->field('postId', 'int');
		$explicit = $definitions->build()->getCollection('translations');
		self::assertFalse($explicit->isGenerated());
		self::assertFalse($explicit->hasField('locale'));
		self::assertSame(['code'], $explicit->getPrimaryKey());
	}

	public function testStructuralLinksSurviveRestoreWithoutExportingCachedObjects(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()
			->field('region', 'int')->column('region_id')->end()
			->field('code', 'int')->column('user_code')->end()->unique(['region', 'code']);
		$posts = $definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()
			->field('area', 'int')->end()->field('author', 'int')->column('author_code')->end();
		$author = $posts->belongsTo('writer', 'users')->innerKey(['area', 'author'])->outerKey(['region', 'code']);
		$users->hasMany('posts', 'posts')->innerKey(['region', 'code'])->outerKey(['area', 'author']);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user');
		$definitions->collection('profiles')->primaryKey('user')->field('user', 'int');
		$users->relation('latest', FirstOfManyRelation::class)->collection('posts')
			->innerKey(['region', 'code'])->outerKey(['area', 'author']);
		$definitions->collection('links')->primaryKey('parent', 'child')
			->field('parent', 'int')->end()->field('child', 'int');
		$users->manyToMany('friends', 'users')->innerKey('id')->outerKey('id')
			->through('links')->innerKey('parent')->outerKey('child');

		$before = $author->resolveSchema();
		$author->innerKey(['author', 'area']);
		self::assertSame(['author', 'area'], $author->resolveSchema()->keys->getLeftFields());
		self::assertSame(['area', 'author'], $before->keys->getLeftFields());
		$author->innerKey(['area', 'author']);
		$built = $definitions->build();
		$payload = $built->toArray();
		foreach ([$built, Registry::fromArray($payload)] as $registry) {
			$user = $registry->getCollection('users');
			$post = $registry->getCollection('posts');
			self::assertNotNull($user);
			self::assertNotNull($post);
			$writer = $post->getRelation('writer');
			self::assertInstanceOf(RelationSchemaResolverInterface::class, $writer);
			$link = $writer->resolveSchema();
			self::assertSame([], $writer->getResolverFields());
			self::assertSame($link, $writer->resolveSchema());
			self::assertSame($post, $link->source);
			self::assertSame($user, $link->target);
			self::assertSame(['area', 'author'], $link->keys->getLeftFields());
			self::assertSame(['region', 'code'], $link->keys->getRightFields());
			self::assertSame(ReferenceSide::SOURCE, $link->referenceSide);
			self::assertSame(RelationCardinality::SINGLE, $link->cardinality);

			foreach (['profile', 'posts', 'latest'] as $name) {
				$relation = $user->getRelation($name);
				self::assertInstanceOf(RelationSchemaResolverInterface::class, $relation);
				$schema = $relation->resolveSchema();
				self::assertSame($schema, $relation->resolveSchema());
				self::assertSame($user, $schema->source);
				self::assertSame($name === 'profile' ? $registry->getCollection('profiles') : $post, $schema->target);
				self::assertSame(ReferenceSide::TARGET, $schema->referenceSide);
				self::assertSame($name === 'profile' ? RelationCardinality::SINGLE : RelationCardinality::MANY, $schema->cardinality);
			}
			self::assertSame(RelationCardinality::SINGLE, $user->getRelation('latest')->getCardinality());
			self::assertSame([], $user->getRelation('latest')->getForeignKeySpecs());

			$friends = $user->getRelation('friends');
			self::assertInstanceOf(M2MRelation::class, $friends);
			$first = $friends->resolveSchema();
			$second = $friends->getThrough()->resolveSchema();
			self::assertSame($user, $first->source);
			self::assertSame($registry->getCollection('links'), $first->target);
			self::assertSame($first->target, $second->source);
			self::assertSame($user, $second->target);
			self::assertSame(ReferenceSide::TARGET, $first->referenceSide);
			self::assertSame(ReferenceSide::SOURCE, $second->referenceSide);
			self::assertSame(RelationCardinality::MANY, $first->cardinality);
			self::assertSame(RelationCardinality::SINGLE, $second->cardinality);
			self::assertSame(['parent'], $first->keys->getRightFields());
			self::assertSame(['child'], $second->keys->getLeftFields());
			self::assertSame($payload, $registry->toArray());
		}
	}

	public function testResolverInputsMustBeDeclaredLogicalFields(): void
	{
		$definitions = new Definitions();
		$comments = $definitions->collection('comments')->primaryKey('id');
		$comments->field('id', 'int');
		$comments->field('type', 'string')->column('kind');
		$comments->relation('subject', DynamicSubject::class)->innerKey('id');
		$this->expectException(RelationException::class);
		$this->expectExceptionMessage('comments.kind');
		$definitions->build();
	}

	#[TestWith([[]])]
	#[TestWith([['kind' => null]])]
	public function testDirectResolutionRequiresEveryNonNullInput(array $row): void
	{
		$definitions = new Definitions();
		$comments = $definitions->collection('comments')->primaryKey('id');
		$comments->field('id', 'int');
		$comments->field('kind', 'string');
		$comments->relation('subject', DynamicSubject::class)->innerKey('id');
		$path = $definitions->build()->getCollection('comments')->getRelation('subject')->getRelationPath();
		$this->expectException(RelationException::class);
		$this->expectExceptionMessage('kind');
		$path->resolveStep(0, $row);
	}

	public function testDynamicExtensionResolvesEachSourceIndependently(): void
	{
		$definitions = new Definitions();
		foreach (['posts', 'videos'] as $name) {
			$definitions->collection($name)->primaryKey('id')->field('id', 'int');
		}
		$comments = $definitions->collection('comments')->primaryKey('id')->field('id', 'int')->end()->field('subjectId', 'int')->end()->field('kind', 'string')->end();
		$comments->relation('subject', DynamicSubject::class)->innerKey('subjectId')->foreignKey(false);
		$registry = Registry::fromArray($definitions->build()->toArray());
		$subject = $registry->getCollection('comments')?->getRelation('subject');
		self::assertInstanceOf(DynamicSubject::class, $subject);
		self::assertSame(['kind'], $subject->getResolverFields());
		self::assertNotInstanceOf(FixedTargetRelationInterface::class, $subject);
		self::assertSame([], $subject->getForeignKeySpecs());
		self::assertNotSame($subject->resolveSchema(['kind' => 'posts']), $subject->resolveSchema(['kind' => 'posts']));
		foreach (['posts', 'videos', 'posts'] as $kind) {
			self::assertSame($registry->getCollection($kind), $subject->resolveSchema(['kind' => $kind])->target);
		}
		$session = new Session(Database::sqliteMemory(), $registry);
		$owner = $session->load($registry->getCollection('comments'), ['id' => 1, 'kind' => 'posts', 'subjectId' => 10]);
		self::assertSame(['members' => [], 'coverage' => RelationCoverage::Unknown], $session->navigate($subject, $owner));

		try {
			$session->relation($owner, 'subject')->set(10);
			self::fail('Expected a read-only relation.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('read-only', $exception->getMessage());
		}
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('requires a source row');
		RelationTarget::requireFixed($subject);
	}
}

final class DynamicSubject extends RelationDefinition implements RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

	public function getResolverFields(): array
	{
		return ['kind'];
	}

	protected function createSchema(array $sourceValues): RelationSchema
	{
		$target = $this->collectionLookup()->getCollection((string) $sourceValues['kind']);

		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$target ?? throw new LogicException(),
			RelationKeyPairing::from($this->getInnerKeys(), ['id']),
			RelationCardinality::SINGLE,
			ReferenceSide::SOURCE,
		);
	}
}

final class TranslationLookup extends HasManyRelation implements CollectionContributorInterface
{
	public function contributeCollections(DefinitionBuildContext $context): void
	{
		$collection = $context->ensureCollection('translations');
		if ($collection->isGenerated()) {
			$collection->primaryKey('locale')->field('locale', 'string')->end()->field('postId', 'int');
		}
	}
}
