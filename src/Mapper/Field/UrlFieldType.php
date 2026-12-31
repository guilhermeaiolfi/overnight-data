<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Field;

use InvalidArgumentException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;
use Stringable;

final class UrlFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['url'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		$length = $field->getMaxLength();

		return StorageType::string($length > 0 ? $length : null);
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return self::normalizeUrl($value, $field);
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): ?string
	{
		return self::normalizeUrl($value, $field);
	}

	private static function normalizeUrl(mixed $value, LeafNodeResolutionInterface $field): ?string
	{
		if (! is_scalar($value) && ! $value instanceof Stringable) {
			throw new InvalidArgumentException(
				sprintf("Field '%s' expects a scalar or stringable URL value.", $field->getName()),
			);
		}

		$url = trim(str_replace('\\', '/', (string) $value));
		if ($url === '') {
			if ($field->isNullable()) {
				return null;
			}

			return '';
		}

		if (str_starts_with($url, '//')) {
			throw new InvalidArgumentException(
				sprintf("Field '%s' does not allow protocol-relative URLs.", $field->getName()),
			);
		}

		if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) === 1) {
			$scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
			if (! in_array($scheme, ['http', 'https'], true)) {
				throw new InvalidArgumentException(
					sprintf("Field '%s' does not allow URL scheme '%s'.", $field->getName(), $scheme),
				);
			}

			return $url;
		}

		return '/' . ltrim($url, '/');
	}
}
