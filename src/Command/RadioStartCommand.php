<?php
namespace App\Command;

use App\DTO\DjContext;
use App\Entity\AlarmEvent;
use App\Entity\DjAnnouncement;
use App\Entity\SongRequest;
use App\Entity\Track;
use App\Repository\ColleagueRepository;
use App\Repository\DjAnnouncementRepository;
use App\Repository\PlaylistRepository;
use App\Repository\SongRequestRepository;
use App\Repository\ThemeThursdayOptionRepository;
use App\Repository\ThemeVoteRepository;
use App\Repository\TrackRepository;
use App\Service\DjScriptService;
use App\Service\JiraService;
use App\Service\RadioStateService;
use App\Service\RemoteRadioService;
use App\Service\SonosApiService;
use App\Service\SonosService;
use App\Service\SpotifyService;
use App\Service\TextToSpeechService;
use App\Service\NewsService;
use App\Service\WeatherService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'radio:start', description: 'Start the autonomous radio station')]
class RadioStartCommand extends Command
{
    private string  $playbackMethod     = 'upnp';
    private bool    $sonosApiBroken     = false;
    private bool    $running            = true;
    private bool    $skipCurrent        = false;
    private bool    $paused             = false;
    private bool    $shouldRestart      = false;
    private ?string $launchDevice       = null;
    private ?array  $currentTrack       = null;
    private bool    $useSonosForDjClips = false;
    private ?int    $lastSpotifyVolume  = null;
    private string  $activeDeviceName   = '';

    // Tracks which time-event types have been played today (type => 'YYYY-MM-DD')
    private array $playedTimeEvents = [];

    // Birthday announcements queued to play at the next song boundary
    // Each entry: ['name' => string, 'picture' => ?string, 'uri' => string]
    private array $pendingBirthdays = [];

    private int $tracksSinceDj   = 0;
    private int $djEveryNTracks  = 2;

    private int $tracksSinceCommercial = 0; // first break after commercialsEveryNTracks songs, not right after start
    private int $commercialsEveryNTracks = 4;
    private ?string $lastCommercial = null; // never play the same commercial twice in a row

    // Pre-generated DJ clip for the next track (generated during current track playback)
    private ?string $preGeneratedDjUrl  = null;
    private ?string $preGeneratedDjText = null;
    private ?string $preGeneratedDjType = 'between_tracks';
    /** Clip of a scheduled moment (news, weather, …) made during the previous track; see pregenerateTimeEvent(). */
    private ?array  $preGeneratedTimeEvent = null;

    // Built in constructor so WEATHER_HOUR can be injected: [hour, day-of-week, type]
    private array $timeEvents;

    public function __construct(
        private SpotifyService $spotify,
        private SonosService $sonos,
        private SonosApiService $sonosApi,
        private DjScriptService $djService,
        private TextToSpeechService $tts,
        private TrackRepository $trackRepository,
        private DjAnnouncementRepository $djAnnouncementRepository,
        private SongRequestRepository $songRequestRepository,
        private EntityManagerInterface $em,
        private RadioStateService $radioState,
        private RemoteRadioService $remote,
        private WeatherService $weather,
        private NewsService $news,
        private ColleagueRepository $colleagueRepository,
        private PlaylistRepository $playlistRepository,
        private ThemeThursdayOptionRepository $themeThursdayOptionRepository,
        private ThemeVoteRepository $themeVoteRepository,
        private HttpClientInterface $httpClient,
        private JiraService $jira,
        private string $projectDir,
        private string $spotifyDeviceName = 'PHPSD',
        private int $weatherHour = 12,
        private int $weatherMinute = 20,
        private string $djClipIp = '',
        private bool $alarmLedsEnabled = false,
        private string $alarmLedsPython = '/usr/bin/python3',
        private int $djClipVolumeBoost = 0,
        private float $djClipLoudness = -14.0,
    ) {
        parent::__construct();

        // Each entry: [hour, minute, day-of-week|null, type]
        $this->timeEvents = [
            [$this->weatherHour, $this->weatherMinute, null,  'weather'],
            [9,                  0,                    null,  'morning'],
            [10,                 0,                    null,  'news'],
            [11,                 0,                    null,  'birthday'],
            [12,                 0,                    null,  'news'],
            [12,                 0,                    null,  'lunch'],
            [14,                 0,                    null,  'news'],
            [14,                 0,                    null,  'afternoon'],
            [15,                 0,                    null,  'ranking'],
            [16,                 0,                    null,  'news'],
            [16,                 0,                    'Fri', 'friday_afternoon'],
            [17,                 0,                    null,  'end_of_day'],
        ];
    }

    public static function pidFile(): string
    {
        return '/var/www/srs-radio/var/radio.pid';
    }

    public static function logFile(): string         { return '/var/www/srs-radio/var/radio.log'; }
    public static function skipFlagFile(): string    { return '/var/www/srs-radio/var/radio-skip.flag'; }
    public static function pauseFlagFile(): string   { return '/var/www/srs-radio/var/radio-pause.flag'; }
    public static function stopFlagFile(): string    { return '/var/www/srs-radio/var/radio-stop.flag'; }
    public static function restartFlagFile(): string { return '/var/www/srs-radio/var/radio-restart.flag'; }
    public static function launchFile(): string      { return '/var/www/srs-radio/var/radio-launch.json'; }
    /** Watched by srs-radio-start.path: writing it makes systemd start the radio service */
    public static function startFlagFile(): string   { return '/var/www/srs-radio/var/radio-start.flag'; }

    /** Exit code that makes systemd start the service again (RestartForceExitStatus) */
    public const EXIT_RESTART = 75;

    /** Whether the radio is set up as systemd service (deploy/systemd), so starting goes through systemd */
    public static function systemdUnitInstalled(): bool
    {
        return file_exists('/etc/systemd/system/srs-radio.service');
    }

    /** Whether this process was started by systemd */
    private static function runsUnderSystemd(): bool
    {
        return getenv('INVOCATION_ID') !== false;
    }

    /**
     * Whether a process exists. Signal 0 to another user's process fails with EPERM although
     * it runs: the web server (www-data) asking about a radio of root or srs, or the other way round.
     */
    public static function isAlive(int $pid): bool
    {
        return $pid > 0 && (posix_kill($pid, 0) || posix_get_last_error() === 1 /* EPERM */);
    }

    /**
     * Find all running radio:start processes by inspecting the process list.
     * This works even when the PID file is missing or stale.
     *
     * Only real PHP processes are matched: shell wrappers (e.g. the "bash -c"
     * used by SSH/daemon spawning) have the pattern in their command line too,
     * but must never be mistaken for a running radio.
     *
     * @return list<int>
     */
    public static function findRunningPids(): array
    {
        if (!function_exists('exec') || !function_exists('posix_kill')) {
            return [];
        }
        $output = [];
        $resultCode = 0;
        exec('pgrep -f "[b]in/console radio:start" 2>/dev/null', $output, $resultCode);
        if ($resultCode !== 0 || empty($output)) {
            return [];
        }
        $myPid = getmypid();
        $pids = [];
        foreach ($output as $line) {
            $pid = (int) trim($line);
            if ($pid <= 0 || $pid === $myPid) {
                continue;
            }
            if (!self::isAlive($pid)) {
                continue;
            }
            if (!self::isPhpProcess($pid)) {
                continue;
            }
            $pids[] = $pid;
        }
        return $pids;
    }

    /** $path becomes $path.1, $path.1 becomes $path.2 and so on; the oldest beyond $keep goes */
    private static function rotateLog(string $path, int $keep): void
    {
        if (!file_exists($path) || filesize($path) === 0) {
            return;
        }
        @unlink($path . '.' . $keep);
        for ($i = $keep - 1; $i >= 1; $i--) {
            if (file_exists($path . '.' . $i)) {
                @rename($path . '.' . $i, $path . '.' . ($i + 1));
            }
        }
        @rename($path, $path . '.1');
    }

    private static function isPhpProcess(int $pid): bool
    {
        $commFile = "/proc/$pid/comm";
        if (!is_readable($commFile)) {
            return false;
        }
        $comm = trim((string) file_get_contents($commFile));
        return $comm !== '' && str_starts_with($comm, 'php');
    }

    private function checkSignals(): void
    {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
        if (file_exists(self::skipFlagFile())) {
            @unlink(self::skipFlagFile());
            $this->skipCurrent = true;
        }
        if (file_exists(self::restartFlagFile())) {
            @unlink(self::restartFlagFile());
            $this->shouldRestart = true;
            $this->running       = false;
            return;
        }
        if (file_exists(self::stopFlagFile())) {
            @unlink(self::stopFlagFile());
            $this->running = false;
            return;
        }
        if (file_exists($this->projectDir . '/var/jira-alarm.json')) {
            // Don't handle here - let the main loop handle it to avoid reentrancy
            // Just ensure we don't stay paused if alarm comes in
            if ($this->paused) {
                $this->paused = false;
                $this->doResumeBackend();
            }
        }
        $shouldBePaused = file_exists(self::pauseFlagFile());
        if ($shouldBePaused && !$this->paused) {
            $this->paused = true;
            $this->doPauseBackend();
        } elseif (!$shouldBePaused && $this->paused) {
            $this->paused = false;
            $this->doResumeBackend();
        }
    }

    private function doPauseBackend(): void
    {
        try {
            if ($this->playbackMethod === 'spotify_connect') {
                $this->spotify->pause();
            } elseif ($this->sonosApi->getGroupId()) {
                $this->sonosApi->pause();
            } else {
                $this->sonos->pause();
            }
        } catch (\Throwable) {}
    }

    private function doResumeBackend(): void
    {
        try {
            if ($this->playbackMethod === 'spotify_connect') {
                $this->spotify->resume();
            } elseif ($this->sonosApi->getGroupId()) {
                $this->sonosApi->resume();
            } else {
                $this->sonos->resume();
            }
        } catch (\Throwable) {}
    }

    protected function configure(): void
    {
        $this
            ->addOption('start-at', null, InputOption::VALUE_OPTIONAL, 'Start time (HH:MM), e.g. 10:00. Omit to start immediately.')
            ->addOption('device',   null, InputOption::VALUE_OPTIONAL,  'Spotify device name to play on (see radio:devices). Omit to use Sonos.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Ensure external commands (edge-tts, piper, ffmpeg, ffprobe, ip) are
        // found regardless of how the process was launched (CLI vs admin page).
        putenv('PATH=' . implode(':', array_unique(array_filter([
            '/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/usr/bin', '/sbin', '/bin',
            getenv('PATH'),
        ]))));

        // Enable async signals so SIGTERM/SIGINT are handled immediately even
        // during blocking operations (sleep, HTTP calls, etc.).
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }

        // Try to detect a running radio process even when the PID file is
        // missing (e.g. deleted externally, or started by another mechanism).
        $existingPids = self::findRunningPids();
        if (!empty($existingPids)) {
            $thisPid = getmypid();
            $others  = array_values(array_filter($existingPids, fn(int $p) => $p !== $thisPid));
            if (!empty($others)) {
                (new SymfonyStyle($input, $output))->error(sprintf(
                    'Radio is already running (PID(s): %s). Run "bin/console radio:stop" first.',
                    implode(', ', $others),
                ));
                return Command::FAILURE;
            }
        }

        // Refuse to start if another instance is already running (PID file check).
        $pidFile = self::pidFile();
        if (file_exists($pidFile)) {
            $existingPid = (int) trim(file_get_contents($pidFile));
            if ($existingPid > 0 && posix_kill($existingPid, 0)) {
                (new SymfonyStyle($input, $output))->error(sprintf(
                    'Radio is already running (PID %d). Run "bin/console radio:stop" first.',
                    $existingPid,
                ));
                return Command::FAILURE;
            }
            // Stale PID file — previous run crashed without cleanup.
            @unlink($pidFile);
        }

        // Refuse to start when the radio is already running on the remote host.
        $remoteStatus = $this->remote->status();
        if ($remoteStatus['configured'] ?? false) {
            if ($remoteStatus['reachable'] ?? false) {
                if ($remoteStatus['running'] ?? false) {
                    (new SymfonyStyle($input, $output))->error(sprintf(
                        'Radio is already running on %s (PID %s). Run "bin/console radio:remote stop" first.',
                        $remoteStatus['name'],
                        $remoteStatus['pid'],
                    ));
                    return Command::FAILURE;
                }
                (new SymfonyStyle($input, $output))->note(sprintf(
                    'Checked %s — no radio running there.',
                    $remoteStatus['name'],
                ));
            } else {
                (new SymfonyStyle($input, $output))->warning(sprintf(
                    'Remote host %s is not reachable — could not verify whether the radio is already running there.',
                    $this->remote->getName(),
                ));
            }
        }

        // Write PID file early so the process is always discoverable, even if
        // the lengthy setup below fails partway through.
        $myPid = getmypid();
        file_put_contents($pidFile, (string) $myPid);

        // Tee all output to the log file so the admin page always reflects the current run,
        // regardless of whether the radio was started from the terminal or the admin page.
        // The previous runs stay as radio.log.1 … radio.log.7, so an incident can still be looked up later
        self::rotateLog(self::logFile(), 7);
        $logFh     = fopen(self::logFile(), 'w');
        $teeOutput = $this->createTeeOutput($output, $logFh);
        $io        = new SymfonyStyle($input, $teeOutput);
        $io->title('SRS FM — Autonomous Radio Station');
        $io->writeln(sprintf(
            'Started %s as %s, PID %d%s',
            (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam')))->format('l j F Y H:i'),
            function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user(),
            $myPid,
            self::runsUnderSystemd() ? ' (systemd)' : '',
        ));

        // Set up signal handlers early so SIGTERM/SIGINT are caught even
        // during device discovery and other potentially-long setup calls.
        if (function_exists('pcntl_signal')) {
            $stop = function () use ($io): void {
                $io->writeln("\n<comment>Stopping...</comment>");
                $this->running = false;
            };
            pcntl_signal(SIGINT,  $stop);
            pcntl_signal(SIGTERM, $stop);
            pcntl_signal(SIGUSR1, function () use ($io): void {
                $io->writeln("\n<comment>Skip...</comment>");
                $this->skipCurrent = true;
            });
        }

        $this->clearDjSounds();

        $deviceName = $input->getOption('device');
        // systemd starts without options: use the device of the previous run, as the admin page's start did
        if ($deviceName === null && self::runsUnderSystemd() && file_exists(self::launchFile())) {
            $deviceName = json_decode((string) file_get_contents(self::launchFile()), true)['device'] ?? null;
        }
        $this->launchDevice = $deviceName;
        if ($deviceName !== null) {
            $this->activeDeviceName = $deviceName;
            $io->writeln(sprintf('<info>Spotify Connect modus:</info> %s', $deviceName));
            $deviceId = $this->waitForSpotifyDevice($io, $deviceName);
            $this->spotify->setDeviceId($deviceId);
            $this->playbackMethod = 'spotify_connect';

            // Route DJ clips through Sonos when the Spotify Connect device IS a Sonos speaker
            try {
                $sonosRoom = $this->sonos->getRoomName();
                if ($sonosRoom && strcasecmp(trim($deviceName), trim($sonosRoom)) === 0) {
                    $groupId = $this->sonosApi->discoverGroup($sonosRoom);
                    $this->useSonosForDjClips = true;
                    $io->writeln(sprintf('<info>DJ clips via Sonos:</info> %s%s', $sonosRoom, $groupId ? ' (API)' : ' (UPnP)'));
                } else {
                    // Device may be a different Sonos speaker — try Sonos API first, then UPnP topology
                    $groupId = $this->sonosApi->discoverGroup($deviceName);
                    if ($groupId) {
                        $this->useSonosForDjClips = true;
                        if ($ip = $this->sonosApi->getPlayerIp()) {
                            $this->sonos->setIp($ip);
                        }
                        $io->writeln(sprintf('<info>DJ clips via Sonos API:</info> %s', $deviceName));
                    } elseif ($ip = $this->sonos->findDeviceIp($deviceName)) {
                        $this->sonos->setIp($ip);
                        $this->useSonosForDjClips = true;
                        $io->writeln(sprintf('<info>DJ clips via Sonos UPnP:</info> %s (%s)', $deviceName, $ip));
                    }
                }
            } catch (\Throwable) {}

            // DJ_CLIP_IP fallback: runs independently so a missing/unreachable SONOS_IP doesn't block it
            if (!$this->useSonosForDjClips && $this->djClipIp !== '') {
                try {
                    if ($this->sonos->discoverDlnaDevice($this->djClipIp)) {
                        $this->useSonosForDjClips = true;
                        $io->writeln(sprintf('<info>DJ clips via DLNA:</info> %s (%s)', $deviceName, $this->djClipIp));
                    }
                } catch (\Throwable) {}
            }
        } else {
            $this->connectSonos($io);
            $this->useSonosForDjClips = true;
        }

        // Detect server URL using the DJ device IP so clips land on the right subnet.
        $djTargetIp = $this->sonosApi->getPlayerIp()
            ?: ($this->sonos->getIp() ?: ($this->djClipIp ?: ''));
        $this->autoDetectServerUrl($io, $djTargetIp);
        $this->prepareCommercials($io);

        $startAt = $input->getOption('start-at');
        if ($startAt !== null) {
            $this->radioState->setWaiting($startAt);
            $this->waitUntil($startAt, $io);
        }

        $this->radioState->setPlaying();
        file_put_contents(self::pidFile(), getmypid());
        file_put_contents(self::launchFile(), json_encode(['device' => $this->launchDevice]));

        // Pre-pick two tracks: first to play immediately, second to show as "next" from the start.
        $nextTrack     = $this->pickTrack($io);
        $nextNextTrack = $nextTrack ? $this->pickTrack($io, [$nextTrack['id']]) : null;
        $wasPreQueued  = false;

        while ($this->running) {
            $this->checkSignals();

            if (file_exists($this->projectDir . '/var/jira-alarm.json')) {
                $this->handleJiraAlarm($io);
                continue;
            }

            $track = $nextTrack;

            if (!$track) {
                $io->warning('No tracks available. Retrying in 30s...');
                sleep(30);
                $nextTrack     = $this->pickTrack($io);
                $nextNextTrack = $nextTrack ? $this->pickTrack($io, [$nextTrack['id']]) : null;
                continue;
            }

            if (!$this->running) {
                break;
            }

            // Play any pending listener notes (submitted via the user dashboard)
            $this->playListenerNoteIfPending($io);

            // Play any birthday announcements queued by the 11:00 time event
            if (!empty($this->pendingBirthdays)) {
                // Discard pre-generated DJ clip — birthday will play a song and re-pick next track
                $this->discardPregenerated();
                $wasPreQueued = false;
                foreach ($this->pendingBirthdays as $birthday) {
                    $this->playBirthdayAnnouncement($birthday, $io);
                }
                $this->pendingBirthdays = [];
                $this->skipCurrent = false;
            }

            // Play an approved song request before the next regular track
            if ($this->playApprovedSongRequest($io)) {
                // Discard any pre-generated DJ intro — it was written for a different song
                $this->discardPregenerated();
                $nextTrack     = $this->pickTrack($io);
                $nextNextTrack = $nextTrack ? $this->pickTrack($io, [$nextTrack['id']]) : null;
                $wasPreQueued  = false;
                continue;
            }

            // Run scheduled time events (news/weather/etc.) only when no approved song
            // request is pending — otherwise their DJ clip stacks with the request clip.
            $timeEventPlayed = $this->playTimeEventIfScheduled($io, $nextTrack);

            // The time event clip already announced the next song — discard the separate intro.
            if ($timeEventPlayed && $this->preGeneratedDjUrl !== null) {
                $this->tts->delete($this->preGeneratedDjUrl);
                $this->preGeneratedDjUrl  = null;
                $this->preGeneratedDjText = null;
                $this->preGeneratedDjType = 'between_tracks';
            }

            // DLNA/UPnP clips call SetAVTransportURI, which wipes the pre-queued next track.
            // Reset wasPreQueued so the main loop explicitly starts the track rather than
            // assuming Sonos auto-transitioned to it.
            if ($timeEventPlayed && !$this->sonosApi->getGroupId()) {
                $wasPreQueued = false;
            }

            // Play pre-generated DJ intro for the upcoming track.
            // The clip was generated during the previous track's playback.
            if ($this->preGeneratedDjUrl !== null && $nextTrack !== null) {
                $io->writeln('<info>DJ:</info> ' . $this->preGeneratedDjText);
                if (!$this->useSonosForDjClips) {
                    $this->playDjClipViaBrowser($this->preGeneratedDjUrl, $io);
                } else {
                    $djDurationMs = (int) ($this->tts->getDuration($this->preGeneratedDjUrl) * 1000);
                    $this->radioState->setTrack('DJ Sander', 'SRS FM', $djDurationMs);
                    try {
                        $preLoaded = $this->playDjClipViaSonos($this->preGeneratedDjUrl, $io, $nextTrack);
                        if (!$this->skipCurrent) {
                            $this->em->persist(new DjAnnouncement($this->preGeneratedDjText, $this->preGeneratedDjUrl, $this->preGeneratedDjType));
                            if ($preLoaded) {
                                $wasPreQueued = true;
                            }
                        }
                    } catch (\Throwable $e) {
                        $io->warning('DJ afspelen mislukt: ' . $e->getMessage());
                    }
                    $this->skipCurrent = false;
                }
                $this->tts->delete($this->preGeneratedDjUrl);
                $this->preGeneratedDjUrl  = null;
                $this->preGeneratedDjText = null;
                $this->preGeneratedDjType = 'between_tracks';
            }

            $io->section(sprintf('Now playing: %s — %s', $track['title'], $track['artist']));

            if (!$wasPreQueued) {
                try {
                    $this->playTrack($track, $io);
                } catch (\Throwable $e) {
                    $io->error('Playback error: ' . $e->getMessage());
                    // Discard pre-generated DJ clip since track changed
                    $this->discardPregenerated();
                    sleep(10);
                    $nextTrack     = $this->pickTrack($io);
                    $nextNextTrack = $nextTrack ? $this->pickTrack($io, [$nextTrack['id']]) : null;
                    $wasPreQueued  = false;
                    continue;
                }
            } else {
                $io->writeln('<comment>→ Sonos auto-transition</comment>');
            }
            $wasPreQueued       = false;
            $this->currentTrack = $track;
            $this->radioState->setPlaybackMethod($this->playbackMethod);

            $this->radioState->setTrack(
                $track['title'],
                $track['artist'],
                $track['duration_ms'] ?? 0,
                $track['image'] ?? null,
            );

            // Immediately show the pre-known next track — no API call needed, no gap.
            if ($nextNextTrack) {
                $this->radioState->setNextTrack($nextNextTrack['title'], $nextNextTrack['artist']);
            } else {
                $this->radioState->clearNextTrack();
            }

            $this->em->persist(new Track($track['title'], $track['artist'], $track['id']));
            $this->em->flush();

            // Advance the queue: next-next becomes next, pick new next-next during playback.
            $nextTrack     = $nextNextTrack;
            $nextNextTrack = $nextTrack ? $this->pickTrack($io, [$nextTrack['id']]) : null;

            // Generate DJ clip for the NEXT track NOW (during current track playback)
            // so it's ready when the current track ends. No blocking wait later.
            $djDue = false;
            if ($nextTrack !== null) {
                $this->tracksSinceDj++;
                $djDue = $this->tracksSinceDj >= $this->djEveryNTracks;

                // A scheduled moment (news, weather, …) falling before this track ends is made now
                // as well; its clip already announces the next song, so no separate intro then.
                $timeEventReady = $this->pregenerateTimeEvent($track, $nextTrack, $io);

                if ($djDue) {
                    $this->tracksSinceDj  = 0;
                    $this->djEveryNTracks = random_int(2, 3);
                    if (!$timeEventReady) {
                        // Generated synchronously but early — during current track playback
                        [$this->preGeneratedDjText, $this->preGeneratedDjUrl, $this->preGeneratedDjType] =
                            $this->pregenerateDjAnnouncement($nextTrack, $io);
                    }
                }
                // A clip is coming at the boundary: don't pre-queue, the clip plays first
                $djDue = $djDue || $timeEventReady;
            }

            // Pre-queue next track on Sonos UPnP for seamless transition — only when nothing plays
            // in between: DJ clips use SetAVTransportURI (clears the queue), and a commercial would
            // otherwise play over the next song that Sonos already started by itself.
            $commercialDue = $this->tracksSinceCommercial + 1 >= $this->commercialsEveryNTracks && $this->hasCommercials();
            $canPreQueue   = !$djDue && !$commercialDue && $nextTrack !== null;
            $this->waitForTrackToEnd($io, $canPreQueue ? $nextTrack : null, $wasPreQueued, $track);

            if ($this->skipCurrent) {
                // Discard pre-generated DJ clip — skip means nextTrack becomes current track
                $this->discardPregenerated();
                $wasPreQueued      = false;
                $this->skipCurrent = false;
            }

            if (!$this->running) {
                break;
            }

            $this->tracksSinceCommercial++;
            if ($this->tracksSinceCommercial >= $this->commercialsEveryNTracks && $nextTrack && $this->hasCommercials()) {
                $this->playCommercialBreak($io);
                $this->tracksSinceCommercial = 0;
            }
        }

        if ($this->playbackMethod === 'spotify_connect') {
            $this->spotify->pause();
        } else {
            $this->sonos->stop();
        }
        $this->radioState->setStopped();
        $this->clearDjSounds();
        @unlink(self::pidFile());
        @unlink(self::pauseFlagFile());

        if ($this->shouldRestart && self::runsUnderSystemd()) {
            // systemd starts a fresh process (RestartForceExitStatus); spawning one ourselves
            // would put it outside the service
            $io->success('Radio restarting...');
            fclose($logFh);
            return self::EXIT_RESTART;
        }

        if ($this->shouldRestart) {
            $io->writeln('<comment>Restarting radio...</comment>');
            $device = $this->launchDevice ? ' --device=' . escapeshellarg($this->launchDevice) : '';
            $cmd    = sprintf(
                'nohup php %s/bin/console radio:start%s > /dev/null 2>&1 &',
                escapeshellarg($this->projectDir),
                $device,
            );
            shell_exec($cmd);
        }

        $io->success($this->shouldRestart ? 'Radio restarting...' : 'Radio stopped.');

        fclose($logFh);
        return Command::SUCCESS;
    }

    private function createTeeOutput(OutputInterface $output, mixed $fileHandle): StreamOutput
    {
        $innerStream = ($output instanceof StreamOutput) ? $output->getStream() : STDOUT;

        return new class($innerStream, $fileHandle, $output->getVerbosity(), null, $output->getFormatter()) extends StreamOutput {
            public function __construct(
                mixed $stream,
                private readonly mixed $fileHandle,
                int $verbosity,
                ?bool $decorated,
                OutputFormatterInterface $formatter,
            ) {
                parent::__construct($stream, $verbosity, $decorated, $formatter);
            }

            private bool $atLineStart = true;

            protected function doWrite(string $message, bool $newline): void
            {
                parent::doWrite($message, $newline);

                // Every line in the log file gets a time, so gaps between songs can be measured
                $text  = preg_replace('/\x1b\[[0-9;]*m/', '', $message) . ($newline ? PHP_EOL : '');
                $stamp = '[' . (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam')))->format('H:i:s') . '] ';
                $out   = '';
                foreach (preg_split('/(?<=\n)/', $text) as $part) {
                    if ($part === '') {
                        continue;
                    }
                    if ($this->atLineStart && trim($part) !== '') {
                        $out .= $stamp;
                    }
                    $out .= $part;
                    $this->atLineStart = str_ends_with($part, "\n");
                }
                fwrite($this->fileHandle, $out);
                fflush($this->fileHandle);
            }
        };
    }

    private function playTrack(array $track, SymfonyStyle $io): void
    {
        if ($this->playbackMethod === 'spotify_connect') {
            $name = $this->activeDeviceName ?: $this->spotifyDeviceName;
            for ($attempt = 0; $attempt < 30; $attempt++) {
                try {
                    $this->spotify->playTrack($track['uri']);
                    $io->writeln('<comment>→ Spotify Connect</comment>');
                    return;
                } catch (\RuntimeException $e) {
                    if (!str_contains($e->getMessage(), '404') && !str_contains($e->getMessage(), 'Device not found')) {
                        throw $e;
                    }
                    // Refresh device ID once on first failure in case it changed after reconnect
                    if ($attempt === 0) {
                        if ($id = $this->spotify->findDeviceByName($name)) {
                            $this->spotify->setDeviceId($id);
                        }
                    }
                    usleep(300_000);
                }
            }
            throw new \RuntimeException(sprintf('Spotify device "%s" unreachable after retries.', $name));
        }

        if (!$this->sonosApiBroken && $this->sonosApi->getGroupId()) {
            try {
                $io->writeln('<comment>→ Sonos API</comment>');
                $this->sonosApi->playSpotifyTrack($track['uri'], $track['title'], $track['artist']);
                $this->playbackMethod = 'sonos_api';
                return;
            } catch (\Throwable $e) {
                $this->sonosApiBroken = true;
                $io->warning(sprintf('Sonos API playback mislukt (%s) — valt terug op UPnP.', $e->getMessage()));
            }
        }

        try {
            $this->sonos->play($track['id'], $track['title'], $track['artist']);
            if ($notice = $this->sonos->takeNotice()) {
                $io->warning($notice);
            }
            $io->writeln('<comment>→ Sonos UPnP</comment>');
            $this->playbackMethod = 'upnp';
            return;
        } catch (\Throwable $e) {
            $io->writeln(sprintf('<comment>→ Sonos UPnP mislukt (%s) — probeert Spotify Connect op "%s"</comment>', $e->getMessage(), $this->spotifyDeviceName));
        }

        $deviceId = $this->waitForSpotifyDevice($io);

        $this->spotify->setDeviceId($deviceId);
        $this->spotify->playTrack($track['uri']);
        $io->writeln(sprintf('<comment>→ Spotify Connect (%s)</comment>', $this->spotifyDeviceName));
        $this->playbackMethod = 'spotify_connect';
    }

    private function pickTrack(SymfonyStyle $io, array $excludeIds = []): ?array
    {
        $since     = new \DateTimeImmutable('-7 days');
        $recentIds = $this->trackRepository->findSpotifyIdsPlayedSince($since);
        $exclude   = array_merge($recentIds, $excludeIds);

        // Check for Theme Thursday
        $themeTitle = $this->getActiveThemeTitle();
        if ($themeTitle) {
            $options = $this->themeThursdayOptionRepository->findByTitle($themeTitle);
            if (!empty($options)) {
                $pools = array_map(fn($o) => [
                    'id'    => $o->getSpotifyId(),
                    'label' => $o->getLabel(),
                ], $options);
                $io->writeln(sprintf('<info>🎭 Theme Thursday:</info> %s', $themeTitle));
            } else {
                $io->warning(sprintf('Geen playlists geconfigureerd voor Theme Thursday "%s", val terug op standaard pools.', $themeTitle));
                $themeTitle = null;
            }
        }

        // Load active playlists from DB each time so changes take effect without restart
        $pools = $themeTitle ? $pools : $this->playlistRepository->findActivePools();
        shuffle($pools);

        // First pass: pick from a pool that still has non-recent tracks
        foreach ($pools as $pool) {
            try {
                $playlistId = $this->resolvePoolId($pool, $io);
                if (!$playlistId) {
                    continue;
                }

                $tracks   = $this->spotify->getPlaylistTracks($playlistId);
                $eligible = array_values(array_filter($tracks, fn($t) => !in_array($t['id'], $exclude, true)));

                if (!empty($eligible)) {
                    $track = $eligible[array_rand($eligible)];
                    $io->writeln(sprintf('<comment>Pool: %s</comment>', $pool['label']));
                    return $track;
                }
            } catch (\Throwable $e) {
                $io->warning(sprintf('Pool "%s" ophalen mislukt: %s', $pool['label'], $e->getMessage()));
            }
        }

        // All pools exhausted of non-recent tracks — reset the 7-day filter, keep only immediate excludes
        $io->note('Alle pools recent gespeeld — 7-dagenfilter resetten.');
        $pools = $this->playlistRepository->findActivePools();
        foreach ($pools as $pool) {
            try {
                $playlistId = $this->resolvePoolId($pool);
                if (!$playlistId) {
                    continue;
                }

                $tracks   = $this->spotify->getPlaylistTracks($playlistId);
                $eligible = array_values(array_filter($tracks, fn($t) => !in_array($t['id'], $excludeIds, true)));

                if (!empty($eligible)) {
                    return $eligible[array_rand($eligible)];
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /** Returns the active theme title for Theme Thursday, or null if not Thursday or no theme voted. */
    private function getActiveThemeTitle(): ?string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam'));
        if ($now->format('D') !== 'Thu') {
            return null;
        }

        $mondayThisWeek = $now->modify('monday this week')->format('Y-m-d');
        $winningVote = $this->themeVoteRepository->findWinningTheme($mondayThisWeek);

        return $winningVote?->getTheme();
    }

    /** Resolve a playlist ID from a pool definition. Supports 'id' (direct) and 'name' (search). */
    private function resolvePoolId(array $pool, ?SymfonyStyle $io = null): ?string
    {
        if (!empty($pool['id'])) {
            return $pool['id'];
        }

        if (!empty($pool['name'])) {
            $id = $this->spotify->findPlaylistByName($pool['name']);
            if (!$id && $io) {
                $io->warning(sprintf('Playlist "%s" niet gevonden.', $pool['label']));
            }
            return $id;
        }

        return null;
    }

    private function connectSonos(SymfonyStyle $io): void
    {
        $roomName = $this->sonos->getRoomName();

        $groupId = $this->sonosApi->discoverGroup($roomName);
        if ($groupId) {
            $io->writeln(sprintf('<info>Sonos verbonden via API:</info> %s (group %s)', $roomName, $groupId));
            return;
        }

        $io->writeln(sprintf('<info>Sonos verbonden via UPnP:</info> %s', $roomName));
    }

    private function waitUntil(string $time, SymfonyStyle $io): void
    {
        $tz = new \DateTimeZone('Europe/Amsterdam');
        $target = \DateTimeImmutable::createFromFormat('H:i', $time, $tz);
        $now = new \DateTimeImmutable('now', $tz);

        if ($now >= $target) {
            return;
        }

        $seconds = $target->getTimestamp() - $now->getTimestamp();
        $io->writeln(sprintf('Waiting until %s (%d minutes)...', $time, (int) ($seconds / 60)));

        while (true) {
            if (file_exists($this->projectDir . '/var/jira-alarm.json')) {
                $this->handleJiraAlarm($io);
            }
            $remaining = $target->getTimestamp() - (new \DateTimeImmutable())->getTimestamp();
            if ($remaining <= 0) {
                break;
            }
            sleep(min(30, $remaining));
        }

        $io->writeln('Starting!');
    }

    private function waitForSpotifyDevice(SymfonyStyle $io, string $deviceName = '', int $maxAttempts = 12, int $delaySec = 10): string
    {
        $name = $deviceName ?: $this->spotifyDeviceName;

        for ($i = 1; $i <= $maxAttempts; $i++) {
            $deviceId = $this->spotify->findDeviceByName($name);
            if ($deviceId) {
                return $deviceId;
            }

            $io->writeln(sprintf(
                '<comment>Wacht op Spotify device "%s" (poging %d/%d)...</comment>',
                $name,
                $i,
                $maxAttempts,
            ));
            sleep($delaySec);
        }

        throw new \RuntimeException(sprintf(
            'Spotify Connect device "%s" niet gevonden na %d pogingen. '
            . 'Run "bin/console radio:devices" om beschikbare devices te zien.',
            $name,
            $maxAttempts,
        ));
    }

    /** Current hour in Dutch time; the Pi runs in UTC, so date('H') is an hour (or two) behind. */
    private function localHour(): int
    {
        return (int) (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam')))->format('H');
    }

    /** Throws away clips made for the next song (DJ intro and scheduled moment) when that song changes. */
    private function discardPregenerated(): void
    {
        if ($this->preGeneratedDjUrl !== null) {
            $this->tts->delete($this->preGeneratedDjUrl);
        }
        $this->preGeneratedDjUrl  = null;
        $this->preGeneratedDjText = null;
        $this->preGeneratedDjType = 'between_tracks';

        if ($this->preGeneratedTimeEvent !== null) {
            $this->tts->delete($this->preGeneratedTimeEvent['url']);
            $this->preGeneratedTimeEvent = null;
        }
    }

    /** Generate DJ text + TTS for the next track. Called early during current track playback. */
    private function pregenerateDjAnnouncement(array $track, SymfonyStyle $io): array
    {
        try {
            $io->writeln('<comment>DJ voorbereiden voor: ' . $track['title'] . '…</comment>');

            $type = random_int(1, 3) === 1 ? 'song_fact' : 'between_tracks';

            $djText = $this->djService->generate(new DjContext(
                station: 'SRS FM',
                track: $track['title'],
                artist: $track['artist'],
                mood: 'energetic',
                hour: $this->localHour(),
                previousTrack: $this->trackRepository->findPreviousTrack(),
                style: 'energy',
                type: $type,
                recentTexts: $this->djAnnouncementRepository->findRecentTexts($type, 10),
            ));

            $audioUrl = $this->tts->generate($djText);

            $io->writeln('<comment>DJ clip klaar voor: ' . $track['title'] . '</comment>');

            return [$djText, $audioUrl, $type];
        } catch (\Throwable $e) {
            $io->warning('DJ pre-genereren mislukt: ' . $e->getMessage());
            return [null, null, 'between_tracks'];
        }
    }

    /**
     * The scheduled moment (news, weather, morning, …) due at $at that has not played yet today,
     * as ['key', 'type', 'theme', 'at' (timestamp of the slot)], or null. No side effects.
     */
    private function dueTimeEvent(\DateTimeImmutable $at): ?array
    {
        $tz     = new \DateTimeZone('Europe/Amsterdam');
        $at     = $at->setTimezone($tz);
        $hour   = (int) $at->format('H');
        $minute = (int) $at->format('i');
        $today  = $at->format('Y-m-d');
        $dow    = $at->format('D');
        $slot   = fn(int $h, int $m) => $at->setTime($h, $m)->getTimestamp();

        // Theme Thursday kickoff at 09:00 — before the regular events
        if ($dow === 'Thu' && $hour === 9 && ($this->playedTimeEvents['theme_day@9'] ?? '') !== $today) {
            $theme = $this->getActiveThemeTitle();
            if ($theme) {
                return ['key' => 'theme_day@9', 'type' => 'theme_day', 'theme' => $theme, 'at' => $slot(9, 0)];
            }
        }

        foreach ($this->timeEvents as [$eventHour, $eventMinute, $eventDay, $eventType]) {
            if ($eventHour !== $hour || $minute < $eventMinute) {
                continue;
            }
            if ($eventDay !== null && $eventDay !== $dow) {
                continue;
            }
            // Tracked by type@hour so the same type (e.g. 'news') can fire at multiple hours per day.
            $key = $eventType . '@' . $eventHour;
            if (($this->playedTimeEvents[$key] ?? '') === $today) {
                continue;
            }
            return ['key' => $key, 'type' => $eventType, 'theme' => null, 'at' => $slot($eventHour, $eventMinute)];
        }

        return null;
    }

    /**
     * Makes the clip of a scheduled moment during the current track when that moment falls before
     * the track ends, so it is ready at the song boundary instead of being made in silence.
     */
    private function pregenerateTimeEvent(array $currentTrack, array $nextTrack, SymfonyStyle $io): bool
    {
        $durationMs = (int) ($currentTrack['duration_ms'] ?? 0);
        if ($durationMs <= 0) {
            return false;
        }
        $endsAt = (new \DateTimeImmutable())->modify('+' . (int) ceil($durationMs / 1000) . ' seconds');
        $event  = $this->dueTimeEvent($endsAt);
        if ($event === null || $event['type'] === 'birthday') {
            return false;
        }
        if ($event['type'] === 'ranking' && !$this->soccerPoolActive()) {
            return false;
        }

        try {
            $io->writeln(sprintf('<comment>[%s] voorbereiden voor: %s…</comment>', $event['type'], $nextTrack['title']));
            [$text, $url] = $this->generateTimeEventClip($event, $nextTrack, $io);
            $this->preGeneratedTimeEvent = $event + ['text' => $text, 'url' => $url, 'track_id' => $nextTrack['id'] ?? null];
            $io->writeln(sprintf('<comment>[%s] clip klaar</comment>', $event['type']));
            return true;
        } catch (\Throwable $e) {
            $io->warning(sprintf('Time event [%s] voorbereiden mislukt: %s — wordt bij de wissel gemaakt.', $event['type'], $e->getMessage()));
            return false;
        }
    }

    private function playTimeEventIfScheduled(SymfonyStyle $io, ?array $nextTrack = null): bool
    {
        $now   = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam'));
        $today = $now->format('Y-m-d');

        // Clip made during the previous track: play it when its moment has (almost) come and it
        // introduces the song that is actually next. Otherwise drop it and fall back to live.
        if (($pre = $this->preGeneratedTimeEvent) !== null) {
            $this->preGeneratedTimeEvent = null;
            $usable = ($this->playedTimeEvents[$pre['key']] ?? '') !== $today
                && $now->getTimestamp() >= $pre['at'] - 120
                && $pre['track_id'] === ($nextTrack['id'] ?? null);
            if ($usable) {
                $this->playedTimeEvents[$pre['key']] = $today;
                return $this->playTimeEventClip($pre, $pre['text'], $pre['url'], $io);
            }
            $this->tts->delete($pre['url']);
        }

        $event = $this->dueTimeEvent($now);
        if ($event === null) {
            return false;
        }
        $this->playedTimeEvents[$event['key']] = $today;

        if ($event['type'] === 'birthday') {
            $this->queueBirthdayAnnouncements($io);
            return false;
        }

        // WK pool ranking is only announced while the pool is active (both a
        // start and end date are set in var/soccer-dates.json and today falls
        // within the window), matching the WK screen on the radio page.
        if ($event['type'] === 'ranking' && !$this->soccerPoolActive()) {
            $io->writeln('<comment>[ranking]</comment> WK pool niet actief (start/end datum) — overslaan.');
            return false;
        }

        try {
            [$text, $url] = $this->generateTimeEventClip($event, $nextTrack, $io);
        } catch (\Throwable $e) {
            $io->warning(sprintf('Time event [%s] mislukt: %s', $event['type'], $e->getMessage()));
            return false;
        }

        return $this->playTimeEventClip($event, $text, $url, $io);
    }

    /** @return array{0: string, 1: string} DJ text and clip URL for a scheduled moment. */
    private function generateTimeEventClip(array $event, ?array $nextTrack, SymfonyStyle $io): array
    {
        $type = $event['type'];

        if ($type === 'theme_day') {
            $djText = $this->djService->generate(new DjContext(
                station: 'SRS FM',
                track: $nextTrack['title'] ?? '',
                artist: $nextTrack['artist'] ?? '',
                mood: 'energetic',
                hour: 9,
                type: 'theme_day',
                theme: $event['theme'],
                recentTexts: $this->djAnnouncementRepository->findRecentTexts('theme_day', 5),
            ));
            $io->writeln(sprintf('<comment>[theme_day]</comment> <info>Theme Thursday:</info> %s', $event['theme']));
            $io->writeln('<info>DJ:</info> ' . $djText);
            return [$djText, $this->tts->generate($djText)];
        }

        $weatherData = $type === 'weather' ? $this->weather->getCurrent() : null;
        $headlines   = $type === 'news' ? $this->news->getHeadlines(3) : null;
        $ranking     = $type === 'ranking' ? $this->fetchRanking() : null;

        $djText = $this->djService->generate(new DjContext(
            station: 'SRS FM',
            track: $nextTrack['title'] ?? '',
            artist: $nextTrack['artist'] ?? '',
            mood: 'energetic',
            hour: (int) (new \DateTimeImmutable('@' . $event['at']))->setTimezone(new \DateTimeZone('Europe/Amsterdam'))->format('H'),
            type: $type,
            weather: $weatherData,
            headlines: $headlines,
            ranking: $ranking,
            recentTexts: $this->djAnnouncementRepository->findRecentTexts($type, 10),
        ));

        $io->writeln(sprintf('<comment>[%s]</comment> <info>DJ:</info> %s', $type, $djText));

        $soccerBed = $this->projectDir . '/public/sounds/fillers/soccer/dj-bed.mp3';
        $audioUrl  = $type === 'ranking' && file_exists($soccerBed)
            ? $this->tts->generateWithBed($djText, $soccerBed, 0.20)
            : $this->tts->generate($djText);

        return [$djText, $audioUrl];
    }

    private function playTimeEventClip(array $event, string $djText, string $audioUrl, SymfonyStyle $io): bool
    {
        try {
            $io->writeln(sprintf('<comment>[%s] afspelen</comment>', $event['type']));
            if (!$this->useSonosForDjClips) {
                $this->playDjClipViaBrowser($audioUrl, $io);
            } else {
                $djDurationMs = (int) ($this->tts->getDuration($audioUrl) * 1000);
                $this->radioState->setTrack('DJ Sander', 'SRS FM', $djDurationMs);
                $this->playDjClipViaSonos($audioUrl, $io);
                $this->skipCurrent = false;
            }
            $this->tts->delete($audioUrl);

            $this->em->persist(new DjAnnouncement($djText, $audioUrl, $event['type']));
            $this->em->flush();

            if ($event['type'] === 'theme_day') {
                $io->writeln(sprintf('<info>🎭 Theme Thursday kickoff played:</info> %s', $event['theme']));
            }
            return true;
        } catch (\Throwable $e) {
            $this->tts->delete($audioUrl);
            $io->warning(sprintf('Time event [%s] mislukt: %s', $event['type'], $e->getMessage()));
            return false;
        }
    }

    /** Called at 11:00 — searches Spotify and stores birthdays to play at the next song boundary. */
    private function queueBirthdayAnnouncements(SymfonyStyle $io): void
    {
        $colleagues = $this->colleagueRepository->findTodaysBirthdays();
        if (empty($colleagues)) {
            return;
        }

        $fallbackUri = 'spotify:track:7AwQUXHJnDnEeeow7dfLGi';

        foreach ($colleagues as $colleague) {
            $searchTitle = $colleague->getName() . ', Dit is je verjaardag';
            try {
                $uri = $this->spotify->searchTrackByTitle($searchTitle) ?? $fallbackUri;
            } catch (\Throwable) {
                $uri = $fallbackUri;
            }
            $this->pendingBirthdays[] = [
                'name'    => $colleague->getName(),
                'picture' => $colleague->getPicture(),
                'uri'     => $uri,
            ];
            $io->writeln(sprintf('<comment>[birthday] Queued for next song boundary: %s → %s</comment>',
                $colleague->getName(), $uri));
        }
    }

    /** Plays the TTS announcement + Spotify birthday song for one colleague. */
    private function playBirthdayAnnouncement(array $birthday, SymfonyStyle $io): void
    {
        $name    = $birthday['name'];
        $picture = $birthday['picture'];
        $uri     = $birthday['uri'];

        try {
            $io->writeln(sprintf('<comment>[birthday]</comment> <info>%s</info>', $name));

            $djText = $this->djService->generate(new DjContext(
                station: 'SRS FM',
                track: '',
                artist: '',
                mood: 'festive',
                hour: $this->localHour(),
                type: 'birthday',
                birthdayColleague: $name,
                recentTexts: $this->djAnnouncementRepository->findRecentTexts('birthday', 5),
            ));
            $io->writeln('<info>DJ:</info> ' . $djText);

            $audioUrl = $this->tts->generate($djText);
            if (!$this->useSonosForDjClips) {
                $this->playDjClipViaBrowser($audioUrl, $io);
            } else {
                $djDurationMs = (int) ($this->tts->getDuration($audioUrl) * 1000);
                $this->radioState->setTrack('DJ Sander', 'SRS FM', $djDurationMs);
                $this->playDjClipViaSonos($audioUrl, $io);
                $this->skipCurrent = false;
            }
            $this->tts->delete($audioUrl);

            $this->em->persist(new DjAnnouncement($djText, $audioUrl, 'birthday'));
            $this->em->flush();

            $this->playBirthdaySong($uri, $name, $picture, $io);

        } catch (\Throwable $e) {
            $io->warning(sprintf('Birthday [%s] failed: %s', $name, $e->getMessage()));
        }
    }

    private function playBirthdaySong(string $uri, string $name, ?string $picture, SymfonyStyle $io): void
    {
        $track = [
            'id'    => str_replace('spotify:track:', '', $uri),
            'uri'   => $uri,
            'title' => 'Happy Birthday ' . $name,
            'artist' => 'SRS FM',
        ];
        $this->playTrack($track, $io);

        $this->radioState->setTrack('Happy Birthday', $name, 0);
        $this->radioState->setBirthday($name, $picture);
        $io->writeln(sprintf('<comment>[birthday] Playing song for %s...</comment>', $name));

        // Wait for the song to finish. The Sonos API reports no itemDurationMillis
        // for Spotify streams started via UPnP (duration_ms becomes 0), so compute
        // the remaining time only when a real duration is known — otherwise keep
        // polling until playback stops, instead of treating "unknown duration" as
        // "song already ended" (which cut the birthday song after a few seconds).
        sleep(5);
        while ($this->running) {
            $this->checkSignals();
            try {
                if ($this->sonosApi->getGroupId()) {
                    $playback = $this->sonosApi->getPlayback();
                } else {
                    $playback = $this->spotify->getCurrentPlayback();
                }
                if (empty($playback) || !$playback['is_playing']) break;

                if ($playback['duration_ms'] > 0) {
                    $remaining = ($playback['duration_ms'] - $playback['progress_ms']) / 1000;
                    if ($remaining <= 3) break;
                    sleep(min(10, max(1, (int) $remaining - 3)));
                } else {
                    sleep(10);
                }
            } catch (\Throwable) {
                break;
            }
        }

        $this->radioState->clearBirthday();

        // Signal the main loop to re-pick rather than resume a pre-queued track
        $this->skipCurrent = true;
    }

    /** Plays the Theme Thursday kickoff announcement at 09:00. */
    private function playApprovedSongRequest(SymfonyStyle $io): bool
    {
        $this->em->clear();
        $request = $this->songRequestRepository->findNextApproved();
        if ($request === null) {
            return false;
        }

        $io->writeln(sprintf('<comment>[request] %s requested: %s — %s</comment>',
            $request->getRequestedBy(), $request->getTitle(), $request->getArtist()));

        try {
            $djText = $this->djService->generate(new DjContext(
                station:       'SRS FM',
                track:         $request->getTitle(),
                artist:        $request->getArtist(),
                mood:          'energetic',
                hour:          $this->localHour(),
                type:          'song_request',
                requesterName: $request->getRequestedBy(),
                recentTexts:   $this->djAnnouncementRepository->findRecentTexts('song_request', 5),
            ));
            $io->writeln('<info>DJ:</info> ' . $djText);

            $audioUrl = $this->tts->generate($djText);
            if (!$this->useSonosForDjClips) {
                $this->playDjClipViaBrowser($audioUrl, $io);
            } else {
                $djDurationMs = (int) ($this->tts->getDuration($audioUrl) * 1000);
                $this->radioState->setTrack('DJ Sander', 'SRS FM', $djDurationMs);
                $this->playDjClipViaSonos($audioUrl, $io);
                $this->skipCurrent = false;
            }
            $this->tts->delete($audioUrl);

            $this->em->persist(new DjAnnouncement($djText, $audioUrl, 'song_request'));
        } catch (\Throwable $e) {
            $io->warning('Song request DJ intro failed: ' . $e->getMessage());
        }

        // Play the actual requested track
        $track = [
            'id'          => $request->getSpotifyId(),
            'uri'         => $request->getSpotifyUri(),
            'title'       => $request->getTitle(),
            'artist'      => $request->getArtist(),
            'duration_ms' => 0,
            'image'       => $request->getImageUrl(),
        ];

        try {
            $this->playTrack($track, $io);
        } catch (\Throwable $e) {
            $io->error('Song request playback failed: ' . $e->getMessage());
            $request->reject();
            $this->em->flush();
            return false;
        }

        $this->radioState->setTrack($track['title'], $track['artist'], 0, $track['image']);
        $request->markPlayed();
        $this->em->flush();

        $io->writeln(sprintf('<comment>[request] Playing %s for %s...</comment>',
            $request->getTitle(), $request->getRequestedBy()));

        sleep(5);
        // Branch on playbackMethod (like waitForTrackToEnd) — NOT on getGroupId().
        // The Sonos API returns duration_ms=0 for UPnP-played Spotify tracks, so
        // checking the API here would compute remaining=0 and cut the requested
        // track short after a few seconds.
        $wasPlaying   = false;
        $graceRetries = 0;
        while ($this->running) {
            $this->checkSignals();
            if ($this->skipCurrent) {
                break;
            }
            try {
                if ($this->playbackMethod === 'spotify_connect') {
                    $playback  = $this->spotify->getCurrentPlayback();
                    $isPlaying = !empty($playback) && $playback['is_playing'];
                    $remaining = $isPlaying ? ($playback['duration_ms'] - $playback['progress_ms']) / 1000 : 0;
                } elseif ($this->playbackMethod === 'sonos_api') {
                    $playback  = $this->sonosApi->getPlayback();
                    $isPlaying = !empty($playback) && $playback['is_playing'];
                    $remaining = $isPlaying && $playback['duration_ms'] > 0
                        ? ($playback['duration_ms'] - $playback['progress_ms']) / 1000
                        : 0;
                } else {
                    $isPlaying = $this->sonos->isPlaying();
                    $remaining  = 0;
                    if ($isPlaying) {
                        $pos = $this->sonos->getPositionInfo();
                        if ($pos['duration'] === 0) {
                            usleep(500_000);
                            continue;
                        }
                        $remaining = max(0, $pos['duration'] - $pos['position']);
                    }
                }

                if (!$isPlaying) {
                    if (!$wasPlaying) {
                        sleep(2);
                        $wasPlaying = true;
                        continue;
                    }
                    $graceRetries++;
                    if ($graceRetries > 2) {
                        break;
                    }
                    usleep(1_000_000);
                    continue;
                }
                $wasPlaying   = true;
                $graceRetries = 0;

                if ($remaining > 0 && $remaining <= 3) {
                    break;
                }
                sleep(min(10, max(1, (int) $remaining - 3)));
            } catch (\Throwable $e) {
                $io->warning('Song request playback check mislukt: ' . $e->getMessage());
                $graceRetries++;
                if ($graceRetries > 2) {
                    break;
                }
                usleep(1_000_000);
            }
        }

        $this->skipCurrent = false;
        return true;
    }

    private function playListenerNoteIfPending(SymfonyStyle $io): void
    {
        $note = $this->radioState->popListenerNote();
        if ($note === null) {
            return;
        }

        $io->writeln(sprintf('<comment>[listener note] From %s: %s</comment>', $note['sender'], $note['text']));

        try {
            // Fixed intro + the note verbatim (no LLM rewriting) + a short
            // LLM-generated quirky closer that reacts to the note.
            $noteText = trim((string) $note['text']);
            if ($noteText === '') {
                return;
            }
            // Make sure TTS pauses between the note and the closer.
            if (!preg_match('/[.!?…]["\')]*$/u', $noteText)) {
                $noteText .= '.';
            }

            $closer = '';
            try {
                $closer = $this->djService->generate(new DjContext(
                    station:      'SRS FM',
                    track:        '',
                    artist:       '',
                    mood:         'friendly',
                    hour:         $this->localHour(),
                    type:         'listener_note',
                    listenerNote: $noteText,
                    listenerName: $note['sender'],
                    recentTexts:  $this->djAnnouncementRepository->findRecentTexts('listener_note', 5),
                ));
            } catch (\Throwable $e) {
                $io->warning('Listener note closer failed, reading note without it: ' . $e->getMessage());
            }

            $djText = trim(sprintf(
                '%s %s %s',
                $this->djService->listenerNoteIntro($note['sender'] ?? null),
                $noteText,
                $closer,
            ));
            $io->writeln('<info>DJ:</info> ' . $djText);

            $audioUrl = $this->tts->generate($djText);
            if (!$this->useSonosForDjClips) {
                $this->playDjClipViaBrowser($audioUrl, $io);
            } else {
                $djDurationMs = (int) ($this->tts->getDuration($audioUrl) * 1000);
                $this->radioState->setTrack('DJ Sander', 'SRS FM', $djDurationMs);
                $this->playDjClipViaSonos($audioUrl, $io);
                $this->skipCurrent = false;
            }
            $this->tts->delete($audioUrl);

            $this->em->persist(new DjAnnouncement($djText, $audioUrl, 'listener_note'));
            $this->em->flush();
        } catch (\Throwable $e) {
            $io->warning('Listener note playback failed: ' . $e->getMessage());
        }
    }

    /** Normalises every commercial up front, so the first break does not wait for ffmpeg. */
    private function prepareCommercials(SymfonyStyle $io): void
    {
        $files = glob($this->projectDir . '/public/sounds/commercials/*.mp3') ?: [];
        foreach ($files as $file) {
            $this->tts->normalizedCopy($file);
        }
        if ($files) {
            $io->writeln(sprintf('<info>Commercials:</info> %d ready at %s LUFS', count($files), $this->djClipLoudness));
        }
    }

    private function hasCommercials(): bool
    {
        $dir = $this->projectDir . '/public/sounds/commercials';
        return is_dir($dir) && count(glob($dir . '/*.mp3')) > 0;
    }

    private function pickCommercial(): ?string
    {
        $files = glob($this->projectDir . '/public/sounds/commercials/*.mp3');
        if (empty($files)) return null;
        if (count($files) > 1) {
            $files = array_values(array_filter($files, fn(string $f) => $f !== $this->lastCommercial));
        }
        return $this->lastCommercial = $files[array_rand($files)];
    }

    private function playCommercialBreak(SymfonyStyle $io): void
    {
        $file = $this->pickCommercial();
        if (!$file) return;

        $basename = basename($file);
        // Played at the same loudness as the music (normalised copy, made at start-up)
        $file     = $this->tts->normalizedCopy($file);
        $url      = rtrim($this->tts->getServerBaseUrl(), '/') . '/sounds/commercials/'
                  . (basename(dirname($file)) === 'normalized' ? 'normalized/' : '') . rawurlencode(basename($file));
        $duration = $this->tts->getFileDuration($file);
        $io->writeln(sprintf('<info>Commercial break:</info> %s (%.1fs)', $basename, $duration));

        if (!$this->useSonosForDjClips) {
            $this->radioState->setTrack('Commercial', 'SRS FM', (int) ($duration * 1000));
            $this->radioState->setDjClip($url);
            $end = microtime(true) + $duration + 0.3;
            while (microtime(true) < $end && $this->running && !$this->skipCurrent) {
                $this->checkSignals();
                usleep(200_000);
            }
            $this->radioState->clearDjClip();
            $this->skipCurrent = false;
            return;
        }

        // Sonos API path — use playAudioClip for the commercial
        if ($this->sonosApi->getGroupId()) {
            $groupVol = $this->sonosApi->getGroupVolume() ?? 40;
            $clipVol  = max(0, min(100, $groupVol + $this->djClipVolumeBoost));
            $this->sonosApi->playAudioClip($url, $clipVol);
            $end = microtime(true) + $duration + 0.3;
            while (microtime(true) < $end && $this->running && !$this->skipCurrent) {
                $this->checkSignals();
                usleep(200_000);
            }
            $this->skipCurrent = false;
            return;
        }

        // DLNA/UPnP path
        $origVol = $this->boostVolume($this->djClipVolumeBoost);
        try {
            $this->sonos->playHttpClip($url);
            $end = microtime(true) + $duration + 0.5;
            while (microtime(true) < $end && $this->running && !$this->skipCurrent) {
                $this->checkSignals();
                usleep(200_000);
            }
            if ($this->skipCurrent) {
                $this->sonos->stop();
            }
        } finally {
            $this->restoreVolume($origVol);
        }
        $this->skipCurrent = false;
    }

    private function playDjClipViaSonos(string $url, SymfonyStyle $io, ?array $nextTrack = null): bool
    {
        if ($this->sonosApi->getGroupId()) {
            $groupVol = $this->sonosApi->getGroupVolume() ?? 40;
            $clipVol  = max(0, min(100, $groupVol + $this->djClipVolumeBoost));
            $io->writeln(sprintf('<comment>DJ clip via Sonos API (vol %d → clip %d): %s</comment>', $groupVol, $clipVol, $url));
            $clipStarted = $this->sonosApi->playAudioClip($url, $clipVol);
            $io->writeln($clipStarted ? '<comment>audioClip OK</comment>' : '<error>audioClip FAILED</error>');

            $duration = $this->tts->getDuration($url);
            if ($clipStarted && $nextTrack !== null && $duration > 2) {
                // Pre-load the next track near the end of the clip so the
                // transition is seamless but the DJ voice finishes first.
                $preloadAt = microtime(true) + ($duration * 0.95);
                while (microtime(true) < $preloadAt && $this->running && !$this->skipCurrent) {
                    $this->checkSignals();
                    usleep(100_000);
                }
                if ($this->running && !$this->skipCurrent) {
                    $preLoaded = false;
                    // The preload uses the Sonos API. When that API already
                    // proved unreliable (music plays via UPnP), don't attempt
                    // it — the call would fail anyway, and falsely reporting an
                    // auto-transition afterwards would skip the announced track
                    // so a different song plays right after the DJ intro.
                    // In Spotify Connect mode the music must keep running through
                    // Spotify: loading the track via the Sonos API switches the
                    // speaker away from Spotify Connect, after which Spotify can
                    // no longer reach it and only DJ clips are heard. The main
                    // loop starts the track via Spotify once the clip is done.
                    if (!$this->sonosApiBroken && $this->playbackMethod !== 'spotify_connect') {
                        try {
                            $preLoaded = $this->sonosApi->playSpotifyTrack($nextTrack['uri'], $nextTrack['title'], $nextTrack['artist']);
                            $io->writeln('<comment>→ Volgend nummer klaargezet tijdens clip</comment>');
                        } catch (\Throwable $e) {
                            $io->warning(sprintf('Voorladen volgend nummer mislukt: %s', $e->getMessage()));
                        }
                    }
                    $remaining = ($duration * 0.05) + 0.5;
                    if ($remaining > 0) {
                        usleep((int) ($remaining * 1_000_000));
                    }
                    // Report an auto-transition only when the announced track
                    // really started playing after the clip. The old
                    // isPlaying() check here was always true while the DJ clip
                    // itself was still playing, so a failed preload silently
                    // skipped the announced track and the next one played.
                    if ($preLoaded) {
                        for ($i = 0; $i < 15; $i++) {
                            try {
                                $playback = $this->sonosApi->getPlayback();
                                if (!empty($playback) && $playback['is_playing']) {
                                    return true;
                                }
                            } catch (\Throwable) {}
                            usleep(200_000);
                        }
                    }
                    // Preload failed or the track never started — the main loop
                    // must start the announced track explicitly.
                    return false;
                }
            }
            $end = microtime(true) + $duration + 0.3;
            while (microtime(true) < $end && $this->running && !$this->skipCurrent) {
                $this->checkSignals();
                usleep(100_000);
            }
            return false;
        }

        $duration = $this->tts->getDuration($url);
        $io->writeln(sprintf('<comment>DJ clip via DLNA/UPnP: %s (%.1fs)</comment>', $url, $duration));

        $origVol = $this->boostVolume($this->djClipVolumeBoost);
        try {
            $this->sonos->playHttpClip($url);
            $end = microtime(true) + $duration + 0.5;
            while (microtime(true) < $end && $this->running && !$this->skipCurrent) {
                $this->checkSignals();
                usleep(200_000);
            }
            if ($this->skipCurrent) {
                $this->sonos->stop();
            }
        } finally {
            $this->restoreVolume($origVol);
        }
        return false;
    }

    private function boostVolume(int $boost = 10): ?int
    {
        for ($i = 0; $i < 3; $i++) {
            try {
                // Sonos speaker (native or Spotify Connect): boost via group API so the clip is audible.
                if ($this->sonosApi->getGroupId()) {
                    $vol = $this->sonosApi->getGroupVolume();
                    if ($vol !== null) {
                        $this->sonosApi->setGroupVolume(max(0, min(100, $vol + $boost)));
                        return $vol;
                    }
                }

                // Non-Sonos device via Spotify Connect (e.g. Samsung soundbar): the music runs through
                // Spotify's software volume while DJ clips use the UPnP hardware channel. Sync them so
                // the clip plays at the same level as the music.
                if ($this->playbackMethod === 'spotify_connect') {
                    $deviceVol = $this->sonos->getVolume();
                    $target    = max(0, min(100, ($this->lastSpotifyVolume ?? $deviceVol) + $boost));
                    $this->sonos->setVolume($target);
                    return $deviceVol;
                }

                // Sonos UPnP direct fallback.
                $vol = $this->sonos->getVolume();
                $this->sonos->setVolume(max(0, min(100, $vol + $boost)));
                return $vol;
            } catch (\Throwable $e) {
                if ($i < 2) {
                    sleep(1);
                } else {
                    error_log('Volume boost failed after 3 tries: ' . $e->getMessage());
                }
            }
        }

        return null;
    }

    private function restoreVolume(?int $original): void
    {
        if ($original === null) {
            return;
        }
        for ($i = 0; $i < 3; $i++) {
            try {
                if ($this->sonosApi->getGroupId()) {
                    $this->sonosApi->setGroupVolume($original);
                } else {
                    $this->sonos->setVolume($original);
                }
                return;
            } catch (\Throwable $e) {
                if ($i < 2) {
                    sleep(1);
                } else {
                    error_log('Volume restore failed after 3 tries: ' . $e->getMessage());
                }
            }
        }
    }

    private function handleJiraAlarm(SymfonyStyle $io): void
    {
        $alarmFile = $this->projectDir . '/var/jira-alarm.json';
        if (!file_exists($alarmFile)) {
            return;
        }

        // Claim the file atomically so jira:monitor can start a new queue meanwhile.
        // The claimed file stays until the clips are ready: while it exists, /api/jira-tickets
        // hides these tickets so the red block appears together with the fullscreen alarm.
        $claimedFile = $alarmFile . '.processing';
        if (!@rename($alarmFile, $claimedFile)) {
            return;
        }
        $decoded = json_decode((string) file_get_contents($claimedFile), true);

        // Older format: a single alarm object instead of a list
        $alarms = is_array($decoded) ? (isset($decoded['key']) ? [$decoded] : array_values($decoded)) : [];

        // Generate every clip first while the music keeps playing. Every alarm gets a record,
        // so afterwards it is clear whether it went off and whether the LEDs came on.
        $clips = [];
        try {
            foreach ($alarms as $alarm) {
                $event = new AlarmEvent((string) ($alarm['key'] ?? '?'), (string) ($alarm['summary'] ?? ''));
                $this->em->persist($event);

                // The alarm may have waited for a radio that was off: skip tickets that are done by now
                if ($this->jira->isTicketOpen($event->getTicketKey()) === false) {
                    $io->writeln(sprintf('<comment>[ALARM] %s is already resolved, skipped.</comment>', $event->getTicketKey()));
                    $event->setOutcome(AlarmEvent::OUTCOME_RESOLVED);
                    continue;
                }

                $clip = $this->prepareAlarmClip($io, $alarm);
                if ($clip === null) {
                    $event->setOutcome(AlarmEvent::OUTCOME_FAILED, 'No clip: siren file missing');
                    continue;
                }
                $event->setDjBroadcast($clip['generated']);
                $clips[] = $clip + ['event' => $event];
            }
        } finally {
            @unlink($claimedFile);
            $this->flushAlarmEvents();
        }

        if (!$clips) {
            return;
        }

        $resumePosition = 0;

        // Save playback position and stop music
        if ($this->playbackMethod === 'upnp') {
            try {
                $pos            = $this->sonos->getPositionInfo();
                $resumePosition = $pos['position'];
            } catch (\Throwable) {}
            try { $this->sonos->stop(); } catch (\Throwable) {}
        } elseif ($this->playbackMethod === 'sonos_api') {
            try {
                $playback       = $this->sonosApi->getPlayback();
                $resumePosition = (int) (($playback['progress_ms'] ?? 0) / 1000);
            } catch (\Throwable) {}
            try { $this->sonos->stop(); } catch (\Throwable) {}
        } elseif ($this->playbackMethod === 'spotify_connect') {
            try { $this->spotify->pause(); } catch (\Throwable) {}
        }

        // Clips are ready: LEDs, fullscreen alarm + playback, one ticket after another
        $leds = $this->startAlarmLeds($io, array_sum(array_map(fn(array $c) => $c['duration'] + 2.0, $clips)));

        try {
            foreach ($clips as $clip) {
                $clip['event']->setLeds($leds);
                if (!$this->running) {
                    $clip['event']->setOutcome(AlarmEvent::OUTCOME_FAILED, 'Radio stopped before playback');
                    continue;
                }
                $this->radioState->setAlarm($clip['key'], $clip['summary']);
                $error = $this->playAlarmClip($io, $clip);
                $clip['event']->setOutcome($error === null ? AlarmEvent::OUTCOME_PLAYED : AlarmEvent::OUTCOME_FAILED, $error);
            }
        } finally {
            $this->flushAlarmEvents();
            $this->radioState->clearAlarm();
            foreach ($clips as $clip) {
                if ($clip['generated']) {
                    $this->tts->delete($clip['url']);
                }
            }
        }

        // Resume track from saved position
        if ($this->currentTrack === null) {
            return;
        }

        try {
            if ($this->playbackMethod === 'upnp') {
                $this->sonos->play($this->currentTrack['id'], $this->currentTrack['title'], $this->currentTrack['artist']);
                if ($resumePosition > 5) {
                    sleep(2);
                    $this->sonos->seek($resumePosition);
                }
            } elseif ($this->playbackMethod === 'sonos_api') {
                $this->sonosApi->playSpotifyTrack($this->currentTrack['uri'], $this->currentTrack['title'], $this->currentTrack['artist']);
            } elseif ($this->playbackMethod === 'spotify_connect') {
                $this->spotify->playTrack($this->currentTrack['uri']);
            }
            $io->writeln('<info>Radio resumed after alarm.</info>');
        } catch (\Throwable $e) {
            $io->warning('Resume after alarm failed: ' . $e->getMessage());
        }
    }

    /**
     * Generates the DJ emergency broadcast for one ticket (siren as bed).
     * Falls back to the raw siren when text or TTS generation fails, so an alarm is never silent.
     *
     * @return array{key: string, summary: string, url: string, duration: float, generated: bool}|null
     */
    private function prepareAlarmClip(SymfonyStyle $io, array $alarm): ?array
    {
        $key     = $alarm['key']     ?? '?';
        $summary = $alarm['summary'] ?? '';

        $io->warning(sprintf('[ALARM] %s — %s', $key, $summary ?: '?'));

        $sirenPath = $this->projectDir . '/public/sounds/air_raid_siren.mp3';

        try {
            $io->writeln('<comment>[ALARM] Generating DJ emergency broadcast...</comment>');
            $djText = $this->djService->generate(new DjContext(
                station: 'SRS FM',
                track:   '',
                artist:  '',
                mood:    'urgent',
                hour:    $this->localHour(),
                type:    'alarm',
                alarmKey:     $key,
                alarmSummary: $summary,
            ));
            $io->writeln('<info>[ALARM] DJ:</info> ' . $djText);

            $url = $this->tts->generateWithBed($djText, $sirenPath, 0.35);

            return ['key' => $key, 'summary' => $summary, 'url' => $url, 'duration' => $this->tts->getDuration($url), 'generated' => true];
        } catch (\Throwable $e) {
            $io->warning('[ALARM] DJ broadcast generation failed, using raw siren: ' . $e->getMessage());
        }

        if (!file_exists($sirenPath)) {
            $io->warning('[ALARM] Siren file not found at ' . $sirenPath);
            return null;
        }

        // Sonos fetches the clip over HTTP, so the fallback must be a URL, not a file path
        return [
            'key'       => $key,
            'summary'   => $summary,
            'url'       => rtrim($this->tts->getServerBaseUrl(), '/') . '/sounds/air_raid_siren.mp3',
            'duration'  => $this->tts->getFileDuration($sirenPath),
            'generated' => false,
        ];
    }

    /**
     * Breathes the LED strip red for the length of the alarm. The script turns the strip off
     * by itself when the time is up, so we never have to signal the root-owned process.
     * Needs a sudoers rule on the Pi, see leds/README.md.
     */
    /** @return string "on", "disabled" or what went wrong, for the alarm record */
    private function startAlarmLeds(SymfonyStyle $io, float $seconds): string
    {
        if (!$this->alarmLedsEnabled) {
            return 'disabled';
        }

        $command = sprintf(
            '%s %s %d',
            escapeshellarg($this->alarmLedsPython),
            escapeshellarg($this->projectDir . '/leds/red_leds.py'),
            (int) ceil($seconds)
        );

        // The script runs in the background, so its errors used to vanish: started from the admin
        // page the radio runs as www-data, which the sudoers rule may not cover, and the strip
        // stayed dark without a word. sudo refuses at once and a broken script fails while
        // starting, so whatever it wrote to stderr in its first second is worth reporting.
        $errFile = tempnam(sys_get_temp_dir(), 'alarm-leds-');
        shell_exec('sudo -n ' . $command . ' > /dev/null 2> ' . escapeshellarg($errFile) . ' &');
        usleep(1_000_000);
        $error = trim((string) @file_get_contents($errFile));
        @unlink($errFile);

        if ($error !== '') {
            $user = function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user();
            $io->warning(sprintf(
                '[ALARM] LED strip failed for user "%s" (see leds/README.md): %s',
                $user,
                mb_substr($error, -400),
            ));
            return sprintf('failed for %s: %s', $user, mb_substr($error, -200));
        }

        $io->writeln(sprintf('<comment>[ALARM] LED strip red for %ds</comment>', (int) ceil($seconds)));
        return 'on';
    }

    /** @return string|null why playback failed, null when it played */
    private function playAlarmClip(SymfonyStyle $io, array $clip): ?string
    {
        $io->writeln(sprintf('<comment>[ALARM] Clip: %s (%.1fs)</comment>', $clip['url'], $clip['duration']));

        try {
            if ($this->sonosApi->getGroupId()) {
                $groupVol = $this->sonosApi->getGroupVolume() ?? 40;
                $clipVol  = min(100, $groupVol + 5);
                $io->writeln(sprintf('<comment>[ALARM] Playing via Sonos API (vol %d)</comment>', $clipVol));
                $this->sonosApi->playAudioClip($clip['url'], $clipVol);
                $end = microtime(true) + $clip['duration'] + 1.0;
                while (microtime(true) < $end && $this->running) {
                    $this->checkSignals();
                    usleep(300_000);
                }
            } else {
                $io->writeln('<comment>[ALARM] Playing via UPnP</comment>');
                $this->sonos->playHttpClip($clip['url']);
                $this->sonos->waitForClipToEnd((int) ($clip['duration'] + 5));
            }
            $io->writeln('<comment>[ALARM] DJ broadcast done.</comment>');
            return null;
        } catch (\Throwable $e) {
            $io->warning('[ALARM] Alarm playback failed: ' . $e->getMessage());
            return 'Playback failed: ' . $e->getMessage();
        }
    }

    /** Saving the alarm records must never get in the way of the alarm itself */
    private function flushAlarmEvents(): void
    {
        try {
            $this->em->flush();
        } catch (\Throwable $e) {
            fwrite(STDERR, '[ALARM] Could not save alarm record: ' . $e->getMessage() . PHP_EOL);
        }
    }

    private function autoDetectServerUrl(SymfonyStyle $io, string $targetIp = ''): void
    {
        // Route via the target device IP so we get the local IP on the same subnet.
        // Falls back to the internet-routing IP if no target is known.
        $target = $targetIp ?: '8.8.8.8';
        $lanIp  = trim((string) shell_exec(
            'ip route get ' . escapeshellarg($target) . ' 2>/dev/null | grep -oP \'src \K\S+\' | head -1'
        ));

        if (!$lanIp || !filter_var($lanIp, FILTER_VALIDATE_IP)) {
            return;
        }

        $current = $this->tts->getServerBaseUrl();
        $port    = parse_url($current, PHP_URL_PORT) ?? 8080;
        $scheme  = parse_url($current, PHP_URL_SCHEME) ?? 'http';
        $new     = "{$scheme}://{$lanIp}:{$port}";

        if ($new !== $current) {
            $this->tts->setServerBaseUrl($new);
            $io->writeln(sprintf('<info>DJ server URL:</info> %s', $new));
        }
    }

    /**
     * WK pool is only announced when both a start and end date are configured
     * in var/soccer-dates.json AND today falls within that window — the same
     * rule used by the WK screen on the radio page.
     */
    private function soccerPoolActive(): bool
    {
        $file = $this->projectDir . '/var/soccer-dates.json';
        if (!file_exists($file)) {
            return false;
        }

        $data = json_decode((string) file_get_contents($file), true);
        $start = trim($data['start'] ?? '');
        $end   = trim($data['end'] ?? '');
        if ($start === '' || $end === '') {
            return false;
        }

        $startDate = \DateTimeImmutable::createFromFormat('Y-m-d', $start);
        $endDate   = \DateTimeImmutable::createFromFormat('Y-m-d', $end);
        if (!$startDate || !$endDate) {
            return false;
        }

        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam')))
            ->setTime(0, 0);

        $windowEnd = $endDate->modify('+7 days');

        return $today >= $startDate && $today <= $windowEnd;
    }

    private function fetchRanking(): ?array
    {
        try {
            $response = $this->httpClient->request('GET', self::RANKING_WIDGET_URL);
            $html = $response->getContent();

            $dom = new \DOMDocument();
            @$dom->loadHTML($html);
            $xpath = new \DOMXPath($dom);

            $items = $xpath->query('//li[span[contains(@class, "ranking-widget-player")]]');
            if ($items === false || $items->length === 0) {
                return null;
            }

            $ranking = [];
            foreach ($items as $item) {
                $posEl = $xpath->query('.//span[contains(@class, "ranking-widget-position")]', $item);
                $nameEl = $xpath->query('.//span[contains(@class, "ranking-widget-player")]', $item);
                $scoreEl = $xpath->query('.//span[contains(@class, "ranking-widget-score")]', $item);

                if ($posEl->length === 0 || $nameEl->length === 0 || $scoreEl->length === 0) {
                    continue;
                }

                $posText = trim($posEl->item(0)->textContent);
                preg_match('/^(\d+)/', $posText, $posMatch);
                $position = (int) ($posMatch[1] ?? 0);
                $name = trim(preg_replace('/\s*\(beheerder\)\s*/i', '', $nameEl->item(0)->textContent));
                $scoreText = trim($scoreEl->item(0)->textContent);
                preg_match('/^(\d+)/', $scoreText, $scoreMatch);
                $score = $scoreMatch[1] ?? '0';

                $ranking[] = [
                    'position' => $position,
                    'name' => $name,
                    'score' => $score,
                ];
            }

            return $ranking;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function clearDjSounds(): void
    {
        $dir = $this->projectDir . '/public/sounds/dj';
        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*.mp3') as $file) {
            @unlink($file);
        }
    }

    private function playDjClipViaBrowser(string $url, SymfonyStyle $io): void
    {
        $duration = $this->tts->getDuration($url);
        $io->writeln(sprintf('<comment>DJ browser clip: %.1fs</comment>', $duration));

        $this->radioState->setTrack('DJ Sander', 'SRS FM', (int) ($duration * 1000));
        $this->radioState->setDjClip($url);

        // Wait for the clip duration so the next track doesn't start while DJ is speaking.
        // The browser plays it independently; we don't rely on a browser signal.
        $end = microtime(true) + $duration + 0.3;
        while (microtime(true) < $end && $this->running && !$this->skipCurrent) {
            $this->checkSignals();
            usleep(200_000);
        }

        $this->radioState->clearDjClip();
        $this->skipCurrent = false;
    }

    /**
     * @param array|null $currentTrack The track that is playing. Over UPnP, Sonos reports a duration
     *                                 of 0:00:00 for Spotify tracks; its Spotify duration_ms is used then.
     */
    private function waitForTrackToEnd(SymfonyStyle $io, ?array $nextTrack = null, bool &$preQueued = false, ?array $currentTrack = null): void
    {
        $knownDuration  = (int) round(($currentTrack['duration_ms'] ?? 0) / 1000);
        $preQueueFailed = false;

        $wasPlaying   = false;
        $graceRetries = 0;

        while ($this->running && !$this->skipCurrent) {
            $this->checkSignals();

            if ($this->skipCurrent) {
                break;
            }

            if (file_exists($this->projectDir . '/var/jira-alarm.json')) {
                $this->handleJiraAlarm($io);
                $preQueued = false;
                sleep(3);
            }

            try {
                if ($this->playbackMethod === 'spotify_connect') {
                    $playback = $this->spotify->getCurrentPlayback();
                    if (empty($playback) || (!$playback['is_playing'] && !$this->paused)) {
                        if (!$wasPlaying) {
                            sleep(2);
                            $wasPlaying = true;
                            continue;
                        }
                        $graceRetries++;
                        if ($graceRetries > 2) {
                            break;
                        }
                        usleep(1_000_000);
                        continue;
                    }
                    $wasPlaying = true;
                    $graceRetries = 0;
                    if (isset($playback['volume_percent'])) {
                        $this->lastSpotifyVolume = $playback['volume_percent'];
                    }
                    $remaining = ($playback['duration_ms'] - $playback['progress_ms']) / 1000;
                } elseif ($this->playbackMethod === 'sonos_api') {
                    $playback = $this->sonosApi->getPlayback();
                    if (empty($playback) || (!$playback['is_playing'] && !$this->paused)) {
                        if (!$wasPlaying) {
                            sleep(2);
                            $wasPlaying = true;
                            continue;
                        }
                        $graceRetries++;
                        if ($graceRetries > 2) {
                            break;
                        }
                        usleep(1_000_000);
                        continue;
                    }
                    $wasPlaying = true;
                    $graceRetries = 0;
                    if ($playback['duration_ms'] > 0) {
                        $remaining = ($playback['duration_ms'] - $playback['progress_ms']) / 1000;
                    }
                } else {
                    if (!$this->sonos->isPlaying() && !$this->paused) {
                        if (!$wasPlaying) {
                            sleep(2);
                            $wasPlaying = true;
                            continue;
                        }
                        $graceRetries++;
                        if ($graceRetries > 2) {
                            break;
                        }
                        usleep(1_000_000);
                        continue;
                    }
                    $wasPlaying = true;
                    $graceRetries = 0;
                    $pos      = $this->sonos->getPositionInfo();
                    $duration = $pos['duration'];
                    if ($duration === 0 && $knownDuration > 0) {
                        // Only trust the position once the speaker is on this track: right after an
                        // auto-transition it can still report the end of the previous one
                        if (!str_contains($pos['uri'], (string) ($currentTrack['id'] ?? ''))) {
                            usleep(500_000);
                            continue;
                        }
                        $duration = $knownDuration;
                    }
                    if ($duration === 0) {
                        usleep(500_000);
                        continue;
                    }
                    $remaining = max(0, $duration - $pos['position']);

                    if (!$preQueued && !$preQueueFailed && $nextTrack !== null && $remaining <= 30) {
                        try {
                            $this->sonos->setNextTrack($nextTrack['id'], $nextTrack['title'], $nextTrack['artist']);
                            $preQueued = true;
                            $io->writeln('<comment>→ Volgend nummer in wachtrij</comment>');
                        } catch (\Throwable $e) {
                            // Once per track: the song then simply ends and the next one is started
                            $preQueueFailed = true;
                            $io->writeln(sprintf('<comment>→ Volgend nummer klaarzetten mislukt: %s</comment>', $e->getMessage()));
                        }
                    }
                }

                if (isset($remaining) && $remaining <= 3 && !$this->paused) {
                    $confirmEnd = microtime(true) + 3;
                    while (microtime(true) < $confirmEnd && $this->running && !$this->skipCurrent) {
                        try {
                            $stillPlaying = match ($this->playbackMethod) {
                                'spotify_connect' => (bool) ($this->spotify->getCurrentPlayback()['is_playing'] ?? false),
                                'sonos_api'       => (bool) ($this->sonosApi->getPlayback()['is_playing'] ?? false),
                                default           => $this->sonos->isPlaying(),
                            };
                            if (!$stillPlaying) break;
                        } catch (\Throwable) {
                            break;
                        }
                        usleep(200_000);
                    }
                    break;
                }

                $sleep = isset($remaining) && $remaining > 3 ? min(3, max(1, (int) $remaining - 2)) : 1;
                usleep((int) ($sleep * 1_000_000));
            } catch (\Throwable $e) {
                $io->warning('Playback check mislukt: ' . $e->getMessage());
                $graceRetries++;
                if ($graceRetries > 2) {
                    break;
                }
                usleep(1_000_000);
            }
        }
    }
}
