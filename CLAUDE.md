# CLAUDE.md — Batteriewächter (DG65-Toolkit)

Konventionen: `/Users/dietmar/Nextcloud/Claude/TOOLKIT.md` und `SUITE.md` (Formular-Optik, Store-Review-Checkliste, Stolpersteine). Konzept: `.docs/Batterie-Konzept.md`.

- Technischer Name eingefroren, sobald veröffentlicht: Klasse `Batteriewaechter`, Präfix `BWACH`, Repo `DG65/Batteriewaechter`. Anzeigename „DG65-Toolkit Batteriewächter“ (mit Bindestrich, Dietmar 10.10.2026; die anderen Toolkit-Module schreiben es noch mit Leerzeichen).
- Entscheidungslogik ausschließlich in `Batteriewaechter/BWACHLogik.php` (reine Funktionen, ohne IPS). `module.php` sammelt Rohdaten und zeigt an.
- Jede Regeländerung braucht eine Prüfung in `.tools/test-bwach.php` UND, wenn sie eine Entscheidungsgrenze betrifft, eine Mutation in `.tools/mutation-bwach.php`. Vor jedem Commit: beide Skripte, `check-standalone.php`, `php -l`.
- Branch-Strategie: nur `beta`; `main` erst nach Live-Bewährung (Dietmar entscheidet).
- Alle JSON-Dateien UTF-8 ohne BOM (Lehre aus BY_BatterieMonitor); der Prüfstand prüft das.
- Standardwerte nie aus Dietmars Anlage ableiten; Hersteller nur als „z. B.“.
- Nicht live gesehen (nur Dokumentation): Zigbee2MQTT-/HomeMatic-Batterien und Matter-Batteriespannung. Matter-Batteriestand, „Ersatz erforderlich“ und Ersatz-Beschreibung sind an einem IKEA-Kontakt (Knoten 14, 08.10.2026) gesehen. Nie als geprüft ausgeben, was nicht gesehen wurde.
- Keine Verträge zu anderen Modulen (Dietmar, 07.10.2026: keine Verbindung zu WarnHub/Dashboard/EMS). `BWACH_GetState` nur bei konkretem Bedarf.
- Das Panel „Neu bis Version“ gibt es erst nach der ersten veröffentlichten Version (Dietmar, 09.10.2026): `NEWS_VERSIONS` in `module.php` bleibt bis dahin leer, die Geschichte steht im `CHANGELOG.md`. Danach werden dort nur die Änderungen seitdem gepflegt.
- Logging nur über `$this->LogMessage($text, KL_WARNING|KL_ERROR|…)`, nie `IPS_LogMessage()` (Symcon-Review 12.10.2026). Der Prüfstand lässt `IPS_LogMessage` in `module.php` nicht zu.
- Batterie-Bibliothek vor JEDEM Build neu erzeugen (seit 0.21.0, Dietmar 10.12.2026): Quellen ins Scratchpad holen, nie ins Repo:
  1. `curl -sL -o <tmp>/lib.json https://raw.githubusercontent.com/andrew-codechimp/HA-Battery-Notes/main/library/library.json`
  2. `git clone -q --depth 1 --filter=blob:none --sparse https://github.com/zwave-js/zwave-js.git <tmp>/zwjs && cd <tmp>/zwjs && git sparse-checkout set --no-cone /packages/config/config/devices/ /packages/config/config/manufacturers.json`
  3. `php .tools/bibliothek-bauen.php <tmp>/lib.json <tmp>/zwjs/packages/config/config` → schreibt `Batteriewaechter/BWACHBibliothekDaten.php`
  4. Prüfstand muss grün bleiben; Lizenz beider Quellen kurz prüfen (MIT, `THIRD-PARTY-NOTICES.md` aktuell halten). Zahl der Schlüssel im Changelog nur nennen, wenn sie sich deutlich ändert.
  Kein Abruf zur Laufzeit; ein automatischer Wochen-Abruf erst, wenn Geräte fehlen, die Battery Notes schon kennt.
