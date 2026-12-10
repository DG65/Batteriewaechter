<?php

declare(strict_types=1);

/**
 * Nachschlagen in der mitgelieferten Batterie-Bibliothek (BWACHBibliothekDaten, erzeugt aus Battery Notes und Z-Wave JS).
 * Reine Funktionen ohne IPS. Ein Treffer ist nur ein Vorschlag: eine eigene Einstellung oder Gruppen-Regel geht immer vor.
 */
final class BWACHBibliothek
{
    /** Vergleichsform: Kleinbuchstaben, nur Buchstaben und Ziffern („FGMS-001“ = „fgms001“). */
    public static function norm(string $s): string
    {
        return (string)preg_replace('/[^a-z0-9]+/', '', strtolower($s));
    }

    public static function pairKey(string $manufacturer, string $model): string
    {
        return 'm:' . self::norm($manufacturer) . '|' . self::norm($model);
    }

    public static function idKey(string $modelId): string
    {
        return 'i:' . self::norm($modelId);
    }

    /** Z-Wave-Kennung, wie ZW_GetInformation sie liefert („010F“) oder Z-Wave JS sie schreibt („0x010f“). */
    public static function zwaveKey(string $manufacturer, string $type, string $product): string
    {
        $h = function (string $x): string {
            $x = strtolower(trim($x));
            if (strpos($x, '0x') === 0) {
                $x = substr($x, 2);
            }
            return str_pad($x, 4, '0', STR_PAD_LEFT);
        };
        return 'z:' . $h($manufacturer) . ':' . $h($type) . ':' . $h($product);
    }

    /**
     * Taugt eine Modellnummer allein als Schlüssel? Nur mit Buchstabe UND Ziffer und mindestens 5 Zeichen
     * (S3SN-0U12A ja; „32773“ als Matter-Produktnummer nein, die wiederholt sich bei anderen Herstellern).
     */
    public static function usableId(string $id): bool
    {
        $n = self::norm($id);
        return strlen($n) >= 5 && preg_match('/[a-z]/', $n) === 1 && preg_match('/[0-9]/', $n) === 1;
    }

    /**
     * Erster Treffer unter den Schlüsseln, in der übergebenen Reihenfolge.
     *
     * @param string[] $keys
     * @param array<string,string>|null $data Schlüssel => 'zelltyp*anzahl' (null = mitgelieferte Daten)
     * @return array|null ['cell'=>string,'cells'=>int,'key'=>string]
     */
    public static function lookup(array $keys, ?array $data = null): ?array
    {
        $data = $data ?? BWACHBibliothekDaten::KEYS;
        foreach ($keys as $k) {
            if (isset($data[$k])) {
                [$cell, $n] = explode('*', $data[$k]) + [1 => '1'];
                return ['cell' => $cell, 'cells' => max(1, (int)$n), 'key' => $k];
            }
        }
        return null;
    }

    /** Gleiche Bauform? (AAA-Alkali und AAA-Akku ja; AA und AAA nein.) Dann darf die Anzahl aus der Bibliothek übernommen werden. */
    public static function sameForm(string $a, string $b): bool
    {
        $f = function (string $t): string {
            return (string)preg_replace('/_(alkali|nimh|lithium)$/', '', $t);
        };
        return $f($a) === $f($b);
    }

    /**
     * Zelltyp und Anzahl für ein Gerät zusammenführen.
     * Vorrang: Nutzer (Einstellung/Regel) → was das Gerät selbst meldet → Bibliothek.
     * Die Anzahl aus der Bibliothek gilt nur, wenn der Nutzer keinen Zelltyp gesetzt hat und die Bauform passt.
     *
     * @param array{cell:string,cells:int} $user  eigene Einstellung (cell = unbekannt, wenn nicht gesetzt)
     * @param string|null $device Zelltyp aus der Ersatz-Beschreibung des Geräts
     * @param array|null $lib     Treffer aus lookup()
     * @return array ['cell'=>string,'cells'=>int,'src'=>''|'device'|'library']
     */
    public static function merge(array $user, string $unknown, ?string $device, ?array $lib): array
    {
        if ($user['cell'] !== $unknown) {
            return ['cell' => $user['cell'], 'cells' => (int)$user['cells'], 'src' => ''];
        }
        if ($device !== null) {
            $cells = ($lib !== null && self::sameForm($device, $lib['cell'])) ? (int)$lib['cells'] : (int)$user['cells'];
            return ['cell' => $device, 'cells' => $cells, 'src' => 'device'];
        }
        if ($lib !== null) {
            return ['cell' => $lib['cell'], 'cells' => (int)$lib['cells'], 'src' => 'library'];
        }
        return ['cell' => $unknown, 'cells' => (int)$user['cells'], 'src' => ''];
    }
}
