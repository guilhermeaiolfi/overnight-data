<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use InvalidArgumentException;
use JsonException;
use stdClass;

/** Explicit encoded JSON. A plain PHP string always means a JSON string scalar. */
final readonly class JsonDocument
{
	public string $json;

	public function __construct(string $json)
	{
		if (! json_validate($json)) {
			throw new InvalidArgumentException('Expected a valid JSON document.');
		}
		// Work on validated tokens so even numbers outside PHP's precision survive normalization.
		preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]]|[^,\s:{}\[\]"]+~u', $json, $matches);
		$index = 0;
		$this->json = self::canonical($matches[0], $index);
	}

	public static function encode(mixed $value): string
	{
		return $value instanceof self ? $value->json : (new self(self::raw($value)))->json;
	}

	private static function raw(mixed $value): string
	{
		return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
	}

	/** @param list<string> $tokens */
	private static function canonical(array $tokens, int &$index): string
	{
		$token = $tokens[$index++];
		if ($token[0] === '"') {
			return self::raw(json_decode($token, flags: JSON_THROW_ON_ERROR));
		}
		if ($token === '[') {
			$items = [];
			while ($tokens[$index] !== ']') {
				$items[] = self::canonical($tokens, $index);
			}
			++$index;

			return '[' . implode(',', $items) . ']';
		}
		if ($token !== '{') {
			return $token;
		}
		$members = [];
		while ($tokens[$index] !== '}') {
			$name = json_decode($tokens[$index++], flags: JSON_THROW_ON_ERROR);
			$members[$name] = self::raw($name) . ':' . self::canonical($tokens, $index);
		}
		++$index;
		ksort($members, SORT_STRING);

		return '{' . implode(',', $members) . '}';
	}

	/** Preserve documents that PHP cannot represent losslessly, including top-level JSON null. */
	public static function decode(string $json): mixed
	{
		try {
			$value = json_decode($json, flags: JSON_THROW_ON_ERROR);
			$encoded = self::raw($value);
			if ($value === null || ($encoded !== $json && (new self($encoded))->json !== (new self($json))->json)) {
				return new self($json);
			}
		} catch (JsonException) {
			return new self($json);
		}

		return self::project($value);
	}

	private static function project(mixed $value): mixed
	{
		if ($value instanceof stdClass) {
			$members = array_map(self::project(...), (array) $value);

			return array_is_list($members) ? (object) $members : $members;
		}

		return is_array($value) ? array_map(self::project(...), $value) : $value;
	}
}
