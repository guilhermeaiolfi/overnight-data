<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use Closure;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NestedWriteAuthorizationTest extends TestCase
{
	public function testCoverageIsLimitedToTheNestedInsertAndItsFlush(): void
	{
		[$database, $session, $news, $images, , $child] = $this->fixture();
		$this->submit($session, $news, (object) ['caption' => 'Cover']);
		self::assertTrue($session->flush());
		self::assertSame([['news_id' => 1, 'caption' => 'Cover']], $this->images($database));
		self::assertContains(['news', 'images', 1, ['caption' => 'Cover', 'news_id' => 1]], $child->contexts);

		$session->create(['caption' => 'Direct', 'news_id' => 1], $images);
		$this->assertDenied($session->flush(...));
		self::assertCount(1, $this->images($database));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testInverseObservationDoesNotAuthorizeAnExtraRealizedLink(bool $extraLink): void
	{
		[$database, $session, $news] = $this->fixture(withInverse: true);
		$observed = [];
		$session->forCollection('images')->on(PlanHook::Plan, static function (ChangeSet $change) use (&$observed): void {
			foreach ($change->getRelations() as $link) {
				$observed[] = $link->relation;
			}
		});
		$session->forCollection('images')->on(CommandHook::Enrich, static function (Command $command) use ($news, $extraLink): void {
			$links = array_values(array_filter($command->getObservedItems(), static fn ($item) => $item instanceof RelationLink));
			self::assertCount(1, $links);
			self::assertSame('news', $links[0]->relation);
			if ($extraLink) {
				$child = $command->getRecord();
				self::assertNotNull($child);
				$extra = ChangeSet::relational($child, Origin::Inferred);
				$command->realizes($extra->link('news', new Record($news), Origin::Inferred));
			}
		});
		$this->submit($session, $news, (object) ['caption' => 'Cover']);

		if ($extraLink) {
			$this->assertDenied($session->flush(...));
			self::assertSame([], $this->images($database));
		} else {
			self::assertTrue($session->flush());
			self::assertSame([['news_id' => 1, 'caption' => 'Cover']], $this->images($database));
		}
		self::assertSame(['news'], $observed);
	}

	#[TestWith([false, true, false])]
	#[TestWith([true, false, false])]
	#[TestWith([false, false, true])]
	public function testVetoParentDenialAndParentScopeEachPreventTheInsert(bool $veto, bool $denyParent, bool $outOfScope): void
	{
		[$database, $session, $news, , $parent, $child] = $this->fixture();
		$child->veto = $veto;
		$child->direct = $denyParent || $outOfScope;
		$parent->allow = ! $denyParent;
		$parent->scope = $outOfScope;
		$this->submit($session, $news, (object) ['caption' => 'Cover']);

		$this->assertDenied($session->flush(...));
		self::assertSame([], $this->images($database));
	}

	public function testSharedChildMustBeAuthorizedThroughBothSubmittedRelationsOnEveryAttempt(): void
	{
		[$database, $session, $news, , $parent, $child] = $this->fixture();
		$image = (object) ['caption' => 'Cover'];
		$this->submit($session, $news, $image, $image);
		$this->assertDenied($session->flush(...));
		self::assertSame([], $this->images($database));
		self::assertContains('alternateImages', array_column($child->contexts, 1));

		$parent->covered[] = 'alternateImages';
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([], $this->images($database));

		$parent->covered = ['images'];
		$this->assertDenied($session->flush(...));
		self::assertSame([], $this->images($database));

		$parent->covered[] = 'alternateImages';
		self::assertTrue($session->flush());
		self::assertSame([['news_id' => 1, 'caption' => 'Cover']], $this->images($database));
	}

	public function testAReplannedInsertKeepsItsOriginAndChecksItsFinalPayload(): void
	{
		[$database, $session, $news, , , $child] = $this->fixture();
		$caption = 'Forbidden';
		$session->forCollection('images')->on(PlanHook::Plan, static function (ChangeSet $change, Planning $plan) use (&$caption): void {
			$replacement = Command::fromChangeSet($change);
			$replacement->values->set('caption', $caption, Origin::User);
			$plan->replacePrimaryCommand($change, $replacement);
		});
		$this->submit($session, $news, (object) ['caption' => 'Cover']);

		$this->assertDenied($session->flush(...));
		self::assertSame([], $this->images($database));
		self::assertContains(['news', 'images', 1, ['caption' => 'Forbidden', 'news_id' => 1]], $child->contexts);

		$caption = 'Approved';
		self::assertTrue($session->flush());
		self::assertSame([['news_id' => 1, 'caption' => 'Approved']], $this->images($database));
	}

	public function testScheduledDirectInsertRollsBackAnAlreadyExecutedNestedInsert(): void
	{
		[$database, $session, $news, $images, , $child] = $this->fixture();
		$session->forCollection('images')->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($images): void {
			$after->schedule(ChangeSet::create(new Record($images))->set(['news_id' => 1, 'caption' => 'Direct']));
		});
		$this->submit($session, $news, (object) ['caption' => 'Cover']);

		$this->assertDenied($session->flush(...));
		self::assertContains(['news', 'images', 1, ['caption' => 'Cover', 'news_id' => 1]], $child->contexts);
		self::assertContains([null, null, null, ['news_id' => 1, 'caption' => 'Direct']], $child->contexts);
		self::assertSame([], $this->images($database));
	}

	public function testExplicitCreateInsideTheGraphStillNeedsItsOwnGrant(): void
	{
		[$database, $session, $news, $images] = $this->fixture();
		$image = (object) ['caption' => 'Direct'];
		$session->create($image, $images);
		$this->submit($session, $news, $image);

		$this->assertDenied($session->flush(...));
		self::assertSame([], $this->images($database));
	}

	public function testNewOwnerKeepsCreatePermissionWhenItsKeyHasBeenGenerated(): void
	{
		[$database, $session, $news, , $parent, $child] = $this->fixture();
		$parent->operation = Action::Create;
		$parent->scope = true;
		$session->create((object) ['editor' => 7, 'images' => [(object) ['caption' => 'Cover']]], $news);

		self::assertTrue($session->flush());
		self::assertSame([['news_id' => 3, 'caption' => 'Cover']], $this->images($database));
		self::assertContains(['news', 'images', 3, ['caption' => 'Cover', 'news_id' => 3]], $child->contexts);
	}

	public function testTriggerCannotPersistTheChildUnderADifferentOwner(): void
	{
		[$database, $session, $news] = $this->fixture();
		$database->sql('CREATE TRIGGER move_image AFTER INSERT ON images BEGIN UPDATE images SET news_id = 2 WHERE id = NEW.id; END');
		$this->submit($session, $news, (object) ['caption' => 'Cover']);

		$this->assertDenied($session->flush(...));
		self::assertSame([], $this->images($database));
	}

	public function testRewritingTheForeignKeyCannotBorrowTheParentGrant(): void
	{
		[$database, $session, $news] = $this->fixture();
		$session->forCollection('images')->on(CommandHook::Enrich, static function (Command $command): void {
			$command->values->set('news_id', 2, Origin::Behavior);
		});
		$this->submit($session, $news, (object) ['caption' => 'Cover']);

		$this->assertDenied($session->flush(...));
		self::assertSame([], $this->images($database));
	}

	/** @return array{Database, Session, CollectionInterface, CollectionInterface, NestedNewsPolicy, NestedImagePolicy} */
	private function fixture(bool $withInverse = false): array
	{
		$definitions = new Definitions();
		$news = $definitions->collection('news')->primaryKey('id')->policy(NestedNewsPolicy::class);
		$news->field('id', 'int');
		$news->field('editor', 'int');
		$news->hasMany('images', 'images')->innerKey('id')->outerKey('news_id')->exclusive(true);
		$news->hasMany('alternateImages', 'images')->innerKey('id')->outerKey('news_id')->exclusive(true);
		$image = $definitions->collection('images')->primaryKey('id')->policy(NestedImagePolicy::class);
		$image->field('id', 'int');
		$image->field('news_id', 'int');
		$image->field('caption', 'string');
		if ($withInverse) {
			$image->belongsTo('news', 'news')->innerKey('news_id')->outerKey('id')->foreignKey(false);
		}
		$registry = $definitions->build();

		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE news (id INTEGER PRIMARY KEY, editor INTEGER NOT NULL)');
		$database->sql('INSERT INTO news VALUES (1, 8), (2, 7)');
		$database->sql('CREATE TABLE images (id INTEGER PRIMARY KEY, news_id INTEGER NOT NULL, caption TEXT)');
		$parent = new NestedNewsPolicy();
		$child = new NestedImagePolicy();
		$services = new SimpleServiceResolver([NestedNewsPolicy::class => $parent, NestedImagePolicy::class => $child]);
		$runtime = DataRuntime::fromDatabase($database)->withServices($services)->forUser(7);
		$session = $runtime->session($registry);

		return [$database, $session, $registry->getCollection('news'), $registry->getCollection('images'), $parent, $child];
	}

	private function submit(Session $session, CollectionInterface $news, object $image, ?object $alternate = null): void
	{
		$query = new SelectQuery($news);
		$query->select($query->field('id'));
		$query->relation('images')->select('id', 'caption');
		$dto = (object) ['id' => 1, 'images' => [$image]];
		if ($alternate !== null) {
			$query->relation('alternateImages')->select('id', 'caption');
			$dto->alternateImages = [$alternate];
		}
		$session->update($dto, $query->getRepresentationSchema())->identity(1);
	}

	private function images(Database $database): array
	{
		return $database->table('images')->select('news_id', 'caption')->fetchAll();
	}

	private function assertDenied(Closure $action): void
	{
		try {
			$action();
			self::fail('Expected access to be denied.');
		} catch (AccessDeniedException $error) {
			self::assertFalse($error->isGuest());
		}
	}
}

final class NestedNewsPolicy extends AbstractPolicy
{
	public bool $allow = true;
	public bool $scope = false;
	public array $covered = ['images'];
	public Action $operation = Action::Update;

	public function create(OperationContext $context): bool
	{
		return $this->allow;
	}

	public function update(OperationContext $context): bool
	{
		return $this->allow;
	}

	public function covers(OperationContext $context): array
	{
		return $context->operation === $this->operation ? $this->covered : [];
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return $this->scope
			? new Scope('editor', static fn (FieldSourceInterface $source) => $source->field('editor')->eq($user))
			: null;
	}
}

final class NestedImagePolicy extends AbstractPolicy
{
	public bool $veto = false;
	public bool $direct = false;
	public array $contexts = [];

	public function before(OperationContext $context): ?bool
	{
		$this->contexts[] = [
			$context->parent?->collection->getName(),
			$context->relation,
			$context->parent?->key?->getValue(),
			$context->data,
		];

		return $this->veto || ($context->data['caption'] ?? null) === 'Forbidden' ? false : null;
	}

	public function create(OperationContext $context): bool
	{
		return $this->direct;
	}
}
