<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat;

use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardRenderer as CardRendererContract;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Enums\ButtonStyle;
use Laravel\Converse\Routing\CallbackRegistry;
use stdClass;

/**
 * Renders Converse cards as Google Chat "cardsV2" messages.
 *
 * Every interactive widget carries the Converse action ID and value as action parameters, so clicks can be
 * mapped back to an Action event for both classic Chat apps and Google Workspace add-ons.
 *
 * @implements CardRendererContract<array<int, array<string, mixed>>>
 * @implements ActionRenderer<array<string, mixed>>
 */
class CardRenderer implements ActionRenderer, CardRendererContract
{
    public const string PLATFORM = 'google-chat';

    public const string ACTION_PARAMETER = 'converse_action';

    public const string VALUE_PARAMETER = 'converse_value';

    protected const string CARD_ID = 'converse';

    /** @var array<string, float> */
    protected const array DANGER_COLOR = ['red' => 0.85, 'green' => 0.19, 'blue' => 0.15, 'alpha' => 1.0];

    /**
     * @param  string|null  $actionFunction  The function every action invokes; add-ons need their endpoint URL here.
     */
    public function __construct(protected ?string $actionFunction = null) {}

    /**
     * Render a card into the fields of a Google Chat message resource.
     *
     * @return array<string, mixed>
     */
    public static function render(Card $card, ?string $actionFunction = null): array
    {
        $card = Container::getInstance()->make(CallbackRegistry::class)->prepare($card, static::PLATFORM);

        if (is_array($raw = $card->raw()[static::PLATFORM] ?? null)) {
            return $raw;
        }

        $renderer = new self($actionFunction);

        return [
            'fallbackText' => $card->fallbackText(),
            'cardsV2' => [[
                'cardId' => static::CARD_ID,
                'card' => array_filter([
                    'header' => $renderer->header($card),
                    'sections' => $renderer->sections($card->children()),
                ]),
            ]],
        ];
    }

    /**
     * @return array<string, string>|null
     */
    protected function header(Card $card): ?array
    {
        if ($card->title() === null && $card->subtitle() === null) {
            return null;
        }

        return array_filter([
            'title' => $card->title() ?? '',
            'subtitle' => $card->subtitle(),
        ], fn (?string $value): bool => $value !== null);
    }

    /**
     * Group the card's elements into sections; every Converse Section becomes its own Chat section.
     *
     * @param  Collection<int, CardElement>  $elements
     * @return array<int, array<string, mixed>>
     */
    protected function sections(Collection $elements): array
    {
        $sections = [];
        $widgets = [];

        foreach ($elements as $element) {
            if ($element instanceof Section) {
                if ($widgets !== []) {
                    $sections[] = ['widgets' => $widgets];
                    $widgets = [];
                }

                $sections[] = ['widgets' => $element->renderWith($this)];

                continue;
            }

            array_push($widgets, ...$element->renderWith($this));
        }

        if ($widgets !== []) {
            $sections[] = ['widgets' => $widgets];
        }

        return array_values(array_filter($sections, fn (array $section): bool => $section['widgets'] !== []));
    }

    /** @return array<int, array<string, mixed>> */
    public function renderText(Text $text): array
    {
        return [['textParagraph' => ['text' => $text->isRaw() ? $text->text() : HtmlRenderer::render($text->text())]]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderImage(Image $image): array
    {
        return [['image' => array_filter(['imageUrl' => $image->url(), 'altText' => $image->alt()])]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderDivider(Divider $divider): array
    {
        return [['divider' => new stdClass]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderLink(Link $link): array
    {
        return [['textParagraph' => ['text' => HtmlRenderer::link($link->url(), $link->label())]]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderFields(Fields $fields): array
    {
        return $fields->children()
            ->map(fn (Field $field): array => ['decoratedText' => [
                'topLabel' => $field->label(),
                'text' => HtmlRenderer::render($field->value()),
                'wrapText' => true,
            ]])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    public function renderTable(Table $table): array
    {
        $lines = collect([
            '<b>'.collect($table->headers())->map(HtmlRenderer::escape(...))->implode(' | ').'</b>',
            ...$table->rows()->map(fn (array $row): string => collect($row)->map(HtmlRenderer::escape(...))->implode(' | ')),
        ]);

        if ($table->caption() !== null) {
            $lines->prepend('<i>'.HtmlRenderer::escape($table->caption()).'</i>');
        }

        return [['textParagraph' => ['text' => $lines->implode('<br>')]]];
    }

    /** @return array<int, array<string, mixed>> */
    public function renderSection(Section $section): array
    {
        return $section->children()
            ->flatMap(fn (CardElement $element): array => $element->renderWith($this))
            ->values()
            ->all();
    }

    /**
     * Buttons share one button list, while menus become their own selection inputs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function renderActions(Actions $actions): array
    {
        $widgets = [];
        $buttons = [];

        foreach ($actions->children() as $action) {
            $rendered = $action->renderWith($this);

            if ($this->isButton($action)) {
                $buttons[] = $rendered;

                continue;
            }

            if ($buttons !== []) {
                $widgets[] = ['buttonList' => ['buttons' => $buttons]];
                $buttons = [];
            }

            $widgets[] = $rendered;
        }

        if ($buttons !== []) {
            $widgets[] = ['buttonList' => ['buttons' => $buttons]];
        }

        return $widgets;
    }

    protected function isButton(ActionElement $action): bool
    {
        return $action instanceof Button || $action instanceof LinkButton;
    }

    /** @return array<string, mixed> */
    public function renderButton(Button $button): array
    {
        return [
            'text' => $button->label(),
            'onClick' => ['action' => $this->action($button->id(), $button->value())],
            ...match ($button->style()) {
                ButtonStyle::Primary => ['type' => 'FILLED'],
                ButtonStyle::Danger => ['type' => 'FILLED', 'color' => static::DANGER_COLOR],
                default => [],
            },
        ];
    }

    /** @return array<string, mixed> */
    public function renderLinkButton(LinkButton $button): array
    {
        return ['text' => $button->label(), 'onClick' => ['openLink' => ['url' => $button->url()]]];
    }

    /** @return array<string, mixed> */
    public function renderSelect(Select $select): array
    {
        return $this->selection($select, 'DROPDOWN');
    }

    /** @return array<string, mixed> */
    public function renderRadioSelect(RadioSelect $select): array
    {
        return $this->selection($select, 'RADIO_BUTTON');
    }

    /** @return array<string, mixed> */
    protected function selection(Select $select, string $type): array
    {
        return ['selectionInput' => array_filter([
            'name' => $select->id(),
            'label' => $select->label() ?? $select->placeholder(),
            'type' => $type,
            'items' => $select->options()
                ->map(fn (Option $option): array => ['text' => $option->label(), 'value' => $option->value(), 'selected' => false])
                ->values()
                ->all(),
            'onChangeAction' => $this->action($select->id()),
        ], fn (mixed $value): bool => $value !== null)];
    }

    /**
     * @return array{function: string, parameters: array<int, array{key: string, value: string}>}
     */
    protected function action(string $id, ?string $value = null): array
    {
        $parameters = [['key' => static::ACTION_PARAMETER, 'value' => $id]];

        if ($value !== null) {
            $parameters[] = ['key' => static::VALUE_PARAMETER, 'value' => $value];
        }

        return ['function' => $this->actionFunction ?? $id, 'parameters' => $parameters];
    }
}
