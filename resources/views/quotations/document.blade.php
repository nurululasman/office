@php
    $snapshotCompany = is_array($quotation->template_snapshot['company_profile'] ?? null)
        ? $quotation->template_snapshot['company_profile']
        : [];
    $primaryColor = is_string($snapshotCompany['primary_color'] ?? null)
        && preg_match('/^#[0-9a-fA-F]{6}$/', $snapshotCompany['primary_color'])
            ? $snapshotCompany['primary_color']
            : '#087eae';
    $layoutProfile = is_string($layoutProfile ?? null) ? $layoutProfile : 'a4';
@endphp
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $isDraft ? 'Preview Draft' : 'Quotation' }} - {{ $quotation->subject }}</title>
    <style>
        @page { size: A4 portrait; margin: 17mm 18mm 16mm; }
        :root { --brand-primary: {{ $primaryColor }}; --ink: #111820; --muted: #586471; --paper: #fff; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { background: #e6ebf0; color: var(--ink); font: 10.5pt/1.38 Arial, Helvetica, sans-serif; }
        h2 { margin: 0 0 1.5mm; font-size: 14pt; font-weight: 700; }
        p { margin: 0 0 1.5mm; }
        hr { margin:3mm 0 3mm; border: 0; border-top: .45mm solid {{ $primaryColor }}; }
        .preview-toolbar { position: sticky; top: 0; z-index: 20; padding: 10px 16px; background: #16212c; color: #fff; text-align: center; }
        .preview-toolbar button { margin-left: 12px; padding: 7px 16px; border: 0; border-radius: 4px; cursor: pointer; }
        .quotation-page { position: relative; width: 210mm; min-height: 297mm; margin: 16px auto; padding: 17mm 18mm 22mm; background: var(--paper); box-shadow: 0 4px 22px #17243330; }
        .quotation-content { position: relative; z-index: 1; overflow-wrap: anywhere; }
        .quotation-content > :first-child { margin-top: 0; }
        .quotation-content h1, .quotation-content h2, .quotation-content h3, .quotation-content h4 { break-after: avoid; page-break-after: avoid; }
        .quotation-content table { max-width: 100%; }
        .quotation-content tr, .quotation-content li { break-inside: avoid; page-break-inside: avoid; }
        .quotation-content .page-break { break-before: page; page-break-before: always; }
        .draft-watermark { position: fixed; top: 43%; left: 12%; z-index: 0; transform: rotate(-34deg); color: #d8dde2; font-size: 68pt; font-weight: 700; letter-spacing: 9mm; opacity: .46; }
        .company-logo { display: flex; align-items: center; justify-content: flex-end; min-height: 24mm; }
        .company-logo img { display: block; width: 38mm; height: 32mm; object-fit: contain; object-position: center; }
        .rate-table { width: 100%; margin: 0 0 3mm; border-collapse: collapse; table-layout: fixed; }
        .rate-table thead { display: table-header-group; }
        .rate-table tbody { display: table-row-group; }
        .rate-table th, .rate-table td { padding: 0 2mm 1.8mm; border: .35mm solid #1c252d; vertical-align: middle; overflow-wrap: anywhere; }
        .rate-table th { background: color-mix(in srgb, var(--brand-primary) 14%, white); font-weight: 700; text-align: center; }
        .rate-table .sequence { width: 10mm; text-align: center; }
        .rate-table .align-left { text-align: left; }
        .rate-table .align-center { text-align: center; }
        .rate-table .align-right { text-align: right; }
        .rate-table .typed-number { white-space: nowrap; }
        .quotation-item-list { margin: 0 0 3mm; padding-left: 7mm; }
        .quotation-item-list .quotation-item-list { margin: 1mm 0 0; }
        ol.quotation-item-list.level-2 { list-style-type: lower-alpha; }

        .terms { margin: 0 0 4mm; padding-left: 7mm; }
        .signatures { display: flex; gap: 30mm; margin-top: 4mm; break-inside: avoid; page-break-inside: avoid; }
        .signatures > div { flex: 1 1 0; }
        .signature-space { height: 28mm; }
        .signature-name { font-weight: 700; }
        .document-footer { position: absolute; right: 18mm; bottom: 10mm; left: 18mm; color: var(--muted); font-size: 8pt; text-align: center; }
        @media print {
            body { background: #fff; }
            .preview-toolbar { display: none !important; }
            .quotation-page { width: auto; min-height: 254mm; margin: 0; padding: 0 0 6mm; box-shadow: none; }
            .document-footer { position: fixed; right: 0; bottom: 0; left: 0; margin: 0; transform: none; }
        }
        @if($layoutProfile === 'compact_f4')
        @page { size: 215mm 330mm; margin: 12mm 14mm 12mm; }
        body { font-size: 9.5pt; line-height: 1.24; }
        h2 { margin: 0 0 1mm; font-size: 12.5pt; }
        h3, h4 { margin: 0 0 0.8mm; }
        p { margin: 0 0 1mm; }
        hr { margin: 2mm 0; }
        .quotation-page { width: 215mm; min-height: 330mm; padding: 12mm 14mm 16mm; }
        .company-logo { min-height: 20mm; }
        .company-logo img { width: 34mm; height: 26mm; }
        .quotation-content table { margin: 0 0 2mm; font-size: 9pt; line-height: 1.2; }
        .quotation-content table th, .quotation-content table td { padding: 0.7mm 1.5mm; line-height: 1.2; }
        .quotation-content table p { margin: 0; }
        .rate-table { margin: 0 0 2mm; }
        .rate-table th, .rate-table td { padding: 0.7mm 1.5mm; font-size: 9pt; line-height: 1.2; }
        .quotation-item-list, .terms, .quotation-content ul, .quotation-content ol { margin: 0 0 2mm; }
        .quotation-content li { margin-bottom: 0.4mm; }
        .signatures { margin-top: 2.5mm; }
        .signature-space { height: 24mm !important; min-height: 24mm !important; }
        .company-stamp-img { width: 24mm !important; height: 24mm !important; max-width: 24mm !important; max-height: 24mm !important; }
        .user-signature-img { max-height: 21mm !important; }
        .document-footer { font-size: 7.5pt; }
        @media print {
            .quotation-page { width: auto; min-height: auto; margin: 0; padding: 0 0 5mm; }
        }
        @elseif($layoutProfile === 'compact_f4_minimal')
        @page { size: 215mm 330mm; margin: 10mm 12mm 10mm; }
        body { font-size: 8.5pt; line-height: 1.16; }
        h2 { margin: 0 0 0.8mm; font-size: 11.5pt; }
        h3, h4 { margin: 0 0 0.6mm; font-size: 9.5pt; }
        p { margin: 0 0 0.7mm; }
        hr { margin: 1.5mm 0; }
        .quotation-page { width: 215mm; min-height: 330mm; padding: 10mm 12mm 14mm; }
        .company-logo { min-height: 16mm; }
        .company-logo img { width: 28mm; height: 22mm; }
        .quotation-content table { margin: 0 0 1.5mm; font-size: 8pt; line-height: 1.12; }
        .quotation-content table th, .quotation-content table td { padding: 0.4mm 1.2mm; line-height: 1.12; }
        .quotation-content table p { margin: 0; }
        .rate-table { margin: 0 0 1.5mm; }
        .rate-table th, .rate-table td { padding: 0.4mm 1.2mm; font-size: 8pt; line-height: 1.12; }
        .quotation-item-list, .terms, .quotation-content ul, .quotation-content ol { margin: 0 0 1.5mm; padding-left: 5.5mm; }
        .quotation-content li { margin-bottom: 0.2mm; }
        .signatures { margin-top: 2mm; }
        .signature-space { height: 20mm !important; min-height: 20mm !important; }
        .company-stamp-img { width: 20mm !important; height: 20mm !important; max-width: 20mm !important; max-height: 20mm !important; }
        .user-signature-img { max-height: 18mm !important; }
        .document-footer { font-size: 7pt; }
        @media print {
            .quotation-page { width: auto; min-height: auto; margin: 0; padding: 0 0 4mm; }
        }
        @endif
    </style>
</head>
<body>
@if($browserPreview ?? false)
    <div class="preview-toolbar">{{ $isDraft ? 'Preview draft - bukan dokumen resmi' : 'Preview dokumen resmi' }} <button type="button" onclick="window.print()">Cetak preview</button></div>
@endif
<main class="quotation-page" data-testid="quotation-preview" data-layout-profile="{{ $layoutProfile }}">
    <article class="quotation-content" data-template-rendered="true">{!! $renderedHtml !!}</article>
    <footer class="document-footer">{{ $isDraft ? 'DRAFT - NOT AN OFFICIAL DOCUMENT' : $quotation->document?->number }}</footer>
</main>
</body>
</html>
