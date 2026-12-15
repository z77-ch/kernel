<?php
//
// pdfConfig — how the PDFs of this installation look (PdfDocument), override-first.
//
// Framework default: no own fonts — every PDF is set in Helvetica. A project overrides the
// WHOLE file at
//   override/z77/shared/src/Config/pdfConfig.inc.php
// (first FileFinder sourcePaths match wins — no merging).
//
// 'fonts' names a font file per ROLE — what the text is for, not how heavy the font is. Any
// file may stand behind any role; nothing is read from its weight or its name:
//
//   'text'         required  running text: everything a layout draws with font('')
//   'strong'       required  titles, table heads, totals: font('B')
//   'textItalic'   optional  font('I')   — missing: 'text'
//   'strongItalic' optional  font('BI')  — missing: 'strong'
//   'accent'       optional  a third cut a project's own layout asks for with font('M') — missing:
//                            'text'. The framework's layouts never use it: a Medium that sets the
//                            titles belongs behind 'strong', not here.
//   'mono'         optional  mono() in a project's own layout — missing: 'text'
//
// Example — a Light for the running text, a Medium for titles and totals:
//   'fonts' => [
//       'text'   => 'brand-light',
//       'strong' => 'brand-medium',
//   ],
//
// A value is the name of a font definition without '.json'. `vendor/bin/z77-pdf-font` makes the
// definition and its '.z' file from a TTF; both go to
//   override/z77/shared/res/pdf-fonts/
// The payment part of the QR-bill stays in Helvetica, whatever stands here. A wrong entry
// throws — no PDF is drawn in another font than the one configured. docs/topics/pdf.md.

return [
    'fonts' => [],
];
