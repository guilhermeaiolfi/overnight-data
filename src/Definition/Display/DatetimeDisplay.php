<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

class DatetimeDisplay extends RawDisplay
{
	protected static function optionSchema(): array
	{
		return parent::optionSchema() + [
			'format' => ['string', 'long'],
		];
	}

	public function format(string $format): static
	{
		return $this->set('format', $format);
	}

	public function getFormat(): string
	{
		return $this->getString('format', 'long');
	}
}
