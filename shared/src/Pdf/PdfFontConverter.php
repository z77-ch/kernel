<?php

namespace Z77\Shared\Pdf;

/**
 * Makes a TTF usable in the PDFs: the writer's font definition (`<name>.json`) and the embedded
 * font (`<name>.z`, reduced to the cp1252 characters) — the work of `bin/z77-pdf-font`, done
 * once on a developer's machine; nothing calls it while a PDF is drawn.
 *
 * The vendored FPDF tool (`vendored/fpdf/src/makefont`) does the conversion. It is a script that
 * prints, exits and writes into the current directory, so it runs as a process of its own in a
 * temporary directory. Added here: the checks before it, the output name, and `missing` — the
 * cp1252 codes the font has no character for, which {@see PdfDocument::enc()} replaces.
 */
final class PdfFontConverter
{
    private const TOOL = __DIR__ . '/../../../vendored/fpdf/src/makefont';

    /**
     * @param string $ttf  a TrueType font file (`.ttf`)
     * @param string $dir  an existing directory; files of the same name are replaced
     * @param string $name the name `pdfConfig` will use
     * @return array{definition: string, font: string, missing: list<string>} the paths written and the cp1252 characters the font lacks
     * @throws \InvalidArgumentException the font cannot be used
     * @throws \RuntimeException         the conversion or a write failed
     */
    public static function convert(string $ttf, string $dir, string $name): array
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("'{$name}' is no usable name — letters, digits, '.', '_' and '-'");
        }
        if (!is_dir($dir)) {
            throw new \InvalidArgumentException("The target directory {$dir} does not exist");
        }
        if (!is_file($ttf)) {
            throw new \InvalidArgumentException("Font file not found: {$ttf}");
        }
        if (!function_exists('gzcompress')) {
            throw new \RuntimeException('The PHP extension zlib is needed');
        }
        $missing = self::missingOf($ttf);

        $work = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/z77-pdf-font-' . bin2hex(random_bytes(6));
        if (!mkdir($work, 0700)) {
            throw new \RuntimeException("Cannot create {$work}");
        }
        try {
            if (!copy($ttf, "{$work}/{$name}.ttf")) {
                throw new \RuntimeException("Cannot read {$ttf}");
            }
            $process = proc_open(
                [PHP_BINARY, realpath(self::TOOL . '/makefont.php'), "{$name}.ttf", 'cp1252', 'true', 'true'],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                $work
            );
            if (!is_resource($process)) {
                throw new \RuntimeException('Cannot start PHP for the conversion');
            }
            $printed = trim((string) stream_get_contents($pipes[1]));
            fclose($pipes[1]);
            proc_close($process);

            // The tool answers exit code 0 on an error too — its files tell.
            $font       = is_file("{$work}/{$name}.z") ? (string) file_get_contents("{$work}/{$name}.z") : '';
            $definition = is_file("{$work}/{$name}.json") ? json_decode((string) file_get_contents("{$work}/{$name}.json"), true) : null;
            if ($font === '' || !is_array($definition)) {
                throw new \RuntimeException('The conversion failed: ' . ($printed !== '' ? $printed : 'no output'));
            }
            $definition['missing'] = array_keys($missing);
            $paths = ['definition' => rtrim($dir, '/\\') . "/{$name}.json", 'font' => rtrim($dir, '/\\') . "/{$name}.z"];
            foreach (['font' => $font, 'definition' => json_encode($definition, JSON_THROW_ON_ERROR)] as $which => $bytes) {
                if (@file_put_contents($paths[$which], $bytes) !== strlen($bytes)) {
                    throw new \RuntimeException("Cannot write {$paths[$which]}");
                }
            }

            return $paths + ['missing' => array_values($missing)];
        } finally {
            foreach (glob($work . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($work);
        }
    }

    /**
     * The cp1252 characters $ttf has none of, by code — and the check that it is a font the
     * writer can embed.
     *
     * @return array<int, string> cp1252 code => the character (UTF-8)
     */
    private static function missingOf(string $ttf): array
    {
        $magic = (string) file_get_contents($ttf, false, null, 0, 4);
        $kind  = ['wOFF' => 'a WOFF web font', 'wOF2' => 'a WOFF2 web font', 'OTTO' => 'an OpenType font with PostScript outlines (CFF)', 'ttcf' => 'a font collection (TTC)'][$magic] ?? null;
        if ($magic !== "\x00\x01\x00\x00") {
            throw new \InvalidArgumentException("{$ttf} is " . ($kind ?? 'no TrueType font') . ' — a TTF with TrueType outlines is needed');
        }
        require_once self::TOOL . '/ttfparser.php';
        set_error_handler(static function (int $no, string $message): never {
            throw new \RuntimeException($message);   // a cut file: the parser reads past its end
        });
        try {
            $font = new \TTFParser($ttf);
            $font->Parse();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException("{$ttf} cannot be read as a TrueType font: " . $e->getMessage(), 0, $e);
        } finally {
            restore_error_handler();
        }
        if (!$font->embeddable) {
            throw new \InvalidArgumentException("{$ttf} forbids embedding (fsType) — a PDF may not carry it");
        }
        $missing = [];
        foreach (file(self::TOOL . '/cp1252.map', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$code, $unicode, $glyph] = explode(' ', trim($line));
            $unicode = (int) hexdec(substr($unicode, 2));
            if ($glyph !== '.notdef' && !isset($font->chars[$unicode])) {
                $missing[(int) hexdec(substr($code, 1))] = mb_chr($unicode, 'UTF-8');
            }
        }

        return $missing;
    }
}
