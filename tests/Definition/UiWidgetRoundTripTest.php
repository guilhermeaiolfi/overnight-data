<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\BooleanDisplay;
use ON\Data\Definition\Display\DatetimeDisplay;
use ON\Data\Definition\Display\FileDisplay;
use ON\Data\Definition\Display\FormattedDisplay;
use ON\Data\Definition\Display\FormattedJSONDisplay;
use ON\Data\Definition\Display\IconDisplay;
use ON\Data\Definition\Display\ImageDisplay;
use ON\Data\Definition\Display\LabelsDisplay;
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
use ON\Data\Definition\Display\RelatedDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Interface\AutocompleteInterface;
use ON\Data\Definition\Interface\CodeInterface;
use ON\Data\Definition\Interface\ColorInterface;
use ON\Data\Definition\Interface\DatetimeInterface;
use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Interface\DropdownMultipleInterface;
use ON\Data\Definition\Interface\FileInterface;
use ON\Data\Definition\Interface\IconInterface;
use ON\Data\Definition\Interface\ImageInterface;
use ON\Data\Definition\Interface\ManyToManyInterface;
use ON\Data\Definition\Interface\ManyToOneInterface;
use ON\Data\Definition\Interface\MapInterface;
use ON\Data\Definition\Interface\MarkdownInterface;
use ON\Data\Definition\Interface\MutableAutocompleteInterface;
use ON\Data\Definition\Interface\MutableCodeInterface;
use ON\Data\Definition\Interface\MutableColorInterface;
use ON\Data\Definition\Interface\MutableDatetimeInterface;
use ON\Data\Definition\Interface\MutableDropdownInterface;
use ON\Data\Definition\Interface\MutableDropdownMultipleInterface;
use ON\Data\Definition\Interface\MutableFileInterface;
use ON\Data\Definition\Interface\MutableIconInterface;
use ON\Data\Definition\Interface\MutableImageInterface;
use ON\Data\Definition\Interface\MutableManyToManyInterface;
use ON\Data\Definition\Interface\MutableManyToOneInterface;
use ON\Data\Definition\Interface\MutableMapInterface;
use ON\Data\Definition\Interface\MutableMarkdownInterface;
use ON\Data\Definition\Interface\MutableOneToManyInterface;
use ON\Data\Definition\Interface\MutableRepeaterInterface;
use ON\Data\Definition\Interface\MutableTagsInterface;
use ON\Data\Definition\Interface\MutableTextareaInterface;
use ON\Data\Definition\Interface\MutableToggleInterface;
use ON\Data\Definition\Interface\MutableTreeInterface;
use ON\Data\Definition\Interface\MutableWYSIWYGInterface;
use ON\Data\Definition\Interface\OneToManyInterface;
use ON\Data\Definition\Interface\RepeaterInterface;
use ON\Data\Definition\Interface\TagsInterface;
use ON\Data\Definition\Interface\TextareaInterface;
use ON\Data\Definition\Interface\ToggleInterface;
use ON\Data\Definition\Interface\TreeInterface;
use ON\Data\Definition\Interface\WYSIWYGInterface;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\PlainDataAsserts;

final class UiWidgetRoundTripTest extends TestCase
{
	use PlainDataAsserts;

	public function testAllDisplayClassesRoundTripThroughSettersGettersOptionsAndRegistry(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items');

		$items->field('raw', 'string')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableRawDisplay::class)->type('raw')->end()->end();

		$items->field('bool', 'bool')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableBooleanDisplay::class)
				->type('boolean')
				->labelOn('Yes')
				->labelOff('No')
				->iconOn('check')
				->iconOff('close')
				->colorOn('#0f0')
				->colorOff('#f00')
				->end()->end();

		$items->field('dt', 'datetime')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableDatetimeDisplay::class)->type('datetime')->format('Y-m-d')->end()->end();

		$items->field('file', 'string')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableFileDisplay::class)->type('file')->end()->end();

		$items->field('formatted', 'string')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableFormattedDisplay::class)
				->type('formatted')
				->color('#111')
				->font('mono')
				->italic(true)
				->bold(false)
				->prefix('$')
				->suffix(' USD')
				->background('#eee')
				->icon('cash')
				->end()->end();

		$items->field('json', 'json')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableFormattedJSONDisplay::class)->type('json')->template('{{name}}')->end()->end();

		$items->field('icon', 'string')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableIconDisplay::class)->type('icon')->filled(true)->color('#222')->end()->end();

		$items->field('image', 'string')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableImageDisplay::class)->type('image')->displayAsCircle(true)->end()->end();

		$items->field('labels', 'json')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableLabelsDisplay::class)->type('labels')->formatEachLabel(false)->end()->end();

		$items->field('related', 'string')->extend(MutableUiDefinitionPlugin::class)
			->display(MutableRelatedDisplay::class)->type('related')->template('{{title}}')->end()->end();

		$exported = $definitions->build()->toArray();
		self::assertPlainData($exported);

		$restored = Registry::fromArray($exported);
		$restoredItems = $restored->getCollection('items');
		self::assertNotNull($restoredItems);

		$raw = $restoredItems->getField('raw')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(RawDisplay::class, $raw);
		self::assertSame('raw', $raw->getType());
		self::assertSame([], $raw->getOptions());

		$bool = $restoredItems->getField('bool')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(BooleanDisplay::class, $bool);
		self::assertSame('Yes', $bool->getLabelOn());
		self::assertSame('No', $bool->getLabelOff());
		self::assertSame('check', $bool->getIconOn());
		self::assertSame('close', $bool->getIconOff());
		self::assertSame('#0f0', $bool->getColorOn());
		self::assertSame('#f00', $bool->getColorOff());

		$dt = $restoredItems->getField('dt')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(DatetimeDisplay::class, $dt);
		self::assertSame('Y-m-d', $dt->getFormat());

		$file = $restoredItems->getField('file')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(FileDisplay::class, $file);
		self::assertSame('file', $file->getType());

		$formatted = $restoredItems->getField('formatted')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(FormattedDisplay::class, $formatted);
		self::assertSame('#111', $formatted->getColor());
		self::assertSame('mono', $formatted->getFont());
		self::assertTrue($formatted->getItalic());
		self::assertFalse($formatted->getBold());
		self::assertSame('$', $formatted->getPrefix());
		self::assertSame(' USD', $formatted->getSuffix());
		self::assertSame('#eee', $formatted->getBackground());
		self::assertSame('cash', $formatted->getIcon());
		self::assertFalse($formatted->getOptions()['bold']);

		$json = $restoredItems->getField('json')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(FormattedJSONDisplay::class, $json);
		self::assertSame('{{name}}', $json->getTemplate());

		$icon = $restoredItems->getField('icon')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(IconDisplay::class, $icon);
		self::assertTrue($icon->isFilled());
		self::assertSame('#222', $icon->getColor());

		$image = $restoredItems->getField('image')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(ImageDisplay::class, $image);
		self::assertTrue($image->shouldDisplayAsCircle());

		$labels = $restoredItems->getField('labels')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(LabelsDisplay::class, $labels);
		self::assertFalse($labels->isFormatEachLabel());
		self::assertSame(['formatEachLabel' => false], $labels->getOptions());

		$related = $restoredItems->getField('related')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
		self::assertInstanceOf(RelatedDisplay::class, $related);
		self::assertSame('{{title}}', $related->getTemplate());

		self::assertSame($exported, $restored->toArray());
	}

	public function testAllInterfaceClassesRoundTripWithFixedTypedSetters(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items');

		$items->field('autocomplete', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableAutocompleteInterface::class)
				->placeholder('Search...')
				->trigger('debounce')
				->rate(250)
				->url('/api/search')
				->textPath('items.label')
				->valuePath('items.id')
				->resultPath('data.items')
				->end()->end();

		$items->field('code', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableCodeInterface::class)
				->language('php')
				->wrapping(true)
				->showLineNumbers(true)
				->limit(4096)
				->template('<?php')
				->end()->end();

		$items->field('color', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableColorInterface::class)
				->presets(['#fff', '#000'])
				->opacity(true)
				->end()->end();

		$items->field('datetime', 'datetime')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableDatetimeInterface::class)
				->use24hFormat(true)
				->includeSeconds(true)
				->end()->end();

		$items->field('dropdown', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableDropdownInterface::class)
				->placeholder('Pick one')
				->icon('chevron-down')
				->choices(['a' => 'Alpha', 'b' => 'Beta'])
				->allowOther(false)
				->allowNone(false)
				->end()->end();

		$items->field('dropdown_multi', 'json')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableDropdownMultipleInterface::class)
				->placeholder('Pick many')
				->icon('list')
				->choices(['x' => 'X'])
				->allowOther(false)
				->allowNone(true)
				->end()->end();

		$items->field('file', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableFileInterface::class)->rootFolder('/uploads')->end()->end();

		$items->field('icon', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableIconInterface::class)->end()->end();

		$items->field('image', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableImageInterface::class)->rootFolder('/images')->end()->end();

		$items->field('m2m', 'json')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableManyToManyInterface::class)
				->type('table')
				->template('{{name}}')
				->columns(['name', 'slug'])
				->allowCreation(true)
				->allowSelection(true)
				->allowDuplication(true)
				->allowSearch(true)
				->showLink(true)
				->itemsPerPage(50)
				->end()->end();

		$items->field('m2o', 'int')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableManyToOneInterface::class)
				->template('{{title}}')
				->allowCreation(true)
				->allowSelection(true)
				->end()->end();

		$items->field('map', 'json')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableMapInterface::class)->defaultView('satellite')->end()->end();

		$items->field('markdown', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableMarkdownInterface::class)
				->toolbar(['bold', 'italic'])
				->folder('docs')
				->view('preview')
				->limit(10000)
				->customSyntax([['name' => 'callout']])
				->end()->end();

		$items->field('o2m', 'json')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableOneToManyInterface::class)
				->type('cards')
				->template('{{label}}')
				->columns(['label'])
				->allowCreation(true)
				->allowSelection(false)
				->allowDuplication(true)
				->allowSearch(true)
				->showLink(true)
				->itemsPerPage(20)
				->end()->end();

		$items->field('repeater', 'json')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableRepeaterInterface::class)
				->template('{{item}}')
				->createNewLabel('Add row')
				->end()->end();

		$items->field('tags', 'json')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableTagsInterface::class)
				->presetTags(['php', 'sql'])
				->allowOther(true)
				->az(true)
				->whitespace(TagsInterface::WHITESPACE_REPLACE_WITH_HYPHEN)
				->capitalization(TagsInterface::CAPITALIZATION_CONVERT_LOWERCASE)
				->placeholder('Add tag')
				->end()->end();

		$items->field('textarea', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableTextareaInterface::class)
				->placeholder('Write something')
				->trim(true)
				->limit(1000)
				->end()->end();

		$items->field('toggle', 'bool')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableToggleInterface::class)
				->label('Enabled')
				->iconOn('check')
				->iconOff('x')
				->colorOn('#0a0')
				->colorOff('#a00')
				->end()->end();

		$items->field('tree', 'json')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableTreeInterface::class)
				->template('{{node}}')
				->allowCreation(true)
				->allowSelection(true)
				->end()->end();

		$items->field('wysiwyg', 'string')->extend(MutableUiDefinitionPlugin::class)
			->interface(MutableWYSIWYGInterface::class)
				->toolbar(['h1', 'link'])
				->folder('articles')
				->limit(5000)
				->end()->end();

		$exported = $definitions->build()->toArray();
		self::assertPlainData($exported);

		$restored = Registry::fromArray($exported);
		$restoredItems = $restored->getCollection('items');
		self::assertNotNull($restoredItems);

		$autocomplete = $restoredItems->getField('autocomplete')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(AutocompleteInterface::class, $autocomplete);
		self::assertSame('Search...', $autocomplete->getPlaceholder());
		self::assertSame('debounce', $autocomplete->getTrigger());
		self::assertSame(250, $autocomplete->getRate());
		self::assertSame('/api/search', $autocomplete->getUrl());
		self::assertSame('items.label', $autocomplete->getTextPath());
		self::assertSame('items.id', $autocomplete->getValuePath());
		self::assertSame('data.items', $autocomplete->getResultPath());

		$code = $restoredItems->getField('code')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(CodeInterface::class, $code);
		self::assertSame('php', $code->getLanguage());
		self::assertTrue($code->isWrapping());
		self::assertTrue($code->shouldShowLineNumbers());
		self::assertSame(4096, $code->getLimit());
		self::assertSame('<?php', $code->getTemplate());

		$color = $restoredItems->getField('color')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(ColorInterface::class, $color);
		self::assertSame(['#fff', '#000'], $color->getPresets());
		self::assertTrue($color->getOpacity());

		$datetime = $restoredItems->getField('datetime')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(DatetimeInterface::class, $datetime);
		self::assertTrue($datetime->is24hFormat());
		self::assertTrue($datetime->hasSeconds());

		$dropdown = $restoredItems->getField('dropdown')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(DropdownInterface::class, $dropdown);
		self::assertSame('Pick one', $dropdown->getPlaceholder());
		self::assertSame('chevron-down', $dropdown->getIcon());
		self::assertSame(['a' => 'Alpha', 'b' => 'Beta'], $dropdown->getChoices());
		self::assertFalse($dropdown->isAllowOther());
		self::assertFalse($dropdown->isAllowNone());

		$dropdownMulti = $restoredItems->getField('dropdown_multi')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(DropdownMultipleInterface::class, $dropdownMulti);
		self::assertSame('Pick many', $dropdownMulti->getPlaceholder());
		self::assertSame('list', $dropdownMulti->getIcon());
		self::assertSame(['x' => 'X'], $dropdownMulti->getChoices());
		self::assertFalse($dropdownMulti->isAllowOther());
		self::assertTrue($dropdownMulti->isAllowNone());

		$file = $restoredItems->getField('file')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(FileInterface::class, $file);
		self::assertSame('/uploads', $file->getRootFolder());

		$icon = $restoredItems->getField('icon')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(IconInterface::class, $icon);
		self::assertSame([], $icon->getOptions());

		$image = $restoredItems->getField('image')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(ImageInterface::class, $image);
		self::assertSame('/images', $image->getRootFolder());

		$m2m = $restoredItems->getField('m2m')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(ManyToManyInterface::class, $m2m);
		self::assertSame('table', $m2m->getType());
		self::assertSame('{{name}}', $m2m->getTemplate());
		self::assertSame(['name', 'slug'], $m2m->getColumns());
		self::assertTrue($m2m->isAllowCreation());
		self::assertTrue($m2m->isAllowSelection());
		self::assertTrue($m2m->isAllowDuplication());
		self::assertTrue($m2m->isAllowSearch());
		self::assertTrue($m2m->shouldShowLink());
		self::assertSame(50, $m2m->getItemsPerPage());

		$m2o = $restoredItems->getField('m2o')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(ManyToOneInterface::class, $m2o);
		self::assertSame('{{title}}', $m2o->getTemplate());
		self::assertTrue($m2o->isAllowCreation());
		self::assertTrue($m2o->isAllowSelection());

		$map = $restoredItems->getField('map')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(MapInterface::class, $map);
		self::assertSame('satellite', $map->getDefaultView());

		$markdown = $restoredItems->getField('markdown')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(MarkdownInterface::class, $markdown);
		self::assertSame(['bold', 'italic'], $markdown->getToolbar());
		self::assertSame('docs', $markdown->getFolder());
		self::assertSame('preview', $markdown->getView());
		self::assertSame(10000, $markdown->getLimit());
		self::assertSame([['name' => 'callout']], $markdown->getCustomSyntax());

		$o2m = $restoredItems->getField('o2m')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(OneToManyInterface::class, $o2m);
		self::assertSame('cards', $o2m->getType());
		self::assertSame('{{label}}', $o2m->getTemplate());
		self::assertSame(['label'], $o2m->getColumns());
		self::assertTrue($o2m->isAllowCreation());
		self::assertFalse($o2m->isAllowSelection());
		self::assertTrue($o2m->isAllowDuplication());
		self::assertTrue($o2m->isAllowSearch());
		self::assertTrue($o2m->shouldShowLink());
		self::assertSame(20, $o2m->getItemsPerPage());

		$repeater = $restoredItems->getField('repeater')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(RepeaterInterface::class, $repeater);
		self::assertSame('{{item}}', $repeater->getTemplate());
		self::assertSame('Add row', $repeater->getCreateNewLabel());

		$tags = $restoredItems->getField('tags')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(TagsInterface::class, $tags);
		self::assertSame(['php', 'sql'], $tags->getPresetTags());
		self::assertTrue($tags->isAllowOther());
		self::assertTrue($tags->isAZ());
		self::assertSame(TagsInterface::WHITESPACE_REPLACE_WITH_HYPHEN, $tags->getWhitespace());
		self::assertSame(TagsInterface::CAPITALIZATION_CONVERT_LOWERCASE, $tags->getCapitalization());
		self::assertSame('Add tag', $tags->getPlaceholder());

		$textarea = $restoredItems->getField('textarea')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(TextareaInterface::class, $textarea);
		self::assertSame('Write something', $textarea->getPlaceholder());
		self::assertTrue($textarea->getTrim());
		self::assertSame(1000, $textarea->getLimit());

		$toggle = $restoredItems->getField('toggle')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(ToggleInterface::class, $toggle);
		self::assertSame('Enabled', $toggle->getLabel());
		self::assertSame('check', $toggle->getIconOn());
		self::assertSame('x', $toggle->getIconOff());
		self::assertSame('#0a0', $toggle->getColorOn());
		self::assertSame('#a00', $toggle->getColorOff());

		$tree = $restoredItems->getField('tree')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(TreeInterface::class, $tree);
		self::assertSame('{{node}}', $tree->getTemplate());
		self::assertTrue($tree->isAllowCreation());
		self::assertTrue($tree->isAllowSelection());

		$wysiwyg = $restoredItems->getField('wysiwyg')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(WYSIWYGInterface::class, $wysiwyg);
		self::assertSame(['h1', 'link'], $wysiwyg->getToolbar());
		self::assertSame('articles', $wysiwyg->getFolder());
		self::assertSame(5000, $wysiwyg->getLimit());

		self::assertSame($exported, $restored->toArray());
	}

	public function testWidgetSetOptionsSupportsNullablePropertiesAndIsAtomicOnInvalidType(): void
	{
		$field = (new Definitions())->collection('posts')->field('status', 'string');
		$ui = $field->extend(MutableUiDefinitionPlugin::class);

		$display = $ui->display(MutableBooleanDisplay::class);
		$display->setOptions(['labelOn' => 'Active', 'colorOn' => 'green']);
		self::assertSame('Active', $display->getLabelOn());
		self::assertSame('green', $display->getColorOn());

		$interface = $ui->interface(MutableTextareaInterface::class);
		$interface->setOptions(['placeholder' => 'Notes', 'trim' => true, 'limit' => 500]);
		self::assertSame('Notes', $interface->getPlaceholder());
		self::assertTrue($interface->getTrim());
		self::assertSame(500, $interface->getLimit());

		// Partial invalid type update must roll back earlier option changes
		try {
			$interface->setOptions(['placeholder' => 'Should rollback', 'limit' => 'not-an-int']);
			self::fail('Expected invalid option type to fail.');
		} catch (InvalidDefinitionDataException) {
			self::assertSame('Notes', $interface->getPlaceholder());
			self::assertSame(500, $interface->getLimit());
		}

		// Unknown option is rejected
		$this->expectException(InvalidArgumentException::class);
		$display->setOptions(['nonexistent' => true]);
	}
}
