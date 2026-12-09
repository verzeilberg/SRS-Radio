<?php
namespace App\Controller;

use App\Entity\SonosToken;
use App\Entity\SpotifyToken;
use App\Repository\ColleagueRepository;
use App\Repository\ThemeThursdayOptionRepository;
use App\Repository\ThemeVoteRepository;
use App\Repository\TrackRepository;
use App\Service\JiraService;
use App\Service\NewsService;
use App\Service\RadioStateService;
use App\Service\WeatherService;
use App\Service\RemoteRadioService;
use App\Service\SonosService;
use App\Service\SpotifyService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class RadioController extends AbstractController
{
    public function __construct(
        private SpotifyService $spotifyService,
        private SonosService $sonosService,
        private TrackRepository $trackRepository,
        private RadioStateService $radioState,
        private EntityManagerInterface $em,
        private ThemeVoteRepository $themeVoteRepository,
        private ThemeThursdayOptionRepository $themeThursdayOptionRepository,
        private ColleagueRepository $colleagueRepository,
        private JiraService $jiraService,
        private NewsService $newsService,
        private WeatherService $weatherService,
        private RemoteRadioService $remoteRadio,
        private string $jiraAlarmAccount,
        private string $jiraAlarmLabels,
        private string $projectDir,
        private string $teamsInboundSecret = '',
        private bool $themeVoteTestMode = false,
    ) {}

    #[Route('/', name: 'app_radio', methods: ['GET'])]
    public function index(): Response
    {
        $soccerFile = $this->projectDir . '/var/soccer-dates.json';
        $soccerStart = '';
        $soccerEnd   = '';
        if (file_exists($soccerFile)) {
            $data = json_decode(file_get_contents($soccerFile), true);
            $soccerStart = $data['start'] ?? '';
            $soccerEnd   = $data['end'] ?? '';
        }

        return $this->render('radio/index.html.twig', [
            'station'           => 'SRS FM',
            'soccer_start'      => $soccerStart,
            'soccer_end'        => $soccerEnd,
            'theme_vote_test_mode' => $this->themeVoteTestMode,
        ]);
    }

    #[Route('/api/jira-tickets', methods: ['GET'])]
    public function jiraTickets(): JsonResponse
    {
        $stateFile = $this->projectDir . '/var/jira-state.json';

        if (file_exists($stateFile) && (time() - filemtime($stateFile)) < 120) {
            $data    = json_decode(file_get_contents($stateFile), true);
            $pending = $this->pendingAlarmKeys();
            $tickets = array_filter($data['tickets'] ?? [], fn(array $t) => !in_array($t['key'] ?? null, $pending, true));
            return new JsonResponse(array_values($tickets));
        }

        // Fallback when jira:monitor is not running
        try {
            $labels  = array_values(array_filter(array_map('trim', explode(',', $this->jiraAlarmLabels))));
            $tickets = $this->jiraService->getHighestPriorityTickets($labels, $this->jiraAlarmAccount);
            return new JsonResponse(array_values($tickets));
        } catch (\Throwable) {
            return new JsonResponse([]);
        }
    }

    /**
     * Ticket keys whose alarm clip radio:start is still generating. They stay hidden so the
     * red block appears together with the fullscreen alarm. Stale files are ignored, so a
     * stopped radio never hides a ticket for long.
     */
    private function pendingAlarmKeys(): array
    {
        $keys = [];
        foreach (['/var/jira-alarm.json', '/var/jira-alarm.json.processing'] as $file) {
            $path = $this->projectDir . $file;
            if (!file_exists($path) || (time() - filemtime($path)) > 180) {
                continue;
            }
            $decoded = json_decode((string) @file_get_contents($path), true);
            $alarms  = is_array($decoded) ? (isset($decoded['key']) ? [$decoded] : $decoded) : [];
            foreach ($alarms as $alarm) {
                if (isset($alarm['key'])) {
                    $keys[] = $alarm['key'];
                }
            }
        }

        return $keys;
    }

    #[Route('/setup', name: 'setup', methods: ['GET'])]
    public function setup(): Response
    {
        $spotifyToken = $this->em->getRepository(SpotifyToken::class)->findOneBy([]);
        $sonosToken   = $this->em->getRepository(SonosToken::class)->findOneBy([]);

        return $this->render('radio/setup.html.twig', [
            'spotify_connected' => $spotifyToken !== null && !$spotifyToken->isExpired(),
            'sonos_connected'   => $sonosToken   !== null && !$sonosToken->isExpired(),
        ]);
    }

    #[Route('/api/now-playing', methods: ['GET'])]
    public function nowPlaying(): JsonResponse
    {
        $state  = $this->radioState->getState();

        // If local radio is idle, check if remote radio is running
        $remoteState = null;
        if (($state['status'] ?? 'idle') === 'idle') {
            $remoteStatus = $this->remoteRadio->status();
            if (($remoteStatus['running'] ?? false) && ($remoteStatus['state']['status'] ?? '') === 'playing') {
                $remoteState = $remoteStatus['state'];
            }
        }

        // Use remote state if available, otherwise local
        $sourceState = $remoteState ?? $state;

        $isIdle = ($sourceState['status'] ?? 'idle') === 'idle';
        $track  = $isIdle ? '—' : ($sourceState['track_title']  ?? '—');
        $artist = $isIdle ? '—' : ($sourceState['track_artist'] ?? '—');

        $radioIsPlaying   = $sourceState['status'] === 'playing';
        $playback         = $radioIsPlaying ? ($this->spotifyService->getCurrentPlayback() ?? []) : [];
        $spotifyIsPlaying = $radioIsPlaying && ($playback['is_playing'] ?? false);

        // Primary source: state file written by radio:start when track begins
        $durationMs = (int) ($sourceState['track_duration_ms'] ?? 0);
        $progressMs = 0;
        if ($durationMs > 0 && isset($sourceState['track_started_at'])) {
            $progressMs = (int) ((time() - $sourceState['track_started_at']) * 1000);
            $progressMs = min($progressMs, $durationMs);
        }

        // Fallback 1: Spotify Connect playback API (accurate when using Spotify Connect)
        if ($durationMs === 0) {
            $progressMs = $playback['progress_ms'] ?? 0;
            $durationMs = $playback['duration_ms'] ?? 0;
        }

        // Fallback 2: Sonos UPnP GetPositionInfo (works for HTTP clips, not Spotify streams)
        if ($durationMs === 0 && $radioIsPlaying) {
            try {
                $pos = $this->sonosService->getPositionInfo();
                if ($pos['duration'] > 0) {
                    $durationMs = (int) ($pos['duration'] * 1000);
                    $progressMs = (int) ($pos['position'] * 1000);
                }
            } catch (\Throwable) {}
        }

        $response = new JsonResponse([
            'track'             => $track,
            'artist'            => $artist,
            'image'             => $sourceState['track_image'] ?? $playback['album_image'] ?? null,
            'dj_text'           => $isIdle ? null : ($sourceState['dj_text'] ?? null),
            'progress_ms'       => $progressMs,
            'duration_ms'       => $durationMs,
            'is_playing'        => $spotifyIsPlaying || $radioIsPlaying,
            'status'            => $sourceState['status'],
            'start_at'          => $sourceState['start_at'] ?? null,
            'dj_clip_url'       => $sourceState['dj_clip_url'] ?? null,
            'playback_method'   => $sourceState['playback_method'] ?? null,
            'next_track_title'  => $isIdle ? null : ($sourceState['next_track_title'] ?? null),
            'next_track_artist' => $isIdle ? null : ($sourceState['next_track_artist'] ?? null),
            'birthday_active'   => (bool) ($sourceState['birthday_active'] ?? false),
            'birthday_name'     => $sourceState['birthday_name'] ?? null,
            'birthday_picture'  => isset($sourceState['birthday_picture']) ? '/images/colleagues/' . $sourceState['birthday_picture'] : null,
            'alarm_active'      => (bool) ($sourceState['alarm_active'] ?? false),
            'alarm_key'         => $sourceState['alarm_key'] ?? null,
            'alarm_summary'     => $sourceState['alarm_summary'] ?? null,
        ]);

        $response->headers->set('Cache-Control', 'no-cache, no-store, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }

    #[Route('/api/dj-clip-done', methods: ['POST'])]
    public function djClipDone(): JsonResponse
    {
        $this->radioState->markDjClipDone();
        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/news-headlines', methods: ['GET'])]
    public function newsHeadlines(): JsonResponse
    {
        $headlines = $this->newsService->getHeadlines(20);
        return new JsonResponse($headlines);
    }

    #[Route('/api/weather', methods: ['GET'])]
    public function weather(): JsonResponse
    {
        $weather = $this->weatherService->getCurrent();
        if (!$weather) {
            return new JsonResponse(['error' => 'Weather unavailable'], 503);
        }
        return new JsonResponse($weather);
    }

    #[Route('/api/birthdays', methods: ['GET'])]
    public function birthdays(): JsonResponse
    {
        $birthdays = $this->colleagueRepository->findUpcomingBirthdays(3);
        $data = array_map(fn($c) => [
            'name' => $c->getName(),
            'birthdate' => $c->getBirthdate()->format('d-m'),
            'days_until' => $c->daysUntil,
            'picture' => $c->getPicture() ? '/images/colleagues/' . $c->getPicture() : null,
        ], $birthdays);
        return new JsonResponse($data);
    }

    private const TEAMS_MESSAGES_KEEP = 10;

    /**
     * Receives a Teams channel message from a Power Automate flow.
     *
     * Header: X-Teams-Secret: <TEAMS_INBOUND_SECRET>
     * Body:   { "id", "channel", "author", "content" (HTML allowed), "timestamp", "url" }
     */
    #[Route('/api/teams-message', methods: ['POST'])]
    public function teamsMessage(Request $request): JsonResponse
    {
        if ($this->teamsInboundSecret === '') {
            return new JsonResponse(['error' => 'TEAMS_INBOUND_SECRET not configured'], 503);
        }
        if (!hash_equals($this->teamsInboundSecret, (string) $request->headers->get('X-Teams-Secret', ''))) {
            return new JsonResponse(['error' => 'Unauthorized'], 401);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return new JsonResponse(['error' => 'Invalid JSON'], 400);
        }

        $content = $this->teamsHtmlToText((string) ($data['content'] ?? ''));
        if ($content === '') {
            // Reactions, edits without text, attachments-only posts: nothing to show
            return new JsonResponse(['ok' => true, 'skipped' => true]);
        }

        try {
            $timestamp = (new \DateTimeImmutable((string) ($data['timestamp'] ?? 'now')))->format('c');
        } catch (\Exception) {
            $timestamp = (new \DateTimeImmutable())->format('c');
        }

        $url = $data['url'] ?? null;
        $message = [
            'id'        => (string) ($data['id'] ?? sha1($timestamp . $content)),
            'channel'   => mb_substr(trim((string) ($data['channel'] ?? $data['title'] ?? 'Teams')), 0, 80),
            'author'    => mb_substr(trim((string) ($data['author'] ?? 'Onbekend')), 0, 80),
            'content'   => mb_strlen($content) > 500 ? mb_substr($content, 0, 499) . '…' : $content,
            'timestamp' => $timestamp,
            'url'       => is_string($url) && str_starts_with($url, 'https://') ? $url : null,
        ];

        $file = $this->projectDir . '/var/teams-messages.json';
        $fp = fopen($file, 'c+');
        flock($fp, LOCK_EX);
        $messages = json_decode(stream_get_contents($fp) ?: '[]', true) ?: [];
        // Same id again (e.g. Power Automate retry) replaces the earlier copy
        $messages = array_values(array_filter($messages, fn(array $m) => ($m['id'] ?? null) !== $message['id']));
        $messages[] = $message;
        usort($messages, fn(array $a, array $b) => strcmp($b['timestamp'], $a['timestamp']));
        $messages = array_slice($messages, 0, self::TEAMS_MESSAGES_KEEP);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($messages, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        flock($fp, LOCK_UN);
        fclose($fp);

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/api/teams-message', methods: ['GET'])]
    public function getTeamsMessage(): JsonResponse
    {
        $file = $this->projectDir . '/var/teams-messages.json';
        $messages = file_exists($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
        return new JsonResponse(['messages' => $messages]);
    }

    /** Teams delivers message bodies as HTML; the dashboard shows plain text. */
    private function teamsHtmlToText(string $html): string
    {
        $html = preg_replace('#<(br|/p|/div|/li)\b[^>]*>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = preg_replace("/\s*\n\s*/", "\n", $text);
        return trim($text);
    }

    #[Route('/api/theme-vote/public-status', methods: ['GET'])]
    public function themeVotePublicStatus(): JsonResponse
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam'));
        $monday = $now->modify('monday this week')->format('Y-m-d');
        $dayOfWeek = (int) $now->format('N');

        $isVotingOpen = $dayOfWeek >= 1 && $dayOfWeek <= 3;
        $isThursday = $dayOfWeek === 4;

        $counts = $this->themeVoteRepository->getVoteCounts($monday);
        $availableThemes = $this->themeThursdayOptionRepository->findAvailableTitles();

        $winner = null;
        if (!empty($counts)) {
            $winner = $counts[0]['theme'];
        }

        return new JsonResponse([
            'week' => $monday,
            'day_of_week' => $dayOfWeek,
            'is_open' => $isVotingOpen,
            'is_thursday' => $isThursday,
            'winner' => $winner,
            'counts' => $counts,
            'available_themes' => $availableThemes,
        ]);
    }
}
