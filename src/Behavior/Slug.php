<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use Normalizer;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use RuntimeException;

/**
 * Generates server-owned, Unicode-normalized, collision-safe URL slugs with optional
 * partition grouping (`uniqueBy`).
 *
 * Requires `Normalizer` (`ext-intl` or `symfony/polyfill-intl-normalizer`) and
 * `mb_strtolower()` / `mb_substr()` (`ext-mbstring` or `symfony/polyfill-mbstring`)
 * when enabled on a collection.
 */
final class Slug extends Behavior
{
	private const int LENGTH = 191;

	public function __construct(private readonly DataRuntimeProvider $runtime)
	{
	}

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

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		[$field, $from, $group] = self::parseOptions($options);
		$sources = $group === null ? $from : [...$from, $group];

		if (array_key_exists($field, $effect->values)) {
			throw AccessDeniedException::forUser($context->user);
		}
		if ($effect->operation !== RowEffectOperation::Insert && array_intersect($sources, array_keys($effect->values)) === []) {
			return;
		}

		$values = $effect->values;
		$key = $effect->record?->getKey();
		if ($key !== null && array_diff($sources, array_keys($values)) !== []) {
			$query = $this->runtime->get()->withoutAuthorization()->withoutBehaviors()->withScopes(ScopeSet::empty())->query($effect->collection);
			$values += $query->select(...array_map($query->field(...), $sources))->fetchOne($key) ?? [];
		}

		$groupValue = null;
		if ($group !== null) {
			if (! array_key_exists($group, $values) || $values[$group] === null) {
				throw new InvalidArgumentException("Slug grouping field '$group' must be populated before slug generation.");
			}
			$groupValue = $this->normalizePartitionValue($values[$group]);
			if ($groupValue === null) {
				throw new InvalidArgumentException("Slug grouping field '$group' must be populated before slug generation.");
			}
		}

		$parts = [];
		foreach ($from as $name) {
			$part = $values[$name] ?? '';
			if ($part instanceof ValueRef) {
				if (! $part->isResolved()) {
					throw new InvalidArgumentException("Slug source '$name' must be available before SQL execution.");
				}
				$part = $part->resolve();
			}
			$parts[] = is_scalar($part) ? (string) $part : '';
		}
		$base = $this->normalize(implode(' ', $parts));

		$taken = [];
		if ($group === null || ! $groupValue instanceof ValueRef) {
			$partition = $group === null ? [] : [$group => $groupValue];
			$taken = $this->existing($effect, $field, $base, $partition);
		}

		foreach ($draft as $otherId => $other) {
			if ($otherId === $id || $other->collection !== $effect->collection || ! isset($other->values[$field])) {
				continue;
			}
			if (! is_string($other->values[$field])) {
				continue;
			}
			if ($group !== null && ! $this->samePartition($other, $group, $groupValue)) {
				continue;
			}
			$taken[$other->values[$field]] = true;
		}

		$slug = $base;
		for ($suffix = 2; isset($taken[$slug]); $suffix++) {
			$slug = $base . '-' . $suffix;
		}

		$draft->replace($id, $effect->withValue($field, $slug));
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
	private function existing(RowEffect $effect, string $field, string $base, array $partition): array
	{
		$query = $this->runtime->get()->withoutAuthorization()->withoutBehaviors()->withScopes(ScopeSet::empty())->query($effect->collection);
		$slug = $query->field($field);
		$query->select($slug)->where(x()->or(x()->eq($slug, $base), x()->like($slug, $base . '-%')));
		foreach ($partition as $name => $value) {
			$query->where(x()->eq($query->field($name), $value));
		}

		$key = $effect->record?->getKey();
		if ($key !== null) {
			$different = [];
			foreach ($key->getValues() as $name => $value) {
				$different[] = x()->neq($query->field($name), $value);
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

	private function normalizePartitionValue(mixed $value): mixed
	{
		if ($value instanceof ValueRef && $value->isResolved()) {
			return $value->resolve();
		}

		return $value;
	}

	private function samePartition(RowEffect $other, string $group, mixed $groupValue): bool
	{
		$otherValue = null;
		if (array_key_exists($group, $other->values)) {
			$otherValue = $other->values[$group];
		} elseif ($other->record !== null && $other->record->hasValue($group)) {
			$otherValue = $other->record->getValue($group);
		}
		$otherValue = $this->normalizePartitionValue($otherValue);

		if ($groupValue instanceof ValueRef) {
			return $otherValue instanceof ValueRef && $otherValue->equals($groupValue);
		}
		if ($otherValue instanceof ValueRef) {
			return false;
		}

		return $otherValue === $groupValue;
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
