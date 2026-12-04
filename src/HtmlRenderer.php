<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat;

use Closure;
use Laravel\Converse\Drivers\PlaceholderTokens;

/**
 * Converts Markdown into the small HTML subset Google Chat card text widgets understand.
 *
 * @see https://developers.google.com/workspace/chat/format-messages#card-formatting
 */
class HtmlRenderer
{
    protected const string CODE = '/`([^`\n]+)`/';

    protected const string LINK = '/!?\[([^\]]*)]\(([^)\s]+)(?:\s+"[^"]*")?\)/';

    protected const string UNDERSCORE_BOLD = '/(?<!\w)__(.+?)__(?!\w)/s';

    protected const string ASTERISK_ITALIC = '/(?<!\*)\*([^*\n]+)\*(?!\*)/';

    protected const string UNDERSCORE_ITALIC = '/(?<!\w)_([^_\n]+)_(?!\w)/';

    public static function render(string $markdown): string
    {
        return static::inline(PlaceholderTokens::strip($markdown));
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
    }

    public static function link(string $url, string $label): string
    {
        return '<a href="'.static::escape($url).'">'.static::escape($label === '' ? $url : $label).'</a>';
    }

    protected static function inline(string $markdown): string
    {
        return PlaceholderTokens::protect($markdown, [
            PlaceholderTokens::FENCE => fn (array $match): string => static::lines(static::escape($match[3])),
            static::CODE => fn (array $match): string => static::escape($match[1]),
            static::LINK => fn (array $match): string => static::link($match[2], $match[1]),
            PlaceholderTokens::BOLD => static::wrap('b'),
            static::UNDERSCORE_BOLD => static::wrap('b'),
            PlaceholderTokens::STRIKE => static::wrap('s'),
            static::ASTERISK_ITALIC => static::wrap('i'),
            static::UNDERSCORE_ITALIC => static::wrap('i'),
        ], fn (string $text): string => static::lines(static::escape($text)));
    }

    protected static function lines(string $text): string
    {
        return str_replace(["\r\n", "\n"], '<br>', $text);
    }

    /**
     * @return Closure(array<int|string, string>): string
     */
    protected static function wrap(string $tag): Closure
    {
        return fn (array $match): string => "<{$tag}>".static::inline($match[1])."</{$tag}>";
    }
}
