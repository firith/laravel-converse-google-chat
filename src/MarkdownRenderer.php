<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat;

use Closure;
use Laravel\Converse\Drivers\PlaceholderTokens;

/**
 * Converts CommonMark-style Markdown into Google Chat's text message syntax.
 *
 * @see https://developers.google.com/workspace/chat/format-messages
 */
class MarkdownRenderer
{
    protected const string CODE = '/`([^`\n]+)`/';

    protected const string LINK = '/!?\[([^\]]*)]\(([^)\s]+)(?:\s+"[^"]*")?\)/';

    protected const string HEADING = '/^#{1,6}[ \t]+(.+?)[ \t]*#*[ \t]*$/m';

    protected const string BULLET = '/^([ \t]*)[*+][ \t]+/m';

    protected const string UNDERSCORE_BOLD = '/(?<!\w)__(.+?)__(?!\w)/s';

    protected const string ASTERISK_ITALIC = '/(?<!\*)\*([^*\n]+)\*(?!\*)/';

    public static function render(string $markdown): string
    {
        return static::inline(PlaceholderTokens::strip($markdown));
    }

    protected static function inline(string $markdown): string
    {
        return PlaceholderTokens::protect($markdown, [
            PlaceholderTokens::FENCE => fn (array $match): string => "```\n".$match[3]."\n```",
            static::CODE => fn (array $match): string => '`'.$match[1].'`',
            static::LINK => fn (array $match): string => static::link($match[2], $match[1]),
            static::HEADING => static::wrap('*'),
            static::BULLET => fn (array $match): string => $match[1].'- ',
            PlaceholderTokens::BOLD => static::wrap('*'),
            static::UNDERSCORE_BOLD => static::wrap('*'),
            PlaceholderTokens::STRIKE => static::wrap('~'),
            static::ASTERISK_ITALIC => static::wrap('_'),
        ], fn (string $text): string => $text);
    }

    public static function link(string $url, string $label = ''): string
    {
        $label = trim(str_replace(['|', '<', '>'], ' ', $label));

        return $label === '' || $label === $url ? $url : '<'.$url.'|'.$label.'>';
    }

    /**
     * @return Closure(array<int|string, string>): string
     */
    protected static function wrap(string $marker): Closure
    {
        return fn (array $match): string => $marker.static::inline($match[1]).$marker;
    }
}
