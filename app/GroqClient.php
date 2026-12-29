<?php

declare(strict_types=1);

namespace App;

/**
 * Lightweight Groq API client (OpenAI-compatible Chat Completions) for:
 * - AI DJ mood prompts & "lupa judul lagu" song guessing
 * - AI Auto-Radio vibe curation
 * - AI Recap persona & witty commentary
 */
final class GroqClient
{
    public const API_URL = 'https://api.groq.com/openai/v1/chat/completions';
    public const DEFAULT_MODEL = 'qwen/qwen3.8-27b';
    public const FALLBACK_MODEL = 'openai/gpt-oss-120b';
    public const SECONDARY_FALLBACK_MODEL = 'openai/gpt-oss-20b';

    private string $apiKey;
    private string $model;

    public function __construct(?string $apiKey = null, ?string $model = null)
    {
        $this->apiKey = trim($apiKey ?? Env::get('GROQ_API_KEY', ''));
        $cfgModel = trim($model ?? Env::get('GROQ_MODEL', self::DEFAULT_MODEL));
        $this->model = $cfgModel !== '' ? $cfgModel : self::DEFAULT_MODEL;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * Generate song suggestions from a free-text mood prompt OR vague song description ("lupa judul").
     */
    public function suggestFromPrompt(
        string $prompt,
        array $tasteInsights = [],
        array $bannedTitles = [],
        int $limit = 10,
        int $localHour = 12
    ): array {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('AI DJ belum aktif. Isi GROQ_API_KEY di file .env pada PC Host.');
        }

        $limit = max(3, min(12, $limit));
        $loved = array_map(static fn(array $a): string => (string)$a['artist'], array_slice($tasteInsights['loved_artists'] ?? [], 0, 6));
        $avoided = array_map(static fn(array $a): string => (string)$a['artist'], array_slice($tasteInsights['avoided_artists'] ?? [], 0, 5));
        $banned = array_slice(array_values(array_filter(array_map('strval', $bannedTitles))), 0, 10);

        $sys = 'Kamu adalah AI DJ musik Indonesia & internasional untuk jukebox ruangan kantor/tongkrongan. '
            . 'Tugasmu: analisis input pengguna apakah itu (a) permintaan mood/suasana/playlist ("mood"), atau (b) deskripsi samar lagu yang lupa judulnya ("guess"). '
            . 'WAJIB balas HANYA dalam format JSON valid dengan struktur: '
            . '{"mode":"mood"|"guess","summary":"1 kalimat singkat santai bahasa Indonesia","tracks":[{"title":"Judul Lagu Asli","artist":"Nama Artis Asli","reason":"alasan singkat max 8 kata"}]}. '
            . 'Berikan tepat ' . $limit . ' lagu nyata yang populer dan mudah ditemukan di YouTube Music (untuk mode "guess", taruh tebakan paling mungkin di urutan teratas). '
            . 'Jangan pernah mengarang judul fiktif, jangan sertakan URL/videoId, dan hormati daftar artis/lagu yang dihindari atau di-ban.';

        $ctxLines = [
            'Permintaan user: ' . $prompt,
            'Jam lokal ruangan: ' . str_pad((string)$localHour, 2, '0', STR_PAD_LEFT) . ':00 WIB',
        ];
        if (!empty($loved)) {
            $ctxLines[] = 'Artis yang sering disukai ruangan: ' . implode(', ', $loved);
        }
        if (!empty($avoided)) {
            $ctxLines[] = 'Artis yang sering di-skip ruangan (hindari kecuali diminta langsung): ' . implode(', ', $avoided);
        }
        if (!empty($banned)) {
            $ctxLines[] = 'Lagu yang di-ban (JANGAN sarankan): ' . implode(', ', $banned);
        }

        $parsed = $this->chatJson($sys, implode("\n", $ctxLines), 0.65, 900);
        if (!is_array($parsed) || empty($parsed['tracks']) || !is_array($parsed['tracks'])) {
            throw new \RuntimeException('AI DJ tidak berhasil menyusun daftar lagu. Coba ubah kalimat permintaanmu.');
        }

        $tracks = self::sanitizeTrackList($parsed['tracks'], $limit);
        if (empty($tracks)) {
            throw new \RuntimeException('AI DJ tidak menemukan rekomendasi lagu yang valid.');
        }

        return [
            'mode' => ($parsed['mode'] ?? '') === 'guess' ? 'guess' : 'mood',
            'summary' => Bootstrap::cleanText((string)($parsed['summary'] ?? 'Pilihan AI DJ sesuai mood ruangan'), 180),
            'tracks' => $tracks,
        ];
    }

    /**
     * Curate smooth transition tracks for Auto-Radio mode "ai_curator".
     */
    public function curateAutoRadio(
        array $recentTracks,
        array $tasteInsights = [],
        array $excludeTitles = [],
        int $localHour = 12,
        int $limit = 6
    ): array {
        if (!$this->isConfigured()) {
            return [];
        }

        $limit = max(3, min(8, $limit));
        $recentLines = [];
        foreach (array_slice($recentTracks, 0, 6) as $rt) {
            $t = trim((string)($rt['title'] ?? ''));
            $a = trim((string)($rt['artist'] ?? ''));
            if ($t !== '') {
                $recentLines[] = $a !== '' ? ($t . ' — ' . $a) : $t;
            }
        }
        $loved = array_map(static fn(array $a): string => (string)$a['artist'], array_slice($tasteInsights['loved_artists'] ?? [], 0, 6));
        $avoided = array_map(static fn(array $a): string => (string)$a['artist'], array_slice($tasteInsights['avoided_artists'] ?? [], 0, 6));

        $sys = 'Kamu adalah kurator Auto-Radio musik untuk ruangan bersama. '
            . 'Pilih lagu transisi yang nyambung secara mood, tempo, bahasa, dan era dengan lagu-lagu terakhir yang baru diputar. '
            . 'WAJIB balas HANYA JSON valid: {"tracks":[{"title":"Judul Lagu Asli","artist":"Nama Artis Asli","reason":"max 6 kata"}]}. '
            . 'Berikan ' . $limit . ' lagu berbeda dari artis yang bervariasi (maks 1 lagu per artis), jangan ulang lagu dari daftar terakhir/eksklusi.';

        $ctx = [
            'Jam lokal: ' . str_pad((string)$localHour, 2, '0', STR_PAD_LEFT) . ':00 WIB',
            'Lagu terakhir diputar: ' . (!empty($recentLines) ? implode(' | ', $recentLines) : 'Pop & Indie Indonesia populer'),
        ];
        if (!empty($loved)) {
            $ctx[] = 'Artis favorit ruangan: ' . implode(', ', $loved);
        }
        if (!empty($avoided)) {
            $ctx[] = 'Artis yang sering di-skip (hindari): ' . implode(', ', $avoided);
        }
        if (!empty($excludeTitles)) {
            $ctx[] = 'Jangan ulang lagu ini: ' . implode(', ', array_slice($excludeTitles, 0, 15));
        }

        try {
            $parsed = $this->chatJson($sys, implode("\n", $ctx), 0.7, 650);
            if (!is_array($parsed) || empty($parsed['tracks']) || !is_array($parsed['tracks'])) {
                return [];
            }
            return self::sanitizeTrackList($parsed['tracks'], $limit);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Generate a witty Indonesian Wrapped persona & commentary for Recap + IG Story Export.
     */
    public function generateRecapPersona(array $recap): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $sum = $recap['summary'] ?? [];
        if ((int)($sum['total_plays'] ?? 0) < 5) {
            return null;
        }

        $topSongs = array_map(
            static fn(array $s): string => ($s['title'] ?? '') . ' - ' . ($s['artist'] ?? '') . ' (' . ($s['plays'] ?? 0) . 'x)',
            array_slice($recap['top_songs'] ?? [], 0, 5)
        );
        $topArtists = array_map(
            static fn(array $a): string => ($a['artist'] ?? '') . ' (' . ($a['plays'] ?? 0) . 'x)',
            array_slice($recap['top_artists'] ?? [], 0, 5)
        );
        $topDjs = array_map(
            static fn(array $d): string => ($d['label'] ?? '') . ' (' . ($d['requests'] ?? 0) . ' req)',
            array_slice($recap['top_requesters'] ?? [], 0, 3)
        );

        $sys = 'Kamu adalah penulis copy Spotify Wrapped yang jenaka, santai, dan akrab ala tongkrongan/kantor Indonesia. '
            . 'Buat julukan kepribadian musik ruangan dan roasting ringan yang seru dibagikan ke Instagram Story. '
            . 'WAJIB balas HANYA JSON valid: '
            . '{"badge":"2-3 kata julukan catchy","title":"Judul singkat max 38 karakter","desc":"1-2 kalimat santai max 165 karakter, sebut 1-2 fakta menarik/lucu dari data"}. '
            . 'Jangan pakai hashtag, jangan pakai emoji berlebihan (maks 1 emoji), dan jangan pakai kata kasar.';

        $ctx = implode("\n", [
            'Periode: ' . (string)($recap['selected_month_label'] ?? 'Bulan Ini'),
            'Total putar: ' . (int)($sum['total_plays'] ?? 0) . ' lagu (' . (int)($sum['unique_songs'] ?? 0) . ' unik, ' . (int)($sum['unique_artists'] ?? 0) . ' artis)',
            'Skip rate: ' . (int)($sum['skip_rate'] ?? 0) . '% | Request manusia: ' . (int)($sum['request_plays'] ?? 0) . ' vs Auto-Radio: ' . (int)($sum['autoradio_plays'] ?? 0),
            'Jam paling ramai: ' . ($sum['peak_hour'] !== null ? (str_pad((string)$sum['peak_hour'], 2, '0', STR_PAD_LEFT) . ':00') : '-'),
            'Top Lagu: ' . implode(', ', $topSongs),
            'Top Artis: ' . implode(', ', $topArtists),
            'Top DJ: ' . implode(', ', $topDjs),
        ]);

        try {
            $parsed = $this->chatJson($sys, $ctx, 0.85, 320);
            if (!is_array($parsed)) {
                return null;
            }
            $badge = Bootstrap::cleanText((string)($parsed['badge'] ?? ''), 28);
            $title = Bootstrap::cleanText((string)($parsed['title'] ?? ''), 44);
            $desc = Bootstrap::cleanText((string)($parsed['desc'] ?? ''), 190);
            if ($badge === '' || $title === '' || $desc === '') {
                return null;
            }
            return [
                'badge' => $badge,
                'title' => $title,
                'desc' => $desc,
                'ai_generated' => true,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private static function sanitizeTrackList(array $rawTracks, int $limit): array
    {
        $out = [];
        $seen = [];
        foreach ($rawTracks as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = Bootstrap::cleanText((string)($item['title'] ?? ''), 120);
            $artist = Bootstrap::cleanText((string)($item['artist'] ?? ''), 80);
            $reason = Bootstrap::cleanText((string)($item['reason'] ?? ''), 80);
            if ($title === '') {
                continue;
            }
            $k = strtolower($title . '::' . $artist);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = [
                'title' => $title,
                'artist' => $artist,
                'reason' => $reason,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    private function chatJson(string $systemPrompt, string $userPrompt, float $temperature = 0.7, int $maxTokens = 700): ?array
    {
        $models = array_values(array_unique([$this->model, self::DEFAULT_MODEL, self::FALLBACK_MODEL, self::SECONDARY_FALLBACK_MODEL]));
        $lastErr = '';

        foreach ($models as $idx => $modelName) {
            $isReasoningModel = str_contains($modelName, 'gpt-oss');
            $payload = [
                'model' => $modelName,
                'temperature' => $temperature,
                'max_tokens' => $isReasoningModel ? max($maxTokens, 2048) : $maxTokens,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ];
            if ($isReasoningModel) {
                $payload['reasoning_effort'] = 'low';
            }

            $ch = curl_init(self::API_URL);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 14,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $this->apiKey,
                    'Content-Type: application/json',
                ],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);

            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($raw === false || $raw === '') {
                $lastErr = $curlErr !== '' ? $curlErr : 'Gagal terhubung ke Groq API.';
                continue;
            }

            $data = json_decode((string)$raw, true);
            if ($code >= 200 && $code < 300 && is_array($data)) {
                $content = trim((string)($data['choices'][0]['message']['content'] ?? ''));
                if ($content === '') {
                    $lastErr = 'Respons AI kosong.';
                    continue;
                }
                // Strip optional thinking tags or markdown code fences
                $content = preg_replace('/<think>[\s\S]*?<\/think>/i', '', $content) ?? $content;
                $content = trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content)) ?? $content);
                $decoded = json_decode($content, true);
                if (!is_array($decoded) && preg_match('/\{[\s\S]*\}/', $content, $m)) {
                    $decoded = json_decode($m[0], true);
                }
                if (is_array($decoded)) {
                    return $decoded;
                }
                $lastErr = 'Format JSON dari Groq tidak valid.';
                continue;
            }

            $errMsg = (string)($data['error']['message'] ?? ('HTTP ' . $code));
            $lastErr = $errMsg;
            // Retry with fallback model on model-not-found, rate-limit, or transient unavailability
            if ($idx < count($models) - 1 && in_array($code, [400, 404, 429, 503], true)) {
                continue;
            }
            break;
        }

        throw new \RuntimeException('Groq AI error: ' . ($lastErr !== '' ? $lastErr : 'tidak dapat diproses.'));
    }
}
