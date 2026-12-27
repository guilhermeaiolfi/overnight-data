<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\Writer\MappedProperty;
use ReflectionProperty;
use stdClass;

final readonly class MappingNode
{
	public const MAX_DEPTH = 128;

	private int $depth;

	/** @var array<string, ReflectionProperty> Input names shared by every child of this branch. */
	private array $targetProperties;

	private function __construct(
		private string|int|null $name,
		private mixed $value,
		private mixed $target,
		private MappingOptions $options,
		private ?self $parent,
	) {
		$this->depth = $parent === null ? 0 : $parent->depth + 1;
		$this->targetProperties = $target === null ? [] : $this->resolveTargetProperties();
	}

	public static function root(
		mixed $source,
		mixed $target,
		MappingOptions $options,
	): self {
		return new self(null, $source, $target, $options, null);
	}

	public function getName(): string|int|null
	{
		return $this->name;
	}

	public function getValue(): mixed
	{
		return $this->value;
	}

	public function getTarget(): mixed
	{
		return $this->target;
	}

	public function getOptions(): MappingOptions
	{
		return $this->options;
	}

	/**
	 * @return list<mixed>
	 */
	public function getArguments(): array
	{
		return $this->options->getArguments();
	}

	public function isCollection(): bool
	{
		return $this->options->isCollection();
	}

	public function getParent(): ?self
	{
		return $this->parent;
	}

	public function getPath(): string
	{
		if ($this->parent === null || $this->name === null) {
			return '';
		}

		$parentPath = $this->parent->getPath();
		$segment = (string) $this->name;

		return $parentPath === '' ? $segment : $parentPath . '.' . $segment;
	}

	public function getParentSource(): mixed
	{
		return $this->parent?->getValue();
	}

	public function getParentTarget(): mixed
	{
		return $this->parent?->getTarget();
	}

	/** @internal */
	public function getSourceProperty(): ?ReflectionProperty
	{
		$source = $this->getParentSource();

		return is_object($source) ? $this->options->getGateway()->getMapperManager()->properties($source)->declared[$this->name] ?? null : null;
	}

	/** @internal */
	public function getMappedSourceName(): string
	{
		$source = $this->getParentSource();
		$name = (string) $this->name;

		return is_object($source) ? $this->options->getGateway()->getMapperManager()->properties($source)->mapTo[$name] ?? $name : $name;
	}

	/** @internal */
	public function getTargetProperty(string|int|null $name = null): ?ReflectionProperty
	{
		return $this->parent->targetProperties[$name ?? $this->getMappedSourceName()] ?? null;
	}

	/** @return array<string, ReflectionProperty> */
	private function resolveTargetProperties(): array
	{
		$target = $this->target;
		if ((is_object($target) ? $target::class : $target) === stdClass::class) {
			return [];
		}
		if (! is_object($target) && (! is_string($target) || ! class_exists($target))) {
			return [];
		}

		// Refresh a resolved output property without redirecting it through a competing MapFrom.
		foreach ($this->getArguments() as $binding) {
			if ($binding instanceof MappedProperty && $binding->target === $target) {
				$property = $binding->property;

				return $property === null ? [] : [$binding->name => $property, $property->getName() => $property];
			}
		}

		return $this->options->getGateway()->getMapperManager()->properties($target)->inputs;
	}

	public function createChildNode(
		string|int $name,
		mixed $value,
	): self {
		return new self(
			$name,
			$value,
			null,
			$this->options,
			$this,
		);
	}

	/**
	 * @param list<mixed> $arguments
	 */
	public function forMapping(
		mixed $target,
		array $arguments,
		bool $collection = false,
		bool $preserveComponentOverrides = false,
	): self {
		$options = $this->options
			->withArguments($arguments)
			->withCollection($collection);

		if (! $preserveComponentOverrides) {
			$options = $options
				->withMapperClass(null)
				->withWriterClass(null);
		}

		return new self(
			$this->name,
			$this->value,
			$target,
			$options,
			$this->parent,
		);
	}

	public function assertCanMap(): void
	{
		$this->assertNoObjectCycle();

		if ($this->depth > self::MAX_DEPTH) {
			throw new MappingException(sprintf(
				"Maximum mapping depth of %d exceeded at path '%s'. The source may contain a recursive array reference.",
				self::MAX_DEPTH,
				$this->getPath(),
			));
		}
	}

	public function assertNoObjectCycle(): void
	{
		if (! is_object($this->value)) {
			return;
		}

		$id = spl_object_id($this->value);
		$ancestor = $this->parent;

		while ($ancestor !== null) {
			$ancestorValue = $ancestor->getValue();
			if (is_object($ancestorValue) && spl_object_id($ancestorValue) === $id) {
				$path = $this->getPath();
				$path = $path === '' ? '(root)' : $path;

				throw new MappingException(sprintf("Detected object cycle at path '%s'.", $path));
			}

			$ancestor = $ancestor->getParent();
		}
	}
}
