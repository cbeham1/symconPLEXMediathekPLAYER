<?php

declare(strict_types=1);

/**
 * Plex Mediathek
 *
 * Browse the libraries of a Plex Media Server (covers, search, series/episodes) in the Symcon visualization
 * and play a title on any Plex player (smart TV, streaming box). Optionally switches the TV on first
 * (LG webOS module, a switch variable or a script) and starts the Plex app.
 *
 * Page and data are served by a WebHook; the tile only contains an iframe.
 */
class PlexMediathek extends IPSModuleStrict
{
    private const LIST_MAX_AGE = 600;      // s
    private const LIST_KEEP_AGE = 604800;  // s, a full list is kept this long if the server answers empty
    private const SECTIONS_MAX_AGE = 3600; // s
    private const WEBOS_DEVICE = '{4E7979D8-52BE-43A9-9B4D-BDD8702D67ED}'; // LG WebOS module (optional, only for taking over the pairing)
    // 2.2: extended rights for the remote control (volume, channels, inputs, keys) – only used after a new pairing
    private const LG_PERMISSIONS_EXT = ['LAUNCH', 'LAUNCH_WEBAPP', 'APP_TO_APP', 'CLOSE', 'READ_APP_STATUS', 'READ_RUNNING_APPS', 'READ_POWER_STATE',
        'CONTROL_POWER', 'CONTROL_INPUT_MEDIA_PLAYBACK', 'READ_NETWORK_STATE', 'WRITE_NOTIFICATION_TOAST', 'CONTROL_AUDIO', 'CONTROL_DISPLAY',
        'CONTROL_INPUT_JOYSTICK', 'CONTROL_INPUT_TV', 'CONTROL_MOUSE_AND_KEYBOARD', 'CONTROL_TV_SCREEN', 'READ_INPUT_DEVICE_LIST',
        'READ_CURRENT_CHANNEL', 'READ_TV_CHANNEL_LIST', 'READ_INSTALLED_APPS', 'READ_COUNTRY_INFO', 'READ_LGE_SDX', 'READ_NOTIFICATIONS', 'SEARCH',
        'WRITE_SETTINGS', 'READ_SETTINGS', 'READ_TV_CURRENT_TIME', 'READ_UPDATE_INFO', 'UPDATE_FROM_REMOTE_APP', 'READ_LGE_TV_INPUT_EVENTS'];
    private const LG_PERMISSIONS = ['LAUNCH', 'LAUNCH_WEBAPP', 'APP_TO_APP', 'CLOSE', 'READ_APP_STATUS', 'READ_RUNNING_APPS',
        'READ_POWER_STATE', 'CONTROL_POWER', 'CONTROL_INPUT_MEDIA_PLAYBACK', 'READ_NETWORK_STATE', 'WRITE_NOTIFICATION_TOAST'];
    private const MESSAGE_LIST ='{FC797F57-A6D7-4515-A937-4C2678FB9B57}'; // Meldungszentrale Visu – Message List
    private const COMMANDS =['play', 'pause', 'stop', 'skipNext', 'skipPrevious', 'stepForward', 'stepBack'];
    private const JF_COMMANDS = ['play' => 'Unpause', 'pause' => 'Pause', 'stop' => 'Stop', 'skipNext' => 'NextTrack',
        'skipPrevious' => 'PreviousTrack', 'stepForward' => 'FastForward', 'stepBack' => 'Rewind'];
    private const PLEX_TOKEN_HINT = 'Plex token: Plex Web › any title › ⋯ › Get Info › View XML – the value of X-Plex-Token in the address.';
    private const JF_KEY_HINT = 'Jellyfin API key: Jellyfin Dashboard › API keys › + (any name, e.g. Symcon).';

    public function Destroy(): void
    {
        // remove the own cache folder (covers, lists) – only <kernel>/plexmediathek/<InstanceID>
        $d = IPS_GetKernelDir() . 'plexmediathek' . DIRECTORY_SEPARATOR . $this->InstanceID;
        if (is_dir($d)) {
            foreach (glob($d . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($d);
        }
        // remove the own hook entry
        $ids = IPS_GetInstanceListByModuleID('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}');
        if (count($ids) > 0) {
            $hooks = json_decode((string)IPS_GetProperty($ids[0], 'Hooks'), true) ?: [];
            $left = array_values(array_filter($hooks, fn($h) => (int)($h['TargetID'] ?? 0) !== $this->InstanceID));
            if ($left !== $hooks) {
                IPS_SetProperty($ids[0], 'Hooks', (string)json_encode($left));
                IPS_ApplyChanges($ids[0]);
            }
        }
        parent::Destroy();
    }

    public function Create(): void
    {
        parent::Create();

        // Media server: 0 Plex, 1 Jellyfin
        $this->RegisterPropertyInteger('ServerType', 0);
        $this->RegisterPropertyString('ServerURL', 'http://127.0.0.1:32400');
        $this->RegisterPropertyString('Token', '');                   // Plex token or Jellyfin API key
        $this->RegisterPropertyString('JellyfinUser', '');            // Jellyfin: user whose libraries / watched state are shown
        $this->RegisterPropertyString('PlayerID', '');
        $this->RegisterPropertyString('PlayerManual', '');            // optional player ID entered by hand (overrides the list)
        $this->RegisterPropertyString('ServerTitle', '');
        $this->RegisterPropertyString('PlayerTitle', '');
        // Optional second media server of the other type (switch Plex | Jellyfin in the tile)
        $this->RegisterPropertyBoolean('AltEnabled', false);
        $this->RegisterPropertyString('AltURL', '');
        $this->RegisterPropertyString('AltToken', '');
        $this->RegisterPropertyString('AltUser', '');
        $this->RegisterPropertyString('AltPlayer', '');
        $this->RegisterPropertyString('AltPlayerManual', '');
        // Switching on
        $this->RegisterPropertyInteger('PowerMode', 0);       // 0 none, 1 LG webOS, 2 switch variable, 3 script, 4 Wake-on-LAN
        $this->RegisterPropertyString('WOLMac', '');
        $this->RegisterPropertyString('WOLBroadcast', '255.255.255.255');
        $this->RegisterPropertyString('LGHost', '');                  // modes 5–8: IP address of the TV (built-in control)
        $this->RegisterPropertyString('SonyPSK', '');                 // mode 7: Sony pre-shared key
        $this->RegisterAttributeString('LGClientKey', '');            // pairing key / token of the TV (LG, Samsung)
        $this->RegisterPropertyInteger('WebOSInstance', 0);
        $this->RegisterPropertyString('PlexAppID', '');               // empty = default of the TV brand
        $this->RegisterPropertyInteger('PowerVariable', 0);
        $this->RegisterPropertyInteger('PowerScript', 0);
        $this->RegisterPropertyInteger('AppScript', 0);
        $this->RegisterPropertyInteger('WaitTime', 45);
        $this->RegisterPropertyBoolean('TVVariables', false);         // built-in control: variables TV on / TV app / message to TV
        $this->RegisterPropertyInteger('TVInterval', 30);
        $this->RegisterPropertyString('SonosHost', '');               // 2.8: Sonos soundbar of the TV, switched to its TV input on play
        $this->RegisterAttributeString('LGAppTitles', '{}');
        // Libraries
        $this->RegisterPropertyString('Libraries', '[]');
        $this->RegisterPropertyString('PIN', '');
        $this->RegisterPropertyInteger('PinValidity', 3);
        $this->RegisterPropertyBoolean('GroupLibraries', true);
        // Display
        $this->RegisterPropertyString('HookPath', '/hook/plexmediathek');
        $this->RegisterPropertyString('DefaultSort', 't');
        $this->RegisterPropertyInteger('HeaderStyle', 0);           // 0 compact, 1 banner of the title playing
        $this->RegisterPropertyBoolean('TileCaptionSpace', true);   // tile visualisation: leave room for the tile caption
        $this->RegisterPropertyString('ViewDefault', 'c');          // c covers, s small covers, l large covers, li list, r shelves
        $this->RegisterPropertyBoolean('ViewSmall', true);
        $this->RegisterPropertyBoolean('ViewLarge', true);
        $this->RegisterPropertyBoolean('ViewList', true);
        $this->RegisterPropertyBoolean('ViewShelves', true);
        $this->RegisterPropertyInteger('Navigation', 2);            // 0 scroll, 1 pages, 2 pages + A–Z bar
        $this->RegisterPropertyBoolean('GroupCollections', false);  // 2.9.0: one cover per collection (Plex collections, Jellyfin box sets)
        $this->RegisterPropertyInteger('ColorScheme', 0);           // 0 Plex gold, 1 accent of the visualisation, 2 Jellyfin, 3 light
        $this->RegisterPropertyInteger('IdleStyle', 0);
        $this->RegisterPropertyBoolean('NowPlayingSwitch', true);    // 2.5: tile as hook page with gear to switch the idle picture per device
        $this->RegisterPropertyBoolean('HistoryEnabled', false);      // 2.0: history of titles / TV apps and kids' screen time
        $this->RegisterPropertyInteger('HistoryMax', 50);
        $this->RegisterPropertyBoolean('HistoryApps', true);          // record other apps of an LG TV (built-in control or webOS module)
        $this->RegisterPropertyString('UserAliases', '');             // e.g. "off3587=Parents"
        $this->RegisterPropertyString('KidsUsers', '');               // users counted as kids, comma separated
        $this->RegisterPropertyInteger('KidsLimit', 120);             // min per day, 0 = no limit
        $this->RegisterPropertyInteger('KidsScript', 0);
        $this->RegisterAttributeString('HistoryData', '[]');
        $this->RegisterAttributeString('KidsDays', '{}');
        $this->RegisterAttributeString('KidsNotified', '');
        $this->RegisterAttributeString('AdbKey', '');
        $this->RegisterPropertyBoolean('RemoteTile', false);          // 2.2: remote control as HTML box variable
        $this->RegisterPropertyString('RemoteApps', '');              // own app buttons „Name=ID“ per line
        $this->RegisterPropertyInteger('RemoteStyle', 0);             // default design: 0 touch surface, 1 stick, 2 tiles, 3 library style
        $this->RegisterAttributeBoolean('LGPermExt', false);             // "Now playing" when idle: 0 new titles, 1 movie tip, 2 cinema curtain, 3 quiet TV
        $this->RegisterPropertyInteger('ListTimeout', 20);          // s, loading a whole library (large libraries are slow)
        $this->RegisterPropertyInteger('CoverHour', 4);
        $this->RegisterPropertyBoolean('HTMLBox', false);
        $this->RegisterPropertyBoolean('NowPlayingTile', false);
        $this->RegisterPropertyInteger('NowPlayingInterval', 15);
        $this->RegisterPropertyString('JellyfinURL', '');             // optional: Jellyfin sessions in "Now playing"
        $this->RegisterPropertyString('JellyfinKey', '');
        $this->RegisterPropertyString('JellyfinDevice', '');
        // Announcements (Infodurchsagen) and messages (Meldungszentrale)
        $this->RegisterPropertyBoolean('AnnounceNew', true);
        $this->RegisterPropertyInteger('AnnounceHours', 24);
        $this->RegisterPropertyBoolean('AnnouncePlaying', true);
        $this->RegisterPropertyBoolean('MessageEnabled', false);
        $this->RegisterPropertyInteger('MessageList', 0);
        $this->RegisterPropertyInteger('StatusCategory', -1);
        $this->RegisterPropertyInteger('ErrorCategory', 1);
        $this->RegisterPropertyInteger('MessageHours', 24);

        // 2.10: streaming services as libraries (titles from TMDB, played in the app of the service)
        $this->RegisterPropertyBoolean('StreamNetflix', false);
        $this->RegisterPropertyBoolean('StreamDisney', false);
        $this->RegisterPropertyBoolean('StreamPrime', false);
        $this->RegisterPropertyString('TMDBKey', '');                 // API key (v3) or API read access token
        $this->RegisterPropertyString('StreamRegion', 'AT');
        $this->RegisterPropertyInteger('StreamPages', 15);            // pages of 20 titles per library
        $this->RegisterPropertyBoolean('StreamDirect', false);        // LG: start Netflix titles directly (title ID from Wikidata)
        $this->RegisterAttributeString('StreamSig', '');

        $this->RegisterAttributeString('Sections', '');
        $this->RegisterAttributeString('AltSections', '');
        $this->RegisterAttributeString('AltServerInfo', '');
        $this->RegisterAttributeString('ServerInfo', '');
        $this->RegisterAttributeString('KnownPlayers', '{}');     // id => label of players seen before (TV off: name instead of ID)
        $this->RegisterAttributeString('State', '{}');
        $this->RegisterAttributeString('Pins', '{}');
        $this->RegisterAttributeString('RegisteredHook', '');

        $this->RegisterTimer('Covers', 0, 'PLEXMT_PreloadCovers($_IPS[\'TARGET\']);');
        $this->RegisterTimer('NowPlaying', 0, 'PLEXMT_UpdateNowPlaying($_IPS[\'TARGET\']);');
        $this->RegisterTimer('History', 0, 'PLEXMT_UpdateHistory($_IPS[\'TARGET\']);');
        $this->RegisterTimer('TV', 0, 'PLEXMT_UpdateTV($_IPS[\'TARGET\']);');
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->RegisterVariableString('Status', $this->Translate('Status'), '', 1);
        $this->MaintainVariable('Library', $this->Translate('Library'), VARIABLETYPE_STRING, '~HTMLBox', 2,
            $this->ReadPropertyBoolean('HTMLBox'));
        if ($this->ReadPropertyBoolean('HTMLBox')) {
            $html = $this->Frame();
            if ($this->GetValue('Library') !== $html) {
                $this->SetValue('Library', $html);
            }
        }
        $this->WriteAttributeString($this->A('Sections'), '');
        $this->WriteAttributeString($this->A('ServerInfo'), '');
        $this->WriteAttributeString('AltSections', '');
        $this->WriteAttributeString('AltServerInfo', '');
        $this->StreamReset();

        $nowPlaying = $this->ReadPropertyBoolean('NowPlayingTile');
        $this->MaintainVariable('NowPlaying', $this->Translate('Now playing'), VARIABLETYPE_STRING, '~HTMLBox', 3, $nowPlaying);
        $switch = $nowPlaying && $this->ReadPropertyBoolean('NowPlayingSwitch');
        // with the gear the tile is a page of the hook that loads itself; otherwise the HTML box is refreshed by the timer
        $this->SetTimerInterval('NowPlaying', $nowPlaying && !$switch ? max(5, $this->ReadPropertyInteger('NowPlayingInterval')) * 1000 : 0);
        if ($switch) {
            $frame = '<iframe src="' . htmlspecialchars($this->HookPath()) . '?a=now" style="width:100%;height:100%;min-height:320px;border:0;display:block;background:transparent"></iframe>';
            if ($this->GetValue('NowPlaying') !== $frame) {
                $this->SetValue('NowPlaying', $frame);
            }
        }
        $history = $this->ReadPropertyBoolean('HistoryEnabled');
        $this->MaintainVariable('History', $this->Translate('History'), VARIABLETYPE_STRING, '~HTMLBox', 4, $history);
        $this->MaintainVariable('KidsToday', $this->Translate('Kids\' screen time today (min)'), VARIABLETYPE_INTEGER, '', 5, $history && trim($this->ReadPropertyString('KidsUsers')) !== '');
        $this->SetTimerInterval('History', $history ? 15000 : 0);
        $remote = $this->ReadPropertyBoolean('RemoteTile');
        $this->MaintainVariable('Remote', $this->Translate('Remote control'), VARIABLETYPE_STRING, '~HTMLBox', 6, $remote);
        if ($remote) {
            $frame = '<iframe src="' . htmlspecialchars($this->HookPath()) . '?a=remote" style="width:100%;height:100%;min-height:560px;border:0;display:block;background:transparent"></iframe>';
            if ($this->GetValue('Remote') !== $frame) {
                $this->SetValue('Remote', $frame);
            }
        }
        // TV status variables (built-in TV control): replace the variables of a separate TV module
        $tv = $this->TVVarsOn();
        $mode = $this->ReadPropertyInteger('PowerMode');
        $this->MaintainVariable('TVPower', $this->Translate('TV on'), VARIABLETYPE_BOOLEAN, '~Switch', 7, $tv);
        $this->MaintainVariable('TVApp', $this->Translate('TV app'), VARIABLETYPE_STRING, '', 8, $tv);
        $this->MaintainVariable('TVMessage', $this->Translate('Message to TV'), VARIABLETYPE_STRING, '', 9, $tv && $mode === 5);
        if ($tv) {
            $this->EnableAction('TVPower');
            if ($mode === 5) {
                $this->EnableAction('TVMessage');
            }
        }
        $this->SetTimerInterval('TV', $tv ? max(10, $this->ReadPropertyInteger('TVInterval')) * 1000 : 0);

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $hookOk = true;
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $hookOk = $this->UpdateHook();
            $this->ScheduleCovers();
        }

        $pin = $this->ReadPropertyString('PIN');
        if ($this->P('Token') === '' || $this->P('ServerURL') === '') {
            $this->SetStatus(104);
        } elseif ($pin !== '' && !preg_match('/^\d{4}$/', $pin)) {
            $this->SetStatus(202);
        } elseif ($pin === '' && preg_match('/"locked"\s*:\s*true/', $this->ReadPropertyString('Libraries'))) {
            $this->SetStatus(203);
        } elseif (!$hookOk) {
            $this->SetStatus(208);
        } elseif ($this->JF() && $this->P('JellyfinUser') === '') {
            $this->SetStatus(207);
        } elseif ($this->ReadPropertyBoolean('AltEnabled') && (!$this->AltOn() || $this->ReadPropertyString('AltPlayer') === ''
            || ($this->ReadPropertyInteger('ServerType') === 0 && $this->ReadPropertyString('AltUser') === ''))) {
            $this->SetStatus(209);
        } elseif ($this->P('PlayerID') === '') {
            $this->SetStatus(201);
        } elseif (in_array($this->ReadPropertyInteger('PowerMode'), [4, 5], true) && $this->MacBytes() === '') {
            $this->SetStatus(204);
        } elseif ($this->ReadPropertyInteger('PowerMode') >= 5 && trim($this->ReadPropertyString('LGHost')) === '') {
            $this->SetStatus(205);
        } elseif ($this->ReadPropertyInteger('PowerMode') === 7 && trim($this->ReadPropertyString('SonyPSK')) === '') {
            $this->SetStatus(206);
        } else {
            $this->SetStatus(102);
        }
        if ($nowPlaying && IPS_GetKernelRunlevel() === KR_READY && $this->GetStatus() === 102) {
            $this->UpdateNowPlaying();
        }
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->UpdateHook();
            $this->ScheduleCovers();
        }
    }

    public function GetVisualizationTile(): string
    {
        // The tile visualization may show the tile caption in the top left corner – optionally leave room for it
        $pad = $this->ReadPropertyBoolean('TileCaptionSpace') ? 'padding-top:clamp(34px,2.6em,46px)' : 'padding-top:0';
        return '<!DOCTYPE html><html><head><style>html,body{margin:0;height:100%;background:transparent}'
            . 'body{box-sizing:border-box;' . $pad . '}</style></head><body>'
            . $this->Frame(false) . '</body></html>';
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'PowerModeChanged':
                $mode = (int)$Value;
                foreach ($this->PowerFieldVisibility($mode) as $field => $visible) {
                    $this->UpdateFormField($field, 'visible', $visible);
                }
                $this->UpdateFormField('TVHint', 'caption', $this->TVHint($mode));
                return;
            case 'TakeoverWebOS':
                echo $this->TakeoverWebOS();
                return;
            case 'MessageEnabledChanged':
                foreach (['MessageList', 'StatusCategory', 'ErrorCategory', 'MessageHours', 'CategoryHint'] as $field) {
                    $this->UpdateFormField($field, 'visible', (bool)$Value && IPS_ModuleExists(self::MESSAGE_LIST));
                }
                return;
            case 'ServerTypeChanged':
                $jf = (int)$Value === 1;
                $this->UpdateFormField('Token', 'caption', $this->Translate($jf ? 'Jellyfin API key' : 'Plex token'));
                $this->UpdateFormField('TokenHint', 'caption', $this->Translate($jf ? self::JF_KEY_HINT : self::PLEX_TOKEN_HINT));
                $this->UpdateFormField('JellyfinUser', 'visible', $jf);
                $this->UpdateFormField('JellyfinUserHint', 'visible', $jf);
                return;
            case 'Discover':
                $found = $this->DiscoverServers();
                $options = [['caption' => $this->Translate('- please select -'), 'value' => '']];
                foreach ($found as $f) {
                    $options[] = ['caption' => $f['type'] . ': ' . $f['name'] . ' (' . $f['url'] . ')', 'value' => $f['type'] . '|' . $f['url']];
                }
                $this->UpdateFormField('Found', 'options', (string)json_encode($options));
                $this->UpdateFormField('Found', 'visible', true);
                echo count($found) > 0 ? sprintf($this->Translate('%d server(s) found – please select one.'), count($found)) : $this->Translate('No server found.');
                return;
            case 'UseFound':
                [$type, $url] = array_pad(explode('|', (string)$Value, 2), 2, '');
                if ($url === '') {
                    return;
                }
                $jf = $type === 'Jellyfin' ? 1 : 0;
                // main server already set up and the found one is of the other type → second server
                $mainUrl = trim($this->ReadPropertyString('ServerURL'));
                if ($jf !== $this->ReadPropertyInteger('ServerType') && $this->ReadPropertyString('Token') !== ''
                    && $mainUrl !== '' && !str_contains($mainUrl, '127.0.0.1')) {
                    $this->UpdateFormField('AltEnabled', 'value', true);
                    $this->UpdateFormField('AltURL', 'value', $url);
                    $this->UpdateFormField('AltPanel', 'expanded', true);
                    echo sprintf($this->Translate('%s was entered as second media server – enter the key, apply and reopen the form.'), $type);
                    return;
                }
                $this->UpdateFormField('ServerType', 'value', $jf);
                $this->UpdateFormField('ServerURL', 'value', $url);
                $this->RequestAction('ServerTypeChanged', $jf);
                return;
            case 'TVPower':
                $this->TVSetPower((bool)$Value);
                return;
            case 'TVMessage':
                $this->SetValue('TVMessage', (string)$Value);
                $this->ShowMessage((string)$Value);
                return;
            case 'PlayAsync':
                $d = json_decode((string)$Value, true);
                $this->UseServer((int)($d['s'] ?? 0));
                $this->Play((string)($d['k'] ?? ''), (bool)($d['f'] ?? false));
                return;
        }
        throw new Exception('Invalid Ident');
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string)file_get_contents(__DIR__ . '/form.json'), true);
        $mode = $this->ReadPropertyInteger('PowerMode');
        $players = [['caption' => $this->Translate('- please select -'), 'value' => '']];
        $current = $this->ReadPropertyString('PlayerID');
        $found = false;
        $list = $this->FindPlayers();
        $this->RememberPlayers($list);
        foreach ($list as $id => $name) {
            $players[] = ['caption' => $name, 'value' => $id];
            $found = $found || $id === $current;
        }
        if ($current !== '' && !$found) {
            $players[] = ['caption' => $this->MissingPlayerCaption($current), 'value' => $current];
        }
        $libraries = [];
        foreach ($this->Sections(true) as $s) {
            $libraries[] = ['key' => $s['k'], 'title' => $s['titel'], 'order' => $s['pos'], 'show' => $s['show'], 'locked' => $s['lock']];
        }
        // Second media server: its players, users and libraries (libraries share the list, marked with the server name)
        $altPlayers = [['caption' => $this->Translate('- please select -'), 'value' => '']];
        $altUsers = $altPlayers;
        $altJf = $this->ReadPropertyInteger('ServerType') !== 1;
        if ($this->AltOn()) {
            $this->UseServer(1);
            $cur = $this->ReadPropertyString('AltPlayer');
            $ok = false;
            $list = $this->FindPlayers();
            $this->RememberPlayers($list);
            foreach ($list as $id => $name) {
                $altPlayers[] = ['caption' => $name, 'value' => $id];
                $ok = $ok || $id === $cur;
            }
            if ($cur !== '' && !$ok) {
                $altPlayers[] = ['caption' => $this->MissingPlayerCaption($cur), 'value' => $cur];
            }
            if ($altJf) {
                foreach ($this->JfJson('/Users') ?? [] as $u) {
                    $altUsers[] = ['caption' => (string)($u['Name'] ?? '?'), 'value' => (string)($u['Id'] ?? '')];
                }
            }
            foreach ($this->ServerSections(true) as $s) {
                $libraries[] = ['key' => $s['k'], 'title' => $this->Srv() . ': ' . $s['titel'], 'order' => $s['pos'], 'show' => $s['show'], 'locked' => $s['lock']];
            }
            $this->UseServer(0);
        }
        $mzInstalled = IPS_ModuleExists(self::MESSAGE_LIST);
        $mzOn = $mzInstalled && $this->ReadPropertyBoolean('MessageEnabled');
        $jf = $this->JF();
        $users = [['caption' => $this->Translate('- please select -'), 'value' => '']];
        if ($jf) {
            foreach ($this->JfJson('/Users') ?? [] as $u) {
                $users[] = ['caption' => (string)($u['Name'] ?? '?'), 'value' => (string)($u['Id'] ?? '')];
            }
        }
        $walk = function (array &$elements) use (&$walk, $mode, $players, $libraries, $mzInstalled, $mzOn, $jf, $users, $altPlayers, $altUsers, $altJf): void {
            foreach ($elements as &$e) {
                $name = $e['name'] ?? '';
                if ($name === 'AltPanel') {
                    $e['caption'] = sprintf($this->Translate('Second media server: %s (switch in the tile)'), $altJf ? 'Jellyfin' : 'Plex');
                } elseif ($name === 'AltToken') {
                    $e['caption'] = $this->Translate($altJf ? 'Jellyfin API key' : 'Plex token');
                } elseif ($name === 'AltURL') {
                    $e['caption'] = $this->Translate($altJf ? 'Server address (e.g. http://192.168.1.10:8096)' : 'Server address (e.g. http://192.168.1.10:32400)');
                } elseif ($name === 'AltUser') {
                    $e['visible'] = $altJf;
                    $e['options'] = $altUsers;
                } elseif ($name === 'AltPlayer') {
                    $e['options'] = $altPlayers;
                } elseif ($name === 'Token') {
                    $e['caption'] = $jf ? 'Jellyfin API key' : 'Plex token';
                } elseif ($name === 'TokenHint') {
                    $e['caption'] = $jf ? self::JF_KEY_HINT : self::PLEX_TOKEN_HINT;
                } elseif ($name === 'JellyfinUser') {
                    $e['visible'] = $jf;
                    $e['options'] = $users;
                } elseif ($name === 'JellyfinUserHint') {
                    $e['visible'] = $jf;
                } elseif ($name === 'PlayerID') {
                    $e['options'] = $players;
                } elseif ($name === 'Libraries') {
                    $e['values'] = $libraries;
                } elseif (array_key_exists($name, $this->PowerFieldVisibility($mode))) {
                    $e['visible'] = $this->PowerFieldVisibility($mode)[$name];
                    if ($name === 'TVHint') {
                        $e['caption'] = $this->TVHint($mode);
                    }
                    if ($name === 'LGTakeover') {
                        $e['enabled'] = count(IPS_ModuleExists(self::WEBOS_DEVICE) ? IPS_GetInstanceListByModuleID(self::WEBOS_DEVICE) : []) > 0;
                    }
                } elseif ($name === 'MessageEnabled') {
                    $e['enabled'] = $mzInstalled;
                } elseif ($name === 'MessageMissing') {
                    $e['visible'] = !$mzInstalled;
                } elseif (in_array($name, ['MessageList', 'StatusCategory', 'ErrorCategory', 'MessageHours', 'CategoryHint'], true)) {
                    $e['visible'] = $mzOn;
                    if ($name === 'CategoryHint') {
                        $e['caption'] = $this->CategoryHint();
                    }
                } elseif ($name === 'PageLink') {
                    $e['caption'] = $this->Translate('Page') . ': http://<symcon>:3777' . $this->HookPath();
                }
                if (isset($e['items'])) {
                    $walk($e['items']);
                }
            }
        };
        $walk($form['elements']);
        return (string)json_encode($form);
    }

    /** Which fields of "Switching on the TV" are visible for a power mode. */
    private function PowerFieldVisibility(int $mode): array
    {
        $builtin = $mode >= 5;
        return [
            'WebOSInstance' => $mode === 1,
            'PlexAppID'     => in_array($mode, [1, 5, 6, 9], true),
            'PowerScript'   => $mode === 3,
            'AppScript'     => !in_array($mode, [1, 5, 6, 7, 8, 9], true),
            'WOLMac'        => $mode >= 4,
            'WOLBroadcast'  => $mode >= 4,
            'WOLHint'       => $mode === 4,
            'LGHost'        => $builtin,
            'SonyPSK'       => $mode === 7,
            'TVHint'        => $builtin,
            'LGButtons'     => $builtin,
            'LGTakeover'    => $mode === 5,
            'TVVariables'   => $builtin,
            'TVInterval'    => $builtin,
        ];
    }

    /** Set-up hint of the built-in TV control. */
    private function TVHint(int $mode): string
    {
        switch ($mode) {
            case 5:
                return $this->Translate('On the TV switch on „Mobile TV On“ / „Wake on LAN“ (Settings › General › Devices or Network). Pair once with the TV switched on and confirm the request on the TV.');
            case 6:
                return $this->Translate('Samsung (Tizen, 2016+): switch on „Power on with mobile“ / „Wake on LAN“ (Settings › General › Network › Expert settings). Pair once with the TV switched on and allow the access on the TV. MAC address for Wake-on-LAN recommended.');
            case 7:
                return $this->Translate('Sony Bravia: Settings › Network › Home network › IP control: authentication „Normal and Pre-Shared Key“, enter a key and also here; switch on „Remote start“. No pairing needed.');
            case 8:
                return $this->Translate('Roku TV: Settings › System › Advanced system settings › „Control by mobile apps“ = Enabled; Settings › System › Power › „Fast TV start“ on. No pairing needed.');
            case 9:
                return $this->Translate('Fire TV / Android TV: Settings › My Fire TV › Developer options › „ADB debugging“ on (if the developer options are missing: Settings › My Fire TV › About, click the device name 7 times). Pair once with the device switched on and allow the request on the TV („Allow USB debugging“, tick „Always allow from this computer“). HDMI-CEC switches the TV on with the Fire TV.');
        }
        return '';
    }

    /** Default app ID of Plex for the TV brand (property overrides). */
    private function PlexApp(): string
    {
        $mode = $this->ReadPropertyInteger('PowerMode');
        $id = trim($this->P('PlexAppID'));
        $default = ($id === '' || $id === 'cdp-30');
        if ($this->JF()) {
            // LG: Jellyfin app from the LG Content Store; Samsung: Jellyfin for Tizen (installed by hand)
            return $default ? ($mode === 6 ? 'AprZAARz4r.Jellyfin' : 'org.jellyfin.webos') : $id;
        }
        if ($mode === 6) {
            return $default ? '3201512006963' : $id;
        }
        return $id !== '' ? $id : 'cdp-30';
    }

    /**
     * Built-in TV control: pairs Symcon with the TV (LG, Samsung). The TV must be on; confirm the request on the TV.
     * Returns a readable result (form button).
     */
    public function PairTV(): string
    {
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 5:
                $s = $this->LGConnect();
                if ($s === null) {
                    return $this->Translate('TV not reachable – is it switched on and is the IP address right?');
                }
                $ok = $this->LGRegister($s, 60);
                fclose($s);
                if ($ok) {
                    $this->WriteAttributeBoolean('LGPermExt', true);   // paired with the rights of the remote control
                }
                break;
            case 6:
                $s = $this->SamsungConnect(60);
                if ($s === null) {
                    return $this->Translate('Pairing failed or declined on the TV.') . ' ' . $this->Translate('Is the TV switched on and is the IP address right?');
                }
                fclose($s);
                $ok = true;
                break;
            case 9:
                $s = $this->AdbConnect(60);
                if ($s === null) {
                    return $this->adbError === 'gmp' ? $this->Translate('The PHP extension gmp needed for ADB is missing in this Symcon installation.') : ($this->adbError === 'auth' ? $this->Translate('Pairing failed or declined on the TV.')
                        : $this->Translate('Device not reachable – ADB debugging on and the IP address right?'));
                }
                fclose($s);
                $ok = true;
                break;
            default:
                return $this->Translate('This TV needs no pairing.');
        }
        return $ok ? $this->Translate('Paired with the TV.') : $this->Translate('Pairing failed or declined on the TV.');
    }

    /** Built-in TV control: checks the connection (power state / app in the foreground). */
    public function TestTV(): string
    {
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 5:
                $s = $this->LGConnect();
                if ($s === null) {
                    return $this->Translate('TV not reachable (off or wrong IP address).');
                }
                if (!$this->LGRegister($s, 0)) {
                    fclose($s);
                    return $this->Translate('TV reachable but not paired – please „Pair with TV“.');
                }
                $app = $this->LGRequest($s, 'ssap://com.webos.applicationManager/getForegroundAppInfo');
                fclose($s);
                return sprintf($this->Translate('TV connected. App in the foreground: %s'), (string)($app['appId'] ?? '?'));
            case 6:
                [$c, $b] = $this->Http('GET', 'http://' . $this->TVHost() . ':8001/api/v2/');
                if ($c !== 200) {
                    return $this->Translate('TV not reachable (off or wrong IP address).');
                }
                $d = json_decode($b, true);
                return sprintf($this->Translate('TV connected: %s, power: %s, paired: %s'), (string)($d['device']['name'] ?? $d['name'] ?? '?'),
                    (string)($d['device']['PowerState'] ?? '?'), $this->ReadAttributeString('LGClientKey') !== '' ? $this->Translate('yes') : $this->Translate('no'));
            case 7:
                $p = $this->Sony('system', 'getPowerStatus');
                if ($p === null) {
                    return $this->Translate('TV not reachable or pre-shared key wrong.');
                }
                $plex = $this->SonyPlexUri();
                return sprintf($this->TS('TV connected, power: %s, Plex app: %s'), (string)($p[0]['status'] ?? '?'), $plex !== '' ? $plex : $this->Translate('not found'));
            case 8:
                [$c, $b] = $this->Http('GET', 'http://' . $this->TVHost() . ':8060/query/device-info');
                if ($c !== 200) {
                    return $this->Translate('TV not reachable (off or wrong IP address).');
                }
                preg_match('#<power-mode>([^<]*)#', $b, $pm);
                preg_match('#<user-device-name>([^<]*)#', $b, $nm);
                $plex = $this->RokuPlexId();
                return sprintf($this->TS('TV connected: %s, power: %s, Plex app: %s'), $nm[1] ?? 'Roku', $pm[1] ?? '?', $plex !== '' ? $plex : $this->Translate('not found'));
            case 9:
                $awake = $this->AdbAwake();
                if ($awake === null) {
                    return $this->adbError === 'gmp' ? $this->Translate('The PHP extension gmp needed for ADB is missing in this Symcon installation.') : ($this->adbError === 'auth' ? $this->Translate('Device reachable but not paired – please „Pair with TV“ and allow it on the TV.')
                        : $this->Translate('Device not reachable – ADB debugging on and the IP address right?'));
                }
                $model = trim((string)$this->AdbShell('getprop ro.product.model'));
                $pkg = $this->AdbPackage();
                $inst = trim((string)$this->AdbShell('pm list packages ' . escapeshellarg($pkg)));
                return sprintf($this->TS('TV connected: %s, power: %s, Plex app: %s'), $model !== '' ? $model : 'Android', $awake ? $this->Translate('on') : $this->Translate('standby'),
                    str_contains($inst, $pkg) ? $pkg : $this->Translate('not found')) . "\n" . sprintf($this->Translate('App in the foreground: %s'), $this->AdbForegroundApp() ?: '–');
        }
        return $this->Translate('Only for the built-in TV control.');
    }

    /** Takes over IP address, MAC address and pairing key of an instance of the LG WebOS module (no new pairing needed). */
    private function TakeoverWebOS(): string
    {
        $ids = IPS_ModuleExists(self::WEBOS_DEVICE) ? IPS_GetInstanceListByModuleID(self::WEBOS_DEVICE) : [];
        $webos = $this->ReadPropertyInteger('WebOSInstance');
        $id = in_array($webos, $ids, true) ? $webos : ($ids[0] ?? 0);
        if ($id === 0) {
            return $this->Translate('No instance of the LG WebOS module found.');
        }
        $key = (string)@IPS_GetProperty($id, 'DEVICE_CODE');
        if ($key !== '') {
            $this->WriteAttributeString('LGClientKey', $key);
        }
        // store review: properties belong to the user – only fill the form, the user applies the changes
        $this->UpdateFormField('LGHost', 'value', (string)@IPS_GetProperty($id, 'DEVICE_IP'));
        $mac = (string)@IPS_GetProperty($id, 'DEVICE_MAC');
        if ($mac !== '') {
            $this->UpdateFormField('WOLMac', 'value', $mac);
        }
        $this->UpdateFormField('PowerMode', 'value', 5);
        return sprintf($this->Translate('Taken over from #%d (%s) into the form – please apply the changes.'), $id, IPS_GetName($id))
            . ($key === '' ? ' ' . $this->Translate('No pairing key found – please „Pair with TV“.') : '');
    }

    /** Checks server and player; returns a readable result (form button). */
    public function TestConnection(): string
    {
        if ($this->JF()) {
            $info = $this->JfJson('/System/Info/Public');
            if ($info === null || $this->JfJson('/Users') === null) {
                return $this->Translate('Jellyfin server not reachable or API key wrong.');
            }
            if ($this->JfUser() === '') {
                return sprintf($this->Translate('Server: %s (version %s)'), $info['ServerName'] ?? '?', $info['Version'] ?? '?') . "\n"
                    . $this->Translate('Please select the Jellyfin user and apply.');
            }
            $mc = ['friendlyName' => $info['ServerName'] ?? '?', 'version' => $info['Version'] ?? '?'];
        } else {
            $mc = $this->PlexJson('/');
        }
        if ($mc === null) {
            return $this->Translate('Plex Media Server not reachable or token wrong.');
        }
        $lines = [sprintf($this->Translate('Server: %s (version %s)'), $mc['friendlyName'] ?? '?', $mc['version'] ?? '?')];
        foreach ($this->Sections(true) as $s) {
            $lines[] = '  ' . $s['titel'] . ($s['lock'] ? ' 🔒' : '') . ($s['show'] ? '' : ' (' . $this->Translate('hidden') . ')');
        }
        $ready = $this->PlayerReady();
        $lines[] = $ready
            ? $this->TS('Player is ready (Plex app open).')
            : $this->TS('Player not connected right now (TV off or Plex app closed) – will be switched on when playing.');
        if (!$ready && !$this->JF()) {
            $marker = '(' . $this->Translate('not advertised as player') . ')';
            if (str_ends_with((string)($this->FindPlayers()[$this->P('PlayerID')] ?? ''), $marker)) {
                $lines[] = $this->Translate('This device does not allow remote control: update the Plex app on the device to the current version, enable „Advertise as player“ in its settings (usually Settings › Advanced), restart the app and reopen this form.');
            }
        }
        $lines[] = $this->Translate('Page') . ': http://<symcon>:3777' . $this->HookPath();
        return implode("\n", $lines);
    }

    /** Plays a title (rating key) on the player; switches the TV on and starts the Plex app if necessary. */
    public function Play(string $RatingKey, bool $Resume): bool
    {
        $RatingKey = $this->Key($RatingKey);
        if ($RatingKey === '' || !IPS_SemaphoreEnter('PLEXMT_Play_' . $this->InstanceID, 0)) {
            return false;
        }
        try {
            if ($this->IsStream($RatingKey)) {
                return $this->StreamPlay($RatingKey);
            }
            if ($this->JF()) {
                return $this->JfPlay($RatingKey, $Resume);
            }
            $mc = $this->PlexJson('/library/metadata/' . $RatingKey);
            $m = $mc['Metadata'][0] ?? null;
            if ($m === null) {
                $this->State($this->Translate('Title not found'), false);
                return false;
            }
            $name = (string)$m['title'];
            if (($m['type'] ?? '') === 'episode') {
                $name = $m['grandparentTitle'] . ' – S' . (int)$m['parentIndex'] . 'E' . (int)$m['index'] . ' ' . $m['title'];
            }
            $offset = $Resume ? (int)($m['viewOffset'] ?? 0) : 0;

            if (!$this->PlayerReady()) {
                $this->SwitchOn($name);
            }
            $server = $this->ServerInfo();
            $uri = 'server://' . $server['id'] . '/com.plexapp.plugins.library/library/metadata/' . $RatingKey;
            [$c, $b] = $this->Plex('/playQueues?type=video&shuffle=0&repeat=0&continuous=1&includeChapters=1&uri=' . rawurlencode($uri), 'POST');
            $queue = (int)(json_decode($b, true)['MediaContainer']['playQueueID'] ?? 0);
            if ($c !== 200 || $queue === 0) {
                $this->State(sprintf($this->Translate('Plex play queue failed (HTTP %d)'), $c), false);
                $this->Message(sprintf($this->Translate('%s could not be played: Plex play queue failed (HTTP %d).'), $name, $c));
                return false;
            }
            $this->State(sprintf($this->Translate('Starting on TV: %s'), $name), true);
            $this->SonosTV();
            $url = parse_url($this->P('ServerURL'));
            $last = '';
            for ($try = 1; $try <= 15; $try++) {
                $q = http_build_query([
                    'key'               => '/library/metadata/' . $RatingKey,
                    'offset'            => $offset,
                    'type'              => 'video',
                    'machineIdentifier' => $server['id'],
                    'address'           => $url['host'] ?? '127.0.0.1',
                    'port'              => $url['port'] ?? 32400,
                    'protocol'          => $url['scheme'] ?? 'http',
                    'token'             => $this->P('Token'),
                    'containerKey'      => '/playQueues/' . $queue . '?own=1&window=200',
                    'commandID'         => $try,
                ]);
                [$c, $b] = $this->Plex('/player/playback/playMedia?' . $q, 'GET', true, 10);
                if ($c === 200) {
                    $this->State(sprintf($this->Translate('Playing on TV: %s'), $name), false);
                    $this->Message(sprintf($this->Translate('Playing on TV: %s'), $name), false);
                    $this->SendDebug('Play', "$name (attempt $try)", 0);
                    return true;
                }
                $last = "HTTP $c " . substr(strip_tags($b), 0, 120);
                sleep(3);
            }
            $this->State($this->TS('Player not reachable – is the Plex app open?'), false);
            $this->LogMessage('playMedia failed: ' . $last, KL_WARNING);
            $this->Message(sprintf($this->Translate('%s could not be played: player on the TV not reachable.'), $name));
            return false;
        } finally {
            IPS_SemaphoreLeave('PLEXMT_Play_' . $this->InstanceID);
        }
    }

    /** Jellyfin: plays an item on the player session (Jellyfin app on the TV). */
    private function JfPlay(string $id, bool $resume): bool
    {
        $m = $this->JfJson('/Users/' . $this->JfUser() . '/Items/' . $id);
        if ($m === null) {
            $this->State($this->Translate('Title not found'), false);
            return false;
        }
        $name = (string)($m['Name'] ?? '');
        if (($m['Type'] ?? '') === 'Episode') {
            $name = ($m['SeriesName'] ?? '') . ' – S' . (int)($m['ParentIndexNumber'] ?? 0) . 'E' . (int)($m['IndexNumber'] ?? 0) . ' ' . $name;
        }
        $ticks = $resume ? (int)($m['UserData']['PlaybackPositionTicks'] ?? 0) : 0;
        if (!$this->PlayerReady()) {
            $this->SwitchOn($name);
        }
        $this->State(sprintf($this->Translate('Starting on TV: %s'), $name), true);
        $this->SonosTV();
        $last = '';
        $fresh = false;   // session appeared only during this call: the app is still loading and drops early commands
        for ($try = 1; $try <= 15; $try++) {
            $s = $this->JfSession();
            if ($s !== null) {
                if ($fresh) {
                    sleep(5);
                    $fresh = false;
                }
                [$c, $b] = $this->JfReq('/Sessions/' . rawurlencode((string)$s['Id']) . '/Playing?playCommand=PlayNow&itemIds=' . $id
                    . '&startPositionTicks=' . $ticks, 'POST', 10);
                if ($c >= 200 && $c < 300) {
                    // Jellyfin accepts the command even if the app ignores it – check that the title really runs
                    for ($w = 0; $w < 5; $w++) {
                        sleep(2);
                        $now = $this->JfSession();
                        if ((string)($now['NowPlayingItem']['Id'] ?? '') === $id) {
                            $this->State(sprintf($this->Translate('Playing on TV: %s'), $name), false);
                            $this->Message(sprintf($this->Translate('Playing on TV: %s'), $name), false);
                            $this->SendDebug('Play', "$name (attempt $try)", 0);
                            return true;
                        }
                    }
                    $last = 'command accepted, but not playing';
                    $this->SendDebug('Play', "attempt $try: $last", 0);
                    continue;
                }
                $last = "HTTP $c " . substr(strip_tags($b), 0, 120);
            } else {
                $last = 'no session';
                $fresh = true;
            }
            sleep(3);
        }
        $this->State($this->TS('Player not reachable – is the Plex app open?'), false);
        $this->LogMessage('Jellyfin play failed: ' . $last, KL_WARNING);
        $this->Message(sprintf($this->Translate('%s could not be played: player on the TV not reachable.'), $name));
        return false;
    }

    /** Remote control command to the player: play, pause, stop, skipNext, skipPrevious, stepForward, stepBack. */
    public function Command(string $Command): bool
    {
        if (!in_array($Command, self::COMMANDS, true)) {
            return false;
        }
        if ($Command === 'play') {
            $this->SonosTV();
        }
        if ($this->JF()) {
            $s = $this->JfSession();
            if ($s === null) {
                return false;
            }
            [$c] = $this->JfReq('/Sessions/' . rawurlencode((string)$s['Id']) . '/Playing/' . self::JF_COMMANDS[$Command], 'POST');
            return $c >= 200 && $c < 300;
        }
        [$c] = $this->Plex('/player/playback/' . $Command . '?type=video&commandID=' . time(), 'GET', true);
        return $c === 200;
    }

    /** 2.7.3: jumps to a position (seconds) of the title playing on the selected player. */
    public function Seek(int $Seconds): bool
    {
        if ($Seconds < 0) {
            return false;
        }
        if ($this->JF()) {
            $s = $this->JfSession();
            if ($s === null) {
                return false;
            }
            [$c] = $this->JfReq('/Sessions/' . rawurlencode((string)$s['Id']) . '/Playing/Seek?SeekPositionTicks=' . ($Seconds * 10000000), 'POST');
            return $c >= 200 && $c < 300;
        }
        [$c] = $this->Plex('/player/playback/seekTo?type=video&offset=' . ($Seconds * 1000) . '&commandID=' . time(), 'GET', true);
        return $c === 200;
    }

    /**
     * Announcement interface v1 for announcement modules (e.g. "Infodurchsagen"):
     * {"version":1,"source":…,"items":[{"topic","text","severity","reason"}]}.
     * New titles of the visible, not PIN-protected libraries (info), what is playing on the TV (info, only for "now")
     * and server not reachable (notice). $Context: morning, noon, evening, now.
     */
    public function GetAnnouncement(string $Context): string
    {
        $items = [];
        $server = $this->P('ServerTitle') ?: ($this->ServerInfo()['name'] ?? $this->Srv());
        if ($this->P('Token') === '' || ($this->JF() ? $this->JfJson('/System/Info/Public') : $this->PlexJson('/')) === null) {
            $items[] = ['topic' => 'server', 'severity' => 1, 'reason' => $this->TS('Plex server'),
                'text' => sprintf($this->TS('The Plex server %s is not reachable.'), $server)];
        } else {
            if ($this->ReadPropertyBoolean('AnnouncePlaying') && $Context === 'now') {
                $playing = $this->NowPlaying();
                if ($playing !== '') {
                    $items[] = ['topic' => 'playing', 'severity' => 0, 'reason' => '',
                        'text' => sprintf($this->Translate('Now playing on the TV: %s.'), $playing)];
                }
            }
            if ($this->ReadPropertyBoolean('AnnounceNew')) {
                $text = $this->NewTitles(max(1, $this->ReadPropertyInteger('AnnounceHours')));
                if ($text !== '') {
                    $items[] = ['topic' => 'new', 'severity' => 0, 'reason' => '', 'text' => $text];
                }
            }
        }
        return (string)json_encode(['version' => 1, 'source' => IPS_GetName($this->InstanceID), 'items' => $items], JSON_UNESCAPED_UNICODE);
    }

    /** Downloads all missing covers into the cache and removes outdated ones. */
    public function PreloadCovers(): string
    {
        $this->ScheduleCovers();
        if (!IPS_SemaphoreEnter('PLEXMT_Covers_' . $this->InstanceID, 0)) {
            return $this->Translate('already running');
        }
        try {
            $wanted = [];
            $new = 0;
            $errors = 0;
            foreach ($this->AltOn() ? [0, 1] : [0] as $srv) {   // both servers, so covers of the second one are not removed
                $this->UseServer($srv);
                foreach ($srv === 0 ? $this->Sections() : $this->ServerSections() as $s) {
                    $list = $this->Dir() . 'list_' . $s['k'] . '.json';
                    if (!$this->IsStream($s['k'])) {
                        @unlink($list);
                    } elseif (is_file($list)) {
                        @touch($list, time() - self::STREAM_MAX_AGE - 1);   // keep the old list in case TMDB is not reachable
                    }
                    foreach ($this->Items($s['k']) as $e) {
                        if ($e['th'] === '') {
                            continue;
                        }
                        $file = 'c_' . md5($e['th']) . '.jpg';
                        $wanted[$file] = true;
                        if (!is_file($this->Dir() . $file)) {
                            $this->Cover($e['th'], false) !== '' ? $new++ : $errors++;
                            usleep(100000);
                        }
                    }
                }
            }
            $this->UseServer(0);
            $removed = 0;
            foreach (glob($this->Dir() . 'c_*.jpg') ?: [] as $f) {
                if (!isset($wanted[basename($f)])) {
                    @unlink($f);
                    $removed++;
                }
            }
            foreach (glob($this->Dir() . 'g_*.jpg') ?: [] as $f) {
                if (time() - filemtime($f) > 60 * 86400) {
                    @unlink($f);
                    $removed++;
                }
            }
            $text = sprintf($this->Translate('%d covers, %d new, %d removed'), count($wanted), $new, $removed)
                . ($errors ? sprintf($this->Translate(', %d errors'), $errors) : '');
            $this->SendDebug('Covers', $text, 0);
            return $text;
        } finally {
            IPS_SemaphoreLeave('PLEXMT_Covers_' . $this->InstanceID);
        }
    }

    /** Starts PreloadCovers in the background (form button). */
    /** Reloads the cached list of a library from the media server (called in the background by the tile). */
    public function RefreshList(string $Key, int $Server): void
    {
        $this->UseServer($Server);
        $file = $this->Dir() . 'list_' . $this->Key($Key) . '.json';
        if (is_file($file)) {
            @touch($file, time() - $this->ListMaxAge($Key) - 1);
        }
        $stale = false;
        $this->Items($this->Key($Key), $stale);
        $this->UseServer(0);
    }

    public function PreloadCoversAsync(): void
    {
        IPS_RunScriptText('PLEXMT_PreloadCovers(' . $this->InstanceID . ');');
    }

    // ------------------------------------------------------------------ WebHook

    protected function ProcessHookData(): void
    {
        $this->UseServer((int)($_GET['s'] ?? 0));
        $a = (string)($_GET['a'] ?? '');
        $k = $this->Key((string)($_GET['k'] ?? ''));
        if ($a === 'img') {
            $file = $this->Cover((string)($_GET['p'] ?? ''), ($_GET['g'] ?? '') === '1');
            if ($file === '') {
                http_response_code(404);
                return;
            }
            header('Content-Type: image/jpeg');
            header('Cache-Control: public, max-age=31536000, immutable');
            echo file_get_contents($file);
            return;
        }
        if ($a === '') {
            header('Content-Type: text/html; charset=utf-8');
            echo $this->Page();
            return;
        }
        if ($a === 'now' || $a === 'nowhtml') {
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            if ($a === 'now') {
                echo $this->NowPage();
                return;
            }
            $st = (int)($_GET['st'] ?? -1);
            $this->idleOverride = $st >= 0 && $st <= 5 ? $st : null;
            $this->UseServer(0);
            echo $this->NowPlayingHtml();
            return;
        }
        if ($a === 'remote') {
            header('Content-Type: text/html; charset=utf-8');
            echo $this->RemotePage();
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        switch ($a) {
            case 'pin':
                echo json_encode($this->CheckPin((string)($_GET['c'] ?? '')), JSON_UNESCAPED_UNICODE);
                return;
            case 'unpin':   // 2.6.1: lock again – this release no longer unlocks TV tile / status either
                $d = json_decode($this->ReadAttributeString('Pins'), true) ?: [];
                unset($d['tok'][(string)($_GET['t'] ?? '')]);
                $this->WriteAttributeString('Pins', (string)json_encode($d));
                echo '{"ok":true}';
                return;
            case 'list':
                if (!$this->Visible($k) || ($this->Locked($k) && !$this->Unlocked())) {
                    echo '{"locked":true}';
                    return;
                }
                $stale = false;
                $items = $this->Items($k, $stale, true);
                if ($this->ReadPropertyBoolean('GroupCollections') && !$this->IsStream($k)) {
                    $items = $this->GroupCollections($k, $items);
                }
                echo json_encode($stale ? ['stale' => true, 'items' => $items] : $items, JSON_UNESCAPED_UNICODE);
                return;
            case 'episodes':
                if ($this->IsStream($k)) {
                    echo '[]';
                    return;
                }
                if ($this->JF()) {
                    if ($this->Locked($this->JfLibrary($k)) && !$this->Unlocked()) {
                        echo '{"locked":true}';
                        return;
                    }
                    $eps = $this->JfJson('/Shows/' . $k . '/Episodes?UserId=' . $this->JfUser() . '&Fields=Overview,DateCreated');
                    echo json_encode(array_map([$this, 'JfEntry'], $eps['Items'] ?? []), JSON_UNESCAPED_UNICODE);
                    return;
                }
                $mc = $this->PlexJson('/library/metadata/' . $k . '/allLeaves');
                if ($this->Locked((string)($mc['librarySectionID'] ?? '')) && !$this->Unlocked()) {
                    echo '{"locked":true}';
                    return;
                }
                echo json_encode(array_map([$this, 'Entry'], $mc['Metadata'] ?? []), JSON_UNESCAPED_UNICODE);
                return;
            case 'info':
                if ($this->IsStream($k)) {
                    echo json_encode($this->StreamAllowed($k) ? $this->StreamInfo($k) : new stdClass(), JSON_UNESCAPED_UNICODE);
                    return;
                }
                if ($this->JF()) {
                    $m = $this->JfJson('/Users/' . $this->JfUser() . '/Items/' . $k);
                    if ($m === null || ($this->Locked($this->JfLibrary($k)) && !$this->Unlocked())) {
                        echo '{}';
                        return;
                    }
                    $people = static fn(string $type, int $n) => array_slice(array_values(array_map(static fn($p) => (string)$p['Name'],
                        array_filter($m['People'] ?? [], static fn($p) => ($p['Type'] ?? '') === $type))), 0, $n);
                    $video = null;
                    $audio = null;
                    foreach ($m['MediaStreams'] ?? ($m['MediaSources'][0]['MediaStreams'] ?? []) as $st) {
                        if (($st['Type'] ?? '') === 'Video' && $video === null) {
                            $video = $st;
                        } elseif (($st['Type'] ?? '') === 'Audio' && ($audio === null || !empty($st['IsDefault']))) {
                            $audio = $st;
                        }
                    }
                    $h = (int)($video['Height'] ?? 0);
                    echo json_encode([
                        'genre' => array_slice((array)($m['Genres'] ?? []), 0, 4), 'director' => $people('Director', 2), 'cast' => $people('Actor', 6),
                        'tagline' => (string)($m['Taglines'][0] ?? ''), 'res' => $h >= 2000 ? '4k' : ($h > 0 ? (string)$h : ''),
                        'audio' => (string)($audio['Codec'] ?? ''), 'ch' => (int)($audio['Channels'] ?? 0),
                        // 2.7.3: base data for the info window of the tile „Now playing“
                        't' => (string)($m['Name'] ?? ''), 'y' => (int)($m['ProductionYear'] ?? 0), 's' => (string)($m['Overview'] ?? ''),
                        'd' => (int)round(($m['RunTimeTicks'] ?? 0) / 600000000), 'fsk' => (string)($m['OfficialRating'] ?? ''),
                        'o' => (int)(($m['UserData']['PlaybackPositionTicks'] ?? 0) / 10000), 'typ' => ($m['Type'] ?? '') === 'Series' ? 'show' : 'movie',
                    ], JSON_UNESCAPED_UNICODE);
                    return;
                }
                $mc = $this->PlexJson('/library/metadata/' . $k);
                $m = $mc['Metadata'][0] ?? null;
                if ($m === null || ($this->Locked((string)($mc['librarySectionID'] ?? ($m['librarySectionID'] ?? ''))) && !$this->Unlocked())) {
                    echo '{}';
                    return;
                }
                $tags = static fn(string $f, int $n) => array_slice(array_map(static fn($x) => (string)$x['tag'], $m[$f] ?? []), 0, $n);
                $media = $m['Media'][0] ?? [];
                echo json_encode([
                    'genre' => $tags('Genre', 4), 'director' => $tags('Director', 2), 'cast' => $tags('Role', 6),
                    'tagline' => (string)($m['tagline'] ?? ''), 'res' => (string)($media['videoResolution'] ?? ''),
                    'audio' => (string)($media['audioCodec'] ?? ''), 'ch' => (int)($media['audioChannels'] ?? 0),
                    // 2.7.3: base data for the info window of the tile „Now playing“
                    't' => (string)($m['title'] ?? ''), 'y' => (int)($m['year'] ?? 0), 's' => (string)($m['summary'] ?? ''),
                    'd' => (int)round(($m['duration'] ?? 0) / 60000), 'fsk' => (string)($m['contentRating'] ?? ''),
                    'o' => (int)($m['viewOffset'] ?? 0), 'typ' => ($m['type'] ?? '') === 'show' ? 'show' : 'movie',
                ], JSON_UNESCAPED_UNICODE);
                return;
            case 'play':
                if ($this->IsStream($k)) {
                    if (!$this->StreamAllowed($k)) {
                        echo '{"ok":false,"locked":true}';
                        return;
                    }
                    $mc = [];
                    $sec = '';
                } elseif ($this->JF()) {
                    $mc = $k === '' ? null : $this->JfJson('/Users/' . $this->JfUser() . '/Items/' . $k);
                    $sec = $mc === null ? '' : $this->JfLibrary($k);
                } else {
                    $mc = $k === '' ? null : $this->PlexJson('/library/metadata/' . $k);
                    $sec = (string)($mc['librarySectionID'] ?? ($mc['Metadata'][0]['librarySectionID'] ?? ''));
                }
                if ($mc === null || ($this->Locked($sec) && !$this->Unlocked())) {
                    echo '{"ok":false,"locked":true}';
                    return;
                }
                $this->State($this->Translate('Preparing …'), true);
                IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', "PlayAsync", '
                    . var_export(json_encode(['k' => $k, 'f' => ($_GET['f'] ?? '0') === '1', 's' => $this->alt ? 1 : 0]), true) . ');');
                echo '{"ok":true}';
                return;
            case 'cmd':
                echo json_encode(['ok' => $this->Command((string)($_GET['c'] ?? ''))]);
                return;
            case 'seek':
                echo json_encode(['ok' => $this->Seek((int)($_GET['p'] ?? -1))]);
                return;
            case 'key':
                echo json_encode(['ok' => $this->RemoteKey((string)($_GET['k'] ?? ''))]);
                return;
            case 'app':
                echo json_encode(['ok' => $this->RemoteApp((string)($_GET['i'] ?? ''))]);
                return;
            case 'inputs':
                echo json_encode($this->RemoteInputs(), JSON_UNESCAPED_UNICODE);
                return;
            case 'rstatus':
                $np = $this->NowBanner();
                if (is_array($np)) {
                    $np['s'] = $this->alt ? 1 : 0;
                }
                $tv = $this->RemotePower();
                // 2.9.4: nothing from Plex / Jellyfin – show the app in the foreground of the TV (Disney+, Netflix …)
                $app = (!is_array($np) || empty($np['t'])) && $tv === true ? $this->TVApp() : '';
                echo json_encode(['tv' => $tv, 'np' => $np, 'app' => $app, 'sonos' => $this->GetBuffer('SonosLast')], JSON_UNESCAPED_UNICODE);
                return;
            case 'input':
                echo json_encode(['ok' => $this->RemoteInput((string)($_GET['i'] ?? ''))]);
                return;
            case 'status':
                $s = json_decode($this->ReadAttributeString('State'), true) ?: [];
                $s += ['text' => '', 'busy' => false];
                $s['tv'] = $this->PowerState();
                if ($this->ReadPropertyInteger('HeaderStyle') === 1) {
                    $s['np'] = $this->NowBanner();
                }
                echo json_encode($s, JSON_UNESCAPED_UNICODE);
                return;
        }
        echo '{"ok":false}';
    }

    // ------------------------------------------------------------------ Server type

    /** true while a request is handled for the second media server */
    private bool $alt = false;
    /** 2.6.1: banner of the library page shows protected titles when the page sent a valid PIN token. */
    private bool $showLocked = false;

    /** Second media server configured (always of the other type than the main server). */
    private function AltOn(): bool
    {
        return $this->ReadPropertyBoolean('AltEnabled') && trim($this->ReadPropertyString('AltURL')) !== ''
            && trim($this->ReadPropertyString('AltToken')) !== '';
    }

    /** Selects the server for this request: 0 main, 1 second (falls back to main if not configured). */
    private function UseServer(int $server): void
    {
        $this->alt = $server === 1 && $this->AltOn();
    }

    /** Server dependent property of the current server; for the second server title and app ID use the defaults. */
    private function P(string $name): string
    {
        if ($name === 'PlayerID') {
            $manual = trim($this->ReadPropertyString($this->alt ? 'AltPlayerManual' : 'PlayerManual'));
            if ($manual !== '') {
                return $manual;
            }
        }
        if (!$this->alt) {
            return $this->ReadPropertyString($name);
        }
        $map = ['ServerURL' => 'AltURL', 'Token' => 'AltToken', 'PlayerID' => 'AltPlayer', 'JellyfinUser' => 'AltUser'];
        return isset($map[$name]) ? $this->ReadPropertyString($map[$name]) : '';
    }

    /** Name of a cache attribute of the current server. */
    private function A(string $name): string
    {
        return $this->alt ? 'Alt' . $name : $name;
    }

    private function JF(): bool
    {
        return ($this->ReadPropertyInteger('ServerType') === 1) !== $this->alt;
    }

    /** "Plex" or "Jellyfin" */
    private function Srv(): string
    {
        return $this->JF() ? 'Jellyfin' : 'Plex';
    }

    /** Translation with "Plex" replaced by the server type (texts shared by both servers). */
    private function TS(string $text): string
    {
        return $this->JF() ? str_replace('Plex', 'Jellyfin', $this->Translate($text)) : $this->Translate($text);
    }

    /** Item key: digits (Plex), hex id (Jellyfin) or streaming key (e.g. stnm603). */
    private function Key(string $k): string
    {
        if ($this->IsStream($k)) {
            return $k;
        }
        return (string)preg_replace('/[^0-9a-fA-F]/', '', $k);
    }

    /** Finds Plex (GDM, UDP 32414) and Jellyfin servers (UDP 7359) in the local network. @return list<array{type:string,name:string,url:string}> */
    private function DiscoverServers(): array
    {
        $found = [];
        $ctx = stream_context_create(['socket' => ['so_broadcast' => true]]);
        $s = @stream_socket_server('udp://0.0.0.0:0', $errno, $errstr, STREAM_SERVER_BIND, $ctx);
        if ($s === false) {
            return $found;
        }
        @stream_socket_sendto($s, "M-SEARCH * HTTP/1.1\r\n\r\n", 0, '255.255.255.255:32414');
        @stream_socket_sendto($s, 'who is JellyfinServer?', 0, '255.255.255.255:7359');
        stream_set_blocking($s, false);
        $end = microtime(true) + 2.5;
        while (microtime(true) < $end) {
            $r = [$s];
            $w = $x = null;
            if (@stream_select($r, $w, $x, 0, 200000) < 1) {
                continue;
            }
            $data = (string)@stream_socket_recvfrom($s, 4096, 0, $peer);
            $ip = preg_replace('/:\d+$/', '', (string)$peer);
            if (str_starts_with($data, '{')) {
                $j = json_decode($data, true) ?: [];
                $port = (int)(parse_url((string)($j['Address'] ?? ''), PHP_URL_PORT) ?: 8096);
                $found['jf' . ($j['Id'] ?? $ip)] = ['type' => 'Jellyfin', 'name' => (string)($j['Name'] ?? 'Jellyfin'), 'url' => "http://$ip:$port"];
            } elseif (stripos($data, 'plex/media-server') !== false) {
                preg_match('/^Name:\s*(.+)$/mi', $data, $n);
                preg_match('/^Port:\s*(\d+)/mi', $data, $p);
                preg_match('/^Resource-Identifier:\s*(\S+)/mi', $data, $id);
                $found['px' . ($id[1] ?? $ip)] = ['type' => 'Plex', 'name' => trim($n[1] ?? 'Plex'), 'url' => "http://$ip:" . ($p[1] ?? 32400)];
            }
        }
        fclose($s);
        return array_values($found);
    }

    // ------------------------------------------------------------------ Jellyfin

    /** @return array{0:int,1:string} */
    private function JfReq(string $path, string $method = 'GET', int $timeout = 8): array
    {
        [$c, $b] = $this->Http($method, rtrim($this->P('ServerURL'), '/') . $path, '',
            ['Accept: application/json', 'Authorization: MediaBrowser Token="' . trim($this->P('Token')) . '"'], $timeout);
        if ($c < 200 || $c > 299) {
            $this->SendDebug('Jellyfin', "$method $path -> $c", 0);
        }
        return [$c, $b];
    }

    private function JfJson(string $path, int $timeout = 8): ?array
    {
        if (trim($this->P('Token')) === '') {
            return null;
        }
        [$c, $b] = $this->JfReq($path, 'GET', $timeout);
        if ($c !== 200) {
            return null;
        }
        $d = json_decode($b, true);
        return is_array($d) ? $d : null;
    }

    private function JfUser(): string
    {
        return $this->Key($this->P('JellyfinUser'));
    }

    private const JF_FIELDS = 'Overview,OriginalTitle,DateCreated,RecursiveItemCount,ChildCount,OfficialRating,ProductionYear,ParentId,Genres';

    /** Jellyfin item → list entry (same format as Plex entries). */
    private function JfEntry(array $m): array
    {
        $type = ['Series' => 'show', 'Episode' => 'episode'][$m['Type'] ?? ''] ?? 'movie';
        $id = (string)($m['Id'] ?? '');
        $ud = $m['UserData'] ?? [];
        $th = isset($m['ImageTags']['Primary']) ? 'jf/' . $id . '/Primary/' . $m['ImageTags']['Primary'] : '';
        if (!empty($m['BackdropImageTags'][0])) {
            $ar = 'jf/' . $id . '/Backdrop/' . $m['BackdropImageTags'][0];
        } elseif (!empty($m['ParentBackdropImageTags'][0]) && !empty($m['ParentBackdropItemId'])) {
            $ar = 'jf/' . $m['ParentBackdropItemId'] . '/Backdrop/' . $m['ParentBackdropImageTags'][0];
        } else {
            $ar = '';
        }
        $fsk = preg_match('/(?:^|FSK[- ]?|\/)(\d{1,2})$/i', (string)($m['OfficialRating'] ?? ''), $f) ? (int)$f[1] : null;
        $e = [
            'k'   => $id,
            'typ' => $type,
            't'   => (string)($m['Name'] ?? ''),
            'ot'  => (string)($m['OriginalTitle'] ?? ''),
            'y'   => (int)($m['ProductionYear'] ?? 0),
            'd'   => (int)round(($m['RunTimeTicks'] ?? 0) / 600000000),
            'fsk' => $fsk,
            's'   => mb_substr((string)($m['Overview'] ?? ''), 0, 900),
            'th'  => $th,
            'ar'  => $ar,
            'v'   => !empty($ud['Played']) ? max(1, (int)($ud['PlayCount'] ?? 1)) : 0,
            'o'   => (int)(($ud['PlaybackPositionTicks'] ?? 0) / 10000),
            'a'   => (int)strtotime((string)($m['DateCreated'] ?? '')),
            'r'   => isset($m['CommunityRating']) ? round((float)$m['CommunityRating'], 1) : null,
            // 2.8.0: genres for the genre filter of the library
            'g'   => array_values(array_filter(array_map('strval', (array)($m['Genres'] ?? [])))),
        ];
        if ($type === 'show') {
            $e['n'] = (int)($m['RecursiveItemCount'] ?? 0);
            $e['nv'] = max(0, $e['n'] - (int)($ud['UnplayedItemCount'] ?? $e['n']));
            $e['st'] = (int)($m['ChildCount'] ?? 0);
        } elseif ($type === 'episode') {
            $e['se'] = (int)($m['ParentIndexNumber'] ?? 0);
            $e['ep'] = (int)($m['IndexNumber'] ?? 0);
        }
        return $e;
    }

    /** Library (view id) an item belongs to ('' if unknown). */
    private function JfLibrary(string $id): string
    {
        $keys = array_column($this->ServerSections(true), 'k');
        if (in_array($id, $keys, true)) {
            return $id;
        }
        foreach ($this->JfJson('/Items/' . $id . '/Ancestors?userId=' . $this->JfUser()) ?? [] as $a) {
            if (in_array((string)($a['Id'] ?? ''), $keys, true)) {
                return (string)$a['Id'];
            }
        }
        return '';
    }

    /** Jellyfin session of the selected player (DeviceId), null if the app is not open. */
    private function JfSession(): ?array
    {
        $dev = $this->P('PlayerID');
        foreach ($this->JfJson('/Sessions?activeWithinSeconds=120') ?? [] as $s) {
            if ((string)($s['DeviceId'] ?? '') === $dev && !empty($s['SupportsRemoteControl'])) {
                return $s;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ Plex

    /** @return array{0:int,1:string} HTTP code and body */
    private function Plex(string $path, string $method = 'GET', bool $toPlayer = false, int $timeout = 8): array
    {
        $h = "Accept: application/json\r\nX-Plex-Token: " . $this->P('Token') . "\r\n"
            . 'X-Plex-Client-Identifier: symcon-plexmediathek-' . $this->InstanceID . "\r\n"
            . "X-Plex-Product: Symcon Plex Mediathek\r\nX-Plex-Device-Name: Symcon\r\nX-Plex-Platform: Linux\r\nX-Plex-Version: 1.0\r\n";
        if ($toPlayer) {
            $h .= 'X-Plex-Target-Client-Identifier: ' . $this->P('PlayerID') . "\r\n";
        }
        $ctx = stream_context_create([
            'http' => ['method' => $method, 'header' => $h, 'timeout' => $timeout, 'ignore_errors' => true, 'content' => ''],
            'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $base = rtrim($this->P('ServerURL'), '/');
        if ($toPlayer) {
            // Player not known to the server (other subnet, server in Docker): talk to the player directly
            $direct = $this->PlayerDirectURL();
            if ($direct !== '') {
                $this->SendDebug('Plex', 'direct to player: ' . $direct, 0);
                $base = $direct;
            }
        }
        $body = @file_get_contents($base . $path, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                $code = (int)$m[1];
            }
        }
        if ($code !== 200) {
            $this->SendDebug('Plex', "$method $path -> $code", 0);
        }
        return [$code, $body === false ? '' : $body];
    }

    private function PlexJson(string $path, int $timeout = 8): ?array
    {
        if ($this->P('Token') === '') {
            return null;
        }
        [$code, $body] = $this->Plex($path, 'GET', false, $timeout);
        if ($code !== 200) {
            return null;
        }
        $d = json_decode($body, true);
        return is_array($d) ? ($d['MediaContainer'] ?? null) : null;
    }

    /** @return array{id:string,name:string} */
    private function ServerInfo(): array
    {
        $info = json_decode($this->ReadAttributeString($this->A('ServerInfo')), true);
        if (is_array($info) && ($info['id'] ?? '') !== '') {
            return $info;
        }
        if ($this->JF()) {
            $j = $this->JfJson('/System/Info/Public');
            $info = ['id' => (string)($j['Id'] ?? ''), 'name' => (string)($j['ServerName'] ?? 'Jellyfin')];
        } else {
            $mc = $this->PlexJson('/');
            $info = ['id' => (string)($mc['machineIdentifier'] ?? ''), 'name' => (string)($mc['friendlyName'] ?? 'Plex')];
        }
        if ($info['id'] !== '') {
            $this->WriteAttributeString($this->A('ServerInfo'), (string)json_encode($info));
        }
        return $info;
    }

    /** Hint for the category fields: numbers, colours and names of the selected message list (default categories without list). */
    private function CategoryHint(): string
    {
        $cats = [[-1, 'Info', 0x9AA0A8], [0, 'On/Off', 0x74DBC5], [1, 'Error', 0xF35A2C], [2, 'Warning', 0xFFE033], [3, 'Automation', 0x11A0F3], [4, 'Alarm', 0xFF6D00]];
        $default = true;
        $list = $this->ReadPropertyInteger('MessageList');
        if ($list > 0 && IPS_InstanceExists($list)) {
            $own = json_decode((string)@IPS_GetProperty($list, 'Categories'), true);
            if (is_array($own) && $own !== []) {
                $cats = [];
                foreach ($own as $c) {
                    if (is_array($c) && isset($c['Category'])) {
                        $cats[] = [(int)$c['Category'], (string)($c['Name'] ?? ''), (int)($c['Color'] ?? -1)];
                    }
                }
                usort($cats, fn ($a, $b) => $a[0] <=> $b[0]);
                $default = false;
            }
        }
        $parts = [];
        foreach ($cats as [$nr, $catName, $color]) {
            $parts[] = trim($nr . ' ' . $this->Translate($this->ColorName($color)) . ' ' . ($default ? $this->Translate($catName) : $catName));
        }
        return $this->Translate('Categories') . ': ' . implode(', ', $parts);
    }

    /** Rough colour name of an RGB value (grey, red, orange, yellow, green, blue, violet). */
    private function ColorName(int $rgb): string
    {
        if ($rgb < 0) {
            return '';
        }
        $r = ($rgb >> 16 & 255) / 255;
        $g = ($rgb >> 8 & 255) / 255;
        $b = ($rgb & 255) / 255;
        $max = max($r, $g, $b);
        $d = $max - min($r, $g, $b);
        if ($max === 0.0 || $d / $max < 0.25) {
            return 'grey';
        }
        $h = match (true) {
            $max === $r => 60 * fmod(($g - $b) / $d, 6),
            $max === $g => 60 * (($b - $r) / $d + 2),
            default     => 60 * (($r - $g) / $d + 4),
        };
        $h = $h < 0 ? $h + 360 : $h;
        return match (true) {
            $h < 15 || $h >= 345 => 'red',
            $h < 42              => 'orange',
            $h < 70              => 'yellow',
            $h < 175             => 'green',
            $h < 260             => 'blue',
            default              => 'violet',
        };
    }

    /** Devices of the Plex account (plex.tv resources with presence), cached 10 s. @return array<int,array> */
    private function PlexResources(): array
    {
        $token = $this->P('Token');
        if ($token === '' || $this->JF()) {
            return [];
        }
        $buf = 'Resources' . ($this->alt ? 'Alt' : '');
        $c = json_decode($this->GetBuffer($buf), true);
        if (is_array($c) && ($c['t'] ?? 0) > time() - 10 && is_array($c['r'] ?? null)) {
            return $c['r'];
        }
        $ctx = stream_context_create(['http' => ['timeout' => 6, 'ignore_errors' => true, 'header' =>
            "Accept: application/json\r\nX-Plex-Token: $token\r\nX-Plex-Client-Identifier: symcon-plexmediathek-" . $this->InstanceID . "\r\n"]]);
        $res = json_decode((string)@file_get_contents('https://plex.tv/api/v2/resources?includePresence=1', false, $ctx), true);
        $res = is_array($res) ? array_values(array_filter($res, 'is_array')) : [];
        $this->SetBuffer($buf, (string)json_encode(['t' => time(), 'r' => $res]));
        return $res;
    }

    /** plex.tv entry of the selected player (null if unknown). */
    private function PlayerResource(): ?array
    {
        $id = $this->P('PlayerID');
        foreach ($id === '' ? [] : $this->PlexResources() as $r) {
            if ((string)($r['clientIdentifier'] ?? '') === $id) {
                return $r;
            }
        }
        return null;
    }

    /** True if the selected player is connected to the Plex server (GDM / /clients). */
    private function PlayerAtServer(): bool
    {
        $id = $this->P('PlayerID');
        foreach ($id === '' ? [] : ($this->PlexJson('/clients')['Server'] ?? []) as $c) {
            if ((string)$c['machineIdentifier'] === $id) {
                return true;
            }
        }
        return false;
    }

    /**
     * Direct address of the selected player (e.g. http://192.168.1.50:32500) if the Plex server does not see it
     * (other subnet, server in Docker), but plex.tv reports it online with a local connection; '' otherwise.
     */
    private function PlayerDirectURL(): string
    {
        if ($this->JF() || $this->PlayerAtServer()) {
            return '';
        }
        $r = $this->PlayerResource();
        if ($r === null || empty($r['presence']) || !in_array('player', explode(',', (string)($r['provides'] ?? '')), true)) {
            return '';
        }
        // plex.tv presence can lag behind (TV just switched off): only use an address that answers right now
        $buf = 'Direct' . ($this->alt ? 'Alt' : '');
        $c = json_decode($this->GetBuffer($buf), true);
        if (is_array($c) && ($c['t'] ?? 0) > time() - 10 && ($c['id'] ?? '') === $this->P('PlayerID')) {
            return (string)($c['u'] ?? '');
        }
        $cons = $r['connections'] ?? [];
        usort($cons, fn ($a, $b) => (int)!empty($b['local']) <=> (int)!empty($a['local']));   // local first
        $found = '';
        foreach ($cons as $con) {
            $uri = rtrim((string)($con['uri'] ?? ''), '/');
            if ($uri === '' || !empty($con['relay'])) {
                continue;
            }
            [$code] = $this->Http('GET', $uri . '/resources', '', ['Accept: application/json', 'X-Plex-Token: ' . $this->P('Token'),
                'X-Plex-Client-Identifier: symcon-plexmediathek-' . $this->InstanceID], 2);
            if ($code === 200) {
                $found = $uri;
                break;
            }
        }
        $this->SetBuffer($buf, (string)json_encode(['t' => time(), 'id' => $this->P('PlayerID'), 'u' => $found]));
        return $found;
    }

    /** Player check for the diagnosis output: server connection and plex.tv entries, without token. */
    public function Diagnose(): string
    {
        $lines = [];
        foreach ([0, 1] as $srv) {
            if ($srv === 1 && !$this->AltOn()) {
                break;
            }
            $this->UseServer($srv);
            $lines[] = '== ' . $this->Srv() . ' (' . $this->Translate('server') . ' ' . ($srv + 1) . ') ==';
            $id = $this->P('PlayerID');
            $lines[] = $this->Translate('Selected player') . ': ' . ($id === '' ? '-' : $this->ShortId($id))
                . (trim($this->ReadPropertyString($srv === 1 ? 'AltPlayerManual' : 'PlayerManual')) !== '' ? ' (' . $this->Translate('manual') . ')' : '');
            if ($this->JF()) {
                $info = $this->JfJson('/System/Info/Public');
                $lines[] = $this->Translate('Server') . ': ' . ($info === null ? $this->Translate('not reachable') : ($info['ServerName'] ?? '?') . ' ' . ($info['Version'] ?? ''));
                foreach ($this->JfJson('/Sessions') ?? [] as $s) {
                    $lines[] = sprintf('  %s – %s | %s | %s: %s%s', $s['DeviceName'] ?? '?', $s['Client'] ?? '?', $this->ShortId((string)($s['DeviceId'] ?? '?')),
                        $this->Translate('remote control'), empty($s['SupportsRemoteControl']) ? $this->Translate('no') : $this->Translate('yes'),
                        (string)($s['DeviceId'] ?? '') === $id ? '  ◀' : '');
                }
                continue;
            }
            $mc = $this->PlexJson('/');
            $lines[] = $this->Translate('Server') . ': ' . ($mc === null ? $this->Translate('not reachable or token wrong') : ($mc['friendlyName'] ?? '?') . ' ' . ($mc['version'] ?? ''));
            $lines[] = $this->Translate('Players seen by the server (/clients)') . ':';
            $n = 0;
            foreach ($this->PlexJson('/clients')['Server'] ?? [] as $c) {
                $n++;
                $lines[] = sprintf('  %s – %s | %s | %s%s', $c['name'] ?? '?', $c['product'] ?? '?', $c['machineIdentifier'] ?? '?',
                    $c['address'] ?? '?', (string)($c['machineIdentifier'] ?? '') === $id ? '  ◀' : '');
            }
            if ($n === 0) {
                $lines[] = '  ' . $this->Translate('none');
            }
            $lines[] = $this->Translate('Devices of the Plex account (plex.tv)') . ':';
            $res = $this->PlexResources();
            $n = 0;
            foreach ($res as $r) {
                if (str_contains((string)($r['provides'] ?? ''), 'server')) {
                    continue;
                }
                $n++;
                $local = false;
                foreach ($r['connections'] ?? [] as $con) {
                    $local = $local || !empty($con['local']);
                }
                $lines[] = sprintf('  %s – %s %s | %s | provides: %s | online: %s | %s: %s%s', $r['name'] ?? '?', $r['product'] ?? '?',
                    $r['platform'] ?? '', $r['clientIdentifier'] ?? '?', $r['provides'] ?? '-',
                    empty($r['presence']) ? $this->Translate('no') : $this->Translate('yes'),
                    $this->Translate('local address'), $local ? $this->Translate('yes') : $this->Translate('no'),
                    (string)($r['clientIdentifier'] ?? '') === $id ? '  ◀' : '');
            }
            if ($res === []) {
                $lines[] = '  ' . $this->Translate('none (plex.tv not reachable or token wrong)');
            } elseif ($n === 0) {
                $lines[] = '  ' . $this->Translate('none – only servers (players appear here while their Plex app is signed in to this account)');
            }
            if ($id !== '') {
                $direct = $this->PlayerDirectURL();
                $lines[] = $this->Translate('Control path') . ': ' . ($this->PlayerAtServer() ? $this->Translate('via the Plex server')
                    : ($direct !== '' ? $this->Translate('directly to the player') . ' (' . parse_url($direct, PHP_URL_PORT) . ')' : $this->Translate('none – player not reachable')));
            }
        }
        $this->UseServer(0);
        $lines[] = '';
        $lines[] = $this->Translate('No token in this output. Check IDs and names before posting it.');
        return implode("\n", $lines);
    }

    /** Players of the account (plex.tv) and players connected to the server. @return array<string,string> id => name */
    private function FindPlayers(): array
    {
        $players = [];
        $token = $this->P('Token');
        if ($token === '') {
            return $players;
        }
        if ($this->JF()) {
            foreach ($this->JfJson('/Devices')['Items'] ?? [] as $d) {
                $players[(string)$d['Id']] = ($d['Name'] ?? '?') . ' – ' . ($d['AppName'] ?? '');
            }
            foreach ($this->JfJson('/Sessions') ?? [] as $s) {
                if (!empty($s['SupportsRemoteControl'])) {
                    $players[(string)$s['DeviceId']] ??= ($s['DeviceName'] ?? '?') . ' – ' . ($s['Client'] ?? '');
                }
            }
            return $players;
        }
        $res = $this->PlexResources();
        // Devices that only report "client" (e.g. Fire TV / Android TV without „Advertise as player“) are listed
        // after the real players with a hint, so they can be recognised and the setting can be switched on.
        $clientsOnly = [];
        foreach (is_array($res) ? $res : [] as $r) {
            if (!is_array($r) || (string)($r['clientIdentifier'] ?? '') === '') {
                continue;
            }
            $provides = explode(',', (string)($r['provides'] ?? ''));
            $label = ($r['name'] ?? '?') . ' – ' . ($r['product'] ?? '');
            if (in_array('player', $provides, true)) {
                $players[(string)$r['clientIdentifier']] = $label;
            } elseif (in_array('client', $provides, true) && !in_array('server', $provides, true)) {
                $clientsOnly[(string)$r['clientIdentifier']] = $label . ' (' . $this->Translate('not advertised as player') . ')';
            }
        }
        foreach ($this->PlexJson('/clients')['Server'] ?? [] as $c) {
            $id = (string)$c['machineIdentifier'];
            unset($clientsOnly[$id]);
            $players[$id] ??= $c['name'] . ' – ' . ($c['product'] ?? '');
        }
        $this->SendDebug('FindPlayers', count($players) . ' player(s), ' . count($clientsOnly) . ' client(s) not advertised as player', 0);
        return $players + $clientsOnly;
    }

    /** Remembers names of found players, so a switched-off TV is shown by name in the form. */
    private function RememberPlayers(array $players): void
    {
        $known = json_decode($this->ReadAttributeString('KnownPlayers'), true) ?: [];
        $marker = ' (' . $this->Translate('not advertised as player') . ')';
        foreach ($players as $id => $label) {
            $known[(string)$id] = str_ends_with($label, $marker) ? substr($label, 0, -strlen($marker)) : $label;
        }
        $this->WriteAttributeString('KnownPlayers', (string)json_encode(array_slice($known, -50, null, true)));
    }

    /** Select caption for a selected player that is not found right now. */
    private function MissingPlayerCaption(string $id): string
    {
        $known = json_decode($this->ReadAttributeString('KnownPlayers'), true) ?: [];
        $name = (string)($known[$id] ?? '');
        if ($name === '') {
            foreach (['ServerInfo' => 'PlayerID', 'AltServerInfo' => 'AltPlayer'] as $attr => $prop) {
                $info = json_decode($this->ReadAttributeString($attr), true) ?: [];
                // older versions stored the name without playerId: it belongs to the player selected then
                if (($info['player'] ?? '') !== '' && ($info['playerId'] ?? $this->ReadPropertyString($prop)) === $id) {
                    $name = (string)$info['player'];
                }
            }
        }
        return $name !== ''
            ? $name . ' (' . $this->Translate('not reachable right now – device off?') . ')'
            : $this->ShortId($id) . ' (' . $this->Translate('not found') . ')';
    }

    /** Long IDs (e.g. Jellyfin device IDs) shortened for display: start…end. */
    private function ShortId(string $id): string
    {
        return mb_strlen($id) > 32 ? mb_substr($id, 0, 14) . '…' . mb_substr($id, -10) : $id;
    }

    private function PlayerName(): string
    {
        $t = trim($this->P('PlayerTitle'));
        if ($t !== '') {
            return $t;
        }
        $info = json_decode($this->ReadAttributeString($this->A('ServerInfo')), true) ?: [];
        if (($info['player'] ?? '') !== '' && ($info['playerId'] ?? $this->P('PlayerID')) === $this->P('PlayerID')) {
            return $info['player'];
        }
        $name = '';
        foreach ($this->JF() ? [] : ($this->PlexJson('/clients')['Server'] ?? []) as $c) {
            if ((string)$c['machineIdentifier'] === $this->P('PlayerID')) {
                $name = (string)$c['name'];
            }
        }
        if ($name === '') {
            $name = (string)($this->FindPlayers()[$this->P('PlayerID')] ?? '');
            $name = trim(explode(' – ', $name)[0]);
        }
        $name = preg_replace('/\.[A-Z0-9]{6,}$/', '', $name);   // e.g. „LG OLED55B68LA.DEUQLJP“
        if ($name !== '' && ($info['id'] ?? '') !== '') {
            $info['player'] = $name;
            $info['playerId'] = $this->P('PlayerID');
            $this->WriteAttributeString($this->A('ServerInfo'), (string)json_encode($info));
        }
        return $name !== '' ? $name : 'TV';
    }

    private function PlayerReady(): bool
    {
        if ($this->JF()) {
            return $this->JfSession() !== null;
        }
        // Connected to the server, or online at plex.tv with a direct address (server does not see it)
        return $this->PlayerAtServer() || $this->PlayerDirectURL() !== '';
    }

    // ------------------------------------------------------------------ TV

    private function PowerVariable(): int
    {
        $var = $this->ReadPropertyInteger('PowerVariable');
        if ($var > 0 && IPS_VariableExists($var)) {
            return $var;
        }
        $webos = $this->ReadPropertyInteger('WebOSInstance');
        if ($this->ReadPropertyInteger('PowerMode') === 1 && $webos > 0 && IPS_InstanceExists($webos)) {
            foreach (IPS_GetChildrenIDs($webos) as $child) {
                $o = IPS_GetObject($child);
                if ($o['ObjectType'] === OBJECTTYPE_VARIABLE && IPS_GetVariable($child)['VariableType'] === VARIABLETYPE_BOOLEAN
                    && (strcasecmp($o['ObjectIdent'], 'power') === 0 || strcasecmp($o['ObjectName'], 'Power') === 0)) {
                    return $child;
                }
            }
        }
        return 0;
    }

    private function PowerState(): ?bool
    {
        $var = $this->PowerVariable();
        return $var > 0 ? (bool)GetValue($var) : null;
    }

    private function SwitchOn(string $name): void
    {
        $mode = $this->ReadPropertyInteger('PowerMode');
        $wait = max(10, $this->ReadPropertyInteger('WaitTime'));
        if ($mode >= 5) {
            // Built-in TV control: if Plex can be launched at once, the TV is on; otherwise wake it and keep trying
            if ($this->TVLaunchPlex()) {
                $this->State(sprintf($this->TS('Starting Plex … (%s)'), $name), true);
            } else {
                $this->State(sprintf($this->Translate('Switching on TV … (%s)'), $name), true);
                $launched = false;
                for ($i = 0; $i < $wait && !$launched; $i += 3) {
                    if ($i % 9 === 0) {
                        $this->TVWake();
                    }
                    sleep(3);
                    $launched = $this->TVLaunchPlex();
                }
                if (!$launched) {
                    $this->State($this->Translate('TV could not be switched on'), false);
                    $this->Message(sprintf($this->Translate('TV could not be switched on (%s).'), $name));
                    return;
                }
                $this->State(sprintf($this->TS('Starting Plex … (%s)'), $name), true);
            }
            for ($i = 0; $i < 40; $i += 2) {
                sleep(2);
                if ($this->PlayerReady()) {
                    sleep(1);
                    return;
                }
                if ($i === 20) {
                    $this->TVLaunchPlex();
                }
            }
            return;
        }
        if ($mode === 4 && $this->PowerVariable() === 0) {
            // Wake-on-LAN without feedback: send, wait until the Plex player appears, repeat the packet every 10 s
            $this->State(sprintf($this->Translate('Switching on TV … (%s)'), $name), true);
            $limit = $wait + 40;
            for ($i = 0; $i < $limit; $i += 2) {
                if ($i % 10 === 0 && $i <= 30) {
                    $this->WakeOnLan();
                }
                if ($i === 20) {
                    $this->StartApp($name);
                }
                sleep(2);
                if ($this->PlayerReady()) {
                    sleep(1);
                    return;
                }
            }
            return;
        }
        if ($this->PowerState() !== true && $mode !== 0) {
            $this->State(sprintf($this->Translate('Switching on TV … (%s)'), $name), true);
            $this->PowerOn();
            $var = $this->PowerVariable();
            for ($i = 0; $i < $wait && $var > 0 && !GetValue($var); $i++) {
                sleep(1);
                if ($i === 15) {
                    $this->PowerOn();
                }
            }
            if ($var > 0 && !GetValue($var)) {
                $this->State($this->Translate('TV could not be switched on'), false);
                $this->LogMessage('TV not switched on', KL_WARNING);
                $this->Message(sprintf($this->Translate('TV could not be switched on (%s).'), $name));
                return;
            }
            sleep($var > 0 ? 3 : 10);
        }
        if ($this->PlayerReady()) {
            return;
        }
        $this->StartApp($name);
        for ($i = 0; $i < 40; $i += 2) {
            sleep(2);
            if ($this->PlayerReady()) {
                sleep(1);
                return;
            }
        }
    }

    /** Starts the Plex app: LG webOS module, otherwise the optional app script. */
    private function StartApp(string $name): void
    {
        $mode = $this->ReadPropertyInteger('PowerMode');
        $webos = $this->ReadPropertyInteger('WebOSInstance');
        $this->State(sprintf($this->TS('Starting Plex … (%s)'), $name), true);
        if ($mode >= 5) {
            $this->TVLaunchPlex();
            return;
        }
        if ($mode === 1 && $webos > 0 && function_exists('WEBOS_LaunchApp')) {
            try {
                @WEBOS_LaunchApp($webos, $this->PlexApp());
            } catch (Throwable $e) {
                $this->SendDebug('LaunchApp', $e->getMessage(), 0);
            }
        }
        $script = $this->ReadPropertyInteger('AppScript');
        if ($mode !== 1 && $script > 0 && IPS_ScriptExists($script)) {
            IPS_RunScriptEx($script, ['ACTION' => 'StartPlex', 'INSTANCE' => $this->InstanceID]);
        }
    }

    // ------------------------------------------------------------------ Built-in TV control (common)

    private function TVHost(): string
    {
        return trim($this->ReadPropertyString('LGHost'));
    }

    /** Launches the Plex app on the TV (built-in control); true = TV is on and accepted the command. */
    private function TVLaunchPlex(): bool
    {
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 5:
                return $this->LGLaunchPlex();
            case 6:
                return $this->SamsungLaunchPlex();
            case 7:
                return $this->SonyLaunchPlex();
            case 8:
                return $this->RokuLaunchPlex();
            case 9:
                return $this->AdbLaunchPlex();
        }
        return false;
    }

    /** Wakes the TV: Wake-on-LAN (if a MAC address is set) plus the power-on command of the brand. */
    private function TVWake(): void
    {
        if ($this->MacBytes() !== '') {
            $this->WakeOnLan();
        }
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 7:
                $this->Sony('system', 'setPowerStatus', [['status' => true]]);
                break;
            case 8:
                $this->Http('POST', 'http://' . $this->TVHost() . ':8060/keypress/PowerOn');
                break;
            case 9:
                $this->AdbShell('input keyevent KEYCODE_WAKEUP');
                break;
        }
    }

    /** Simple HTTP request. @return array{0:int,1:string} */
    private function Http(string $method, string $url, string $body = '', array $headers = [], int $timeout = 4): array
    {
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body,
            'timeout' => $timeout, 'ignore_errors' => true]]);
        $b = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                $code = (int)$m[1];
            }
        }
        return [$code, $b === false ? '' : $b];
    }

    /** Opens a WebSocket (plain or TLS). @return resource|null */
    private function WsOpen(string $scheme, string $host, int $port, string $path, int $timeout = 3)
    {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
        $s = @stream_socket_client($scheme . '://' . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            return null;
        }
        stream_set_timeout($s, $timeout);
        $key = base64_encode(random_bytes(16));
        fwrite($s, "GET $path HTTP/1.1\r\nHost: $host:$port\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");
        $head = '';
        while (($line = fgets($s, 4096)) !== false) {
            $head .= $line;
            if ($line === "\r\n") {
                break;
            }
        }
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (preg_match('#^HTTP/\S+ 101#', $head) && stripos($head, $accept) !== false) {
            $this->SendDebug('TV', "connected $scheme:$port", 0);
            return $s;
        }
        fclose($s);
        return null;
    }

    // ------------------------------------------------------------------ Samsung Tizen (REST :8001, WebSocket :8002 with token)

    /** Remote control channel; with $promptSeconds the TV asks for permission (first time). @return resource|null */
    private function SamsungConnect(int $promptSeconds = 0)
    {
        $host = $this->TVHost();
        $token = $this->ReadAttributeString('LGClientKey');
        $path = '/api/v2/channels/samsung.remote.control?name=' . base64_encode('Symcon Plex') . ($token !== '' ? '&token=' . rawurlencode($token) : '');
        foreach ([['ssl', 8002], ['tcp', 8001]] as [$scheme, $port]) {
            $s = $this->WsOpen($scheme, $host, $port, $path);
            if ($s === null) {
                continue;
            }
            $deadline = microtime(true) + max(5, $promptSeconds);
            while (($msg = $this->WsRead($s, $deadline)) !== null) {
                $m = json_decode($msg, true);
                $event = (string)($m['event'] ?? '');
                if ($event === 'ms.channel.connect') {
                    $new = (string)($m['data']['token'] ?? '');
                    if ($new !== '' && $new !== $token) {
                        $this->WriteAttributeString('LGClientKey', $new);
                    }
                    return $s;
                }
                if ($event === 'ms.channel.unauthorized' || $event === 'ms.channel.timeOut') {
                    break;
                }
            }
            fclose($s);
            return null;
        }
        return null;
    }

    private function SamsungLaunchPlex(): bool
    {
        $base = 'http://' . $this->TVHost() . ':8001/api/v2/';
        [$c, $b] = $this->Http('GET', $base, '', [], 3);
        if ($c !== 200) {
            return false;
        }
        $d = json_decode($b, true);
        if (isset($d['device']['PowerState']) && $d['device']['PowerState'] !== 'on') {
            return false; // network standby – Wake-on-LAN needed
        }
        [$c] = $this->Http('POST', $base . 'applications/' . $this->PlexApp(), '', [], 5);
        if ($c >= 200 && $c < 300) {
            $this->SendDebug('Samsung', 'launch Plex (REST) ok', 0);
            return true;
        }
        $s = $this->SamsungConnect();
        if ($s === null) {
            return false;
        }
        $ok = $this->WsSend($s, (string)json_encode(['method' => 'ms.channel.emit', 'params' => ['event' => 'ed.apps.launch', 'to' => 'host',
            'data' => ['appId' => $this->PlexApp(), 'action_type' => 'DEEP_LINK']]], JSON_UNESCAPED_SLASHES));
        fclose($s);
        $this->SendDebug('Samsung', 'launch Plex (WebSocket) ' . ($ok ? 'sent' : 'failed'), 0);
        return $ok;
    }

    // ------------------------------------------------------------------ Sony Bravia (REST with pre-shared key)

    /** JSON-RPC call; returns "result" or null. */
    private function Sony(string $service, string $method, array $params = [], string $version = '1.0'): ?array
    {
        [$c, $b] = $this->Http('POST', 'http://' . $this->TVHost() . '/sony/' . $service,
            (string)json_encode(['method' => $method, 'id' => 1, 'params' => $params, 'version' => $version]),
            ['Content-Type: application/json', 'X-Auth-PSK: ' . trim($this->ReadPropertyString('SonyPSK'))], 5);
        if ($c !== 200) {
            return null;
        }
        $d = json_decode($b, true);
        return isset($d['result']) ? (array)$d['result'] : null;
    }

    /** URI of the Plex app from the app list of the TV ('' if not found). */
    private function SonyPlexUri(): string
    {
        $id = trim($this->P('PlexAppID'));
        if ($id !== '' && $id !== 'cdp-30') {
            return $id;
        }
        foreach ($this->Sony('appControl', 'getApplicationList')[0] ?? [] as $app) {
            if (stripos((string)($app['title'] ?? ''), strtolower($this->Srv())) !== false) {
                return (string)$app['uri'];
            }
        }
        return '';
    }

    private function SonyLaunchPlex(): bool
    {
        $p = $this->Sony('system', 'getPowerStatus');
        if (($p[0]['status'] ?? '') !== 'active') {
            return false;
        }
        $uri = $this->SonyPlexUri();
        $ok = $uri !== '' && $this->Sony('appControl', 'setActiveApp', [['uri' => $uri]]) !== null;
        $this->SendDebug('Sony', 'launch Plex ' . ($ok ? 'ok' : 'failed'), 0);
        return $ok;
    }

    // ------------------------------------------------------------------ Roku (External Control Protocol :8060)

    private function RokuPlexId(): string
    {
        $id = trim($this->P('PlexAppID'));
        if ($id !== '' && $id !== 'cdp-30') {
            return $id;
        }
        [$c, $b] = $this->Http('GET', 'http://' . $this->TVHost() . ':8060/query/apps');
        if ($c === 200 && preg_match('#<app id="([^"]+)"[^>]*>[^<]*' . strtolower($this->Srv()) . '#i', $b, $m)) {
            return $m[1];
        }
        return '';
    }

    private function RokuLaunchPlex(): bool
    {
        $base = 'http://' . $this->TVHost() . ':8060/';
        [$c, $b] = $this->Http('GET', $base . 'query/device-info', '', [], 3);
        if ($c !== 200 || (preg_match('#<power-mode>([^<]*)#', $b, $pm) && $pm[1] !== 'PowerOn')) {
            return false;
        }
        $id = $this->RokuPlexId();
        if ($id === '') {
            return false;
        }
        [$c] = $this->Http('POST', $base . 'launch/' . rawurlencode($id));
        $this->SendDebug('Roku', "launch Plex ($id): HTTP $c", 0);
        return $c >= 200 && $c < 300;
    }

    // ------------------------------------------------------------------ Sonos (2.8)

    /** Switches the Sonos soundbar of the TV back to its TV input (e.g. after radio), if configured and not already on TV. */
    private function SonosTV(): bool
    {
        $given = trim($this->ReadPropertyString('SonosHost'));
        if ($given === '') {
            $this->SonosLog('no IP address set');
            return false;
        }
        // Any speaker of the room may be entered (e.g. a surround or the sub): use the soundbar the room belongs to.
        $cache = explode('|', $this->GetBuffer('SonosRincon'));
        if (($cache[0] ?? '') === $given && count($cache) === 3) {
            [, $host, $rincon] = $cache;
        } else {
            [$host, $rincon] = $this->SonosMaster($given);
            if ($rincon === '') {
                $this->SonosLog("$given not reachable or no Sonos");
                return false;
            }
            $this->SetBuffer('SonosRincon', $given . '|' . $host . '|' . $rincon);
            $this->SonosLog("$given -> soundbar $host ($rincon)");
        }
        $media = $this->SonosSoap($host, 'GetMediaInfo');
        if ($media === null) {
            $this->SetBuffer('SonosRincon', '');
            $this->SonosLog("$host not reachable");
            return false;
        }
        $uri = html_entity_decode(preg_match('#<CurrentURI>([^<]*)#', $media, $m) ? $m[1] : '');
        if (strpos($uri, 'x-sonos-htastream:') === 0) {
            $this->SonosLog('already on TV');
            return true;
        }
        if (strpos($uri, 'x-rincon:') === 0) {
            // member of another group (e.g. radio in several rooms): leave it first
            $this->SonosSoap($host, 'BecomeCoordinatorOfStandaloneGroup');
        }
        $tv = 'x-sonos-htastream:' . $rincon . ':spdif';
        $ok = $this->SonosSoap($host, 'SetAVTransportURI', '<CurrentURI>' . htmlspecialchars($tv) . '</CurrentURI><CurrentURIMetaData></CurrentURIMetaData>') !== null
            && $this->SonosSoap($host, 'Play', '<Speed>1</Speed>') !== null;
        $this->SonosLog('TV input ' . ($ok ? 'ok' : 'failed') . " (was: $uri)");
        return $ok;
    }

    /** Debug line, also kept as the last Sonos result for the remote status (hook a=rstatus). */
    private function SonosLog(string $msg): void
    {
        $this->SendDebug('Sonos', $msg, 0);
        $this->SetBuffer('SonosLast', date('H:i:s') . ' ' . $msg);
    }

    /** Soundbar (main player) of the room a Sonos speaker belongs to: [host, RINCON id]; RINCON '' = not found. */
    private function SonosMaster(string $host): array
    {
        $ns = 'urn:schemas-upnp-org:service:ZoneGroupTopology:1';
        $body = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">'
            . '<s:Body><u:GetZoneGroupState xmlns:u="' . $ns . '"></u:GetZoneGroupState></s:Body></s:Envelope>';
        [$c, $b] = $this->Http('POST', 'http://' . $host . ':1400/ZoneGroupTopology/Control', $body,
            ['Content-Type: text/xml; charset="utf-8"', 'SOAPACTION: "' . $ns . '#GetZoneGroupState"'], 4);
        if ($c === 200) {
            $s = html_entity_decode(html_entity_decode($b));
            $pos = strpos($s, 'Location="http://' . $host . ':1400/');
            if ($pos !== false) {
                // satellites (surrounds, sub) are listed inside the <ZoneGroupMember> of their soundbar
                $start = strrpos(substr($s, 0, $pos), '<ZoneGroupMember ');
                $tag = $start === false ? '' : substr($s, $start, strpos($s, '>', $start) - $start);
                if (preg_match('#UUID="(RINCON_[0-9A-Fa-f]+)"#', $tag, $u) && preg_match('#Location="http://([^:/"]+)#', $tag, $l)) {
                    return [$l[1], $u[1]];
                }
            }
        }
        // fallback: the speaker itself
        [$c, $b] = $this->Http('GET', 'http://' . $host . ':1400/xml/device_description.xml', '', [], 3);
        return [$host, ($c === 200 && preg_match('#<UDN>uuid:(RINCON_[0-9A-Fa-f]+)#', $b, $m)) ? $m[1] : ''];
    }

    /** AVTransport call on a Sonos player; null = error. */
    private function SonosSoap(string $host, string $action, string $args = ''): ?string
    {
        $ns = 'urn:schemas-upnp-org:service:AVTransport:1';
        $body = '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">'
            . '<s:Body><u:' . $action . ' xmlns:u="' . $ns . '"><InstanceID>0</InstanceID>' . $args . '</u:' . $action . '></s:Body></s:Envelope>';
        [$c, $b] = $this->Http('POST', 'http://' . $host . ':1400/MediaRenderer/AVTransport/Control', $body,
            ['Content-Type: text/xml; charset="utf-8"', 'SOAPACTION: "' . $ns . '#' . $action . '"'], 4);
        if ($c !== 200) {
            $this->SonosLog("$action on $host: HTTP $c " . substr(strip_tags($b), 0, 80));
            return null;
        }
        return $b;
    }

    // ------------------------------------------------------------------ Remote control (2.2)

    private const REMOTE_KEYS = ['power', 'up', 'down', 'left', 'right', 'ok', 'back', 'home', 'menu', 'info', 'volup', 'voldown', 'mute',
        'chup', 'chdown', 'play', 'pause', 'stop', 'rew', 'ff', 'source'];

    /** Sends a key of the remote control to the TV / player (built-in control of the brand, otherwise Plex / Jellyfin remote). */
    public function RemoteKey(string $Key): bool
    {
        if (!in_array($Key, self::REMOTE_KEYS, true)) {
            return false;
        }
        if ($Key === 'play' || $Key === 'pause') {
            // The remote has one play/pause key: pause when the selected player is playing, otherwise play.
            // A title of the library runs: send it to the Plex / Jellyfin player itself – the same way that starts titles;
            // TV keys (e.g. LG media controls) are often ignored by the Plex app.
            $now = $this->NowBanner();
            if ($now !== null) {
                $Key = ($now['state'] ?? '') === 'playing' ? 'pause' : 'play';
                if ($this->Command($Key)) {   // Command('play') also switches the Sonos soundbar to TV
                    $this->SendDebug('Remote', $Key . ' -> player ok', 0);
                    return true;
                }
                $this->SendDebug('Remote', $Key . ' -> player failed, TV key', 0);
            } elseif ($Key === 'play') {
                $this->SonosTV();
            }
        }
        $mode = $this->ReadPropertyInteger('PowerMode');
        $ok = false;
        switch ($mode) {
            case 5:
                $ok = $this->LGKey($Key);
                break;
            case 6:
                $ok = $this->SamsungKey($Key);
                break;
            case 7:
                $ok = $this->SonyKey($Key);
                break;
            case 8:
                $ok = $this->RokuKey($Key);
                break;
            case 9:
                $ok = $this->AdbKeyPress($Key);
                break;
        }
        if (!$ok && $Key !== 'power' && $mode < 5) {
            $ok = $this->PlayerKey($Key);
        }
        if (!$ok && $Key === 'power' && $mode < 5) {
            $var = $this->PowerVariable();
            if ($mode === 2 && $var > 0) {
                RequestAction($var, !GetValue($var));
                $ok = true;
            } else {
                $this->PowerOn();
                $ok = $mode !== 0;
            }
        }
        if ($Key === 'power' && $this->TVVarsOn()) {
            $this->SetBuffer('RemotePower', '');
            $this->SetTimerInterval('TV', 8000);   // update „TV on“ soon
        }
        $this->SendDebug('Remote', $Key . ' -> ' . ($ok ? 'ok' : 'failed'), 0);
        return $ok;
    }

    /** Starts an app on the TV ('PLEX' = Plex / Jellyfin app of this instance). */
    public function RemoteApp(string $Id): bool
    {
        if ($Id === 'PLEX') {
            return $this->ReadPropertyInteger('PowerMode') >= 5 ? $this->TVLaunchPlex() : false;
        }
        $host = $this->TVHost();
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 5:
                return $this->LGCall('ssap://system.launcher/launch', ['id' => $Id]) !== null;
            case 6:
                [$c] = $this->Http('POST', 'http://' . $host . ':8001/api/v2/applications/' . rawurlencode($Id), '', [], 5);
                return $c >= 200 && $c < 300;
            case 7:
                foreach ($this->Sony('appControl', 'getApplicationList')[0] ?? [] as $app) {
                    if (stripos((string)($app['title'] ?? ''), $Id) !== false || (string)($app['uri'] ?? '') === $Id) {
                        return $this->Sony('appControl', 'setActiveApp', [['uri' => (string)$app['uri']]]) !== null;
                    }
                }
                return false;
            case 8:
                [$c] = $this->Http('POST', 'http://' . $host . ':8060/launch/' . rawurlencode($Id));
                return $c >= 200 && $c < 300;
            case 9:
                foreach (explode('|', $Id) as $pkg) {
                    $o = $this->AdbShell('monkey -p ' . escapeshellarg(trim($pkg)) . ' -c android.intent.category.LAUNCHER 1');
                    if ($o !== null && stripos($o, 'injected') !== false) {
                        return true;
                    }
                    $o = $this->AdbShell('monkey -p ' . escapeshellarg(trim($pkg)) . ' -c android.intent.category.LEANBACK_LAUNCHER 1');
                    if ($o !== null && stripos($o, 'injected') !== false) {
                        return true;
                    }
                }
                return false;
        }
        return false;
    }

    /** Selects an input / source (id from RemoteInputs). */
    public function RemoteInput(string $Id): bool
    {
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 5:
                return $this->LGCall('ssap://tv/switchInput', ['inputId' => $Id]) !== null;
            case 7:
                return $this->Sony('avContent', 'setPlayContent', [['uri' => $Id]]) !== null;
            case 8:
                [$c] = $this->Http('POST', 'http://' . $this->TVHost() . ':8060/keypress/' . rawurlencode($Id));
                return $c >= 200 && $c < 300;
        }
        return false;
    }

    /** Inputs of the TV for the selection list. @return array<int,array{id:string,name:string}> */
    private function RemoteInputs(): array
    {
        $list = [];
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 5:
                foreach ($this->LGCall('ssap://tv/getExternalInputList')['devices'] ?? [] as $d) {
                    $list[] = ['id' => (string)($d['id'] ?? ''), 'name' => (string)($d['label'] ?? $d['id'] ?? '?')];
                }
                break;
            case 7:
                foreach ($this->Sony('avContent', 'getCurrentExternalInputsStatus', [], '1.1')[0] ?? [] as $d) {
                    $list[] = ['id' => (string)($d['uri'] ?? ''), 'name' => (string)(($d['label'] ?? '') !== '' ? $d['label'] : ($d['title'] ?? '?'))];
                }
                break;
            case 8:
                foreach (['InputTuner' => 'TV', 'InputHDMI1' => 'HDMI 1', 'InputHDMI2' => 'HDMI 2', 'InputHDMI3' => 'HDMI 3', 'InputHDMI4' => 'HDMI 4', 'InputAV1' => 'AV'] as $id => $n) {
                    $list[] = ['id' => $id, 'name' => $n];
                }
                break;
        }
        return array_values(array_filter($list, static fn($x) => $x['id'] !== ''));
    }

    /** Apps of the remote: Plex / Jellyfin first, then the list of the brand or the own list (lines „Name=ID“). @return array<int,array{n:string,id:string}> */
    private function RemoteApps(): array
    {
        $mode = $this->ReadPropertyInteger('PowerMode');
        $apps = $mode >= 5 ? [['n' => $this->Srv(), 'id' => 'PLEX']] : [];
        $own = trim($this->ReadPropertyString('RemoteApps'));
        if ($own !== '') {
            foreach (preg_split('/[\r\n;]+/', $own) ?: [] as $line) {
                $p = array_map('trim', explode('=', $line, 2));
                if (count($p) === 2 && $p[0] !== '' && $p[1] !== '') {
                    $apps[] = ['n' => $p[0], 'id' => $p[1]];
                }
            }
            return $apps;
        }
        foreach (self::TV_APPS[$mode] ?? [] as $n => $id) {
            $apps[] = ['n' => $n, 'id' => $id];
        }
        return $apps;
    }

    /** App IDs per TV control (PowerMode) */
    private const TV_APPS = [
            5 => ['Netflix' => 'netflix', 'Prime Video' => 'amazon', 'YouTube' => 'youtube.leanback.v4', 'Disney+' => 'com.disney.disneyplus-prod'],
            6 => ['Netflix' => '3201907018807', 'Prime Video' => '3201910019365', 'YouTube' => '111299001912', 'Disney+' => '3201901017640'],
            7 => ['Netflix' => 'Netflix', 'Prime Video' => 'Prime Video', 'YouTube' => 'YouTube', 'Disney+' => 'Disney+'],
            8 => ['Netflix' => '12', 'Prime Video' => '13', 'YouTube' => '837', 'Disney+' => '291097'],
            9 => ['Netflix' => 'com.netflix.ninja', 'Prime Video' => 'com.amazon.firebat|com.amazon.amazonvideo.livingroom',
                'YouTube' => 'com.amazon.firetv.youtube|com.google.android.youtube.tv', 'Disney+' => 'com.disney.disneyplus'],
    ];

    /** One SSAP call on the LG TV (connect, register, request). */
    private function LGCall(string $uri, ?array $payload = null): ?array
    {
        $s = $this->LGConnect();
        if ($s === null) {
            return null;
        }
        $r = $this->LGRegister($s, 0) ? $this->LGRequest($s, $uri, $payload) : null;
        fclose($s);
        return $r;
    }

    private function LGKey(string $key): bool
    {
        $ssap = ['volup' => 'ssap://audio/volumeUp', 'voldown' => 'ssap://audio/volumeDown', 'chup' => 'ssap://tv/channelUp', 'chdown' => 'ssap://tv/channelDown',
            'stop' => 'ssap://media.controls/stop', 'rew' => 'ssap://media.controls/rewind', 'ff' => 'ssap://media.controls/fastForward'];
        // Play/pause as real remote buttons: apps such as Plex ignore ssap://media.controls/play|pause.
        $buttons = ['up' => 'UP', 'down' => 'DOWN', 'left' => 'LEFT', 'right' => 'RIGHT', 'ok' => 'ENTER', 'back' => 'BACK', 'home' => 'HOME',
            'menu' => 'MENU', 'info' => 'INFO', 'source' => 'INPUT', 'play' => 'PLAY', 'pause' => 'PAUSE'];
        if ($key === 'power') {
            if ($this->LGCall('ssap://system/turnOff') !== null) {
                return true;
            }
            $this->TVWake();
            return true;
        }
        if ($key === 'mute') {
            $st = $this->LGCall('ssap://audio/getStatus');
            return $st !== null && $this->LGCall('ssap://audio/setMute', ['mute' => !($st['mute'] ?? $st['muteStatus'] ?? false)]) !== null;
        }
        if (isset($ssap[$key])) {
            return $this->LGCall($ssap[$key]) !== null;
        }
        if (!isset($buttons[$key])) {
            return false;
        }
        $s = $this->LGConnect();
        if ($s === null) {
            return false;
        }
        $r = $this->LGRegister($s, 0) ? $this->LGRequest($s, 'ssap://com.webos.service.networkinput/getPointerInputSocket') : null;
        fclose($s);
        if (!preg_match('#^(wss?)://([^:/]+):(\d+)(/.*)$#', (string)($r['socketPath'] ?? ''), $m)) {
            return false;
        }
        $ws = $this->WsOpen($m[1] === 'wss' ? 'ssl' : 'tcp', $m[2], (int)$m[3], $m[4]);
        if ($ws === null) {
            return false;
        }
        $ok = $this->WsSend($ws, "type:button\nname:" . $buttons[$key] . "\n\n");
        usleep(150000);
        fclose($ws);
        return $ok;
    }

    private function SamsungKey(string $key): bool
    {
        $map = ['power' => 'KEY_POWER', 'up' => 'KEY_UP', 'down' => 'KEY_DOWN', 'left' => 'KEY_LEFT', 'right' => 'KEY_RIGHT', 'ok' => 'KEY_ENTER',
            'back' => 'KEY_RETURN', 'home' => 'KEY_HOME', 'menu' => 'KEY_MENU', 'info' => 'KEY_INFO', 'volup' => 'KEY_VOLUP', 'voldown' => 'KEY_VOLDOWN',
            'mute' => 'KEY_MUTE', 'chup' => 'KEY_CHUP', 'chdown' => 'KEY_CHDOWN', 'play' => 'KEY_PLAY', 'pause' => 'KEY_PAUSE', 'stop' => 'KEY_STOP',
            'rew' => 'KEY_REWIND', 'ff' => 'KEY_FF', 'source' => 'KEY_SOURCE'];
        if ($key === 'power') {
            [$c, $b] = $this->Http('GET', 'http://' . $this->TVHost() . ':8001/api/v2/', '', [], 3);
            if ($c !== 200 || (json_decode($b, true)['device']['PowerState'] ?? 'on') !== 'on') {
                $this->TVWake();
                return true;
            }
        }
        $s = $this->SamsungConnect();
        if ($s === null) {
            return false;
        }
        $ok = $this->WsSend($s, (string)json_encode(['method' => 'ms.remote.control', 'params' => ['Cmd' => 'Click', 'DataOfCmd' => $map[$key],
            'Option' => 'false', 'TypeOfRemote' => 'SendRemoteKey']]));
        usleep(150000);
        fclose($s);
        return $ok;
    }

    private function SonyKey(string $key): bool
    {
        if ($key === 'power') {
            $p = $this->Sony('system', 'getPowerStatus');
            $on = ($p[0]['status'] ?? '') === 'active';
            return $this->Sony('system', 'setPowerStatus', [['status' => !$on]]) !== null;
        }
        $names = ['up' => 'Up', 'down' => 'Down', 'left' => 'Left', 'right' => 'Right', 'ok' => 'Confirm', 'back' => 'Return', 'home' => 'Home',
            'menu' => 'Options', 'info' => 'Display', 'volup' => 'VolumeUp', 'voldown' => 'VolumeDown', 'mute' => 'Mute', 'chup' => 'ChannelUp',
            'chdown' => 'ChannelDown', 'play' => 'Play', 'pause' => 'Pause', 'stop' => 'Stop', 'rew' => 'Rewind', 'ff' => 'Forward', 'source' => 'Input'];
        $codes = json_decode($this->GetBuffer('SonyIRCC'), true);
        if (!is_array($codes) || $codes === []) {
            $codes = [];
            foreach ($this->Sony('system', 'getRemoteControllerInfo')[1] ?? [] as $c) {
                $codes[(string)($c['name'] ?? '')] = (string)($c['value'] ?? '');
            }
            $this->SetBuffer('SonyIRCC', (string)json_encode($codes));
        }
        $code = $codes[$names[$key]] ?? '';
        if ($code === '') {
            return false;
        }
        $body = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" s:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">'
            . '<s:Body><u:X_SendIRCC xmlns:u="urn:schemas-sony-com:service:IRCC:1"><IRCCCode>' . htmlspecialchars($code) . '</IRCCCode></u:X_SendIRCC></s:Body></s:Envelope>';
        [$c] = $this->Http('POST', 'http://' . $this->TVHost() . '/sony/IRCC', $body, ['Content-Type: text/xml; charset=UTF-8',
            'SOAPACTION: "urn:schemas-sony-com:service:IRCC:1#X_SendIRCC"', 'X-Auth-PSK: ' . trim($this->ReadPropertyString('SonyPSK'))], 4);
        return $c === 200;
    }

    private function RokuKey(string $key): bool
    {
        $map = ['up' => 'Up', 'down' => 'Down', 'left' => 'Left', 'right' => 'Right', 'ok' => 'Select', 'back' => 'Back', 'home' => 'Home', 'menu' => 'Info',
            'info' => 'Info', 'volup' => 'VolumeUp', 'voldown' => 'VolumeDown', 'mute' => 'VolumeMute', 'chup' => 'ChannelUp', 'chdown' => 'ChannelDown',
            'play' => 'Play', 'pause' => 'Play', 'stop' => 'Back', 'rew' => 'Rev', 'ff' => 'Fwd', 'source' => 'InputHDMI1'];
        $base = 'http://' . $this->TVHost() . ':8060/';
        if ($key === 'power') {
            [$c, $b] = $this->Http('GET', $base . 'query/device-info', '', [], 3);
            $on = $c === 200 && preg_match('#<power-mode>PowerOn#', $b);
            [$c] = $this->Http('POST', $base . 'keypress/' . ($on ? 'PowerOff' : 'PowerOn'));
            return $c >= 200 && $c < 300;
        }
        [$c] = $this->Http('POST', $base . 'keypress/' . $map[$key]);
        return $c >= 200 && $c < 300;
    }

    private function AdbKeyPress(string $key): bool
    {
        $codes = ['up' => 19, 'down' => 20, 'left' => 21, 'right' => 22, 'ok' => 23, 'back' => 4, 'home' => 3, 'menu' => 82, 'info' => 165,
            'volup' => 24, 'voldown' => 25, 'mute' => 164, 'chup' => 166, 'chdown' => 167, 'play' => 126, 'pause' => 127, 'stop' => 86,
            'rew' => 89, 'ff' => 90, 'source' => 178];
        if ($key === 'power') {
            $awake = $this->AdbAwake();
            if ($awake === null) {
                return false;
            }
            return $this->AdbShell('input keyevent ' . ($awake ? 223 : 224)) !== null;
        }
        return $this->AdbShell('input keyevent ' . $codes[$key]) !== null;
    }

    /** Remote of the Plex / Jellyfin app itself (any player with the app open, e.g. Apple TV). */
    private function PlayerKey(string $key): bool
    {
        if ($this->JF()) {
            $s = $this->JfSession();
            if ($s === null) {
                return false;
            }
            $general = ['up' => 'MoveUp', 'down' => 'MoveDown', 'left' => 'MoveLeft', 'right' => 'MoveRight', 'ok' => 'Select', 'back' => 'Back',
                'home' => 'GoHome', 'menu' => 'ToggleContextMenu', 'info' => 'ToggleOsd', 'volup' => 'VolumeUp', 'voldown' => 'VolumeDown', 'mute' => 'ToggleMute'];
            $play = ['play' => 'Unpause', 'pause' => 'Pause', 'stop' => 'Stop', 'rew' => 'Rewind', 'ff' => 'FastForward'];
            if (isset($general[$key])) {
                [$c] = $this->JfReq('/Sessions/' . rawurlencode((string)$s['Id']) . '/Command/' . $general[$key], 'POST');
            } elseif (isset($play[$key])) {
                [$c] = $this->JfReq('/Sessions/' . rawurlencode((string)$s['Id']) . '/Playing/' . $play[$key], 'POST');
            } else {
                return false;
            }
            return $c >= 200 && $c < 300;
        }
        $nav = ['up' => 'moveUp', 'down' => 'moveDown', 'left' => 'moveLeft', 'right' => 'moveRight', 'ok' => 'select', 'back' => 'back',
            'home' => 'home', 'menu' => 'contextMenu', 'info' => 'toggleOSD'];
        $play = ['play' => 'play', 'pause' => 'pause', 'stop' => 'stop', 'rew' => 'stepBack', 'ff' => 'stepForward'];
        if (isset($nav[$key])) {
            [$c] = $this->Plex('/player/navigation/' . $nav[$key] . '?commandID=' . time(), 'GET', true);
        } elseif (isset($play[$key])) {
            [$c] = $this->Plex('/player/playback/' . $play[$key] . '?type=video&commandID=' . time(), 'GET', true);
        } else {
            return false;
        }
        return $c === 200;
    }

    /** Power state for the remote (built-in control asks the device, cached 10 s); null = unknown. */
    private function RemotePower(): ?bool
    {
        $c = json_decode($this->GetBuffer('RemotePower'), true);
        if (is_array($c) && ($c['t'] ?? 0) > time() - 10) {
            return $c['p'];
        }
        $host = $this->TVHost();
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 5:
                $s = $this->LGConnect(2);
                $p = false;
                if ($s !== null) {
                    $p = $this->LGPowerOn($s);
                    fclose($s);
                }
                break;
            case 6:
                [$code, $b] = $this->Http('GET', 'http://' . $host . ':8001/api/v2/', '', [], 2);
                $p = $code === 200 && (json_decode($b, true)['device']['PowerState'] ?? 'on') === 'on';
                break;
            case 7:
                $p = (($this->Sony('system', 'getPowerStatus')[0]['status'] ?? '') === 'active');
                break;
            case 8:
                [$code, $b] = $this->Http('GET', 'http://' . $host . ':8060/query/device-info', '', [], 2);
                $p = $code === 200 && str_contains($b, '<power-mode>PowerOn');
                break;
            case 9:
                $p = $this->AdbAwake();
                break;
            default:
                $p = $this->PowerState();
        }
        $this->SetBuffer('RemotePower', (string)json_encode(['t' => time(), 'p' => $p]));
        return $p;
    }

    // ------------------------------------------------------------------ TV status variables

    private function TVVarsOn(): bool
    {
        return $this->ReadPropertyBoolean('TVVariables') && $this->ReadPropertyInteger('PowerMode') >= 5;
    }

    /** Timer: power state and foreground app of the TV into the variables „TV on“ and „TV app“. */
    public function UpdateTV(): void
    {
        if (!$this->TVVarsOn()) {
            $this->SetTimerInterval('TV', 0);
            return;
        }
        $mode = $this->ReadPropertyInteger('PowerMode');
        $on = false;
        $id = '';
        if ($mode === 5) {
            $s = $this->LGConnect(2);
            if ($s !== null) {
                $on = $this->LGPowerOn($s, $registered);
                if ($on && $registered) {
                    $id = (string)($this->LGRequest($s, 'ssap://com.webos.applicationManager/getForegroundAppInfo')['appId'] ?? '');
                    if ($id !== '' && !isset(json_decode($this->ReadAttributeString('LGAppTitles'), true)[$id])) {
                        $this->LGLoadAppTitles($s);
                    }
                }
                fclose($s);
            }
        } else {
            $this->SetBuffer('RemotePower', '');
            $on = $this->RemotePower() === true;
            if ($on && $mode === 9) {
                $id = $this->AdbForegroundApp();
            }
        }
        $this->SetBuffer('RemotePower', (string)json_encode(['t' => time(), 'p' => $on]));
        $this->SetBuffer('TVAppId', $id);
        if ($this->GetValue('TVPower') !== $on) {
            $this->SetValue('TVPower', $on);
        }
        $title = $on ? $this->AppTitle($id) : '';
        if ($this->GetValue('TVApp') !== $title) {
            $this->SetValue('TVApp', $title);
        }
        $this->SetTimerInterval('TV', max(10, $this->ReadPropertyInteger('TVInterval')) * 1000);
    }

    /** Switches the TV on or off (variable „TV on“). */
    private function TVSetPower(bool $on): void
    {
        $this->SetBuffer('RemotePower', '');
        $cur = $this->RemotePower();
        if ($cur !== $on) {
            if ($on && $cur === null) {
                $this->TVWake();
            } else {
                $this->RemoteKey('power');   // brand functions switch according to the current state
            }
        }
        $this->SetBuffer('RemotePower', (string)json_encode(['t' => time(), 'p' => $on]));
        if ($this->GetValue('TVPower') !== $on) {
            $this->SetValue('TVPower', $on);
        }
        // check the real state soon
        $this->SetTimerInterval('TV', ($on ? 20 : 8) * 1000);
    }

    /** Shows a short message on the TV (LG webOS toast); true = shown. */
    public function ShowMessage(string $Text): bool
    {
        if ($this->ReadPropertyInteger('PowerMode') !== 5 || trim($Text) === '') {
            return false;
        }
        $ok = $this->LGCall('ssap://system.notifications/createToast', ['message' => mb_substr(trim($Text), 0, 250)]) !== null;
        $this->SendDebug('LG', 'message: ' . ($ok ? 'ok' : 'failed (TV off?)'), 0);
        return $ok;
    }

    /** Titles of the installed LG apps (needs the extended rights after „Pair with TV“); at most once per hour. */
    private function LGLoadAppTitles($s): void
    {
        if ((int)$this->GetBuffer('LGTitlesAt') > time() - 3600) {
            return;
        }
        $this->SetBuffer('LGTitlesAt', (string)time());
        $p = $this->LGRequest($s, 'ssap://com.webos.applicationManager/listLaunchPoints');
        $titles = [];
        foreach ($p['launchPoints'] ?? [] as $lp) {
            if (($lp['id'] ?? '') !== '' && ($lp['title'] ?? '') !== '') {
                $titles[(string)$lp['id']] = (string)$lp['title'];
            }
        }
        if ($titles !== []) {
            $this->WriteAttributeString('LGAppTitles', (string)json_encode($titles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    private const APP_NAMES = ['com.amazon.tv.launcher' => '', 'com.google.android.tvlauncher' => '', 'com.google.android.apps.tv.launcherx' => '', 'com.amazon.firebat' => 'Prime Video',
        'com.amazon.avod' => 'Prime Video', 'com.plexapp' => 'Plex', 'org.jellyfin.androidtv' => 'Jellyfin', 'netflix' => 'Netflix', 'amazon' => 'Prime Video', 'youtube.leanback' => 'YouTube', 'com.webos.app.livetv' => 'Live TV',
        'com.disney' => 'Disney+', 'org.jellyfin.webos' => 'Jellyfin', 'cdp-30' => 'Plex', 'plex' => 'Plex', 'com.webos.app.hdmi' => 'HDMI',
        'com.webos.app.browser' => 'Browser', 'spotify' => 'Spotify', 'dazn' => 'DAZN', 'appletv' => 'Apple TV', 'joyn' => 'Joyn', 'zdf' => 'ZDF', 'ard' => 'ARD'];

    /** Display name of an app ID; '' = none / home screen / launcher. */
    private function AppTitle(string $id): string
    {
        if ($id === '' || in_array($id, ['com.webos.app.home', 'com.webos.app.homeconnect', 'com.webos.app.screensaver'], true)) {
            return '';
        }
        if (preg_match('/^com\.webos\.app\.hdmi(\d)$/', $id, $m)) {
            return 'HDMI ' . $m[1];
        }
        foreach (self::APP_NAMES as $k => $n) {
            if (stripos($id, $k) !== false) {
                return $n;
            }
        }
        $titles = json_decode($this->ReadAttributeString('LGAppTitles'), true);
        return is_array($titles) && isset($titles[$id]) ? (string)$titles[$id] : $id;
    }

    /** Remote control page (hook ?a=remote). */
    private function RemotePage(): string
    {
        $words = ['Power', 'Input', 'Volume', 'Channel', 'Back', 'Home', 'Mute', 'Menu', 'Info', 'Rewind', 'Play', 'Pause', 'Stop', 'Fast forward', 'on', 'off', 'Apps',
            'Touch surface', 'Stick remote', 'Tile grid', 'Library style', 'swipe = arrows · tap = OK', 'not received', 'Louder', 'Quieter', 'Nothing playing', 'Design'];
        $l = [];
        foreach ($words as $w) {
            $l[$w] = $this->Translate($w);
        }
        $mode = $this->ReadPropertyInteger('PowerMode');
        $cfg = json_encode(['hook' => $this->HookPath(), 'name' => $this->PlayerName(), 'apps' => $this->RemoteApps(),
            'inputs' => in_array($mode, [5, 7, 8], true), 'cs' => $this->ReadPropertyInteger('ColorScheme'), 'style' => $this->ReadPropertyInteger('RemoteStyle'), 'l' => $l], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        return str_replace('/*RCFG*/', 'var RC=' . $cfg . ';', (string)file_get_contents(__DIR__ . '/remote.html'));
    }

    // ------------------------------------------------------------------ Built-in Fire TV / Android TV control (ADB over the network, pure PHP)

    private const ADB_CNXN = 0x4e584e43;
    private const ADB_AUTH = 0x48545541;
    private const ADB_OPEN = 0x4e45504f;
    private const ADB_OKAY = 0x59414b4f;
    private const ADB_CLSE = 0x45534c43;
    private const ADB_WRTE = 0x45545257;

    /** Last ADB problem: '' ok, 'unreachable', 'auth' (not allowed on the device) */
    private string $adbError = '';

    /** RSA key of this instance for ADB (generated once with gmp, stored as attribute). @return array{n:\GMP,d:\GMP} */
    private function AdbKey(): array
    {
        $k = json_decode($this->ReadAttributeString('AdbKey'), true);
        if (is_array($k) && ($k['n'] ?? '') !== '' && ($k['d'] ?? '') !== '') {
            return ['n' => gmp_init($k['n'], 16), 'd' => gmp_init($k['d'], 16)];
        }
        $e = gmp_init(65537);
        do {
            $prime = static function (): \GMP {
                $r = gmp_import(random_bytes(128));
                $r = gmp_or($r, gmp_pow(2, 1023));   // 1024 bit
                return gmp_nextprime($r);
            };
            $p = $prime();
            $q = $prime();
            $n = gmp_mul($p, $q);
            $phi = gmp_mul(gmp_sub($p, 1), gmp_sub($q, 1));
            $d = gmp_invert($e, $phi);
        } while ($d === false || strlen(gmp_strval($n, 2)) !== 2048);
        $this->WriteAttributeString('AdbKey', (string)json_encode(['n' => gmp_strval($n, 16), 'd' => gmp_strval($d, 16)]));
        return ['n' => $n, 'd' => $d];
    }

    /** Public key in the format of Android (mincrypt RSAPublicKey, base64) for the „Allow USB debugging“ dialog. */
    private function AdbPublicKey(): string
    {
        $n = $this->AdbKey()['n'];
        $two32 = gmp_pow(2, 32);
        $inv = gmp_invert(gmp_mod($n, $two32), $two32);
        $n0inv = gmp_intval(gmp_mod(gmp_sub($two32, $inv), $two32));
        $rr = gmp_powm(2, 4096, $n);
        $le = static fn(\GMP $x) => str_pad(gmp_export($x, 1, GMP_LSW_FIRST | GMP_LITTLE_ENDIAN), 256, "\0");
        $bin = pack('V', 64) . pack('V', $n0inv) . $le($n) . $le($rr) . pack('V', 65537);
        return base64_encode($bin) . ' symcon@plexmediathek' . "\0";
    }

    /** Signs the 20-byte ADB token (PKCS#1 v1.5 with SHA-1 DigestInfo, as adb does). */
    private function AdbSign(string $token): string
    {
        $k = $this->AdbKey();
        $t = hex2bin('3021300906052b0e03021a05000414') . $token;
        $em = "\x00\x01" . str_repeat("\xff", 256 - 3 - strlen($t)) . "\x00" . $t;
        $s = gmp_powm(gmp_import($em), $k['d'], $k['n']);
        return str_pad(gmp_export($s), 256, "\0", STR_PAD_LEFT);
    }

    /** @param resource $s */
    private function AdbSend($s, int $cmd, int $a0, int $a1, string $data = ''): void
    {
        $sum = 0;
        foreach (unpack('C*', $data) ?: [] as $b) {
            $sum += $b;
        }
        @fwrite($s, pack('V6', $cmd, $a0, $a1, strlen($data), $sum & 0xffffffff, $cmd ^ 0xffffffff) . $data);
    }

    /** @param resource $s @return array{0:int,1:int,2:int,3:string}|null */
    private function AdbRead($s): ?array
    {
        $h = '';
        while (strlen($h) < 24) {
            $c = @fread($s, 24 - strlen($h));
            if ($c === false || $c === '') {
                return null;
            }
            $h .= $c;
        }
        $m = unpack('Vcmd/Va0/Va1/Vlen', $h);
        $data = '';
        while (strlen($data) < $m['len']) {
            $c = @fread($s, $m['len'] - strlen($data));
            if ($c === false || $c === '') {
                return null;
            }
            $data .= $c;
        }
        return [$m['cmd'], $m['a0'], $m['a1'], $data];
    }

    /**
     * Connects to adbd on the device (port 5555). $allow > 0: offers the public key and waits so long for
     * „Allow USB debugging“ on the TV. @return resource|null
     */
    private function AdbConnect(int $allow = 0)
    {
        if (!function_exists('gmp_powm')) {
            $this->adbError = 'gmp';
            $this->SendDebug('ADB', 'PHP extension gmp missing', 0);
            return null;
        }
        $this->adbError = 'unreachable';
        $host = $this->TVHost();
        if ($host === '') {
            return null;
        }
        $s = @stream_socket_client('tcp://' . (str_contains($host, ':') ? $host : $host . ':5555'), $errno, $errstr, 3);
        if ($s === false) {
            return null;
        }
        stream_set_timeout($s, 5);
        $this->AdbSend($s, self::ADB_CNXN, 0x01000000, 4096, "host::\0");
        $signed = false;
        $offered = false;
        while (($m = $this->AdbRead($s)) !== null) {
            if ($m[0] === self::ADB_CNXN) {
                $this->adbError = '';
                stream_set_timeout($s, 8);
                return $s;
            }
            if ($m[0] !== self::ADB_AUTH || $m[1] !== 1) {
                continue;
            }
            $this->adbError = 'auth';
            if (!$signed) {
                $this->AdbSend($s, self::ADB_AUTH, 2, 0, $this->AdbSign($m[3]));
                $signed = true;
            } elseif (!$offered && $allow > 0) {
                $this->AdbSend($s, self::ADB_AUTH, 3, 0, $this->AdbPublicKey());
                $offered = true;
                stream_set_timeout($s, $allow);
            } else {
                break;
            }
        }
        fclose($s);
        return null;
    }

    /** Runs a shell command on the device; output or null (not reachable / not allowed). */
    private function AdbShell(string $cmd): ?string
    {
        $s = $this->AdbConnect();
        if ($s === null) {
            return null;
        }
        $this->AdbSend($s, self::ADB_OPEN, 1, 0, 'shell:' . $cmd . "\0");
        $out = '';
        $remote = 0;
        while (($m = $this->AdbRead($s)) !== null) {
            if ($m[0] === self::ADB_OKAY) {
                $remote = $m[1];
            } elseif ($m[0] === self::ADB_WRTE) {
                $remote = $m[1];
                $out .= $m[3];
                $this->AdbSend($s, self::ADB_OKAY, 1, $remote);
            } elseif ($m[0] === self::ADB_CLSE) {
                $this->AdbSend($s, self::ADB_CLSE, 1, $remote);
                break;
            }
        }
        fclose($s);
        $this->SendDebug('ADB', $cmd . ' -> ' . trim(substr($out, 0, 300)), 0);
        return $out;
    }

    /** Package of the Plex / Jellyfin app on Fire TV / Android TV (property overrides). */
    private function AdbPackage(): string
    {
        $id = trim($this->P('PlexAppID'));
        if ($id !== '' && $id !== 'cdp-30') {
            return $id;
        }
        return $this->JF() ? 'org.jellyfin.androidtv' : 'com.plexapp.android';
    }

    /** true = awake, false = standby, null = not reachable */
    private function AdbAwake(): ?bool
    {
        $o = $this->AdbShell('dumpsys power | grep -m 1 -E "mWakefulness=|Display Power: state="');
        if ($o === null) {
            return null;
        }
        return stripos($o, 'Awake') !== false || stripos($o, 'state=ON') !== false;
    }

    private function AdbLaunchPlex(): bool
    {
        if ($this->AdbAwake() !== true) {
            return false;
        }
        $o = $this->AdbShell('monkey -p ' . escapeshellarg($this->AdbPackage()) . ' -c android.intent.category.LAUNCHER 1');
        if ($o !== null && stripos($o, 'No activities found') !== false) {
            $o = $this->AdbShell('monkey -p ' . escapeshellarg($this->AdbPackage()) . ' -c android.intent.category.LEANBACK_LAUNCHER 1');
        }
        return $o !== null && stripos($o, 'injected') !== false;
    }

    /** Package of the app in the foreground ('' if unknown). */
    private function AdbForegroundApp(): string
    {
        $o = $this->AdbShell('dumpsys window | grep -m 1 -E "mCurrentFocus|mFocusedApp"');
        return ($o !== null && preg_match('#\s([a-zA-Z][\w.]+)/#', $o, $m)) ? $m[1] : '';
    }

    // ------------------------------------------------------------------ Built-in LG webOS control (SSAP over WebSocket)

    /** Opens the WebSocket to the TV: port 3001 (TLS), then 3000 (plain). @return resource|null */
    private function LGConnect(int $timeout = 3)
    {
        $host = $this->TVHost();
        if ($host === '') {
            return null;
        }
        return $this->WsOpen('ssl', $host, 3001, '/', $timeout) ?? $this->WsOpen('tcp', $host, 3000, '/', $timeout);
    }

    /** Sends a masked text frame. */
    private function WsSend($s, string $text): bool
    {
        $len = strlen($text);
        $head = chr(0x81);
        if ($len < 126) {
            $head .= chr(0x80 | $len);
        } elseif ($len < 65536) {
            $head .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $head .= chr(0x80 | 127) . pack('J', $len);
        }
        $mask = random_bytes(4);
        $data = '';
        for ($i = 0; $i < $len; $i++) {
            $data .= $text[$i] ^ $mask[$i % 4];
        }
        return @fwrite($s, $head . $mask . $data) !== false;
    }

    private function WsReadBytes($s, int $n, float $deadline): ?string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            if (microtime(true) > $deadline || feof($s)) {
                return null;
            }
            $chunk = @fread($s, $n - strlen($buf));
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                usleep(20000);
                continue;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    /** Reads the next text message (answers pings); null on timeout or close. */
    private function WsRead($s, float $deadline): ?string
    {
        stream_set_blocking($s, false);
        $message = '';
        while (true) {
            $h = $this->WsReadBytes($s, 2, $deadline);
            if ($h === null) {
                return null;
            }
            $op = ord($h[0]) & 0x0F;
            $fin = (ord($h[0]) & 0x80) !== 0;
            $len = ord($h[1]) & 0x7F;
            if ($len === 126) {
                $len = unpack('n', (string)$this->WsReadBytes($s, 2, $deadline))[1];
            } elseif ($len === 127) {
                $len = unpack('J', (string)$this->WsReadBytes($s, 8, $deadline))[1];
            }
            $mask = (ord($h[1]) & 0x80) ? $this->WsReadBytes($s, 4, $deadline) : null;
            $data = $len > 0 ? $this->WsReadBytes($s, $len, $deadline) : '';
            if ($data === null) {
                return null;
            }
            if ($mask !== null) {
                for ($i = 0; $i < $len; $i++) {
                    $data[$i] = $data[$i] ^ $mask[$i % 4];
                }
            }
            if ($op === 0x8) {
                return null;
            }
            if ($op === 0x9) {
                @fwrite($s, chr(0x8A) . chr(0x80 | strlen($data)) . "\0\0\0\0" . $data);
                continue;
            }
            if ($op === 0x1 || $op === 0x0) {
                $message .= $data;
                if ($fin) {
                    return $message;
                }
            }
        }
    }

    /** Registers with the stored pairing key; with $promptSeconds > 0 a pairing request is shown on the TV. */
    private function LGRegister($s, int $promptSeconds): bool
    {
        $key = $this->ReadAttributeString('LGClientKey');
        if ($key === '' && $promptSeconds === 0) {
            return false;
        }
        $payload = ['forcePairing' => false, 'pairingType' => 'PROMPT',
            'manifest' => ['manifestVersion' => 1, 'appVersion' => '1.0',
                'permissions' => ($promptSeconds > 0 || $this->ReadAttributeBoolean('LGPermExt')) ? self::LG_PERMISSIONS_EXT : self::LG_PERMISSIONS]];
        if ($key !== '') {
            $payload['client-key'] = $key;
        }
        $this->WsSend($s, (string)json_encode(['type' => 'register', 'id' => 'reg', 'payload' => $payload], JSON_UNESCAPED_SLASHES));
        $deadline = microtime(true) + 6;
        while (($msg = $this->WsRead($s, $deadline)) !== null) {
            $m = json_decode($msg, true);
            if (($m['id'] ?? '') !== 'reg') {
                continue;
            }
            if (($m['type'] ?? '') === 'registered') {
                $new = (string)($m['payload']['client-key'] ?? '');
                if ($new !== '' && $new !== $key) {
                    $this->WriteAttributeString('LGClientKey', $new);
                }
                return true;
            }
            if (($m['type'] ?? '') === 'response' && ($m['payload']['pairingType'] ?? '') === 'PROMPT') {
                if ($promptSeconds === 0) {
                    return false;
                }
                $deadline = microtime(true) + $promptSeconds;
                continue;
            }
            if (($m['type'] ?? '') === 'error') {
                $this->SendDebug('LG', 'register: ' . ($m['error'] ?? ''), 0);
                return false;
            }
        }
        return false;
    }

    /**
     * LG: is the TV really on? Many LG TVs keep the websocket reachable in standby (Quick Start+)
     * but refuse the registration („Try Again Later (EWS)“). So: paired and registration refused = off;
     * registered → like webOS, state Active / Screen Off / Screen Saver = on (Active Standby = off);
     * not paired yet → reachable counts as on (no better information).
     */
    private function LGPowerOn($s, ?bool &$registered = null): bool
    {
        $registered = false;
        if ($this->ReadAttributeString('LGClientKey') === '') {
            return true;   // reachable but not paired
        }
        if (!$this->LGRegister($s, 0)) {
            $this->SendDebug('LG', 'registration refused – TV in standby', 0);
            return false;
        }
        $registered = true;
        $p = $this->LGRequest($s, 'ssap://com.webos.service.tvpower/power/getPowerState');
        $state = is_array($p) ? (string)($p['state'] ?? 'Active') : 'Active';
        return in_array($state, ['Active', 'Screen Off', 'Screen Saver'], true) && !isset($p['processing']);
    }

    /** One SSAP request; returns the payload or null. */
    private function LGRequest($s, string $uri, ?array $payload = null): ?array
    {
        $id = 'r' . mt_rand(1000, 999999);
        $req = ['type' => 'request', 'id' => $id, 'uri' => $uri];
        if ($payload !== null) {
            $req['payload'] = $payload;
        }
        $this->WsSend($s, (string)json_encode($req, JSON_UNESCAPED_SLASHES));
        $deadline = microtime(true) + 5;
        while (($msg = $this->WsRead($s, $deadline)) !== null) {
            $m = json_decode($msg, true);
            if (($m['id'] ?? '') === $id) {
                return ($m['type'] ?? '') === 'response' ? (array)($m['payload'] ?? []) : null;
            }
        }
        return null;
    }

    /** Built-in LG control: TV reachable and paired → launch the Plex app. */
    private function LGLaunchPlex(): bool
    {
        $s = $this->LGConnect();
        if ($s === null) {
            return false;
        }
        $ok = $this->LGRegister($s, 0)
            && $this->LGRequest($s, 'ssap://system.launcher/launch', ['id' => $this->PlexApp()]) !== null;
        fclose($s);
        $this->SendDebug('LG', 'launch Plex: ' . ($ok ? 'ok' : 'failed'), 0);
        return $ok;
    }

    /** MAC address as 6 bytes ('' if invalid); accepts 00:11:22:33:44:55, 00-11-…, 001122334455. */
    private function MacBytes(): string
    {
        $hex = preg_replace('/[^0-9a-f]/i', '', $this->ReadPropertyString('WOLMac'));
        return strlen((string)$hex) === 12 ? (string)hex2bin((string)$hex) : '';
    }

    /** Sends the Wake-on-LAN magic packet (UDP broadcast, ports 9 and 7). */
    private function WakeOnLan(): bool
    {
        $mac = $this->MacBytes();
        if ($mac === '') {
            $this->SendDebug('WOL', 'invalid MAC address', 0);
            return false;
        }
        $packet = str_repeat("\xFF", 6) . str_repeat($mac, 16);
        $broadcast = trim($this->ReadPropertyString('WOLBroadcast')) ?: '255.255.255.255';
        $ctx = stream_context_create(['socket' => ['so_broadcast' => true]]);
        $sent = false;
        foreach ([9, 7] as $port) {
            $s = @stream_socket_client('udp://' . $broadcast . ':' . $port, $errno, $errstr, 2, STREAM_CLIENT_CONNECT, $ctx);
            if ($s === false) {
                $this->SendDebug('WOL', "$broadcast:$port $errstr", 0);
                continue;
            }
            $sent = @fwrite($s, $packet) === strlen($packet) || $sent;
            fclose($s);
        }
        $this->SendDebug('WOL', $sent ? 'magic packet sent' : 'not sent', 0);
        return $sent;
    }

    private function PowerOn(): void
    {
        switch ($this->ReadPropertyInteger('PowerMode')) {
            case 1:
                $webos = $this->ReadPropertyInteger('WebOSInstance');
                if ($webos > 0 && function_exists('WEBOS_PowerOn')) {
                    try {
                        @WEBOS_PowerOn($webos);
                    } catch (Throwable $e) {
                        $this->SendDebug('PowerOn', $e->getMessage(), 0);
                    }
                }
                break;
            case 2:
                $var = $this->ReadPropertyInteger('PowerVariable');
                if ($var > 0 && IPS_VariableExists($var)) {
                    @RequestAction($var, true);
                }
                break;
            case 3:
                $script = $this->ReadPropertyInteger('PowerScript');
                if ($script > 0 && IPS_ScriptExists($script)) {
                    IPS_RunScriptEx($script, ['ACTION' => 'PowerOn', 'INSTANCE' => $this->InstanceID]);
                }
                break;
            case 4:
                $this->WakeOnLan();
                break;
            default:
                if ($this->ReadPropertyInteger('PowerMode') >= 5) {
                    $this->TVWake();
                }
                break;
        }
    }

    // ------------------------------------------------------------------ Libraries

    /** @return list<array{k:string,typ:string,titel:string,gruppe:string,unter:string,show:bool,lock:bool}> */
    private function Sections(bool $all = false): array
    {
        $cache = json_decode($this->ReadAttributeString($this->A('Sections')), true);
        if (!is_array($cache) || time() - (int)($cache['t'] ?? 0) > self::SECTIONS_MAX_AGE) {
            if ($this->JF()) {
                $views = $this->JfUser() !== '' ? $this->JfJson('/Users/' . $this->JfUser() . '/Views') : null;
                if ($views !== null) {
                    $cache = ['t' => time(), 's' => []];
                    foreach ($views['Items'] ?? [] as $v) {
                        $typ = ['movies' => 'movie', 'tvshows' => 'show', 'homevideos' => 'movie'][$v['CollectionType'] ?? ''] ?? '';
                        if ($typ !== '') {
                            $cache['s'][] = ['k' => (string)$v['Id'], 'typ' => $typ, 'titel' => trim((string)$v['Name'])];
                        }
                    }
                    $this->WriteAttributeString($this->A('Sections'), (string)json_encode($cache));
                } elseif (!is_array($cache)) {
                    $cache = ['t' => 0, 's' => []];   // streaming services stay usable without the media server
                }
                $mc = null;
            } else {
                $mc = $this->PlexJson('/library/sections');
            }
            if ($mc !== null) {
                $cache = ['t' => time(), 's' => []];
                foreach ($mc['Directory'] ?? [] as $d) {
                    if (in_array($d['type'] ?? '', ['movie', 'show'], true)) {
                        $cache['s'][] = ['k' => (string)$d['key'], 'typ' => (string)$d['type'], 'titel' => trim((string)$d['title'])];
                    }
                }
                $this->WriteAttributeString($this->A('Sections'), (string)json_encode($cache));
            } elseif (!is_array($cache)) {
                $cache = ['t' => 0, 's' => []];
            }
        }
        $config = [];
        foreach (json_decode($this->ReadPropertyString('Libraries'), true) ?: [] as $row) {
            $config[(string)($row['key'] ?? '')] = $row;
        }
        $group = $this->ReadPropertyBoolean('GroupLibraries');
        $list = [];
        foreach (array_merge($cache['s'] ?? [], $this->StreamSections()) as $i => $s) {
            $row = $config[$s['k']] ?? [];
            $s['show'] = (bool)($row['show'] ?? true);
            $s['lock'] = (bool)($row['locked'] ?? false);
            $parts = $group ? preg_split('/\s+/', $s['titel'], 2) : [$s['titel']];
            $s['gruppe'] = mb_convert_case(mb_strtolower($parts[0]), MB_CASE_TITLE);
            $s['unter'] = isset($parts[1]) ? mb_convert_case(mb_strtolower($parts[1]), MB_CASE_TITLE) : '';
            $s['pos'] = (int)($row['order'] ?? (($s['typ'] === 'show' ? 500 : 0) + $i * 10));
            if ($this->IsStream($s['k'])) {
                $s['pos'] = (int)($row['order'] ?? 1000 + $i * 10);
                $s['gruppe'] = $group ? $s['dienst'] : $s['titel'];
                $s['unter'] = $group ? $this->Translate($s['typ'] === 'show' ? 'Series' : 'Movies') : '';
            }
            if ($all || $s['show']) {
                $list[] = $s;
            }
        }
        usort($list, static fn($a, $b) => [$a['pos'], $a['titel']] <=> [$b['pos'], $b['titel']]);
        return $list;
    }

    /** Libraries of the media server only (without streaming services). */
    private function ServerSections(bool $all = false): array
    {
        return array_values(array_filter($this->Sections($all), fn($s) => !$this->IsStream($s['k'])));
    }

    private function Visible(string $key): bool
    {
        foreach ($this->Sections() as $s) {
            if ($s['k'] === $key) {
                return true;
            }
        }
        return false;
    }

    /** Locked libraries need the PIN; without a valid 4-digit PIN they stay locked (fail closed). */
    private function Locked(string $key): bool
    {
        foreach ($this->Sections(true) as $s) {
            if ($s['k'] === $key) {
                return $s['lock'];
            }
        }
        return false;
    }

    private function ListTimeout(): int
    {
        return max(5, min(120, $this->ReadPropertyInteger('ListTimeout')));
    }

    private function Items(string $key, bool &$stale = false, bool $quick = false): array
    {
        $file = $this->Dir() . 'list_' . $key . '.json';
        $maxAge = $this->ListMaxAge($key);
        if (is_file($file) && (time() - filemtime($file) < $maxAge || $quick)) {
            $l = json_decode((string)file_get_contents($file), true);
            if (is_array($l)) {
                if ($quick && time() - filemtime($file) >= $maxAge) {
                    // tile: answer at once with the last list, refresh in the background (slow server, e.g. while transcoding)
                    @touch($file, time() - $maxAge + 60);
                    IPS_RunScriptText('PLEXMT_RefreshList(' . $this->InstanceID . ', ' . var_export($key, true) . ', ' . ($this->alt ? 1 : 0) . ');');
                }
                return $l;
            }
        }
        if ($this->IsStream($key)) {
            $l = $this->StreamItems($key, is_file($file));
        } elseif ($this->JF()) {
            $mc = $this->JfJson('/Users/' . $this->JfUser() . '/Items?ParentId=' . $key . '&Recursive=true&IncludeItemTypes=Movie,Series,Video'
                . '&Fields=' . self::JF_FIELDS . '&EnableImageTypes=Primary,Backdrop&ImageTypeLimit=1', $this->ListTimeout());
            $l = $mc === null ? null : array_map([$this, 'JfEntry'], $mc['Items'] ?? []);
        } else {
            $mc = $this->PlexJson('/library/sections/' . $key . '/all?includeGuids=0', $this->ListTimeout());
            $l = $mc === null ? null : array_map([$this, 'Entry'], $mc['Metadata'] ?? []);
        }
        // Server not reachable, or still starting (empty answer although the last list was full):
        // keep the last list and do not overwrite it, the tile shows a hint
        $old = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if ($l === null || ($l === [] && is_array($old) && $old !== [] && time() - filemtime($file) < self::LIST_KEEP_AGE)) {
            $stale = true;
            return is_array($old) ? $old : [];
        }
        file_put_contents($file, json_encode($l, JSON_UNESCAPED_UNICODE));
        return $l;
    }

    /**
     * 2.9.0: collections of a library (Plex collections, Jellyfin box sets) → [['id','t','th','ar','m' => member keys]].
     * Cached per library for 1 h; on errors the last result (or nothing) is used, the list then stays ungrouped.
     */
    private function Collections(string $key): array
    {
        $file = $this->Dir() . 'coll_' . preg_replace('/[^A-Za-z0-9]/', '', $key) . '.json';
        $old = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (is_array($old) && time() - filemtime($file) < 3600) {
            return $old;
        }
        $out = [];
        try {
            if ($this->JF()) {
                $bs = $this->JfJson('/Users/' . $this->JfUser() . '/Items?IncludeItemTypes=BoxSet&Recursive=true&Limit=300&Fields=Overview', $this->ListTimeout());
                if ($bs === null) {
                    throw new Exception('box sets');
                }
                foreach ($bs['Items'] ?? [] as $b) {
                    $id = (string)($b['Id'] ?? '');
                    $ch = $this->JfJson('/Users/' . $this->JfUser() . '/Items?ParentId=' . $id . '&Limit=200');
                    $m = array_map(static fn($c) => (string)($c['Id'] ?? ''), $ch['Items'] ?? []);
                    $out[] = ['id' => $id, 't' => (string)($b['Name'] ?? ''),
                        'th' => isset($b['ImageTags']['Primary']) ? 'jf/' . $id . '/Primary/' . $b['ImageTags']['Primary'] : '',
                        'ar' => !empty($b['BackdropImageTags'][0]) ? 'jf/' . $id . '/Backdrop/' . $b['BackdropImageTags'][0] : '', 's' => (string)($b['Overview'] ?? ''), 'm' => $m];
                }
            } else {
                $cs = $this->PlexJson('/library/sections/' . $key . '/collections', $this->ListTimeout());
                if ($cs === null) {
                    throw new Exception('collections');
                }
                foreach ($cs['Metadata'] ?? [] as $c) {
                    $rk = (string)($c['ratingKey'] ?? '');
                    $ch = $this->PlexJson('/library/collections/' . $rk . '/children');
                    $m = array_map(static fn($x) => (string)($x['ratingKey'] ?? ''), $ch['Metadata'] ?? []);
                    $out[] = ['id' => $rk, 't' => (string)($c['title'] ?? ''), 'th' => (string)($c['thumb'] ?? ''), 'ar' => (string)($c['art'] ?? ''), 's' => (string)($c['summary'] ?? ''), 'm' => $m];
                }
            }
        } catch (Throwable $x) {
            $this->SendDebug('Collections', $x->getMessage(), 0);
            return is_array($old) ? $old : [];
        }
        file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE));
        return $out;
    }

    /** 2.9.0: replace the films of a collection (at least 2 in this library) by one entry typ 'coll' with the films in 'm' */
    private function GroupCollections(string $key, array $items): array
    {
        $byKey = [];
        foreach ($items as $i => $x) {
            $byKey[(string)$x['k']] = $i;
        }
        $used = [];
        $groups = [];
        foreach ($this->Collections($key) as $c) {
            $m = [];
            foreach ($c['m'] as $k) {
                if (isset($byKey[$k]) && !isset($used[$k]) && ($items[$byKey[$k]]['typ'] ?? '') !== 'show') {
                    $m[] = $items[$byKey[$k]];
                }
            }
            if (count($m) < 2) {
                continue;
            }
            foreach ($m as $x) {
                $used[(string)$x['k']] = true;
            }
            usort($m, static fn($a, $b) => ($a['y'] ?: 9999) <=> ($b['y'] ?: 9999));
            // own poster if the server has one as a normal image, else the poster of the first film
            $th = preg_match('#^(/library/metadata/\d+/thumb/\d+|jf/[0-9a-f]{32}/Primary/[0-9a-f]+)$#', $c['th']) ? $c['th'] : $m[0]['th'];
            $ar = preg_match('#^(/library/metadata/\d+/art/\d+|jf/[0-9a-f]{32}/Backdrop/[0-9a-f]+)$#', $c['ar']) ? $c['ar'] : $m[0]['ar'];
            $g = [];
            foreach ($m as $x) {
                foreach ($x['g'] ?? [] as $gg) {
                    if (!in_array($gg, $g, true)) {
                        $g[] = $gg;
                    }
                }
            }
            $groups[] = ['k' => 'c' . $c['id'], 'typ' => 'coll', 't' => $c['t'], 'ot' => '', 'y' => $m[0]['y'], 'th' => $th, 'ar' => $ar,
                's' => mb_substr((string)($c['s'] ?? ''), 0, 900), 'g' => $g, 'n' => count($m), 'nv' => count(array_filter($m, static fn($x) => ($x['v'] ?? 0) > 0)),
                'a' => max(array_map(static fn($x) => (int)($x['a'] ?? 0), $m)), 'r' => null, 'v' => 0, 'o' => 0, 'd' => 0, 'fsk' => null, 'm' => $m];
        }
        if ($groups === []) {
            return $items;
        }
        $rest = array_values(array_filter($items, static fn($x) => !isset($used[(string)$x['k']])));
        return array_merge($rest, $groups);
    }

    private function Entry(array $m): array
    {
        $e = [
            'k'   => (string)$m['ratingKey'],
            'typ' => (string)($m['type'] ?? ''),
            't'   => (string)($m['title'] ?? ''),
            'ot'  => (string)($m['originalTitle'] ?? ''),
            'y'   => (int)($m['year'] ?? 0),
            'd'   => (int)round(($m['duration'] ?? 0) / 60000),
            'fsk' => isset($m['contentRatingAge']) ? (int)$m['contentRatingAge'] : null,
            's'   => mb_substr((string)($m['summary'] ?? ''), 0, 900),
            'th'  => (string)($m['thumb'] ?? ''),
            'ar'  => (string)($m['art'] ?? ''),
            'v'   => (int)($m['viewCount'] ?? 0),
            'o'   => (int)($m['viewOffset'] ?? 0),
            'a'   => (int)($m['addedAt'] ?? 0),
            'r'   => isset($m['audienceRating']) ? round((float)$m['audienceRating'], 1) : null,
            // 2.8.0: genres for the genre filter of the library
            'g'   => array_values(array_filter(array_map(static fn($g) => (string)($g['tag'] ?? ''), (array)($m['Genre'] ?? [])))),
        ];
        if ($e['typ'] === 'show') {
            $e['n'] = (int)($m['leafCount'] ?? 0);
            $e['nv'] = (int)($m['viewedLeafCount'] ?? 0);
            $e['st'] = (int)($m['childCount'] ?? 0);
        } elseif ($e['typ'] === 'episode') {
            $e['se'] = (int)($m['parentIndex'] ?? 0);
            $e['ep'] = (int)($m['index'] ?? 0);
        }
        return $e;
    }

    // ------------------------------------------------------------------ Streaming services (2.10)

    private const STREAM_MAX_AGE = 43200;  // s, lists of the streaming services
    private const TMDB = 'https://api.themoviedb.org/3';
    private const TMDB_IMG = 'https://image.tmdb.org/t/p/';
    private const WIKIDATA = 'https://query.wikidata.org/sparql';
    /** letter in the key => property, name (= name in TV_APPS), names at TMDB, provider IDs if the list is not available */
    private const STREAMS = [
        'n' => ['StreamNetflix', 'Netflix', '/^Netflix\b/i', [8]],
        'd' => ['StreamDisney', 'Disney+', '/^Disney (Plus|\+)/i', [337]],
        'p' => ['StreamPrime', 'Prime Video', '/^Amazon Prime Video( with Ads)?$/i', [9, 119]],
    ];

    /** Key of a streaming library (stnm = Netflix movies, stds = Disney+ series …) or of a title in it (stnm603). */
    private function IsStream(string $k): bool
    {
        return preg_match('/^st[ndp][ms]\d{0,10}$/D', $k) === 1;
    }

    private function ListMaxAge(string $key): int
    {
        return $this->IsStream($key) ? self::STREAM_MAX_AGE : self::LIST_MAX_AGE;
    }

    /** @return list<array{k:string,typ:string,titel:string,dienst:string}> */
    private function StreamSections(): array
    {
        $l = [];
        if (trim($this->ReadPropertyString('TMDBKey')) === '') {
            return $l;
        }
        foreach (self::STREAMS as $c => [$prop, $name]) {
            if ($this->ReadPropertyBoolean($prop)) {
                $l[] = ['k' => 'st' . $c . 'm', 'typ' => 'movie', 'titel' => $name . ' ' . $this->Translate('Movies'), 'dienst' => $name];
                $l[] = ['k' => 'st' . $c . 's', 'typ' => 'show', 'titel' => $name . ' ' . $this->Translate('Series'), 'dienst' => $name];
            }
        }
        return $l;
    }

    /** Title of a visible library that is not locked (or unlocked with the PIN). Services switched off are never allowed. */
    private function StreamAllowed(string $k): bool
    {
        $sec = substr($k, 0, 4);
        return strlen($k) > 4 && $this->Visible($sec) && (!$this->Locked($sec) || $this->Unlocked());
    }

    /** Removes cached lists after a change of region, number of titles or key. */
    private function StreamReset(): void
    {
        $sig = md5($this->ReadPropertyString('StreamRegion') . '|' . $this->ReadPropertyInteger('StreamPages') . '|' . $this->ReadPropertyString('TMDBKey'));
        if ($this->ReadAttributeString('StreamSig') === $sig) {
            return;
        }
        foreach (array_merge(glob($this->Dir() . 'list_st*.json') ?: [], glob($this->Dir() . 'tmdb_*.json') ?: []) as $f) {
            @unlink($f);
        }
        $this->WriteAttributeString('StreamSig', $sig);
    }

    private function StreamRegion(): string
    {
        $r = strtoupper(trim($this->ReadPropertyString('StreamRegion')));
        return preg_match('/^[A-Z]{2}$/', $r) ? $r : 'AT';
    }

    /** TMDB request; accepts the API key (v3) and the API read access token. The key never appears in the debug output. */
    private function Tmdb(string $path, array $query = [], ?int &$code = null): ?array
    {
        $key = trim($this->ReadPropertyString('TMDBKey'));
        $head = ['Accept: application/json'];
        if (preg_match('/^[0-9a-f]{32}$/i', $key)) {
            $query['api_key'] = $key;
        } else {
            $head[] = 'Authorization: Bearer ' . preg_replace('/[^A-Za-z0-9._-]/', '', $key);
        }
        [$code, $b] = $this->Http('GET', self::TMDB . $path . '?' . http_build_query($query), '', $head, 8);
        $d = $code === 200 ? json_decode($b, true) : null;
        if (!is_array($d)) {
            $this->SendDebug('TMDB', $path . ' -> HTTP ' . $code, 0);
            return null;
        }
        return $d;
    }

    private function StreamLanguage(): string
    {
        $l = function_exists('IPS_GetSystemLanguage') ? str_replace('_', '-', (string)IPS_GetSystemLanguage()) : '';
        return preg_match('/^[a-z]{2}(-[A-Z]{2})?$/', $l) ? $l : 'de-DE';
    }

    /** Genre names and provider IDs of the region, cached for 7 days. $type: movie or tv */
    private function StreamMeta(string $type): array
    {
        $file = $this->Dir() . 'tmdb_' . $type . '.json';
        $old = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (is_array($old) && time() - filemtime($file) < 7 * 86400) {
            return $old;
        }
        $g = $this->Tmdb('/genre/' . $type . '/list', ['language' => $this->StreamLanguage()]);
        $p = $this->Tmdb('/watch/providers/' . $type, ['watch_region' => $this->StreamRegion()]);
        if ($g === null || $p === null) {
            return is_array($old) ? $old : ['g' => [], 'p' => []];
        }
        $d = ['g' => [], 'p' => []];
        foreach ($g['genres'] ?? [] as $x) {
            $d['g'][(int)$x['id']] = (string)$x['name'];
        }
        foreach ($p['results'] ?? [] as $x) {
            foreach (self::STREAMS as $c => [, , $rx]) {
                if (preg_match($rx, (string)($x['provider_name'] ?? ''))) {
                    $d['p'][$c][] = (int)$x['provider_id'];
                }
            }
        }
        file_put_contents($file, json_encode($d, JSON_UNESCAPED_UNICODE));
        return $d;
    }

    /** The most popular titles of a service in the region; null if TMDB is not reachable. */
    private function StreamItems(string $key, bool $haveOld): ?array
    {
        $tv = $key[3] === 's';
        $type = $tv ? 'tv' : 'movie';
        $meta = $this->StreamMeta($type);
        $ids = $meta['p'][$key[2]] ?? self::STREAMS[$key[2]][3];
        $l = [];
        $pages = max(1, min(50, $this->ReadPropertyInteger('StreamPages')));
        for ($p = 1; $p <= $pages; $p++) {
            $d = $this->Tmdb('/discover/' . $type, ['language' => $this->StreamLanguage(), 'watch_region' => $this->StreamRegion(),
                'with_watch_providers' => implode('|', $ids), 'with_watch_monetization_types' => 'flatrate|ads',
                'include_adult' => 'false', 'sort_by' => 'popularity.desc', 'page' => $p]);
            if ($d === null) {
                if ($p === 1 || $haveOld) {
                    return null;   // Items() keeps the last list
                }
                break;
            }
            foreach ($d['results'] ?? [] as $m) {
                $l[$key . (int)$m['id']] = $this->StreamEntry($key, $m, $meta['g']);   // a title can move to the next page meanwhile
            }
            if ($p >= (int)($d['total_pages'] ?? 0)) {
                break;
            }
        }
        return array_values($l);
    }

    private function StreamEntry(string $key, array $m, array $genres): array
    {
        $img = static fn($p) => is_string($p) && preg_match('#^/[A-Za-z0-9]+\.(jpg|png)$#D', $p) ? 'tm' . $p : '';
        $date = (string)($m['release_date'] ?? ($m['first_air_date'] ?? ''));
        return [
            'k'   => $key . (int)$m['id'],
            'typ' => $key[3] === 's' ? 'show' : 'movie',
            'sd'  => self::STREAMS[$key[2]][1],
            't'   => (string)($m['title'] ?? ($m['name'] ?? '')),
            'ot'  => (string)($m['original_title'] ?? ($m['original_name'] ?? '')),
            'y'   => (int)substr($date, 0, 4),
            'd'   => 0,
            'fsk' => null,
            's'   => mb_substr((string)($m['overview'] ?? ''), 0, 900),
            'th'  => $img($m['poster_path'] ?? null),
            'ar'  => $img($m['backdrop_path'] ?? null),
            'v'   => 0,
            'o'   => 0,
            'a'   => $date === '' ? 0 : (int)strtotime($date),   // "Newest" = release date
            'r'   => ($m['vote_count'] ?? 0) > 0 ? round((float)($m['vote_average'] ?? 0), 1) : null,
            'g'   => array_values(array_filter(array_map(static fn($g) => (string)($genres[$g] ?? ''), (array)($m['genre_ids'] ?? [])))),
        ];
    }

    /** Details of a title for the detail window. */
    private function StreamInfo(string $k): array
    {
        $tv = $k[3] === 's';
        $m = $this->Tmdb(($tv ? '/tv/' : '/movie/') . substr($k, 4), ['language' => $this->StreamLanguage(),
            'append_to_response' => $tv ? 'credits,content_ratings' : 'credits,release_dates']);
        if ($m === null) {
            return [];
        }
        $fsk = null;
        foreach (($tv ? $m['content_ratings']['results'] ?? [] : $m['release_dates']['results'] ?? []) as $r) {
            if (($r['iso_3166_1'] ?? '') !== 'DE') {
                continue;
            }
            foreach ($tv ? [(string)($r['rating'] ?? '')] : array_column($r['release_dates'] ?? [], 'certification') as $c) {
                if ($fsk === null && preg_match('/^\d{1,2}$/', (string)$c)) {
                    $fsk = (int)$c;
                }
            }
        }
        $names = static fn(array $l, int $n) => array_slice(array_values(array_map(static fn($x) => (string)($x['name'] ?? ''), $l)), 0, $n);
        $id = $this->StreamTitleID($k);
        return [
            'genre' => $names($m['genres'] ?? [], 4),
            'director' => $tv ? $names($m['created_by'] ?? [], 2) : $names(array_filter($m['credits']['crew'] ?? [], static fn($x) => ($x['job'] ?? '') === 'Director'), 2),
            'cast' => $names($m['credits']['cast'] ?? [], 6), 'tagline' => (string)($m['tagline'] ?? ''), 'res' => '', 'audio' => '', 'ch' => 0,
            'd' => (int)($m['runtime'] ?? 0), 'fsk' => $fsk, 'st' => (int)($m['number_of_seasons'] ?? 0), 'n' => (int)($m['number_of_episodes'] ?? 0),
            'direct' => $id !== '',
        ];
    }

    /**
     * Netflix title ID from Wikidata ('' if unknown or not usable). Only for LG built in and only with the option switched on:
     * Prime Video needs an internal ID that is not public, for Disney+ no working format is known – there only the app is opened.
     */
    private function StreamTitleID(string $k): string
    {
        if ($k[2] !== 'n' || !$this->ReadPropertyBoolean('StreamDirect') || $this->ReadPropertyInteger('PowerMode') !== 5) {
            return '';
        }
        $file = $this->Dir() . 'tmdb_ids.json';
        $ids = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        $ids = is_array($ids) ? $ids : [];
        if (isset($ids[$k]) && time() - (int)$ids[$k][1] < 30 * 86400) {
            return (string)$ids[$k][0];
        }
        $q = 'SELECT ?n WHERE { ?i wdt:' . ($k[3] === 's' ? 'P4983' : 'P4947') . ' "' . (int)substr($k, 4) . '"; wdt:P1874 ?n } LIMIT 1';
        [$c, $b] = $this->Http('GET', self::WIKIDATA . '?' . http_build_query(['query' => $q, 'format' => 'json']), '',
            ['Accept: application/sparql-results+json', 'User-Agent: IPSymcon-PlexMediathek/2.10'], 6);
        $d = $c === 200 ? json_decode($b, true) : null;
        if (!is_array($d)) {
            $this->SendDebug('Wikidata', 'HTTP ' . $c, 0);
            return '';
        }
        $id = (string)($d['results']['bindings'][0]['n']['value'] ?? '');
        $id = ctype_digit($id) ? $id : '';
        $ids[$k] = [$id, time()];
        file_put_contents($file, json_encode($ids), LOCK_EX);
        return $id;
    }

    /** Opens the app of the service on the TV (switches the TV on first), Netflix on LG optionally with the title. */
    private function StreamPlay(string $k): bool
    {
        $name = self::STREAMS[$k[2]][1];
        $mode = $this->ReadPropertyInteger('PowerMode');
        $app = self::TV_APPS[$mode][$name] ?? '';
        if (strlen($k) < 5 || !in_array(substr($k, 0, 4), array_column($this->StreamSections(), 'k'), true)) {
            return false;
        }
        if ($app === '') {
            $this->State(sprintf($this->Translate('%s needs the built-in TV control (LG, Samsung, Sony, Roku, Fire TV)'), $name), false);
            return false;
        }
        $id = $this->StreamTitleID($k);
        $this->State(sprintf($this->Translate('Opening %s …'), $name), true);
        $ok = $this->StreamLaunch($app, $id);
        if (!$ok) {
            $this->State(sprintf($this->Translate('Switching on TV … (%s)'), $name), true);
            $wait = max(10, $this->ReadPropertyInteger('WaitTime'));
            for ($i = 0; $i < $wait && !$ok; $i += 3) {
                if ($i % 9 === 0) {
                    $this->TVWake();
                }
                sleep(3);
                $ok = $this->StreamLaunch($app, $id);
            }
        }
        if (!$ok) {
            $text = sprintf($this->Translate('%s could not be opened (TV off or app not installed)'), $name);
            $this->State($text, false);
            $this->Message($text);
            return false;
        }
        $this->SonosTV();
        $this->State(sprintf($this->Translate('%s opened on TV'), $name), false);
        return true;
    }

    private function StreamLaunch(string $app, string $titleID): bool
    {
        if ($titleID === '') {
            return $this->RemoteApp($app);
        }
        $r = $this->LGCall('ssap://system.launcher/launch', ['id' => $app, 'contentId' => 'm=https://www.netflix.com/watch/' . $titleID]);
        return $r !== null && ($r['returnValue'] ?? true) !== false;
    }

    /** Form button: checks the TMDB key and shows the number of titles per service. */
    public function TestStreaming(): string
    {
        if (trim($this->ReadPropertyString('TMDBKey')) === '') {
            return $this->Translate('Please enter the TMDB API key and apply.');
        }
        $code = 0;
        if ($this->Tmdb('/configuration', [], $code) === null) {
            return $code === 401 ? $this->Translate('TMDB: API key wrong.') : sprintf($this->Translate('TMDB not reachable (HTTP %d).'), $code);
        }
        $lines = [$this->Translate('TMDB: connection ok.')];
        foreach ($this->StreamSections() as $s) {
            $type = $s['typ'] === 'show' ? 'tv' : 'movie';
            $ids = $this->StreamMeta($type)['p'][$s['k'][2]] ?? self::STREAMS[$s['k'][2]][3];
            $d = $this->Tmdb('/discover/' . $type, ['watch_region' => $this->StreamRegion(), 'with_watch_providers' => implode('|', $ids),
                'with_watch_monetization_types' => 'flatrate|ads', 'include_adult' => 'false']);
            $lines[] = '  ' . $s['titel'] . ': ' . ($d === null ? '?' : (string)(int)($d['total_results'] ?? 0)) . ' ' . $this->Translate('titles') . ' (' . $this->StreamRegion() . ')';
        }
        if (count($lines) === 1) {
            $lines[] = $this->Translate('No streaming service is switched on.');
        }
        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------ Covers

    /**
     * Cache folder of this instance (<kernel>/plexmediathek/<InstanceID>/): covers and library lists, so that the tile
     * loads fast and does not load the media server on every view. Only this folder is written; it is removed in Destroy().
     */
    private function Dir(): string
    {
        $d = IPS_GetKernelDir() . 'plexmediathek' . DIRECTORY_SEPARATOR . $this->InstanceID . DIRECTORY_SEPARATOR;
        if (!is_dir($d)) {
            @mkdir($d, 0755, true);
        }
        return $d;
    }

    private function Cover(string $path, bool $large): string
    {
        $jf = preg_match('#^jf/([0-9a-f]{32})/(Primary|Backdrop)/([0-9a-f]+)$#', $path, $jm) === 1;
        $tm = preg_match('#^tm/[A-Za-z0-9]+\.(jpg|png)$#D', $path) === 1 && $this->StreamSections() !== [];
        if (!$jf && !$tm && !preg_match('#^/library/metadata/\d+/(thumb|art)/\d+$#', $path)) {
            return '';
        }
        $file = $this->Dir() . ($large ? 'g_' : 'c_') . md5($path) . '.jpg';
        if (is_file($file)) {
            if ($large) {
                @touch($file);
            }
            return $file;
        }
        if ($tm) {
            [$c, $b] = $this->Http('GET', self::TMDB_IMG . ($large ? 'w1280/' : 'w342/') . substr($path, 3), '', [], 15);
        } elseif ($jf) {
            [$c, $b] = $this->JfReq('/Items/' . $jm[1] . '/Images/' . $jm[2] . '?tag=' . $jm[3] . '&quality=85&'
                . ($large ? 'maxWidth=1280&maxHeight=720' : 'fillWidth=240&fillHeight=360'), 'GET', 15);
        } else {
            $size = $large ? 'width=1280&height=720' : 'width=240&height=360';
            [$c, $b] = $this->Plex('/photo/:/transcode?' . $size . '&minSize=1&upscale=1&url=' . rawurlencode($path), 'GET', false, 15);
        }
        if ($c !== 200 || strlen($b) < 100) {
            return '';
        }
        file_put_contents($file . '.tmp', $b);
        rename($file . '.tmp', $file);
        return $file;
    }

    private function ScheduleCovers(): void
    {
        $hour = $this->ReadPropertyInteger('CoverHour');
        if ($hour < 0 || $hour > 23) {
            $this->SetTimerInterval('Covers', 0);
            return;
        }
        $next = mktime($hour, 15, 0);
        if ($next <= time() + 60) {
            $next = strtotime('+1 day', $next);
        }
        $this->SetTimerInterval('Covers', ($next - time()) * 1000);
    }

    // ------------------------------------------------------------------ PIN

    private function CheckPin(string $code): array
    {
        $d = json_decode($this->ReadAttributeString('Pins'), true) ?: [];
        $d += ['tok' => [], 'fail' => 0, 'until' => 0];
        if ($d['until'] > time()) {
            return ['ok' => false, 'msg' => sprintf($this->Translate('Too many wrong attempts – please wait %d min'), (int)ceil(($d['until'] - time()) / 60))];
        }
        $pin = $this->ReadPropertyString('PIN');
        if (preg_match('/^\d{4}$/', $pin) && hash_equals($pin, $code)) {
            $token = bin2hex(random_bytes(16));
            $d['tok'] = array_filter($d['tok'], static fn($t) => $t > time());
            $d['tok'][$token] = time() + max(1, $this->ReadPropertyInteger('PinValidity')) * 3600;
            $d['fail'] = 0;
            $this->WriteAttributeString('Pins', (string)json_encode($d));
            return ['ok' => true, 't' => $token];
        }
        $d['fail']++;
        if ($d['fail'] >= 5) {
            $d['until'] = time() + 300;
            $d['fail'] = 0;
            $this->LogMessage('5 wrong PIN entries – locked for 5 min', KL_WARNING);
        }
        $this->WriteAttributeString('Pins', (string)json_encode($d));
        return ['ok' => false, 'msg' => $this->Translate('Wrong code')];
    }

    /** 2.6.1: true while any PIN release (token) of the library page is still valid. */
    private function AnyUnlocked(): bool
    {
        $d = json_decode($this->ReadAttributeString('Pins'), true) ?: [];
        foreach ($d['tok'] ?? [] as $exp) {
            if ((int)$exp > time()) {
                return true;
            }
        }
        return false;
    }

    private function Unlocked(): bool
    {
        $t = (string)($_GET['t'] ?? '');
        if (strlen($t) < 16) {
            return false;
        }
        $d = json_decode($this->ReadAttributeString('Pins'), true) ?: [];
        return isset($d['tok'][$t]) && $d['tok'][$t] > time();
    }

    // ------------------------------------------------------------------ Announcements and messages

    /** Title playing on the selected player ('' if nothing). */
    private function NowPlaying(): string
    {
        $text = $this->NowPlayingText();
        if ($text === '' && $this->AltOn()) {
            $this->UseServer(1);
            $text = $this->NowPlayingText();
            $this->UseServer(0);
        }
        return $text;
    }

    private function NowPlayingText(): string
    {
        // 2.6.1: while a PIN release is active anywhere, TV tile / remote / status show the real title (history stays protected)
        $this->showLocked = $this->AnyUnlocked();
        try {
            return $this->NowPlayingTextInner();
        } finally {
            $this->showLocked = false;
        }
    }

    private function NowPlayingTextInner(): string
    {
        if ($this->JF()) {
            $i = $this->NowPlayingJellyfin();
            if ($i === null) {
                return '';
            }
            if (!empty($i['locked'])) {
                return $this->Translate('a title from a protected library');
            }
            return $i['sub'] !== '' ? $i['title'] . ', ' . preg_replace('/^S\d+E\d+ · /', '', $i['sub']) : $i['title'];
        }
        $mc = $this->PlexJson('/status/sessions');
        foreach ($mc['Metadata'] ?? [] as $m) {
            if (($m['Player']['machineIdentifier'] ?? '') !== $this->P('PlayerID')) {
                continue;
            }
            if (!$this->showLocked && $this->Locked((string)($m['librarySectionID'] ?? ''))) {
                return $this->Translate('a title from a protected library');
            }
            if (($m['type'] ?? '') === 'episode') {
                return sprintf('%s, %s', $m['grandparentTitle'] ?? '', $m['title'] ?? '');
            }
            return (string)($m['title'] ?? '');
        }
        return '';
    }

    /** Sentence about titles added in the last $hours (visible, not PIN-protected libraries only); '' if none. */
    private function NewTitles(int $hours): string
    {
        if ($this->JF()) {
            // Same shape as Plex "recentlyAdded": newest items of each visible, not protected library
            $mc = ['Metadata' => []];
            foreach ($this->ServerSections() as $s) {
                if ($s['lock']) {
                    continue;
                }
                $r = $this->JfJson('/Users/' . $this->JfUser() . '/Items?ParentId=' . $s['k'] . '&Recursive=true&IncludeItemTypes=Movie,Episode,Video'
                    . '&SortBy=DateCreated&SortOrder=Descending&Limit=100&Fields=DateCreated');
                foreach ($r['Items'] ?? [] as $it) {
                    $mc['Metadata'][] = ['type' => ($it['Type'] ?? '') === 'Episode' ? 'episode' : 'movie', 'title' => (string)($it['Name'] ?? ''),
                        'grandparentTitle' => (string)($it['SeriesName'] ?? ''), 'addedAt' => (int)strtotime((string)($it['DateCreated'] ?? '')),
                        'librarySectionID' => $s['k']];
                }
            }
        } else {
            $mc = $this->PlexJson('/library/recentlyAdded?X-Plex-Container-Start=0&X-Plex-Container-Size=100');
        }
        if ($mc === null) {
            return '';
        }
        $since = time() - $hours * 3600;
        $allowed = [];
        foreach ($this->Sections() as $s) {
            if (!$s['lock']) {
                $allowed[$s['k']] = true;
            }
        }
        $movies = [];
        $shows = [];
        $episodes = 0;
        foreach ($mc['Metadata'] ?? [] as $m) {
            if ((int)($m['addedAt'] ?? 0) < $since || !isset($allowed[(string)($m['librarySectionID'] ?? '')])) {
                continue;
            }
            switch ($m['type'] ?? '') {
                case 'movie':
                    $movies[] = (string)$m['title'];
                    break;
                case 'season':
                    $shows[(string)($m['parentTitle'] ?? '')] = true;
                    $episodes += (int)($m['leafCount'] ?? 0);
                    break;
                case 'episode':
                    $shows[(string)($m['grandparentTitle'] ?? '')] = true;
                    $episodes++;
                    break;
                case 'show':
                    $shows[(string)($m['title'] ?? '')] = true;
                    $episodes += (int)($m['leafCount'] ?? 0);
                    break;
            }
        }
        $movies = array_values(array_unique($movies));
        $shows = array_keys($shows);
        $parts = [];
        if (count($movies) > 0) {
            $parts[] = count($movies) === 1
                ? sprintf($this->Translate('the movie %s'), $movies[0])
                : sprintf($this->Translate('%d movies, including %s'), count($movies), $this->Join(array_slice($movies, 0, 3)));
        }
        if (count($shows) > 0) {
            $names = $this->Join(array_slice($shows, 0, 3));
            if (count($shows) > 3) {
                $names = sprintf($this->Translate('%s and %d more series'), implode(', ', array_slice($shows, 0, 3)), count($shows) - 3);
            }
            $parts[] = sprintf($this->Translate($episodes === 1 ? 'one new episode of %2$s' : '%1$d new episodes of %2$s'), $episodes, $names);
        }
        if (count($parts) === 0) {
            return '';
        }
        return sprintf($this->TS('New in Plex: %s.'), $this->Join($parts));
    }

    /** "A", "A and B", "A, B and C" */
    private function Join(array $list): string
    {
        if (count($list) <= 1) {
            return (string)($list[0] ?? '');
        }
        $last = array_pop($list);
        return implode(', ', $list) . ' ' . $this->Translate('and') . ' ' . $last;
    }

    /** Status (false) or error (true) message into the message list of "Meldungszentrale Visu" – only if enabled and installed. */
    private function Message(string $text, bool $error = true): void
    {
        $list = $this->ReadPropertyInteger('MessageList');
        if (!$this->ReadPropertyBoolean('MessageEnabled') || $list <= 0 || !IPS_InstanceExists($list) || !function_exists('MZ_AddMessage')) {
            return;
        }
        $hours = $this->ReadPropertyInteger('MessageHours');
        try {
            MZ_AddMessage($list, IPS_GetName($this->InstanceID), $text, $this->ReadPropertyInteger($error ? 'ErrorCategory' : 'StatusCategory'),
                $hours > 0 ? time() + $hours * 3600 : 0, true, $this->InstanceID);
        } catch (Throwable $e) {
            $this->SendDebug('Message', $e->getMessage(), 0);
        }
    }

    // ------------------------------------------------------------------ "Now playing" tile

    /** Updates the HTML box variable "Now playing" (timer, when the option is on). */
    public function UpdateNowPlaying(): void
    {
        if (!$this->ReadPropertyBoolean('NowPlayingTile') || @$this->GetIDForIdent('NowPlaying') === false || $this->ReadPropertyBoolean('NowPlayingSwitch')) {
            return;
        }
        $html = $this->NowPlayingHtml();
        if ($this->GetValue('NowPlaying') !== $html) {
            $this->SetValue('NowPlaying', $html);
        }
    }

    private function NowPlayingHtml(): string
    {
        $this->showLocked = $this->AnyUnlocked();   // 2.6.1
        try {
            return $this->NowPlayingHtmlInner();
        } finally {
            $this->showLocked = false;
        }
    }

    private function NowPlayingHtmlInner(): string
    {
        $esc = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // images as hook URLs (small HTML, browser caches the pictures); data URIs only for an extra Jellyfin server without hook
        $srv = 0;
        $mc = $this->JF() ? null : $this->PlexJson('/status/sessions');
        $i = $mc !== null ? $this->NowPlayingPlex($mc, false) : null;
        if ($i === null) {
            $i = $this->NowPlayingJellyfin(false);
            if ($i !== null && empty($i['locked']) && ($i['th'] ?? '') === '') {
                $i = $this->NowPlayingJellyfin(true) ?? $i;
            }
        }
        if ($i === null && $this->AltOn()) {
            // second media server (Plex | Jellyfin switch)
            $this->UseServer(1);
            $m2 = $this->JF() ? null : $this->PlexJson('/status/sessions');
            $i = $this->JF() ? $this->NowPlayingJellyfin(false) : ($m2 !== null ? $this->NowPlayingPlex($m2, false) : null);
            $this->UseServer(0);
            $srv = 1;
        }
        if ($i !== null && empty($i['locked'])) {
            if (($i['th'] ?? '') !== '') {
                $i['poster'] = $this->ImgUrl($i['th'], false, $srv);
            }
            if (($i['ar'] ?? '') !== '') {
                $i['art'] = $this->ImgUrl($i['ar'], true, $srv);
            }
        }
        if ($i === null) {
            return $this->IdleHtml($mc === null && $this->JF() === false ? 'err' : 'idle', '');
        }
        $stateText = ['playing' => '▶ ' . $this->Translate('Playing'), 'paused' => '⏸ ' . $this->Translate('Paused'),
            'buffering' => '⏳ ' . $this->Translate('Loading')][$i['state']] ?? $esc($i['state']);
        if (!empty($i['locked'])) {
            return $this->IdleHtml('lock', $stateText);
        }
        $pos = $i['pos'];
        $dur = $i['dur'];
        $pct = $dur > 0 ? max(0, min(100, (int)round($pos / $dur * 100))) : 0;
        $rest = max(0, $dur - $pos);
        $mode = $this->Translate($i['mode']);
        $direct = $i['mode'] !== 'Transcode';

        $badge = static fn($t, $bg, $fg) => '<span style="font-size:clamp(12px,1vw,15px);padding:4px 11px;border-radius:999px;background:' . $bg . ';color:' . $fg . ';white-space:nowrap;font-weight:600">' . $t . '</span>';
        $badges = ($i['source'] === 'Jellyfin' ? $badge('Jellyfin', '#2b2458', '#cecbf6') : $badge('Plex', '#3d2a06', '#fac775')) . ' '
            . ($direct ? $badge('✓ ' . $esc($mode), '#173a2c', '#9fe1cb') : $badge('⚙ ' . $esc($mode), '#3d2a06', '#fac775')) . ' '
            . $badge($stateText, '#2a3542', '#b4c4d2');
        $line2 = array_filter([$i['year'], $i['genres'], $i['rating'], $dur > 0 ? $this->MinutesText(intdiv($dur + 30, 60)) : '']);
        $summary = trim($i['summary']);
        $end = $i['state'] === 'playing' ? sprintf($this->Translate('Ends at %s'), date('H:i', time() + $rest))
            : sprintf($this->Translate('%s left'), $this->MinutesText(intdiv($rest + 59, 60)));

        // scales with the tile: font sizes use the smaller of width (vw) and height (vh) of the HTML box
        $f = static fn(float $w, float $h, int $min, int $max) => 'clamp(' . $min . 'px,min(' . $w . 'vw,' . $h . 'vh),' . $max . 'px)';
        $chipS = 'font-size:' . $f(1.25, 2.4, 12, 20) . ';padding:' . $f(.45, .9, 4, 9) . ' ' . $f(1, 1.9, 10, 18) . ';border-radius:999px;white-space:nowrap;font-weight:600;display:inline-flex;align-items:center;gap:6px';
        $badge = static fn($t, $bg, $fg) => '<span style="' . $chipS . ';background:' . $bg . ';color:' . $fg . '">' . $t . '</span>';
        $badges = ($i['source'] === 'Jellyfin' ? $badge('Jellyfin', '#2b2458', '#cecbf6') : $badge('Plex', '#3d2a06', '#fac775'))
            . ($direct ? $badge('✓ ' . $esc($mode), '#173a2c', '#9fe1cb') : $badge('⚙ ' . $esc($mode), '#3d2a06', '#fac775'))
            . $badge($stateText, '#ffffff1f', '#e6eef5');
        $img = $i['poster'] !== ''
            ? '<img class="pmn-po" src="' . $i['poster'] . '" style="height:100%;max-height:100%;width:auto;max-width:36%;aspect-ratio:2/3;object-fit:cover;border-radius:' . $f(.9, 1.6, 8, 16) . ';flex:none;box-shadow:0 14px 40px rgba(0,0,0,.6)">'
            : '';
        $bg = $i['art'] !== '' ? 'background-image:linear-gradient(90deg,rgba(12,17,23,.96) 0%,rgba(12,17,23,.86) 40%,rgba(12,17,23,.55) 100%),linear-gradient(0deg,rgba(12,17,23,.9) 0%,rgba(12,17,23,0) 45%),url(\'' . $i['art'] . '\');background-size:cover;background-position:center;'
            : 'background:linear-gradient(135deg,#1b2430,#0c1117);';
        $info = ($i['user'] !== '' ? '<span>👤 ' . $esc($this->UserName($i['user'])) . '</span>' : '') . ($i['audio'] !== '' ? '<span>🔊 ' . $esc($i['audio']) . '</span>' : '')
            . ($i['video'] !== '' ? '<span>🖥 ' . $esc($i['video']) . '</span>' : '');
        $gap = $f(1.2, 2.2, 8, 22);
        // 2.7.1: tall tiles (tablet, aspect up to 3:2) – small poster top left, title/details next to it, summary and progress across the full width, larger fonts
        $tall = '<style>@media (max-aspect-ratio:3/2) and (min-height:360px){'
            . '.pmn-f{display:grid!important;grid-template-columns:auto minmax(0,1fr);grid-template-rows:auto minmax(0,1fr);column-gap:clamp(14px,3.4vw,36px)!important;row-gap:clamp(12px,2.6vh,26px)!important;padding:clamp(14px,3vw,32px)!important}'
            . '.pmn-t{display:contents!important}'
            . '.pmn-po{grid-row:1;grid-column:1;height:clamp(150px,40vh,420px)!important;width:auto!important;max-width:none!important}'
            . '.pmn-h{grid-row:1;grid-column:2;align-self:center;gap:clamp(8px,1.8vh,18px)!important}'
            . '.pmn-r{grid-row:2;grid-column:1/-1}'
            . '.pmn-ti{font-size:clamp(26px,6.4vw,64px)!important;-webkit-line-clamp:3!important}'
            . '.pmn-c>span{font-size:clamp(13px,2.1vw,22px)!important}'
            . '.pmn-su{font-size:clamp(17px,3.2vw,30px)!important}'
            . '.pmn-m{font-size:clamp(15px,2.7vw,26px)!important}'
            . '.pmn-a{font-size:clamp(14px,2.5vw,24px)!important}'
            . '.pmn-i{font-size:clamp(14px,2.4vw,23px)!important}'
            . '.pmn-s{font-size:clamp(15px,2.6vw,24px)!important;-webkit-line-clamp:6!important}'
            . '.pmn-z{font-size:clamp(15px,2.8vw,26px)!important}'
            . '.pmn-p>div:first-child{height:clamp(8px,1.5vw,14px)!important}'
            . '}</style>';
        // 2.7.3: gear/hook mode – the tile page has scripts (info window, seeking on the time line)
        $hook = $this->ReadPropertyBoolean('NowPlayingSwitch');
        $cast = $this->CastData((string)($i['k'] ?? ''), $srv);
        // 2.7.2: strip „similar movies / series“ across the full width at the bottom (hidden on low tiles)
        $sim = '';
        $simList = $this->SimilarData((string)($i['k'] ?? ''), $srv);
        if ($simList !== []) {
            $pad = $f(1.8, 3.2, 12, 40);
            $cards = '';
            foreach ($simList as $x) {
                $label = $x['t'] . ($x['y'] > 0 ? ' (' . $x['y'] . ')' : '');
                // 2.7.3: tap opens an info window first (play from there), only in the gear/hook mode
                $src = $this->ImgUrl($x['th'], false, $srv);
                $cards .= '<div' . ($srv === 0 && $hook ? ' data-info="' . $esc($x['k']) . '" data-th="' . $src . '"' : '') . ' title="' . $esc($label) . '" style="flex:none;width:calc((100cqh - 22px) * .6667);display:flex;flex-direction:column;gap:6px">'
                    . '<img loading="lazy" alt="" src="' . $src . '" onerror="this.parentNode.remove()" style="display:block;width:100%;height:calc(100cqh - 22px);object-fit:cover;border-radius:' . $f(.6, 1.1, 6, 12) . ';box-shadow:0 8px 20px rgba(0,0,0,.55);background:#ffffff10">'
                    . '<div style="height:16px;line-height:16px;font-size:clamp(11px,1vw,14px);color:#c7d2db;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' . $esc($x['t']) . '</div></div>';
            }
            $sim = '<div class="pmn-sim" style="position:absolute;left:0;right:0;bottom:0;height:var(--sim);box-sizing:border-box;padding:' . $f(.9, 1.6, 8, 18) . ' ' . $pad . ' ' . $f(1, 1.8, 10, 22) . ';display:flex;flex-direction:column;gap:' . $f(.6, 1.1, 6, 12)
                . ';background:linear-gradient(0deg,rgba(8,12,16,.94) 0%,rgba(8,12,16,.72) 100%);border-top:1px solid rgba(255,255,255,.08)">'
                . '<div style="color:#e5a00d;font-weight:700;letter-spacing:.14em;font-size:' . $f(.95, 1.8, 10, 15) . '">' . $esc(mb_strtoupper($this->Translate($i['sub'] !== '' ? 'Similar series' : 'Similar movies'))) . '</div>'
                . '<div class="pmn-sr" style="flex:1;min-height:0;container-type:size;display:flex;gap:' . $f(.9, 1.6, 8, 18) . ';overflow-x:auto;overflow-y:hidden;scrollbar-width:none;-webkit-mask-image:linear-gradient(90deg,#000 90%,transparent);mask-image:linear-gradient(90deg,#000 90%,transparent)">'
                . $cards . '</div></div>';
            $tall .= '<style>.pmn{--sim:clamp(130px,30vh,280px)}.pmn-sr::-webkit-scrollbar{display:none}'
                . '@media (max-height:329px){.pmn{--sim:0px!important}.pmn-sim{display:none!important}}</style>';
        }
        return $tall . '<div class="pmn" style="position:relative;height:100%;min-height:190px;box-sizing:border-box;border-radius:14px;overflow:hidden;font-family:Segoe UI,Arial,sans-serif;color:#eef3f8;' . $bg . '">'
            . '<div class="pmn-f" style="position:absolute;top:0;left:0;right:0;bottom:var(--sim,0px);display:flex;gap:' . $f(2, 3.6, 14, 44) . ';align-items:stretch;padding:' . $f(1.8, 3.2, 12, 40) . ';box-sizing:border-box">' . $img
            . '<div class="pmn-t" style="flex:1;min-width:0;display:flex;flex-direction:column;gap:' . $gap . '">'
            . '<div class="pmn-h" style="display:flex;flex-direction:column;gap:' . $gap . '">'
            . '<div class="pmn-c" style="display:flex;gap:8px;flex-wrap:wrap">' . $badges . '</div>'
            . '<div class="pmn-ti" style="font-size:' . $f(4.2, 7.5, 22, 72) . ';font-weight:700;line-height:1.08;letter-spacing:-.015em;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical">' . $esc($i['title']) . '</div>'
            . ($i['sub'] !== '' ? '<div class="pmn-su" style="font-size:' . $f(1.9, 3.4, 15, 32) . ';color:#e1e8ee;font-weight:600">' . $esc($i['sub']) . '</div>' : '')
            . '<div class="pmn-m" style="font-size:' . $f(1.45, 2.6, 13, 24) . ';color:#c2ced9">' . $esc(implode('  ·  ', $line2)) . '</div>'
            // 2.7.4: leading actors
            . ($cast !== [] ? '<div class="pmn-a" style="font-size:' . $f(1.35, 2.4, 13, 22) . ';color:#d3dde6;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><span style="color:#8fa3b5">' . $esc($this->Translate('Starring')) . '</span> ' . $esc(implode(', ', $cast)) . '</div>' : '')
            . ($info !== '' ? '<div class="pmn-i" style="display:flex;gap:' . $f(1.6, 2.8, 12, 30) . ';flex-wrap:wrap;font-size:' . $f(1.3, 2.3, 12, 21) . ';color:#d3dde6">' . $info . '</div>' : '')
            . '</div>'
            . '<div class="pmn-r" style="flex:1;min-height:0;display:flex;flex-direction:column;gap:' . $gap . '">'
            . ($summary !== '' ? '<div class="pmn-s" style="font-size:' . $f(1.3, 2.4, 13, 21) . ';line-height:1.5;color:#c3ced8;flex:0 1 auto;min-height:0;overflow:hidden;display:-webkit-box;-webkit-line-clamp:5;-webkit-box-orient:vertical">' . $esc($summary) . '</div>' : '')
            // 2.7.3: time line – tap or drag to jump (gear/hook mode, main server)
            . '<div class="pmn-p" style="margin-top:auto"><div' . ($hook && $srv === 0 && $dur > 0 ? ' class="pmn-bar" data-dur="' . $dur . '"' : '') . ' style="height:' . $f(.9, 1.6, 8, 16) . ';border-radius:99px;background:rgba(255,255,255,.16)"><div style="width:' . $pct . '%;height:100%;border-radius:99px;background:linear-gradient(90deg,#e5a00d,#f7c75a)"></div></div>'
            . '<div class="pmn-z" style="display:flex;justify-content:space-between;align-items:baseline;gap:12px;margin-top:' . $f(.6, 1.1, 5, 12) . ';font-size:' . $f(1.4, 2.5, 13, 24) . ';color:#c2ced9"><span class="pmn-ck">' . $this->Clock($pos) . ' / ' . $this->Clock($dur) . '</span>'
            . '<span style="color:#fff;font-weight:700;font-size:1.15em">' . $esc($end) . '</span></div></div>'
            . '</div></div></div>' . $sim . '</div>';
    }

    /** 2.7.4: leading actors (max. 4) of the title playing, cached per title (Plex /library/metadata, Jellyfin People). @return string[] */
    private function CastData(string $key, int $srv): array
    {
        if (!preg_match('/^[0-9a-f]{1,40}$/i', $key)) {
            return [];
        }
        $c = json_decode($this->GetBuffer('Cast'), true);
        if (is_array($c) && ($c['id'] ?? '') === $srv . '|' . $key && ($c['t'] ?? 0) > time() - 6 * 3600) {
            return $c['l'];
        }
        $this->UseServer($srv);
        try {
            if ($this->JF()) {
                $m = $this->JfJson('/Users/' . $this->JfUser() . '/Items/' . $key);
                $l = array_values(array_map(static fn($p) => (string)$p['Name'], array_filter($m['People'] ?? [], static fn($p) => ($p['Type'] ?? '') === 'Actor')));
            } else {
                $m = $this->PlexJson('/library/metadata/' . $key)['Metadata'][0] ?? [];
                $l = array_map(static fn($x) => (string)($x['tag'] ?? ''), $m['Role'] ?? []);
            }
        } finally {
            $this->UseServer(0);
        }
        $l = array_slice(array_values(array_filter($l, static fn($n) => $n !== '')), 0, 4);
        $this->SetBuffer('Cast', (string)json_encode(['id' => $srv . '|' . $key, 't' => time(), 'l' => $l], JSON_UNESCAPED_UNICODE));
        return $l;
    }

    /**
     * 2.7.2: similar titles of the library for the strip below „Now playing“ (Plex /similar, else /related; Jellyfin /Similar).
     * Titles of PIN libraries are left out. Cached per title for 6 h, so the tile refresh does not ask the server every time.
     * @return array<int,array{k:string,t:string,y:int,th:string}>
     */
    private function SimilarData(string $key, int $srv): array
    {
        if (!preg_match('/^[0-9a-f]{1,40}$/i', $key)) {
            return [];
        }
        $id = $srv . '|' . $key . '|' . ($this->showLocked ? 1 : 0);
        $c = json_decode($this->GetBuffer('Similar'), true);
        if (is_array($c) && ($c['id'] ?? '') === $id && ($c['t'] ?? 0) > time() - ($c['l'] === [] ? 900 : 6 * 3600)) {
            return $c['l'];
        }
        $this->UseServer($srv);
        $l = [];
        $seen = [$key => true];
        try {
            if ($this->JF()) {
                $locks = array_filter($this->Sections(true), static fn($s) => $s['lock']);
                $mc = $this->JfJson('/Items/' . $key . '/Similar?userId=' . $this->JfUser() . '&limit=24&fields=ProductionYear');
                foreach ($mc['Items'] ?? [] as $it) {
                    $k = (string)($it['Id'] ?? '');
                    $tag = (string)($it['ImageTags']['Primary'] ?? '');
                    if (!preg_match('/^[0-9a-f]{32}$/', $k) || !preg_match('/^[0-9a-f]+$/', $tag) || isset($seen[$k])) {
                        continue;
                    }
                    if ($locks !== [] && !$this->showLocked && $this->Locked($this->JfLibrary($k))) {
                        continue;
                    }
                    $seen[$k] = true;
                    $l[] = ['k' => $k, 't' => (string)($it['Name'] ?? ''), 'y' => (int)($it['ProductionYear'] ?? 0), 'th' => 'jf/' . $k . '/Primary/' . $tag];
                    if (count($l) >= 16) {
                        break;
                    }
                }
            } else {
                $mc = $this->PlexJson('/library/metadata/' . $key . '/similar?count=24');
                $sec = (string)($mc['librarySectionID'] ?? '');
                $items = $mc['Metadata'] ?? [];
                if ($items === []) {
                    // newer servers: „More like this“ hubs
                    $rel = $this->PlexJson('/library/metadata/' . $key . '/related?count=24');
                    $sec = $sec !== '' ? $sec : (string)($rel['librarySectionID'] ?? '');
                    foreach ($rel['Hub'] ?? [] as $hub) {
                        foreach ($hub['Metadata'] ?? [] as $m) {
                            $items[] = $m;
                        }
                    }
                }
                foreach ($items as $m) {
                    $k = (string)($m['ratingKey'] ?? '');
                    $th = (string)($m['thumb'] ?? '');
                    if (!in_array($m['type'] ?? '', ['movie', 'show'], true) || !ctype_digit($k) || isset($seen[$k]) || !preg_match('#^/library/metadata/\d+/thumb/\d+$#', $th)) {
                        continue;
                    }
                    if (!$this->showLocked && $this->Locked((string)($m['librarySectionID'] ?? $sec))) {
                        continue;
                    }
                    $seen[$k] = true;
                    $l[] = ['k' => $k, 't' => (string)($m['title'] ?? ''), 'y' => (int)($m['year'] ?? 0), 'th' => $th];
                    if (count($l) >= 16) {
                        break;
                    }
                }
            }
        } finally {
            $this->UseServer(0);
        }
        $this->SetBuffer('Similar', (string)json_encode(['id' => $id, 't' => time(), 'l' => $l], JSON_UNESCAPED_UNICODE));
        return $l;
    }

    // ------------------------------------------------------------------ History and kids' screen time (2.0)

    /** Timer: records what plays on the TV (titles of Plex / Jellyfin, other TV apps) and updates history and screen time. */
    public function UpdateHistory(): void
    {
        if (!$this->ReadPropertyBoolean('HistoryEnabled')) {
            return;
        }
        $list = json_decode($this->ReadAttributeString('HistoryData'), true);
        $list = is_array($list) ? $list : [];
        $now = time();
        $changed = false;
        $entry = $this->HistoryCurrent();
        if ($entry !== null) {
            $new = $list === [] || ($list[0]['titel'] ?? '') !== $entry['titel'] || $now - (int)($list[0]['zuletzt'] ?? 0) > 6 * 3600;
            if ($new) {
                array_unshift($list, ['start' => $now, 'zuletzt' => $now] + $entry);
                $list = array_slice($list, 0, max(10, min(200, $this->ReadPropertyInteger('HistoryMax'))));
            } else {
                $list[0]['zuletzt'] = $now;
                foreach (['sprache', 'video', 'modus', 'quelle', 'bild', 'typ', 'benutzer'] as $k) {
                    if (($entry[$k] ?? '') !== '') {
                        $list[0][$k] = $entry[$k];
                    }
                }
            }
            $changed = true;
        }
        // missing covers of older entries: at most one search per run
        foreach ($list as $i => $e) {
            if (($e['quelle'] ?? '') === 'App' || !empty($e['bild']) || !empty($e['bildVersucht'])) {
                continue;
            }
            $list[$i]['bild'] = $this->HistoryCover((string)($e['titel'] ?? ''));
            $list[$i]['bildVersucht'] = $now;
            $changed = true;
            break;
        }
        if ($changed) {
            $this->WriteAttributeString('HistoryData', (string)json_encode($list, JSON_UNESCAPED_UNICODE));
        }
        // kids' screen time per day (split at midnight), 60 days kept – the larger value of a day wins
        $days = json_decode($this->ReadAttributeString('KidsDays'), true);
        $days = is_array($days) ? $days : [];
        $calc = [];
        foreach ($list as $e) {
            if (($e['quelle'] ?? '') === 'App' || !$this->IsKid((string)($e['benutzer'] ?? ''))) {
                continue;
            }
            $from = (int)$e['start'];
            $to = max($from, (int)($e['zuletzt'] ?? $from));
            [$name] = $this->TitleParts((string)($e['titel'] ?? ''));
            for ($t0 = strtotime('today', $from); $t0 <= $to; $t0 = strtotime('+1 day', $t0)) {
                $d = date('Y-m-d', $t0);
                $calc[$d]['s'] = ($calc[$d]['s'] ?? 0) + max(0, min($to, strtotime('+1 day', $t0)) - max($from, $t0));
                if ($name !== '' && !in_array($name, $calc[$d]['t'] ?? [], true)) {
                    $calc[$d]['t'][] = $name;
                }
            }
        }
        $merged = $days;
        foreach ($calc as $d => $w) {
            $m = intdiv((int)$w['s'], 60);
            if ($m >= (int)($merged[$d]['m'] ?? -1)) {
                $merged[$d] = ['m' => $m, 't' => array_slice(array_reverse($w['t'] ?? []), 0, 8)];
            }
        }
        krsort($merged);
        $merged = array_slice($merged, 0, 60, true);
        if ($merged !== $days) {
            $this->WriteAttributeString('KidsDays', (string)json_encode($merged, JSON_UNESCAPED_UNICODE));
        }
        $today = intdiv((int)($calc[date('Y-m-d')]['s'] ?? 0), 60);
        $merged[date('Y-m-d')]['m'] = $today;
        if (@$this->GetIDForIdent('KidsToday') !== false && $this->GetValue('KidsToday') !== $today) {
            $this->SetValue('KidsToday', $today);
        }
        $limit = $this->ReadPropertyInteger('KidsLimit');
        if ($limit > 0 && $today >= $limit && $this->ReadAttributeString('KidsNotified') !== date('Y-m-d')) {
            $this->WriteAttributeString('KidsNotified', date('Y-m-d'));
            $text = sprintf($this->Translate('The kids have already watched %s of TV today.'), $this->MinutesText($today));
            $this->Message($text, false);
            $this->LogMessage($text, KL_NOTIFY);
            $script = $this->ReadPropertyInteger('KidsScript');
            if ($script > 0 && IPS_ScriptExists($script)) {
                IPS_RunScriptEx($script, ['INSTANCE' => $this->InstanceID, 'ACTION' => 'KidsLimit', 'MINUTES' => $today, 'TEXT' => $text]);
            }
        }
        $html = $this->HistoryHtml($list, $today, $now, $merged);
        if (@$this->GetIDForIdent('History') !== false && $this->GetValue('History') !== $html) {
            $this->SetValue('History', $html);
        }
    }

    /** Imports the history (list) or the kids' days (object by date) of the script „Plex LG“ from a string variable. */
    public function ImportHistory(int $VariableID): string
    {
        if ($VariableID <= 0 || !IPS_VariableExists($VariableID) || IPS_GetVariable($VariableID)['VariableType'] !== VARIABLETYPE_STRING) {
            return $this->Translate('Please select a string variable.');
        }
        $d = json_decode((string)GetValueString($VariableID), true);
        if (!is_array($d) || $d === []) {
            return $this->Translate('The variable contains no history.');
        }
        if ($d === array_values($d) && isset($d[0]['start'], $d[0]['titel'])) {
            $own = json_decode($this->ReadAttributeString('HistoryData'), true) ?: [];
            $all = array_merge($own, array_values(array_filter($d, static fn($e) => is_array($e) && isset($e['start'], $e['titel']))));
            $seen = [];
            $all = array_values(array_filter($all, static function ($e) use (&$seen) {
                $k = $e['start'] . '|' . $e['titel'];
                if (isset($seen[$k])) {
                    return false;
                }
                $seen[$k] = true;
                return true;
            }));
            usort($all, static fn($a, $b) => (int)$b['start'] <=> (int)$a['start']);
            $all = array_slice($all, 0, max(10, min(200, $this->ReadPropertyInteger('HistoryMax'))));
            $this->WriteAttributeString('HistoryData', (string)json_encode($all, JSON_UNESCAPED_UNICODE));
            $this->UpdateHistory();
            return sprintf($this->Translate('%d entries imported.'), count($all));
        }
        if ($d !== array_values($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)array_key_first($d))) {
            $own = json_decode($this->ReadAttributeString('KidsDays'), true) ?: [];
            foreach ($d as $day => $w) {
                if (is_array($w) && (int)($w['m'] ?? 0) >= (int)($own[$day]['m'] ?? -1)) {
                    $own[$day] = ['m' => (int)($w['m'] ?? 0), 't' => array_values((array)($w['t'] ?? []))];
                }
            }
            krsort($own);
            $this->WriteAttributeString('KidsDays', (string)json_encode(array_slice($own, 0, 60, true), JSON_UNESCAPED_UNICODE));
            $this->UpdateHistory();
            return sprintf($this->Translate('%d days of screen time imported.'), count($d));
        }
        return $this->Translate('The variable contains no history.');
    }

    /** Current entry for the history: title on the player (main / second server) or app on the TV; null = nothing. */
    private function HistoryCurrent(): ?array
    {
        foreach ([0, 1] as $srv) {
            if ($srv === 1 && !$this->AltOn()) {
                break;
            }
            $this->UseServer($srv);
            if ($this->JF()) {
                $i = $this->NowPlayingJellyfin(false);
            } else {
                $mc = $this->PlexJson('/status/sessions');
                $i = $mc !== null ? $this->NowPlayingPlex($mc, false) : null;
            }
            $this->UseServer(0);
            if ($i === null || !in_array($i['state'] ?? '', ['playing', 'buffering'], true)) {
                continue;
            }
            if (!empty($i['locked'])) {
                return ['titel' => $this->Translate('A title from a protected library'), 'benutzer' => '', 'sprache' => '', 'video' => '', 'modus' => '',
                    'quelle' => $i['source'] ?? $this->Srv(), 'bild' => '', 'typ' => 'locked'];
            }
            $titel = $i['title'];
            if ($i['sub'] !== '' && preg_match('/^(S\d+E\d+) · (.*)$/u', $i['sub'], $m)) {
                $titel .= ' – ' . $m[1] . ' – ' . $m[2];
                $typ = 'episode';
            } else {
                $titel .= $i['year'] !== '' ? ' (' . $i['year'] . ')' : '';
                $typ = 'movie';
            }
            return ['titel' => $titel, 'benutzer' => $i['user'], 'sprache' => $i['audio'], 'video' => $i['video'], 'modus' => $i['mode'],
                'quelle' => $i['source'], 'bild' => ($i['th'] ?? '') !== '' ? $srv . '|' . $i['th'] : '', 'typ' => $typ];
        }
        $app = $this->ReadPropertyBoolean('HistoryApps') ? $this->TVApp() : '';
        return $app !== '' ? ['titel' => $app, 'benutzer' => '', 'sprache' => '', 'video' => '', 'modus' => 'App', 'quelle' => 'App', 'bild' => '', 'typ' => 'app'] : null;
    }

    /** App in the foreground of an LG TV (built-in control or LG webOS module), '' = none / TV off / home screen. Checked at most every 60 s. */
    private function TVApp(): string
    {
        $mode = $this->ReadPropertyInteger('PowerMode');
        if (!in_array($mode, [1, 5, 9], true) || $this->PowerState() === false) {
            return '';
        }
        $c = json_decode($this->GetBuffer('TVApp'), true);
        if (is_array($c) && ($c['t'] ?? 0) > time() - 55) {
            return (string)($c['a'] ?? '');
        }
        $id = '';
        if ($this->TVVarsOn()) {
            // the TV timer already asks the TV – no second connection
            $id = $this->GetValue('TVPower') ? $this->GetBuffer('TVAppId') : '';
        } elseif ($mode === 9) {
            $id = $this->AdbAwake() === true ? $this->AdbForegroundApp() : '';
        } elseif ($mode === 5) {
            $s = $this->LGConnect(2);
            if ($s !== null) {
                if ($this->LGRegister($s, 0)) {
                    $id = (string)($this->LGRequest($s, 'ssap://com.webos.applicationManager/getForegroundAppInfo')['appId'] ?? '');
                }
                fclose($s);
            }
        } else {
            $webos = $this->ReadPropertyInteger('WebOSInstance');
            foreach ($webos > 0 && IPS_InstanceExists($webos) ? IPS_GetChildrenIDs($webos) : [] as $child) {
                $o = IPS_GetObject($child);
                if ($o['ObjectType'] === OBJECTTYPE_VARIABLE && IPS_GetVariable($child)['VariableType'] === VARIABLETYPE_STRING
                    && preg_match('/app/i', $o['ObjectIdent'] . ' ' . $o['ObjectName'])) {
                    $id = trim((string)GetValue($child));
                    break;
                }
            }
        }
        $name = $this->AppTitle($id);
        // Plex / Jellyfin app without a session (menu) is not recorded
        if (in_array($name, ['Plex', 'Jellyfin'], true)) {
            $name = '';
        }
        $this->SetBuffer('TVApp', (string)json_encode(['t' => time(), 'a' => $name]));
        return $name;
    }

    /** Cover of an older history entry from the libraries: "s|path" or '' */
    private function HistoryCover(string $titel): string
    {
        [$name, $year, $ep] = $this->TitleParts($titel);
        if ($name === '') {
            return '';
        }
        $norm = static fn($s) => mb_strtolower(trim((string)$s), 'UTF-8');
        foreach ([0, 1] as $srv) {
            if ($srv === 1 && !$this->AltOn()) {
                break;
            }
            $this->UseServer($srv);
            $found = '';
            if ($this->JF()) {
                $j = $this->JfJson('/Items?Recursive=true&Limit=10&Fields=ProductionYear&IncludeItemTypes=' . ($ep !== '' ? 'Series' : 'Movie,Series')
                    . '&searchTerm=' . rawurlencode($name), 3);
                foreach ($j['Items'] ?? [] as $it) {
                    if ($norm($it['Name'] ?? '') === $norm($name) && ($year === '' || (string)($it['ProductionYear'] ?? '') === $year)
                        && !empty($it['ImageTags']['Primary']) && preg_match('/^[0-9a-f]{32}$/', (string)($it['Id'] ?? ''))) {
                        $found = 'jf/' . $it['Id'] . '/Primary/' . $it['ImageTags']['Primary'];
                        break;
                    }
                }
            } else {
                $mc = $this->PlexJson('/search?query=' . rawurlencode($name), 3);
                foreach ($mc['Metadata'] ?? [] as $m) {
                    $ok = $ep !== '' ? (($m['type'] ?? '') === 'show' && $norm($m['title'] ?? '') === $norm($name))
                        : (in_array($m['type'] ?? '', ['movie', 'show'], true) && $norm($m['title'] ?? '') === $norm($name) && ($year === '' || (string)($m['year'] ?? '') === $year));
                    if ($ok && preg_match('#^/library/metadata/\d+/thumb/\d+$#', (string)($m['thumb'] ?? ''))) {
                        $found = (string)$m['thumb'];
                        break;
                    }
                }
            }
            $this->UseServer(0);
            if ($found !== '') {
                return $srv . '|' . $found;
            }
        }
        return '';
    }

    /** [name, year, episode „S01E02 · title“] of a history title */
    private function TitleParts(string $t): array
    {
        if (preg_match('/^(.*?) – (S\d+E\d+) – (.*)$/u', $t, $m)) {
            return [$m[1], '', $m[2] . ' · ' . $m[3]];
        }
        if (preg_match('/^(.*) \((\d{4})\)$/u', $t, $m)) {
            return [$m[1], $m[2], ''];
        }
        return [$t, '', ''];
    }

    /** Display name of a user (aliases „login=Name“) */
    private function UserName(string $user): string
    {
        foreach (preg_split('/[,;\n]+/', $this->ReadPropertyString('UserAliases')) ?: [] as $pair) {
            $p = array_map('trim', explode('=', $pair, 2));
            if (count($p) === 2 && $p[0] !== '' && strcasecmp($p[0], $user) === 0) {
                return $p[1];
            }
        }
        return $user;
    }

    private function IsKid(string $user): bool
    {
        $name = $this->UserName($user);
        foreach (preg_split('/[,;]+/', $this->ReadPropertyString('KidsUsers')) ?: [] as $k) {
            $k = trim($k);
            if ($k !== '' && (strcasecmp($k, $name) === 0 || strcasecmp($k, $user) === 0)) {
                return true;
            }
        }
        return false;
    }

    private function HistoryDuration(int $sec): string
    {
        $min = intdiv(max(0, $sec), 60);
        return $min >= 60 ? sprintf('%d:%02d h', intdiv($min, 60), $min % 60) : $min . ' min';
    }

    /** History as cards with covers, kids' screen time per day (◀ ▶), TV apps per day as chips. Colours follow the visualisation. */
    private function HistoryHtml(array $list, int $kMin, int $now, array $kDays): string
    {
        $esc = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $wd = array_map(fn($d) => $this->Translate($d), ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']);
        $appColors = ['jellyfin' => '#7b5cd6', 'netflix' => '#c4161c', 'prime' => '#1f8fd6', 'amazon' => '#1f8fd6', 'disney' => '#1c3fa8',
            'youtube' => '#d62a2a', 'live' => '#2f8f6a', 'tv' => '#2f8f6a', 'hdmi' => '#56606b', 'plex' => '#c98a0b'];
        $txt = 'var(--content-color,#e6eef5)';
        $soft = 'color-mix(in srgb,var(--content-color,#e6eef5) 62%,var(--card-color,#1b1f24))';
        $line = 'color-mix(in srgb,var(--content-color,#e6eef5) 12%,var(--card-color,#1b1f24))';
        $area = 'color-mix(in srgb,var(--content-color,#e6eef5) 6%,var(--card-color,#1b1f24))';
        $hook = $this->HookPath();
        $kids = trim($this->ReadPropertyString('KidsUsers')) !== '';
        $limit = $this->ReadPropertyInteger('KidsLimit');
        $css = '<style>'
            . '.vl{font:15px/1.35 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:' . $txt . '}.vl *{box-sizing:border-box}'
            . '.vl .kz{display:flex;align-items:center;gap:16px;padding:12px 14px;border-radius:12px;background:' . $area . ';margin-bottom:6px}'
            . '.vl .kz b{font-size:30px;font-weight:700;line-height:1}.vl .kz small{font-size:14px;color:' . $soft . '}'
            . '.vl .kz button{flex-shrink:0;width:44px;height:44px;border-radius:50%;border:0;cursor:pointer;font-size:18px;background:' . $line . ';color:' . $txt . '}'
            . '.vl .kz button:disabled{opacity:.3;cursor:default}.vl .kt{flex:1;min-width:0}'
            . '.vl .kti{font-size:14px;color:' . $soft . ';margin-top:6px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
            . '.vl .bar{flex:1;height:10px;border-radius:5px;background:' . $line . ';overflow:hidden}.vl .bar i{display:block;height:100%;border-radius:5px}'
            . '.vl .tag{display:flex;justify-content:space-between;align-items:baseline;margin:18px 2px 8px;padding-bottom:4px;border-bottom:1px solid ' . $line . '}'
            . '.vl .tag b{font-size:17px}.vl .tag span{font-size:14px;color:' . $soft . '}'
            . '.vl .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:8px}'
            . '.vl details{border-radius:12px;background:' . $area . '}.vl details[open]{background:' . $line . '}'
            . '.vl summary{list-style:none;cursor:pointer;display:flex;gap:12px;padding:8px;align-items:center}.vl summary::-webkit-details-marker{display:none}'
            . '.vl .cv{position:relative;width:60px;height:90px;flex-shrink:0;border-radius:8px;overflow:hidden;display:flex;align-items:center;justify-content:center;font-size:26px;font-weight:700;color:#fff;box-shadow:0 3px 10px rgba(0,0,0,.45)}'
            . '.vl .cv img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}'
            . '.vl .tx{min-width:0;flex:1;display:flex;flex-direction:column;gap:3px}'
            . '.vl .ti{font-size:17px;font-weight:600;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}.vl .ti em{font-style:normal;font-weight:400;color:' . $soft . '}'
            . '.vl .fo{font-size:14px;color:' . $soft . ';white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.vl .me{font-size:14px;color:' . $soft . '}'
            . '.vl .ch{display:flex;flex-wrap:wrap;gap:5px;margin-top:2px}.vl .c{font-size:14px;line-height:1;padding:4px 8px;border-radius:20px;white-space:nowrap;border:1px solid currentColor}'
            . '.vl .d{padding:2px 12px 10px 84px;font-size:14px;color:' . $soft . '}'
            . '.vl .apps{display:flex;flex-wrap:wrap;gap:6px;margin-top:8px}'
            . '.vl .ap{display:flex;align-items:center;gap:7px;font-size:14px;padding:5px 10px 5px 5px;border-radius:20px;background:' . $area . ';color:' . $soft . '}'
            . '.vl .ap i{width:22px;height:22px;border-radius:6px;display:flex;align-items:center;justify-content:center;color:#fff;font-style:normal;font-weight:700;font-size:13px}'
            . '.vl .lv{color:#80e3ba}.vl .lv:before{content:"";display:inline-block;width:8px;height:8px;border-radius:50%;background:#80e3ba;margin-right:5px;animation:vlp 1.6s infinite}'
            . '@keyframes vlp{50%{opacity:.25}}</style>';
        $html = $css . '<div class="vl">';
        if ($kids) {
            $grenze = $limit > 0 ? $limit : 120;
            $oldest = $kDays !== [] ? min(array_keys($kDays)) : date('Y-m-d');
            $fields = '';
            $n = 0;
            for ($t0 = strtotime('today'); $n < 60 && date('Y-m-d', $t0) >= $oldest; $t0 = strtotime('-1 day', $t0), $n++) {
                $d = date('Y-m-d', $t0);
                $m = $n === 0 ? $kMin : (int)($kDays[$d]['m'] ?? 0);
                $f = $limit > 0 && $m >= $grenze ? '#ff6b6b' : ($limit > 0 && $m >= $grenze * 0.75 ? '#ffd08b' : '#80e3ba');
                $label = $n === 0 ? $this->Translate('today') : ($n === 1 ? $this->Translate('yesterday') : $wd[(int)date('w', $t0)] . ' ' . date('d.m.', $t0));
                $titles = implode(' · ', array_map($esc, (array)($kDays[$d]['t'] ?? [])));
                $fields .= '<div class="kt" data-i="' . $n . '"' . ($n === 0 ? '' : ' style="display:none"') . '>'
                    . '<div style="display:flex;align-items:center;gap:16px"><div style="min-width:150px"><small>' . $esc(sprintf($this->Translate('Kids\' screen time %s'), $label)) . '</small><br>'
                    . '<b style="color:' . $f . '">' . $esc($this->MinutesText($m)) . '</b></div>'
                    . '<div class="bar"><i style="width:' . min(100, (int)round($m / max(1, $grenze) * 100)) . '%;background:' . $f . '"></i></div>'
                    . ($limit > 0 ? '<small>' . $esc(sprintf($this->Translate('limit %s'), $this->MinutesText($limit))) . '</small>' : '') . '</div>'
                    . ($titles !== '' ? '<div class="kti">' . $titles . '</div>' : '') . '</div>';
            }
            $html .= '<div class="kz" id="vlkz"><button id="vlz">◀</button>' . $fields . '<button id="vlv">▶</button></div>'
                . '<script>(function(){var k=document.getElementById("vlkz"),f=k.querySelectorAll(".kt"),z=document.getElementById("vlz"),v=document.getElementById("vlv");'
                . 'var i=0;try{var w=/vlTag=(\d+)/.exec(window.name||"");if(w)i=Math.min(+w[1],f.length-1);}catch(e){}'
                . 'function s(n){i=Math.max(0,Math.min(f.length-1,n));for(var j=0;j<f.length;j++)f[j].style.display=j===i?"":"none";'
                . 'z.disabled=i>=f.length-1;v.disabled=i===0;try{window.name=(window.name||"").replace(/;?vlTag=\d+/,"")+";vlTag="+i;}catch(e){}}'
                . 'z.onclick=function(){s(i+1)};v.onclick=function(){s(i-1)};s(i);})();</script>';
        }
        $groups = [];
        foreach ($list as $i => $e) {
            if ((string)($e['titel'] ?? '') !== '') {
                $groups[date('Y-m-d', (int)$e['start'])][] = $i;
            }
        }
        foreach ($groups as $day => $idx) {
            $s0 = (int)$list[$idx[0]]['start'];
            $label = $day === date('Y-m-d') ? $this->Translate('Today') : ($day === date('Y-m-d', strtotime('-1 day')) ? $this->Translate('Yesterday') : $wd[(int)date('w', $s0)] . ' ' . date('d.m.', $s0));
            $cards = '';
            $apps = '';
            $sum = 0;
            foreach ($idx as $i) {
                $e = $list[$i];
                $t = (string)$e['titel'];
                $mode = (string)($e['modus'] ?? '');
                $src = (string)($e['quelle'] ?? '');
                if ($src === '') {
                    $src = stripos($mode, 'App') === 0 ? 'App' : (stripos($mode, 'Jellyfin') !== false ? 'Jellyfin' : 'Plex');
                }
                if ($t === 'org.jellyfin.webos') {
                    $t = 'Jellyfin';
                }
                $start = (int)$e['start'];
                $end = (int)($e['zuletzt'] ?? $start);
                $live = $i === 0 && $now - $end < 90;
                $time = date('H:i', $start) . ($end - $start >= 60 ? '–' . date('H:i', $end) : '');
                if ($src === 'App') {
                    if ($t === 'com.webos.app.home') {
                        continue;
                    }
                    $col = '#56606b';
                    foreach ($appColors as $k => $c) {
                        if (stripos($t, $k) !== false) {
                            $col = $c;
                            break;
                        }
                    }
                    $apps .= '<span class="ap"><i style="background:' . $col . '">' . $esc(mb_strtoupper(mb_substr($t, 0, 1, 'UTF-8'), 'UTF-8')) . '</i>'
                        . '<span style="color:' . $txt . '">' . $esc($t) . '</span>' . $time . ($live ? ' <span class="lv">' . $esc($this->Translate('now')) . '</span>' : '') . '</span>';
                    continue;
                }
                $sum += max(0, $end - $start);
                [$name, $year, $ep] = $this->TitleParts($t);
                $user = $this->UserName((string)($e['benutzer'] ?? ''));
                $kid = $this->IsKid((string)($e['benutzer'] ?? ''));
                $sc = $src === 'Jellyfin' ? '#9b7cf0' : '#e5a00d';
                $direct = $mode === '' || stripos($mode, 'Direct') === 0;
                $lang = (string)($e['sprache'] ?? '');
                $cover = '';
                if (preg_match('#^([01])\|(/library/metadata/\d+/(?:thumb|art)/\d+|jf/[0-9a-f]{32}/Primary/[0-9a-f]+)$#', (string)($e['bild'] ?? ''), $bm)) {
                    $cover = '<img loading="lazy" alt="" src="' . $esc($hook) . '?' . ($bm[1] === '1' ? 's=1&amp;' : '') . 'a=img&amp;p=' . rawurlencode($bm[2]) . '" onerror="this.remove()">';
                } elseif (preg_match('#^[23]\|(https://(?:upload|thumb)\.wikimedia\.org/[A-Za-z0-9/._%()\-,!~]+|https://image\.tmdb\.org/t/p/w342/[A-Za-z0-9]+\.(?:jpg|png))$#', (string)($e['bild'] ?? ''), $bm)) {
                    $cover = '<img loading="lazy" alt="" referrerpolicy="no-referrer" src="' . $esc($bm[1]) . '" onerror="this.remove()">';
                }
                $cards .= '<details><summary><div class="cv" style="background:linear-gradient(150deg,' . $sc . ',color-mix(in srgb,' . $sc . ' 35%,#000))">'
                    . $esc(mb_strtoupper(mb_substr($name, 0, 1, 'UTF-8'), 'UTF-8')) . $cover . '</div>'
                    . '<div class="tx"><div class="ti">' . $esc($name) . ($year !== '' ? ' <em>' . $year . '</em>' : '') . '</div>'
                    . ($ep !== '' ? '<div class="fo">' . $esc($ep) . '</div>' : '')
                    . '<div class="me">' . $time . ($end - $start >= 60 ? ' · ' . $this->HistoryDuration($end - $start) : '') . '</div><div class="ch">'
                    . ($live ? '<span class="c lv" style="border-color:transparent;padding-left:0">' . $esc($this->Translate('playing')) . '</span>' : '')
                    . ($user !== '' ? '<span class="c" style="color:' . ($kid ? '#7fd3ff' : $txt) . '">' . $esc($user) . '</span>' : '')
                    . '<span class="c" style="color:' . $sc . '">' . $esc($src) . '</span>'
                    . ($direct ? '' : '<span class="c" style="color:#ffd08b">' . $esc($this->Translate('Transcode')) . '</span>')
                    . '</div></div></summary>'
                    . '<div class="d">' . $esc($this->Translate('Audio')) . ': ' . $esc($lang !== '' ? $lang : '–') . ' · ' . $esc($this->Translate('Video')) . ': ' . $esc(($e['video'] ?? '') !== '' ? $e['video'] : '–')
                    . ' · ' . $esc($mode !== '' ? $this->Translate($mode) : 'Direct Play') . '</div></details>';
            }
            $html .= '<div class="tag"><b>' . $esc($label) . '</b><span>' . ($sum >= 60 ? $esc(sprintf($this->Translate('movies/series %s'), $this->HistoryDuration($sum))) : '') . '</span></div>'
                . ($cards !== '' ? '<div class="grid">' . $cards . '</div>' : '') . ($apps !== '' ? '<div class="apps">' . $apps . '</div>' : '');
        }
        if ($groups === []) {
            $html .= '<div style="padding:8px;color:' . $soft . '">' . $esc($this->Translate('Nothing recorded yet.')) . '</div>';
        }
        return $html . '<div style="font-size:14px;color:' . $soft . ';margin-top:14px">' . $esc($this->Translate('Tap a card for audio/video details')) . '</div></div>';
    }

    /** Title playing on the selected player for the banner of the library page (null = nothing). */
    private function NowBanner(): ?array
    {
        $this->showLocked = $this->Unlocked();
        if ($this->JF()) {
            $i = $this->NowPlayingJellyfin(false);
        } else {
            $mc = $this->PlexJson('/status/sessions');
            $i = $mc !== null ? $this->NowPlayingPlex($mc, false) : null;
        }
        $this->showLocked = false;
        if ($i === null) {
            return null;
        }
        if (!empty($i['locked'])) {
            return ['locked' => true, 'state' => $i['state'], 't' => $this->Translate('A title from a protected library')];
        }
        return ['t' => $i['title'], 'sub' => $i['sub'], 'state' => $i['state'], 'pos' => $i['pos'], 'dur' => $i['dur'],
            'th' => $i['th'] ?? '', 'ar' => $i['ar'] ?? '', 'meta' => implode(' · ', array_filter([$i['year'], $i['genres'], $this->Translate($i['mode'])]))];
    }

    /** Data for the idle picture (new titles, movie tip), kept 30 min. */
    private function IdleData(int $style): array
    {
        $buf = json_decode($this->GetBuffer('Idle'), true);
        if (is_array($buf) && ($buf['style'] ?? -1) === $style && ($buf['t'] ?? 0) > time() - 1800 && ($buf['v'] ?? 0) === 6) {
            return $buf;
        }
        $this->UseServer(0);
        $all = [];
        foreach ($this->ServerSections() as $sec) {
            if ($sec['lock']) {
                continue;
            }
            $stale = false;
            foreach ($this->Items($sec['k'], $stale) as $x) {
                $all[] = $x;
            }
        }
        $week = time() - 7 * 86400;
        $d = ['v' => 6, 't' => time(), 'style' => $style, 'new' => count(array_filter($all, static fn($x) => ($x['a'] ?? 0) > $week)), 'posters' => [], 'tip' => null];
        $d['total'] = count($all);
        if ($style === 0 || $style === 4) {
            usort($all, static fn($a, $b) => ($b['a'] ?? 0) <=> ($a['a'] ?? 0));
            foreach ($all as $x) {
                $img = $this->IdleImage((string)($x['th'] ?? ''), false);
                if ($img !== '') {
                    $d['posters'][] = $img;
                    $d['ptitles'][] = (string)($x['t'] ?? '');
                    $d['pkeys'][] = (string)($x['k'] ?? '');
                    $d['pmeta'][] = ['y' => (int)($x['y'] ?? 0), 'd' => (int)($x['d'] ?? 0), 's' => mb_substr((string)($x['s'] ?? ''), 0, 220),
                        'show' => ($x['typ'] ?? '') === 'show', 'st' => (int)($x['st'] ?? 0)];
                }
                if (count($d['posters']) >= 5) {
                    break;
                }
            }
        } elseif ($style === 5) {
            usort($all, static fn($a, $b) => ($b['a'] ?? 0) <=> ($a['a'] ?? 0));
            $d['slides'] = [];
            foreach ($all as $x) {
                if (($x['ar'] ?? '') === '' || !in_array($x['typ'] ?? '', ['movie', 'show'], true)) {
                    continue;
                }
                $art = $this->IdleImage((string)$x['ar'], true);
                if ($art !== '') {
                    $d['slides'][] = ['k' => (string)($x['k'] ?? ''), 't' => (string)$x['t'], 'y' => (int)($x['y'] ?? 0), 'd' => (int)($x['d'] ?? 0), 's' => mb_substr((string)($x['s'] ?? ''), 0, 240), 'ar' => $art];
                }
                if (count($d['slides']) >= 5) {
                    break;
                }
            }
        } elseif ($style === 1) {
            // real movies / series only (background, summary, year) – no home videos or clips
            $good = array_values(array_filter($all, static fn($x) => ($x['ar'] ?? '') !== '' && in_array($x['typ'] ?? '', ['movie', 'show'], true)
                && trim((string)($x['s'] ?? '')) !== '' && ($x['y'] ?? 0) > 0));
            $open = array_values(array_filter($good, static fn($x) => ($x['typ'] ?? '') === 'show' ? ($x['nv'] ?? 0) === 0 : ($x['v'] ?? 0) === 0 && ($x['o'] ?? 0) === 0));
            if ($open === []) {
                $open = $good;
            }
            for ($try = 0; $try < 5 && $open !== [] && $d['tip'] === null; $try++) {
                $x = $open[random_int(0, count($open) - 1)];
                $art = $this->IdleImage((string)$x['ar'], true);
                if ($art !== '') {
                    $d['tip'] = ['k' => (string)($x['k'] ?? ''), 't' => $x['t'], 'y' => $x['y'] ?? 0, 'd' => $x['d'] ?? 0, 'fsk' => $x['fsk'] ?? null, 'r' => $x['r'] ?? null,
                        's' => mb_substr((string)($x['s'] ?? ''), 0, 260), 'art' => $art, 'show' => ($x['typ'] ?? '') === 'show', 'st' => $x['st'] ?? 0];
                }
            }
        }
        $this->SetBuffer('Idle', (string)json_encode($d));
        return $d;
    }

    /** Started titles (Plex on deck / Jellyfin resume) of libraries without PIN, cached 5 min. @return array<int,array> */
    private function ContinueData(): array
    {
        $c = json_decode($this->GetBuffer('IdleCont'), true);
        if (is_array($c) && ($c['t'] ?? 0) > time() - 300 && ($c['v'] ?? 0) === 2) {
            return $c['l'];
        }
        $this->UseServer(0);
        $open = [];
        foreach ($this->Sections() as $sec) {
            if (!$sec['lock']) {
                $open[(string)$sec['k']] = true;
            }
        }
        $l = [];
        if ($this->JF()) {
            foreach ($this->JfJson('/Users/' . $this->JfUser() . '/Items/Resume?Limit=8&Fields=ProductionYear,ParentId&EnableImageTypes=Primary,Backdrop') ['Items'] ?? [] as $it) {
                $id = (string)($it['Id'] ?? '');
                $ep = ($it['Type'] ?? '') === 'Episode';
                $img = $ep ? (string)($it['SeriesId'] ?? $id) : $id;
                $dur = (int)(($it['RunTimeTicks'] ?? 0) / 10000000);
                $pos = (int)(($it['UserData']['PlaybackPositionTicks'] ?? 0) / 10000000);
                if (!preg_match('/^[0-9a-f]{32}$/', $img) || $this->Locked($this->JfLibrary($id))) {
                    continue;
                }
                $th = $ep ? (!empty($it['SeriesPrimaryImageTag']) ? 'jf/' . $img . '/Primary/' . $it['SeriesPrimaryImageTag'] : '') : (!empty($it['ImageTags']['Primary']) ? 'jf/' . $id . '/Primary/' . $it['ImageTags']['Primary'] : '');
                $ar = !empty($it['BackdropImageTags'][0]) ? 'jf/' . $id . '/Backdrop/' . $it['BackdropImageTags'][0]
                    : (!empty($it['ParentBackdropImageTags'][0]) ? 'jf/' . ($it['ParentBackdropItemId'] ?? '') . '/Backdrop/' . $it['ParentBackdropImageTags'][0] : '');
                $l[] = ['k' => $id, 't' => $ep ? (string)($it['SeriesName'] ?? '') : (string)($it['Name'] ?? ''),
                    'sub' => $ep ? sprintf('S%02dE%02d · %s', (int)($it['ParentIndexNumber'] ?? 0), (int)($it['IndexNumber'] ?? 0), (string)($it['Name'] ?? '')) : (string)($it['ProductionYear'] ?? ''),
                    'th' => $th !== '' ? $this->ImgUrl($th, false, 0) : '', 'ar' => $ar !== '' ? $this->ImgUrl($ar, true, 0) : '',
                    'pct' => $dur > 0 ? min(100, (int)round($pos / $dur * 100)) : 0, 'rest' => $dur > 0 ? intdiv(max(0, $dur - $pos) + 59, 60) : 0];
            }
        } else {
            foreach ($this->PlexJson('/library/onDeck?X-Plex-Container-Start=0&X-Plex-Container-Size=8')['Metadata'] ?? [] as $m) {
                if (!isset($open[(string)($m['librarySectionID'] ?? '')])) {
                    continue;
                }
                $ep = ($m['type'] ?? '') === 'episode';
                $th = (string)($ep ? ($m['grandparentThumb'] ?? $m['thumb'] ?? '') : ($m['thumb'] ?? ''));
                $ar = (string)($m['art'] ?? $m['grandparentArt'] ?? '');
                $dur = (int)(($m['duration'] ?? 0) / 1000);
                $pos = (int)(($m['viewOffset'] ?? 0) / 1000);
                $l[] = ['k' => (string)($m['ratingKey'] ?? ''), 't' => $ep ? (string)($m['grandparentTitle'] ?? '') : (string)($m['title'] ?? ''),
                    'sub' => $ep ? sprintf('S%02dE%02d · %s', (int)($m['parentIndex'] ?? 0), (int)($m['index'] ?? 0), (string)($m['title'] ?? '')) : (string)($m['year'] ?? ''),
                    'th' => $th !== '' && $this->Cover($th, false) !== '' ? $this->ImgUrl($th, false, 0) : '',
                    'ar' => $ar !== '' && $this->Cover($ar, true) !== '' ? $this->ImgUrl($ar, true, 0) : '',
                    'pct' => $dur > 0 ? min(100, (int)round($pos / $dur * 100)) : 0, 'rest' => $dur > 0 ? intdiv(max(0, $dur - $pos) + 59, 60) : 0];
            }
        }
        $this->SetBuffer('IdleCont', (string)json_encode(['v' => 2, 't' => time(), 'l' => $l]));
        return $l;
    }

    /** Poster / background of a library entry as hook URL (Plex path or jf/<id>/…), '' if the image cannot be loaded. */
    private function IdleImage(string $path, bool $background): string
    {
        // no data URIs: the HTML box would be sent again with every change (traffic via Symcon Connect)
        return $this->Cover($path, $background) !== '' ? $this->ImgUrl($path, $background, 0) : '';
    }

    /** URL of an image via the hook of this instance (cached on disk, immutable for the browser). */
    private function ImgUrl(string $path, bool $large, int $server): string
    {
        return htmlspecialchars($this->HookPath() . '?' . ($server === 1 ? 's=1&' : '') . 'a=img&p=' . rawurlencode($path) . ($large ? '&g=1' : ''), ENT_QUOTES);
    }

    /** data attributes that let the tile page start a title on tap (only in the gear/hook mode) */
    private function PlayAttr(string $key, bool $resume = false): string
    {
        return $key !== '' && $this->ReadPropertyBoolean('NowPlayingSwitch') ? ' data-play="' . htmlspecialchars($key) . '" data-f="' . ($resume ? 1 : 0) . '"' : '';
    }

    /** idle picture chosen in the tile (gear), null = instance setting */
    private ?int $idleOverride = null;

    /** Page of the tile „Now playing“ with gear (hook ?a=now): loads ?a=nowhtml every few seconds, idle picture per device. */
    private function NowPage(): string
    {
        $names = ['New in the library (posters)', 'Movie tip (scene, not yet watched)', 'Cinema curtain', 'Quiet TV with clock',
            'Bento overview (clock, continue watching, new, screen time)', 'Ambient gallery (scenes of new titles, glass card)'];
        $cfg = json_encode(['hook' => $this->HookPath(), 'def' => $this->ReadPropertyInteger('IdleStyle'),
            'iv' => max(5, $this->ReadPropertyInteger('NowPlayingInterval')), 'names' => array_map(fn($n) => preg_replace('/\s*\(.*$/', '', $this->Translate($n)), $names),
            'title' => $this->Translate('Picture when nothing plays'), 'start' => '▶ ' . $this->Translate('Starting on the TV …'),
            'locked' => '🔒 ' . $this->Translate('Protected – please open it in the library'), 'fail' => $this->Translate('Could not be started'),
            // 2.7.3: info window of „similar“ titles, seeking on the time line
            'playtv' => $this->Translate('Play on TV'), 'resume' => $this->Translate('Resume'), 'fromstart' => $this->Translate('From the start'),
            'close' => $this->Translate('Close'), 'dir' => $this->Translate('Director'), 'cast' => $this->Translate('Starring'),
            'seek' => $this->Translate('Jumping to %s'), 'nocmd' => $this->Translate('Command not received (Plex app open?)')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
            . 'html,body{margin:0;height:100%;background:transparent;overflow:hidden;font-family:Segoe UI,Arial,sans-serif}#np{height:100%}'
            . '#zr{position:absolute;top:10px;right:10px;z-index:20;width:36px;height:36px;border-radius:50%;background:#0008;border:1px solid #ffffff22;color:#cfdbe6;display:flex;align-items:center;justify-content:center;cursor:pointer;opacity:.55;transition:opacity .2s}'
            . '#zr:hover{opacity:1}#zr svg{width:19px;height:19px}'
            . '#wahl{position:absolute;top:52px;right:10px;z-index:21;background:#141c24;border:1px solid #2c3a47;border-radius:14px;padding:6px;display:none;box-shadow:0 12px 30px #000a;color:#e6eef5}'
            . '#wahl.an{display:block}#wahl small{display:block;padding:6px 12px;color:#8fa3b5;font-size:12px}#wahl b{display:block;padding:11px 16px;border-radius:9px;font-weight:500;font-size:15px;cursor:pointer;white-space:nowrap}'
            . '#wahl b:hover{background:#243140}#wahl b.an{background:#e5a00d;color:#17110a}'
            . '[data-play]{cursor:pointer;transition:transform .15s,filter .15s}[data-play]:hover{transform:translateY(-3px);filter:brightness(1.12)}[data-play]:active{transform:scale(.97)}'
            . '#toast{position:absolute;left:50%;bottom:16px;transform:translateX(-50%);z-index:30;background:#000d;color:#fff;padding:9px 18px;border-radius:20px;font-size:15px;opacity:0;transition:opacity .3s;pointer-events:none}#toast.an{opacity:1}'
            // 2.7.3: time line to tap/drag, info window of the „similar“ titles
            . '.pmn-bar{position:relative;cursor:pointer;touch-action:none}.pmn-bar::before{content:"";position:absolute;left:0;right:0;top:-16px;bottom:-16px}'
            . '.pmn-bar>div{position:relative}.pmn-bar>div::after{content:"";position:absolute;right:-9px;top:50%;width:18px;height:18px;margin-top:-9px;border-radius:50%;background:#fff;box-shadow:0 2px 8px #000a}'
            . '[data-info]{cursor:pointer;transition:transform .15s,filter .15s}[data-info]:hover{transform:translateY(-3px);filter:brightness(1.12)}'
            . '#inf{position:absolute;inset:0;z-index:25;display:none;align-items:center;justify-content:center;padding:clamp(10px,3vh,32px);box-sizing:border-box;background:#05080bcc;backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);color:#eef3f8}#inf.an{display:flex}'
            . '#inf .ib{display:flex;gap:clamp(14px,2.4vw,30px);max-width:980px;width:100%;max-height:100%;box-sizing:border-box;background:#141c24;border:1px solid #2c3a47;border-radius:18px;padding:clamp(14px,2.4vw,28px);box-shadow:0 20px 60px #000c}'
            . '#inf img{height:min(56vh,360px);aspect-ratio:2/3;object-fit:cover;border-radius:12px;flex:none;box-shadow:0 12px 30px #000a;background:#1d2731}'
            . '#inf .it{min-width:0;display:flex;flex-direction:column;gap:clamp(6px,1.2vh,12px);overflow:hidden}#inf h2{margin:0;font-size:clamp(20px,3vw,38px);line-height:1.1}'
            . '#inf em{color:#e5a00d;font-size:clamp(13px,1.3vw,17px)}#inf p{margin:0}#inf .im{color:#c2ced9;font-size:clamp(13px,1.4vw,18px)}'
            . '#inf .iy{color:#c3ced8;font-size:clamp(13px,1.35vw,17px);line-height:1.5;overflow:hidden;display:-webkit-box;-webkit-line-clamp:6;-webkit-box-orient:vertical}'
            . '#inf .ic{color:#c3ced8;font-size:clamp(12px,1.2vw,15px);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}#inf .ic span{color:#8fa3b5;margin-right:6px}'
            . '#inf .ik{display:flex;gap:10px;flex-wrap:wrap;margin-top:auto;padding-top:6px}#inf .ik b{padding:clamp(10px,1.4vh,14px) clamp(16px,1.8vw,24px);border-radius:12px;font-size:clamp(14px,1.4vw,18px);cursor:pointer;background:#ffffff1a;border:1px solid #ffffff26;white-space:nowrap}'
            . '#inf .ik b.ip{background:#e5a00d;border-color:#e5a00d;color:#17110a}#inf .ik b:active{transform:scale(.96)}'
            . '@media (max-width:520px){#inf img{display:none}}</style></head><body>'
            . '<div id="np"></div><div id="inf"></div><div id="toast"></div><div id="zr"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg></div><div id="wahl"></div>'
            . '<script>var NC=' . $cfg . ';'
            . 'function lsg(k){try{return localStorage.getItem(k)}catch(x){var m=(window.name||"").match(new RegExp("(?:^|;)"+k+"=([^;]*)"));return m?decodeURIComponent(m[1]):null}}'
            . 'function lss(k,v){try{localStorage.setItem(k,v)}catch(x){window.name=(window.name||"").replace(new RegExp("(?:^|;)"+k+"=[^;]*"),"")+";"+k+"="+encodeURIComponent(v)}}'
            . 'var ST=lsg("plexmt_idle");ST=ST===null||ST===""?NC.def:+ST;var last="",tm=null,DR=null;'
            . 'function load(){clearTimeout(tm);var r=new XMLHttpRequest();r.open("GET",NC.hook+"?a=nowhtml&st="+ST+"&ts="+Date.now(),true);r.timeout=20000;'
            . 'r.onload=function(){if(DR===null&&r.status==200&&r.responseText&&r.responseText!==last){last=r.responseText;document.getElementById("np").innerHTML=last}tm=setTimeout(load,NC.iv*1000)};'
            . 'r.onerror=r.ontimeout=function(){tm=setTimeout(load,NC.iv*1000)};r.send()}'
            . 'function menu(){var w=document.getElementById("wahl");w.innerHTML="<small>"+NC.title+"</small>"+NC.names.map(function(n,i){return "<b data-s=\""+i+"\" class=\""+(i==ST?"an":"")+"\">"+n+"</b>"}).join("")}'
            . 'document.getElementById("zr").onclick=function(e){e.stopPropagation();menu();document.getElementById("wahl").classList.toggle("an")};'
            . 'document.getElementById("wahl").onclick=function(e){var b=e.target.closest("[data-s]");if(!b)return;ST=+b.getAttribute("data-s");lss("plexmt_idle",ST);this.classList.remove("an");last="";load()};'
            . 'document.addEventListener("click",function(e){if(!e.target.closest("#wahl,#zr"))document.getElementById("wahl").classList.remove("an")});'
            . 'function toast(t){var x=document.getElementById("toast");x.textContent=t;x.classList.add("an");clearTimeout(toast.t);toast.t=setTimeout(function(){x.classList.remove("an")},2500)}'
            . 'document.getElementById("np").addEventListener("click",function(e){var b=e.target.closest("[data-play]");if(!b)return;toast(NC.start);'
            . 'var r=new XMLHttpRequest();r.open("GET",NC.hook+"?a=play&k="+encodeURIComponent(b.getAttribute("data-play"))+"&f="+b.getAttribute("data-f")+"&ts="+Date.now(),true);'
            . 'r.onload=function(){try{var j=JSON.parse(r.responseText);if(!j.ok)toast(j.locked?NC.locked:NC.fail)}catch(x){toast(NC.fail)}setTimeout(load,4000)};r.onerror=function(){toast(NC.fail)};r.send()});'
            // 2.7.3: time line – tap or drag jumps in the title
            . 'function clk(s){s=Math.max(0,Math.round(s));var h=Math.floor(s/3600),m=Math.floor(s%3600/60),x=s%60;return (h?h+":"+("0"+m).slice(-2):m)+":"+("0"+x).slice(-2)}'
            . 'function esc(s){return String(s==null?"":s).replace(/[&<>"]/g,function(c){return {"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}[c]})}'
            . 'document.getElementById("np").addEventListener("pointerdown",function(e){var b=e.target.closest(".pmn-bar");if(!b)return;e.preventDefault();'
            . 'var r=b.getBoundingClientRect(),d=+b.getAttribute("data-dur"),f=b.firstElementChild,ck=document.querySelector(".pmn-ck");'
            . 'function at(ev){return Math.max(0,Math.min(1,(ev.clientX-r.left)/r.width))}'
            . 'function show(p){DR=p;if(f)f.style.width=(p*100)+"%";if(ck)ck.innerHTML="<b style=\"color:#fff\">"+clk(p*d)+"</b> / "+clk(d)}'
            . 'function end(){b.onpointermove=b.onpointerup=b.onpointercancel=null}'
            . 'show(at(e));try{b.setPointerCapture(e.pointerId)}catch(x){}'
            . 'b.onpointermove=function(ev){if(DR!==null)show(at(ev))};'
            . 'b.onpointercancel=function(){end();DR=null;last="";load()};'
            . 'b.onpointerup=function(ev){var s=Math.round(at(ev)*d);end();toast(NC.seek.replace("%s",clk(s)));'
            . 'var q=new XMLHttpRequest();q.open("GET",NC.hook+"?a=seek&p="+s+"&ts="+Date.now(),true);q.timeout=15000;'
            . 'q.onload=function(){var ok=false;try{ok=JSON.parse(q.responseText).ok}catch(x){}if(!ok)toast(NC.nocmd);setTimeout(function(){DR=null;last="";load()},1500)};'
            . 'q.onerror=q.ontimeout=function(){toast(NC.nocmd);DR=null;last="";load()};q.send()}});'
            // 2.7.3: „similar“ titles – info window first, play from there
            . 'var INF=document.getElementById("inf");'
            . 'document.getElementById("np").addEventListener("click",function(e){var c=e.target.closest("[data-info]");if(!c)return;e.stopPropagation();info(c.getAttribute("data-info"),c.getAttribute("data-th")||"",c.getAttribute("title")||"")});'
            . 'function info(k,th,t){INF.innerHTML="<div class=\"ib\">"+(th?"<img src=\""+th+"\" alt=\"\">":"")+"<div class=\"it\"><h2>"+esc(t)+"</h2><p class=\"im\">…</p>"'
            . '+"<div class=\"ik\"><b data-x=\"1\">"+esc(NC.close)+"</b></div></div></div>";INF.classList.add("an");'
            . 'var q=new XMLHttpRequest();q.open("GET",NC.hook+"?a=info&k="+encodeURIComponent(k)+"&ts="+Date.now(),true);q.timeout=20000;'
            . 'q.onload=function(){var i={};try{i=JSON.parse(q.responseText)||{}}catch(x){}var box=INF.querySelector(".it");if(!INF.classList.contains("an")||!box)return;'
            . 'if(!i.t){box.querySelector(".im").textContent=NC.locked;return}'
            . 'var meta=[i.y||"",i.d?i.d+" min":"",i.fsk||"",(i.genre||[]).join(", ")].filter(Boolean).join("  ·  ");'
            . 'var kn=i.o>0?"<b class=\"ip\" data-k=\""+esc(k)+"\" data-f=\"1\">▶ "+esc(NC.resume)+"</b><b data-k=\""+esc(k)+"\" data-f=\"0\">↺ "+esc(NC.fromstart)+"</b>"'
            . ':"<b class=\"ip\" data-k=\""+esc(k)+"\" data-f=\"0\">▶ "+esc(NC.playtv)+"</b>";'
            . 'box.innerHTML="<h2>"+esc(i.t)+"</h2>"+(i.tagline?"<em>"+esc(i.tagline)+"</em>":"")+(meta?"<p class=\"im\">"+esc(meta)+"</p>":"")+(i.s?"<p class=\"iy\">"+esc(i.s)+"</p>":"")'
            . '+((i.director||[]).length?"<p class=\"ic\"><span>"+esc(NC.dir)+"</span>"+esc(i.director.join(", "))+"</p>":"")'
            . '+((i.cast||[]).length?"<p class=\"ic\"><span>"+esc(NC.cast)+"</span>"+esc(i.cast.slice(0,4).join(", "))+"</p>":"")'
            . '+"<div class=\"ik\">"+kn+"<b data-x=\"1\">"+esc(NC.close)+"</b></div>"};'
            . 'q.onerror=q.ontimeout=function(){var m=INF.querySelector(".im");if(m)m.textContent=NC.fail};q.send()}'
            . 'INF.addEventListener("click",function(e){var b=e.target.closest("[data-k],[data-x]");if(e.target===INF||(b&&b.hasAttribute("data-x"))){INF.classList.remove("an");return}if(!b)return;'
            . 'INF.classList.remove("an");toast(NC.start);var q=new XMLHttpRequest();q.open("GET",NC.hook+"?a=play&k="+encodeURIComponent(b.getAttribute("data-k"))+"&f="+b.getAttribute("data-f")+"&ts="+Date.now(),true);'
            . 'q.onload=function(){try{var j=JSON.parse(q.responseText);if(!j.ok)toast(j.locked?NC.locked:NC.fail)}catch(x){toast(NC.fail)}setTimeout(load,4000)};q.onerror=function(){toast(NC.fail)};q.send()});'
            . 'load();</script></body></html>';
    }

    /** "Now playing" tile when nothing plays ('idle'), the server is not reachable ('err') or a protected title plays ('lock'). */
    private function IdleHtml(string $z, string $stateText): string
    {
        $esc = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $style = max(0, min(5, $this->idleOverride ?? $this->ReadPropertyInteger('IdleStyle')));
        $d = $z === 'err' ? (json_decode($this->GetBuffer('Idle'), true) ?: ['new' => 0, 'posters' => [], 'tip' => null]) : $this->IdleData($style);
        $jf = $this->ReadPropertyInteger('ServerType') === 1;
        $logo = $jf
            ? '<svg viewBox="0 0 92 32" style="height:clamp(22px,3.2vw,44px);width:clamp(63px,9.2vw,126px);align-self:flex-start;flex:none"><defs><linearGradient id="pmtjg" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#aa5cc3"/><stop offset="1" stop-color="#00a4dc"/></linearGradient></defs><text x="0" y="24" font-family="Arial,Helvetica,sans-serif" font-size="24" font-weight="700" fill="url(#pmtjg)">jellyfin</text></svg>'
            : '<svg viewBox="0 0 66 32" style="height:clamp(22px,3.2vw,44px);width:clamp(45px,6.6vw,91px);align-self:flex-start;flex:none"><text x="0" y="25" font-family="Arial,Helvetica,sans-serif" font-size="28" font-weight="700" fill="#fff" letter-spacing="-.5">ple</text><polygon points="44,10.5 50.5,10.5 57,17.75 50.5,25 44,25 50.5,17.75" fill="#e5a00d"/><polygon points="53.8,14.2 57.5,10.5 64,10.5 57,17.75" fill="#fff"/><polygon points="57,17.75 64,25 57.5,25 53.8,21.3" fill="#fff"/></svg>';
        $tvName = $this->PlayerName();
        $power = $this->PowerState();
        $server = trim($this->ReadPropertyString('ServerTitle')) ?: ($this->ServerInfo()['name'] ?? $this->Srv());
        $chip = static fn(string $dot, string $t, string $extra = '') => '<span class="pmt-chip"' . $extra . '>' . ($dot !== '' ? '<i style="background:' . $dot . '"></i>' : '') . $t . '</span>';
        $chips = $chip($power === true ? '#3fb950' : '#5a6b7b', $esc($tvName . ' · ' . $this->Translate($power === true ? 'on' : ($power === false ? 'off' : 'ready'))))
            . ($z === 'err' ? $chip('#ff5a4f', $esc(sprintf($this->Translate('%s not reachable'), $server)), ' style="border-color:#ff5a4f66;color:#ffb4ad"')
                : $chip('#3fb950', $esc(sprintf($this->Translate('%s ready'), $server))))
            . ($z !== 'err' && ($d['new'] ?? 0) > 0 ? $chip('', '✦ ' . $esc(sprintf($this->Translate('%d new titles this week'), $d['new']))) : '');
        $h = (int)date('G');
        $greet = $this->Translate($h < 11 ? 'Good morning' : ($h < 17 ? 'Good afternoon' : ($h < 22 ? 'Good evening' : 'Good night')))
            . ($h >= 17 && $h < 22 ? ' – ' . $this->Translate('time for a movie?') : '');
        $head = $z === 'err' ? $this->Translate('The library is taking a break') : ($z === 'lock' ? $this->Translate('A title from a protected library is playing') : $greet);
        $sub = $z === 'err' ? $this->Translate('The media server does not answer.') : ($z === 'lock' ? $stateText . ' · ' . $this->Translate('details are protected by PIN')
            : sprintf($this->Translate('Nothing is playing on %s right now.'), $tvName));
        $css = '<style>.pmt{position:relative;height:100%;min-height:190px;border-radius:14px;overflow:hidden;color:#eef3f8;font-family:Segoe UI,Arial,sans-serif;box-sizing:border-box}'
            . '.pmt *{box-sizing:border-box}.pmt-h{font-size:clamp(20px,min(3.6vw,6.5vh),60px);font-weight:700;line-height:1.15;letter-spacing:-.01em}'
            . '.pmt-u{font-size:clamp(13px,min(1.7vw,3.1vh),26px);color:#b6c3cf}.pmt-cs{display:flex;gap:8px;flex-wrap:wrap}'
            . '.pmt-chip{display:inline-flex;align-items:center;gap:8px;font-size:clamp(12px,min(1.25vw,2.3vh),20px);padding:clamp(4px,min(.5vw,.9vh),9px) clamp(10px,min(1.1vw,2vh),18px);border-radius:999px;background:#ffffff14;border:1px solid #ffffff1f;color:#d3dde6;white-space:nowrap}'
            . '.pmt-chip i{width:.6em;height:.6em;border-radius:50%;display:inline-block}'
            . '.pmt-film{position:absolute;left:0;right:0;bottom:0;height:16px;background:#05080bdd;background-image:repeating-linear-gradient(90deg,transparent 0 10px,#ffffff2a 10px 20px,transparent 20px 30px);background-size:30px 6px;background-repeat:repeat-x;background-position:0 5px}'
            . '@keyframes pmtkb{from{transform:scale(1) translate(0,0)}to{transform:scale(1.12) translate(-3%,-2%)}}@keyframes pmtbl{50%{opacity:.25}}</style>';
        $text = '<div style="display:flex;flex-direction:column;gap:clamp(8px,1.2vw,18px);min-width:0">' . $logo . '<div class="pmt-h">' . $esc($head) . '</div><div class="pmt-u">' . $esc($sub) . '</div><div class="pmt-cs">' . $chips . '</div></div>';
        $pad = 'padding:clamp(14px,1.6vw,26px)';
        // 2.4: E bento overview / F ambient gallery
        if ($style === 4 && $z === 'idle') {
            $wd = array_map(fn($x) => $this->Translate($x), ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']);
            $card = 'border-radius:18px;background:#161e27;border:1px solid #ffffff0d;padding:clamp(12px,3cqh,22px);position:relative;overflow:hidden;display:flex;flex-direction:column;min-width:0;min-height:0';
            $lab = 'color:#e5a00d;font-weight:700;letter-spacing:.12em;font-size:clamp(10px,1.9cqh,13px);text-transform:uppercase';
            $cont = $this->ContinueData();
            $hi = '<div style="' . $card . ';grid-row:span 2;background:radial-gradient(circle at 20% 10%,#e5a00d33,transparent 55%),#161e27">' . $logo
                . '<div style="margin-top:auto;font-size:clamp(40px,17cqh,120px);font-weight:200;letter-spacing:-.02em;line-height:1">' . date('H:i') . '</div>'
                . '<div style="color:#9fb0bf;font-size:clamp(12px,2.4cqh,16px);margin-top:4px">' . $esc($wd[(int)date('w')] . ', ' . date('d.m.Y')) . '</div>'
                . '<div style="font-size:clamp(16px,4.6cqh,32px);font-weight:600;margin:clamp(8px,2cqh,16px) 0 4px">' . $esc($greet) . '</div>'
                . '<div style="color:#9fb0bf;font-size:clamp(12px,2.5cqh,17px)">' . $esc($sub) . '</div><div class="pmt-cs" style="margin-top:clamp(8px,2.4cqh,16px)">' . $chips . '</div></div>';
            if ($cont !== []) {
                $c = $cont[0];
                $cw = '<div' . $this->PlayAttr($c['k'] ?? '', true) . ' style="' . $card . ';grid-column:span 2;flex-direction:row;gap:clamp(10px,2.6cqh,18px);align-items:center;'
                    . ($c['ar'] !== '' ? 'background:linear-gradient(90deg,#161e27 25%,#161e27b0),url(\'' . $c['ar'] . '\') center/cover' : '') . '">'
                    . ($c['th'] !== '' ? '<img src="' . $c['th'] . '" style="height:100%;max-height:100%;aspect-ratio:2/3;object-fit:cover;border-radius:10px;box-shadow:0 10px 26px #000a;flex:none">' : '')
                    . '<div style="min-width:0"><div style="' . $lab . '">' . $esc($this->Translate('Continue watching')) . '</div>'
                    . '<div style="font-size:clamp(16px,5.4cqh,34px);font-weight:700;margin:6px 0;line-height:1.1;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical">' . $esc($c['t']) . '</div>'
                    . '<div style="color:#c2ced9;font-size:clamp(12px,2.5cqh,16px)">' . $esc(implode(' · ', array_filter([$c['sub'], $c['rest'] > 0 ? sprintf($this->Translate('%s left'), $this->MinutesText($c['rest'])) : '']))) . '</div>'
                    . '<div style="height:6px;border-radius:3px;background:#ffffff1f;margin-top:clamp(8px,2.4cqh,14px);max-width:340px;overflow:hidden"><div style="height:100%;width:' . $c['pct'] . '%;background:#e5a00d"></div></div></div></div>';
            } else {
                $cw = '<div style="' . $card . ';grid-column:span 2;justify-content:center"><div style="' . $lab . '">' . $esc($this->Translate('Continue watching')) . '</div>'
                    . '<div style="color:#9fb0bf;font-size:clamp(13px,2.8cqh,18px);margin-top:8px">' . $esc($this->Translate('Nothing started – time for something new.')) . '</div></div>';
            }
            // five posters side by side with title, tap = play
            $row = '';
            foreach (array_slice($d['posters'] ?? [], 0, 5) as $i => $img) {
                $row .= '<div' . $this->PlayAttr($d['pkeys'][$i] ?? '') . ' style="flex:1;min-width:0;display:flex;flex-direction:column;gap:6px;justify-content:flex-end">'
                    . '<div style="position:relative"><img src="' . $img . '" style="width:100%;max-height:calc(100cqh - 34px);aspect-ratio:2/3;object-fit:cover;border-radius:10px;box-shadow:0 8px 20px #000a;display:block">'
                    . ($i === 0 ? '<span style="position:absolute;top:6px;left:6px;background:#e5a00d;color:#17110a;font-size:10px;font-weight:800;letter-spacing:.06em;padding:2px 6px;border-radius:5px">NEU</span>' : '') . '</div>'
                    . '<div style="font-size:clamp(10px,2cqh,13px);color:#c7d2db;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' . $esc($d['ptitles'][$i] ?? '') . '</div></div>';
            }
            $new = '<div style="' . $card . '"><div style="' . $lab . '">' . $esc(sprintf($this->Translate('New this week · %d'), (int)($d['new'] ?? 0))) . '</div>'
                . '<div style="flex:1;min-height:0;display:flex;gap:clamp(6px,1.4cqh,12px);align-items:center;margin-top:clamp(8px,2cqh,14px);container-type:size">' . $row . '</div></div>';
            $kidsVar = @$this->GetIDForIdent('KidsToday');
            if ($kidsVar !== false && trim($this->ReadPropertyString('KidsUsers')) !== '') {
                $min = (int)GetValueInteger($kidsVar);
                $limit = $this->ReadPropertyInteger('KidsLimit');
                $pct = $limit > 0 ? min(100, (int)round($min / $limit * 100)) : 0;
                $col = $limit > 0 && $min >= $limit ? '#ff6b6b' : ($limit > 0 && $min >= $limit * .75 ? '#ffd08b' : '#80e3ba');
                $last = '<div style="' . $card . '"><div style="' . $lab . '">' . $esc($this->Translate("Kids' screen time today")) . '</div>'
                    . ($limit > 0 ? '<div style="margin:auto 0;align-self:center;width:clamp(56px,22cqh,130px);aspect-ratio:1;border-radius:50%;position:relative;background:conic-gradient(' . $col . ' 0 ' . $pct . '%,#ffffff1a 0)"><div style="position:absolute;inset:14%;border-radius:50%;background:#161e27;display:flex;align-items:center;justify-content:center;font-size:clamp(12px,3cqh,20px);color:#c7d2db">' . $pct . ' %</div></div>' : '')
                    . '<div style="margin-top:auto;font-size:clamp(26px,8cqh,52px);font-weight:700;color:' . $col . ';line-height:1">' . $min . ' min</div>'
                    . '<div style="font-size:clamp(11px,2.3cqh,15px);color:#9fb0bf;margin-top:4px">' . $esc($limit > 0 ? sprintf($this->Translate('of %d min'), $limit) : '') . '</div>'
                    . '</div>';
            } else {
                $last = '<div style="' . $card . '"><div style="' . $lab . '">' . $esc($this->Translate('Library')) . '</div>'
                    . '<div style="margin-top:auto;font-size:clamp(28px,10cqh,60px);font-weight:700">' . (int)($d['total'] ?? 0)
                    . ' <span style="font-size:.4em;color:#9fb0bf;font-weight:400">' . $esc($this->Translate('titles')) . '</span></div></div>';
            }
            return $css . '<div class="pmt" style="background:#0e1319;container-type:size"><div style="position:absolute;inset:0;padding:clamp(10px,2.4cqh,18px);display:grid;grid-template-columns:1fr 1.75fr .7fr;grid-template-rows:1fr 1fr;gap:clamp(8px,2cqh,14px)">'
                . $hi . $cw . $new . $last . '</div></div>';
        }
        if ($style === 5 && $z === 'idle' && ($d['slides'] ?? []) !== []) {
            $wd = array_map(fn($x) => $this->Translate($x), ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']);
            $sl = $d['slides'];
            $n = count($sl);
            $per = 9;                                   // seconds per picture
            $total = $n * $per;
            $in = round(100 / $n * 0.12, 2);
            $hold = round(100 / $n, 2);
            $kf = $n > 1 ? '@keyframes pmtamb' . $n . '{0%{opacity:0}' . $in . '%{opacity:1}' . $hold . '%{opacity:1}' . round($hold + $in, 2) . '%{opacity:0}100%{opacity:0}}' : '';
            $layers = '';
            foreach ($sl as $i => $x) {
                // first picture visible at once (negative delay skips the fade-in), the others follow
                $anim = $n > 1 ? 'opacity:0;animation:pmtamb' . $n . ' ' . $total . 's linear ' . ($i === 0 ? -round($total * $in / 100, 1) : $i * $per) . 's infinite' : 'opacity:1';
                $dots = '';
                for ($k = 0; $k < $n; $k++) {
                    $dots .= '<i style="width:22px;height:4px;border-radius:2px;display:inline-block;background:' . ($k === $i ? '#f2b42a' : '#ffffff40') . '"></i>';
                }
                $meta = implode(' · ', array_filter([(string)($x['y'] ?: ''), $x['d'] ? $this->MinutesText((int)$x['d']) : '']));
                $layers .= '<div style="position:absolute;inset:0;' . $anim . '">'
                    . '<div style="position:absolute;inset:-4%;background:url(\'' . $x['ar'] . '\') center/cover;animation:pmtkb 26s ease-in-out infinite alternate"></div>'
                    . '<div style="position:absolute;inset:0;background:linear-gradient(0deg,#0b0f13cc 0%,#0b0f1300 45%),linear-gradient(180deg,#0b0f1380 0%,#0b0f1300 25%)"></div>'
                    . '<div' . $this->PlayAttr($x['k'] ?? '') . ' style="position:absolute;left:clamp(16px,4cqh,32px);bottom:clamp(16px,5cqh,34px);max-width:min(560px,62%);padding:clamp(14px,3.4cqh,24px);border-radius:20px;background:#ffffff14;backdrop-filter:blur(18px);-webkit-backdrop-filter:blur(18px);border:1px solid #ffffff26">'
                    . '<div style="color:#f2b42a;font-weight:700;letter-spacing:.12em;font-size:clamp(10px,1.9cqh,13px)">' . $esc(mb_strtoupper($this->Translate('New in the library'))) . ' · ' . ($i + 1) . ' / ' . $n . '</div>'
                    . '<div style="margin:6px 0;font-size:clamp(20px,7cqh,46px);font-weight:700;line-height:1.05">' . $esc($x['t']) . '</div>'
                    . ($meta !== '' ? '<div style="color:#c7d2db;font-size:clamp(12px,2.4cqh,15px);margin-bottom:6px">' . $esc($meta) . '</div>' : '')
                    . ($x['s'] !== '' ? '<div style="color:#d6dfe7;font-size:clamp(12px,2.5cqh,16px);line-height:1.45;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden">' . $esc($x['s']) . '</div>' : '')
                    . ($n > 1 ? '<div style="display:flex;gap:6px;margin-top:12px">' . $dots . '</div>' : '') . '</div></div>';
            }
            return $css . '<style>' . $kf . '</style><div class="pmt" style="background:#0b0f13;container-type:size">' . $layers
                . '<div style="position:absolute;top:clamp(14px,4cqh,28px);left:clamp(16px,4cqh,32px);right:clamp(16px,4cqh,32px);display:flex;justify-content:space-between;align-items:flex-start">' . $logo
                . '<div style="text-align:right;text-shadow:0 2px 12px #000a"><div style="font-size:clamp(32px,13cqh,90px);font-weight:200;line-height:1">' . date('H:i') . '</div>'
                . '<div style="color:#dbe4ec;font-size:clamp(12px,2.6cqh,17px)">' . $esc($wd[(int)date('w')] . ', ' . date('d.m.')) . '</div></div></div>'
                . '<div style="position:absolute;right:clamp(16px,4cqh,32px);bottom:clamp(16px,5cqh,34px);display:flex;flex-direction:column;gap:8px;align-items:flex-end">' . $chips . '</div></div>';
        }

        if ($style === 1 && $z === 'idle' && is_array($d['tip'] ?? null)) {
            $t = $d['tip'];
            $meta = [];
            if ($t['y']) {
                $meta[] = $chip('', (string)$t['y']);
            }
            if ($t['show'] && $t['st']) {
                $meta[] = $chip('', $esc($t['st'] . ' ' . $this->Translate($t['st'] == 1 ? 'season' : 'seasons')));
            } elseif ($t['d']) {
                $meta[] = $chip('', $esc($this->MinutesText((int)$t['d'])));
            }
            if ($t['r']) {
                $meta[] = $chip('', '★ ' . $t['r']);
            }
            if ($t['fsk'] !== null) {
                $f = (int)$t['fsk'];
                $meta[] = '<span class="pmt-chip" style="background:' . ($f <= 0 ? '#e6e6e6' : ($f <= 6 ? '#ffd200' : ($f <= 12 ? '#36b24a' : ($f <= 16 ? '#2f8ee0' : '#e5413a')))) . ';color:#111;border:0;font-weight:700">FSK ' . $f . '</span>';
            }
            return $css . '<div class="pmt" style="background:#0c1117">'
                . '<div style="position:absolute;inset:-6%;background:url(\'' . $t['art'] . '\') center/cover;animation:pmtkb 24s ease-in-out infinite alternate"></div>'
                . '<div style="position:absolute;inset:0;background:linear-gradient(90deg,#0c1117f5 0%,#0c1117cc 42%,#0c111740 100%),linear-gradient(0deg,#0c1117 0%,#0c111700 55%)"></div>'
                . '<div style="position:absolute;top:clamp(12px,1.4vw,20px);left:clamp(14px,1.6vw,26px);right:clamp(14px,1.6vw,26px);display:flex;justify-content:space-between;align-items:center;gap:10px">' . $logo . '<div class="pmt-cs">' . $chips . '</div></div>'
                . '<div style="position:absolute;inset:0;' . $pad . ';display:flex;flex-direction:column;justify-content:flex-end;gap:8px;max-width:64%">'
                . '<div style="color:#e5a00d;font-weight:700;letter-spacing:.14em;font-size:clamp(11px,1.1vw,16px)">' . $esc(mb_strtoupper($this->Translate('Tip for today') . ' · ' . $this->Translate('not yet watched'))) . '</div>'
                . '<div class="pmt-h">' . $esc($t['t']) . '</div><div class="pmt-cs">' . implode('', $meta) . '</div>'
                . ($t['s'] !== '' ? '<div style="font-size:clamp(13px,1.4vw,20px);color:#c7d2db;line-height:1.45;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden">' . $esc($t['s']) . '</div>' : '')
                . '</div></div>';
        }
        if ($style === 2) {
            $sign = $z === 'err' ? $this->Translate('Performance cancelled') : ($z === 'lock' ? $this->Translate('Private screening') : $this->Translate('No show today'));
            $line = $z === 'idle' ? sprintf($this->Translate('%s · ready when you are'), $tvName) : $sub;
            $curtain = 'position:absolute;top:0;bottom:0;width:30%;background:repeating-linear-gradient(90deg,#5c0d17 0 14px,#7e1522 14px 26px,#4a0a12 26px 40px);box-shadow:inset -18px 0 30px #0009;border-radius:0 0 40% 0/0 0 12% 0';
            return $css . '<div class="pmt" style="background:#14070a">'
                . '<div style="' . $curtain . ';left:0"></div><div style="' . $curtain . ';right:0;transform:scaleX(-1)"></div>'
                . '<div style="position:absolute;top:0;left:0;right:0;height:14%;background:repeating-linear-gradient(90deg,#6d1120 0 18px,#8b1a2a 18px 30px);box-shadow:0 6px 14px #000a;border-bottom:3px solid #c9a24a"></div>'
                . '<div style="position:absolute;inset:14% 28% 0 28%;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;text-align:center;background:radial-gradient(ellipse at 50% 30%,#ffe7a833,transparent 65%)">'
                . '<div style="border:2px solid #c9a24a;border-radius:10px;padding:8px 18px;background:#1a0c08;box-shadow:0 0 0 4px #1a0c08,0 0 24px #e5a00d55">'
                . '<div class="pmt-h" style="font-size:clamp(18px,3vw,46px);color:#ffe7a8;text-shadow:0 0 12px #e5a00d99">' . $esc($sign) . '</div>'
                . '<div style="display:flex;gap:9px;justify-content:center;margin-top:6px">' . str_repeat('<i style="width:7px;height:7px;border-radius:50%;background:#ffd36b;box-shadow:0 0 8px #ffd36b;animation:pmtbl 1.6s infinite"></i><i style="width:7px;height:7px;border-radius:50%;background:#ffd36b;box-shadow:0 0 8px #ffd36b;animation:pmtbl 1.6s .8s infinite"></i>', 4) . '</div></div>'
                . '<div class="pmt-u" style="color:#e9d3b0">' . $esc($line) . '</div>' . $logo . '</div></div>';
        }
        if ($style === 3) {
            return $css . '<div class="pmt" style="background:radial-gradient(ellipse at 50% 120%,#1c3a55,#0c1117 65%)">'
                . '<div style="position:absolute;inset:0;display:flex;align-items:center;gap:clamp(16px,3vw,44px);' . $pad . '">'
                . '<svg viewBox="0 0 220 170" style="height:62%;max-height:360px;flex:none;filter:drop-shadow(0 0 22px #4fb0ef55)"><defs><linearGradient id="pmtsc" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#1b3550"/><stop offset="1" stop-color="#0d1824"/></linearGradient></defs>'
                . '<rect x="8" y="8" width="204" height="124" rx="12" fill="url(#pmtsc)" stroke="#4fb0ef" stroke-width="3"/><path d="M28 28 L90 28" stroke="#ffffff22" stroke-width="6" stroke-linecap="round"/>'
                . '<g transform="translate(95,52)"><polygon points="0,0 14,0 30,18 14,36 0,36 16,18" fill="' . ($z === 'err' ? '#ff5a4f' : '#e5a00d') . '"/></g><rect x="96" y="134" width="28" height="14" fill="#4fb0ef"/><rect x="66" y="148" width="88" height="8" rx="4" fill="#4fb0ef"/></svg>'
                . '<div style="display:flex;flex-direction:column;gap:10px;min-width:0"><div style="font-size:clamp(36px,7vw,110px);font-weight:300;letter-spacing:1px;line-height:1">' . date('H:i') . '</div>'
                . '<div class="pmt-h" style="font-size:clamp(17px,2.6vw,38px)">' . $esc($head) . '</div><div class="pmt-cs">' . $chips . '</div></div></div></div>';
        }
        // style 0 (and fallback): new titles
        $right = '';
        if ($z === 'lock') {
            $right = '<div style="flex:none;width:40%;display:flex;align-items:center;justify-content:center;font-size:64px;opacity:.85">🔒</div>';
        } elseif (($d['posters'] ?? []) !== []) {
            // newest title as feature (poster + text), below a clean row of the next four posters with titles
            $p = $d['posters'];
            $t = $d['ptitles'] ?? [];
            $m0 = $d['pmeta'][0] ?? ['y' => 0, 'd' => 0, 's' => '', 'show' => false, 'st' => 0];
            $meta = implode(' · ', array_filter([$m0['y'] ?: '', $m0['show'] ? ($m0['st'] ? $m0['st'] . ' ' . $this->Translate($m0['st'] == 1 ? 'season' : 'seasons') : '')
                : ($m0['d'] ? $this->MinutesText((int)$m0['d']) : '')]));
            $row = '';
            foreach (array_slice($p, 1, 4) as $i => $img) {
                $row .= '<div' . $this->PlayAttr($d['pkeys'][$i + 1] ?? '') . ' style="flex:1;min-width:0;display:flex;flex-direction:column;gap:6px"><img src="' . $img . '" style="width:100%;aspect-ratio:2/3;object-fit:cover;border-radius:10px;box-shadow:0 8px 22px #000a">'
                    . '<div style="font-size:clamp(11px,2.3cqh,15px);color:#c7d2db;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">' . $esc($t[$i + 1] ?? '') . '</div></div>';
            }
            $right = '<div style="flex:none;width:56%;height:100%;display:flex;flex-direction:column;justify-content:center;gap:clamp(10px,3cqh,22px);min-width:0">'
                . '<div style="color:#e5a00d;font-weight:700;letter-spacing:.14em;font-size:clamp(11px,2cqh,14px)">' . $esc(mb_strtoupper($this->Translate('New in the library'))) . '</div>'
                . '<div' . $this->PlayAttr($d['pkeys'][0] ?? '') . ' style="display:flex;gap:clamp(12px,3cqh,24px);align-items:flex-end;min-height:0">'
                . '<img src="' . $p[0] . '" style="height:clamp(120px,46cqh,320px);aspect-ratio:2/3;object-fit:cover;border-radius:14px;box-shadow:0 16px 40px #000c;flex:none">'
                . '<div style="min-width:0;padding-bottom:4px"><div style="font-size:clamp(18px,6cqh,40px);font-weight:700;line-height:1.1;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden">' . $esc($t[0] ?? '') . '</div>'
                . ($meta !== '' ? '<div style="color:#c7d2db;font-size:clamp(12px,2.6cqh,17px);margin-top:6px">' . $esc($meta) . '</div>' : '')
                . ($m0['s'] !== '' ? '<div style="color:#aebdcb;font-size:clamp(11px,2.4cqh,15px);line-height:1.45;margin-top:8px;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden">' . $esc($m0['s']) . '</div>' : '')
                . '</div></div>'
                . ($row !== '' ? '<div style="display:flex;gap:clamp(8px,2cqh,16px);max-width:min(100%,72cqh)">' . $row . '</div>' : '')
                . '</div>';
        }
        $glow = ($z === 'idle' && ($d['posters'] ?? []) !== []) ? '<div style="position:absolute;inset:-10%;background:url(\'' . $d['posters'][0] . '\') center/cover;filter:blur(48px) saturate(1.3);opacity:.32"></div>' : '';
        return $css . '<div class="pmt" style="background:radial-gradient(circle at 82% 18%,#e5a00d40,transparent 45%),radial-gradient(circle at 8% 95%,#00a4dc2e,transparent 50%),linear-gradient(135deg,#161e28,#0c1117)">' . $glow
            . '<div style="position:absolute;inset:0;background:linear-gradient(90deg,#0c1117e6 0%,#0c111799 45%,#0c111740 100%)"></div>'
            . '<div style="position:absolute;inset:0;container-type:size;display:flex;gap:clamp(16px,4cqh,48px);align-items:center;padding:clamp(16px,5cqh,48px)"><div style="flex:1;min-width:0">' . $text . '</div>' . $right . '</div></div>';
    }

    /** Plex session on the selected player as display data (null = none). */
    private function NowPlayingPlex(array $mc, bool $images = true): ?array
    {
        $m = null;
        foreach ($mc['Metadata'] ?? [] as $s) {
            if (($s['Player']['machineIdentifier'] ?? '') === $this->P('PlayerID')) {
                $m = $s;
                break;
            }
        }
        if ($m === null) {
            return null;
        }
        $state = (string)($m['Player']['state'] ?? '');
        if (!$this->showLocked && $this->Locked((string)($m['librarySectionID'] ?? ''))) {
            return ['locked' => true, 'state' => $state];
        }
        $episode = ($m['type'] ?? '') === 'episode';
        $audio = null;
        foreach ($m['Media'][0]['Part'][0]['Stream'] ?? [] as $st) {
            if ((int)($st['streamType'] ?? 0) === 2 && ($audio === null || !empty($st['selected']))) {
                $audio = $st;
            }
        }
        $media = $m['Media'][0] ?? [];
        $res = (string)($media['videoResolution'] ?? '');
        $ts = $m['TranscodeSession'] ?? null;
        $mode = $ts === null ? 'Direct Play' : (in_array($ts['videoDecision'] ?? '', ['copy', 'directplay'], true) ? 'Direct Stream' : 'Transcode');
        return [
            'source'  => 'Plex',
            'state'   => $state,
            'title'   => $episode ? (string)($m['grandparentTitle'] ?? '') : (string)($m['title'] ?? ''),
            'sub'     => $episode ? sprintf('S%02dE%02d · %s', (int)($m['parentIndex'] ?? 0), (int)($m['index'] ?? 0), (string)($m['title'] ?? '')) : '',
            'year'    => (string)($m['year'] ?? ''),
            'genres'  => implode(', ', array_slice(array_map(static fn($g) => (string)($g['tag'] ?? ''), $m['Genre'] ?? []), 0, 3)),
            'rating'  => (string)($m['contentRating'] ?? ''),
            'summary' => (string)($m['summary'] ?? ''),
            'user'    => (string)($m['User']['title'] ?? ''),
            'pos'     => (int)(($m['viewOffset'] ?? 0) / 1000),
            'dur'     => (int)(($m['duration'] ?? 0) / 1000),
            'audio'   => $this->AudioText((string)($audio['language'] ?? ''), (string)($audio['codec'] ?? ''), (int)($audio['channels'] ?? 0)),
            'video'   => trim(strtoupper((string)($media['videoCodec'] ?? '')) . ' ' . (ctype_digit($res) ? $res . 'p' : strtoupper($res))),
            'mode'    => $mode,
            'poster'  => $images ? $this->ImageData((string)($episode ? ($m['grandparentThumb'] ?? $m['thumb'] ?? '') : ($m['thumb'] ?? '')), false) : '',
            'art'     => $images ? $this->ImageData((string)($m['art'] ?? $m['grandparentArt'] ?? ''), true) : '',
            'th'      => (string)($episode ? ($m['grandparentThumb'] ?? $m['thumb'] ?? '') : ($m['thumb'] ?? '')),
            'ar'      => (string)($m['art'] ?? $m['grandparentArt'] ?? ''),
            // 2.7.2: key for „similar titles“ (series for episodes)
            'k'       => (string)($episode ? ($m['grandparentRatingKey'] ?? '') : ($m['ratingKey'] ?? '')),
        ];
    }

    /** Jellyfin session of the configured device as display data (null = none or not configured). */
    private function NowPlayingJellyfin(bool $images = true): ?array
    {
        $main = $this->JF();   // Jellyfin as media server: selected player; otherwise optional additional Jellyfin server
        $url = rtrim(trim($main ? $this->P('ServerURL') : $this->ReadPropertyString('JellyfinURL')), '/');
        $key = trim($main ? $this->P('Token') : $this->ReadPropertyString('JellyfinKey'));
        if ($url === '' || $key === '') {
            return null;
        }
        [$c, $b] = $this->JellyfinGet($url . '/Sessions?activeWithinSeconds=120', $key);
        if ($c !== 200) {
            return null;
        }
        $device = trim($this->ReadPropertyString('JellyfinDevice'));
        $s = null;
        foreach (json_decode($b, true) ?: [] as $x) {
            if (empty($x['NowPlayingItem'])) {
                continue;
            }
            if ($main ? (string)($x['DeviceId'] ?? '') === $this->P('PlayerID')
                : ($device === '' || stripos((string)($x['DeviceName'] ?? ''), $device) !== false)) {
                $s = $x;
                break;
            }
        }
        if ($s === null) {
            return null;
        }
        $it = $s['NowPlayingItem'];
        if ($main && !$this->showLocked && $this->Locked($this->JfLibrary((string)($it['Id'] ?? '')))) {
            return ['locked' => true, 'state' => !empty($s['PlayState']['IsPaused']) ? 'paused' : 'playing'];
        }
        $ps = $s['PlayState'] ?? [];
        $episode = ($it['Type'] ?? '') === 'Episode';
        $audio = null;
        $vid = null;
        foreach ($it['MediaStreams'] ?? [] as $st) {
            if (($st['Type'] ?? '') === 'Video' && $vid === null) {
                $vid = $st;
            }
            if (($st['Type'] ?? '') === 'Audio' && (($st['Index'] ?? -1) === ($ps['AudioStreamIndex'] ?? -2) || ($audio === null && !empty($st['IsDefault'])))) {
                $audio = $st;
            }
        }
        $height = (int)($vid['Height'] ?? $it['Height'] ?? 0);
        $method = (string)($ps['PlayMethod'] ?? '');
        $image = (string)($episode ? ($it['SeriesId'] ?? $it['Id'] ?? '') : ($it['Id'] ?? ''));
        return [
            'source'  => 'Jellyfin',
            'state'   => !empty($ps['IsPaused']) ? 'paused' : 'playing',
            'title'   => $episode ? (string)($it['SeriesName'] ?? '') : (string)($it['Name'] ?? ''),
            'sub'     => $episode ? sprintf('S%02dE%02d · %s', (int)($it['ParentIndexNumber'] ?? 0), (int)($it['IndexNumber'] ?? 0), (string)($it['Name'] ?? '')) : '',
            'year'    => (string)($it['ProductionYear'] ?? ''),
            'genres'  => implode(', ', array_slice((array)($it['Genres'] ?? []), 0, 3)),
            'rating'  => (string)($it['OfficialRating'] ?? ''),
            'summary' => (string)($it['Overview'] ?? ''),
            'user'    => (string)($s['UserName'] ?? ''),
            'pos'     => (int)(($ps['PositionTicks'] ?? 0) / 10000000),
            'dur'     => (int)(($it['RunTimeTicks'] ?? 0) / 10000000),
            'audio'   => $this->AudioText((string)($audio['Language'] ?? ''), (string)($audio['Codec'] ?? ''), (int)($audio['Channels'] ?? 0)),
            'video'   => trim(strtoupper((string)($vid['Codec'] ?? '')) . ($height >= 2000 ? ' 4K' : ($height > 0 ? ' ' . $height . 'p' : ''))),
            'mode'    => $method === 'Transcode' ? 'Transcode' : ($method === 'DirectStream' ? 'Direct Stream' : 'Direct Play'),
            'poster'  => $images ? $this->JellyfinImage($url, $key, $image, false) : '',
            'art'     => $images ? $this->JellyfinImage($url, $key, $image, true) : '',
            // paths for the hook image route (only when Jellyfin is a media server of this instance)
            'th'      => $main ? ($episode ? (!empty($it['SeriesPrimaryImageTag']) ? 'jf/' . ($it['SeriesId'] ?? '') . '/Primary/' . $it['SeriesPrimaryImageTag'] : '')
                : (!empty($it['ImageTags']['Primary']) ? 'jf/' . ($it['Id'] ?? '') . '/Primary/' . $it['ImageTags']['Primary'] : '')) : '',
            'ar'      => $main ? (!empty($it['BackdropImageTags'][0]) ? 'jf/' . ($it['Id'] ?? '') . '/Backdrop/' . $it['BackdropImageTags'][0]
                : (!empty($it['ParentBackdropImageTags'][0]) ? 'jf/' . ($it['ParentBackdropItemId'] ?? '') . '/Backdrop/' . $it['ParentBackdropImageTags'][0] : '')) : '',
            // 2.7.2: key for „similar titles“ (series for episodes), only when Jellyfin is a media server of this instance
            'k'       => $main ? (string)($episode ? ($it['SeriesId'] ?? '') : ($it['Id'] ?? '')) : '',
        ];
    }

    /** @return array{0:int,1:string} */
    private function JellyfinGet(string $url, string $key, int $timeout = 5): array
    {
        return $this->Http('GET', $url, '', ['Accept: application/json',
            'Authorization: MediaBrowser Token="' . $key . '"'], $timeout);
    }

    private function JellyfinImage(string $url, string $key, string $id, bool $background): string
    {
        if (!preg_match('/^[0-9a-f-]{16,40}$/i', $id)) {
            return '';
        }
        $file = $this->Dir() . ($background ? 'jn_' : 'jp_') . md5($id) . '.jpg';
        if (!is_file($file)) {
            [$c, $b] = $this->JellyfinGet($url . '/Items/' . rawurlencode($id) . '/Images/'
                . ($background ? 'Backdrop?fillWidth=720&fillHeight=405&quality=75' : 'Primary?fillHeight=450&fillWidth=300&quality=85'), $key, 10);
            if ($c !== 200 || strlen($b) < 100) {
                return '';
            }
            file_put_contents($file . '.tmp', $b);
            rename($file . '.tmp', $file);
        }
        return 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents($file));
    }

    /** "German, AC3 5.1" */
    private function AudioText(string $language, string $codec, int $channels): string
    {
        $names = ['deu' => 'Deutsch', 'ger' => 'Deutsch', 'eng' => 'English', 'fra' => 'Français', 'fre' => 'Français', 'spa' => 'Español', 'ita' => 'Italiano'];
        $language = $names[strtolower($language)] ?? $language;
        return trim($language . ', ' . strtoupper($codec) . ($channels > 0 ? ' ' . ($channels > 2 ? ($channels - 1) . '.1' : $channels . '.0') : ''), ', ');
    }

    /** Checks the Jellyfin connection (form button). */
    public function TestJellyfin(): string
    {
        $url = rtrim(trim($this->ReadPropertyString('JellyfinURL')), '/');
        if ($url === '' || trim($this->ReadPropertyString('JellyfinKey')) === '') {
            return $this->Translate('Please enter the Jellyfin address and API key and apply.');
        }
        [$c, $b] = $this->JellyfinGet($url . '/Sessions?activeWithinSeconds=600', trim($this->ReadPropertyString('JellyfinKey')));
        if ($c !== 200) {
            return sprintf($this->Translate('Jellyfin not reachable or API key wrong (HTTP %d).'), $c);
        }
        $lines = [];
        foreach (json_decode($b, true) ?: [] as $x) {
            $lines[] = '• ' . ($x['DeviceName'] ?? '?') . ' (' . ($x['Client'] ?? '?') . ')' . (!empty($x['NowPlayingItem']) ? ' – ▶ ' . ($x['NowPlayingItem']['Name'] ?? '') : '');
        }
        return $this->Translate('Jellyfin connected. Active devices:') . "\n" . ($lines !== [] ? implode("\n", array_unique($lines)) : '–');
    }

    /** Poster (300×450) or background (720×405) as data URI, cached on disk. */
    private function ImageData(string $path, bool $background): string
    {
        if (!preg_match('#^/library/metadata/\d+/(thumb|art)/\d+$#', $path)) {
            return '';
        }
        $file = $this->Dir() . ($background ? 'n_' : 'p_') . md5($path) . '.jpg';
        if (!is_file($file)) {
            $size = $background ? 'width=720&height=405' : 'width=300&height=450';
            [$c, $b] = $this->Plex('/photo/:/transcode?' . $size . '&minSize=1&upscale=1&url=' . rawurlencode($path), 'GET', false, 10);
            if ($c !== 200 || strlen($b) < 100) {
                return '';
            }
            file_put_contents($file . '.tmp', $b);
            rename($file . '.tmp', $file);
        }
        return 'data:image/jpeg;base64,' . base64_encode((string)file_get_contents($file));
    }

    private function MinutesText(int $min): string
    {
        return $min >= 60 ? sprintf('%d h %d min', intdiv($min, 60), $min % 60) : $min . ' min';
    }

    private function Clock(int $sec): string
    {
        return $sec >= 3600 ? sprintf('%d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60) : sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
    }

    // ------------------------------------------------------------------ Helpers

    private function State(string $text, bool $busy): void
    {
        $this->WriteAttributeString('State', (string)json_encode(['text' => $text, 'busy' => $busy, 'ts' => time()], JSON_UNESCAPED_UNICODE));
        if ($this->GetValue('Status') !== $text) {
            $this->SetValue('Status', $text);
        }
    }

    private function HookPath(): string
    {
        $p = '/' . trim(preg_replace('#[^A-Za-z0-9_/-]#', '', $this->ReadPropertyString('HookPath')), '/');
        if (!str_starts_with($p, '/hook/')) {
            $p = '/hook' . $p;
        }
        return $p;
    }

    /**
     * Registers the hook at the WebHook control (and removes a previously used path of this instance).
     * Returns false if the path already belongs to another existing instance – that hook is never taken over.
     */
    private function UpdateHook(): bool
    {
        $ids = IPS_GetInstanceListByModuleID('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}');
        if (count($ids) === 0) {
            return true;
        }
        $old = $this->ReadAttributeString('RegisteredHook');
        $new = $this->HookPath();
        $hooks = json_decode((string)IPS_GetProperty($ids[0], 'Hooks'), true) ?: [];
        foreach ($hooks as $h) {
            $target = (int)($h['TargetID'] ?? 0);
            if ($h['Hook'] === $new && $target !== $this->InstanceID && $target > 0 && IPS_ObjectExists($target)) {
                $this->SendDebug('Hook', "$new belongs to #$target – not taken over", 0);
                return false;
            }
        }
        $result = [];
        $found = false;
        foreach ($hooks as $h) {
            if ($h['Hook'] === $new) {
                if ($found) {
                    continue;
                }
                $h['TargetID'] = $this->InstanceID;
                $found = true;
            } elseif ($old !== '' && $h['Hook'] === $old && (int)$h['TargetID'] === $this->InstanceID) {
                continue;
            }
            $result[] = $h;
        }
        if (!$found) {
            $result[] = ['Hook' => $new, 'TargetID' => $this->InstanceID];
        }
        if ($result !== $hooks) {
            IPS_SetProperty($ids[0], 'Hooks', (string)json_encode($result));
            IPS_ApplyChanges($ids[0]);
        }
        $this->WriteAttributeString('RegisteredHook', $new);
        return true;
    }

    private function Frame(bool $minHeight = true): string
    {
        // HTMLBox needs a minimum height; the tile always has its own size (min-height would add an outer scrollbar)
        return '<iframe src="' . htmlspecialchars($this->HookPath()) . '" style="width:100%;height:100%;'
            . ($minHeight ? 'min-height:640px;' : '') . 'border:0;display:block;background:#10161c"></iframe>';
    }

    private function Page(): string
    {
        $sections = array_map(static fn($s) => ['k' => $s['k'], 'typ' => $s['typ'], 'titel' => $s['titel'], 'gruppe' => $s['gruppe'],
            'unter' => $s['unter'], 'lock' => $s['lock']], $this->Sections());
        $server = trim($this->P('ServerTitle'));
        if ($server === '') {
            $server = $this->ServerInfo()['name'] ?? $this->Srv();
        }
        $words = ['Loading …', 'Plex not reachable', 'No titles', 'Search titles …', 'A – Z', 'Newest', 'Year', 'Rating', 'Unwatched', 'All genres', 'Collection', 'Collection %s', '%d films',
            'This category is protected.', 'Enter code', 'Enter security code', 'No connection', 'Play on TV', 'Resume', 'From the start',
            'Continue', 'Play', 'Season', 'Seasons', 'Episodes', 'watched', 'Genre', 'Director', 'Starring', 'at', 'remaining', 'titles',
            'No episodes', 'Loading episodes …', 'Command not received (Plex app open?)', 'TV on', 'TV off', 'Ready', 'Lock again',
            'Library on %s with %s', 'Pause', 'Stop', 'Continue playback', 'server not responding – last list',
            'Covers', 'Small covers', 'Large covers', 'List', 'Shelves', 'Continue watching', 'Recently added', 'All titles',
            'Page %d / %d', 'Previous page', 'Next page', 'Duration', 'Playing on %s', 'Paused', 'Ends at %s', 'Not yet watched', '%s left',
            'Open %s on TV', 'Start in %s', 'The app opens – please search for the title there.', 'Titles: TMDB · availability: JustWatch', 'TMDB not reachable or API key wrong'];
        $l = [];
        foreach ($words as $w) {
            $l[$w] = $this->TS($w);
        }
        $main = $this->ReadPropertyInteger('ServerType') === 1 ? 'Jellyfin' : 'Plex';
        $cfg = json_encode([
            'srv'   => strtolower($this->Srv()),
            's'     => $this->alt ? 1 : 0,
            'sw'    => $this->AltOn() ? [$main, $main === 'Plex' ? 'Jellyfin' : 'Plex'] : [],
            'hook'  => $this->HookPath(),
            'sek'   => $sections,
            'sort'  => $this->ReadPropertyString('DefaultSort'),
            'title' => sprintf($l['Library on %s with %s'], '<b>' . htmlspecialchars($server) . '</b>', '<b>' . htmlspecialchars($this->PlayerName()) . '</b>'),
            'tv'    => $this->PlayerName(),
            'hs'    => $this->ReadPropertyInteger('HeaderStyle'),
            'vd'    => $this->ReadPropertyString('ViewDefault'),
            'vo'    => array_keys(array_filter(['c' => true, 's' => $this->ReadPropertyBoolean('ViewSmall'), 'l' => $this->ReadPropertyBoolean('ViewLarge'),
                'li' => $this->ReadPropertyBoolean('ViewList'), 'r' => $this->ReadPropertyBoolean('ViewShelves')])),
            'nav'   => $this->ReadPropertyInteger('Navigation'),
            'cs'    => $this->ReadPropertyInteger('ColorScheme'),
            'rm'    => $this->ReadPropertyBoolean('RemoteTile') || $this->ReadPropertyInteger('PowerMode') >= 5,
            'l'     => $l,
        ],JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        return str_replace('/*CFG*/', 'var CFG=' . $cfg . ';', (string)file_get_contents(__DIR__ . '/page.html'));
    }
}
