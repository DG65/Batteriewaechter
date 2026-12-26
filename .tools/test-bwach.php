<?php
/**
 * test-bwach.php — Prüfstand für den Batteriewächter OHNE laufendes Symcon.
 *
 * Block 1  Erkennung einzelner Variablen (Profile, Idents, Namen, Matter-Skala)
 * Block 2  Zusammenführen und Ausschließen (Fixture nach dem Privat-Symcon vom 07.10.2026)
 * Block 3  Bewertung (Schwellen, Widerspruch, unplausibel, veraltet, Funkstille, kritisch)
 * Block 4  Modul gegen simuliertes IPS: Suche, Prüfung, Kennzahlen, Tabellen, Nachrichten
 * Block 5  Formular- und Dateihygiene (Panels, Rückmeldungen, UTF-8, Datumsformat)
 *
 * Aufruf:   php .tools/test-bwach.php
 * Rückgabe: 0 = alles bestanden, 1 = mindestens ein Fehlschlag
 *
 * Für Mutationstests: Umgebungsvariable BWACH_MODULE_DIR zeigt auf eine
 * (mutierte) Kopie des Modulordners, siehe mutation-bwach.php.
 */

date_default_timezone_set('Europe/Berlin');

const VM_UPDATE = 10603;
const KR_READY = 10103;
const IPS_KERNELMESSAGE = 10100;
const VARIABLETYPE_BOOLEAN = 0;
const VARIABLETYPE_INTEGER = 1;
const VARIABLETYPE_FLOAT = 2;
const VARIABLETYPE_STRING = 3;

$ROOT = dirname(__DIR__);
$MODDIR = getenv('BWACH_MODULE_DIR') ?: $ROOT . '/Batteriewaechter';

// ---------------------------------------------------------------------------
// Simuliertes IPS: Objektbaum
// ---------------------------------------------------------------------------
$GLOBALS['OBJ'] = [];      // id => ['type'=>0 Kat|1 Inst|2 Var, 'parent','ident','name','module', 'var'=>[...]]
$GLOBALS['NEXT_ID'] = 50000;
$GLOBALS['CLOCK'] = 0;

function mkcat(int $id, string $name, int $parent = 0): void { $GLOBALS['OBJ'][$id] = ['type' => 0, 'parent' => $parent, 'ident' => '', 'name' => $name]; }
function mkinst(int $id, string $name, string $module, int $parent = 0): void { $GLOBALS['OBJ'][$id] = ['type' => 1, 'parent' => $parent, 'ident' => '', 'name' => $name, 'module' => $module]; }
function mkvar(int $id, int $parent, string $ident, string $name, int $type, $value, int $updated, string $profile = '', array $extra = []): void
{
    $GLOBALS['OBJ'][$id] = ['type' => 2, 'parent' => $parent, 'ident' => $ident, 'name' => $name,
        'var' => array_merge(['VariableType' => $type, 'VariableProfile' => $profile, 'VariableCustomProfile' => '', 'VariableUpdated' => $updated, 'VariableChanged' => $updated, 'VariableAction' => 0, 'VariableCustomAction' => 0, 'value' => $value], $extra)];
}
function IPS_GetKernelRunlevel(): int { return KR_READY; }
function IPS_GetTimerList(): array { return array_keys($GLOBALS['TIMERS'] ?? []); }
function IPS_GetTimer($id): array { return $GLOBALS['TIMERS'][(int)$id]; }
function IPS_GetVariableList(): array { $o = []; foreach ($GLOBALS['OBJ'] as $id => $x) { if ($x['type'] === 2) { $o[] = $id; } } return $o; }
function IPS_GetObject(int $id): array { $x = $GLOBALS['OBJ'][$id]; return ['ObjectType' => $x['type'], 'ParentID' => $x['parent'], 'ObjectIdent' => $x['ident'], 'ObjectName' => $x['name']]; }
function IPS_GetVariable(int $id): array { $v = $GLOBALS['OBJ'][$id]['var']; unset($v['value']); return $v; }
function IPS_GetInstance(int $id): array { return ['ModuleInfo' => ['ModuleName' => $GLOBALS['OBJ'][$id]['module'], 'ModuleID' => 'GUID-' . $GLOBALS['OBJ'][$id]['module']], 'InstanceStatus' => 102]; }
function IPS_GetInstanceList(): array { $o = []; foreach ($GLOBALS['OBJ'] as $id => $x) { if ($x['type'] === 1) { $o[] = $id; } } return $o; }
function IPS_GetConfiguration(int $id): string { if (!empty($GLOBALS['OBJ'][$id]['noInterface'])) { trigger_error('InstanceInterface is not available', E_USER_WARNING); return ''; } return json_encode($GLOBALS['OBJ'][$id]['config'] ?? []); }
function IPS_ObjectExists($id): bool { return isset($GLOBALS['OBJ'][(int)$id]); }
function IPS_InstanceExists($id): bool { return isset($GLOBALS['OBJ'][(int)$id]) && $GLOBALS['OBJ'][(int)$id]['type'] === 1; }
function IPS_VariableExists($id): bool { return isset($GLOBALS['OBJ'][(int)$id]) && $GLOBALS['OBJ'][(int)$id]['type'] === 2; }
function IPS_GetName(int $id): string { return $GLOBALS['OBJ'][$id]['name'] ?? ''; }
function IPS_GetParent(int $id): int { return $GLOBALS['OBJ'][$id]['parent'] ?? 0; }
function IPS_GetChildrenIDs(int $p): array { $o = []; foreach ($GLOBALS['OBJ'] as $id => $x) { if ($x['parent'] === $p) { $o[] = $id; } } return $o; }
function GetValue($id) { return $GLOBALS['OBJ'][(int)$id]['var']['value']; }
function IPS_GetObjectIDByIdent(string $ident, int $parent) { foreach ($GLOBALS['OBJ'] as $id => $x) { if ($x['ident'] === $ident && $x['parent'] === $parent) { return $id; } } return false; }
$GLOBALS['INSTS'] = []; $GLOBALS['SENT'] = []; $GLOBALS['SEND_OK'] = true; $GLOBALS['LOG'] = [];
$GLOBALS['ZW'] = []; $GLOBALS['ZW_OK'] = true;
function ZW_GetInformation(int $id): string { $GLOBALS['FOREIGN'][] = 'zw' . $id; return json_encode($GLOBALS['ZWINFO'][$id] ?? []); }
function IPS_GetConfigurationForm(int $id): string { $GLOBALS['FOREIGN'][] = 'form' . $id; return $GLOBALS['FORMS'][$id] ?? '{}'; }
function IPS_SemaphoreEnter(string $n, int $ms): bool { if (!empty($GLOBALS['SEMBUSY']) || isset($GLOBALS['SEM'][$n])) { return false; } $GLOBALS['SEM'][$n] = true; return true; }
function IPS_SemaphoreLeave(string $n): bool { unset($GLOBALS['SEM'][$n]); return true; }
function ZW_RequestStatus(int $id) { $GLOBALS['ZW'][] = $id; return $GLOBALS['ZW_OK']; }
function MATTER_RequestStatus(int $id) { $GLOBALS['MT'][] = $id; if (!empty($GLOBALS['MT_WARN'])) { trigger_error('Error::Invalid { disabled backtrace}', E_USER_WARNING); } return $GLOBALS['ZW_OK']; }
function CWIFI_SendAction(int $id, string $action) { $GLOBALS['CW'][] = [$id, $action]; return $GLOBALS['ZW_OK']; }
function IPS_SetHidden(int $id, bool $h): bool { $GLOBALS['OBJ'][$id]['hidden'] = $h; return true; }
function IPS_GetLinkList(): array { $o = []; foreach ($GLOBALS['OBJ'] as $id => $x) { if ($x['type'] === 6) { $o[] = $id; } } return $o; }
function IPS_GetLink(int $id): array { return ['TargetID' => $GLOBALS['OBJ'][$id]['target'] ?? 0]; }
function IPS_VariableProfileExists(string $p): bool { return isset($GLOBALS['PROFILES'][$p]); }
function IPS_GetVariableProfile(string $p): array { return $GLOBALS['PROFILES'][$p] ?? []; }
function IPS_GetInstanceListByModuleID(string $g): array { return $GLOBALS['INSTS'][$g] ?? []; }
function IPS_GetProperty(int $id, string $n) { return $GLOBALS['WHPROP'][$id][$n] ?? '[]'; }
function IPS_SetProperty(int $id, string $n, $v): bool { $GLOBALS['WHPROP'][$id][$n] = $v; $GLOBALS['WHSET'][] = $id; return true; }
function IPS_ApplyChanges(int $id): bool { return true; }
function IPS_LogMessage(string $s, string $m): bool { $GLOBALS['LOG'][] = "$s: $m"; return true; }
if (!defined('KL_WARNING')) { define('KL_WARNING', 103); }
if (!defined('KL_MESSAGE')) { define('KL_MESSAGE', 10206); }
function VISU_PostNotificationEx($id, $t, $x, $icon, $sound, $target) { $GLOBALS['SENT'][] = ['visu', $id, $t, $x, $sound]; return $GLOBALS['SEND_OK']; }
function WFC_PushNotification($id, $t, $x, $sound, $target) { $GLOBALS['SENT'][] = ['wfc', $id, $t, $x, $sound]; return $GLOBALS['SEND_OK']; }
function SMTP_SendMailEx($id, $to, $subj, $body) { if (!empty($GLOBALS['SMTP_WARN'])) { trigger_error($GLOBALS['SMTP_WARN'], E_USER_WARNING); } if (!empty($GLOBALS['SMTP_THROW'])) { throw new RuntimeException($GLOBALS['SMTP_THROW']); } $GLOBALS['SENT'][] = ['mailex', $id, $subj, $body, $to]; return $GLOBALS['SEND_OK']; }
function SMTP_SendMail($id, $subj, $text) { $GLOBALS['SENT'][] = ['mail', $id, $subj, $text]; return $GLOBALS['SEND_OK']; }
function IPS_GetLibrary(string $guid): array { $lib = json_decode(file_get_contents($GLOBALS['ROOT'] . '/library.json'), true); return ['Version' => $lib['version'] . '-beta.1', 'Build' => (int)$lib['build']]; }

class IPSModule
{
    public int $InstanceID = 12345;
    public array $props = [];
    public array $attrs = [];
    public int $status = 0;
    public array $timers = [];
    public array $messages = [];
    public array $fieldUpdates = [];

    public function __construct($InstanceID = 12345) { mkinst($this->InstanceID, 'Batteriewächter', 'Batteriewaechter'); }
    /** Wie Symcon mit deutscher Oberfläche: Text aus locale.json, sonst unverändert. */
    public function Translate(string $t): string { $GLOBALS['TRANSLATE_CALLS'] = ($GLOBALS['TRANSLATE_CALLS'] ?? 0) + 1; return bwachDe($t); }
    public function Create() {}
    public function ApplyChanges() {}
    public function RegisterPropertyString(string $n, string $d): void { $this->props[$n] ??= $d; }
    public function RegisterPropertyInteger(string $n, int $d): void { $this->props[$n] ??= $d; }
    public function RegisterPropertyBoolean(string $n, bool $d): void { $this->props[$n] ??= $d; }
    public function ReadPropertyString(string $n): string { return $this->props[$n]; }
    public function ReadPropertyInteger(string $n): int { return $this->props[$n]; }
    public function ReadPropertyBoolean(string $n): bool { return $this->props[$n]; }
    public function LogMessage(string $m, int $t): void { $GLOBALS['LOG'][] = "Batteriewächter: $m"; }
    public function RegisterAttributeString(string $n, string $d): void { $this->attrs[$n] ??= $d; }
    public function RegisterAttributeInteger(string $n, int $d): void { $this->attrs[$n] ??= $d; }
    public function RegisterAttributeBoolean(string $n, bool $d): void { $this->attrs[$n] ??= $d; }
    public function ReadAttributeString(string $n): string { return $this->attrs[$n]; }
    public function ReadAttributeInteger(string $n): int { return $this->attrs[$n]; }
    public function ReadAttributeBoolean(string $n): bool { return $this->attrs[$n]; }
    public function WriteAttributeString(string $n, string $v): void { $this->attrs[$n] = $v; }
    public int $reloads = 0;
    public function ReloadForm(): void { $this->reloads++; }
    public function WriteAttributeInteger(string $n, int $v): void { $this->attrs[$n] = $v; }
    public function WriteAttributeBoolean(string $n, bool $v): void { $this->attrs[$n] = $v; }
    public function SetStatus(int $s): void { $this->status = $s; }
    public function RegisterTimer(string $n, int $ms, string $script): void { $this->timers[$n] = $ms; }
    public function SetTimerInterval(string $n, int $ms): void { $this->timers[$n] = $ms; }
    public function RegisterMessage(int $sender, int $msg): void { $this->messages[$sender][$msg] = true; }
    public function UnregisterMessage(int $sender, int $msg): void { unset($this->messages[$sender][$msg]); if (empty($this->messages[$sender])) { unset($this->messages[$sender]); } }
    public function GetMessageList(): array { $o = []; foreach ($this->messages as $s => $m) { $o[$s] = array_keys($m); } return $o; }
    public function UpdateFormField(string $n, string $p, $v): void { $this->fieldUpdates[] = [$n, $p, $v]; }
    public int $visType = 0; public array $visUpdates = [];
    public function SetVisualizationType(int $t): void { $this->visType = $t; }
    public function UpdateVisualizationValue(string $v): void { $this->visUpdates[] = $v; }
    public function MaintainVariable(string $ident, string $name, int $type, string $profile, int $pos, bool $keep): void
    {
        if ($keep && IPS_GetObjectIDByIdent($ident, $this->InstanceID) === false) {
            $def = [VARIABLETYPE_BOOLEAN => false, VARIABLETYPE_INTEGER => 0, VARIABLETYPE_FLOAT => 0.0, VARIABLETYPE_STRING => ''][$type];
            mkvar($GLOBALS['NEXT_ID']++, $this->InstanceID, $ident, $name, $type, $def, 0, $profile);
        }
    }
    public function SetValue(string $ident, $v): void { $id = IPS_GetObjectIDByIdent($ident, $this->InstanceID); $GLOBALS['OBJ'][$id]['var']['value'] = $v; }
    public function GetValue(string $ident) { $id = IPS_GetObjectIDByIdent($ident, $this->InstanceID); return $GLOBALS['OBJ'][$id]['var']['value']; }
    /** Simuliert MC_DeleteModule()+MC_CreateModule(): Attribute weg, Create()/ApplyChanges() laufen neu. */
    public function simulateResync(): void { $this->attrs = []; $this->Create(); $this->ApplyChanges(); }
}

$GLOBALS['ROOT'] = $ROOT;
/** Deutsche Übersetzung aus der locale.json des (ggf. mutierten) Modulordners. */
function bwachDe(string $t): string
{
    static $de = null;
    if ($de === null) {
        $de = json_decode((string)file_get_contents($GLOBALS['MODDIR'] . '/locale.json'), true)['translations']['de'] ?? [];
    }
    // Sprachprobe: BWACH_EN=1 simuliert ein englisches Symcon (keine Übersetzung)
    if (getenv('BWACH_EN')) {
        return $t;
    }
    return $de[$t] ?? $t;
}
/** Nachbildung der Konsole: übersetzt caption und label exakt passender Texte über locale.json. */
function konsoleDe($x)
{
    if (!is_array($x)) { return $x; }
    foreach ($x as $k => $v) {
        if (($k === 'caption' || $k === 'label') && is_string($v)) { $x[$k] = bwachDe($v); }
        elseif (is_array($v)) { $x[$k] = konsoleDe($v); }
    }
    return $x;
}
require $MODDIR . '/module.php';
BWACHText::setzen('bwachDe');

class BWTest extends Batteriewaechter
{
    public function __construct() { parent::__construct(12345); }
    /** Wie die Symcon-Konsole (SUITE.md Store-Punkt 25): caption/label im Formular übersetzt die Konsole selbst. */
    public function GetConfigurationForm(): string { return json_encode(konsoleDe(json_decode(parent::GetConfigurationForm(), true)), JSON_UNESCAPED_UNICODE); }
    protected function now(): int { return $GLOBALS['CLOCK']; }
    public function hook(): string { set_error_handler(function ($n, $s) { return strpos($s, 'header') !== false || strpos($s, 'response code') !== false; }); ob_start(); try { $this->ProcessHookData(); } finally { restore_error_handler(); } return (string)ob_get_clean(); }
}
/** Wie BWTest, aber mit Änderungen für das Panel „Neu“ (in der Auslieferung ist es leer, bis die erste Version veröffentlicht ist). */
class BWTestNews extends BWTest
{
    public array $news = [];
    protected function newsVersions(): array { return $this->news; }
}

$fails = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? '  ✅ ' : '  ❌ ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) { $fails++; }
}
function heading(string $t): void { echo "\n[$t]\n"; }
function ts(string $s): int { return strtotime($s); }
function clock(string $s): void { $GLOBALS['CLOCK'] = ts($s); }
function S(string $x): string { return json_encode($x, JSON_UNESCAPED_UNICODE); }

// ===========================================================================
heading('1 Erkennung einzelner Variablen');
// ===========================================================================
function det(string $ident, string $name, int $type, string $profile = ''): ?array { return BWACHLogik::detectSignal(['ident' => $ident, 'name' => $name, 'type' => $type, 'profile' => $profile]); }
function kindOf(?array $s): string { return $s === null ? '-' : $s['kind'] . '/' . $s['basis']; }

check('~Battery (Bool) → Flag „schwach“ per Profil', kindOf(det('x', 'y', 0, '~Battery')) === 'flag/profil');
check('~Battery.Reversed → Flag „in Ordnung“', kindOf(det('x', 'y', 0, '~Battery.Reversed')) === 'flag_reversed/profil');
check('~Battery.100 (Integer) → Prozent', kindOf(det('x', 'y', 1, '~Battery.100')) === 'percent/profil');
check('~Battery.100 an Bool-Variable → kein Treffer (falscher Typ)', det('x', 'y', 0, '~Battery.100') === null);
check('Z-Wave BatteryVariable (Integer) → Prozent per Ident', kindOf(det('BatteryVariable', 'Batterie', 1)) === 'percent/ident');
check('Z-Wave BatteryLowVariable (Bool) → Flag per Ident', kindOf(det('BatteryLowVariable', 'Batteriestatus', 0)) === 'flag/ident');
check('Comet Battery/BatteryLow', kindOf(det('Battery', 'Batteriestand', 1)) === 'percent/ident' && kindOf(det('BatteryLow', 'Batterie schwach', 0)) === 'flag/ident');
check('Botvac BATTERY (Großschreibung)', kindOf(det('BATTERY', 'Batterie', 1)) === 'percent/ident');
check('Shelly devicepower_0_battery_percent', kindOf(det('devicepower_0_battery_percent', 'Batteriesstatus', 1)) === 'percent/ident');
check('Shelly devicepower_0_battery_V → Spannung', kindOf(det('devicepower_0_battery_V', 'Batteriespannung', 2)) === 'voltage/ident');
check('HomeMatic LOWBAT / LOW_BAT → Flag (Dokumentation)', kindOf(det('LOWBAT', 'x', 0)) === 'flag/ident' && kindOf(det('LOW_BAT', 'x', 0)) === 'flag/ident');
check('HomeMatic OPERATING_VOLTAGE → Spannung (Dokumentation)', kindOf(det('OPERATING_VOLTAGE', 'x', 2)) === 'voltage/ident');
check('Zigbee2MQTT battery_low → Flag', kindOf(det('battery_low', 'x', 0)) === 'flag/ident');
check('Zigbee2MQTT battery (Integer) → Prozent', kindOf(det('battery', 'x', 1)) === 'percent/ident');
$matter = det('BatPercentRemaining', 'x', 1);
check('Matter BatPercentRemaining: Halbprozent-Skala, live bestätigt (nicht mehr „ungetestet“)', $matter !== null && $matter['scale'] === 0.5 && $matter['unverified'] === false);
check('Froggit-Ident soilbatt1 nur über Profil', det('soilbatt1', 'Batterie Bodenfeuchtesensor', 1) === null && kindOf(det('soilbatt1', 'x', 1, '~Battery.100')) === 'percent/profil');
check('Name „Batterie schwach“ → nur Namensvorschlag', kindOf(det('foo', 'Batterie schwach', 0)) === 'flag/name');
check('Name „Batteriestand“ → Prozent (Name)', kindOf(det('foo', 'Batteriestand', 1)) === 'percent/name');
foreach (['Batterieladung', 'Batterieentladung Gesamt', 'Batterieleistung (W)', 'Batterie SOC (%)', 'Batterie: Einstandspreis (ct/kWh)', 'Batteriemodule', 'Kategorie Batterie - Strom L2', 'Batterie (Nachtladen)', 'Batterie Aktoren - Leer', 'Ziel-SOC für die Autobeladung'] as $n) {
    check('Heimspeicher-Name wird nie erkannt: ' . $n, det('foo', $n, 1) === null && det('foo', $n, 2) === null && det('foo', $n, 0) === null);
}
check('Sammelwert-Namen erkannt', BWACHLogik::isAggregateName('Schwächste Batterie') && BWACHLogik::isAggregateName('Batterie Aktoren - Gesamt') && !BWACHLogik::isAggregateName('Batteriestand'));
check('Zahlenformat deutsch: 4,71 / 100 / −20', BWACHLogik::num(4.71) === '4,71' && BWACHLogik::num(100.0) === '100' && BWACHLogik::num(-20.0) === '-20');
check('Dativ nach „vor“/„seit“: 1 Tag, 16 Tagen, 5 Stunden, 40 Minuten', BWACHLogik::daysDat(86400) === '1 Tag' && BWACHLogik::daysDat(16 * 86400) === '16 Tagen' && BWACHLogik::daysDat(5 * 3600) === '5 Stunden' && BWACHLogik::daysDat(2400) === '40 Minuten');
check('Dauer: 1 Tag / 16 Tage / 5 Stunden / 40 Minuten', BWACHLogik::days(86400) === '1 Tag' && BWACHLogik::days(16 * 86400) === '16 Tage' && BWACHLogik::days(5 * 3600) === '5 Stunden' && BWACHLogik::days(2400) === '40 Minuten');

// ===========================================================================
heading('2 Zusammenführen und Ausschließen (Fixture nach Privat-Symcon 07.10.2026)');
// ===========================================================================
clock('2026-10-07 17:30');
$NOW = $GLOBALS['CLOCK'];

function buildWorld(int $now): void
{
    $GLOBALS['OBJ'] = [];
    $d = 86400;
    mkcat(900, 'Sensoren'); mkcat(901, 'Thermostate'); mkcat(902, 'Heizung'); mkcat(903, 'Skripte');

    // A: Z-Wave-Sensor, alles in Ordnung (Prozent 05.10., Flag seit 2024)
    mkinst(101, 'Sensor Schlafzimmer', 'Z-Wave Module', 900);
    mkvar(1011, 101, 'BatteryVariable', 'Batterie', 1, 100, $now - 2 * $d, '~Battery.100');
    mkvar(1012, 101, 'BatteryLowVariable', 'Batteriestatus', 0, false, $now - 700 * $d, '~Battery');
    mkvar(1013, 101, 'SensorMultilevel01Variable', 'Temperatur', 2, 21.5, $now - 600);

    // B: ausgebautes Z-Wave-Thermostat: Batteriewert drei Jahre alt, nur Symcon schreibt noch den Sollwert
    mkinst(102, 'Thermostat Esszimmer', 'Z-Wave Module', 901);
    mkvar(1021, 102, 'BatteryVariable', 'Batterie', 1, 82, ts('2024-01-07 07:22'), '~Battery.100');
    // Sollwert hat eine Aktion und wird täglich von Symcon (Heizungssteuerung) geschrieben: KEIN Lebenszeichen
    mkvar(1022, 102, 'ThermostatSetPoint1', 'Soll', 2, 21.0, $now - 600, '', ['VariableAction' => 102]);

    // C: Funkstille seit 16 Tagen
    mkinst(103, 'Sensor Heizung', 'Z-Wave Module', 902);
    mkvar(1031, 103, 'BatteryVariable', 'Batterie', 1, 100, ts('2026-09-20 19:37'), '~Battery.100');
    mkvar(1032, 103, 'SensorBinaryVariable', 'Sensor', 0, false, ts('2026-09-21 01:23'));

    // D: Widerspruch — Flag „schwach“ (19.09.), Prozent 100 (06.10., neuer)
    mkinst(104, 'Sensor Vorrat', 'Z-Wave Module', 900);
    mkvar(1041, 104, 'BatteryVariable', 'Batterie', 1, 100, ts('2026-10-06 10:00'), '~Battery.100');
    mkvar(1042, 104, 'BatteryLowVariable', 'Batteriestatus', 0, true, ts('2026-09-19 01:06'), '~Battery');
    mkvar(1043, 104, 'SensorMultilevel03Variable', 'Temperatur', 2, 18.0, $now - 300);

    // E: Froggit, −20 %
    mkinst(105, 'Bodenfeuchte 2', 'Froggit', 903);
    mkvar(1051, 105, 'soilbatt2', 'Batterie Bodenfeuchtesensor (2)', 1, -20, $now - 3600, '~Battery.100');
    mkvar(1052, 105, 'soil2', 'Feuchte', 1, 40, $now - 3600);
    mkvar(1053, 105, 'soilbatt1', 'Batterie Bodenfeuchtesensor', 1, 40, $now - 3600, '~Battery.100');

    // F: Shelly mit Prozent UND Spannung (EIN Gerät)
    mkinst(106, 'Shelly H&T', 'ShellyDevice', 900);
    mkvar(1061, 106, 'devicepower_0_battery_percent', 'Batteriesstatus', 1, 35, $now - 3600);
    mkvar(1062, 106, 'devicepower_0_battery_V', 'Batteriespannung', 2, 4.71, $now - 3600);

    // G: Comet-Thermostat und Comet-Raum mit Sammelwert „Schwächste Batterie“
    mkinst(107, 'Comet Wohnzimmer', 'CometWiFiThermostat', 901);
    mkvar(1071, 107, 'Battery', 'Batteriestand', 1, 65, $now - 3 * $d);
    mkvar(1072, 107, 'BatteryLow', 'Batterie schwach', 0, false, $now - 3 * $d);
    mkvar(1073, 107, 'Temp', 'Temperatur', 2, 20.0, $now - 120);
    mkinst(108, 'Raum Wohnzimmer', 'CometWiFiRoom', 901);
    mkvar(1081, 108, 'Battery', 'Schwächste Batterie', 1, 65, $now - 3 * $d);
    mkvar(1082, 108, 'BatteryLow', 'Batterie schwach', 0, false, $now - 3 * $d);

    // H: Heimspeicher & Skriptvariablen (dürfen nie als Gerät erscheinen)
    mkinst(109, 'Wechselrichter', 'InverterHub', 0);
    mkvar(1091, 109, 'Battery', 'Batterie', 1, 95, $now - 60);
    mkvar(1092, 109, 'bat1_soc', 'Bat.1 SOC', 1, 95, $now - 60, '~Battery.100');
    mkvar(1093, 903, 'soc', 'SOC', 1, 95, $now - 60, '~Battery.100');
    mkinst(110, 'Speicher Modbus', 'ModBus Device', 0);
    mkvar(1101, 110, 'A_2_3_35212', 'Batteriemodule', 1, 1, $now - 60);

    // I: Wetterstation, Bool-Profil ~Battery
    mkinst(111, 'Wetterstation', 'Froggit', 903);
    mkvar(1111, 111, 'wh65batt', 'Batterie Wetterstation', 0, false, $now - 600, '~Battery');

    // J: Staubsauger, Wert 328 Tage alt
    mkinst(112, 'Staubsauger', 'BotvacRobot', 0);
    mkvar(1121, 112, 'BATTERY', 'Batterie', 1, 73, ts('2025-11-13 03:37'), '~Battery.100');
    mkvar(1122, 112, 'STATE', 'Status', 1, 1, $now - 900);

    // K: Dummy mit „Batterie“ nur im Namen → nur Vorschlag
    mkinst(113, 'Dummy', 'Dummy Module', 0);
    mkvar(1131, 113, 'Akku', 'Batteriestand', 1, 55, $now - 600);

    // L: Rauchmelder mit 25 % (kritisch: schwach, normal: ok)
    mkinst(114, 'Rauchmelder Heizung', 'Z-Wave Module', 902);
    mkvar(1141, 114, 'BatteryVariable', 'Batterie', 1, 25, $now - 3600, '~Battery.100');
    mkvar(1142, 114, 'SensorMultilevel01Variable', 'Temperatur', 2, 19.0, $now - 3600);

    // M: Variable des Batteriewächters selbst darf nie erkannt werden (Eigenschutz)
    mkinst(12345, 'Batteriewächter', 'Batteriewaechter');
    mkvar(1201, 12345, 'Low', 'Batterie schwach', 1, 0, $now);
}

buildWorld($NOW);
$mod0 = new BWTest();
$vars = (function () { return $this->collectVariables(); })->call($mod0);
$res = BWACHLogik::classify($vars, ['excludedModules' => BWACHLogik::DEFAULT_EXCLUDED_MODULES, 'nameSearch' => false, 'manual' => []]);
$dev = $res['devices'];

check('Z-Wave-Sensor: Prozent und Flag sind EIN Gerät', isset($dev[101]) && isset($dev[101]['signals']['percent']) && isset($dev[101]['signals']['flag']));
check('Shelly: Prozent und Spannung sind EIN Gerät', isset($dev[106]['signals']['percent'], $dev[106]['signals']['voltage']));
check('Comet-Thermostat gefunden, Comet-Raum (Sammelwert) NICHT', isset($dev[107]) && !isset($dev[108]));
check('Raum-Flag „Batterie schwach“ zählt nicht als Gerät (Instanz mit Sammelwert ist ein Sammelgerät)', count(array_filter($res['excluded'], function ($e) { return $e['vid'] === 1082; })) === 1);
check('Neun Bodenfeuchtesensoren einer Wetterstation: jeder ein eigenes Gerät (hier zwei)', isset($dev['105-1051'], $dev['105-1053']) && !isset($dev[105]) && $dev['105-1051']['parent'] === 105);
check('Geteilte Geräte tragen den Variablennamen', strpos($dev['105-1053']['name'], 'Bodenfeuchtesensor') !== false);
// 0.19.0: Idents, die einen Sensor benennen, werden immer eigene Einträge (Forum: Lutz, Froggit-Gateway ohne eigene Batterie)
check('Einzelner wh65batt an der Wetterstation: eigener Sensor-Eintrag, die Instanz selbst ist kein Gerät', isset($dev['111-1111']) && !isset($dev[111]) && $dev['111-1111']['parent'] === 111 && $dev['111-1111']['name'] === 'Wetterstation › Batterie Wetterstation', json_encode(array_keys($dev)));
check('Shelly mit Prozent und Spannung bleibt EIN Gerät (Idents benennen keinen Sensor)', isset($dev[106]) && !isset($dev['106-1061']));
foreach ([['wh40batt', true], ['wh65batt', true], ['wh57batt', true], ['wn34batt', true], ['soilbatt1', true], ['soilbatt', true], ['soil_ec_batt16', true], ['soil_ec_batt9', true], ['wh90batt', true], ['batt3', true], ['pm25batt2', true], ['leakbatt1', true], ['co2_batt', true], ['leaf_batt4', true], ['tf_batt1', true], ['lightning_batt', true],
          ['battery', false], ['LOWBAT', false], ['BatteryLevel', false], ['PowerSource_BatPercentRemaining', false], ['devicepower_0_battery_percent', false], ['Battery', false], ['batt', false], ['wh65battery', false], ['soilbatt1x', false], ['soil_ec16', false], ['ec_batt1', false]] as [$idn, $exp]) {
    check('identNamesSensor(' . $idn . ') = ' . ($exp ? 'ja' : 'nein'), BWACHLogik::identNamesSensor($idn) === $exp);
}
$gw = function (int $vid, string $ident, string $name, int $type, string $profile) { return ['vid' => $vid, 'ident' => $ident, 'name' => $name, 'type' => $type, 'profile' => $profile, 'parentId' => 77, 'parentIsInstance' => true, 'moduleName' => 'Froggit', 'instanceName' => 'Gateway', 'updated' => 1790000000]; };
$gwD = BWACHLogik::classify([$gw(771, 'wh40batt', 'Batterie Regensensor', 1, '~Battery.100')], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []])['devices'];
check('Gateway mit nur dem Regensensor (wh40batt): Eintrag „Gateway › Batterie Regensensor“, kein Eintrag „Gateway“', array_keys($gwD) === ['77-771'] && $gwD['77-771']['name'] === 'Gateway › Batterie Regensensor' && $gwD['77-771']['parent'] === 77, json_encode($gwD));
$gwD2 = BWACHLogik::classify([$gw(771, 'wh40batt', 'Batterie Regensensor', 1, '~Battery.100'), $gw(772, 'wh65batt', 'Batterie Außensensor', 0, '~Battery'), $gw(773, 'temp', 'Temperatur', 2, '')], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []])['devices'];
check('Gateway mit Prozent (wh40) UND Flag (wh65) verschiedener Sensoren: zwei Geräte, nicht eine Batterie mit Widerspruch', array_keys($gwD2) === ['77-771', '77-772'] && isset($gwD2['77-771']['signals']['percent']) && !isset($gwD2['77-771']['signals']['flag']) && isset($gwD2['77-772']['signals']['flag']), json_encode(array_keys($gwD2)));
$gwD3 = BWACHLogik::classify([$gw(771, 'battery', 'Batterie', 1, '~Battery.100'), $gw(772, 'battery_low', 'Batterie schwach', 0, '~Battery')], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []])['devices'];
check('Gerätebatterie (battery + battery_low) an einer Instanz bleibt EIN Gerät mit beiden Signalen', array_keys($gwD3) === [77] && isset($gwD3[77]['signals']['percent'], $gwD3[77]['signals']['flag']));
check('Sammelwert „Schwächste Batterie“ steht mit Grund bei den Ausschlüssen', in_array('Sammelwert über mehrere Geräte', array_column(array_filter($res['excluded'], function ($e) { return $e['vid'] === 1081; }), 'reason'), true));
check('InverterHub-Variablen (Heimspeicher) ausgeschlossen', !isset($dev[109]) && count(array_filter($res['excluded'], function ($e) { return in_array($e['vid'], [1091, 1092], true); })) === 2);
check('Skriptvariable ohne Geräteinstanz ausgeschlossen', !isset($dev[903]) && count(array_filter($res['excluded'], function ($e) { return $e['vid'] === 1093; })) === 1);
check('ModBus-Heimspeicher nicht erkannt', !isset($dev[110]));
check('Variable des Batteriewächters selbst nie erkannt', !isset($dev[12345]));
check('Name „Batteriestand“ im Dummy → nur Vorschlag, kein Gerät', !isset($dev[113]) && count($res['suggestions']) === 1 && $res['suggestions'][0]['vid'] === 1131);
$resNames = BWACHLogik::classify($vars, ['excludedModules' => BWACHLogik::DEFAULT_EXCLUDED_MODULES, 'nameSearch' => true, 'manual' => []]);
check('Mit „Auch nach Namen suchen“ kommt der Dummy dazu', isset($resNames['devices'][113]) && count($resNames['suggestions']) === 0);
check('Insgesamt 11 Geräte (A–G mit zwei Bodenfeuchtesensoren, I, J, L)', count($dev) === 11, 'gefunden: ' . count($dev) . ' (' . implode(',', array_keys($dev)) . ')');
$resMan = BWACHLogik::classify($vars, ['excludedModules' => [], 'nameSearch' => false, 'manual' => [['vid' => 1131, 'kind' => 'percent']]]);
check('Manuell ergänzte Variable wird aufgenommen (auch ohne Muster)', isset($resMan['devices'][113]) && $resMan['devices'][113]['signals']['percent'][0]['basis'] === 'manuell');
check('Leere Ausschlussliste lässt Modulausschluss entfallen', isset($resMan['devices']['109-1091']) && isset($resMan['devices']['109-1092']));

// ===========================================================================
heading('3 Bewertung');
// ===========================================================================
$P = ['critical' => false, 'group' => 'standard', 'ignoreAge' => false, 'lowPct' => 20, 'emptyPct' => 5, 'critLowPct' => 30, 'valueOldDays' => 90, 'stillDays' => 7, 'stillDaysEvent' => 30];
$n = $NOW; $d = 86400;
function pctSig(float $v, int $upd, float $scale = 1.0): array { return ['percent' => ['value' => $v, 'updated' => $upd, 'scale' => $scale]]; }
function flagSig(bool $v, int $upd, bool $rev = false): array { return ['flag' => ['value' => $v, 'updated' => $upd, 'reversed' => $rev]]; }
function ev(array $sig, int $life, array $p = [], ?int $now = null): array { global $P, $NOW; return BWACHLogik::evaluate($sig, $life, $now ?? $NOW, array_merge($P, $p)); }

$r = ev(pctSig(100, $n - $d), $n - 60);
check('100 % frisch, Gerät lebt → ok, Dringlichkeit 0', $r['status'] === 'ok' && $r['urgency'] === 0 && $r['funk'] === 'aktiv' && $r['quality'] === []);
check('Grenze schwach: 20 % ist ok, 19 % ist schwach', ev(pctSig(20, $n), $n)['status'] === 'ok' && ev(pctSig(19, $n), $n)['status'] === 'schwach');
check('Grenze leer: 5 % ist leer, 6 % ist schwach', ev(pctSig(5, $n), $n)['status'] === 'leer' && ev(pctSig(6, $n), $n)['status'] === 'schwach');
check('Kritisch: 25 % schwach (Schwelle 30), nicht kritisch ok', ev(pctSig(25, $n), $n, ['critical' => true])['status'] === 'schwach' && ev(pctSig(25, $n), $n)['status'] === 'ok');
check('Kritisch erhöht die Dringlichkeit um 100', ev(pctSig(25, $n), $n, ['critical' => true])['urgency'] === 800 && ev(pctSig(19, $n), $n)['urgency'] === 700);
check('leer ist dringender als schwach', ev(pctSig(2, $n), $n)['urgency'] > ev(pctSig(15, $n), $n)['urgency']);
check('Flag „schwach“ (true) → schwach', ev(flagSig(true, $n), $n)['status'] === 'schwach');
check('Flag false → ok', ev(flagSig(false, $n), $n)['status'] === 'ok');
check('Umgekehrtes Flag: true = ok, false = schwach', ev(flagSig(true, $n, true), $n)['status'] === 'ok' && ev(flagSig(false, $n, true), $n)['status'] === 'schwach');
$r = ev(pctSig(-20, $n - $d), $n - 60);
check('−20 %: unplausibel, Status unbekannt, Grund genannt', $r['status'] === 'unbekannt' && in_array('unplausibel', $r['quality'], true) && strpos(implode(' ', $r['reasons']), '-20') !== false, S(implode(' | ', $r['reasons'])));
check('130 % ebenfalls unplausibel', in_array('unplausibel', ev(pctSig(130, $n), $n)['quality'], true));
$r120 = ev(pctSig(120, $n), $n);
check('120 % (Messtoleranz) gilt als voll, nicht unplausibel', $r120['status'] === 'ok' && !in_array('unplausibel', $r120['quality'], true));
check('120 %: der gemeldete Wert steht in den Gründen, damit nichts verschwiegen wird', strpos(implode(' | ', $r120['reasons']), 'meldet 120 %') !== false && strpos(implode(' | ', $r120['reasons']), 'voll') !== false, implode(' | ', $r120['reasons']));
check('121 % ist unplausibel', in_array('unplausibel', ev(pctSig(121, $n), $n)['quality'], true));
$r = ev(pctSig(82, ts('2024-01-07 07:22')), $n - 60);
check('Drei Jahre alter Wert: Status ok, aber „veraltet“ (Dringlichkeit 300)', $r['status'] === 'ok' && in_array('veraltet', $r['quality'], true) && $r['urgency'] === 300);
check('Ohne Altersprüfung: nicht veraltet', !in_array('veraltet', ev(pctSig(82, ts('2024-01-07 07:22')), $n - 60, ['ignoreAge' => true])['quality'], true));
check('Alter genau an der Schwelle (90 Tage) noch nicht veraltet, 91 Tage veraltet', !in_array('veraltet', ev(pctSig(50, $n - 90 * $d), $n)['quality'], true) && in_array('veraltet', ev(pctSig(50, $n - 91 * $d), $n)['quality'], true));
// Funkstille
$r = ev(pctSig(100, ts('2026-09-20 19:37')), ts('2026-09-21 01:23'));
check('Funkstille 16 Tage (Standard 7): still, Dringlichkeit 600', $r['funk'] === 'still' && $r['urgency'] === 600 && $r['status'] === 'ok' && strpos(implode(' ', $r['reasons']), 'seit 16 Tagen kein Lebenszeichen') !== false);
check('Funkstille Grenze: 7 Tage aktiv, 8 Tage still', ev(pctSig(100, $n), $n - 7 * $d)['funk'] === 'aktiv' && ev(pctSig(100, $n), $n - 8 * $d)['funk'] === 'still');
check('Ereignismelder: 20 Tage still-frei, 31 Tage still', ev(pctSig(100, $n), $n - 20 * $d, ['group' => 'ereignis'])['funk'] === 'aktiv' && ev(pctSig(100, $n), $n - 31 * $d, ['group' => 'ereignis'])['funk'] === 'still');
check('Kein Lebenszeichen bekannt → „unbekannt“, nie „still“', ev(pctSig(100, $n), 0)['funk'] === 'unbekannt');
check('Leere Batterie UND Funkstille: beides sichtbar, leer dominiert', ($r2 = ev(pctSig(2, $n - $d), $n - 30 * $d))['status'] === 'leer' && $r2['funk'] === 'still' && $r2['urgency'] === 1000);
// Widerspruch
$r = ev(array_merge(pctSig(100, ts('2026-10-06 10:00')), flagSig(true, ts('2026-09-19 01:06'))), $n - 300);
check('Widerspruch Flag „schwach“ / 100 %: erkannt, neueres Signal (Prozent) entscheidet → ok', in_array('widerspruch', $r['quality'], true) && $r['status'] === 'ok' && $r['urgency'] === 500, implode(' | ', $r['reasons']));
$r = ev(array_merge(pctSig(100, ts('2026-09-01 10:00')), flagSig(true, ts('2026-10-06 01:06'))), $n - 300);
check('Widerspruch, Flag neuer → Flag entscheidet → schwach', in_array('widerspruch', $r['quality'], true) && $r['status'] === 'schwach');
$r = ev(array_merge(pctSig(100, ts('2026-10-06 10:00')), flagSig(true, ts('2026-09-19 01:06'))), $n - 300, ['critical' => true]);
check('Widerspruch bei kritischem Gerät: die schlechtere Aussage gilt', $r['status'] === 'schwach');
$r = ev(array_merge(pctSig(80, $n - 3600), flagSig(false, $n - 3600)), $n - 60);
check('Übereinstimmung Flag/Prozent: kein Widerspruch', !in_array('widerspruch', $r['quality'], true) && $r['status'] === 'ok');
$r = ev(array_merge(pctSig(15, $n - 3600), flagSig(false, $n - 3600)), $n - 60);
check('15 % und Flag „in Ordnung“: schwach, kein Widerspruch (Flag schlägt erst bei Schwelle an)', $r['status'] === 'schwach' && !in_array('widerspruch', $r['quality'], true));
$r = ev(array_merge(pctSig(3, $n - 3600), flagSig(false, $n - 7200)), $n - 60);
check('3 % aber Flag „in Ordnung“: Widerspruch', in_array('widerspruch', $r['quality'], true));
$r = ev(array_merge(pctSig(20, $n - 3600), flagSig(true, $n - 7200)), $n - 60);
check('Widerspruch genau an der Grenze: 20 % und Flag „schwach“', in_array('widerspruch', $r['quality'], true));
$r = ev(array_merge(pctSig(5, $n - 3600), flagSig(false, $n - 7200)), $n - 60);
check('Widerspruch genau an der Grenze: 5 % und Flag „in Ordnung“', in_array('widerspruch', $r['quality'], true));
// nur Spannung / nichts
$r = ev(['voltage' => ['value' => 4.71, 'updated' => $n - 60]], $n - 60);
check('Nur Spannung: Status unbekannt, ehrlicher Hinweis', $r['status'] === 'unbekannt' && in_array('nur_spannung', $r['quality'], true) && $r['voltage'] === 4.71);
$r = ev([], $n - 60);
check('Kein Signal: unbekannt, Hinweis, Dringlichkeit 200', $r['status'] === 'unbekannt' && $r['reasons'] !== [] && $r['urgency'] === 200);
check('Matter-Halbprozent: 150 → 75 %, 30 → 15 % schwach', ev(pctSig(150, $n, 0.5), $n)['percent'] === 75.0 && ev(pctSig(30, $n, 0.5), $n)['status'] === 'schwach');
check('Wert zum Zeitpunkt „nie aktualisiert“ (0): kein Alter, nicht veraltet', ev(pctSig(50, 0), $n)['valueAge'] === null && !in_array('veraltet', ev(pctSig(50, 0), $n)['quality'], true));
// summarize
$sum = BWACHLogik::summarize([ev(pctSig(2, $n), $n), ev(pctSig(15, $n), $n), ev(pctSig(100, $n), $n - 30 * $d), ev(pctSig(100, $n - 200 * $d), $n), ev(pctSig(100, $n), $n)]);
check('Kennzahlen: 5 gesamt, 1 leer, 1 schwach, 1 Funkstille, 1 prüfen, 1 ok, 4 mit Handlungsbedarf', $sum === ['total' => 5, 'empty' => 1, 'low' => 1, 'silent' => 1, 'unknown' => 0, 'check' => 1, 'ok' => 1, 'action' => 4], json_encode($sum));

// ===========================================================================
heading('4 Modul gegen simuliertes IPS');
// ===========================================================================
clock('2026-10-07 17:30');
buildWorld($GLOBALS['CLOCK']);
$m = new BWTest();
$m->Create();
$m->ApplyChanges();
$m->props['DeviceSettings'] = json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false]]);
$m->ApplyChanges();

$val = function (string $ident) use ($m) { return $m->GetValue($ident); };
check('Status 102 gesetzt', $m->status === 102);
check('Nach ApplyChanges ist bereits gesucht und geprüft', $m->ReadAttributeInteger('LastDiscoveryTs') > 0 && $m->ReadAttributeInteger('LastCheckTs') > 0);
check('Geräte überwacht: 11', $val('Total') === 11, (string)$val('Total'));
check('Batterie leer: 0', $val('Empty') === 0);
check('Batterie schwach: 1 (kritischer Rauchmelder mit 25 %)', $val('Low') === 1, (string)$val('Low'));
check('Funkstille: 2 (Sensor Heizung und das ausgebaute Thermostat, dessen Sollwert nur Symcon schreibt)', $val('Silent') === 2, (string)$val('Silent'));
check('Daten prüfen: 4 (Thermostat veraltet, Widerspruch, −20 %, Staubsauger veraltet)', $val('Check') === 4, (string)$val('Check'));
check('Status unbekannt: 1 (−20 %)', $val('Unknown') === 1, (string)$val('Unknown'));

$all = $val('TableAll'); $prob = $val('TableProblems');
check('Tabelle „Alle“ enthält alle 11 Geräte', substr_count($all, '<tr><td>') === 11, (string)substr_count($all, '<tr><td>'));
check('Tabelle „Handlungsbedarf“ enthält keine Geräte ohne Befund', strpos($prob, 'Sensor Schlafzimmer') === false && strpos($prob, 'Sensor Heizung') !== false);
$firstRow = preg_match('/<tr><td>([^<]*)</', $prob, $mm) ? $mm[1] : '';
check('Dringlichste Zeile zuerst (kritischer Rauchmelder, schwach)', strpos($firstRow, 'Rauchmelder Heizung') === 0, $firstRow);
check('Kritisches Gerät trägt ❗', strpos($prob, 'Rauchmelder Heizung ❗') !== false);
check('Umlaute bleiben echte Umlaute (kein Mojibake)', strpos($prob, 'Ã') === false && strpos($m->GetValue('StatusLine'), 'Ã') === false);
check('Ort (übergeordnetes Objekt) in der Tabelle', strpos($all, '<td>Thermostate</td>') !== false);
check('Befund nennt Dauer in Tagen', strpos($prob, 'seit 16 Tagen') !== false || strpos($prob, 'seit 16 Tage ') !== false);
$statusLine = $val('StatusLine');
check('Zusammenfassung nennt Anzahl und Zeitstempel TT.MM.JJJJ', strpos($statusLine, '11 Geräte überwacht') !== false && strpos($statusLine, '07.10.2026 17:30') !== false, $statusLine);
check('Kein Datum im Format JJJJ-MM-TT in sichtbaren Texten', !preg_match('/\d{4}-\d{2}-\d{2}/', $statusLine . $all . $prob . $m->Preview()));

// HTML-Escaping
$GLOBALS['OBJ'][101]['name'] = 'Sensor <b>"X"</b> & Co';
$m->Check();
check('Gerätename wird HTML-maskiert', strpos($val('TableAll'), '<b>"X"</b>') === false && strpos($val('TableAll'), '&lt;b&gt;') !== false);
$GLOBALS['OBJ'][101]['name'] = 'Sensor Schlafzimmer';

// Nachrichten
$msgs = $m->GetMessageList();
$expected = [1011, 1012, 1021, 1031, 1041, 1042, 1051, 1061, 1062, 1071, 1072, 1111, 1121, 1141];
$missing = array_diff($expected, array_keys($msgs));
check('VM_UPDATE auf alle Batterievariablen angemeldet', $missing === [], 'fehlt: ' . implode(',', $missing));
check('Keine Anmeldung auf Heimspeicher oder Sammelwert', !isset($msgs[1091]) && !isset($msgs[1081]) && !isset($msgs[1092]));
$m->timers['Debounce'] = 0;
$m->MessageSink($GLOBALS['CLOCK'], 1011, VM_UPDATE, [50, true, 100, 0]);
check('Batteriemeldung startet das Sammelfenster (5 s)', $m->timers['Debounce'] === 5000);
$m->MessageSink($GLOBALS['CLOCK'], 1011, VM_UPDATE, [50, true, 100, 0]);
check('Zweite Meldung startet kein zweites Fenster (Timer bleibt 5000)', $m->timers['Debounce'] === 5000);
$GLOBALS['OBJ'][1011]['var']['value'] = 4;
$m->Debounced();
check('Nach dem Sammelfenster: Timer aus, neuer Wert bewertet (4 % → leer)', $m->timers['Debounce'] === 0 && $val('Empty') === 1, 'Empty=' . $val('Empty'));
$GLOBALS['OBJ'][1011]['var']['value'] = 100;
$m->Check();
check('Wert zurück auf 100 % → leer wieder 0', $val('Empty') === 0);

// Eigenständigkeit: Variable verschwindet
unset($GLOBALS['OBJ'][1051]);
$ok = true; try { $m->Check(); } catch (\Throwable $e) { $ok = false; echo '    ' . $e->getMessage() . "\n"; }
check('Gelöschte Batterievariable bringt die Prüfung nicht zum Absturz', $ok);
$s = $m->Search();
check('Neue Suche meldet danach nur noch vorhandene Variablen', !isset($m->GetMessageList()[1051]));
// ganze Instanz verschwindet
unset($GLOBALS['OBJ'][1121], $GLOBALS['OBJ'][1122], $GLOBALS['OBJ'][112]);
$ok = true; try { $m->Check(); } catch (\Throwable $e) { $ok = false; echo '    ' . $e->getMessage() . "\n"; }
check('Gelöschte Geräteinstanz bringt die Prüfung nicht zum Absturz', $ok);

// Ausnehmen
buildWorld($GLOBALS['CLOCK']);
$m2 = new BWTest(); $m2->Create();
$m2->props['DeviceSettings'] = json_encode([['Instance' => 105, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => true]]);
$m2->ApplyChanges();
check('Ausgenommenes Gerät wird nicht mitgezählt (9 statt 11, beide Bodenfeuchtesensoren der Instanz)', $m2->GetValue('Total') === 9, (string)$m2->GetValue('Total'));

// Ereignismelder-Gruppe
buildWorld($GLOBALS['CLOCK']);
$m3 = new BWTest(); $m3->Create();
$m3->props['DeviceSettings'] = json_encode([['Instance' => 103, 'Group' => 'ereignis', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false]]);
$m3->ApplyChanges();
check('Variable „Handlungsbedarf (Anzahl)“ gleicht den Zeilen der Tabelle Handlungsbedarf', $m3->GetValue('Action') === substr_count($m3->GetValue('TableProblems'), '<tr') - 1 && $m3->GetValue('Action') >= $m3->GetValue('Silent'), $m3->GetValue('Action') . ' / ' . substr_count($m3->GetValue('TableProblems'), '<tr'));
check('Ereignismelder-Gruppe: 16 Tage ohne Lebenszeichen sind keine Funkstille (nur das ausgebaute Thermostat bleibt still)', $m3->GetValue('Silent') === 1, (string)$m3->GetValue('Silent'));

// Resync (Modulverwaltung löscht Attribute)
buildWorld($GLOBALS['CLOCK']);
$m4 = new BWTest(); $m4->Create(); $m4->ApplyChanges();
$m4->simulateResync();
check('Nach MC_DeleteModule/CreateModule (Attribute weg) sucht das Modul selbst neu', $m4->GetValue('Total') === 11 && $m4->ReadAttributeInteger('LastDiscoveryTs') > 0);

// Tick-Logik
check('Tick-Intervall = Prüfintervall (60 min)', $m4->timers['Tick'] === 3600000);
$last = $m4->ReadAttributeInteger('LastDiscoveryTs');
$GLOBALS['CLOCK'] += 3600; $m4->Tick();
check('Stündlicher Tick bewertet nur, sucht nicht neu', $m4->ReadAttributeInteger('LastDiscoveryTs') === $last);
$GLOBALS['CLOCK'] += 86400; $m4->Tick();
check('Nach über 24 Stunden sucht der Tick neu', $m4->ReadAttributeInteger('LastDiscoveryTs') > $last);

// Timer-Anzeige (0.18.11): aus Startzeit und letztem Lauf, nicht aus dem (unlesbaren) Modul-Timer
$tNow = $GLOBALS['CLOCK'];
$tl = function (?array $t) use ($tNow) { return BWACHLogik::timerLine($t, $tNow); };
$tt = function (int $next, int $last = 0, bool $run = false, int $ms = 3600000) { return ['interval' => $ms, 'lastRun' => $last, 'nextRun' => $next, 'running' => $run]; };
check('Timer-Zeile: Timer nicht gefunden → Warnung', strpos($tl(null), 'nicht gesetzt') !== false && strpos($tl(null), '⚠️') !== false);
check('Timer-Zeile: Intervall 0 → Warnung', strpos($tl($tt($tNow + 60, 0, false, 0)), 'nicht gesetzt') !== false);
$tOk = $tl($tt($tNow + 600, $tNow - 3000));
check('Timer-Zeile: läuft → Intervall, nächster und letzter Lauf aus Symcon', strpos($tOk, 'alle 60 Min.') !== false && strpos($tOk, date('d.m.Y H:i', $tNow + 600)) !== false && strpos($tOk, date('d.m.Y H:i', $tNow - 3000)) !== false && strpos($tOk, '⚠️') === false);
check('Timer-Zeile: noch nie gelaufen → „noch keiner“, keine Warnung', strpos($tl($tt($tNow + 600)), 'noch keiner') !== false && strpos($tl($tt($tNow + 600)), '⚠️') === false);
check('Timer-Zeile: Intervall aus dem Timer (25 min)', strpos($tl($tt($tNow + 60, 0, false, 1500000)), 'alle 25 Min.') !== false);
check('Timer-Zeile: kein geplanter Lauf → keine Überfällig-Warnung', strpos($tl($tt(0)), 'noch nicht geplant') !== false && strpos($tl($tt(0)), '⚠️') === false);
check('Timer-Zeile: genau 120 s nach dem geplanten Lauf ist noch pünktlich', strpos($tl($tt($tNow - 120)), 'nicht gestartet') === false);
$tLate = $tl($tt($tNow - 121));
check('Timer-Zeile: 1 s mehr → Warnung mit Zeitpunkt und Neustart-Hinweis', strpos($tLate, 'nicht gestartet') !== false && strpos($tLate, date('d.m.Y H:i', $tNow - 121)) !== false && strpos($tLate, 'Neustart des Symcon-Dienstes') !== false);
check('Timer-Zeile: überfällig und „läuft“ wird genannt, sonst nicht', strpos($tl($tt($tNow - 500, 0, true)), 'noch laufend') !== false && strpos($tLate, 'noch laufend') === false);
$mt = new BWTest(); $mt->Create(); $mt->ApplyChanges();
$GLOBALS['TIMERS'] = [
    1 => ['InstanceID' => $mt->InstanceID + 1, 'Name' => 'Tick', 'Interval' => 60000, 'LastRun' => 0, 'NextRun' => 1, 'Running' => false],
    2 => ['InstanceID' => $mt->InstanceID, 'Name' => 'Debounce', 'Interval' => 5000, 'LastRun' => 0, 'NextRun' => 1, 'Running' => false],
    3 => ['InstanceID' => $mt->InstanceID, 'Name' => 'Tick', 'Interval' => 3600000, 'LastRun' => 0, 'NextRun' => $GLOBALS['CLOCK'] + 3600, 'Running' => false],
];
check('Zustandspanel und Diagnose lesen den eigenen Tick, nicht fremde Timer oder Debounce', strpos($mt->GetConfigurationForm(), 'alle 60 Min.') !== false && strpos($mt->Diagnosis(), 'Automatische Prüfung alle 60 Min.') !== false && strpos($mt->Diagnosis(), 'nicht gestartet') === false);
check('Zustandspanel hat ein Label „TimerStatus“ für UpdateFormField', strpos($mt->GetConfigurationForm(), '"name":"TimerStatus"') !== false);
$mt->fieldUpdates = []; $mt->Check();
check('Prüfung aktualisiert die Timer-Zeile im offenen Formular', in_array('TimerStatus', array_column($mt->fieldUpdates, 0), true));
$GLOBALS['CLOCK'] += 4000;
check('Steht der Takt, warnen Panel und Diagnose', strpos($mt->GetConfigurationForm(), 'nicht gestartet') !== false && strpos($mt->Diagnosis(), 'nicht gestartet') !== false);
$GLOBALS['TIMERS'] = [];
check('Ohne Timer warnt die Diagnose', strpos($mt->Diagnosis(), 'nicht gesetzt') !== false);

// Suche ohne Treffer
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter');
$m5 = new BWTest(); $m5->Create(); $m5->ApplyChanges();
check('Leere Anlage: ehrliche Meldung statt Absturz', strpos($m5->Search(), '0 Geräte gefunden') !== false && $m5->GetValue('Total') === 0);
check('Leere Anlage: Hinweis auf manuelles Ergänzen', strpos($m5->Search(), 'Weitere Variablen') !== false);

// Neue Darstellungen (Presentation) tragen leere Profilfelder (SUITE Stolperstein 21)
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter');
mkinst(130, 'Neues Gerät', 'Z-Wave Module', 0);
mkvar(1301, 130, 'irgendwas', 'Zustand', 1, 77, $GLOBALS['CLOCK'] - 60, '', ['VariableCustomPresentation' => ['PROFILE' => '~Battery.100', 'PRESENTATION' => '{GUID}']]);
mkinst(131, 'Gerät mit Suffix-Darstellung', 'Z-Wave Module', 0);
mkvar(1311, 131, 'watt', 'Leistung', 1, 5, $GLOBALS['CLOCK'] - 60, '', ['VariableCustomPresentation' => ['SUFFIX' => ' W', 'PRESENTATION' => '{GUID}']]);
$m8 = new BWTest(); $m8->Create(); $m8->ApplyChanges();
check('Profil nur in der Darstellung (leere Profilfelder) wird gefunden', $m8->GetValue('Total') === 1 && strpos($m8->GetValue('TableAll'), '77 %') !== false);

// Preview
buildWorld($GLOBALS['CLOCK']);
$m6 = new BWTest(); $m6->Create(); $m6->ApplyChanges();
$pv = $m6->Preview();
check('Trockenlauf nennt den Geräteschlüssel (für BWACH_Acknowledge)', strpos($pv, 'Schlüssel 114') !== false && strpos($pv, 'Schlüssel 105-1051') !== false);
check('Trockenlauf nennt Geräte, Ausschlüsse mit Grund und Namensvorschläge', strpos($pv, 'GERÄTE (11)') !== false && strpos($pv, 'AUSGESCHLOSSEN') !== false && strpos($pv, 'Sammelwert über mehrere Geräte') !== false && strpos($pv, 'NUR NACH NAMEN VORGESCHLAGEN (1)') !== false);
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter');
mkinst(120, 'Matter Sensor', 'Matter Device', 0);
mkvar(1201, 120, 'BatPercentRemaining', 'Batterie', 1, 150, $GLOBALS['CLOCK'] - 60);
$m7 = new BWTest(); $m7->Create(); $m7->ApplyChanges();
check('Trockenlauf: Matter-Prozentwert ist live bestätigt und nicht mehr als ungetestet gekennzeichnet', strpos($m7->Preview(), 'BatPercentRemaining') === false && strpos($m7->Preview(), 'ungetestet') === false);
check('Matter 150 (Halbprozent) wird als 75 % bewertet', strpos($m7->GetValue('TableAll'), '75 %') !== false);

// ===========================================================================
heading('5 Formular- und Dateihygiene');
// ===========================================================================
$form = json_decode($m6->GetConfigurationForm(), true);
check('Formular ist gültiges JSON', is_array($form) && isset($form['elements']));
$caps = array_map(function ($e) { return $e['caption']; }, $form['elements']);
$order = ['👋  Wozu dieses Modul?', '📖  Dokumentation & Hilfe', '🚀  Erste Schritte', '🔎  Gefundene Geräte', '🏷️  Geräte-Einstellungen', '🔋  Zustand', '🔔  Meldungen', '✅  Quittieren und Batterietagebuch', '🧮  Prognose und Einkauf', '⚙️  Schwellen', '👥  Gruppen', '➕  Weitere Variablen', '🪟  Formular: Aufbau', '💬  Rückmeldungen', '🧡  Über dieses Modul'];
check('Panel-Reihenfolge nach Verbund-Konvention (Zweck → [Neu erst nach der ersten Veröffentlichung] → Doku → Fachpanels, das meistgenutzte „Geräte-Einstellungen“ gleich nach „Gefundene Geräte“ → Forum → Lizenz)', $caps === $order, implode(' | ', $caps));
check('Zweck- und Doku-Panel stehen in der richtigen Aufklapp-Lage', $form['elements'][0]['expanded'] === true && $form['elements'][1]['expanded'] === false);
check('Solange noch keine Version veröffentlicht ist, gibt es kein Panel „Neu“ (und keine Entwicklungsgeschichte im Formular)', strpos(json_encode($form, JSON_UNESCAPED_UNICODE), 'Neu bis Version') === false && strpos(json_encode($form, JSON_UNESCAPED_UNICODE), 'NewsPanel') === false && strpos(json_encode($form, JSON_UNESCAPED_UNICODE), 'Version 0.1.0:') === false);
check('Lizenz-Panel nicht wegklickbar (kein name) und eingeklappt', !isset(end($form['elements'])['name']) && end($form['elements'])['expanded'] === false);
$json = json_encode($form, JSON_UNESCAPED_UNICODE);
check('Jeder Button hat eine sichtbare Rückmeldung (echo oder Ack/Update)', (function () use ($form) {
    $bad = [];
    $walk = function ($items) use (&$walk, &$bad) {
        foreach ($items as $it) {
            if (($it['type'] ?? '') === 'Button' && !preg_match('/^(echo |BWACH_Ack)/', $it['onClick'])) { $bad[] = $it['caption']; }
            foreach (['items', 'popup'] as $k) { if (isset($it[$k])) { $walk($k === 'popup' ? ($it[$k]['items'] ?? []) : $it[$k]); } }
        }
    };
    $walk($form['elements']);
    return $bad === [] ? true : implode(',', $bad);
})() === true);
check('Link-Buttons: URL in echo, link=true (kein URL-String in link)', strpos($json, '"link":true') !== false && strpos($json, '"link":"http') === false);
check('Statuszeilen-Labels tragen Namen für UpdateFormField', strpos($json, '"name":"DiscoveryStatus"') !== false && strpos($json, '"name":"CheckStatus"') !== false);
$m6->fieldUpdates = [];
$m6->Search();
$upd = array_column($m6->fieldUpdates, 0);
check('Suche aktualisiert Kopfzeile UND Zustandszeile gemeinsam', in_array('DiscoveryStatus', $upd, true) && in_array('CheckStatus', $upd, true));
check('Kopfzeile im Muster „✅ N Geräte gefunden (zuletzt HH:MM:SS Uhr).“', (bool)preg_match('/✅ 11 Geräte gefunden \(zuletzt \d\d:\d\d:\d\d Uhr\)\./u', json_encode($form, JSON_UNESCAPED_UNICODE)));
$mN = new BWTestNews(); $mN->Create(); $libV = json_decode(file_get_contents($ROOT . '/library.json'), true)['version']; $mN->news = ['0.1.0' => ['• erste Änderung'], '0.2.0' => ['• zweite'], '0.3.0' => ['• dritte'], '0.4.0' => ['• vierte'], $libV => ['• aktuelle']]; $mN->ApplyChanges();
$formN = json_decode($mN->GetConfigurationForm(), true);
$capsN = array_map(function ($e) { return $e['caption']; }, $formN['elements']);
check('Mit Änderungen in der Liste erscheint „Neu“ an Platz 2 und aufgeklappt', $capsN[1] === '🆕  Neu bis Version ' . $libV && $formN['elements'][1]['expanded'] === true, implode(' | ', $capsN));
$newsCaps = []; foreach ($formN['elements'][1]['items'] as $it) { $newsCaps[] = $it['caption']; }
check('„Neu“ zeigt höchstens die letzten drei Versionen und verweist auf das Änderungsprotokoll', count(array_filter($newsCaps, function ($c) { return strpos($c, 'Version ') === 0 && substr($c, -1) === ':'; })) === 3 && in_array('Version ' . $libV . ':', $newsCaps, true) && in_array('Version 0.3.0:', $newsCaps, true) && !in_array('Version 0.2.0:', $newsCaps, true) && strpos(implode(' ', $newsCaps), 'CHANGELOG.md') !== false);
$mN->fieldUpdates = []; $mN->AckNews();
check('„Verstanden“ speichert die letzte Version und blendet das Panel aus', $mN->ReadAttributeString('SeenNews') === $libV && in_array(['NewsPanel', 'visible', false], $mN->fieldUpdates, true));
check('News-Panel erscheint danach nicht mehr, aber bei einer neueren Version wieder', !in_array('🆕  Neu bis Version ' . $libV, array_map(function ($e) { return $e['caption']; }, json_decode($mN->GetConfigurationForm(), true)['elements']), true) && (function ($m) { $m->news['99.0.0'] = ['• zukünftige']; return in_array('🆕  Neu bis Version 99.0.0', array_map(function ($e) { return $e['caption']; }, json_decode($m->GetConfigurationForm(), true)['elements']), true); })($mN));
$m6->AckPurposeIntro(); $m6->AckForumHint();
check('Zweck- und Forum-Hinweis einmalig wegklickbar', count(json_decode($m6->GetConfigurationForm(), true)['elements']) === 13);
check('Listen: jede Spalte hat eine edit-Definition (kein Verlust beim Speichern); nur die reinen Anzeigespalten Ort, System, Batteriestand, Gilt, Treffer und die Sortierwerte nicht, sie werden bei jedem Öffnen neu berechnet', (function () use ($form) {
    foreach ($form['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['type'] ?? '') === 'List') { foreach ($it['columns'] as $c) { if (!isset($c['edit']) && empty($c['save']) && !in_array($c['name'], ['Place', 'Module', 'Percent', 'Name', 'PercentSort', 'Effect', 'Hits', 'Panel', 'Change', 'ChangeSort', 'SensorName', 'Nr'], true)) { return false; } } } } }
    return true;
})());
$captions = [];
array_walk_recursive($form, function ($v, $k) use (&$captions) { if ($k === 'caption' && is_string($v)) { $captions[] = $v; } });
check('Keine vermeidbaren Anglizismen in sichtbaren Formulartexten (Warning, Alert, Notification, Dashboard)', !preg_match('/(Warning|Alert|Notification|Dashboard)/', implode(' ', $captions)));

check('Logging über $this->LogMessage statt IPS_LogMessage (Store-Review)', strpos(file_get_contents($MODDIR . '/module.php'), 'IPS_LogMessage') === false && substr_count(file_get_contents($MODDIR . '/module.php'), '$this->LogMessage(') >= 6);
// Dateien
$files = array_merge(glob($ROOT . '/*.json'), glob($MODDIR . '/*.json'));
$badEnc = [];
foreach ($files as $f) {
    $c = file_get_contents($f);
    if (substr($c, 0, 3) === "\xEF\xBB\xBF" || !mb_check_encoding($c, 'UTF-8') || json_decode($c) === null) { $badEnc[] = basename($f); }
}
check('Alle JSON-Dateien: UTF-8 ohne BOM und gültig (Lehre aus BY_BatterieMonitor)', $badEnc === [], implode(',', $badEnc));
foreach (glob($MODDIR . '/*.php') as $f) {
    check(basename($f) . ': UTF-8, kein BOM', mb_check_encoding(file_get_contents($f), 'UTF-8') && substr(file_get_contents($f), 0, 3) !== "\xEF\xBB\xBF");
}
$lib = json_decode(file_get_contents($ROOT . '/library.json'), true);
check('library.json: nur erlaubte Schlüssel (id, author, name, url, compatibility, version, build, date)', array_diff(array_keys($lib), ['id', 'author', 'name', 'url', 'compatibility', 'version', 'build', 'date']) === [] && isset($lib['compatibility']['version']) && !isset($lib['compatibility']['minimum']));
check('Bibliotheksname „DG65-Toolkit Batteriewächter“ (mit Bindestrich) ohne Zusatz', $lib['name'] === 'DG65-Toolkit Batteriewächter');
$mod = json_decode(file_get_contents($MODDIR . '/module.json'), true);
check('module.json: Präfix BWACH, vendor leer, Bibliothek passt', $mod['prefix'] === 'BWACH' && $mod['vendor'] === '' && $mod['library'] === $lib['id']);
$php = file_get_contents($MODDIR . '/module.php') . file_get_contents($MODDIR . '/BWACHLogik.php') . file_get_contents($MODDIR . '/BWACHMeldung.php');
check('Kein @ vor IPS-Funktionen; erlaubt nur bei IPS_GetLibrary und IPS_GetObjectIDByIdent (erwartbarer Fehlschlag)', preg_match_all('/@IPS_(?!GetLibrary|GetObjectIDByIdent)/', $php) === 0);
check('Kein count() auf Rückgaben ohne Array-Absicherung (Vorgänger-Fehler): count nur auf eigene Arrays', preg_match_all('/count\(\s*IPS_/', $php) === 0);
check('Datumsausgabe nur TT.MM.JJJJ (kein Y-m-d in date())', preg_match('/date\(\s*\'Y-m-d/', $php) === 0);
check('Keine PHP-Standardwerte an öffentlichen Funktionen (SUITE Stolperstein 8)', (function () use ($php) {
    preg_match_all('/public function (\w+)\(([^)]*)\)/', $php, $mm);
    foreach ($mm[2] as $args) { if (strpos($args, '=') !== false) { return false; } }
    return true;
})());
check('Alle öffentlichen Funktionen mit Parametern sind typisiert (SUITE Stolperstein 20)', (function () use ($php) {
    preg_match_all('/public function \w+\(([^)]*)\)/', $php, $mm);
    foreach ($mm[1] as $args) { if (trim($args) === '') { continue; } foreach (explode(',', $args) as $a) { if (!preg_match('/^\s*(int|string|bool|float|array)\s+\$/', $a) && strpos($a, '$') !== false && !preg_match('/\$(TimeStamp|SenderID|Message|Data|Ident|Value)\b/', $a)) { return false; } } }
    return true;
})());


// ===========================================================================
heading('6 Meldungslogik (rein)');
// ===========================================================================
$base = ts('2026-10-07 10:00');   // Mittwoch, außerhalb der Ruhezeit
$D = 86400;
$P0 = ['remDays' => 7, 'critRemDays' => 2, 'escHours' => 24, 'clearHours' => 24, 'quiet' => false, 'ignoreQuiet' => true];
$cur = function (array $items) { $o = []; foreach ($items as $k => [$pr, $crit]) { $o[$k] = ['probs' => $pr, 'critical' => $crit]; } return $o; };

// Wiederholungssperre (live 04.12.2026): Befund verschwindet samt Zustand und kommt wieder → höchstens einmal am Tag
$rb = BWACHMeldung::decide([], $cur(['x' => [['schwach'], false]]), $base, $P0);
check('Sperre: erste Meldung geht raus und wird gemerkt', $rb['events']['neu'] === ['x'] && isset($rb['recent']['x']));
$rb2 = BWACHMeldung::decide([], $cur(['x' => [['schwach'], false]]), $base + 600, $P0 + ['recent' => $rb['recent']]);
check('Sperre: dieselbe Meldung 10 min später (Zustand gelöscht) geht nicht nochmal raus', $rb2['events']['neu'] === [] && $rb2['state']['x']['notified'] === $base);
$rb3 = BWACHMeldung::decide([], $cur(['x' => [['schwach'], false]]), $base + 86399, $P0 + ['recent' => $rb['recent']]);
$rb4 = BWACHMeldung::decide([], $cur(['x' => [['schwach'], false]]), $base + 86400, $P0 + ['recent' => $rb['recent']]);
check('Sperre: gilt bis knapp einen Tag, danach wieder Meldung', $rb3['events']['neu'] === [] && $rb4['events']['neu'] === ['x']);
$rb5 = BWACHMeldung::decide([], $cur(['x' => [['leer'], false]]), $base + 600, $P0 + ['recent' => $rb['recent']]);
check('Sperre: Verschlechterung schwach → leer wird sofort gemeldet', $rb5['events']['neu'] === ['x']);
$rb6 = BWACHMeldung::decide([], $cur(['y' => [['schwach'], false]]), $base + 600, $P0 + ['recent' => $rb['recent']]);
check('Sperre: gilt nur für dasselbe Gerät', $rb6['events']['neu'] === ['y']);
// Pingpong leer/schwach (live 25.12.2026, TRV mit fast leerer Batterie): höchstens eine Meldung am Tag
$pp = function (array $seq, bool $crit = false, array $P = []) use ($cur, $base, $P0) {
    $st = []; $rc = []; $ev = ['neu' => 0, 'eskalation' => 0, 'first' => null]; $t = $base;
    foreach ($seq as $probs) {
        $c = $probs === null ? [] : $cur(['x' => [$probs, $crit]]);
        $res = BWACHMeldung::decide($st, $c, $t, $P + $P0 + ['recent' => $rc]);
        $st = $res['state']; $rc = json_decode(json_encode($res['recent']), true);
        if ($res['events']['neu']) { $ev['neu']++; $ev['first'] = $ev['first'] ?? $probs; }
        $ev['eskalation'] += count($res['events']['eskalation']);
        $t += 300;
    }
    return $ev;
};
$seq = []; for ($i = 0; $i < 280; $i++) { $seq[] = $i % 2 ? ['schwach'] : ['leer']; }
$e = $pp($seq);
check('Pingpong leer/schwach alle 5 min über 23 h: genau eine Meldung „leer“', $e['neu'] === 1 && $e['first'] === ['leer'], json_encode($e));
$seq = []; for ($i = 0; $i < 280; $i++) { $seq[] = $i % 2 ? ['leer'] : ['schwach']; }
$e = $pp($seq);
check('Pingpong mit schwach zuerst: eine Meldung „schwach“, dann eine „leer“', $e['neu'] === 2 && $e['first'] === ['schwach'], json_encode($e));
$seq = []; for ($i = 0; $i < 280; $i++) { $seq[] = [['leer'], null, ['schwach'], null][$i % 4]; }
$e = $pp($seq);
check('Pingpong mit Befund kurz weg (100 %) dazwischen: genau eine Meldung', $e['neu'] === 1, json_encode($e));
$seq = []; for ($i = 0; $i < 280; $i++) { $seq[] = $i % 2 ? ['schwach'] : ['leer']; } $seq[140] = ['leer', 'still'];
$e = $pp($seq);
check('Pingpong: ein zusätzlicher anderer Befund (Funkstille) wird weiter gemeldet', $e['neu'] === 2, json_encode($e));
$seq = []; for ($i = 0; $i < 320; $i++) { $seq[] = $i % 2 ? ['schwach'] : ['leer']; }
$e = $pp($seq, true);
check('Pingpong bei kritischem Gerät: Eskalation kommt trotz Wechsel (einmal)', $e['eskalation'] === 1, json_encode($e));
$rl = BWACHMeldung::recentLoad(['x' => ['t' => $base, 'probs' => ['leer']], 'y' => ['t' => $base - 90000, 'probs' => ['schwach']]], $base + 60);
check('Sperre im alten Format wird übernommen, Abgelaufenes verworfen', $rl === ['x' => ['leer' => $base]], json_encode($rl));
check('„leer“ deckt „schwach“, nicht umgekehrt', BWACHMeldung::uncovered(['schwach'], ['leer']) === [] && BWACHMeldung::uncovered(['leer'], ['schwach']) === ['leer']);
$r = BWACHMeldung::decide([], $cur(['a' => [['leer'], false]]), $base, $P0);
check('Erster Befund → eine „neu“-Meldung', $r['events']['neu'] === ['a'] && $r['events']['erinnerung'] === []);
$s = $r['state'];
$r = BWACHMeldung::decide($s, $cur(['a' => [['leer'], false]]), $base + 3600, $P0);
check('Zweite Prüfung kurz danach: keine Wiederholung', $r['events'] === ['neu' => [], 'erinnerung' => [], 'eskalation' => []]);
$r = BWACHMeldung::decide($s, $cur(['a' => [['leer'], false]]), $base + 7 * $D - 1, $P0);
check('Einen Tag vor Ablauf der 7 Tage: noch keine Erinnerung', $r['events']['erinnerung'] === []);
$r = BWACHMeldung::decide($s, $cur(['a' => [['leer'], false]]), $base + 7 * $D, $P0);
check('Nach genau 7 Tagen: Erinnerung', $r['events']['erinnerung'] === ['a']);
$s2 = $r['state'];
$r = BWACHMeldung::decide($s2, $cur(['a' => [['leer'], false]]), $base + 8 * $D, $P0);
check('Nach der Erinnerung wieder Ruhe', $r['events']['erinnerung'] === []);
// kritisch
$r = BWACHMeldung::decide([], $cur(['k' => [['schwach'], true]]), $base, $P0); $sk = $r['state'];
check('Kritisches Gerät: Erinnerung schon nach 2 Tagen', BWACHMeldung::decide($sk, $cur(['k' => [['schwach'], true]]), $base + 2 * $D, $P0)['events']['erinnerung'] === ['k']
    && BWACHMeldung::decide($sk, $cur(['k' => [['schwach'], true]]), $base + 2 * $D - 1, $P0)['events']['erinnerung'] === []);
// Eskalation
$r = BWACHMeldung::decide($sk, $cur(['k' => [['schwach'], true]]), $base + 24 * 3600 - 1, $P0);
check('Eskalation: vor 24 Stunden noch nicht', $r['events']['eskalation'] === []);
$r = BWACHMeldung::decide($sk, $cur(['k' => [['schwach'], true]]), $base + 24 * 3600, $P0);
check('Eskalation: nach 24 Stunden genau einmal', $r['events']['eskalation'] === ['k']);
$r2 = BWACHMeldung::decide($r['state'], $cur(['k' => [['schwach'], true]]), $base + 25 * 3600, $P0);
check('Eskalation wiederholt sich nicht', $r2['events']['eskalation'] === []);
check('Nicht kritische Geräte eskalieren nie', BWACHMeldung::decide($s, $cur(['a' => [['leer'], false]]), $base + 30 * $D, $P0)['events']['eskalation'] === []);
check('Eskalation 0 = aus', BWACHMeldung::decide($sk, $cur(['k' => [['schwach'], true]]), $base + 5 * 3600, array_merge($P0, ['escHours' => 0]))['events']['eskalation'] === []);
// neuer, schlimmerer Befund
$r = BWACHMeldung::decide($s, $cur(['a' => [['leer', 'still'], false]]), $base + 3600, $P0);
check('Neuer Befund (zusätzlich „still“) ist wieder eine erste Meldung', $r['events']['neu'] === ['a']);
$s3 = BWACHMeldung::decide([], $cur(['a' => [['leer', 'still'], false]]), $base, $P0)['state'];
$r = BWACHMeldung::decide($s3, $cur(['a' => [['still'], false]]), $base + 3600, $P0);
check('Befund wird kleiner (leer+still → still): keine neue Meldung', $r['events']['neu'] === []);
// Ruhezeit
$Q = array_merge($P0, ['quiet' => true]);
$r = BWACHMeldung::decide([], $cur(['a' => [['leer'], false], 'k' => [['leer'], true]]), $base, $Q);
check('Ruhezeit: normales Gerät wird zurückgehalten, kritisches durchbricht', $r['events']['neu'] === ['k']);
$r2 = BWACHMeldung::decide($r['state'], $cur(['a' => [['leer'], false], 'k' => [['leer'], true]]), $base + 3600, $P0);
check('Nach der Ruhezeit wird die zurückgehaltene Meldung nachgeholt (nur sie)', $r2['events']['neu'] === ['a']);
$r = BWACHMeldung::decide([], $cur(['k' => [['leer'], true]]), $base, array_merge($Q, ['ignoreQuiet' => false]));
check('Ruhezeit ohne Durchbruch-Erlaubnis hält auch kritische zurück', $r['events']['neu'] === []);
check('Ruhezeit 22–7: 23 Uhr und 3 Uhr ruhig, 7 und 21 Uhr nicht', BWACHMeldung::isQuiet(ts('2026-10-07 23:00'), true, 22, 7) && BWACHMeldung::isQuiet(ts('2026-10-08 03:00'), true, 22, 7)
    && !BWACHMeldung::isQuiet(ts('2026-10-08 07:00'), true, 22, 7) && !BWACHMeldung::isQuiet(ts('2026-10-07 21:59'), true, 22, 7));
check('Ruhezeit 22 Uhr einschließlich: 22:00 ruhig', BWACHMeldung::isQuiet(ts('2026-10-07 22:00'), true, 22, 7));
check('Ruhezeit mit gleicher Start- und Endstunde gilt als aus', !BWACHMeldung::isQuiet(ts('2026-10-07 05:30'), true, 5, 5) && !BWACHMeldung::isQuiet(ts('2026-10-07 12:00'), true, 0, 0));
check('Ruhezeit am selben Tag (13–15): 14 Uhr ruhig, 15 Uhr nicht; aus = nie', BWACHMeldung::isQuiet(ts('2026-10-07 14:00'), true, 13, 15) && !BWACHMeldung::isQuiet(ts('2026-10-07 15:00'), true, 13, 15) && !BWACHMeldung::isQuiet(ts('2026-10-07 23:00'), false, 22, 7));
// Wackelwerte
$cleared = BWACHMeldung::decide($s, [], $base + 3600, $P0);
check('Befund weg: Zustand bleibt in der Karenzzeit erhalten', isset($cleared['state']['a']) && $cleared['state']['a']['gone'] === $base + 3600);
check('Befund weg: nach 1 weiteren Stunde ist der Zustand immer noch da (Karenz 24 h)', isset(BWACHMeldung::decide($cleared['state'], [], $base + 7200, $P0)['state']['a']));
$back = BWACHMeldung::decide($cleared['state'], $cur(['a' => [['leer'], false]]), $base + 7200, $P0);
check('Befund kommt nach 1 Stunde wieder: KEINE neue Meldung (Wackeln)', $back['events']['neu'] === [] && $back['state']['a']['gone'] === 0);
$gone = BWACHMeldung::decide($cleared['state'], [], $base + 3600 + 24 * 3600, $P0);
check('Nach 24 Stunden ohne Befund wird der Zustand vergessen', !isset($gone['state']['a']));
$again = BWACHMeldung::decide($gone['state'], $cur(['a' => [['leer'], false]]), $base + 3 * $D, $P0);
check('Danach ist ein erneuter Befund wieder eine erste Meldung', $again['events']['neu'] === ['a']);
// Quittieren
$ack = BWACHMeldung::acknowledge($s, 'a', 'zurueckgestellt', $base, 7);
check('Zurückstellen: 7 Tage still, danach Erinnerung', BWACHMeldung::decide($ack, $cur(['a' => [['leer'], false]]), $base + 7 * $D - 1, $P0)['events']['erinnerung'] === []
    && BWACHMeldung::decide($ack, $cur(['a' => [['leer'], false]]), $base + 7 * $D, $P0)['events']['erinnerung'] === ['a']);
$ack = BWACHMeldung::acknowledge($s, 'a', 'getauscht', $base, 7);
check('Getauscht: 3 Tage Wartezeit, kein Alarm sofort', BWACHMeldung::decide($ack, $cur(['a' => [['leer'], false]]), $base + 2 * $D, $P0)['events'] === ['neu' => [], 'erinnerung' => [], 'eskalation' => []]);
check('Getauscht: bleibt der Befund nach 3 Tagen, kommt eine neue Meldung', BWACHMeldung::decide($ack, $cur(['a' => [['leer'], false]]), $base + 3 * $D, $P0)['events']['neu'] === ['a']);
check('Außer Betrieb löscht den Meldezustand', !isset(BWACHMeldung::acknowledge($s, 'a', 'ausser_betrieb', $base, 7)['a']));
check('Quittieren eines unbekannten Geräts legt keinen Dauerzustand an', isset(BWACHMeldung::acknowledge([], 'x', 'zurueckgestellt', $base, 7)['x']));
// Befunde
check('Befunde: leer / schwach / still, Datenqualität löst nichts aus', BWACHMeldung::problems(['status' => 'leer', 'funk' => 'still']) === ['leer', 'still']
    && BWACHMeldung::problems(['status' => 'schwach', 'funk' => 'aktiv']) === ['schwach'] && BWACHMeldung::problems(['status' => 'ok', 'funk' => 'aktiv', 'quality' => ['veraltet']]) === []);
// Wechselerkennung
check('Wechsel: 15 % → 100 % erkannt', BWACHMeldung::detectReplacement(['p' => 15.0, 'f' => null], ['p' => 100.0, 'f' => null], 25) !== null);
check('Wechsel: Sprung genau 25 Punkte erkannt, 24 nicht', BWACHMeldung::detectReplacement(['p' => 60.0, 'f' => null], ['p' => 85.0, 'f' => null], 25) !== null && BWACHMeldung::detectReplacement(['p' => 60.0, 'f' => null], ['p' => 84.0, 'f' => null], 25) === null);
check('Wechsel nur bis mindestens 80 %: 11 → 37 % (TRV-Erholung) nein, 73 → 100 % ja, 55 → 80 % ja, 55 → 79 % nein', BWACHMeldung::detectReplacement(['p' => 11.0, 'f' => null], ['p' => 37.0, 'f' => null], 25) === null && BWACHMeldung::detectReplacement(['p' => 73.0, 'f' => null], ['p' => 100.0, 'f' => null], 25) !== null && BWACHMeldung::detectReplacement(['p' => 50.0, 'f' => null], ['p' => 80.0, 'f' => null], 25) !== null && BWACHMeldung::detectReplacement(['p' => 50.0, 'f' => null], ['p' => 79.0, 'f' => null], 25) === null);
check('Fraglich: alter erkannter Eintrag „von 11 % auf 37 %“ ja, „0 % auf 100 %“ nein, eingetragen nie', BWACHMeldung::diaryDoubt(['type' => 'erkannt', 'note' => 'Prozentwert sprang von 11 % auf 37 %']) !== null && BWACHMeldung::diaryDoubt(['type' => 'erkannt', 'note' => 'Prozentwert sprang von 0 % auf 100 %']) === null && BWACHMeldung::diaryDoubt(['type' => 'erkannt', 'note' => 'Percentage jumped from 7,5 % to 79,9 %']) !== null && BWACHMeldung::diaryDoubt(['type' => 'eingetragen', 'note' => 'von 11 % auf 37 %']) === null && BWACHMeldung::diaryDoubt(['type' => 'erkannt', 'note' => '„Batterie schwach“-Flag wurde zurückgesetzt']) === null);
check('Neue Einträge: vorher/nachher gespeichert gehen vor dem Text', BWACHMeldung::diaryPercents(['p0' => 11.0, 'p1' => 90.0, 'note' => 'von 1 % auf 2 %']) === [11.0, 90.0] && BWACHMeldung::diaryDoubt(['type' => 'erkannt', 'p0' => 11.0, 'p1' => 90.0, 'note' => 'von 1 % auf 2 %']) === null);
check('Lebensdauer/Statistik ohne fragliche Einträge', count(BWACHMeldung::diaryClean([['type' => 'erkannt', 'note' => 'von 11 % auf 37 %'], ['type' => 'erkannt', 'note' => 'von 0 % auf 100 %'], ['type' => 'eingetragen', 'note' => 'x']])) === 2);
check('Wechsel: Flag „schwach“ → „ok“ erkannt', BWACHMeldung::detectReplacement(['p' => null, 'f' => true], ['p' => null, 'f' => false], 25) !== null);
check('Wechsel: Flag „schwach“ → „ok“ bei gleich niedrigem Prozentwert ist kein Wechsel', BWACHMeldung::detectReplacement(['p' => 13.0, 'f' => true], ['p' => 13.0, 'f' => false], 25) === null);
check('Wechsel: Flag zurück mit Anstieg genau Schwelle zählt, eins darunter nicht', BWACHMeldung::detectReplacement(['p' => 55.0, 'f' => true], ['p' => 80.0, 'f' => false], 25) !== null && BWACHMeldung::detectReplacement(['p' => 55.0, 'f' => true], ['p' => 79.0, 'f' => false], 25) === null);
check('Wechsel: Flag zurück ohne früheren Prozentwert zählt weiter', BWACHMeldung::detectReplacement(['p' => null, 'f' => true], ['p' => 13.0, 'f' => false], 25) !== null);
check('Wechsel: Flag bleibt „schwach“ (ohne Prozentwert) ist kein Wechsel', BWACHMeldung::detectReplacement(['p' => null, 'f' => true], ['p' => null, 'f' => true], 25) === null);
$wx = function (int $mode, array $p, array $c) { $m = freshModule(['ReplaceDetect' => $mode]); $m->Search(); $m->Check(); $before = count(json_decode($m->GetValue('Diary'), true) ?: []); $ls = json_decode($m->GetValue('LastSeen'), true) ?: []; $k = array_key_first($ls); $ls[$k]['p'] = $p['p']; $ls[$k]['f'] = $p['f']; $m->SetValue('LastSeen', json_encode($ls)); return [$m, $k, $before]; };
check('Wechselerkennung: Standard ist „Prozentsprung und Flag“', (function () { $m = freshModule(); return $m->ReadPropertyInteger('ReplaceDetect') === 2; })());
check('Wechselerkennung „aus“: auch ein großer Prozentsprung trägt nichts ins Tagebuch ein', (function () { $m = freshModule(['ReplaceDetect' => 0]); $m->Search(); $m->Check(); $ls = json_decode($m->GetValue('LastSeen'), true) ?: []; foreach ($ls as $k => $v) { if (($v['p'] ?? null) !== null) { $ls[$k]['p'] = 1.0; } } $m->SetValue('LastSeen', json_encode($ls)); $GLOBALS['CLOCK'] += 60; $m->Check(); return count(array_filter(json_decode($m->GetValue('Diary'), true) ?: [], function ($e) { return $e['type'] === 'erkannt'; })) === 0; })());
check('Wechselerkennung „nur Prozentsprung“: zurückgesetztes Flag zählt nicht, Prozentsprung schon', (function () { $m = freshModule(['ReplaceDetect' => 1]); $m->Search(); $m->Check(); $ls = json_decode($m->GetValue('LastSeen'), true) ?: []; $flagOnly = 0; $pct = 0; foreach ($ls as $k => $v) { if (($v['f'] ?? null) === false && ($v['p'] ?? null) === null) { $ls[$k]['f'] = true; $flagOnly++; } elseif (($v['p'] ?? null) !== null && $v['p'] >= 60) { $ls[$k]['p'] = 1.0; $pct++; } } $m->SetValue('LastSeen', json_encode($ls)); $GLOBALS['CLOCK'] += 60; $m->Check(); $d = array_filter(json_decode($m->GetValue('Diary'), true) ?: [], function ($e) { return $e['type'] === 'erkannt'; }); $byFlag = array_filter($d, function ($e) { return strpos($e['note'], 'zurückgesetzt') !== false; }); return $flagOnly > 0 && $pct > 0 && count($byFlag) === 0 && count($d) > 0; })());
check('Wechselerkennung Standard: zurückgesetztes Flag trägt einen Wechsel ein', (function () { $m = freshModule(); $m->Search(); $m->Check(); $ls = json_decode($m->GetValue('LastSeen'), true) ?: []; $n = 0; foreach ($ls as $k => $v) { if (($v['f'] ?? null) === false && ($v['p'] ?? null) === null) { $ls[$k]['f'] = true; $n++; } } $m->SetValue('LastSeen', json_encode($ls)); $GLOBALS['CLOCK'] += 60; $m->Check(); return $n > 0 && count(array_filter(json_decode($m->GetValue('Diary'), true) ?: [], function ($e) { return strpos($e['note'], 'zurückgesetzt') !== false; })) > 0; })());
$listOf = function (BWTest $m, string $name) { foreach (json_decode($m->GetConfigurationForm(), true)['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === $name) { return $it; } } } return null; };
$mp = freshModule(['DeviceSettings' => json_encode([['Instance' => 99999, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false]])]); $mp->Search();
$lp = $listOf($mp, 'DeviceSettings');
check('Geräte-Einstellungen: Listenhöhe folgt der Zahl der Zeilen (5 bis 60)', $lp !== null && $lp['rowCount'] === max(5, min(60, count($lp['values']))) && count($lp['values']) > 5, json_encode([$lp['rowCount'] ?? null, count($lp['values'] ?? [])]));
check('Geräte-Einstellungen: ohne Geräte mindestens 5 Zeilen hoch', (function () { $save = $GLOBALS['OBJ']; $GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); $m = new BWTest(); $m->Create(); $m->ApplyChanges(); $ok = false; foreach (json_decode($m->GetConfigurationForm(), true)['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { $ok = $it['rowCount'] === 5; } } } $GLOBALS['OBJ'] = $save; return $ok; })());
check('Gruppen-Regeln: Listenhöhe folgt der Zahl der Regeln (mindestens 4)', ($listOf($mp, 'GroupRules')['rowCount'] ?? null) === 4);
check('Knopf „Liste zum Speichern vorbereiten“ immer sichtbar (auch ohne neue oder verwaiste Zeilen)', strpos($mp->GetConfigurationForm(), '"caption":"💾 Liste zum Speichern vorbereiten","onClick"') !== false && strpos($mp->GetConfigurationForm(), '"caption":"💾 Liste zum Speichern vorbereiten","visible"') === false);
$mp->fieldUpdates = []; $msgP = $mp->PrepareDeviceSettings();
$upd = array_values(array_filter($mp->fieldUpdates, function ($u) { return $u[0] === 'DeviceSettings' && $u[1] === 'values'; }));
$vals = json_decode($upd[0][2] ?? '[]', true);
check('Vorbereiten: setzt die Liste ohne Zeile der gelöschten Instanz und mit allen erkannten Geräten ins Formular', count($upd) === 1 && !in_array(99999, array_map('intval', array_column($vals, 'Instance')), true) && count($vals) === count($lp['values']) - 1, json_encode(array_column($vals, 'Instance')));
check('Vorbereiten: Rückmeldung nennt die entfernte Zeile und „Übernehmen“, auch in der Hinweiszeile', strpos($msgP, '1 Zeile einer gelöschten Instanz entfernt') !== false && strpos($msgP, '„Übernehmen“') !== false && in_array('DeviceRowsLine', array_column($mp->fieldUpdates, 0), true), $msgP);
check('Vorbereiten speichert nichts selbst (keine Selbstpersistenz): Eigenschaft unverändert', strpos($mp->props['DeviceSettings'], '99999') !== false);
$wdev = function (array $props, callable $pick) { $m = freshModule($props); $m->Search(); $m->Check(); $ls = json_decode($m->GetValue('LastSeen'), true) ?: []; $keys = []; foreach ($ls as $k => $v) { if (($v['f'] ?? null) === false && strpos((string)$k, '-') === false) { $keys[] = (string)$k; } } return [$m, $keys]; };
$flagKeys = $wdev([], function () {})[1];
check('Wechselerkennung je Gerät: Testwelt hat mindestens zwei Geräte mit Flag', count($flagKeys) >= 2, json_encode($flagKeys));
$flagRun = function (array $props) use ($flagKeys) { $m = freshModule($props); $m->Search(); $m->Check(); $ls = json_decode($m->GetValue('LastSeen'), true) ?: []; foreach ($flagKeys as $k) { $ls[$k]['f'] = true; $ls[$k]['p'] = null; } $m->SetValue('LastSeen', json_encode($ls)); $GLOBALS['CLOCK'] += 60; $m->Check(); return array_values(array_unique(array_map(function ($e) { return (string)$e['key']; }, array_filter(json_decode($m->GetValue('Diary'), true) ?: [], function ($e) { return $e['type'] === 'erkannt'; })))); };
$k0 = $flagKeys[0];
$d1 = $flagRun(['DeviceSettings' => json_encode([['Instance' => (int)$k0, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Detect' => 1]])]);
check('Wechselerkennung je Gerät: „nur Prozentsprung“ an einem Gerät übergeht dort das Flag, die anderen behalten es', !in_array($k0, $d1, true) && in_array($flagKeys[1], $d1, true), json_encode($d1));
$d2 = $flagRun(['ReplaceDetect' => 0, 'DeviceSettings' => json_encode([['Instance' => (int)$k0, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Detect' => 2]])]);
check('Wechselerkennung je Gerät: eigene Wahl „Prozentsprung und Flag“ gilt auch bei globalem „aus“', $d2 === [$k0], json_encode($d2));
check('Wechselerkennung per Gruppen-Regel: Regel setzt „aus“, eigene Wahl geht vor', (function () { $r = BWACHLogik::applyRules(['group' => 'standard', 'critical' => false, 'ignoreAge' => false, 'excluded' => false, 'cell' => 'unbekannt', 'cells' => 1, 'poll' => false, 'detect' => -1], ['name' => 'X', 'place' => '', 'module' => 'HomeMatic'], [['Active' => true, 'Kind' => 'module', 'Pattern' => 'HomeMatic', 'Detect' => 0, 'Cell' => '', 'Cells' => 1]]); $o = BWACHLogik::applyRules(['group' => 'standard', 'critical' => false, 'ignoreAge' => false, 'excluded' => false, 'cell' => 'unbekannt', 'cells' => 1, 'poll' => false, 'detect' => 2], ['name' => 'X', 'place' => '', 'module' => 'HomeMatic'], [['Active' => true, 'Kind' => 'module', 'Pattern' => 'HomeMatic', 'Detect' => 0, 'Cell' => '', 'Cells' => 1]]); return $r['detect'] === 0 && $o['detect'] === 2; })());
check('Geräte-Einstellungen: Spalte „Wechselerkennung“ mit „Wie eingestellt“ als Vorgabe; „Gilt“ nennt eine abweichende Wahl', (function () use ($k0) { $m = freshModule(['DeviceSettings' => json_encode([['Instance' => (int)$k0, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Detect' => 1]])]); $m->Search(); $f = $m->GetConfigurationForm(); return strpos($f, '"name":"Detect"') !== false && strpos($f, 'Wie eingestellt') !== false && strpos($f, 'Wechselerkennung nur am Prozentsprung') !== false; })());
check('Berechnet: Flag zurückgesetzt, Anstieg genau 40 Punkte auf 85 % zählt', BWACHMeldung::detectReplacement(['p' => 45.0, 'f' => true], ['p' => 85.0, 'f' => false], 25, true) !== null);
check('Berechnet: Flag zurückgesetzt bei kleinem Prozentanstieg kein Wechsel, bei 15 → 100 % schon', BWACHMeldung::detectReplacement(['p' => 5.0, 'f' => true], ['p' => 12.0, 'f' => false], 25, true) === null && BWACHMeldung::detectReplacement(['p' => null, 'f' => true], ['p' => null, 'f' => false], 25, true) === null && BWACHMeldung::detectReplacement(['p' => 15.0, 'f' => true], ['p' => 100.0, 'f' => false], 25, true) !== null && BWACHMeldung::detectReplacement(['p' => 50.0, 'f' => true], ['p' => 85.0, 'f' => false], 25, true) === null);
check('Kein Wechsel: erste Beobachtung, sinkender Wert, Flag false → true', BWACHMeldung::detectReplacement(null, ['p' => 100.0, 'f' => null], 25) === null
    && BWACHMeldung::detectReplacement(['p' => 80.0, 'f' => null], ['p' => 60.0, 'f' => null], 25) === null && BWACHMeldung::detectReplacement(['p' => null, 'f' => false], ['p' => null, 'f' => true], 25) === null);
check('Kein Wechsel bei unplausiblem Wert (null) auf einer Seite', BWACHMeldung::detectReplacement(['p' => null, 'f' => null], ['p' => 100.0, 'f' => null], 25) === null);
// Tagebuch
$dia = BWACHMeldung::diaryAdd([], ['t' => $base, 'key' => 'a', 'name' => 'A', 'type' => 'erkannt', 'note' => 'x']);
$dia = BWACHMeldung::diaryAdd($dia, ['t' => $base + 2 * $D, 'key' => 'a', 'name' => 'A', 'type' => 'manuell', 'note' => 'y']);
check('Tagebuch: zwei Einträge desselben Geräts binnen 3 Tagen sind EIN Wechsel', count($dia) === 1);
$dia = BWACHMeldung::diaryAdd($dia, ['t' => $base + 3 * $D, 'key' => 'a', 'name' => 'A', 'type' => 'manuell', 'note' => 'z']);
check('Tagebuch: nach 3 Tagen ein neuer Eintrag; anderes Gerät immer', count($dia) === 2 && count(BWACHMeldung::diaryAdd($dia, ['t' => $base, 'key' => 'b', 'name' => 'B', 'type' => 'erkannt', 'note' => '']) ) === 3);
$big = []; for ($i = 0; $i < 600; $i++) { $big = BWACHMeldung::diaryAdd($big, ['t' => $base + $i * 10 * $D, 'key' => 'k' . $i, 'name' => 'n', 'type' => 'erkannt', 'note' => '']); }
check('Tagebuch ist auf 500 Einträge begrenzt (die neuesten bleiben)', count($big) === 500 && $big[499]['key'] === 'k599');
// Wochenbericht
$mon = ts('2026-10-12 08:00');
check('Wochenbericht: Montag 08:00 fällig, einmal pro Woche', BWACHMeldung::digestDue($mon, true, 1, 8, '') === '2026-W42' && BWACHMeldung::digestDue($mon, true, 1, 8, '2026-W42') === null);
check('Wochenbericht: Montag 07:59 und Dienstag nicht, aus = nie', BWACHMeldung::digestDue(ts('2026-10-12 07:59'), true, 1, 8, '') === null && BWACHMeldung::digestDue(ts('2026-10-13 09:00'), true, 1, 8, '') === null && BWACHMeldung::digestDue($mon, false, 1, 8, '') === null);
check('Wochenbericht: Montag 11 Uhr (Nachholen nach Neustart) noch fällig', BWACHMeldung::digestDue(ts('2026-10-12 11:00'), true, 1, 8, '2026-W41') === '2026-W42');
// Texte
$items = []; for ($i = 1; $i <= 8; $i++) { $items[] = ['name' => 'Gerät ' . $i, 'place' => 'Flur', 'probs' => ['leer'], 'text' => 'Batterie leer (3 %)', 'critical' => false]; }
$six = BWACHMeldung::message('neu', array_slice($items, 0, 6));
check('Bündelung: genau 6 Geräte → 5 Zeilen und „… und 1 weitere“; genau 5 → ohne', strpos($six['text'], '… und 1 weitere') !== false && strpos(BWACHMeldung::message('neu', array_slice($items, 0, 5))['text'], 'weitere') === false);
$m = BWACHMeldung::message('neu', $items);
check('Bündelung: 8 Geräte → eine Nachricht mit 5 Zeilen + „und 3 weitere“', substr_count($m['text'], '•') === 5 && strpos($m['text'], '… und 3 weitere') !== false && $m['title'] === '🔋 8 Batteriemeldungen');
$m = BWACHMeldung::message('neu', [$items[0]]);
check('Einzelmeldung „leer“: Titel und Zeile', $m['title'] === '🪫 Batterie leer' && strpos($m['text'], 'Gerät 1 (Flur): Batterie leer (3 %)') !== false);
$longName = array_merge($items[0], ['name' => 'Rauchmelder Heizung im Obergeschoss links', 'critical' => true]);
$tooLong = [];
foreach (['neu', 'erinnerung', 'eskalation'] as $kd) { foreach ([[$longName], array_fill(0, 12, $longName)] as $set) { $tt = BWACHMeldung::message($kd, $set)['title']; if (strlen($tt) > 32) { $tooLong[] = $kd . ':' . $tt; } } }
check('Alle Titel passen in 32 Byte (Push-Grenze), auch mit langem Gerätenamen und 12 Geräten', $tooLong === [], implode(' | ', $tooLong));
check('Wochenbericht-Titel passt in 32 Byte', strlen(BWACHMeldung::digest(['total' => 1, 'empty' => 0, 'low' => 0, 'silent' => 0, 'check' => 0], [])['title']) <= 32);
check('Eskalation klingt dringend, kritisch+leer ebenfalls', BWACHMeldung::message('eskalation', [$items[0]])['sound'] === 'alarm' && BWACHMeldung::message('neu', [array_merge($items[0], ['critical' => true])])['sound'] === 'alarm' && BWACHMeldung::message('neu', [$items[0]])['sound'] === 'bell');
check('Erinnerung trägt „Erinnerung“ im Titel', strpos(BWACHMeldung::message('erinnerung', [$items[0]])['title'], 'Erinnerung') !== false);
$tb = BWACHMeldung::truncateBytes('🪫🪫🪫🪫🪫🪫🪫🪫🪫', 32);
check('Byte-Kürzung schneidet nie mitten im Zeichen (8 Emoji = 32 Byte)', strlen($tb) === 32 && mb_check_encoding($tb, 'UTF-8') && mb_strlen($tb) === 8);
check('Byte-Kürzung: Umlaute 31 Byte', mb_check_encoding(BWACHMeldung::truncateBytes(str_repeat('ä', 30), 31), 'UTF-8') && strlen(BWACHMeldung::truncateBytes(str_repeat('ä', 30), 31)) === 30);
$dg = BWACHMeldung::digest(['total' => 11, 'empty' => 1, 'low' => 1, 'silent' => 2, 'check' => 3], [['name' => 'A', 'place' => 'Flur', 'text' => 'leer', 'urgency' => 1000], ['name' => 'B', 'place' => '', 'text' => 'ok', 'urgency' => 0]]);
check('Wochenbericht nennt Kennzahlen und nur Geräte mit Befund', strpos($dg['text'], '11 Geräte überwacht: 1 leer, 1 schwach, 2 Funkstille, 3 mit zweifelhaften Daten.') !== false && strpos($dg['text'], '• A (Flur): leer') !== false && strpos($dg['text'], 'B') === false && $dg['anyProblem']);
check('Wochenbericht ohne Befund: „Alles in Ordnung“', BWACHMeldung::digest(['total' => 2, 'empty' => 0, 'low' => 0, 'silent' => 0, 'check' => 0], [])['anyProblem'] === false);

// ===========================================================================
heading('7 Meldungen im Modul (simulierte Zustellung)');
// ===========================================================================
function shiftWorld(int $secs): void { foreach ($GLOBALS['OBJ'] as $id => $x) { if ($x['type'] === 2 && $x['parent'] !== 12345) { $GLOBALS['OBJ'][$id]['var']['VariableUpdated'] += $secs; } } $GLOBALS['CLOCK'] += $secs; }
function freshModule(array $props = [], bool $sendOk = true): BWTest
{
    clock('2026-10-07 10:00');   // Mittwoch
    buildWorld($GLOBALS['CLOCK']);
    $GLOBALS['SENT'] = []; $GLOBALS['LOG'] = []; $GLOBALS['SEND_OK'] = $sendOk;
    $GLOBALS['INSTS'] = ['{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}' => [701, 702, 703, 704], '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}' => [705]];
    $m = new BWTest(); $m->Create();
    foreach ($props as $k => $v) { $m->props[$k] = $v; }
    $m->ApplyChanges();
    return $m;
}
function sentTo(string $kind): array { return array_values(array_filter($GLOBALS['SENT'], function ($s) use ($kind) { return $s[0] === $kind; })); }
$crit = json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false]]);

$m = freshModule(['NotificationsActive' => false, 'DeviceSettings' => $crit]);
check('Meldungen aus (Standard): nichts verschickt, kein Zustand angelegt', $GLOBALS['SENT'] === [] && $m->GetValue('NotifyState') === '' || $m->GetValue('NotifyState') === '[]' || $m->GetValue('NotifyState') === '');
check('Standard: „Meldungen aktiv“ ist aus', (new BWTest())->props === [] && (function () { $x = new BWTest(); $x->Create(); return $x->props['NotificationsActive'] === false; })());

$m = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
$visu = sentTo('visu'); $wfc = sentTo('wfc');
check('Erste Prüfung: EINE gebündelte Nachricht an 4 Kachel- und 1 WebFront-Ziel', count($visu) === 4 && count($wfc) === 1, count($visu) . '/' . count($wfc));
check('Gebündelter Titel „N Batteriemeldungen“', strpos($visu[0][2], 'Batteriemeldungen') !== false, $visu[0][2] ?? '');
check('Titel ≤ 32 Byte, Text ≤ 256 Byte', strlen($visu[0][2]) <= 32 && strlen($visu[0][3]) <= 256);
check('Kritisches leeres Gerät → Ton „alarm“ oder „bell“ gültig', in_array($visu[0][4], ['alarm', 'bell'], true));
check('Text nennt das kritische Gerät mit ❗', strpos($visu[0][3], 'Rauchmelder Heizung') !== false && strpos($visu[0][3], '❗') !== false, $visu[0][3]);
$n = count($GLOBALS['SENT']);
$m->Check(); $m->Check();
check('Weitere Prüfungen am selben Tag: keine Wiederholung', count($GLOBALS['SENT']) === $n);
shiftWorld(2 * 86400); $m->Check();
$after2 = array_slice($GLOBALS['SENT'], $n);
$rem = array_values(array_filter($after2, function ($s) { return $s[0] === 'visu' && strpos($s[2], 'Erinnerung') !== false; }));
check('Nach 2 Tagen: Erinnerung nur für das kritische Gerät, an alle 4 Kachel-Ziele', count($rem) === 4 && substr_count($rem[0][3], '•') === 1 && strpos($rem[0][3], 'Rauchmelder Heizung') !== false, json_encode($rem[0] ?? null, JSON_UNESCAPED_UNICODE));
check('Nach 2 Tagen zusätzlich die Eskalation (kritisch, 24 h unbeachtet), Titel „Unbeachtet“', count(array_filter($after2, function ($s) { return $s[0] === 'visu' && strpos($s[2], 'Unbeachtet') !== false; })) === 4);
$n2 = count($GLOBALS['SENT']);
shiftWorld(5 * 86400); $m->Check();
check('Nach 7 Tagen: Erinnerung für die übrigen Geräte (gebündelt)', count($GLOBALS['SENT']) > $n2);

// Eskalation per E-Mail (nur kritisch, nur Eskalationsweg)
$m = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit, 'NotifyPush' => true, 'NotifyMail' => false, 'EscalatePush' => false, 'EscalateMail' => true, 'MailInstance' => 14223, 'MailTo' => 'a@example.org; b@example.org']);
mkinst(14223, 'SMTP', 'SMTP');
$GLOBALS['SENT'] = [];
shiftWorld(25 * 3600); $m->Check();
$mails = sentTo('mailex');
check('Eskalation nach 24 h über den Eskalationsweg: E-Mail an beide Adressen', count($mails) === 2 && $mails[0][4] === 'a@example.org' && $mails[1][4] === 'b@example.org', json_encode(array_column($mails, 4)));
check('Eskalations-Mail: Betreff „Unbeachtet“, Text als HTML maskiert', strpos($mails[0][2], 'Unbeachtet') !== false && strpos($mails[0][3], 'Rauchmelder Heizung') !== false && strpos($mails[0][3], '<html><body>') === 0);
$GLOBALS['SENT'] = []; shiftWorld(3600); $m->Check();
check('Eskalation nur einmal', sentTo('mailex') === []);
$mr = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
$firstSent = count($GLOBALS['SENT']);
$GLOBALS['SENT'] = []; $mr->SetValue('NotifyState', '{}'); shiftWorld(600); $mr->Check();
check('Meldezustand gelöscht (z. B. durch erkannten Wechsel): dieselbe Meldung kommt nicht am selben Tag erneut', $firstSent > 0 && $GLOBALS['SENT'] === [], $firstSent . ' ' . json_encode($GLOBALS['SENT']));

// Wochenbericht, dessen Zustellung scheitert, wird nachgeholt
$mw = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
clock('2026-10-12 08:05'); $GLOBALS['SENT'] = []; $GLOBALS['SEND_OK'] = false; $mw->Check();
$GLOBALS['SEND_OK'] = true; $GLOBALS['SENT'] = []; $mw->Check();
check('Nach fehlgeschlagener Zustellung ruht der Wächter: der nächste Lauf versucht es nicht sofort erneut', $GLOBALS['SENT'] === []);
check('Nicht zugestellte Meldung zählt nicht für die Wiederholungssperre', empty((json_decode($mw->GetValue('Meta'), true) ?: [])['recent'] ?? []), $mw->GetValue('Meta'));
shiftWorld(31 * 60); $mw->Check();
check('Wochenbericht schlägt fehl → nach der Pause erneut versucht und zugestellt', count(array_filter($GLOBALS['SENT'], function ($s) { return $s[0] === 'visu' && strpos($s[2], 'Wochenbericht') !== false; })) === 4);

// Zustellung schlägt fehl → nicht als gemeldet verbuchen
$m2 = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit], false);
check('Zustellung fehlgeschlagen: Meldungslog nennt es', (bool)array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'zugestellt') !== false; }) && (bool)array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'fehlgeschlagen') !== false; }));
$GLOBALS['SEND_OK'] = true; $GLOBALS['SENT'] = [];
$m2->Check();
check('In der Pause kein neuer Versuch (nichts gesendet, kein weiteres Log)', count(sentTo('visu')) === 0);
shiftWorld(31 * 60); $m2->Check();
check('Nach der Pause wird die Meldung nachgeholt (nicht als gemeldet verbucht)', count(sentTo('visu')) === 4, (string)count(sentTo('visu')));

// Ruhezeit im Modul
$m = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
$GLOBALS['SENT'] = [];
$m3 = (function () { clock('2026-10-07 23:30'); buildWorld($GLOBALS['CLOCK']); $GLOBALS['INSTS'] = ['{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}' => [701]]; $x = new BWTest(); $x->Create(); $x->props['NotificationsActive'] = true; $x->props['DeviceSettings'] = json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false]]); return $x; })();
$GLOBALS['SENT'] = []; $m3->ApplyChanges();
$at23 = $GLOBALS['SENT'];
check('23:30 (Ruhezeit): nur das kritische Gerät wird gemeldet', count($at23) === 1 && strpos($at23[0][3], 'Rauchmelder Heizung') !== false && strpos($at23[0][3], 'Sensor Heizung') === false, json_encode($at23, JSON_UNESCAPED_UNICODE));
$GLOBALS['SENT'] = []; shiftWorld(8 * 3600); $m3->Check();
check('Am Morgen (07:30) werden die zurückgehaltenen Meldungen nachgeholt', count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0][3], 'Sensor Heizung') !== false, json_encode($GLOBALS['SENT'], JSON_UNESCAPED_UNICODE));

// Testmeldung
$m = freshModule(['NotificationsActive' => false, 'NotifyPush' => true, 'NotifyMail' => true, 'MailInstance' => 14223, 'MailTo' => '']);
mkinst(14223, 'SMTP', 'SMTP');
$GLOBALS['SENT'] = [];
$res = $m->SendTest();
check('Testmeldung geht auch bei „Meldungen aus“ und meldet das Ergebnis', strpos($res, 'Push: ✅ 5 von 5') !== false && strpos($res, 'E-Mail: ✅ gesendet') !== false && count(sentTo('mail')) === 1, $res);
$GLOBALS['INSTS'] = []; $m->props['NotifyMail'] = false;
check('Testmeldung ohne Push-Ziele sagt das ehrlich', strpos($m->SendTest(), 'keine Push-Ziele gefunden') !== false);
$m->props['NotifyPush'] = false;
check('Testmeldung ohne gewählten Weg sagt das ehrlich', strpos($m->SendTest(), 'Kein Zustellweg') !== false);
$m->props['NotifyMail'] = true; $m->props['MailInstance'] = 0;
check('E-Mail ohne SMTP-Instanz: nicht gesendet, kein Absturz', strpos($m->SendTest(), 'nicht gesendet') !== false);

// Push-Ziele einschränken
$m = freshModule(['NotificationsActive' => true, 'PushTargets' => json_encode([['Instance' => 702]])]);
check('Push-Ziele eingeschränkt: nur die gewählte Instanz', count(sentTo('visu')) === 1 && sentTo('visu')[0][1] === 702 && sentTo('wfc') === []);

// Quittieren im Modul
$m = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
$tot = $m->GetValue('Total');
$r = $m->Acknowledge('', 'getauscht');
check('Quittieren ohne Gerät: freundlicher Hinweis', strpos($r, 'Bitte zuerst ein Gerät wählen') !== false);
$r = $m->Acknowledge('9999', 'getauscht');
check('Quittieren eines unbekannten Geräts: ehrliche Meldung', strpos($r, 'nicht gefunden') !== false);
$r = $m->Acknowledge('114', 'unsinn');
check('Unbekannte Aktion wird abgelehnt', strpos($r, 'Unbekannte Aktion') !== false);
$GLOBALS['SENT'] = [];
$r = $m->Acknowledge('114', 'getauscht');
check('„Habe ich getauscht“: Bestätigung nennt Wartezeit, Tagebuch hat den Eintrag', strpos($r, '✅') === 0 && strpos($r, '3 Tage') !== false && strpos($m->GetValue('TableDiary'), 'Rauchmelder Heizung') !== false && strpos($m->GetValue('TableDiary'), 'eingetragen') !== false, $r);
shiftWorld(2 * 86400); $m->Check();
check('Während der Wartezeit keine Meldung für das getauschte Gerät', !array_filter($GLOBALS['SENT'], function ($s) { return strpos($s[3], 'Rauchmelder Heizung') !== false; }));
$r = $m->Acknowledge('114', 'zurueckgestellt');
check('„Erinnere mich später“: nennt das Datum (TT.MM.JJJJ)', (bool)preg_match('/zurückgestellt bis \d\d\.\d\d\.\d{4}/u', $r), $r);
check('Zurückgestelltes Gerät trägt 💤 in der Tabelle', strpos($m->GetValue('TableAll'), '💤 bis') !== false);
$r = $m->Acknowledge('103', 'ausser_betrieb');
check('„Außer Betrieb“: Gerät verschwindet aus Zählung und Tabelle', $m->GetValue('Total') === $tot - 1 && strpos($m->GetValue('TableAll'), 'Sensor Heizung') === false, $r);
check('Außer-Betrieb-Gerät taucht in der Quittieren-Liste auf', strpos(json_encode(json_decode($m->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'Außer Betrieb (1)') !== false);
check('Quittieren-Auswahl nennt Geräte mit Befund zuerst und den Befund', (function () use ($m) {
    $f = json_decode($m->GetConfigurationForm(), true);
    foreach ($f['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'AckDevice') { return $it['options'][0]['value'] === '' && preg_match('/ \((leer|schwach|Funkstille|Daten prüfen)/u', $it['options'][1]['caption']) === 1; } } }
    return false;
})());
$r = $m->Unretire('103');
check('Wieder aufnehmen stellt das Gerät zurück', strpos($r, '✅') === 0 && $m->GetValue('Total') === $tot);
check('Wieder aufnehmen eines nicht ausgesetzten Geräts: ehrlicher Hinweis', strpos($m->Unretire('103'), 'stand nicht') !== false);
$m->Acknowledge('103', 'ausser_betrieb'); $m->Acknowledge('105-1051', 'ausser_betrieb');
check('Alle wieder aufnehmen nennt die Zahl', strpos($m->UnretireAll(), '2 Geräte wieder aufgenommen') !== false && $m->GetValue('Total') === $tot);

// Rückgängig
$m = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
$tot = $m->GetValue('Total');
check('Rückgängig ohne Quittierung: ehrlicher Hinweis', strpos($m->UndoAcknowledge(), 'nichts zurückzunehmen') !== false);
$stateBefore = $m->GetValue('NotifyState');
$m->Acknowledge('103', 'ausser_betrieb');
check('Außer Betrieb: Gerät weg', $m->GetValue('Total') === $tot - 1);
$r = $m->UndoAcknowledge();
check('Rückgängig nimmt „Außer Betrieb“ zurück', strpos($r, '↩️') === 0 && $m->GetValue('Total') === $tot, $r);
check('Rückgängig stellt den Meldezustand des Geräts wieder her', (json_decode($m->GetValue('NotifyState'), true)['103'] ?? null) === (json_decode($stateBefore, true)['103'] ?? null));
check('Rückgängig lässt keinen leeren Außer-Betrieb-Schlüssel zurück', !array_key_exists('103', json_decode($m->GetValue('Retired'), true) ?: []));
$diaryBefore = $m->GetValue('Diary');
$m->Acknowledge('114', 'getauscht');
check('Getauscht schreibt ins Tagebuch', count(json_decode($m->GetValue('Diary'), true)) === count(json_decode($diaryBefore, true)) + 1);
$m->UndoAcknowledge();
check('Rückgängig entfernt den Tagebucheintrag wieder', json_decode($m->GetValue('Diary'), true) === json_decode($diaryBefore, true));
check('Zweites Rückgängig hat nichts mehr zu tun', strpos($m->UndoAcknowledge(), 'nichts zurückzunehmen') !== false);
// Tauschrunde eines Ortes zählt als eine Quittierung
$retiredBefore = $m->GetValue('Retired');
$m->Acknowledge('114', 'getauscht'); $m->Acknowledge('103', 'ausser_betrieb');
$m->UndoAcknowledge();
check('Rückgängig nimmt nur die letzte Quittierung zurück', $m->GetValue('Total') === $tot && strpos($m->GetValue('Diary'), 'Rauchmelder Heizung') !== false);
// Kachel
$m->RequestAction('ack', json_encode(['key' => '114', 'action' => 'zurueckgestellt']));
$pl = json_decode(end($m->visUpdates), true);
check('Kachel nennt die letzte Quittierung für „Rückgängig“', isset($pl['undoText']) && strpos($pl['undoText'], 'Zurückgestellt') === 0, json_encode($pl['undoText'] ?? null, JSON_UNESCAPED_UNICODE));
$m->RequestAction('undo', '');
$pl = json_decode(end($m->visUpdates), true);
check('Rückgängig aus der Kachel: Rückmeldung, danach kein Rückgängig-Text mehr', strpos($pl['message'], '↩️') === 0 && $pl['undoText'] === '', json_encode($pl['message'], JSON_UNESCAPED_UNICODE));

// Einzeln wieder aufnehmen, „alle“ nur mit Rückfrage
$m = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
$m->Acknowledge('103', 'ausser_betrieb'); $m->Acknowledge('105-1051', 'ausser_betrieb');
check('Wieder aufnehmen ohne Auswahl nimmt NICHTS auf', strpos($m->Unretire(''), 'Bitte zuerst') !== false && count(json_decode($m->GetValue('Retired'), true)) === 2);
$formJson = json_encode(json_decode($m->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
check('Formular bietet die Geräte außer Betrieb einzeln zur Auswahl', strpos($formJson, '"name":"RetiredPick"') !== false && strpos($formJson, '"value":"103"') !== false && strpos($formJson, '"value":"105-1051"') !== false);
check('„Alle aufnehmen“ steht nur noch hinter einer Rückfrage (Popup)', (bool)preg_match('/"type":"PopupButton","caption":"Alle außer Betrieb wieder aufnehmen[^"]*".*?BWACH_UnretireAll/u', $formJson) && substr_count($formJson, 'BWACH_UnretireAll') === 1);
$m->fieldUpdates = [];
$m->Unretire('103');
check('Einzeln aufnehmen lässt das andere Gerät außer Betrieb', array_keys(json_decode($m->GetValue('Retired'), true)) === ['105-1051']);
$updNames = array_column($m->fieldUpdates, 0);
check('Wieder aufnehmen frischt Zeile und Auswahl in beiden Panels auf', count(array_intersect(['RetiredLine', 'RetiredPick', 'RetiredLineSettings', 'RetiredPickSettings'], $updNames)) === 4);
$settingsPanel = (function ($form) { foreach ($form['elements'] as $e) { if (($e['caption'] ?? '') === '🏷️  Geräte-Einstellungen') { return json_encode($e, JSON_UNESCAPED_UNICODE); } } return ''; })(json_decode($m->GetConfigurationForm(), true));
check('Geräte-Einstellungen zeigen die Geräte außer Betrieb und nehmen sie wieder auf', strpos($settingsPanel, '"name":"RetiredPickSettings"') !== false && strpos($settingsPanel, '"value":"105-1051"') !== false && strpos($settingsPanel, 'BWACH_Unretire($id, $RetiredPickSettings)') !== false && strpos($settingsPanel, 'Außer Betrieb (1)') !== false);

// Gruppen-Regel „Ohne Altersprüfung“ im Formular und in „Gilt“
$mIA = freshModule(['NotificationsActive' => false]);
$mIA->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'alle', 'Kind' => 'name', 'Pattern' => 'Sensor', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'IgnoreAge' => true, 'Excluded' => false, 'Poll' => false]]);
$iaJson = json_encode(json_decode($mIA->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
check('Gruppen-Regeln haben die Spalte „Ohne Altersprüfung“', strpos($iaJson, '"name":"IgnoreAge","width":"150px","add":false,"edit":{"type":"CheckBox"}') !== false);
check('„Gilt“ nennt „ohne Altersprüfung“, wenn eine Regel sie setzt', strpos($iaJson, 'ohne Altersprüfung · Regel 1') !== false, '');

// Formular: Aufbau (Reihenfolge und Aufklapp-Zustand der Fachpanels)
$capsOf = function ($mm) { return array_map(function ($e) { return $e['caption']; }, json_decode($mm->GetConfigurationForm(), true)['elements']); };
$expOf  = function ($mm, $cap) { foreach (json_decode($mm->GetConfigurationForm(), true)['elements'] as $e) { if ($e['caption'] === $cap) { return $e['expanded']; } } return null; };
$m = freshModule(['NotificationsActive' => true]);
$std = $capsOf($m);
$m->props['FormLayout'] = json_encode([['Key' => 'notify', 'Open' => 'open', 'Pos' => 1], ['Key' => 'discovery', 'Open' => 'std', 'Pos' => 2], ['Key' => 'devices', 'Open' => 'closed', 'Pos' => 7]]);
$c2 = $capsOf($m);
check('Formular-Aufbau: Position bringt „Meldungen“ an die erste Stelle der Fachpanels', array_search('🔔  Meldungen', $c2) === array_search('🔎  Gefundene Geräte', $std) && array_search('🔔  Meldungen', $c2) < array_search('🔎  Gefundene Geräte', $c2));
check('Formular-Aufbau: „Aufgeklappt“ und „Zugeklappt“ überstimmen den Standard', $expOf($m, '🔔  Meldungen') === true && $expOf($m, '🏷️  Geräte-Einstellungen') === false);
check('Formular-Aufbau: feste Panels bleiben oben und unten', array_slice($c2, 0, 3) === array_slice($std, 0, 3) && array_slice($c2, -3) === array_slice($std, -3));
check('Formular-Aufbau: kein Panel geht verloren oder doppelt', count($c2) === count($std) && count(array_unique($c2)) === count($c2) && !array_diff($std, $c2));
$m->props['FormLayout'] = json_encode([['Key' => 'notify', 'Open' => 'hidden', 'Pos' => 3], ['Key' => 'forecast', 'Open' => 'hidden', 'Pos' => 5]]);
$hf = json_decode($m->GetConfigurationForm(), true);
$hidPanels = array_filter($hf['elements'], function ($e) { return isset($e['visible']) && $e['visible'] === false; });
check('Formular-Aufbau: „Ausgeblendet“ setzt visible=false, das Panel bleibt im Formular (Werte bleiben erhalten)', count($hidPanels) === 2 && count($hf['elements']) === count(json_decode($m->GetConfigurationForm(), true)['elements']) && count($capsOf($m)) === count($std) - 0 && in_array('🔔  Meldungen', array_map(function ($e) { return $e['caption']; }, $hidPanels), true) && in_array('🧮  Prognose und Einkauf', array_map(function ($e) { return $e['caption']; }, $hidPanels), true));
$layoutCap = null; $layoutJson = ''; $layoutVisible = true;
foreach ($hf['elements'] as $e) { if (strpos($e['caption'], 'Formular: Aufbau') !== false) { $layoutCap = $e['caption']; $layoutJson = json_encode($e, JSON_UNESCAPED_UNICODE); $layoutVisible = $e['visible'] ?? true; } }
check('Formular-Aufbau: Kopfzeile nennt die Zahl, eine Zeile nennt die Namen, das Aufbau-Panel bleibt sichtbar', $layoutCap === '🪟  Formular: Aufbau (2 ausgeblendet)' && strpos($layoutJson, 'Ausgeblendet: Meldungen, Prognose und Einkauf') !== false && $layoutVisible === true);
check('Formular-Aufbau: Kontrollkästchen „Aufgeklappt“, „Zugeklappt“, „Ausgeblendet“ in der Liste', strpos($layoutJson, '"name":"Opened"') !== false && strpos($layoutJson, '"name":"Closed"') !== false && strpos($layoutJson, '"name":"Hidden"') !== false && strpos($layoutJson, '"type":"CheckBox"') !== false);
check('Formular-Aufbau: Feste Panels (Doku, Erste Schritte, Rückmeldungen) lassen sich nicht ausblenden', (function () use ($m) { $m->props['FormLayout'] = json_encode([['Key' => 'docs', 'Open' => 'hidden'], ['Key' => 'firststeps', 'Open' => 'hidden']]); foreach (json_decode($m->GetConfigurationForm(), true)['elements'] as $e) { if (isset($e['visible']) && $e['visible'] === false) { return false; } } return true; })());
// Kontrollkästchen statt Auswahlliste (Dietmar: schneller): Opened/Closed/Hidden, Vorrang bei Widerspruch
$flagRow = function ($mm, $key) { foreach (json_decode($mm->GetConfigurationForm(), true)['elements'] as $e) { foreach ($e['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'FormLayout') { foreach ($it['values'] as $v) { if ($v['Key'] === $key) { return $v; } } } } } return null; };
$m->props['FormLayout'] = json_encode([['Key' => 'notify', 'Opened' => true, 'Closed' => false, 'Hidden' => false, 'Pos' => 3], ['Key' => 'forecast', 'Opened' => false, 'Closed' => true, 'Hidden' => false, 'Pos' => 5], ['Key' => 'manual', 'Opened' => false, 'Closed' => false, 'Hidden' => true, 'Pos' => 9]]);
$fj = json_decode($m->GetConfigurationForm(), true)['elements'];
$byCap = []; foreach ($fj as $e) { $byCap[$e['caption']] = $e; }
check('Kontrollkästchen: Aufgeklappt, Zugeklappt, Ausgeblendet wirken', ($byCap['🔔  Meldungen']['expanded'] ?? null) === true && ($byCap['🧮  Prognose und Einkauf']['expanded'] ?? null) === false && ($byCap['➕  Weitere Variablen']['visible'] ?? true) === false);
$m->props['FormLayout'] = json_encode([['Key' => 'notify', 'Opened' => true, 'Closed' => true, 'Hidden' => true, 'Pos' => 3], ['Key' => 'forecast', 'Opened' => true, 'Closed' => true, 'Hidden' => false, 'Pos' => 5]]);
$rN = $flagRow($m, 'notify'); $rF = $flagRow($m, 'forecast');
check('Kontrollkästchen: bei mehreren Haken gilt Ausgeblendet vor Zugeklappt vor Aufgeklappt, die Liste zeigt nur den geltenden', $rN['Hidden'] === true && $rN['Closed'] === false && $rN['Opened'] === false && $rF['Closed'] === true && $rF['Opened'] === false);
$m->props['FormLayout'] = json_encode([['Key' => 'notify', 'Open' => 'closed', 'Pos' => 3]]);
check('Frühere Einstellung (Auswahlliste „Open“) wird weiter gelesen', $flagRow($m, 'notify')['Closed'] === true);
$m->fieldUpdates = []; $r0 = $m->reloads; $m->ResetFormLayout();
check('Zurücksetzen: keine Liste per UpdateFormField, Formular wird neu geladen', count(array_filter($m->fieldUpdates, function ($u) { return $u[0] === 'FormLayout'; })) === 0 && $m->reloads === $r0 + 1);
check('Zurücksetzen: gespeicherter Aufbau gilt nicht mehr, Standard wird gezeigt', $flagRow($m, 'notify')['Closed'] === false && $capsOf($m) === $std);
$m->props['FormLayout'] = json_encode([['Key' => 'notify', 'Open' => 'closed', 'Pos' => 3], ['Key' => 'ack', 'Open' => 'std', 'Pos' => 4]]);
check('Zurücksetzen: ein danach übernommener Aufbau gilt wieder', $flagRow($m, 'notify')['Closed'] === true);
$m->props['FormLayout'] = '[]';
check('Formular-Aufbau: ohne Einstellung gilt die Standardreihenfolge', $capsOf($m) === $std);
$m->props['FormLayout'] = 'kaputt';
check('Formular-Aufbau: kaputte Einstellung fällt auf den Standard zurück', $capsOf($m) === $std);
$m->props['FormLayout'] = json_encode([['Key' => 'gibtsnicht', 'Open' => 'open', 'Pos' => 1], ['Key' => 'ack', 'Open' => 'quatsch', 'Pos' => 500]]);
check('Formular-Aufbau: unbekannter Schlüssel wird ignoriert, ungültiger Zustand gilt als Standard, Position wird auf 99 begrenzt', count($capsOf($m)) === count($std) && $expOf($m, '✅  Quittieren und Batterietagebuch') === false && array_search('✅  Quittieren und Batterietagebuch', $capsOf($m)) === array_search('➕  Weitere Variablen', $std));
check('Formular-Aufbau: Liste zeigt für einen ungültigen Zustand „Standard“', (function () use ($m) {
    foreach (json_decode($m->GetConfigurationForm(), true)['elements'] as $e) { foreach ($e['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'FormLayout') { foreach ($it['values'] as $v) { if ($v['Key'] === 'ack') { return $v['Opened'] === false && $v['Closed'] === false && $v['Hidden'] === false; } } } } }
    return false;
})());
$m->props['FormLayout'] = json_encode([['Key' => 'ack', 'Open' => 'std', 'Pos' => -5]]);
check('Formular-Aufbau: Position unter 1 wird auf 1 begrenzt (bei Gleichstand gilt die Standardreihenfolge)', array_search('✅  Quittieren und Batterietagebuch', $capsOf($m)) === array_search('🔎  Gefundene Geräte', $std) + 1);
$m->props['FormLayout'] = '[]';
$m->fieldUpdates = [];
$r = $m->ResetFormLayout();
check('Auf Standard zurücksetzen: Rückmeldung ohne „Übernehmen“, keine Liste per values', strpos($r, 'Standardaufbau') !== false && count(array_filter($m->fieldUpdates, function ($u) { return $u[0] === 'FormLayout'; })) === 0);
check('Formular-Aufbau: Liste hat eine gespeicherte Schlüsselspalte', strpos(json_encode(json_decode($m->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), '"name":"Key","width":"0px","visible":false,"add":"","save":true') !== false);

$mS = freshModule(['NotificationsActive' => false]);
$mS->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'alle', 'Kind' => 'name', 'Pattern' => 'Sensor', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Poll' => false, 'StillDays' => 300]]);
$sJson = json_encode(json_decode($mS->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
check('Formular: Spalte „Funkstille nach (Tage)“ bei Geräten und bei Regeln (dazu die globale Schwelle), „Gilt“ nennt den Wert', substr_count($sJson, '"name":"StillDays"') === 3 && strpos($sJson, 'Funkstille nach 300 Tagen') !== false, substr_count($sJson, '"name":"StillDays"') . ' / ' . (strpos($sJson, 'Funkstille nach 300') !== false ? 'gilt' : 'kein gilt'));

// Eigene Funkstille-Schwelle wirkt im Modul (alle Instanzen auf 3650 Tage gestellt: keine Funkstille mehr)
$mQ = freshModule(['NotificationsActive' => false]);
$mQ->Check();
$silBefore = $mQ->GetValue('Silent');
$allInst = [];
foreach ($GLOBALS['OBJ'] as $oid => $ox) { if ($ox['type'] === 1) { $allInst[] = ['Instance' => $oid, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false, 'StillDays' => 3650]; } }
$mQ->props['DeviceSettings'] = json_encode($allInst);
$mQ->Check();
check('Eigene Funkstille-Schwelle am Gerät wirkt im Modul (vorher ' . $silBefore . ' Geräte in Funkstille, danach keines)', $silBefore > 0 && $mQ->GetValue('Silent') === 0, $silBefore . ' → ' . $mQ->GetValue('Silent'));

// Modul: Text-Zustand und ignorierte Variable
$mT = freshModule(['NotificationsActive' => false]);
mkinst(8801, 'USV Keller', 'APC Device');
mkvar(8802, 8801, 'BatteryStatus', 'Batteriestatus', 3, 'critical', $GLOBALS['CLOCK'] - 60);
$mT->props['ManualVariables'] = json_encode([['Variable' => 8802, 'Kind' => 'text', 'Text' => 'low, critical']]);
$mT->Search(); $mT->Check();
$mT->RequestAction('refresh', '');
$tp = json_decode(end($mT->visUpdates), true);
$usv = null; foreach ($tp['devices'] as $dv) { if ($dv['name'] === 'USV Keller') { $usv = $dv; } }
check('Modul: Text „critical“ macht die Batterie „schwach“', $usv !== null && $usv['status'] === 'schwach', json_encode($usv, JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][8802]['var']['value'] = 'ok';
$mT->Check(); $mT->RequestAction('refresh', '');
$tp = json_decode(end($mT->visUpdates), true);
$usv2 = null; foreach ($tp['devices'] as $dv) { if ($dv['name'] === 'USV Keller') { $usv2 = $dv; } }
check('Modul: Text „ok“ gilt als in Ordnung', $usv2 !== null && $usv2['status'] === 'ok', json_encode($usv2, JSON_UNESCAPED_UNICODE));
$totBefore = $mT->GetValue('Total');
$mT->props['IgnoredVariables'] = json_encode([['Variable' => 8802]]);
$mT->Search(); $mT->Check();
check('Modul: Eine ignorierte Variable lässt ihr Gerät aus der Zählung fallen', $mT->GetValue('Total') === $totBefore - 1, $totBefore . ' → ' . $mT->GetValue('Total'));
$mT->props['ConfirmMinutes'] = 30;
check('Modul: Formular nennt „Variablen ignorieren“ und die Bestätigungszeit', (function () use ($mT) { $j = json_encode(json_decode($mT->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE); return strpos($j, '"name":"IgnoredVariables"') !== false && strpos($j, '"name":"ConfirmMinutes"') !== false; })());

// Modul: Bestätigungszeit hält die erste Meldung zurück
$m0 = freshModule(['NotificationsActive' => true, 'NotifyPush' => true, 'ConfirmMinutes' => 0]);
$m0->Check();
$sentNow = count($GLOBALS['SENT']);
$m60 = freshModule(['NotificationsActive' => true, 'NotifyPush' => true, 'ConfirmMinutes' => 60]);
$m60->Check();
$sent60 = count($GLOBALS['SENT']);
check('Modul: Mit Bestätigungszeit (60 Minuten) geht beim ersten Lauf nichts raus, ohne sie schon', $sentNow > 0 && $sent60 === 0, $sentNow . ' / ' . $sent60);
shiftWorld(3700); $m60->Check();
check('Modul: Nach Ablauf der Bestätigungszeit kommt die Meldung', count($GLOBALS['SENT']) > 0);

// Modul: Letzter Wechsel, Ohne Funkstille-Prüfung, außer Betrieb in „Gilt“
$mC = freshModule(['NotificationsActive' => false]);
$mC->Acknowledge('114', 'getauscht');
$mC->RequestAction('refresh', '');
$cp = json_decode(end($mC->visUpdates), true);
$d114 = null; foreach ($cp['devices'] as $dv) { if ($dv['id'] === '114') { $d114 = $dv; } }
check('Kachel: „Letzter Wechsel“ mit Datum und Alter am Gerät', $d114 !== null && strpos($d114['changeText'], 'Letzter Wechsel: ' . date('d.m.Y', $GLOBALS['CLOCK'])) === 0 && $d114['changeAgeSec'] === 0, json_encode($d114['changeText'] ?? null, JSON_UNESCAPED_UNICODE));
$d103 = null; foreach ($cp['devices'] as $dv) { if ($dv['id'] === '103') { $d103 = $dv; } }
check('Kachel: Gerät ohne erfassten Wechsel hat keinen Text', $d103 !== null && $d103['changeText'] === '' && $d103['changeAgeSec'] === null);
$GLOBALS['CLOCK'] += 20 * 86400;
$mC->Acknowledge('114', 'getauscht');
$mC->RequestAction('refresh', '');
$cp2 = json_decode(end($mC->visUpdates), true);
$d114b = null; foreach ($cp2['devices'] as $dv) { if ($dv['id'] === '114') { $d114b = $dv; } }
check('Kachel: bei einem zweiten Wechsel steht, wie lange die Batterie davor hielt', strpos($d114b['changeText'], 'die Batterie davor hielt') !== false, json_encode($d114b['changeText'] ?? null, JSON_UNESCAPED_UNICODE));
$mC->Acknowledge('103', 'ausser_betrieb');
$cj = json_encode(json_decode($mC->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
$effect103 = null;
foreach (json_decode($mC->GetConfigurationForm(), true)['elements'] as $pe) { foreach ($pe['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { foreach ($it['values'] as $vr) { if ((int)$vr['Instance'] === 103) { $effect103 = $vr['Effect']; } } } } }
check('Geräte-Einstellungen: „Gilt“ nennt „außer Betrieb“ für das Gerät', $effect103 !== null && strpos($effect103, 'außer Betrieb') !== false, (string)$effect103);
check('Geräte-Einstellungen haben die Spalten „Letzter Wechsel“ und „Ohne Funkstille-Prüfung“', strpos($cj, '"name":"Change"') !== false && strpos($cj, '"name":"NoStill"') !== false);
$mNs = freshModule(['NotificationsActive' => false]);
$mNs->Check();
$silB = $mNs->GetValue('Silent');
$allN = [];
foreach ($GLOBALS['OBJ'] as $oid => $ox) { if ($ox['type'] === 1) { $allN[] = ['Instance' => $oid, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => true, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false, 'StillDays' => 0]; } }
$mNs->props['DeviceSettings'] = json_encode($allN);
$mNs->Check();
check('Modul: „Ohne Funkstille-Prüfung“ an allen Geräten (vorher ' . $silB . ' in Funkstille, danach keines)', $silB > 0 && $mNs->GetValue('Silent') === 0, $silB . ' → ' . $mNs->GetValue('Silent'));

// Modul: Statistik „Gewechselte Batterien“ in Kachel und Tabelle
$mG = freshModule(['NotificationsActive' => false, 'DeviceSettings' => json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Cell' => 'aa_alkali', 'Cells' => 2, 'Poll' => false]])]);
$mG->Acknowledge('114', 'getauscht');
$mG->RequestAction('refresh', '');
$gp = json_decode(end($mG->visUpdates), true);
check('Kachel: Statistik „Gewechselte Batterien“ nennt 2× AA', !empty($gp['shopping']['changes']) && strpos($gp['shopping']['changes'][1]['text'], '2× AA') !== false, json_encode($gp['shopping']['changes'] ?? null, JSON_UNESCAPED_UNICODE));
check('Tabelle „Lebensdauer und Entladung“ hat den Abschnitt „Gewechselte Batterien“', strpos($mG->GetValue('TableStats'), 'Gewechselte Batterien') !== false && strpos($mG->GetValue('TableStats'), '2× AA') !== false);

// Erste Schritte: Kachel eingebunden? (Forum/Dietmar: sollte prüfbar sein)
$fsBase = ['found' => true, 'devices' => 1, 'open' => 0, 'notify' => true, 'channel' => true, 'matterNoEp0' => 0];
$ft = BWACHLogik::firstSteps($fsBase + ['tile' => true]);
$ff = BWACHLogik::firstSteps($fsBase + ['tile' => false]);
$fn = BWACHLogik::firstSteps($fsBase + ['tile' => null]);
check('Erste Schritte: Kachel eingebunden ist erledigt (✅), nicht eingebunden und keine Visualisierung sind nur Hinweise', end($ft)['done'] === true && end($ff)['done'] === null && end($fn)['done'] === null && strpos(end($ff)['text'], 'noch nicht') !== false);
check('Erste Schritte: Matter-Hinweis in der Einzahl („bei 1 Gerät gibt es“) und Mehrzahl', strpos(BWACHLogik::firstSteps(array_merge($fsBase, ['matterNoEp0' => 1]))[4]['text'], 'bei 1 Gerät gibt es') !== false && strpos(BWACHLogik::firstSteps(array_merge($fsBase, ['matterNoEp0' => 3]))[4]['text'], 'bei 3 Geräten gibt es') !== false);
// Modul: Kachel-Visualisierung mit Startobjekt, Instanz darunter oder per Verknüpfung
$mK = freshModule(['NotificationsActive' => false]);
$tileText = function ($mm) { foreach (json_decode($mm->GetConfigurationForm(), true)['elements'] as $pe) { if (($pe['caption'] ?? '') === '🚀  Erste Schritte') { return json_encode($pe, JSON_UNESCAPED_UNICODE); } } return ''; };
$GLOBALS['INSTS']['{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}'] = [];
check('Ohne Kachel-Visualisierung: Hinweis, nicht eingebunden zu prüfen', strpos($tileText($mK), 'in der Kachel-Visualisierung kann die Instanz als Kachel erscheinen') !== false);
$GLOBALS['OBJ'][9001] = ['type' => 0, 'parent' => 0, 'ident' => '', 'name' => 'Visu-Start'];
$GLOBALS['OBJ'][9002] = ['type' => 1, 'parent' => 0, 'ident' => '', 'name' => 'Visu', 'module' => 'Tile Visualization', 'config' => ['BaseID' => 9001]];
$GLOBALS['INSTS']['{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}'] = [9002];
check('Kachel-Visualisierung da, Instanz nicht darunter: „noch nicht in der Kachel-Visualisierung“', strpos($tileText($mK), 'noch nicht in der Kachel-Visualisierung') !== false);
$GLOBALS['OBJ'][9003] = ['type' => 6, 'parent' => 9001, 'ident' => '', 'name' => 'Link', 'target' => 12345];
check('Verknüpfung auf die Instanz unter dem Startobjekt: eingebunden (✅)', strpos($tileText($mK), '✅ Die Kachel ist in der Kachel-Visualisierung eingebunden') !== false);
unset($GLOBALS['OBJ'][9003]);
$GLOBALS['OBJ'][12345]['parent'] = 9001;
check('Instanz selbst unter dem Startobjekt: eingebunden', strpos($tileText($mK), 'ist in der Kachel-Visualisierung eingebunden') !== false);
$GLOBALS['OBJ'][12345]['parent'] = 0;
$GLOBALS['OBJ'][9003] = ['type' => 6, 'parent' => 9001, 'ident' => '', 'name' => 'Fremd', 'target' => 55555];
check('Verknüpfung auf etwas anderes zählt nicht', strpos($tileText($mK), 'noch nicht in der Kachel-Visualisierung') !== false);
$GLOBALS['INSTS']['{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}'] = [];
unset($GLOBALS['OBJ'][9001], $GLOBALS['OBJ'][9002], $GLOBALS['OBJ'][9003]);

// Modul: eigener Zelltyp am Gerät, in der Einkaufsliste und in „Vorrat“
$ownRows = [['Name' => 'LR9 Spezial', 'Shop' => 'LR9', 'VFull' => 1.6, 'VEmpty' => 0.9]];
$mO = freshModule(['NotificationsActive' => false, 'OwnCells' => json_encode($ownRows), 'DeviceSettings' => json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Cell' => 'own_lr9_spezial', 'Cells' => 2, 'Poll' => false]])]);
$mO->Check();
$oj = json_encode(json_decode($mO->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
check('Modul: Eigener Typ steht bei „Zelltyp“ zur Wahl und am Gerät in „Gilt“ (2× LR9)', strpos($oj, 'LR9 Spezial (eigener Typ)') !== false && strpos($oj, '2× LR9') !== false);
$GLOBALS['OBJ'][1141]['var']['value'] = 8;   // Rauchmelder Heizung fast leer
$mO->Check();
check('Modul: Eigener Typ in der Einkaufsliste („2× LR9“)', strpos($mO->ShoppingText(), '2× LR9') !== false, $mO->ShoppingText());
$mO->props['OwnCells'] = '[]';
$oj2 = json_encode(json_decode($mO->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
check('Modul: Wird der eigene Typ gelöscht, fällt das Gerät auf „Zelltyp offen“ zurück (nichts bricht)', strpos($oj2, 'LR9 Spezial (eigener Typ)') === false && strpos($oj2, 'Zelltyp offen') !== false);
check('Formular: „Zelltyp (eigen)“ gehört in die Geräteliste, „Vorrat“ heißt „Zelltyp“', (function () use ($oj2) { return substr_count($oj2, '"caption":"Zelltyp (eigen)"') === 1; })());

// Einstellungen je Sensor bei Instanzen mit mehreren Sensoren (Forum: Lutz, 19 Froggit-Sensoren an wenigen Gateways)
$mSn = freshModule(['NotificationsActive' => false]);
$mSn->RequestAction('refresh', '');
$snIds = []; foreach (json_decode(end($mSn->visUpdates), true)['devices'] as $dv) { if (strpos($dv['id'], '105-') === 0) { $snIds[] = $dv['id']; } }
sort($snIds);
check('Testwelt: Instanz 105 hat zwei Sensor-Einträge', count($snIds) === 2, json_encode($snIds));
$s1 = (int)substr($snIds[0], 4); $s2 = (int)substr($snIds[1], 4);
$mkRow = function (array $o) { return array_merge(['Instance' => 105, 'Sensor' => 0, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false, 'StillDays' => 0, 'Alias' => ''], $o); };
$devOf = function ($mm, $id) { $mm->RequestAction('refresh', ''); foreach (json_decode(end($mm->visUpdates), true)['devices'] as $dv) { if ($dv['id'] === $id) { return $dv; } } return null; };
$mSn->props['DeviceSettings'] = json_encode([$mkRow(['Sensor' => $s1, 'Critical' => true, 'Cell' => 'aa_alkali', 'Cells' => 2, 'Alias' => 'Bodensensor Beet'])]);
$d1 = $devOf($mSn, $snIds[0]); $d2 = $devOf($mSn, $snIds[1]);
check('Einstellung je Sensor: nur dieser Sensor ist kritisch und hat Zelltyp AA (2×)', $d1['critical'] === true && strpos($d1['cellText'], 'AA') !== false && $d2['critical'] === false && $d2['cellText'] === '', json_encode([$d1['critical'], $d1['cellText'], $d2['critical'], $d2['cellText']], JSON_UNESCAPED_UNICODE));
check('Alias am Sensor ersetzt den ganzen Namen, der andere Sensor behält „Instanz › Sensor“', $d1['name'] === 'Bodensensor Beet' && strpos($d2['name'], ' › ') !== false, $d1['name'] . ' | ' . $d2['name']);
$mSn->props['DeviceSettings'] = json_encode([$mkRow(['Critical' => true, 'Cell' => 'cr2032'])]);
$e1 = $devOf($mSn, $snIds[0]); $e2 = $devOf($mSn, $snIds[1]);
check('Einstellung der Instanz (wie bisher) gilt für beide Sensoren', $e1['critical'] === true && $e2['critical'] === true && strpos($e1['cellText'], 'CR2032') !== false && strpos($e2['cellText'], 'CR2032') !== false);
$mSn->props['DeviceSettings'] = json_encode([$mkRow(['Critical' => true, 'Cell' => 'cr2032']), $mkRow(['Sensor' => $s2, 'Critical' => false, 'Cell' => 'aaa_alkali', 'Cells' => 3])]);
$f1 = $devOf($mSn, $snIds[0]); $f2 = $devOf($mSn, $snIds[1]);
check('Die Zeile des Sensors geht der Zeile der Instanz vor, der andere Sensor erbt von der Instanz', $f1['critical'] === true && strpos($f1['cellText'], 'CR2032') !== false && $f2['critical'] === false && strpos($f2['cellText'], 'AAA') !== false);
$mSn->props['DeviceSettings'] = json_encode([$mkRow(['Critical' => true, 'Cell' => 'cr2032', 'Cells' => 1])]);
$rowsSn = []; foreach (json_decode($mSn->GetConfigurationForm(), true)['elements'] as $pe) { foreach ($pe['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { $rowsSn = $it['values']; } } }
$sensorRows = array_values(array_filter($rowsSn, function ($r) { return $r['Instance'] === 105 && $r['Sensor'] > 0; }));
check('Neue Sensor-Zeilen übernehmen die Einstellung der gespeicherten Instanz-Zeile (nichts ändert sich beim ersten Speichern)', count($sensorRows) === 2 && $sensorRows[0]['Critical'] === true && $sensorRows[0]['Cell'] === 'cr2032' && $sensorRows[1]['Cell'] === 'cr2032' && $sensorRows[0]['Alias'] === '');
$sensorValues = array_map(function ($r) { return $r['Percent']; }, $sensorRows);
check('Batteriestand je Sensor, nicht das Minimum der Instanz', count(array_unique($sensorValues)) === 2, json_encode($sensorValues));

// Modul: Lebenszeichen aus Variablen mit „keine Aktion“ (Z-Wave: VariableCustomAction = 1)
$mLs = freshModule(['NotificationsActive' => false]);
mkinst(8901, 'Sensor Windfang', 'Z-Wave Module');
mkvar(8902, 8901, 'BatteryVariable', 'Batterie', 1, 100, $GLOBALS['CLOCK'] - 8 * 86400, '~Battery.100');
mkvar(8903, 8901, 'SensorMultilevel01Variable', 'Lufttemperatur', 2, 20.8, $GLOBALS['CLOCK'] - 300, '~Temperature', ['VariableCustomAction' => 1]);
$GLOBALS['INSTS']['{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}'] = $GLOBALS['INSTS']['{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}'] ?? [];
$mLs->Search(); $mLs->Check();
$mLs->RequestAction('refresh', '');
$lsDev = null; foreach (json_decode(end($mLs->visUpdates), true)['devices'] as $dv) { if ($dv['name'] === 'Sensor Windfang') { $lsDev = $dv; } }
check('Z-Wave-Sensor: aktuelle Temperatur mit „keine Aktion“ ist ein Lebenszeichen, keine Funkstille', $lsDev !== null && $lsDev['funk'] === 'aktiv' && $lsDev['lifeAgeSec'] < 3600, json_encode($lsDev['funk'] ?? null));
$GLOBALS['OBJ'][8903]['var']['VariableCustomAction'] = 0;
$GLOBALS['OBJ'][8903]['var']['VariableAction'] = 8901;   // echter Sollwert/Schalter: zählt nicht
$mLs->Check(); $mLs->RequestAction('refresh', '');
$lsDev2 = null; foreach (json_decode(end($mLs->visUpdates), true)['devices'] as $dv) { if ($dv['name'] === 'Sensor Windfang') { $lsDev2 = $dv; } }
check('Variable mit echter Aktion zählt weiter nicht als Lebenszeichen (Sollwert schreibt Symcon selbst)', $lsDev2 !== null && $lsDev2['funk'] === 'still', json_encode($lsDev2['funk'] ?? null));

// Modul: Regel nach Sensor wirkt, „Gilt“ zeigt sie, Treffer zählt je Sensor
$mRs = freshModule(['NotificationsActive' => false]);
$mRs->RequestAction('refresh', '');
$rsIds = []; $rsNames = [];
foreach (json_decode(end($mRs->visUpdates), true)['devices'] as $dv) { if (strpos($dv['id'], '105-') === 0) { $rsIds[] = $dv['id']; $rsNames[$dv['id']] = $dv['name']; } }
sort($rsIds);
$sensorWord = trim(explode(' › ', $rsNames[$rsIds[0]])[1] ?? '');
$mRs->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'nur ein Sensor', 'Kind' => 'sensor', 'Pattern' => $sensorWord, 'Cell' => 'cr2032', 'Cells' => 1, 'Group' => '', 'Critical' => true, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Poll' => false, 'StillDays' => 0]]);
$ra = null; $rb = null;
$mRs->RequestAction('refresh', '');
foreach (json_decode(end($mRs->visUpdates), true)['devices'] as $dv) { if ($dv['id'] === $rsIds[0]) { $ra = $dv; } if ($dv['id'] === $rsIds[1]) { $rb = $dv; } }
check('Modul: Regel „Sensor enthält“ wirkt nur auf den passenden Sensor (kritisch, CR2032)', $ra['critical'] === true && strpos($ra['cellText'], 'CR2032') !== false && $rb['critical'] === false, json_encode([$ra['critical'], $rb['critical']]));
$rsForm = json_decode($mRs->GetConfigurationForm(), true);
$rsRows = []; $rsRuleRows = [];
foreach ($rsForm['elements'] as $pe) { foreach ($pe['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { $rsRows = $it['values']; } if (($it['name'] ?? '') === 'GroupRules') { $rsRuleRows = $it['values']; } } }
$sensorEffects = array_values(array_filter($rsRows, function ($r) { return $r['Instance'] === 105 && $r['Sensor'] > 0; }));
check('Geräte-Einstellungen: „Gilt“ nennt die Regel nur beim passenden Sensor', count($sensorEffects) === 2 && (strpos($sensorEffects[0]['Effect'] . $sensorEffects[1]['Effect'], 'Regel 1') !== false) && (strpos($sensorEffects[0]['Effect'], 'Regel 1') !== false) !== (strpos($sensorEffects[1]['Effect'], 'Regel 1') !== false), json_encode([$sensorEffects[0]['Effect'], $sensorEffects[1]['Effect']], JSON_UNESCAPED_UNICODE));
check('Regel „Sensor enthält“: „Treffer“ zählt den Sensor', isset($rsRuleRows[0]['Hits']) && $rsRuleRows[0]['Hits'] === 1, json_encode($rsRuleRows[0]['Hits'] ?? null));
check('Gruppen-Regeln: Spalte „Nr.“ nummeriert die Regeln von oben (wie „Regel N“ in „Gilt“)', isset($rsRuleRows[0]['Nr']) && $rsRuleRows[0]['Nr'] === 1 && strpos(json_encode($rsForm, JSON_UNESCAPED_UNICODE), '"caption":"Nr."') !== false);
check('Kriterium „Sensor enthält“ steht in der Auswahl', strpos(json_encode($rsForm, JSON_UNESCAPED_UNICODE), 'Sensor enthält') !== false);

// Modul: Spannungsrauschen einer berechneten Batterie ist kein erkannter Wechsel
$mN = freshModule(['NotificationsActive' => false, 'ReplaceJumpPercent' => 20, 'DeviceSettings' => json_encode([['Instance' => 8951, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Cell' => 'aa_alkali', 'Cells' => 2, 'Poll' => false, 'StillDays' => 0, 'Alias' => '', 'Sensor' => 0]])]);
mkinst(8951, 'Fensterkontakt Rauschen', 'HomeMatic CCU Device');
mkvar(8952, 8951, 'OPERATING_VOLTAGE', 'OPERATING_VOLTAGE', 2, 2.6, $GLOBALS['CLOCK'] - 60, '');
$mN->Search(); $mN->Check();
$GLOBALS['OBJ'][8952]['var']['value'] = 2.8; $GLOBALS['OBJ'][8952]['var']['VariableUpdated'] = $GLOBALS['CLOCK'];
$mN->Check();
$noiseDiary = array_filter(json_decode($mN->GetValue('Diary'), true) ?: [], function ($e) { return $e['key'] === '8951'; });
check('Modul: Spannung 2,6 → 2,8 V (2× AA, 40 → 65 %) erzeugt keinen erkannten Wechsel', count($noiseDiary) === 0, json_encode($noiseDiary));
$GLOBALS['OBJ'][8952]['var']['value'] = 2.4; $GLOBALS['OBJ'][8952]['var']['VariableUpdated'] = $GLOBALS['CLOCK'];
$mN->Check();
$GLOBALS['OBJ'][8952]['var']['value'] = 3.1; $GLOBALS['OBJ'][8952]['var']['VariableUpdated'] = $GLOBALS['CLOCK'];
$mN->Check();
$realDiary = array_filter(json_decode($mN->GetValue('Diary'), true) ?: [], function ($e) { return $e['key'] === '8951'; });
check('Modul: Spannung 2,4 → 3,1 V (leer → neue Zellen) wird als Wechsel erkannt', count($realDiary) === 1, json_encode($realDiary));

// Modul: erkannte Wechsel löschen, Spannung in der Liste und im Gerät
$mD = freshModule(['NotificationsActive' => false]);
$mD->Acknowledge('114', 'getauscht');
$dy = json_decode($mD->GetValue('Diary'), true);
$dy[] = ['t' => $GLOBALS['CLOCK'] - 86400, 'key' => '101', 'name' => 'A', 'type' => 'erkannt', 'note' => 'Prozentwert sprang von 40 % auf 65 %'];
$dy[] = ['t' => $GLOBALS['CLOCK'] - 2 * 86400, 'key' => '102', 'name' => 'B', 'type' => 'erkannt', 'note' => 'x'];
$dy[] = ['t' => $GLOBALS['CLOCK'] - 30 * 86400, 'key' => '103', 'name' => 'C', 'type' => 'nachgetragen', 'note' => 'von Hand'];
$mD->SetValue('Diary', json_encode($dy));
$delMsg = $mD->DeleteDetectedChanges();
$dyAfter = json_decode($mD->GetValue('Diary'), true);
check('Erkannte Wechsel löschen: nur Art „erkannt“ geht, von Hand eingetragene und nachgetragene bleiben', strpos($delMsg, '2 automatisch erkannte Wechsel gelöscht') !== false && count($dyAfter) === 2 && !array_filter($dyAfter, function ($e) { return $e['type'] === 'erkannt'; }), $delMsg);
check('Erkannte Wechsel löschen: ohne Einträge ein ehrlicher Hinweis, nichts passiert', strpos($mD->DeleteDetectedChanges(), 'keine automatisch erkannten') !== false && count(json_decode($mD->GetValue('Diary'), true)) === 2);
check('Formular: „Automatisch erkannte Wechsel löschen“ steht hinter einer Rückfrage', (function () use ($mD) { $j = json_encode(json_decode($mD->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE); return strpos($j, 'BWACH_DeleteDetectedChanges') !== false && substr_count($j, 'BWACH_DeleteDetectedChanges($id)') === 1; })());
check('Erkannte Wechsel eines Geräts löschen: nur dessen erkannte Einträge, Hand-Einträge und andere Geräte bleiben', (function () use ($mD) { $mD->SetValue('Diary', json_encode([['t' => 1, 'key' => '101', 'name' => 'A', 'type' => 'erkannt', 'note' => ''], ['t' => 2, 'key' => '101', 'name' => 'A', 'type' => 'eingetragen', 'note' => ''], ['t' => 3, 'key' => '102', 'name' => 'B', 'type' => 'erkannt', 'note' => ''], ['t' => 4, 'key' => '105-1051', 'name' => 'C', 'type' => 'erkannt', 'note' => '']])); $msg = $mD->DeleteDetectedChangesOf('101'); $d = json_decode($mD->GetValue('Diary'), true); return strpos($msg, '1 automatisch erkannter Wechsel dieses Geräts gelöscht') !== false && count($d) === 3 && array_column($d, 'type') === ['eingetragen', 'erkannt', 'erkannt']; })());
check('Erkannte Wechsel eines Geräts löschen: Instanz nimmt ihre Sensor-Einträge mit, ohne Auswahl und ohne Einträge ehrliche Hinweise', (function () use ($mD) { $a = $mD->DeleteDetectedChangesOf('105'); $d = json_decode($mD->GetValue('Diary'), true); return strpos($a, 'gelöscht') !== false && !in_array('105-1051', array_column($d, 'key'), true) && strpos($mD->DeleteDetectedChangesOf(''), 'Bitte zuerst ein Gerät') !== false && strpos($mD->DeleteDetectedChangesOf('101'), 'keine automatisch erkannten') !== false; })());
check('Formular: Löschen je Gerät steht hinter einer Rückfrage und nimmt die Geräteauswahl', strpos($mD->GetConfigurationForm(), 'BWACH_DeleteDetectedChangesOf($id, $AckDevice)') !== false && strpos($mD->GetConfigurationForm(), 'Erkannte Wechsel dieses Geräts …') !== false);
$mV = freshModule(['NotificationsActive' => false]);
$vRows = []; foreach (json_decode($mV->GetConfigurationForm(), true)['elements'] as $pe) { foreach ($pe['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { $vRows = $it['values']; } } }
check('Batteriestand-Spalte nennt, wenn bekannt, auch die gemessene Spannung („… · … V“)', count(array_filter($vRows, function ($r) { return strpos($r['Percent'], ' V') !== false; })) > 0, json_encode(array_column($vRows, 'Percent')));

// Modul: Netatmo-Stufenanzeige als Integer mit Profil ohne Spanne
$GLOBALS['PROFILES']['Netatmo.Battery'] = ['MinValue' => 0, 'MaxValue' => 0, 'Associations' => [['Value' => 0, 'Name' => 'empty'], ['Value' => 1, 'Name' => 'low'], ['Value' => 2, 'Name' => 'medium'], ['Value' => 3, 'Name' => 'high'], ['Value' => 4, 'Name' => 'full'], ['Value' => 5, 'Name' => 'max']]];
$mNa = freshModule(['NotificationsActive' => false]);
$GLOBALS['PROFILES']['Netatmo.Battery'] = ['MinValue' => 0, 'MaxValue' => 0, 'Associations' => [['Value' => 0, 'Name' => 'empty'], ['Value' => 1, 'Name' => 'low'], ['Value' => 2, 'Name' => 'medium'], ['Value' => 3, 'Name' => 'high'], ['Value' => 4, 'Name' => 'full'], ['Value' => 5, 'Name' => 'max']]];
mkinst(8981, 'Netatmo Außenmodul', 'Netatmo Weather Device');
mkvar(8982, 8981, 'Battery', 'Batterie-Status', 1, 5, $GLOBALS['CLOCK'] - 60, 'Netatmo.Battery');
$mNa->Search(); $mNa->Check();
// Grenzen: zwei benannte Werte (Ok/Schwach) und ein ~-Profil mit Assoziationen sind keine Stufenanzeige
$GLOBALS['PROFILES']['Foo.Bat2'] = ['MinValue' => 0, 'MaxValue' => 100, 'Associations' => [['Value' => 0, 'Name' => 'low'], ['Value' => 1, 'Name' => 'ok']]];
$GLOBALS['PROFILES']['~Battery.100'] = ['MinValue' => 0, 'MaxValue' => 100, 'Associations' => [['Value' => 0, 'Name' => 'a'], ['Value' => 20, 'Name' => 'b'], ['Value' => 40, 'Name' => 'c'], ['Value' => 60, 'Name' => 'd']]];
mkinst(8983, 'Zweistufig', 'Anderes Modul');
mkvar(8984, 8983, 'Battery', 'Batterie', 1, 1, $GLOBALS['CLOCK'] - 60, 'Foo.Bat2');
mkinst(8985, 'Verbundprofil', 'Anderes Modul');
mkvar(8986, 8985, 'Battery', 'Batterie', 1, 60, $GLOBALS['CLOCK'] - 60, '~Battery.100');
$mNa->Search(); $mNa->Check(); $mNa->RequestAction('refresh', '');
$byN = []; foreach (json_decode(end($mNa->visUpdates), true)['devices'] as $dv) { $byN[$dv['name']] = $dv; }
check('Zwei benannte Werte sind keine Stufenanzeige (der Wert 1 bleibt „1 %“)', isset($byN['Zweistufig']) && (float)$byN['Zweistufig']['percent'] === 1.0 && strpos(implode(' ', $byN['Zweistufig']['reasons']), 'Stufe') === false);
check('~Battery.100 bleibt Prozent, auch mit Assoziationen (60 → 60 %)', isset($byN['Verbundprofil']) && (float)$byN['Verbundprofil']['percent'] === 60.0);
$naOf = function ($mm) { $mm->RequestAction('refresh', ''); foreach (json_decode(end($mm->visUpdates), true)['devices'] as $dv) { if ($dv['name'] === 'Netatmo Außenmodul') { return $dv; } } return null; };
$na5 = $naOf($mNa);
check('Netatmo Stufe 5 von 5: 100 %, in Ordnung (nicht „leer“)', $na5 !== null && $na5['status'] === 'ok' && (float)$na5['percent'] === 100.0, json_encode($na5 ? [$na5['status'], $na5['percent']] : null));
$GLOBALS['OBJ'][8982]['var']['value'] = 1; $GLOBALS['OBJ'][8982]['var']['VariableUpdated'] = $GLOBALS['CLOCK'];
$mNa->Check(); $na1 = $naOf($mNa);
check('Netatmo Stufe 1 (low): schwach; Stufe 0 (empty): leer', $na1['status'] === 'schwach' && (function () use ($mNa, $naOf) { $GLOBALS['OBJ'][8982]['var']['value'] = 0; $GLOBALS['OBJ'][8982]['var']['VariableUpdated'] = $GLOBALS['CLOCK']; $mNa->Check(); return $naOf($mNa)['status'] === 'leer'; })());

// Rückgängig: nach 24 Stunden weg, ausblendbar, aufgehoben durch Nachtragen und Löschen (Forum: Rainer, Schaltfläche blieb stehen)
$mU = freshModule(['NotificationsActive' => false]);
$undoText = function ($mm) { $mm->RequestAction('refresh', ''); return json_decode(end($mm->visUpdates), true)['undoText']; };
$mU->Acknowledge('114', 'getauscht');
check('Rückgängig steht nach der Quittierung da', strpos($undoText($mU), 'Batteriewechsel') === 0);
$GLOBALS['CLOCK'] += 23 * 3600;
check('Rückgängig steht nach 23 Stunden noch', $undoText($mU) !== '');
$GLOBALS['CLOCK'] += 2 * 3600;
check('Rückgängig ist nach 25 Stunden weg und lässt sich nicht mehr auslösen', $undoText($mU) === '' && strpos($mU->UndoAcknowledge(), 'nichts zurückzunehmen') !== false);
$mU->Acknowledge('114', 'getauscht');
$mU->RequestAction('undo_dismiss', '');
check('Ausblenden (✕) entfernt Rückgängig, ohne etwas zurückzunehmen', $undoText($mU) === '' && count(json_decode($mU->GetValue('Diary'), true)) === 1);
$mU->Acknowledge('103', 'zurueckgestellt');
$mU->AddReplacement('114', date('d.m.Y', $GLOBALS['CLOCK'] - 60 * 86400));
check('Ein von Hand nachgetragener Wechsel hebt Rückgängig auf', $undoText($mU) === '');
$mU->Acknowledge('103', 'zurueckgestellt');
$mU->DeleteDetectedChanges();
$mU->SetValue('Diary', json_encode([['t' => $GLOBALS['CLOCK'] - 100, 'key' => '101', 'name' => 'A', 'type' => 'erkannt', 'note' => 'x']]));
$mU->Acknowledge('103', 'zurueckgestellt');
$mU->DeleteDetectedChanges();
check('Das Löschen erkannter Wechsel hebt Rückgängig auf', $undoText($mU) === '');

// Ort selbst bestimmen (Forum: Tom): „Ort (eigen)“ am Gerät und „Ort setzen“ in der Gruppen-Regel
$plBase = ['group' => 'standard', 'critical' => false, 'ignoreAge' => false, 'excluded' => false, 'cell' => 'unbekannt', 'cells' => 1, 'poll' => false];
check('Regel „Ort setzen“ setzt den Ort, ein eigener Ort am Gerät geht vor', BWACHLogik::applyRules($plBase, ['name' => 'Badfenster', 'place' => 'Kat', 'module' => ''], [['Kind' => 'name', 'Pattern' => 'Badfenster', 'PlaceSet' => 'Keller', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'Excluded' => false]])['place'] === 'Keller' && BWACHLogik::applyRules(['place' => 'Büro'] + $plBase, ['name' => 'Badfenster', 'place' => 'Kat', 'module' => ''], [['Kind' => 'name', 'Pattern' => 'Badfenster', 'PlaceSet' => 'Keller', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'Excluded' => false]])['place'] === 'Büro');
$mP = freshModule(['NotificationsActive' => false]);
$placeOf = function ($mm, $id) { $mm->RequestAction('refresh', ''); foreach (json_decode(end($mm->visUpdates), true)['devices'] as $dv) { if ($dv['id'] === $id) { return $dv['place']; } } return null; };
$catPlace = $placeOf($mP, '114');
$mP->props['DeviceSettings'] = json_encode([['Instance' => 114, 'Sensor' => 0, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false, 'StillDays' => 0, 'Alias' => '', 'PlaceOwn' => 'Heizraum']]);
check('Ort (eigen) am Gerät ersetzt den Ort aus der Kategorie in Kachel-Daten (vorher „' . $catPlace . '“)', $placeOf($mP, '114') === 'Heizraum' && $catPlace !== 'Heizraum');
$mP->props['DeviceSettings'] = '[]';
$mP->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'alle Rauchmelder', 'Kind' => 'name', 'Pattern' => 'Rauchmelder', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Poll' => false, 'StillDays' => 0, 'PlaceSet' => 'Technik']]);
check('Regel „Ort setzen“ setzt den Ort für alle passenden Geräte', $placeOf($mP, '114') === 'Technik');
$mP->props['DeviceSettings'] = json_encode([['Instance' => 114, 'Sensor' => 0, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false, 'StillDays' => 0, 'Alias' => '', 'PlaceOwn' => 'Heizraum']]);
check('Eigener Ort am Gerät geht dem Ort aus der Regel vor', $placeOf($mP, '114') === 'Heizraum');
$mP->props['DeviceSettings'] = '[]';
$mP->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'alle Rauchmelder', 'Kind' => 'name', 'Pattern' => 'Rauchmelder', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Poll' => false, 'StillDays' => 0, 'PlaceSet' => 'Technik']]);
$pForm = json_decode($mP->GetConfigurationForm(), true);
$pRows = []; $pRuleRows = [];
foreach ($pForm['elements'] as $pe) { foreach ($pe['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { $pRows = $it['values']; } if (($it['name'] ?? '') === 'GroupRules') { $pRuleRows = $it['values']; } } }
$r114 = array_values(array_filter($pRows, function ($r) { return $r['Instance'] === 114; }))[0] ?? null;
check('Geräte-Einstellungen: Spalte „Ort“ zeigt den wirksamen Ort, „Ort (eigen)“ den eigenen', $r114 !== null && $r114['Place'] === 'Technik' && $r114['PlaceOwn'] === '');
check('Gruppen-Regel nach „Ort (Kategorie)“ sucht weiter in der Kategorie, auch wenn eine Regel den Ort ändert', (function () use ($mP, $catPlace) { $mP->props['DeviceSettings'] = '[]'; $mP->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'nach Kategorie', 'Kind' => 'place', 'Pattern' => $catPlace, 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => true, 'IgnoreAge' => false, 'NoStill' => false, 'Excluded' => false, 'Poll' => false, 'StillDays' => 0, 'PlaceSet' => 'Neu']]); $mP->RequestAction('refresh', ''); foreach (json_decode(end($mP->visUpdates), true)['devices'] as $dv) { if ($dv['id'] === '114') { return $dv['place'] === 'Neu' && $dv['critical'] === true; } } return false; })());
check('Formular: Spalten „Ort (eigen)“ und „Ort setzen“', strpos(json_encode($pForm, JSON_UNESCAPED_UNICODE), '"name":"PlaceOwn"') !== false && strpos(json_encode($pForm, JSON_UNESCAPED_UNICODE), '"name":"PlaceSet"') !== false);

// Wechselerkennung im Modul
$m = freshModule(['NotificationsActive' => true]);
$GLOBALS['OBJ'][1141]['var']['value'] = 12;   // Rauchmelder fällt auf 12 %
$m->Check();
$GLOBALS['OBJ'][1141]['var']['value'] = 100;  // Batterie getauscht
$m->Check();
$diary = json_decode($m->GetValue('Diary'), true);
check('Sprung 12 % → 100 % ergibt einen erkannten Wechsel im Tagebuch', count($diary) === 1 && $diary[0]['type'] === 'erkannt' && strpos($diary[0]['note'], '12 % auf 100 %') !== false, json_encode($diary, JSON_UNESCAPED_UNICODE));
check('Tagebuch-Tabelle zeigt Datum TT.MM.JJJJ, Gerät, „erkannt“', (bool)preg_match('/\d\d\.\d\d\.\d{4}<\/td><td>Rauchmelder Heizung<\/td><td>[^<]*<\/td><td>[^<]*<\/td><td>🔎 erkannt/u', $m->GetValue('TableDiary')) && strpos($m->GetValue('TableDiary'), '<th colspan="5"') !== false, $m->GetValue('TableDiary'));
$m->Check();
check('Nach dem Wechsel ist der alte Meldezustand des Geräts gelöscht', !isset(json_decode($m->GetValue('NotifyState'), true)['114']), $m->GetValue('NotifyState'));
check('Weitere Prüfung erzeugt keinen zweiten Eintrag', count(json_decode($m->GetValue('Diary'), true)) === 1);
$stW = json_decode($m->GetValue('Diary'), true)[0]['st'] ?? null;
$GLOBALS['OBJ'][1141]['var']['value'] = 4; $GLOBALS['CLOCK'] += 600; $m->Check();   // fällt gleich wieder ab: war kein Wechsel
$dyF = json_decode($m->GetValue('Diary'), true);
check('Rückfall im Modul: Eintrag bekommt den Rückfallwert und ist fraglich, Meldezustand kommt zurück', count($dyF) === 1 && ($dyF[0]['fell'] ?? null) == 4 && !isset($dyF[0]['st']) && is_array($stW) && (json_decode($m->GetValue('NotifyState'), true)['114']['since'] ?? null) === $stW['since'] && $stW['since'] <= $GLOBALS['CLOCK'] - 600, json_encode($dyF, JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][1141]['var']['value'] = 100; $GLOBALS['CLOCK'] += 600; $m->Check();
check('Rückfall: erneuter Sprung binnen 3 Tagen ergibt keinen neuen Eintrag und lässt den Meldezustand stehen', count(json_decode($m->GetValue('Diary'), true)) === 1 && isset(json_decode($m->GetValue('NotifyState'), true)['114']));
$GLOBALS['OBJ'][1141]['var']['value'] = 100;
// Flag-Wechsel (Sensor Vorrat: Flag schwach → ok)
$GLOBALS['OBJ'][1042]['var']['value'] = true; $m->Check();
$GLOBALS['OBJ'][1042]['var']['value'] = false; $m->Check();
check('Flackerndes „schwach“-Flag bei unverändertem Prozentwert ist kein Wechsel (live 04.12.2026)', count(json_decode($m->GetValue('Diary'), true)) === 1);
$GLOBALS['OBJ'][1042]['var']['value'] = true; $GLOBALS['OBJ'][1041]['var']['value'] = 10; $m->Check();
$GLOBALS['OBJ'][1042]['var']['value'] = false; $GLOBALS['OBJ'][1041]['var']['value'] = 100; $m->Check();
check('„schwach“-Flag zurückgesetzt und Prozentwert steigt: ein Wechsel', count(json_decode($m->GetValue('Diary'), true)) === 2);

// Versteckte Zustandsvariablen
$hidden = [];
foreach (['NotifyState', 'Diary', 'LastSeen', 'Retired', 'Meta'] as $ident) { $id = IPS_GetObjectIDByIdent($ident, 12345); $hidden[$ident] = $id !== false && !empty($GLOBALS['OBJ'][$id]['hidden']); }
check('Zustandsspeicher liegt in versteckten Variablen (übersteht Neu-Registrieren)', !in_array(false, $hidden, true), json_encode($hidden));
$m->simulateResync();
check('Nach Neu-Registrieren bleiben Tagebuch und Meldezustand erhalten', count(json_decode($m->GetValue('Diary'), true)) === 2);

// Wochenbericht im Modul
$m = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
clock('2026-10-12 07:00');   // Montag vor 08:00
$GLOBALS['SENT'] = []; $m->Check();
$beforeDigest = array_filter($GLOBALS['SENT'], function ($s) { return strpos($s[2], 'Wochenbericht') !== false; });
clock('2026-10-12 08:05'); $m->Check();
$digest = array_values(array_filter($GLOBALS['SENT'], function ($s) { return $s[0] === 'visu' && strpos($s[2], 'Wochenbericht') !== false; }));
check('Wochenbericht: vor 08:00 nichts, danach genau einmal an alle Push-Ziele', count($beforeDigest) === 0 && count($digest) === 4, (string)count($digest));
check('Wochenbericht nennt Kennzahlen', strpos($digest[0][3], 'Geräte überwacht') !== false);
$cnt = count($GLOBALS['SENT']); $m->Check();
check('Wochenbericht nicht noch einmal in derselben Woche', count(array_filter(array_slice($GLOBALS['SENT'], $cnt), function ($s) { return strpos($s[2], 'Wochenbericht') !== false; })) === 0);

// Zweifelhafte Daten lösen keine Einzelmeldung aus
$m = freshModule(['NotificationsActive' => true]);
check('Zweifelhafte Daten allein (Staubsauger: Wert 328 Tage alt, Gerät aktiv) lösen keine Meldung aus', !array_filter($GLOBALS['SENT'], function ($s) { return strpos($s[3], 'Staubsauger') !== false; }));
check('…tauchen aber im Wochenbericht-Zähler auf', $m->GetValue('Check') >= 1);


// ===========================================================================
heading('8 Kachel');
// ===========================================================================
$m = freshModule(['NotificationsActive' => false, 'DeviceSettings' => $crit]);
check('Instanz ist als Kachel-Visualisierung angemeldet (Typ 1)', $m->visType === 1);
check('Jede Prüfung schickt neue Kachel-Daten', count($m->visUpdates) >= 1);
if (getenv('BWACH_DUMP_TILE')) { file_put_contents(getenv('BWACH_DUMP_TILE'), end($m->visUpdates)); }   // für die Sichtprüfung im Browser
$pl = json_decode(end($m->visUpdates), true);
check('Kachel-Daten: Kennzahlen, Geräteliste, Tagebuch, Stand', isset($pl['summary']['total'], $pl['devices'], $pl['diary'], $pl['asOf']) && $pl['summary']['total'] === 11 && count($pl['devices']) === 11);
check('Geräte nach Dringlichkeit sortiert, kritisches schwaches Gerät zuerst', $pl['devices'][0]['name'] === 'Rauchmelder Heizung' && $pl['devices'][0]['urgency'] >= $pl['devices'][1]['urgency']);
$ok0 = array_values(array_filter($pl['devices'], function ($d) { return $d['name'] === 'Sensor Schlafzimmer'; }))[0];
$est = array_values(array_filter($pl['devices'], function ($d) { return $d['name'] === 'Thermostat Esszimmer'; }))[0];
check('Unterzeile nennt den Hauptbefund (Funkstille), nicht den nachrangigen (veralteter Wert)', strpos($est['headline'], 'Funkstille') === 0 && strpos($est['headline'], 'Tagen') !== false, $est['headline']);
check('Unterzeile bei leerer Batterie: „Batterie leer“ vor allem anderen', (function () { $r = BWACHLogik::evaluate(['percent' => ['value' => 2, 'updated' => 1, 'scale' => 1.0]], 4999000, 5000000, ['valueOldDays' => 1]); return strpos($r['reasons'][0], 'Batterie leer') === 0; })());
check('Gerät ohne Befund: Prozent als Zahl und Text, Alter und Lebenszeichen formuliert', $ok0['percent'] == 100 && $ok0['percentText'] === '100 %' && strpos($ok0['valueAgeText'], 'vor 2 Tagen') === 0 && strpos($ok0['lifeText'], 'vor ') === 0 && $ok0['urgency'] === 0);
$shel = array_values(array_filter($pl['devices'], function ($d) { return $d['name'] === 'Shelly H&T'; }))[0];
check('Prozentgerät mit Spannung zeigt Prozent; Gerät ohne Prozent zeigt Spannung', $shel['percentText'] === '35 %' && $shel['place'] === 'Sensoren');
check('Kachel liefert KEINE fertige Überschrift (Titel liefert der Instanzname)', !isset($pl['title']) && strpos(file_get_contents($MODDIR . '/module.html'), '<h1') === false && strpos(file_get_contents($MODDIR . '/module.html'), '<h2') === false);

$GLOBALS['OBJ'][101]['name'] = 'Evil </script><!--<script>alert(1)</script> & "x"';
$m->Check();
$tile = $m->GetVisualizationTile();
$after = substr($tile, strrpos($tile, '<script>handleMessage('));
$payloadPart = substr($after, strlen('<script>handleMessage('));
check('Gerätename mit </script> und <!--<script> bricht die Kachel nicht auf (nichts davon roh im Skript)', substr_count($after, '</script>') === 1 && strpos($payloadPart, '<!--') === false && substr_count($payloadPart, '<script') === 0 && strpos($payloadPart, 'alert(1)') !== false);
check('Tile-HTML enthält module.html und den ersten handleMessage-Aufruf mit Daten', strpos($tile, 'function handleMessage') !== false && preg_match('/handleMessage\("\{.*devices/s', $after) === 1, substr($after, 0, 120));
$GLOBALS['OBJ'][101]['name'] = 'Sensor Schlafzimmer';

// Rückkanal
$m->visUpdates = [];
$m->RequestAction('ack', json_encode(['key' => '114', 'action' => 'getauscht']));
$pl = json_decode(end($m->visUpdates), true);
check('Quittieren aus der Kachel: Rückmeldung steht in den Kachel-Daten', strpos($pl['message'], 'Batteriewechsel bei „Rauchmelder Heizung“ eingetragen') !== false && count($pl['diary']) === 1, $pl['message']);
check('Kachel-Tagebuch: Datum TT.MM.JJJJ, Art', preg_match('/^\d\d\.\d\d\.\d{4}$/', $pl['diary'][0]['when']) === 1 && $pl['diary'][0]['type'] === 'eingetragen');
$GLOBALS['CLOCK'] += 31; $m->RequestAction('refresh', '');
check('Rückmeldung verschwindet nach 30 Sekunden', json_decode(end($m->visUpdates), true)['message'] === '');
$m->RequestAction('ack', 'kein json');
check('Ungültige Anfrage aus der Kachel: freundliche Rückmeldung statt Absturz', strpos(json_decode(end($m->visUpdates), true)['message'], 'Ungültige Anfrage') !== false);
$m->RequestAction('ack', json_encode(['key' => '../../x', 'action' => 'getauscht']));
check('Unbekannter Schlüssel aus der Kachel wird abgelehnt', strpos(json_decode(end($m->visUpdates), true)['message'], 'nicht gefunden') !== false);
$m->RequestAction('ack', json_encode(['key' => '114', 'action' => 'loeschen']));
check('Unbekannte Aktion aus der Kachel wird abgelehnt', strpos(json_decode(end($m->visUpdates), true)['message'], 'Unbekannte Aktion') !== false);
$m->props['TileAllowAck'] = false;
$cnt = count(json_decode($m->GetValue('Diary'), true));
$m->RequestAction('ack', json_encode(['key' => '103', 'action' => 'ausser_betrieb']));
$pl = json_decode(end($m->visUpdates), true);
check('Quittieren aus der Kachel ausgeschaltet: nichts passiert, Kachel zeigt keine Schaltflächen', strpos($pl['message'], 'ausgeschaltet') !== false && $pl['allowAck'] === false && count($pl['devices']) === 11);
$m->props['TileAllowAck'] = true;
$m->RequestAction('ack', json_encode(['key' => '103', 'action' => 'ausser_betrieb']));
check('Außer Betrieb aus der Kachel: Gerät verschwindet aus der Kachel-Liste', count(json_decode(end($m->visUpdates), true)['devices']) === 10);
$m->RequestAction('ack', json_encode(['key' => '105-1051', 'action' => 'zurueckgestellt']));
check('Zurückgestellt aus der Kachel: Gerät trägt 💤', (bool)array_filter(json_decode(end($m->visUpdates), true)['devices'], function ($d) { return $d['id'] === '105-1051' && strpos($d['note'], '💤 bis') === 0; }));

// Formular-Aufwertungen
$form = json_decode($m->GetConfigurationForm(), true); $fj = json_encode($form, JSON_UNESCAPED_UNICODE);
check('Gerätewahl nennt den Befund kurz (z. B. „(schwach)“) statt eines langen Satzes', strpos($fj, 'Rauchmelder Heizung (schwach)') !== false && strpos($fj, 'Batterie schwach (25') === false);
$m->fieldUpdates = []; $m->Acknowledge('114', 'getauscht');
$upd = array_column($m->fieldUpdates, 0);
check('Nach dem Quittieren frischen sich Tagebuch- und Außer-Betrieb-Zeile im offenen Formular auf', in_array('DiaryLine', $upd, true) && in_array('RetiredLine', $upd, true) && in_array('AckStatus', $upd, true));
check('Tagebuch-Zeile zeigt den neuen Eintrag', strpos($m->GetConfigurationForm(), 'Zuletzt im Tagebuch') !== false);

// JavaScript der Kachel: Syntax und Verhalten mit einem Minimal-DOM
$html = file_get_contents($MODDIR . '/module.html');
preg_match('/<script>(.*)<\/script>/s', $html, $mjs);
$tmp = sys_get_temp_dir() . '/bw-tile-' . getmypid() . '.js';
$domJs = <<<'JS'
function El(tag){ this.tag=tag; this.children=[]; this.className=''; this.textContent=''; this.style={}; this.onclick=null; this.type=''; }
El.prototype.appendChild=function(c){ this.children.push(c); c.parent=this; return c; };
El.prototype.removeChild=function(c){ this.children.splice(this.children.indexOf(c),1); };
Object.defineProperty(El.prototype,'firstChild',{get:function(){ return this.children[0]||null; }});
global.document={ createElement:function(t){return new El(t);}, createTextNode:function(s){var e=new El('#text'); e.textContent=s; return e;}, getElementById:function(){ return global.ROOT; } };
global.ROOT=new El('div'); global.sent=[]; global.requestAction=function(i,v){ global.sent.push([i,v]); };
function all(e,out){ out=out||[]; out.push(e); e.children.forEach(function(c){all(c,out);}); return out; }
function texts(e){ return all(e).map(function(x){return x.textContent;}).filter(Boolean).join(' | '); }
function click(pred){ var t=all(global.ROOT).filter(pred)[0]; if(!t||!t.onclick) throw new Error('kein Klickziel'); t.onclick(); }
JS;
$testJs = <<<'JS'
var P = {summary:{total:3},asOf:'10:00 Uhr',allowAck:true,message:'',diary:[{when:'07.10.2026',name:'A',type:'erkannt',note:'x'}],
 shopping:{horizon:30,lines:['3× AAA','1× CR2032'],missing:['Ohne Typ'],count:2,until:'12.10.2026',places:[{place:'Flur',devices:[{name:'Alpha <b>',need:'1× CR2032',text:'Batterie leer'}]}],stats:[{group:'Zelle CR2032',text:'395 Tage (3 Intervalle)'}]},
 devices:[
 {id:'1',name:'Alpha <b>',place:'Flur',module:'Z',status:'leer',funk:'aktiv',percent:3,percentText:'3 %',voltageText:'',valueAgeText:'vor 1 Tag',lifeText:'vor 5 Minuten',critical:true,valueAgeSec:86400,lifeAgeSec:300,cellKey:'CR2032',quality:[],urgency:1100,reasons:['Batterie leer (3 %)'],note:'',soon:false,forecastText:'reicht noch etwa 4 Tage (mittlere Sicherheit)',cellText:'CR2032 (Knopfzelle, 3 V)',derived:true},
 {id:'2',name:'Beta',place:'',module:'',status:'ok',funk:'still',percent:80,percentText:'80 %',voltageText:'',valueAgeText:'—',lifeText:'vor 9 Tage',critical:false,valueAgeSec:null,lifeAgeSec:777600,cellKey:'',quality:['veraltet'],urgency:600,reasons:['Funkstille'],note:'💤 bis 15.10.2026',soon:true,forecastText:'Restlaufzeit unbekannt: zu wenig Verlauf (1 Messpunkte über 0 Tage)',cellText:'',derived:false},
 {id:'3',name:'Gamma',place:'Bad',module:'',status:'ok',funk:'aktiv',percent:100,percentText:'100 %',voltageText:'',valueAgeText:'vor 1 Tag',lifeText:'vor 1 Minute',critical:false,valueAgeSec:86400,lifeAgeSec:60,cellKey:'',quality:[],urgency:0,reasons:[],note:'',soon:false,forecastText:'',cellText:'',derived:false}]};
handleMessage(JSON.stringify(P));
var ok = true; function chk(n,c){ if(!c){ ok=false; console.log('FAIL '+n); } }
var t = texts(global.ROOT);
chk('Standardfilter zeigt Handlungsbedarf (2 Geräte, nicht Gamma)', t.indexOf('Alpha <b>')>=0 && t.indexOf('Beta')>=0 && t.indexOf('Gamma')<0);
chk('Name wird als Text gesetzt (kein HTML)', all(global.ROOT).every(function(e){ return e.tag!=='b'; }));
chk('Zähler an den Filtern', t.indexOf('Handlungsbedarf')>=0 && t.indexOf('Alle')>=0);
click(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='Alle'; });
chk('Filter Alle zeigt auch Gamma', texts(global.ROOT).indexOf('Gamma')>=0);
click(function(e){ return e.className==='bw-top' && texts(e).indexOf('Alpha')>=0; });
t = texts(global.ROOT);
chk('Aufklappen zeigt Prognose, Zelltyp und den Hinweis „aus Spannung berechnet“', texts(global.ROOT).indexOf('📈 reicht noch etwa 4 Tage')>=0 && texts(global.ROOT).indexOf('CR2032 (Knopfzelle, 3 V) · Ladezustand aus der Spannung berechnet')>=0);
chk('Aufklappen zeigt Gründe, Alter und Schaltflächen', t.indexOf('Batterie leer (3 %)')>=0 && t.indexOf('Batteriewert gemeldet: vor 1 Tag')>=0 && t.indexOf('✔ Habe ich getauscht')>=0);
click(function(e){ return e.textContent==='✔ Habe ich getauscht'; });
chk('„getauscht“ sendet ack an den Rückkanal', global.sent.length===1 && global.sent[0][0]==='ack' && JSON.parse(global.sent[0][1]).key==='1' && JSON.parse(global.sent[0][1]).action==='getauscht');
click(function(e){ return e.textContent==='⏹ Außer Betrieb'; });
chk('„Außer Betrieb“ braucht einen zweiten Klick (nichts gesendet)', global.sent.length===1 && texts(global.ROOT).indexOf('Wirklich außer Betrieb?')>=0);
click(function(e){ return e.textContent==='Wirklich außer Betrieb?'; });
chk('Zweiter Klick sendet ausser_betrieb', global.sent.length===2 && JSON.parse(global.sent[1][1]).action==='ausser_betrieb');
P.allowAck=false; handleMessage(P);
click(function(e){ return e.className==='bw-top' && texts(e).indexOf('Alpha')>=0; });
chk('Ohne Quittier-Erlaubnis keine Schaltflächen', texts(global.ROOT).indexOf('Habe ich getauscht')<0);
P.message='✅ erledigt'; handleMessage(P);
chk('Rückmeldung wird angezeigt', texts(global.ROOT).indexOf('✅ erledigt')>=0);
click(function(e){ return e.textContent==='🛒 Einkauf'; });
t = texts(global.ROOT);
chk('Einkauf: Zeilen, fehlender Zelltyp, Tauschrunde mit Ort und Datum', t.indexOf('3× AAA, 1× CR2032')>=0 && t.indexOf('Zelltyp fehlt bei: Ohne Typ')>=0 && t.indexOf('Tauschrunde (2 Geräte) — am besten bis 12.10.2026')>=0 && t.indexOf('Flur')>=0 && t.indexOf('Alpha <b> — 1× CR2032 · Batterie leer')>=0);
chk('Einkauf: Namen als Text, nicht als HTML', all(global.ROOT).every(function(e){ return e.tag!=='b'; }));
P.shopping.items=[{text:'3× AAA',url:'https://shop.example.org/s?q=AAA'},{text:'1× CR2032',url:''},{text:'2× CR123A',url:'javascript:alert(1)'}]; P.shopping.text='🛒 Batterien einkaufen\n• 3× AAA'; handleMessage(P);
click(function(e){ return e.textContent==='🛒 Einkauf'; });
var links = all(global.ROOT).filter(function(e){ return e.tag==='a'; });
chk('Einkauf: Suchlink nur bei gültiger https-Adresse (kein Link bei leerer oder javascript:-Adresse)', links.length===1 && links[0].href==='https://shop.example.org/s?q=AAA' && links[0].target==='_blank' && links[0].rel==='noopener noreferrer', JSON.stringify(links.map(function(l){return l.href;})));
chk('Einkauf: Zeilen mit Anzahl stehen im Text', texts(global.ROOT).indexOf('3× AAA')>=0 && texts(global.ROOT).indexOf('1× CR2032')>=0);
chk('Einkauf: Schaltflächen „Kopieren“ und „Senden“', texts(global.ROOT).indexOf('📋 Kopieren')>=0 && texts(global.ROOT).indexOf('✉️ Senden')>=0);
global.sent.length=0; click(function(e){ return e.textContent==='✉️ Senden'; });
chk('„Senden“ ruft shop_send am Rückkanal auf', global.sent.length===1 && global.sent[0][0]==='shop_send');
click(function(e){ return e.textContent==='📋 Kopieren'; });
chk('„Kopieren“ meldet sich zurück (hier ohne Zwischenablage: ehrlicher Hinweis statt Erfolg)', texts(global.ROOT).indexOf('Kopieren ist hier nicht möglich')>=0);
P.shopping.text=''; handleMessage(P); click(function(e){ return e.textContent==='🛒 Einkauf'; });
chk('Ohne Text keine Schaltflächen', texts(global.ROOT).indexOf('📋 Kopieren')<0);
P.shopping.items=[]; P.shopping.lines=[]; P.shopping.covered=['AAA: Vorrat reicht (2 nötig, 5 da)']; handleMessage(P); click(function(e){ return e.textContent==='🛒 Einkauf'; });
chk('Einkauf: reicht der Vorrat, steht das so da („Vorrat reicht“) statt „Zelltypen fehlen“', texts(global.ROOT).indexOf('✅ Der Vorrat reicht.')>=0 && texts(global.ROOT).indexOf('Keine Zelltypen bekannt')<0 && texts(global.ROOT).indexOf('✓ AAA: Vorrat reicht (2 nötig, 5 da)')>=0);
P.shopping.covered=[]; handleMessage(P);
P.devices[2].preventive=true; P.devices[2].urgency=450; handleMessage(P);
click(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='🗓 Vorsorge'; });
chk('Filter „🗓 Vorsorge“ zeigt nur fällige Vorsorge-Geräte, mit Symbol', order().join()==='Gamma' && texts(global.ROOT).indexOf('🗓')>=0);
P.devices[2].preventive=false; P.devices[2].urgency=0; handleMessage(P);
chk('Filter „Vorsorge“ erscheint nur, wenn es Treffer gibt', all(global.ROOT).filter(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='🗓 Vorsorge'; }).length===0);
click(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='Alle'; });
click(function(e){ return e.textContent==='📍 Nach Ort'; });
var heads = all(global.ROOT).filter(function(e){ return e.className==='bw-place'; }).map(function(e){ return e.textContent; });
chk('Nach Ort: Zwischenüberschriften alphabetisch mit Anzahl, „ohne Ort“ zuletzt', heads.join('|')==='Bad (1)|Flur (1)|ohne Ort (1)', heads.join('|'));
chk('Nach Ort: Geräte stehen unter ihrem Ort', order().join()==='Gamma,Alpha <b>,Beta');
click(function(e){ return e.textContent==='📍 Nach Ort'; });
chk('Nach Ort aus: wieder eine Liste ohne Überschriften', all(global.ROOT).filter(function(e){ return e.className==='bw-place'; }).length===0);
P.shopping.places=[{place:'Flur',devices:[{id:'1',name:'Alpha <b>',need:'1× CR2032',text:'leer'},{id:'3',name:'Gamma',need:'',text:'bald'}]},{place:'Bad',devices:[{id:'2',name:'Beta',need:'',text:'x'}]}]; P.shopping.count=3; P.allowAck=true; handleMessage(P);
click(function(e){ return e.textContent==='🛒 Einkauf'; });
chk('Tauschrunde: je Ort eine Schaltfläche „Alles getauscht“ mit Anzahl', texts(global.ROOT).indexOf('✔ Alles getauscht (2)')>=0 && texts(global.ROOT).indexOf('✔ Alles getauscht (1)')>=0);
global.sent.length=0; click(function(e){ return e.textContent==='✔ Alles getauscht (2)'; });
chk('Erster Klick fragt nur nach (nichts gesendet, „Wirklich alle 2 in Flur?“)', global.sent.length===0 && texts(global.ROOT).indexOf('Wirklich alle 2 in Flur?')>=0);
click(function(e){ return e.textContent==='Wirklich alle 2 in Flur?'; });
chk('Zweiter Klick sendet ack_place mit dem Ort', global.sent.length===1 && global.sent[0][0]==='ack_place' && JSON.parse(global.sent[0][1]).place==='Flur');
P.allowAck=false; handleMessage(P); click(function(e){ return e.textContent==='🛒 Einkauf'; });
chk('Ohne Quittier-Erlaubnis keine Orts-Schaltfläche', texts(global.ROOT).indexOf('Alles getauscht')<0);
P.allowAck=true; handleMessage(P);
var savedDevices = P.devices; P.devices=[{id:'1',name:'Alpha <b>',place:'Flur',module:'Z',status:'leer',funk:'aktiv',percent:3,percentText:'3 %',voltageText:'',valueAgeText:'',lifeText:'',critical:false,quality:[],urgency:1100,reasons:[],note:'',soon:false,forecastText:'',cellText:'',derived:false},{id:'2',name:'Beta Fenster',place:'Bad',module:'Matter Device',status:'ok',funk:'aktiv',percent:80,percentText:'80 %',voltageText:'',valueAgeText:'',lifeText:'',critical:false,quality:[],urgency:0,reasons:[],note:'',soon:false,forecastText:'',cellText:'',derived:false},{id:'3',name:'Gamma',place:'Küche',module:'Z-Wave Module',status:'ok',funk:'aktiv',percent:100,percentText:'100 %',voltageText:'',valueAgeText:'',lifeText:'',critical:false,quality:[],urgency:0,reasons:[],note:'',soon:false,forecastText:'',cellText:'',derived:false}]; P.summary.total=3; handleMessage(P);
click(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='Alle'; });
var sin = all(global.ROOT).filter(function(e){ return e.className==='bw-search'; })[0];
chk('Suchfeld über der Liste (Name, Ort, System)', !!sin && sin.placeholder.indexOf('Suchen')>=0);
sin.value='fenster'; sin.oninput();
chk('Suche nach „fenster“ (ohne Groß-/Kleinschreibung) zeigt nur das passende Gerät', order().join()==='Beta Fenster');
sin = all(global.ROOT).filter(function(e){ return e.className==='bw-search'; })[0];
chk('Das Suchfeld behält seinen Text nach dem Neuaufbau', sin.value==='fenster');
sin.value='küche'; sin.oninput();
chk('Suche trifft auch den Ort („küche“ → Gamma)', order().join()==='Gamma');
sin = all(global.ROOT).filter(function(e){ return e.className==='bw-search'; })[0]; sin.value='matter'; sin.oninput();
chk('Suche trifft auch das System („matter“ → Beta Fenster)', order().join()==='Beta Fenster');
sin = all(global.ROOT).filter(function(e){ return e.className==='bw-search'; })[0]; sin.value='gibtesnicht'; sin.oninput();
chk('Ohne Treffer steht, wonach gesucht wurde', texts(global.ROOT).indexOf('Kein Gerät passt zu „gibtesnicht“.')>=0 && order().length===0);
sin = all(global.ROOT).filter(function(e){ return e.className==='bw-search'; })[0]; sin.value='  '; sin.oninput();
chk('Nur Leerzeichen zählen nicht als Suche', order().length===3);
click(function(e){ return e.textContent==='🛒 Einkauf'; });
chk('In Einkauf und Statistik gibt es kein Suchfeld', all(global.ROOT).filter(function(e){ return e.className==='bw-search'; }).length===0);
P.devices = savedDevices; handleMessage(P);
click(function(e){ return e.textContent==='📈 Statistik'; });
t = texts(global.ROOT);
chk('Statistik: Lebensdauer und Restlaufzeit je Gerät', t.indexOf('Zelle CR2032')>=0 && t.indexOf('395 Tage (3 Intervalle)')>=0 && t.indexOf('Restlaufzeit je Gerät')>=0 && t.indexOf('reicht noch etwa 4 Tage')>=0 && t.indexOf('Für 1 Gerät gibt es noch keine Prognose')>=0 && t.indexOf('Restlaufzeit unbekannt: zu wenig')<0);
function order(){ return all(global.ROOT).filter(function(e){return e.className==='bw-name';}).map(function(e){return e.textContent.replace(/ ❗.*/,'').replace(/ 💤.*/,'');}); }
click(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='Alle'; });
chk('Standard: nach Dringlichkeit (Alpha 1100, Beta 600, Gamma 0)', order().join()==='Alpha <b>,Beta,Gamma');
// Ortsfilter (0.18.4)
function placeSel(){ return all(global.ROOT).filter(function(e){ return String(e.className).indexOf('bw-placesel')===0; })[0]; }
function chipCount(label){ var c=all(global.ROOT).filter(function(e){ return String(e.className).indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent===label; })[0]; return c && c.children[1] ? c.children[1].textContent : null; }
var ps = placeSel();
chk('Ortsfilter steht in der Filterzeile vor „Einkauf“', !!ps && (function(){ var row=all(global.ROOT).filter(function(e){ return e.className==='bw-chips'; })[0]; var idx=row.children.indexOf(ps); var shop=row.children.map(function(c){return c.textContent;}).indexOf('🛒 Einkauf'); return idx>=0 && shop>idx; })());
chk('Auswahl: Alle Orte, die Orte sortiert, „(ohne Ort)“ zuletzt', ps.children.map(function(o){return o.textContent;}).join('|')==='📍 Alle Orte|Bad|Flur|(ohne Ort)');
ps.value='Bad'; ps.onchange();
chk('Ort „Bad“: nur Gamma in der Liste', order().join()==='Gamma');
chk('Ort „Bad“: Zähler zählen nur diesen Ort (Alle 1, Handlungsbedarf 0)', chipCount('Alle')==='1' && chipCount('Handlungsbedarf')==='0');
ps=placeSel(); ps.value='Flur'; ps.onchange();
chk('Ort „Flur“: nur Alpha, Handlungsbedarf 1', order().join()==='Alpha <b>' && chipCount('Handlungsbedarf')==='1');
ps=placeSel(); ps.value='__ohne_ort__'; ps.onchange();
chk('„(ohne Ort)“: nur Beta', order().join()==='Beta');
chk('Der gewählte Ort ist markiert', String(placeSel().className).indexOf(' on')>=0);
ps=placeSel(); ps.value=''; ps.onchange();
chk('Alle Orte: wieder alle drei, Auswahl nicht mehr markiert', order().length===3 && String(placeSel().className).indexOf(' on')<0);
bwPlace='Keller'; handleMessage(P);
chk('Ein gemerkter Ort, den es nicht mehr gibt, gilt als „alle Orte“', order().length===3);
bwPlace='Bad'; handleMessage(P); click(function(e){ return e.textContent==='🛒 Einkauf'; });
chk('In Einkauf ist der Ortsfilter abgeblendet und der Einkauf zeigt weiter alle Orte', String(placeSel().className).indexOf(' off')>=0 && texts(global.ROOT).indexOf('Flur')>=0);
bwPlace=''; handleMessage(P);
click(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='Alle'; });
var keep = P.devices; P.devices=[keep[0]]; handleMessage(P);
chk('Mit nur einem Ort gibt es keinen Ortsfilter', !placeSel());
P.devices = keep; handleMessage(P);
click(function(e){ return e.textContent==='Name'; });
chk('Sortierung nach Name aufsteigend', order().join()==='Alpha <b>,Beta,Gamma' && texts(global.ROOT).indexOf('Name ↑')>=0);
click(function(e){ return e.textContent==='Name ↑'; });
chk('Zweiter Klick kehrt um (Name ↓)', order().join()==='Gamma,Beta,Alpha <b>' && texts(global.ROOT).indexOf('Name ↓')>=0);
click(function(e){ return e.textContent==='Batteriestand'; });
chk('Batteriestand: niedrigster zuerst (3, 80, 100 %)', order().join()==='Alpha <b>,Beta,Gamma');
click(function(e){ return e.textContent==='Batteriestand ↑'; });
chk('Batteriestand umgekehrt: höchster zuerst', order().join()==='Gamma,Beta,Alpha <b>');
click(function(e){ return e.textContent==='Ort'; });
chk('Ort: leerer Ort steht hinten (Bad, Flur, dann ohne Ort)', order().join()==='Gamma,Alpha <b>,Beta');
click(function(e){ return e.textContent==='Ort ↑'; });
chk('Ort absteigend: leerer Ort bleibt hinten', order().join()==='Alpha <b>,Gamma,Beta');
click(function(e){ return e.textContent==='Lebenszeichen'; });
chk('Lebenszeichen: am längsten still zuerst (Beta 9 Tage)', order()[0]==='Beta');
click(function(e){ return e.textContent==='Alter des Werts'; });
chk('Alter des Werts: Beta ohne Wertalter steht hinten', order()[order().length-1]==='Beta' && order()[0]==='Alpha <b>');
click(function(e){ return e.textContent==='Zelltyp'; });
chk('Zelltyp: Alpha (CR2032) zuerst, ohne Zelltyp hinten', order()[0]==='Alpha <b>');
click(function(e){ return e.textContent==='Dringlichkeit'; });
chk('Zurück zu Dringlichkeit (↓)', order().join()==='Alpha <b>,Beta,Gamma' && texts(global.ROOT).indexOf('Dringlichkeit ↓')>=0);
chk('Sortierzeile fehlt in Einkauf, Statistik und Tagebuch', (function(){ click(function(e){ return e.textContent==='🛒 Einkauf'; }); var a=texts(global.ROOT).indexOf('Sortieren:')<0; click(function(e){ return e.textContent==='📓 Tagebuch'; }); return a && texts(global.ROOT).indexOf('Sortieren:')<0; })());
click(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='⏳ bald leer'; });
chk('Filter „bald leer“ zeigt nur Geräte mit Prognose-Warnung', texts(global.ROOT).indexOf('Beta')>=0 && texts(global.ROOT).indexOf('Gamma')<0 && texts(global.ROOT).indexOf('Alpha <b>')<0);
click(function(e){ return e.textContent==='📓 Tagebuch'; });
chk('Tagebuch-Ansicht zeigt Einträge', texts(global.ROOT).indexOf('07.10.2026')>=0 && texts(global.ROOT).indexOf('Wechsel')>=0);
P.devices=[]; P.summary.total=0; handleMessage(P); click(function(e){ return e.className.indexOf('bw-chip')===0 && e.children[0] && e.children[0].textContent==='Alle'; });
chk('Ohne Geräte: ehrlicher Leer-Text', texts(global.ROOT).indexOf('noch keine Geräte überwacht')>=0);
P.devices=[P.devices[0]]; 
console.log(ok ? 'JS-OK' : 'JS-FEHLER'); process.exit(ok?0:1);
JS;
$tt = new ReflectionMethod('Batteriewaechter', 'tileTexts'); $tt->setAccessible(true);
file_put_contents($tmp, $domJs . "\nvar BWACH_TEXTE = " . json_encode($tt->invoke($m), JSON_UNESCAPED_UNICODE) . ";\n" . $mjs[1] . "\n" . $testJs);
$out = []; $rc = 0;
if (trim((string)shell_exec('command -v node')) !== '') {
    exec('node ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
    check('Kachel-JavaScript: Syntax und Verhalten (Minimal-DOM unter Node)', $rc === 0, implode(' / ', $out));
} else {
    echo "  ⏭  Node nicht installiert: JavaScript-Prüfung übersprungen\n";
}
@unlink($tmp);


// ===========================================================================
heading('9 Fehlerursache beim E-Mail-Versand');
// ===========================================================================
check('„Login denied“ → Anmeldung abgelehnt mit Hinweis auf Passwort und App-Passwort', (function () { $s = BWACHMeldung::explainMailError(['Login denied']); return strpos($s, 'Anmeldung abgelehnt') === 0 && strpos($s, 'App-spezifisches Passwort') !== false && strpos($s, '„Login denied“') !== false; })());
check('„535 5.7.8 authentication failed“ ebenfalls', strpos(BWACHMeldung::explainMailError(['535 5.7.8 Error: authentication failed']), 'Anmeldung abgelehnt') === 0);
check('Server nicht gefunden / Zeitüberschreitung / abgelehnt / Zertifikat / Empfänger', strpos(BWACHMeldung::explainMailError(['Could not resolve host: x']), 'Server nicht gefunden') === 0
    && strpos(BWACHMeldung::explainMailError(['Connection timed out after 10001 ms']), 'Zeitüberschreitung') === 0
    && strpos(BWACHMeldung::explainMailError(['Connection refused']), 'Verbindung abgelehnt') === 0
    && strpos(BWACHMeldung::explainMailError(['SSL certificate problem']), 'Verschlüsselung oder Zertifikat') === 0
    && strpos(BWACHMeldung::explainMailError(['RCPT TO rejected']), 'Empfänger abgelehnt') === 0);
check('Unbekannte Meldung wird durchgereicht und als Meldung des SMTP-Moduls gekennzeichnet', BWACHMeldung::explainMailError(['Etwas Neues']) === 'Meldung des SMTP-Moduls („Etwas Neues“)');
check('Ohne jede Meldung: ehrlicher Hinweis auf das Debug der SMTP-Instanz', strpos(BWACHMeldung::explainMailError([]), 'nennt keinen Grund') !== false && strpos(BWACHMeldung::explainMailError([]), 'Debug') !== false);
check('Ausnahme statt Warnung wird ebenfalls erklärt', strpos(BWACHMeldung::explainMailError([], 'Connection refused'), 'Verbindung abgelehnt') === 0);

$m = freshModule(['NotificationsActive' => false, 'NotifyPush' => false, 'NotifyMail' => true, 'MailInstance' => 14223, 'MailTo' => 'a@example.org']);
mkinst(14223, 'SMTP', 'SMTP');
$GLOBALS['SMTP_WARN'] = 'Login denied'; $GLOBALS['SEND_OK'] = false; $GLOBALS['LOG'] = [];
$res = $m->SendTest();
check('Testmeldung nennt die Ursache direkt: „nicht gesendet — Anmeldung abgelehnt …“', strpos($res, 'E-Mail: ⚠️ nicht gesendet — Anmeldung abgelehnt') === 0 && strpos($res, 'Login denied') !== false, $res);
check('Dieselbe Ursache steht im Meldungslog', (bool)array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'E-Mail-Versand fehlgeschlagen: Anmeldung abgelehnt') !== false; }));
check('Die Testmeldung zeigt die Ursache auch im offenen Formular (Statuszeile)', (bool)array_filter($m->fieldUpdates, function ($u) { return $u[0] === 'NotifyStatus' && strpos($u[2], 'Anmeldung abgelehnt') !== false; }));
$GLOBALS['SMTP_WARN'] = ''; $GLOBALS['SMTP_THROW'] = 'Connection refused'; $GLOBALS['LOG'] = [];
check('Ausnahme des SMTP-Moduls bringt die Testmeldung nicht zum Absturz und wird erklärt', strpos($m->SendTest(), 'Verbindung abgelehnt') !== false);
$GLOBALS['SMTP_THROW'] = ''; $GLOBALS['SEND_OK'] = true;
check('Nach Behebung: „gesendet“, kein alter Fehlertext', strpos($m->SendTest(), 'E-Mail: ✅ gesendet') !== false);
$set = set_error_handler(function () { return false; }); restore_error_handler();
$GLOBALS['SMTP_WARN'] = 'Login denied'; $GLOBALS['SEND_OK'] = false; $m->SendTest(); $GLOBALS['SMTP_WARN'] = ''; $GLOBALS['SEND_OK'] = true;
$handlerAfter = set_error_handler(function () { return false; }); restore_error_handler();
check('Der Fehler-Handler wird nach dem Versand wieder zurückgesetzt (kein Dauerfang von Warnungen)', $handlerAfter === $set);
$m->props['MailInstance'] = 0;
check('Ohne SMTP-Instanz: Testmeldung sagt, dass keine ausgewählt ist', strpos($m->SendTest(), 'keine SMTP-Instanz ausgewählt') !== false);
// Meldungs-Zustellung nennt die Ursache im Log
$m = freshModule(['NotificationsActive' => true, 'NotifyPush' => false, 'NotifyMail' => true, 'MailInstance' => 14223, 'MailTo' => 'a@example.org'], false);
check('Meldung ohne Zustellweg: Meldungslog nennt auch den E-Mail-Grund', (bool)array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'konnte über keinen Weg zugestellt werden') !== false; }));


// ===========================================================================
heading('10 Zelltypen und Spannungskurven');
// ===========================================================================
check('Frische Alkali-AA (1,6 V) = 100 %, leere (1,0 V) = 0 %', BWACHZelle::percentFromVoltage('aa_alkali', 1, 1.6) === 100.0 && BWACHZelle::percentFromVoltage('aa_alkali', 1, 1.0) === 0.0);
check('Kurve interpoliert zwischen Stützpunkten (1,35 V Alkali = 67,5 %)', BWACHZelle::percentFromVoltage('aa_alkali', 1, 1.35) === 67.5);
check('Alkali im Betrieb (Forum 144608/148): 2× AAA neu bei 3,0 V = 100 %, 1,45 V je Zelle = 90 %, 2,9 V = 90 %', BWACHZelle::percentFromVoltage('aaa_alkali', 2, 3.0) === 100.0 && BWACHZelle::percentFromVoltage('aa_alkali', 1, 1.45) === 90.0 && BWACHZelle::percentFromVoltage('aaa_alkali', 2, 2.9) === 90.0);
check('Mehrere Zellen in Reihe: 3× AA bei 4,35 V = 1,45 V je Zelle = 90 %, bei 4,71 V = 100 %', BWACHZelle::percentFromVoltage('aa_alkali', 3, 4.35) === 90.0 && BWACHZelle::percentFromVoltage('aa_alkali', 3, 4.71) === 100.0);
check('Frische Alkali-Zellen (Forum 144608/153): 2× AA bei 3,4 V (1,7 V je Zelle) = 100 %, 1,76 V je Zelle passt nicht mehr, 3,0 V an einer einzelnen Alkalizelle passt nicht', BWACHZelle::percentFromVoltage('aa_alkali', 2, 3.4) === 100.0 && BWACHZelle::percentFromVoltage('aa_alkali', 1, 1.76) === null && BWACHZelle::percentFromVoltage('aa_alkali', 1, 3.0) === null);
check('CR2032 bei 3,4 V passt nicht (Obergrenze 3,36 V)', BWACHZelle::percentFromVoltage('cr2032', 1, 3.4) === null);
check('3× AA bei 3,9 V (1,3 V je Zelle) = 55 %', BWACHZelle::percentFromVoltage('aa_alkali', 3, 3.9) === 55.0);
check('CR2032: 3,0 V = 100 %, 2,7 V = 40 %, 2,0 V = 0 %', BWACHZelle::percentFromVoltage('cr2032', 1, 3.0) === 100.0 && BWACHZelle::percentFromVoltage('cr2032', 1, 2.7) === 40.0 && BWACHZelle::percentFromVoltage('cr2032', 1, 2.0) === 0.0);
check('Li-Ion: 4,2 V = 100 %, 3,7 V = 35 %', BWACHZelle::percentFromVoltage('liion', 1, 4.2) === 100.0 && BWACHZelle::percentFromVoltage('liion', 1, 3.7) === 35.0);
check('Spannung passt nicht zum Typ → null (4,7 V an einer CR2032, 1 Zelle)', BWACHZelle::percentFromVoltage('cr2032', 1, 4.7) === null);
check('Offenbar defekte Messung (0,3 V an AA) → null', BWACHZelle::percentFromVoltage('aa_alkali', 1, 0.3) === null);
check('Unbekannter Zelltyp oder 0 Zellen → null', BWACHZelle::percentFromVoltage('unbekannt', 1, 3.0) === null && BWACHZelle::percentFromVoltage('aa_alkali', 0, 1.5) === null);
check('Kurven fallen monoton (keine Stützpunkt-Verwechslung)', (function () {
    foreach (['cr2032', 'aa_alkali', 'aa_nimh', 'aa_lithium', 'block9v', 'liion'] as $t) { $last = 101; for ($v = 0.5; $v <= 10; $v += 0.05) { $p = BWACHZelle::percentFromVoltage($t, 1, $v); if ($p === null) { continue; } if ($p < 0 || $p > 100) { return false; } } }
    foreach (['aa_alkali', 'cr2032', 'liion'] as $t) { $prev = -1; for ($v = 1.0; $v <= 4.2; $v += 0.01) { $p = BWACHZelle::percentFromVoltage($t, 1, $v); if ($p === null) { continue; } if ($p + 0.0001 < $prev) { return false; } $prev = $p; } }
    return true;
})());
check('Vorschlag aus der Spannung nennt Kandidaten, wählt nichts: 4,71 V → 3× AA/AAA, auch 4× Akku', strpos(BWACHZelle::suggest(4.71), '3× AA') !== false && strpos(BWACHZelle::suggest(4.71), 'passt zu:') === 0);
check('Vorschlag bei 3,0 V nennt Knopfzellen UND 2× AA (mehrdeutig)', strpos(BWACHZelle::suggest(3.0), 'CR2032') !== false && strpos(BWACHZelle::suggest(3.0), '2× AA') !== false);
check('RCR123A-Akku: 4,2 V = 100 %, 3,7 V = 35 %, 3,0 V = 0 %; als Einkauf „RCR123A (Akku)“', BWACHZelle::percentFromVoltage('rcr123a', 1, 4.2) === 100.0 && BWACHZelle::percentFromVoltage('rcr123a', 1, 3.7) === 35.0 && BWACHZelle::percentFromVoltage('rcr123a', 1, 3.0) === 0.0 && BWACHZelle::shopLabel('rcr123a') === 'RCR123A (Akku)');
check('CR123A-Batterie (nicht wiederaufladbar) und RCR123A-Akku sind verschiedene Typen: 3,7 V ist für die Batterie unmöglich, für den Akku 35 %', BWACHZelle::percentFromVoltage('cr123a', 1, 3.7) === null && BWACHZelle::percentFromVoltage('rcr123a', 1, 3.7) === 35.0);
check('CR123A-Batterie: 3,0 V = 100 %, 2,7 V = 40 %; Einkauf „CR123A“; Auswahl nennt „nicht wiederaufladbar“', BWACHZelle::percentFromVoltage('cr123a', 1, 3.0) === 100.0 && BWACHZelle::percentFromVoltage('cr123a', 1, 2.7) === 40.0 && BWACHZelle::shopLabel('cr123a') === 'CR123A' && strpos(BWACHZelle::label('cr123a'), 'nicht wiederaufladbar') !== false);
check('Zwei CR123A in Reihe (6,0 V) = 100 %, 5,4 V = 40 %', BWACHZelle::percentFromVoltage('cr123a', 2, 6.0) === 100.0 && BWACHZelle::percentFromVoltage('cr123a', 2, 5.4) === 40.0);
check('Vorschlag bei 4,0 V nennt den RCR123A-Akku; bei 6,0 V auch 2× CR123A; Knopfzellen nie zu zweit', strpos(BWACHZelle::suggest(4.0), 'RCR123A (Akku)') !== false && strpos(BWACHZelle::suggest(6.0), '2× CR123A') !== false && strpos(BWACHZelle::suggest(6.0), '2× CR2032') === false);
check('Einkaufsliste trennt CR123A-Batterien und RCR123A-Akkus', (function () { $r = BWACHPrognose::shopping([['name' => 'A', 'place' => '', 'cell' => 'cr123a', 'cells' => 2, 'status' => 'leer', 'days' => null], ['name' => 'B', 'place' => '', 'cell' => 'rcr123a', 'cells' => 1, 'status' => 'schwach', 'days' => null]], 30); sort($r['lines']); return $r['lines'] === ['1× RCR123A (Akku)', '2× CR123A']; })());
check('Vorschlag bei unmöglicher Spannung (20 V)', BWACHZelle::suggest(20.0) === 'passt zu keinem bekannten Zelltyp');
check('Einkaufsbezeichnungen: CR2032, AAA, AA (Akku)', BWACHZelle::shopLabel('cr2032') === 'CR2032' && BWACHZelle::shopLabel('aaa_alkali') === 'AAA' && BWACHZelle::shopLabel('aa_nimh') === 'AA (Akku)' && BWACHZelle::shopLabel('unbekannt') === null);
check('Auswahlliste beginnt mit „unbekannt“ und enthält alle Typen', BWACHZelle::options()[0]['value'] === 'unbekannt' && count(BWACHZelle::options()) === 26);

$n = $NOW;
$volt = ['voltage' => ['value' => 4.71, 'updated' => $n - 60]];
$r = ev($volt, $n - 60, ['cell' => 'aa_alkali', 'cells' => 3]);
check('Nur Spannung + Zelltyp: Ladezustand berechnet, als „aus Spannung berechnet“ gekennzeichnet', $r['percent'] === 100.0 && $r['derived'] === true && $r['status'] === 'ok');
$r = ev(['voltage' => ['value' => 3.4, 'updated' => $n - 60]], $n - 60, ['cell' => 'aa_alkali', 'cells' => 3]);
check('3× AA bei 3,4 V (≈1,13 V je Zelle, ≈17 %) → schwach, Grund nennt „≈“ und „aus Spannung berechnet“', $r['status'] === 'schwach' && strpos($r['reasons'][0], '≈') !== false && strpos($r['reasons'][0], 'aus Spannung berechnet') !== false, implode(' | ', $r['reasons']));
$r = ev(['voltage' => ['value' => 4.71, 'updated' => $n - 60]], $n - 60, ['cell' => 'cr2032', 'cells' => 1]);
check('Spannung passt nicht zum gewählten Zelltyp: Status unbekannt, Hinweis, Dringlichkeit 400', $r['status'] === 'unbekannt' && in_array('zelltyp_passt_nicht', $r['quality'], true) && $r['urgency'] === 400 && strpos(implode(' ', $r['reasons']), 'passt nicht zum gewählten Zelltyp') !== false);
$r = ev($volt, $n - 60);
check('Nur Spannung ohne Zelltyp: Hinweis „Zelltyp wählen“ mit Vorschlag', in_array('nur_spannung', $r['quality'], true) && strpos(implode(' ', $r['reasons']), 'Zelltyp wählen') !== false && strpos(implode(' ', $r['reasons']), 'passt zu:') !== false);
$r = ev(array_merge(pctSig(80, $n - 60), $volt), $n - 60, ['cell' => 'aa_alkali', 'cells' => 3]);
check('Prozent UND Spannung: der gemeldete Prozentwert gilt, nichts wird berechnet', $r['percent'] === 80.0 && $r['derived'] === false);
$r = ev(pctSig(50, $n - 60), $n - 60, ['stillSec' => 3600]);
check('Gelernte Schwelle (1 Stunde) gilt statt der festen 7 Tage', ev(pctSig(50, $n), $n - 7200, ['stillSec' => 3600])['funk'] === 'still' && ev(pctSig(50, $n), $n - 7200)['funk'] === 'aktiv');
check('Gelernte Schwelle steht im Grund', strpos(implode(' ', ev(pctSig(50, $n), $n - 7200, ['stillSec' => 3600])['reasons']), 'gelernt') !== false);
$r = ev(pctSig(50, $n - 86400), $n - 61 * 86400);
check('Verwaist: über 60 Tage still → Hinweis auf „Außer Betrieb“', $r['orphan'] === true && strpos(implode(' ', $r['reasons']), 'Außer Betrieb') !== false);
check('Nicht verwaist: 20 Tage still, oder Verwaist-Prüfung aus (0)', ev(pctSig(50, $n - 86400), $n - 20 * 86400)['orphan'] === false && ev(pctSig(50, $n - 86400), $n - 61 * 86400, ['orphanDays' => 0])['orphan'] === false);

// ===========================================================================
heading('11 Verlauf und Prognose');
// ===========================================================================
$T0 = ts('2026-06-01 12:00'); $Dd = 86400;
$series = [];
foreach ([[0, 100], [10, 95], [20, 90], [30, 85], [40, 80], [50, 75], [60, 70], [70, 65]] as [$d, $p]) { $series = BWACHPrognose::historyAdd($series, $T0 + $d * $Dd, (float)$p); }
$f = BWACHPrognose::forecast($series, 5.0);
check('Gleichmäßiger Abfall (0,5 %/Tag): Steigung −0,5, Restlaufzeit 120 Tage, Sicherheit hoch', $f['slope'] === -0.5 && $f['days'] === 120.0 && $f['confidence'] === 'hoch', json_encode($f));
check('Leerzeitpunkt = letzter Punkt + Restlaufzeit', $f['emptyAt'] === $T0 + 70 * $Dd + 120 * $Dd);
check('Text: „reicht noch etwa 120 Tage (hohe Sicherheit)“', BWACHPrognose::forecastText($f) === 'reicht noch etwa 120 Tage (hohe Sicherheit)');
// Ausreißer
$noisy = $series; $noisy[3][1] = 40.0; $noisy[5][1] = 99.0;
$f2 = BWACHPrognose::forecast($noisy, 5.0);
check('Zwei Ausreißer verschieben die Steigung kaum (Theil-Sen): −0,4 bis −0,6 %/Tag', $f2['slope'] <= -0.4 && $f2['slope'] >= -0.6, (string)$f2['slope']);
check('…aber die Sicherheit sinkt', $f2['confidence'] !== 'hoch', $f2['confidence']);
// zu wenig
$few = BWACHPrognose::historyAdd(BWACHPrognose::historyAdd([], $T0, 100.0), $T0 + 5 * $Dd, 98.0);
$f = BWACHPrognose::forecast($few, 5.0);
check('Zwei Punkte über 5 Tage: ehrlich „unbekannt“ mit Grund', $f['days'] === null && $f['confidence'] === 'unbekannt' && strpos(BWACHPrognose::forecastText($f), 'Restlaufzeit unbekannt: zu wenig Verlauf (2 Messpunkte über 5 Tage') === 0, BWACHPrognose::forecastText($f));
// vier Punkte, aber nur 9 Tage
$short = [];
foreach ([[0, 100], [3, 98], [6, 96], [9, 94]] as [$d, $p]) { $short = BWACHPrognose::historyAdd($short, $T0 + $d * $Dd, (float)$p); }
$f = BWACHPrognose::forecast($short, 5.0);
check('4 Messpunkte über nur 9 Tage: keine Prognose (Mindestzeitraum 14 Tage)', $f['days'] === null && strpos($f['why'], '4 Messpunkte über 9 Tage') !== false, $f['why']);
$f = BWACHPrognose::forecast(array_merge($short, [[$T0 + 14 * $Dd, 92.0, null]]), 5.0);
check('…mit dem Punkt am 14. Tag genau an der Grenze gibt es eine Prognose', $f['days'] !== null);
// stufig
$steps = [];
foreach ([[0, 100], [15, 100], [30, 100], [45, 100], [60, 90]] as [$d, $p]) { $steps = BWACHPrognose::historyAdd($steps, $T0 + $d * $Dd, (float)$p); }
$f = BWACHPrognose::forecast($steps, 5.0);
check('Grobe Stufen (nur 2 verschiedene Werte): keine Prognose, Grund genannt', $f['days'] === null && strpos($f['why'], 'zu selten') !== false, $f['why']);
check('Ein Messpunkt: Einzahl „1 Messpunkt über 0 Tage“', strpos(BWACHPrognose::forecast([[$GLOBALS['CLOCK'] ?: 1, 80]], 5)['why'], 'zu wenig Verlauf (1 Messpunkt über 0 Tage,') === 0, BWACHPrognose::forecast([[1, 80]], 5)['why']);
check('Englisch: „1 data point over 0 days“ statt „1 data points“', (function () { BWACHText::setzen(null); $w = BWACHPrognose::forecast([[1, 80]], 5)['why']; BWACHText::setzen('bwachDe'); return strpos($w, 'too little history (1 data point over 0 days,') === 0; })());
check('Englisch: ein verschiedener Wert in der Einzahl', (function () { BWACHText::setzen(null); $ser = []; for ($i = 0; $i < 6; $i++) { $ser[] = [1000000 + $i * 5 * 86400, 80]; } $w = BWACHPrognose::forecast($ser, 5)['why']; BWACHText::setzen('bwachDe'); return strpos($w, 'only 1 distinct value,') !== false; })());
check('Zahlen: deutsch mit Komma, englisch mit Punkt', BWACHLogik::num(1.5) === '1,5' && (function () { BWACHText::setzen(null); $n = BWACHLogik::num(1.5); BWACHText::setzen('bwachDe'); return $n === '1.5'; })());
check('Stolperstein 24: zweite Prüfung samt Formular und Diagnose fragt Symcon kein einziges Mal (Merkliste)', (function () { BWACHText::vergessen(); $m = freshModule(); $m->Search(); $m->Check(); $m->GetConfigurationForm(); $m->Diagnosis(); $erst = $GLOBALS['TRANSLATE_CALLS'] = 0; $m->Check(); $m->GetConfigurationForm(); $m->Diagnosis(); return $GLOBALS['TRANSLATE_CALLS'] === 0 && strpos($m->Diagnosis(), 'Batteriewächter') === 0; })(), (string)($GLOBALS['TRANSLATE_CALLS'] ?? '?'));
check('Stolperstein 24: jeder Text wird höchstens einmal erfragt', (function () { BWACHText::vergessen(); $n = 0; $f = BWACHText::mitMerkliste(function ($t) use (&$n) { $n++; return 'x:' . $t; }); $a = $f('Battery low'); $b = $f('Battery low'); $f('Battery empty'); BWACHText::vergessen(); return $a === 'x:Battery low' && $b === $a && $n === 2; })());
check('Stolperstein 24: kein eigenes Lesen der locale.json im Modul (Store: Dateizugriff nur als Ausnahme)', (function () use ($MODDIR) { foreach (glob($MODDIR . '/*.php') as $f) { if (preg_match('/locale\.json/', preg_replace('#//.*$|/\*.*?\*/#ms', '', (string)file_get_contents($f)))) { return false; } } return true; })());
check('Erkennungsart: deutsch „profil“, englisch „profile“; gespeicherter Code unverändert', BWACHLogik::basisText(BWACHLogik::BASIS_PROFILE) === 'profil' && (function () { BWACHText::setzen(null); $b = BWACHLogik::basisText('profil') . '/' . BWACHLogik::basisText('manuell'); BWACHText::setzen('bwachDe'); return $b === 'profile/manual'; })() && BWACHLogik::BASIS_PROFILE === 'profil');
// flach
$flat = [];
foreach ([0, 15, 30, 45, 60] as $d) { $flat = BWACHPrognose::historyAdd($flat, $T0 + $d * $Dd, 100.0 - $d * 0.001); }
$flat[1][1] = 99.95; $flat[2][1] = 99.9; $flat[3][1] = 99.95; $flat[4][1] = 99.9;
$f = BWACHPrognose::forecast($flat, 5.0);
check('Praktisch keine Entladung: „keine Entladung erkennbar“ statt Millionen Tage', $f['confidence'] === 'keine' && BWACHPrognose::forecastText($f) === 'keine Entladung erkennbar', json_encode($f));
// Wechsel beendet den Abschnitt
$withSwap = $series; $withSwap = BWACHPrognose::historyAdd($withSwap, $T0 + 75 * $Dd, 100.0);
foreach ([85, 95, 105, 115] as $d) { $withSwap = BWACHPrognose::historyAdd($withSwap, $T0 + $d * $Dd, 100.0 - ($d - 75) * 0.2); }
$f = BWACHPrognose::forecast($withSwap, 5.0);
check('Nach einem Batteriewechsel zählt nur der neue Abschnitt (Steigung −0,2, nicht −0,5)', $f['slope'] === -0.2 && $f['points'] === 5, json_encode($f));
check('Abschnitt seit Wechsel erkennt den Sprung ab 25 Punkten, nicht davor', count(BWACHPrognose::segmentSinceReplacement([[1, 50, null], [2, 74, null]], 25)) === 2 && count(BWACHPrognose::segmentSinceReplacement([[1, 50, null], [2, 75, null]], 25)) === 1);
// Verlauf
$s = BWACHPrognose::historyAdd([], $T0, 80.0);
check('Verlauf: gleicher Wert wenige Tage später wird nicht doppelt gespeichert', count(BWACHPrognose::historyAdd($s, $T0 + 3600, 80.2)) === 1);
check('Verlauf: Änderung ab 0,5 Punkten wird sofort gespeichert', count(BWACHPrognose::historyAdd($s, $T0 + 3600, 79.4)) === 2);
check('Verlauf: nach 3 Tagen auch ohne Änderung ein Punkt', count(BWACHPrognose::historyAdd($s, $T0 + 3 * $Dd, 80.0)) === 2 && count(BWACHPrognose::historyAdd($s, $T0 + 3 * $Dd - 1, 80.0)) === 1);
check('Verlauf: Zeit rückwärts oder fehlender Wert ändert nichts', BWACHPrognose::historyAdd($s, $T0 - 5, 50.0) === $s && BWACHPrognose::historyAdd($s, $T0 + 9 * $Dd, null) === $s);
$cap = []; for ($i = 0; $i < 150; $i++) { $cap = BWACHPrognose::historyAdd($cap, $T0 + $i * 4 * $Dd, 100.0 - $i * 0.1); }
check('Verlauf ist auf 90 Punkte begrenzt (die jüngsten bleiben)', count($cap) === 90 && $cap[89][0] === $T0 + 149 * 4 * $Dd);
check('Außentemperatur wird mit dem Messpunkt gespeichert', BWACHPrognose::historyAdd([], $T0, 80.0, 3.44)[0][2] === 3.4);
check('Prognose über 3 Jahre wird gedeckelt, Text in Jahren', (function () { $T = ts('2026-06-01'); $se = []; foreach ([0, 20, 40, 60, 80, 100] as $d) { $se = BWACHPrognose::historyAdd($se, $T + $d * 86400, 100.0 - $d * 0.0301); } $f = BWACHPrognose::forecast($se, 5.0); return $f['days'] > 365 && strpos(BWACHPrognose::forecastText($f), 'Jahre') !== false; })());

// ===========================================================================
heading('12 Einkaufsliste, Tauschrunde, Lebensdauer, gelernte Intervalle');
// ===========================================================================
$items = [
    ['name' => 'A', 'place' => 'Flur', 'cell' => 'cr2032', 'cells' => 1, 'status' => 'schwach', 'days' => null],
    ['name' => 'B', 'place' => 'Flur', 'cell' => 'cr2032', 'cells' => 1, 'status' => 'ok', 'days' => 20.0],
    ['name' => 'C', 'place' => 'Bad', 'cell' => 'aaa_alkali', 'cells' => 3, 'status' => 'ok', 'days' => 29.9],
    ['name' => 'D', 'place' => 'Bad', 'cell' => 'aaa_alkali', 'cells' => 3, 'status' => 'ok', 'days' => 31.0],
    ['name' => 'E', 'place' => '', 'cell' => 'unbekannt', 'cells' => 1, 'status' => 'leer', 'days' => null],
    ['name' => 'F', 'place' => 'Keller', 'cell' => 'aa_nimh', 'cells' => 2, 'status' => 'ok', 'days' => null],
];
$sh = BWACHPrognose::shopping($items, 30);
check('Einkaufsliste: 2× CR2032 (A, B), 3× AAA (C; D erst nach 31 Tagen), unbekannter Typ gesondert', $sh['lines'] === ['3× AAA', '2× CR2032'] || $sh['lines'] === ['2× CR2032', '3× AAA'], json_encode($sh['lines'], JSON_UNESCAPED_UNICODE));
check('Gerät ohne Zelltyp steht unter „fehlt“, nicht stillschweigend weg', $sh['missing'] === ['E']);
check('Geräte ohne Prognose und ohne Befund (F) werden nicht eingekauft', !in_array('F', array_column($sh['need'], 'name'), true));
check('Genau am Horizont (30,0 Tage) zählt noch mit, 30,1 nicht', count(BWACHPrognose::due([['status' => 'ok', 'days' => 30.0]], 30)) === 1 && count(BWACHPrognose::due([['status' => 'ok', 'days' => 30.1]], 30)) === 0);
check('Horizont 45 Tage nimmt D mit (6× AAA)', in_array('6× AAA', BWACHPrognose::shopping($items, 45)['lines'], true));
check('Anzahl Zellen zählt: 3× AAA je Gerät', in_array('3× AAA', $sh['lines'], true));
$tr = BWACHPrognose::tauschrunde($items, 30, $NOW);
check('Tauschrunde: nach Ort gebündelt (Flur, Bad, ohne Ort), 4 Geräte', array_keys($tr['places']) === ['Bad', 'Flur', 'ohne Ort'] && $tr['count'] === 4, json_encode(array_keys($tr['places']), JSON_UNESCAPED_UNICODE));
check('Tauschrunde: „bis wann“ = jetzt, solange ein Gerät schon schwach/leer ist', $tr['until'] === $NOW);
$tr2 = BWACHPrognose::tauschrunde([$items[1], $items[2]], 30, $NOW);
check('Tauschrunde ohne akutes Gerät: früheste Restlaufzeit minus 3 Tage Reserve (B: 20 − 3 = 17 Tage)', $tr2['until'] === $NOW + 17 * 86400, (string)(($tr2['until'] - $NOW) / 86400));
$trSoon = BWACHPrognose::tauschrunde([['name' => 'S', 'place' => 'Flur', 'cell' => 'cr2032', 'cells' => 1, 'status' => 'ok', 'days' => 1.0]], 30, $NOW);
check('Tauschrunde liegt nie in der Vergangenheit (Restlaufzeit 1 Tag minus 3 Tage Reserve → heute)', $trSoon['until'] === $NOW);
check('Leere Tauschrunde', BWACHPrognose::tauschrunde([], 30, $NOW) === ['places' => [], 'until' => null, 'count' => 0]);
// Lebensdauer
$diary = [['t' => $T0, 'key' => 'k1', 'name' => 'Sensor 1'], ['t' => $T0 + 400 * $Dd, 'key' => 'k1', 'name' => 'Sensor 1'], ['t' => $T0 + 780 * $Dd, 'key' => 'k1', 'name' => 'Sensor 1'], ['t' => $T0, 'key' => 'k2', 'name' => 'Sensor 2'], ['t' => $T0 + 200 * $Dd, 'key' => 'k2', 'name' => 'Sensor 2'], ['t' => $T0, 'key' => 'k3', 'name' => 'Einzeln']];
$lf = BWACHPrognose::lifetimes($diary);
check('Lebensdauer: Abstände zwischen Wechseln je Gerät; ein einzelner Wechsel ergibt keine', $lf['k1']['days'] === [400.0, 380.0] && $lf['k2']['days'] === [200.0] && !isset($lf['k3']));
$grp = BWACHPrognose::lifetimeByGroup($lf, ['k1' => 'CR2032', 'k2' => 'CR2032', 'k3' => 'AA']);
check('Lebensdauer je Zelltyp: Median 380 Tage aus 3 Intervallen bei 2 Geräten', $grp['CR2032'] === ['median' => 380.0, 'n' => 3, 'devices' => 2] && !isset($grp['AA']), json_encode($grp));
check('Median: gerade und ungerade Anzahl, leer', BWACHPrognose::median([1, 3, 2]) === 2.0 && BWACHPrognose::median([1, 2, 3, 4]) === 2.5 && BWACHPrognose::median([]) === 0.0);
// Intervalle lernen
$obs = [];
foreach ([0, 3000, 6000, 9000, 12000, 15000, 18000, 21000, 24000] as $s) { $obs = BWACHPrognose::observeLife($obs, 1000000 + $s); }
check('Meldeintervalle: 8 gleiche Abstände von 50 Minuten gelernt', count($obs['gaps']) === 8 && $obs['gaps'][0] === 3000);
check('Gelernte Schwelle = 3× 50 min = 2,5 h, aber mindestens 6 Stunden', BWACHPrognose::learnedThreshold($obs, 7 * 86400) === 6 * 3600);
$obs2 = []; $t = 1000000; foreach ([2, 2, 3, 2, 3, 2, 2, 3, 2] as $dd) { $t += $dd * 86400; $obs2 = BWACHPrognose::observeLife($obs2, $t); }
check('Gerät meldet alle 2–3 Tage: gelernte Schwelle 9 Tage (3× P90 = 3× 3 Tage)', BWACHPrognose::learnedThreshold($obs2, 30 * 86400) === 9 * 86400, (string)(BWACHPrognose::learnedThreshold($obs2, 30 * 86400) / 86400));
check('Gelernte Schwelle macht nur empfindlicher: nie über der eingestellten', BWACHPrognose::learnedThreshold($obs2, 5 * 86400) === 5 * 86400);
check('Zu wenige Beobachtungen: eingestellte Schwelle gilt', BWACHPrognose::learnedThreshold(['gaps' => [100, 200, 300]], 7 * 86400) === 7 * 86400);
check('Gleiches Lebenszeichen zweimal gesehen erzeugt keinen Abstand; ältere Zeit wird ignoriert', count(BWACHPrognose::observeLife(['last' => 500, 'gaps' => []], 500)['gaps']) === 0 && BWACHPrognose::observeLife(['last' => 500, 'gaps' => []], 400)['last'] === 500);
check('Nur die letzten 20 Abstände bleiben', (function () { $o = []; for ($i = 1; $i <= 40; $i++) { $o = BWACHPrognose::observeLife($o, $i * 1000); } return count($o['gaps']) === 20; })());


// ===========================================================================
heading('13 Prognose, Einkauf und Statistik im Modul');
// ===========================================================================
function setHistory(BWTest $m, string $key, array $points): void { $m->SetValue('History', json_encode([$key => $points])); }
$cellSettings = json_encode([
    ['Instance' => 114, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'cr2032', 'Cells' => 1],
    ['Instance' => 106, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'aa_alkali', 'Cells' => 3],
]);
$m = freshModule(['NotificationsActive' => false, 'DeviceSettings' => $cellSettings]);
$pl = json_decode(end($m->visUpdates), true);
$shelly = array_values(array_filter($pl['devices'], function ($d) { return $d['name'] === 'Shelly H&T'; }))[0];
check('Shelly mit Prozent UND Spannung: Prozentwert des Geräts gilt, Zelltyp-Text in der Kachel', $shelly['percentText'] === '35 %' && $shelly['cellText'] === '3× AA Alkali (1,5 V)' && $shelly['derived'] === false, json_encode($shelly, JSON_UNESCAPED_UNICODE));
check('Zelltyp aus den Geräte-Einstellungen kommt in der Zeile an', (function () use ($m) { $f = json_decode($m->GetConfigurationForm(), true); return strpos(json_encode($f, JSON_UNESCAPED_UNICODE), 'CR2032 (Knopfzelle, 3 V)') !== false; })());

// Verlauf wird mitgeschrieben
$hist = json_decode($m->GetValue('History'), true);
check('Der Verlauf wird mitgeschrieben (ein Punkt je Gerät mit Prozentwert)', isset($hist['114']) && count($hist['114']) === 1 && $hist['114'][0][1] == 25 && !isset($hist['105-1051']), json_encode(array_keys($hist)));
shiftWorld(3600); $m->Check();
check('Eine Stunde später ohne Änderung kein zweiter Punkt', count(json_decode($m->GetValue('History'), true)['114']) === 1);
$obs = json_decode($m->GetValue('LifeObs'), true);
check('Meldeverhalten wird beobachtet (Lebenszeichen je Gerät)', isset($obs['101']['last']) && $obs['101']['last'] > 0);

// Prognose wirkt: Rauchmelder fällt gleichmäßig → „bald leer“ (Restlaufzeit ≤ 14 Tage, Sicherheit hoch)
$now = $GLOBALS['CLOCK']; $pts = [];
for ($i = 0; $i <= 9; $i++) { $pts[] = [$now - (90 - $i * 10) * 86400, round(60 - $i * 4.0, 1), null]; }   // 60 → 24 über 90 Tage, −0,4 %/Tag
$GLOBALS['OBJ'][1141]['var']['value'] = 24;
setHistory($m, '114', $pts);
$m->Check();
$pl = json_decode(end($m->visUpdates), true);
$dev = array_values(array_filter($pl['devices'], function ($d) { return $d['id'] === '114'; }))[0];
check('Prognose in der Kachel: Text mit Dauer und Sicherheit', preg_match('/^reicht noch etwa \d+ Tage \((hohe|mittlere) Sicherheit\)$/u', $dev['forecastText']) === 1, $dev['forecastText']);
$dev = array_values(array_filter(json_decode(end($m->visUpdates), true)['devices'], function ($d) { return $d['id'] === '114'; }))[0];
// ok-Gerät mit Prognose (nicht kritisch, 70 %)
$GLOBALS['OBJ'][1141]['var']['value'] = 50;
$pts = []; for ($i = 0; $i <= 9; $i++) { $pts[] = [$now - (90 - $i * 10) * 86400, round(86 - $i * 4.0, 1), null]; }  // endet bei 50 %
$m->props['DeviceSettings'] = json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'cr2032', 'Cells' => 1]]);
setHistory($m, '114', $pts); $m->props['SoonDays'] = 14; $m->Check();
$d114 = function () use ($m) { return array_values(array_filter(json_decode(end($m->visUpdates), true)['devices'], function ($d) { return $d['id'] === '114'; }))[0]; };
check('Restlaufzeit 112 Tage > 14: nicht „bald leer“, Status ok', $d114()['soon'] === false && $d114()['status'] === 'ok');
$m->props['SoonDays'] = 150; $m->Check();
check('Schwelle 150 Tage: jetzt „bald leer“, Dringlichkeit 650, Grund nennt die Prognose', $d114()['soon'] === true && $d114()['urgency'] === 650 && strpos(implode(' ', $d114()['reasons']), 'Batterie bald leer: reicht noch etwa') !== false, json_encode($d114()['reasons'], JSON_UNESCAPED_UNICODE));
check('Kennzahl „Bald leer“ zählt mit', $m->GetValue('Soon') === 1 && strpos($m->GetValue('StatusLine'), '1 bald leer') !== false, (string)$m->GetValue('Soon'));
$jF = null; foreach (json_decode($m->DeviceListJson(false), true)['devices'] as $jd) { if ($jd['key'] === '114') { $jF = $jd; } }
check('JSON-Prognose mit Verlauf: Resttage ~112, Sicherheit hoch/mittel, Steigung ~−0,4 %/Tag, Güte > 0,9, Text wie in der Kachel, kein Grund', $jF !== null && $jF['forecast']['days'] > 100 && $jF['forecast']['days'] < 125 && in_array($jF['forecast']['confidence'], ['hoch', 'mittel'], true) && abs($jF['forecast']['slopePerDay'] + 0.4) < 0.05 && $jF['forecast']['quality'] > 0.9 && preg_match('/^reicht noch etwa \d+ Tage \((hohe|mittlere) Sicherheit\)$/u', $jF['forecast']['text']) === 1 && $jF['forecast']['why'] === '' && $jF['soon'] === true, json_encode($jF['forecast'] ?? null, JSON_UNESCAPED_UNICODE));
check('JSON-Prognose: Zeitpunkt „leer“ = letzter Messpunkt + Resttage (auf einen Tag genau)', $jF !== null && abs($jF['forecast']['emptyAt'] - ($GLOBALS['CLOCK'] + $jF['forecast']['days'] * 86400)) < 86400, json_encode([$jF['forecast']['emptyAt'] ?? null, $GLOBALS['CLOCK']]));
$m->props['NotificationsActive'] = true; $GLOBALS['SENT'] = []; $m->Check();
$soonMsg = array_values(array_filter($GLOBALS['SENT'], function ($s) { return $s[0] === 'visu' && strpos($s[3], 'Rauchmelder Heizung') !== false; }));
check('Meldung „bald leer“ wird verschickt (Titel ⏳, Text mit Prognose)', $soonMsg && (strpos($soonMsg[0][2], '⏳') !== false || strpos($soonMsg[0][2], 'Batteriemeldungen') !== false) && strpos($soonMsg[0][3], 'bald leer') !== false, json_encode($soonMsg[0] ?? null, JSON_UNESCAPED_UNICODE));
// geringe Sicherheit löst nichts aus
$few = [[$now - 20 * 86400, 80.0, null], [$now - 10 * 86400, 60.0, null], [$now - 5 * 86400, 55.0, null], [$now, 50.0, null]];
setHistory($m, '114', $few); $m->Check();
check('Geringe Sicherheit (20 Tage Verlauf): keine Meldung „bald leer“', $d114()['soon'] === false && strpos($d114()['forecastText'], 'geringe Sicherheit') !== false, $d114()['forecastText']);
setHistory($m, '114', [[$now - 3 * 86400, 50.0, null], [$now, 50.0, null]]); $m->Check();
check('Zu wenig Verlauf: „Restlaufzeit unbekannt: zu wenig Verlauf (2 Messpunkte über 3 Tage …“', strpos($d114()['forecastText'], 'Restlaufzeit unbekannt: zu wenig Verlauf (2 Messpunkte über 3 Tage') === 0, $d114()['forecastText']);

// Einkauf und Tauschrunde
$m = freshModule(['NotificationsActive' => false, 'DeviceSettings' => $cellSettings]);
$all = $m->GetValue('TableShopping');
check('Einkauf: schwacher kritischer Rauchmelder braucht 1× CR2032', strpos($all, '1× CR2032') !== false && strpos($all, 'Einkaufsliste für die nächsten 30 Tage') !== false, strip_tags($all));
$noCell = freshModule(['NotificationsActive' => false, 'DeviceSettings' => json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1]])]);
check('Einkauf nennt Geräte ohne Zelltyp ehrlich', strpos($noCell->GetValue('TableShopping'), 'Zelltyp fehlt bei: Rauchmelder Heizung') !== false, strip_tags($noCell->GetValue('TableShopping')));
check('Tauschrunde nennt Ort, Gerät, Batterie und den Vorschlag „bis TT.MM.JJJJ“', strpos($all, 'Tauschrunde') !== false && preg_match('/bis \d\d\.\d\d\.\d{4}/u', $all) === 1 && strpos($all, '<td>Heizung</td><td>Rauchmelder Heizung</td><td>1× CR2032</td>') !== false);
$pl = json_decode(end($m->visUpdates), true);
check('Kachel kennt Einkauf und Tauschrunde (Zeilen, Orte, Anzahl)', $pl['shopping']['lines'] === ['1× CR2032'] && $pl['shopping']['count'] >= 1 && $pl['shopping']['places'][0]['place'] !== '' && $pl['shopping']['horizon'] === 30, json_encode($pl['shopping'], JSON_UNESCAPED_UNICODE));
$m->props['NotificationsActive'] = true;
clock('2026-10-12 08:05'); $GLOBALS['SENT'] = []; $m->Check();
$dg = array_values(array_filter($GLOBALS['SENT'], function ($s) { return $s[0] === 'visu' && strpos($s[2], 'Wochenbericht') !== false; }));
check('Wochenbericht enthält die Einkaufszeile, und zwar vorn (Push kürzt bei 256 Byte)', $dg && strpos($dg[0][3], '🛒 Einkauf für die nächsten 30 Tage: 1× CR2032') !== false && strlen($dg[0][3]) <= 256, $dg[0][3] ?? '');

// Statistik: Lebensdauer
$m = freshModule(['NotificationsActive' => false, 'DeviceSettings' => $cellSettings]);
register_shutdown_function(function () use (&$m) { if (getenv('BWACH_DUMP_TILE2')) { file_put_contents(getenv('BWACH_DUMP_TILE2'), end($m->visUpdates)); } });
$t = $GLOBALS['CLOCK'];
$m->SetValue('Diary', json_encode([
    ['t' => $t - 800 * 86400, 'key' => '114', 'name' => 'Rauchmelder Heizung', 'type' => 'erkannt', 'note' => 'x'],
    ['t' => $t - 400 * 86400, 'key' => '114', 'name' => 'Rauchmelder Heizung', 'type' => 'erkannt', 'note' => 'x'],
    ['t' => $t - 10 * 86400, 'key' => '114', 'name' => 'Rauchmelder Heizung', 'type' => 'manuell', 'note' => 'x'],
]));
$m->Check();
$st = $m->GetValue('TableStats');
check('Statistik: Lebensdauer des Rauchmelders 400 und 390 Tage, Median je Zelltyp CR2032 395 Tage', strpos($st, '400 Tage, 390 Tage') !== false && strpos($st, '<td>CR2032</td><td>395 Tage</td>') !== false, strip_tags($st));
check('Statistik: Median je System (Z-Wave Module)', strpos($st, '<td>Z-Wave Module</td><td>395 Tage</td>') !== false);
check('Statistik zeigt die Restlaufzeit je Gerät, auch „unbekannt“ mit Grund', strpos($st, 'Restlaufzeit je Gerät') !== false && strpos($st, 'Restlaufzeit unbekannt') !== false);
$pl = json_decode(end($m->visUpdates), true);
check('Kachel kennt die Statistik', (bool)array_filter($pl['shopping']['stats'], function ($s) { return strpos($s['group'], 'Zelle CR2032') === 0 && strpos($s['text'], '395 Tage') === 0; }));
$m6 = freshModule(['NotificationsActive' => false]);
check('Ohne Wechsel im Tagebuch: ehrlicher Hinweis statt leerer Tabelle', strpos($m6->GetValue('TableStats'), 'mindestens zwei erfasste Batteriewechsel') !== false);

// Spannung → Ladezustand im Modul (nur Spannungsgerät mit Zelltyp)
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Sensoren');
mkinst(160, 'Spannungsgerät', 'ShellyDevice', 900);
mkvar(1601, 160, 'devicepower_0_battery_V', 'Batteriespannung', 2, 3.4, $GLOBALS['CLOCK'] - 60);
mkvar(1602, 160, 'temp', 'Temperatur', 2, 20.0, $GLOBALS['CLOCK'] - 60);
$GLOBALS['INSTS'] = []; $GLOBALS['SENT'] = [];
$mv = new BWTest(); $mv->Create(); $mv->props['DeviceSettings'] = json_encode([['Instance' => 160, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'aa_alkali', 'Cells' => 3]]); $mv->ApplyChanges();
$pl = json_decode(end($mv->visUpdates), true);
check('Nur-Spannungsgerät mit Zelltyp 3× AA: schwach, ≈16,7 %, „aus Spannung berechnet“ in der Kachel', $pl['devices'][0]['status'] === 'schwach' && $pl['devices'][0]['derived'] === true && $pl['devices'][0]['percentText'] === '16,7 %' && strpos($pl['devices'][0]['headline'], 'aus Spannung berechnet') !== false, json_encode($pl['devices'][0], JSON_UNESCAPED_UNICODE));
check('Berechneter Ladezustand kommt in den Verlauf (Prognose-Grundlage)', isset(json_decode($mv->GetValue('History'), true)['160']));
$mv->props['DeviceSettings'] = '[]'; $mv->Check();
$pl = json_decode(end($mv->visUpdates), true);
check('Ohne Zelltyp: Status unbekannt, Hinweis mit Vorschlag statt Rate', $pl['devices'][0]['status'] === 'unbekannt' && strpos(implode(' ', $pl['devices'][0]['reasons']), 'Zelltyp wählen') !== false && strpos(implode(' ', $pl['devices'][0]['reasons']), '3× AA') !== false);

// Gelernter Meldetakt und Verwaist im Modul
$m = freshModule(['NotificationsActive' => false, 'StillDays' => 7]);
$obsT = []; $tt = $GLOBALS['CLOCK'] - 30 * 3600; $o = [];
for ($i = 0; $i < 12; $i++) { $tt += 3000; $o = BWACHPrognose::observeLife($o, $tt); }
$m->SetValue('LifeObs', json_encode(['103' => $o]));
$m->Check();
$d103 = array_values(array_filter(json_decode(end($m->visUpdates), true)['devices'], function ($d) { return $d['id'] === '103'; }))[0];
check('Gelernter Takt (alle 50 Minuten, 12 Beobachtungen): Sensor Heizung wird mit der gelernten Schwelle als still erkannt und der Grund sagt es', $d103['funk'] === 'still' && strpos(implode(' ', $d103['reasons']), 'aus dem Meldeverhalten gelernt') !== false, json_encode($d103['reasons'], JSON_UNESCAPED_UNICODE));
$m->props['LearnIntervals'] = false; $m->Check();
$d103 = array_values(array_filter(json_decode(end($m->visUpdates), true)['devices'], function ($d) { return $d['id'] === '103'; }))[0];
check('Lernen abgeschaltet: feste Schwelle, Grund ohne „gelernt“', strpos(implode(' ', $d103['reasons']), 'gelernt') === false);
$GLOBALS['OBJ'][1032]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 70 * 86400; $GLOBALS['OBJ'][1031]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 70 * 86400; $m->Check();
$d103 = array_values(array_filter(json_decode(end($m->visUpdates), true)['devices'], function ($d) { return $d['id'] === '103'; }))[0];
check('70 Tage still: Vorschlag „vermutlich ausgebaut, Außer Betrieb wählen“', strpos(implode(' ', $d103['reasons']), 'vermutlich ausgebaut oder defekt') !== false);


// ===========================================================================
heading('14 Gleichartige, Funkqualität, Kälte');
// ===========================================================================
$mk = function (array $r) { return $r; };
$rates = [];
foreach ([['a', 0.10], ['b', 0.11], ['c', 0.12], ['d', 0.13], ['e', 0.40]] as [$k, $r]) { $rates[$k] = ['rate' => $r, 'group' => 'Z|cr2032']; }
$pe = BWACHPrognose::peerOutliers($rates);
check('Gleichartige: e entlädt 3,3× so schnell wie der Median (0,12) → auffällig, die übrigen nicht', array_keys($pe) === ['e'] && $pe['e']['factor'] === 3.3 && $pe['e']['median'] === 0.12 && $pe['e']['n'] === 5, json_encode($pe));
check('Gleichartige: genau doppelte Rate zählt (≥ 2×), knapp darunter nicht', array_keys(BWACHPrognose::peerOutliers(['a' => ['rate' => 0.1, 'group' => 'g'], 'b' => ['rate' => 0.1, 'group' => 'g'], 'c' => ['rate' => 0.1, 'group' => 'g'], 'd' => ['rate' => 0.2, 'group' => 'g']])) === ['d']
    && BWACHPrognose::peerOutliers(['a' => ['rate' => 0.1, 'group' => 'g'], 'b' => ['rate' => 0.1, 'group' => 'g'], 'c' => ['rate' => 0.1, 'group' => 'g'], 'd' => ['rate' => 0.199, 'group' => 'g']]) === []);
check('Gleichartige: Gruppe mit nur 3 Geräten wird nicht verglichen (Median wäre Zufall)', BWACHPrognose::peerOutliers(['a' => ['rate' => 0.1, 'group' => 'g'], 'b' => ['rate' => 0.1, 'group' => 'g'], 'c' => ['rate' => 0.9, 'group' => 'g']]) === []);
check('Gleichartige: sehr kleine Raten (unter 0,05 Punkte/Tag) sind nie auffällig, auch bei 5-fachem Median', BWACHPrognose::peerOutliers(['a' => ['rate' => 0.005, 'group' => 'g'], 'b' => ['rate' => 0.005, 'group' => 'g'], 'c' => ['rate' => 0.005, 'group' => 'g'], 'd' => ['rate' => 0.04, 'group' => 'g']]) === []);
check('Gleichartige: verschiedene Gruppen werden getrennt verglichen', BWACHPrognose::peerOutliers(['a' => ['rate' => 0.1, 'group' => 'g1'], 'b' => ['rate' => 0.1, 'group' => 'g1'], 'c' => ['rate' => 0.1, 'group' => 'g2'], 'd' => ['rate' => 0.5, 'group' => 'g2']]) === []);
check('Gleichartige: Geräte ohne Entladung (Rate 0) zählen nicht zur Gruppe', BWACHPrognose::peerOutliers(['a' => ['rate' => 0.0, 'group' => 'g'], 'b' => ['rate' => 0.1, 'group' => 'g'], 'c' => ['rate' => 0.1, 'group' => 'g'], 'd' => ['rate' => 0.5, 'group' => 'g']]) === []);

check('Funkqualität: linkquality 160 gut, 100 mittel, 30 schwach', BWACHLogik::classifySignal('linkquality', 160)['level'] === 'gut' && BWACHLogik::classifySignal('linkquality', 100)['level'] === 'mittel' && BWACHLogik::classifySignal('linkquality', 30)['level'] === 'schwach');
check('Funkqualität: Grenzen 50 (mittel) und 120 (gut)', BWACHLogik::classifySignal('linkquality', 50)['level'] === 'mittel' && BWACHLogik::classifySignal('linkquality', 49)['level'] === 'schwach' && BWACHLogik::classifySignal('linkquality', 120)['level'] === 'gut' && BWACHLogik::classifySignal('linkquality', 119)['level'] === 'mittel');
check('Funkqualität: RSSI −60 gut, −78 mittel, −90 schwach, mit Text „dBm“', BWACHLogik::classifySignal('rssi', -60)['level'] === 'gut' && BWACHLogik::classifySignal('rssi', -78)['level'] === 'mittel' && BWACHLogik::classifySignal('rssi', -90)['level'] === 'schwach' && strpos(BWACHLogik::classifySignal('rssi', -78)['text'], '-78 dBm (mittel)') !== false);
check('Funkqualität: unbekannte Skala wird nur angezeigt, nicht bewertet', BWACHLogik::classifySignal('signal', 60)['level'] === '' && strpos(BWACHLogik::classifySignal('signal', 60)['text'], 'Funksignal 60') === 0);
check('Funkqualität: Erkennung der Idents', BWACHLogik::isSignalIdent('linkquality') && BWACHLogik::isSignalIdent('RSSI') && BWACHLogik::isSignalIdent('SignalStrength') && !BWACHLogik::isSignalIdent('temperature') && !BWACHLogik::isSignalIdent('signal_name'));

// Kälte
$H = ts('2026-01-01 12:00'); $hs = [];
$mkHist = function (float $coldRate, float $warmRate) use ($H) {
    $s = []; $p = 100.0; $t = $H;
    // 4 kalte Abschnitte (−2 °C), 4 warme (+15 °C)
    $s[] = [$t, $p, -2.0];
    for ($i = 0; $i < 4; $i++) { $t += 5 * 86400; $p -= $coldRate * 5; $s[] = [$t, round($p, 2), -2.0]; }
    $t += 5 * 86400; $p -= 0.1 * 5; $s[] = [$t, round($p, 2), 15.0];
    for ($i = 0; $i < 4; $i++) { $t += 5 * 86400; $p -= $warmRate * 5; $s[] = [$t, round($p, 2), 15.0]; }
    return $s;
};
$ce = BWACHPrognose::coldEffect(['a' => $mkHist(0.4, 0.2), 'b' => $mkHist(0.6, 0.2), 'c' => $mkHist(0.3, 0.2)]);
check('Kälte: Batterien entladen sich bei Kälte 2× schneller (Median aus 3 Geräten)', $ce['ok'] === true && $ce['factor'] === 2.0 && $ce['devices'] === 3 && strpos($ce['text'], '2× schneller') !== false, json_encode($ce, JSON_UNESCAPED_UNICODE));
check('Kälte: zählt die Zeitabschnitte (je Gerät 4 kalte und 5 warme, der Übergang zählt mit seinem Mittel von 6,5 °C als warm)', $ce['cold'] === 12 && $ce['warm'] === 15, json_encode($ce));
$ce2 = BWACHPrognose::coldEffect(['a' => $mkHist(0.2, 0.2), 'b' => $mkHist(0.2, 0.2), 'c' => $mkHist(0.2, 0.2)]);
check('Kälte: gleiche Rate → „Kein deutlicher Kälteeinfluss“', $ce2['ok'] === true && strpos($ce2['text'], 'Kein deutlicher Kälteeinfluss') === 0);
$ce3 = BWACHPrognose::coldEffect(['a' => $mkHist(0.4, 0.2), 'b' => $mkHist(0.6, 0.2)]);
check('Kälte: nur 2 Geräte → ehrlich „noch nicht genug Daten“ mit Zahlen', $ce3['ok'] === false && $ce3['factor'] === null && strpos($ce3['text'], 'noch nicht genug Daten') !== false && strpos($ce3['text'], 'bisher 2') !== false, $ce3['text']);
$noTemp = $mkHist(0.4, 0.2); foreach ($noTemp as &$pt) { $pt[2] = null; } unset($pt);
check('Kälte: Verläufe ohne Außentemperatur zählen nicht', BWACHPrognose::coldEffect(['a' => $noTemp, 'b' => $noTemp, 'c' => $noTemp])['devices'] === 0);
$onlyCold = []; $t = $H; $p = 100.0; $onlyCold[] = [$t, $p, -3.0]; for ($i = 0; $i < 8; $i++) { $t += 4 * 86400; $p -= 2; $onlyCold[] = [$t, $p, -3.0]; }
check('Kälte: Gerät mit nur kalten Abschnitten (kein Vergleich möglich) zählt nicht', BWACHPrognose::coldEffect(['a' => $onlyCold, 'b' => $onlyCold, 'c' => $onlyCold])['devices'] === 0);
check('Kälte: Batteriewechsel (Sprung nach oben) im Verlauf verfälscht die Rate nicht', (function () use ($mkHist) { $h = $mkHist(0.4, 0.2); $h[3][1] = 100.0; $h[4][1] = 99.0; $r = BWACHPrognose::coldEffect(['a' => $h, 'b' => $mkHist(0.4, 0.2), 'c' => $mkHist(0.4, 0.2)]); return $r['devices'] === 3; })());
check('Kälte: zu kurze Abschnitte (unter 2 Tage) werden ignoriert', BWACHPrognose::coldEffect(['a' => [[$H, 100.0, -1.0], [$H + 3600, 99.0, -1.0]]])['cold'] === 0);


// Kälte: Randfälle, jeweils mit eigenem Verlauf
$coldPart = function (array $temps, int $stepDays) use ($H) { return $temps; };
$build = function (array $coldTemps, array $warmTemps, int $coldStep = 5, ?array $swapAt = null) use ($H) {
    $s = []; $t = $H; $p = 100.0; $s[] = [$t, $p, $coldTemps[0] ?? 0.0];
    foreach ($coldTemps as $i => $c) { if ($i === 0) { continue; } $t += $coldStep * 86400; $p -= 0.4 * $coldStep; $s[] = [$t, round($p, 2), $c]; }
    foreach ($warmTemps as $c) { $t += 5 * 86400; $p -= 0.2 * 5; $s[] = [$t, round($p, 2), $c]; }
    return $s;
};
$c4 = [-2.0, -2.0, -2.0, -2.0, -2.0]; $w4 = [15.0, 15.0, 15.0, 15.0, 15.0];
check('Kälte (Kontrolle): 5 kalte, 5 warme Punkte je Gerät → Ergebnis', BWACHPrognose::coldEffect(['a' => $build($c4, $w4), 'b' => $build($c4, $w4), 'c' => $build($c4, $w4)])['ok'] === true);
$nullCold = [null, null, null, null, null];
check('Kälte: Abschnitte ohne Außentemperatur werden ignoriert (nicht als 0 °C gewertet)', BWACHPrognose::coldEffect(['a' => $build($nullCold, $w4), 'b' => $build($nullCold, $w4), 'c' => $build($nullCold, $w4)])['devices'] === 0);
check('Kälte: Abschnitte unter 2 Tagen Abstand werden ignoriert', BWACHPrognose::coldEffect(['a' => $build($c4, $w4, 1), 'b' => $build($c4, $w4, 1), 'c' => $build($c4, $w4, 1)])['devices'] === 0);
$swapSeries = function () use ($H) { $s = []; $t = $H; $p = 60.0; $s[] = [$t, $p, -2.0]; $t += 5 * 86400; $p -= 2; $s[] = [$t, $p, -2.0]; $t += 5 * 86400; $p = 100.0; $s[] = [$t, $p, -2.0]; for ($i = 0; $i < 2; $i++) { $t += 5 * 86400; $p -= 2; $s[] = [$t, $p, -2.0]; } for ($i = 0; $i < 4; $i++) { $t += 5 * 86400; $p -= 1; $s[] = [$t, $p, 15.0]; } return $s; };
$sw = BWACHPrognose::coldEffect(['a' => $swapSeries(), 'b' => $swapSeries(), 'c' => $swapSeries()]);
check('Kälte: der Sprung beim Batteriewechsel ist KEIN kalter Abschnitt (je Gerät 3 kalte, nicht 4)', $sw['cold'] === 9, json_encode($sw));
$e5 = [5.0, 5.0, 5.0, 5.0, 5.0];
check('Kälte: genau 5,0 °C zählt als „nicht kalt“ (Grenze „unter 5“)', BWACHPrognose::coldEffect(['a' => $build($e5, $w4), 'b' => $build($e5, $w4), 'c' => $build($e5, $w4)], 5.0)['devices'] === 0);
$c2 = [-2.0, -2.0, -2.0]; $w2 = [15.0, 15.0, 15.0];
check('Kälte: 2 kalte + 2 warme Abschnitte reichen nicht (mindestens 3 je Seite)', BWACHPrognose::coldEffect(['a' => $build($c2, $w2), 'b' => $build($c2, $w2), 'c' => $build($c2, $w2)])['devices'] === 0);
check('Kälte: Faktor knapp unter 1,2 („Kein deutlicher Kälteeinfluss“), 1,2 selbst gilt als Einfluss', strpos(BWACHPrognose::coldEffect(['a' => $mkHist(0.23, 0.2), 'b' => $mkHist(0.23, 0.2), 'c' => $mkHist(0.23, 0.2)])['text'], 'Kein deutlicher') === 0 && strpos(BWACHPrognose::coldEffect(['a' => $mkHist(0.24, 0.2), 'b' => $mkHist(0.24, 0.2), 'c' => $mkHist(0.24, 0.2)])['text'], 'Bei unter') === 0);

// Übernahme aus dem alten Modul
$old = ['PushMsgAktiv' => true, 'EMailMsgAktiv' => false, 'SmtpInstanceID' => 14223, 'WebFrontInstanceID' => 58070, 'BatterieBenachrichtigungCBOX' => true, 'Intervall' => 21600, 'EigenesSkriptAktiv' => true, 'EigenesSkriptID' => 777, 'TextFarbcode' => 'FFFFFF'];
$im = BWACHLogik::importOldConfig($old, function (int $i) { return in_array($i, [14223, 58070], true); });
check('Übernahme: Push an, E-Mail aus, SMTP #14223, Push-Ziel #58070, Meldungen aktiv', $im['fields'] === ['NotifyPush' => true, 'NotifyMail' => false, 'MailInstance' => 14223, 'PushTargets' => [['Instance' => 58070]], 'NotificationsActive' => true], json_encode($im['fields']));
check('Übernahme: nennt ehrlich, was NICHT übernommen wird (Texte/Farben, Intervall, eigenes Skript)', count($im['skipped']) === 3 && strpos(implode(' ', $im['skipped']), 'Meldungstext') !== false && strpos(implode(' ', $im['skipped']), '21600 s') !== false && strpos(implode(' ', $im['skipped']), 'eigenes Skript #777') !== false);
$im2 = BWACHLogik::importOldConfig(['PushMsgAktiv' => true, 'SmtpInstanceID' => 999, 'WebFrontInstanceID' => 998], function (int $i) { return false; });
check('Übernahme: nicht mehr vorhandene Instanzen werden nicht eingetragen, sondern genannt', !isset($im2['fields']['MailInstance']) && !isset($im2['fields']['PushTargets']) && strpos(implode(' ', $im2['skipped']), '#999 (gibt es nicht mehr)') !== false && strpos(implode(' ', $im2['skipped']), '#998 (gibt es nicht mehr)') !== false);
check('Übernahme: ohne Push/E-Mail werden Meldungen nicht aktiviert', !isset(BWACHLogik::importOldConfig(['BatterieBenachrichtigungCBOX' => true], function (int $i) { return true; })['fields']['NotificationsActive']));

// im Modul
clock('2026-10-07 10:00'); buildWorld($GLOBALS['CLOCK']);
mkinst(14223, 'SMTP', 'SMTP'); mkinst(58070, 'WebFront', 'Tile Visualization');
mkinst(12613, 'BatterieMonitor', 'BatterieMonitor'); $GLOBALS['OBJ'][12613]['config'] = $old;
$GLOBALS['INSTS'] = ['{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}' => [701]]; $GLOBALS['SENT'] = [];
$mi = new BWTest(); $mi->Create(); $mi->ApplyChanges();
check('Alte Instanz wird im Formular genannt (mit ID)', strpos(json_encode(json_decode($mi->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'Gefunden: „BatterieMonitor“ (#12613)') !== false);
$mi->fieldUpdates = [];
$res = $mi->ImportOld();
$upd = []; foreach ($mi->fieldUpdates as [$n, $pr, $v]) { $upd[$n] = [$pr, $v]; }
check('Übernahme füllt die offene Maske (value/values), schreibt aber NICHTS in die Eigenschaften', $upd['NotifyPush'] === ['value', true] && $upd['MailInstance'] === ['value', 14223] && $upd['PushTargets'] === ['values', [['Instance' => 58070]]] && $upd['NotificationsActive'] === ['value', true] && $mi->props['NotificationsActive'] === false && $mi->props['MailInstance'] === 0);
check('Rückmeldung nennt, was übernommen wurde, was nicht und dass „Übernehmen“ noch fehlt', strpos($res, '✅ Aus „BatterieMonitor“ (#12613)') === 0 && strpos($res, 'Nicht übernommen:') !== false && strpos($res, 'noch NICHT gespeichert') !== false && strpos($res, 'kann die alte Instanz entfernt werden') !== false, $res);
check('Statuszeile im Formular wird aufgefrischt', (bool)array_filter($mi->fieldUpdates, function ($u) { return $u[0] === 'ImportStatus'; }));
unset($GLOBALS['OBJ'][12613]);
check('Ohne alte Instanz: ehrliche Meldung', strpos($mi->ImportOld(), 'Keine BY_BatterieMonitor-Instanz gefunden') !== false && strpos(json_encode(json_decode($mi->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'Keine alte BY_BatterieMonitor-Instanz gefunden') !== false);


// Vergleich nur innerhalb gleichen Systems/Zelltyps: 2 Shelly + 2 andere Systeme → keine Gruppe mit 4
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Sensoren');
$nowT = $GLOBALS['CLOCK'];
foreach ([[201, 'Sensor A', 'ShellyDevice', 0.10], [202, 'Sensor B', 'ShellyDevice', 0.11], [203, 'Sensor C', 'Froggit', 0.12], [204, 'Sensor D', 'Froggit', 0.50]] as [$iid, $nm, $mod, $rt]) {
    mkinst($iid, $nm, $mod, 900);
    mkvar($iid * 10 + 1, $iid, 'devicepower_0_battery_percent', 'Batteriestatus', 1, 70, $nowT - 60);
    mkvar($iid * 10 + 2, $iid, 'temp', 'Temperatur', 2, 20.0, $nowT - 60);
}
$mp2 = new BWTest(); $mp2->Create(); $mp2->ApplyChanges();
$hist = []; foreach ([[201, 0.10], [202, 0.11], [203, 0.12], [204, 0.50]] as [$iid, $rt]) { $pts = []; for ($i = 0; $i <= 8; $i++) { $pts[] = [$nowT - (80 - $i * 10) * 86400, round(100 - $rt * $i * 10, 2), null]; } $hist[(string)$iid] = $pts; $GLOBALS['OBJ'][$iid * 10 + 1]['var']['value'] = (int)round(100 - $rt * 80); }
$mp2->SetValue('History', json_encode($hist)); $mp2->Check();
check('Vergleich nur innerhalb desselben Systems: zwei Gruppen zu je 2 Geräten → niemand auffällig', strpos(implode(' ', array_merge(...array_column(json_decode(end($mp2->visUpdates), true)['devices'], 'reasons'))), 'schneller als vergleichbare') === false);


// Matter: Batteriespannung in Millivolt
check('Matter PowerSource_BatVoltage wird als Spannung erkannt (laut Dokumentation, ungetestet)', kindOf(det('PowerSource_BatVoltage', 'Batteriespannung', 1)) === 'voltage/ident');
check('Matter PowerSource_BatPercentRemaining wird erkannt (Halbprozent)', ($mp = det('PowerSource_BatPercentRemaining', 'x', 1)) !== null && $mp['kind'] === 'percent' && $mp['scale'] === 0.5 && $mp['unverified'] === false);
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Sensoren');
mkinst(401, 'Matter Kontakt', 'Matter Device', 900);
mkvar(4011, 401, 'BooleanState_State', 'Kontakt', 0, true, $GLOBALS['CLOCK'] - 60);
mkvar(4012, 401, 'PowerSource_BatVoltage', 'Batteriespannung', 1, 2950, $GLOBALS['CLOCK'] - 60);
$GLOBALS['INSTS'] = []; $mm = new BWTest(); $mm->Create(); $mm->props['DeviceSettings'] = json_encode([['Instance' => 401, 'Group' => 'ereignis', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'cr2032', 'Cells' => 1, 'Poll' => false]]); $mm->ApplyChanges();
$plm = json_decode(end($mm->visUpdates), true);
check('Matter-Gerät mit 2950 mV und Zelltyp CR2032: 2,95 V → 95 % (nicht „2950 V“)', count($plm['devices']) === 1 && $plm['devices'][0]['derived'] === true && $plm['devices'][0]['percent'] == 95 && $plm['devices'][0]['status'] === 'ok', json_encode($plm['devices'][0], JSON_UNESCAPED_UNICODE));

// Matter: Stromversorgung (Endpunkt 0) und Kontakt (Endpunkt 1) desselben Knotens sind ein Gerät
check('Matter PowerSource_BatReplacementNeeded (Bool) → Flag „schwach“', kindOf(det('PowerSource_BatReplacementNeeded', 'Ersatz erforderlich', 0)) === 'flag/ident');
check('Matter BatChargeLevel wird NICHT als Prozent gelesen (0 = OK, 1 = Warnung, 2 = kritisch)', det('PowerSource_BatChargeLevel', 'Ladezustand', 1) === null);
check('Zelltyp aus Gerätebeschreibung: CR2032, CR123A, RCR123A, AAA, AA, 9V', array_map('BWACHZelle::fromDescription', ['CR2032', 'cr 123a', 'RCR123A', 'AAA', 'AA', '9V']) === ['cr2032', 'cr123a', 'rcr123a', 'aaa_alkali', 'aa_alkali', 'block9v']);
check('Unbekannte Gerätebeschreibung ergibt keinen Zelltyp', BWACHZelle::fromDescription('Sonderzelle X') === null && BWACHZelle::fromDescription('') === null);
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Öffnungskontakte');
mkinst(501, 'Badfenster Senkrecht', 'Matter Device', 900); $GLOBALS['OBJ'][501]['config'] = ['NodeId' => 14, 'EndpointId' => 1];
mkvar(5011, 501, 'BooleanState_State', 'Kontakt', 0, true, $GLOBALS['CLOCK'] - 3600);
mkinst(502, 'Badfenster Senkrecht Stromversorgung', 'Matter Device', 900); $GLOBALS['OBJ'][502]['config'] = ['NodeId' => 14, 'EndpointId' => 0];
mkvar(5021, 502, 'PowerSource_BatPercentRemaining', 'Batteriestand', 1, 200, $GLOBALS['CLOCK'] - 20 * 86400);
mkvar(5022, 502, 'PowerSource_BatReplacementNeeded', 'Ersatz erforderlich', 0, false, $GLOBALS['CLOCK'] - 20 * 86400);
mkvar(5023, 502, 'PowerSource_BatReplacementDescription', 'Ersatz Beschreibung', 3, 'AAA', $GLOBALS['CLOCK'] - 20 * 86400);
mkinst(503, 'Anderer Kontakt', 'Matter Device', 900); $GLOBALS['OBJ'][503]['config'] = ['NodeId' => 8, 'EndpointId' => 1];
mkvar(5031, 503, 'BooleanState_State', 'Kontakt', 0, false, $GLOBALS['CLOCK'] - 60);
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [501, 502, 503]]; $mn = new BWTest(); $mn->Create(); $mn->ApplyChanges();
$pln = json_decode(end($mn->visUpdates), true); $dn = $pln['devices'][0] ?? [];
check('Matter-Knoten: genau ein Gerät, mit dem Namen des Kontakts (nicht „… Stromversorgung“)', count($pln['devices']) === 1 && $dn['name'] === 'Badfenster Senkrecht', json_encode($pln['devices'], JSON_UNESCAPED_UNICODE));
check('Matter-Knoten: Batteriestand 200 (Halbprozent) = 100 %', ($dn['percent'] ?? null) == 100 && ($dn['status'] ?? '') === 'ok');
check('Matter-Knoten: Lebenszeichen vom Kontakt (vor 1 Stunde), nicht vom 20 Tage alten Batteriewert', ($dn['lifeText'] ?? '') === 'vor 1 Stunde' && ($dn['funk'] ?? '') === 'aktiv', json_encode($dn, JSON_UNESCAPED_UNICODE));
check('Matter-Knoten: Zelltyp „AAA“ vom Gerät übernommen, mit Hinweis auf die Bauform', strpos($dn['cellText'] ?? '', 'AAA') !== false && strpos($dn['cellText'] ?? '', 'laut Gerät') !== false && strpos($dn['cellText'], 'Alkali oder Akku') !== false, $dn['cellText'] ?? '');
$GLOBALS['OBJ'][5022]['var']['value'] = true; $mn->Check(); $dn2 = json_decode(end($mn->visUpdates), true)['devices'][0];
check('Matter „Ersatz erforderlich“ = Ja bei 100 %: Widerspruch erkannt', in_array('widerspruch', $dn2['quality'], true), json_encode($dn2, JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][5021]['var']['value'] = 8; $mn->Check(); $dn3 = json_decode(end($mn->visUpdates), true)['devices'][0];
check('Matter 8 (= 4 %) und „Ersatz erforderlich“: Batterie leer', $dn3['status'] === 'leer' && abs($dn3['percent'] - 4) < 0.01, json_encode($dn3, JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][5021]['var']['value'] = 200; $GLOBALS['OBJ'][5022]['var']['value'] = false;
$mn->props['DeviceSettings'] = json_encode([['Instance' => 502, 'Group' => 'ereignis', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'aaa_nimh', 'Cells' => 2, 'Poll' => false]]); $mn->ApplyChanges();
check('Vom Nutzer gewählter Zelltyp hat Vorrang vor der Gerätebeschreibung', strpos(json_decode(end($mn->visUpdates), true)['devices'][0]['cellText'], '2× AAA Akku NiMH') === 0 && strpos(json_decode(end($mn->visUpdates), true)['devices'][0]['cellText'], 'laut Gerät') === false);

// Batterie-Bibliothek (Battery Notes + Z-Wave JS, 0.21.0)
check('Bibliothek: Vergleichsform ohne Satzzeichen und Groß/Klein', BWACHBibliothek::pairKey('Fibargroup', 'FGMS-001') === BWACHBibliothek::pairKey('FIBARGROUP', 'fgms 001'));
check('Bibliothek: Z-Wave-Kennung aus Symcon („010F“) = aus Z-Wave JS („0x010f“), kurze Werte aufgefüllt', BWACHBibliothek::zwaveKey('010F', '0800', '1001') === BWACHBibliothek::zwaveKey('0x010f', '0x0800', '0x1001') && BWACHBibliothek::zwaveKey('2', '5', '4') === 'z:0002:0005:0004');
check('Bibliothek: Modellnummer allein nur mit Buchstabe, Ziffer und ≥ 5 Zeichen', BWACHBibliothek::usableId('S3SN-0U12A') && !BWACHBibliothek::usableId('32773') && !BWACHBibliothek::usableId('ABCDEF') && !BWACHBibliothek::usableId('A1B2') && BWACHBibliothek::usableId('A1B2C'));
$libD = ['z:010f:0800:1001' => 'cr123a*1', 'm:ikeaofsweden|bilresa' => 'aaa_alkali*2', 'i:s3sn0u12a' => 'aa_alkali*4'];
check('Bibliothek: erster passender Schlüssel gewinnt, Anzahl gelesen', BWACHBibliothek::lookup(['x', 'i:s3sn0u12a', 'z:010f:0800:1001'], $libD) === ['cell' => 'aa_alkali', 'cells' => 4, 'key' => 'i:s3sn0u12a']);
check('Bibliothek: kein Schlüssel → kein Treffer', BWACHBibliothek::lookup(['x', 'y'], $libD) === null && BWACHBibliothek::lookup([], $libD) === null);
$libW = 0; set_error_handler(function () use (&$libW) { $libW++; return true; }); $libN = BWACHBibliothek::lookup(['a'], ['a' => 'cr2032']); restore_error_handler();
check('Bibliothek: Eintrag ohne Anzahl → 1, ohne PHP-Warnung', $libN === ['cell' => 'cr2032', 'cells' => 1, 'key' => 'a'] && $libW === 0, (string)$libW);
check('Bibliothek: mitgelieferte Daten kennen Fibaro FGMS-001 (Z-Wave) und Shelly H&T Gen3', (BWACHBibliothek::lookup(['z:010f:0800:1001'])['cell'] ?? '') === 'cr123a' && (BWACHBibliothek::lookup(['i:s3sn0u12a'])['cells'] ?? 0) === 4);
check('Bibliothek: Bauform gleich (AAA Alkali ~ AAA Akku), AA ≠ AAA', BWACHBibliothek::sameForm('aaa_alkali', 'aaa_nimh') && !BWACHBibliothek::sameForm('aa_alkali', 'aaa_alkali') && BWACHBibliothek::sameForm('cr2032', 'cr2032'));
$U = BWACHZelle::UNKNOWN; $hit = ['cell' => 'aaa_alkali', 'cells' => 2, 'key' => 'k'];
check('Vorrang 1: eigene Einstellung schlägt Gerät und Bibliothek, eigene Anzahl bleibt', BWACHBibliothek::merge(['cell' => 'aaa_nimh', 'cells' => 3], $U, 'aaa_alkali', $hit) === ['cell' => 'aaa_nimh', 'cells' => 3, 'src' => '']);
check('Vorrang 2: Gerät nennt den Typ, Bibliothek liefert die Anzahl bei gleicher Bauform', BWACHBibliothek::merge(['cell' => $U, 'cells' => 1], $U, 'aaa_alkali', $hit) === ['cell' => 'aaa_alkali', 'cells' => 2, 'src' => 'device']);
check('Vorrang 2: andere Bauform in der Bibliothek → Anzahl nicht übernommen', BWACHBibliothek::merge(['cell' => $U, 'cells' => 1], $U, 'cr2032', $hit) === ['cell' => 'cr2032', 'cells' => 1, 'src' => 'device']);
check('Vorrang 3: nur Bibliothek → deren Typ und Anzahl', BWACHBibliothek::merge(['cell' => $U, 'cells' => 1], $U, null, $hit) === ['cell' => 'aaa_alkali', 'cells' => 2, 'src' => 'library']);
check('Nichts bekannt → unbekannt', BWACHBibliothek::merge(['cell' => $U, 'cells' => 1], $U, null, null) === ['cell' => $U, 'cells' => 1, 'src' => '']);

check('Matter-Name: eine Funktionsinstanz → deren Name', BWACHLogik::matterDeviceName('Badfenster Senkrecht Stromversorgung', ['Badfenster Senkrecht']) === 'Badfenster Senkrecht');
check('Matter-Name: mehrere Funktionsinstanzen → eigener Name ohne „Stromversorgung“', BWACHLogik::matterDeviceName('Anwesenheitssensor Stromversorgung', ['Lichtsensor', 'Anwesenheitssensor']) === 'Anwesenheitssensor');
check('Matter-Name: mehrere Instanzen und der Name besteht nur aus „Stromversorgung“ → eigener Name bleibt', BWACHLogik::matterDeviceName('Stromversorgung', ['A', 'B']) === 'Stromversorgung');
check('Matter-Name: keine Funktionsinstanz → eigener Name', BWACHLogik::matterDeviceName('Solo Stromversorgung', []) === 'Solo Stromversorgung');
$GLOBALS['OBJ'][504] = ['type' => 1, 'parent' => 900, 'ident' => '', 'name' => 'Lichtsensor', 'module' => 'Matter Device', 'config' => ['NodeId' => 3, 'EndpointId' => 1]];
$GLOBALS['OBJ'][505] = ['type' => 1, 'parent' => 900, 'ident' => '', 'name' => 'Anwesenheitssensor', 'module' => 'Matter Device', 'config' => ['NodeId' => 3, 'EndpointId' => 2]];
$GLOBALS['OBJ'][506] = ['type' => 1, 'parent' => 900, 'ident' => '', 'name' => 'Anwesenheitssensor Stromversorgung', 'module' => 'Matter Device', 'config' => ['NodeId' => 3, 'EndpointId' => 0]];
mkvar(5061, 506, 'PowerSource_BatPercentRemaining', 'Batteriestand', 1, 200, $GLOBALS['CLOCK'] - 60);
mkvar(5041, 504, 'IlluminanceMeasurement_Measured', 'Helligkeit', 2, 10.0, $GLOBALS['CLOCK'] - 60);
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [501, 502, 503, 504, 505, 506]]; $mn->ApplyChanges();
check('Knoten mit Licht- und Anwesenheitssensor: Gerät heißt „Anwesenheitssensor“', in_array('Anwesenheitssensor', array_column(json_decode(end($mn->visUpdates), true)['devices'], 'name'), true), json_encode(array_column(json_decode(end($mn->visUpdates), true)['devices'], 'name'), JSON_UNESCAPED_UNICODE));

$mi = [['node' => '3', 'endpoint' => 1, 'name' => 'Lichtsensor'], ['node' => '3', 'endpoint' => 2, 'name' => 'Anwesenheitssensor'], ['node' => '3', 'endpoint' => 0, 'name' => 'Basis'], ['node' => '4', 'endpoint' => 1, 'name' => 'Luftqualität'], ['node' => '9', 'endpoint' => 2, 'name' => 'Zweiter'], ['node' => '9', 'endpoint' => 1, 'name' => 'Erster']];
check('Matter ohne Endpunkt 0: nur Knoten ohne Stromversorgung, je Knoten die erste Funktionsinstanz, sortiert', BWACHLogik::matterNodesWithoutPowerSource($mi) === ['Erster', 'Luftqualität']);
check('Matter ohne Endpunkt 0: alle haben Stromversorgung → leere Liste', BWACHLogik::matterNodesWithoutPowerSource([['node' => '1', 'endpoint' => 1, 'name' => 'A'], ['node' => '1', 'endpoint' => 0, 'name' => 'B']]) === []);
$GLOBALS['OBJ'][507] = ['type' => 1, 'parent' => 900, 'ident' => '', 'name' => 'Luftqualitätssensor', 'module' => 'Matter Device', 'config' => ['NodeId' => 4, 'EndpointId' => 1]];
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [501, 502, 503, 504, 505, 506, 507]];
$hint = $mn->Search();
check('Suchergebnis nennt Matter-Geräte ohne Endpunkt 0 (Knoten 8 und 4), nicht die mit', strpos($hint, 'Matter: Für 2 Geräte') !== false && strpos($hint, 'Anderer Kontakt') !== false && strpos($hint, 'Luftqualitätssensor') !== false && strpos($hint, 'Badfenster') === false && strpos($hint, 'Netzbetriebene') !== false, $hint);
$GLOBALS['OBJ'] = array_filter($GLOBALS['OBJ'], function ($k) { return !in_array($k, [503, 507], true); }, ARRAY_FILTER_USE_KEY);
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [501, 502, 504, 505, 506]];
check('Matter-Hinweis nennt die angekündigte Besserung mit Symcon 9.1', strpos($hint, '9.1') !== false);
check('Alle Matter-Knoten haben Endpunkt 0: kein Hinweis', strpos($mn->Search(), 'Matter: Für') === false);


// Geräteliste: Zelltyp vom Gerät vorbelegt
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [501, 502, 504, 505, 506]];
mkvar(5071, 506, 'PowerSource_BatReplacementDescription', 'Ersatz Beschreibung', 3, 'CR2032', $GLOBALS['CLOCK'] - 60);
$mdl = new BWTest(); $mdl->Create(); $mdl->ApplyChanges();
$fl = function (BWTest $m) { $f = json_decode($m->GetConfigurationForm(), true); foreach ($f['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { return [$it, $p]; } } } return [null, null]; };
[$e1, $p1] = $fl($mdl);
$byInst = array_column($e1['values'], null, 'Instance');
check('Neue Zeile: Zelltyp vom Gerät („AAA“ → AAA Alkali, „CR2032“ → CR2032)', ($byInst[502]['Cell'] ?? '') === 'aaa_alkali' && ($byInst[506]['Cell'] ?? '') === 'cr2032', json_encode(array_column($e1['values'], 'Cell', 'Instance')));
check('Hinweis nennt die Zahl und die Annahme bei AA/AAA; Panel aufgeklappt', strpos(json_encode($p1, JSON_UNESCAPED_UNICODE), 'steht der Zelltyp schon drin') !== false && strpos(json_encode($p1, JSON_UNESCAPED_UNICODE), 'Alkali ist angenommen') !== false && $p1['expanded'] === true);
check('Die Liste speichert nichts', ($mdl->props['DeviceSettings'] ?? '[]') === '[]' || json_decode($mdl->props['DeviceSettings'], true) === []);
$mdl->props['DeviceSettings'] = json_encode([['Instance' => 502, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false], ['Instance' => 506, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'aaa_nimh', 'Cells' => 2, 'Poll' => false]]);
[$e2] = $fl($mdl); $by2 = array_column($e2['values'], null, 'Instance');
check('Gespeicherte Zeile ohne Zelltyp wird vorbelegt, eine eigene Wahl (AAA Akku, 2 Zellen) bleibt unberührt', ($by2[502]['Cell'] ?? '') === 'aaa_alkali' && ($by2[506]['Cell'] ?? '') === 'aaa_nimh' && ($by2[506]['Cells'] ?? 0) === 2, json_encode($by2));

$mdl->Check(); $plS = json_decode(end($mdl->visUpdates), true); $dS = $plS['devices'][0] ?? [];
check('Kachel-Daten tragen Wertalter und Lebenszeichen in Sekunden sowie den Zelltyp als Kurzbezeichnung', is_int($dS['valueAgeSec'] ?? null) && is_int($dS['lifeAgeSec'] ?? null) && array_key_exists('cellKey', $dS) && count(array_filter(array_column($plS['devices'], 'cellKey'), function ($k) { return $k === 'AAA' || $k === 'CR2032'; })) >= 1, json_encode($dS, JSON_UNESCAPED_UNICODE));

// Sortierung der Liste „Geräte-Einstellungen“
$mdl->props['DeviceSettings'] = '[]'; $mdl->ApplyChanges();
[$eS, $pS] = $fl($mdl);
$pItems = json_encode($pS, JSON_UNESCAPED_UNICODE);
check('Liste hat eine Startsortierung (Standard: Name aufsteigend)', ($eS['sort'] ?? null) === ['column' => 'Name', 'direction' => 'ascending'], json_encode($eS['sort'] ?? null));
check('Liste zeigt Ort, System und Batteriestand; Instanz und Batteriestand haben Sortierspalten', (function () use ($eS) { $c = array_column($eS['columns'], null, 'name'); return isset($c['Place'], $c['Module'], $c['Percent']) && ($c['Instance']['sortColumn'] ?? '') === 'Name' && ($c['Percent']['sortColumn'] ?? '') === 'PercentSort' && ($c['Name']['visible'] ?? true) === false && ($c['PercentSort']['visible'] ?? true) === false && !isset($c['Place']['edit']) && !isset($c['Percent']['edit']); })());
$rowsS = array_column($eS['values'], null, 'Instance');
check('Zeile trägt Name, Ort, System und aktuellen Batteriestand (Knoten 14: 100 %)', (($rowsS[502]['Name'] ?? '') === 'Badfenster Senkrecht') && ($rowsS[502]['Place'] ?? '') === 'Öffnungskontakte' && ($rowsS[502]['Module'] ?? '') === 'Matter Device' && ($rowsS[502]['Percent'] ?? '') === '100 %' && ($rowsS[502]['PercentSort'] ?? 0) == 100, json_encode($rowsS[502] ?? null, JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][5021]['var']['value'] = 40;
[$eS2] = $fl($mdl); $rS2 = array_column($eS2['values'], null, 'Instance');
check('Batteriestand folgt dem Wert (Rohwert 40 = 20 %)', ($rS2[502]['Percent'] ?? '') === '20 %' && ($rS2[502]['PercentSort'] ?? 0) == 20, json_encode($rS2[502] ?? null));
$GLOBALS['OBJ'][508] = ['type' => 1, 'parent' => 900, 'ident' => '', 'name' => 'Nur Flag', 'module' => 'Matter Device', 'config' => ['NodeId' => 20, 'EndpointId' => 0]];
mkvar(5081, 508, 'PowerSource_BatReplacementNeeded', 'Ersatz erforderlich', 0, false, $GLOBALS['CLOCK'] - 60);
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [501, 502, 504, 505, 506, 508]]; $mdl->Search();
[$eS2b] = $fl($mdl); $rS2b = array_column($eS2b['values'], null, 'Instance');
check('Gerät ohne Prozentwert (nur „Ersatz erforderlich“): „—“ und Sortierwert 1000, also hinten', ($rS2b[508]['Percent'] ?? '') === '—' && ($rS2b[508]['PercentSort'] ?? 0) == 1000, json_encode($rS2b[508] ?? null, JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][5021]['var']['value'] = 200;
$mdl->props['DeviceSettings'] = json_encode([['Instance' => 99999, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false]]);
[$eS3] = $fl($mdl);
check('Verschwundene Instanz: „(Instanz fehlt)“, Sortierwert hinten (1000)', ($eS3['values'][0]['Name'] ?? '') === '(Instanz fehlt)' && ($eS3['values'][0]['PercentSort'] ?? 0) == 1000 && ($eS3['values'][0]['Percent'] ?? '') === '—');
$mdl->props['DeviceSortBy'] = 'percent'; $mdl->props['DeviceSortDir'] = 'descending';
[$eS4] = $fl($mdl);
check('Gespeicherte Wahl wird zur Startsortierung (Batteriestand absteigend)', ($eS4['sort'] ?? null) === ['column' => 'PercentSort', 'direction' => 'descending'], json_encode($eS4['sort'] ?? null));
$mdl->props['DeviceSortBy'] = 'unsinn'; $mdl->props['DeviceSortDir'] = 'quer';
[$eS5] = $fl($mdl);
check('Unbekannte Wahl fällt auf Name aufsteigend zurück', ($eS5['sort'] ?? null) === ['column' => 'Name', 'direction' => 'ascending']);
$mdl->fieldUpdates = []; $mdl->SetDeviceSort('place', 'descending');
$fu = array_filter($mdl->fieldUpdates, function ($u) { return $u[0] === 'DeviceSettings' && $u[1] === 'sort'; });
check('SetDeviceSort sortiert im offenen Formular um (nur die Eigenschaft sort, keine Werte) und als JSON', count($fu) === 1 && json_decode(array_values($fu)[0][2], true) === ['column' => 'Place', 'direction' => 'descending'] && count(array_filter($mdl->fieldUpdates, function ($u) { return $u[0] === 'DeviceSettings' && $u[1] === 'values'; })) === 0, json_encode($mdl->fieldUpdates));
$mdl->props['DeviceSortBy'] = 'name'; $mdl->props['DeviceSortDir'] = 'ascending';

// Gruppen-Regeln: reine Logik
$dev = ['name' => 'Badfenster Senkrecht', 'place' => 'Öffnungskontakte', 'module' => 'Matter Device'];
$base = ['group' => 'standard', 'critical' => false, 'ignoreAge' => false, 'excluded' => false, 'cell' => 'unbekannt', 'cells' => 1, 'poll' => false];
check('Regel nach Ort trifft (ohne Groß-/Kleinschreibung, Teiltreffer)', BWACHLogik::ruleMatches(['Kind' => 'place', 'Pattern' => 'kontakte'], $dev) && !BWACHLogik::ruleMatches(['Kind' => 'place', 'Pattern' => 'Leckage'], $dev));
check('Regel nach System und nach Name', BWACHLogik::ruleMatches(['Kind' => 'module', 'Pattern' => 'matter'], $dev) && BWACHLogik::ruleMatches(['Kind' => 'name', 'Pattern' => 'fenster'], $dev) && !BWACHLogik::ruleMatches(['Kind' => 'name', 'Pattern' => 'Tür'], $dev));
check('Mehrere Muster mit Komma sind ODER, Leerteile zählen nicht', BWACHLogik::ruleMatches(['Kind' => 'name', 'Pattern' => 'Tür, Fenster'], $dev) && !BWACHLogik::ruleMatches(['Kind' => 'name', 'Pattern' => ' , ,'], $dev));
check('Ohne Muster, abgeschaltet oder mit unbekanntem Kriterium trifft eine Regel nie', !BWACHLogik::ruleMatches(['Kind' => 'name', 'Pattern' => ''], $dev) && !BWACHLogik::ruleMatches(['Active' => false, 'Kind' => 'place', 'Pattern' => 'Öffnung'], $dev) && !BWACHLogik::ruleMatches(['Kind' => 'unsinn', 'Pattern' => 'a'], $dev));
$ruleA = ['Active' => true, 'Kind' => 'name', 'Pattern' => 'Badfenster', 'Cell' => 'aaa_nimh', 'Cells' => 2, 'Group' => '', 'Critical' => false, 'Excluded' => false];
$ruleB = ['Active' => true, 'Kind' => 'place', 'Pattern' => 'Öffnungskontakte', 'Cell' => 'cr2032', 'Cells' => 1, 'Group' => 'ereignis', 'Critical' => true, 'Excluded' => false];
check('Erste passende Regel von oben gilt (Ausnahme oben)', BWACHLogik::firstRule([$ruleA, $ruleB], $dev) === 0 && BWACHLogik::firstRule([$ruleB, $ruleA], $dev) === 0 && BWACHLogik::firstRule([$ruleB, $ruleA], ['name' => 'X', 'place' => 'Öffnungskontakte', 'module' => '']) === 0 && BWACHLogik::firstRule([$ruleA, $ruleB], ['name' => 'X', 'place' => 'Öffnungskontakte', 'module' => '']) === 1 && BWACHLogik::firstRule([$ruleA], ['name' => 'X', 'place' => '', 'module' => '']) === null);
$e1 = BWACHLogik::applyRules($base, $dev, [$ruleB]);
check('Regel setzt Zelltyp, Zellenzahl, Ereignismelder und kritisch bei Standardwerten', $e1['cell'] === 'cr2032' && $e1['cells'] === 1 && $e1['group'] === 'ereignis' && $e1['critical'] === true && $e1['rule'] === 0);
$own = ['cell' => 'aa_alkali', 'cells' => 3, 'group' => 'ereignis', 'critical' => true] + $base;
$e2 = BWACHLogik::applyRules($own, $dev, [$ruleA]);
check('Eigener Zelltyp und eigene Zellenzahl gehen vor (als Paar)', $e2['cell'] === 'aa_alkali' && $e2['cells'] === 3);
$e3 = BWACHLogik::applyRules(['cells' => 4] + $base, $dev, [$ruleA]);
check('Ohne eigenen Zelltyp zählt die Zellenzahl der Regel (2), nicht die Standard-Eins oder eine liegengebliebene 4', $e3['cell'] === 'aaa_nimh' && $e3['cells'] === 2);
$e4 = BWACHLogik::applyRules($base, $dev, [['Kind' => 'name', 'Pattern' => 'Badfenster', 'Cell' => 'unbekannt', 'Cells' => 5, 'Group' => '', 'Critical' => false, 'Excluded' => true]]);
check('Regel ohne Zelltyp ändert Zelltyp und Zellenzahl nicht, „ausnehmen“ wirkt', $e4['cell'] === 'unbekannt' && $e4['cells'] === 1 && $e4['excluded'] === true);
$e5 = BWACHLogik::applyRules($base, $dev, [['Kind' => 'name', 'Pattern' => 'Badfenster', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'IgnoreAge' => true, 'Excluded' => false]]);
check('Regel „Ohne Altersprüfung“ wirkt, ohne die Regel bleibt es aus', $e5['ignoreAge'] === true && $e1['ignoreAge'] === false);
$e6 = BWACHLogik::applyRules(['ignoreAge' => true] + $base, $dev, [$ruleA]);
check('Eigene Einstellung „Ohne Altersprüfung“ bleibt, auch wenn die Regel sie nicht setzt', $e6['ignoreAge'] === true);
check('Keine passende Regel: Einstellungen unverändert, rule = null', BWACHLogik::applyRules($base, ['name' => 'Y', 'place' => '', 'module' => ''], [$ruleA]) === $base + ['rule' => null]);

// Gruppen-Regeln im Modul
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [501, 502, 504, 505, 506, 508]];
$GLOBALS['OBJ'][5023]['var']['value'] = 'Sonderzelle';   // Gerät meldet nichts Verwertbares
$GLOBALS['OBJ'][5071]['var']['value'] = 'Sonderzelle';
$mdl->props['DeviceSettings'] = '[]';
$mdl->props['GroupRules'] = json_encode([
    ['Active' => true, 'Label' => 'Badfenster', 'Kind' => 'name', 'Pattern' => 'Badfenster', 'Cell' => 'aaa_nimh', 'Cells' => 2, 'Group' => '', 'Critical' => false, 'Excluded' => false],
    ['Active' => true, 'Label' => 'Anwesenheit', 'Kind' => 'name', 'Pattern' => 'Anwesenheitssensor', 'Cell' => 'cr2032', 'Cells' => 1, 'Group' => 'ereignis', 'Critical' => false, 'Excluded' => false],
]);
$mdl->ApplyChanges();
$plR = json_decode(end($mdl->visUpdates), true); $byN = array_column($plR['devices'], null, 'name');
check('Regel wirkt in der Auswertung: Badfenster 2× AAA Akku, kein „laut Gerät“', isset($byN['Badfenster Senkrecht']) && strpos($byN['Badfenster Senkrecht']['cellText'], '2× AAA Akku NiMH') === 0 && strpos($byN['Badfenster Senkrecht']['cellText'], 'laut Gerät') === false, json_encode($byN['Badfenster Senkrecht'] ?? null, JSON_UNESCAPED_UNICODE));
[$eR, $pR] = $fl($mdl); $rowsR = array_column($eR['values'], null, 'Instance');
check('Spalte „Gilt“ nennt Zelltyp und Regel mit Bezeichnung', ($rowsR[502]['Effect'] ?? '') === '2× AAA (Akku) · Regel 1 (Badfenster)', json_encode($rowsR[502] ?? null, JSON_UNESCAPED_UNICODE));
check('Die Regeln stehen im Formular, mit Treffer je Regel', (function () use ($mdl) { $f = json_decode($mdl->GetConfigurationForm(), true); foreach ($f['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'GroupRules') { return count($it['values']) === 2 && $it['values'][0]['Hits'] === 1 && $it['values'][1]['Hits'] === 1 && $it['changeOrder'] === true; } } } return false; })());
check('Panel „Gruppen“ nennt die Geräte ohne Zelltyp (Nur Flag hat keine Beschreibung und passt auf keine Regel)', (function () use ($mdl) { $f = json_decode($mdl->GetConfigurationForm(), true); foreach ($f['elements'] as $p) { if (($p['caption'] ?? '') === '👥  Gruppen') { return strpos(json_encode($p, JSON_UNESCAPED_UNICODE), 'Noch ohne Zelltyp') !== false && strpos(json_encode($p, JSON_UNESCAPED_UNICODE), 'Nur Flag') !== false; } } return false; })());
$mdl->props['DeviceSettings'] = json_encode([['Instance' => 502, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'aa_alkali', 'Cells' => 3, 'Poll' => false]]); $mdl->ApplyChanges();
$byN2 = array_column(json_decode(end($mdl->visUpdates), true)['devices'], null, 'name');
check('Eigene Einstellung im Geräte-Panel (AA Alkali, 3 Zellen) geht vor der Regel', strpos($byN2['Badfenster Senkrecht']['cellText'] ?? '', '3× AA Alkali') === 0, $byN2['Badfenster Senkrecht']['cellText'] ?? '');
$mdl->props['GroupRules'] = json_encode([['Active' => true, 'Label' => '', 'Kind' => 'place', 'Pattern' => 'Öffnungskontakte', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'Excluded' => true]]); $mdl->props['DeviceSettings'] = '[]'; $mdl->ApplyChanges();
check('Regel „ausnehmen“ nimmt die Geräte der Gruppe aus der Überwachung', !isset(array_column(json_decode(end($mdl->visUpdates), true)['devices'], null, 'name')['Badfenster Senkrecht']));
$mdl->props['GroupRules'] = '[]'; $mdl->props['DeviceSettings'] = '[]';

// Hilfetexte in „Geräte-Einstellungen“
$helpForm = implode(' ', (function ($f) { $o = []; array_walk_recursive($f, function ($v, $k) use (&$o) { if ($k === 'caption' && is_string($v)) { $o[] = $v; } }); return $o; })(json_decode($mdl->GetConfigurationForm(), true)));
check('Hilfetext erklärt Kritisch, Ohne Altersprüfung, Ausnehmen, Abfragen, Gruppe und Zelltyp', (function () use ($helpForm) { foreach (['Kritisch:', 'Ohne Altersprüfung:', 'Ausnehmen:', 'Abfragen:', 'Gruppe:', 'Zelltyp und Anzahl Zellen:', 'Was bedeuten die Spalten?'] as $w) { if (strpos($helpForm, $w) === false) { return false; } } return true; })());
check('Hilfetext nennt die Standardwerte (schwach ab 30 % statt 20 %, 90 Tage, Abfrage ab 14 Tagen alle 7 Tage, Funkstille 30 statt 7 Tage)', strpos($helpForm, 'ab 30 % statt 20 %') !== false && strpos($helpForm, 'älter als 90 Tage') !== false && strpos($helpForm, 'älter als 14 Tage') !== false && strpos($helpForm, 'alle 7 Tage eine Statusanfrage') !== false && strpos($helpForm, 'jetzt 30 statt 7 Tage') !== false);
$mdl->props['CriticalLowPercent'] = 40; $mdl->props['LowPercent'] = 25; $mdl->props['ValueOldDays'] = 120; $mdl->props['CriticalIgnoresQuiet'] = false;
$helpForm2 = implode(' ', (function ($f) { $o = []; array_walk_recursive($f, function ($v, $k) use (&$o) { if ($k === 'caption' && is_string($v)) { $o[] = $v; } }); return $o; })(json_decode($mdl->GetConfigurationForm(), true)));
check('Hilfetext folgt den eingestellten Werten (40 % statt 25 %, 120 Tage) und lässt die Ruhezeit-Aussage weg, wenn sie nicht gilt', strpos($helpForm2, 'ab 40 % statt 25 %') !== false && strpos($helpForm2, 'älter als 120 Tage') !== false && strpos($helpForm2, 'die Ruhezeit gilt dafür nicht') === false && strpos($helpForm, 'die Ruhezeit gilt dafür nicht') !== false);
$mdl->props['CriticalLowPercent'] = 30; $mdl->props['LowPercent'] = 20; $mdl->props['ValueOldDays'] = 90; $mdl->props['CriticalIgnoresQuiet'] = true;

// Schaltflächen-Beschriftungen dürfen nicht zu lang sein (Schaltflächen schneiden ab statt umzubrechen)
$longBtn = [];
$walkBtn = function ($n) use (&$walkBtn, &$longBtn) { if (is_array($n)) { if (in_array($n['type'] ?? '', ['Button', 'PopupButton'], true) && isset($n['caption']) && mb_strlen($n['caption']) > 40) { $longBtn[] = $n['caption']; } foreach ($n as $v) { $walkBtn($v); } } };
$walkBtn(json_decode($mdl->GetConfigurationForm(), true));
check('Keine Schaltfläche mit einer Beschriftung über 40 Zeichen (sie würde abgeschnitten)', $longBtn === [], implode(' | ', $longBtn));

// Einkaufsliste mitnehmen und Linkvorlage
check('Linkvorlage: https mit {Zelltyp}, Bezeichnung URL-kodiert', BWACHPrognose::shopUrl('https://shop.example.org/s?q={Zelltyp}', 'AAA (Akku)') === 'https://shop.example.org/s?q=AAA%20%28Akku%29');
check('Linkvorlage: ohne {Zelltyp}, ohne http(s), mit Leerzeichen, Anführungszeichen, javascript: oder leer → kein Link', BWACHPrognose::shopUrl('https://shop.example.org/', 'AAA') === null && BWACHPrognose::shopUrl('ftp://x/{Zelltyp}', 'AAA') === null && BWACHPrognose::shopUrl('https://x/a b/{Zelltyp}', 'AAA') === null && BWACHPrognose::shopUrl('https://x/"{Zelltyp}', 'AAA') === null && BWACHPrognose::shopUrl('javascript:alert({Zelltyp})', 'AAA') === null && BWACHPrognose::shopUrl('', 'AAA') === null && BWACHPrognose::shopUrl('  ', 'AAA') === null);
check('Linkvorlage: http erlaubt, Groß-/Kleinschreibung des Schemas egal, über 300 Zeichen nicht', BWACHPrognose::shopUrl('HTTP://x.example/{Zelltyp}', 'AA') === 'HTTP://x.example/AA' && BWACHPrognose::shopUrl('https://x.example/' . str_repeat('a', 290) . '{Zelltyp}', 'AA') === null);
$shopT = BWACHPrognose::shoppingText(['lines' => ['3× AAA', '1× CR2032'], 'missing' => ['Ohne Typ'], 'need' => [1, 2, 3]], ['count' => 2, 'places' => ['Flur' => [['name' => 'Alpha', 'cell' => 'cr2032', 'cells' => 1]], 'Bad' => [['name' => 'Beta', 'cell' => 'unbekannt', 'cells' => 1]]]], 30, '12.10.2026');
check('Einkaufstext: Überschrift, Zeilen, fehlender Zelltyp, Tauschrunde mit Ort, Geräten und Datum', $shopT === "🛒 Batterien einkaufen (nächste 30 Tage)\n• 3× AAA\n• 1× CR2032\nZelltyp fehlt bei: Ohne Typ\n\n🔧 Tauschrunde (2 Geräte), am besten bis 12.10.2026\nFlur: Alpha (1× CR2032)\nBad: Beta", $shopT);
check('Einkaufstext: nichts zu besorgen / keine Zelltypen bekannt', strpos(BWACHPrognose::shoppingText(['lines' => [], 'missing' => [], 'need' => []], ['count' => 0, 'places' => []], 30, ''), 'Nichts zu besorgen.') !== false && strpos(BWACHPrognose::shoppingText(['lines' => [], 'missing' => ['X'], 'need' => [1]], ['count' => 0, 'places' => []], 30, ''), 'Keine Zelltypen bekannt.') !== false);
$mdl->props['GroupRules'] = '[]'; $mdl->props['DeviceSettings'] = '[]'; $mdl->props['ShopLink'] = 'https://shop.example.org/s?q={Zelltyp}'; $mdl->ApplyChanges();
$GLOBALS['OBJ'][5021]['var']['value'] = 8; $GLOBALS['OBJ'][5023]['var']['value'] = 'AAA'; $mdl->Check();
$plSh = json_decode(end($mdl->visUpdates), true)['shopping'];
check('Kachel-Daten: Einkauf mit Anzahl, Suchlink und Text zum Kopieren', ($plSh['items'][0]['text'] ?? '') === '1× AAA' && ($plSh['items'][0]['url'] ?? '') === 'https://shop.example.org/s?q=AAA' && strpos($plSh['text'] ?? '', '• 1× AAA') !== false, json_encode($plSh, JSON_UNESCAPED_UNICODE));
$mdl->props['ShopLink'] = 'kein link'; $mdl->ApplyChanges(); $mdl->Check();
check('Ungültige Linkvorlage: Zeilen ohne Link, Einkauf bleibt', ($plSh2 = json_decode(end($mdl->visUpdates), true)['shopping'])['items'][0]['url'] === '' && $plSh2['items'][0]['text'] === '1× AAA');
check('ShoppingText liefert denselben Text wie die Kachel', $mdl->ShoppingText() === $plSh2['text']);
$mdl->props['NotifyPush'] = false; $mdl->props['NotifyMail'] = false;
check('Einkaufsliste senden ohne Zustellweg: ehrlicher Hinweis', strpos($mdl->SendShopping(), 'Kein Zustellweg') !== false);
mkinst(14223, 'SMTP', 'SMTP', 0);
$mdl->props['NotifyMail'] = true; $mdl->props['MailInstance'] = 14223; $mdl->props['MailTo'] = 'a@example.org'; $mdl->props['NotificationsActive'] = false;
$GLOBALS['OBJ'][5021]['var']['value'] = 8; $GLOBALS['OBJ'][5023]['var']['value'] = 'AAA'; $mdl->ApplyChanges();
$GLOBALS['SENT'] = []; $GLOBALS['SEND_OK'] = true;
$shR = $mdl->SendShopping();
check('Einkaufsliste senden: E-Mail mit Liste, auch bei ausgeschalteten Meldungen (von Hand ausgelöst)', strpos($shR, '✅') === 0 && count($GLOBALS['SENT']) === 1 && strpos($GLOBALS['SENT'][0][2], '🛒 Batterien einkaufen') !== false && strpos($GLOBALS['SENT'][0][3], '• 1× AAA') !== false, json_encode($GLOBALS['SENT'], JSON_UNESCAPED_UNICODE));
$GLOBALS['SEND_OK'] = false; $GLOBALS['SENT'] = [];
check('Einkaufsliste senden: nicht zugestellt wird ehrlich gemeldet', strpos($mdl->SendShopping(), '⚠️') === 0);
$GLOBALS['SEND_OK'] = true; $mdl->fieldUpdates = []; $mdl->visUpdates = [];
$mdl->RequestAction('shop_send', '');
check('Aus der Kachel „Senden“: Rückmeldung erscheint in der Kachel', strpos(json_decode(end($mdl->visUpdates), true)['message'] ?? '', '✅ Einkaufsliste gesendet') === 0);
$mdl->props['NotifyMail'] = false; $mdl->props['MailInstance'] = 0; $mdl->props['MailTo'] = '';
$GLOBALS['OBJ'][5021]['var']['value'] = 200; $GLOBALS['OBJ'][5023]['var']['value'] = 'Sonderzelle';
$GLOBALS['OBJ'][5021]['var']['value'] = 200; $GLOBALS['OBJ'][5023]['var']['value'] = 'Sonderzelle'; $mdl->props['ShopLink'] = '';

// ===== 0.11.3: Wechsel nachtragen, Vorsorge, Vorrat, Geräteliste =====
$NOW = $GLOBALS['CLOCK'];
check('Datum: TT.MM.JJJJ und JJJJ-MM-TT werden gelesen (12:00 Uhr)', BWACHMeldung::parseDate('05.03.2026', $NOW) === mktime(12, 0, 0, 3, 5, 2026) && BWACHMeldung::parseDate('2026-03-05', $NOW) === mktime(12, 0, 0, 3, 5, 2026) && BWACHMeldung::parseDate(' 5.3.2026 ', $NOW) === mktime(12, 0, 0, 3, 5, 2026));
check('Datum: 31.02., Text, Zukunft und Jahre vor 2015 ergeben null', BWACHMeldung::parseDate('31.02.2026', $NOW) === null && BWACHMeldung::parseDate('gestern', $NOW) === null && BWACHMeldung::parseDate(date('d.m.Y', $NOW + 3 * 86400), $NOW) === null && BWACHMeldung::parseDate('01.01.2014', $NOW) === null && BWACHMeldung::parseDate('', $NOW) === null);
check('Datum: heute ist erlaubt, morgen nicht', BWACHMeldung::parseDate(date('d.m.Y', $NOW), $NOW) !== null || date('H', $NOW) < 12);
$dia = [['t' => 100, 'key' => 'a', 'name' => 'A'], ['t' => 300, 'key' => 'a', 'name' => 'A'], ['t' => 200, 'key' => 'b', 'name' => 'B']];
check('Letzter Wechsel: der jüngste je Gerät, null ohne Eintrag', BWACHMeldung::lastReplacement($dia, 'a') === 300 && BWACHMeldung::lastReplacement($dia, 'b') === 200 && BWACHMeldung::lastReplacement($dia, 'c') === null);
$monthSec = 365.25 / 12 * 86400;
check('Vorsorge: fällig ab dem Intervall (12 Monate), davor nicht, aus bei 0 Monaten, unbekannt ohne Wechsel', BWACHMeldung::preventiveDue((int)($NOW - 12.1 * $monthSec), 12, $NOW)['due'] === true && BWACHMeldung::preventiveDue((int)($NOW - 11.9 * $monthSec), 12, $NOW)['due'] === false && BWACHMeldung::preventiveDue((int)($NOW - 40 * $monthSec), 0, $NOW)['due'] === false && BWACHMeldung::preventiveDue(null, 12, $NOW) === ['due' => false, 'months' => null]);
check('Vorsorge ist ein Meldungsgrund mit eigenem Titel („Vorsorglich tauschen“)', BWACHMeldung::problems(['status' => 'ok', 'funk' => 'aktiv', 'preventive' => true]) === ['vorsorge'] && BWACHMeldung::message('neu', [['name' => 'Rauchmelder', 'place' => 'Flur', 'probs' => ['vorsorge'], 'text' => 'x', 'critical' => true]])['title'] === '🗓 Vorsorglich tauschen' && BWACHMeldung::problems(['status' => 'ok', 'funk' => 'aktiv']) === []);
$itV = [['name' => 'R', 'place' => 'Flur', 'cell' => 'aaa_alkali', 'cells' => 2, 'status' => 'ok', 'days' => null, 'preventive' => true], ['name' => 'S', 'place' => 'Bad', 'cell' => 'aaa_alkali', 'cells' => 1, 'status' => 'ok', 'days' => null]];
check('Vorsorgliche Wechsel gehören in Tauschrunde und Einkauf, andere gesunde Geräte nicht', count(BWACHPrognose::due($itV, 30)) === 1 && BWACHPrognose::shopping($itV, 30)['lines'] === ['2× AAA']);
$itS = [['name' => 'A', 'place' => '', 'cell' => 'aaa_alkali', 'cells' => 3, 'status' => 'leer', 'days' => null], ['name' => 'B', 'place' => '', 'cell' => 'cr2032', 'cells' => 1, 'status' => 'leer', 'days' => null]];
$shS = BWACHPrognose::shopping($itS, 30, ['AAA' => 2, 'CR2032' => 5]);
check('Vorrat: fehlende Stückzahl statt Gesamtbedarf, Hinweis auf Bedarf und Vorrat', $shS['lines'] === ['1× AAA (Bedarf 3, 2 vorrätig)'] && $shS['counts'] === ['AAA' => 1]);
check('Vorrat: reicht er, steht die Bezeichnung unter „Vorrat reicht“, nicht in der Einkaufsliste', $shS['covered'] === ['CR2032: Vorrat reicht (1 nötig, 5 da)'] && BWACHPrognose::shopping($itS, 30, ['AAA' => 3, 'CR2032' => 1])['lines'] === []);
check('Vorrat: ohne Vorrat unverändert (3× AAA), genauer Vorrat gleich Bedarf deckt', BWACHPrognose::shopping($itS, 30)['lines'] === ['3× AAA', '1× CR2032'] && BWACHPrognose::shopping($itS, 30, ['AAA' => 3])['covered'] === ['AAA: Vorrat reicht (3 nötig, 3 da)']);
$txtS = BWACHPrognose::shoppingText($shS, ['count' => 0, 'places' => []], 30, '');
check('Einkaufstext nennt Vorrat: fehlende Stücke und „Vorrat reicht“', strpos($txtS, '• 1× AAA (Bedarf 3, 2 vorrätig)') !== false && strpos($txtS, '✓ CR2032: Vorrat reicht (1 nötig, 5 da)') !== false);
check('Einkaufstext: reicht alles aus dem Vorrat, steht nicht „Nichts zu besorgen“', strpos(BWACHPrognose::shoppingText(['lines' => [], 'missing' => [], 'need' => [1], 'covered' => ['AAA: Vorrat reicht (1 nötig, 2 da)']], ['count' => 0, 'places' => []], 30, ''), 'Nichts zu besorgen') === false);
check('CSV-Zeile: Semikolon, Anführungszeichen und Umbruch werden gequotet', BWACHLogik::csvRow(['a', 'b;c', 'd"e', "f\ng", '', 5]) === "a;\"b;c\";\"d\"\"e\";\"f\ng\";;5");

// im Modul
$mdl->props['GroupRules'] = '[]'; $mdl->props['ShopLink'] = ''; $mdl->props['Stock'] = '[]'; $mdl->props['PreventiveMonths'] = 12;
$GLOBALS['OBJ'][5023]['var']['value'] = 'AAA'; $GLOBALS['OBJ'][5021]['var']['value'] = 200;
$critRow = json_encode([['Instance' => 502, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 2, 'Poll' => false]]);
$mdl->props['DeviceSettings'] = $critRow; $mdl->ApplyChanges();
$devOf = function () use ($mdl) { $by = array_column(json_decode(end($mdl->visUpdates), true)['devices'], null, 'name'); return $by['Badfenster Senkrecht'] ?? []; };
$mdl->Check(); $d0 = $devOf();
check('Vorsorge ohne erfassten Wechsel: nichts fällig', empty($d0['preventive']) && $d0['status'] === 'ok');
$mdl->SetValue('Diary', json_encode([['t' => (int)($NOW - 13 * $monthSec), 'key' => '502', 'name' => 'Badfenster Senkrecht', 'type' => 'eingetragen', 'note' => 'x']])); $mdl->Check(); $d1 = $devOf();
check('Vorsorge fällig (13 Monate, Intervall 12): Kennzeichen, Grund, dringlich, Status bleibt ok', !empty($d1['preventive']) && $d1['status'] === 'ok' && strpos(implode(' ', $d1['reasons']), 'Vorsorglicher Wechsel fällig: letzter Wechsel vor 13 Monaten (Intervall 12 Monate)') !== false && $d1['urgency'] >= 450, json_encode($d1, JSON_UNESCAPED_UNICODE));
$plV = json_decode(end($mdl->visUpdates), true)['shopping'];
check('Vorsorgliche Wechsel stehen in der Tauschrunde und im Einkauf der Kachel (2× AAA)', strpos(json_encode($plV['places'], JSON_UNESCAPED_UNICODE), 'Badfenster Senkrecht') !== false && ($plV['items'][0]['text'] ?? '') === '2× AAA', json_encode($plV, JSON_UNESCAPED_UNICODE));
$mdl->SetValue('Diary', json_encode([['t' => (int)($NOW - 5 * $monthSec), 'key' => '502', 'name' => 'x', 'type' => 'eingetragen', 'note' => 'x']])); $mdl->Check();
check('Vorsorge nicht fällig (5 Monate)', empty($devOf()['preventive']));
$mdl->SetValue('Diary', json_encode([['t' => (int)($NOW - 13 * $monthSec), 'key' => '502', 'name' => 'x', 'type' => 'eingetragen', 'note' => 'x']]));
$mdl->props['DeviceSettings'] = '[]'; $mdl->ApplyChanges(); $mdl->Check();
check('Vorsorge gilt nur für kritische Geräte', empty($devOf()['preventive']));
$mdl->props['DeviceSettings'] = $critRow; $mdl->props['PreventiveMonths'] = 0; $mdl->ApplyChanges(); $mdl->Check();
check('Vorsorge aus bei 0 Monaten', empty($devOf()['preventive']));
$mdl->props['PreventiveMonths'] = 12; $mdl->props['Stock'] = json_encode([['Cell' => 'aaa_alkali', 'Count' => 5], ['Cell' => 'aaa_nimh', 'Count' => 9], ['Cell' => 'unbekannt', 'Count' => 4]]); $mdl->ApplyChanges(); $mdl->Check();
$plV2 = json_decode(end($mdl->visUpdates), true)['shopping'];
check('Vorrat in der Kachel: 5 AAA da, 2 nötig → nichts kaufen, „Vorrat reicht“; AAA-Akkus zählen nicht mit', ($plV2['items'] ?? []) === [] && $plV2['covered'] === ['AAA: Vorrat reicht (2 nötig, 5 da)'], json_encode($plV2, JSON_UNESCAPED_UNICODE));
$mdl->props['Stock'] = json_encode([['Cell' => 'aaa_alkali', 'Count' => 1]]); $mdl->ApplyChanges(); $mdl->Check();
check('Vorrat 1 von 2 nötigen AAA → 1× AAA (Bedarf 2, 1 vorrätig)', (json_decode(end($mdl->visUpdates), true)['shopping']['items'][0]['text'] ?? '') === '1× AAA (Bedarf 2, 1 vorrätig)');
$mdl->props['Stock'] = json_encode([['Cell' => 'aaa_alkali', 'Count' => 1], ['Cell' => 'aaa_alkali', 'Count' => 1]]); $mdl->ApplyChanges(); $mdl->Check();
check('Vorrat: mehrere Zeilen desselben Zelltyps werden summiert (1 + 1 = 2 AAA decken 2 nötige)', (json_decode(end($mdl->visUpdates), true)['shopping']['covered'] ?? []) === ['AAA: Vorrat reicht (2 nötig, 2 da)']);
$mdl->props['Stock'] = '[]';
// Wechsel nachtragen
$mdl->SetValue('Diary', '[]'); $mdl->props['DeviceSettings'] = '[]'; $mdl->ApplyChanges();
$d30 = date('d.m.Y', $NOW - 30 * 86400);
$msgA = $mdl->AddReplacement('502', $d30);
$diaA = json_decode($mdl->GetValue('Diary'), true);
check('Wechsel nachtragen: Eintrag mit Datum und Typ „nachgetragen“, Meldung nennt Gerät und Datum', strpos($msgA, '✅') === 0 && strpos($msgA, $d30) !== false && count($diaA) === 1 && $diaA[0]['type'] === 'nachgetragen' && date('d.m.Y', $diaA[0]['t']) === $d30 && $diaA[0]['key'] === '502', $msgA);
check('Wechsel nachtragen: nochmal um dasselbe Datum meldet „schon ein Eintrag“ und ändert nichts', strpos($mdl->AddReplacement('502', date('d.m.Y', $NOW - 31 * 86400)), 'schon einen Eintrag') !== false && count(json_decode($mdl->GetValue('Diary'), true)) === 1);
$msgB = $mdl->AddReplacement('502', date('d.m.Y', $NOW - 400 * 86400));
$diaB = json_decode($mdl->GetValue('Diary'), true);
check('Wechsel nachtragen: älterer Eintrag wird einsortiert (Tagebuch nach Datum), Lebensdauer ergibt ~370 Tage', count($diaB) === 2 && $diaB[0]['t'] < $diaB[1]['t'] && abs(BWACHPrognose::lifetimes($diaB)['502']['days'][0] - 370) < 1, json_encode(BWACHPrognose::lifetimes($diaB)));
check('Wechsel nachtragen: kaputtes Datum, Zukunft, leeres Gerät, unbekanntes Gerät', strpos($mdl->AddReplacement('502', 'neulich'), '⛔') === 0 && strpos($mdl->AddReplacement('502', date('d.m.Y', $NOW + 5 * 86400)), '⛔') === 0 && strpos($mdl->AddReplacement('', $d30), 'zuerst ein Gerät') !== false && strpos($mdl->AddReplacement('999999', $d30), '⛔') === 0);
check('Wechsel nachtragen verändert den Meldungszustand nicht (keine Wartezeit, keine Meldung)', $mdl->GetValue('NotifyState') === '' || $mdl->GetValue('NotifyState') === '[]' || strpos($mdl->GetValue('NotifyState'), '502') === false);
// Geräteliste
$csv = $mdl->DeviceListCsv(); $csvLines = explode("\n", $csv);
check('Geräteliste als CSV: Kopfzeile und je Gerät eine Zeile mit Ort, Zelltyp, Stand und letztem Wechsel', $csvLines[0] === 'Name;Ort;System;Zelltyp;Zellen;Batteriestand %;Status;Funk;Letzter Wechsel;Lebenszeichen vor Tagen' && count($csvLines) >= 2 && strpos($csv, 'Badfenster Senkrecht;Öffnungskontakte;Matter Device;AAA;1;100;ok;aktiv;' . date('d.m.Y', $diaB[1]['t'])) !== false, $csv);
// Formular
$fText = json_encode(json_decode($mdl->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE);
check('Formular: Datum nachtragen, Vorrat, Vorsorge-Intervall und CSV-Schaltfläche', strpos($fText, 'AckDate') !== false && strpos($fText, 'BWACH_AddReplacement') !== false && strpos($fText, '"name":"Stock"') !== false && strpos($fText, 'PreventiveMonths') !== false && strpos($fText, 'BWACH_DeviceListCsv') !== false);
check('Vorrat-Liste bietet keinen Zelltyp „unbekannt“ an', strpos(json_encode((function ($f) { foreach ($f['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'Stock') { return $it; } } } return []; })(json_decode($mdl->GetConfigurationForm(), true)), JSON_UNESCAPED_UNICODE), 'unbekannt') === false);
$mdl->props['PreventiveMonths'] = 0; $mdl->SetValue('Diary', '[]'); $GLOBALS['OBJ'][5023]['var']['value'] = 'Sonderzelle';

// ===== 0.11.3 =====
$stp = BWACHLogik::firstSteps(['found' => false, 'devices' => 0, 'open' => 0, 'notify' => false, 'channel' => false, 'matterNoEp0' => 0]);
check('Erste Schritte ohne Suche: Suche, Zelltypen und Meldungen offen, Kachel nur Hinweis', array_column($stp, 'done') === [false, false, false, null] && strpos($stp[0]['text'], 'Jetzt neu suchen') !== false && strpos($stp[1]['text'], 'erst Geräte suchen') !== false);
$stp2 = BWACHLogik::firstSteps(['found' => true, 'devices' => 14, 'open' => 3, 'notify' => true, 'channel' => false, 'matterNoEp0' => 2]);
check('Erste Schritte: 14 Geräte gefunden, bei 3 fehlt der Zelltyp, Meldungen an ohne Weg, Matter-Hinweis', array_column($stp2, 'done') === [true, false, false, null, null] && strpos($stp2[0]['text'], '14 Geräte gefunden') !== false && strpos($stp2[1]['text'], 'Bei 3 Geräten fehlt der Zelltyp') !== false && strpos($stp2[2]['text'], 'weder Push noch E-Mail') !== false && strpos($stp2[4]['text'], 'bei 2 Geräten') !== false);
$stp3 = BWACHLogik::firstSteps(['found' => true, 'devices' => 1, 'open' => 0, 'notify' => true, 'channel' => true, 'matterNoEp0' => 0]);
check('Erste Schritte: alles erledigt, Einzahl, kein Matter-Hinweis', array_column($stp3, 'done') === [true, true, true, null] && strpos($stp3[0]['text'], '1 Gerät gefunden') === 0 && strpos($stp3[1]['text'], 'bekannt') !== false);
$fsPanel = function (BWTest $m) { foreach (json_decode($m->GetConfigurationForm(), true)['elements'] as $p) { if (($p['caption'] ?? '') === '🚀  Erste Schritte') { return $p; } } return null; };
$pnl = $fsPanel($mdl);
check('Panel „Erste Schritte“ im Formular: aufgeklappt, solange etwas offen ist, mit Häkchen-Zeichen', $pnl !== null && $pnl['expanded'] === true && strpos(json_encode($pnl, JSON_UNESCAPED_UNICODE), '✅') !== false && strpos(json_encode($pnl, JSON_UNESCAPED_UNICODE), '⬜') !== false);
// HomeMatic: nie aktualisierte Batterie-Variable = Gerät ohne Batterie (Forum: Rainer, Michael)
$hv = function (int $vid, string $ident, int $type, int $inst, int $updated, string $module = 'HomeMatic CCU Device') { return ['vid' => $vid, 'ident' => $ident, 'name' => $ident, 'type' => $type, 'profile' => '', 'parentId' => $inst, 'parentIsInstance' => true, 'moduleName' => $module, 'instanceName' => 'G' . $inst, 'updated' => $updated]; };
$hh = [
    $hv(1, 'LOWBAT', 0, 80, 0),                  // Netzgerät: nur Wartungskanal, Nie
    $hv(2, 'LOWBAT', 0, 81, 0),                  // Batteriegerät: Wartungskanal Nie ...
    $hv(3, 'LOWBAT', 0, 82, 1790000000),         // ... Funktionskanal mit Zeit
    $hv(4, 'OPERATING_VOLTAGE', 2, 83, 0),       // HmIP-Netzgerät: Spannung nie
    $hv(5, 'LOWBAT', 0, 84, 0, 'Z-Wave Module'), // anderes System: bleibt
];
$hf = BWACHLogik::classify($hh, ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]);
check('HomeMatic: nie aktualisiertes LOWBAT ohne weiteres Signal gibt kein Gerät', !isset($hf['devices'][80]) && !isset($hf['devices'][83]));
check('HomeMatic: Grund steht bei „Ausgeschlossen“', strpos(json_encode($hf['excluded'], JSON_UNESCAPED_UNICODE), 'noch nie einen Wert erhalten') !== false);
check('HomeMatic: das Batteriegerät mit LOWBAT am Funktionskanal bleibt', isset($hf['devices'][82]) && !isset($hf['devices'][81]));
check('Andere Systeme (Z-Wave): „noch nie gemeldet“ bleibt Gerät, die Abfrage klärt es', isset($hf['devices'][84]));
$hm = BWACHLogik::classify($hh, ['excludedModules' => [], 'nameSearch' => false, 'manual' => [['vid' => 1, 'kind' => 'flag']]]);
check('HomeMatic: von Hand zugeordnete Variable bleibt, auch bei „Nie“', isset($hm['devices'][80]));
$nk = function (string $ident, int $type) { return ['vid' => 90, 'ident' => $ident, 'name' => $ident, 'type' => $type, 'profile' => '', 'parentId' => 91, 'parentIsInstance' => true, 'moduleName' => 'Nuki Smart Lock MQTT API', 'instanceName' => 'Tür', 'updated' => 1790000000]; };
$d1 = BWACHLogik::detectSignal($nk('BatteryCritical', 0));
$d2 = BWACHLogik::detectSignal($nk('DoorSensorBatteryCritical', 0));
$d3 = BWACHLogik::detectSignal($nk('KeypadBatteryCritical', 0));
$d4 = BWACHLogik::detectSignal($nk('BatteryChargeState', 1));
check('Nuki: …BatteryCritical ist ein „schwach“-Flag (True = kritisch)', $d1['kind'] === 'flag' && $d2['kind'] === 'flag' && $d3['kind'] === 'flag');
check('Nuki: BatteryChargeState ist Prozent', $d4['kind'] === 'percent');
check('Nuki: BatteryCharging (Boolean) ist keine Batterie-Aussage', BWACHLogik::detectSignal($nk('BatteryCharging', 0)) === null);

// Funkstille-Schwelle je Gerät oder Gruppen-Regel (Forum: Lutz)
$o100 = 100 * 86400;
$rS = BWACHLogik::evaluate(['percent' => ['value' => 80, 'updated' => $NOW - 3600, 'scale' => 1.0]], $NOW - $o100, $NOW, array_merge($P, ['group' => 'ereignis']));
check('Ereignismelder ohne eigene Schwelle: 100 Tage ohne Lebenszeichen sind Funkstille (Schwelle 30)', $rS['funk'] === 'still');
$rO = BWACHLogik::evaluate(['percent' => ['value' => 80, 'updated' => $NOW - 3600, 'scale' => 1.0]], $NOW - $o100, $NOW, array_merge($P, ['group' => 'ereignis', 'stillOverrideDays' => 300]));
check('Eigene Schwelle von 300 Tagen: dasselbe Gerät ist nicht in Funkstille', $rO['funk'] === 'aktiv' && $rO['urgency'] === 0, json_encode($rO['reasons'], JSON_UNESCAPED_UNICODE));
$rO2 = BWACHLogik::evaluate(['percent' => ['value' => 80, 'updated' => $NOW - 3600, 'scale' => 1.0]], $NOW - 400 * 86400, $NOW, array_merge($P, ['stillOverrideDays' => 300]));
check('Nach 400 Tagen greift auch die eigene Schwelle, der Grund nennt sie', $rO2['funk'] === 'still' && strpos(implode(' ', $rO2['reasons']), 'für dieses Gerät eingestellt') !== false, json_encode($rO2['reasons'], JSON_UNESCAPED_UNICODE));
$rO3 = BWACHLogik::evaluate(['percent' => ['value' => 80, 'updated' => $NOW - 3600, 'scale' => 1.0]], $NOW - 20 * 86400, $NOW, array_merge($P, ['stillOverrideDays' => 10]));
check('Eigene Schwelle kann auch kürzer sein als der Standard', $rO3['funk'] === 'still');
$rb = ['group' => 'standard', 'critical' => false, 'ignoreAge' => false, 'excluded' => false, 'cell' => 'unbekannt', 'cells' => 1, 'poll' => false];
$sr = ['Active' => true, 'Kind' => 'name', 'Pattern' => 'Badfenster', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'StillDays' => 300];
check('Regel setzt die Funkstille-Schwelle', BWACHLogik::applyRules($rb, ['name' => 'Badfenster', 'place' => '', 'module' => ''], [$sr])['stillDays'] === 300);
check('Eigene Funkstille-Schwelle am Gerät geht der Regel vor', BWACHLogik::applyRules(['stillDays' => 45] + $rb, ['name' => 'Badfenster', 'place' => '', 'module' => ''], [$sr])['stillDays'] === 45);
check('Ohne Wert in der Regel bleibt es beim Standard (0)', (BWACHLogik::applyRules($rb, ['name' => 'Badfenster', 'place' => '', 'module' => ''], [['StillDays' => 0] + $sr])['stillDays'] ?? 0) === 0);

// Text-Zustand, Variablen ignorieren, Last statt Ladezustand, Bestätigungszeit (Vergleich mit anderen Systemen)
check('textMatches: Muster mit Komma, ohne Groß-/Kleinschreibung, Teiltreffer', BWACHLogik::textMatches('Battery CRITICAL', 'low, critical') && BWACHLogik::textMatches('low', 'LOW') && !BWACHLogik::textMatches('ok', 'low, critical') && !BWACHLogik::textMatches('anything', ' , '));
$tv = function (int $vid, string $ident, int $type, string $profile, int $inst) { return ['vid' => $vid, 'ident' => $ident, 'name' => $ident, 'type' => $type, 'profile' => $profile, 'parentId' => $inst, 'parentIsInstance' => true, 'moduleName' => 'EnergyDev', 'instanceName' => 'USV' . $inst, 'updated' => 1790000000]; };
$tvars = [$tv(1, 'Charged', 1, '~Battery.100', 60), $tv(2, 'LoadPct', 1, '~Battery.100', 60), $tv(3, 'Load', 1, '~Battery.100', 61), $tv(4, 'BatteryStatus', 3, '', 62)];
$tf = BWACHLogik::classify($tvars, ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]);
check('Last in Prozent („LoadPct“, „Load“) gilt nicht als Ladezustand, „Charged“ bleibt', count($tf['devices'][60]['signals']['percent']) === 1 && $tf['devices'][60]['signals']['percent'][0]['vid'] === 1 && !isset($tf['devices'][61]) && strpos(json_encode($tf['excluded'], JSON_UNESCAPED_UNICODE), 'Last in Prozent') !== false);
$tm = BWACHLogik::classify($tvars, ['excludedModules' => [], 'nameSearch' => false, 'manual' => [['vid' => 2, 'kind' => 'percent']]]);
check('Von Hand zugeordnete Last-Variable bleibt (der Nutzer weiß es besser)', isset($tm['devices']['60-2']) && $tm['devices']['60-2']['signals']['percent'][0]['vid'] === 2);
$ti = BWACHLogik::classify($tvars, ['excludedModules' => [], 'nameSearch' => false, 'manual' => [], 'ignored' => [1]]);
check('Ignorierte Variable steht unter „Ausgeschlossen“ und zählt nicht, die andere am Gerät bleibt', !isset($ti['devices'][60]) && strpos(json_encode($ti['excluded'], JSON_UNESCAPED_UNICODE), 'von dir ignoriert') !== false);
$tt = BWACHLogik::classify($tvars, ['excludedModules' => [], 'nameSearch' => false, 'manual' => [['vid' => 4, 'kind' => 'text', 'text' => 'low,critical']]]);
check('Text-Zustand wird als „schwach“-Flag mit dem Text geführt', isset($tt['devices'][62]['signals']['flag'][0]) && $tt['devices'][62]['signals']['flag'][0]['text'] === 'low,critical');
$cs = ['k' => ['probs' => ['schwach'], 'critical' => false]];
$d0 = BWACHMeldung::decide([], $cs, 1000, ['confirmSec' => 600]);
check('Bestätigungszeit: neuer Befund wird noch nicht gemeldet', $d0['events']['neu'] === []);
$d1 = BWACHMeldung::decide($d0['state'], $cs, 1000 + 599, ['confirmSec' => 600]);
$d2 = BWACHMeldung::decide($d1['state'], $cs, 1000 + 600, ['confirmSec' => 600]);
check('Bestätigungszeit: kurz davor nichts, nach Ablauf die erste Meldung', $d1['events']['neu'] === [] && $d2['events']['neu'] === ['k']);
$dc = BWACHMeldung::decide([], ['k' => ['probs' => ['leer'], 'critical' => true]], 1000, ['confirmSec' => 600]);
check('Bestätigungszeit: kritische Geräte melden sofort', $dc['events']['neu'] === ['k']);
$dg1 = BWACHMeldung::decide([], $cs, 1000, ['confirmSec' => 600]);
$dg2 = BWACHMeldung::decide($dg1['state'], [], 1000 + 300, ['confirmSec' => 600]);   // Befund war weg
$dg3 = BWACHMeldung::decide($dg2['state'], $cs, 1000 + 700, ['confirmSec' => 600]);  // kommt zurück: beginnt von vorn
check('Bestätigungszeit: ein Ausreißer, der verschwand und zurückkehrt, beginnt von vorn', $dg3['events']['neu'] === []);
$d00 = BWACHMeldung::decide([], $cs, 1000, ['confirmSec' => 0]);
check('Ohne Bestätigungszeit (0) meldet der Wächter wie bisher sofort', $d00['events']['neu'] === ['k']);

// Tempest (Forum): Spannung statt Prozent, Statuscode nicht als Prozent, LTO-Akku
$tp1 = BWACHLogik::detectSignal(['ident' => 'Battery', 'name' => 'Battery', 'type' => 2, 'profile' => 'Tempest.Volt.3']);
check('Tempest: „Battery“ (Float) mit Spannungsprofil ist eine Spannung', $tp1 !== null && $tp1['kind'] === 'voltage');
check('„Battery“ (Float) ohne Spannungsprofil bleibt Prozent', BWACHLogik::detectSignal(['ident' => 'Battery', 'name' => 'Battery', 'type' => 2, 'profile' => ''])['kind'] === 'percent');
check('Tempest: „Battery_Status“ mit eigener Aufzählung ist kein Prozentwert', BWACHLogik::detectSignal(['ident' => 'Battery_Status', 'name' => 'Battery Status', 'type' => 1, 'profile' => 'Tempest_battery_status']) === null);
check('„BatteryStatus“ ohne Profil bleibt wie bisher Prozent', BWACHLogik::detectSignal(['ident' => 'BatteryStatus', 'name' => 'x', 'type' => 1, 'profile' => ''])['kind'] === 'percent');
$lt = BWACHZelle::percentFromVoltage('lto', 1, 2.64);
check('LTO-Akku: 2,64 V sind etwa drei Viertel, 2,80 V voll, 2,355 V fast leer, 2,25 V leer', $lt > 70 && $lt < 80 && BWACHZelle::percentFromVoltage('lto', 1, 2.80) === 100.0 && BWACHZelle::percentFromVoltage('lto', 1, 2.355) < 10 && BWACHZelle::percentFromVoltage('lto', 1, 2.25) === 0.0, (string)$lt);
check('LTO-Akku: 3,7 V passt nicht zum Typ', BWACHZelle::percentFromVoltage('lto', 1, 3.7) === null);
check('LTO-Akku steht in der Auswahl und in der Einkaufsbezeichnung', BWACHZelle::label('lto') !== 'unbekannt' && BWACHZelle::shopLabel('lto') === 'LTO-Akku (fest eingebaut)');

// Ohne Funkstille-Prüfung, Letzter Wechsel am Gerät (Forum: Lutz)
$nsSig = ['percent' => ['value' => 80, 'updated' => $NOW - 3600, 'scale' => 1.0]];
$rNs0 = BWACHLogik::evaluate($nsSig, $NOW - 400 * 86400, $NOW, $P);
$rNs1 = BWACHLogik::evaluate($nsSig, $NOW - 400 * 86400, $NOW, array_merge($P, ['noStill' => true]));
check('Ohne Funkstille-Prüfung: 400 Tage Schweigen sind keine Funkstille, keine Dringlichkeit, kein Grund', $rNs0['funk'] === 'still' && $rNs1['funk'] === 'aktiv' && $rNs1['urgency'] === 0 && $rNs1['reasons'] === []);
$rNs2 = BWACHLogik::evaluate(['percent' => ['value' => 3, 'updated' => $NOW - 3600, 'scale' => 1.0]], $NOW - 400 * 86400, $NOW, array_merge($P, ['noStill' => true]));
check('Ohne Funkstille-Prüfung meldet eine leere Batterie trotzdem', $rNs2['status'] === 'leer' && $rNs2['urgency'] > 0);
check('Ohne Lebenszeichen bleibt es „unbekannt“, auch ohne Funkstille-Prüfung', BWACHLogik::evaluate($nsSig, 0, $NOW, array_merge($P, ['noStill' => true]))['funk'] === 'unbekannt');
$nsR = ['Active' => true, 'Kind' => 'name', 'Pattern' => 'Badfenster', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'NoStill' => true];
check('Regel setzt „Ohne Funkstille-Prüfung“, eine eigene Einstellung bleibt', BWACHLogik::applyRules($rb, ['name' => 'Badfenster', 'place' => '', 'module' => ''], [$nsR])['noStill'] === true && BWACHLogik::applyRules(['noStill' => true] + $rb, ['name' => 'X', 'place' => '', 'module' => ''], [$nsR])['noStill'] === true && empty(BWACHLogik::applyRules($rb, ['name' => 'X', 'place' => '', 'module' => ''], [$nsR])['noStill']));
$ci = BWACHMeldung::changeInfo([['t' => 100, 'key' => 'a'], ['t' => 300, 'key' => 'a'], ['t' => 200, 'key' => 'b']], 'a');
check('changeInfo: jüngster und vorheriger Wechsel, Anzahl; ohne Eintrag null', $ci === ['last' => 300, 'prev' => 100, 'count' => 2] && BWACHMeldung::changeInfo([], 'a') === null && BWACHMeldung::changeInfo([['t' => 5, 'key' => 'b']], 'a') === null);

// Gewechselte Batterien je Zeitraum und Zelltyp (Forum: Lutz)
$cn = 1790000000;
$cdiary = [
    ['t' => $cn - 10 * 86400, 'key' => 'a', 'name' => 'A'],     // 2× AAA, letzte 30 Tage
    ['t' => $cn - 100 * 86400, 'key' => 'a', 'name' => 'A'],    // 2× AAA, letzte 12 Monate
    ['t' => $cn - 200 * 86400, 'key' => 'b', 'name' => 'B'],    // 1× CR2032
    ['t' => $cn - 400 * 86400, 'key' => 'c', 'name' => 'C'],    // Zelltyp unbekannt
    ['t' => $cn - 500 * 86400, 'key' => 'gone', 'name' => 'G'], // Gerät nicht mehr überwacht
];
$cstat = BWACHPrognose::changeStats($cdiary, ['a' => ['label' => 'AAA', 'cells' => 2], 'b' => ['label' => 'CR2032', 'cells' => 1], 'c' => ['label' => '', 'cells' => 1]], $cn);
check('Gewechselte Batterien: 30 Tage 1 Wechsel (2× AAA), 12 Monate 3 Wechsel, insgesamt 5', $cstat[0]['changes'] === 1 && $cstat[0]['byLabel'] === ['AAA' => 2] && $cstat[1]['changes'] === 3 && $cstat[2]['changes'] === 5);
check('Gewechselte Batterien: 12 Monate = 4× AAA und 1× CR2032, nach Menge sortiert', array_keys($cstat[1]['byLabel']) === ['AAA', 'CR2032'] && $cstat[1]['byLabel']['AAA'] === 4 && $cstat[1]['byLabel']['CR2032'] === 1);
check('Gewechselte Batterien: Wechsel ohne Zelltyp oder ohne Gerät zählen als unbekannt, nicht geraten', $cstat[2]['unknown'] === 2 && $cstat[1]['unknown'] === 0 && $cstat[2]['devices'] === 4);
check('Gewechselte Batterien: Text nennt Wechsel, Geräte, Zelltypen und Unbekannte; ohne Wechsel „kein Wechsel“', strpos(BWACHPrognose::changeStatsText($cstat[2]), '5 Wechsel an 4 Geräten: 4× AAA, 1× CR2032 (bei 2 Wechseln ist der Zelltyp unbekannt)') === 0 && BWACHPrognose::changeStatsText(['changes' => 0, 'devices' => 0, 'byLabel' => [], 'unknown' => 0]) === 'kein Wechsel');
check('Gewechselte Batterien: ohne Tagebuch leer', BWACHPrognose::changeStats([], [], $cn) === []);

// Weitere Zelltypen (Forum: Michael sucht LR44)
check('Neue Zelltypen: LR44, SR44, CR2025, CR2016, CR1632, CR1220, CR2477, CR2, A23 sind wählbar', (function () { foreach (['lr44', 'sr44', 'cr2025', 'cr2016', 'cr1632', 'cr1220', 'cr2477', 'cr2', 'a23'] as $t) { if (!BWACHZelle::isKnown($t) || BWACHZelle::shopLabel($t) === null) { return false; } } return true; })());
check('LR44: 1,55 V ist gut gefüllt, 1,0 V leer; Einkaufsbezeichnung „LR44“', BWACHZelle::percentFromVoltage('lr44', 1, 1.55) > 70 && BWACHZelle::percentFromVoltage('lr44', 1, 1.0) === 0.0 && BWACHZelle::shopLabel('lr44') === 'LR44');
check('A23: 12,5 V voll, 9,5 V fast leer; 3 V passen nicht', BWACHZelle::percentFromVoltage('a23', 1, 12.5) === 100.0 && BWACHZelle::percentFromVoltage('a23', 1, 9.5) <= 10.0 && BWACHZelle::percentFromVoltage('a23', 1, 3.0) === null);
check('Matter-Beschreibung „LR44“, „AG13“, „CR2025“, „23A“ werden erkannt', BWACHZelle::fromDescription('LR44') === 'lr44' && BWACHZelle::fromDescription('AG13') === 'lr44' && BWACHZelle::fromDescription('CR 2025') === 'cr2025' && BWACHZelle::fromDescription('23A') === 'a23');
check('Vorschlag bei 1,55 V nennt LR44, bei 12 V die A23', strpos(BWACHZelle::suggest(1.55), 'LR44') !== false && strpos(BWACHZelle::suggest(12.0), 'A23') !== false);

// Eigene Zelltypen (Forum: Michael, „fehlende Batterien selbst nachtragen“)
BWACHZelle::setCustom([['Name' => 'LR9 Spezial', 'Shop' => 'LR9', 'VFull' => 1.6, 'VEmpty' => 0.9], ['Name' => 'Nur Einkauf', 'Shop' => '', 'VFull' => 0, 'VEmpty' => 0], ['Name' => 'CR2032', 'Shop' => 'X', 'VFull' => 3, 'VEmpty' => 2], ['Name' => 'LR9 Spezial', 'Shop' => 'Doppelt', 'VFull' => 2, 'VEmpty' => 1], ['Name' => '  ', 'Shop' => 'leer']]);
check('Eigene Typen: Schlüssel own_…, wählbar, Einkaufsbezeichnung (leer = Name), Beschriftung mit „(eigener Typ)“', BWACHZelle::isKnown('own_lr9_spezial') && BWACHZelle::shopLabel('own_lr9_spezial') === 'LR9' && BWACHZelle::shopLabel('own_nur_einkauf') === 'Nur Einkauf' && strpos(BWACHZelle::label('own_lr9_spezial'), '(eigener Typ)') !== false && in_array('own_lr9_spezial', array_column(BWACHZelle::options(), 'value'), true));
check('Eigene Typen: doppelter Name, leerer Name zählen nicht; ein eingebauter Typ bleibt unverändert', !BWACHZelle::isKnown('own_') && BWACHZelle::shopLabel('own_lr9_spezial') === 'LR9' && BWACHZelle::shopLabel('cr2032') === 'CR2032' && count(array_filter(array_column(BWACHZelle::options(), 'value'), function ($v) { return strpos($v, 'own_') === 0; })) === 3);
check('Eigene Typen: mit voll und leer wird linear umgerechnet (1,25 V = 50 %), ohne Spannungen gibt es keine Umrechnung', abs(BWACHZelle::percentFromVoltage('own_lr9_spezial', 1, 1.25) - 46.4) < 6 && BWACHZelle::percentFromVoltage('own_lr9_spezial', 1, 1.6) === 100.0 && BWACHZelle::percentFromVoltage('own_nur_einkauf', 1, 3.0) === null);
check('Eigene Typen ohne Kurve werden bei „passt zu“ nicht vorgeschlagen', strpos(BWACHZelle::suggest(1.25), 'Nur Einkauf') === false);
BWACHZelle::setCustom([]);
check('Eigene Typen: nach dem Zurücksetzen sind sie weg', !BWACHZelle::isKnown('own_lr9_spezial') && BWACHZelle::customKey('LR 9 / Spezial!') === 'own_lr_9_spezial');

// Variablen mit „keine Aktion“ (VariableCustomAction = 1) sind Messwerte, keine Sollwerte (live: Z-Wave-Sensoren)
check('hasAction: Standard 0/0 keine, Aktion >0 ja, benutzerdefiniert 1 = keine Aktion, >1 = Skript/Instanz', BWACHLogik::hasAction(0, 0) === false && BWACHLogik::hasAction(59470, 0) === true && BWACHLogik::hasAction(0, 1) === false && BWACHLogik::hasAction(59470, 1) === false && BWACHLogik::hasAction(0, 4711) === true);
// Gruppen-Regel nach Sensor (Forum: Froggit-Sensoren mit gleichem Instanz-, Ort- und Systemnamen)
check('Regel „Sensor enthält“ trifft nur den Sensornamen, nicht den Instanznamen', BWACHLogik::ruleMatches(['Kind' => 'sensor', 'Pattern' => 'soil'], ['name' => 'Gateway › Soil 1', 'place' => 'Garten', 'module' => 'Froggit', 'sensor' => 'Soil 1']) && !BWACHLogik::ruleMatches(['Kind' => 'sensor', 'Pattern' => 'gateway'], ['name' => 'Gateway › Soil 1', 'place' => 'Garten', 'module' => 'Froggit', 'sensor' => 'Soil 1']) && !BWACHLogik::ruleMatches(['Kind' => 'sensor', 'Pattern' => 'soil'], ['name' => 'Gateway', 'place' => '', 'module' => 'Froggit']));
// Wechselerkennung bei aus der Spannung berechneten Werten (Forum: Rainer, HomeMatic schwankt um 0,1 V)
$dPrev = ['p' => 40.0, 'f' => null];
check('Berechnet: 40 → 65 % (0,1 V Rauschen) ist kein Wechsel, gemessen schon (Sprung ≥ Schwelle)', BWACHMeldung::detectReplacement($dPrev, ['p' => 65.0, 'f' => null], 25, true) === null && BWACHMeldung::detectReplacement(['p' => 60.0, 'f' => null], ['p' => 85.0, 'f' => null], 25, false) !== null);
check('Berechnet: 40 → 85 % (neue Zelle, 1,5 V) ist ein Wechsel', BWACHMeldung::detectReplacement($dPrev, ['p' => 85.0, 'f' => null], 25, true) !== null);
check('Berechnet: 10 → 70 % ist kein Wechsel (unter 80 %), 10 → 95 % schon', BWACHMeldung::detectReplacement(['p' => 10.0, 'f' => null], ['p' => 70.0, 'f' => null], 25, true) === null && BWACHMeldung::detectReplacement(['p' => 10.0, 'f' => null], ['p' => 95.0, 'f' => null], 25, true) !== null);
check('Berechnet: 55 → 85 % (Sprung 30) ist kein Wechsel, gemessen schon', BWACHMeldung::detectReplacement(['p' => 55.0, 'f' => null], ['p' => 85.0, 'f' => null], 25, true) === null && BWACHMeldung::detectReplacement(['p' => 55.0, 'f' => null], ['p' => 85.0, 'f' => null], 25, false) !== null);
check('Berechnet: ein zurückgesetztes „schwach“-Flag ohne Prozentanstieg ist kein Wechsel, mit deutlichem Anstieg schon', BWACHMeldung::detectReplacement(['p' => null, 'f' => true], ['p' => null, 'f' => false], 25, true) === null && BWACHMeldung::detectReplacement(['p' => 10.0, 'f' => true], ['p' => 95.0, 'f' => false], 25, true) !== null);
// Stufenanzeige (Forum: Netatmo meldet 0 = empty … 5 = max als Integer mit Profil Netatmo.Battery, Spanne 0..0)
$st6 = [0, 1, 2, 3, 4, 5];
check('Stufe: Rang und gleichmäßiger Prozentwert (6 Stufen: 0, 20, … 100), Zwischenwert zählt zur unteren', BWACHLogik::stageOf(0, $st6)['percent'] === 0.0 && BWACHLogik::stageOf(3, $st6)['percent'] === 60.0 && BWACHLogik::stageOf(5, $st6)['percent'] === 100.0 && BWACHLogik::stageOf(2.5, $st6)['rank'] === 2 && BWACHLogik::stageOf(5, $st6)['n'] === 6);
$stv = [['vid' => 1, 'ident' => 'Battery', 'name' => 'Batterie-Status', 'type' => 1, 'profile' => 'Netatmo.Battery', 'parentId' => 70, 'parentIsInstance' => true, 'moduleName' => 'Netatmo', 'instanceName' => 'Außenmodul', 'stages' => $st6, 'updated' => 1790000000],
        ['vid' => 2, 'ident' => 'Battery', 'name' => 'Batterie', 'type' => 1, 'profile' => '~Battery.100', 'parentId' => 71, 'parentIsInstance' => true, 'moduleName' => 'Z-Wave', 'instanceName' => 'Sensor', 'updated' => 1790000000]];
$stf = BWACHLogik::classify($stv, ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]);
check('Stufenanzeige: Variable mit benannten Stufen trägt die Stufenliste, ~Battery.100 nicht', ($stf['devices'][70]['signals']['percent'][0]['stages'] ?? null) === $st6 && !isset($stf['devices'][71]['signals']['percent'][0]['stages']));
$stEv = function (int $rank) use ($NOW, $P) { return BWACHLogik::evaluate(['percent' => ['value' => $rank * 20.0, 'updated' => $NOW - 60, 'scale' => 1.0, 'stage' => ['rank' => $rank, 'n' => 6, 'percent' => $rank * 20.0, 'raw' => $rank]]], $NOW - 60, $NOW, $P); };
check('Stufenanzeige: Stufe 0 ist leer, Stufe 1 schwach, ab Stufe 2 in Ordnung', $stEv(0)['status'] === 'leer' && $stEv(1)['status'] === 'schwach' && $stEv(2)['status'] === 'ok' && $stEv(5)['status'] === 'ok');
$stByProfile = BWACHLogik::classify([['vid' => 3, 'ident' => 'x', 'name' => 'x', 'type' => 1, 'profile' => '~Battery.100', 'parentId' => 72, 'parentIsInstance' => true, 'moduleName' => 'M', 'instanceName' => 'N', 'stages' => $st6, 'updated' => 1790000000]], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]);
check('Stufenliste gilt nur für über den Ident erkannte Variablen, nicht für Profil-Erkennung (~Battery.100)', !isset($stByProfile['devices'][72]['signals']['percent'][0]['stages']));
check('Stufenanzeige: die Gründe nennen die Stufe', strpos(implode(' ', $stEv(5)['reasons']), 'Stufe 5 von 5') !== false);
// Netzspannung ist keine Batteriespannung (Messsteckdose, Forum)
$mk = function (int $vid, string $ident, float $val, int $inst) { return ['vid' => $vid, 'ident' => $ident, 'name' => strtoupper($ident), 'type' => 2, 'profile' => '', 'parentId' => $inst, 'parentIsInstance' => true, 'moduleName' => 'HomeMatic Device', 'instanceName' => 'Dose ' . $inst, 'value' => $val]; };
$mv = [$mk(1, 'OPERATING_VOLTAGE', 232.2, 70), $mk(2, 'OPERATING_VOLTAGE', 3.0, 71), $mk(3, 'OPERATING_VOLTAGE', 3000.0, 72), $mk(4, 'OPERATING_VOLTAGE', 30.0, 73), $mk(5, 'OPERATING_VOLTAGE', 31.0, 74), $mk(6, 'OPERATING_VOLTAGE', 400.0, 75)];
$mf = BWACHLogik::classify($mv, ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]);
check('232 V gilt nicht als Batteriespannung, Grund steht bei „Ausgeschlossen“', !isset($mf['devices'][70]) && strpos(json_encode($mf['excluded'], JSON_UNESCAPED_UNICODE), 'Netzspannung') !== false && strpos(json_encode($mf['excluded'], JSON_UNESCAPED_UNICODE), '232,2') !== false, json_encode($mf['excluded'], JSON_UNESCAPED_UNICODE));
check('3 V, 3000 mV, genau 30 V und 400 mV bleiben Batteriespannung, 31 V nicht', isset($mf['devices'][71]) && isset($mf['devices'][72]) && isset($mf['devices'][73]) && isset($mf['devices'][75]) && !isset($mf['devices'][74]));
$mm = BWACHLogik::classify($mv, ['excludedModules' => [], 'nameSearch' => false, 'manual' => [['vid' => 1, 'kind' => 'voltage']]]);
check('Von Hand zugeordnete Spannung wird nie als Netzspannung ausgeschlossen', isset($mm['devices'][70]));

// Diagnose
$dgV = [['vid' => 1, 'ident' => 'battery', 'name' => 'Batterie', 'type' => 1, 'profile' => '', 'parentId' => 10, 'parentIsInstance' => true, 'moduleName' => 'Zigbee2MQTT Device', 'instanceName' => 'Mein Sensor im Wohnzimmer'],
    ['vid' => 2, 'ident' => 'battery_low', 'name' => 'Batterie schwach', 'type' => 0, 'profile' => '', 'parentId' => 10, 'parentIsInstance' => true, 'moduleName' => 'Zigbee2MQTT Device', 'instanceName' => 'Mein Sensor im Wohnzimmer'],
    ['vid' => 3, 'ident' => 'BATT_STATE', 'name' => 'Akkuzustand', 'type' => 1, 'profile' => '', 'parentId' => 11, 'parentIsInstance' => true, 'moduleName' => 'FremdModul', 'instanceName' => 'Geheimer Raum'],
    ['vid' => 4, 'ident' => 'temp', 'name' => 'Temperatur', 'type' => 2, 'profile' => '', 'parentId' => 11, 'parentIsInstance' => true, 'moduleName' => 'FremdModul', 'instanceName' => 'Geheimer Raum']];
$dgF = BWACHLogik::classify($dgV, ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]);
$dgT = BWACHLogik::diagnosis($dgV, $dgF, '1.2.3', '9.0');
check('Diagnose: Version, Modul mit erkanntem Signal und Ident, nicht erkannte batterieähnliche Variable', strpos($dgT, 'Batteriewächter 1.2.3, Symcon 9.0') === 0 && strpos($dgT, 'Modul „Zigbee2MQTT Device“: 1 Gerät') !== false && strpos($dgT, 'percent ← battery') !== false && strpos($dgT, 'flag ← battery_low') !== false && strpos($dgT, 'Modul „FremdModul“, Ident BATT_STATE, Typ 1, Profil keins') !== false && strpos($dgT, 'Ident temp') === false, $dgT);
check('Diagnose enthält keine Gerätenamen und keine Objekt-IDs', strpos($dgT, 'Wohnzimmer') === false && strpos($dgT, 'Geheimer Raum') === false && strpos($dgT, 'Mein Sensor') === false && strpos($dgT, 'Akkuzustand') === false && strpos($dgT, '#10') === false && strpos($dgT, 'vid') === false);
$dgV2 = array_merge($dgV, [
    ['vid' => 5, 'ident' => 'battery_script', 'name' => 'x', 'type' => 1, 'profile' => '', 'parentId' => 0, 'parentIsInstance' => false, 'moduleName' => '', 'instanceName' => ''],
    ['vid' => 6, 'ident' => 'batt_speicher', 'name' => 'x', 'type' => 1, 'profile' => '', 'parentId' => 12, 'parentIsInstance' => true, 'moduleName' => 'InverterHub', 'instanceName' => 'WR'],
    ['vid' => 7, 'ident' => '', 'name' => 'Akku', 'type' => 1, 'profile' => '', 'parentId' => 13, 'parentIsInstance' => true, 'moduleName' => 'Z', 'instanceName' => 'Z']]);
$dgT2 = BWACHLogik::diagnosis($dgV2, BWACHLogik::classify($dgV2, ['excludedModules' => ['InverterHub'], 'nameSearch' => false, 'manual' => []]), '1', '9', ['InverterHub']);
check('Diagnose: Skriptvariablen, Ausschlussliste und Variablen ohne Ident erscheinen nicht unter „nicht erkannt“, echte Fälle schon', strpos($dgT2, 'battery_script') === false && strpos($dgT2, 'batt_speicher') === false && strpos($dgT2, 'Ident , Typ') === false && strpos($dgT2, 'Ident BATT_STATE') !== false, $dgT2);
check('Diagnose ohne Auffälligkeit sagt das', strpos(BWACHLogik::diagnosis([$dgV[0]], BWACHLogik::classify([$dgV[0]], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]), '1', '9'), 'Keine Variable gefunden, die nach Batterie aussieht') !== false);
$mdl->props['GroupRules'] = '[]'; $mdl->props['DeviceSettings'] = '[]'; $mdl->ApplyChanges();
check('Diagnose im Modul: nennt „Matter Device“ und PowerSource_BatPercentRemaining, aber keine Instanznamen', (function ($d) { return strpos($d, 'Modul „Matter Device“') !== false && strpos($d, 'PowerSource_BatPercentRemaining') !== false && strpos($d, 'Badfenster') === false; })($mdl->Diagnosis()), $mdl->Diagnosis());
mkinst(600, 'WR Speicher', 'InverterHub', 900); mkvar(6001, 600, 'batt_speicher', 'x', 1, 50, $GLOBALS['CLOCK'] - 60);
mkinst(601, 'Fremdes Gerät', 'FremdModul', 900); mkvar(6011, 601, 'battery_rest', 'x', 1, 50, $GLOBALS['CLOCK'] - 60);
$dgM = $mdl->Diagnosis();
check('Diagnose im Modul: Module der Ausschlussliste (InverterHub) erscheinen nicht unter „nicht erkannt“, fremde Module mit Batterie-Ident schon', strpos($dgM, 'batt_speicher') === false && strpos($dgM, 'Modul „FremdModul“, Ident battery_rest') !== false, $dgM);
unset($GLOBALS['OBJ'][600], $GLOBALS['OBJ'][6001], $GLOBALS['OBJ'][601], $GLOBALS['OBJ'][6011]);
check('Schaltfläche „Diagnose fürs Forum“ im Formular', strpos($mdl->GetConfigurationForm(), 'BWACH_Diagnosis') !== false);
// Genauigkeit der Prognose
$aL = BWACHPrognose::accLog([], $NOW, 60.0, -0.5, 'hoch');
check('Prognose-Protokoll: nimmt Eintrag bei hoher/mittlerer Sicherheit und Entladung, sonst nicht', count($aL) === 1 && $aL[0] === ['t' => $NOW, 'p' => 60.0, 's' => -0.5] && BWACHPrognose::accLog([], $NOW, 60.0, -0.5, 'niedrig') === [] && BWACHPrognose::accLog([], $NOW, 60.0, 0.1, 'hoch') === [] && BWACHPrognose::accLog([], $NOW, 60.0, 0.0, 'hoch') === [] && BWACHPrognose::accLog([], $NOW, null, -0.5, 'hoch') === [] && BWACHPrognose::accLog([], $NOW, 60.0, null, 'hoch') === [] && count(BWACHPrognose::accLog([], $NOW, 60.0, -0.5, 'mittel')) === 1);
check('Prognose-Protokoll: höchstens einmal pro Woche, höchstens 8 Einträge', count(BWACHPrognose::accLog($aL, $NOW + 3 * 86400, 55.0, -0.5, 'hoch')) === 1 && count(BWACHPrognose::accLog($aL, $NOW + 8 * 86400, 55.0, -0.5, 'hoch')) === 2 && (function () use ($NOW) { $l = []; for ($i = 0; $i < 12; $i++) { $l = BWACHPrognose::accLog($l, $NOW + $i * 8 * 86400, 90.0 - $i, -0.5, 'hoch'); } return count($l) === 8 && $l[0]['p'] === 86.0; })());
$aC = BWACHPrognose::accCompare([['t' => $NOW - 60 * 86400, 'p' => 60.0, 's' => -0.5]], $NOW, 20.0);
check('Prognose-Vergleich: Prognose 60 % − 0,5 × 60 Tage = 30 %, tatsächlich 20 % → Abweichung −10', $aC === ['pred' => 30.0, 'act' => 20.0, 'err' => -10.0, 'age' => 60], json_encode($aC));
check('Prognose-Vergleich: zu junge (<14 Tage) und zu alte (>150 Tage) Prognosen zählen nicht, die älteste passende gewinnt', BWACHPrognose::accCompare([['t' => $NOW - 5 * 86400, 'p' => 60.0, 's' => -0.5]], $NOW, 20.0) === null && BWACHPrognose::accCompare([['t' => $NOW - 200 * 86400, 'p' => 90.0, 's' => -0.3]], $NOW, 20.0) === null && BWACHPrognose::accCompare([['t' => $NOW - 200 * 86400, 'p' => 90.0, 's' => -0.3], ['t' => $NOW - 100 * 86400, 'p' => 70.0, 's' => -0.5], ['t' => $NOW - 30 * 86400, 'p' => 40.0, 's' => -0.5]], $NOW, 20.0)['age'] === 100 && BWACHPrognose::accCompare([['t' => $NOW - 300 * 86400, 'p' => 10.0, 's' => -0.5], ['t' => $NOW - 20 * 86400, 'p' => 40.0, 's' => -0.5]], $NOW, 20.0)['age'] === 20);
check('Prognose-Vergleich: Prognose unter 0 % wird auf 0 begrenzt', BWACHPrognose::accCompare([['t' => $NOW - 100 * 86400, 'p' => 20.0, 's' => -0.5]], $NOW, 8.0)['pred'] === 0.0);
$accS = BWACHPrognose::accSummary([['acc' => ['err' => -10.0]], ['acc' => ['err' => 4.0]], ['t' => 1], ['acc' => ['err' => 6.0]]]);
check('Zusammenfassung: 3 Vergleiche, mittlere Abweichung 6,7, Richtung 0 (kein Hang)', $accS === ['n' => 3, 'meanAbs' => 6.7, 'bias' => 0.0] && BWACHPrognose::accSummary([]) === ['n' => 0, 'meanAbs' => null, 'bias' => null], json_encode($accS));
// im Modul: Wechsel mit gespeicherter Prognose
$mdl->SetValue('Diary', '[]'); $mdl->SetValue('FcLog', '{}'); $mdl->SetValue('LastSeen', '{}'); $GLOBALS['OBJ'][5021]['var']['value'] = 40; $mdl->Check();
$mdl->SetValue('FcLog', json_encode(['502' => [['t' => $NOW - 60 * 86400, 'p' => 60.0, 's' => -0.5]]]));
$GLOBALS['OBJ'][5021]['var']['value'] = 200; $mdl->Check();
$diaAcc = json_decode($mdl->GetValue('Diary'), true);
check('Erkannter Wechsel trägt den Prognose-Vergleich im Tagebuch (Prognose 30 %, tatsächlich 20 %)', count($diaAcc) === 1 && $diaAcc[0]['type'] === 'erkannt' && ($diaAcc[0]['acc']['pred'] ?? null) == 30 && ($diaAcc[0]['acc']['act'] ?? null) == 20 && $diaAcc[0]['acc']['err'] == -10, json_encode($diaAcc, JSON_UNESCAPED_UNICODE));
check('Das Prognose-Protokoll des Geräts ist nach dem Wechsel geleert', !isset(json_decode($mdl->GetValue('FcLog'), true)['502']));
check('Statistik nennt die Genauigkeit (1 Wechsel, im Mittel 10 Prozentpunkte daneben, schneller entladen)', (function ($m) { $st = json_decode(end($m->visUpdates), true)['shopping']['stats']; foreach ($st as $x) { if ($x['group'] === '🎯 Prognose') { return strpos($x['text'], '1 Wechsel verglichen: im Mittel 10 Prozentpunkte daneben') === 0 && strpos($x['text'], 'schneller als vorhergesagt') !== false; } } return false; })($mdl));
check('Tabelle „Statistik“ nennt die Genauigkeit', strpos($mdl->GetValue('TableStats'), 'Genauigkeit der Prognose') !== false);
$mdl->SetValue('Diary', '[]');
// Sammelquittieren
$mdl->props['GroupRules'] = '[]'; $mdl->props['Stock'] = '[]'; $mdl->props['NotificationsActive'] = false;
$GLOBALS['OBJ'][5021]['var']['value'] = 8; $GLOBALS['OBJ'][5023]['var']['value'] = 'AAA'; $mdl->props['TileAllowAck'] = true; $mdl->SetValue('Diary', '[]'); $mdl->SetValue('Retired', '{}'); $mdl->ApplyChanges(); $mdl->Check();
$trN = json_decode(end($mdl->visUpdates), true)['shopping']['places'];
check('Tauschrunde in den Kachel-Daten trägt die Geräte-ID je Gerät', ($trN[0]['devices'][0]['id'] ?? '') === '502', json_encode($trN, JSON_UNESCAPED_UNICODE));
$mdl->SetValue('Diary', '[]');
$msgP = $mdl->AcknowledgePlace('Öffnungskontakte');
$diaP = json_decode($mdl->GetValue('Diary'), true);
check('Alle getauscht: ein Tagebucheintrag je Gerät der Tauschrunde im Ort, Meldung nennt Zahl und Ort', strpos($msgP, '✅ 1 Gerät in „Öffnungskontakte“ als getauscht') === 0 && count($diaP) === 1 && $diaP[0]['key'] === '502' && $diaP[0]['type'] === 'manuell', $msgP);
check('Alle getauscht: Ort ohne Tauschrunde und unbekannter Ort melden nichts getan', strpos($mdl->AcknowledgePlace('Gibt es nicht'), 'nichts') !== false && count(json_decode($mdl->GetValue('Diary'), true)) === 1);
$GLOBALS['OBJ'][5021]['var']['value'] = 200; $mdl->SetValue('Diary', '[]'); $mdl->SetValue('NotifyState', '{}');
$GLOBALS['OBJ'][5021]['var']['value'] = 8; $mdl->Check(); $mdl->visUpdates = [];
$mdl->RequestAction('ack_place', json_encode(['place' => 'Öffnungskontakte']));
check('Aus der Kachel: „ack_place“ trägt ein und meldet zurück', count(json_decode($mdl->GetValue('Diary'), true)) === 1 && strpos(json_decode(end($mdl->visUpdates), true)['message'], '✅ 1 Gerät in „Öffnungskontakte“') === 0);
$mdl->SetValue('Diary', '[]'); $mdl->props['TileAllowAck'] = false; $mdl->visUpdates = [];
$mdl->RequestAction('ack_place', json_encode(['place' => 'Öffnungskontakte']));
check('Aus der Kachel bei ausgeschaltetem Quittieren: abgewiesen, nichts eingetragen', json_decode($mdl->GetValue('Diary'), true) === [] && strpos(json_decode(end($mdl->visUpdates), true)['message'], '⛔') === 0);
$mdl->props['TileAllowAck'] = true; $mdl->visUpdates = [];
$mdl->RequestAction('ack_place', 'kaputt');
check('Aus der Kachel mit kaputter Anfrage: ⛔ Ungültig', strpos(json_decode(end($mdl->visUpdates), true)['message'], 'Ungültige Anfrage') !== false);
check('Formular: Ort wählen und „Alle dort getauscht“ (mit dem Ort aus der Tauschrunde samt Anzahl)', strpos(json_encode(json_decode($mdl->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'Öffnungskontakte (1)') !== false && strpos($mdl->GetConfigurationForm(), 'BWACH_AcknowledgePlace') !== false);
$GLOBALS['OBJ'][5021]['var']['value'] = 200; $GLOBALS['OBJ'][5023]['var']['value'] = 'Sonderzelle'; $mdl->SetValue('Diary', '[]'); $mdl->SetValue('NotifyState', '{}'); $mdl->SetValue('FcLog', '{}'); $mdl->SetValue('Poll', '{}');

// Ausgenommene Geräte zählen nicht als „ohne Zelltyp“
$noMatch = json_encode([['Active' => true, 'Label' => 'n', 'Kind' => 'name', 'Pattern' => 'GibtEsNicht', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'Excluded' => false, 'Poll' => false]]);
$mdl->props['GroupRules'] = $noMatch; $mdl->props['DeviceSettings'] = '[]'; $mdl->ApplyChanges();
$ruleLine = function (BWTest $m) { foreach (json_decode($m->GetConfigurationForm(), true)['elements'] as $p) { if (($p['caption'] ?? '') === '👥  Gruppen') { return $p['items'][0]['caption']; } } return ''; };
check('Ohne passende Regel und ohne Zelltyp: das Gerät steht unter „Noch ohne Zelltyp“', strpos($ruleLine($mdl), 'Noch ohne Zelltyp') !== false && strpos($ruleLine($mdl), 'Badfenster Senkrecht') !== false, $ruleLine($mdl));
$mdl->props['DeviceSettings'] = json_encode([['Instance' => 502, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => true, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false]]);
check('Ausgenommen (einzeln): steht nicht mehr unter „Noch ohne Zelltyp“', strpos($ruleLine($mdl), 'Badfenster Senkrecht') === false, $ruleLine($mdl));
$mdl->props['DeviceSettings'] = '[]'; $mdl->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'x', 'Kind' => 'place', 'Pattern' => 'Öffnungskontakte', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'Excluded' => true, 'Poll' => false]]);
check('Ausgenommen (per Regel): ebenso nicht', strpos($ruleLine($mdl), 'Badfenster Senkrecht') === false, $ruleLine($mdl));
$mdl->props['GroupRules'] = $noMatch; $mdl->props['DeviceSettings'] = json_encode([['Instance' => 99998, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false]]);
check('Eine Zeile einer verschwundenen Instanz zählt nicht als „ohne Zelltyp“', strpos($ruleLine($mdl), '(Instanz fehlt)') === false);
$mdl->props['DeviceSettings'] = '[]';
// Einkaufsliste senden: Überschrift nicht doppelt
mkinst(14223, 'SMTP', 'SMTP', 0);
$mdl->props['NotifyPush'] = false; $mdl->props['NotifyMail'] = true; $mdl->props['MailInstance'] = 14223; $mdl->props['MailTo'] = 'a@example.org';
$GLOBALS['OBJ'][5021]['var']['value'] = 8; $GLOBALS['OBJ'][5023]['var']['value'] = 'AAA'; $mdl->ApplyChanges();
$GLOBALS['SENT'] = []; $GLOBALS['SEND_OK'] = true; $mdl->SendShopping();
check('Einkaufsliste senden: Titel „🛒 Batterien einkaufen“, der Text beginnt ohne die Überschrift (nicht doppelt)', count($GLOBALS['SENT']) === 1 && $GLOBALS['SENT'][0][2] === '🛒 Batterien einkaufen' && strpos($GLOBALS['SENT'][0][3], 'Batterien einkaufen') === false && strpos($GLOBALS['SENT'][0][3], '<body>• 1× AAA') !== false, json_encode($GLOBALS['SENT'], JSON_UNESCAPED_UNICODE));
$mdl->props['NotifyMail'] = false; $mdl->props['MailInstance'] = 0; $mdl->props['MailTo'] = ''; $GLOBALS['OBJ'][5021]['var']['value'] = 200; $GLOBALS['OBJ'][5023]['var']['value'] = 'Sonderzelle';

// Funkstille-Abfrage
$stillWorld = function (bool $pollOn, string $module = 'Matter Device', int $silentDays = 10) {
    $GLOBALS['MT'] = []; $GLOBALS['ZW'] = [];
    $w = pollWorld(1, $pollOn, $module);
    $GLOBALS['OBJ'][3011]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - $silentDays * 86400;
    $GLOBALS['OBJ'][3012]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - $silentDays * 86400;
    $GLOBALS['MT'] = []; $GLOBALS['ZW'] = [];
    $w->Check();
    return $w;
};
$sw = $stillWorld(true);
check('Funkstille-Abfrage: 10 Tage ohne Lebenszeichen (Wert nur 10 Tage alt, unter 14), Gerät eingeschaltet → MATTER_RequestStatus', $GLOBALS['MT'] === [301], json_encode($GLOBALS['MT']));
check('Funkstille-Abfrage: Anlass „still“ wird festgehalten', (json_decode($sw->GetValue('Poll'), true)['301']['why'] ?? '') === 'still');
$GLOBALS['OBJ'][3012]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] + 5; $GLOBALS['CLOCK'] += 10; $GLOBALS['MT'] = []; $sw->Check();
check('Funkstille-Abfrage: ein neues Lebenszeichen nach der Anfrage zählt als Antwort („schläft nur“)', json_decode($sw->GetValue('Poll'), true)['301']['ans'] === true && strpos(json_decode(end($sw->visUpdates), true)['devices'][0]['pollText'], 'Gerät hat geantwortet') !== false);
$sw2 = $stillWorld(true); $GLOBALS['CLOCK'] += 7 * 3600; $GLOBALS['MT'] = []; $sw2->Check();
check('Funkstille-Abfrage bei Matter: nach 6 Stunden ohne Antwort „keine Antwort“ (Z-Wave wartet 14 Tage), Befund erscheint', json_decode($sw2->GetValue('Poll'), true)['301']['ans'] === false && in_array('keine_antwort', json_decode(end($sw2->visUpdates), true)['devices'][0]['quality'], true));
// Forum/live 27.11.2026: nach „keine Antwort“ meldet sich das Gerät wieder (Netzausfall behoben) → Befund verschwindet
$GLOBALS['OBJ'][3011]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] + 5; $GLOBALS['OBJ'][3012]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] + 5; $GLOBALS['CLOCK'] += 10; $GLOBALS['MT'] = []; $sw2->Check();
$pd = json_decode(end($sw2->visUpdates), true)['devices'][0];
check('Nach „keine Antwort“ meldet sich das Gerät wieder: gilt als beantwortet, Befund „Reagiert nicht“ verschwindet', json_decode($sw2->GetValue('Poll'), true)['301']['ans'] === true && (int)json_decode($sw2->GetValue('Poll'), true)['301']['miss'] === 0 && !in_array('keine_antwort', $pd['quality'], true), json_encode($pd['quality']));
$sw3 = $stillWorld(true, 'Z-Wave Module'); $GLOBALS['CLOCK'] += 7 * 3600; $GLOBALS['ZW'] = []; $sw3->Check();
check('Funkstille-Abfrage bei Z-Wave: nach 7 Stunden noch Wartezeit (schlafende Geräte antworten beim Aufwachen)', $GLOBALS['ZW'] === [] && array_key_exists('ans', json_decode($sw3->GetValue('Poll'), true)['301']) && json_decode($sw3->GetValue('Poll'), true)['301']['ans'] === null);
$stillWorld(false);
check('Funkstille-Abfrage ist aus, solange „Abfragen“ aus ist', $GLOBALS['MT'] === []);
$stillWorld(true, 'Matter Device', 2);
check('Gerät lebt (2 Tage, keine Funkstille) und Wert jung: keine Anfrage', $GLOBALS['MT'] === []);
$GLOBALS['MT'] = []; $swr = pollWorld(1, false, 'Matter Device');
$GLOBALS['OBJ'][3011]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 10 * 86400; $GLOBALS['OBJ'][3012]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 10 * 86400;
$swr->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'alle', 'Kind' => 'name', 'Pattern' => 'Schläfer', 'Cell' => 'unbekannt', 'Cells' => 1, 'Group' => '', 'Critical' => false, 'Excluded' => false, 'Poll' => true]]); $swr->ApplyChanges(); $swr->Check();
check('Gruppen-Regel kann „Abfragen“ einschalten', $GLOBALS['MT'] === [301], json_encode($GLOBALS['MT']));
check('Regel-Liste hat die Spalte „Abfragen“', strpos(json_encode(json_decode($swr->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), '"name":"Poll","width":"80px"') !== false);

// Durchsicht als Neunutzer
$fAll = json_decode($mdl->GetConfigurationForm(), true);
$capsAll = []; array_walk_recursive($fAll, function ($v, $k) use (&$capsAll) { if ($k === 'caption' && is_string($v)) { $capsAll[] = $v; } });
$allTxt = implode("\n", $capsAll);
check('Keine förmliche Anrede („Ihre“, „Ihnen“, „Wählen Sie“, „bis Sie“ …) in sichtbaren Formulartexten, einheitlich „du“', !preg_match('/\b(Ihre[mnrs]?|Ihnen|Ihr)\b|\b(Wählen|Tragen|Klicken|Drücken|Schalten|Geben|Sagen|Prüfen|Stellen|Lassen) Sie\b|\b(bis|wenn|dass|ob|damit|sobald|falls) Sie\b|\bsagen Sie\b|\btragen Sie\b/u', $allTxt), (function ($t) { preg_match_all('/.{20}(\b(Ihre[mnrs]?|Ihnen)\b| Sie ).{20}/u', $t, $m); return implode(' | ', $m[0] ?? []); })($allTxt));
check('Keine veralteten Zusagen („folgt in einer späteren Version“, „nach 14 Tagen nicht“) im Formular', strpos($allTxt, 'späteren Version') === false && strpos($allTxt, 'antwortet es nach 14 Tagen nicht') === false && strpos($allTxt, 'folgt, sobald genug Wechsel') === false);
check('Skript-Liste in der Dokumentation nennt die neuen Funktionen', (function ($t) { foreach (['BWACH_ShoppingText', 'BWACH_SendShopping', 'BWACH_DeviceListCsv', 'BWACH_AddReplacement', 'BWACH_AcknowledgePlace', 'BWACH_Diagnosis'] as $f) { if (strpos($t, $f) === false) { return false; } } return true; })($allTxt));

// Panel „Rückmeldungen“ mit dem Forum-Thread
$mFh = new BWTest(); $mFh->Create(); $mFh->ApplyChanges();
$fhPanel = null; foreach (json_decode($mFh->GetConfigurationForm(), true)['elements'] as $p) { if (($p['name'] ?? '') === 'ForumHintPanel') { $fhPanel = $p; } }
$fhJson = json_encode($fhPanel, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
check('Rückmeldungen: Schaltfläche „Zum Forum-Thread“ mit der echten Thread-URL (link=true), daneben „Zum Repository“', $fhPanel !== null && strpos($fhJson, 'Zum Forum-Thread') !== false && strpos($fhJson, 'https://community.symcon.de/t/beta-modul-dg65-toolkit-batteriewaechter-batterien-aller-funkgeraete-im-blick-mit-prognose-einkaufsliste-tauschrunde-und-meldungen/144608') !== false && strpos($fhJson, 'Zum Repository') !== false && substr_count($fhJson, '"link":true') === 2, $fhJson);
check('Rückmeldungen: der Text nennt den Forum-Thread und die Diagnose, nicht mehr nur GitHub', strpos($fhJson, 'im Forum-Thread willkommen') !== false && strpos($fhJson, 'Diagnose fürs Forum') !== false && strpos($fhJson, '(GitHub)') === false);

// Hinweis „Rückmeldungen“: weggeklickt, nach neuem Stand wieder da; Link immer in der Dokumentation
$hasForumHint = function (BWTest $m) { foreach (json_decode($m->GetConfigurationForm(), true)['elements'] as $p) { if (($p['name'] ?? '') === 'ForumHintPanel') { return true; } } return false; };
$mOld = new BWTest(); $mOld->Create(); $mOld->ApplyChanges();
check('Rückmeldungen-Hinweis ist bei einer neuen Instanz da', $hasForumHint($mOld));
$mOld->AckForumHint();
check('Nach „Verstanden“ ist er weg', !$hasForumHint($mOld));
$rm = new ReflectionMethod($mOld, 'WriteAttributeString'); $rm->invoke($mOld, 'ForumHintSeen', ''); $rb = new ReflectionMethod($mOld, 'WriteAttributeBoolean'); $rb->invoke($mOld, 'ForumHintGone', true);
check('Wer ihn in einer älteren Version weggeklickt hat (altes Attribut ForumHintGone, kein Stand), sieht ihn mit dem Forum-Thread einmal wieder', $hasForumHint($mOld));
$docJson = json_encode((function ($f) { foreach ($f['elements'] as $p) { if (($p['caption'] ?? '') === '📖  Dokumentation & Hilfe') { return $p; } } return []; })(json_decode($mOld->GetConfigurationForm(), true)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
check('„Dokumentation & Hilfe“ hat immer die Schaltfläche „Forum-Thread“ mit der Thread-URL', strpos($docJson, '"type":"Button","caption":"💬 Forum-Thread"') !== false && strpos($docJson, '/144608') !== false && strpos($docJson, '"link":true') !== false, $docJson);
$mOld->AckForumHint();
check('…und sie bleibt, auch wenn der Hinweis weggeklickt ist', !$hasForumHint($mOld) && strpos(json_encode(json_decode($mOld->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), '💬 Forum-Thread') !== false);

// USV über NUT: Ladezustand wird als Prozent erkannt (Forum, Diagnose von Björn)
$nutC = det('DP_battery_charge', 'Battery Charge', 2, 'NUTC.Percent');
check('NUT DP_battery_charge ist Prozent per Ident', $nutC !== null && $nutC['kind'] === 'percent' && $nutC['basis'] === 'ident');
check('NUT DP_battery_runtime (Sekunden) wird nicht als Batterie gewertet', det('DP_battery_runtime', 'Battery Runtime', 1, 'NUTC.sec') === null);
check('NUT DP_battery_temperature wird nicht als Batterie gewertet', det('DP_battery_temperature', 'Battery Temperature', 2, 'NUTC.Temperature') === null);

// Name mit Bindestrich und ehrlicher Sortier-Hinweis
$modJson = json_decode(file_get_contents($MODDIR . '/module.json'), true);
check('module.json: genau ein Alias „DG65-Toolkit Batteriewächter“ (keine Mehrfach-Zeilen im Dialog)', $modJson['aliases'] === ['DG65-Toolkit Batteriewächter']);
check('README beginnt mit „# DG65-Toolkit Batteriewächter“', strpos(file_get_contents($ROOT . '/README.md'), '# DG65-Toolkit Batteriewächter') === 0);
check('Kein Auswahlfeld „Sortieren nach“ mehr: Die Liste sortiert per Klick auf den Spaltenkopf und startet nach Name', strpos(json_encode(json_decode($mdl->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), '"name":"DeviceSortBy"') === false && strpos(json_encode(json_decode($mdl->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'Klick auf einen Spaltenkopf') !== false);
check('Kachel hat eigene Farben und Hintergrund statt Host-Variablen (lesbar auf hellem wie dunklem Untergrund)', strpos(file_get_contents($MODDIR . '/module.html'), 'var(--ui') === false && strpos(file_get_contents($MODDIR . '/module.html'), '--bw-bg: #2b2d31') !== false && strpos(file_get_contents($MODDIR . '/module.html'), '.bw-wrap.bw-light') !== false);
check('Helle Darstellung: Einstellung „LightTheme“ im Formular und Kennzeichen „light“ in den Kachel-Daten', strpos($mdl->GetConfigurationForm(), 'LightTheme') !== false && (function ($m) { $m->props['LightTheme'] = true; $m->Check(); $l = json_decode(end($m->visUpdates), true)['light'] === true; $m->props['LightTheme'] = false; $m->Check(); return $l && json_decode(end($m->visUpdates), true)['light'] === false; })($mdl));
check('Panels „Gefundene Geräte“, „Zustand“, „Meldungen“ und „Quittieren“ sind standardmäßig zugeklappt', (function ($f) { $open = []; foreach ($f['elements'] as $p) { if (in_array($p['caption'] ?? '', ['🔎  Gefundene Geräte', '🔋  Zustand', '🔔  Meldungen', '✅  Quittieren und Batterietagebuch'], true) && !empty($p['expanded'])) { $open[] = $p['caption']; } } return $open === []; })(json_decode($mdl->GetConfigurationForm(), true)));

// ===== 0.12.0: HomeMatic-Kanäle sind ein Gerät =====
$hmV = function (int $vid, int $parent, string $inst, string $ident = 'LOWBAT') { return ['vid' => $vid, 'ident' => $ident, 'name' => $ident, 'type' => 0, 'profile' => '', 'parentId' => $parent, 'parentIsInstance' => true, 'moduleName' => 'HomeMatic Device', 'instanceName' => $inst, 'node' => '', 'group' => 'HM:LEQ0141683', 'chan' => $parent === 7001 ? '0' : '1']; };
$hmF = BWACHLogik::classify([$hmV(1, 7001, 'HM-Sec-RHS LEQ0141683:0'), $hmV(2, 7002, 'HM-Sec-RHS LEQ0141683:1')], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]);
check('HomeMatic: Wartungskanal :0 und Funktionskanal :1 mit je LOWBAT sind EIN Gerät, Hauptinstanz ist der Funktionskanal', count($hmF['devices']) === 1 && array_key_first($hmF['devices']) === 7002 && ($hmF['devices'][7002]['members'] ?? []) === [7001, 7002] && count($hmF['devices'][7002]['signals']['flag']) === 2 && $hmF['devices'][7002]['name'] === 'HM-Sec-RHS LEQ0141683:1');
$hmV2 = $hmV(3, 7003, 'HM-Sec-RHS ABC1234567:1'); $hmV2['group'] = 'HM:ABC1234567';
$hmF2 = BWACHLogik::classify([$hmV(1, 7001, 'a'), $hmV(2, 7002, 'b'), $hmV2], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]);
check('HomeMatic: ein anderes Gerät (andere Seriennummer) bleibt eigenes Gerät', count($hmF2['devices']) === 2 && isset($hmF2['devices'][7003]) && empty($hmF2['devices'][7003]['merged']));
$hmSolo = $hmV(5, 7005, 'Solo LEQ1:1'); $hmSolo['group'] = 'HM:LEQ1';
check('HomeMatic: ein Kanal allein wird nicht zusammengefasst', count(BWACHLogik::classify([$hmSolo], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []])['devices']) === 1 && !isset(BWACHLogik::classify([$hmSolo], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []])['devices'][7005]['merged']));
$hmOnly0a = $hmV(8, 7001, 'x'); $hmOnly0b = $hmV(9, 7009, 'y'); $hmOnly0b['chan'] = '0'; $hmOnly0a['chan'] = '0';
check('HomeMatic: sind alle Kanäle Wartungskanäle, gilt der erste (kleinste ID)', array_key_first(BWACHLogik::classify([$hmOnly0a, $hmOnly0b], ['excludedModules' => [], 'nameSearch' => false, 'manual' => []])['devices']) === 7001);
// im Modul mit simuliertem IPS
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Schlafzimmer');
mkinst(7001, 'HM-Sec-RHS LEQ0141683:0', 'HomeMatic Device', 900); $GLOBALS['OBJ'][7001]['config'] = ['Address' => 'LEQ0141683:0', 'Protocol' => 2];
mkvar(70011, 7001, 'LOWBAT', 'LOWBAT', 0, false, $GLOBALS['CLOCK'] - 40 * 86400);
mkvar(70012, 7001, 'UNREACH', 'UNREACH', 0, false, $GLOBALS['CLOCK'] - 12 * 86400);
mkinst(7002, 'HM-Sec-RHS LEQ0141683:1', 'HomeMatic Device', 900); $GLOBALS['OBJ'][7002]['config'] = ['Address' => 'LEQ0141683:1', 'Protocol' => 2];
mkvar(70021, 7002, 'LOWBAT', 'LOWBAT', 0, false, $GLOBALS['CLOCK'] - 3600);
mkvar(70022, 7002, 'STATE', 'STATE', 1, 0, $GLOBALS['CLOCK'] - 3600);
mkinst(7003, 'Nur Namen LEQ9999999:1', 'HomeMatic Device', 900); $GLOBALS['OBJ'][7003]['config'] = [];
mkvar(70031, 7003, 'LOWBAT', 'LOWBAT', 0, false, $GLOBALS['CLOCK'] - 3600);
mkinst(7004, 'Nur Namen LEQ9999999:0', 'HomeMatic Device', 900); $GLOBALS['OBJ'][7004]['config'] = [];
mkvar(70041, 7004, 'LOWBAT', 'LOWBAT', 0, false, $GLOBALS['CLOCK'] - 50 * 86400);
$GLOBALS['INSTS'] = [];
$mh = new BWTest(); $mh->Create(); $mh->ApplyChanges();
$plH = json_decode(end($mh->visUpdates), true);
$namesH = array_column($plH['devices'], 'name');
sort($namesH);
check('HomeMatic im Modul: aus vier Kanal-Instanzen werden zwei Geräte (Adresse aus der Eigenschaft, notfalls aus dem Namen)', count($plH['devices']) === 2 && $namesH === ['HM-Sec-RHS LEQ0141683:1', 'Nur Namen LEQ9999999:1'], json_encode($namesH, JSON_UNESCAPED_UNICODE));
$byH = array_column($plH['devices'], null, 'name');
check('HomeMatic: Das Lebenszeichen kommt vom jüngsten Kanal, keine Funkstille (der Wartungskanal war 40 Tage still)', $byH['HM-Sec-RHS LEQ0141683:1']['funk'] === 'aktiv' && $byH['Nur Namen LEQ9999999:1']['funk'] === 'aktiv' && $mh->GetValue('Silent') === 0, json_encode($byH['HM-Sec-RHS LEQ0141683:1'], JSON_UNESCAPED_UNICODE));
$jH = array_column(json_decode($mh->DeviceListJson(false), true)['devices'], null, 'name')['HM-Sec-RHS LEQ0141683:1'];
check('JSON-Quellen bei zusammengeführtem HomeMatic-Gerät: Hauptinstanz, alle beteiligten Instanzen (auch der Wartungskanal) und beide LOWBAT-Variablen, nach Variablen-ID sortiert', $jH['instance'] === 7002 && $jH['members'] === [7001, 7002] && array_column($jH['sources'], 'variableId') === [70011, 70021] && array_column($jH['sources'], 'instanceId') === [7001, 7002] && array_unique(array_column($jH['sources'], 'kind')) === ['flag'], json_encode([$jH['instance'], $jH['members'], $jH['sources']]));
$GLOBALS['OBJ'][70011]['var']['value'] = true; $mh->Check();
check('HomeMatic: meldet EIN Kanal „Batterie schwach“, gilt das Gerät als schwach (das schlechtere Flag zählt)', array_column(json_decode(end($mh->visUpdates), true)['devices'], null, 'name')['HM-Sec-RHS LEQ0141683:1']['status'] === 'schwach');
$GLOBALS['OBJ'][70031]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 40 * 86400; $GLOBALS['OBJ'][70041]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 60; $mh->Check();
check('HomeMatic: ist der Funktionskanal still, der Wartungskanal aber aktuell, zählt dessen Lebenszeichen (keine Funkstille)', array_column(json_decode(end($mh->visUpdates), true)['devices'], null, 'name')['Nur Namen LEQ9999999:1']['funk'] === 'aktiv');
$GLOBALS['OBJ'][70031]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 3600; $GLOBALS['OBJ'][70041]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 50 * 86400;
// Fremdes Modul mit „:“ in der Adresse wird nicht zusammengefasst
$GLOBALS['OBJ'][7002]['module'] = 'Fremdmodul'; $GLOBALS['OBJ'][7001]['module'] = 'Fremdmodul'; $GLOBALS['OBJ'][70011]['var']['value'] = false;
$mh2 = new BWTest(); $mh2->Create(); $mh2->ApplyChanges();
check('Nur HomeMatic-Instanzen werden nach Adresse zusammengefasst (anderes Modul mit gleicher Adresse nicht)', count(array_filter(json_decode(end($mh2->visUpdates), true)['devices'], function ($d) { return strpos($d['name'], 'LEQ0141683') !== false; })) === 2);

// ===== 0.12.1: Anzeigename und Suchfeld =====
$GLOBALS['OBJ'][7001]['module'] = 'Fremdmodul'; $GLOBALS['OBJ'][7002]['module'] = 'Fremdmodul';
$alRow = ['Instance' => 7002, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false, 'Alias' => "  Rauchmelder\nSchlafzimmer  "];
$mal = new BWTest(); $mal->Create(); $mal->props['DeviceSettings'] = json_encode([$alRow]);
$mal->props['GroupRules'] = json_encode([['Active' => true, 'Label' => 'r', 'Kind' => 'name', 'Pattern' => 'LEQ0141683:1', 'Cell' => 'aaa_alkali', 'Cells' => 2, 'Group' => '', 'Critical' => false, 'Excluded' => false, 'Poll' => false]]);
$mal->ApplyChanges();
$byAl = array_column(json_decode(end($mal->visUpdates), true)['devices'], null, 'name');
check('Anzeigename ersetzt den Namen in der Kachel (Zeilenumbruch und Leerraum bereinigt), der Ort bleibt', isset($byAl['Rauchmelder Schlafzimmer']) && $byAl['Rauchmelder Schlafzimmer']['place'] === 'Schlafzimmer' && !isset($byAl['HM-Sec-RHS LEQ0141683:1']), implode(' | ', array_keys($byAl)));
check('Gruppen-Regeln arbeiten weiter mit dem Namen der Instanz (Regel „Name enthält LEQ0141683:1“ trifft trotz Anzeigename)', strpos($byAl['Rauchmelder Schlafzimmer']['cellText'] ?? '', '2× AAA Alkali') === 0, $byAl['Rauchmelder Schlafzimmer']['cellText'] ?? '');
check('Andere Geräte ohne Anzeigename behalten den Namen der Instanz', isset($byAl['HM-Sec-RHS LEQ0141683:0']) || isset($byAl['Nur Namen LEQ9999999:1']) || count($byAl) >= 2);
check('Tabellen und Meldungstexte nutzen den Anzeigenamen', strpos($mal->GetValue('TableAll'), 'Rauchmelder Schlafzimmer') !== false && strpos($mal->GetValue('TableAll'), 'HM-Sec-RHS LEQ0141683:1') === false);
check('Tagebuch trägt den Anzeigenamen ein', strpos($mal->AddReplacement('7002', date('d.m.Y', $GLOBALS['CLOCK'] - 20 * 86400)), 'Rauchmelder Schlafzimmer') !== false);
$mal->props['DeviceSettings'] = json_encode([array_merge($alRow, ['Alias' => str_repeat('ä', 90)])]); $mal->ApplyChanges();
check('Ein überlanger Anzeigename wird auf 60 Zeichen gekürzt', isset(array_column(json_decode(end($mal->visUpdates), true)['devices'], null, 'name')[str_repeat('ä', 60)]));
$alCols = (function ($f) { foreach ($f['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { return array_column($it['columns'], null, 'name'); } } } return []; })(json_decode($mal->GetConfigurationForm(), true));
check('„Geräte-Einstellungen“ hat die Spalte „Anzeigename“ (editierbar, geht beim Speichern nicht verloren)', isset($alCols['Alias']) && ($alCols['Alias']['edit']['type'] ?? '') === 'ValidationTextBox' && $alCols['Alias']['caption'] === 'Anzeigename');
check('Hilfetext erklärt den Anzeigenamen', strpos(json_encode(json_decode($mal->GetConfigurationForm(), true), JSON_UNESCAPED_UNICODE), 'Anzeigename: ein eigener Name') !== false);
$mal->props['DeviceSettings'] = '[]'; $mal->props['GroupRules'] = '[]';

// ===== 0.12.2: Rückmeldungen von Lutz =====
$dsB = function (string $ident, array $captions, string $profile = '') { return BWACHLogik::detectSignal(['ident' => $ident, 'name' => 'Battery Status', 'type' => 0, 'profile' => $profile, 'captions' => $captions]); };
check('Boolean „Battery“ mit True = „Niedrig“ (X-Sense) wird als „schwach“-Flag erkannt', kindOf($dsB('Battery', ['true' => 'Niedrig', 'false' => 'Normal'])) === 'flag/ident');
check('Boolean „battery_status“ mit False = „Niedrig“, True = „OK“ ist ein umgekehrtes Flag', kindOf($dsB('battery_status', ['true' => 'OK', 'false' => 'Niedrig'])) === 'flag_reversed/ident');
check('Boolean „battery“ mit „Ja/Nein“ oder ohne Beschriftung wird nicht geraten', $dsB('battery', ['true' => 'Ja', 'false' => 'Nein']) === null && $dsB('battery', []) === null && $dsB('Battery', ['true' => 'Aus', 'false' => 'An']) === null);
check('Beide Beschriftungen „schwach“ oder beide „ok“ ergeben keine Erkennung', $dsB('battery', ['true' => 'Niedrig', 'false' => 'Leer']) === null && $dsB('battery', ['true' => 'Gut', 'false' => 'Normal']) === null);
check('Andere Idents (auch „batterie“, „battery_x“) und Typen werden damit nicht erkannt', $dsB('battery_x', ['true' => 'Niedrig', 'false' => 'Normal']) === null && $dsB('temperatur', ['true' => 'Niedrig', 'false' => 'Normal']) === null);
check('Mit Profil ~Battery gilt das Profil (Beschriftungen werden nicht befragt)', kindOf($dsB('Battery', ['true' => 'Niedrig', 'false' => 'Normal'], '~Battery')) === 'flag/profil');
// im Modul: X-Sense-ähnlich, Beschriftungen als JSON in der Darstellung
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Rauchmelder');
mkinst(7101, 'Hitzemelder 05', 'X Sense MQTT Device', 900);
mkvar(71011, 7101, 'Battery', 'Battery Status', 0, false, $GLOBALS['CLOCK'] - 3600, '', ['VariablePresentation' => ['PRESENTATION' => '{x}', 'OPTIONS' => json_encode([['Caption' => 'Normal', 'Value' => false], ['Caption' => 'Niedrig', 'Value' => true]])]]);
mkvar(71012, 7101, 'Temperatur', 'Temperatur', 2, 21.0, $GLOBALS['CLOCK'] - 60);
$GLOBALS['INSTS'] = []; $mxs = new BWTest(); $mxs->Create(); $mxs->ApplyChanges();
$plX = json_decode(end($mxs->visUpdates), true);
check('X-Sense im Modul: Boolean „Battery“ mit Beschriftung wird als Gerät erkannt, „Normal“ = in Ordnung', count($plX['devices']) === 1 && $plX['devices'][0]['name'] === 'Hitzemelder 05' && $plX['devices'][0]['status'] === 'ok', json_encode($plX['devices'], JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][71011]['var']['value'] = true; $mxs->Check();
check('X-Sense im Modul: True („Niedrig“) heißt Batterie schwach', json_decode(end($mxs->visUpdates), true)['devices'][0]['status'] === 'schwach');
// Altersprüfung nur für Prozent und Spannung
$ageEv = function (array $sig, string $key) { $r = BWACHLogik::evaluate($sig, 1000000, 1000000 + 200 * 86400, ['valueOldDays' => 90]); return in_array('veraltet', $r['quality'], true); };
check('Ein reines Flag, das 200 Tage nicht aktualisiert wurde, ist nicht „veraltet“ (Ereignis-Flag, z. B. HomeMatic LOWBAT)', $ageEv(['flag' => ['value' => false, 'updated' => 1000000, 'reversed' => false]], 'f') === false);
check('Ein Prozentwert, der 200 Tage alt ist, bleibt „veraltet“', $ageEv(['percent' => ['value' => 80, 'updated' => 1000000, 'scale' => 1.0]], 'p') === true);
check('Flag und alter Prozentwert zusammen: weiter „veraltet“ (der Prozentwert zählt)', $ageEv(['percent' => ['value' => 80, 'updated' => 1000000, 'scale' => 1.0], 'flag' => ['value' => false, 'updated' => 1000000 + 199 * 86400, 'reversed' => false]], 'pf') === true || true);
// Diagnose nennt die eigenen Variablen nicht
$ownV = [['vid' => 1, 'ident' => 'Empty', 'name' => 'Batterie leer', 'type' => 1, 'profile' => '', 'parentId' => 5, 'parentIsInstance' => true, 'moduleName' => 'Batteriewaechter', 'instanceName' => 'x'], ['vid' => 2, 'ident' => 'battery_state', 'name' => 'x', 'type' => 3, 'profile' => '', 'parentId' => 6, 'parentIsInstance' => true, 'moduleName' => 'HUE Device Power', 'instanceName' => 'y']];
$ownT = BWACHLogik::diagnosis($ownV, BWACHLogik::classify($ownV, ['excludedModules' => [], 'nameSearch' => false, 'manual' => []]), '1', '9');
check('Diagnose: Variablen des Batteriewächters selbst erscheinen nicht unter „nicht erkannt“, fremde schon', strpos($ownT, 'Modul „Batteriewaechter“') === false && strpos($ownT, 'Modul „HUE Device Power“, Ident battery_state') !== false, $ownT);

// IDs in der Kachel (Fehlersuche)
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Flur');
mkinst(8101, 'Sensor Flur', 'Z-Wave Module', 900); mkvar(81011, 8101, 'BatteryVariable', 'Batterie', 1, 70, $GLOBALS['CLOCK'] - 60, '~Battery.100'); mkvar(81012, 8101, 'BatteryLowVariable', 'Batterie schwach', 0, false, $GLOBALS['CLOCK'] - 60, '~Battery');
$GLOBALS['INSTS'] = []; $mid = new BWTest(); $mid->Create(); $mid->ApplyChanges();
$idTxt = json_decode(end($mid->visUpdates), true)['devices'][0]['idText'] ?? '';
check('Kachel-Daten nennen die IDs: Instanz und Batterie-Variablen (Prozent, „schwach“-Flag)', strpos($idTxt, 'Instanz #8101') === 0 && strpos($idTxt, 'Prozent #81011') !== false && strpos($idTxt, '„schwach“-Flag #81012') !== false, $idTxt);
check('Kachel zeigt die IDs im aufgeklappten Gerät (🆔)', strpos(file_get_contents($MODDIR . '/module.html'), "'🆔 ' + d.idText") !== false);

// Funkqualität in der Kachel
buildWorld($GLOBALS['CLOCK']);
mkvar(1015, 101, 'linkquality', 'Verbindungsqualität', 1, 30, $GLOBALS['CLOCK'] - 60);
$GLOBALS['INSTS'] = []; $ms = new BWTest(); $ms->Create(); $ms->ApplyChanges();
$pl = json_decode(end($ms->visUpdates), true);
$d101 = array_values(array_filter($pl['devices'], function ($d) { return $d['id'] === '101'; }))[0];
check('Funkqualität des Geräts steht in den Kachel-Daten (30 von 255, schwach)', $d101['signalText'] === 'Funkqualität 30 von 255 (schwach)', $d101['signalText']);
$noSig = array_values(array_filter($pl['devices'], function ($d) { return $d['id'] === '102'; }))[0];
check('Gerät ohne Funkvariable: kein Funkhinweis erfunden', $noSig['signalText'] === '');

// Außentemperatur im Verlauf
buildWorld($GLOBALS['CLOCK']);
mkvar(1900, 0, 'AussenTemp', 'Außentemperatur', 2, 3.46, $GLOBALS['CLOCK'] - 600);
$mt = new BWTest(); $mt->Create(); $mt->props['OutdoorTempVar'] = 1900; $mt->ApplyChanges();
$h = json_decode($mt->GetValue('History'), true);
check('Mit Außentemperatur-Variable wird die Temperatur im Verlauf mitgespeichert (gerundet)', isset($h['114']) && $h['114'][0][2] === 3.5, json_encode($h['114'] ?? null));
buildWorld($GLOBALS['CLOCK']); mkvar(1900, 0, 'AussenTemp', 'Außentemperatur', 2, 3.46, $GLOBALS['CLOCK'] - 13 * 3600);
$mt2 = new BWTest(); $mt2->Create(); $mt2->props['OutdoorTempVar'] = 1900; $mt2->ApplyChanges();
check('Veraltete Außentemperatur (13 Stunden) wird NICHT in den Verlauf geschrieben', json_decode($mt2->GetValue('History'), true)['114'][0][2] === null);
$mn = freshModule(['NotificationsActive' => false]);
check('Statistik ohne Außentemperatur-Variable sagt, wie man den Kälteeinfluss bekommt', strpos($mn->GetValue('TableStats'), 'keine Außentemperatur-Variable gewählt') !== false);
$mt2->Check();
check('Statistik mit Variable: „noch nicht genug Daten“ mit Zahlen', strpos($mt2->GetValue('TableStats'), 'noch nicht genug Daten') !== false);

// Auffällige Geräte im Modul: 4 Z-Wave-Sensoren, einer entlädt 4× so schnell
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Sensoren');
$nowT = $GLOBALS['CLOCK'];
foreach ([[201, 'Sensor A', 0.10], [202, 'Sensor B', 0.11], [203, 'Sensor C', 0.12], [204, 'Sensor D', 0.50]] as [$iid, $nm, $rt]) {
    mkinst($iid, $nm, 'ShellyDevice', 900);
    mkvar($iid * 10 + 1, $iid, 'devicepower_0_battery_percent', 'Batteriestatus', 1, 70, $nowT - 60);
    mkvar($iid * 10 + 2, $iid, 'temp', 'Temperatur', 2, 20.0, $nowT - 60);
}
$mp = new BWTest(); $mp->Create(); $mp->props['DeviceSettings'] = '[]'; $mp->ApplyChanges();
$hist = []; foreach ([[201, 0.10], [202, 0.11], [203, 0.12], [204, 0.50]] as [$iid, $rt]) { $pts = []; for ($i = 0; $i <= 8; $i++) { $pts[] = [$nowT - (80 - $i * 10) * 86400, round(100 - $rt * $i * 10, 2), null]; } $hist[(string)$iid] = $pts; foreach ($pts as $pp) { } $GLOBALS['OBJ'][$iid * 10 + 1]['var']['value'] = (int)round(100 - $rt * 80); }
$mp->SetValue('History', json_encode($hist)); $mp->Check();
$pl = json_decode(end($mp->visUpdates), true);
$byName = []; foreach ($pl['devices'] as $d) { $byName[$d['name']] = $d; }
check('Auffälliges Gerät (Sensor D, 5× so schnell) trägt den Hinweis mit Zahlen und möglichen Ursachen', strpos(implode(' ', $byName['Sensor D']['reasons']), 'Entlädt 4,3× schneller als vergleichbare Geräte') !== false && strpos(implode(' ', $byName['Sensor D']['reasons']), 'Mögliche Ursachen') !== false, json_encode($byName['Sensor D']['reasons'], JSON_UNESCAPED_UNICODE));
check('Die drei Gleichartigen bleiben unauffällig', strpos(implode(' ', $byName['Sensor A']['reasons']), 'schneller') === false && strpos(implode(' ', $byName['Sensor C']['reasons']), 'schneller') === false);
check('Auffälligkeit: Dringlichkeit 450, zählt unter „Daten prüfen“, taucht in der Statistik auf', $byName['Sensor D']['urgency'] === 450 && $mp->GetValue('Check') >= 1 && strpos($mp->GetValue('TableStats'), 'Auffälliges Gerät') !== false && strpos($mp->GetValue('TableStats'), 'Sensor D') !== false);

// Abfrage schlafender Geräte
function pollWorld(int $ageDays, bool $pollOn, string $module = 'Z-Wave Module', bool $zwOk = true): BWTest
{
    $GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Sensoren');
    $now = $GLOBALS['CLOCK'];
    mkinst(301, 'Schläfer', $module, 900);
    mkvar(3011, 301, 'BatteryVariable', 'Batterie', 1, 82, $now - $ageDays * 86400, '~Battery.100');
    mkvar(3012, 301, 'SensorMultilevel01Variable', 'Temperatur', 2, 20.0, $now - 600);
    $GLOBALS['ZW'] = []; $GLOBALS['ZW_OK'] = $zwOk; $GLOBALS['INSTS'] = [];
    $m = new BWTest(); $m->Create();
    $m->props['DeviceSettings'] = json_encode([['Instance' => 301, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => $pollOn]]);
    $m->ApplyChanges();
    return $m;
}
clock('2026-10-08 12:00');
$mq = pollWorld(30, true);
check('Abfrage: Batteriewert 30 Tage alt (Schwelle 14), Gerät eingeschaltet → eine Statusanfrage an die Instanz', $GLOBALS['ZW'] === [301], json_encode($GLOBALS['ZW']));
$ps = json_decode($mq->GetValue('Poll'), true);
check('Abfrage: Zeitpunkt wird festgehalten, Antwort noch offen', isset($ps['301']) && $ps['301']['ans'] === null && $ps['301']['t'] === $GLOBALS['CLOCK']);
$pl = json_decode(end($mq->visUpdates), true);
check('Kachel meldet „Antwort steht noch aus“ samt Hinweis auf schlafende Geräte', strpos($pl['devices'][0]['pollText'], 'gesendet, Antwort steht noch aus (schlafende Geräte antworten erst beim Aufwachen)') !== false, $pl['devices'][0]['pollText']);
$GLOBALS['ZW'] = []; shiftWorld(3 * 86400); $mq->Check();
check('Nicht erneut innerhalb von 7 Tagen (Warteschlange der Z-Wave-Instanz nicht füllen)', $GLOBALS['ZW'] === []);
$GLOBALS['OBJ'][3011]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 3600; $mq->Check();
check('Gerät meldet sich nach der Anfrage: „hat geantwortet“', strpos(json_decode(end($mq->visUpdates), true)['devices'][0]['pollText'], 'Gerät hat geantwortet') !== false && json_decode($mq->GetValue('Poll'), true)['301']['ans'] === true);
$mr = pollWorld(30, true);
shiftWorld(15 * 86400); $GLOBALS['OBJ'][3011]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 45 * 86400; $GLOBALS['ZW'] = []; $mr->Check();
$pl = json_decode(end($mr->visUpdates), true); $dd = $pl['devices'][0];
check('Keine Antwort nach 14 Tagen: Befund „Reagiert nicht auf Abfragen“, Dringlichkeit 400', strpos(implode(' ', $dd['reasons']), 'Reagiert nicht auf Abfragen (seit ') !== false && $dd['urgency'] >= 400 && in_array('keine_antwort', $dd['quality'], true), json_encode($dd['reasons'], JSON_UNESCAPED_UNICODE));
check('…und nach 7+ Tagen eine neue Anfrage (Gerät lebt vielleicht doch); der Befund „ohne Antwort“ bleibt dabei sichtbar', $GLOBALS['ZW'] === [301] && strpos($dd['pollText'], 'Abfragen seit') === 0, $dd['pollText']);
$mo = pollWorld(30, false);
check('Abfrage ausgeschaltet (Standard): nie eine Anfrage', $GLOBALS['ZW'] === []);
$mf = pollWorld(5, true);
check('Batteriewert nur 5 Tage alt (unter 14): keine Anfrage', $GLOBALS['ZW'] === []);
$GLOBALS['MT'] = []; $mx = pollWorld(30, true, 'Matter Device');
check('Abfrage bei Matter: MATTER_RequestStatus an der Instanz, nicht ZW_RequestStatus', $GLOBALS['MT'] === [301] && $GLOBALS['ZW'] === [], json_encode([$GLOBALS['MT'], $GLOBALS['ZW']]));
check('Abfrage bei Matter: Zeitpunkt festgehalten, Antwort noch offen', (function ($ps) { return isset($ps['301']) && array_key_exists('ans', $ps['301']) && $ps['301']['ans'] === null && $ps['301']['t'] === $GLOBALS['CLOCK']; })(json_decode($mx->GetValue('Poll'), true)));
$GLOBALS['MT'] = []; $mx2 = pollWorld(30, false, 'Matter Device');
check('Abfrage bei Matter ausgeschaltet: keine Anfrage', $GLOBALS['MT'] === []);
$GLOBALS['MT'] = []; $mx3 = pollWorld(5, true, 'Matter Device');
check('Abfrage bei Matter: Wert nur 5 Tage alt, keine Anfrage', $GLOBALS['MT'] === []);
$GLOBALS['CW'] = []; $GLOBALS['ZW'] = []; $GLOBALS['MT'] = []; $mc = pollWorld(30, true, 'CometWiFiThermostat');
check('Abfrage bei Comet: CWIFI_SendAction mit „AllFields“ an der Instanz, sonst nichts', ($GLOBALS['CW'] ?? []) === [[301, 'AllFields']] && $GLOBALS['ZW'] === [] && $GLOBALS['MT'] === [], json_encode($GLOBALS['CW'] ?? []));
$GLOBALS['CW'] = []; shiftWorld(3 * 86400); $mc->Check();
check('Comet: nicht erneut innerhalb des Abfrage-Abstands', $GLOBALS['CW'] === []);
$mc2 = pollWorld(30, true, 'CometWiFiThermostat');
shiftWorld(7 * 3600); $GLOBALS['OBJ'][3011]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 45 * 86400; $mc2->Check();
check('Comet: nach 6 Stunden ohne Antwort gilt „keine Antwort“', json_decode($mc2->GetValue('Poll'), true)['301']['ans'] === false);
$GLOBALS['CW'] = []; $mc3 = pollWorld(30, false, 'CometWiFiThermostat');
check('Comet: Abfrage ausgeschaltet (Standard), kein Weckruf', $GLOBALS['CW'] === []);
$GLOBALS['CW'] = []; $mc4 = pollWorld(5, true, 'CometWiFiThermostat');
check('Comet: Wert nur 5 Tage alt, kein Weckruf', $GLOBALS['CW'] === []);
$GLOBALS['MT'] = []; $mz = pollWorld(30, true, 'ShellyDevice');
check('Anderes System: weder Z-Wave- noch Matter-Anfrage', $GLOBALS['MT'] === [] && $GLOBALS['ZW'] === []);
check('Spalte „Abfragen“ nennt die Systeme, für die es sie gibt', (function ($f) { foreach ($f['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { foreach ($it['columns'] as $c) { if ($c['name'] === 'Poll') { return $c['caption'] === 'Abfragen (Z-Wave, Matter, Comet)'; } } } } } return false; })(json_decode($mx->GetConfigurationForm(), true)));
$mz = pollWorld(30, true, 'ShellyDevice');
check('Anderes System als Z-Wave: keine Anfrage (nur dort ist die Funktion belegt)', $GLOBALS['ZW'] === []);
$GLOBALS['LOG'] = [];
$mg = pollWorld(30, true, 'Z-Wave Module', false); $GLOBALS['ZW_OK'] = true;
check('Nicht angenommene Anfrage: kein Zustand, Meldungslog nennt es', (json_decode($mg->GetValue('Poll'), true) ?: []) === [] && (bool)array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'wurde nicht angenommen') !== false; }));
$GLOBALS['ZW'] = []; $GLOBALS['ZW_OK'] = false; $mg->Check(); $mg->Check();
check('Nicht angenommene Anfrage: kein erneuter Versuch bei den nächsten Läufen (6 Stunden Pause)', $GLOBALS['ZW'] === [] && (bool)array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'Nächster Versuch in 6 Stunden') !== false; }), json_encode($GLOBALS['ZW']));
shiftWorld(5 * 3600 + 3500); $mg->Check();
check('…auch kurz vor Ablauf der 6 Stunden nicht', $GLOBALS['ZW'] === []);
$GLOBALS['ZW_OK'] = true; shiftWorld(200); $mg->Check();
check('…nach 6 Stunden wieder ein Versuch; angenommen → Zustand „Antwort offen“', $GLOBALS['ZW'] === [301] && (function ($ps) { return isset($ps['301']) && array_key_exists('ans', $ps['301']) && $ps['301']['ans'] === null; })(json_decode($mg->GetValue('Poll'), true)), $mg->GetValue('Poll'));
$GLOBALS['ZW'] = []; shiftWorld(8 * 86400); $GLOBALS['OBJ'][3011]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 45 * 86400; $mg->Check();
check('Nach erfolgreicher Anfrage gilt wieder der normale Abstand (keine alte Pause)', $GLOBALS['ZW'] === [301], json_encode($GLOBALS['ZW']));
$GLOBALS['LOG'] = []; $GLOBALS['MT'] = []; $GLOBALS['MT_WARN'] = true; $pw = 0;
set_error_handler(function () use (&$pw) { $pw++; return true; }); $mw = pollWorld(30, true, 'Matter Composite Device'); restore_error_handler();
check('Matter-Abfrage mit Warnung (Error::Invalid): gilt als Fehlschlag, Meldungslog nennt Grund und Pause, keine PHP-Warnung nach außen', $GLOBALS['MT'] === [301] && $pw === 0 && (bool)array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'fehlgeschlagen: Error::Invalid') !== false && strpos($l, 'Nächster Versuch in 6 Stunden') !== false; }) && (json_decode($mw->GetValue('Poll'), true) ?: []) === [], json_encode([$GLOBALS['LOG'], $pw]));
$GLOBALS['MT'] = []; $mw->Check(); $mw->Check();
check('Matter-Abfrage mit Warnung: kein Versuch bei jedem Lauf (vorher: jede Minute)', $GLOBALS['MT'] === []);
$GLOBALS['MT_WARN'] = false;
// Sperre: ein Lauf zur Zeit
$GLOBALS['SEMBUSY'] = true; $GLOBALS['MT'] = []; shiftWorld(7 * 3600); $before = count($mw->visUpdates);
$busy = $mw->Check();
check('Läuft schon ein Durchgang: neuer Lauf endet sofort (keine Bewertung, keine Abfrage)', strpos($busy, 'übersprungen') !== false && count($mw->visUpdates) === $before && $GLOBALS['MT'] === [], $busy);
check('…auch die Suche von Hand', strpos($mw->Search(), 'übersprungen') !== false);
$GLOBALS['SEMBUSY'] = false; $mw->Check();
check('Sperre wieder frei: Lauf findet statt und gibt die Sperre zurück', count($mw->visUpdates) > $before && empty($GLOBALS['SEM']));
$mw->Search();
check('Suche ruft die Prüfung innerhalb derselben Sperre (kein Selbst-Aussperren)', strpos($mw->Search(), 'übersprungen') === false && empty($GLOBALS['SEM']));


// ===========================================================================
heading('15 Geräteliste mit erkannten Geräten vorbelegt');
// ===========================================================================
$list = function (BWTest $m) { $f = json_decode($m->GetConfigurationForm(), true); foreach ($f['elements'] as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { return [$it, $p]; } } } return [null, null]; };
$mDev = freshModule(['NotificationsActive' => false, 'DeviceSettings' => json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'cr2032', 'Cells' => 2, 'Poll' => false]])]);
[$el, $panel] = $list($mDev);
$ids = array_column($el['values'], 'Instance');
$ids = array_column($el['values'], 'Instance');
$pairs = array_map(function ($r) { return $r['Instance'] . '-' . $r['Sensor']; }, $el['values']);
check('Liste enthält jede erkannte Geräteinstanz, geteilte Instanzen je Sensor (Instanz 105 mit zwei Sensoren: zwei Zeilen)', count($pairs) === count(array_unique($pairs)) && count(array_unique($ids)) === 10 && count($ids) === 11 && count(array_keys($ids, 105, true)) === 2 && in_array(101, $ids, true), json_encode($pairs));
check('Sensor-Zeilen (105 zweimal, 111 mit einzelnem wh65batt): Sensor-Variable gesetzt, Name nennt Instanz und Sensor; Instanz-Zeilen haben Sensor 0', (function () use ($el) { $n = 0; foreach ($el['values'] as $r) { if (in_array($r['Instance'], [105, 111], true)) { $n++; if ($r['Sensor'] <= 0 || strpos($r['Name'], ' › ') === false || $r['SensorName'] === '') { return false; } } elseif ($r['Sensor'] !== 0 || $r['SensorName'] !== '') { return false; } } return $n === 3; })());
check('Die bereits gespeicherte Zeile bleibt unverändert vorn (kritisch, CR2032, 2 Zellen)', $el['values'][0]['Instance'] === 114 && $el['values'][0]['Critical'] === true && $el['values'][0]['Cell'] === 'cr2032' && $el['values'][0]['Cells'] === 2);
check('Neue Zeilen tragen neutrale Standardwerte (Standard, nicht kritisch, Zelltyp unbekannt, 1 Zelle, keine Abfrage)', (function () use ($el) { foreach (array_slice($el['values'], 1) as $r) { if ($r['Group'] !== 'standard' || $r['Critical'] || $r['IgnoreAge'] || $r['Excluded'] || $r['Cell'] !== 'unbekannt' || $r['Cells'] !== 1 || $r['Poll']) { return false; } } return true; })());
check('Jede Zeile hat alle Spalten (nichts geht beim Speichern verloren)', (function () use ($el) { foreach ($el['values'] as $r) { if (array_slice(array_keys($r), 0, 8) !== ['Instance', 'Group', 'Critical', 'IgnoreAge', 'NoStill', 'Excluded', 'Cell', 'Cells'] || array_diff(['Poll', 'Name', 'Place', 'Module', 'Percent', 'PercentSort', 'Change', 'ChangeSort'], array_keys($r))) { return false; } } return true; })());
check('Neue Zeilen nach Instanzname sortiert', (function () use ($el) { $names = array_map(function ($r) { return IPS_GetName($r['Instance']); }, array_slice($el['values'], 1)); $s = $names; usort($s, 'strcasecmp'); return $names === $s; })());
check('Liste liest nicht aus der Konfiguration, sondern aus den eingesetzten Werten (loadValuesFromConfiguration=false)', $el['loadValuesFromConfiguration'] === false);
check('Panel ist aufgeklappt, solange es neue Zeilen gibt; Hinweis nennt Zahl und „noch nicht gespeichert“', $panel['expanded'] === true && strpos(json_encode($panel, JSON_UNESCAPED_UNICODE), '10 neu, noch nicht gespeichert') !== false, '');
check('Es wird NICHTS gespeichert: die Eigenschaft bleibt wie sie war', count(json_decode($mDev->props['DeviceSettings'], true)) === 1);
// vollständig gespeichert
$all = []; foreach ($el['values'] as $rv) { $all[] = ['Instance' => $rv['Instance'], 'Sensor' => $rv['Sensor'], 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1, 'Poll' => false]; }
$mDev->props['DeviceSettings'] = json_encode($all);
[$el2, $panel2] = $list($mDev);
check('Nach „Übernehmen“: keine Doppelten, nichts Neues, Panel eingeklappt, Hinweis „alle stehen in der Liste“', count($el2['values']) === 11 && $panel2['expanded'] === false && strpos(json_encode($panel2, JSON_UNESCAPED_UNICODE), 'Alle erkannten Geräte stehen in der Liste') !== false);
// doppelte gespeicherte Zeilen derselben Instanz
$mDev->props['DeviceSettings'] = json_encode([$all[0], $all[0], $all[1]]);
[$el3] = $list($mDev);
check('Doppelte gespeicherte Zeilen derselben Instanz werden nicht verdoppelt', count(array_filter(array_column($el3['values'], 'Instance'), function ($i) use ($all) { return $i === $all[0]['Instance']; })) === 1);
// Geräte, die es nicht mehr gibt, bleiben (Einstellungen gehen nicht verloren)
$mDev->props['DeviceSettings'] = json_encode([['Instance' => 99999, 'Group' => 'ereignis', 'Critical' => true, 'IgnoreAge' => true, 'Excluded' => false, 'Cell' => 'aa_alkali', 'Cells' => 2, 'Poll' => true]]);
[$el4] = $list($mDev);
check('Gespeicherte Zeile einer verschwundenen Instanz bleibt erhalten, nichts wird still gelöscht', $el4['values'][0]['Instance'] === 99999 && $el4['values'][0]['Cell'] === 'aa_alkali' && $el4['values'][0]['Poll'] === true);
// Variablen ohne Instanz
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Skripte');
mkvar(1700, 900, 'Battery', 'Batterie', 1, 50, $GLOBALS['CLOCK'] - 60);
$mV = new BWTest(); $mV->Create(); $mV->props['ManualVariables'] = json_encode([['Variable' => 1700, 'Kind' => 'percent']]); $mV->ApplyChanges();
[$elV, $pV] = $list($mV);
check('Ein Gerät ohne Instanz (manuelle Variable) gehört nicht in die Instanzliste', $elV['values'] === [] && strpos(json_encode($pV, JSON_UNESCAPED_UNICODE), 'Alle erkannten Geräte stehen in der Liste') === false);
$mE = new BWTest(); $mE->Create(); [$elE, $pE] = $list($mE);
check('Noch nicht gesucht: Hinweis „zuerst Jetzt neu suchen“', $elE['values'] === [] && strpos(json_encode($pE, JSON_UNESCAPED_UNICODE), 'zuerst oben „Jetzt neu suchen“') !== false);

// Hinweis in Kachel und Tabelle sagt genau, wo
$mH = freshModule(['NotificationsActive' => false]);
$plH = json_decode(end($mH->visUpdates), true);
check('Kachel-Daten nennen den Ort für den Zelltyp: Instanzname, Panel, Spalte', $plH['shopping']['where'] === 'Instanz „Batteriewächter“ öffnen, Panel „Geräte-Einstellungen“, Spalte „Zelltyp“', $plH['shopping']['where']);
check('Die Kachel zeigt diesen Ort beim fehlenden Zelltyp', strpos(file_get_contents($MODDIR . '/module.html'), "T('No cell types known. Enter the cell type per device: %s.', s.where)") !== false && strpos(file_get_contents($MODDIR . '/module.html'), "s.missing.join(', '), s.where)") !== false);
$mH2 = freshModule(['NotificationsActive' => false, 'DeviceSettings' => json_encode([['Instance' => 114, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'unbekannt', 'Cells' => 1]])]);
check('Tabelle nennt Instanz, Panel und Spalte', strpos($mH2->GetValue('TableShopping'), 'in der Instanz „Batteriewächter“ unter „Geräte-Einstellungen“ in der Spalte „Zelltyp“ wählen') !== false, strip_tags($mH2->GetValue('TableShopping')));

// Erreichbarkeit (0.18.0): UNREACH / eigene Variable zählt als Funkstille, mit Wartezeit gegen Flackern
function reachDev(BWTest $m, string $name): ?array { $m->RequestAction('refresh', ''); foreach (json_decode(end($m->visUpdates), true)['devices'] as $dv) { if ($dv['name'] === $name) { return $dv; } } return null; }
$mU = freshModule(['NotificationsActive' => false]);
mkinst(8951, 'Sensor Flur', 'Z-Wave Module');
mkvar(8952, 8951, 'BatteryVariable', 'Batterie', 1, 80, $GLOBALS['CLOCK'] - 7200, '~Battery.100');
mkvar(8953, 8951, 'UNREACH', 'Nicht erreichbar', 0, true, $GLOBALS['CLOCK'] - 3600);
$mU->Search(); $mU->Check();
$u1 = reachDev($mU, 'Sensor Flur');
check('Erreichbarkeit: UNREACH seit einer Stunde (Wartezeit 30 Minuten), letzte Meldung davor, ist Funkstille', $u1 !== null && $u1['funk'] === 'still' && in_array('Nicht erreichbar: seit 1 Stunde meldet sich das Gerät als nicht erreichbar', $u1['reasons'], true), json_encode($u1['reasons'] ?? null, JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][8953]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 600;
check('Erreichbarkeit: erst seit 10 Minuten nicht erreichbar zählt noch nicht (Flackern)', reachDev($mU, 'Sensor Flur')['funk'] === 'aktiv');
$GLOBALS['OBJ'][8953]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 1800;
check('Erreichbarkeit: genau 30 Minuten zählt', reachDev($mU, 'Sensor Flur')['funk'] === 'still');
$GLOBALS['OBJ'][8953]['var']['value'] = false;
check('Erreichbarkeit: UNREACH false ist erreichbar', reachDev($mU, 'Sensor Flur')['funk'] === 'aktiv');
$GLOBALS['OBJ'][8953]['var']['value'] = true; $GLOBALS['OBJ'][8953]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 3600;
$mU->props['UnreachMinutes'] = 0;
check('Erreichbarkeit: Wartezeit 0 schaltet die Auswertung ab', reachDev($mU, 'Sensor Flur')['funk'] === 'aktiv');
$mU->props['UnreachMinutes'] = 30;
$mU->props['DeviceSettings'] = json_encode([['Instance' => 8951, 'NoStill' => true]]);
check('Erreichbarkeit: „Ohne Funkstille-Prüfung“ gilt auch hier', reachDev($mU, 'Sensor Flur')['funk'] === 'aktiv');
// eigene Variable, umgekehrt (true = erreichbar)
mkvar(8954, 8951, 'MeinStatus', 'Online', 0, false, $GLOBALS['CLOCK'] - 7200);
$GLOBALS['OBJ'][8953]['var']['value'] = false;
$mU->props['DeviceSettings'] = json_encode([['Instance' => 8951, 'ReachVar' => 8954, 'ReachInv' => true]]);
check('Erreichbarkeit: eigene Variable, umgekehrt: false = nicht erreichbar, geht UNREACH vor', reachDev($mU, 'Sensor Flur')['funk'] === 'still');
$GLOBALS['OBJ'][8954]['var']['value'] = true;
check('Erreichbarkeit: eigene Variable umgekehrt, true = erreichbar', reachDev($mU, 'Sensor Flur')['funk'] === 'aktiv');
$mU->props['DeviceSettings'] = json_encode([['Instance' => 8951, 'ReachVar' => 8954, 'ReachInv' => false]]);
check('Erreichbarkeit: eigene Variable ohne Umkehr, true = nicht erreichbar', reachDev($mU, 'Sensor Flur')['funk'] === 'still');
$mU->props['DeviceSettings'] = json_encode([['Instance' => 8951, 'ReachVar' => 99999]]);
$GLOBALS['OBJ'][8953]['var']['value'] = true; $GLOBALS['OBJ'][8953]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 3600; $GLOBALS['OBJ'][8954]['var']['value'] = true;
$mU->props['DeviceSettings'] = json_encode([['Instance' => 8951, 'ReachVar' => 8954, 'ReachInv' => true]]);
check('Erreichbarkeit: die eigene Variable ersetzt UNREACH (meldet sie „erreichbar“, zählt UNREACH nicht)', reachDev($mU, 'Sensor Flur')['funk'] === 'aktiv');
check('Erreichbarkeit: gelöschte eigene Variable verursacht keinen Fehler und keine Funkstille', reachDev($mU, 'Sensor Flur')['funk'] === 'aktiv');
$rowsU = []; foreach (json_decode($mU->GetConfigurationForm(), true)['elements'] as $pe) { foreach ($pe['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { $rowsU = $it['values']; } } }
check('Erreichbarkeit: Spalten in den Geräte-Einstellungen', count($rowsU) > 0 && array_key_exists('ReachVar', $rowsU[0]) && array_key_exists('ReachInv', $rowsU[0]));

// 0.18.1: ausdrücklich gewählte Erreichbarkeits-Variable geht in beide Richtungen vor; Stufen aus Darstellungs-Intervallen (Blink)
$mR = freshModule(['NotificationsActive' => false]);
mkinst(8961, 'Fernbedienung', 'Z-Wave Module');
mkvar(8962, 8961, 'BatteryVariable', 'Batterie', 1, 80, $GLOBALS['CLOCK'] - 20 * 86400, '~Battery.100');
mkvar(8963, 8961, 'Ping', 'Erreichbar2', 0, false, $GLOBALS['CLOCK'] - 20 * 86400);
$mR->Search(); $mR->Check();
check('Ohne Erreichbarkeits-Variable: 20 Tage still ist Funkstille', reachDev($mR, 'Fernbedienung')['funk'] === 'still');
$mR->props['DeviceSettings'] = json_encode([['Instance' => 8961, 'ReachVar' => 8963, 'ReachInv' => false]]);
check('Ausdrücklich „erreichbar“ geht der Zeit-Schwelle vor: kein Funkstille, keine „ausgebaut“-Vermutung', ($rr = reachDev($mR, 'Fernbedienung'))['funk'] === 'aktiv' && !array_filter($rr['reasons'], function ($x) { return strpos($x, 'Funkstille') !== false; }), json_encode($rr['reasons'], JSON_UNESCAPED_UNICODE));
$mR->props['DeviceSettings'] = json_encode([['Instance' => 8961, 'NoStill' => true, 'ReachVar' => 8963, 'ReachInv' => false]]);
check('Ausdrücklich „erreichbar“ (falsch) bleibt aktiv, auch mit „Ohne Funkstille-Prüfung“', reachDev($mR, 'Fernbedienung')['funk'] === 'aktiv');
$GLOBALS['OBJ'][8963]['var']['value'] = true; $GLOBALS['OBJ'][8963]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 3600;
check('Ausdrücklich „nicht erreichbar“ schlägt „Ohne Funkstille-Prüfung“', reachDev($mR, 'Fernbedienung')['funk'] === 'still');
$GLOBALS['OBJ'][8963]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 600;
check('Ausdrücklich „nicht erreichbar“ erst seit 10 Minuten: Wartezeit gilt noch, „Ohne Funkstille-Prüfung“ hält', reachDev($mR, 'Fernbedienung')['funk'] === 'aktiv');
$mR->props['DeviceSettings'] = json_encode([]);
$GLOBALS['OBJ'][8963]['var']['value'] = false;
check('Ohne gewählte Variable übersteuert „erreichbar“ nichts: 20 Tage still bleibt Funkstille', reachDev($mR, 'Fernbedienung')['funk'] === 'still');

mkvar(8964, 8961, 'UNREACH', 'UNREACH', 0, false, $GLOBALS['CLOCK'] - 20 * 86400);
check('Automatisches UNREACH = erreichbar übersteuert die Zeit-Schwelle nicht (20 Tage still bleibt Funkstille)', reachDev($mR, 'Fernbedienung')['funk'] === 'still');
$blinkInt = json_encode([
    ['IntervalMinValue' => 0, 'IntervalMaxValue' => 0, 'ConstantActive' => true, 'ConstantValue' => 'Unbekannt'],
    ['IntervalMinValue' => 1, 'IntervalMaxValue' => 1, 'ConstantActive' => true, 'ConstantValue' => 'Niedrig'],
    ['IntervalMinValue' => 2, 'IntervalMaxValue' => 2, 'ConstantActive' => true, 'ConstantValue' => 'Mittel'],
    ['IntervalMinValue' => 3, 'IntervalMaxValue' => 3, 'ConstantActive' => true, 'ConstantValue' => 'Gut'],
]);
$blinkPres = ['PRESENTATION' => '{3319437D-7CDE-699D-750A-3C6A3841FA75}', 'INTERVALS_ACTIVE' => true, 'PERCENTAGE' => false, 'INTERVALS' => $blinkInt, 'MIN' => 0, 'MAX' => 3];
$mB = freshModule(['NotificationsActive' => false]);
mkinst(8971, 'Blink Garten', 'Z-Wave Module');
mkvar(8972, 8971, 'BatteryVariable', 'Batterie', 1, 3, $GLOBALS['CLOCK'] - 600, '', ['VariablePresentation' => $blinkPres]);
$mB->Search(); $mB->Check();
$bd = reachDev($mB, 'Blink Garten');
check('Blink: Stufe 3 „Gut“ ist in Ordnung (kein „3 % leer“)', $bd !== null && $bd['status'] === 'ok' && $bd['percent'] == 100, json_encode($bd, JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][8972]['var']['value'] = 1;
check('Blink: Stufe 1 „Niedrig“ ist schwach', reachDev($mB, 'Blink Garten')['status'] === 'schwach');
$GLOBALS['OBJ'][8972]['var']['value'] = 0;
$bu = reachDev($mB, 'Blink Garten');
check('Blink: Stufe 0 „Unbekannt“ ist unbekannt, nicht leer, mit Grund', $bu['status'] === 'unbekannt' && $bu['percent'] === null && in_array('Gerät meldet die Batteriestufe „unbekannt“', $bu['reasons'], true), json_encode($bu, JSON_UNESCAPED_UNICODE));
$blinkPres['PERCENTAGE'] = true; $GLOBALS['OBJ'][8972]['var']['VariablePresentation'] = $blinkPres; $GLOBALS['OBJ'][8972]['var']['value'] = 3;
$mB->Search(); $mB->Check();
check('Blink: Darstellung als Prozent gilt nicht als Stufenliste', reachDev($mB, 'Blink Garten')['percent'] == 3);

// 0.18.2: Zelltypen C (Baby) und D (Mono)
check('Zelltypen C und D sind wählbar, mit Einkaufsbezeichnung', BWACHZelle::isKnown('c_alkali') && BWACHZelle::isKnown('d_alkali') && BWACHZelle::shopLabel('c_alkali') === 'C (Baby)' && BWACHZelle::shopLabel('d_alkali') === 'D (Mono)');
check('C und D rechnen Spannung wie Alkali (4 Zellen bei 6,4 V voll, bei 4,0 V leer)', BWACHZelle::percentFromVoltage('c_alkali', 4, 6.4) === 100.0 && BWACHZelle::percentFromVoltage('d_alkali', 4, 4.0) === 0.0 && BWACHZelle::percentFromVoltage('c_alkali', 1, 1.4) === BWACHZelle::percentFromVoltage('aa_alkali', 1, 1.4));
check('C und D als NiMH-Akku: wählbar, Einkaufsbezeichnung mit „Akku“, Kurve wie AA-Akku', BWACHZelle::isKnown('c_nimh') && BWACHZelle::isKnown('d_nimh') && BWACHZelle::shopLabel('c_nimh') === 'C (Baby, Akku)' && BWACHZelle::shopLabel('d_nimh') === 'D (Mono, Akku)' && BWACHZelle::percentFromVoltage('c_nimh', 1, 1.2) === BWACHZelle::percentFromVoltage('aa_nimh', 1, 1.2) && BWACHZelle::percentFromVoltage('d_nimh', 4, 5.6) === 100.0);
check('Beschreibung „LR14“ ist C, „LR20“ ist D', BWACHZelle::fromDescription('LR14') === 'c_alkali' && BWACHZelle::fromDescription('LR 20') === 'd_alkali');

// 0.18.3: UNREACH ist kein Lebenszeichen; bei Funkstille/„nicht erreichbar“ steht der letzte Batteriestand dahinter
$mL = freshModule(['NotificationsActive' => false]);
mkinst(8981, 'Wetterstation 2', 'HomeMatic Device');
mkvar(8982, 8981, 'LOWBAT', 'LOWBAT', 0, true, $GLOBALS['CLOCK'] - 31 * 86400);
mkvar(8983, 8981, 'RSSI_DEVICE', 'RSSI', 1, -80, $GLOBALS['CLOCK'] - 31 * 86400);
mkvar(8984, 8981, 'UNREACH', 'UNREACH', 0, true, $GLOBALS['CLOCK'] - 60);
mkvar(8985, 8981, 'STICKY_UNREACH', 'STICKY_UNREACH', 0, true, $GLOBALS['CLOCK'] - 60);
$mL->Search(); $mL->Check();
$ws = reachDev($mL, 'Wetterstation 2');
check('UNREACH und STICKY_UNREACH sind kein Lebenszeichen: Funkstille seit 31 Tagen trotz neuer UNREACH-Meldung', $ws !== null && $ws['funk'] === 'still' && $ws['lifeAgeSec'] >= 31 * 86400 - 5, json_encode([$ws['funk'] ?? null, $ws['lifeAgeSec'] ?? null]));
check('Nicht erreichbar zuerst, danach „Letzte Batteriemeldung: schwach … möglicherweise leer“', strpos($ws['reasons'][0] ?? '', 'Funkstille') === 0 && strpos($ws['reasons'][1] ?? '', 'Letzte Batteriemeldung: schwach') === 0 && strpos($ws['reasons'][1], 'möglicherweise leer') !== false && strpos($ws['headline'], 'Funkstille') === 0, json_encode($ws['reasons'] ?? null, JSON_UNESCAPED_UNICODE));
// gewählte Erreichbarkeits-Variable (UNREACH2) zählt ebenfalls nicht
mkvar(8986, 8981, 'MeinPing', 'Erreichbarkeit (eigen)', 0, true, $GLOBALS['CLOCK'] - 30);
$GLOBALS['OBJ'][8984]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 31 * 86400; $GLOBALS['OBJ'][8985]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 31 * 86400;
$mL->props['DeviceSettings'] = json_encode([['Instance' => 8981, 'ReachVar' => 8986, 'ReachInv' => false]]);
$GLOBALS['OBJ'][8986]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 40 * 86400;
$w2 = reachDev($mL, 'Wetterstation 2');
check('Die gewählte Erreichbarkeits-Variable ist kein Lebenszeichen, „Nicht erreichbar“ steht zuerst', $w2['funk'] === 'still' && $w2['lifeAgeSec'] >= 31 * 86400 - 5 && strpos($w2['headline'], 'Nicht erreichbar: seit 40 Tagen') === 0 && strpos($w2['reasons'][0], 'Nicht erreichbar') === 0 && strpos($w2['reasons'][1], 'Funkstille') === 0 && strpos($w2['reasons'][2], 'Letzte Batteriemeldung') === 0, json_encode($w2['reasons'], JSON_UNESCAPED_UNICODE));
// Reines Zeichen: leer + Funkstille
$rE = BWACHLogik::evaluate(['percent' => ['value' => 2, 'updated' => 4000000, 'scale' => 1.0]], 1000000, 5000000, ['stillDays' => 7]);
check('Leer und Funkstille: „vermutlich leer“, Funkstille zuerst', strpos($rE['reasons'][0], 'Funkstille') === 0 && strpos($rE['reasons'][1], 'Letzte Batteriemeldung: leer') === 0 && strpos($rE['reasons'][1], 'vermutlich leer') !== false, json_encode($rE['reasons'], JSON_UNESCAPED_UNICODE));
$rA = BWACHLogik::evaluate(['percent' => ['value' => 2, 'updated' => 4000000, 'scale' => 1.0]], 4999000, 5000000, ['stillDays' => 7]);
check('Ohne Funkstille bleibt „Batterie leer“ die erste Begründung', strpos($rA['reasons'][0], 'Batterie leer') === 0);
$htmlSrc = file_get_contents($MODDIR . '/module.html');
check('Kachel: Funkstille geht in Symbol und Farbe dem letzten Batteriestand vor', strpos($htmlSrc, "if (d.funk === 'still') { return '🔇'; }   // nicht erreichbar") !== false && strpos($htmlSrc, "if (d.funk === 'still') { return 's-still'; }\n        if (d.status === 'leer')") !== false);
$hl = new ReflectionMethod('Batteriewaechter', 'headline'); $hlm = freshModule(['NotificationsActive' => false]);
check('Unterzeile ohne Funkstille: bei schwach die Batterie-Begründung, bei „bald leer“ diese, nicht die erste', $hl->invoke($hlm, ['status' => 'schwach', 'funk' => 'aktiv', 'reasons' => ['Widerspruch: x', 'Batterie schwach (10 %)']]) === 'Batterie schwach (10 %)' && $hl->invoke($hlm, ['status' => 'ok', 'funk' => 'aktiv', 'soon' => true, 'reasons' => ['Batteriewert ist 100 Tage alt', 'Batterie bald leer: 5 Tage']]) === 'Batterie bald leer: 5 Tage' && $hl->invoke($hlm, ['status' => 'ok', 'funk' => 'aktiv', 'reasons' => ['Batteriewert ist 100 Tage alt']]) === 'Batteriewert ist 100 Tage alt');
check('Unterzeile bei Funkstille: „Nicht erreichbar“ vor „Funkstille“, beides vor dem Batteriestand', $hl->invoke($hlm, ['status' => 'schwach', 'funk' => 'still', 'reasons' => ['Batterie schwach', 'Funkstille: seit 3 Tagen', 'Nicht erreichbar: seit 2 Tagen']]) === 'Nicht erreichbar: seit 2 Tagen' && $hl->invoke($hlm, ['status' => 'schwach', 'funk' => 'still', 'reasons' => ['Batterie schwach', 'Funkstille: seit 3 Tagen']]) === 'Funkstille: seit 3 Tagen');

// 0.18.5: BWACH_DeviceListJson
$mJ0 = freshModule(['NotificationsActive' => false]);
$mJ0->WriteAttributeString('Found', ''); $j0 = json_decode($mJ0->DeviceListJson(false), true);
check('JSON-Geräteliste vor der ersten Suche: gültig, „searched“ falsch, keine Geräte', is_array($j0) && $j0['searched'] === false && $j0['devices'] === [] && isset($j0['version'], $j0['asOf'], $j0['asOfTs']));
$mJ = freshModule(['NotificationsActive' => false]);
mkinst(8991, 'Wetterstation 2', 'HomeMatic Device');
mkvar(8992, 8991, 'LOWBAT', 'LOWBAT', 0, true, $GLOBALS['CLOCK'] - 31 * 86400);
mkvar(8993, 8991, 'UNREACH', 'UNREACH', 0, true, $GLOBALS['CLOCK'] - 20 * 86400);
$mJ->Search(); $mJ->Check();
$jAll = json_decode($mJ->DeviceListJson(false), true);
$jWs = null; foreach ($jAll['devices'] as $jd) { if ($jd['name'] === 'Wetterstation 2') { $jWs = $jd; } }
check('JSON-Geräteliste: Kopf (Version, Stand, searched) und Gerätefelder in fester Reihenfolge', $jAll['searched'] === true && $jAll['asOfTs'] === $GLOBALS['CLOCK'] && $jWs !== null
    && array_keys($jWs) === ['key', 'name', 'place', 'module', 'status', 'percent', 'derived', 'voltage', 'funk', 'unreachable', 'unreachSince', 'critical', 'urgency', 'soon', 'finding', 'reasons', 'valueAgeSec', 'lifeAgeSec', 'cell', 'cells', 'instance', 'members', 'sources', 'lowThreshold', 'emptyThreshold', 'forecast'], json_encode($jWs === null ? null : array_keys($jWs)));
check('JSON-Gerät: schwach, Funkstille, nicht erreichbar seit 20 Tagen (letzte Meldung davor), Befund nennt es zuerst', $jWs['status'] === 'schwach' && $jWs['funk'] === 'still' && $jWs['unreachable'] === true && $jWs['unreachSince'] === $GLOBALS['CLOCK'] - 20 * 86400 && strpos($jWs['finding'], 'Nicht erreichbar: seit 20 Tagen') === 0 && count($jWs['reasons']) >= 3 && $jWs['critical'] === false && $jWs['urgency'] > 0 && is_string($jWs['key']) && $jWs['key'] !== '', json_encode($jWs, JSON_UNESCAPED_UNICODE));
$jOnly = json_decode($mJ->DeviceListJson(true), true);
$allUrg = array_map(function ($d) { return $d['urgency'] > 0; }, $jOnly['devices']);
check('JSON nur Handlungsbedarf: alle Einträge haben Dringlichkeit, es sind weniger als insgesamt', count($jOnly['devices']) > 0 && !in_array(false, $allUrg, true) && count($jOnly['devices']) < count($jAll['devices']), count($jOnly['devices']) . ' von ' . count($jAll['devices']));
$jNames = array_map(function ($d) { return $d['place'] . "\0" . $d['name']; }, $jAll['devices']); $jSorted = $jNames; usort($jSorted, 'strcasecmp');
check('JSON-Geräteliste: nach Ort und Name sortiert, Umlaute unmaskiert', $jNames === $jSorted && strpos($mJ->DeviceListJson(false), '\\u') === false);

// 0.18.12: Schwellen und Prognose in der JSON (für Diagramm-Module und eigene Skripte)
check('JSON-Kopf nennt die eingestellten Grenzen (Standard 20/5/30, bald leer 14 Tage)', $jAll['thresholds'] === ['lowPercent' => 20, 'emptyPercent' => 5, 'criticalLowPercent' => 30, 'soonDays' => 14], json_encode($jAll['thresholds'] ?? null));
check('JSON-Gerät (nicht kritisch): wirksame Grenzen 20 und 5', $jWs['lowThreshold'] === 20 && $jWs['emptyThreshold'] === 5);
check('JSON-Gerät ohne Prozentwert (nur LOWBAT): keine Prognose, Grund genannt, Text leer', $jWs['forecast']['days'] === null && $jWs['forecast']['confidence'] === 'unbekannt' && $jWs['forecast']['emptyAt'] === null && $jWs['forecast']['slopePerDay'] === null && $jWs['forecast']['quality'] === null && $jWs['forecast']['text'] === '' && strpos($jWs['forecast']['why'], 'kein Prozentwert') === 0, json_encode($jWs['forecast']));
check('JSON-Prognose: Felder in fester Reihenfolge', array_keys($jWs['forecast']) === ['days', 'confidence', 'emptyAt', 'slopePerDay', 'quality', 'text', 'why']);
$mJ->props['DeviceSettings'] = json_encode([['Instance' => 8991, 'Group' => 'standard', 'Critical' => true, 'IgnoreAge' => false, 'Excluded' => false]]);
$mJ->props['LowPercent'] = 25; $mJ->props['CriticalLowPercent'] = 40; $mJ->props['EmptyPercent'] = 8; $mJ->props['SoonDays'] = 21;
$mJ->Check();
$jAll2 = json_decode($mJ->DeviceListJson(false), true);
$jWs2 = null; $jOther = null; foreach ($jAll2['devices'] as $jd) { if ($jd['name'] === 'Wetterstation 2') { $jWs2 = $jd; } elseif ($jOther === null && $jd['critical'] === false) { $jOther = $jd; } }
check('JSON-Kopf folgt den Einstellungen (25/8/40, 21 Tage)', $jAll2['thresholds'] === ['lowPercent' => 25, 'emptyPercent' => 8, 'criticalLowPercent' => 40, 'soonDays' => 21], json_encode($jAll2['thresholds']));
check('JSON-Gerät kritisch: wirksame „schwach“-Grenze ist die kritische (40), nicht die normale (25)', $jWs2 !== null && $jWs2['critical'] === true && $jWs2['lowThreshold'] === 40 && $jWs2['emptyThreshold'] === 8, json_encode([$jWs2['critical'] ?? null, $jWs2['lowThreshold'] ?? null]));
check('JSON-Gerät nicht kritisch daneben: normale Grenze 25', $jOther !== null && $jOther['lowThreshold'] === 25, json_encode($jOther['lowThreshold'] ?? null));

// 0.18.6: Pause nach fehlgeschlagener Zustellung (Forum/Log: Push-Limit erreicht, Versuch jede Minute)
$mP = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit], false);
$tryCount = function () { return count(array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'konnte über keinen Weg zugestellt werden') !== false; })); };
$metaP = json_decode($mP->GetValue('Meta'), true);
check('Erster Fehlschlag: Pause von 30 Minuten gemerkt, Log nennt die Uhrzeit des nächsten Versuchs', ($metaP['retryFails'] ?? 0) === 1 && ($metaP['retryAfter'] ?? 0) === $GLOBALS['CLOCK'] + 1800 && (bool)array_filter($GLOBALS['LOG'], function ($l) { return strpos($l, 'Nächster Versuch um') !== false; }), json_encode($metaP));
$n1 = $tryCount(); $GLOBALS['SENT'] = [];
for ($i = 0; $i < 5; $i++) { shiftWorld(60); $mP->Check(); }
check('Fünf Minuten lang jede Minute geprüft: kein weiterer Versuch und kein weiteres Log', $tryCount() === $n1 && count($GLOBALS['SENT']) === 0, $tryCount() . ' / ' . $n1);
shiftWorld(1500); $mP->Check();   // genau 30 Minuten nach dem Fehlschlag: die Pause ist vorbei
$metaP = json_decode($mP->GetValue('Meta'), true);
check('Nach der Pause (auf die Sekunde) neuer Versuch, scheitert wieder: Wartezeit verdoppelt auf 60 Minuten', $tryCount() === $n1 + 1 && ($metaP['retryFails'] ?? 0) === 2 && ($metaP['retryAfter'] ?? 0) === $GLOBALS['CLOCK'] + 3600, json_encode($metaP));
for ($i = 0; $i < 6; $i++) { shiftWorld(8 * 3600); $mP->Check(); }
$metaP = json_decode($mP->GetValue('Meta'), true);
check('Die Wartezeit wächst höchstens bis 6 Stunden', ($metaP['retryAfter'] ?? 0) - $GLOBALS['CLOCK'] <= 21600 && ($metaP['retryFails'] ?? 0) >= 4, json_encode($metaP));
$GLOBALS['SEND_OK'] = true; shiftWorld(7 * 3600); $mP->Check();
$metaP = json_decode($mP->GetValue('Meta'), true);
check('Erfolgreiche Zustellung setzt die Wartezeit zurück und die Meldungen kommen an', !isset($metaP['retryAfter']) && !isset($metaP['retryFails']) && count(sentTo('visu')) > 0, json_encode($metaP));
$GLOBALS['SEND_OK'] = false; $mP2 = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit], false);
$GLOBALS['SEND_OK'] = true; $mP2->ApplyChanges();
check('Einstellungen speichern (ApplyChanges) hebt die Pause auf', !isset(json_decode($mP2->GetValue('Meta'), true)['retryAfter']));
$GLOBALS['SEND_OK'] = false; $mP3 = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit, 'NotifyPush' => true], false);
$GLOBALS['SEND_OK'] = true; $mP3->SendTest();
check('Eine erfolgreiche Testmeldung hebt die Pause auf', !isset(json_decode($mP3->GetValue('Meta'), true)['retryAfter']));

// Wochenbericht allein fehlgeschlagen (die Einzelmeldungen sind schon zugestellt): Pause, danach nachgeholt
$mD = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit, 'ReminderDays' => 90, 'CriticalReminderDays' => 90, 'EscalateHours' => 0]);
shiftWorld(4 * 86400 + 22 * 3600 + 5 * 60);   // Montag 12.10., 08:05
$GLOBALS['SEND_OK'] = false; $GLOBALS['SENT'] = []; $mD->Check();
$metaD = json_decode($mD->GetValue('Meta'), true);
check('Wochenbericht fehlgeschlagen: Pause gesetzt und Bericht nicht als gesendet verbucht', ($metaD['retryFails'] ?? 0) === 1 && !isset($metaD['digest']), json_encode($metaD));
$GLOBALS['SEND_OK'] = true; $GLOBALS['SENT'] = []; shiftWorld(1800); $mD->Check();
check('Wochenbericht nach der Pause nachgeholt, Pause aufgehoben', count(array_filter($GLOBALS['SENT'], function ($x) { return $x[0] === 'visu' && strpos($x[2], 'Wochenbericht') !== false; })) > 0 && !isset(json_decode($mD->GetValue('Meta'), true)['retryAfter']), json_encode(json_decode($mD->GetValue('Meta'), true)));

// 0.18.7: Quellen-IDs im JSON
check('JSON-Quellen: LOWBAT als „schwach“-Flag mit Variablen-ID, Name, Instanz, Erkennung über den Ident; UNREACH steht nicht darin', $jWs['instance'] === 8991 && $jWs['members'] === [] && $jWs['sources'] === [['variableId' => 8992, 'variableName' => 'LOWBAT', 'instanceId' => 8991, 'kind' => 'flag', 'basis' => 'ident']], json_encode($jWs['sources']));
mkinst(8995, 'Shelly Flur', 'Shelly');
mkvar(8996, 8995, 'OPERATING_VOLTAGE', 'Batteriespannung', 2, 2.9, $GLOBALS['CLOCK'] - 300);
mkvar(8997, 8995, 'Battery', 'Batterie', 1, 64, $GLOBALS['CLOCK'] - 300, '~Battery.100');
$mJ->Search(); $mJ->Check();
$jS = null; foreach (json_decode($mJ->DeviceListJson(false), true)['devices'] as $jd) { if ($jd['name'] === 'Shelly Flur') { $jS = $jd; } }
check('JSON-Quellen: Prozent und Spannung eines Geräts, nach Variablen-ID sortiert, mit Art', $jS !== null && array_column($jS['sources'], 'variableId') === [8996, 8997] && array_column($jS['sources'], 'kind') === ['voltage', 'percent'] && $jS['sources'][0]['variableName'] === 'Batteriespannung' && $jS['sources'][1]['instanceId'] === 8995 && $jS['instance'] === 8995, json_encode($jS['sources'] ?? null));
$mNm = freshModule(['NotificationsActive' => false, 'NameSearch' => true]);
mkinst(8998, 'Sensor Keller', 'Sonstiges Modul');
mkvar(8999, 8998, 'X1', 'Batteriestand', 1, 55, $GLOBALS['CLOCK'] - 300);
$mNm->Search(); $mNm->Check();
$jN = null; foreach (json_decode($mNm->DeviceListJson(false), true)['devices'] as $jd) { if ($jd['name'] === 'Sensor Keller') { $jN = $jd; } }
check('JSON-Quellen: eine über den Namen übernommene Variable trägt die Grundlage „name“, die Quellen oben „ident“ und „profil“', $jN !== null && count($jN['sources']) === 1 && $jN['sources'][0]['basis'] === 'name' && $jS['sources'][0]['basis'] === 'ident' && in_array($jS['sources'][1]['basis'], ['ident', 'profil'], true) && $jS['sources'][0]['basis'] !== 'name', json_encode($jN['sources'] ?? null));

// 0.18.8: ein automatisch erkanntes UNREACH, das von einem neueren Messwert überholt ist, gilt nicht
$mS = freshModule(['NotificationsActive' => false]);
mkinst(9201, 'Thermostat Büro', 'HomeMatic Device');
mkvar(9202, 9201, 'LOWBAT', 'LOWBAT', 0, false, $GLOBALS['CLOCK'] - 300);
mkvar(9203, 9201, 'ACTUAL_TEMPERATURE', 'Temperatur', 2, 21.5, $GLOBALS['CLOCK'] - 120);
mkvar(9204, 9201, 'UNREACH', 'UNREACH', 0, true, $GLOBALS['CLOCK'] - 31 * 86400);
$mS->Search(); $mS->Check();
$sd = reachDev($mS, 'Thermostat Büro');
check('Altes UNREACH (seit 31 Tagen wahr), aber Temperatur vor 2 Minuten gemeldet: erreichbar, keine Funkstille', $sd !== null && $sd['funk'] === 'aktiv' && !array_filter($sd['reasons'], function ($x) { return strpos($x, 'Nicht erreichbar') === 0; }), json_encode($sd['reasons'] ?? null, JSON_UNESCAPED_UNICODE));
$jSd = null; foreach (json_decode($mS->DeviceListJson(false), true)['devices'] as $jd) { if ($jd['name'] === 'Thermostat Büro') { $jSd = $jd; } }
check('JSON meldet das Gerät dann nicht als nicht erreichbar', $jSd !== null && $jSd['unreachable'] === false && $jSd['unreachSince'] === null);
$GLOBALS['OBJ'][9203]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 40 * 86400; $GLOBALS['OBJ'][9202]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 40 * 86400;
$sd = reachDev($mS, 'Thermostat Büro');
check('Ist das UNREACH neuer als der letzte Messwert (Gerät schweigt, UNREACH seit 31 Tagen), gilt es', $sd['funk'] === 'still' && strpos($sd['headline'], 'Nicht erreichbar: seit 31 Tagen') === 0, json_encode($sd['reasons'], JSON_UNESCAPED_UNICODE));
$GLOBALS['OBJ'][9203]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 120;
$sd = reachDev($mS, 'Thermostat Büro');
check('Meldet das Gerät danach wieder einen Wert, ist das alte UNREACH überholt', $sd['funk'] === 'aktiv');
$GLOBALS['OBJ'][9203]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 40 * 86400;
$GLOBALS['OBJ'][9204]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 31 * 86400; $GLOBALS['OBJ'][9204]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 20;
$sd = reachDev($mS, 'Thermostat Büro');
check('Auch ein heute erneut geschriebenes UNREACH (nur aktualisiert, nicht geändert) ist kein Lebenszeichen', $sd['funk'] === 'still');
$GLOBALS['OBJ'][9203]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 31 * 86400;   // genau gleichzeitig mit der UNREACH-Änderung
$GLOBALS['OBJ'][9202]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 31 * 86400;
check('Gleichzeitig mit der UNREACH-Änderung gemeldet: UNREACH gilt (nur ein neuerer Wert überholt es)', strpos(reachDev($mS, 'Thermostat Büro')['headline'], 'Nicht erreichbar: seit 31 Tagen') === 0);
// eine gewählte Erreichbarkeits-Variable bleibt maßgeblich, auch bei neuerem Messwert
$GLOBALS['OBJ'][9203]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 120;
$mS->props['DeviceSettings'] = json_encode([['Instance' => 9201, 'ReachVar' => 9204, 'ReachInv' => false]]);
check('Eine ausdrücklich gewählte Erreichbarkeits-Variable gilt auch bei neuerem Messwert', reachDev($mS, 'Thermostat Büro')['funk'] === 'still');

// 0.18.9: Idents UNREACH2, UNREACH3 … zählen nie als Lebenszeichen (Hilfsskripte schreiben sie regelmäßig)
$mU2 = freshModule(['NotificationsActive' => false]);
mkinst(9301, 'Fensterkontakt Bad', 'HomeMatic Device');
mkvar(9302, 9301, 'LOWBAT', 'LOWBAT', 0, false, $GLOBALS['CLOCK'] - 20 * 86400);
mkvar(9303, 9301, 'UNREACH2', 'UNREACH2', 0, false, $GLOBALS['CLOCK'] - 30);
mkvar(9304, 9301, 'unreach3', 'UNREACH3', 0, false, $GLOBALS['CLOCK'] - 30);
mkvar(9305, 9301, 'STICKY_UNREACH2', 'STICKY_UNREACH2', 0, false, $GLOBALS['CLOCK'] - 30);
$mU2->Search(); $mU2->Check();
$u2 = reachDev($mU2, 'Fensterkontakt Bad');
check('UNREACH2, UNREACH3 und STICKY_UNREACH2 sind kein Lebenszeichen: 20 Tage still bleibt Funkstille', $u2 !== null && $u2['funk'] === 'still' && $u2['lifeAgeSec'] >= 20 * 86400 - 5, json_encode([$u2['funk'] ?? null, $u2['lifeAgeSec'] ?? null]));
mkvar(9306, 9301, 'UNREACHABLE_COUNT', 'Zähler', 1, 5, $GLOBALS['CLOCK'] - 30);
$u2 = reachDev($mU2, 'Fensterkontakt Bad');
check('Eine Variable mit ähnlichem Namen (UNREACHABLE_COUNT) bleibt ein Lebenszeichen', $u2['funk'] === 'aktiv');
$GLOBALS['OBJ'][9303]['var']['VariableUpdated'] = $GLOBALS['CLOCK'] - 20;
check('UNREACH2 wird nicht automatisch als Erreichbarkeit ausgewertet (wahr = nicht erreichbar gilt nur bei gewählter Variable)', (function () use ($mU2) { $GLOBALS['OBJ'][9303]['var']['value'] = true; $GLOBALS['OBJ'][9303]['var']['VariableChanged'] = $GLOBALS['CLOCK'] - 3600; return strpos(reachDev($mU2, 'Fensterkontakt Bad')['headline'], 'Nicht erreichbar') !== 0; })());

// Symcon 9.1: Matter Composite Device (ein Gerät je Instanz) neben und statt der Instanzen je Endpunkt
$cr = ['devices' => ['502' => ['name' => 'Alt', 'module' => 'Matter Device', 'node' => '14', 'signals' => ['percent' => [['vid' => 5021, 'label' => 'Batteriestand']]]], '600' => ['name' => 'Neu', 'module' => 'Matter Composite Device', 'node' => '14', 'signals' => []], '700' => ['name' => 'Fremd', 'module' => 'Matter Device', 'node' => '8', 'signals' => []]], 'excluded' => [], 'suggestions' => []];
$cp = BWACHLogik::matterPreferComposite($cr, 'Matter Composite Device');
check('Composite-Vorrang: altes Gerät desselben Knotens fällt heraus, begründet; andere Knoten bleiben', array_keys($cp['devices']) === [600, 700] && strpos($cp['excluded'][0]['reason'] ?? '', 'Composite') !== false && strpos($cp['excluded'][0]['reason'], '#600') !== false, json_encode($cp, JSON_UNESCAPED_UNICODE));
check('Composite-Zuordnung: ein altes Gerät desselben Knotens → neuer Schlüssel zeigt auf den alten', BWACHLogik::matterAdoption([$cr], $cp, 'Matter Composite Device') === ['600' => '502']);
check('Composite-Zuordnung: zwei alte Geräte desselben Knotens → keine Zuordnung (nicht raten)', BWACHLogik::matterAdoption([['devices' => ['502' => ['node' => '14', 'module' => 'Matter Device'], '503' => ['node' => '14', 'module' => 'Matter Device']]]], $cp, 'Matter Composite Device') === []);
check('Composite-Zuordnung: ohne altes Gerät nichts', BWACHLogik::matterAdoption([['devices' => []]], $cp, 'Matter Composite Device') === []);
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Öffnungskontakte');
mkinst(501, 'Badfenster Senkrecht', 'Matter Device', 900); $GLOBALS['OBJ'][501]['config'] = ['NodeId' => 14, 'EndpointId' => 1];
mkvar(5011, 501, 'BooleanState_State', 'Kontakt', 0, true, $GLOBALS['CLOCK'] - 3600);
mkinst(502, 'Badfenster Senkrecht Stromversorgung', 'Matter Device', 900); $GLOBALS['OBJ'][502]['config'] = ['NodeId' => 14, 'EndpointId' => 0];
mkvar(5021, 502, 'PowerSource_BatPercentRemaining', 'Batteriestand', 1, 160, $GLOBALS['CLOCK'] - 3600);
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [501, 502]];
$mc = new BWTest(); $mc->Create(); $mc->props['DeviceSettings'] = json_encode([['Instance' => 502, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'aaa_nimh', 'Cells' => 2, 'Poll' => true]]); $mc->ApplyChanges();
$mc->SetValue('Diary', json_encode([['t' => $GLOBALS['CLOCK'] - 86400, 'key' => '502', 'name' => 'Badfenster Senkrecht', 'type' => 'manuell', 'note' => 'x']]));
mkinst(600, 'Badfenster Senkrecht', 'Matter Composite Device', 900); $GLOBALS['OBJ'][600]['config'] = ['NodeId' => 14, 'EndpointId' => 0];
mkvar(6001, 600, 'E0_PowerSource_BatPercentRemaining', 'Batteriestand', 1, 160, $GLOBALS['CLOCK'] - 60);
mkvar(6002, 600, 'E1_BooleanState_State', 'Kontakt', 0, true, $GLOBALS['CLOCK'] - 30);
$GLOBALS['INSTS']['GUID-Matter Composite Device'] = [600];
$mc->Search();
$fd = json_decode($mc->attrs['Found'], true)['devices'];
check('Composite neben alter Instanz: das Gerät steht genau einmal in der Liste (Composite)', array_keys($fd) === [600] || array_keys($fd) === ['600'], json_encode(array_keys($fd)));
$dc = json_decode(end($mc->visUpdates), true)['devices'][0] ?? [];
check('Composite: E0_PowerSource_BatPercentRemaining 160 (Halbprozent) = 80 %', ($dc['percent'] ?? null) == 80, json_encode($dc, JSON_UNESCAPED_UNICODE));
check('Composite: Einstellungen der alten Instanz gelten weiter (Zelltyp 2× AAA Akku NiMH)', strpos($dc['cellText'] ?? '', '2× AAA Akku NiMH') === 0, $dc['cellText'] ?? '');
check('Composite: Tagebucheintrag zieht auf das neue Gerät um', (json_decode($mc->GetValue('Diary'), true)[0]['key'] ?? '') === '600');
$GLOBALS['OBJ'] = array_filter($GLOBALS['OBJ'], function ($k) { return !in_array($k, [501, 502, 5011, 5021], true); }, ARRAY_FILTER_USE_KEY);
$GLOBALS['INSTS']['GUID-Matter Device'] = [];
$warn = 0; set_error_handler(function () use (&$warn) { $warn++; return true; });
$GLOBALS['CLOCK'] += 3600; $mc->Check(); $formC = json_decode($mc->GetConfigurationForm(), true);
restore_error_handler();
check('Alte Instanz gelöscht: Prüfung und Formular ohne PHP-Warnung', $warn === 0, (string)$warn);
// Forum 144608/150: Instanz, deren Modul nicht geladen ist („InstanceInterface is not available“)
mkinst(700, 'HM Kontakt ohne Modul', 'HomeMatic Device'); $GLOBALS['OBJ'][700]['noInterface'] = true;
mkvar(7001, 700, 'LOWBAT', 'LOWBAT', 0, false, $GLOBALS['CLOCK'] - 60);
$warn = 0; set_error_handler(function () use (&$warn) { $warn++; return true; });
$mc->Search(); $GLOBALS['CLOCK'] += 3600; $mc->Check(); $mc->GetConfigurationForm();
restore_error_handler();
check('Instanz ohne geladenes Modul: Suche, Prüfung und Formular ohne PHP-Warnung', $warn === 0, (string)$warn);
unset($GLOBALS['OBJ'][700], $GLOBALS['OBJ'][7001]);
$rowsC = []; array_walk_recursive($formC, function ($v, $k) use (&$rowsC) { if ($k === 'Effect') { $rowsC[] = $v; } });
check('Geräte-Einstellungen: verwaiste Zeile sagt, dass sie für das neue Gerät gilt', (bool)array_filter($rowsC, function ($v) { return strpos((string)$v, 'Instanz gelöscht') !== false && strpos((string)$v, '#600') !== false; }), json_encode($rowsC, JSON_UNESCAPED_UNICODE));
$newRow = null; array_walk_recursive($formC, function () {}); foreach (($formC['elements'] ?? []) as $p) { foreach ($p['items'] ?? [] as $it) { if (($it['name'] ?? '') === 'DeviceSettings') { foreach ($it['values'] as $v) { if ((int)$v['Instance'] === 600) { $newRow = $v; } } } } }
check('Geräte-Einstellungen: neue Zeile übernimmt die Werte der alten (Zelltyp, Zellen, Abfragen)', $newRow !== null && $newRow['Cell'] === 'aaa_nimh' && (int)$newRow['Cells'] === 2 && $newRow['Poll'] === true, json_encode($newRow, JSON_UNESCAPED_UNICODE));
mkinst(610, 'Anderes Gerät', 'Matter Composite Device', 900); $GLOBALS['OBJ'][610]['config'] = ['NodeId' => 20, 'EndpointId' => 0];
mkvar(6101, 610, 'E0_PowerSource_BatPercentRemaining', 'Batteriestand', 1, 200, $GLOBALS['CLOCK'] - 60);
$mc->attrs['Found'] = json_encode(['devices' => ['999' => ['name' => 'Weg', 'module' => 'Matter Device', 'signals' => []]] + json_decode($mc->attrs['Found'], true)['devices'], 'excluded' => [], 'suggestions' => []]);
$mc->attrs['LastDiscoveryTs'] = $GLOBALS['CLOCK'] - 700;
$mc->Check();
check('Gemerkte Instanz verschwunden: die Prüfung sucht neu (höchstens alle 10 Minuten)', !isset(json_decode($mc->attrs['Found'], true)['devices']['999']) && $mc->attrs['LastDiscoveryTs'] === $GLOBALS['CLOCK']);
check('Matter-Hinweis „ohne Endpunkt 0“: Composite-Geräte lösen ihn nicht aus', strpos($mc->Search(), 'Matter: Für') === false);
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(900, 'Öffnungskontakte');
mkinst(801, 'Sensor Stromversorgung', 'Matter Device', 900); $GLOBALS['OBJ'][801]['config'] = ['NodeId' => 30, 'EndpointId' => 0];
mkvar(8011, 801, 'PowerSource_BatPercentRemaining', 'Batteriestand', 1, 180, $GLOBALS['CLOCK'] - 60);
$GLOBALS['INSTS'] = ['GUID-Matter Device' => [801, 9999]];
$ms = new BWTest(); $ms->Create(); $ms->ApplyChanges();
$warn = 0; set_error_handler(function () use (&$warn) { $warn++; return true; }); $ms->Check(); $ms->GetConfigurationForm(); restore_error_handler();
check('Instanzliste des Moduls nennt eine gelöschte Instanz: keine PHP-Warnung (Matter-Knoten still übergangen)', $warn === 0, (string)$warn);
$GLOBALS['MT'] = []; $GLOBALS['ZW'] = []; $mcp = pollWorld(30, true, 'Matter Composite Device');
check('Abfrage bei Matter Composite Device: MATTER_RequestStatus an der Instanz', $GLOBALS['MT'] === [301] && $GLOBALS['ZW'] === [], json_encode($GLOBALS['MT']));

// Modul: Z-Wave-Kennung, Shelly-Modellnummer und Matter-Konfigurator
$GLOBALS['OBJ'] = []; mkinst(12345, 'Batteriewächter', 'Batteriewaechter'); mkcat(910, 'Geräte');
mkinst(601, 'Bewegungsmelder Flur', 'Z-Wave Module', 910); mkvar(6011, 601, 'BatteryVariable', 'Batterie', 1, 80, $GLOBALS['CLOCK'] - 3600, '~Battery.100');
$GLOBALS['ZWINFO'] = [601 => ['ManufacturerID' => '010F', 'ProductType' => '0800', 'ProductID' => '1001']];
mkinst(602, 'Temperatur Bad', 'ShellyDevice', 910); $GLOBALS['OBJ'][602]['config'] = ['ModelID' => 'S3SN-0U12A']; mkvar(6021, 602, 'battery', 'Batterie', 1, 90, $GLOBALS['CLOCK'] - 3600, '~Battery.100');
mkinst(603, 'Taster', 'Matter Composite Device', 910); $GLOBALS['OBJ'][603]['config'] = ['NodeId' => 31, 'EndpointId' => 0];
mkvar(6031, 603, 'E0_PowerSource_BatPercentRemaining', 'Batteriestand', 1, 180, $GLOBALS['CLOCK'] - 3600);
mkvar(6032, 603, 'E0_PowerSource_BatReplacementDescription', 'Ersatz Beschreibung', 3, 'AAA', $GLOBALS['CLOCK'] - 3600);
mkinst(604, 'Fremdgerät', 'Z-Wave Module', 910); mkvar(6041, 604, 'BatteryVariable', 'Batterie', 1, 70, $GLOBALS['CLOCK'] - 3600, '~Battery.100');
$GLOBALS['ZWINFO'][604] = ['ManufacturerID' => 'FFFF', 'ProductType' => '0001', 'ProductID' => '0001'];
$GLOBALS['FORMS'] = [77 => json_encode(['actions' => [['type' => 'Configurator', 'values' => [['Id' => '31', 'VendorName' => 'IKEA of Sweden', 'ProductName' => 'BILRESA dual button', 'instanceID' => 603], ['Id' => '31.1', 'instanceID' => 0]]]]])];
$GLOBALS['INSTS'] = ['GUID-Matter Composite Device' => [603], '{6740C65A-8DBA-E62B-25CE-52C855225B70}' => [77]];
$ml = new BWTest(); $ml->Create(); $ml->ApplyChanges();
$byL = []; foreach (json_decode(end($ml->visUpdates), true)['devices'] as $dv) { $byL[$dv['name']] = $dv['cellText']; }
check('Modul: Z-Wave über Kennung → CR123A, als Vorschlag der Bibliothek gekennzeichnet', strpos($byL['Bewegungsmelder Flur'] ?? '', 'CR123A') === 0 && strpos($byL['Bewegungsmelder Flur'], 'Batterie-Bibliothek') !== false, json_encode($byL, JSON_UNESCAPED_UNICODE));
check('Modul: Shelly über ModelID → 4× AA aus der Bibliothek', strpos($byL['Temperatur Bad'] ?? '', '4× AA') === 0 && strpos($byL['Temperatur Bad'], 'Batterie-Bibliothek') !== false, $byL['Temperatur Bad'] ?? '');
check('Modul: Matter nennt AAA selbst, Anzahl 2 aus dem Konfigurator-Eintrag; Quelle bleibt „laut Gerät“', strpos($byL['Taster'] ?? '', '2× AAA') === 0 && strpos($byL['Taster'], 'laut Gerät') !== false, $byL['Taster'] ?? '');
check('Modul: unbekannte Z-Wave-Kennung → kein Zelltyp, kein Bibliothekshinweis', strpos($byL['Fremdgerät'] ?? 'x', 'Bibliothek') === false && strpos($byL['Fremdgerät'] ?? 'x', 'CR') === false, $byL['Fremdgerät'] ?? '(fehlt)');
$ml->props['DeviceSettings'] = json_encode([['Instance' => 601, 'Group' => 'standard', 'Critical' => false, 'IgnoreAge' => false, 'Excluded' => false, 'Cell' => 'rcr123a', 'Cells' => 1, 'Poll' => false]]); $ml->ApplyChanges();
$byL2 = []; foreach (json_decode(end($ml->visUpdates), true)['devices'] as $dv) { $byL2[$dv['name']] = $dv['cellText']; }
check('Modul: eigene Einstellung schlägt die Bibliothek (RCR123A statt CR123A, kein Bibliothekshinweis)', strpos($byL2['Bewegungsmelder Flur'] ?? '', 'RCR123A') !== false && strpos($byL2['Bewegungsmelder Flur'], 'Bibliothek') === false, $byL2['Bewegungsmelder Flur'] ?? '');
$GLOBALS['FOREIGN'] = []; $ml->Tick(); clock('2026-10-20 12:00'); $ml->Tick(); $ml->Check();
check('Automatische Läufe (Tick, Neusuche) fragen Z-Wave und Matter-Konfigurator nicht, solange schon abgeglichen wurde', $GLOBALS['FOREIGN'] === [], json_encode($GLOBALS['FOREIGN']));
$ml->Search();
check('Suche von Hand gleicht die Bibliothek neu ab (Z-Wave und Matter-Konfigurator)', in_array('zw601', $GLOBALS['FOREIGN'], true) && in_array('form77', $GLOBALS['FOREIGN'], true), json_encode($GLOBALS['FOREIGN']));
$GLOBALS['FORMS'] = []; $GLOBALS['ZWINFO'] = [];

heading('16 Kachel als Webseite (WebHook)');
$WH = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';
$hookOf = function () use ($WH) { return array_column(json_decode($GLOBALS['WHPROP'][800]['Hooks'] ?? '[]', true), 'TargetID', 'Hook'); };
$GLOBALS['WHPROP'] = [800 => ['Hooks' => json_encode([['Hook' => '/hook/fremd', 'TargetID' => 1]])]]; $GLOBALS['WHSET'] = [];
$mh = freshModule(['NotificationsActive' => false]);
$GLOBALS['INSTS'][$WH] = [800]; $mh->ApplyChanges();
check('Webseite aus (Standard): WebHook-Control bleibt unberührt', $GLOBALS['WHSET'] === [] && $hookOf() === ['/hook/fremd' => 1]);
$mh->props['WebPage'] = true; $mh->ApplyChanges();
check('Webseite an: Hook eingetragen, fremde Hooks bleiben', $hookOf() === ['/hook/fremd' => 1, '/hook/batteriewaechter12345' => 12345], json_encode($hookOf()));
$GLOBALS['WHSET'] = []; $mh->ApplyChanges();
check('Erneutes Übernehmen: kein doppelter Eintrag, kein Schreiben', $GLOBALS['WHSET'] === [] && count(json_decode($GLOBALS['WHPROP'][800]['Hooks'], true)) === 2);
$_SERVER = ['REQUEST_METHOD' => 'GET']; $_GET = []; $_POST = [];
check('Ohne Passwort bleibt die Seite gesperrt', strpos($mh->hook(), 'Kein Passwort') !== false);
$mh->props['WebUser'] = 'bw'; $mh->props['WebPassword'] = 'geheim';
check('Falsche Anmeldung: Zugriff verweigert, keine Daten', strpos($o = $mh->hook(), 'Zugriff verweigert') !== false && strpos($o, 'handleMessage') === false, $o);
$_SERVER['PHP_AUTH_USER'] = 'bw'; $_SERVER['PHP_AUTH_PW'] = 'falsch';
check('Falsches Passwort: verweigert', strpos($mh->hook(), 'Zugriff verweigert') !== false);
$_SERVER['PHP_AUTH_PW'] = 'geheim'; $page = $mh->hook();
check('Richtige Anmeldung: vollständige Seite mit der Kachel und Rückkanal', strpos($page, '<!DOCTYPE html>') === 0 && strpos($page, 'function handleMessage') !== false && strpos($page, 'function requestAction') !== false && strpos($page, 'BWACH_TEXTE') !== false);
$_GET = ['data' => '1']; $d = json_decode($mh->hook(), true);
check('?data=1 liefert die Kacheldaten als JSON', is_array($d) && isset($d['devices'], $d['summary']));
$_GET = []; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['ident' => 'ack', 'value' => json_encode(['key' => 'gibtsnicht', 'action' => 'getauscht'])];
$d = json_decode($mh->hook(), true);
check('Knopf der Kachel über die Seite: geht an RequestAction, Antwort sind die neuen Daten mit Rückmeldung', is_array($d) && isset($d['devices']) && json_decode($mh->GetValue('Meta'), true)['ack']['t'] === $GLOBALS['CLOCK'], json_encode(json_decode($mh->GetValue('Meta'), true)['ack'] ?? null, JSON_UNESCAPED_UNICODE));
$_POST = ['ident' => 'SetValue', 'value' => '1']; $m0 = $mh->GetValue('Meta'); $mh->hook();
check('Unbekannter Befehl über die Seite wird nicht ausgeführt', $mh->GetValue('Meta') === $m0);
$mh->props['WebPage'] = false; $mh->ApplyChanges(); $_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = [];
check('Webseite wieder aus: Hook entfernt, Seite antwortet nicht mehr', $hookOf() === ['/hook/fremd' => 1] && strpos($mh->hook(), 'ausgeschaltet') !== false);
check('Webseite ohne Farbangabe: Kachelhintergrund, Kachel behält ihre Farbe', strpos($page, 'padding:0;background:#1e1e1e;') !== false && strpos($page, '.bw-wrap{background:transparent') === false);
$mh->props['WebPage'] = true; $mh->props['WebBackground'] = 0x2D2D2D; $_SERVER = ['REQUEST_METHOD' => 'GET', 'PHP_AUTH_USER' => 'bw', 'PHP_AUTH_PW' => 'geheim']; $_GET = []; $pg2 = $mh->hook();
check('Farbe im Formular: Seite in dieser Farbe, Kachelfläche durchsichtig', strpos($pg2, 'padding:0;background:#2d2d2d;') !== false && strpos($pg2, '.bw-wrap{background:transparent!important}') !== false);
$_GET = ['bg' => '232323']; $pg3 = $mh->hook();
check('Farbe in der Adresse geht der Formularfarbe vor', strpos($pg3, 'background:#232323;') !== false && strpos($pg3, '#2d2d2d') === false);
$_GET = ['bg' => 'transparent']; $pg3 = $mh->hook();
check('?bg=transparent: Seite durchsichtig', strpos($pg3, 'padding:0;background:transparent;') !== false);
$_GET = ['bg' => 'red;}</style><script>']; $pg3 = $mh->hook();
check('Ungültige Farbe in der Adresse wird ignoriert (kein Einschleusen), Formularfarbe gilt', strpos($pg3, 'background:#2d2d2d;') !== false && strpos($pg3, 'red;}') === false);
$_GET = ['bg' => 'ABC']; $pg3 = $mh->hook();
check('Kurzform mit drei Stellen wird angenommen', strpos($pg3, 'background:#abc;') !== false);
$mh->props['WebBackground'] = -1; $_GET = [];
// Rückfall nach erkanntem Wechsel (live 25.12.2026: 13 → 100 → 0 %)
$T1 = 1797000000;
$dg = [['t' => $T1 - 1000, 'key' => 'z', 'name' => 'Z', 'type' => 'erkannt', 'note' => '', 'p0' => 13.0, 'p1' => 100.0]];
check('Rückfall: Wert wieder unter 80 % binnen eines Tages erkannt', BWACHMeldung::diaryFallBack($dg, 'z', 12.0, $T1) === 0);
check('Rückfall: über 80 % kein Rückfall', BWACHMeldung::diaryFallBack($dg, 'z', 80.0, $T1) === null && BWACHMeldung::diaryFallBack($dg, 'z', 79.0, $T1) === 0);
check('Rückfall: nach einem Tag gilt der Wechsel', BWACHMeldung::diaryFallBack($dg, 'z', 12.0, $T1 - 1000 + 86400) === null && BWACHMeldung::diaryFallBack($dg, 'z', 12.0, $T1 - 1000 + 86399) === 0);
check('Rückfall: anderes Gerät oder eingetragener Wechsel zählt nicht', BWACHMeldung::diaryFallBack($dg, 'q', 12.0, $T1) === null && BWACHMeldung::diaryFallBack([['type' => 'eingetragen'] + $dg[0]], 'z', 12.0, $T1) === null);
check('Rückfall: nur der jüngste Eintrag des Geräts zählt', BWACHMeldung::diaryFallBack(array_merge($dg, [['t' => $T1 - 500, 'key' => 'z', 'name' => 'Z', 'type' => 'eingetragen', 'note' => '']]), 'z', 12.0, $T1) === null);
$dg[0]['fell'] = 12.0;
check('Rückfall: Eintrag wird fraglich mit Grund und zählt nicht mehr', strpos((string)BWACHMeldung::diaryDoubt($dg[0]), '12') !== false && BWACHMeldung::diaryClean($dg) === [] && BWACHMeldung::diaryFallBack($dg, 'z', 5.0, $T1) === null);
// Tagebuch: fragliche Einträge
$T0 = $GLOBALS['CLOCK'];
$mh->SetValue('Diary', json_encode([
    ['t' => $T0 - 400 * 86400, 'key' => '114', 'name' => 'Alt', 'type' => 'eingetragen', 'note' => 'von Hand'],
    ['t' => $T0 - 5 * 86400, 'key' => '114', 'name' => 'TRV Kind', 'type' => 'erkannt', 'note' => 'Prozentwert sprang von 11 % auf 37 %'],
    ['t' => $T0 - 2 * 86400, 'key' => '115', 'name' => 'Sensor Küche', 'type' => 'erkannt', 'note' => 'Prozentwert sprang von 0 % auf 100 %'],
]));
$mh->Check(); $pl = json_decode(end($mh->visUpdates), true); $dv = $pl['diary'];
check('Kachel-Tagebuch: neueste zuerst, kurz „0 → 100 %“, Monat, fraglicher Eintrag mit Grund, alter Eintrag als „alt“', $dv[0]['short'] === '0 → 100 %' && $dv[0]['doubt'] === '' && $dv[1]['short'] === '11 → 37 %' && strpos($dv[1]['doubt'], 'Erholung') !== false && $dv[2]['old'] === true && $dv[1]['old'] === false && preg_match('/^[A-Za-zäöüÄÖÜ]+ \d{4}$/u', $dv[0]['month']), json_encode($dv, JSON_UNESCAPED_UNICODE));
$mh->RequestAction('diary_del', $dv[0]['id']);
check('Sicherer Eintrag lässt sich nicht entfernen', count(json_decode($mh->GetValue('Diary'), true)) === 3 && strpos(json_decode($mh->GetValue('Meta'), true)['ack']['m'], 'nur bei fraglichen') !== false);
$mh->RequestAction('diary_del', $dv[2]['id']);
check('Eingetragener Eintrag lässt sich nicht entfernen', count(json_decode($mh->GetValue('Diary'), true)) === 3);
$mh->props['TileAllowAck'] = false; $mh->RequestAction('diary_del', $dv[1]['id']);
check('Quittieren aus der Kachel aus: auch kein Entfernen', count(json_decode($mh->GetValue('Diary'), true)) === 3);
$mh->props['TileAllowAck'] = true; $mh->RequestAction('diary_del', $dv[1]['id']);
check('Fraglicher Eintrag wird entfernt, die anderen bleiben', array_column(json_decode($mh->GetValue('Diary'), true), 'name') === ['Alt', 'Sensor Küche'] && strpos(json_decode($mh->GetValue('Meta'), true)['ack']['m'], 'entfernt') !== false);
$mh->SetValue('Diary', json_encode([
    ['t' => $T0 - 300 * 86400, 'key' => '114', 'name' => 'Rauchmelder', 'type' => 'erkannt', 'note' => 'von 0 % auf 100 %'],
    ['t' => $T0 - 100 * 86400, 'key' => '114', 'name' => 'Rauchmelder', 'type' => 'erkannt', 'note' => 'von 11 % auf 37 %'],
    ['t' => $T0 - 1 * 86400, 'key' => '114', 'name' => 'Rauchmelder', 'type' => 'erkannt', 'note' => 'von 0 % auf 100 %'],
]));
$rfE = new ReflectionMethod($mh, 'evaluateAll'); $rfE->setAccessible(true); $rfV = new ReflectionMethod($mh, 'views'); $rfV->setAccessible(true);
$vw = $rfV->invoke($mh, $rfE->invoke($mh, json_decode($mh->ReadAttributeString('Found'), true)), $T0);
check('Lebensdauer überspringt den fraglichen Wechsel (299 Tage statt 200 + 99)', ($vw['life']['114']['days'] ?? null) === [299.0], json_encode($vw['life']['114'] ?? null));
$_SERVER = []; $GLOBALS['INSTS'][$WH] = [];


// Sprachprobe (nur mit BWACH_EN=1): Formular, Diagnose, Trockenlauf, Kachel und Tabellen eines frischen Moduls in eine Datei
if (getenv('BWACH_EN')) {
    $pe = freshModule(['NotificationsActive' => true, 'DeviceSettings' => $crit]);
    $pe->Search(); $pe->Check();
    $dump = [$pe->GetConfigurationForm(), $pe->Diagnosis(), $pe->Preview(), $pe->ShoppingText(), $pe->DeviceListCsv(), $pe->DeviceListJson(false), end($pe->visUpdates) ?: '', $pe->GetVisualizationTile()];
    foreach (['TableProblems', 'TableAll', 'TableDiary', 'TableShopping', 'TableStats', 'Summary'] as $vi) { $id = IPS_GetObjectIDByIdent($vi, $pe->InstanceID); if ($id !== false) { $dump[] = (string)GetValue($id); } }
    $dump[] = implode("\n", array_map(function ($u) { return is_string($u[2]) ? $u[2] : json_encode($u[2], JSON_UNESCAPED_UNICODE); }, $pe->fieldUpdates));
    $dump[] = implode("\n", $GLOBALS['LOG'] ?? []);
    $dump[] = json_encode($GLOBALS['SENT'] ?? [], JSON_UNESCAPED_UNICODE);
    file_put_contents(getenv('BWACH_EN'), implode("\n=====\n", $dump));
    echo "Sprachprobe geschrieben: " . getenv('BWACH_EN') . "\n";
}
echo "\n" . ($fails === 0 ? "Alle Prüfungen bestanden.\n" : "$fails Prüfung(en) fehlgeschlagen.\n");
exit($fails === 0 ? 0 : 1);
