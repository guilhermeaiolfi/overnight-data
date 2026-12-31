<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use InvalidArgumentException;
use Normalizer;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\Origin;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Expression\RecordLiteral;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Record\ValueRef as PlanningValueRef;
use RuntimeException;

/**
 * Generates server-owned, Unicode-normalized, collision-safe URL slugs with optional
 * partition grouping (`uniqueBy`).
 *
 * Requires `Normalizer` (`ext-intl` or `symfony/polyfill-intl-normalizer`) and
 * `mb_strtolower()` / `mb_substr()` (`ext-mbstring` or `symfony/polyfill-mbstring`)
 * when enabled on a collection.
 */
final class Slug extends Behavior implements WriteBehaviorInterface
{
	private const int LENGTH = 191;

	public function define(Collection $collection, array $options): void
	{
		self::assertCapabilities();
		[$field, , $group] = self::parseOptions($options);

		$collection->field($field, 'string')->maxLength(self::LENGTH);
		$collection->unique($group === null ? [$field] : [$group, $field]);
	}

	public function validate(Collection $collection, array $options): void
	{
		[, $from, $group] = self::parseOptions($options);

		foreach ($from as $source) {
			if (! $collection->hasField($source)) {
				throw new InvalidArgumentException("Unknown slug source '$source'.");
			}
		}

		if ($group !== null && ! $collection->hasField($group)) {
			throw new InvalidArgumentException("Unknown slug grouping field '$group'.");
		}
	}

	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		[$field, $from, $group] = self::parseOptions($options);
		$sources = array_unique($group === null ? $from : [...$from, $group]);
		$columns = array_fill_keys($sources, true);
		$reserved = [];
		$generate = function (Command $command, Enrichment $scope) use (
			$runtime,
			$collection,
			$user,
			$field,
			$from,
			$group,
			$columns,
			&$reserved,
			&$generate,
		): ?Closure {
			if (array_key_exists($field, $command->getAuthorizedValues())
				|| $command->values->has($field)) {
				throw AccessDeniedException::forUser($user);
			}
			if ($command->kind === ChangeOperation::Delete) {
				return null;
			}

			$values = [];
			foreach (array_keys($columns) as $source) {
				if ($command->values->has($source)) {
					$value = $command->values->get($source);
					$values[$source] = $value instanceof PlanningValueRef ? $value : $runtime->getGateway()->to(
						StorageRepresentation::class,
						$value,
						PhpRepresentation::class,
						LeafNodeResolution::fromField(
							$collection->getFields()->get($source),
						)
					);
				}
			}
			$insert = $command->kind === ChangeOperation::Create;
			if (! $insert && $values === []) {
				return null;
			}
			$record = $command->getRecord();
			if (! $insert && $record === null) {
				throw new InvalidArgumentException('Bulk updates cannot change slug source or grouping fields.');
			}

			$key = $record === null ? null : $scope->getResult($record)->getKey();
			$missing = array_diff_key($columns, $values);
			if (! $insert && $missing !== []) {
				if ($key === null) {
					throw new InvalidArgumentException('Cannot load missing slug sources for an update without a confirmed key.');
				}
				$query = $runtime->query($collection);
				$row = $query->select(...array_map($query->field(...), array_keys($missing)))->fetchOne($key);
				if ($row === null) {
					return null; // The keyed write determines the outcome for a missing row.
				}
				if (! is_array($row)) {
					throw new RuntimeException('Expected a row when reading slug sources.');
				}
				$values += $row;
			}

			foreach ($values as $source => $value) {
				if ($value instanceof PlanningValueRef) {
					$resolved = $scope->resolve($value);
					if (! $resolved instanceof PlanningValueRef) {
						$values[$source] = $runtime->getGateway()->to(
							StorageRepresentation::class,
							$resolved,
							PhpRepresentation::class,
							LeafNodeResolution::fromField(
								$collection->getFields()->get($source),
							)
						);
					} elseif ($source !== $group || in_array($source, $from, true) || ! $scope->isCreating($value->record)) {
						throw new InvalidArgumentException("Slug source '$source' must be available before SQL execution.");
					}
				}
			}

			$partition = [];
			$partitionKey = '';
			if ($group !== null) {
				$value = $values[$group] ?? null;
				if ($value === null) {
					if (! $scope->isStalled()) {
						return $generate;
					}

					throw new InvalidArgumentException("Slug grouping field '$group' must be populated before slug generation.");
				}
				if ($value instanceof PlanningValueRef) {
					$partitionKey = 'ref:' . $value->record->getIdentity() . ':' . $value->getFieldName();
				} else {
					$partition[$group] = $value;
					$partitionKey = serialize($runtime->getGateway()->to(
						PhpRepresentation::class,
						$value,
						StorageRepresentation::class,
						LeafNodeResolution::fromField($collection->getFields()->get($group)),
					));
				}
			}

			$base = $this->base($from, $values);
			$taken = $reserved[$partitionKey] ?? [];
			if ($group === null || $partition !== []) {
				$taken += $this->existing($runtime->query($collection), $insert ? null : $key, $field, $base, $partition);
			}

			$slug = $this->available($base, $taken);
			$reserved[$partitionKey][$slug] = true;
			$command->values->set($field, $runtime->getGateway()->to(
				PhpRepresentation::class,
				$slug,
				StorageRepresentation::class,
				LeafNodeResolution::fromField($collection->getFields()->get($field)),
			), Origin::Behavior);

			return null;
		};

		// Read the payload after other enrichers have applied tenant and generated fields.
		$hooks->on(CommandHook::Enrich, static fn (): Closure => $generate);
	}

	/**
	 * @param list<string> $sources
	 * @param array<string, mixed> $values
	 */
	private function base(array $sources, array $values): string
	{
		$parts = [];
		foreach ($sources as $source) {
			$value = $values[$source] ?? null;
			$parts[] = is_scalar($value) ? (string) $value : '';
		}

		return $this->normalize(implode(' ', $parts));
	}

	/** @param array<string, true> $taken */
	private function available(string $base, array $taken): string
	{
		$slug = $base;
		for ($suffix = 2; isset($taken[$slug]); $suffix++) {
			$slug = $base . '-' . $suffix;
		}

		return $slug;
	}

	private function normalize(string $text): string
	{
		self::assertCapabilities();

		$normalized = Normalizer::normalize($text, Normalizer::FORM_D);
		if (! is_string($normalized)) {
			$normalized = $text;
		}

		$stripped = preg_replace('/\p{Mn}+/u', '', $normalized) ?? $normalized;
		$lower = mb_strtolower($stripped, 'UTF-8');
		$base = trim(preg_replace('/[^\p{L}\p{N}]+/u', '-', $lower) ?? $lower, '-');
		// Leave space for a numeric collision suffix.
		$base = rtrim(mb_substr($base, 0, self::LENGTH - 12, 'UTF-8'), '-');

		return $base === '' ? 'item' : $base;
	}

	/**
	 * Match the unique index, including rows hidden by read policies or soft-delete scopes.
	 *
	 * @param array<string, mixed> $partition
	 * @return array<string, true>
	 */
	private function existing(SelectQuery $query, ?Key $key, string $field, string $base, array $partition): array
	{
		$slug = $query->field($field);
		$query->select($slug)->where(x()->or(x()->eq($slug, $base), x()->like($slug, $base . '-%')));
		foreach ($partition as $name => $value) {
			$query->where(x()->eq($query->field($name), $value));
		}

		if ($key !== null) {
			$different = [];
			foreach ($key->getValues() as $name => $value) {
				$different[] = x()->neq($query->field($name), new RecordLiteral($value));
			}
			$query->where(x()->or(...$different));
		}

		$taken = [];
		foreach ($query->fetchAll() as $row) {
			if (isset($row[$field]) && is_string($row[$field])) {
				$taken[$row[$field]] = true;
			}
		}

		return $taken;
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{0: string, 1: non-empty-list<string>, 2: ?string}
	 */
	private static function parseOptions(array $options): array
	{
		$field = $options['field'] ?? 'slug';
		if (! is_string($field) || trim($field) === '') {
			throw new InvalidArgumentException('Slug destination field must be a non-empty string.');
		}

		$rawFrom = $options['from'] ?? 'title';
		if (is_string($rawFrom)) {
			$rawFrom = [$rawFrom];
		}
		if (! is_array($rawFrom) || $rawFrom === []) {
			throw new InvalidArgumentException('Slug requires at least one source distinct from its destination.');
		}

		$from = [];
		foreach ($rawFrom as $source) {
			if (! is_string($source) || trim($source) === '') {
				throw new InvalidArgumentException('Slug source field names must be non-empty strings.');
			}
			if ($source === $field) {
				throw new InvalidArgumentException('Slug requires at least one source distinct from its destination.');
			}
			$from[] = $source;
		}

		$group = $options['uniqueBy'] ?? null;
		if ($group !== null) {
			if (! is_string($group) || trim($group) === '') {
				throw new InvalidArgumentException('Slug grouping field must be a non-empty string.');
			}
			if ($group === $field) {
				throw new InvalidArgumentException("Unknown slug grouping field '$group'.");
			}
		}

		return [$field, $from, $group];
	}

	private static function assertCapabilities(): void
	{
		$missing = [];
		if (! class_exists(Normalizer::class)) {
			$missing[] = 'Normalizer (install ext-intl or symfony/polyfill-intl-normalizer)';
		}
		if (! function_exists('mb_strtolower') || ! function_exists('mb_substr')) {
			$missing[] = 'mb_strtolower/mb_substr (install ext-mbstring or symfony/polyfill-mbstring)';
		}

		if ($missing !== []) {
			throw new RuntimeException(sprintf(
				'Slug behavior requires %s.',
				implode(' and ', $missing),
			));
		}
	}
}
