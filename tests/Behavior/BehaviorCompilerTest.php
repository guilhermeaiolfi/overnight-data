<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\Timestamps;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\CollectionHook;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\CollectionPolicyInterface;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Support\SimpleContainer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class BehaviorCompilerTest extends TestCase
{
	public function testGlobalFiltersHiddenRulesPivotRulesAndLocalOverridesAreOrderIndependent(): void
	{
		$definitions = $this->createHookDefinitions();

		$registry = $definitions->build();

		foreach (['outside', 'excluded', 'hidden', 'pivot', 'disabled'] as $name) {
			$collection = $registry->resolveCollection($name);
			self::assertNotNull($collection);
			self::assertNull($collection->getMetadata(DefinitionMetadata::BEHAVIORS), $name);
			self::assertFalse($collection->hasField('global'), $name);
		}

		self::assertTrue($registry->getCollection('included')?->hasField('global'));
		self::assertTrue($registry->getCollection('override')?->hasField('local'));
		self::assertFalse($registry->getCollection('override')?->hasField('global'));
		self::assertTrue($registry->getCollection('hiddenOptIn')?->hasField('local'));
		self::assertTrue(BehaviorResolver::hasOnRegistry($registry, CompilerRecordingRegistryBehavior::class));
		self::assertSame(
			['afterDefineCollections' => ['disabled', 'override', 'hiddenOptIn', 'included', 'excluded', 'hidden', 'pivot', 'outside']],
			$registry->getMetadata('probe.summary'),
		);
		self::assertSame(['override', 'hiddenOptIn', 'included'], $registry->getMetadata('probe.validated'));
	}

	public function testCacheRoundTripRestoresPlainSpecsWithoutReplayingHooksOrLeakingBookkeeping(): void
	{
		$definitions = $this->createHookDefinitions();

		$cold = $definitions->build();
		$exported = $cold->toArray();

		// Strict cacheability: var_export() round-trips cleanly with zero objects or bookkeeping keys.
		$exportedPhp = 'return ' . var_export($exported, true) . ';';
		/** @var array<string, mixed> $reloadedPayload */
		$reloadedPayload = eval($exportedPhp);
		self::assertSame($exported, $reloadedPayload);
		self::assertArrayNotHasKey('values', $exported);
		self::assertSame(
			[CompilerRecordingRegistryBehavior::class => ['tag' => 'cached']],
			$exported['metadata']['data']['registryBehaviors'] ?? null,
		);
		foreach ($exported['collections'] as $name => $collectionExport) {
			self::assertArrayNotHasKey('pendingPolicy', $collectionExport['values'] ?? [], $name);
			self::assertArrayNotHasKey('pendingBehaviors', $collectionExport['values'] ?? [], $name);
		}
		self::assertSame(
			AllowAllPolicy::class,
			$exported['collections']['override']['values']['metadata']['data']['policy'] ?? null,
		);
		self::assertSame(
			[CompilerDefineFieldBehavior::class => ['field' => 'local']],
			$exported['collections']['override']['values']['metadata']['data']['behaviors'] ?? null,
		);

		$container = new SimpleContainer();
		$warm = Registry::fromArray($reloadedPayload);
		self::assertSame($exported, $warm->toArray());

		$override = $warm->getCollection('override');
		self::assertNotNull($override);

		self::assertTrue(BehaviorResolver::has($override, CompilerDefineFieldBehavior::class));
		self::assertTrue(BehaviorResolver::hasOnRegistry($warm, CompilerRecordingRegistryBehavior::class));
		self::assertTrue((new PolicyGate(new PolicyResolver($container)))->can(new OperationContext($override, Action::Get)));
	}

	public function testSourceRoundTripPreservesPendingDeclarationsAndRepeatedBuildsDoNotMutateAuthoringGraph(): void
	{
		$definitions = $this->createHookDefinitions();
		$snapshotBefore = $definitions->toArray();

		$first = $definitions->build();
		$second = $definitions->build();

		// Authoring graph is untouched by repeated builds.
		self::assertSame($snapshotBefore, $definitions->toArray());
		self::assertFalse($definitions->getCollection('included')?->hasField('global'));
		self::assertFalse($definitions->getCollection('override')?->hasField('local'));
		self::assertNull($definitions->getCollection('override')?->getMetadata(DefinitionMetadata::POLICY));
		self::assertNull($definitions->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS));
		self::assertSame($first->toArray(), $second->toArray());

		// Pending policy/use/without declarations survive Definitions::toArray() -> Definitions::fromArray().
		$restoredDefinitions = Definitions::fromArray($snapshotBefore);
		$fromRestored = $restoredDefinitions->build();
		self::assertSame($first->toArray(), $fromRestored->toArray());
	}

	public function testCollectionCallbacksReachLateCollectionsOnceAndRespectLocalDecisions(): void
	{
		$definitions = new Definitions();
		$seen = [];
		$definitions->on(CollectionHook::Define, static function (Collection $collection) use (&$seen): void {
			$seen[] = $collection->getName();
			$collection->use(CompilerDefineFieldBehavior::class, ['field' => 'default']);
		});
		$definitions->use(Timestamps::class);
		$creator = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				$definitions->collection('late')->field('id', 'int');
			}
		};
		$definitions->collection('posts')->use($creator::class)->use(CompilerDefineFieldBehavior::class, ['field' => 'local']);
		$definitions->collection('excluded')->without(Timestamps::class)->without(CompilerDefineFieldBehavior::class);
		$source = $definitions->toArray();
		$registry = Registry::fromArray($definitions->build()->toArray());
		self::assertSame(['posts', 'excluded', 'late'], $seen);
		self::assertTrue($registry->getCollection('late')->hasField('created_at'));
		self::assertTrue($registry->getCollection('late')->hasField('default'));
		self::assertTrue($registry->getCollection('posts')->hasField('local'));
		self::assertFalse($registry->getCollection('posts')->hasField('default'));
		self::assertFalse($registry->getCollection('excluded')->hasField('default'));
		self::assertFalse($registry->getCollection('excluded')->hasField('created_at'));
		self::assertFalse(BehaviorResolver::hasOnRegistry($registry, Timestamps::class));
		self::assertSame($source, $definitions->toArray());
		$seen = [];
		$definitions->build();
		self::assertSame(['posts', 'excluded', 'late'], $seen);
	}

	public function testDynamicCollectionsRegistryValidationOrderingAndMidBuildWithout(): void
	{
		$orderProbe = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($definitions, 'reg:order.define');
			}

			public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($definitions, 'reg:order.afterDefine:' . implode(',', array_keys($definitions->getCollections())));
			}
		};

		$removedBeforeBuild = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				throw new RuntimeException('Pre-build removed registry behavior must not run.');
			}
		};

		$removedMidBuild = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($definitions, 'reg:midRemoved.define');
			}

			public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($definitions, 'reg:midRemoved.afterDefine');
			}
		};

		$remover = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				$definitions->without($options['target']);
			}
		};

		$createSharedFiles = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($definitions, 'reg:files.define');
				$definitions->collection('files')
					->policy(AllowAllPolicy::class)
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end();
			}
		};

		$spawnDynamicCollection = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($collection->getDefinitions(), 'col:' . $collection->getName() . '.define');
				$definitions = $collection->getDefinitions();
				if (! $definitions->hasCollection('uuid_files')) {
					$definitions->collection('uuid_files')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'string')->maxLength(36)->end();
				}
			}

			public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($collection->getDefinitions(), 'col:' . $collection->getName() . '.validate');
			}
		};

		$definitions = new Definitions();
		$definitions
			->use($createSharedFiles::class)
			->use($orderProbe::class)
			->use($removedBeforeBuild::class)
			->without($removedBeforeBuild::class)
			->use($removedMidBuild::class)
			->use($remover::class, ['target' => $removedMidBuild::class]);

		$definitions->collection('article')
			->policy(AllowAllPolicy::class)
			->use($spawnDynamicCollection::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $definitions->build();

		self::assertFalse(BehaviorResolver::hasOnRegistry($registry, $removedBeforeBuild::class));
		self::assertFalse(BehaviorResolver::hasOnRegistry($registry, $removedMidBuild::class));
		self::assertTrue($registry->hasCollection('files'));
		self::assertTrue($registry->hasCollection('uuid_files'));
		self::assertSame(AllowAllPolicy::class, $registry->getCollection('uuid_files')?->getMetadata(DefinitionMetadata::POLICY));

		// Registry define -> Collection define -> Collection validate -> Registry afterDefine (sees files + uuid_files)
		self::assertSame([
			'reg:files.define',
			'reg:order.define',
			'reg:midRemoved.define',
			'col:article.define',
			'col:article.validate',
			'reg:order.afterDefine:article,files,uuid_files',
		], $registry->getMetadata('trace'));
	}

	public function testRelationGeneratedFieldsExistBeforeBehaviorValidationAndOfflineBuildSkipsDb(): void
	{
		$definitions = new Definitions();
		// Out-of-order belongsTo: posts references categories before categories is defined,
		// and SlugLike validates uniqueBy => 'category_id' which is generated by BelongsToRelation::generate().
		$definitions->collection('posts')
			->policy(AllowAllPolicy::class)
			->use(CompilerSlugLikeBehavior::class, ['from' => 'title', 'uniqueBy' => 'category_id'])
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->belongsTo('category', 'categories')
				->innerKey('category_id')
				->outerKey('id')
				->nullable(false)
				->end();

		$definitions->collection('categories')
			->primaryKey('id')
			->field('id', 'int')->end();

		$registry = $definitions->build();

		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);
		self::assertTrue($posts->hasField('category_id'));
		self::assertTrue($posts->hasField('slug'));
		self::assertSame([['name' => null, 'fields' => ['category_id', 'slug'], 'unique' => true]], $posts->getIndexes());

		// Missing grouping field fails in Behavior::validate() and leaves authoring Definitions intact.
		$broken = new Definitions();
		$broken->collection('posts')
			->use(CompilerSlugLikeBehavior::class, ['from' => 'title', 'uniqueBy' => 'missing_group'])
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end();

		try {
			$broken->build();
			self::fail('Expected unknown uniqueBy field to fail validation.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString("Unknown slug grouping field 'missing_group'", $exception->getMessage());
		}

		self::assertFalse($broken->getCollection('posts')?->hasField('slug'));
	}

	public function testRepeatedBuildsAndCacheRestorationNeverConstructRuntimeHandlers(): void
	{
		$definitions = new Definitions();
		$definitions->use(CompilerOfflineRegistryBehavior::class);
		$definitions->collection('items')->use(CompilerOfflineBehavior::class);

		$registry = $definitions->build();
		self::assertTrue($registry->getCollection('items')->hasField('code'));
		self::assertTrue($registry->getMetadata('ready'));
		self::assertSame($registry->toArray(), $definitions->build()->toArray());
		self::assertSame($registry->toArray(), Registry::fromArray($registry->toArray())->toArray());
	}

	public function testBehaviorOrderingPreservesGlobalPositionsAndOverrides(): void
	{
		$a = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($collection->getDefinitions(), 'A:' . ($options['tag'] ?? ''));
			}
		};
		$b = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($collection->getDefinitions(), 'B:' . ($options['tag'] ?? ''));
			}
		};
		$c = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				CompilerTrace::record($collection->getDefinitions(), 'C:' . ($options['tag'] ?? ''));
			}
		};

		$definitions = new Definitions();
		$definitions
			->use($a::class, ['tag' => 'globalA'], only: ['items'])
			->use($b::class, ['tag' => 'globalB'], only: ['items']);
		$definitions->collection('items')
			->use($a::class, ['tag' => 'localA'])
			->use($c::class, ['tag' => 'localC'])
			->primaryKey('id')
			->field('id', 'int')->end();

		$registry = $definitions->build();

		self::assertSame(['A:localA', 'B:globalB', 'C:localC'], $registry->getMetadata('trace'));
		self::assertSame(
			[$a::class, $b::class, $c::class],
			array_keys($registry->getCollection('items')?->getMetadata(DefinitionMetadata::BEHAVIORS) ?? []),
		);
	}

	public function testRejectsInvalidRegistrationsAndLateDeclarationsInValidation(): void
	{
		$definitions = new Definitions();

		$invalidCalls = [
			'Non-behavior class on Definitions::use' => fn () => $definitions->use(stdClass::class),
			'Empty behavior on Definitions::use' => fn () => $definitions->use(''),
			'Abstract Behavior on Definitions::use' => fn () => $definitions->use(Behavior::class),
			'Empty only filter entry' => fn () => $definitions->use(CompilerDefineFieldBehavior::class, only: ['']),
			'Invalid policy on Collection::policy' => fn () => $definitions->collection('item')->policy(stdClass::class),
			'Interface policy on Collection::policy' => fn () => $definitions->collection('item')->policy(CollectionPolicyInterface::class),
			'Abstract policy on Collection::policy' => fn () => $definitions->collection('item')->policy(AbstractPolicy::class),
			'Abstract Behavior on Collection::use' => fn () => $definitions->collection('item')->use(Behavior::class),
			'Non-behavior on Collection::use' => fn () => $definitions->collection('item')->use(stdClass::class),
		];

		foreach ($invalidCalls as $label => $call) {
			try {
				$call();
				self::fail(sprintf('Expected InvalidArgumentException for %s.', $label));
			} catch (InvalidArgumentException) {
			}
		}

		// Non-plain options rejected immediately during authoring.
		try {
			$definitions->collection('item')->use(CompilerDefineFieldBehavior::class, ['bad' => new stdClass()]);
			self::fail('Expected non-plain option object to throw InvalidDefinitionDataException.');
		} catch (InvalidDefinitionDataException) {
		}

		try {
			$definitions->use(CompilerDefineFieldBehavior::class, ['bad' => static fn (): null => null]);
			self::fail('Expected Closure option to throw InvalidDefinitionDataException.');
		} catch (InvalidDefinitionDataException) {
		}

		// Late policy/use inside validate() is rejected rather than silently dropped or leaked.
		$lateRegistry = new class () extends Behavior {
			public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
			{
				$definitions->collection('late')->policy(AllowAllPolicy::class);
			}
		};

		$lateDefs = new Definitions();
		$lateDefs->use($lateRegistry::class);
		$lateDefs->collection('late')->primaryKey('id')->field('id', 'int')->end();

		$this->expectException(LogicException::class);
		$lateDefs->build();
	}

	public function testLateGlobalDeclarationsAreRejectedEvenWithoutCollections(): void
	{
		$late = new class () extends Behavior {
			public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
			{
				$definitions->use(CompilerDefineFieldBehavior::class);
			}
		};

		$this->expectException(LogicException::class);
		(new Definitions())->use($late::class)->build();
	}

	public function testBehaviorCannotChangeOptionsAfterGeneratingItsFields(): void
	{
		$behavior = new class () extends Behavior {
			public static function define(Definitions $definitions, ?Collection $collection, array $options): void
			{
				$collection->field($options['field'], 'string');
				$collection->use(self::class, ['field' => 'different']);
			}
		};

		$definitions = new Definitions();
		$definitions->collection('posts')->use($behavior::class, ['field' => 'original']);

		$this->expectException(LogicException::class);
		$definitions->build();
	}

	private function createHookDefinitions(): Definitions
	{
		$definitions = new Definitions();
		$definitions->use(CompilerRecordingRegistryBehavior::class, ['tag' => 'cached']);
		$definitions->collection('disabled')->without(CompilerDefineFieldBehavior::class);
		$definitions->collection('override')
			->use(CompilerDefineFieldBehavior::class, ['field' => 'local'])
			->policy(AllowAllPolicy::class);
		$definitions->collection('hiddenOptIn')->use(CompilerDefineFieldBehavior::class, ['field' => 'local']);

		$names = ['included', 'excluded', 'hidden', 'pivot', 'disabled', 'override', 'hiddenOptIn'];
		$definitions->use(CompilerDefineFieldBehavior::class, ['field' => 'global'], only: $names, except: ['excluded']);

		foreach ([...$names, 'outside'] as $name) {
			$definitions->collection($name);
		}

		$definitions->collection('hidden')->hidden(true);
		$definitions->collection('hiddenOptIn')->hidden(true);
		$definitions->collection('pivot')->markGenerated();

		return $definitions;
	}
}

final class CompilerTrace
{
	public static function record(Definitions $definitions, string $event): void
	{
		$definitions->metadata('trace', [...$definitions->getMetadata('trace', []), $event]);
	}
}

final class CompilerRecordingRegistryBehavior extends Behavior
{
	public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
	{
		$definitions->metadata('probe.summary', [
			'afterDefineCollections' => array_keys($definitions->getCollections()),
		]);
	}
}

final class CompilerDefineFieldBehavior extends Behavior
{
	public static function define(Definitions $definitions, ?Collection $collection, array $options): void
	{
		$collection->field((string) $options['field'], 'string');
	}

	public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
	{
		$definitions = $collection->getDefinitions();
		$definitions->metadata('probe.validated', [...$definitions->getMetadata('probe.validated', []), $collection->getName()]);
	}
}

final class CompilerSlugLikeBehavior extends Behavior
{
	public function __construct(public readonly DataRuntimeProvider $runtime)
	{
	}

	public static function define(Definitions $definitions, ?Collection $collection, array $options): void
	{
		$field = is_string($options['field'] ?? null) ? $options['field'] : 'slug';
		$from = (array) ($options['from'] ?? 'title');
		if ($from === [] || in_array($field, $from, true)) {
			throw new InvalidArgumentException('Slug requires at least one source distinct from its destination.');
		}

		$collection->field($field, 'string')->maxLength(191);
		$group = is_string($options['uniqueBy'] ?? null) ? $options['uniqueBy'] : null;
		if ($group !== null && $field === $group) {
			throw new InvalidArgumentException("Unknown slug grouping field '{$group}'.");
		}
		$collection->unique($group === null ? [$field] : [$group, $field]);
	}

	public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
	{
		$from = (array) ($options['from'] ?? 'title');
		foreach ($from as $source) {
			if (! is_string($source) || ! $collection->hasField($source)) {
				throw new InvalidArgumentException("Unknown slug source '{$source}'.");
			}
		}

		$group = $options['uniqueBy'] ?? null;
		if ($group !== null && (! is_string($group) || ! $collection->hasField($group))) {
			throw new InvalidArgumentException("Unknown slug grouping field '{$group}'.");
		}
	}
}

final class CompilerOfflineBehavior extends Behavior
{
	public function __construct()
	{
		throw new RuntimeException('A build cannot instantiate a collection behavior.');
	}

	public static function define(Definitions $definitions, ?Collection $collection, array $options): void
	{
		$collection->field('code', 'string');
	}
}

final class CompilerOfflineRegistryBehavior extends Behavior
{
	public function __construct()
	{
		throw new RuntimeException('A build cannot instantiate a registry behavior.');
	}

	public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
	{
		$definitions->metadata('ready', $definitions->getCollection('items')->hasField('code'));
	}
}
