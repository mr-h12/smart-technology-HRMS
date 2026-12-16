<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<style>
    /* «التقارير» (design 2026-12-16): one report, its range and filters, then its tables; a report, not a form: no serial, no signatures. */
    @font-face { font-family: MarkaziArabic; src: url('{{ $markaziArabic }}') format('woff2'); font-weight: 700; }
    @font-face { font-family: MarkaziLatin; src: url('{{ $markaziLatin }}') format('woff2'); font-weight: 700; }
    @font-face { font-family: Carlito; src: url('{{ $carlito }}') format('truetype'); font-weight: 700; }
    @page { size: A4 {{ $landscape ? 'landscape' : 'portrait' }}; margin: 14mm 12mm 16mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: MarkaziArabic, MarkaziLatin, Carlito; font-weight: 700; font-size: {{ $landscape ? '10.5pt' : '12pt' }}; color: #000; }
    bdi { overflow-wrap: anywhere; }
    header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8pt; }
    .logo { width: 130pt; }
    h1 { margin: 0 0 2pt; font-size: 20pt; }
    h2 { margin: 14pt 0 4pt; font-size: 14pt; break-after: avoid; }
    .scope { font-size: 12pt; }
    .printed { font-size: 9pt; color: #555; }
    .note { margin: 4pt 0 8pt; font-size: 10pt; }
    table { width: 100%; border-collapse: collapse; }
    thead { display: table-header-group; }
    tr { break-inside: avoid; }
    th, td { border: 0.6pt solid #000; padding: 2pt 4pt; text-align: right; }
    th { background: #e6e6e6; }
    .num { text-align: center; direction: ltr; white-space: nowrap; }
    tr.total td { font-weight: 700; background: #eef1f4; }
    .empty { font-size: 11pt; }
</style>
</head>
<body>
<header>
    <div>
        <h1>{{ $title }}</h1>
@foreach ($scope as $line)
        <div class="scope"><bdi>{{ $line }}</bdi></div>
@endforeach
        <div class="printed">{{ $printedLabel }}: <bdi dir="ltr">{{ $printed }}</bdi></div>
    </div>
    <img class="logo" src="{{ $logo }}" alt="">
</header>
@if ($note !== null)
<p class="note"><bdi>{{ $note }}</bdi></p>
@endif
@foreach ($sections as $s)
@if ($s['heading'] !== null)
<h2>{{ $s['heading'] }}</h2>
@endif
@if ($s['rows'] === [])
<p class="empty">{{ $empty }}</p>
@else
<table>
    <thead><tr>@foreach ($s['header'] as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
    <tbody>
@foreach ($s['rows'] as $row)
        <tr>@foreach ($row as $c)<td @class(['num' => $c['num']])><bdi>{{ $c['text'] }}</bdi></td>@endforeach</tr>
@endforeach
@foreach ($s['totals'] as $row)
        <tr class="total">@foreach ($row as $c)<td @class(['num' => $c['num']])><bdi>{{ $c['text'] }}</bdi></td>@endforeach</tr>
@endforeach
    </tbody>
</table>
@endif
@endforeach
</body>
</html>
