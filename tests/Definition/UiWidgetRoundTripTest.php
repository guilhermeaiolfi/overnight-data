<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\BooleanDisplay;
use ON\Data\Definition\Display\DatetimeDisplay;
use ON\Data\Definition\Display\DisplayInterface;
use ON\Data\Definition\Display\FileDisplay;
use ON\Data\Definition\Display\FormattedDisplay;
use ON\Data\Definition\Display\FormattedJSONDisplay;
use ON\Data\Definition\Display\IconDisplay;
use ON\Data\Definition\Display\ImageDisplay;
use ON\Data\Definition\Display\LabelsDisplay;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Display\RelatedDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Interface\AutocompleteInterface;
use ON\Data\Definition\Interface\CodeInterface;
use ON\Data\Definition\Interface\ColorInterface;
use ON\Data\Definition\Interface\DatetimeInterface;
use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Interface\DropdownMultipleInterface;
use ON\Data\Definition\Interface\FileInterface;
use ON\Data\Definition\Interface\IconInterface;
use ON\Data\Definition\Interface\ImageInterface;
use ON\Data\Definition\Interface\InterfaceInterface;
use ON\Data\Definition\Interface\ManyToManyInterface;
use ON\Data\Definition\Interface\ManyToOneInterface;
use ON\Data\Definition\Interface\MapInterface;
use ON\Data\Definition\Interface\MarkdownInterface;
use ON\Data\Definition\Interface\OneToManyInterface;
use ON\Data\Definition\Interface\RepeaterInterface;
use ON\Data\Definition\Interface\TagsInterface;
use ON\Data\Definition\Interface\TextareaInterface;
use ON\Data\Definition\Interface\ToggleInterface;
use ON\Data\Definition\Interface\TreeInterface;
use ON\Data\Definition\Interface\WYSIWYGInterface;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\PlainDataAsserts;

final class UiWidgetRoundTripTest extends TestCase
{
	use PlainDataAsserts;

	public function testAllTenDisplayWidgetsRoundTripThroughBuildAndWarmRestore(): void
	{
		$definitions = new Definitions();
		$fields = $definitions->collection('widgets');

		$fields->field('raw', 'string')->extend(UiDefinitionPlugin::class)
			->display(RawDisplay::class)->type('badge');

		$fields->field('boolean', 'bool')->extend(UiDefinitionPlugin::class)
			->display(BooleanDisplay::class)
			->type('boolean')
			->labelOn('Enabled')->labelOff('Disabled')
			->iconOn('check')->iconOff('close')
			->colorOn('#00aa00')->colorOff('#aa0000');

		$fields->field('datetime', 'datetime')->extend(UiDefinitionPlugin::class)
			->display(DatetimeDisplay::class)->format('short');

		$fields->field('file', 'string')->extend(UiDefinitionPlugin::class)
			->display(FileDisplay::class)->type('file');

		$fields->field('formatted', 'string')->extend(UiDefinitionPlugin::class)
			->display(FormattedDisplay::class)
			->color('#111')->font('monospace')->italic(false)->bold(true)
			->prefix('$')->suffix(' USD')->background('#fafafa')->icon('attach_money');

		$fields->field('formatted_json', 'json')->extend(UiDefinitionPlugin::class)
			->display(FormattedJSONDisplay::class)->template('{{name}}');

		$fields->field('icon', 'string')->extend(UiDefinitionPlugin::class)
			->display(IconDisplay::class)->filled(true)->color('#336699');

		$fields->field('image', 'string')->extend(UiDefinitionPlugin::class)
			->display(ImageDisplay::class)->displayAsCircle(true);

		$fields->field('labels', 'json')->extend(UiDefinitionPlugin::class)
			->display(LabelsDisplay::class)->formatEachLabel(false);

		$fields->field('related', 'string')->extend(UiDefinitionPlugin::class)
			->display(RelatedDisplay::class)->template('{{title}}');

		$registry = $definitions->build();
		$payload = $registry->toArray();
		self::assertPlainData($payload);

		$restored = Registry::fromArray($payload);
		$collection = $restored->getCollection('widgets');
		self::assertNotNull($collection);

		$displayFor = static function (string $fieldName) use ($collection): DisplayInterface {
			$display = $collection->getField($fieldName)?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
			self::assertNotNull($display);

			return $display;
		};

		$raw = $displayFor('raw');
		self::assertInstanceOf(RawDisplay::class, $raw);
		self::assertSame('badge', $raw->getType());

		$boolean = $displayFor('boolean');
		self::assertInstanceOf(BooleanDisplay::class, $boolean);
		self::assertSame('boolean', $boolean->getType());
		self::assertSame('Enabled', $boolean->getLabelOn());
		self::assertSame('Disabled', $boolean->getLabelOff());
		self::assertSame('check', $boolean->getIconOn());
		self::assertSame('close', $boolean->getIconOff());
		self::assertSame('#00aa00', $boolean->getColorOn());
		self::assertSame('#aa0000', $boolean->getColorOff());

		$datetime = $displayFor('datetime');
		self::assertInstanceOf(DatetimeDisplay::class, $datetime);
		self::assertSame('short', $datetime->getFormat());

		$file = $displayFor('file');
		self::assertInstanceOf(FileDisplay::class, $file);
		self::assertSame('file', $file->getType());

		$formatted = $displayFor('formatted');
		self::assertInstanceOf(FormattedDisplay::class, $formatted);
		self::assertSame('#111', $formatted->getColor());
		self::assertSame('monospace', $formatted->getFont());
		self::assertFalse($formatted->getItalic());
		self::assertTrue($formatted->getBold());
		self::assertSame('$', $formatted->getPrefix());
		self::assertSame(' USD', $formatted->getSuffix());
		self::assertSame('#fafafa', $formatted->getBackground());
		self::assertSame('attach_money', $formatted->getIcon());

		$formattedJson = $displayFor('formatted_json');
		self::assertInstanceOf(FormattedJSONDisplay::class, $formattedJson);
		self::assertSame('{{name}}', $formattedJson->getTemplate());

		$icon = $displayFor('icon');
		self::assertInstanceOf(IconDisplay::class, $icon);
		self::assertTrue($icon->isFilled());
		self::assertSame('#336699', $icon->getColor());

		$image = $displayFor('image');
		self::assertInstanceOf(ImageDisplay::class, $image);
		self::assertTrue($image->shouldDisplayAsCircle());

		$labels = $displayFor('labels');
		self::assertInstanceOf(LabelsDisplay::class, $labels);
		self::assertFalse($labels->isFormatEachLabel());

		$related = $displayFor('related');
		self::assertInstanceOf(RelatedDisplay::class, $related);
		self::assertSame('{{title}}', $related->getTemplate());

		// Post-build mutation throws SealedDefinitionException.
		$this->expectException(SealedDefinitionException::class);
		$formatted->bold(false);
	}

	public function testAllTwentyInterfaceWidgetsRoundTripThroughBuildAndWarmRestore(): void
	{
		$definitions = new Definitions();
		$fields = $definitions->collection('editors');

		$fields->field('autocomplete', 'string')->extend(UiDefinitionPlugin::class)
			->interface(AutocompleteInterface::class)
			->placeholder('Search...')->trigger('debounce')->rate(250)
			->url('/api/search')->textPath('label')->valuePath('id')->resultPath('items');

		$fields->field('code', 'text')->extend(UiDefinitionPlugin::class)
			->interface(CodeInterface::class)
			->language('sql')->wrapping(true)->showLineNumbers(true)->limit(5000)->template('{{value}}');

		$fields->field('color', 'string')->extend(UiDefinitionPlugin::class)
			->interface(ColorInterface::class)
			->presets(['#000000', '#ffffff'])->opacity(true);

		$fields->field('datetime', 'datetime')->extend(UiDefinitionPlugin::class)
			->interface(DatetimeInterface::class)
			->use24hFormat(true)->includeSeconds(true);

		$fields->field('dropdown', 'string')->extend(UiDefinitionPlugin::class)
			->interface(DropdownInterface::class)
			->choices(['a' => 'Alpha'])->allowOther(false)->allowNone(false)->placeholder('Pick')->icon('list');

		$fields->field('dropdown_multiple', 'json')->extend(UiDefinitionPlugin::class)
			->interface(DropdownMultipleInterface::class)
			->choices(['x' => 'X'])->allowOther(false)->allowNone(false)->placeholder('Pick many')->icon('checklist');

		$fields->field('file', 'string')->extend(UiDefinitionPlugin::class)
			->interface(FileInterface::class)->rootFolder('/uploads/files');

		$fields->field('icon', 'string')->extend(UiDefinitionPlugin::class)
			->interface(IconInterface::class);

		$fields->field('image', 'string')->extend(UiDefinitionPlugin::class)
			->interface(ImageInterface::class)->rootFolder('/uploads/images');

		$fields->field('m2m', 'json')->extend(UiDefinitionPlugin::class)
			->interface(ManyToManyInterface::class)
			->allowDuplication(true)->showLink(true)->allowCreation(true)->allowSelection(true)
			->allowSearch(true)->itemsPerPage(25)->type('table')->template('{{name}}')->columns(['id', 'name']);

		$fields->field('m2o', 'int')->extend(UiDefinitionPlugin::class)
			->interface(ManyToOneInterface::class)
			->template('{{email}}')->allowCreation(true)->allowSelection(true);

		$fields->field('map', 'json')->extend(UiDefinitionPlugin::class)
			->interface(MapInterface::class)->defaultView('satellite');

		$fields->field('markdown', 'text')->extend(UiDefinitionPlugin::class)
			->interface(MarkdownInterface::class)
			->toolbar(['bold', 'italic'])->folder('/md')->limit(10000)->view('preview')
			->customSyntax([['name' => 'note', 'prefix' => ':::']]);

		$fields->field('o2m', 'json')->extend(UiDefinitionPlugin::class)
			->interface(OneToManyInterface::class)
			->allowDuplication(true)->showLink(true)->allowCreation(true)->allowSelection(true)
			->allowSearch(true)->itemsPerPage(30)->type('table')->template('{{title}}')->columns(['title']);

		$fields->field('repeater', 'json')->extend(UiDefinitionPlugin::class)
			->interface(RepeaterInterface::class)
			->template('{{item}}')->createNewLabel('Add row');

		$fields->field('tags', 'json')->extend(UiDefinitionPlugin::class)
			->interface(TagsInterface::class)
			->whitespace(TagsInterface::WHITESPACE_REPLACE_WITH_HYPHEN)
			->capitalization(TagsInterface::CAPITALIZATION_CONVERT_LOWERCASE)
			->allowOther(true)->az(true)->presetTags(['php', 'sql'])->placeholder('Add tag');

		$fields->field('textarea', 'text')->extend(UiDefinitionPlugin::class)
			->interface(TextareaInterface::class)
			->placeholder('Enter text')->trim(true)->limit(400);

		$fields->field('toggle', 'bool')->extend(UiDefinitionPlugin::class)
			->interface(ToggleInterface::class)
			->label('Active')->iconOn('check')->iconOff('x')->colorOn('green')->colorOff('red');

		$fields->field('tree', 'json')->extend(UiDefinitionPlugin::class)
			->interface(TreeInterface::class)
			->template('{{node}}')->allowCreation(true)->allowSelection(true);

		$fields->field('wysiwyg', 'text')->extend(UiDefinitionPlugin::class)
			->interface(WYSIWYGInterface::class)
			->toolbar(['h1', 'link'])->folder('/media')->limit(8000);

		$registry = $definitions->build();
		$payload = $registry->toArray();
		self::assertPlainData($payload);

		$restored = Registry::fromArray($payload);
		$collection = $restored->getCollection('editors');
		self::assertNotNull($collection);

		$interfaceFor = static function (string $fieldName) use ($collection): InterfaceInterface {
			$interface = $collection->getField($fieldName)?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
			self::assertNotNull($interface);

			return $interface;
		};

		$autocomplete = $interfaceFor('autocomplete');
		self::assertInstanceOf(AutocompleteInterface::class, $autocomplete);
		self::assertSame('Search...', $autocomplete->getPlaceholder());
		self::assertSame('debounce', $autocomplete->getTrigger());
		self::assertSame(250, $autocomplete->getRate());
		self::assertSame('/api/search', $autocomplete->getUrl());
		self::assertSame('label', $autocomplete->getTextPath());
		self::assertSame('id', $autocomplete->getValuePath());
		self::assertSame('items', $autocomplete->getResultPath());

		$code = $interfaceFor('code');
		self::assertInstanceOf(CodeInterface::class, $code);
		self::assertSame('sql', $code->getLanguage());
		self::assertTrue($code->isWrapping());
		self::assertTrue($code->shouldShowLineNumbers());
		self::assertSame(5000, $code->getLimit());
		self::assertSame('{{value}}', $code->getTemplate());

		$color = $interfaceFor('color');
		self::assertInstanceOf(ColorInterface::class, $color);
		self::assertSame(['#000000', '#ffffff'], $color->getPresets());
		self::assertTrue($color->getOpacity());

		$datetime = $interfaceFor('datetime');
		self::assertInstanceOf(DatetimeInterface::class, $datetime);
		self::assertTrue($datetime->is24hFormat());
		self::assertTrue($datetime->hasSeconds());

		$dropdown = $interfaceFor('dropdown');
		self::assertInstanceOf(DropdownInterface::class, $dropdown);
		self::assertSame(['a' => 'Alpha'], $dropdown->getChoices());
		self::assertFalse($dropdown->isAllowOther());
		self::assertFalse($dropdown->isAllowNone());
		self::assertSame('Pick', $dropdown->getPlaceholder());
		self::assertSame('list', $dropdown->getIcon());

		$dropdownMulti = $interfaceFor('dropdown_multiple');
		self::assertInstanceOf(DropdownMultipleInterface::class, $dropdownMulti);
		self::assertSame(['x' => 'X'], $dropdownMulti->getChoices());
		self::assertFalse($dropdownMulti->isAllowOther());
		self::assertFalse($dropdownMulti->isAllowNone());
		self::assertSame('Pick many', $dropdownMulti->getPlaceholder());
		self::assertSame('checklist', $dropdownMulti->getIcon());

		$file = $interfaceFor('file');
		self::assertInstanceOf(FileInterface::class, $file);
		self::assertSame('/uploads/files', $file->getRootFolder());

		$icon = $interfaceFor('icon');
		self::assertInstanceOf(IconInterface::class, $icon);
		self::assertSame([], $icon->getOptions());

		$image = $interfaceFor('image');
		self::assertInstanceOf(ImageInterface::class, $image);
		self::assertSame('/uploads/images', $image->getRootFolder());

		$m2m = $interfaceFor('m2m');
		self::assertInstanceOf(ManyToManyInterface::class, $m2m);
		self::assertTrue($m2m->isAllowDuplication());
		self::assertTrue($m2m->shouldShowLink());
		self::assertTrue($m2m->isAllowCreation());
		self::assertTrue($m2m->isAllowSelection());
		self::assertTrue($m2m->isAllowSearch());
		self::assertSame(25, $m2m->getItemsPerPage());
		self::assertSame('table', $m2m->getType());
		self::assertSame('{{name}}', $m2m->getTemplate());
		self::assertSame(['id', 'name'], $m2m->getColumns());

		$m2o = $interfaceFor('m2o');
		self::assertInstanceOf(ManyToOneInterface::class, $m2o);
		self::assertSame('{{email}}', $m2o->getTemplate());
		self::assertTrue($m2o->isAllowCreation());
		self::assertTrue($m2o->isAllowSelection());

		$map = $interfaceFor('map');
		self::assertInstanceOf(MapInterface::class, $map);
		self::assertSame('satellite', $map->getDefaultView());

		$markdown = $interfaceFor('markdown');
		self::assertInstanceOf(MarkdownInterface::class, $markdown);
		self::assertSame(['bold', 'italic'], $markdown->getToolbar());
		self::assertSame('/md', $markdown->getFolder());
		self::assertSame(10000, $markdown->getLimit());
		self::assertSame('preview', $markdown->getView());
		self::assertSame([['name' => 'note', 'prefix' => ':::']], $markdown->getCustomSyntax());

		$o2m = $interfaceFor('o2m');
		self::assertInstanceOf(OneToManyInterface::class, $o2m);
		self::assertTrue($o2m->isAllowDuplication());
		self::assertTrue($o2m->shouldShowLink());
		self::assertTrue($o2m->isAllowCreation());
		self::assertTrue($o2m->isAllowSelection());
		self::assertTrue($o2m->isAllowSearch());
		self::assertSame(30, $o2m->getItemsPerPage());
		self::assertSame('table', $o2m->getType());
		self::assertSame('{{title}}', $o2m->getTemplate());
		self::assertSame(['title'], $o2m->getColumns());

		$repeater = $interfaceFor('repeater');
		self::assertInstanceOf(RepeaterInterface::class, $repeater);
		self::assertSame('{{item}}', $repeater->getTemplate());
		self::assertSame('Add row', $repeater->getCreateNewLabel());

		$tags = $interfaceFor('tags');
		self::assertInstanceOf(TagsInterface::class, $tags);
		self::assertSame(TagsInterface::WHITESPACE_REPLACE_WITH_HYPHEN, $tags->getWhitespace());
		self::assertSame(TagsInterface::CAPITALIZATION_CONVERT_LOWERCASE, $tags->getCapitalization());
		self::assertTrue($tags->isAllowOther());
		self::assertTrue($tags->isAZ());
		self::assertSame(['php', 'sql'], $tags->getPresetTags());
		self::assertSame('Add tag', $tags->getPlaceholder());

		$textarea = $interfaceFor('textarea');
		self::assertInstanceOf(TextareaInterface::class, $textarea);
		self::assertSame('Enter text', $textarea->getPlaceholder());
		self::assertTrue($textarea->getTrim());
		self::assertSame(400, $textarea->getLimit());

		$toggle = $interfaceFor('toggle');
		self::assertInstanceOf(ToggleInterface::class, $toggle);
		self::assertSame('Active', $toggle->getLabel());
		self::assertSame('check', $toggle->getIconOn());
		self::assertSame('x', $toggle->getIconOff());
		self::assertSame('green', $toggle->getColorOn());
		self::assertSame('red', $toggle->getColorOff());

		$tree = $interfaceFor('tree');
		self::assertInstanceOf(TreeInterface::class, $tree);
		self::assertSame('{{node}}', $tree->getTemplate());
		self::assertTrue($tree->isAllowCreation());
		self::assertTrue($tree->isAllowSelection());

		$wysiwyg = $interfaceFor('wysiwyg');
		self::assertInstanceOf(WYSIWYGInterface::class, $wysiwyg);
		self::assertSame(['h1', 'link'], $wysiwyg->getToolbar());
		self::assertSame('/media', $wysiwyg->getFolder());
		self::assertSame(8000, $wysiwyg->getLimit());

		// Post-build mutation throws SealedDefinitionException.
		$this->expectException(SealedDefinitionException::class);
		$textarea->limit(100);
	}

	public function testWidgetOptionsPreserveFalsyValuesOmitNullAndRejectInvalidUpdatesAtomically(): void
	{
		$definitions = new Definitions();
		$ui = $definitions->collection('items')
			->field('meta', 'string')
			->extend(UiDefinitionPlugin::class);

		$formatted = $ui->display(FormattedDisplay::class)
			->type('badge')
			->italic(false)
			->prefix('')
			->color(null);

		self::assertSame([
			'italic' => false,
			'prefix' => '',
		], $formatted->getOptions());

		$dropdown = $ui->interface(DropdownInterface::class)
			->setOptions([
				'choices' => [],
				'allow_other' => false,
				'allow_none' => false,
				'placeholder' => null,
			]);

		self::assertSame([
			'choices' => [],
			'allow_other' => false,
			'allow_none' => false,
		], $dropdown->getOptions());

		$textarea = $definitions->collection('items')
			->field('body', 'text')
			->extend(UiDefinitionPlugin::class)
			->interface(TextareaInterface::class)
			->setOptions([
				'trim' => false,
				'limit' => 0,
				'placeholder' => '',
			]);

		self::assertSame([
			'trim' => false,
			'placeholder' => '',
			'limit' => 0,
		], $textarea->getOptions());

		// Invalid option name must not partially apply valid entries.
		try {
			$textarea->setOptions([
				'limit' => 999,
				'not_a_real_option' => true,
			]);
			self::fail('Expected unknown option to throw.');
		} catch (InvalidArgumentException) {
		}
		self::assertSame(0, $textarea->getLimit());

		// Invalid option type must not partially apply valid entries.
		try {
			$textarea->setOptions([
				'limit' => 999,
				'trim' => 'yes',
			]);
			self::fail('Expected wrong option type to throw.');
		} catch (InvalidDefinitionDataException) {
		}
		self::assertSame(0, $textarea->getLimit());

		// Non-plain object inside option array must not partially apply.
		try {
			$dropdown->setOptions([
				'allow_other' => true,
				'choices' => ['bad' => new stdClass()],
			]);
			self::fail('Expected non-plain option value to throw.');
		} catch (InvalidDefinitionDataException) {
		}
		self::assertFalse($dropdown->isAllowOther());
	}
}
