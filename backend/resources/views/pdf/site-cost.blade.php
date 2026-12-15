<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<title>{{ $title }} - {{ $scope }}</title>
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'">
<style>
    /* «ملخص المواقع» (design 2026-12-15): the summary, then each row's people; a report, not a form, so no serial and no signature lines. */
    @font-face { font-family: MarkaziArabic; src: url('{{ $markaziArabic }}') format('woff2'); font-weight: 700; }
    @font-face { font-family: MarkaziLatin; src: url('{{ $markaziLatin }}') format('woff2'); font-weight: 700; }
    @font-face { font-family: Carlito; src: url('{{ $carlito }}') format('truetype'); font-weight: 700; }
    @page { size: A4; margin: 14mm 12mm 16mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: MarkaziArabic, MarkaziLatin, Carlito; font-weight: 700; font-size: 12pt; color: #000; }
    bdi { overflow-wrap: anywhere; }
    header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8pt; }
    .logo { width: 130pt; }
    h1 { margin: 0 0 2pt; font-size: 20pt; }
    h2 { margin: 14pt 0 4pt; font-size: 14pt; break-after: avoid; }
    .scope { font-size: 13pt; }
    .printed { font-size: 9pt; color: #555; }
    ul { margin: 4pt 0 8pt; padding-inline-start: 14pt; font-size: 10pt; }
    table { width: 100%; border-collapse: collapse; }
    thead { display: table-header-group; }
    tr { break-inside: avoid; }
    th, td { border: 0.6pt solid #000; padding: 2pt 5pt; text-align: right; }
    th { background: #e6e6e6; }
    .num { text-align: left; direction: ltr; white-space: nowrap; width: 1%; }
    .total td { background: #f2f2f2; }
    .people { break-before: page; }
    .group { break-inside: avoid-page; }
</style>
</head>
<body>
<header>
    <div>
        <h1>{{ $title }}</h1>
        <div class="scope"><bdi>{{ $scope }}</bdi></div>
        <div class="printed">{{ $labels['printed'] }}: <bdi dir="ltr">{{ $printed }}</bdi></div>
    </div>
    <img class="logo" src="{{ $logo }}" alt="">
</header>
<ul>
@foreach ($periods as $line)
    <li><bdi>{{ $line }}</bdi></li>
@endforeach
</ul>
<table>
    <thead><tr><th>{{ $labels['site'] }}</th><th class="num">{{ $labels['days'] }}</th><th class="num">{{ $labels['people'] }}</th><th class="num">{{ $labels['cost'] }}</th></tr></thead>
    <tbody>
@foreach ($rows as $r)
        <tr><td><bdi>{{ $r['name'] }}</bdi></td><td class="num">{{ $r['days'] }}</td><td class="num">{{ $r['count'] }}</td><td class="num">{{ $r['cost'] }}</td></tr>
@endforeach
        <tr class="total"><td>{{ $labels['total'] }}</td><td class="num">{{ $total['days'] }}</td><td class="num">{{ $total['count'] }}</td><td class="num">{{ $total['cost'] }}</td></tr>
    </tbody>
</table>
<section class="people">
@foreach ($rows as $r)
    <div class="group">
    <h2><bdi>{{ $r['name'] }}</bdi> — <bdi dir="ltr">{{ $r['cost'] }}</bdi></h2>
    <table>
        <thead><tr><th>{{ $labels['person'] }}</th><th class="num">{{ $labels['days'] }}</th><th class="num">{{ $labels['cost'] }}</th></tr></thead>
        <tbody>
@foreach ($r['people'] as $p)
            <tr><td><bdi>{{ $p['name'] }}</bdi> (<bdi dir="ltr">{{ $p['code'] }}</bdi>)</td><td class="num">{{ $p['days'] }}</td><td class="num">{{ $p['cost'] }}</td></tr>
@endforeach
        </tbody>
    </table>
    </div>
@endforeach
</section>
</body>
</html>
