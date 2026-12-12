# Plex Mediathek (IP-Symcon)

Browse your Plex libraries in the Symcon tile visualization – covers, search, sorting, series with seasons and
episodes – and play a title on any Plex player (smart TV, Fire TV, Apple TV, Shield …) with one tap.
If the TV is off, the module switches it on first (LG webOS module, any switch variable or a script) and starts the Plex app.

* Any Plex Media Server (NAS, PC, Docker) – address + Plex token
* Any Plex player of the account (selection list)
* Libraries can be hidden, ordered and protected with a 4-digit PIN (checked on the server side)
* Covers are cached locally and preloaded every night
* Remote control: play / pause / stop
* Tile visualization (Symcon 8.1+); optional HTML box variable for the WebFront

## Setup
1. Create an instance „Plex Mediathek“.
2. Enter the server address (e.g. `http://192.168.1.10:32400`) and the Plex token, apply, reopen the form.
3. Select the player, choose how the TV is switched on.
4. Optional: mark libraries as „PIN required“ and set a 4-digit PIN.
5. Place the instance in the tile visualization.

## Functions
| Function | Description |
|---|---|
| `PLEXMT_Play(int $id, string $RatingKey, bool $Resume)` | Plays a title (Plex rating key) on the player |
| `PLEXMT_Command(int $id, string $Command)` | `play`, `pause`, `stop`, `skipNext`, `skipPrevious`, `stepForward`, `stepBack` |
| `PLEXMT_PreloadCovers(int $id)` | Loads all missing covers into the cache |
| `PLEXMT_TestConnection(int $id)` | Checks server and player |

Scripts for switching on / starting the app receive `$_IPS['ACTION']` (`PowerOn` / `StartPlex`) and `$_IPS['INSTANCE']`.
