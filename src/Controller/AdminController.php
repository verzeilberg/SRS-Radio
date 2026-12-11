<?php

namespace App\Controller;

use App\Command\RadioStartCommand;
use App\Entity\Playlist;
use App\Entity\ThemeThursdayOption;
use App\Repository\AlarmEventRepository;
use App\Repository\ColleagueRepository;
use App\Repository\PlaylistRepository;
use App\Repository\SongRequestRepository;
use App\Repository\ThemeThursdayOptionRepository;
use App\Repository\ThemeVoteRepository;
use App\Repository\UserRepository;
use App\Service\RadioStateService;
use App\Service\RemoteRadioService;
use App\Service\SonosApiService;
use App\Service\SonosService;
use App\Service\SpotifyService;
use App\Service\TeamsNotificationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin')]
#[IsGranted('ROLE_ADMIN')]
class AdminController extends AbstractController
{
    public function __construct(
        private KernelInterface $kernel,
        private UserRepository $userRepository,
        private ColleagueRepository $colleagueRepository,
        private RadioStateService $radioState,
        private RemoteRadioService $remoteRadio,
        private SonosService $sonos,
        private SonosApiService $sonosApi,
        private SpotifyService $spotify,
        private ThemeVoteRepository $themeVoteRepository,
        private PlaylistRepository $playlistRepository,
        private ThemeThursdayOptionRepository $themeThursdayOptionRepository,
        private ?TeamsNotificationService $teamsNotificationService,
    ) {}

    #[Route('', name: 'app_admin_dashboard')]
    public function dashboard(): Response
    {
        ['volume' => $volume, 'backend' => $backend] = $this->fetchVolume();

        // Theme Thursday status
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam'));
        $monday = $now->modify('monday this week')->format('Y-m-d');
        $dayOfWeek = (int) $now->format('N');

        $isVotingOpen = $dayOfWeek >= 1 && $dayOfWeek <= 3;
        $isThursday = $dayOfWeek === 4;

        $counts = $this->themeVoteRepository->getVoteCounts($monday);
        $detailedVotes = $this->themeVoteRepository->getDetailedVotes($monday);
        $winner = null;
        if (!empty($counts)) {
            $winner = $counts[0]['theme'];
        }

        $maxVotes = 0;
        foreach ($counts as $c) {
            if ($c['votes'] > $maxVotes) {
                $maxVotes = $c['votes'];
            }
        }

        $availableThemes = $this->themeThursdayOptionRepository->findAvailableTitles();
        $themeThursdayOptions = $this->themeThursdayOptionRepository->findActiveOptions();

        return $this->render('admin/index.html.twig', [
            'volume'            => $volume,
            'backend'           => $backend,
            'remote_configured' => $this->remoteRadio->isConfigured(),
            'remote_name'       => $this->remoteRadio->getName(),
            'colleagues'        => $this->colleagueRepository->findBy([], ['name' => 'ASC']),
            'existing_images'   => $this->scanColleagueImages(),
            'soccer_start'      => $this->getSoccerDate('start'),
            'soccer_end'        => $this->getSoccerDate('end'),
            'users'             => $this->userRepository->findAll(),
            'theme_vote' => [
                'week' => $monday,
                'day_of_week' => $dayOfWeek,
                'is_open' => $isVotingOpen,
                'is_thursday' => $isThursday,
                'winner' => $winner,
                'counts' => $counts,
                'max_votes' => $maxVotes,
                'available_themes' => $availableThemes,
                'detailed_votes' => $detailedVotes,
            ],
            'theme_thursday_options' => $themeThursdayOptions,
        ]);
    }

    #[Route('/api/soccer', name: 'app_admin_soccer_save', methods: ['POST'])]
    public function soccerSave(Request $request): JsonResponse
    {
        $data  = json_decode($request->getContent(), true);
        $start = trim($data['start'] ?? '');
        $end   = trim($data['end'] ?? '');

        if ($start !== '' && !\DateTimeImmutable::createFromFormat('Y-m-d', $start)) {
            return new JsonResponse(['error' => 'Invalid start date format (use YYYY-MM-DD)'], 400);
        }
        if ($end !== '' && !\DateTimeImmutable::createFromFormat('Y-m-d', $end)) {
            return new JsonResponse(['error' => 'Invalid end date format (use YYYY-MM-DD)'], 400);
        }

        $file = $this->kernel->getProjectDir() . '/var/soccer-dates.json';
        file_put_contents($file, json_encode(['start' => $start, 'end' => $end], JSON_PRETTY_PRINT));

        return new JsonResponse(['success' => true, 'start' => $start, 'end' => $end]);
    }

    #[Route('/api/volume', name: 'app_admin_volume_get', methods: ['GET'])]
    public function volumeGet(): JsonResponse
    {
        ['volume' => $volume, 'backend' => $backend] = $this->fetchVolume();
        return new JsonResponse(['volume' => $volume, 'backend' => $backend]);
    }

    #[Route('/api/volume/up', name: 'app_admin_volume_up', methods: ['POST'])]
    public function volumeUp(): JsonResponse
    {
        return $this->runVolumeCommand('up');
    }

    #[Route('/api/volume/down', name: 'app_admin_volume_down', methods: ['POST'])]
    public function volumeDown(): JsonResponse
    {
        return $this->runVolumeCommand('down');
    }

    #[Route('/api/start', name: 'app_admin_start', methods: ['POST'])]
    public function start(): JsonResponse
    {
        // Check both PID file and process list to prevent double starts.
        $pidFile = RadioStartCommand::pidFile();
        if (file_exists($pidFile)) {
            $existingPid = (int) trim(file_get_contents($pidFile));
            if (RadioStartCommand::isAlive($existingPid)) {
                return new JsonResponse(['success' => false, 'message' => 'Radio is already running'], 400);
            }
            @unlink($pidFile);
        }
        $existingPids = $this->findRadioProcesses();
        if (!empty($existingPids)) {
            return new JsonResponse(['success' => false, 'message' => 'Radio is already running (PID(s): ' . implode(', ', $existingPids) . ')'], 400);
        }

        // Refuse when the radio is already running on the remote host.
        $remoteStatus = $this->remoteRadio->status();
        if (($remoteStatus['configured'] ?? false)
            && ($remoteStatus['reachable'] ?? false)
            && ($remoteStatus['running'] ?? false)) {
            return new JsonResponse([
                'success' => false,
                'message' => 'Radio is already running on ' . $remoteStatus['name'] . ' (PID ' . $remoteStatus['pid'] . '). Stop it there first.',
            ], 400);
        }

        // As systemd service the radio runs under one user with the same rights however it was
        // started; srs-radio-start.path starts it as soon as this flag appears
        if (RadioStartCommand::systemdUnitInstalled()) {
            file_put_contents(RadioStartCommand::startFlagFile(), '1');

            return new JsonResponse(['success' => true, 'message' => 'Radio starting…']);
        }

        $device = '';
        if (file_exists(RadioStartCommand::launchFile())) {
            $launch = json_decode(file_get_contents(RadioStartCommand::launchFile()), true);
            if (!empty($launch['device'])) {
                $device = ' --device=' . escapeshellarg($launch['device']);
            }
        }

        $cmd = sprintf(
            'nohup php %s/bin/console radio:start%s > /dev/null 2>&1 &',
            escapeshellarg($this->kernel->getProjectDir()),
            $device,
        );
        shell_exec($cmd);

        return new JsonResponse(['success' => true, 'message' => 'Radio starting…']);
    }

    #[Route('/api/stop', name: 'app_admin_stop', methods: ['POST'])]
    public function stop(): JsonResponse
    {
        $found = false;

        // Always write the stop flag — the running process will pick it up.
        file_put_contents(RadioStartCommand::stopFlagFile(), '1');

        // Also try to find the process and send SIGTERM directly, even when
        // the PID file is missing (e.g. deleted externally).
        $pids = $this->findRadioProcesses();
        if (!empty($pids)) {
            $found = true;
            foreach ($pids as $pid) {
                posix_kill($pid, SIGTERM);
            }
        }

        if (!file_exists(RadioStartCommand::pidFile()) && !$found) {
            // No PID file, no pgrep match — radio might really not be running.
            // The stop flag is already written, so if a process starts later it
            // will be picked up.
            return new JsonResponse(['success' => true, 'message' => 'Stop signal sent.']);
        }

        return new JsonResponse(['success' => true, 'message' => 'Radio stopping…']);
    }

    #[Route('/api/next', name: 'app_admin_next', methods: ['POST'])]
    public function next(): JsonResponse
    {
        file_put_contents(RadioStartCommand::skipFlagFile(), '1');

        return new JsonResponse(['success' => true, 'message' => 'Skipped!']);
    }

    #[Route('/api/pause', name: 'app_admin_pause', methods: ['POST'])]
    public function pause(): JsonResponse
    {
        $pauseFile = RadioStartCommand::pauseFlagFile();

        if (file_exists($pauseFile)) {
            @unlink($pauseFile);
            return new JsonResponse(['success' => true, 'paused' => false, 'message' => 'Resumed']);
        }

        file_put_contents($pauseFile, '1');
        return new JsonResponse(['success' => true, 'paused' => true, 'message' => 'Paused']);
    }

    #[Route('/api/restart', name: 'app_admin_restart', methods: ['POST'])]
    public function restart(): JsonResponse
    {
        file_put_contents(RadioStartCommand::restartFlagFile(), '1');

        return new JsonResponse(['success' => true, 'message' => 'Restarting…']);
    }

    #[Route('/api/state', name: 'app_admin_state', methods: ['GET'])]
    public function state(): JsonResponse
    {
        $pidFileExists = file_exists(RadioStartCommand::pidFile());
        $pids          = $pidFileExists ? [] : $this->findRadioProcesses();

        return new JsonResponse([
            'running' => $pidFileExists || !empty($pids),
            'paused'  => file_exists(RadioStartCommand::pauseFlagFile()),
        ]);
    }

    #[Route('/api/remote', name: 'app_admin_remote', methods: ['GET'])]
    public function remoteStatus(): JsonResponse
    {
        if (!$this->remoteRadio->isConfigured()) {
            return new JsonResponse(['configured' => false]);
        }

        return new JsonResponse($this->remoteRadio->status());
    }

    #[Route('/api/remote/{action}', name: 'app_admin_remote_action', methods: ['POST'])]
    public function remoteAction(string $action): JsonResponse
    {
        if (!$this->remoteRadio->isConfigured()) {
            return new JsonResponse(['success' => false, 'message' => 'Remote host not configured'], 400);
        }

        $result = match ($action) {
            'start' => $this->remoteRadio->start(),
            'stop'  => $this->remoteRadio->stop(),
            'next'  => $this->remoteRadio->next(),
            default => null,
        };

        if ($result === null) {
            return new JsonResponse(['success' => false, 'message' => 'Unknown action'], 400);
        }

        return new JsonResponse($result);
    }

    #[Route('/api/log', name: 'app_admin_log', methods: ['GET'])]
    public function log(): JsonResponse
    {
        $logFile = RadioStartCommand::logFile();

        if (!file_exists($logFile)) {
            return new JsonResponse(['lines' => []]);
        }

        // Read last 150 lines efficiently without loading the whole file
        $lines = $this->tailFile($logFile, 150);

        // Strip ANSI escape codes
        $lines = array_map(
            fn(string $l) => preg_replace('/\x1b\[[0-9;]*m/', '', $l),
            $lines
        );

        // Filter out http_client request/response noise
        $lines = array_filter(
            $lines,
            fn(string $l) => !preg_match('/\[info\] (Request|Response): "/', $l)
        );

        $response = new JsonResponse(['lines' => array_values($lines)]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate');
        return $response;
    }

    private function tailFile(string $path, int $n): array
    {
        $file  = new \SplFileObject($path, 'r');
        $file->seek(PHP_INT_MAX);
        $total = $file->key();

        $start = max(0, $total - $n);
        $file->seek($start);

        $lines = [];
        while (!$file->eof()) {
            $line = $file->current();
            if ($line !== false && $line !== '') {
                $lines[] = rtrim((string) $line);
            }
            $file->next();
        }

        return $lines;
    }

    private function runVolumeCommand(string $value): JsonResponse
    {
        try {
            [$backend, $current] = $this->getVolumeDirectly();
            if ($current === null) {
                return new JsonResponse(['success' => false, 'message' => 'Could not reach any playback device'], 500);
            }

            $step   = 1;
            $target = match ($value) {
                'up'    => min(100, $current + $step),
                'down'  => max(0,   $current - $step),
                default => max(0, min(100, (int) $value)),
            };

            $this->setVolumeDirectly($backend, $target);

            return new JsonResponse(['success' => true, 'volume' => $target]);
        } catch (\Throwable $e) {
            return new JsonResponse(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    private function fetchVolume(): array
    {
        try {
            [$backend, $volume] = $this->getVolumeDirectly();
            return ['volume' => $volume, 'backend' => $backend];
        } catch (\Throwable) {
            return ['volume' => null, 'backend' => null];
        }
    }

    private function getVolumeDirectly(): array
    {
        $method = $this->radioState->getState()['playback_method'] ?? 'sonos_upnp';

        if ($method === 'sonos_api') {
            try {
                $roomName = $this->sonos->getRoomName();
                if ($roomName && $this->sonosApi->discoverGroup($roomName)) {
                    $vol = $this->sonosApi->getGroupVolume();
                    if ($vol !== null) {
                        return ['sonos_api', $vol];
                    }
                }
            } catch (\Throwable) {}
        }

        if ($method === 'spotify') {
            try {
                $playback = $this->spotify->getCurrentPlayback();
                if (!empty($playback) && isset($playback['volume_percent'])) {
                    return ['spotify', $playback['volume_percent']];
                }
            } catch (\Throwable) {}
        }

        $vol = $this->sonos->getVolume();
        return ['sonos_upnp', $vol];
    }

    private function setVolumeDirectly(string $backend, int $target): void
    {
        match ($backend) {
            'sonos_api' => $this->sonosApi->setGroupVolume($target),
            'spotify'   => $this->spotify->setVolume($target),
            default     => $this->sonos->setVolume($target),
        };
    }

    

    #[Route('/api/user/{id}/name', name: 'app_admin_user_name', methods: ['POST'])]
    public function updateUserName(int $id, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $user = $this->userRepository->find($id);
        if (!$user) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        $data = json_decode($request->getContent(), true);
        $name = trim($data['name'] ?? '');
        $user->setName($name !== '' ? $name : null);
        $em->flush();

        return new JsonResponse(['ok' => true, 'name' => $user->getDisplayName()]);
    }

    #[Route('/api/user/{id}/delete', name: 'app_admin_user_delete', methods: ['POST'])]
    public function deleteUser(int $id, EntityManagerInterface $em): JsonResponse
    {
        $user = $this->userRepository->find($id);
        if (!$user) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        if ($user === $this->getUser()) {
            return new JsonResponse(['error' => 'Cannot delete yourself'], 400);
        }

        $em->remove($user);
        $em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/user/{id}/toggle-role', name: 'app_admin_user_toggle_role', methods: ['POST'])]
    public function toggleUserRole(int $id, EntityManagerInterface $em): JsonResponse
    {
        $user = $this->userRepository->find($id);
        if (!$user) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        if ($user === $this->getUser()) {
            return new JsonResponse(['error' => 'Cannot change your own role'], 400);
        }

        $roles = $user->getRoles();
        if (in_array('ROLE_ADMIN', $roles, true)) {
            $roles = array_values(array_filter($roles, fn($r) => $r !== 'ROLE_ADMIN'));
        } else {
            $roles[] = 'ROLE_ADMIN';
        }
        $user->setRoles($roles);
        $em->flush();

        return new JsonResponse(['ok' => true, 'roles' => $user->getRoles()]);
    }

    // ── Song requests ────────────────────────────────────────────────────────

    #[Route('/api/alarms', name: 'app_admin_alarms', methods: ['GET'])]
    public function alarms(AlarmEventRepository $repo): JsonResponse
    {
        return new JsonResponse(array_map(fn($a) => [
            'key'         => $a->getTicketKey(),
            'summary'     => $a->getSummary(),
            'handledAt'   => $a->getHandledAt()->getTimestamp(),
            'outcome'     => $a->getOutcome(),
            'djBroadcast' => $a->isDjBroadcast(),
            'leds'        => $a->getLeds(),
            'note'        => $a->getNote(),
        ], $repo->findRecent(20)));
    }

    #[Route('/api/song-requests', name: 'app_admin_song_requests', methods: ['GET'])]
    public function songRequests(SongRequestRepository $repo): JsonResponse
    {
        // Older requests are kept as history for song suggestions, but no longer listed here
        $requests = $repo->findRecentSince(new \DateTimeImmutable('-1 day'));

        return new JsonResponse(array_map(fn($r) => [
            'id'          => $r->getId(),
            'title'       => $r->getTitle(),
            'artist'      => $r->getArtist(),
            'imageUrl'    => $r->getImageUrl(),
            'requestedBy' => $r->getRequestedBy(),
            'requestedAt' => $r->getRequestedAt()->getTimestamp(),
            'status'      => $r->getStatus(),
        ], $requests));
    }

    #[Route('/api/song-request/{id}/approve', name: 'app_admin_song_request_approve', methods: ['POST'])]
    public function approveSongRequest(int $id, SongRequestRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $request = $repo->find($id);
        if (!$request) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }
        $request->approve();
        $em->flush();
        return new JsonResponse(['ok' => true, 'status' => $request->getStatus()]);
    }

    #[Route('/api/song-request/{id}/reject', name: 'app_admin_song_request_reject', methods: ['POST'])]
    public function rejectSongRequest(int $id, SongRequestRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $request = $repo->find($id);
        if (!$request) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }
        $request->reject();
        $em->flush();
        return new JsonResponse(['ok' => true, 'status' => $request->getStatus()]);
    }

    // ── Listener notes ──────────────────────────────────────────────────────

    #[Route('/api/listener-notes', name: 'app_admin_listener_notes', methods: ['GET'])]
    public function listenerNotes(): JsonResponse
    {
        $notes = array_reverse($this->radioState->getAllListenerNotes());
        return new JsonResponse($notes);
    }

    // ── Playlist pool ────────────────────────────────────────────────────────

    #[Route('/api/playlists', name: 'app_admin_playlists', methods: ['GET'])]
    public function playlists(PlaylistRepository $repo): JsonResponse
    {
        return new JsonResponse(array_map(fn(Playlist $p) => [
            'id'                    => $p->getId(),
            'spotifyId'             => $p->getSpotifyId(),
            'label'                 => $p->getLabel(),
            'active'                => $p->isActive(),
            'themeThursday'         => $p->isThemeThursday(),
            'themeThursdayTitle'    => $p->getThemeThursdayTitle(),
        ], $repo->findBy([], ['sortOrder' => 'ASC', 'id' => 'ASC'])));
    }

    #[Route('/api/playlists', name: 'app_admin_playlist_add', methods: ['POST'])]
    public function playlistAdd(Request $request, PlaylistRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $data      = json_decode($request->getContent(), true);
        $spotifyId = trim($data['spotifyId'] ?? '');
        $label     = trim($data['label'] ?? '');
        $themeThursday = (bool)($data['themeThursday'] ?? false);
        $themeThursdayTitle = trim($data['themeThursdayTitle'] ?? '');

        if ($spotifyId === '' || $label === '') {
            return new JsonResponse(['error' => 'spotifyId and label are required'], 400);
        }

        // Prevent duplicates
        if ($repo->findOneBy(['spotifyId' => $spotifyId])) {
            return new JsonResponse(['error' => 'Playlist already in pool'], 409);
        }

        $maxOrder = (int) $repo->createQueryBuilder('p')
            ->select('MAX(p.sortOrder)')
            ->getQuery()->getSingleScalarResult();

        $playlist = new Playlist($spotifyId, $label, $maxOrder + 1);
        $playlist->setThemeThursday($themeThursday);
        if ($themeThursdayTitle !== '') {
            $playlist->setThemeThursdayTitle($themeThursdayTitle);
        }
        $em->persist($playlist);
        $em->flush();

        return new JsonResponse([
            'id'                    => $playlist->getId(),
            'spotifyId'             => $playlist->getSpotifyId(),
            'label'                 => $playlist->getLabel(),
            'active'                => $playlist->isActive(),
            'themeThursday'         => $playlist->isThemeThursday(),
            'themeThursdayTitle'    => $playlist->getThemeThursdayTitle(),
        ], 201);
    }

    #[Route('/api/playlists/{id}', name: 'app_admin_playlist_remove', methods: ['DELETE'])]
    public function playlistRemove(int $id, PlaylistRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $playlist = $repo->find($id);
        if (!$playlist) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        $em->remove($playlist);
        $em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/playlists/{id}/toggle', name: 'app_admin_playlist_toggle', methods: ['POST'])]
    public function playlistToggle(int $id, PlaylistRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $playlist = $repo->find($id);
        if (!$playlist) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        $playlist->setActive(!$playlist->isActive());
        $em->flush();

        return new JsonResponse(['ok' => true, 'active' => $playlist->isActive()]);
    }

    #[Route('/api/playlists/{id}/theme-thursday', name: 'app_admin_playlist_theme_thursday', methods: ['POST'])]
    public function playlistThemeThursday(int $id, Request $request, PlaylistRepository $repo, EntityManagerInterface $em): JsonResponse
    {
        $playlist = $repo->find($id);
        if (!$playlist) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        $data = json_decode($request->getContent(), true);
        $themeThursday = (bool)($data['themeThursday'] ?? false);
        $themeThursdayTitle = trim($data['themeThursdayTitle'] ?? '');

        $playlist->setThemeThursday($themeThursday);
        if ($themeThursdayTitle !== '') {
            $playlist->setThemeThursdayTitle($themeThursdayTitle);
        } elseif (!$themeThursday) {
            $playlist->setThemeThursdayTitle(null);
        }
        $em->flush();

        return new JsonResponse([
            'ok' => true,
            'themeThursday' => $playlist->isThemeThursday(),
            'themeThursdayTitle' => $playlist->getThemeThursdayTitle(),
        ]);
    }

    #[Route('/api/playlists/search', name: 'app_admin_playlist_search', methods: ['POST'])]
    public function playlistSearch(Request $request): JsonResponse
    {
        $data  = json_decode($request->getContent(), true);
        $query = trim($data['query'] ?? '');

        if ($query === '') {
            return new JsonResponse(['results' => []]);
        }

        try {
            $results = $this->spotify->searchPlaylists($query, 8);
            return new JsonResponse(['results' => $results]);
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => $e->getMessage(), 'results' => []], 500);
        }
    }

    // ── Theme Thursday ────────────────────────────────────────────────────────

    #[Route('/api/theme-vote/status', name: 'app_admin_theme_vote_status', methods: ['GET'])]
    public function themeVoteStatus(): JsonResponse
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam'));
        $monday = $now->modify('monday this week')->format('Y-m-d');
        $dayOfWeek = (int) $now->format('N');

        $counts = $this->themeVoteRepository->getVoteCounts($monday);
        $detailedVotes = $this->themeVoteRepository->getDetailedVotes($monday);
        $isOpen = $dayOfWeek >= 1 && $dayOfWeek <= 3;
        $isThursday = $dayOfWeek === 4;

        $winner = null;
        if (!empty($counts)) {
            $winner = $counts[0]['theme'];
        }

        return new JsonResponse([
            'week' => $monday,
            'day_of_week' => $dayOfWeek,
            'is_open' => $isOpen,
            'is_thursday' => $isThursday,
            'winner' => $winner,
            'counts' => $counts,
            'detailed_votes' => $detailedVotes,
        ]);
    }

    #[Route('/api/theme-vote/open', name: 'app_admin_theme_vote_open', methods: ['POST'])]
    public function themeVoteOpen(Request $request): JsonResponse
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam'));
        $dayOfWeek = (int) $now->format('N');
        $force = $request->getPayload()->getBoolean('force', false);

        if (!$force && ($dayOfWeek < 1 || $dayOfWeek > 3)) {
            return new JsonResponse(['error' => 'Voting can only be opened Monday-Wednesday'], 400);
        }

        $monday = $now->modify('monday this week')->format('Y-m-d');

        $existing = $this->themeVoteRepository->getVoteCounts($monday);
        if (!empty($existing)) {
            return new JsonResponse(['error' => 'Voting already open for this week', 'week' => $monday], 400);
        }

        return new JsonResponse(['success' => true, 'week' => $monday, 'message' => 'Theme Thursday voting opened']);
    }

    #[Route('/api/theme-vote/close', name: 'app_admin_theme_vote_close', methods: ['POST'])]
    public function themeVoteClose(Request $request): JsonResponse
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam'));
        $dayOfWeek = (int) $now->format('N');
        $force = $request->getPayload()->getBoolean('force', false);

        if (!$force && $dayOfWeek !== 3) {
            return new JsonResponse(['error' => 'Voting should be closed on Wednesday'], 400);
        }

        $monday = $now->modify('monday this week')->format('Y-m-d');

        $counts = $this->themeVoteRepository->getVoteCounts($monday);
        $detailedVotes = $this->themeVoteRepository->getDetailedVotes($monday);
        if (empty($counts)) {
            return new JsonResponse(['success' => true, 'winner' => null, 'message' => 'No votes cast this week']);
        }

        $winner = $counts[0]['theme'];

        return new JsonResponse([
            'success' => true,
            'week' => $monday,
            'winner' => $winner,
            'counts' => $counts,
            'detailed_votes' => $detailedVotes,
        ]);
    }

    // ── Teams Message ────────────────────────────────────────────────────────────

    #[Route('/api/teams-message', name: 'app_admin_teams_message', methods: ['POST'])]
    public function sendTeamsMessage(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $message = trim($data['message'] ?? '');
        $title = trim($data['title'] ?? 'SRS Radio Admin');

        if ($message === '') {
            return new JsonResponse(['error' => 'Message is required'], 400);
        }

        if ($this->teamsNotificationService === null) {
            return new JsonResponse(['error' => 'Teams webhook not configured. Set TEAMS_WEBHOOK_URL in .env'], 503);
        }

        $success = $this->teamsNotificationService->sendMessage($message, $title);

        if ($success) {
            return new JsonResponse(['success' => true, 'message' => 'Message sent to Teams']);
        }

        return new JsonResponse(['error' => 'Failed to send message to Teams'], 500);
    }

    // ── Theme Thursday Options ────────────────────────────────────────────────

    #[Route('/api/theme-thursday-options', name: 'app_admin_theme_thursday_options_list', methods: ['GET'])]
    public function themeThursdayOptionsList(): JsonResponse
    {
        $options = $this->themeThursdayOptionRepository->findActiveOptions();

        return new JsonResponse(array_map(fn(ThemeThursdayOption $o) => [
            'id'          => $o->getId(),
            'spotifyId'   => $o->getSpotifyId(),
            'label'       => $o->getLabel(),
            'title'       => $o->getTitle(),
            'sortOrder'   => $o->getSortOrder(),
            'active'      => $o->isActive(),
            'createdAt'   => $o->getCreatedAt()->getTimestamp(),
        ], $options));
    }

    #[Route('/api/theme-thursday-options', name: 'app_admin_theme_thursday_options_add', methods: ['POST'])]
    public function themeThursdayOptionsAdd(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $spotifyId = trim($data['spotifyId'] ?? '');
        $label = trim($data['label'] ?? '');
        $title = trim($data['title'] ?? '');
        $sortOrder = (int)($data['sortOrder'] ?? 0);

        if ($spotifyId === '' || $label === '' || $title === '') {
            return new JsonResponse(['error' => 'Missing required fields'], 400);
        }

        $option = new ThemeThursdayOption($spotifyId, $label, $title, $sortOrder);
        $em->persist($option);
        $em->flush();

        return new JsonResponse([
            'ok' => true,
            'id' => $option->getId(),
            'spotifyId' => $option->getSpotifyId(),
            'label' => $option->getLabel(),
            'title' => $option->getTitle(),
            'sortOrder' => $option->getSortOrder(),
            'active' => $option->isActive(),
        ]);
    }

    #[Route('/api/theme-thursday-options/{id}', name: 'app_admin_theme_thursday_options_update', methods: ['PATCH'])]
    public function themeThursdayOptionsUpdate(int $id, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $option = $this->themeThursdayOptionRepository->find($id);
        if (!$option) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        $data = json_decode($request->getContent(), true);

        if (isset($data['label'])) {
            $option->setLabel(trim($data['label']));
        }
        if (isset($data['title'])) {
            $option->setTitle(trim($data['title']));
        }
        if (isset($data['sortOrder'])) {
            $option->setSortOrder((int)$data['sortOrder']);
        }
        if (isset($data['active'])) {
            $option->setActive((bool)$data['active']);
        }

        $em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/theme-thursday-options/{id}', name: 'app_admin_theme_thursday_options_delete', methods: ['DELETE'])]
    public function themeThursdayOptionsDelete(int $id, EntityManagerInterface $em): JsonResponse
    {
        $option = $this->themeThursdayOptionRepository->find($id);
        if (!$option) {
            return new JsonResponse(['error' => 'Not found'], 404);
        }

        $em->remove($option);
        $em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /**
     * Find all running radio:start processes by inspecting the process list.
     * This works even when the PID file is missing or stale.
     *
     * @return list<int>
     */
    private function findRadioProcesses(): array
    {
        return RadioStartCommand::findRunningPids();
    }

    private function getSoccerDate(string $key): string
    {
        $file = $this->kernel->getProjectDir() . '/var/soccer-dates.json';
        if (!file_exists($file)) {
            return '';
        }

        $data = json_decode(file_get_contents($file), true);
        return $data[$key] ?? '';
    }

    private function scanColleagueImages(): array
    {
        $dir = $this->kernel->getProjectDir() . '/public/images/colleagues';
        if (!is_dir($dir)) {
            return [];
        }

        $images = [];
        foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isFile() && in_array(strtolower($file->getExtension()), ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
                $images[] = $file->getFilename();
            }
        }
        sort($images);

        return $images;
    }
}
