<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use LogicException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionDraft;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\PlainDataAsserts;

final class DefinitionNodeTest extends TestCase
{
	use PlainDataAsserts;

	public function testCustomCollectionStateRoundTripsViaExportAndHydrateHooks(): void
	{
		$definitions = new Definitions();
		$draft = $definitions->collection('users', TestStatefulCollectionDraft::class);
		self::assertInstanceOf(TestStatefulCollectionDraft::class, $draft);

		$draft->table('app_users')->tenantScoped(true)->tags(['core', 'auth']);

		$draftExported = $definitions->toArray();
		self::assertPlainData($draftExported);
		self::assertSame('app_users', $draftExported['collections']['users']['table']);
		self::assertTrue($draftExported['collections']['users']['tenantScoped']);
		self::assertSame(['core', 'auth'], $draftExported['collections']['users']['tags']);

		$restoredDraft = Definitions::fromArray($draftExported)->getCollection('users');
		self::assertInstanceOf(TestStatefulCollectionDraft::class, $restoredDraft);
		self::assertTrue($restoredDraft->isTenantScoped());
		self::assertSame(['core', 'auth'], $restoredDraft->getTags());

		$registry = $definitions->build();
		$builtCollection = $registry->getCollection('users');
		self::assertInstanceOf(TestStatefulCollectionNode::class, $builtCollection);
		self::assertTrue($builtCollection->isTenantScoped());
		self::assertSame(['core', 'auth'], $builtCollection->getTags());

		$exported = $registry->toArray();
		self::assertPlainData($exported);
		self::assertSame('app_users', $exported['collections']['users']['table']);
		self::assertTrue($exported['collections']['users']['tenantScoped']);
		self::assertSame(['core', 'auth'], $exported['collections']['users']['tags']);

		$restored = Registry::fromArray($exported);
		$restoredCollection = $restored->getCollection('users');
		self::assertInstanceOf(TestStatefulCollectionNode::class, $restoredCollection);
		self::assertTrue($restoredCollection->isTenantScoped());
		self::assertSame(['core', 'auth'], $restoredCollection->getTags());
		self::assertSame($exported, $restored->toArray());
	}

	public function testDefinitionNodesCannotBeCloned(): void
	{
		$node = (new Definitions())->collection('users', TestCollectionDraft::class);

		$this->expectException(LogicException::class);
		clone $node;
	}
}

trait TestStatefulCollectionState
{
	private bool $tenantScoped = false;

	/** @var list<string> */
	private array $tags = [];

	public function isTenantScoped(): bool
	{
		return $this->tenantScoped;
	}

	/**
	 * @return list<string>
	 */
	public function getTags(): array
	{
		return $this->tags;
	}

	protected function exportState(): array
	{
		return array_merge(parent::exportState(), [
			'tenantScoped' => $this->tenantScoped,
			'tags' => $this->tags,
		]);
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (array_key_exists('tenantScoped', $state)) {
			$this->tenantScoped = (bool) $state['tenantScoped'];
		}
		if (isset($state['tags']) && is_array($state['tags'])) {
			$this->tags = array_values(array_map(static fn (mixed $tag): string => (string) $tag, $state['tags']));
		}
	}
}

final class TestStatefulCollectionDraft extends CollectionDraft
{
	use TestStatefulCollectionState;

	public function tenantScoped(bool $tenantScoped): self
	{
		$this->assertMutable('tenantScoped');
		$this->tenantScoped = $tenantScoped;

		return $this;
	}

	/**
	 * @param list<string> $tags
	 */
	public function tags(array $tags): self
	{
		$this->assertMutable('tags');
		$this->tags = array_values($tags);

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return TestStatefulCollectionNode::class;
	}
}

final class TestStatefulCollectionNode extends Collection
{
	use TestStatefulCollectionState;
}

final class TestCollectionDraft extends CollectionDraft
{
}
