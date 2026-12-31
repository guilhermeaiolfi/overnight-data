<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Collection\Collection;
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
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class BehaviorCompilerTest extends TestCase
{
	public function testGlobalFiltersHiddenRulesPivotRulesAndLocalOverridesAreOrderIndependent(): void
	{
		$counter = new CompilerCounter();
		$services = $this->createHookServices($counter);
		$definitions = $this->createHookDefinitions();

		$registry = $definitions->build($services);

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
		self::assertSame(3, $counter->defineCalls);
		self::assertSame(3, $counter->validateCalls);
		self::assertSame(1, $counter->registryDefineCalls);
		self::assertSame(1, $counter->registryAfterDefineCalls);
	}

	public function testCacheRoundTripRestoresPlainSpecsWithoutReplayingHooksOrLeakingBookkeeping(): void
	{
		$coldCounter = new CompilerCounter();
		$coldServices = $this->createHookServices($coldCounter);
		$definitions = $this->createHookDefinitions();

		$cold = $definitions->build($coldServices);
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

		// Warm restore into a brand new service container replays ZERO hooks.
		$warmCounter = new CompilerCounter();
		$warmDefineField = new CompilerDefineFieldBehavior();
		$warmRegistryBehavior = new CompilerRecordingRegistryBehavior();
		$warmServices = (new SimpleServiceResolver())
			->instance(CompilerCounter::class, $warmCounter)
			->instance(CompilerDefineFieldBehavior::class, $warmDefineField)
			->instance(CompilerRecordingRegistryBehavior::class, $warmRegistryBehavior);

		$warm = Registry::fromArray($reloadedPayload);
		self::assertSame($exported, $warm->toArray());

		$override = $warm->getCollection('override');
		self::assertNotNull($override);

		$behaviors = new BehaviorResolver($warmServices);
		self::assertSame(
			[[$warmDefineField, ['field' => 'local']]],
			$behaviors->forCollection($override),
		);
		self::assertSame(
			[[$warmRegistryBehavior, ['tag' => 'cached']]],
			$behaviors->forRegistry($warm),
		);
		self::assertTrue((new PolicyGate(new PolicyResolver($warmServices)))->can(new OperationContext($override, Action::Get)));
		self::assertSame(0, $warmCounter->defineCalls);
		self::assertSame(0, $warmCounter->validateCalls);
		self::assertSame(0, $warmCounter->registryDefineCalls);
		self::assertSame(0, $warmCounter->registryAfterDefineCalls);
	}

	public function testSourceRoundTripPreservesPendingDeclarationsAndRepeatedBuildsDoNotMutateAuthoringGraph(): void
	{
		$definitions = $this->createHookDefinitions();
		$snapshotBefore = $definitions->toArray();

		$first = $definitions->build($this->createHookServices(new CompilerCounter()));
		$second = $definitions->build($this->createHookServices(new CompilerCounter()));

		// Authoring graph is untouched by repeated builds.
		self::assertSame($snapshotBefore, $definitions->toArray());
		self::assertFalse($definitions->getCollection('included')?->hasField('global'));
		self::assertFalse($definitions->getCollection('override')?->hasField('local'));
		self::assertNull($definitions->getCollection('override')?->getMetadata(DefinitionMetadata::POLICY));
		self::assertNull($definitions->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS));
		self::assertSame($first->toArray(), $second->toArray());

		// Pending policy/use/without declarations survive Definitions::toArray() -> Definitions::fromArray().
		$restoredDefinitions = Definitions::fromArray($snapshotBefore);
		$fromRestored = $restoredDefinitions->build($this->createHookServices(new CompilerCounter()));
		self::assertSame($first->toArray(), $fromRestored->toArray());
	}

	public function testDynamicCollectionsRegistryAfterDefineOrderingAndMidBuildWithout(): void
	{
		$log = [];

		$orderProbe = new class ($log) extends RegistryBehavior {
			/** @param list<string> $log */
			public function __construct(private array &$log)
			{
			}

			public static function define(Definitions $definitions, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->log[] = 'reg:order.define';
			}

			public static function afterDefine(Definitions $definitions, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->log[] = 'reg:order.afterDefine:' . implode(',', array_keys($definitions->getCollections()));
			}
		};

		$removedBeforeBuild = new class () extends RegistryBehavior {
			public static function define(Definitions $definitions, array $options, ServiceResolverInterface $services): void
			{
				throw new RuntimeException('Pre-build removed registry behavior must not run.');
			}
		};

		$removedMidBuild = new class ($log) extends RegistryBehavior {
			/** @param list<string> $log */
			public function __construct(private array &$log)
			{
			}

			public static function define(Definitions $definitions, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->log[] = 'reg:midRemoved.define';
			}

			public static function afterDefine(Definitions $definitions, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->log[] = 'reg:midRemoved.afterDefine';
			}
		};

		$remover = new class ($removedMidBuild::class) extends RegistryBehavior {
			/** @param class-string<RegistryBehavior> $target */
			public function __construct(private readonly string $target)
			{
			}

			public static function define(Definitions $definitions, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$definitions->without($handler->target);
			}
		};

		$createSharedFiles = new class ($log) extends RegistryBehavior {
			/** @param list<string> $log */
			public function __construct(private array &$log)
			{
			}

			public static function define(Definitions $definitions, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->log[] = 'reg:files.define';
				$definitions->collection('files')
					->policy(AllowAllPolicy::class)
					->primaryKey('id')
					->field('id', 'int')->autoIncrement(true)->end();
			}
		};

		$spawnDynamicCollection = new class ($log) extends Behavior {
			/** @param list<string> $log */
			public function __construct(private array &$log)
			{
			}

			public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->log[] = 'col:' . $collection->getName() . '.define';
				$definitions = $collection->getDefinitions();
				if (! $definitions->hasCollection('uuid_files')) {
					$definitions->collection('uuid_files')
						->policy(AllowAllPolicy::class)
						->primaryKey('id')
						->field('id', 'string')->maxLength(36)->end();
				}
			}

			public static function validate(Collection $collection, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->log[] = 'col:' . $collection->getName() . '.validate';
			}
		};

		$services = (new SimpleServiceResolver())
			->instance($createSharedFiles::class, $createSharedFiles)
			->instance($orderProbe::class, $orderProbe)
			->instance($removedBeforeBuild::class, $removedBeforeBuild)
			->instance($removedMidBuild::class, $removedMidBuild)
			->instance($remover::class, $remover)
			->instance($spawnDynamicCollection::class, $spawnDynamicCollection);

		$definitions = new Definitions();
		$definitions
			->use($createSharedFiles::class)
			->use($orderProbe::class)
			->use($removedBeforeBuild::class)
			->without($removedBeforeBuild::class)
			->use($removedMidBuild::class)
			->use($remover::class);

		$definitions->collection('article')
			->policy(AllowAllPolicy::class)
			->use($spawnDynamicCollection::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $definitions->build($services);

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
		], $log);
	}

	public function testRelationGeneratedFieldsExistBeforeBehaviorValidationAndOfflineBuildSkipsDb(): void
	{
		$dbOpened = false;
		$runtimeProvider = new DataRuntimeProvider(static function () use (&$dbOpened): DataRuntime {
			$dbOpened = true;

			throw new RuntimeException('Database must not be resolved during offline definition build.');
		});

		$services = (new SimpleServiceResolver())
			->instance(DataRuntimeProvider::class, $runtimeProvider)
			->factory(
				CompilerSlugLikeBehavior::class,
				static fn (ServiceResolverInterface $s): CompilerSlugLikeBehavior => new CompilerSlugLikeBehavior(
					$s->resolve(DataRuntimeProvider::class),
				),
			);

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

		$registry = $definitions->build($services);

		self::assertFalse($dbOpened, 'Offline build must never invoke DataRuntimeProvider::get().');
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
			$broken->build($services);
			self::fail('Expected unknown uniqueBy field to fail validation.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString("Unknown slug grouping field 'missing_group'", $exception->getMessage());
		}

		self::assertFalse($broken->getCollection('posts')?->hasField('slug'));
	}

	public function testTransientFactoryMaintainsPerBuildIdentityAndIsolatesRepeatedBuilds(): void
	{
		$createdBehaviors = [];
		$createdRegistries = [];
		$observed = [];

		$services = (new SimpleServiceResolver())
			->factory(
				CompilerFactoryIdentityBehavior::class,
				static function () use (&$createdBehaviors, &$observed): CompilerFactoryIdentityBehavior {
					$instance = new CompilerFactoryIdentityBehavior($observed);
					$createdBehaviors[] = $instance;

					return $instance;
				},
			)
			->factory(
				CompilerFactoryIdentityRegistryBehavior::class,
				static function () use (&$createdRegistries, &$observed): CompilerFactoryIdentityRegistryBehavior {
					$instance = new CompilerFactoryIdentityRegistryBehavior($observed);
					$createdRegistries[] = $instance;

					return $instance;
				},
			);

		$definitions = new Definitions();
		$definitions->use(CompilerFactoryIdentityRegistryBehavior::class);
		$definitions->collection('items')
			->use(CompilerFactoryIdentityBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->end();

		$definitions->build($services);
		$build1 = $observed;
		$observed = [];

		$definitions->build($services);
		$build2 = $observed;

		// One factory call per build; define+validate and define+afterDefine share one instance per build.
		self::assertCount(2, $createdBehaviors);
		self::assertCount(2, $createdRegistries);
		self::assertNotSame($createdBehaviors[0], $createdBehaviors[1]);
		self::assertNotSame($createdRegistries[0], $createdRegistries[1]);

		self::assertSame($createdBehaviors[0], $build1['col.define']);
		self::assertSame($createdBehaviors[0], $build1['col.validate']);
		self::assertSame($createdRegistries[0], $build1['reg.define']);
		self::assertSame($createdRegistries[0], $build1['reg.afterDefine']);

		self::assertSame($createdBehaviors[1], $build2['col.define']);
		self::assertSame($createdBehaviors[1], $build2['col.validate']);
		self::assertSame($createdRegistries[1], $build2['reg.define']);
		self::assertSame($createdRegistries[1], $build2['reg.afterDefine']);
	}

	public function testBehaviorOrderingPreservesGlobalPositionsAndOverrides(): void
	{
		$order = [];
		$a = new class ($order) extends Behavior {
			/** @param list<string> $order */
			public function __construct(private array &$order)
			{
			}

			public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->order[] = 'A:' . ($options['tag'] ?? '');
			}
		};
		$b = new class ($order) extends Behavior {
			/** @param list<string> $order */
			public function __construct(private array &$order)
			{
			}

			public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->order[] = 'B:' . ($options['tag'] ?? '');
			}
		};
		$c = new class ($order) extends Behavior {
			/** @param list<string> $order */
			public function __construct(private array &$order)
			{
			}

			public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
			{
				$handler = $services->resolve(self::class);
				$handler->order[] = 'C:' . ($options['tag'] ?? '');
			}
		};

		$services = (new SimpleServiceResolver())
			->instance($a::class, $a)
			->instance($b::class, $b)
			->instance($c::class, $c);

		$definitions = new Definitions();
		$definitions
			->use($a::class, ['tag' => 'globalA'])
			->use($b::class, ['tag' => 'globalB']);
		$definitions->collection('items')
			->use($a::class, ['tag' => 'localA'])
			->use($c::class, ['tag' => 'localC'])
			->primaryKey('id')
			->field('id', 'int')->end();

		$registry = $definitions->build($services);

		self::assertSame(['A:localA', 'B:globalB', 'C:localC'], $order);
		self::assertSame(
			[$a::class, $b::class, $c::class],
			array_keys($registry->getCollection('items')?->getMetadata(DefinitionMetadata::BEHAVIORS) ?? []),
		);
	}

	public function testRejectsInvalidRegistrationsAndLateDeclarationsInAfterDefine(): void
	{
		$definitions = new Definitions();

		$invalidCalls = [
			'RegistryBehavior with only' => fn () => $definitions->use(CompilerRecordingRegistryBehavior::class, only: ['posts']),
			'RegistryBehavior with except' => fn () => $definitions->use(CompilerRecordingRegistryBehavior::class, except: ['posts']),
			'Non-behavior class on Definitions::use' => fn () => $definitions->use(stdClass::class),
			'Empty behavior on Definitions::use' => fn () => $definitions->use(''),
			'Abstract Behavior on Definitions::use' => fn () => $definitions->use(Behavior::class),
			'Abstract RegistryBehavior on Definitions::use' => fn () => $definitions->use(RegistryBehavior::class),
			'Empty only filter entry' => fn () => $definitions->use(CompilerDefineFieldBehavior::class, only: ['']),
			'Behavior passed to Definitions::without' => fn () => $definitions->without(CompilerDefineFieldBehavior::class),
			'Abstract RegistryBehavior passed to Definitions::without' => fn () => $definitions->without(RegistryBehavior::class),
			'Invalid policy on Collection::policy' => fn () => $definitions->collection('item')->policy(stdClass::class),
			'Interface policy on Collection::policy' => fn () => $definitions->collection('item')->policy(CollectionPolicyInterface::class),
			'Abstract policy on Collection::policy' => fn () => $definitions->collection('item')->policy(AbstractPolicy::class),
			'RegistryBehavior on Collection::use' => fn () => $definitions->collection('item')->use(CompilerRecordingRegistryBehavior::class),
			'Abstract Behavior on Collection::use' => fn () => $definitions->collection('item')->use(Behavior::class),
			'Non-behavior on Collection::use' => fn () => $definitions->collection('item')->use(stdClass::class),
			'RegistryBehavior on Collection::without' => fn () => $definitions->collection('item')->without(CompilerRecordingRegistryBehavior::class),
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

		// Late policy/use inside afterDefine() is rejected rather than silently dropped or leaked.
		$lateRegistry = new class () extends RegistryBehavior {
			public static function afterDefine(Definitions $definitions, array $options, ServiceResolverInterface $services): void
			{
				$definitions->collection('late')->policy(AllowAllPolicy::class);
			}
		};

		$lateDefs = new Definitions();
		$lateDefs->use($lateRegistry::class);
		$lateDefs->collection('late')->primaryKey('id')->field('id', 'int')->end();

		$this->expectException(LogicException::class);
		$lateDefs->build((new SimpleServiceResolver())->instance($lateRegistry::class, $lateRegistry));
	}

	public function testLateGlobalDeclarationsAreRejectedEvenWithoutCollections(): void
	{
		$late = new class () extends RegistryBehavior {
			public static function afterDefine(Definitions $definitions, array $options, ServiceResolverInterface $services): void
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
			public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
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

	private function createHookServices(CompilerCounter $counter): SimpleServiceResolver
	{
		return (new SimpleServiceResolver())->instance(CompilerCounter::class, $counter);
	}
}

final class CompilerCounter
{
	public int $defineCalls = 0;

	public int $validateCalls = 0;

	public int $registryDefineCalls = 0;

	public int $registryAfterDefineCalls = 0;
}

final class CompilerRecordingRegistryBehavior extends RegistryBehavior
{
	public static function define(Definitions $definitions, array $options, ServiceResolverInterface $services): void
	{
		$services->resolve(CompilerCounter::class)->registryDefineCalls++;
	}

	public static function afterDefine(Definitions $definitions, array $options, ServiceResolverInterface $services): void
	{
		$services->resolve(CompilerCounter::class)->registryAfterDefineCalls++;
		$definitions->metadata('probe.summary', [
			'afterDefineCollections' => array_keys($definitions->getCollections()),
		]);
	}
}

final class CompilerDefineFieldBehavior extends Behavior
{
	public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
		$services->resolve(CompilerCounter::class)->defineCalls++;
		$collection->field((string) $options['field'], 'string');
	}

	public static function validate(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
		$services->resolve(CompilerCounter::class)->validateCalls++;
	}
}

final class CompilerSlugLikeBehavior extends Behavior
{
	public function __construct(public readonly DataRuntimeProvider $runtime)
	{
	}

	public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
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

	public static function validate(Collection $collection, array $options, ServiceResolverInterface $services): void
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

final class CompilerFactoryIdentityBehavior extends Behavior
{
	/** @param array<string, object> $observed */
	public function __construct(private array &$observed)
	{
	}

	public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
		$handler = $services->resolve(self::class);
		$handler->observed['col.define'] = $handler;
	}

	public static function validate(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
		$handler = $services->resolve(self::class);
		$handler->observed['col.validate'] = $handler;
	}
}

final class CompilerFactoryIdentityRegistryBehavior extends RegistryBehavior
{
	/** @param array<string, object> $observed */
	public function __construct(private array &$observed)
	{
	}

	public static function define(Definitions $definitions, array $options, ServiceResolverInterface $services): void
	{
		$handler = $services->resolve(self::class);
		$handler->observed['reg.define'] = $handler;
	}

	public static function afterDefine(Definitions $definitions, array $options, ServiceResolverInterface $services): void
	{
		$handler = $services->resolve(self::class);
		$handler->observed['reg.afterDefine'] = $handler;
	}
}
