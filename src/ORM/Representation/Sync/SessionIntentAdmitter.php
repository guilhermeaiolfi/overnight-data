<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationSchema;
use Throwable;

/**
 * Admits staged create/update representation intents into {@see SessionContext}.
 *
 * @internal
 */
final readonly class SessionIntentAdmitter
{
	public function __construct(private RepresentationAdoptionEngine $adoptionEngine)
	{
	}

	public function applyPendingIntents(SessionContext $context): void
	{
		$snapshot = $context->createSnapshot();

		try {
			$pending = [];
			foreach ($context->getIntents()->getAll() as $representation => $intent) {
				$pending[] = $representation;
			}

			while ($pending !== []) {
				$before = count($pending);
				foreach ($pending as $index => $representation) {
					$intent = $context->getIntents()->get($representation);
					if ($intent === null) {
						unset($pending[$index]);

						continue;
					}
					if ($intent->getSchema() === null && ! $context->getRepresentations()->has($representation)) {
						continue;
					}

					$this->applyIntent($context, $representation, null);
					unset($pending[$index]);
				}

				if (count($pending) === $before) {
					throw new SyncException('Cannot apply pending write intents without a root RepresentationSchema. Supply a schema on update/create or stage an owning graph.');
				}
			}
		} catch (Throwable $exception) {
			$context->restoreSnapshot($snapshot);

			throw $exception;
		}
	}

	public function applyIntent(
		SessionContext $context,
		object $representation,
		?RepresentationSchema $schema = null,
	): void {
		$intent = $context->getIntents()->get($representation);
		$resolvedSchema = $schema
			?? $intent?->getSchema()
			?? ($context->getRepresentations()->has($representation)
				? $context->getRepresentations()->get($representation)?->getSchema()
				: null);

		if (! $resolvedSchema instanceof RepresentationSchema) {
			throw new SyncException('Cannot synchronize an untracked representation object without a root RepresentationSchema.');
		}

		$policy = $intent?->isCreate() === true
			? AdoptionPolicy::Create
			: ($intent?->isUpdate() === true ? AdoptionPolicy::Patch : AdoptionPolicy::Create);
		$identities = $intent !== null
			? StaticSourceIdentities::fromIntent($resolvedSchema, $intent)
			: null;

		$this->adoptionEngine->attach(
			$representation,
			new RepresentationAdoptionContext(
				schema: $resolvedSchema,
				policy: $policy,
				identities: $identities,
				intent: $intent,
			),
			$context,
		);

		if ($intent !== null) {
			$context->getIntents()->remove($representation);
		}
	}
}
