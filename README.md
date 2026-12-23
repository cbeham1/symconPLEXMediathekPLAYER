# Plex / Jellyfin Mediathek for IP-Symcon

Browse the libraries of a **Plex Media Server** or **Jellyfin server** (NAS, PC, Docker) with covers in the Symcon tile visualization and
**play a movie or an episode on your TV** with one tap – on any Plex or Jellyfin player (LG, Samsung, Sony, Fire TV, Apple TV, Shield …).
If the TV is off, the module switches it on first and starts the app. **Deutsch:** [README.de.md](README.de.md)

![Library](docs/mediathek.png)

![Details](docs/detail.png)

Movies grouped by collection, genre filter and A–Z bar (example data):

![Collections, genre filter and A–Z bar](docs/sammlungen.png)

## Features

* **Plex or Jellyfin** as server – or **both in one tile** with a switch; button **“Search servers in the network”** finds both automatically
* Title row “Library on *server* with *TV*” (names from the server or freely selectable)
* Libraries as groups and categories (e.g. “Movies Kids” → **Movies › Kids**), order and visibility per library
* Cover grid with search, sorting (A–Z, newest, year, rating), “Unwatched” filter, check mark for watched titles and progress bar; placeholder for missing covers
* **Genre filter** next to the sorting and **collections** as one cover (see [Genre filter and collections](#genre-filter-and-collections-from-28))
* Large **detail dialog** with background art, summary, age rating, duration, rating, resolution, audio, genre, director and cast;
  “Play on TV” or “Resume” / “From the beginning”
* **Series**: seasons and episodes, “Continue” with the next episode
* **PIN protection**: single libraries (e.g. “Adults”) only with a 4-digit PIN; checked on the server (list, episodes and playback),
  unlocked for a configurable number of hours, locked for 5 minutes after 5 wrong attempts

  ![PIN](docs/pin.png)
* **Switching on** the TV: **LG webOS built in** (power on + start Plex app, no additional module), **Wake-on-LAN** (built in), LG webOS module (power on + start Plex app), any switch variable or your own script
* Footer with status (“Switching TV on …”, “Playing on TV: …”) and pause / play / stop
* Covers are cached locally and completed every night – the tile loads instantly
* Optional additional HTML box variable for the WebFront
* Optional tile **“Now playing”** (HTML box variable): poster, backdrop, title, leading actors, audio track, progress and end time, below it a strip of **“Similar movies / series”** from your own library (tap = info window with play); time line to tap/drag (also in the library banner)
  of the title on the selected player; titles from PIN libraries only as a note

## Requirements

* IP-Symcon 8.1 or newer (tile visualization)
* Plex Media Server with a **Plex token** or Jellyfin server (10.8+) with an **API key** in the local network
* A player that allows remote control: Plex app (signed in with the same Plex account) or Jellyfin app on a smart TV or box

## Setup

1. Install the module from the Module Store and create an instance **Plex Mediathek**.
2. **“Search servers in the network”** and pick the server found (or enter server type and address by hand, e.g.
   `http://192.168.1.10:32400` for Plex, `http://192.168.1.10:8096` for Jellyfin).
   Then enter the **Plex token** (see below) or the **Jellyfin API key**, apply, reopen the form.
   With Jellyfin select the **user** whose libraries and watched state are shown.
3. Select the **player** and choose under “Switching on the TV” how the TV is switched on
   (LG webOS: select the device, the app ID of Plex is `cdp-30`).
4. Optional: under “Libraries and PIN” set order, visibility and “PIN required” and enter a 4-digit PIN.
5. “Test connection” and place the instance as a tile in the tile visualization.

The page can also be opened directly in a browser: `http://<symcon>:3777/hook/plexmediathek`.

## Jellyfin

* **API key:** open Jellyfin in a browser › Dashboard (administration) › **API keys** › **+** › name e.g. “Symcon” › copy the key into
  the field “Jellyfin API key”.
* **User:** after saving the key reopen the form and select the user (e.g. “Kids” shows only their libraries).
* **Player:** the list shows all devices that have been connected to Jellyfin (e.g. “LG Smart TV – Jellyfin Web”). For playback the
  Jellyfin app on the TV must be running and signed in – with the built-in TV control the module starts it
  (LG: `org.jellyfin.webos`, Samsung: `AprZAARz4r.Jellyfin`, Sony/Roku: from the app list).
* PIN protection, series, continue watching, “Now playing” and announcements work like with Plex.
* **Plex and Jellyfin in one tile:** under “Second media server” enter the other server (address, token or API key, apply, reopen the
  form, select user and player). A switch **Plex | Jellyfin** appears in the title row of the tile; the choice is kept per device.
  TV control, PIN and display settings are shared; the libraries of the second server are listed under “Libraries and PIN” with the
  server name (set the PIN protection there too). “Search servers in the network” enters a found server of the other type as second server.
* Alternatively two separate instances (different WebHook paths, e.g. `/hook/jellyfinmediathek`).

## Plex token and server address – step by step

The **Plex token** is a kind of password that lets Symcon access your Plex server. To find it (2 minutes, best on a PC):

1. Open **https://app.plex.tv** in a browser and sign in with your Plex account (or `http://<IP-of-your-NAS>:32400/web`).
2. Choose a library on the left (e.g. “Movies”) and **click any movie** so that its detail page is open.
3. Click the **three dots “⋯”** (More) → **“Get Info”**.
4. Click **“View XML”** at the bottom left. A new tab with a lot of text opens – the text does not matter.
5. Click into the **address bar** of that tab. At the very end there is something like `…&X-Plex-Token=AbCdEf12345-gHiJkL_mN`.
6. Copy **only the characters after `X-Plex-Token=`** (usually about 20 characters, up to the end or the next `&`).
7. In Symcon open the instance **Plex Mediathek**, paste the token into **“Plex token”**, click **“Apply”**, close and
   reopen the form, then **“Test connection”**.

**Server address:** `http://` + IP address of the device running Plex Media Server (NAS, PC) + `:32400`,
e.g. `http://192.168.1.10:32400`. You can see the IP in the address bar from step 5 or in your router / NAS.

**Good to know:** the token is like a password – do not share it or show it in forums or screenshots. If you change your
Plex password or sign out “of all devices”, the token becomes invalid – just get a new one. If no player appears in the
form, open the Plex app on the TV (same Plex account) and reopen the form.

**Fire TV / Android TV missing or listed as “not advertised as player”:** in the Plex app on the device enable
**“Advertise as player”** (usually settings → advanced; Fire TV: update the Plex app to the current version, older versions did not
advertise as player), restart the app, keep it open and reopen the form. If the Plex server runs
in Docker, use network mode `host`, otherwise it cannot discover players in the LAN. The field **“Player ID entered
manually”** takes a player identifier directly (overrides the list), e.g. the `machineIdentifier` from
`http://<server>:32400/clients?X-Plex-Token=…`. If the Plex server does not see the player (other subnet,
server in Docker) but the player is online at plex.tv, the library controls it **directly** via its local address. The
button **“Player diagnosis (for support)”** lists the players known to the server and the Plex account – without token.
**Time limit for loading a library** (default 20 s) can be raised for very large libraries.

## Display (from 1.6)

Everything under **Display** in the instance:

| Setting | Values |
|---|---|
| Header | **Compact** or **banner of the title playing** (scene, poster, progress, end time, large pause/stop buttons; compact when nothing plays) |
| Default view | Covers · Small covers · Large covers · List · Shelves (continue watching, recently added, not yet watched, all titles) |
| Views offered | view buttons in the tile; the choice is kept per device |
| Navigation | Scroll · **Pages** (as many titles as fit into the tile; arrows ‹ ›, swipe, mouse wheel, keys ← →) · **Pages + A–Z bar** (when sorted A–Z) |
| Colour scheme | Plex gold · accent colour of the visualisation (if readable, otherwise gold) · Jellyfin · Light |

**Tile “Now playing” – picture when nothing plays:** New in the library (fan of the 5 newest posters) · movie tip (scene of a
title not yet watched, changes every 30 min) · cinema curtain · quiet TV with clock ·
**bento overview** (clock, continue watching, new this week, kids' screen time) · **ambient gallery** (cross-fading scenes of new titles with glass card and clock). Own views for “server not reachable” and
“title from a protected library”. Only libraries without PIN are used.

**Tablets (from 2.7):** at tablet widths the banner of the title playing is on the left and the selection bars are next to it on the right.
Tall “Now playing” tiles show a small poster at the top left, larger fonts and the summary across the full width.

**A–Z bar (from 2.9.5):** a letter jumps exactly to the first title with this letter; letters without titles are greyed out.

## Genre filter and collections (from 2.8)

- **Genre filter:** selection next to the sorting with the number of titles per genre, e.g. “Science Fiction (42)”.
  In German, English Plex genres are translated and duplicates merged.
- **Collections (from 2.9):** with the option **“Group films by collection”** (under Display, off by default) the movies of a Plex collection
  or Jellyfin box set appear as **one cover** with a golden ribbon “COLLECTION” and the number of movies – from two movies in the same library.
  The search also finds movies inside a collection.
- **Collection window:** a tap shows poster, years, total duration, number of watched movies, summary, genres, a button for the next unwatched
  movie and all movies as covers below. “‹ Collection …” leads back from the movie window.

![Collection window (example data)](docs/sammlung-fenster.png)

**Filter bar and icons (from 2.10):** consistent line icons; on wide screens the filter bar fits into one line, the number of titles is shown
next to the page number, and the covers use the free height.

![Library with one-line filter bar (sample data)](docs/leiste.png)

*Sample data. Posters: Big Buck Bunny, Sintel, Tears of Steel (CC BY 3.0), Cosmos Laundromat, Spring (CC BY 4.0) © Blender Foundation; others public domain, all via Wikimedia Commons.*

## Streaming services: Netflix, Disney+, Prime Video (from 2.10)

Under **Streaming services** Netflix, Disney+ and Prime Video can be switched on one by one (default off). Each service appears as its own group
with **Movies** and **Series**: the most popular titles in the selected country with covers, search, genre, sorting and detail window.

1. Get a free **TMDB API key**: themoviedb.org › Settings › API (API key or API read access token).
2. Enter the key, select services and country, apply, **“Test streaming services”**.
3. Order and PIN protection: reopen the form › **Libraries and PIN**. The PIN protects the tile only, not the app on the TV.

- **Playing** switches the TV on and opens the app of the service (built-in TV control required); search for the title there.
- **Start Netflix titles directly** (LG built in, experimental, default off): the title ID comes from Wikidata; without an ID only the app opens.
- The search covers the loaded titles only (default 300 per library, at most 1000). The lists are renewed every 12 hours.
- Watch lists, “continue watching” and the watched state of the services are not available.

<img src="docs/tmdb.svg" alt="TMDB" width="140">

Titles and pictures: [TMDB](https://www.themoviedb.org) · availability: [JustWatch](https://www.justwatch.com). This product uses the TMDB API but is
not endorsed or certified by TMDB. The TMDB key is free for non-commercial use only.

## History and kids' screen time (from 2.0)

Switch on under **History and kids' screen time**. Every 15 s the instance records what plays on the TV:

- **Titles** of Plex and Jellyfin (both servers) as cards with cover, year, episode, period, duration, user and source;
  deviations like transcoding are highlighted, tapping shows audio/video. New entry for another title or after a 6 h pause.
- **Other apps** of an LG TV (Netflix, Prime Video, live TV …) per day as small chips – with built-in LG control or the LG webOS module.
- **Kids' screen time**: users counted as kids, minutes per day with a bar up to the limit; page back day by day with ◀ ▶
  (60 days) including the titles watched. Variable “Kids' screen time today (min)”. When the limit is reached: one message a day
  (Meldungszentrale) and optionally your own script (`$_IPS['MINUTES']`, `$_IPS['TEXT']`).
- **Display names** for accounts, e.g. `login=Parents`.
- Missing covers of older entries are looked up in the libraries step by step.
- **Import** from a string variable (list of entries or days) in the actions.

## Switching on the TV

| Option | Needs | Starting the Plex app |
| --- | --- | --- |
| **LG webOS built in** (recommended for LG) | IP and MAC address of the TV, pair once | yes, automatically |
| **Samsung Tizen built in** (2016+) | IP (+ MAC recommended), pair once | yes, automatically (app ID 3201512006963) |
| **Sony Bravia built in** | IP + pre-shared key | yes, automatically (from the app list) |
| **Roku TV built in** (TCL, Hisense, …) | IP | yes, automatically (from the app list) |
| **Wake-on-LAN** | only the MAC address of the TV | done by the TV itself (last used app / autostart) or the optional app script |
| **LG webOS module** | module “WebOS” from the store | yes, automatically |
| **Switch variable** | e.g. smart plug, IR/CEC gateway | optional app script |
| **Script** | your own script (`$_IPS['ACTION'] = 'PowerOn'`) | optional app script |
| **Not at all** | – | the player must be ready (e.g. streaming box with the Plex app open) |

**Setting up LG webOS built in** (LG TVs from 2014, webOS 1 to current – no additional module):
1. On the TV switch on **“Mobile TV On”** / **“Wake on LAN”** (Settings › General › Devices or Network).
2. Look up IP and MAC address of the TV (TV menu › network › connection status or router); a fixed IP is recommended.
3. In the instance select “Switch on with” → **LG webOS built in**, enter IP and MAC, apply.
4. Switch the TV on, click **“Pair with TV”** and **confirm** the request on the TV (60 s).
   If you already use the LG WebOS module, click **“Take over IP, MAC and pairing from the LG WebOS module”** instead –
   no new confirmation needed.
5. **“Test TV connection”** shows the app in the foreground (Plex = `cdp-30`).

The library wakes the TV via Wake-on-LAN, connects (port 3001 TLS, otherwise 3000) and launches the Plex app until the
Plex player appears.

**Samsung (Tizen, 2016+):** switch on “Power on with mobile” / “Wake on LAN” (Settings › General › Network › Expert
settings). Select **Samsung Tizen built in**, enter IP and MAC, switch the TV on, **“Pair with TV”** and choose “Allow”
on the TV. Plex is started via app ID `3201512006963`.

**Sony Bravia:** Settings › Network › Home network › IP control: authentication “Normal and Pre-Shared Key”, set a key;
switch on “Remote start”. Select **Sony Bravia built in**, enter IP and the same key. The Plex app is looked up in the
app list of the TV.

**Roku TV:** Settings › System › Advanced system settings › “Control by mobile apps” = Enabled; Power › “Fast TV start”
on. Select **Roku TV built in**, enter the IP. The Plex app is looked up in the app list.

For all: **“Test TV connection”** shows the power state and the Plex app found. Samsung, Sony and Roku follow the
manufacturers' interfaces but have not been tested on a device yet – feedback welcome.

**Setting up Wake-on-LAN:**
1. Enable power-on via network on the TV – depending on the brand “Wake on LAN”, “Mobile TV On” (LG),
   “Power on with mobile / network” (Samsung) or “Remote start” (Sony).
2. The **MAC address** is shown in the TV menu under network / connection status or in the device list of your router.
   Use the Wi-Fi MAC for Wi-Fi and the LAN MAC for a cable connection.
3. In the instance select “Switch on with” → **Wake-on-LAN** and enter the MAC address. The broadcast address usually fits
   (`255.255.255.255`); otherwise use the one of your network, e.g. `192.168.1.255`.
4. To have the Plex app start by itself: leave Plex open as the last app before switching the TV off, or set Plex as the
   start app of the TV (if available).

After waking the TV the library waits until the Plex player appears (adjustable wait time) and repeats the wake packet.
Optionally a power variable tells whether the TV is already on.

### Fire TV / Android TV (from 2.1)

Switch on with **“Fire TV / Android TV built in (ADB)”**: wakes the device, starts the Plex or Jellyfin app
(`com.plexapp.android` / `org.jellyfin.androidtv`, changeable as app ID) and detects the running app for the history.
ADB is implemented in PHP inside the module – no additional program needed.

1. Fire TV: Settings › My Fire TV › Developer options › **ADB debugging** on (if missing: Settings › My Fire TV › About,
   click the device name 7 times).
2. Enter the IP address of the Fire TV, apply, switch the Fire TV on, **“Pair with TV”** and allow “USB debugging” on the TV
   (tick “Always allow from this computer”).
3. HDMI-CEC switches the TV on together with the Fire TV. Enable “Advertise as player” in the Plex app (see above).

## Remote control (from 2.2)

Switch on **Remote control tile** under **Remote control** → HTML box variable “Remote control” (own tile). **Four designs** – touch surface (swipe = arrows, tap = OK), stick remote, tile grid, library style (with the title playing) – default in the instance, switchable in the tile with the **gear** (kept per device). LG built in: pair once more. Power with status,
input selection (LG, Sony, Roku), D-pad with OK, volume and channel (hold = repeat), back/home/mute/menu, rewind/play/pause/stop/fast
forward and app buttons (Plex or Jellyfin first, then Netflix, Prime Video, YouTube, Disney+ – own list as `Name=App-ID; …`). Uses the
built-in TV control (LG, Samsung, Sony, Roku, Fire TV / Android TV via ADB); with other players (e.g. Apple TV) the remote of the
Plex / Jellyfin app while it is open.

If nothing is playing via Plex or Jellyfin, the remote control shows the app in the foreground of the TV (Netflix, Disney+ …, from 2.9.4).

## TV status variables (from 2.6)

With built-in TV control (LG, Samsung, Sony, Roku, Fire TV / Android TV) the option **"TV status variables"** under "Switching on the TV"
creates three variables that replace a separate TV module (e.g. for scenes "TV on → dim the light"):

- **TV on** (Boolean, switchable – `RequestAction(ID, false)` switches off), queried every 30 s (adjustable). LG like webOS: state
  "Active", "Screen Off" or "Screen Saver" = on.
- **TV app** – app in the foreground by name (Netflix, Live TV, HDMI 1 …; LG: app names after "Pair with TV"), empty on the home screen or with the TV off.
- **Message to TV** (LG only) – a written text is shown as a notification on the TV; also `PLEXMT_ShowMessage(ID, 'Text')`.

## Sonos soundbar on the TV (from 2.8)

If the TV sound runs through a Sonos soundbar (Arc, Beam, Ray, Playbar …), enter its IP address (a surround speaker or sub of the same room works too, the module finds the soundbar itself) under „Switching on the TV“ at
**„Sonos soundbar of the TV“**. If radio or music was played on this Sonos in the meantime, the module switches it back to the TV
input when a title starts and when playback continues (play after pause, in the library as well as on the remote tile).
If the soundbar is a member of a Sonos group, it leaves the group first. If it is already on TV, nothing happens.

## Announcements and messages

- **Infodurchsagen** (announcement modules): the instance offers `PLEXMT_GetAnnouncement` and is found automatically.
  It announces (info) titles added in the last 24 h – only from visible libraries **without PIN** –, for “now” what is
  playing on the TV, and as a notice “The Plex server … is not reachable.”
- **Meldungszentrale Visu:** under “Announcements and messages” switch on **“Use Meldungszentrale for status and error
  messages”** and choose a message list. Status messages (“Playing on TV: …”, category info) and errors (TV does not
  switch on, player not reachable, category error) are written there; categories and display duration are adjustable.
  If the module is not installed, the option is greyed out.

Scripts for switching on / starting the app receive `$_IPS['ACTION']` (`PowerOn` / `StartPlex`) and `$_IPS['INSTANCE']`.

## PHP functions

| Function | Description |
|---|---|
| `PLEXMT_Play(int $id, string $RatingKey, bool $Resume)` | Plays a title (Plex rating key) on the player, switches the TV on first if necessary |
| `PLEXMT_Command(int $id, string $Command)` | `play`, `pause`, `stop`, `skipNext`, `skipPrevious`, `stepForward`, `stepBack` |
| `PLEXMT_PreloadCovers(int $id)` | Loads all missing covers into the cache |
| `PLEXMT_TestConnection(int $id)` | Checks server and player |
| `PLEXMT_Diagnose(int $id)` | Player diagnosis without token: players at the server, devices of the Plex account (provides, online, local address), control path |
| `PLEXMT_PairTV(int $id)` | LG webOS built in: pair with the TV (confirm on the TV) |
| `PLEXMT_TestTV(int $id)` | LG webOS built in: check the connection, app in the foreground |
| `PLEXMT_TestStreaming(int $id)` | Checks the TMDB key and shows the number of titles per streaming service |
| `PLEXMT_ShowMessage(int $id, string $Text)` | LG built in: notification on the TV (true = shown) |
| `PLEXMT_UpdateTV(int $id)` | Update the TV status variables now |
| `PLEXMT_GetAnnouncement(int $id, string $Context)` | Announcement interface v1 (JSON `{"version":1,"source",…,"items":[{"topic","text","severity","reason"}]}`) |

## Donate

If you like the module and want to say thanks, I appreciate a small donation – entirely voluntary, without any claim to support.

[☕ Donate via PayPal](https://www.paypal.com/donate/?hosted_button_id=ZKZCWLUTWKTCQ)

## License

Free for private, non-commercial use: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/) (attribution, non-commercial, share alike). Commercial use only by arrangement.

Plex is a trademark of Plex, Inc. This module is not an official Plex product.
