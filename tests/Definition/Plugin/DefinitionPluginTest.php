<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition\Plugin;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\ImageDisplay;
use ON\Data\Definition\Display\MutableImageDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Interface\MutableDropdownInterface;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableCycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;
use Tests\ON\Data\Fixture\CustomMapper;
use Tests\ON\Data\Fixture\ValuePlugin;
use Tests\ON\Data\PlainDataAsserts;

final class DefinitionPluginTest extends TestCase
{
	use PlainDataAsserts;

	public function testInvalidSingleValueDoesNotAttachOrReplaceAConfiguredPlugin(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		foreach ([MutableUiDefinitionPlugin::class, UiDefinitionPlugin::class] as $class) {
			if ($class === UiDefinitionPlugin::class) {
				$users->extend(MutableUiDefinitionPlugin::class)->display(MutableImageDisplay::class);
			}
			$before = $definitions->toArray();

			try {
				$users->extend($class, 'unexpected');
				self::fail('UI plugins do not accept a single value.');
			} catch (InvalidDefinitionClassException) {
				self::assertSame($before, $definitions->toArray());
			}
		}
	}

	public function testUiPluginRoundTripsDisplayAndInterface(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('users')
			->field('avatar', 'string')
			->extend(MutableUiDefinitionPlugin::class)
				->display(MutableImageDisplay::class)->displayAsCircle(true)->end()
				->interface(MutableDropdownInterface::class)->choices(['a' => 'A'])->end()
				->end();

		self::assertTrue($field->hasPlugin(UiDefinitionPlugin::class));
		self::assertTrue($field->hasPlugin(MutableUiDefinitionPlugin::class));

		$registry = $definitions->build();
		$exported = $registry->toArray();
		self::assertPlainData($exported);

		$restored = Registry::fromArray($exported);
		$ui = $restored->getCollection('users')?->getField('avatar')?->getPlugin(UiDefinitionPlugin::class);
		$display = $ui?->getDisplay();
		$interface = $ui?->getInterface();

		self::assertInstanceOf(ImageDisplay::class, $display);
		self::assertSame(ImageDisplay::class, $display::class);
		self::assertTrue($display->shouldDisplayAsCircle());
		self::assertFalse(method_exists($display, 'end'));
		self::assertInstanceOf(DropdownInterface::class, $interface);
		self::assertSame(DropdownInterface::class, $interface::class);
		self::assertSame(['a' => 'A'], $interface->getChoices());
		self::assertSame($exported, $restored->toArray());
	}

	public function testCycleCollectionPluginRoundTripsBridgeMetadata(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->extend(MutableCycleCollectionPlugin::class)
				->entity(stdClass::class)
				->repository('UserRepository')
				->mapper(CustomMapper::class)
				->scope('NotDeletedScope')
				->end();

		$cycle = $users->getPlugin(CycleCollectionPlugin::class);
		self::assertSame(stdClass::class, $cycle?->getEntity());
		self::assertSame('UserRepository', $cycle?->getRepository());
		self::assertSame(CustomMapper::class, $cycle?->getMapper());
		self::assertSame('NotDeletedScope', $cycle?->getScope());

		$restored = Registry::fromArray($definitions->build()->toArray());
		$restoredCycle = $restored->getCollection('users')?->getPlugin(CycleCollectionPlugin::class);
		self::assertSame(CustomMapper::class, $restoredCycle?->getMapper());
	}

	public function testExtendWithAValueStaysOnTheHost(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');

		self::assertSame($users, $users->extend(ValuePlugin::class, 'deleted_at'));
		self::assertSame('deleted_at', $users->getPlugin(ValuePlugin::class)?->getValue());

		$exported = $definitions->build()->toArray();
		self::assertPlainData($exported);
		self::assertSame(
			'deleted_at',
			$exported['collections']['users']['extend'][ValuePlugin::class]['value'],
		);

		$restored = Registry::fromArray($exported);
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

	public function testExtendWithoutAValueRequiresAMutablePluginClass(): void
	{
		$users = (new Definitions())->collection('users');

		$this->expectException(InvalidDefinitionClassException::class);
		$users->extend(ValuePlugin::class);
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
		$plugin = $field->extend(MutableUiDefinitionPlugin::class);

		self::assertSame($field, $plugin->end());
		self::assertSame($plugin, $field->getPlugin(UiDefinitionPlugin::class));
		self::assertSame($plugin, $field->getPlugin(MutableUiDefinitionPlugin::class));
		self::assertSame($plugin, $field->extend(MutableUiDefinitionPlugin::class));
	}

	public function testExtendResumesTheSamePluginClass(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');
		$field->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableDropdownInterface::class)->choices(['one' => 'One'])->end();
		$field->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableDropdownInterface::class)->choices(['two' => 'Two'])->end();

		$interface = $field->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(DropdownInterface::class, $interface);
		self::assertSame(['two' => 'Two'], $interface->getChoices());
	}

	public function testGetPluginReturnsTheSameBoundInstance(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');
		$field->extend(MutableUiDefinitionPlugin::class);

		self::assertSame(
			$field->getPlugin(UiDefinitionPlugin::class),
			$field->getPlugin(UiDefinitionPlugin::class),
		);
	}

	public function testMissingPluginIsNull(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');

		self::assertFalse($field->hasPlugin(UiDefinitionPlugin::class));
		self::assertNull($field->getPlugin(UiDefinitionPlugin::class));
	}

	public function testExtendRejectsANonPluginClass(): void
	{
		$field = (new Definitions())->collection('users')->field('name', 'string');

		$this->expectException(InvalidDefinitionClassException::class);
		$field->extend(Field::class);
	}

	public function testPluginCreateIsNotAnAuthoringPath(): void
	{
		self::assertFalse(method_exists(UiDefinitionPlugin::class, 'create'));
		self::assertFalse((new ReflectionMethod(UiDefinitionPlugin::class, '__construct'))->isPublic());
	}
}
