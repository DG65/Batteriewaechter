<?php
/**
 * bibliothek-bauen.php — Erzeugt Batteriewaechter/BWACHBibliothekDaten.php aus zwei freien Quellen (beide MIT):
 *
 *   1. Battery-Notes-Bibliothek (Andrew Jackson, github.com/andrew-codechimp/HA-Battery-Notes, library/library.json):
 *      Hersteller + Modell → Batterietyp und Anzahl.
 *   2. Gerätedatenbank von Z-Wave JS (AlCalzone, github.com/zwave-js/zwave-js, packages/config/config):
 *      Z-Wave-Kennung (Hersteller/Produkttyp/Produkt, hexadezimal) → Hersteller und Modell, wie Home Assistant sie nennt.
 *      Damit wird eine Kennung aus ZW_GetInformation einem Eintrag der Bibliothek zugeordnet.
 *
 * Aufruf:  php .tools/bibliothek-bauen.php <library.json> <zwave-js packages/config/config>
 * Die Quellen werden nicht ins Repo übernommen, nur das Ergebnis. Vor jedem Release neu erzeugen.
 */
require __DIR__ . '/../Batteriewaechter/BWACHZelle.php';
require __DIR__ . '/../Batteriewaechter/BWACHBibliothek.php';

[$_, $libPath, $zwDir] = $argv + [null, null, null];
if (!$libPath || !$zwDir) {
    fwrite(STDERR, "Aufruf: php .tools/bibliothek-bauen.php <library.json> <zwave-js config-Ordner>\n");
    exit(1);
}

/** Batterietyp der Bibliothek → eigener Zelltyp; was nicht passt (Akku fest eingebaut, „Manual“ …), fällt weg. */
function zelle(string $t): ?string
{
    return BWACHZelle::fromDescription($t);
}

$keys = [];      // Schlüssel => 'zelltyp*anzahl'
$clash = [];     // Schlüssel mit widersprüchlichen Angaben
$put = function (string $k, string $v) use (&$keys, &$clash) {
    if (isset($clash[$k])) {
        return;
    }
    if (isset($keys[$k]) && $keys[$k] !== $v) {
        unset($keys[$k]);
        $clash[$k] = true;
        return;
    }
    $keys[$k] = $v;
};

$lib = json_decode((string)file_get_contents($libPath), true);
$n = 0;
foreach ($lib['devices'] as $d) {
    $cell = zelle((string)$d['battery_type']);
    if ($cell === null) {
        continue;
    }
    $n++;
    $v = $cell . '*' . max(1, (int)($d['battery_quantity'] ?? 1));
    $man = (string)$d['manufacturer'];
    foreach (array_filter([(string)$d['model'], (string)($d['model_id'] ?? '')]) as $model) {
        $k = BWACHBibliothek::pairKey($man, $model);
        $put($k, $v);
    }
    $id = (string)($d['model_id'] ?? '');
    if (BWACHBibliothek::usableId($id)) {
        $put(BWACHBibliothek::idKey($id), $v);
    }
}

// Z-Wave: Kennung → (Hersteller, Modell) → Eintrag der Bibliothek
$mans = json5((string)file_get_contents($zwDir . '/manufacturers.json'));
$zw = 0;
$zwFiles = 0;
$bad = 0;
foreach (glob($zwDir . '/devices/*/*.json') as $f) {
    $zwFiles++;
    $j = json5((string)file_get_contents($f));
    if (!is_array($j) || !isset($j['manufacturerId'], $j['devices'])) {
        $bad++;
        continue;
    }
    $man = (string)($mans[strtolower($j['manufacturerId'])] ?? $j['manufacturer'] ?? '');
    $cands = is_string($j['label'] ?? null) ? [$j['label']] : [];   // wenige Dateien führen das Label als Liste je Firmware: weglassen
    $v = null;
    foreach ($cands as $model) {
        foreach ([$man, (string)($j['manufacturer'] ?? '')] as $mm) {
            $v = $v ?? ($keys[BWACHBibliothek::pairKey($mm, $model)] ?? null);
        }
    }
    if ($v === null) {
        continue;
    }
    foreach ($j['devices'] as $dv) {
        $put(BWACHBibliothek::zwaveKey((string)$j['manufacturerId'], (string)($dv['productType'] ?? ''), (string)($dv['productId'] ?? '')), $v);
        $zw++;
    }
}

/** JSON5 der Z-Wave-JS-Dateien (Kommentare, nachgestellte Kommas) in JSON wandeln. */
function json5(string $s)
{
    $s = (string)preg_replace('~("(?:\\\\.|[^"\\\\])*")|//[^\n]*|/\*.*?\*/~s', '$1', $s);
    $s = (string)preg_replace('/,(\s*[}\]])/', '$1', $s);
    return json_decode($s, true);
}

ksort($keys);
$out = "<?php\n\ndeclare(strict_types=1);\n\n"
    . "/**\n * ERZEUGT von .tools/bibliothek-bauen.php — nicht von Hand ändern.\n *\n"
    . " * Batterietyp und Anzahl je Gerätemodell. Quellen (beide MIT-Lizenz):\n"
    . " *  - Battery Notes, Copyright (c) 2023-2026 Andrew Jackson, https://github.com/andrew-codechimp/HA-Battery-Notes\n"
    . " *  - Z-Wave JS, Copyright (c) 2018-2024 AlCalzone, https://github.com/zwave-js/zwave-js (nur Zuordnung Z-Wave-Kennung → Modell)\n"
    . " * Lizenztexte: THIRD-PARTY-NOTICES.md im Repo.\n */\n"
    . "final class BWACHBibliothekDaten\n{\n    public const STAND = '" . gmdate('Y-m-d') . "';\n\n    public const KEYS = [\n";
foreach ($keys as $k => $v) {
    $out .= '        ' . var_export($k, true) . ' => ' . var_export($v, true) . ",\n";
}
$out .= "    ];\n}\n";
file_put_contents(__DIR__ . '/../Batteriewaechter/BWACHBibliothekDaten.php', $out);
printf("Bibliothek: %d nutzbare Einträge; Z-Wave: %d Dateien (%d unlesbar), %d Kennungen zugeordnet; Schlüssel gesamt %d, widersprüchlich verworfen %d.\n",
    $n, $zwFiles, $bad, $zw, count($keys), count($clash));
