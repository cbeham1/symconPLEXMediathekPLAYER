# Plex / Jellyfin Mediathek für IP-Symcon

Die Bibliotheken eines **Plex Media Servers** oder **Jellyfin-Servers** (NAS, PC, Docker) mit Covern in der Kachel-Visualisierung
durchsuchen und einen Film oder eine Serienfolge mit einem Fingertipp **am Fernseher abspielen** – auf jedem Plex- bzw. Jellyfin-Player
(LG, Samsung, Sony, Fire TV, Apple TV, Shield …). Ist der Fernseher aus, schaltet das Modul ihn vorher ein und startet die App.
**English:** [README.md](README.md)

![Mediathek](docs/mediathek.png)

![Detailansicht](docs/detail.png)

Filme nach Sammlung gruppiert, Genre-Filter und A–Z-Leiste (Beispieldaten):

![Sammlungen, Genre-Filter und A–Z-Leiste](docs/sammlungen.png)

## Funktionen

* **Plex oder Jellyfin** als Server wählbar – oder **beide in einer Kachel** mit Umschalter; Knopf **„Server im Netzwerk suchen“** findet beide automatisch
* Titelzeile „Mediathek auf *Server* mit *Fernseher*“ (Namen vom Server oder frei wählbar)
* Bibliotheken als Gruppen und Kategorien (z. B. „Filme Kinder“ → **Filme › Kinder**), Reihenfolge und Anzeige je Bibliothek einstellbar
* Cover-Raster mit Suche, Sortierung (A–Z, neueste, Jahr, Bewertung), Filter „Ungesehen“, Häkchen für Gesehenes und Fortschrittsbalken; Platzhalter bei fehlendem Cover
* **Genre-Filter** neben der Sortierung und **Sammlungen** als ein Cover (siehe [Genre-Filter und Sammlungen](#genre-filter-und-sammlungen-ab-28))
* Großes **Detailfenster** mit Hintergrundbild, Inhalt, FSK, Laufzeit, Bewertung, Auflösung, Ton, Genre, Regie und Darsteller;
  „Am TV abspielen“ bzw. „Fortsetzen“ / „Von Anfang“
* **Serien**: Staffeln und Folgen, „Weiterschauen“ mit der nächsten Folge
* **PIN-Schutz**: einzelne Bibliotheken (z. B. „Erwachsene“) nur mit 4-stelliger PIN; geprüft auf dem Server (Liste, Folgen und Abspielen),
  Freigabe für einstellbare Stunden, nach 5 Fehlversuchen 5 Minuten gesperrt
  
  ![PIN](docs/pin.png)
* **Einschalten** des Fernsehers wählbar: **LG webOS eingebaut** (einschalten + Plex-App starten, kein Zusatzmodul), **Wake-on-LAN** (eingebaut), LG-webOS-Modul (einschalten + Plex-App starten), beliebige Schalt-Variable oder eigenes Skript
* Fußleiste mit Status („TV wird eingeschaltet …“, „Läuft am TV: …“) und Pause / Play / Stopp
* Cover werden lokal zwischengespeichert und jede Nacht ergänzt – die Kachel lädt sofort
* Optional zusätzliche HTML-Box-Variable für das WebFront
* Optional Kachel **„Jetzt läuft“** (HTML-Box-Variable): Cover, Szenenbild, Titel, Hauptdarsteller, Tonspur, Fortschritt und Endzeit, darunter eine Leiste **„Ähnliche Filme / Serien“** aus der eigenen Mediathek (antippen = Infofenster mit Abspielen); Zeitleiste zum Antippen/Ziehen (auch im Mediathek-Banner)
  des Titels auf dem gewählten Player; Titel aus PIN-Bibliotheken nur als Hinweis

## Voraussetzungen

* IP-Symcon ab 8.1 (Kachel-Visualisierung)
* Plex Media Server mit **Plex-Token** oder Jellyfin-Server (ab 10.8) mit **API-Schlüssel** im lokalen Netz
* Ein Player, der Fernsteuerung erlaubt: Plex-App (angemeldet mit demselben Plex-Konto) bzw. Jellyfin-App auf Smart-TV oder Box

## Einrichtung

1. Modul über den Module Store installieren, Instanz **Plex Mediathek** anlegen.
2. **„Server im Netzwerk suchen“** und den gefundenen Server wählen (oder Servertyp und Adresse von Hand eintragen, z. B.
   `http://192.168.1.10:32400` für Plex, `http://192.168.1.10:8096` für Jellyfin).
   Dann **Plex-Token** (Anleitung siehe unten) bzw. **Jellyfin-API-Schlüssel** eintragen, übernehmen, Formular neu öffnen.
   Bei Jellyfin den **Benutzer** wählen, dessen Bibliotheken und Gesehen-Status angezeigt werden.
3. **Player** auswählen und unter „TV einschalten“ festlegen, wie der Fernseher eingeschaltet wird
   (siehe [Fernseher einschalten](#fernseher-einschalten); bei LG webOS: Gerät wählen, App-ID von Plex ist `cdp-30`).
4. Optional unter „Bibliotheken und PIN“ Reihenfolge, Anzeige und „PIN nötig“ setzen und eine 4-stellige PIN eintragen.
5. „Verbindung testen“ und die Instanz als Kachel in die Kachel-Visualisierung legen.

Die Seite ist auch direkt im Browser erreichbar: `http://<symcon>:3777/hook/plexmediathek`.

## Jellyfin

* **API-Schlüssel:** Jellyfin im Browser öffnen › Dashboard (Administration) › **API-Schlüssel** › **+** › Name z. B. „Symcon“ ›
  den angezeigten Schlüssel ins Feld „Jellyfin-API-Schlüssel“ kopieren.
* **Benutzer:** nach dem Speichern des Schlüssels Formular neu öffnen und den Benutzer wählen (z. B. „Kinder“ zeigt nur dessen Bibliotheken).
* **Player:** die Liste zeigt alle Geräte, die schon einmal mit Jellyfin verbunden waren (z. B. „LG Smart TV – Jellyfin Web“).
  Zum Abspielen muss die Jellyfin-App am TV laufen und angemeldet sein – das Modul startet sie bei der eingebauten TV-Steuerung selbst
  (LG: `org.jellyfin.webos`, Samsung: `AprZAARz4r.Jellyfin`, Sony/Roku: aus der App-Liste).
* PIN-Schutz, Serien, Weiterschauen, „Jetzt läuft“ und Durchsagen funktionieren wie bei Plex.
* **Plex und Jellyfin in einer Kachel:** unter „Zweiter Medienserver“ den jeweils anderen Server eintragen (Adresse, Token bzw.
  API-Schlüssel, übernehmen, Formular neu öffnen, Benutzer und Player wählen). In der Titelzeile der Kachel erscheint dann ein
  Umschalter **Plex | Jellyfin**; die Auswahl bleibt pro Gerät gespeichert. TV-Steuerung, PIN und Anzeige gelten für beide,
  die Bibliotheken des zweiten Servers stehen unter „Bibliotheken und PIN“ mit dem Servernamen (PIN-Schutz dort eigens setzen).
  „Server im Netzwerk suchen“ trägt einen gefundenen Server des anderen Typs automatisch als zweiten Server ein.
* Alternativ zwei getrennte Instanzen (unterschiedliche WebHook-Pfade, z. B. `/hook/jellyfinmediathek`).

## Plex-Token und Server-Adresse – Schritt für Schritt

Der **Plex-Token** ist eine Art Passwort, mit dem Symcon auf deinen Plex-Server zugreifen darf. So findest du ihn
(dauert 2 Minuten, am besten am PC):

1. Im Browser **https://app.plex.tv** öffnen und mit deinem Plex-Konto anmelden
   (oder direkt `http://<IP-deines-NAS>:32400/web`).
2. Links eine Bibliothek wählen (z. B. „Filme“) und **irgendeinen Film anklicken**, sodass seine Detailseite offen ist.
3. Auf die **drei Punkte „⋯“** (Mehr) klicken → **„Medien-Info“** (englisch „Get Info“).
4. Im Fenster unten links auf **„XML anzeigen“** („View XML“) klicken. Es öffnet sich ein neuer Tab mit viel Text –
   der Text ist egal.
5. Oben in die **Adresszeile** dieses Tabs klicken. Ganz am Ende steht etwas wie
   `…&X-Plex-Token=AbCdEf12345-gHiJkL_mN`.
6. **Nur die Zeichen nach `X-Plex-Token=`** markieren und kopieren (meist etwa 20 Zeichen, bis zum Ende der Adresse
   bzw. bis zum nächsten `&`).
7. In Symcon die Instanz **Plex Mediathek** öffnen, den Token ins Feld **„Plex-Token“** einfügen,
   **„Übernehmen“** klicken, das Formular schließen und wieder öffnen, dann **„Verbindung testen“**.

**Server-Adresse:** `http://` + IP-Adresse des Geräts, auf dem der Plex Media Server läuft (NAS, PC) + `:32400`,
z. B. `http://192.168.1.10:32400`. Die IP siehst du in der Adresszeile von Schritt 5 (die Zahlen vor `:32400`)
oder in deinem Router / NAS.

**Gut zu wissen**

- Der Token ist wie ein Passwort: **nicht weitergeben**, nicht in Foren oder Screenshots zeigen.
- Änderst du das Plex-Passwort oder meldest dich „auf allen Geräten ab“, wird der Token ungültig – dann einfach neu holen.
- Erscheint im Formular kein Player: Plex-App am Fernseher öffnen (gleiches Plex-Konto), Formular neu öffnen.
- **Fire TV / Android TV fehlt oder steht als „nicht als Player angekündigt“ in der Liste:** in der Plex-App auf dem Gerät
  auf die aktuelle Version bringen (ältere Fire-TV-Versionen meldeten sich nicht als Player) und in ihren Einstellungen (meist
  Einstellungen → Erweitert) **„Advertise as player“** einschalten (deutsche Bezeichnung je nach App-Version), App neu starten
  und offen lassen, Formular neu öffnen.
  Läuft der Plex-Server in Docker, Netzwerkmodus `host` verwenden, sonst findet er die Player im LAN nicht.
- Im Feld **„Player-ID von Hand“** kann die Kennung eines Players direkt eingetragen werden (hat Vorrang vor der Liste),
  z. B. `machineIdentifier` aus `http://<server>:32400/clients?X-Plex-Token=…`.
- Sieht der Plex-Server den Player nicht (anderes Subnetz, Server in Docker), meldet der Player sich aber bei plex.tv,
  steuert die Mediathek ihn **direkt** über seine lokale Adresse an.
- Knopf **„Player-Diagnose (für Support)“** zeigt, welche Player Server und Plex-Konto kennen – ohne Token, für Forenfragen.
- **Zeitlimit zum Laden einer Bibliothek** (Standard 20 s) unter den Anzeige-Einstellungen; bei sehr großen Bibliotheken erhöhen.

## Darstellung (ab 1.6)

Alles unter **Anzeige** in der Instanz:

| Einstellung | Werte |
|---|---|
| Kopfbereich | **Kompakt** oder **Banner des laufenden Titels** (Szenenbild, Poster, Fortschritt, Endzeit, große Pause/Stopp-Knöpfe; kompakt, wenn nichts läuft) |
| Standard-Darstellung | Cover · Cover klein · Cover groß · Liste · Regale (Weiterschauen, Neu hinzugefügt, Noch nicht gesehen, Alle Titel) |
| Angebotene Darstellungen | Ansichtsknöpfe in der Kachel; die Wahl bleibt je Gerät |
| Navigation | Scrollen · **Blättern** (so viele Titel, wie in die Kachel passen; Pfeile ‹ ›, Wischen, Mausrad, Tasten ← →) · **Blättern + A–Z-Leiste** (bei Sortierung A–Z) |
| Farbschema | Plex-Gold · Akzentfarbe der Visualisierung (falls lesbar, sonst Gold) · Jellyfin · Hell |

**Kachel „Jetzt läuft“ – Ruhebild, wenn nichts läuft:** Neu in der Mediathek (Fächer der 5 neuesten Poster) ·
Filmtipp (Szenenbild eines noch nicht gesehenen Titels, wechselt alle 30 min) · Kino-Vorhang · Ruhiger Fernseher mit Uhr ·
**Bento-Übersicht** (Uhr, Weiterschauen, Neu diese Woche, Fernsehzeit Kinder) · **Ambient-Galerie** (überblendende Szenenbilder neuer Titel mit Glaskarte und Uhr).
Eigene Ansichten für „Server nicht erreichbar“ und „Titel aus geschützter Bibliothek“. Es werden nur Bibliotheken ohne PIN verwendet.

**Tablets (ab 2.7):** Bei Tablet-Breiten steht das Banner des laufenden Titels links, die Auswahlleisten stehen rechts daneben.
Hohe „Jetzt läuft“-Kacheln zeigen ein kleines Poster oben links, größere Schrift und die Beschreibung über die ganze Breite.

**A–Z-Leiste (ab 2.9.5):** Ein Buchstabe springt genau auf den ersten Titel mit diesem Buchstaben; Buchstaben ohne Titel sind ausgegraut.

## Genre-Filter und Sammlungen (ab 2.8)

- **Genre-Filter:** Auswahl neben der Sortierung mit der Anzahl je Genre, z. B. „Science Fiction (42)“. Englische Plex-Genres werden
  auf Deutsch angezeigt und doppelte zusammengelegt („Sci-Fi“ und „Science Fiction“, „Short“ = „Kurzfilm“).
- **Sammlungen (ab 2.9):** Mit der Option **„Filme nach Sammlung gruppieren“** (unter Anzeige, Standard aus) erscheinen die Filme einer
  Plex-Sammlung bzw. eines Jellyfin-Boxsets als **ein Cover** mit goldenem Band „SAMMLUNG“ und der Anzahl der Filme – ab zwei Filmen
  in derselben Bibliothek. Die Suche findet auch Filme innerhalb einer Sammlung.
- **Sammlungsfenster:** Antippen zeigt Poster, Jahre, Gesamtlaufzeit, Anzahl der gesehenen Filme, Beschreibung, Genres, einen Knopf für den
  nächsten ungesehenen Film und darunter alle Filme als Cover. Aus dem Filmfenster führt „‹ Sammlung …“ zurück.

![Sammlungsfenster (Beispieldaten)](docs/sammlung-fenster.png)

**Filterleiste und Icons (ab 2.10):** einheitliche Linien-Icons; auf breiten Bildschirmen steht die Filterleiste in einer Zeile, die Titelanzahl
unten neben der Seitenzahl, und die Cover nutzen die freie Höhe.

![Mediathek mit Filterleiste in einer Zeile (Beispieldaten)](docs/leiste.png)

*Beispieldaten. Poster: Big Buck Bunny, Sintel, Tears of Steel (CC BY 3.0), Cosmos Laundromat, Spring (CC BY 4.0) © Blender Foundation; übrige gemeinfrei, alle über Wikimedia Commons.*

## Streaming-Dienste: Netflix, Disney+, Prime Video (ab 2.10)

Unter **Streaming-Dienste** lassen sich Netflix, Disney+ und Prime Video einzeln einschalten (Standard aus). Jeder Dienst erscheint als eigene
Gruppe mit **Filme** und **Serien**: die beliebtesten Titel im gewählten Land mit Cover, Suche, Genre, Sortierung und Detailfenster.

1. Kostenlosen **TMDB-API-Schlüssel** holen: themoviedb.org › Einstellungen › API (API-Schlüssel oder API-Lesezugriffstoken).
2. Schlüssel eintragen, Dienste und Land wählen, übernehmen, **„Streaming-Dienste testen“**.
3. Reihenfolge und PIN-Schutz: Formular neu öffnen › **Bibliotheken und PIN**. Die PIN schützt nur die Kachel, nicht die App am Fernseher.

- **Abspielen** schaltet den Fernseher ein und öffnet die App des Dienstes (eingebaute TV-Steuerung nötig); den Titel dort suchen.
- **Netflix-Titel direkt starten** (LG eingebaut, experimentell, Standard aus): Die Titel-ID kommt von Wikidata; ohne ID öffnet nur die App.
- Die Suche umfasst nur die geladenen Titel (Standard 300 je Bibliothek, höchstens 1000). Die Listen werden alle 12 Stunden erneuert.
- Merklisten, „Weiterschauen“ und Gesehen-Status der Dienste sind nicht verfügbar.

<img src="docs/tmdb.svg" alt="TMDB" width="140">

Titel und Bilder: [TMDB](https://www.themoviedb.org) · Verfügbarkeit: [JustWatch](https://www.justwatch.com). This product uses the TMDB API but is not
endorsed or certified by TMDB. Der TMDB-Schlüssel ist nur für nicht-kommerzielle Nutzung kostenlos.

## Verlauf und Fernsehzeit Kinder (ab 2.0)

Unter **Verlauf und Fernsehzeit Kinder** einschalten. Die Instanz zeichnet dann alle 15 s auf, was am Fernseher läuft:

- **Titel** von Plex und Jellyfin (beide Server) als Karten mit Cover, Jahr, Folge, Zeitraum, Dauer, Benutzer, Quelle;
  Abweichungen wie „Umwandlung“ werden hervorgehoben, Antippen zeigt Ton/Video. Neuer Eintrag bei anderem Titel oder nach 6 h Pause.
- **Andere Apps** eines LG-TVs (Netflix, Prime Video, Live TV …) je Tag als kleine Chips – mit eingebauter LG-Steuerung oder LG-webOS-Modul.
- **Fernsehzeit Kinder**: Benutzer, die als Kinder zählen (z. B. `Kinder`), je Tag in Minuten mit Balken bis zur Grenze;
  mit ◀ ▶ tageweise zurückblättern (60 Tage) inkl. gesehener Titel. Variable „Fernsehzeit Kinder heute (min)“.
  Bei Erreichen der Grenze einmal am Tag Meldung (Meldungszentrale) und optional ein eigenes Skript (`$_IPS['MINUTES']`, `$_IPS['TEXT']`).
- **Anzeigenamen** für Konten, z. B. `off3587=Eltern`.
- Fehlende Cover älterer Einträge werden nach und nach in den Bibliotheken gesucht.
- **Übernahme** aus dem Skript „Plex LG“: in den Aktionen die String-Variable „Verlauf (Daten, intern)“ bzw. „Fernsehzeit Kinder je Tag (intern)“ wählen → Übernehmen.

## Fernseher einschalten

| Variante | Braucht | Plex-App starten |
| --- | --- | --- |
| **LG webOS eingebaut** (empfohlen für LG) | IP- und MAC-Adresse des TVs, einmal koppeln | ja, automatisch |
| **Samsung Tizen eingebaut** (ab 2016) | IP (+ MAC empfohlen), einmal koppeln | ja, automatisch (App-ID 3201512006963) |
| **Sony Bravia eingebaut** | IP + Pre-Shared Key | ja, automatisch (aus der App-Liste) |
| **Roku-TV eingebaut** (TCL, Hisense, …) | IP | ja, automatisch (aus der App-Liste) |
| **Wake-on-LAN** | nur die MAC-Adresse des TVs | macht der TV selbst (zuletzt genutzte App / Autostart) oder das optionale App-Skript |
| **LG-webOS-Modul** | Modul „WebOS“ aus dem Store | ja, automatisch |
| **Schalt-Variable** | z. B. Steckdose, IR-/CEC-Gateway | optionales App-Skript |
| **Skript** | eigenes Skript (`$_IPS['ACTION'] = 'PowerOn'`) | optionales App-Skript |
| **Gar nicht** | – | Player muss bereit sein (z. B. Streaming-Box mit offener Plex-App) |

**LG webOS eingebaut einrichten** (LG-Fernseher ab 2014, webOS 1 bis aktuell – kein Zusatzmodul nötig):
1. Am TV **„Mobile TV On“** bzw. **„Wake on LAN“** einschalten (Einstellungen › Allgemein › Geräte bzw. Netzwerk) –
   sonst lässt sich der TV aus dem Standby nicht wecken.
2. IP- und MAC-Adresse des TVs heraussuchen (TV-Menü › Netzwerk › Verbindungsstatus oder Router). Am besten im Router
   eine feste IP für den TV vergeben.
3. In der Instanz „Einschalten über“ → **LG webOS eingebaut**, IP und MAC eintragen, übernehmen.
4. TV einschalten, **„Mit TV koppeln“** klicken und am Fernseher die Anfrage **bestätigen** (60 s Zeit).
   Wer schon das LG-WebOS-Modul nutzt, klickt stattdessen **„IP, MAC und Kopplung aus dem LG-WebOS-Modul übernehmen“** –
   dann ist keine neue Bestätigung nötig.
5. **„TV-Verbindung testen“** zeigt die App, die gerade läuft (Plex = `cdp-30`).

Die Mediathek weckt den TV per Wake-on-LAN, verbindet sich (Port 3001 verschlüsselt, sonst 3000) und startet die
Plex-App, bis der Plex-Player erscheint.

**Samsung (Tizen, ab 2016):** am TV „Mit Mobilgerät einschalten“ / „Wake on LAN“ einschalten (Einstellungen › Allgemein ›
Netzwerk › Experteneinstellungen). In der Instanz **Samsung Tizen eingebaut**, IP und MAC eintragen, TV einschalten,
**„Mit TV koppeln“** und am TV „Zulassen“ wählen. Plex wird über die App-ID `3201512006963` gestartet.

**Sony Bravia:** Einstellungen › Netzwerk › Heimnetzwerk › IP-Steuerung: Authentifizierung „Normal und Pre-Shared Key“,
einen Schlüssel festlegen; „Fernstart“ einschalten. In der Instanz **Sony Bravia eingebaut**, IP und denselben Schlüssel
eintragen. Die Plex-App wird in der App-Liste des TVs gesucht.

**Roku-TV:** Einstellungen › System › Erweiterte Systemeinstellungen › „Steuerung durch mobile Apps“ = Aktiviert;
Energie › „Schneller TV-Start“ ein. In der Instanz **Roku-TV eingebaut**, IP eintragen. Die Plex-App wird in der
App-Liste gesucht.

Für alle: **„TV-Verbindung testen“** zeigt Zustand und gefundene Plex-App. Samsung, Sony und Roku sind nach den
Hersteller-Schnittstellen umgesetzt, aber noch ohne eigenes Testgerät – Rückmeldungen sind willkommen.

**Wake-on-LAN einrichten:**
1. Am Fernseher die Netzwerk-Einschaltung aktivieren – je nach Hersteller „Wake on LAN“, „Mobile TV On“ (LG),
   „Über Netzwerk einschalten“ (Samsung) oder „Fernstart“ (Sony).
2. Die **MAC-Adresse** steht im Menü des TVs unter Netzwerk / Verbindungsstatus oder in der Geräteliste des Routers.
   Bei WLAN die WLAN-MAC, bei Kabel die LAN-MAC verwenden.
3. In der Instanz „Einschalten über“ → **Wake-on-LAN**, MAC-Adresse eintragen. Die Broadcast-Adresse passt meist
   (`255.255.255.255`); sonst die des eigenen Netzes, z. B. `192.168.1.255`.
4. Damit die Plex-App von selbst startet: Plex als letzte App offen lassen, bevor der TV ausgeschaltet wird, oder
   Plex im TV als Start-App festlegen (falls möglich).

Die Mediathek wartet nach dem Wecken, bis der Plex-Player erscheint (Wartezeit einstellbar), und schickt das
Weck-Paket mehrmals. Optional zeigt eine Power-Variable an, ob der TV schon an ist.

### Fire TV / Android TV (ab 2.1)

Einschalten über **„Fire TV / Android TV eingebaut (ADB)“**: weckt das Gerät, startet die Plex- bzw. Jellyfin-App
(`com.plexapp.android` / `org.jellyfin.androidtv`, unter „App-ID“ änderbar) und erkennt für den Verlauf die laufende App.
ADB ist im Modul in PHP umgesetzt – kein zusätzliches Programm nötig.

1. Fire TV: Einstellungen › Mein Fire TV › Entwickleroptionen › **ADB-Debugging** ein (fehlen die Entwickleroptionen:
   Einstellungen › Mein Fire TV › Info, 7× auf den Gerätenamen klicken).
2. IP-Adresse des Fire TV eintragen, übernehmen, Fire TV einschalten, **„Mit TV koppeln“** und am Fernseher
   „USB-Debugging zulassen“ bestätigen („Von diesem Computer immer zulassen“ ankreuzen).
3. Den Fernseher schaltet HDMI-CEC mit dem Fire TV ein. In der Plex-App „Advertise as player“ einschalten (siehe oben).

## Fernbedienung (ab 2.2)

Unter **Fernbedienung** die **Kachel Fernbedienung** einschalten → HTML-Box-Variable „Fernbedienung“ (eigene Kachel).
**Vier Designs** – Touchfläche (wischen = Pfeile, tippen = OK), Stabfernbedienung, Kachelraster, Mediathek-Stil (mit laufendem Titel) –, Standard in der Instanz, in der Kachel über das **Zahnrad** umschaltbar (je Gerät gemerkt). LG eingebaut: einmal neu koppeln. Ein/Aus mit Status, Eingangsauswahl (LG, Sony, Roku), Steuerkreuz mit OK, Lautstärke und Kanal (gedrückt halten = wiederholen),
Zurück/Home/Ton aus/Menü, Zurückspulen/Play/Pause/Stopp/Vorspulen und App-Knöpfe (Plex bzw. Jellyfin zuerst, dann Netflix, Prime Video,
YouTube, Disney+ – eigene Liste als `Name=App-ID; …`). Gesteuert wird über die eingebaute TV-Steuerung (LG, Samsung, Sony, Roku,
Fire TV / Android TV über ADB); bei anderen Playern (z. B. Apple TV) über die Fernsteuerung der Plex-/Jellyfin-App, solange sie offen ist.

Spielt über Plex bzw. Jellyfin nichts, zeigt die Fernbedienung die App im Vordergrund des Fernsehers (Netflix, Disney+ …, ab 2.9.4).

## TV-Statusvariablen (ab 2.6)

Bei eingebauter TV-Steuerung (LG, Samsung, Sony, Roku, Fire TV / Android TV) legt die Option **„TV-Statusvariablen“** unter
„Fernseher einschalten“ drei Variablen an – sie ersetzen ein eigenes TV-Modul (z. B. für Szenen „TV an → Licht dimmen“):

- **TV ein** (Boolean, schaltbar – `RequestAction(ID, false)` schaltet aus), Abfrage alle 30 s (einstellbar). LG wie webOS: Zustand
  „Active“, „Screen Off“ oder „Screen Saver“ = ein.
- **TV-App** – App im Vordergrund mit Namen (Netflix, Live TV, HDMI 1 …; LG: App-Namen nach „Mit TV koppeln“), leer bei Startbildschirm oder TV aus.
- **Meldung an TV** (nur LG) – geschriebener Text erscheint als Einblendung am Fernseher; ebenso `PLEXMT_ShowMessage(ID, 'Text')`.

## Sonos-Soundbar am TV (ab 2.8)

Läuft der TV-Ton über eine Sonos-Soundbar (Arc, Beam, Ray, Playbar …), unter „Fernseher einschalten“ bei **„Sonos-Soundbar des TV“**
deren IP-Adresse eintragen (die IP eines Surround-Lautsprechers oder Subwoofers im selben Raum geht auch, das Modul findet die Soundbar selbst). Wurde zwischendurch Radio oder Musik auf dieser Sonos abgespielt, schaltet das Modul sie beim Start
eines Titels und beim Fortsetzen (Play nach Pause, in der Mediathek wie auf der Fernbedienungs-Kachel) wieder auf den TV-Eingang.
Ist die Soundbar Mitglied einer Sonos-Gruppe, verlässt sie die Gruppe zuerst. Läuft sie schon auf TV, passiert nichts.

## Infodurchsagen und Meldungszentrale

- **Infodurchsagen:** Die Instanz hat die Durchsage-Schnittstelle `PLEXMT_GetAnnouncement` und wird unter
  „Quellen suchen“ bzw. „Automatische Quellen“ gefunden. Angesagt werden (Info) neue Titel der letzten 24 h – nur aus
  sichtbaren Bibliotheken **ohne PIN** – z. B. „Neu in Plex: der Film Arlo & Spot und 26 neue Folgen von Wickie und die
  starken Männer.“, bei „jetzt“ was gerade am Fernseher läuft, und als Hinweis „Der Plex-Server … ist nicht erreichbar.“
- **Meldungszentrale Visu:** Unter „Durchsagen und Meldungen“ → **„Meldungszentrale für Status- und Fehlermeldungen
  nutzen“** einschalten und eine Meldungsliste wählen. Statusmeldungen („Läuft am TV: …“, Kategorie Info) und Fehler
  (Fernseher geht nicht an, Player nicht erreichbar, Kategorie Fehler) werden dort eingetragen; Kategorien und
  Anzeigedauer sind einstellbar. Ist das Modul nicht installiert, ist die Option ausgegraut.

Skripte zum Einschalten bzw. App-Starten bekommen `$_IPS['ACTION']` (`PowerOn` / `StartPlex`) und `$_IPS['INSTANCE']`.

## PHP-Funktionen

| Funktion | Beschreibung |
|---|---|
| `PLEXMT_Play(int $id, string $RatingKey, bool $Resume)` | Titel (Plex-Rating-Key) am Player abspielen, vorher ggf. TV einschalten |
| `PLEXMT_Command(int $id, string $Command)` | `play`, `pause`, `stop`, `skipNext`, `skipPrevious`, `stepForward`, `stepBack` |
| `PLEXMT_PreloadCovers(int $id)` | Alle fehlenden Cover in den Zwischenspeicher laden |
| `PLEXMT_TestConnection(int $id)` | Server und Player prüfen |
| `PLEXMT_Diagnose(int $id)` | Player-Diagnose ohne Token: Player am Server, Geräte des Plex-Kontos (provides, online, lokale Adresse), Steuerweg |
| `PLEXMT_PairTV(int $id)` | LG webOS eingebaut: mit dem TV koppeln (am TV bestätigen) |
| `PLEXMT_TestTV(int $id)` | LG webOS eingebaut: Verbindung prüfen, App im Vordergrund |
| `PLEXMT_TestStreaming(int $id)` | Prüft den TMDB-Schlüssel und zeigt die Anzahl der Titel je Streaming-Dienst |
| `PLEXMT_ShowMessage(int $id, string $Text)` | LG eingebaut: Einblendung am Fernseher (true = angezeigt) |
| `PLEXMT_UpdateTV(int $id)` | TV-Statusvariablen sofort aktualisieren |
| `PLEXMT_GetAnnouncement(int $id, string $Context)` | Durchsage-Schnittstelle v1 (JSON `{"version":1,"source",…,"items":[{"topic","text","severity","reason"}]}`) |

## Spenden

Falls dir das Modul gefällt und du dich bedanken möchtest, freue ich mich über eine kleine Spende – völlig freiwillig, ohne Anspruch auf Gegenleistung oder Support.

[☕ Spenden via PayPal](https://www.paypal.com/donate/?hosted_button_id=ZKZCWLUTWKTCQ)

## Lizenz

Kostenlos für die private, nicht kommerzielle Nutzung: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) (Namensnennung, nicht kommerziell, Weitergabe unter gleichen Bedingungen). Gewerbliche Nutzung nur nach Absprache.

Plex ist eine Marke von Plex, Inc. Dieses Modul ist kein offizielles Produkt von Plex.
