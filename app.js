// Frontend: Herbst 2026 vs. Referenzperioden. Vanilla ES-Modul, ECharts 5 global (lokal als echarts.min.js, per defer in index.html).

/**
 * @typedef {object} ApiData Antwort von api.php (Details: api.php, buildRegional/buildStation)
 * @property {{year: number, region: {id: string, label: string}, regions: {id: string, label: string}[], station: {id: string, name: string, state: string, height: number, from: number}, baseline: {key: string, from: number, to: number}, season: {key: string, start: string, end: string, last_measurement: string}, dwd_regional_created: ?string, dwd_station_last_day: string, stale: boolean}} meta Kontext der Auswertung
 * @property {{key: string, label: string, value: ?number, refs: Record<string, ?number>}[]} monthly September–November + 'Herbst gesamt'; refs = Referenzmittel je Baseline
 * @property {{year: number, value: number}[]} history Herbstmittel des Gebietsmittels je Jahr
 * @property {{date: string, tmk: ?number, tnk: ?number, txk: ?number, ref_tmk: ?number, ref_min: ?number, ref_max: ?number, anomaly: ?number}[]} daily Tagesreihe der Station inkl. Referenz
 * @property {{regional: object, station: object}} kpi Kennzahlen; je Kennzahl {value, ref, diff}
 */

// Farbcode: warm = über Referenz, kalt = unter Referenz (auch in style.css .warm/.cold).
const WARM = '#e8590c';
const COLD = '#1c7ed6';
// Textfarbe für Hervorhebungen in Diagrammen (aktuelles Jahr, gleitendes Mittel).
const INK = '#212529';
// Baseline-Schlüssel (wie in api.php BASELINES) → Anzeigename mit Gedankenstrich.
const BASELINE_LABEL = { '1961_1990': '1961–1990', '1991_2020': '1991–2020', '2016_2025': '2016–2025' };

/**
 * Erzeugt einen deutschen Zahlenformatierer mit fester Nachkommastellenzahl.
 * @param {number} digits Nachkommastellen
 * @param {Intl.NumberFormatOptions} [extra] Zusätzliche Optionen
 * @returns {Intl.NumberFormat}
 */
const nf = (digits, extra = {}) => new Intl.NumberFormat('de-DE', { minimumFractionDigits: digits, maximumFractionDigits: digits, ...extra });
// Vorkonfigurierte Formatierer: ganze Zahl, 1 und 2 Nachkommastellen; `signed` mit Vorzeichen (+/−), außer bei 0.
const f0 = nf(0), f1 = nf(1), f2 = nf(2), signed = nf(1, { signDisplay: 'exceptZero' });

/**
 * Kurzform für document.querySelector.
 * @param {string} sel CSS-Selektor
 * @returns {Element|null}
 */
const $ = (sel) => document.querySelector(sel);
const form = $('#controls');   // Auswahlformular (Region, Station, Baseline, Zeitraum)
const status = $('#status');   // Statuszeile für Lade-/Fehler-/Warnmeldungen

/** ECharts-Instanzen je Container-ID (Lazy-Init in chart()). @type {Record<string, echarts.ECharts>} */
const charts = {};
/** Stationen aus api.php?list=stations, Schlüssel = Stations-ID. @type {Map<string, {id: string, name: string, state: string, from: number}>} */
const stations = new Map();
/** Bricht den jeweils laufenden Datenabruf ab, wenn ein neuer startet. @type {AbortController|undefined} */
let controller;

/**
 * Formatiert Zahl oder liefert Strich bei fehlendem Wert.
 * @param {number|null|undefined} v
 * @param {Intl.NumberFormat} [fmt]
 * @returns {string}
 */
const num = (v, fmt = f1) => (v == null ? '–' : fmt.format(v));

/**
 * Escaped Text für innerHTML (Stationsnamen stammen von extern).
 * @param {string} s
 * @returns {string}
 */
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

/**
 * Datum 'YYYYMMDD' oder 'YYYY-MM-DD' → 'DD.MM.YYYY'.
 * @param {string|null} d
 * @returns {string}
 */
const deDate = (d) => {
  const s = (d ?? '').replaceAll('-', '');
  return s.length === 8 ? `${s.slice(6)}.${s.slice(4, 6)}.${s.slice(0, 4)}` : '–';
};

/**
 * Setzt die Statuszeile.
 * @param {string} text
 * @param {'error'|'warn'|''} [kind]
 */
function setStatus(text, kind = '') {
  status.textContent = text;
  status.className = kind;
}

/**
 * Liefert (und erzeugt bei Bedarf) eine ECharts-Instanz; passt sie per ResizeObserver an.
 * @param {string} id Container-ID
 * @returns {echarts.ECharts}
 */
function chart(id) {
  if (!charts[id]) {
    const el = document.getElementById(id);
    charts[id] = echarts.init(el);
    new ResizeObserver(() => charts[id].resize()).observe(el);
  }
  return charts[id];
}

/**
 * Rendert die KPI-Karten (Gebietsmittel + Stationskennzahlen) in #kpis.
 * Ton: 'warm'/'cold' nach Vorzeichen der Abweichung, bei `invert` umgekehrt.
 * @param {ApiData} data API-Antwort
 */
function renderKpis(data) {
  const { regional: r, station: s } = data.kpi;   // r = Gebietsmittel, s = Station
  const base = BASELINE_LABEL[data.meta.baseline.key];
  const st = data.meta.station;
  // Felder: v = Anzeigewert, unit = Einheit am Wert, diff = Abweichung zur Baseline, du = Einheit der Abweichung,
  // ref = Referenzwert, rf = Formatierer dafür, sub = Zusatz in der Referenzzeile.
  // invert: true → mehr ist kälter (Frost, Heizbedarf), daher blau bei positiver Abweichung
  const cards = [
    { label: `Herbstmittel ${data.meta.year} · ${data.meta.region.label}`, v: num(r.value, f2), unit: '°C', diff: r.diff, du: '°C', ref: r.ref, rf: f2, sub: 'DWD-Gebietsmittel' },
    { label: `Mittel Station ${st.name}`, v: num(s.mean.value), unit: '°C', diff: s.mean.diff, du: '°C', ref: s.mean.ref, rf: f1 },
    { label: 'Frosttage (Tmin < 0 °C)', v: num(s.frost.value, f0), diff: s.frost.diff, du: 'Tage', ref: s.frost.ref, rf: f1, invert: true },
    { label: 'Eistage (Tmax < 0 °C)', v: num(s.ice.value, f0), diff: s.ice.diff, du: 'Tage', ref: s.ice.ref, rf: f1, invert: true },
    { label: 'Heiztage (Tmittel < 15 °C)', v: num(s.heat.value, f0), diff: s.heat.diff, du: 'Tage', ref: s.heat.ref, rf: f1, invert: true },
    { label: 'Heizbedarf (Gradtage)', v: num(s.hdd.value, f0), unit: 'Gradtage', diff: s.hdd.diff, du: 'Gradtage', ref: s.hdd.ref, rf: f0, invert: true },
  ];
  $('#kpis').innerHTML = cards.map((c) => {
    // XOR: positive Abweichung = warm, außer bei invert; keine/0-Abweichung = neutral
    const tone = !c.diff ? '' : (c.diff > 0) !== !!c.invert ? 'warm' : 'cold';
    return `<article class="kpi ${tone}">
      <div class="label">${esc(c.label)}</div>
      <div class="value">${c.v}${c.unit ? ` <small>${c.unit}</small>` : ''}</div>
      <div class="delta">${c.diff == null ? '–' : `${signed.format(c.diff)} ${c.du}`}</div>
      <div class="ref">Ø ${base}: ${num(c.ref, c.rf)}${c.sub ? ` · ${c.sub}` : ''}</div>
    </article>`;
  }).join('');
}

/**
 * Textzusammenfassung (#verdict), Fußnote mit Datenstand (#footnote) und Untertitel der Diagramme.
 * @param {ApiData} data API-Antwort
 */
function renderTexts(data) {
  const { meta, kpi, monthly } = data;
  const r = kpi.regional;
  const base = BASELINE_LABEL[meta.baseline.key];
  // Abweichung der drei Einzelmonate (ohne 'Herbst gesamt') zur gewählten Baseline
  const refs = monthly.slice(0, 3).map((m) => `${m.label} ${m.value == null ? '–' : num(m.value - m.refs[meta.baseline.key], signed)} °C`).join(' · ');
  $('#verdict').textContent = r.value == null
    ? 'Für das Gebietsmittel liegt noch kein Herbstwert vor.'
    : `${meta.region.label}: ${num(r.value, f2)} °C, ${num(r.diff, signed)} °C gegenüber ${base} (Rang ${r.rank} von ${r.of}, 1 = wärmster Herbst). Abweichung je Monat: ${refs}.`;

  // Datenabdeckung: gültige Tage im Fenster und verwendbare Referenzjahre (≥ 90 % Tage, siehe api.php MIN_COVERAGE)
  const cov = kpi.station.coverage;
  const s = meta.station;
  $('#footnote').textContent = `Stand: Gebietsmittel vom ${deDate(meta.dwd_regional_created)}, Stationsdaten bis ${deDate(meta.dwd_station_last_day)}. `
    + `Station ${s.name} (${s.state}, ${s.height} m, ID ${s.id}): ${cov.days_valid} von ${cov.days_total} Tagen im Fenster ${deDate(`${meta.year}-${meta.season.start}`).slice(0, 6)}–${deDate(`${meta.year}-${meta.season.end}`).slice(0, 6)}; `
    + `${cov.ref_years} von ${cov.ref_years_requested} Referenzjahren verwendbar (≥ 90 % gültige Tage).`;
  $('#daily-sub').textContent = `${s.name} · Referenz ${base}`;
  $('#history-sub').textContent = `Herbstmittel ${meta.region.label} seit ${data.history[0]?.year}`;
}

/**
 * Tabelle mit Balken-Spalte: Abweichung von der gewählten Baseline als CSS-Balken in derselben Zeile,
 * dazu Monats-/Herbstmittel und alle Referenzmittel.
 * @param {ApiData} data API-Antwort
 */
function renderMonths(data) {
  const sel = data.meta.baseline.key;   // gewählte Baseline → Spalte wird hervorgehoben
  const keys = Object.keys(BASELINE_LABEL);
  const diffs = data.monthly.map((m) => (m.value == null ? null : m.value - m.refs[sel]));
  // Skala der Balken: immer inklusive Nulllinie; span = Gesamtbreite (Fallback 1 gegen Division durch 0)
  const lo = Math.min(0, ...diffs.filter((d) => d != null));
  const span = (Math.max(0, ...diffs.filter((d) => d != null)) - lo) || 1;
  const head = keys.map((k) => `<th scope="col"${k === sel ? ' class="sel"' : ''}>Ø ${BASELINE_LABEL[k]}</th>`).join('');
  const rows = data.monthly.map((m, i) => {
    const d = diffs[i];
    const tone = d == null ? '' : d > 0 ? 'warm' : 'cold';
    // Nulllinie bei -lo/span; Balken wächst von dort nach links (kälter) oder rechts (wärmer)
    const bar = d == null ? '' : `<span class="bar ${tone}" style="inset-inline-start:${((Math.min(d, 0) - lo) / span) * 100}%;inline-size:${(Math.abs(d) / span) * 100}%"></span>`;
    const refs = keys.map((k) => `<td${k === sel ? ' class="sel"' : ''}>${num(m.refs[k], f2)}</td>`).join('');
    return `<tr><th scope="row">${esc(m.label)}</th><td class="track" style="--zero:${(-lo / span) * 100}%" aria-hidden="true">${bar}</td><td class="${tone}">${num(d, signed)}</td><td>${num(m.value, f2)}</td>${refs}</tr>`;
  }).join('');
  $('#months').innerHTML = `<table><thead><tr><th scope="col">Monat</th><th scope="col"><span class="visually-hidden">Balken</span></th><th scope="col">Abweichung</th><th scope="col">${data.meta.year}</th>${head}</tr></thead><tbody>${rows}</tbody></table>`;
}

/**
 * Chart 2: Tagesmittel gegen Referenzkurve + Min/Max-Korridor (oben), Anomalie-Balken (unten).
 * @param {ApiData} data API-Antwort
 */
function renderDaily(data) {
  const d = data.daily;
  // Gemeinsame Kategorieachse für beide Grids (oben Temperatur, unten Anomalie)
  const dates = d.map((x) => x.date);
  /** 'YYYY-MM-DD' → 'DD.MM.' */
  const label = (v) => `${v.slice(8)}.${v.slice(5, 7)}.`;
  /** Grid-Optionen mit gemeinsamen Rändern. */
  const grid = (g) => ({ left: 52, right: 24, ...g });
  /** Wendet fn nur an, wenn beide Werte vorhanden sind; sonst null. */
  const both = (a, b, fn) => (a == null || b == null ? null : fn(a, b));
  chart('chart-daily').setOption({
    // Legende nennt nur sichtbare Serien; die Hilfsserie '_min' (Korridor-Basis) bleibt draußen
    legend: { top: 0, data: [`Tagesmittel ${data.meta.year}`, 'Ø Referenz', 'Referenz-Korridor (min–max)', 'Anomalie'] },
    axisPointer: { link: [{ xAxisIndex: 'all' }] },   // Fadenkreuz in beiden Grids synchron
    grid: [grid({ top: 40, height: 270 }), grid({ top: 350, height: 100 })],
    tooltip: {
      trigger: 'axis',
      /** Tooltip der Tagesansicht. @param {echarts.DefaultLabelFormatterCallbackParams[]} p */
      formatter: (p) => {
        const x = d[p[0].dataIndex];
        const day = new Date(`${x.date}T12:00`).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' });
        return [`<b>${day}</b>`,
          `Tagesmittel: ${num(x.tmk)} °C (Min ${num(x.tnk)} / Max ${num(x.txk)})`,
          `Ø Referenz: ${num(x.ref_tmk)} °C (Spanne ${num(x.ref_min)} … ${num(x.ref_max)})`,
          `Anomalie: <b style="color:${(x.anomaly ?? 0) >= 0 ? WARM : COLD}">${num(x.anomaly, signed)} °C</b>`].join('<br>');
      },
    },
    xAxis: [
      { type: 'category', gridIndex: 0, data: dates, axisLabel: { show: false }, axisTick: { show: false } },
      { type: 'category', gridIndex: 1, data: dates, axisLabel: { formatter: label } },
    ],
    yAxis: [
      { type: 'value', gridIndex: 0, name: '°C', min: (v) => Math.floor(Math.min(v.min, 0) - 1), splitLine: { lineStyle: { color: '#e9ecef' } } },
      { type: 'value', gridIndex: 1, name: '°C', splitLine: { lineStyle: { color: '#e9ecef' } } },
    ],
    dataZoom: [
      // Mausrad/Touch-Zoom und Slider steuern beide Grids gemeinsam
      { type: 'inside', xAxisIndex: [0, 1] },
      { type: 'slider', xAxisIndex: [0, 1], bottom: 8, height: 22, labelFormatter: (_, s) => (s ? label(s) : '') },
    ],
    series: [
      // Korridor als gestapelte Flächen: unsichtbare Basis (min) + sichtbare Differenz (max − min)
      { name: '_min', type: 'line', stack: 'band', data: d.map((x) => x.ref_min), symbol: 'none', lineStyle: { opacity: 0 }, silent: true, tooltip: { show: false } },
      { name: 'Referenz-Korridor (min–max)', type: 'line', stack: 'band', data: d.map((x) => both(x.ref_max, x.ref_min, (a, b) => a - b)), symbol: 'none', lineStyle: { opacity: 0 }, areaStyle: { color: 'rgba(134,142,150,.2)' }, itemStyle: { color: '#adb5bd' }, silent: true },
      { name: 'Ø Referenz', type: 'line', data: d.map((x) => x.ref_tmk), symbol: 'none', lineStyle: { color: '#495057', type: 'dashed', width: 1.5 }, itemStyle: { color: '#495057' } },
      {
        name: `Tagesmittel ${data.meta.year}`, type: 'line', data: d.map((x) => x.tmk), symbol: 'none', smooth: false,
        lineStyle: { color: WARM, width: 2 }, itemStyle: { color: WARM },
        markLine: { silent: true, symbol: 'none', label: { formatter: '0 °C', position: 'insideStartTop' }, lineStyle: { color: COLD, type: 'solid', width: 1 }, data: [{ yAxis: 0 }] },
      },
      // Anomalie: Balkenfarbe je Vorzeichen (fehlender Wert zählt als neutral/warm)
      {
        name: 'Anomalie', type: 'bar', xAxisIndex: 1, yAxisIndex: 1, itemStyle: { color: WARM },
        data: d.map((x) => ({ value: x.anomaly, itemStyle: { color: (x.anomaly ?? 0) >= 0 ? WARM : COLD } })),
      },
    ],
  }, true); // notMerge: alte Optionen verwerfen, damit Baseline-/Stationswechsel keine Reste hinterlässt
}

/**
 * Chart 3: Abweichung des Herbstmittels jedes Jahres von der gewählten Baseline (Balken), gleitendes 10-Jahres-Mittel (Linie).
 * @param {ApiData} data API-Antwort
 */
function renderHistory(data) {
  const h = data.history;
  const ref = data.kpi.regional.ref;   // Baseline-Mittel; Nulllinie der Abweichungen
  const years = h.map((x) => String(x.year));
  // Gleitendes Mittel: Durchschnitt der letzten 10 Jahre (inkl. aktuellem) minus Baseline; erste 9 Jahre ohne Wert
  const ma = h.map((_, i) => (i < 9 ? null : +(h.slice(i - 9, i + 1).reduce((a, x) => a + x.value, 0) / 10 - ref).toFixed(2)));
  const zoom = Math.max(0, h.length - 40);   // Startausschnitt: die letzten 40 Jahre
  chart('chart-history').setOption({
    legend: { top: 0 },
    grid: { top: 40, left: 48, right: 24, bottom: 64 },
    tooltip: {
      trigger: 'axis',
      axisPointer: { type: 'shadow' },
      /** Tooltip der Jahresansicht. @param {echarts.DefaultLabelFormatterCallbackParams[]} p */
      formatter: (p) => {
        const x = h[p[0].dataIndex];
        const rows = [`<b>${x.year}</b>`, `${num(x.value, f2)} °C (${num(x.value - ref, signed)} °C)`];
        const m = p.find((i) => i.seriesType === 'line');
        if (m?.value != null) rows.push(`${m.marker}10-Jahres-Mittel: ${num(m.value + ref, f2)} °C (${num(m.value, signed)} °C)`);
        return rows.join('<br>');
      },
    },
    xAxis: { type: 'category', data: years, axisTick: { show: false } },
    yAxis: { type: 'value', name: `°C gegenüber Ø ${BASELINE_LABEL[data.meta.baseline.key]}`, nameTextStyle: { align: 'left' }, splitLine: { lineStyle: { color: '#e9ecef' } } },
    dataZoom: [
      { type: 'inside', startValue: zoom },
      { type: 'slider', startValue: zoom, bottom: 8, height: 22 },
    ],
    series: [
      {
        name: 'Abweichung', type: 'bar', barCategoryGap: '20%',
        data: h.map((x) => {
          const d = x.value - ref;
          // Zieljahr bekommt einen dunklen Rahmen; Spread von `false` ist ein No-op
          return { value: +d.toFixed(2), itemStyle: { color: d > 0 ? WARM : COLD, ...(x.year === data.meta.year && { borderColor: INK, borderWidth: 2 }) } };
        }),
      },
      { name: 'Gleitendes 10-Jahres-Mittel', type: 'line', data: ma, symbol: 'none', lineStyle: { color: INK, width: 2 }, itemStyle: { color: INK } },
    ],
  }, true);
}

/**
 * Lädt die Stationsliste und füllt die Datalist #stations (einmalig); parallel wird `stations` für spätere Zugriffe befüllt.
 * Fehler sind nicht kritisch: die Stations-ID kann weiterhin direkt eingegeben werden.
 * @returns {Promise<void>}
 */
async function loadStations() {
  try {
    const res = await fetch('api.php?list=stations');
    const { stations: list } = await res.json();
    $('#stations').replaceChildren(...list.map((s) => {
      stations.set(s.id, s);
      const o = document.createElement('option');
      o.value = s.id;
      o.label = `${s.name} (${s.state}, ab ${s.from})`;
      return o;
    }));
  } catch { /* Eingabe per ID funktioniert weiterhin */ }
}

/**
 * Holt Daten für die aktuelle Formularauswahl und rendert alles neu. Laufende Requests werden abgebrochen.
 * @returns {Promise<void>}
 */
async function load() {
  // Formularwerte → Query-String; identisch für API-Aufruf und teilbare URL
  const q = new URLSearchParams(new FormData(form));
  // Frühe Validierung (API prüft erneut); Rückgabe von setStatus ist undefined → Abbruch ohne Request
  if (!/^\d{5}$/.test(q.get('station') ?? '')) return setStatus('Stations-ID muss fünfstellig sein (z. B. 01420).', 'error');
  history.replaceState(null, '', `?${q}`);   // Deep-Link aktualisieren, ohne neuen History-Eintrag

  // Veralteten Request abbrechen, damit eine späte Antwort die neuere nicht überschreibt
  controller?.abort();
  controller = new AbortController();
  setStatus('Lade Daten …');
  try {
    const res = await fetch(`api.php?${q}`, { signal: controller.signal });
    const data = await res.json().catch(() => ({ error: `Ungültige Serverantwort (HTTP ${res.status})` }));
    controller.signal.throwIfAborted(); // Abbruch beim Body-Lesen wurde oben verschluckt
    if (!res.ok) throw new Error(data.error);

    // Regionsauswahl erst mit der ersten Antwort befüllen (Liste stammt aus dem DWD-Header)
    const sel = form.elements.region;
    if (sel.options.length !== data.meta.regions.length) {
      sel.replaceChildren(...data.meta.regions.map(({ id, label }) => new Option(label, id)));
    }
    sel.value = data.meta.region.id;

    // Alle Ansichten aus derselben Antwort neu aufbauen
    renderKpis(data);
    renderTexts(data);
    renderMonths(data);
    renderDaily(data);
    renderHistory(data);
    // Veraltete Cache-Daten (DWD nicht erreichbar) als Warnung, sonst Statuszeile leeren
    data.meta.stale ? setStatus('DWD-Server nicht erreichbar – es werden zwischengespeicherte Daten angezeigt.', 'warn') : setStatus('');
  } catch (e) {
    // Abbruch durch neueren Request ist gewollt und bleibt stumm
    if (e.name !== 'AbortError') setStatus(e.message, 'error');
  }
}

// URL-Parameter → Formular (Deep-Links), danach laden.
// Unbekannte Parameter werden ignoriert; unbekannte Select-Werte (z. B. Region vor dem ersten Laden) als Option ergänzt.
for (const [k, v] of new URLSearchParams(location.search)) {
  const field = form.elements[k];
  if (!field) continue;
  if (field.tagName === 'SELECT' && ![...field.options].some((o) => o.value === v)) field.add(new Option(v, v));
  field.value = v;
}
form.elements.station.value ||= '01420';   // Standard: Frankfurt/Main (wie api.php DEFAULT_STATION)

/** @listens change Jede Änderung im Formular lädt die Auswertung neu. */
form.addEventListener('change', load);
/** @listens submit Verhindert den Seiten-Reload; geladen wird über 'change'. */
form.addEventListener('submit', (e) => e.preventDefault());

// ECharts kommt per defer-Script; Module laufen erst danach.
// Stationsliste und erste Auswertung starten unabhängig voneinander.
loadStations();
load();
