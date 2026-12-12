## Update 1.3 (Beta im Store) – jetzt auch für Jellyfin, Server werden automatisch gefunden

Die Mediathek funktioniert ab Version 1.3 wahlweise mit **Plex** oder mit **Jellyfin** – gleiche Kachel, gleiche Bedienung.

### Server automatisch finden

Oben in der Instanz gibt es den Knopf **„Server im Netzwerk suchen“**. Er findet Plex-Server (GDM) und Jellyfin-Server (Autodiscovery) im lokalen Netz – einfach den gefundenen Server auswählen, Servertyp und Adresse werden eingetragen. Wer mag, trägt beides weiterhin von Hand ein.

### Jellyfin einrichten

1. **Servertyp „Jellyfin“** (bzw. per Suche), Adresse z. B. `http://192.168.1.10:8096`.
2. **API-Schlüssel:** Jellyfin im Browser › Dashboard › **API-Schlüssel** › **+** › Name „Symcon“ › Schlüssel ins Feld „Jellyfin-API-Schlüssel“ kopieren.
3. Übernehmen, Formular neu öffnen, **Jellyfin-Benutzer** wählen – die Mediathek zeigt dessen Bibliotheken, Gesehen-Status und „Weiterschauen“ (z. B. ein eigener Benutzer „Kinder“).
4. **Player** wählen (die Liste zeigt alle Geräte, die schon mit Jellyfin verbunden waren, z. B. „LG Smart TV – Jellyfin Web“).

Mit Jellyfin funktioniert alles wie gewohnt: Cover, Detailfenster, Serien mit Staffeln/Folgen, **PIN-Schutz**, Abspielen am TV mit Pause/Play/Stopp, Kachel **„Jetzt läuft“** und **Infodurchsagen** („Neu in Jellyfin: …“).

Die eingebaute TV-Steuerung (LG, Samsung, Sony, Roku) startet dann automatisch die **Jellyfin-App** statt der Plex-App. Zum Abspielen muss die Jellyfin-App am TV angemeldet sein.

### Plex und Jellyfin gleichzeitig

Einfach zwei Instanzen anlegen – jede mit eigenem WebHook-Pfad (z. B. `/hook/plexmediathek` und `/hook/jellyfinmediathek`). Eine neue Instanz übernimmt nie den Pfad einer bestehenden; ist er schon belegt, zeigt die Instanz einen Hinweis.

Bei einer Plex-Instanz kann die Kachel „Jetzt läuft“ zusätzlich anzeigen, was auf einem Jellyfin-Gerät läuft (Anzeige › Jellyfin-Adresse, API-Schlüssel, Gerätename).

### Update einspielen

**Konsole › Module Store › Plex Mediathek › Aktualisieren** (Beta-Kanal). Bestehende Plex-Instanzen laufen unverändert weiter.

⚠️ Getestet mit Jellyfin 12.4 (Docker auf dem NAS): Suche, Bibliotheken, Cover, Serien, PIN, Durchsagen und Geräteliste. Das Abspielen am TV läuft über die offizielle Jellyfin-Fernsteuerung (wie „Abspielen auf“ in der Jellyfin-App). **Rückmeldungen von anderen Jellyfin-Installationen und Geräten sind sehr willkommen** – am besten mit dem Text von „Verbindung testen“ und dem Debug-Fenster der Instanz.

Alle Details: https://github.com/cbeham1/symconPLEXMediathekPLAYER/blob/main/README.de.md
