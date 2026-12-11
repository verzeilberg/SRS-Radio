<?php
namespace App\Service;

use App\Entity\SongRequest;
use App\Repository\SongRequestRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Song suggestions for one listener, based on what they requested before: Groq names songs
 * that fit their taste, Spotify supplies the playable track. Spotify's own recommendation API
 * is closed to new apps, hence the detour.
 */
class SongSuggestionService
{
    private const HISTORY_SIZE  = 30;
    private const ASK_FOR       = 15; // Groq makes up some titles, which Spotify then does not find
    private const CACHE_TTL     = 6 * 3600;
    private const RETRY_TTL     = 60; // after a failed Groq call

    public function __construct(
        private HttpClientInterface $httpClient,
        private SpotifyService $spotify,
        private SongRequestRepository $repo,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        #[Autowire(env: 'GROQ_API_KEY')] private string $groqApiKey,
    ) {}

    /**
     * Up to $count tracks in the shape of SpotifyService::searchTracks(), none of them
     * requested before by this listener. Empty when there is no history yet or Groq fails.
     */
    public function suggestFor(string $requestedBy, int $count = 5): array
    {
        $history = $this->repo->findHistoryFor($requestedBy, self::HISTORY_SIZE);
        if (!$history) {
            return [];
        }

        // A new request changes the key, so suggestions follow the listener's latest taste
        $key = 'song_suggestions_' . sha1($requestedBy . '|' . implode(',', array_map(fn(SongRequest $r) => $r->getId(), $history)) . '|' . $count);

        return $this->cache->get($key, function (ItemInterface $item) use ($history, $count): array {
            $suggestions = $this->build($history, $count);
            $item->expiresAfter($suggestions ? self::CACHE_TTL : self::RETRY_TTL);
            return $suggestions;
        });
    }

    /** @param SongRequest[] $history */
    private function build(array $history, int $count): array
    {
        $names = $this->askGroq($history);

        // Spotify id and title + artist: a remaster or single version has another id
        $seen = [];
        foreach ($history as $r) {
            $seen[$r->getSpotifyId()] = true;
            $seen[$this->songKey($r->getTitle(), $r->getArtist())] = true;
        }
        $tracks = [];

        foreach ($names as $name) {
            $track = $this->findOnSpotify($name['title'], $name['artist']);
            if ($track === null) {
                continue;
            }
            $key = $this->songKey($track['title'], $track['artist']);
            if (isset($seen[$track['id']]) || isset($seen[$key])) {
                continue;
            }
            $seen[$track['id']] = $seen[$key] = true;
            $tracks[] = $track;
            if (count($tracks) >= $count) {
                break;
            }
        }

        return $tracks;
    }

    /**
     * @param SongRequest[] $history
     * @return list<array{title: string, artist: string}>
     */
    private function askGroq(array $history): array
    {
        $askFor = self::ASK_FOR;
        $list   = implode("\n", array_map(
            fn(SongRequest $r) => '- ' . $r->getTitle() . ' — ' . $r->getArtist(),
            $history,
        ));

        $prompt = <<<PROMPT
            A listener of an office radio station requested these songs before (newest first):
            {$list}

            Suggest {$askFor} other existing songs this listener is likely to enjoy, based on the genres, eras and moods above.
            Rules:
            - Only real, released songs that are on Spotify; use their exact title and main artist.
            - None of the songs listed above.
            - Mix it up: at most 2 songs per artist, and include artists that are not in the list.
            Answer with JSON only: {"songs": [{"title": "...", "artist": "..."}]}
            PROMPT;

        // Groq now and then returns nothing usable; one retry, but not when rate limited
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $names = $this->requestNames($prompt, $rateLimited);
            if ($names || $rateLimited) {
                return $names;
            }
        }

        return [];
    }

    /** @return list<array{title: string, artist: string}> */
    private function requestNames(string $prompt, ?bool &$rateLimited): array
    {
        $rateLimited = false;
        try {
            $response = $this->httpClient->request('POST', 'https://api.groq.com/openai/v1/chat/completions', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->groqApiKey,
                    'Content-Type'  => 'application/json',
                ],
                'json' => [
                    'model'                 => 'openai/gpt-oss-20b',
                    'messages'              => [['role' => 'user', 'content' => $prompt]],
                    // No JSON mode: Groq rejects its own output with json_validate_failed now and then.
                    // Low reasoning keeps it from spending the whole budget (and the shared
                    // tokens-per-minute limit the DJ also needs) on thinking.
                    'reasoning_effort'      => 'low',
                    'max_completion_tokens' => 2000,
                    'temperature'           => 0.9,
                ],
                'timeout' => 20,
            ]);

            $status = $response->getStatusCode();
            if ($status !== 200) {
                $rateLimited = $status === 429;
                $this->logger->warning('Song suggestions: Groq returned {status}: {body}', [
                    'status' => $status,
                    'body'   => substr($response->getContent(false), 0, 500),
                ]);
                return [];
            }

            $content = (string) ($response->toArray()['choices'][0]['message']['content'] ?? '');
        } catch (\Throwable $e) {
            $this->logger->warning('Song suggestions: Groq call failed: {message}', ['message' => $e->getMessage()]);
            return [];
        }

        // The JSON object, also when wrapped in a code fence or a sentence
        $start = strpos($content, '{');
        $end   = strrpos($content, '}');
        $data  = $start !== false && $end > $start ? json_decode(substr($content, $start, $end - $start + 1), true) : null;
        $songs = is_array($data) ? ($data['songs'] ?? []) : [];

        $names = [];
        foreach (is_array($songs) ? $songs : [] as $song) {
            $title  = is_array($song) ? trim((string) ($song['title'] ?? '')) : '';
            $artist = is_array($song) ? trim((string) ($song['artist'] ?? '')) : '';
            if ($title !== '' && $artist !== '') {
                $names[] = ['title' => $title, 'artist' => $artist];
            }
        }

        if (!$names) {
            $this->logger->warning('Song suggestions: no songs in Groq answer: {content}', ['content' => substr($content, 0, 500)]);
        }

        return $names;
    }

    /** "Mr. Brightside - 2020 Remaster" by "The Killers, X" and "mr brightside" by "the killers" match */
    private function songKey(string $title, string $artist): string
    {
        $title  = preg_replace('/\s+[-(\[].*$/u', '', $title);
        $artist = explode(',', $artist)[0];
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $title . '|' . $artist));
    }

    private function findOnSpotify(string $title, string $artist): ?array
    {
        // "Lil Kleine & Ronnie Flex" or "X feat. Y": Spotify lists the artists separately
        $artist = preg_split('/\s*(?:,|&|\bfeat\.?|\bft\.?|\bx\b)\s*/iu', $artist)[0] ?: $artist;

        // Spotify also matches loosely on artist:"…" (Nielson finds Carl Nielsen), so every hit
        // must have the artist itself among its artists
        $queries = [
            [sprintf('track:"%s" artist:"%s"', str_replace('"', '', $title), str_replace('"', '', $artist)), 1],
            [$title . ' ' . $artist, 3],
        ];
        foreach ($queries as [$query, $limit]) {
            foreach ($this->spotify->searchTracks($query, $limit) as $track) {
                if ($this->hasArtist($track['artist'], $artist)) {
                    return $track;
                }
            }
        }

        return null;
    }

    /** Whether $artist is one of the comma-separated $artists, ignoring case, accents and punctuation */
    private function hasArtist(string $artists, string $artist): bool
    {
        $norm = fn(string $s) => preg_replace('/[^a-z0-9]+/', '', strtolower(
            \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s
        ));

        $wanted = $norm($artist);
        foreach (explode(',', $artists) as $candidate) {
            if ($norm($candidate) === $wanted) {
                return true;
            }
        }

        return false;
    }
}
