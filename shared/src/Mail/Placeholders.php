<?php

namespace Z77\Shared\Mail;

/**
 * The `{name}` PLACEHOLDERS of a mail text, filled with one recipient's values — the one replacement
 * for the document mails ({@see EmailService::documentMail()}) and the newsletter (ADR-062, «The
 * seams» › Placeholders). Built once per recipient from name => value; every form below replaces in
 * ONE pass and knows only the names it was given:
 *
 *   - a `{name}` without a value stays as written — visible, not silently dropped;
 *   - {@see text()}: plain text, values as given; a LINE that holds nothing but placeholders which
 *     all resolved to '' is dropped (2026-10-23, `{anzeigename}` on its own line under the greeting);
 *   - {@see html()}: the same pass, every value HTML-escaped — a value is data, never markup;
 *   - {@see subject()}: one line — line breaks in a value flattened to one space, the result trimmed
 *     (the subject, and the fact line of a document mail);
 *   - {@see names()}: the names a text uses.
 *
 * A placeholder in a text is a name of letters, digits, `_` and `-` in braces, matched
 * case-insensitively ({@see names()} and the line rule of {@see text()}); the values — and so the
 * known names — come from the caller's code (a module's placeholder list, a newsletter source),
 * never from the text.
 */
final class Placeholders
{
    /** One placeholder: its name in braces. */
    private const PLACEHOLDER = '\{[a-z0-9_-]+\}';

    /** @var array<string, string> `{name}` => value as given */
    private array $plain = [];

    /** @var array<string, string> `{name}` => value, HTML-escaped */
    private array $html = [];

    /** @var array<string, string> `{name}` => value on one line, trimmed */
    private array $line = [];

    /** @param array<string, string> $values placeholder name => value (data — never markup) */
    public function __construct(array $values)
    {
        foreach ($values as $name => $value) {
            $key   = '{' . $name . '}';
            $value = (string) $value;
            $this->plain[$key] = $value;
            $this->html[$key]  = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $this->line[$key]  = trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $value));
        }
    }

    /**
     * Plain text, the values as given. A line holding nothing but placeholders that all resolved to
     * '' is dropped; a line with text of its own stays, also when its placeholders came back empty.
     * Line breaks of the text come back as "\n" (a value's own line breaks stay as they are).
     */
    public function text(string $text): string
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $filled = $this->fill($line, $this->plain);
            $onlyPlaceholders = preg_match('/^\s*(' . self::PLACEHOLDER . '\s*)+$/i', $line) === 1;
            if ($onlyPlaceholders && trim($filled) === '' && $filled !== $line) {
                continue;
            }
            $lines[] = $filled;
        }

        return implode("\n", $lines);
    }

    /** HTML: every value escaped (ENT_QUOTES; invalid UTF-8 substituted, not blanked), the markup around it untouched. */
    public function html(string $html): string
    {
        return $this->fill($html, $this->html);
    }

    /** One line: each value with its line breaks flattened to one space and trimmed; the result trimmed. */
    public function subject(string $text): string
    {
        return trim($this->fill($text, $this->line));
    }

    /**
     * The placeholder names $text uses, each once, in order of appearance — known or not.
     *
     * @return list<string>
     */
    public static function names(string $text): array
    {
        preg_match_all('/' . self::PLACEHOLDER . '/i', $text, $found);

        return array_values(array_unique(array_map(static fn(string $placeholder): string => substr($placeholder, 1, -1), $found[0])));
    }

    /**
     * strtr() with an array replaces in ONE pass: the longest key at each position, and text a value
     * brought in is never looked at again — a value «{nummer}» stays «{nummer}», whatever the values
     * hold. Do not replace this with str_replace() or a loop, which would fill a value's placeholders.
     *
     * @param array<string, string> $map
     */
    private function fill(string $text, array $map): string
    {
        return strtr($text, $map);
    }
}
