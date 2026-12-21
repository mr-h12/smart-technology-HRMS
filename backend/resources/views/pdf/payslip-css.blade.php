    main { font-size: 14pt; line-height: 1.15; }
    .sheet { position: relative; display: flex; flex-direction: column; width: 210mm; height: 296mm; padding: 20mm 15mm 24mm; overflow: hidden; }
    .sheet + .sheet { break-before: page; }
    .sheet h1 { margin: 0; font-size: 28pt; line-height: 1.1; text-align: center; }
    .sheet .dates { margin: 2mm 0 9mm; font-size: 14pt; text-align: center; }
    .sheet .head { display: flex; justify-content: space-between; gap: 6mm; margin-bottom: 4mm; font-size: 14pt; }
    .sheet .head > span { min-width: 0; }
    .sheet .head > span:first-child { flex: 1 1 auto; }
    .sheet .head > span + span { flex: none; white-space: nowrap; }
    .sheet .grid { flex: 1; min-height: 0; margin-top: 5mm; }
    .sheet table { width: 100%; height: 100%; border-collapse: collapse; table-layout: fixed; }
    .sheet th, .sheet td { height: 9mm; padding: 1.5mm 2.5mm; border: 0.5pt solid; font-size: 14pt; vertical-align: middle; overflow-wrap: anywhere; }
    .sheet th { height: 11mm; text-align: center; }
    /* Many rows (the long case): the compact sizes that keep every row on the one page. */
    .sheet.dense { padding: 12mm 15mm 14mm; }
    .sheet.dense h1 { font-size: 26pt; }
    .sheet.dense .dates { margin: 1mm 0 4mm; font-size: 12pt; }
    .sheet.dense .head { margin-bottom: 2mm; font-size: 13pt; }
    .sheet.dense .grid { margin-top: 2mm; }
    .sheet.dense th, .sheet.dense td { height: 7.5mm; padding: 0.6mm 2mm; font-size: 13pt; }
    .sheet.dense th { height: 8mm; }
    .sheet.dense td.notes { font-size: 12pt; }
    .sheet.dense tr.total td { font-size: 14pt; }
    .sheet.dense .sign { margin-top: 6mm; font-size: 13pt; }
    .sheet td.item { text-align: right; }
    .sheet td.n { text-align: center; }
    .sheet td.n bdi { direction: ltr; unicode-bidi: isolate; }
    .sheet td.notes { font-size: 13pt; line-height: 1.3; text-align: right; vertical-align: top; }
    .sheet td.notes div + div { margin-top: 3mm; }
    .sheet tr.total td { font-size: 15pt; }
    .sheet .sign { display: flex; align-items: baseline; gap: 3mm; width: 100mm; margin: 14mm auto 0 0; font-size: 14pt; }
    .sheet .sign .rule { flex: 1; border-bottom: 0.7pt dotted; }
    .sheet .serial { position: absolute; bottom: 8pt; left: 26pt; }
    .sheet .signs { display: flex; justify-content: space-between; gap: 10mm; margin-top: 8mm; font-size: 14pt; }
    .sheet .signs > div { flex: 1; text-align: center; }
    .sheet .signs img { display: block; width: 40mm; height: 14mm; margin: 2mm auto 0; object-fit: contain; }
    .sheet .signs .dots { margin-top: 6mm; }
    .sheet.dense .signs { margin-top: 4mm; font-size: 13pt; }
    /* A day laborer's half month: the items, then up to 16 days, on one page. */
    .sheet.daily { padding: 12mm 12mm 16mm; }
    .sheet.daily h1 { font-size: 24pt; }
    .sheet.daily .dates { margin: 1mm 0 4mm; }
    .sheet.daily .head { margin-bottom: 2mm; font-size: 12pt; }
    .sheet.daily .grid { flex: none; margin-top: 2mm; }
    .sheet.daily .grid th, .sheet.daily .grid td { height: 7mm; padding: 0.6mm 2mm; font-size: 12pt; }
    .sheet.daily table.days { height: auto; margin-top: 4mm; }
    .sheet.daily table.days th, .sheet.daily table.days td { height: 5.6mm; padding: 0.3mm 1mm; font-size: 9.5pt; }
    .sheet.daily .signs { margin-top: 5mm; font-size: 12pt; }
    .sheet.daily .signs img { height: 11mm; }
    .sheet.daily .sign { margin-top: 4mm; font-size: 12pt; }
    /* A long site name stays on one line, so 16 days always fit. */
    .sheet.daily table.days td.place { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; overflow-wrap: normal; }
