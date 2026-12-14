<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

interface FlushPlanTransformerInterface
{
	public function transform(FlushDraft $draft): void;
}
