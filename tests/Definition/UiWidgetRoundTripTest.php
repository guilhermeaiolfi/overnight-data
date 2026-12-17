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
use ON\Data\Definition\Plugin\UiPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Widget\AbstractWidget;
use ON\Data\Definition\Widget\Autocomplete;
use ON\Data\Definition\Widget\Code;
use ON\Data\Definition\Widget\Color;
use ON\Data\Definition\Widget\Datetime;
use ON\Data\Definition\Widget\Dropdown;
use ON\Data\Definition\Widget\DropdownMultiple;
use ON\Data\Definition\Widget\File;
use ON\Data\Definition\Widget\Icon;
use ON\Data\Definition\Widget\Image;
use ON\Data\Definition\Widget\ManyToMany;
use ON\Data\Definition\Widget\ManyToOne;
use ON\Data\Definition\Widget\Map;
use ON\Data\Definition\Widget\Markdown;
use ON\Data\Definition\Widget\OneToMany;
use ON\Data\Definition\Widget\Repeater;
use ON\Data\Definition\Widget\Tags;
use ON\Data\Definition\Widget\Textarea;
use ON\Data\Definition\Widget\Toggle;
use ON\Data\Definition\Widget\Tree;
use ON\Data\Definition\Widget\WidgetInterface;
use ON\Data\Definition\Widget\Wysiwyg;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\PlainDataAsserts;

final class UiWidgetRoundTripTest extends TestCase
{
	use PlainDataAsserts;

	public function testAllDisplayWidgetsRoundTripDefaultsAndFluentOptions(): void
	{
		/** @var array<string, array{class: class-string<RawDisplay>, calls: list<array{0: string, 1: mixed, 2: string}>, defaults?: list<array{0: string, 1: mixed}>}> $specs */
		$specs = [
			'raw' => [
				'class' => RawDisplay::class,
				'defaults' => [['getOptions', []]],
				'calls' => [['type', 'badge', 'getType']],
			],
			'boolean' => [
				'class' => BooleanDisplay::class,
				'calls' => [
					['type', 'boolean', 'getType'],
					['labelOn', 'Enabled', 'getLabelOn'],
					['labelOff', 'Disabled', 'getLabelOff'],
					['iconOn', 'check', 'getIconOn'],
					['iconOff', 'close', 'getIconOff'],
					['colorOn', '#00aa00', 'getColorOn'],
					['colorOff', '#aa0000', 'getColorOff'],
				],
			],
			'datetime' => [
				'class' => DatetimeDisplay::class,
				'defaults' => [['getFormat', 'long']],
				'calls' => [['format', 'short', 'getFormat']],
			],
			'file' => [
				'class' => FileDisplay::class,
				'defaults' => [['getOptions', []]],
				'calls' => [['type', 'file', 'getType']],
			],
			'formatted' => [
				'class' => FormattedDisplay::class,
				'calls' => [
					['color', '#111', 'getColor'],
					['font', 'monospace', 'getFont'],
					['italic', false, 'getItalic'],
					['bold', true, 'getBold'],
					['prefix', '$', 'getPrefix'],
					['suffix', ' USD', 'getSuffix'],
					['background', '#fafafa', 'getBackground'],
					['icon', 'attach_money', 'getIcon'],
				],
			],
			'formatted_json' => [
				'class' => FormattedJSONDisplay::class,
				'calls' => [['template', '{{name}}', 'getTemplate']],
			],
			'icon' => [
				'class' => IconDisplay::class,
				'calls' => [
					['filled', true, 'isFilled'],
					['color', '#336699', 'getColor'],
				],
			],
			'image' => [
				'class' => ImageDisplay::class,
				'calls' => [['displayAsCircle', true, 'shouldDisplayAsCircle']],
			],
			'labels' => [
				'class' => LabelsDisplay::class,
				'calls' => [['formatEachLabel', false, 'isFormatEachLabel']],
			],
			'related' => [
				'class' => RelatedDisplay::class,
				'calls' => [['template', '{{title}}', 'getTemplate']],
			],
		];

		$definitions = new Definitions();
		$widgets = $definitions->collection('widgets');

		foreach ($specs as $field => $spec) {
			$ui = $widgets->field($field, 'string')->extend(UiPlugin::class);
			$display = $ui->display($spec['class']);
			self::assertSame($ui, $display->end());

			foreach ($spec['defaults'] ?? [] as [$getter, $expected]) {
				self::assertSame($expected, $display->{$getter}(), "{$spec['class']}::{$getter}");
			}

			foreach ($spec['calls'] as [$setter, $value]) {
				$display->{$setter}($value);
			}
		}

		$payload = $definitions->build()->toArray();
		self::assertPlainData($payload);

		$restored = Registry::fromArray($payload)->getCollection('widgets');
		self::assertNotNull($restored);

		foreach ($specs as $field => $spec) {
			$ui = $restored->getField($field)?->getPlugin(UiPlugin::class);
			self::assertNotNull($ui);
			$display = $ui->getDisplay();
			self::assertInstanceOf($spec['class'], $display);
			self::assertInstanceOf(DisplayInterface::class, $display);
			self::assertSame($ui, $display->end());

			foreach ($spec['calls'] as [$setter, $value, $getter]) {
				self::assertSame($value, $display->{$getter}(), "{$spec['class']}::{$getter}");
			}
		}

		$first = $restored->getField('raw')?->getPlugin(UiPlugin::class)?->getDisplay();
		self::assertInstanceOf(RawDisplay::class, $first);
		$this->expectException(SealedDefinitionException::class);
		$first->type('text');
	}

	public function testAllWidgetsRoundTripDefaultsAndFluentOptions(): void
	{
		/** @var array<string, array{class: class-string<AbstractWidget>, calls: list<array{0: string, 1: mixed, 2: string}>, defaults?: list<array{0: string, 1: mixed}>}> $specs */
		$specs = [
			'autocomplete' => [
				'class' => Autocomplete::class,
				'calls' => [
					['placeholder', 'Search...', 'getPlaceholder'],
					['trigger', 'debounce', 'getTrigger'],
					['rate', 250, 'getRate'],
					['url', '/api/search', 'getUrl'],
					['textPath', 'label', 'getTextPath'],
					['valuePath', 'id', 'getValuePath'],
					['resultPath', 'items', 'getResultPath'],
				],
			],
			'code' => [
				'class' => Code::class,
				'calls' => [
					['language', 'sql', 'getLanguage'],
					['wrapping', true, 'isWrapping'],
					['showLineNumbers', true, 'shouldShowLineNumbers'],
					['limit', 5000, 'getLimit'],
					['template', '{{value}}', 'getTemplate'],
				],
			],
			'color' => [
				'class' => Color::class,
				'calls' => [
					['presets', ['#000000', '#ffffff'], 'getPresets'],
					['opacity', true, 'getOpacity'],
				],
			],
			'datetime' => [
				'class' => Datetime::class,
				'calls' => [
					['use24hFormat', true, 'is24hFormat'],
					['includeSeconds', true, 'hasSeconds'],
				],
			],
			'dropdown' => [
				'class' => Dropdown::class,
				'calls' => [
					['choices', ['a' => 'Alpha'], 'getChoices'],
					['allowOther', false, 'isAllowOther'],
					['allowNone', false, 'isAllowNone'],
					['placeholder', 'Pick', 'getPlaceholder'],
					['icon', 'list', 'getIcon'],
				],
			],
			'dropdown_multiple' => [
				'class' => DropdownMultiple::class,
				'calls' => [
					['choices', ['x' => 'X'], 'getChoices'],
					['allowOther', false, 'isAllowOther'],
					['allowNone', false, 'isAllowNone'],
					['placeholder', 'Pick many', 'getPlaceholder'],
					['icon', 'checklist', 'getIcon'],
				],
			],
			'file' => [
				'class' => File::class,
				'calls' => [['rootFolder', '/uploads/files', 'getRootFolder']],
			],
			'icon' => [
				'class' => Icon::class,
				'defaults' => [['getOptions', []]],
				'calls' => [],
			],
			'image' => [
				'class' => Image::class,
				'calls' => [['rootFolder', '/uploads/images', 'getRootFolder']],
			],
			'm2m' => [
				'class' => ManyToMany::class,
				'calls' => [
					['allowDuplication', true, 'isAllowDuplication'],
					['showLink', true, 'shouldShowLink'],
					['allowCreation', true, 'isAllowCreation'],
					['allowSelection', true, 'isAllowSelection'],
					['allowSearch', true, 'isAllowSearch'],
					['itemsPerPage', 25, 'getItemsPerPage'],
					['type', 'table', 'getType'],
					['template', '{{name}}', 'getTemplate'],
					['columns', ['id', 'name'], 'getColumns'],
				],
			],
			'm2o' => [
				'class' => ManyToOne::class,
				'calls' => [
					['template', '{{email}}', 'getTemplate'],
					['allowCreation', true, 'isAllowCreation'],
					['allowSelection', true, 'isAllowSelection'],
				],
			],
			'map' => [
				'class' => Map::class,
				'calls' => [['defaultView', 'satellite', 'getDefaultView']],
			],
			'markdown' => [
				'class' => Markdown::class,
				'calls' => [
					['toolbar', ['bold', 'italic'], 'getToolbar'],
					['folder', '/md', 'getFolder'],
					['limit', 10000, 'getLimit'],
					['view', 'preview', 'getView'],
					['customSyntax', [['name' => 'note', 'prefix' => ':::']], 'getCustomSyntax'],
				],
			],
			'o2m' => [
				'class' => OneToMany::class,
				'calls' => [
					['allowDuplication', true, 'isAllowDuplication'],
					['showLink', true, 'shouldShowLink'],
					['allowCreation', true, 'isAllowCreation'],
					['allowSelection', true, 'isAllowSelection'],
					['allowSearch', true, 'isAllowSearch'],
					['itemsPerPage', 30, 'getItemsPerPage'],
					['type', 'table', 'getType'],
					['template', '{{title}}', 'getTemplate'],
					['columns', ['title'], 'getColumns'],
				],
			],
			'repeater' => [
				'class' => Repeater::class,
				'calls' => [
					['template', '{{item}}', 'getTemplate'],
					['createNewLabel', 'Add row', 'getCreateNewLabel'],
				],
			],
			'tags' => [
				'class' => Tags::class,
				'calls' => [
					['whitespace', Tags::WHITESPACE_REPLACE_WITH_HYPHEN, 'getWhitespace'],
					['capitalization', Tags::CAPITALIZATION_CONVERT_LOWERCASE, 'getCapitalization'],
					['allowOther', true, 'isAllowOther'],
					['az', true, 'isAZ'],
					['presetTags', ['php', 'sql'], 'getPresetTags'],
					['placeholder', 'Add tag', 'getPlaceholder'],
				],
			],
			'textarea' => [
				'class' => Textarea::class,
				'calls' => [
					['placeholder', 'Enter text', 'getPlaceholder'],
					['trim', true, 'getTrim'],
					['limit', 400, 'getLimit'],
				],
			],
			'toggle' => [
				'class' => Toggle::class,
				'calls' => [
					['label', 'Active', 'getLabel'],
					['iconOn', 'check', 'getIconOn'],
					['iconOff', 'x', 'getIconOff'],
					['colorOn', 'green', 'getColorOn'],
					['colorOff', 'red', 'getColorOff'],
				],
			],
			'tree' => [
				'class' => Tree::class,
				'calls' => [
					['template', '{{node}}', 'getTemplate'],
					['allowCreation', true, 'isAllowCreation'],
					['allowSelection', true, 'isAllowSelection'],
				],
			],
			'wysiwyg' => [
				'class' => Wysiwyg::class,
				'defaults' => [['getFolder', 'root']],
				'calls' => [
					['toolbar', ['h1', 'link'], 'getToolbar'],
					['folder', '/media', 'getFolder'],
					['limit', 8000, 'getLimit'],
				],
			],
		];

		$definitions = new Definitions();
		$editors = $definitions->collection('editors');

		foreach ($specs as $field => $spec) {
			$ui = $editors->field($field, 'string')->extend(UiPlugin::class);
			$widget = $ui->widget($spec['class']);
			self::assertSame($ui, $widget->end());

			foreach ($spec['defaults'] ?? [] as [$getter, $expected]) {
				self::assertSame($expected, $widget->{$getter}(), "{$spec['class']}::{$getter}");
			}

			foreach ($spec['calls'] as [$setter, $value]) {
				$widget->{$setter}($value);
			}
		}

		$payload = $definitions->build()->toArray();
		self::assertPlainData($payload);

		$restored = Registry::fromArray($payload)->getCollection('editors');
		self::assertNotNull($restored);

		foreach ($specs as $field => $spec) {
			$ui = $restored->getField($field)?->getPlugin(UiPlugin::class);
			self::assertNotNull($ui);
			$widget = $ui->getWidget();
			self::assertInstanceOf($spec['class'], $widget);
			self::assertInstanceOf(WidgetInterface::class, $widget);
			self::assertSame($ui, $widget->end());

			foreach ($spec['calls'] as [$setter, $value, $getter]) {
				self::assertSame($value, $widget->{$getter}(), "{$spec['class']}::{$getter}");
			}
		}

		$textarea = $restored->getField('textarea')?->getPlugin(UiPlugin::class)?->getWidget();
		self::assertInstanceOf(Textarea::class, $textarea);
		$this->expectException(SealedDefinitionException::class);
		$textarea->limit(100);
	}

	public function testWidgetOptionsPreserveFalsyValuesOmitNullAndRejectInvalidUpdatesAtomically(): void
	{
		$definitions = new Definitions();
		$ui = $definitions->collection('items')->field('meta', 'string')->extend(UiPlugin::class);

		$formatted = $ui->display(FormattedDisplay::class)
			->type('badge')
			->italic(false)
			->prefix('')
			->color(null);
		self::assertSame(['italic' => false, 'prefix' => ''], $formatted->getOptions());

		$dropdown = $ui->widget(Dropdown::class)->setOptions([
			'choices' => [],
			'allow_other' => false,
			'allow_none' => false,
			'placeholder' => null,
		]);
		self::assertSame(['choices' => [], 'allow_other' => false, 'allow_none' => false], $dropdown->getOptions());

		$textarea = $definitions->collection('items')
			->field('body', 'text')
			->extend(UiPlugin::class)
			->widget(Textarea::class)
			->setOptions(['trim' => false, 'limit' => 0, 'placeholder' => '']);
		self::assertSame(['trim' => false, 'placeholder' => '', 'limit' => 0], $textarea->getOptions());

		try {
			$textarea->setOptions(['limit' => 999, 'not_a_real_option' => true]);
			self::fail('Expected unknown option to throw.');
		} catch (InvalidArgumentException) {
		}
		self::assertSame(0, $textarea->getLimit());

		try {
			$textarea->setOptions(['limit' => 999, 'trim' => 'yes']);
			self::fail('Expected wrong option type to throw.');
		} catch (InvalidDefinitionDataException) {
		}
		self::assertSame(0, $textarea->getLimit());

		try {
			$dropdown->setOptions(['allow_other' => true, 'choices' => ['bad' => new stdClass()]]);
			self::fail('Expected non-plain option value to throw.');
		} catch (InvalidDefinitionDataException) {
		}
		self::assertFalse($dropdown->isAllowOther());
	}
}
