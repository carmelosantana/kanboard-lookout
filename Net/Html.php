<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Net;

/** The small pieces of a public page. Times are printed in UTC, and public.js turns them into the reader's own. */
final class Html
{
    private const ICONS = [
        'ok' => 'm6 12 4 4 8-8', 'down' => 'M12 5v8m0 5v.1', 'unknown' => 'M8 9a4 4 0 1 1 6 3.45q-2 1-2 2.5M12 18v.2', 'planned' => 'M3 6h18v15H3zM7 3v5m10-5v5M3 11h18',
        'feed' => 'M4 4a16 16 0 0 1 16 16M4 10a10 10 0 0 1 10 10M5 18.5v.1', 'next' => 'M3 12h17m-7-7 7 7-7 7', 'back' => 'M21 12H4m7-7-7 7 7 7', 'clock' => 'M21.5 12a9.5 9.5 0 1 1-19 0 9.5 9.5 0 1 1 19 0M12 6v6l4 2',
        'people' => 'M12 8a3 3 0 1 1-6 0 3 3 0 1 1 6 0M2 20v-1a7 6 0 0 1 14 0v1M16 5a3 3 0 0 1 0 6m2 3q4 1 4 6',
    ];
    /** How a time is written, and what public.js calls it. */
    private const FORMATS = ['time' => 'H:i', 'day' => 'D j M', 'date' => 'j M Y', 'full' => 'j M Y, H:i'];

    public static function h(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Text a person wrote: its line breaks stay. */
    public static function text(string $text): string
    {
        return nl2br(self::h($text), false);
    }

    /** An address that breaks after a slash when the line is too short. Copied, it is still itself. */
    public static function address(string $url): string
    {
        return preg_replace('~(?<!/)/(?!/)~', '/<wbr>', self::h($url));
    }

    /** `short` is the time alone today and with its day on any other. */
    public static function time(string $at, string $form = 'short', ?string $now = null, bool $zone = false): string
    {
        $time = strtotime($at);
        $format = $form === 'short' ? (gmdate('Ymd', $time) === gmdate('Ymd', strtotime((string) $now)) ? 'H:i' : 'j M, H:i') : self::FORMATS[$form];

        return '<time datetime="' . self::h($at) . '" data-form="' . $form . '">' . gmdate($format, $time) . '</time>' . ($zone ? '<span data-zone> UTC</span>' : '');
    }

    /** From and to, without saying the same day twice. */
    public static function range(string $from, string $to): string
    {
        $same = substr($from, 0, 10) === substr($to, 0, 10);

        return '<span data-range>' . self::time($from, 'full') . ' – ' . self::time($to, $same ? 'time' : 'full') . '</span><span data-zone> UTC</span>';
    }

    public static function icon(string $name): string
    {
        return '<svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="' . self::ICONS[$name] . '"/></svg>';
    }

    /** A state is a shape and a word, never a colour alone. */
    public static function tag(string $state, string $words): string
    {
        return '<span class="up-tag ' . $state . '">' . self::icon($state === 'new' ? 'unknown' : $state) . self::h($words) . '</span>';
    }
}
