<?php
namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class TextToSpeechService
{
    public function __construct(
        private string              $projectDir,
        private string              $serverBaseUrl,
        private string              $provider          = 'edge', // edge | piper | elevenlabs | gtts
        private string              $voice             = 'nl-NL-MaartenNeural',
        private string              $bedFile           = '',
        private float               $bedVol            = 0.20,
        private string              $piperModel        = '',
        private string              $elevenLabsApiKey  = '',
        private string              $elevenLabsVoiceId = '',
        private ?HttpClientInterface $httpClient        = null,
        private ?LoggerInterface     $logger            = null,
        private string              $language          = 'en',
        private float               $loudness          = -14.0, // LUFS; Spotify normalises music to -14
    ) {}

    /**
     * Brings a clip to the configured loudness (LUFS, same level as Spotify music by default).
     * ffmpeg's loudnorm misses the target on short speech clips by 2–5 LU (and takes ~25 s for a
     * 20 s clip on the Pi 3), so instead: measure, apply the gain, catch the peaks with a limiter
     * and measure the result in that same ffmpeg run; correct when it is still off.
     * Each ffmpeg start costs ~1.5 s on the Pi, hence as few runs as possible.
     * Audio only (-map 0:a): cover art embedded in the source never ends up in the clip.
     *
     * @param float|null $input Loudness of $inPath when already known (measured while mixing)
     */
    private function normalizeLoudness(string $inPath, string $outPath, ?float $input = null): void
    {
        $input ??= $this->measureLoudness($inPath);
        if ($input === null || $input < -60.0) {
            // Silence or unmeasurable: convert without touching the level
            shell_exec('ffmpeg -y -i ' . escapeshellarg($inPath) . ' -map 0:a -q:a 4 ' . escapeshellarg($outPath) . ' 2>&1');
            return;
        }

        $gain = $this->loudness - $input;
        for ($pass = 0; $pass < 3; $pass++) {
            $filter = sprintf(
                'volume=%sdB,alimiter=limit=0.84:level=false:attack=5:release=50,ebur128=framelog=quiet',
                number_format(min(30.0, $gain), 2, '.', ''),
            );
            $output = $this->parseLoudness((string) shell_exec(
                'ffmpeg -hide_banner -nostats -y -i ' . escapeshellarg($inPath) . ' -map 0:a -af ' . escapeshellarg($filter)
                . ' -q:a 4 ' . escapeshellarg($outPath) . ' 2>&1'
            ));
            if ($output === null || abs($output - $this->loudness) <= 0.5) {
                return;
            }
            // The limiter takes some loudness away; push the gain up by what is still missing
            $gain += $this->loudness - $output;
        }
    }

    /**
     * Copy of an existing audio file (e.g. a commercial) at the configured loudness, kept in a
     * "normalized" folder next to it. Made once per file version and target; returns the original
     * path when ffmpeg is missing or normalising fails.
     */
    public function normalizedCopy(string $absolutePath): string
    {
        if (!is_file($absolutePath) || !$this->ffmpegAvailable()) {
            return $absolutePath;
        }

        $dir  = dirname($absolutePath) . '/normalized';
        $stem = pathinfo($absolutePath, PATHINFO_FILENAME);
        $hash = substr(sha1(filesize($absolutePath) . ':' . filemtime($absolutePath) . ':' . $this->loudness), 0, 10);
        $path = $dir . '/' . $stem . '.' . $hash . '.mp3';

        if (is_file($path) && filesize($path) > 0) {
            return $path;
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        // Older versions of this file (replaced upload or other target) are no longer needed
        foreach (glob($dir . '/' . $stem . '.*.mp3') ?: [] as $old) {
            @unlink($old);
        }

        $this->normalizeLoudness($absolutePath, $path);
        if (!is_file($path) || filesize($path) === 0) {
            @unlink($path);
            return $absolutePath;
        }
        return $path;
    }

    /** Integrated loudness in LUFS (EBU R128), or null when ffmpeg cannot measure it. */
    private function measureLoudness(string $path): ?float
    {
        return $this->parseLoudness((string) shell_exec(
            'ffmpeg -hide_banner -nostats -i ' . escapeshellarg($path) . ' -af ebur128=framelog=quiet -f null - 2>&1'
        ));
    }

    /** Integrated loudness from the summary an ebur128 filter prints at the end of an ffmpeg run. */
    private function parseLoudness(string $out): ?float
    {
        // The summary at the end holds the integrated value; the last "I:" line is that one
        return preg_match_all('/^\s*I:\s*(-?[\d.]+|-inf)\s*LUFS/m', $out, $m) && is_numeric(end($m[1]))
            ? (float) end($m[1])
            : null;
    }

    public function setVoice(string $voice): void
    {
        $this->voice = $voice;
    }

    public function getServerBaseUrl(): string
    {
        return $this->serverBaseUrl;
    }

    public function setServerBaseUrl(string $url): void
    {
        $this->serverBaseUrl = $url;
    }

    public function generate(string $text): string
    {
        $dir = $this->projectDir . '/public/sounds/dj';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $voicePath = $dir . '/' . sha1($text . $this->provider . $this->voice . $this->piperModel . $this->elevenLabsVoiceId) . '_voice.mp3';
        $this->generateVoice($text, $voicePath);

        $bedAbsPath = $this->pickBedFile();
        if ($bedAbsPath && $this->ffmpegAvailable()) {
            $mixFilename = sha1($text . $this->provider . $this->voice . $this->piperModel . $this->elevenLabsVoiceId . $bedAbsPath . $this->bedVol . $this->loudness) . '.mp3';
            $mixPath     = $dir . '/' . $mixFilename;

            if (!file_exists($mixPath) || filesize($mixPath) === 0) {
                @unlink($mixPath);
                $this->mixWithBed($voicePath, $bedAbsPath, $mixPath);
            }

            @unlink($voicePath);
            return rtrim($this->serverBaseUrl, '/') . '/sounds/dj/' . $mixFilename;
        }

        $finalFilename = sha1($text . $this->provider . $this->voice . $this->piperModel . $this->elevenLabsVoiceId . $this->loudness) . '.mp3';
        $finalPath     = $dir . '/' . $finalFilename;
        if ($this->ffmpegAvailable()) {
            $this->normalizeLoudness($voicePath, $finalPath);
            @unlink($voicePath);
        } elseif ($voicePath !== $finalPath) {
            rename($voicePath, $finalPath);
        }

        return rtrim($this->serverBaseUrl, '/') . '/sounds/dj/' . $finalFilename;
    }

    public function getDuration(string $url): float
    {
        $filename = basename(parse_url($url, PHP_URL_PATH));
        $path     = $this->projectDir . '/public/sounds/dj/' . $filename;

        return $this->getFileDuration($path);
    }

    public function getFileDuration(string $absolutePath): float
    {
        if (!file_exists($absolutePath)) {
            return 20.0;
        }

        $output  = shell_exec('ffprobe -v error -show_entries format=duration -of csv=p=0 ' . escapeshellarg($absolutePath) . ' 2>/dev/null');
        $seconds = (float) trim($output ?: '0');

        return $seconds > 0 ? $seconds : 20.0;
    }

    public function delete(string $url): void
    {
        $filename = basename(parse_url($url, PHP_URL_PATH));
        $path     = $this->projectDir . '/public/sounds/dj/' . $filename;
        if (file_exists($path)) {
            unlink($path);
        }
    }

    private function generateVoice(string $text, string $path): void
    {
        if (file_exists($path) && filesize($path) === 0) {
            unlink($path);
        }

        if (file_exists($path)) {
            return;
        }

        match ($this->provider) {
            'elevenlabs' => $this->generateVoiceElevenLabs($text, $path),
            'piper'      => $this->generateVoicePiper($text, $path),
            'gtts'       => $this->generateVoiceGtts($text, $path),
            default      => $this->generateVoiceEdgeTtsWithFallback($text, $path),
        };
    }

    // edge-tts depends on an unofficial Microsoft endpoint that breaks now and then
    // (e.g. 403 on outdated client versions), so fall back to piper (if a model is
    // configured) and then gTTS (if gtts-cli is installed).
    private function generateVoiceEdgeTtsWithFallback(string $text, string $path): void
    {
        $fallbacks = [];
        if ($this->piperModel !== '' && is_file($this->projectDir . '/' . ltrim($this->piperModel, '/'))) {
            $fallbacks['piper'] = fn() => $this->generateVoicePiper($text, $path);
        }
        if ($this->findBinary('gtts-cli') !== null) {
            $fallbacks['gtts'] = fn() => $this->generateVoiceGtts($text, $path);
        }

        try {
            $this->generateVoiceEdgeTts($text, $path);
            return;
        } catch (\RuntimeException $edgeError) {
            if (!$fallbacks) {
                throw $edgeError;
            }
            $error = $edgeError;
        }

        foreach ($fallbacks as $name => $generate) {
            $lines = preg_split('/\R/', trim($error->getMessage()));
            $this->logger?->warning('TTS mislukt, terugvallen op ' . $name . ': ' . end($lines));

            try {
                $generate();
                return;
            } catch (\RuntimeException $fallbackError) {
                $error = new \RuntimeException($error->getMessage() . "\n\n" . $name . ' fallback ook mislukt: ' . $fallbackError->getMessage(), 0, $fallbackError);
            }
        }

        throw $error;
    }

    private function generateVoiceElevenLabs(string $text, string $path): void
    {
        if (!$this->elevenLabsApiKey || !$this->elevenLabsVoiceId) {
            throw new \RuntimeException('ElevenLabs API key or voice ID not configured.');
        }

        if ($this->httpClient === null) {
            throw new \RuntimeException('HttpClient not injected for ElevenLabs.');
        }

        $response = $this->httpClient->request(
            'POST',
            'https://api.elevenlabs.io/v1/text-to-speech/' . $this->elevenLabsVoiceId,
            [
                'headers' => [
                    'xi-api-key'   => $this->elevenLabsApiKey,
                    'Content-Type' => 'application/json',
                    'Accept'       => 'audio/mpeg',
                ],
                'json' => [
                    'text'          => $text,
                    'model_id'      => 'eleven_multilingual_v2',
                    'voice_settings' => [
                        'stability'        => 0.5,
                        'similarity_boost' => 0.75,
                    ],
                ],
            ]
        );

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('ElevenLabs API error (' . $response->getStatusCode() . '): ' . $response->getContent(false));
        }

        file_put_contents($path, $response->getContent());

        if (!file_exists($path) || filesize($path) === 0) {
            @unlink($path);
            throw new \RuntimeException('ElevenLabs returned empty audio.');
        }
    }

    private function generateVoicePiper(string $text, string $mp3Path): void
    {
        $modelAbs = $this->projectDir . '/' . ltrim($this->piperModel, '/');
        $wavPath  = substr($mp3Path, 0, -4) . '.wav';

        $cmd    = 'echo ' . escapeshellarg($text)
                . ' | ' . ($this->findBinary('piper') ?? 'piper') . ' --model ' . escapeshellarg($modelAbs)
                . ' --output_file ' . escapeshellarg($wavPath) . ' 2>&1';
        $output = shell_exec($cmd);

        if (!file_exists($wavPath) || filesize($wavPath) === 0) {
            @unlink($wavPath);
            throw new \RuntimeException('piper mislukt: ' . ($output ?? 'geen output'));
        }

        // Convert WAV → MP3
        $cmd = 'ffmpeg -y -i ' . escapeshellarg($wavPath)
             . ' -q:a 4 ' . escapeshellarg($mp3Path) . ' 2>&1';
        shell_exec($cmd);
        @unlink($wavPath);

        if (!file_exists($mp3Path) || filesize($mp3Path) === 0) {
            @unlink($mp3Path);
            throw new \RuntimeException('piper WAV→MP3 conversie mislukt');
        }
    }

    private function generateVoiceEdgeTts(string $text, string $path): void
    {
        $cmd    = ($this->findBinary('edge-tts') ?? 'edge-tts') . ' --voice ' . escapeshellarg($this->voice)
                . ' --text ' . escapeshellarg($text)
                . ' --write-media ' . escapeshellarg($path) . ' 2>&1';
        $output = shell_exec($cmd);

        if (!file_exists($path) || filesize($path) === 0) {
            @unlink($path);
            throw new \RuntimeException('edge-tts mislukt: ' . ($output ?? 'geen output'));
        }
    }

    // Google Translate voice via gTTS (pipx install gTTS). Light enough for a Pi 3,
    // unlike piper, but needs internet.
    private function generateVoiceGtts(string $text, string $path): void
    {
        $cmd    = ($this->findBinary('gtts-cli') ?? 'gtts-cli')
                . ' --lang ' . escapeshellarg($this->language ?: 'en')
                . ' --output ' . escapeshellarg($path)
                . ' ' . escapeshellarg($text) . ' 2>&1';
        $output = shell_exec($cmd);

        if (!file_exists($path) || filesize($path) === 0) {
            @unlink($path);
            throw new \RuntimeException('gtts mislukt: ' . ($output ?? 'geen output'));
        }
    }

    // The radio may run under a different user or a minimal PATH (e.g. started from
    // the admin page), so also look in the pipx/pip --user dirs of every user.
    private function findBinary(string $name): ?string
    {
        $candidates = array_merge(
            ['/usr/local/bin/' . $name],
            glob('/home/*/.local/bin/' . $name) ?: [],
        );
        foreach ($candidates as $p) {
            if (is_executable($p)) {
                return escapeshellarg($p);
            }
        }

        $found = trim((string) shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));

        return $found !== '' ? escapeshellarg($found) : null;
    }

    public function generateWithBed(string $text, string $bedPath, float $bedVol = 0.35): string
    {
        $dir = $this->projectDir . '/public/sounds/dj';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $voicePath = $dir . '/' . sha1($text . $this->provider . $this->voice . $this->piperModel . $this->elevenLabsVoiceId) . '_voice.mp3';
        $this->generateVoice($text, $voicePath);

        if ($this->ffmpegAvailable() && file_exists($bedPath)) {
            $mixFilename = sha1($text . $this->provider . $this->voice . $bedPath . $bedVol . $this->loudness) . '.mp3';
            $mixPath     = $dir . '/' . $mixFilename;
            if (!file_exists($mixPath) || filesize($mixPath) === 0) {
                @unlink($mixPath);
                $this->mixWithBed($voicePath, $bedPath, $mixPath, $bedVol);
            }
            @unlink($voicePath);
            return rtrim($this->serverBaseUrl, '/') . '/sounds/dj/' . $mixFilename;
        }

        $finalFilename = sha1($text . $this->provider . $this->voice . $this->piperModel . $this->elevenLabsVoiceId . $this->loudness) . '.mp3';
        $finalPath     = $dir . '/' . $finalFilename;
        if ($this->ffmpegAvailable()) {
            $this->normalizeLoudness($voicePath, $finalPath);
            @unlink($voicePath);
        } elseif ($voicePath !== $finalPath) {
            rename($voicePath, $finalPath);
        }
        return rtrim($this->serverBaseUrl, '/') . '/sounds/dj/' . $finalFilename;
    }

    private function mixWithBed(string $voicePath, string $bedPath, string $outPath, ?float $volOverride = null): void
    {
        $vol     = number_format($volOverride ?? $this->bedVol, 2, '.', '');
        $rawPath = $outPath . '.raw.wav';

        $voiceDur     = (float) trim(shell_exec(
            'ffprobe -v error -show_entries format=duration -of csv=p=0 '
            . escapeshellarg($voicePath) . ' 2>/dev/null'
        ) ?: '0');
        $tail         = 2.5;
        $bedFadeStart = number_format(max(0.0, $voiceDur + 0.3), 3, '.', '');
        $bedFadeDur   = number_format($tail - 0.3, 3, '.', '');

        $cmd = 'ffmpeg -hide_banner -nostats -y'
             . ' -i ' . escapeshellarg($voicePath)
             . ' -stream_loop -1 -i ' . escapeshellarg($bedPath)
             . ' -filter_complex '
             . escapeshellarg(
                 "[0:a]apad=pad_dur={$tail}[voice];"
                 . "[1:a]volume={$vol},afade=t=in:d=0.3,afade=t=out:st={$bedFadeStart}:d={$bedFadeDur}[bed];"
                 . '[voice][bed]amix=inputs=2:duration=first,ebur128=framelog=quiet[out]'
             )
             . ' -map [out] '
             . escapeshellarg($rawPath)
             . ' 2>&1';

        $output = shell_exec($cmd);

        if (!file_exists($rawPath) || filesize($rawPath) === 0) {
            @unlink($rawPath);
            throw new \RuntimeException('ffmpeg mix mislukt: ' . ($output ?? 'geen output'));
        }

        // The mix run measured itself; no separate measuring pass needed
        $this->normalizeLoudness($rawPath, $outPath, $this->parseLoudness((string) $output));
        @unlink($rawPath);

        if (!file_exists($outPath) || filesize($outPath) === 0) {
            @unlink($outPath);
            throw new \RuntimeException('ffmpeg normaliseren mislukt');
        }
    }

    private function pickBedFile(): string
    {
        if (!$this->bedFile) {
            return '';
        }

        $abs  = $this->projectDir . '/' . ltrim($this->bedFile, '/');
        $dir  = dirname($abs);
        $stem = rtrim(pathinfo($abs, PATHINFO_FILENAME), '0123456789');
        $ext  = pathinfo($abs, PATHINFO_EXTENSION);

        $candidates = array_filter(
            glob($dir . '/' . $stem . '*.' . $ext) ?: [],
            'file_exists'
        );

        return $candidates ? $candidates[array_rand($candidates)] : $abs;
    }

    private function ffmpegAvailable(): bool
    {
        return !empty(shell_exec('which ffmpeg 2>/dev/null'));
    }
}
