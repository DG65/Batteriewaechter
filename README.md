# DG65-Toolkit Batteriewächter

🇬🇧 [English version](README.en.md)

Überwacht die Batterien der Geräte im Haus (Funksensoren, Thermostate, Fenster- und Rauchmelder …) für Symcon. Findet die Batteriewerte selbst, führt mehrere Signale eines Geräts zusammen und sagt ehrlich dazu, **wie verlässlich** der Wert ist.

Das Modul folgt der Sprache deines Symcon (Deutsch oder Englisch): Formulare, Variablen, Befunde, Meldungen und Kachel. Was an echten Langzeitdaten noch fehlt, steht unter „Ehrliche Grenzen“.

## Was es anders macht

- **Drei Zeiten statt einer:** Alter des Batteriewerts, Lebenszeichen des Geräts und das Gerät selbst. Ein Gerät, das seit Wochen nichts sendet (Funkstille), ist etwas anderes als eine schwache Batterie, und ein „OK“ aus dem Jahr 2023 ist kein OK.
- **Datenqualität sichtbar:** Widerspruch zwischen „schwach“-Flag und Prozentwert, Werte außerhalb von 0–100 %, veraltete Batteriewerte.
- **Finden statt pflegen:** Variablenprofile (`~Battery`, `~Battery.Reversed`, `~Battery.100`) und typische Bezeichner; Trockenlauf zeigt vorher, was gefunden würde und warum etwas ausgeschlossen wird.
- **Keine Heimspeicher-Fehltreffer:** Energiespeicher, Fahrzeugakkus, Sammelwerte („Schwächste Batterie“ eines Raums) und Skriptvariablen werden begründet ausgeschlossen.

## Einrichten

1. Modul über die Modulverwaltung hinzufügen: `https://github.com/DG65/Batteriewaechter` (Branch `beta`).
2. Instanz „Batteriewächter“ anlegen.
3. „🔎 Jetzt neu suchen“, dann „📋 Was würde gefunden?“ prüfen.
4. Ereignismelder (Fenster-/Rauchmelder), kritische Geräte und Geräte ohne Altersprüfung unter „Geräte-Einstellungen“ eintragen.
5. Die Variablen „Handlungsbedarf“ und „Alle Geräte“ (HTML-Tabellen) per Verknüpfung ins WebFront legen. Für eigene Hinweise (z. B. in IPSView) gibt es Zähler als Integer-Variablen: „Batterie leer“, „Batterie schwach“, „Funkstille“, „Daten prüfen“, „Status unbekannt“, „Bald leer“ und „Handlungsbedarf (Anzahl)“ (alles, was in der Tabelle „Handlungsbedarf“ steht).

## Zelltyp, Prognose, Einkauf

- **Neu in 0.11:** Abfrage auch bei Funkstille (schläft das Gerät nur oder ist es ausgefallen?), „Alles getauscht“ je Ort, Genauigkeit der Prognose in der Statistik, Panel „Erste Schritte“, `BWACH_Diagnosis` für Rückmeldungen im Forum.
- **Vorrat, Vorsorge, Nachtragen:** Unter „Prognose und Einkauf“ trägst du den Vorrat zu Hause ein (die Einkaufsliste zeigt nur, was fehlt) und für kritische Geräte ein festes Wechselintervall in Monaten (Rauchmelder: Wechsel auch bei gutem Stand). Unter „Quittieren und Batterietagebuch“ trägst du frühere Wechsel mit Datum nach. In der Kachel gruppiert „📍 Nach Ort“ die Liste, `BWACH_DeviceListCsv` liefert die Geräteliste als CSV.
- **Einkaufsliste mitnehmen:** In der Kachel unter „Einkauf“ kopiert „Kopieren“ die Liste samt Tauschrunde als Text, „Senden“ schickt sie per Push oder E-Mail. Optional trägst du unter „Prognose und Einkauf“ eine Linkvorlage mit `{Zelltyp}` ein (z. B. die Suche deines Händlers); die Kachel zeigt dann hinter jeder Zeile einen Suchlink. Standardmäßig leer: kein Händler ist eingebaut, es wird nichts dorthin gesendet.
- **Gruppen statt Einzeleingabe:** Im Panel „Gruppen“ trägt eine Regel Zelltyp, Anzahl Zellen, Ereignismelder, kritisch oder „ausnehmen“ für alle Geräte auf einmal ein, auf die ihr Muster passt (nach Ort/Kategorie, System/Modul oder Name, mehrere Muster mit Komma). Es gilt die erste passende Regel von oben; eine eigene Einstellung je Gerät geht vor, sobald sie vom Standard abweicht. Neue Geräte, die auf eine Regel passen, bekommen die Werte von selbst. Die Spalte „Gilt“ in „Geräte-Einstellungen“ zeigt das Ergebnis je Gerät.
- **Batterie-Bibliothek (neu in 0.21):** Ist bei einem Gerät kein Zelltyp eingestellt, schlägt der Wächter Typ und Anzahl aus einer mitgelieferten Bibliothek vor (Battery Notes, rund 2000 Gerätemodelle). Gefunden wird ein Gerät über die Z-Wave-Kennung, über Hersteller und Produkt aus dem Matter-Konfigurator oder über eine Modellnummer in der Instanz (z. B. Shelly). Ein Vorschlag ist als „Vorschlag aus der Batterie-Bibliothek“ gekennzeichnet. Eine eigene Einstellung oder Gruppen-Regel geht immer vor; nennt ein Matter-Gerät den Typ selbst, kommt aus der Bibliothek nur die Anzahl dazu. Fehlt ein Gerät, kann es jeder bei Battery Notes nachtragen; die nächste Version des Wächters übernimmt es.
- **Zelltyp je Gerät** unter „Geräte-Einstellungen“ (z. B. CR2032, 3× AAA). Die Liste enthält schon jedes erkannte Gerät; es genügt, Zelltyp und Anzahl Zellen zu wählen und „Übernehmen“ zu klicken. Damit rechnet der Wächter Spannungen in einen Ladezustand um und zählt die Einkaufsliste. Die Umrechnung ist eine **Näherung** mit typischen Entladekurven je Zellchemie, keine Datenblattwerte eines Herstellers, und wird immer als „aus Spannung berechnet“ gekennzeichnet. Aus der Spannung allein lässt sich der Zelltyp nicht sicher erkennen (3 V: Knopfzelle oder zwei Alkali-Zellen); der Wächter nennt nur Kandidaten.
- **Prognose:** Er schreibt den Verlauf jedes Geräts im Modul selbst mit und schätzt die Restlaufzeit („reicht noch etwa 23 Tage, mittlere Sicherheit“). Das braucht mindestens 4 Messpunkte über 14 Tage seit dem letzten Batteriewechsel und einen Ladezustand, der sich in feinen Schritten ändert. Viele Geräte melden nur grobe Stufen oder sehr selten; dort steht ehrlich „Restlaufzeit unbekannt“ mit Grund. „Batterie bald leer“ wird nur bei hoher oder mittlerer Sicherheit gemeldet.
- **Einkaufsliste und Tauschrunde:** „4× CR2032, 7× AAA“ für die nächsten 30 Tage (einstellbar), die Tauschrunde nach Ort gebündelt mit Vorschlag, bis wann. Geräte ohne Zelltyp stehen gesondert dabei.
- **Lebensdauer:** Aus den erfassten Batteriewechseln (Tagebuch) entsteht je Gerät, Zelltyp und System die Zeit zwischen zwei Wechseln. Das braucht pro Gerät mindestens zwei Wechsel und wächst erst mit der Zeit.
- **Gelerntes Meldeverhalten und „vermutlich ausgebaut“:** Meldet ein Gerät sehr regelmäßig, erkennt der Wächter Funkstille früher als mit der festen Schwelle (nie später). Ein Gerät, das seit über 60 Tagen still ist, wird als „vermutlich ausgebaut“ vorgeschlagen.

## Auffällige Geräte, Funkqualität, Kälte, Abfrage

- **Vergleich mit Gleichartigen:** Entlädt ein Gerät mindestens doppelt so schnell wie der Median seiner Gruppe (gleiches System, gleicher Zelltyp, mindestens 4 Geräte mit bekannter Entladerate), markiert der Wächter es und nennt mögliche Ursachen (defektes Gerät, schlechte Funkverbindung, Dauersenden). Das gibt es nur in den Tabellen, der Kachel und dem Wochenbericht, nicht als Push.
- **Funkqualität:** Wo ein Gerät sie liefert (z. B. Zigbee `linkquality`, RSSI), zeigt der Wächter sie an und stuft sie ein. Die Skalen sind je System verschieden; unbekannte werden nur angezeigt.
- **Kälteeinfluss:** Mit einer Außentemperatur-Variable (Formular „Prognose und Einkauf“) wertet der Wächter aus, ob sich die Batterien bei Kälte schneller entladen. Das braucht mindestens 3 Geräte mit je 3 Zeitabschnitten bei Kälte und bei Wärme, also frühestens nach einem Winter; bis dahin steht „noch nicht genug Daten“.
- **Abfrage schlafender Z-Wave- und Matter-Geräte und Comet-WiFi-Thermostate:** Je Gerät einzuschalten (Spalte „Abfragen“), standardmäßig aus. Ist der Batteriewert älter als eingestellt, schickt der Wächter höchstens alle 7 Tage eine Statusanfrage und zeigt, ob das Gerät geantwortet hat. Ein schlafendes Z-Wave-Gerät antwortet erst beim nächsten Aufwachen; bis dahin liegt die Anfrage in der Warteschlange der Z-Wave-Instanz, und ob sie den Batteriewert früher zurückbringt, ist dort nicht belegt. Bei Matter wird `MATTER_RequestStatus` an der Instanz der Stromversorgung (Endpunkt 0) aufgerufen; in ersten Tests antworteten zwei Leckagesensoren nach wenigen Sekunden, ein Fensterkontakt (Endpunkt 1) nicht. Ein Comet-WiFi-Thermostat bekommt über `CWIFI_SendAction` die Anfrage „alle Felder“, denn nur sie enthält den Batteriestand; sie weckt das Gerät spürbar, deshalb nur mit Haken und im eingestellten Abstand. Ohne Antwort nach 6 Stunden gilt „keine Antwort“.
- **Übernahme aus BY_BatterieMonitor:** Im Panel „Meldungen“ lassen sich Push-, E-Mail- und SMTP-Einstellungen einer alten Instanz in die Maske übernehmen. Gespeichert wird erst mit „Übernehmen“.

## Ehrliche Grenzen

- Die **Entladekurven** sind typische Näherungen, nicht gemessen und nicht herstellerspezifisch. Sie gelten für die Spannung im Betrieb, wie ein Gerät sie unter Last misst (eine neue Alkalizelle zählt ab 1,5 V als voll), nicht für die Leerlaufspannung.
- Die **Prognose** braucht Wochen Verlauf und Geräte, die den Ladezustand fein genug melden. Z-Wave-Sensoren, die bis kurz vor leer „100 %“ zeigen, bekommen keine; dort hilft nur „leer/schwach“ und die Funkstille-Erkennung.
- **Lebensdauer, Kälteeinfluss und der Gleichartigen-Vergleich** brauchen Daten, die erst über Monate entstehen. Im Prüfstand sind sie mit simulierten Verläufen belegt, nicht mit Langzeitdaten echter Geräte.
- Eine **Zelltyp-Bibliothek nach Gerätemodell** gibt es bewusst nicht: Ohne eine belastbare, gepflegte Quelle würde sie Modelle raten. Der Wächter nennt Kandidaten aus der Spannung, der Zelltyp wird je Gerät von Hand gewählt.
- Zigbee2MQTT ist nach Dokumentation angebunden, aber nicht an einem echten Batteriegerät geprüft; HomeMatic und Netatmo sind durch Rückmeldungen aus dem Forum bestätigt. Matter ist an einem Gerät geprüft (IKEA-Öffnungskontakt: Batteriestand, „Ersatz erforderlich“, Ersatz-Beschreibung); die Batteriespannung über Matter wurde noch an keinem Gerät gesehen. Matter-Batterien stehen in einer eigenen Instanz für den Endpunkt 0 (Stromversorgung). Der Matter Konfigurator bietet sie nicht an: man legt sie von Hand an (Instanz hinzufügen, Matter Gerät, Knoten-ID, Endpunkt 0) und sieht sie dort rot, sie arbeiten trotzdem.

## Kachel

Die Instanz lässt sich in der Kachel-Visualisierung als Kachel hinzufügen. Sie zeigt die Geräte nach Dringlichkeit; die Filterzeile oben blendet nur ein, was gerade wichtig ist (Handlungsbedarf, leer, schwach, Funkstille, Daten prüfen), „📓 Tagebuch“ zeigt die erfassten Batteriewechsel. Ein Ortsfilter vor „Einkauf“ beschränkt Liste und Zähler auf einen Ort (Einkauf, Statistik und Tagebuch zeigen immer alle). Antippen einer Zeile klappt sie auf: Gründe, Alter des Batteriewerts, Lebenszeichen und die Schaltflächen zum Quittieren (abschaltbar unter „Zustand“). Die Kachel hat keinen eigenen Titel, den liefert der Instanzname. Zusätzlich liegen „Handlungsbedarf“, „Alle Geräte“ und „Batterietagebuch“ als HTML-Variablen unter der Instanz im Objektbaum.

### Kachel als Webseite (z. B. IPSView)

Unter „Zustand“ lässt sich die Kachel zusätzlich als eigene Webseite bereitstellen (standardmäßig aus). Die Seite ist dieselbe Kachel mit Filtern, Tagebuch, Einkauf und Quittieren und lässt sich in IPSView über ein Web-Element, in einem Browser oder auf einem Wandtablet öffnen. Adresse: `http://<Symcon>:3777/hook/batteriewaechter<InstanzID>` (steht im Formular). Beim Einschalten trägt der Batteriewächter die Seite im WebHook-Control von Symcon ein, beim Ausschalten entfernt er sie wieder. Benutzername und Passwort sind Pflicht; ohne Passwort bleibt die Seite gesperrt. Die Seite holt sich jede Minute neue Daten. Ohne weitere Angabe hat sie den Hintergrund der Kachel. Das Web-Element von IPSView hat keine eigene Farbe und zeigt eine durchsichtige Seite weiß; damit die Kachel nahtlos auf der View liegt, stellt man unter „Hintergrundfarbe der Webseite“ die Farbe der IPSView-Seite ein (z. B. #2D2D2D). Je Adresse geht auch `?bg=2D2D2D` oder `?bg=transparent` hinter der Adresse; das geht der Farbe im Formular vor.

## Meldungen (standardmäßig aus)

Unter „🔔 Meldungen“ einschalten. Gemeldet werden „Batterie leer“, „Batterie schwach“ und „Funkstille“; zweifelhafte Daten (veraltet, Widerspruch) stehen nur im Wochenbericht und in den Tabellen.

- **Nicht bei jeder Prüfung:** erste Meldung, dann Erinnerung nach N Tagen (kritische Geräte alle 2 Tage), danach Ruhe. Ein neuer, schlimmerer Befund ist wieder eine erste Meldung.
- **Gebündelt:** mehrere Befunde eines Laufs = eine Nachricht (fünf Zeilen, dann „… und N weitere“).
- **Ruhezeit** (Standard 22–7 Uhr): Meldungen werden nachgeholt, nicht verworfen; kritische Geräte dürfen sie durchbrechen.
- **Eskalation** nur für kritische Geräte: nach 24 Stunden ohne Quittung eine zweite Meldung über die Eskalationswege.
- **Wochenbericht** (Standard Montag 8 Uhr) mit allen Geräten mit Befund.
- **Zustellung:** Push an alle gefundenen Kachel-Visualisierungen und WebFront-Instanzen (oder eine Auswahl) und/oder E-Mail über eine SMTP-Instanz. „📨 Testmeldung senden“ zeigt, was ankam.

## Quittieren und Batterietagebuch

Unter „✅ Quittieren und Batterietagebuch“ Gerät und Aktion wählen: **Habe ich getauscht** (kommt mit Datum ins Tagebuch, 3 Tage Wartezeit bis das Gerät den neuen Stand meldet), **Erinnere mich später** oder **Gerät ist außer Betrieb** (wird nicht mehr überwacht, jederzeit wieder aufnehmbar). Das Tagebuch erkennt Wechsel auch selbst: der Prozentwert steigt um mindestens 25 Punkte (einstellbar) auf mindestens 80 % (ein Sprung darunter ist Erholung der Batterie, kein Wechsel) oder das „schwach“-Flag wird zurückgesetzt. Flackert das Flag (z. B. bei HomeMatic), lässt sich die Erkennung unter „Batteriewechsel automatisch erkennen“ auf den Prozentsprung beschränken oder ganz abschalten, für einzelne Geräte oder per Gruppen-Regel auch in der Spalte „Wechselerkennung“ der Geräte-Einstellungen. Die Tabelle liegt als Variable „Batterietagebuch“ unter der Instanz.

## Unterstützte Systeme

| System | Erkennung | Stand |
|---|---|---|
| Z-Wave (`BatteryVariable`, `BatteryLowVariable`), Symcon-Profile `~Battery*` | Profil, Ident | an einer echten Anlage geprüft |
| CometWiFi, Shelly (Prozent und Spannung), Froggit (jeder Funksensor am Gateway ein eigener Eintrag, das Gateway selbst keiner), Botvac | Profil, Ident | an einer echten Anlage geprüft |
| HomeMatic (`LOWBAT`, `LOW_BAT`, `OPERATING_VOLTAGE`, `UNREACH`), zusammengeführte Kanäle eines Geräts | Ident | durch Rückmeldungen aus dem Forum bestätigt |
| Matter (`BatPercentRemaining`, Halbprozent; ab Symcon 9.1 auch „Matter Composite Device“ mit `E0_PowerSource_…`, Einstellungen und Tagebuch ziehen von den alten Instanzen um; `BatReplacementNeeded`; Ersatz-Beschreibung), zusammengesetzter Wert ab Symcon 9.1 | Ident | an einem IKEA-Kontakt gesehen, Matter 9.1 durch Rückmeldung bestätigt; die Batteriespannung über Matter noch an keinem Gerät gesehen |
| Netatmo (Stufenanzeige 0 bis 5 mit Profil) | Profil, Ident | durch Rückmeldung bestätigt |
| Blink (Stufen aus den Intervallen einer Symcon-Darstellung, 0 = Unbekannt) | Darstellung, Ident | nach dem Export einer Variable gebaut, Rückmeldung steht aus |
| Zigbee2MQTT (`battery`, `battery_low`) | Ident | **nach Dokumentation, nicht an echtem Gerät geprüft** |

Erkannt werden Prozent, „schwach“-Flag (auch als Text), Spannung und benannte Stufen. Nicht gezählt werden Netzspannung (30 bis 400 V), „Last“ oder „Auslastung“ in Prozent und HomeMatic-Geräte, die nie einen Wert geliefert haben. Spannungswerte rechnet der Wächter mit dem gewählten Zelltyp in einen Ladezustand um (Näherung, immer als „aus Spannung berechnet“ gekennzeichnet). Eingebaute Zelltypen: CR2032, CR2450, CR2025, CR2016, CR1632, CR1220, CR2477, CR2, CR123A, RCR123A, AA und AAA (Alkali, NiMH), C (Baby) und D (Mono) als Alkali und NiMH, AA Lithium, LR44, SR44, A23, 9-V-Block, LTO und Li-Ion/LiPo; weitere lassen sich als eigene Typen anlegen.

## Bedeutung der Status

| Anzeige | Bedeutung |
|---|---|
| ✅ ok / ⚠️ schwach / 🪫 leer | aus Prozentwert (Schwellen einstellbar) oder aus dem „schwach“-Flag des Geräts |
| ❔ unbekannt | nichts Auswertbares (z. B. nur Spannung oder unplausibler Wert) |
| 🔇 Funkstille | seit mehr als N Tagen keine Aktualisierung irgendeiner Variable des Geräts, oder das Gerät meldet sich länger als eingestellt als nicht erreichbar (HomeMatic `UNREACH`, solange das Gerät seitdem nichts anderes gemeldet hat, oder eine eigene Erreichbarkeits-Variable, die immer gilt) |
| „Wert veraltet“ | der Batteriewert wurde seit mehr als N Tagen nicht gemeldet; manche Geräte melden ihn nur alle paar Monate (dann „Ohne Altersprüfung“) |
| „Widerspruch“ | Flag und Prozentwert sagen Verschiedenes; es gilt das neuere Signal, bei kritischen Geräten das schlechtere |

## Skripte

`BWACH_Search`, `BWACH_Check`, `BWACH_Preview`, `BWACH_SendTest`, `BWACH_UnretireAll`, `BWACH_ShoppingText` (Einkaufsliste und Tauschrunde als Text), `BWACH_SendShopping`, `BWACH_DeviceListCsv`, `BWACH_DeviceListJson(<InstanzID>, true|false)` (true = nur Handlungsbedarf) (die ausgewerteten Geräte als JSON für eigene Skripte und Diagramm-Module: Schlüssel, Name, Ort, Status, Prozent, Spannung, Funk, nicht erreichbar, kritisch, Befund, die ausgewerteten Variablen mit ID und Signalart, die für das Gerät wirksamen Grenzen „schwach“ und „leer“ sowie die Prognose mit Resttagen, Sicherheit, Zeitpunkt „leer“, Steigung je Tag und Güte; im Kopf die eingestellten Grenzen; rechnet bei jedem Aufruf neu, speichert nichts, Felder werden nur ergänzt), `BWACH_Diagnosis` (je `<InstanzID>`), `BWACH_AcknowledgePlace(<InstanzID>, '<Ort>')`, `BWACH_AddReplacement(<InstanzID>, '<Schlüssel>', 'TT.MM.JJJJ')`, `BWACH_Acknowledge(<InstanzID>, '<Schlüssel>', 'getauscht'|'zurueckgestellt'|'ausser_betrieb')`, `BWACH_Unretire(<InstanzID>, '<Schlüssel>')`, `BWACH_DeleteDetectedChangesOf(<InstanzID>, '<Schlüssel>')` (automatisch erkannte Wechsel eines Geräts löschen), `BWACH_UndoAcknowledge` (letzte Quittierung rückgängig), `BWACH_ResetFormLayout` (Formular-Aufbau auf Standard) — alle liefern einen Text. Die Schlüssel der Geräte nennt „📋 Was würde gefunden?“; einfacher ist die Auswahl im Formular.

## Prüfstand

```
php .tools/test-bwach.php        # Prüfstand ohne Symcon
php .tools/mutation-bwach.php    # Mutationstests
php .tools/check-standalone.php  # keine ungesicherten Fremdaufrufe
```

Das Konzept mit allen betrachteten Ideen und Ausbaustufen steht in `.docs/Batterie-Konzept.md`.

## Lizenz

PolyForm Noncommercial 1.0.0 — privat und nicht-kommerziell frei, gewerblich nur mit gesonderter Lizenz. Siehe `LICENSE`.

Die Batterie-Bibliothek stammt aus Battery Notes (Andrew Jackson) und der Gerätedatenbank von Z-Wave JS (AlCalzone), beide unter MIT-Lizenz. Lizenztexte in `THIRD-PARTY-NOTICES.md`.
