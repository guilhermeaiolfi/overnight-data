<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use Closure;
use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\Mapper\MapperInterface;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\Resolver\NodeResolverInterface;
use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Mapper\Support\BranchTargetInferrer;
use ON\Data\Mapper\Writer\WriterInterface;

final class MappingRuntime
{
	/**
	 * @var array<class-string, object>
	 */
	private array $sharedInstances = [];

	/**
	 * @var array<string, list<NodeResolverInterface>>
	 */
	private array $resolverChains = [];

	public function __construct(
		private readonly MapperManager $mapperManager,
		private readonly ?Closure $onMapped = null,
	) {
	}

	public function getMapperManager(): MapperManager
	{
		return $this->mapperManager;
	}

	/**
	 * @template T of object
	 *
	 * @param class-string<T> $class
	 *
	 * @return T
	 */
	public function getSharedInstance(string $class): object
	{
		if (isset($this->sharedInstances[$class])) {
			/** @var T */
			return $this->sharedInstances[$class];
		}

		/** @var T $instance */
		$instance = match ($class) {
			BranchTargetInferrer::class => new BranchTargetInferrer(
				listItemTypes: $this->mapperManager->getGateway()->createListItemTypeExtractor(),
			),
			default => new $class(),
		};
		$this->sharedInstances[$class] = $instance;

		return $instance;
	}

	public function mapNode(MappingNode $node, ?MapperInterface $mapper = null): mixed
	{
		return $node->isCollection()
			? $this->mapCollection($node)
			: $this->mapSingle($node, mapper: $mapper);
	}

	public function convert(
		mixed $value,
		LeafNodeResolutionInterface $leaf,
		MappingNode $node,
	): mixed {
		if ($leaf->getType() === null) {
			return $value;
		}

		$options = $node->getOptions();
		$from = $options->getSourceRepresentation();
		$to = $options->getOutputRepresentation();

		if ($from === null && $to === null) {
			return $value;
		}

		try {
			return $this->mapperManager->getGateway()->to(
				$from ?? PhpRepresentation::class,
				$value,
				$to ?? PhpRepresentation::class,
				$leaf,
			);
		} catch (MappingException $exception) {
			if ($node->getPath() === '') {
				throw $exception;
			}

			throw new MappingException(
				sprintf("Failed converting value at path '%s'.", $node->getPath()),
				0,
				$exception,
			);
		}
	}

	private function mapCollection(
		MappingNode $node,
	): array {
		$node->assertCanMap();

		$source = $node->getValue();

		if (! is_iterable($source)) {
			throw new MappingException('Collection mapping requires an iterable source.');
		}

		/** @var list<NodeResolverInterface>|null $resolvers */
		$resolvers = null;
		$writer = null;
		$conversionEnabled = null;
		$resolutionCache = null;
		$traverse = $results = [];
		if ($node->traverse && is_array($source)) {
			[$source, $traverse] = ArrayPathExpander::partition($source);
			$current = $this->getSharedInstance(BranchTargetInferrer::class)->existingTarget($node);
			$results = is_array($current) ? $current : [];
		}

		foreach ($source as $key => $item) {
			$index = $node->traverse ? $key : count($results);
			$partial = isset($traverse[$key]);
			if ($node->traverse && ! $partial && ($item === null || $node->getOptions()->isShallow())) {
				$results[$index] = $item;

				continue;
			}
			$existing = $partial ? ($results[$key] ?? null) : null;
			$itemNode = $node
				->createChildNode(
					name: (string) $key,
					value: $item,
					traverse: $partial,
				)
				->forMapping(
					target: BranchTargetInferrer::isStructuralValue($existing) ? $existing : $node->getTarget(),
					arguments: $node->getArguments(),
					collection: false,
					preserveComponentOverrides: true,
				);

			$options = $itemNode->getOptions();

			if ($node->traverse) {
				$writer = null;
			}
			$writer ??= $this->mapperManager->resolveWriter(
				target: $itemNode->getTarget(),
				options: $options,
			);

			$resolvers ??= $this->getResolverChain($options);

			$conversionEnabled ??= $this->isConversionEnabled($options);
			$resolutionCache ??= new NodeResolutionCache();

			$results[$index] = $this->mapSingle(
				node: $itemNode,
				writer: $writer,
				resolvers: $resolvers,
				conversionEnabled: $conversionEnabled,
				resolutionCache: $resolutionCache,
			);
		}

		return $results;
	}

	/**
	 * @param list<NodeResolverInterface>|null $resolvers
	 */
	private function mapSingle(
		MappingNode $node,
		?WriterInterface $writer = null,
		?array $resolvers = null,
		?bool $conversionEnabled = null,
		?NodeResolutionCache $resolutionCache = null,
		?MapperInterface $mapper = null,
	): mixed {
		$node->assertCanMap();
		$options = $node->getOptions();
		$mapper ??= $this->mapperManager->resolveMapper(
			source: $node->getValue(),
			options: $options,
		);

		$context = new MappingBranch(
			runtime: $this,
			node: $node,
			writer: $writer ?? $this->mapperManager->resolveWriter(
				target: $node->getTarget(),
				options: $options,
			),
			resolvers: $resolvers ?? $this->getResolverChain($options),
			conversionEnabled: $conversionEnabled ?? $this->isConversionEnabled($options),
			resolutionCache: $resolutionCache,
		);

		$result = $mapper->map($context);
		if ($this->onMapped !== null && is_object($result)) {
			($this->onMapped)($node, $result);
		}

		return $result;
	}

	/**
	 * @return list<NodeResolverInterface>
	 */
	private function getResolverChain(
		MappingOptions $options,
	): array {
		$key = implode("\0", $options->getResolverClasses());

		return $this->resolverChains[$key]
			??= $this->mapperManager->createResolverChain($options);
	}

	private function isConversionEnabled(
		MappingOptions $options,
	): bool {
		return $options->getSourceRepresentation() !== null
			|| $options->getOutputRepresentation() !== null;
	}
}
