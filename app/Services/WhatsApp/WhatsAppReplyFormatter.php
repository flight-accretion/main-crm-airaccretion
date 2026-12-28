<?php

namespace App\Services\WhatsApp;

/**
 * Converts the Markdown the AI sometimes writes into WhatsApp formatting.
 * Used only for Sales AI-generated customer replies (normal replies,
 * inactivity follow-ups and availability rewrites, and so the body text of a
 * catalog message). Human messages, templates, Lead Scoring, Review AI and
 * Operations WhatsApp never pass through it.
 *
 * Only formatting characters change. URLs, {{...}} tokens and code spans are
 * set aside before any rule runs and restored byte for byte; letters, digits,
 * prices and product names are never rewritten.
 */
class WhatsAppReplyFormatter
{
    private const OPEN = "\u{E000}";
    private const CLOSE = "\u{E001}";

    public static function enabled(): bool
    {
        return (bool) config('whatcrm.ai_reply_formatting_enabled', true);
    }

    public static function normalize(string $text): string
    {
        if (trim($text) === '' || str_contains($text, self::OPEN) || str_contains($text, self::CLOSE)) {
            return $text;
        }

        $protected = [];
        $protect = function (string $value) use (&$protected): string {
            $key = self::OPEN.count($protected).self::CLOSE;
            $protected[$key] = $value;

            return $key;
        };

        // Markdown links keep their label and their exact URL.
        $text = (string) preg_replace_callback('~\[([^\[\]\n]{1,200})\]\((https?://[^\s()]+)\)~u', function (array $m) use ($protect) {
            $label = trim($m[1]);

            return ($label === '' || $label === $m[2] ? '' : $label.': ').$protect($m[2]);
        }, $text);

        // URLs, {{tokens}} and code spans are never touched.
        $text = (string) preg_replace_callback(
            '~```.*?```|`[^`\n]+`|\{\{[^{}]*\}\}|https?://[^\s<>"]+|www\.[^\s<>"]+~su',
            fn (array $m) => $protect($m[0]),
            $text
        );

        $lines = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            // Horizontal rules carry no meaning in WhatsApp.
            if (preg_match('/^\s*(?:[-*_]\s*){3,}$/u', $line) === 1) {
                continue;
            }

            // A heading becomes one bold line.
            if (preg_match('/^\s{0,3}#{1,6}\s+(.+?)\s*#*\s*$/u', $line, $m) === 1) {
                $heading = trim((string) preg_replace('/\*+|(?<![\p{L}\p{N}])__|__(?![\p{L}\p{N}])/u', '', $m[1]));
                $line = $heading === '' ? '' : '*'.$heading.'*';
            }

            // "* item" and "+ item" bullets become WhatsApp "- item" lists.
            $lines[] = (string) preg_replace('/^(\s*)[*+]\s+/u', '$1- ', $line);
        }

        $text = implode("\n", $lines);

        // Bold: ***x***, **x** and __x__ become *x*; ~~x~~ becomes ~x~.
        $text = (string) preg_replace('/\*{3}(?=\S)(.+?)(?<=\S)\*{3}/u', '*$1*', $text);
        $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '*$1*', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}_])__(?=\S)(.+?)(?<=\S)__(?![\p{L}\p{N}_])/u', '*$1*', $text);
        $text = (string) preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/u', '~$1~', $text);

        // Unpaired Markdown bold markers left over are removed.
        $text = (string) preg_replace('/\*{2,}/u', '', $text);

        $text = (string) preg_replace("/\n{3,}/u", "\n\n", $text);
        $text = trim(strtr($text, $protected));

        return $text === '' ? trim(strtr(implode("\n", $lines), $protected)) : $text;
    }
}
