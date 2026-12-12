# Plex Mediathek for IP-Symcon

Browse the libraries of a **Plex Media Server** (NAS, PC, Docker) with covers in the Symcon tile visualization and **play a movie or an
episode on your TV** with one tap – on any Plex player (LG, Samsung, Sony, Fire TV, Apple TV, Shield …). If the TV is off, the module
switches it on first and starts the Plex app. **Deutsch:** [README.de.md](README.de.md)

![Library](docs/mediathek.png)

![Details](docs/detail.png)

## Features

* Title row “Library on *server* with *TV*” (names from Plex or freely selectable)
* Libraries as groups and categories (e.g. “Movies Kids” → **Movies › Kids**), order and visibility per library
* Cover grid with search, sorting (A–Z, newest, year, rating), “Unwatched” filter, check mark for watched titles and progress bar
* Large **detail dialog** with background art, summary, age rating, duration, rating, resolution, audio, genre, director and cast;
  “Play on TV” or “Resume” / “From the beginning”
* **Series**: seasons and episodes, “Continue” with the next episode
* **PIN protection**: single libraries (e.g. “Adults”) only with a 4-digit PIN; checked on the server (list, episodes and playback),
  unlocked for a configurable number of hours, locked for 5 minutes after 5 wrong attempts

  ![PIN](docs/pin.png)
* **Switching on** the TV: LG webOS module (power on + start Plex app), any switch variable or your own script
* Footer with status (“Switching TV on …”, “Playing on TV: …”) and pause / play / stop
* Covers are cached locally and completed every night – the tile loads instantly
* Optional additional HTML box variable for the WebFront

## Requirements

* IP-Symcon 8.1 or newer (tile visualization)
* Plex Media Server in the local network and a **Plex token**
* A Plex player that allows remote control (Plex app on a smart TV or streaming box, signed in with the same Plex account)

## Setup

1. Install the module from the Module Store and create an instance **Plex Mediathek**.
2. Enter the server address (e.g. `http://192.168.1.10:32400`) and the **Plex token**, apply, reopen the form.
   Token: Plex Web › any title › ⋯ › Get Info › View XML – the value of `X-Plex-Token` in the address.
3. Select the **player** and choose under “Switching on the TV” how the TV is switched on
   (LG webOS: select the device, the app ID of Plex is `cdp-30`).
4. Optional: under “Libraries and PIN” set order, visibility and “PIN required” and enter a 4-digit PIN.
5. “Test connection” and place the instance as a tile in the tile visualization.

The page can also be opened directly in a browser: `http://<symcon>:3777/hook/plexmediathek`.

Scripts for switching on / starting the app receive `$_IPS['ACTION']` (`PowerOn` / `StartPlex`) and `$_IPS['INSTANCE']`.

## PHP functions

| Function | Description |
|---|---|
| `PLEXMT_Play(int $id, string $RatingKey, bool $Resume)` | Plays a title (Plex rating key) on the player, switches the TV on first if necessary |
| `PLEXMT_Command(int $id, string $Command)` | `play`, `pause`, `stop`, `skipNext`, `skipPrevious`, `stepForward`, `stepBack` |
| `PLEXMT_PreloadCovers(int $id)` | Loads all missing covers into the cache |
| `PLEXMT_TestConnection(int $id)` | Checks server and player |

## Donate

If you like the module and want to say thanks, I appreciate a small donation – entirely voluntary, without any claim to support.

[☕ Donate via PayPal](https://www.paypal.com/donate/?hosted_button_id=ZKZCWLUTWKTCQ)

## License

Free for private, non-commercial use: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) (attribution, non-commercial, share alike). Commercial use only by arrangement.

Plex is a trademark of Plex, Inc. This module is not an official Plex product.
