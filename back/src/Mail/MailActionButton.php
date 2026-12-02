<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Mail;

/** Only Mails generates button styles, never the editable source. */
final class MailActionButton
{
    public const DEFAULT_ACCENT = '#333333';

    public static function style(?string $accent): string
    {
        $accent = $accent !== null && preg_match('/^#[0-9a-fA-F]{6}$/D', $accent)
            ? strtoupper($accent) : self::DEFAULT_ACCENT;
        $channels = array_map(static function (string $hex): float {
            $value = hexdec($hex) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($accent, 1), 2));
        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        $foreground = $luminance > 0.179 ? '#000000' : '#FFFFFF';

        // Border-based spacing supplements inline-block padding in legacy mail clients.
        return 'display:inline-block;background-color:'.$accent.';color:'.$foreground
            .';border:10px solid '.$accent.';border-left-width:18px;border-right-width:18px'
            .';border-radius:4px;text-decoration:none;font-weight:bold;line-height:1.4';
    }
}
