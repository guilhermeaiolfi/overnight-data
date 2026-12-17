<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\BooleanDisplay;
use ON\Data\Definition\Display\MutableBooleanDisplay;
use ON\Data\Definition\Display\MutableDatetimeDisplay;
use ON\Data\Definition\Display\MutableFileDisplay;
use ON\Data\Definition\Display\MutableFormattedDisplay;
use ON\Data\Definition\Display\MutableFormattedJSONDisplay;
use ON\Data\Definition\Display\MutableIconDisplay;
use ON\Data\Definition\Display\MutableImageDisplay;
use ON\Data\Definition\Display\MutableLabelsDisplay;
use ON\Data\Definition\Display\MutableRawDisplay;
use ON\Data\Definition\Display\MutableRelatedDisplay;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Field\MutableField;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use PHPUnit\Framework\TestCase;

final class DisplayDefinitionTest extends TestCase
{
	public function testDisplayClassesKeepCurrentDefaultsAndConfiguration(): void
	{
		$field = (new Definitions())->collection('post')->field('title', 'string');
		$field->extend(MutableUiDefinitionPlugin::class)->display(MutableRawDisplay::class)->type('raw')->end();
		$ui = $field->getPlugin(UiDefinitionPlugin::class);
		$raw = $ui?->getDisplay();

		self::assertInstanceOf(MutableRawDisplay::class, $raw);
		self::assertSame('raw', $raw->getType());
		self::assertSame([], $raw->getOptions());
		self::assertSame($ui, $raw->end());

		$booleanField = $field->end()->field('active', 'bool');
		$booleanField->extend(MutableUiDefinitionPlugin::class)
			->display(MutableBooleanDisplay::class)
				->labelOn('On')
				->labelOff('Off')
				->iconOn('check')
				->iconOff('x')
				->colorOn('green')
				->colorOff('red')
				->end();
		$boolean = $booleanField->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(BooleanDisplay::class, $boolean);
		self::assertSame('On', $boolean->getLabelOn());
		self::assertSame('Off', $boolean->getLabelOff());
		self::assertSame('check', $boolean->getIconOn());
		self::assertSame('x', $boolean->getIconOff());
		self::assertSame('green', $boolean->getColorOn());
		self::assertSame('red', $boolean->getColorOff());

		self::assertSame('long', $this->displayOnNewField($field, 'created_at', 'datetime', MutableDatetimeDisplay::class)->getFormat());
		self::assertSame('short', $this->displayOnNewField($field, 'updated_at', 'datetime', MutableDatetimeDisplay::class)->format('short')->getFormat());
		self::assertSame([], $this->displayOnNewField($field, 'attachment', 'file', MutableFileDisplay::class)->getOptions());
		self::assertSame('blue', $this->displayOnNewField($field, 'formatted', 'string', MutableFormattedDisplay::class)->color('blue')->getColor());
		self::assertSame('{{title}}', $this->displayOnNewField($field, 'json', 'string', MutableFormattedJSONDisplay::class)->template('{{title}}')->getTemplate());
		self::assertTrue($this->displayOnNewField($field, 'icon', 'string', MutableIconDisplay::class)->filled(true)->isFilled());
		self::assertTrue($this->displayOnNewField($field, 'avatar', 'string', MutableImageDisplay::class)->displayAsCircle(true)->shouldDisplayAsCircle());
		self::assertFalse($this->displayOnNewField($field, 'labels', 'string', MutableLabelsDisplay::class)->formatEachLabel(false)->isFormatEachLabel());
		self::assertSame('{{title}}', $this->displayOnNewField($field, 'related', 'string', MutableRelatedDisplay::class)->template('{{title}}')->getTemplate());
	}

	/**
	 * @template T of RawDisplay&MutableDefinitionInterface
	 * @param class-string<T> $displayClass
	 * @return T
	 */
	private function displayOnNewField(MutableField $field, string $name, string $type, string $displayClass): RawDisplay
	{
		$next = $field->end()->field($name, $type);
		$next->extend(MutableUiDefinitionPlugin::class)->display($displayClass)->end();
		$display = $next->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf($displayClass, $display);

		return $display;
	}
}
