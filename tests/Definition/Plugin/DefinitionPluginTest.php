<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition\Plugin;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\ImageDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Plugin\CyclePlugin;
use ON\Data\Definition\Plugin\UiPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Widget\Dropdown;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use Tests\ON\Data\Fixture\CustomMapper;
use Tests\ON\Data\Fixture\ValuePlugin;
use Tests\ON\Data\PlainDataAsserts;

final class DefinitionPluginTest extends TestCase
{
	use PlainDataAsserts;

	public function testUiPluginRoundTripsDisplayAndWidget(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('users')
			->field('avatar', 'string')
			->extend(UiPlugin::class)
				->display(ImageDisplay::class)->displayAsCircle(true)->end()
				->widget(Dropdown::class)->choices(['a' => 'A'])->end()
				->end();

		$registry = $definitions->build();
		$all = $registry->toArray();
		self::assertPlainData($all);
		self::assertTrue($field->hasPlugin(UiPlugin::class));

		$restored = Registry::fromArray($all);
		$ui = $restored->getCollection('users')?->getField('avatar')?->getPlugin(UiPlugin::class);
		$display = $ui?->getDisplay();
		$widget = $ui?->getWidget();

		self::assertInstanceOf(ImageDisplay::class, $display);
		self::assertTrue($display->shouldDisplayAsCircle());
		self::assertSame($ui, $display->end());
		self::assertInstanceOf(Dropdown::class, $widget);
		self::assertSame(['a' => 'A'], $widget->getChoices());
		self::assertSame($all, $restored->toArray());
	}

	public function testCyclePluginRoundTripsBridgeMetadata(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->extend(CyclePlugin::class)
				->entity(stdClass::class)
				->repository('UserRepository')
				->mapper(CustomMapper::class)
				->scope('NotDeletedScope')
				->end();

		$cycle = $users->getPlugin(CyclePlugin::class);
		self::assertSame(stdClass::class, $cycle?->getEntity());
		self::assertSame('UserRepository', $cycle?->getRepository());
		self::assertSame(CustomMapper::class, $cycle?->getMapper());
		self::assertSame('NotDeletedScope', $cycle?->getScope());

		$restored = Registry::fromArray($definitions->build()->toArray());
		$restoredCycle = $restored->getCollection('users')?->getPlugin(CyclePlugin::class);
		self::assertSame(CustomMapper::class, $restoredCycle?->getMapper());
	}

	public function testExtendWithAValueStaysOnTheHost(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');

		self::assertSame($users, $users->extend(ValuePlugin::class, 'deleted_at'));
		self::assertSame('deleted_at', $users->getPlugin(ValuePlugin::class)?->getValue());

		$all = $definitions->build()->toArray();
		self::assertPlainData($all);
		self::assertSame(
			'deleted_at',
			$all['collections']['users']['plugins'][ValuePlugin::class]['values']['value'],
		);

		$restored = Registry::fromArray($all);
		self::assertSame(
			'deleted_at',
			$restored->getCollection('users')?->getPlugin(ValuePlugin::class)?->getValue(),
		);
	}

	public function testExtendValueCanBeNull(): void
	{
		$users = (new Definitions())->collection('users');

		self::assertSame($users, $users->extend(ValuePlugin::class, null));
		self::assertNull($users->getPlugin(ValuePlugin::class)?->getValue());
	}

	public function testExtendWithoutAValueEntersThePlugin(): void
	{
		$users = (new Definitions())->collection('users');
		$plugin = $users->extend(ValuePlugin::class);

		self::assertInstanceOf(ValuePlugin::class, $plugin);
		self::assertNull($plugin->getValue());
		self::assertSame($users, $plugin->value('later')->end());
		self::assertSame('later', $users->getPlugin(ValuePlugin::class)?->getValue());
	}

	public function testExtendRejectsMoreThanOneValue(): void
	{
		$users = (new Definitions())->collection('users');

		$this->expectException(InvalidArgumentException::class);
		$users->extend(ValuePlugin::class, 'a', 'b');
	}

	public function testExtendCreatesInPlaceAndEndReturnsTheHost(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');
		$plugin = $field->extend(UiPlugin::class);

		self::assertSame($field, $plugin->end());
		self::assertSame($plugin, $field->getPlugin(UiPlugin::class));
		self::assertSame($plugin, $field->extend(UiPlugin::class));
	}

	public function testExtendResumesTheSamePluginClass(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');
		$field->extend(UiPlugin::class)
			->widget(Dropdown::class)->choices(['one' => 'One'])->end();
		$field->extend(UiPlugin::class)
			->widget(Dropdown::class)->choices(['two' => 'Two'])->end();

		self::assertSame(
			['two' => 'Two'],
			$field->getPlugin(UiPlugin::class)?->getWidget()->getChoices(),
		);
	}

	public function testGetPluginReturnsTheSameBoundInstance(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');
		$field->extend(UiPlugin::class);

		self::assertSame(
			$field->getPlugin(UiPlugin::class),
			$field->getPlugin(UiPlugin::class),
		);
	}

	public function testMissingPluginIsNull(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');

		self::assertFalse($field->hasPlugin(UiPlugin::class));
		self::assertNull($field->getPlugin(UiPlugin::class));
	}

	public function testExtendRejectsANonPluginClass(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');

		$this->expectException(InvalidDefinitionClassException::class);
		$field->extend(Field::class);
	}

	public function testPluginConstructorIsProtected(): void
	{
		$constructor = (new ReflectionClass(ValuePlugin::class))->getConstructor();
		self::assertNotNull($constructor);
		self::assertTrue($constructor->isProtected());
		self::assertFalse($constructor->isPublic());
	}
}
