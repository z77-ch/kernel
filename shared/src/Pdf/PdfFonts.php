<?php

namespace Z77\Shared\Pdf;

use Z77\Core\DI;

/**
 * The project's own fonts for its PDFs — read from `pdfConfig` `fonts`, checked, and handed to
 * {@see PdfDocument} by ROLE (PDF-FONT-002).
 *
 * A role says what the text is for, never how heavy the font is: `text` stands behind
 * `font('')`, `strong` behind `font('B')`, and a project may put any file behind either (a Light
 * and a Medium). Nothing is inferred from a font's weight or name.
 *
 * The files are what `vendor/bin/z77-pdf-font` ({@see PdfFontConverter}) writes — the writer's
 * definition (`<name>.json`, with the list of cp1252 characters the font lacks) and the embedded
 * font (`<name>.z`) — in `res/pdf-fonts/` of a source path of `Z77\Shared`, the project's
 * override first. EVERY configured entry is checked when a document is created, so a broken one
 * shows on the first PDF and not on the first page that uses it.
 *
 * @internal package use only — consumers draw through {@see PdfDocument}.
 */
final class PdfFonts
{
    public const TEXT          = 'text';
    public const STRONG        = 'strong';
    public const TEXT_ITALIC   = 'textItalic';
    public const STRONG_ITALIC = 'strongItalic';
    public const ACCENT        = 'accent';
    public const MONO          = 'mono';

    /** Below a source path of `Z77\Shared` — not below its public assets. */
    public const DIR = 'res/pdf-fonts';

    private const CONFIG_NAME = 'Config/pdfConfig';
    private const NAMESPACE   = 'Z77\\Shared';

    /** Role => the role that stands in when it is not configured; null = required. */
    private const ROLES = [
        self::TEXT          => null,
        self::STRONG        => null,
        self::TEXT_ITALIC   => self::TEXT,
        self::STRONG_ITALIC => self::STRONG,
        self::ACCENT        => self::TEXT,
        self::MONO          => self::TEXT,
    ];

    /** @param array<string, string> $files configured role => absolute path of its definition */
    private function __construct(private readonly array $files) {}

    /**
     * The installation's fonts; null = none configured (Helvetica). Also null where no
     * ConfigManager is registered: a script that boots nothing belongs to no project.
     *
     * @throws \RuntimeException an entry is wrong — the message names its key and file
     */
    public static function fromConfig(): ?self
    {
        if (!DI::getInstance()->has('ConfigManager')) {
            return null;
        }
        $fonts = DI::getConfigManager()->getArrayConfig(self::CONFIG_NAME, self::NAMESPACE, throwError: false)->get('fonts', []);
        if ($fonts === [] || $fonts === null) {
            return null;
        }
        if (!is_array($fonts)) {
            throw new \RuntimeException("pdfConfig 'fonts' must be a list of role => font name");
        }
        $unknown = array_diff(array_keys($fonts), array_keys(self::ROLES));
        if ($unknown !== []) {
            throw new \RuntimeException("pdfConfig 'fonts': unknown key '" . implode("', '", $unknown) . "' — the keys are roles, not weights: " . implode(', ', array_keys(self::ROLES)));
        }
        $files = [];
        foreach (self::ROLES as $role => $fallback) {
            $name = $fonts[$role] ?? null;
            if ($name === null && $fallback !== null) {
                continue;
            }
            if (!is_string($name) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1) {
                throw new \RuntimeException("pdfConfig 'fonts.{$role}' " . ($name === null ? "is missing — '" . self::TEXT . "' and '" . self::STRONG . "' are both required once a font is set" : 'must be the name of a font definition, without path and extension'));
            }
            $files[$role] = self::locate($role, $name);
        }

        return new self($files);
    }

    /** The definition behind $role, its fallback when the project has none of its own. */
    public function fileOf(string $role): string
    {
        return $this->files[$role] ?? $this->files[self::ROLES[$role] ?? self::TEXT];
    }

    private static function locate(string $role, string $name): string
    {
        $tried = [];
        foreach (DI::getFileFinder()->getBasePaths(self::NAMESPACE, 'sourcePaths') as $base) {
            $path = rtrim($base, '/') . '/' . self::DIR . "/{$name}.json";
            if (is_file($path)) {
                self::assertUsable($role, $path);

                return $path;
            }
            $tried[] = $path;
        }

        throw new \RuntimeException("pdfConfig 'fonts.{$role}': font definition '{$name}.json' not found — looked for " . implode(', ', $tried));
    }

    private static function assertUsable(string $role, string $path): void
    {
        $refuse = static fn(string $why): \RuntimeException => new \RuntimeException("pdfConfig 'fonts.{$role}': {$path} {$why}");
        $font   = json_decode((string) file_get_contents($path), true);
        if (!is_array($font) || ($font['type'] ?? null) !== 'TrueType' || !is_string($font['name'] ?? null) || !is_array($font['desc'] ?? null)
            || !is_int($font['originalsize'] ?? null) || !is_array($font['cw'] ?? null) || count($font['cw']) !== 256) {
            throw $refuse('is no definition of an embedded TrueType font — make it with vendor/bin/z77-pdf-font');
        }
        if (strtolower((string) ($font['enc'] ?? '')) !== 'cp1252' || isset($font['diff'])) {
            throw $refuse("is encoded as '" . ($font['enc'] ?? '?') . "', the PDFs need cp1252 — make it with vendor/bin/z77-pdf-font");
        }
        if (!is_array($font['missing'] ?? null)) {
            throw $refuse('does not say which characters the font lacks — make it with vendor/bin/z77-pdf-font');
        }
        $file = $font['file'] ?? null;
        if (!is_string($file) || $file === '' || basename($file) !== $file || !is_file(dirname($path) . '/' . $file) || filesize(dirname($path) . '/' . $file) === 0) {
            throw $refuse('names the font file ' . (is_string($file) && $file !== '' ? "'{$file}'" : '(none)') . ', which is not beside it');
        }
    }
}
