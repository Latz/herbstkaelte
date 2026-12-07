<?php
declare(strict_types=1);

/**
 * JSON-API: Herbst 2026 vs. Referenzperioden (DWD CDC Open Data).
 *
 *   api.php?region=Deutschland&station=01420&baseline=1991_2020&season=meteorological
 *   api.php?list=stations      → Stationsliste für das Frontend
 *
 * Keine Composer-Abhängigkeiten; benötigt ext-curl und ext-zip.
 */

// Wurzel der DWD-CDC-Open-Data; alle weiteren URLs werden daraus abgeleitet.
const DWD_BASE        = 'https://opendata.dwd.de/climate_environment/CDC/';
// Tageswerte "KL" (Klima) der Stationen: historical/ (bis Ende Vorjahr) und recent/ (letzte ~500 Tage).
const KL_BASE         = DWD_BASE . 'observations_germany/climate/daily/kl/';
// Schreibbares Cache-Verzeichnis (Rohdateien raw_*, Aggregate api_*.json); wird bei Bedarf angelegt.
const CACHE_DIR       = __DIR__ . '/cache';
const CACHE_TTL       = 6 * 3600;   // Sekunden, Rohdaten und Aggregate
const HTTP_TIMEOUT    = 20;         // Sekunden, Gesamtdauer eines DWD-Downloads
const TARGET_YEAR     = 2026;       // Jahr, das gegen die Referenzperioden verglichen wird
const DEFAULT_REGION  = 'Deutschland';
const DEFAULT_STATION = '01420';    // Frankfurt/Main (Kassel hat keine aktive Station mehr)
const MIN_COVERAGE    = 0.9;        // Referenzjahr zählt nur bei >= 90 % gültigen Tagesmitteln
const HEAT_LIMIT      = 15.0;       // Heiztag: TMK < 15 °C
const HEAT_ROOM       = 20.0;       // Raumtemperatur für Heizgradtage (VDI 2067)
// Einheitliche JSON-Flags: Fehler als Exception, Umlaute lesbar, 1.0 bleibt 1.0 (kein Typwechsel im Frontend).
const JSON_FLAGS      = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

// Referenzperioden: Schlüssel (auch API-Parameter) → [erstes Jahr, letztes Jahr], jeweils einschließlich.
const BASELINES = ['1961_1990' => [1961, 1990], '1991_2020' => [1991, 2020], '2016_2025' => [2016, 2025]];
// Jahreszeit-Fenster [Start, Ende] als 'MM-DD'; Strings sind lexikographisch == chronologisch vergleichbar.
// meteorological = 1.9.–30.11., astronomical = 23.9.–21.12. (Tag-und-Nacht-Gleiche bis Wintersonnenwende, gerundet).
const SEASONS = ['meteorological' => ['09-01', '11-30'], 'astronomical' => ['09-23', '12-21']];
// Monate der Herbst-Auswertung (Gebietsmittel): Dateisuffix 'MM' → Anzeigename.
const MONTHS  = ['09' => 'September', '10' => 'Oktober', '11' => 'November'];

/** Erwarteter Fehler mit HTTP-Status als Exception-Code; Meldung wird an den Client ausgegeben. */
final class ApiError extends RuntimeException
{
}

/** Download-Cache für DWD-Rohdateien mit Fallback auf veraltete Kopien. */
final class Dwd
{
    /** true, sobald mindestens eine Datei wegen DWD-Ausfall aus dem veralteten Cache kam. */
    public static bool $stale = false;

    /**
     * Legt cache/ an (inkl. .htaccess, damit Apache keine Rohdaten ausliefert).
     *
     * @throws ApiError wenn das Verzeichnis fehlt oder nicht beschreibbar ist (500)
     */
    public static function ensureCacheDir(): void
    {
        if (!is_dir(CACHE_DIR) && !@mkdir(CACHE_DIR, 0775, true) && !is_dir(CACHE_DIR)) {
            throw new ApiError('cache/ konnte nicht angelegt werden – Schreibrechte prüfen.', 500);
        }
        if (!is_writable(CACHE_DIR)) {
            throw new ApiError('cache/ ist nicht beschreibbar – Schreibrechte prüfen.', 500);
        }
        $ht = CACHE_DIR . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "Require all denied\n");
        }
    }

    /**
     * Liefert den lokalen Pfad der (ggf. frisch geladenen) Datei.
     *
     * @param string $url Absolute DWD-URL
     * @return string Pfad der Cache-Datei
     * @throws ApiError 404 wenn die Datei fehlt, 502/504 wenn DWD nicht erreichbar und kein Cache vorhanden
     */
    public static function path(string $url): string
    {
        self::ensureCacheDir();
        $file = CACHE_DIR . '/raw_' . md5($url);   // md5 der URL → eindeutiger, dateisystemsicherer Name
        // Frischer Cache-Treffer: kein Netzwerkzugriff
        if (is_file($file) && time() - filemtime($file) < CACHE_TTL) {
            return $file;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => HTTP_TIMEOUT,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'herbst-analyse/1.0 (php-curl)',
        ]);
        // Download; Status und Fehlernummer müssen vor dem Auswerten gelesen werden
        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno  = curl_errno($ch);

        // 404 ist ein echter Fehler (falsche Station o. ä.) – kein Fallback auf den Cache
        if ($status === 404) {
            throw new ApiError('Datei beim DWD nicht gefunden: ' . basename($url), 404);
        }
        // Netzwerkfehler/5xx: veralteter Cache hat Vorrang vor einer Fehlermeldung
        if ($body === false || $status !== 200) {
            if (is_file($file)) {          // Fallback: veraltete Kopie besser als nichts
                self::$stale = true;
                return $file;
            }
            throw new ApiError(
                'DWD-Server nicht erreichbar (' . ($errno ? curl_error($ch) : "HTTP $status") . ') und kein Cache vorhanden.',
                $errno === CURLE_OPERATION_TIMEDOUT ? 504 : 502   // Timeout → Gateway Timeout, sonst Bad Gateway
            );
        }

        $tmp = tempnam(CACHE_DIR, 'tmp_');   // atomar schreiben: parallele Requests sehen nie halbe Dateien
        file_put_contents($tmp, $body);
        rename($tmp, $file);
        return $file;
    }

    /**
     * Liefert den Inhalt der (ggf. frisch geladenen) Datei als String.
     *
     * @param string $url Absolute DWD-URL
     * @throws ApiError siehe {@see self::path()}
     */
    public static function text(string $url): string
    {
        return (string) file_get_contents(self::path($url));
    }
}

/* ------------------------------------------------------------------ Hilfsfunktionen */

/**
 * Arithmetisches Mittel ohne null-Werte.
 *
 * @param array<int|string, float|null> $v
 * @return float|null null, wenn kein gültiger Wert vorhanden ist
 */
function mean(array $v): ?float
{
    $v = array_filter($v, static fn($x) => $x !== null);
    return $v ? array_sum($v) / count($v) : null;
}

/**
 * Rundet nullable Float.
 *
 * @param float|null $v Wert
 * @param int $d Nachkommastellen
 */
function rnd(?float $v, int $d = 1): ?float
{
    return $v === null ? null : round($v, $d);
}

/**
 * DWD-Umlaute sind im Header transliteriert (Wuerttemberg, Thueringen).
 *
 * @param string $id Regionsname aus dem DWD-Header
 * @return string Anzeigename mit Umlauten
 */
function regionLabel(string $id): string
{
    return str_replace('ue', 'ü', $id);
}

/* ------------------------------------------------------------------ Gebietsmittel */

/**
 * Parst regional_averages_tm_*.txt.
 *
 * Aufbau: Zeile 1 = Titel inkl. "erstellt am: YYYYMMDD", Zeile 2 = Header
 * "Jahr;Monat|autumn;Brandenburg/Berlin;…;Deutschland;" (Semikolon am Ende →
 * leere letzte Spalte), danach eine Zeile pro Jahr mit Dezimalpunkt und
 * Leerzeichen-Padding. Spalten werden NICHT nach Position, sondern über den
 * Header-Namen aufgelöst. Fehlwerte (<= -900) werden zu null.
 *
 * @param string $txt Rohinhalt der Datei
 * @return array{created: ?string, regions: list<string>, rows: array<int, array<string, ?float>>}
 */
function parseRegional(string $txt): array
{
    $lines = preg_split('/\R/', trim($txt));
    preg_match('/erstellt am:\s*(\d{8})/', $lines[0] ?? '', $m);
    $header  = array_map('trim', explode(';', $lines[1] ?? ''));
    $regions = array_values(array_filter(array_slice($header, 2), static fn($n) => $n !== ''));
    $rows    = [];
    foreach (array_slice($lines, 2) as $line) {
        $cells = explode(';', $line);
        if (count($cells) < 3) {
            continue;
        }
        $year = (int) $cells[0];
        foreach ($regions as $i => $name) {
            $raw = trim($cells[$i + 2] ?? '');
            $val = $raw === '' ? null : (float) $raw;
            $rows[$year][$name] = ($val === null || $val <= -900) ? null : $val;
        }
    }
    return ['created' => $m[1] ?? null, 'regions' => $regions, 'rows' => $rows];
}

/**
 * Jahreszeitreihe einer Region aus einer DWD-Gebietsmittel-Datei.
 *
 * @param string $file Pfad relativ zu regional_averages_DE/
 * @param string $region Name aus dem DWD-Header, z. B. 'Deutschland'
 * @return array{series: array<int, ?float>, created: ?string, regions: list<string>} Jahr → Wert
 * @throws ApiError 400 bei unbekannter Region
 */
function regionalSeries(string $file, string $region): array
{
    $p = parseRegional(Dwd::text(DWD_BASE . 'regional_averages_DE/' . $file));
    if (!in_array($region, $p['regions'], true)) {
        throw new ApiError("Unbekannte Region '$region'.", 400);
    }
    return [
        'series'  => array_map(static fn($row) => $row[$region] ?? null, $p['rows']),
        'created' => $p['created'],
        'regions' => $p['regions'],
    ];
}

/**
 * Mittelwert der Jahresreihe je Referenzperiode (auf 2 Nachkommastellen gerundet).
 *
 * @param array<int, ?float> $series Jahr → Wert
 * @return array<string, ?float> Baseline-Schlüssel → Mittel; null, wenn die Periode keine Werte enthält
 */
function baselineMeans(array $series): array
{
    $out = [];
    foreach (BASELINES as $key => [$from, $to]) {
        $out[$key] = rnd(mean(array_filter($series, static fn($y) => $y >= $from && $y <= $to, ARRAY_FILTER_USE_KEY)), 2);
    }
    return $out;
}

/**
 * Monats-, Herbst- und Langzeitwerte der Gebietsmittel.
 *
 * @param string $region Name aus dem DWD-Header
 * @param string $baseline Schlüssel aus BASELINES
 * @return array{monthly: list<array>, history: list<array{year: int, value: float}>, kpi: array, created: ?string, regions: list<array{id: string, label: string}>}
 * @throws ApiError
 */
function buildRegional(string $region, string $baseline): array
{
    $monthly = [];
    $meta    = [];   // zuletzt geladene Monatsdatei; nur für Regionsliste/Erstellungsdatum
    // 1) Einzelmonate September–November
    foreach (MONTHS as $mm => $label) {
        $s         = regionalSeries("monthly/air_temperature_mean/regional_averages_tm_$mm.txt", $region);
        $meta      = $s;
        $monthly[] = ['key' => (string) $mm, 'label' => $label, 'value' => $s['series'][TARGET_YEAR] ?? null, 'refs' => baselineMeans($s['series'])];
    }
    // 2) Herbst gesamt (saisonale DWD-Datei) als letzte Zeile der Monatstabelle
    $a         = regionalSeries('seasonal/air_temperature_mean/regional_averages_tm_autumn.txt', $region);
    $value     = $a['series'][TARGET_YEAR] ?? null;
    $refs      = baselineMeans($a['series']);
    $monthly[] = ['key' => 'autumn', 'label' => 'Herbst gesamt', 'value' => $value, 'refs' => $refs];
    $ref       = $refs[$baseline];   // Vergleichswert der gewählten Baseline
    // 3) Langzeitreihe aller Herbstmittel ohne Lücken (Basis für Chart 3 und Rang)
    $history = [];
    foreach ($a['series'] as $year => $v) {
        if ($v !== null) {
            $history[] = ['year' => $year, 'value' => $v];
        }
    }
    // Rang 1 = wärmster Herbst der Reihe; Gleichstände teilen sich den besseren Rang
    $rank = $value === null ? null : 1 + count(array_filter($history, static fn($h) => $h['value'] > $value));

    return [
        'monthly'  => $monthly,
        'history'  => $history,
        'kpi'      => ['value' => $value, 'ref' => $ref, 'diff' => $value !== null && $ref !== null ? rnd($value - $ref) : null, 'rank' => $rank, 'of' => count($history)],
        'created'  => $a['created'],
        'regions'  => array_map(static fn($r) => ['id' => $r, 'label' => regionLabel($r)], $meta['regions']),
    ];
}

/* ------------------------------------------------------------------ Stationen */

/**
 * Stationsliste (nur Stationen mit Daten im Zieljahr).
 * Fixbreite-Datei in Latin-1; Name/Bundesland sind durch ≥2 Leerzeichen getrennt.
 *
 * @return array<string, array{id: string, name: string, state: string, from: int, height: int}>
 */
function stationList(): array
{
    $txt  = mb_convert_encoding(Dwd::text(KL_BASE . 'recent/KL_Tageswerte_Beschreibung_Stationen.txt'), 'UTF-8', 'ISO-8859-1');
    $list = [];
    foreach (preg_split('/\R/', $txt) as $line) {
        if (preg_match('/^(\d{5})\s+(\d{4})\d{4}\s+(\d{8})\s+(-?\d+)\s+[\d.]+\s+[\d.]+\s+(.+?)\s{2,}(.+?)\s{2,}/u', $line, $m)
            && (int) substr($m[3], 0, 4) >= TARGET_YEAR) {
            $list[$m[1]] = ['id' => $m[1], 'name' => $m[5], 'state' => $m[6], 'from' => (int) $m[2], 'height' => (int) $m[4]];
        }
    }
    return $list;
}

/**
 * Liest produkt_klima_tag_*.txt aus einem DWD-ZIP.
 * Header-Spalten werden per Name aufgelöst (MESS_DATUM, TMK, TNK, TXK);
 * -999 = Fehlwert → null.
 *
 * TMK = Tagesmittel, TNK = Tagesminimum, TXK = Tagesmaximum der Lufttemperatur in 2 m Höhe (°C).
 *
 * @param string $zipPath Pfad der lokalen ZIP-Datei (Cache)
 * @return array<string, array{0: ?float, 1: ?float, 2: ?float}> 'YYYYMMDD' → [tmk, tnk, txk]
 * @throws ApiError 502 bei beschädigtem ZIP, fehlender Produktdatei oder fehlender Spalte
 */
function parseStationZip(string $zipPath): array
{
    // Das ZIP enthält auch Metadaten-Dateien; relevant ist nur produkt_klima_tag_*.txt
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new ApiError('Stations-ZIP des DWD ist beschädigt.', 502);
    }
    $txt = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        if (str_starts_with((string) $zip->getNameIndex($i), 'produkt_klima_tag_')) {
            $txt = $zip->getFromIndex($i);
            break;
        }
    }
    $zip->close();
    if ($txt === null || $txt === false) {
        throw new ApiError('Keine produkt_klima_tag-Datei im ZIP.', 502);
    }

    // Spaltenindex per Header-Name: robust gegen geänderte Spaltenreihenfolge
    $lines = preg_split('/\R/', trim($txt));
    $col   = array_flip(array_map('trim', explode(';', array_shift($lines))));
    foreach (['MESS_DATUM', 'TMK', 'TNK', 'TXK'] as $need) {
        if (!isset($col[$need])) {
            throw new ApiError("Spalte $need fehlt in den Stationsdaten.", 502);
        }
    }
    // Konvertiert Rohzelle → float; Fehlwert-Marker -999 → null
    $num = static function (string $s): ?float {
        $v = (float) trim($s);
        return $v <= -900 ? null : $v;
    };
    $days = [];
    foreach ($lines as $line) {
        $c = explode(';', $line);
        if (count($c) <= $col['TXK']) {   // unvollständige/leere Zeile überspringen
            continue;
        }
        $days[trim($c[$col['MESS_DATUM']])] = [$num($c[$col['TMK']]), $num($c[$col['TNK']]), $num($c[$col['TXK']])];
    }
    return $days;
}

/**
 * historical/ (bis Ende Vorjahr) + recent/ (letzte ~500 Tage); recent überschreibt Überlappung.
 *
 * @param string $id Fünfstellige DWD-Stations-ID
 * @return array<string, array{0: ?float, 1: ?float, 2: ?float}> 'YYYYMMDD' → [tmk, tnk, txk]
 * @throws ApiError
 */
function stationDays(string $id): array
{
    $days = [];
    // Dateiname enthält den Datumsbereich → im Verzeichnislisting nachschlagen statt zu raten
    $dir  = Dwd::text(KL_BASE . 'historical/');
    if (preg_match("/tageswerte_KL_{$id}_\d{8}_\d{8}_hist\.zip/", $dir, $m)) {
        $days = parseStationZip(Dwd::path(KL_BASE . 'historical/' . $m[0]));
    }
    // array_replace: gleiche Datumsschlüssel aus recent/ überschreiben historical/
    return array_replace($days, parseStationZip(Dwd::path(KL_BASE . "recent/tageswerte_KL_{$id}_akt.zip")));
}

/**
 * Kennzahlen eines Jahres über das Fenster $mds.
 *
 * @param array<string, array> $year 'MM-DD' → [tmk, tnk, txk]
 * @param list<string> $mds Tage des Fensters als 'MM-DD'
 * @return array{n: int, sum: float, frost: int, ice: int, heat: int, hdd: float, mean: ?float}
 */
function yearStats(array $year, array $mds): array
{
    // n = Tage mit gültigem Tagesmittel, sum = Summe der Tagesmittel,
    // frost = Tmin < 0 °C, ice = Tmax < 0 °C, heat = Heiztage, hdd = Heizgradtage
    $s = ['n' => 0, 'sum' => 0.0, 'frost' => 0, 'ice' => 0, 'heat' => 0, 'hdd' => 0.0];
    foreach ($mds as $md) {
        [$tmk, $tnk, $txk] = $year[$md] ?? [null, null, null];
        // Frost-/Eistage zählen auch ohne gültiges Tagesmittel (eigene Messgrößen)
        if ($tnk !== null && $tnk < 0.0) {
            $s['frost']++;
        }
        if ($txk !== null && $txk < 0.0) {
            $s['ice']++;
        }
        if ($tmk === null) {
            continue;
        }
        $s['n']++;
        $s['sum'] += $tmk;
        if ($tmk < HEAT_LIMIT) {            // Heizgradtage nach VDI 2067 (G20/15)
            $s['heat']++;
            $s['hdd'] += HEAT_ROOM - $tmk;
        }
    }
    $s['mean'] = $s['n'] ? $s['sum'] / $s['n'] : null;
    return $s;
}

/**
 * Tagesreihe + KPIs für das Zieljahr gegen die Referenzjahre.
 *
 * Datumszuordnung: Jeder Tag wird über seinen Schlüssel 'MM-DD' den Referenzjahren
 * zugeordnet, nicht über den Tag des Jahres. Dadurch verschieben Schaltjahre nichts
 * (der 1. Oktober ist immer '10-01'). Der Herbst enthält keinen 29. Februar; bei
 * Fenstern über den Februar bekäme '02-29' automatisch nur die Schaltjahre als Basis.
 * Das Fenster endet am letzten Messtag des Zieljahres, damit Referenzjahre exakt
 * dieselben Kalendertage umfassen (kein Äpfel-Birnen-Vergleich bei laufender Saison).
 *
 * @param array<string, array{0: ?float, 1: ?float, 2: ?float}> $days 'YYYYMMDD' → [tmk, tnk, txk]
 * @param string $baseline Schlüssel aus BASELINES
 * @param string $season Schlüssel aus SEASONS
 * @return array{daily: list<array>, kpi: array, window: array{start: string, end: string, last_measurement: string}}
 * @throws ApiError 422 bei fehlenden Zieljahr- oder Referenzdaten
 */
function buildStation(array $days, string $baseline, string $season): array
{
    // 1) Umgruppieren: Jahr → ('MM-DD' → Werte)
    $byYear = [];
    foreach ($days as $date => $v) {
        $byYear[(int) substr((string) $date, 0, 4)][substr((string) $date, 4, 2) . '-' . substr((string) $date, 6, 2)] = $v;
    }

    // 2) Letzter Tag des Zieljahres mit gültigem Tagesmittel
    $last = null;
    foreach ($byYear[TARGET_YEAR] ?? [] as $md => $v) {
        if ($v[0] !== null && ($last === null || $md > $last)) {
            $last = $md;
        }
    }
    [$start, $endCfg] = SEASONS[$season];
    if ($last === null || $last < $start) {
        throw new ApiError('Für diese Station liegen noch keine Tageswerte im gewählten Zeitraum ' . TARGET_YEAR . ' vor.', 422);
    }
    $end = min($endCfg, $last);

    // 3) Alle Kalendertage des Fensters als 'MM-DD'; 2001 (kein Schaltjahr) dient nur als Zählhilfe
    $mds = [];
    for ($d = new DateTimeImmutable('2001-' . $start); $d->format('m-d') <= $end; $d = $d->modify('+1 day')) {
        $mds[] = $d->format('m-d');
    }

    // 4) Referenzjahre mit ausreichender Datenabdeckung auswählen
    [$from, $to] = BASELINES[$baseline];
    $ref = [];
    for ($y = $from; $y <= $to; $y++) {
        $st = yearStats($byYear[$y] ?? [], $mds);
        if ($st['n'] >= MIN_COVERAGE * count($mds)) {
            $ref[$y] = $st;
        }
    }
    if (!$ref) {
        throw new ApiError("Station hat keine ausreichenden Daten für die Referenzperiode $from–$to.", 422);
    }

    // Tagesbasis: Mittel, Min, Max der Tagesmittel je 'MM-DD' über alle Referenzjahre
    $perDay = [];
    foreach (array_keys($ref) as $y) {
        foreach ($mds as $md) {
            $t = $byYear[$y][$md][0] ?? null;
            if ($t !== null) {
                $perDay[$md][] = $t;
            }
        }
    }
    // Tag nur auswerten, wenn mindestens die Hälfte der verwendbaren Referenzjahre einen Wert hat
    $daily = [];
    foreach ($mds as $md) {
        $r   = $perDay[$md] ?? [];
        $ok  = count($r) >= max(1, (int) ceil(count($ref) / 2));
        $tmk = $byYear[TARGET_YEAR][$md][0] ?? null;
        $rm  = $ok ? mean($r) : null;
        $daily[] = [
            'date'     => TARGET_YEAR . '-' . $md,
            'tmk'      => $tmk,
            'tnk'      => $byYear[TARGET_YEAR][$md][1] ?? null,
            'txk'      => $byYear[TARGET_YEAR][$md][2] ?? null,
            'ref_tmk'  => rnd($rm),
            'ref_min'  => $ok ? min($r) : null,
            'ref_max'  => $ok ? max($r) : null,
            'anomaly'  => $tmk !== null && $rm !== null ? rnd($tmk - $rm) : null,
        ];
    }

    // 5) KPIs: Zieljahr gegen das Mittel der verwendbaren Referenzjahre
    $cur = yearStats($byYear[TARGET_YEAR] ?? [], $mds);
    $kpi = [];
    foreach (['mean', 'frost', 'ice', 'heat', 'hdd'] as $k) {
        $refAvg   = mean(array_column($ref, $k));
        $kpi[$k]  = ['value' => rnd($cur[$k]), 'ref' => rnd($refAvg), 'diff' => $cur[$k] !== null && $refAvg !== null ? rnd($cur[$k] - $refAvg) : null];
    }
    $kpi['coverage'] = ['days_valid' => $cur['n'], 'days_total' => count($mds), 'ref_years' => count($ref), 'ref_years_requested' => $to - $from + 1];

    return ['daily' => $daily, 'kpi' => $kpi, 'window' => ['start' => $start, 'end' => $end, 'last_measurement' => TARGET_YEAR . '-' . $last]];
}

/* ------------------------------------------------------------------ Endpunkt */

/**
 * Validiert Query-Parameter gegen Whitelists; Region wird später gegen DWD-Header geprüft.
 *
 * @return array{region: string, station: string, baseline: string, season: string}
 * @throws ApiError 400 bei ungültigen Parametern
 */
function readParams(): array
{
    $region   = (string) ($_GET['region'] ?? DEFAULT_REGION);
    $station  = (string) ($_GET['station'] ?? DEFAULT_STATION);
    $baseline = (string) ($_GET['baseline'] ?? '1991_2020');
    $season   = (string) ($_GET['season'] ?? 'meteorological');
    if (!isset(BASELINES[$baseline])) {
        throw new ApiError('baseline muss 1961_1990, 1991_2020 oder 2016_2025 sein.', 400);
    }
    if (!isset(SEASONS[$season])) {
        throw new ApiError('season muss meteorological oder astronomical sein.', 400);
    }
    if (!preg_match('/^\d{5}$/', $station)) {
        throw new ApiError('station muss eine fünfstellige DWD-Stations-ID sein.', 400);
    }
    if (!preg_match('/^[\p{L}\/-]{1,60}$/u', $region)) {
        throw new ApiError('Ungültige Region.', 400);
    }
    return compact('region', 'station', 'baseline', 'season');
}

/**
 * Gibt $data als JSON aus und beendet das Skript.
 *
 * @param array $data Antwortkörper
 * @param int $status HTTP-Statuscode
 */
function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    if ($status >= 400) {
        header('Cache-Control: no-store');   // Fehler nicht im Browser/Proxy cachen
    }
    echo json_encode($data, JSON_FLAGS);
    exit;
}

/**
 * Aggregat-Cache (gleiche TTL wie Rohdaten); nicht bei veralteten Rohdaten schreiben.
 *
 * @param string $key Cache-Schlüssel
 * @param callable(): array $build Erzeugt die Daten bei Cache-Miss
 * @return array
 * @throws ApiError
 */
function cached(string $key, callable $build): array
{
    Dwd::ensureCacheDir();
    $file = CACHE_DIR . '/api_' . md5($key) . '.json';
    if (is_file($file) && time() - filemtime($file) < CACHE_TTL) {
        return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }
    $data = $build();
    if (!Dwd::$stale) {
        $tmp = tempnam(CACHE_DIR, 'tmp_');
        file_put_contents($tmp, json_encode($data, JSON_FLAGS));
        rename($tmp, $file);
    }
    return $data;
}

/* ------------------------------------------------------------------ Request-Ablauf */

// Erfolgsantworten dürfen Browser/Proxies 5 min zwischenspeichern; respond() überschreibt das bei Fehlern.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');

try {
    // Nur lesende Zugriffe; HEAD wird wie GET behandelt
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        throw new ApiError('Nur GET erlaubt.', 405);
    }
    if (!extension_loaded('curl') || !extension_loaded('zip')) {
        throw new ApiError('PHP-Erweiterungen curl und zip werden benötigt.', 500);
    }

    // Sonderfall: Stationsliste für das Autocomplete im Frontend (kein Parameter nötig)
    if (($_GET['list'] ?? '') === 'stations') {
        respond(cached('stations', static fn() => ['stations' => array_values(stationList())]));
    }

    // Hauptauswertung; Cache-Schlüssel ist die komplette, validierte Parameterkombination
    $p = readParams();
    $data = cached(json_encode($p), static function () use ($p): array {
        // Station gegen die DWD-Liste prüfen (verhindert Download-Versuche für beliebige IDs)
        $stations = stationList();
        if (!isset($stations[$p['station']])) {
            throw new ApiError("Station {$p['station']} nicht gefunden oder ohne aktuelle Daten.", 404);
        }
        $regional = buildRegional($p['region'], $p['baseline']);
        $station  = buildStation(stationDays($p['station']), $p['baseline'], $p['season']);
        [$from, $to] = BASELINES[$p['baseline']];

        return [
            'meta' => [
                'year'        => TARGET_YEAR,
                'unit'        => '°C',
                'region'      => ['id' => $p['region'], 'label' => regionLabel($p['region'])],
                'regions'     => $regional['regions'],
                'station'     => $stations[$p['station']],
                'baseline'    => ['key' => $p['baseline'], 'from' => $from, 'to' => $to],
                'season'      => ['key' => $p['season']] + $station['window'],
                'dwd_regional_created' => $regional['created'],
                'dwd_station_last_day' => $station['window']['last_measurement'],
                'generated_at'         => date(DATE_ATOM),
                'stale'                => Dwd::$stale,
            ],
            'monthly' => $regional['monthly'],
            'history' => $regional['history'],
            'daily'   => $station['daily'],
            'kpi'     => ['regional' => $regional['kpi'], 'station' => $station['kpi']],
        ];
    });
    respond($data);
} catch (ApiError $e) {
    // Erwartete Fehler: Meldung und Status direkt an den Client
    respond(['error' => $e->getMessage()], $e->getCode());
} catch (Throwable $e) {
    // Unerwartet: Details nur ins Log, nie an den Client (keine Pfade/Interna preisgeben)
    error_log('[herbst-api] ' . $e);
    respond(['error' => 'Interner Fehler bei der Auswertung.'], 500);
}
