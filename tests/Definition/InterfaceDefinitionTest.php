<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\MutableField;
use ON\Data\Definition\Interface\InterfaceInterface;
use ON\Data\Definition\Interface\MutableManyToManyInterface;
use ON\Data\Definition\Interface\MutableMapInterface;
use ON\Data\Definition\Interface\MutableTagsInterface;
use ON\Data\Definition\Interface\MutableToggleInterface;
use ON\Data\Definition\Interface\MutableWYSIWYGInterface;
use ON\Data\Definition\Interface\TagsInterface;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use PHPUnit\Framework\TestCase;

final class InterfaceDefinitionTest extends TestCase
{
	public function testInterfaceClassesKeepCurrentDefaultsAndOptions(): void
	{
		$field = (new Definitions())->collection('post')->field('title', 'string');
		$field->extend(MutableUiDefinitionPlugin::class)->interface(MutableManyToManyInterface::class)->end();
		$many = $field->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(MutableManyToManyInterface::class, $many);

		$many
			->type('table')
			->template('{{title}}')
			->columns(['title'])
			->allowCreation(true)
			->allowSelection(true)
			->allowDuplication(true)
			->allowSearch(true)
			->showLink(true)
			->itemsPerPage(25);

		self::assertSame('table', $many->getType());
		self::assertSame('{{title}}', $many->getTemplate());
		self::assertSame(['title'], $many->getColumns());
		self::assertTrue($many->isAllowCreation());
		self::assertTrue($many->isAllowSelection());
		self::assertTrue($many->isAllowDuplication());
		self::assertTrue($many->isAllowSearch());
		self::assertTrue($many->shouldShowLink());
		self::assertSame(25, $many->getItemsPerPage());
		self::assertSame($field->getPlugin(UiDefinitionPlugin::class), $many->end());

		$tagsField = $field->end()->field('tags', 'string');
		$tagsField->extend(MutableUiDefinitionPlugin::class)->interface(MutableTagsInterface::class)->end();
		$tags = $tagsField->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(MutableTagsInterface::class, $tags);
		$tags
			->whitespace(TagsInterface::WHITESPACE_REPLACE_WITH_HYPHEN)
			->capitalization(TagsInterface::CAPITALIZATION_CONVERT_LOWERCASE)
			->allowOther(true)
			->az(true)
			->presetTags(['news'])
			->placeholder('Pick tags');
		self::assertSame(TagsInterface::WHITESPACE_REPLACE_WITH_HYPHEN, $tags->getWhitespace());
		self::assertSame(TagsInterface::CAPITALIZATION_CONVERT_LOWERCASE, $tags->getCapitalization());
		self::assertTrue($tags->isAllowOther());
		self::assertTrue($tags->isAZ());
		self::assertSame(['news'], $tags->getPresetTags());
		self::assertSame('Pick tags', $tags->getPlaceholder());

		self::assertSame(
			'map-default',
			$this->interfaceOnNewField($field, 'map', MutableMapInterface::class)->defaultView('map-default')->getDefaultView(),
		);
		self::assertSame('root', $this->interfaceOnNewField($field, 'body', MutableWYSIWYGInterface::class)->getFolder());
		self::assertSame('Enabled', $this->interfaceOnNewField($field, 'enabled', MutableToggleInterface::class)->label('Enabled')->getLabel());
	}

	/**
	 * @template T of InterfaceInterface&MutableDefinitionInterface
	 * @param class-string<T> $interfaceClass
	 * @return T
	 */
	private function interfaceOnNewField(MutableField $field, string $name, string $interfaceClass): mixed
	{
		$type = $name === 'enabled' ? 'bool' : 'string';
		$next = $field->end()->field($name, $type);
		$next->extend(MutableUiDefinitionPlugin::class)->interface($interfaceClass)->end();
		$interface = $next->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf($interfaceClass, $interface);

		return $interface;
	}
}
