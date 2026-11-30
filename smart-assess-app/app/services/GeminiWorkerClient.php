<?php
declare(strict_types=1);

require_once __DIR__ . '/AiDocumentWorker.php';
require_once __DIR__ . '/AiWorkerClient.php';
require_once __DIR__ . '/GeminiClient.php';

/**
 * Runs the AI document check inside the dispatcher process with Gemini doing
 * the reading (in place of Tesseract) and the analysis (in place of Ollama).
 * Same methods the dispatcher uses on AiWorkerClient, so the queue, retries,
 * rule checks and result validation are unchanged. Selected with
 * SMART_ASSESS_AI_ENGINE=gemini (bin/ai-verification-dispatch.php).
 *
 * Settings (environment):
 *   SMART_ASSESS_GEMINI_KEY_FILE     file holding only the API key, outside the web root, mode 0600
 *   SMART_ASSESS_WORKER_STATE_DIR    private folder for a job's files while it runs (outside the web root)
 *   SMART_ASSESS_GEMINI_MODEL        optional, default gemini-3.8-flash
 *   SMART_ASSESS_GEMINI_JOB_SECONDS  optional, 60-1800, default 600
 */
final class GeminiWorkerClient
{
    public function __construct(private readonly AiDocumentWorker $worker, private readonly int $jobSeconds)
    {
    }

    public static function fromEnvironment(): self
    {
        $keyFile = trim((string) getenv('SMART_ASSESS_GEMINI_KEY_FILE'));
        $stateDirectory = trim((string) getenv('SMART_ASSESS_WORKER_STATE_DIR'));
        if ($keyFile === '' || $stateDirectory === '') {
            throw new InvalidArgumentException('SMART_ASSESS_GEMINI_KEY_FILE and SMART_ASSESS_WORKER_STATE_DIR must be set for the Gemini engine.');
        }
        $model = trim((string) getenv('SMART_ASSESS_GEMINI_MODEL')) ?: 'gemini-3.8-flash';
        $seconds = (int) (getenv('SMART_ASSESS_GEMINI_JOB_SECONDS') ?: 600);
        if ($seconds < 60 || $seconds > AiDocumentWorker::MAX_BUDGET_SECONDS) {
            throw new InvalidArgumentException('SMART_ASSESS_GEMINI_JOB_SECONDS must be between 60 and ' . AiDocumentWorker::MAX_BUDGET_SECONDS . '.');
        }
        return self::forClient(GeminiClient::fromKeyFile($keyFile, $model, 240), $stateDirectory, $seconds);
    }

    public static function forClient(GeminiClient $gemini, string $stateDirectory, int $jobSeconds = 600): self
    {
        $ocrFactory = static fn (string $jobDirectory, int $seconds): GeminiOcr => new GeminiOcr($gemini, $seconds);
        $chat = static fn (string $system, string $user, array $schema, float $temperature, ?int $timeout = null): mixed
            => $gemini->chatJson($system, $user, $schema, $temperature, $timeout);
        $worker = new AiDocumentWorker($stateDirectory, $ocrFactory, $chat, $gemini->model(), null, $gemini->model(),
            16_000, $jobSeconds, 240);
        return new self($worker, $jobSeconds);
    }

    /** Settings were checked when this client was built; Gemini outages are handled per job (retried later). */
    public function health(): string
    {
        return AiWorkerClient::HEALTH_READY;
    }

    public function analyze(array $job): array
    {
        $job['time_budget_seconds'] = $this->jobSeconds;
        try {
            return $this->worker->run(AiDocumentWorker::validateJob($job));
        } catch (RuntimeException $exception) {
            // Gemini busy, over quota or unreachable is an outage, not a crash of this job:
            // retried later without using up the job's attempts.
            throw $exception->getMessage() === 'model_unavailable' ? new RuntimeException('worker_unavailable') : $exception;
        }
    }

    public function leaseSeconds(): int
    {
        return $this->jobSeconds + AiWorkerClient::LEASE_MARGIN_SECONDS;
    }
}

/** The OcrService::extract() contract, answered by Gemini. */
final class GeminiOcr
{
    private const MIME = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'];

    public function __construct(private readonly GeminiClient $gemini, private readonly int $seconds)
    {
    }

    /** @param ?Closure $completeness unused: Gemini reads the whole document in one pass */
    public function extract(string $path, ?Closure $completeness = null): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $bytes = isset(self::MIME[$extension]) && is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || $bytes === '') {
            return ['success' => false, 'text' => '', 'error_code' => 'unsupported_file', 'pages_processed' => 0, 'extraction_method' => null];
        }
        try {
            $text = self::plain($this->gemini->transcribe($bytes, self::MIME[$extension], $this->seconds));
            // No title or issuer found in the first reading (Flash Lite varies between reads): read once more,
            // asking only for the title and key lines, and give the rules both readings.
            if ($text !== '' && DocumentAnalysis::kindEvidence($text) === []) {
                $second = self::plain($this->gemini->transcribe($bytes, self::MIME[$extension], $this->seconds, true));
                $text = $second === '' ? $text : $second . "\n" . $text;
            }
        } catch (RuntimeException $exception) {
            // Gemini down or over quota: the whole job is retried later instead of marking the file unreadable.
            throw new RuntimeException($exception->getMessage() === 'ollama_timeout' ? 'model_timeout' : 'model_unavailable');
        }
        return [
            'success' => $text !== '',
            'text' => $text,
            'error_code' => $text === '' ? 'no_text_found' : null,
            'pages_processed' => 1,
            'extraction_method' => $extension === 'pdf' ? 'rasterized_ocr' : 'image_ocr',
        ];
    }

    /**
     * Gemini's answer as plain OCR-like text. The heading rules (DocumentAnalysis::KIND_EVIDENCE) need a
     * title alone on its line, so Markdown emphasis, heading marks, bullets and " | " cell joins are removed.
     */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace('/\*\*|__|`/', '', $text);
        $text = (string) preg_replace('/^[ \t]*(?:#{1,6}|[-*\x{2022}])[ \t]+/mu', '', $text);
        $text = (string) preg_replace('/[ \t]*\|[ \t]*/', "\n", $text);
        return trim($text);
    }
}
