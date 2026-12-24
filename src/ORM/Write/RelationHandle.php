<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use function array_values;
use ON\Data\Key;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Record\Record;

/**
 * Handle fluente de relação devolvido por $session->relation($owner, 'posts').
 * Não expõe Record nem ChangeSet; aceita EntityRef, WriteIntent (inclusive pré-PK), DTO rastreado,
 * ou chaves diretas (int|string|array|Key).
 */
final readonly class RelationHandle
{
	public function __construct(
		private Session $session,
		private object $owner,
		private string $relation,
	) {
	}

	/** @param object|int|string|array<string, mixed> ...$targets */
	public function attach(object|int|string|array ...$targets): self
	{
		$this->session->attachAll($this->owner, $this->relation, array_values($targets));

		return $this;
	}

	/** @param object|int|string|array<string, mixed> ...$targets */
	public function detach(object|int|string|array ...$targets): self
	{
		$this->session->detachAll($this->owner, $this->relation, array_values($targets));

		return $this;
	}

	/** @param list<object|int|string|array<string, mixed>> $targets */
	public function replace(array $targets): self
	{
		$this->session->replace($this->owner, $this->relation, $targets);

		return $this;
	}

	/**
	 * Atalho semântico para relações singulares (BelongsTo): define o alvo da relação.
	 * Rejeita relações to-many (use attach/replace).
	 *
	 * @param object|int|string|array<string, mixed> $target
	 */
	public function set(object|int|string|array $target): self
	{
		$this->session->setSingularRelation($this->owner, $this->relation, $target);

		return $this;
	}

	/** Limpa a relação: em to-many/HasMany equivale a replace([]) (zera FKs, sem deletar filhos); em singular desvincula o alvo atual. */
	public function clear(): self
	{
		$this->session->clearRelation($this->owner, $this->relation);

		return $this;
	}
}
