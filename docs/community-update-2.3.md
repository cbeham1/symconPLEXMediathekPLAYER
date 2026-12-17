## Update 2.3 (Beta im Store) – neue Ansichten, Blättern, Fernbedienung, Verlauf & Fernsehzeit, Fire TV

Seit 1.4 ist einiges dazugekommen – hier die Übersicht. Alles ist **optional** und in der Instanz einstellbar; bestehende Instanzen laufen unverändert weiter.

### 🎬 Mediathek-Kachel

- **Darstellungen:** Cover, Cover klein, Cover groß, **Liste** (Poster, Titel, Jahr, Dauer, Bewertung, FSK – bei breiten Kacheln mehrspaltig) und **Regale** (Weiterschauen, Neu hinzugefügt, Noch nicht gesehen, Alle Titel). Umschalten über die Ansichtsknöpfe in der Kachel, die Wahl bleibt je Gerät.
- **Blättern statt Scrollen:** so viele Titel, wie in die Kachel passen – Pfeile ‹ ›, Wischen, Mausrad oder Tasten. Mit **A–Z-Tasten** unten in der Seitenzeile (nur Buchstaben, zu denen es Titel gibt). Die Cover werden dabei so angepasst, dass die Kachel ganz gefüllt ist.
- **Kopfbereich als Banner:** Läuft ein Film, zeigt der Kopf Szenenbild, Poster, Titel, Fortschritt, Endzeit (bei Pause Restzeit) und große Pause-/Stopp-Knöpfe.
- **Farbschemata:** Plex-Gold, **Akzentfarbe der Visualisierung**, Jellyfin, Hell.
- **Große Bedienflächen** für Tablets und Fingerbedienung.
- Die Titelliste erscheint **sofort** aus dem Zwischenspeicher und wird im Hintergrund aktualisiert – kein langes „Lade …“ mehr, wenn der Server gerade umwandelt.

### 📺 Kachel „Jetzt läuft“

- Passt sich der Kachelgröße an (Poster in voller Höhe, große Schrift, Fortschritt und Endzeit).
- **Vier Ruhebilder, wenn nichts läuft:** *Neu in der Mediathek* (Posterfächer), *Filmtipp* (Szenenbild eines noch nicht gesehenen Films mit langsamer Kamerafahrt), *Kino-Vorhang*, *Ruhiger Fernseher mit Uhr*.
- **Spart Datenvolumen:** Bilder werden nicht mehr in die HTML-Box eingebettet, sondern einmal geladen und vom Browser zwischengespeichert. Die Kachel ist nur noch wenige KB groß – wichtig, wenn ihr über **Symcon Connect** zugreift (bei mir war das 1-GB-Limit vorher erreicht).

### 🎮 Fernbedienung als eigene Kachel (neu)

Option **„Kachel Fernbedienung“** – mit **vier eigenen Designs**, umschaltbar über das **Zahnrad** in der Kachel:
**Touchfläche** (wischen = Pfeile, tippen = OK), **Stabfernbedienung**, **Kachelraster** (große Kacheln, kinderfreundlich) und **Mediathek-Stil** (mit laufendem Titel).
Ein/Aus mit Status, Eingangsauswahl, Pfeile/OK (gedrückt halten = wiederholen), Lautstärke, Kanal, Zurück/Home/Menü/Ton aus, Wiedergabetasten und App-Knöpfe (Plex bzw. Jellyfin, Netflix, Prime Video, YouTube, Disney+ – eigene Liste möglich). Die Kachel passt sich ihrer Größe an.

Gesteuert wird über die eingebaute TV-Steuerung – **LG, Samsung, Sony, Roku, Fire TV / Android TV**. Bei anderen Playern (z. B. Apple TV) über die Fernsteuerung der Plex- bzw. Jellyfin-App, solange sie offen ist.
*LG:* einmal neu **„Mit TV koppeln“**, damit Lautstärke, Kanäle, Eingänge und Pfeiltasten erlaubt sind.

### 🔥 Fire TV / Android TV eingebaut (neu)

Neue Einschaltvariante **„Fire TV / Android TV eingebaut (ADB)“**: Gerät wecken, Plex- bzw. Jellyfin-App starten, Zustand und laufende App erkennen – **ADB ist direkt im Modul umgesetzt**, kein Zusatzprogramm nötig.
Einrichten: am Fire TV *Einstellungen › Mein Fire TV › Entwickleroptionen › ADB-Debugging* einschalten, IP-Adresse eintragen, **„Mit TV koppeln“** und am Fernseher „USB-Debugging zulassen“ bestätigen. Den Fernseher schaltet HDMI-CEC mit ein.
In der Plex-App bitte **„Advertise as player“** einschalten (Einstellungen › Erweitert), sonst taucht das Gerät nicht als Player auf.

### 🕒 Verlauf & Fernsehzeit Kinder (neu)

- **Verlauf** als Karten mit Cover: Titel, Folge, Zeitraum, Dauer, Benutzer, Quelle; Antippen zeigt Ton/Video. Andere TV-Apps (Netflix, Prime Video, Live-TV …) je Tag als kleine Chips (LG und Fire TV / Android TV).
- **Fernsehzeit der Kinder** je Tag mit Balken bis zur Grenze, mit ◀ ▶ tageweise zurückblättern (60 Tage). Bei Erreichen der Grenze einmal am Tag eine Meldung (Meldungszentrale) und optional ein eigenes Skript.
- Anzeigenamen für Konten (z. B. `login=Eltern`).

### 🛠 Hilfe bei Problemen

- **„Player-Diagnose (für Support)“** listet, welche Player Server und Plex-Konto kennen – ohne Token, zum Posten hier im Thread.
- Geräte, die sich nicht als Player anbieten, erscheinen mit dem Hinweis „nicht als Player angekündigt“; Player-ID notfalls von Hand.
- Ausgeschaltete Player werden mit Namen statt ID angezeigt.

### Abspielgeräte – Stand

| Gerät | Abspielen | Einschalten + App | Fernbedienung | Status |
|---|---|---|---|---|
| LG webOS (Plex/Jellyfin) | ✅ | ✅ eingebaut | ✅ | **getestet** |
| Samsung Tizen | ✅ | ✅ eingebaut | ✅ | ungetestet |
| Sony Bravia | ✅ | ✅ eingebaut | ✅ | ungetestet |
| Roku | ✅ | ✅ eingebaut | ✅ | ungetestet |
| Fire TV / Android TV / Shield | ✅ | ✅ eingebaut (ADB) | ✅ | ungetestet – **Tester gesucht** |
| Apple TV | ✅ | ⚠️ über Fernseher/CEC oder eigenes Skript | über Plex-App | ungetestet – **Tester gesucht** |

### Update einspielen

**Konsole › Module Store › Plex / Jellyfin Mediathek › Aktualisieren** (Beta-Kanal).

⚠️ Getestet habe ich mit einem LG-TV, Plex und Jellyfin auf dem NAS. Für **Samsung, Sony, Roku, Fire TV / Android TV und Apple TV** freue ich mich sehr über Rückmeldungen – am besten mit dem Text von „Verbindung testen“ bzw. „Player-Diagnose“.

*[Screenshots einfügen: Mediathek mit Banner · Liste · Jetzt läuft (Ruhebild) · Fernbedienung (4 Designs) · Verlauf]*

Alle Details: https://github.com/cbeham1/symconPLEXMediathekPLAYER/blob/main/README.de.md
