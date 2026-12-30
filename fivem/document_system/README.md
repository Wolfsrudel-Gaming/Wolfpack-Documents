# Wolfpack Documents ohne Webseite (`document_system`)

Das ganze Dokumentensystem läuft in dieser Resource, direkt im FiveM-Server. Kein Webserver, keine Domain, keine Datenbank
zum Einrichten. Spieler benutzen es wie gewohnt über das DocumentTablet. Von außen ist nichts erreichbar.

> **Zuerst auf einem Testserver ausprobieren.** Die Resource ist mit einem nachgestellten FiveM-Server unter Linux und Windows
> geprüft, aber noch nicht in einem echten.

## Voraussetzungen

- FiveM-Serverdateien mit Node 22 (aktuelle empfohlene Version)
- `document_tablet` ab 1.19 mit `ox_lib` und `ox_inventory`
- etwa 300–500 MB freier Arbeitsspeicher und 50 MB Speicherplatz

## Einrichten

1. Die Ordner `document_system` und `document_tablet` aus dem fertigen Paket nach `resources/` kopieren.
   (Der Ordner im Quelltext genügt nicht, ihm fehlen `system/` und `runtime/`.)
2. In die `server.cfg`, in dieser Reihenfolge:
   ```cfg
   add_unsafe_worker_permission "document_system"
   set sams_url "local"
   ensure document_system
   ensure document_tablet
   ```
   Ein vorhandenes `set sams_url "https://…"` dabei ersetzen. `sams_api_key` wird nicht gebraucht.
3. Server starten. In der Konsole erscheint `Version … bereit – ohne Webseite`.
4. In der Serverkonsole das erste Konto anlegen und das Einmalpasswort notieren:
   ```
   documents admin <Benutzername> <Name>
   ```
5. Im Spiel das Tablet öffnen, anmelden und ein eigenes Passwort festlegen. Neue Hauptadministratoren müssen danach die
   Zwei-Faktor-Anmeldung einrichten. Wer das nicht will: `documents 2fa off` in der Konsole.

**Warum die Freigabe?** `add_unsafe_worker_permission` erlaubt der Resource einen eigenen Thread. Ohne ihn würde jeder
Seitenaufruf den Spielserver kurz anhalten. Fehlt die Zeile, startet das System nicht und schreibt sie in die Konsole.

## Konsolenbefehle

Nur in der Serverkonsole, nicht im Spiel.

| Befehl | Wirkung |
|---|---|
| `documents admin <Benutzername> <Name>` | Hauptadministrator mit Einmalpasswort anlegen |
| `documents reset <Benutzername>` | Neues Einmalpasswort, Sperre und Zwei-Faktor-Anmeldung aufheben |
| `documents 2fa off\|optional\|ranks\|all` | Zwei-Faktor-Anmeldung für alle umstellen |
| `documents backup` | Datenbank jetzt sichern |
| `documents status` | Version, Antwortzeiten, Speicher |

## Daten, Sicherung, Update

- Alle Daten liegen in `document_system/data/`. **Diesen Ordner nie löschen** und nie in ein öffentliches Git-Repository legen.
- Jeden Tag entsteht eine Sicherung der Datenbank in `data/storage/backups/`. Hochgeladene Dateien liegen in
  `data/storage/attachments/`. Beides ab und zu auf einen anderen Rechner kopieren.
- Zurückspielen: Server stoppen, die gewünschte `.sqlite.gz` entpacken, als `data/documents.sqlite` ablegen, Server starten.
- Update: Server stoppen, in `document_system` alles **außer `data/`** durch das neue Paket ersetzen, starten.
  Ändert das Update die Datenbank, entsteht vorher von selbst eine Sicherung.

## Umzug von der Webseite

Auf dem Webserver:

```bash
php bin/sams export-ingame          # mit Docker: docker compose exec -T app php bin/sams export-ingame
```

Das legt ein Archiv mit Datenbank und hochgeladenen Dateien in `storage/export/` ab. Die Webseite bleibt dabei unverändert.
Das Archiv auf dem Spielserver bei gestoppter Resource in den Ordner `document_system/` entpacken, sodass
`document_system/data/documents.sqlite` entsteht. Konten, Passwörter, Akten und Dokumente sind danach da.
Das Archiv enthält alle Akten: nach dem Umzug auf beiden Rechnern löschen.

Ab dann gibt es zwei getrennte Datenbestände. Wieder zur Webseite wechseln: `sams_url` und `sams_api_key` zurückstellen.
Was inzwischen im Spiel entstanden ist, kommt dabei nicht mit.

## Einstellungen (alle freiwillig, `server.cfg`)

```cfg
set documents_timezone "Europe/Berlin"
set documents_discord_bot_token "…"     # Direktnachrichten und Rollen-Sync
set documents_discord_guild_id "…"
```

Discord-Webhooks werden wie bisher im System unter *Verwaltung → Discord* eingetragen.

## Unterschiede zur Webseite

| Webseite | ohne Webseite |
|---|---|
| Zugriff von zuhause und vom Handy | nur im Spiel |
| Bürgerportal im Browser mit Discord-Anmeldung | `/buergerportal` im Spiel, Spieler werden an ihrer Discord-Kennung erkannt (Discord muss mit FiveM verbunden sein) |
| Echtheitsprüfung per QR-Code am Handy | `/echtheit` im Spiel, Prüfcode eingeben |
| Drucken und PDF im Browser | nur an den Druckern im Spiel |
| Freigabe-Links nach außen | entfallen |
| Mehrere Spielserver an einem Portal | jeder Server hat seine eigenen Daten |
| Andockstellen per HTTP und Exports | nur per Exports von `document_tablet` |

## Wie viele Spieler gleichzeitig?

Seiten werden nacheinander bearbeitet. Gemessen: etwa 90 ms je Seite unter Linux, 150–260 ms auf einem Windows-Rechner, auf dem
nebenbei gespielt wurde. Das sind rund 4 bis 10 Seiten pro Sekunde für alle Spieler zusammen. Mehr reiht sich ein, der Spielserver
selbst wird dadurch nicht langsamer. Wird es zu voll (`documents status` zeigt lange Zeiten), ist der Betrieb mit Webseite schneller.

## Sicherheit

- Jeder Spieler hat seine eigene Sitzung. Sie bleibt auf dem Server und endet beim Verlassen.
- Höchstens 6 offene Anfragen und 8 Seiten pro Sekunde je Spieler, danach wird gebremst.
- Statt der IP-Adresse steht im Protokoll eine aus der Lizenz berechnete Kennung.
- Bilder von Internetadressen holt der Server nur von öffentlichen Adressen, höchstens 3 MB.

## Probleme

- **Tablet zeigt „nicht erreichbar“:** `documents status` in der Konsole eingeben, dort steht der Grund.
- **Fehlermeldungen** stehen in `data/storage/logs/`.

Enthaltene Software und Lizenzen: `runtime/LIESMICH.txt`.
