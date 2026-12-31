<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use function array_column;
use function array_map;
use Closure;
use ON\Data\Database\Schema\RegistrySchemaBuilder;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Attempt;
use function ON\Data\ORM\Relation\foreignKeyFieldMap;
use function ON\Data\ORM\Relation\planForeignKey;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Relation\Planning\RelationPlannerInterface;
use ON\Data\ORM\Relation\RelationMetadataResolver;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\Loader\AbstractLoader;
use ON\Data\Query\Relation\Loader\AbstractSingularLoader;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordNavigatorInterface;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class SessionRelationMetadataTest extends TestCase
{
	private const string TYPE_LOADER = 'query.loaders.' . HasManyRelation::class;
	private const string TYPE_PLANNER = 'orm.planners.' . HasManyRelation::class;

	#[TestWith([[], [], HasManyRelation::class, [1, 2]])]
	#[TestWith([[self::TYPE_LOADER => MetadataQueryLoader::class], [], HasManyRelation::class, [1]])]
	#[TestWith([[self::TYPE_LOADER => MetadataQueryLoader::class], ['query.loader' => MetadataSecondQueryLoader::class], HasManyRelation::class, [2]])]
	#[TestWith([[self::TYPE_LOADER => null], ['query.loader' => MetadataSecondQueryLoader::class], HasManyRelation::class, [2]])]
	#[TestWith([['query.loaders.' . MetadataHasManyRelation::class => MetadataQueryLoader::class], [], MetadataHasManyRelation::class, [1]])]
	public function testSessionAndSelectQueryUseTheSameLoader(
		array $registryMetadata,
		array $localMetadata,
		string $relationType,
		array $expected,
	): void {
		[$database, $registry] = $this->fixture($registryMetadata, $localMetadata, $relationType);
		$session = new Session($database, $registry);
		$owners = $registry->getCollection('owners');
		$relation = $owners->getRelation('children');
		$owner = $session->load($owners, ['id' => 10]);
		$members = $session->loadRelation($relation, [10]);
		self::assertSame($expected, array_map(static fn (Record $record) => $record->get('id'), $members));

		$query = $session->query($owners);
		$query->select($query->field('id'));
		$query->relation('children')->select('id')->separate();
		$row = $query->fetchOne(10);
		self::assertIsArray($row);
		self::assertSame($expected, array_column($row['children'], 'id'));

		self::assertSame(
			$registryMetadata === [] && $localMetadata === []
				? ['members' => $members, 'coverage' => RelationCoverage::Full]
				: ['members' => [], 'coverage' => RelationCoverage::Unknown],
			$session->navigate($relation, $owner),
		);
	}

	#[TestWith([[self::TYPE_LOADER => null], [], HasManyRelation::class, true])]
	#[TestWith([[self::TYPE_LOADER => null], [], HasManyRelation::class, false])]
	#[TestWith([[self::TYPE_LOADER => MetadataQueryLoader::class], ['query.loader' => null], HasManyRelation::class, true])]
	#[TestWith([[self::TYPE_LOADER => MetadataQueryLoader::class], ['query.loader' => null], HasManyRelation::class, false])]
	#[TestWith([[self::TYPE_LOADER => MetadataQueryLoader::class], [], MetadataHasManyRelation::class, true])]
	#[TestWith([[self::TYPE_LOADER => MetadataQueryLoader::class], [], MetadataHasManyRelation::class, false])]
	#[TestWith([[], [], MetadataHasManyRelation::class, true])]
	#[TestWith([[], [], MetadataHasManyRelation::class, false])]
	public function testBothReadPathsRejectMissingLoaders(
		array $registryMetadata,
		array $localMetadata,
		string $relationType,
		bool $byKey,
	): void {
		[$database, $registry] = $this->fixture($registryMetadata, $localMetadata, $relationType);
		$session = new Session($database, $registry);
		$owners = $registry->getCollection('owners');
		$relation = $owners->getRelation('children');
		self::assertSame(
			['members' => [], 'coverage' => RelationCoverage::Unknown],
			$session->navigate($relation, $session->load($owners, ['id' => 10])),
		);

		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('has no configured loader');
		if ($byKey) {
			$session->loadRelation($relation, [10]);

			return;
		}

		$query = $session->query($owners);
		$query->select($query->field('id'));
		$query->relation('children')->select('id')->separate();
		$query->fetchOne(10);
	}

	public function testSessionResolvesQueryOnlyLoaderThroughServices(): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => MetadataServiceQueryLoader::class]);
		$resolutions = 0;
		$services = (new SimpleServiceResolver())->factory(MetadataServiceQueryLoader::class, static function () use (&$resolutions): MetadataServiceQueryLoader {
			++$resolutions;

			return new MetadataServiceQueryLoader(2);
		});
		$session = new Session($database, $registry, services: $services);
		$owners = $registry->getCollection('owners');
		$relation = $owners->getRelation('children');
		[$member] = $session->loadRelation($relation, [10]);
		self::assertSame(2, $member->get('id'));

		$query = $session->query($owners);
		$query->select($query->field('id'));
		$query->relation('children')->select('id')->separate();
		$expected = ['id' => 10, 'children' => [['id' => 2]]];
		self::assertSame($expected, $query->fetchOne(10));
		self::assertSame($expected, $query->copy()->fetchOne(10));

		$related = $query->related($owners);
		$related->select($related->field('id'));
		$related->relation('children')->select('id')->separate();
		self::assertSame($expected, $related->fetchOne(10));

		self::assertSame(
			['members' => [], 'coverage' => RelationCoverage::Unknown],
			$session->navigate($relation, $session->load($owners, ['id' => 10])),
		);
		self::assertSame(4, $resolutions);
	}

	public function testAuthorizedRuntimeResolvesLoadersOnCollectionAndSchemaQueries(): void
	{
		[$database, $registry] = $this->fixture(
			localMetadata: ['query.loader' => MetadataServiceQueryLoader::class],
			authorizeReads: true,
		);
		$services = (new SimpleServiceResolver())->factory(
			MetadataServiceQueryLoader::class,
			static fn (): MetadataServiceQueryLoader => new MetadataServiceQueryLoader(2),
		);
		$runtime = DataRuntime::fromDatabase($database)->withServices($services)->forUser('reader');
		$query = $runtime->query($registry->getCollection('owners'));
		$query->select($query->field('id'));
		$query->relation('children')->select('id')->separate();

		$expected = ['id' => 10, 'children' => [['id' => 2]]];
		self::assertSame($expected, $query->fetchOne(10));
		self::assertSame($expected, $query->copy()->fetchOne(10));
		self::assertSame($expected, $runtime->query($query->getRepresentationSchema())->fetchOne(10));
	}

	#[TestWith([HasManyLoader::class])]
	#[TestWith([KeyedChildrenLoader::class])]
	public function testNavigationFollowsRecordKeysWithoutConstructingTheSqlLoader(string $loader): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => $loader]);
		$services = (new SimpleServiceResolver())->factory(
			$loader,
			static fn () => throw new RuntimeException('Navigation must not instantiate the SQL loader.'),
		);
		$session = new Session($database, $registry, services: $services);
		$owners = $registry->getCollection('owners');
		$owner = $session->load($owners, ['id' => 10]);
		$child = $session->load($registry->getCollection('children'), ['id' => 1, 'ownerId' => 10]);
		self::assertSame(
			['members' => [$child], 'coverage' => RelationCoverage::Partial],
			$session->navigate($owners->getRelation('children'), $owner),
		);
	}

	public function testTwoSelectionsKeepTheirOwnOrderOverTheSameStoredChildren(): void
	{
		[$db, $registry] = $this->fixture();
		$session = new Session($db, $registry);
		$owners = $registry->getCollection('owners');
		$first = $session->query($owners)->select('id');
		$first->children->select('id')->orderBy($first->children->id->asc());
		$ascending = $first->to(stdClass::class)->writable($session)->fetchOne(10);
		$second = $session->query($owners)->select('id');
		$second->children->select('id')->orderBy($second->children->id->desc());
		$descending = $second->to(stdClass::class)->writable($session)->fetchOne(10);

		self::assertSame([1, 2], array_column($ascending->children, 'id'));
		self::assertSame([2, 1], array_column($descending->children, 'id'));
		self::assertSame(
			$session->representations->getRecord($ascending->children[0]),
			$session->representations->getRecord($descending->children[1]),
		);
	}

	public function testUnmatchedLoaderRowsNeverEnterOrRefreshTheSession(): void
	{
		[$db, $registry] = $this->fixture(localMetadata: ['query.loader' => CatalogChildren::class]);
		$session = new Session($db, $registry);
		$owners = $registry->getCollection('owners');
		$children = $registry->getCollection('children');
		$relation = $owners->getRelation('children');
		$existing = $session->load($children, ['id' => 99, 'label' => 'old']);
		$members = $session->loadRelation($relation, [10]);
		self::assertSame([1], array_map(static fn ($record) => $record->get('id'), $members));
		self::assertSame([], $session->recordStore->query($owners)->getAll());
		self::assertSame($existing, $session->recordStore->getCurrent($existing));
		self::assertNull($session->recordStore->find($children->getKey(98)));
		self::assertCount(2, $session->recordStore->query($children)->getAll());

		$query = $session->query($owners)->select('id');
		$query->children->select('label');
		[$one, $empty] = $query->to(stdClass::class)->writable($session)->fetchAll();
		self::assertSame('Present', $one->children[0]->label);
		self::assertSame([], $empty->children);
		self::assertSame($existing, $session->recordStore->getCurrent($existing));
		self::assertNull($session->recordStore->find($children->getKey(98)));
		self::assertCount(2, $session->recordStore->query($children)->getAll());
		self::assertSame(RelationCoverage::Partial, $session->representations->getRepresentation($one)->getRelation('children')->getCoverage());
		self::assertSame(RelationCoverage::Full, $session->representations->getRepresentation($empty)->getRelation('children')->getCoverage());
	}

	public function testUnmatchedFieldsCannotReachTheSameIdentityThroughAnotherRelation(): void
	{
		[$db, $registry] = $this->fixture(localMetadata: ['query.loader' => CatalogChildren::class]);
		$session = new Session($db, $registry);
		$query = $session->query($registry->getCollection('owners'))->select('id');
		$query->children->select('label');
		$query->latestChild->select('id');
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(10);

		self::assertSame(2, $owner->latestChild->id);
		$latest = $session->representations->getRecord($owner->latestChild);
		self::assertSame(10, $latest->get('ownerId'));
		self::assertFalse($latest->has('label'));
		self::assertSame(['Present'], array_column($owner->children, 'label'));
	}

	#[TestWith([MetadataQueryLoader::class])]
	#[TestWith([CatalogChildren::class])]
	public function testCustomLoaderCannotInferMembershipFromMatchingKeys(string $loader): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => $loader]);
		$session = new Session($database, $registry);
		$owners = $registry->getCollection('owners');
		$relation = $owners->getRelation('children');
		$members = $session->loadRelation($relation, [10]);
		self::assertSame([1], array_map(static fn (Record $member) => $member->get('id'), $members));
		$session->load($registry->getCollection('children'), ['id' => 2, 'ownerId' => 10]);
		self::assertSame(
			['members' => [], 'coverage' => RelationCoverage::Unknown],
			$session->navigate($relation, $session->load($owners, ['id' => 10])),
		);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testLoadOnlyRuleCannotBecomeAnUnfilteredSqlPredicate(bool $exists): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => MetadataQueryLoader::class]);
		$query = (new Session($database, $registry))->query($registry->getCollection('owners'));
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('does not support');
		if ($exists) {
			$query->relatedQuery($query->children);
		} else {
			$query->children->getJoinedSource();
		}
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testCustomRuleMatchesThroughBothSqlPredicates(bool $exists): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => SelectedChildLoader::class]);
		$session = new Session($database, $registry);
		foreach ([1, 2] as $id) {
			$query = $session->query($registry->getCollection('owners'))->select('id');
			$query->children->select('id');
			$query->where($exists
				? x()->exists($query->relatedQuery($query->children, static fn ($sub) => $sub->where($sub->id->eq($id))))
				: $query->children->id->eq($id));
			self::assertSame($id === 1 ? [['id' => 10, 'children' => [['id' => 1]]]] : [], $query->fetchAll());
		}
	}

	public function testSharedQueryPreservesLeftJoinParentsAndKeepsAliasesIndependent(): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => SharedChildrenLoader::class]);
		$query = (new Session($database, $registry))->query($registry->getCollection('owners'));
		$a = $query->relation('children', 'first');
		$b = $query->relation('children', 'second');
		$query->select('id', $a->id->as('a'), $b->id->as('b'))->orderBy($query->id->asc());
		$expected = [
			['id' => 10, 'a' => 1, 'b' => 2],
			['id' => 20, 'a' => null, 'b' => null],
		];
		self::assertSame($expected, $query->fetchAll());
		$a->select('id');
		$b->select('id');
		$query->where(x()->exists($query->relatedQuery($b)));
		$rows = [$expected[0] + ['first' => [['id' => 1]], 'second' => [['id' => 2]]]];
		self::assertSame($rows, $query->fetchAll());
		self::assertSame($rows, $query->copy()->fetchAll());
	}

	#[TestWith(['limit', 'per-owner'])]
	#[TestWith(['offset', 'per-owner'])]
	#[TestWith(['sorted', 'per-owner'])]
	#[TestWith(['projected', 'select()'])]
	#[TestWith(['nested', 'select()'])]
	#[TestWith(['grouped', 'grouped'])]
	#[TestWith(['having', 'grouped'])]
	#[TestWith(['wrongSource', 'newQuery()'])]
	public function testFetchManyRejectsIncompatibleQueryOptions(string $alias, string $reason): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => SharedChildrenLoader::class]);
		$query = (new Session($database, $registry))->query($registry->getCollection('owners'));
		$query->relation('children', $alias)->select('id');
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage($reason);
		$query->fetchAll();
	}

	#[TestWith(['traversal'])]
	#[TestWith(['joined'])]
	#[TestWith(['excluded'])]
	public function testJoinRejectsRulesThatCannotBeAppliedToOn(string $alias): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => SharedChildrenLoader::class]);
		$query = (new Session($database, $registry))->query($registry->getCollection('owners'));
		$relation = $query->relation('children', $alias);
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('Override join()');
		$relation->getJoinedSource();
	}

	public function testFilteredQueryContradictsKeyOnlyMembership(): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => IncorrectKeyLoader::class]);
		$query = (new Session($database, $registry))->query($registry->getCollection('owners'));
		$query->children->select('id');
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('Remove MatchesByKeyInterface');
		$query->fetchAll();
	}

	public function testFilteredSingularLoaderCannotInferMembershipFromKeys(): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => SelectedOneLoader::class], relationType: HasOneRelation::class);
		$session = new Session($database, $registry);
		$owners = $registry->getCollection('owners');
		$query = $session->query($owners)->select('id');
		$query->children->select('id');
		self::assertSame(['id' => 20, 'children' => null], $query->fetchOne(20));
		$query->children->separate();
		self::assertSame(['id' => 20, 'children' => null], $query->fetchOne(20));

		$owner = $session->load($owners, ['id' => 20]);
		$session->load($registry->getCollection('children'), ['id' => 4, 'ownerId' => 20]);
		self::assertSame(
			['members' => [], 'coverage' => RelationCoverage::Unknown],
			$session->navigate($owners->getRelation('children'), $owner),
		);
	}

	public function testFullLoaderReportCannotOverrideQueryFilter(): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => SelectedChildLoader::class]);
		$session = new Session($database, $registry);
		$query = $session->query($registry->getCollection('owners'))->select('id');
		$query->children->select('id')->where($query->children->id->eq(2));
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(10);
		self::assertSame([], $owner->children);
		self::assertSame(RelationCoverage::Partial, $session->representations->getRepresentation($owner)->getRelation('children')->getCoverage());
	}

	public function testNavigatorUsesServicesAndOwnerCoverageIsIndependentOfStoredSlice(): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => SelectedChildLoader::class]);
		$loader = new SelectedChildLoader(2);
		$services = (new SimpleServiceResolver())->factory(SelectedChildLoader::class, static fn () => $loader);
		$session = new Session($database, $registry, services: $services);
		$owners = $registry->getCollection('owners');
		$query = $session->query($owners)->select('id');
		$query->children->select('id', 'label');
		$query->orderBy($query->id->asc());
		[$first, $second] = $query->to(stdClass::class)->writable($session)->fetchAll();
		self::assertSame(2, $first->children[0]->id);
		self::assertSame([], $second->children);
		self::assertSame(RelationCoverage::Full, $session->representations->getRepresentation($first)->getRelation('children')->getCoverage());
		self::assertSame(RelationCoverage::Partial, $session->representations->getRepresentation($second)->getRelation('children')->getCoverage());
		self::assertSame(RelationCoverage::Partial, $session->query($owners)->fetchRelationByKey('children', [20])['coverage']);
		$session->load($registry->getCollection('children'), ['id' => 1, 'ownerId' => 10]);
		$nav = $session->navigate($owners->getRelation('children'), $session->representations->getRecord($first));
		self::assertSame([2], array_map(static fn ($row) => $row->get('id'), $nav['members']));
		self::assertSame(RelationCoverage::Partial, $nav['coverage']);
		$session->update(['id' => 2, 'label' => 'Updated'], $registry->getCollection('children'));
		self::assertTrue($session->flush());
		self::assertGreaterThan(1, $loader->navigations);
		self::assertSame('Updated', $first->children[0]->label);
	}

	public function testWritableProjectionKeepsSqlLoadedMembersWithoutANavigator(): void
	{
		[$database, $registry] = $this->fixture(localMetadata: ['query.loader' => MetadataQueryLoader::class]);
		$session = new Session($database, $registry);
		$query = $session->query($registry->getCollection('owners'));
		$query->select($query->field('id'));
		$query->relation('children')->select('id', 'label');
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(10);
		self::assertInstanceOf(stdClass::class, $owner);
		self::assertSame(RelationCoverage::Unknown, $session->representations->getRepresentation($owner)->getRelation('children')->getCoverage());
		self::assertSame(RelationCoverage::Unknown, $session->query($registry->getCollection('owners'))->fetchRelationByKey('children', [10])['coverage']);
		[$member] = $owner->children;
		self::assertSame(1, $member->id);

		$session->update(['id' => 1, 'label' => 'Updated'], $registry->getCollection('children'));
		self::assertTrue($session->flush());
		self::assertTrue($session->getLastReconciliation()->isComplete());
		self::assertSame([$member], $owner->children);
		self::assertSame('Updated', $member->label);
	}

	public function testQueryOnlyNativeRelationLoadsAndRemainsReadOnly(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$owners = $registry->getCollection('owners');
		$relation = $owners->getRelation('latestChild');
		[$loaded] = $session->loadRelation($relation, [10]);
		self::assertSame(2, $loaded->get('id'));

		$query = $session->query($owners);
		$query->select($query->field('id'));
		$query->relation('latestChild')->select('id');
		self::assertSame(['id' => 10, 'latestChild' => ['id' => 2]], $query->fetchOne(10));

		$owner = $session->load($owners, ['id' => 10]);
		self::assertSame(['members' => [], 'coverage' => RelationCoverage::Unknown], $session->navigate($relation, $owner));
		self::assertFalse(RelationMetadataResolver::hasPlanner($relation));
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("Relation 'owners.latestChild'");
		$session->relation($owner, 'latestChild')->set(1);
	}

	#[TestWith([[], [], HasManyRelation::class, null])]
	#[TestWith([[self::TYPE_PLANNER => MetadataRelationPlanner::class], [], HasManyRelation::class, 'registry'])]
	#[TestWith([[self::TYPE_PLANNER => MetadataRelationPlanner::class], ['orm.planner' => MetadataLocalRelationPlanner::class], HasManyRelation::class, 'local'])]
	#[TestWith([[self::TYPE_PLANNER => null], ['orm.planner' => MetadataLocalRelationPlanner::class], HasManyRelation::class, 'local'])]
	#[TestWith([['orm.planners.' . MetadataHasManyRelation::class => MetadataRelationPlanner::class], [], MetadataHasManyRelation::class, 'registry'])]
	public function testPlanningUsesItsOwnMetadataAndResolvesTheServiceOnlyDuringFlush(
		array $registryMetadata,
		array $localMetadata,
		string $relationType,
		?string $expectedLabel,
	): void {
		[$database, $registry] = $this->fixture($registryMetadata, ['query.loader' => null] + $localMetadata, $relationType);
		$resolutions = [];
		$services = (new SimpleServiceResolver())
			->factory(MetadataRelationPlanner::class, static function () use (&$resolutions): MetadataRelationPlanner {
				$resolutions[] = 'registry';

				return new MetadataRelationPlanner('registry');
			})
			->factory(MetadataLocalRelationPlanner::class, static function () use (&$resolutions): MetadataLocalRelationPlanner {
				$resolutions[] = 'local';

				return new MetadataLocalRelationPlanner('local');
			});
		$session = new Session($database, $registry, services: $services);
		$owners = $registry->getCollection('owners');
		self::assertTrue(RelationMetadataResolver::hasPlanner($owners->getRelation('children')));
		$session->relation($session->identify($owners, 10), 'children')->attach(3);
		self::assertSame([], $resolutions);
		self::assertTrue($session->flush());
		self::assertSame($expectedLabel === null ? [] : [$expectedLabel], $resolutions);
		self::assertSame(
			['owner_id' => 10, 'label' => $expectedLabel],
			$database->fetchOne('SELECT owner_id, label FROM children WHERE id = 3'),
		);
	}

	#[TestWith([[self::TYPE_PLANNER => null], [], HasManyRelation::class])]
	#[TestWith([[self::TYPE_PLANNER => MetadataRelationPlanner::class], ['orm.planner' => null], HasManyRelation::class])]
	#[TestWith([[self::TYPE_PLANNER => MetadataRelationPlanner::class], [], MetadataHasManyRelation::class])]
	#[TestWith([[], [], MetadataHasManyRelation::class])]
	public function testMissingPlannerBlocksWritesAndPreservesSqlLoading(
		array $registryMetadata,
		array $localMetadata,
		string $relationType,
	): void {
		[$database, $registry] = $this->fixture($registryMetadata, ['query.loader' => MetadataQueryLoader::class] + $localMetadata, $relationType);
		$session = new Session($database, $registry);
		$owners = $registry->getCollection('owners');
		$relation = $owners->getRelation('children');
		self::assertCount(1, $session->loadRelation($relation, [10]));
		self::assertFalse(RelationMetadataResolver::hasPlanner($relation));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("Relation 'owners.children'");
		$session->relation($session->identify($owners, 10), 'children')->attach(3);
	}

	#[TestWith([['query.loader' => MetadataRelationPlanner::class], true])]
	#[TestWith([['orm.planner' => MetadataQueryLoader::class], false])]
	public function testSqlLoaderAndPlannerRequireTheirOwnInterfaces(array $metadata, bool $read): void
	{
		[$database, $registry] = $this->fixture(localMetadata: $metadata);
		$session = new Session($database, $registry);
		$owners = $registry->getCollection('owners');
		if ($read) {
			$this->expectException(RelationLoaderException::class);
			$this->expectExceptionMessage(LoaderInterface::class);
			$session->loadRelation($owners->getRelation('children'), [10]);

			return;
		}

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(RelationPlannerInterface::class);
		$session->relation($session->identify($owners, 10), 'children')->attach(3);
	}

	#[TestWith([[], true, ['children']])]
	#[TestWith([[self::TYPE_LOADER => MetadataQueryLoader::class], true, []])]
	#[TestWith([[self::TYPE_LOADER => null], true, []])]
	#[TestWith([[], false, ['owner']])]
	#[TestWith([[self::TYPE_LOADER => MetadataQueryLoader::class], false, []])]
	#[TestWith([[self::TYPE_LOADER => null], false, []])]
	#[TestWith([[self::TYPE_LOADER => MetadataRelationPlanner::class], false, []])]
	#[TestWith([[self::TYPE_LOADER => KeyedChildrenLoader::class], true, ['children']])]
	#[TestWith([[self::TYPE_LOADER => SelectedChildLoader::class], true, []])]
	public function testOnlyKeyBasedLoadersInferInverseLinks(array $metadata, bool $writeFromChild, array $expected): void
	{
		[$database, $registry] = $this->fixture($metadata);
		$session = new Session($database, $registry);
		$owners = $registry->getCollection('owners');
		$children = $registry->getCollection('children');
		$inferred = [];
		$session->forCollection($writeFromChild ? $owners : $children)->on(PlanHook::Plan, static function (ChangeSet $change) use (&$inferred): void {
			foreach ($change->getRelations() as $relation) {
				$inferred[] = $relation->relation;
			}
		});

		if ($writeFromChild) {
			$session->relation($session->identify($children, 3), 'owner')->set(10);
		} else {
			$session->relation($session->identify($owners, 10), 'children')->attach(3);
		}
		self::assertTrue($session->flush());
		self::assertSame($expected, $inferred);
		self::assertSame(['owner_id' => 10], $database->fetchOne('SELECT owner_id FROM children WHERE id = 3'));

		$table = (new RegistrySchemaBuilder())->build($registry)->getTable('children');
		self::assertNotNull($table);
		[$foreignKey] = $table->foreignKeys;
		self::assertSame(['owner_id'], $foreignKey->columns);
		self::assertSame('owners', $foreignKey->referencedTable);
		self::assertSame(['id'], $foreignKey->referencedColumns);
	}

	/**
	 * @param array<string, mixed> $registryMetadata
	 * @param array<string, mixed> $localMetadata
	 * @param class-string<HasManyRelation> $relationType
	 * @return array{Database, Registry}
	 */
	private function fixture(
		array $registryMetadata = [],
		array $localMetadata = [],
		string $relationType = HasManyRelation::class,
		bool $authorizeReads = false,
	): array {
		$definitions = new Definitions();
		foreach ($registryMetadata as $key => $value) {
			$definitions->metadata($key, $value);
		}
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$relation = $owners->relation('children', $relationType)->collection('children')->innerKey('id')->outerKey('ownerId')->nullable(true);
		foreach ($localMetadata as $key => $value) {
			$relation->metadata($key, $value);
		}
		$owners->relation('latestChild', FirstOfManyRelation::class)
			->collection('children')->innerKey('id')->outerKey('ownerId')->orderBy(['id' => 'desc']);
		$children = $definitions->collection('children')->primaryKey('id');
		$children->field('id', 'int');
		$children->field('ownerId', 'int')->column('owner_id')->nullable(true);
		$children->field('label', 'string')->nullable(true);
		$children->belongsTo('owner', 'owners')->innerKey('ownerId')->outerKey('id');
		if ($authorizeReads) {
			$owners->policy(AllowAllPolicy::class);
			$children->policy(AllowAllPolicy::class);
		}

		$database = Database::sqliteMemory();
		$database->sql('PRAGMA foreign_keys = ON');
		$database->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$database->sql('CREATE TABLE children (id INTEGER PRIMARY KEY, owner_id INTEGER REFERENCES owners(id), label TEXT)');
		$database->sql('INSERT INTO owners VALUES (10), (20)');
		$database->sql('INSERT INTO children (id, owner_id) VALUES (1, 10), (2, 10), (3, NULL), (4, 20)');

		return [$database, $definitions->build()];
	}
}

final class MetadataHasManyRelation extends HasManyRelation
{
}

class MetadataQueryLoader extends AbstractLoader
{
	public function __construct(protected readonly int $id = 1)
	{
	}

	public function fetch(Load $branch): ?Closure
	{
		$query = $this->newQuery($branch);
		$query->where($query->id->eq($this->id));

		return $this->fetchMany($branch, $query);
	}
}

final class KeyedChildrenLoader extends AbstractLoader implements MatchesByKeyInterface
{
	public function fetch(Load $branch): ?Closure
	{

		return (new HasManyLoader())->fetch($branch);
	}
}

class SharedChildrenLoader extends AbstractLoader
{
	protected function query(RelationRef $relation): SelectQuery
	{
		$children = $this->newQuery($relation);
		switch ($relation->getName()) {
			case 'limit':
				return $children->limit(1);
			case 'offset':
				return $children->offset(1);
			case 'sorted':
				return $children->orderBy($children->id->desc());
			case 'projected':
				return $children->select('id');
			case 'nested':
				$children->owner->select('id');

				return $children;
			case 'grouped':
				return $children->groupBy($children->id);
			case 'having':
				return $children->having($children->id->gt(0));
			case 'wrongSource':
				return $relation->getQuery();
			case 'traversal':
				return $children->where($children->owner->id->gt(0));
			case 'joined':
				$children->join($relation->getQuery()->getCollection());

				return $children;
			case 'excluded':
				return $children->withoutScope('scope.hidden');
		}

		return $children->where($children->id->eq($relation->getName() === 'second' ? 2 : 1));
	}

	public function fetch(Load $load): ?Closure
	{
		return $this->fetchMany($load, $this->query($load->getSelection()));
	}
}

final class IncorrectKeyLoader extends SharedChildrenLoader implements MatchesByKeyInterface
{
}

final class SelectedOneLoader extends AbstractSingularLoader
{
	protected function query(RelationRef $relation): SelectQuery
	{
		$children = $this->newQuery($relation);

		return $children->where($children->id->eq(1));
	}
}

final class SelectedChildLoader extends AbstractLoader implements RecordNavigatorInterface
{
	public int $navigations = 0;

	public function __construct(private readonly int $id = 1)
	{
	}

	protected function query(RelationRef $relation): SelectQuery
	{
		$children = $this->newQuery($relation);

		return $children->where($children->id->eq($this->id));
	}

	public function fetch(Load $branch): ?Closure
	{
		$branch->setCoverage(RelationCoverage::Full);

		$this->configureSeparateQuery($branch, $this->query($branch->getSelection()));

		return function (Load $branch): void {
			foreach ($branch->getOwners() as $owner) {
				if ($owner->get('id') === 20) {
					$branch->setCoverage(RelationCoverage::Partial, $owner);
				}
			}
			$this->applySeparateQueryOptions($branch);
			$this->executeSeparateByReferences($branch);
		};
	}

	public function navigate(RelationInterface $relation, Record $owner, RecordIndexInterface $records): array
	{
		++$this->navigations;
		$result = $records->followPath($owner, $relation->getRelationPath()->navigationPath());
		$result['members'] = array_values(array_filter($result['members'], fn (Record $child) => $child->get('id') === $this->id));

		return $result;
	}
}

final class MetadataSecondQueryLoader extends MetadataQueryLoader
{
	public function __construct()
	{
		parent::__construct(2);
	}
}

final class MetadataServiceQueryLoader extends MetadataQueryLoader
{
	public function __construct(int $id)
	{
		parent::__construct($id);
	}
}

readonly class MetadataRelationPlanner implements RelationPlannerInterface
{
	public function __construct(private string $label)
	{
	}

	public function plan(RelationInterface $relation, RelationMutation $mutation, RecordStore $recordStore, Attempt $attempt): void
	{
		$command = planForeignKey(
			$mutation->action,
			foreignKeyFieldMap($relation, onOwner: false),
			$mutation->owner,
			$mutation->targets[0],
			$attempt,
			realized: $mutation->contribution($relation),
		);
		$command->values->set('label', $this->label, Origin::Inferred);
	}
}

final readonly class MetadataLocalRelationPlanner extends MetadataRelationPlanner
{
}

final class CatalogChildren implements LoaderInterface
{
	public function fetch(Load $load): ?Closure
	{
		$load->setRows([
			['id' => 1, 'ownerId' => 10, 'label' => 'Present'],
			['id' => 2, 'ownerId' => 50, 'label' => 'Unmatched fragment'],
			['id' => 99, 'ownerId' => 50, 'label' => 'Unrelated'],
			['id' => 98, 'ownerId' => 50, 'label' => 'Unrelated new row'],
		]);

		return null;
	}

	public function load(Load $load): void
	{
		foreach ($load->getOwners() as $owner) {
			$load->setCoverage($owner->getFields()['id'] === 10 ? RelationCoverage::Partial : RelationCoverage::Full, $owner);
		}
		foreach ($load->getRows() as $fields) {
			$load->put($fields);
		}
	}
}
