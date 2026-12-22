## Update 2.7.5 (Beta im Store): „Jetzt läuft“ mit ähnlichen Filmen, Darstellern und Zeitleiste, TV-Status, Tablet-Ansichten

Seit Beitrag #10 (2.3.3) ist einiges dazugekommen. Hier die wichtigsten Neuerungen bis 2.7.5:

### 📺 Kachel „Jetzt läuft“
- **Ähnliche Filme / Serien:** Unten zieht sich eine Posterleiste über die ganze Kachelbreite, gefüllt mit passenden Titeln aus der eigenen Mediathek. Bei Plex kommen sie aus „Ähnliche“ bzw. „Mehr davon“, bei Jellyfin aus „Ähnliche“. Antippen öffnet ein **Infofenster** mit Beschreibung, Jahr, Laufzeit, FSK, Genre, Regie und Darstellern. Darin gibt es *Am TV abspielen* bzw. *Fortsetzen* / *Von Anfang*. Titel aus PIN-geschützten Bibliotheken werden nicht angezeigt.
- **Darsteller:** Unter Jahr und Genre stehen jetzt die Hauptdarsteller („Mit …“).
- **Zeitleiste zum Antippen und Ziehen:** Damit springt man im laufenden Film. Das funktioniert auch im Banner der Mediathek.
- **Zahnrad in der Kachel:** Das Ruhebild lässt sich direkt in der Kachel umschalten und wird je Gerät gemerkt. Antippen eines Titels startet ihn am TV.
- **Neue Ruhebilder:** „Neu in der Mediathek“ (großes Titelbild plus Posterreihe), Bento-Übersicht (Uhr, Weiterschauen, neu diese Woche, Fernsehzeit) und Ambient-Galerie.
- **Hohe Kacheln (Tablet):** kleines Poster oben links, größere Schrift, Beschreibung über die ganze Breite.

### 📡 TV-Status (2.6)
- Neue Statusvariablen: **TV ein** (schaltbar), **TV-App** und **Meldung an TV**. Sie ersetzen bei Bedarf ein eigenes TV-Modul. Dazu gibt es `PLEXMT_ShowMessage` und `PLEXMT_UpdateTV`.
- Ein LG im Standby (Quick Start+) gilt nicht mehr fälschlich als „TV ein“.
- Eine PIN-Freigabe gilt, solange sie gültig ist, auch für die TV-Kachel und den Status. Das Schloss widerruft sie.

### 📱 Tablet-Ansichten (2.7)
- Bei Tablet-Breiten steht das Banner links, die Leisten stehen rechts daneben. So gibt es kein seitliches Scrollen mehr.
- Der Kachelrahmen hat keine Mindesthöhe mehr, und der Platz für die Kachelüberschrift ist abschaltbar.
- Ansicht „Cover“ ist im PC-Browser (ab 1440 px Breite) jetzt deutlich größer als „Kleine Cover“. Auf Tablets bleibt sie wie bisher.
- Fernbedienung im Mediathek-Stil: Ein/Aus und Zahnrad sind gleich große Glas-Tasten.

### Update einspielen
**Konsole › Module Store › Plex / Jellyfin Mediathek › Aktualisieren** (Beta-Kanal), danach die Visualisierung im Browser neu laden.
Infofenster und Zeitleiste in „Jetzt läuft“ gibt es nur im Modus mit Zahnrad (Standard).

Rückmeldungen sind willkommen, besonders wenn das Springen in der Zeitleiste mit eurem Player nicht klappt (bitte mit Player bzw. TV-Modell).


Alle Details: https://github.com/cbeham1/symconPLEXMediathekPLAYER/blob/main/README.de.md
