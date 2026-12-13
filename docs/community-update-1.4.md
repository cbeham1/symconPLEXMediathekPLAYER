## Update 1.4 (Beta im Store) – jetzt auch für Jellyfin, beide in einer Kachel, Server werden automatisch gefunden

Die Mediathek funktioniert ab Version 1.3 wahlweise mit **Plex** oder mit **Jellyfin** – gleiche Kachel, gleiche Bedienung. Ab **1.4** gehen auch **beide in derselben Kachel**: oben rechts erscheint ein Umschalter **Plex | Jellyfin**.

### Server automatisch finden

Oben in der Instanz gibt es den Knopf **„Server im Netzwerk suchen“**. Er findet Plex-Server (GDM) und Jellyfin-Server (Autodiscovery) im lokalen Netz – einfach den gefundenen Server auswählen, Servertyp und Adresse werden eingetragen. Wer mag, trägt beides weiterhin von Hand ein.

### Jellyfin einrichten

1. **Servertyp „Jellyfin“** (bzw. per Suche), Adresse z. B. `http://192.168.1.10:8096`.
2. **API-Schlüssel:** Jellyfin im Browser › Dashboard › **API-Schlüssel** › **+** › Name „Symcon“ › Schlüssel ins Feld „Jellyfin-API-Schlüssel“ kopieren.
3. Übernehmen, Formular neu öffnen, **Jellyfin-Benutzer** wählen – die Mediathek zeigt dessen Bibliotheken, Gesehen-Status und „Weiterschauen“ (z. B. ein eigener Benutzer „Kinder“).
4. **Player** wählen (die Liste zeigt alle Geräte, die schon mit Jellyfin verbunden waren, z. B. „LG Smart TV – Jellyfin Web“).

Mit Jellyfin funktioniert alles wie gewohnt: Cover, Detailfenster, Serien mit Staffeln/Folgen, **PIN-Schutz**, Abspielen am TV mit Pause/Play/Stopp, Kachel **„Jetzt läuft“** und **Infodurchsagen** („Neu in Jellyfin: …“).

Die eingebaute TV-Steuerung (LG, Samsung, Sony, Roku) startet dann automatisch die **Jellyfin-App** statt der Plex-App. Zum Abspielen muss die Jellyfin-App am TV angemeldet sein.

### Plex und Jellyfin gleichzeitig – in einer Kachel

In der Instanz unter **„Zweiter Medienserver“** den jeweils anderen Server eintragen (Adresse, Token bzw. API-Schlüssel, übernehmen, Formular neu öffnen, Benutzer und Player wählen). Die Serversuche erledigt das Eintragen auch automatisch: Wird ein Server des anderen Typs gefunden und gewählt, landet er als zweiter Server.

In der Titelzeile der Kachel erscheint dann der Umschalter **Plex | Jellyfin** – die Auswahl bleibt pro Gerät gespeichert (Tablet im Kinderzimmer z. B. Jellyfin, Wohnzimmer Plex). TV-Steuerung, PIN und Anzeige gelten für beide; die Bibliotheken des zweiten Servers stehen unter „Bibliotheken und PIN“ mit dem Servernamen davor – **PIN-Schutz dort eigens setzen**. „Jetzt läuft“ und die Durchsagen berücksichtigen beide Server.

Wer lieber getrennte Kacheln will, legt zwei Instanzen mit eigenem WebHook-Pfad an (z. B. `/hook/jellyfinmediathek`). Eine neue Instanz übernimmt nie den Pfad einer bestehenden; ist er schon belegt, zeigt die Instanz einen Hinweis.

Bei einer Plex-Instanz kann die Kachel „Jetzt läuft“ zusätzlich anzeigen, was auf einem Jellyfin-Gerät läuft (Anzeige › Jellyfin-Adresse, API-Schlüssel, Gerätename).

### Update einspielen

**Konsole › Module Store › Plex Mediathek › Aktualisieren** (Beta-Kanal). Bestehende Plex-Instanzen laufen unverändert weiter.

⚠️ Getestet mit Jellyfin 12.4 (Docker auf dem NAS) und einem LG-TV: Suche, Bibliotheken, Cover, Serien, PIN, Durchsagen, Abspielen und Stopp. Das Abspielen läuft über die offizielle Jellyfin-Fernsteuerung (wie „Abspielen auf“ in der Jellyfin-App); wenn der TV erst eingeschaltet wird, wartet das Modul, bis die Jellyfin-App bereit ist. **Rückmeldungen von anderen Jellyfin-Installationen und Geräten sind sehr willkommen** – am besten mit dem Text von „Verbindung testen“ und dem Debug-Fenster der Instanz.

Alle Details: https://github.com/cbeham1/symconPLEXMediathekPLAYER/blob/main/README.de.md
