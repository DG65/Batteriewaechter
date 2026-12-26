<?php

// ===========================================================================
// BWACHMeldung — reine Meldungslogik des Batteriewächters (DG65-Toolkit).
//
// Ohne IPS-Aufrufe, wie BWACHLogik: Zustandsautomat „Meldungen ohne Nerven“,
// Ruhezeiten, Wochenbericht, Wechselerkennung, Tagebuch, Textbausteine.
//
// Grundsätze:
//   - Nicht bei jeder Prüfung wiederholen: erste Meldung, dann Erinnerung nach
//     N Tagen (kritische Geräte früher), kein Dauerfeuer.
//   - Mehrere Befunde eines Laufs werden zu EINER Nachricht gebündelt.
//   - Ruhezeiten verschieben, sie verwerfen nichts (kritische Geräte können
//     die Ruhezeit durchbrechen).
//   - Wackelnde Werte (leer → ok → leer) melden nicht jedes Mal neu: ein
//     Befund gilt erst nach einer Karenzzeit als beendet.
//   - Quittieren („getauscht“, „zurückgestellt“) unterdrückt, löscht aber nie
//     still: nach Ablauf meldet sich der Wächter wieder, wenn der Befund bleibt.
// ===========================================================================

final class BWACHMeldung
{
    public const PROB_EMPTY  = 'leer';
    public const PROB_LOW    = 'schwach';
    public const PROB_SILENT = 'still';
    public const PROB_SOON   = 'bald';     // laut Prognose bald leer (nur bei ausreichender Sicherheit)
    public const PROB_PREVENT = 'vorsorge'; // vorsorglicher Wechsel nach festem Intervall fällig (nur kritische Geräte)

    public const ACK_REPLACED = 'getauscht';
    public const ACK_SNOOZE   = 'zurueckgestellt';
    public const ACK_RETIRED  = 'ausser_betrieb';

    /** Nach „getauscht“ gibt der Wächter dem Gerät so lange Zeit, den neuen Stand zu melden. */
    public const REPLACE_GRACE_DAYS = 3;

    /** Batteriewechsel, die im Tagebuch näher beieinander liegen als so viele Tage, gelten als EIN Wechsel. */
    public const DIARY_DEDUPE_DAYS = 3;

    public const DIARY_CAP = 500;

    /** Dieselbe Erstmeldung eines Geräts höchstens einmal in diesem Zeitraum, auch wenn der Befund zwischendurch weg war. */
    public const REPEAT_BLOCK_SEC = 86400;

    /** Befunde eines Geräts, die eine Meldung auslösen (Datenqualität kommt nur in den Wochenbericht). */
    public static function problems(array $r): array
    {
        $p = [];
        if (($r['status'] ?? '') === BWACHLogik::ST_EMPTY) {
            $p[] = self::PROB_EMPTY;
        } elseif (($r['status'] ?? '') === BWACHLogik::ST_LOW) {
            $p[] = self::PROB_LOW;
        }
        if (($r['funk'] ?? '') === 'still') {
            $p[] = self::PROB_SILENT;
        }
        if (!empty($r['soon'])) {
            $p[] = self::PROB_SOON;
        }
        if (!empty($r['preventive'])) {
            $p[] = self::PROB_PREVENT;
        }
        return $p;
    }

    /** Ruhezeit: von-Stunde (einschließlich) bis bis-Stunde (ausschließlich), auch über Mitternacht. */
    public static function isQuiet(int $now, bool $enabled, int $fromHour, int $toHour): bool
    {
        if (!$enabled || $fromHour === $toHour) {
            return false;
        }
        $h = (int)date('G', $now);
        return $fromHour < $toHour ? ($h >= $fromHour && $h < $toHour) : ($h >= $fromHour || $h < $toHour);
    }

    private static function newState(int $now): array
    {
        return ['probs' => [], 'since' => $now, 'notified' => 0, 'cnt' => 0, 'esc' => false, 'gone' => 0, 'snooze' => 0];
    }

    /** Befunde aus $probs, die $have nicht abdeckt; „leer“ deckt „schwach“ mit ab. */
    public static function uncovered(array $probs, array $have): array
    {
        if (in_array(self::PROB_EMPTY, $have, true)) {
            $have[] = self::PROB_LOW;
        }
        return array_values(array_diff($probs, $have));
    }

    /**
     * Wiederholungssperre lesen: je Gerät Befund => Zeit der letzten Meldung, nur jünger als ein Tag.
     * Übernimmt das alte Format (['t' => Zeit, 'probs' => [...]]).
     */
    public static function recentLoad(array $raw, int $now): array
    {
        $out = [];
        foreach ($raw as $k => $r) {
            if (!is_array($r)) {
                continue;
            }
            if (isset($r['t'])) {
                $r = array_fill_keys(array_values((array)($r['probs'] ?? [])), (int)$r['t']);
            }
            foreach ($r as $prob => $t) {
                if (is_string($prob) && $now - (int)$t < self::REPEAT_BLOCK_SEC) {
                    $out[(string)$k][$prob] = (int)$t;
                }
            }
        }
        return $out;
    }

    /**
     * Entscheidet, was gemeldet wird.
     *
     * @param array $state   bisheriger Zustand je Geräteschlüssel
     * @param array $current Geräteschlüssel => ['probs'=>string[], 'critical'=>bool]  (nur Geräte MIT Befund)
     * @param array $p       ['remDays','critRemDays','escHours','clearHours','quiet','ignoreQuiet']
     * @return array ['state'=>…, 'events'=>['neu'=>[keys], 'erinnerung'=>[keys], 'eskalation'=>[keys]]]
     */
    public static function decide(array $state, array $current, int $now, array $p): array
    {
        $events     = ['neu' => [], 'erinnerung' => [], 'eskalation' => []];
        $remDays    = max(1, (int)($p['remDays'] ?? 7));
        $critRem    = max(1, (int)($p['critRemDays'] ?? 2));
        $escHours   = (int)($p['escHours'] ?? 24);
        $clearHours = (int)($p['clearHours'] ?? 24);
        $quietNow   = (bool)($p['quiet'] ?? false);
        $ignoreQuiet = (bool)($p['ignoreQuiet'] ?? true);
        $confirmSec  = max(0, (int)($p['confirmSec'] ?? 0));
        $recent      = self::recentLoad((array)($p['recent'] ?? []), $now);

        foreach ($current as $key => $c) {
            $key  = (string)$key;
            $known = isset($state[$key]);
            $s    = $state[$key] ?? self::newState($now);
            $probs = array_values($c['probs']);
            sort($probs);
            // Verschlechterung: ein Befund, den der bisherige nicht abdeckt („leer“ deckt „schwach“)
            $isNew = count(self::uncovered($probs, $s['probs'])) > 0;
            // Ein Befund, der verschwunden war und vor der ersten Meldung zurückkehrt, beginnt von vorn
            if ((int)$s['gone'] > 0 && (int)$s['notified'] === 0) {
                $s['since'] = $now;
            }
            $s['gone'] = 0;
            if ($isNew) {
                // Neuer oder schlimmerer Befund (z. B. von „schwach“ auf „leer“) ist eine neue Meldung.
                // Befundbeginn und Eskalation bleiben, solange das Gerät durchgehend einen Befund hat.
                $s['notified'] = 0;
                if (!$known) {
                    $s['since'] = $now;
                }
            }
            $s['probs'] = $probs;

            $quiet = $quietNow && !($ignoreQuiet && !empty($c['critical']));
            if ($now >= (int)$s['snooze'] && !$quiet) {
                if ($s['notified'] === 0) {
                    // Einzelne Ausreißer: Der Befund muss so lange anliegen; kritische Geräte melden sofort
                    if (!empty($c['critical']) || $now - (int)$s['since'] >= $confirmSec) {
                        $r = $recent[$key] ?? [];
                        if (!self::uncovered($probs, array_keys($r))) {
                            // Diese Befunde gingen vor weniger als einem Tag schon raus (Befund war kurz weg oder wechselte): nicht wiederholen
                            $s['notified'] = max($r);
                        } else {
                            $events['neu'][] = $key;
                            $s['notified'] = $now;
                            foreach ($probs as $pr) {
                                $r[$pr] = $now;
                            }
                            $recent[$key] = $r;
                        }
                        $s['cnt'] = 1;
                    }
                } else {
                    $interval = (!empty($c['critical']) ? $critRem : $remDays) * 86400;
                    if ($now - $s['notified'] >= $interval) {
                        $events['erinnerung'][] = $key;
                        $s['notified'] = $now;
                        $s['cnt']++;
                    }
                }
                if (!empty($c['critical']) && $escHours > 0 && !$s['esc'] && $s['notified'] > 0
                    && $now - (int)$s['since'] >= $escHours * 3600) {
                    $events['eskalation'][] = $key;
                    $s['esc'] = true;
                }
            }
            $state[$key] = $s;
        }

        // Befund verschwunden: erst nach der Karenzzeit vergessen (wackelnde Werte)
        foreach ($state as $key => $s) {
            if (isset($current[$key]) || isset($current[(int)$key])) {
                continue;
            }
            if ($s['gone'] === 0) {
                $state[$key]['gone'] = $now;
            } elseif ($now - $s['gone'] >= $clearHours * 3600 && $now >= (int)$s['snooze']) {
                unset($state[$key]);
            }
        }
        return ['state' => $state, 'events' => $events, 'recent' => $recent];
    }

    /** Quittieren. Gibt den neuen Zustand zurück; „ausser_betrieb“ wird vom Modul separat geführt. */
    public static function acknowledge(array $state, string $key, string $action, int $now, int $snoozeDays): array
    {
        $s = $state[$key] ?? self::newState($now);
        if ($action === self::ACK_REPLACED) {
            $until = $now + self::REPLACE_GRACE_DAYS * 86400;
            $s['snooze'] = $until; $s['since'] = $until; $s['notified'] = 0; $s['esc'] = false; $s['probs'] = [];
        } elseif ($action === self::ACK_SNOOZE) {
            $until = $now + max(1, $snoozeDays) * 86400;
            $s['snooze'] = $until; $s['since'] = $until; $s['esc'] = false;
            if ($s['notified'] === 0) {
                $s['notified'] = $now;
            }
        } elseif ($action === self::ACK_RETIRED) {
            unset($state[$key]);
            return $state;
        }
        $state[$key] = $s;
        return $state;
    }

    // =====================================================================
    //  Wechselerkennung und Tagebuch
    // =====================================================================

    /**
     * @param array|null $prev ['p'=>float|null,'f'=>bool|null]  zuletzt gesehen (f = true: „schwach“)
     * @param array      $cur  dasselbe, aktuell
     * @return string|null Beschreibung des Sprungs, null = kein Wechsel
     */
    /** Ein aus der Spannung berechneter Wert gilt nur dann als neue Batterie, wenn er mindestens so hoch ist (neue Zelle). */
    public const DERIVED_MIN_PERCENT = 80;
    /** … und um mindestens so viele Prozentpunkte springt (Spannungsrauschen von 0,1 V bewegt die Kurve um bis zu 25). */
    public const DERIVED_MIN_JUMP = 40;

    /** Eine frische Batterie zeigt nahezu voll an; ein Sprung, der darunter endet, ist Erholung (TRV nach Motorlauf, Kälte). */
    public const REPLACE_MIN_PERCENT = 80;

    /** Vorher/nachher eines Tagebucheintrags (neue Einträge speichern sie, alte stehen nur im Text). */
    public static function diaryPercents(array $e): array
    {
        if (isset($e['p1'])) {
            return [isset($e['p0']) ? (float)$e['p0'] : null, (float)$e['p1']];
        }
        if (preg_match('/(-?\d+(?:[.,]\d+)?)\s*%\D+?(-?\d+(?:[.,]\d+)?)\s*%/u', (string)($e['note'] ?? ''), $m)) {
            return [(float)str_replace(',', '.', $m[1]), (float)str_replace(',', '.', $m[2])];
        }
        return [null, null];
    }

    /** Fraglicher erkannter Wechsel (Sprung endet unter der Grenze): Grund als Text, sonst null. Eingetragenes ist nie fraglich. */
    public static function diaryDoubt(array $e): ?string
    {
        if (($e['type'] ?? '') !== 'erkannt') {
            return null;
        }
        if (isset($e['fell'])) {
            return BWACHText::t('fell back to %s %% afterwards', BWACHLogik::num((float)$e['fell']));
        }
        $to = self::diaryPercents($e)[1];
        if ($to === null || $to >= self::REPLACE_MIN_PERCENT) {
            return null;
        }
        return BWACHText::t('only up to %s %%, probably the battery recovering', BWACHLogik::num($to));
    }

    /** So lange nach einem erkannten Wechsel gilt ein Rückfall unter die Grenze als Zeichen, dass es keiner war. */
    public const FALLBACK_SEC = 86400;

    /**
     * Rückfall nach erkanntem Wechsel: Index des jüngsten erkannten Eintrags des Geräts, der vor weniger als
     * FALLBACK_SEC entstand und dessen Wert jetzt wieder unter REPLACE_MIN_PERCENT liegt; sonst null.
     */
    public static function diaryFallBack(array $diary, string $key, ?float $p, int $now): ?int
    {
        if ($p === null || $p >= self::REPLACE_MIN_PERCENT) {
            return null;
        }
        for ($i = count($diary) - 1; $i >= 0; $i--) {
            $e = $diary[$i];
            if ((string)($e['key'] ?? '') !== $key) {
                continue;
            }
            if (($e['type'] ?? '') === 'erkannt' && !isset($e['fell']) && $now - (int)$e['t'] < self::FALLBACK_SEC
                && self::diaryDoubt($e) === null) {
                return $i;
            }
            return null;
        }
        return null;
    }

    /** Tagebuch ohne fragliche Einträge — für Lebensdauer, Statistik und Prognose. */
    public static function diaryClean(array $diary): array
    {
        return array_values(array_filter($diary, function ($e) { return self::diaryDoubt($e) === null; }));
    }

    public static function detectReplacement(?array $prev, array $cur, int $jumpPct, bool $derived = false): ?string
    {
        if ($prev === null) {
            return null;
        }
        if ($derived) {
            // Aus der Spannung berechnet: ein Sprung um 0,1 V ist Rauschen, keine neue Batterie
            $jumpPct = max($jumpPct, self::DERIVED_MIN_JUMP);
            if ($cur['p'] !== null && $cur['p'] < self::DERIVED_MIN_PERCENT) {
                $jumpPct = 1000;
            }
        }
        if ($prev['p'] !== null && $cur['p'] !== null && $cur['p'] - $prev['p'] >= $jumpPct && $cur['p'] >= self::REPLACE_MIN_PERCENT) {
            return BWACHText::t('Percentage jumped from %s %% to %s %%', BWACHLogik::num((float)$prev['p']), BWACHLogik::num((float)$cur['p']));
        }
        if ($prev['f'] === true && $cur['f'] === false) {
            // Mit Prozentwert auf beiden Seiten entscheidet allein der Prozentsprung oben: ein flackerndes Flag bei gleich
            // niedrigem Wert (live 04.12.2026, Comet Matter 13 %) ist kein Wechsel und löschte sonst jedes Mal die Meldesperre
            if (!$derived && $prev['p'] !== null && $cur['p'] !== null) {
                return null;
            }
            if ($derived && ($cur['p'] === null || $cur['p'] < self::DERIVED_MIN_PERCENT
                || ($prev['p'] !== null && $cur['p'] - $prev['p'] < self::DERIVED_MIN_JUMP))) {
                return null; // flackerndes Flag an der Spannungsgrenze, keine neue Batterie
            }
            return BWACHText::t('"Battery low" flag was reset');
        }
        return null;
    }

    /** Fügt dem Tagebuch einen Eintrag hinzu; Doppelte innerhalb weniger Tage werden zusammengefasst. */
    public static function diaryAdd(array $diary, array $entry): array
    {
        foreach ($diary as $e) {
            if ($e['key'] === $entry['key'] && abs($entry['t'] - $e['t']) < self::DIARY_DEDUPE_DAYS * 86400) {
                return $diary;
            }
        }
        $diary[] = $entry;
        if (count($diary) > self::DIARY_CAP) {
            $diary = array_slice($diary, -self::DIARY_CAP);
        }
        return $diary;
    }

    /**
     * Liest ein Datum „TT.MM.JJJJ“ oder „JJJJ-MM-TT“ als Zeitstempel (12:00 Uhr). Ungültige Tage (31.02.),
     * Daten in der Zukunft und Jahre vor 2015 ergeben null.
     */
    public static function parseDate(string $s, int $now): ?int
    {
        $s = trim($s);
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $s, $m)) {
            [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m)) {
            [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        } else {
            return null;
        }
        if ($y < 2015 || !checkdate($mo, $d, $y)) {
            return null;
        }
        $t = mktime(12, 0, 0, $mo, $d, $y);
        return $t > $now ? null : $t;
    }

    /** Zeitstempel des jüngsten Wechsels eines Geräts im Tagebuch, null wenn keiner erfasst ist. */
    /**
     * Die beiden jüngsten erfassten Wechsel eines Geräts.
     *
     * @return array|null ['last'=>int,'prev'=>int|null,'count'=>int]; null ohne Eintrag
     */
    public static function changeInfo(array $diary, string $key): ?array
    {
        $ts = [];
        foreach ($diary as $e) {
            if ((string)$e['key'] === $key) {
                $ts[] = (int)$e['t'];
            }
        }
        if (!$ts) {
            return null;
        }
        rsort($ts);
        return ['last' => $ts[0], 'prev' => $ts[1] ?? null, 'count' => count($ts)];
    }

    public static function lastReplacement(array $diary, string $key): ?int
    {
        $last = null;
        foreach ($diary as $e) {
            if ((string)$e['key'] === $key && ($last === null || (int)$e['t'] > $last)) {
                $last = (int)$e['t'];
            }
        }
        return $last;
    }

    /**
     * Vorsorglicher Wechsel: nach festem Intervall, auch wenn die Batterie noch gut ist.
     *
     * @param int|null $last   jüngster erfasster Wechsel (Zeitstempel) oder null
     * @param int      $months Intervall in Monaten, 0 = aus
     * @return array ['due'=>bool,'months'=>float|null (Monate seit dem Wechsel)]
     */
    public static function preventiveDue(?int $last, int $months, int $now): array
    {
        if ($months <= 0 || $last === null) {
            return ['due' => false, 'months' => $last === null ? null : round(($now - $last) / (365.25 / 12 * 86400), 1)];
        }
        $since = ($now - $last) / (365.25 / 12 * 86400);
        return ['due' => $since >= $months, 'months' => round($since, 1)];
    }

    // =====================================================================
    //  Wochenbericht
    // =====================================================================

    /** Gibt den Schlüssel der fälligen Woche („2026-W41“) zurück, sonst null. */
    public static function digestDue(int $now, bool $enabled, int $weekday, int $hour, string $lastKey): ?string
    {
        if (!$enabled) {
            return null;
        }
        $key = date('o-\WW', $now);
        if ($key === $lastKey) {
            return null;
        }
        if ((int)date('N', $now) !== $weekday || (int)date('G', $now) < $hour) {
            return null;
        }
        return $key;
    }

    // =====================================================================
    //  Texte
    // =====================================================================

    /**
     * @param string $kind  'neu' | 'erinnerung' | 'eskalation'
     * @param array  $items Liste von ['name','place','probs'=>[],'text'=>string,'critical'=>bool]
     * @return array ['title','text','sound']
     */
    public static function message(string $kind, array $items): array
    {
        $n = count($items);
        $first = $items[0];
        $anyEmpty = false;
        $anyCritical = false;
        foreach ($items as $i) {
            $anyEmpty = $anyEmpty || in_array(self::PROB_EMPTY, $i['probs'], true);
            $anyCritical = $anyCritical || !empty($i['critical']);
        }

        if ($kind === 'eskalation') {
            // Titel bleiben unter 32 Byte (Push-Grenze): der Gerätename steht im Text
            $title = $n === 1 ? BWACHText::t('❗ Unattended') : BWACHText::t('❗ %d devices unattended', $n);
        } elseif ($kind === 'erinnerung') {
            $title = $n === 1 ? BWACHText::t('🔔 Reminder') : BWACHText::t('🔔 Reminder: %d devices', $n);
        } elseif ($n === 1) {
            $p = $first['probs'];
            if (in_array(self::PROB_EMPTY, $p, true)) {
                $title = BWACHText::t('🪫 Battery empty');
            } elseif (in_array(self::PROB_LOW, $p, true)) {
                $title = BWACHText::t('⚠️ Battery low');
            } elseif (in_array(self::PROB_SILENT, $p, true)) {
                $title = BWACHText::t('🔇 Radio silence');
            } elseif (in_array(self::PROB_PREVENT, $p, true) && !in_array(self::PROB_SOON, $p, true)) {
                $title = BWACHText::t('🗓 Replace preventively');
            } else {
                $title = BWACHText::t('⏳ Battery empty soon');
            }
        } else {
            $title = BWACHText::t('🔋 %d battery notifications', $n);
        }

        $lines = [];
        foreach (array_slice($items, 0, 5) as $i) {
            $where = $i['place'] !== '' ? ' (' . $i['place'] . ')' : '';
            $lines[] = '• ' . $i['name'] . $where . ': ' . $i['text'] . (!empty($i['critical']) ? ' ❗' : '');
        }
        if ($n > 5) {
            $lines[] = BWACHText::t('… and %d more', $n - 5);
        }
        $sound = ($kind === 'eskalation' || ($anyEmpty && $anyCritical)) ? 'alarm' : 'bell';
        return ['title' => $title, 'text' => implode("\n", $lines), 'sound' => $sound];
    }

    /** Wochenbericht; $rows = Liste von ['name','place','text','urgency']. */
    public static function digest(array $sum, array $rows, array $extra = []): array
    {
        $head = (($sum['soon'] ?? 0) > 0)
            ? BWACHText::t('%d devices monitored: %d empty, %d low, %d empty soon, %d radio silence, %d with doubtful data.', $sum['total'], $sum['empty'], $sum['low'], $sum['soon'], $sum['silent'], $sum['check'])
            : BWACHText::t('%d devices monitored: %d empty, %d low, %d radio silence, %d with doubtful data.', $sum['total'], $sum['empty'], $sum['low'], $sum['silent'], $sum['check']);
        // Kennzahlen und Zusatzzeilen (Einkauf) zuerst: Push kürzt bei 256 Byte, vorn steht das Wichtigste
        $lines = [$head];
        foreach ($extra as $l) {
            $lines[] = $l;
        }
        $lines[] = '';
        $shown = 0;
        foreach ($rows as $r) {
            if ($r['urgency'] <= 0) {
                continue;
            }
            if (++$shown > 15) {
                $lines[] = BWACHText::t('… and more (all in the "Action needed" table)');
                break;
            }
            $where = $r['place'] !== '' ? ' (' . $r['place'] . ')' : '';
            $lines[] = '• ' . $r['name'] . $where . ': ' . $r['text'];
        }
        if ($shown === 0) {
            $lines[] = BWACHText::t('✅ Everything OK.');
        }
        return ['title' => BWACHText::t('🔋 Battery weekly report'), 'text' => implode("\n", $lines), 'sound' => 'bell', 'anyProblem' => $shown > 0];
    }

    /**
     * Macht aus der Meldung des SMTP-Moduls (PHP-Warnungen, z. B. „Login denied“) einen Satz, der sagt,
     * was zu tun ist. Unbekanntes wird unverändert (und als solches kenntlich) durchgereicht.
     *
     * @param string[] $warnings
     */
    public static function explainMailError(array $warnings, string $exception = ''): string
    {
        $raw = trim(implode(' / ', array_filter(array_map('trim', $warnings))) . ($exception !== '' ? ' / ' . $exception : ''));
        if ($raw === '') {
            return BWACHText::t('the SMTP module gives no reason (enabling debug on the SMTP instance shows the dialog with the server)');
        }
        $h = mb_strtolower($raw);
        if (strpos($h, 'login denied') !== false || strpos($h, 'authentication') !== false || strpos($h, 'auth failed') !== false || strpos($h, '535') !== false) {
            $why = BWACHText::t('Login rejected: user name or password of the SMTP instance is wrong (iCloud and other providers with two-factor authentication need an app-specific password)');
        } elseif (strpos($h, 'resolve') !== false || strpos($h, 'getaddrinfo') !== false) {
            $why = BWACHText::t('Server not found: check the server name of the SMTP instance');
        } elseif (strpos($h, 'timed out') !== false || strpos($h, 'timeout') !== false) {
            $why = BWACHText::t('Timeout: the mail server does not respond (check server, port and network)');
        } elseif (strpos($h, 'refused') !== false) {
            $why = BWACHText::t('Connection refused: check server or port of the SMTP instance');
        } elseif (strpos($h, 'certificate') !== false || strpos($h, 'ssl') !== false || strpos($h, 'tls') !== false) {
            $why = BWACHText::t('Encryption or certificate: check SSL setting and port of the SMTP instance');
        } elseif (strpos($h, 'recipient') !== false || strpos($h, 'rcpt') !== false) {
            $why = BWACHText::t('Recipient rejected: check the recipient address');
        } else {
            $why = BWACHText::t('Message from the SMTP module');
        }
        return BWACHText::t('%s ("%s")', $why, $raw);
    }

    /** Kürzt UTF-8-sicher auf eine Byte-Grenze (WFC_PushNotification/VISU_PostNotificationEx, SUITE.md Stolperstein 22). */
    public static function truncateBytes(string $str, int $maxBytes): string
    {
        if (strlen($str) <= $maxBytes) {
            return $str;
        }
        $result = '';
        $bytes  = 0;
        foreach (mb_str_split($str) as $char) {
            $cb = strlen($char);
            if ($bytes + $cb > $maxBytes) {
                break;
            }
            $result .= $char;
            $bytes  += $cb;
        }
        return $result;
    }
}
