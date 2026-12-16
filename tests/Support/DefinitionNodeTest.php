<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use LogicException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\PlainDataAsserts;

final class DefinitionNodeTest extends TestCase
{
	use PlainDataAsserts;

	public function testCustomCollectionStateRoundTripsViaExportAndHydrateHooks(): void
	{
		$registry = new Registry();
		$collection = $registry->collection('users', TestStatefulCollectionNode::class);
		self::assertInstanceOf(TestStatefulCollectionNode::class, $collection);

		$collection->table('app_users')->tenantScoped(true)->tags(['core', 'auth']);

		$exported = $registry->all();
		self::assertPlainData($exported);
		self::assertSame('app_users', $exported['collections']['users']['table']);
		self::assertTrue($exported['collections']['users']['tenantScoped']);
		self::assertSame(['core', 'auth'], $exported['collections']['users']['tags']);

		$restored = new Registry($exported);
		$restoredCollection = $restored->getCollection('users');
		self::assertInstanceOf(TestStatefulCollectionNode::class, $restoredCollection);
		self::assertTrue($restoredCollection->isTenantScoped());
		self::assertSame(['core', 'auth'], $restoredCollection->getTags());
		self::assertSame($exported, $restored->all());
	}

	public function testDefinitionNodesCannotBeCloned(): void
	{
		$node = (new Registry())->collection('users', TestCollectionNode::class);

		$this->expectException(LogicException::class);
		clone $node;
	}
}

final class TestStatefulCollectionNode extends Collection
{
	private bool $tenantScoped = false;

	/** @var list<string> */
	private array $tags = [];

	public function tenantScoped(bool $tenantScoped): self
	{
		$this->tenantScoped = $tenantScoped;

		return $this;
	}

	public function isTenantScoped(): bool
	{
		return $this->tenantScoped;
	}

	/**
	 * @param list<string> $tags
	 */
	public function tags(array $tags): self
	{
		$this->tags = array_values($tags);

		return $this;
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

final class TestCollectionNode extends Collection
{
}
