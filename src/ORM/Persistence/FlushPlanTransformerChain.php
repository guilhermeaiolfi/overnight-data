<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

final readonly class FlushPlanTransformerChain implements FlushPlanTransformerInterface
{
	/** @var list<FlushPlanTransformerInterface> */
	private array $transformers;

	public function __construct(FlushPlanTransformerInterface ...$transformers)
	{
		$this->transformers = array_values($transformers);
	}

	public function transform(FlushDraft $draft): void
	{
		foreach ($this->transformers as $transformer) {
			$transformer->transform($draft);
		}
	}
}
