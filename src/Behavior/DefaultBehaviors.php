<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

final class DefaultBehaviors implements BehaviorBundleInterface
{
	public function compose(BehaviorSet $behaviors): BehaviorSet
	{
		return $behaviors
			->with(FieldGenerators::class)
			->with(InverseRelations::class);
	}
}
