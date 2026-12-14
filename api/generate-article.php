<?php
/**
 * API: Generate Artikel dengan AI
 * Mendukung OpenAI, DeepSeek, OpenRouter, Gemini, dan Custom Endpoint
 */
define('ROOT_PATH', dirname(__DIR__));
require_once ROOT_PATH . '/config/constants.php';
require_once ROOT_PATH . '/config/session.php';
require_once ROOT_PATH . '/config/database.php';
require_once ROOT_PATH . '/includes/functions.php';
require_once ROOT_PATH . '/includes/auth.php';
require_once ROOT_PATH . '/includes/ai-config.php';

// ── Autentikasi & validasi request ──────────────────────────
requireAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Metode tidak diizinkan.'], 405);
}
validateCsrf();

// ── Ambil input dari form ───────────────────────────────────
$provider = sanitizeString($_POST['provider'] ?? '');
$topic    = sanitizeString($_POST['topic'] ?? '');
$tone     = sanitizeString($_POST['tone'] ?? 'informatif');

// Custom endpoint dari form
$customUrl   = trim($_POST['custom_url'] ?? '');
$customKey   = trim($_POST['custom_key'] ?? '');
$customModel = trim($_POST['custom_model'] ?? '');

$validProviders = ['openai', 'gemini', 'deepseek', 'openrouter', 'custom'];

if (!in_array($provider, $validProviders, true)) {
    jsonResponse(['error' => 'Provider wajib dipilih.'], 422);
}
// Topik boleh kosong bila ada bahan referensi, dicek lagi setelah referensi dibaca.
if ($provider === 'custom' && ($customUrl === '' || $customKey === '')) {
    jsonResponse(['error' => 'Custom endpoint wajib diisi URL dan API key.'], 422);
}

// ── Validasi SSRF untuk custom endpoint (admin-only tapi tetap kunci) ──
if ($provider === 'custom') {
    if (!filter_var($customUrl, FILTER_VALIDATE_URL) || !str_starts_with(strtolower($customUrl), 'https://')) {
        jsonResponse(['error' => 'Custom URL harus HTTPS yang valid.'], 422);
    }
    $parts = parse_url($customUrl);
    $host = strtolower($parts['host'] ?? '');
    if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]') {
        jsonResponse(['error' => 'Custom URL tidak diizinkan (host lokal).'], 422);
    }
    // Blokir IP privat / link-local / metadata cloud
    $resolved = gethostbyname($host);
    if (filter_var($resolved, FILTER_VALIDATE_IP)) {
        $isPrivate = !filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($isPrivate || str_starts_with($resolved, '169.254.')) {
            jsonResponse(['error' => 'Custom URL menunjuk ke jaringan internal.'], 422);
        }
    }
    if (strlen($customUrl) > 500 || strlen($customModel) > 100) {
        jsonResponse(['error' => 'Custom endpoint terlalu panjang.'], 422);
    }
    $customUrl = substr($customUrl, 0, 500);
}

// ── Bahan referensi (artikel terpilih, teks, file teks, foto) ──
// Bertujuan memberi AI data yang benar: fakta hanya boleh diambil
// dari bahan ini, bukan karangan model.
$refSections = [];
$refImages = []; // [['mime' => string, 'data' => string base64], ...]
$refDiag = [];

$refText = trim(strip_tags((string) ($_POST['ref_text'] ?? '')));
if ($refText !== '') {
    $refSections[] = "Fakta dan catatan dari admin:\n" . $refText;
    $refDiag[] = 'teks_manual=' . strlen($refText);
}

$refArtikelId = sanitizeInt($_POST['ref_artikel_id'] ?? 0);
if ($refArtikelId > 0) {
    try {
        $qRef = getDB()->prepare('SELECT judul, ringkasan, isi FROM artikel WHERE id = ?');
        $qRef->execute([$refArtikelId]);
        if ($refRow = $qRef->fetch()) {
            $refSections[] = "Artikel referensi terpilih:\nJudul: " . (string) $refRow['judul']
                . "\nRingkasan: " . (string) ($refRow['ringkasan'] ?? '')
                . "\nIsi:\n" . trim(strip_tags((string) ($refRow['isi'] ?? '')));
            $refDiag[] = 'artikel=' . $refArtikelId;
        }
    } catch (Throwable $e) {
        error_log('[ai-generate] referensi artikel gagal dibaca: ' . $e->getMessage());
    }
}

if (!empty($_FILES['ref_file']['name'])) {
    $fileErrors = validateUpload($_FILES['ref_file'], ['txt', 'md'], ['text/plain', 'text/markdown'], 1048576);
    if ($fileErrors) {
        jsonResponse(['error' => 'File referensi teks tidak valid: ' . implode(' ', $fileErrors)], 422);
    }
    $fileText = trim(strip_tags((string) file_get_contents($_FILES['ref_file']['tmp_name'])));
    if ($fileText !== '') {
        $refSections[] = "File referensi " . sanitizeString((string) $_FILES['ref_file']['name']) . ":\n" . $fileText;
        $refDiag[] = 'file_teks=' . strlen($fileText);
    }
}

$refPhotos = uploadedFilesList($_FILES['ref_foto'] ?? []);
if (count($refPhotos) > 3) {
    jsonResponse(['error' => 'Foto referensi maksimal 3 file.'], 422);
}
foreach ($refPhotos as $photo) {
    $photoErrors = validateUpload($photo, ['jpg', 'jpeg', 'png', 'webp'], ['image/jpeg', 'image/png', 'image/webp'], 5242880);
    if ($photoErrors) {
        jsonResponse(['error' => 'Foto referensi tidak valid: ' . implode(' ', $photoErrors)], 422);
    }
    // Perkecil dan tulis ulang lewat GD agar payload kirim ke AI ringan
    // dan EXIF/payload tempelan ikut hilang.
    $tmpDest = tempnam(sys_get_temp_dir(), 'airef');
    if ($tmpDest !== false && resizeImage((string) $photo['tmp_name'], $tmpDest, 1024, 82)) {
        $refImages[] = [
            'mime' => detectMimeType($tmpDest),
            'data' => base64_encode((string) file_get_contents($tmpDest)),
        ];
        $refDiag[] = 'foto=1';
    }
    if ($tmpDest !== false && is_file($tmpDest)) {
        @unlink($tmpDest);
    }
}

if ($topic === '' && !$refSections && !$refImages) {
    jsonResponse(['error' => 'Provider dan topik wajib diisi, atau sertakan bahan referensi.'], 422);
}
if ($topic === '') {
    $topic = 'artikel berdasarkan bahan referensi yang terlampir';
}

// Gabungkan referensi teks dengan anggaran karakter total agar prompt
// tidak membengkak dan jawaban tidak terpotong di tengah.
$refContext = '';
$refBudget = 12000;
foreach ($refSections as $section) {
    if ($refBudget <= 0) {
        break;
    }
    $part = mb_substr($section, 0, $refBudget);
    $refContext .= ($refContext !== '' ? "\n\n" : '') . $part;
    $refBudget -= mb_strlen($part);
}
if ($refDiag) {
    error_log('[ai-generate] referensi: provider=' . $provider . ' ' . implode(' ', $refDiag) . ' konteks=' . strlen($refContext) . ' foto=' . count($refImages));
}

// ── Konfigurasi per provider ────────────────────────────────
// Nama model: nilai dari admin (/admin/ai) > .env > bawaan.
// API key tetap hanya dari .env. Bila database tidak terhubung,
// generator tetap jalan dengan nilai .env/bawaan.
$aiSettings = null;
try {
    $aiSettings = aiGetSettings(getDB());
} catch (Throwable $e) {
    error_log('AI config dari database gagal: ' . $e->getMessage());
}

$aiModel = static function (string $code) use ($aiSettings): string {
    if ($aiSettings !== null && !empty($aiSettings['models'][$code])) {
        return (string) $aiSettings['models'][$code];
    }
    $meta = aiProviders()[$code];
    $env = trim((string) ($_ENV[$meta['model_env']] ?? ''));
    return $env !== '' ? $env : $meta['model_bawaan'];
};

$configs = [
    'openai'     => [
        'key'   => $_ENV['OPENAI_API_KEY'] ?? '',
        'model' => $aiModel('openai'),
        'url'   => 'https://api.openai.com/v1/chat/completions',
    ],
    'deepseek'   => [
        'key'   => $_ENV['DEEPSEEK_API_KEY'] ?? '',
        'model' => $aiModel('deepseek'),
        'url'   => 'https://api.deepseek.com/chat/completions',
    ],
    'openrouter' => [
        'key'   => $_ENV['OPENROUTER_API_KEY'] ?? '',
        'model' => $aiModel('openrouter'),
        'url'   => 'https://openrouter.ai/api/v1/chat/completions',
    ],
    'gemini'     => [
        'key'   => $_ENV['GEMINI_API_KEY'] ?? '',
        'model' => $aiModel('gemini'),
        'url'   => 'https://generativelanguage.googleapis.com/v1beta/models/',
    ],
    'custom'     => [
        'key'   => $customKey,
        'model' => $customModel ?: 'gpt-4.1-mini',
        'url'   => $customUrl,
    ],
];

$cfg = $configs[$provider] ?? null;
if (!$cfg || $cfg['key'] === '') {
    jsonResponse(['error' => 'API key ' . ucfirst($provider) . ' belum diatur.'], 422);
}

// ── Prompt untuk AI ─────────────────────────────────────────
$prompt = "Tulis artikel berbahasa Indonesia untuk website pondok pesantren tentang: {$topic}. "
        . "Nada: {$tone}. Keluarkan HANYA JSON valid dengan properti judul, ringkasan, dan isi. "
        . "Isi memakai HTML sederhana (p, h2, h3, ul, li, strong), faktual, ramah, 700-1000 kata, "
        . "tanpa markdown fence. JANGAN sertakan penjelasan, analisis, atau teks apapun di luar JSON.";

if ($refContext !== '' || $refImages) {
    $prompt .= "\n\nBAHAN REFERENSI RESMI untuk artikel ini. Gunakan fakta HANYA dari bahan ini"
        . ($refImages ? ' dan dari foto yang terlampir' : '')
        . ". Jangan mengarang tanggal, nama orang, jumlah peserta, juara, skor, atau kutipan yang tidak ada di bahan. "
        . "Bila informasi kurang, tulis secara umum tanpa membuat detail baru.\n---\n"
        . $refContext
        . "\n---";
}

// ── Susun payload & header sesuai provider ──────────────────
if ($provider === 'gemini') {
    // Gemini pakai Google API format (bukan OpenAI-compatible)
    $url = $cfg['url'] . rawurlencode($cfg['model']) . ':generateContent';
    $parts = [['text' => $prompt]];
    foreach ($refImages as $img) {
        $parts[] = ['inline_data' => ['mime_type' => $img['mime'], 'data' => $img['data']]];
    }
    $payload = [
        'contents'          => [['parts' => $parts]],
        'generationConfig'  => ['responseMimeType' => 'application/json', 'maxOutputTokens' => 8192],
    ];
    $headers = [
        'Content-Type: application/json',
        'x-goog-api-key: ' . $cfg['key'],
    ];
} else {
    // OpenAI, DeepSeek, OpenRouter, Custom — format OpenAI-compatible
    $url = $cfg['url'];
    $payload = [
        'model'       => $cfg['model'],
        'messages'    => [
            ['role' => 'system', 'content' => 'Anda adalah editor artikel pesantren yang teliti. Jawab HANYA dalam format JSON valid. Jangan sertakan teks penjelasan, analisis, atau reasoning apapun. Langsung mulai dengan karakter { dan tutup dengan }.'],
            ['role' => 'user',   'content' => $prompt],
        ],
        'temperature' => 0.7,
        // Model reasoning memakai sebagian jatah token untuk berpikir,
        // jadi artikel JSON butuh ruang lebih besar dari jawaban biasa.
        'max_tokens'  => $provider === 'openrouter' ? 12000 : 8000,
    ];
    $headers = [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $cfg['key'],
    ];
    // Foto referensi hanya dikirim ke provider yang mendukung vision.
    // Provider teks saja (DeepSeek/Custom umum) mengabaikan foto dengan
    // catatan di log dan peringatan pada respons sukses.
    $imagesSkipped = 0;
    if ($refImages && in_array($provider, ['openai', 'openrouter'], true)) {
        $contentParts = [['type' => 'text', 'text' => $prompt]];
        foreach ($refImages as $img) {
            $contentParts[] = [
                'type'      => 'image_url',
                'image_url' => ['url' => 'data:' . $img['mime'] . ';base64,' . $img['data']],
            ];
        }
        $payload['messages'][1]['content'] = $contentParts;
    } elseif ($refImages) {
        $imagesSkipped = count($refImages);
    }
    // Header khusus OpenRouter + otomatis fallback model jika model pertama sibuk
    if ($provider === 'openrouter') {
        $headers[] = 'HTTP-Referer: ' . BASE_URL;
        $headers[] = 'X-Title: ' . APP_NAME;
        $primaryModel = $cfg['model'];
        $configuredFallback = $aiSettings['fallback'] ?? aiDefaultFallbacks();
        // OpenRouter menolak array models lebih dari 3 item (HTTP 400).
        $payload['models'] = aiOpenRouterModels($primaryModel, $configuredFallback);
        unset($payload['model']);
    }
}

// ── Kirim request ke AI (maksimal 2 percobaan) ──────────────
// Percobaan kedua khusus untuk model reasoning: token diperbesar,
// isi diminta lebih ringkas, dan untuk OpenRouter reasoning effort
// diturunkan agar jatah token tidak habis untuk berpikir.
$aiSend = static function (array $payloadToSend) use ($url, $headers): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($payloadToSend),
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $rawToSend = curl_exec($ch);
    $statusToSend = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorToSend = curl_error($ch);
    curl_close($ch);
    return [$rawToSend, $statusToSend, $errorToSend];
};

// Ambil teks jawaban dari berbagai bentuk respons provider.
$aiExtract = static function ($response) use ($provider): array {
    $text = '';
    $reasoningText = '';
    $finish = '';
    $modelUsed = '';
    if (!is_array($response)) {
        return ['', '', '', ''];
    }
    if ($provider === 'gemini') {
        $text = (string) ($response['candidates'][0]['content']['parts'][0]['text'] ?? '');
        $finish = (string) ($response['candidates'][0]['finishReason'] ?? '');
        $modelUsed = (string) ($response['modelVersion'] ?? '');
    } else {
        $choice = $response['choices'][0] ?? [];
        $finish = (string) ($choice['finish_reason'] ?? '');
        $modelUsed = (string) ($choice['model'] ?? $response['model'] ?? '');
        $msg = $choice['message'] ?? [];
        $content = $msg['content'] ?? '';
        if (is_array($content)) {
            // Sebagian provider mengembalikan content sebagai array part.
            $parts = [];
            foreach ($content as $part) {
                if (is_array($part)) {
                    $parts[] = (string) ($part['text'] ?? $part['content'] ?? '');
                }
            }
            $content = implode('', $parts);
        }
        $text = (string) $content;
        if (is_string($msg['reasoning'] ?? null)) {
            $reasoningText = $msg['reasoning'];
        }
        foreach (($msg['reasoning_details'] ?? []) as $detail) {
            if (is_array($detail) && isset($detail['text'])) {
                $reasoningText .= (string) $detail['text'];
            }
        }
        // Reasoning adalah proses berpikir internal model, BUKAN jawaban.
        // Memakainya sebagai isi membuat teks berpikir terbit sebagai
        // artikel dan percobaan ulang tidak pernah terjadi.
    }
    return [$text, $reasoningText, $finish, $modelUsed];
};

$retryPayload = $payload;
if ($provider === 'gemini') {
    $retryPayload['generationConfig']['maxOutputTokens'] = 16384;
    $retryPayload['contents'][0]['parts'][0]['text'] = $prompt
        . ' Ringkas isi artikel 500 sampai 700 kata agar JSON selesai utuh dalam jatah token.';
} else {
    $retryPayload['max_tokens'] = $provider === 'openrouter' ? 20000 : 16000;
    $lastIdx = count($retryPayload['messages']) - 1;
    $retryText = $prompt
        . ' Jawab langsung dengan JSON diawali { tanpa teks reasoning pada jawaban akhir.'
        . ' Ringkas isi artikel 500 sampai 700 kata agar JSON selesai utuh dalam jatah token.';
    if (is_array($retryPayload['messages'][$lastIdx]['content'] ?? null)) {
        // Ada foto terlampir: ubah bagian teksnya saja, jangan hapus foto.
        foreach ($retryPayload['messages'][$lastIdx]['content'] as $pi => $part) {
            if (($part['type'] ?? '') === 'text') {
                $retryPayload['messages'][$lastIdx]['content'][$pi]['text'] = $retryText;
                break;
            }
        }
    } else {
        $retryPayload['messages'][$lastIdx]['content'] = $retryText;
    }
    if ($provider === 'openrouter') {
        $retryPayload['reasoning'] = ['effort' => 'low'];
        $retryPayload['response_format'] = ['type' => 'json_object'];
    }
}

$article = null;
$lastDiag = '';
foreach ([$payload, $retryPayload] as $attemptIdx => $attemptPayload) {
    [$raw, $status, $curlError] = $aiSend($attemptPayload);

    if ($raw === false || $status < 200 || $status >= 300) {
        $detail = '';
        if (!empty($raw)) {
            $errObj = json_decode((string) $raw, true);
            $detail = $errObj['error']['message'] ?? (is_string($errObj['error'] ?? null) ? $errObj['error'] : '');
        }
        jsonResponse([
            'error' => 'Permintaan AI gagal'
                . ($curlError ? ': ' . $curlError : ($detail ? ': ' . $detail : '. Periksa API key/model (HTTP ' . $status . ').'))
        ], 502);
    }

    $response = json_decode((string) $raw, true);
    [$text, $reasoningText, $finish, $modelUsed] = $aiExtract($response);
    $parsed = parseAiArticleJson((string) $text, $topic);

    // Diagnosis selalu masuk log server agar kasus seperti ini jelas
    // penyebabnya (kosong, terpotong di tengah, atau format lain).
    $preview = mb_substr((string) preg_replace('/\s+/', ' ', trim((string) $text)), 0, 300);
    $lastDiag = sprintf(
        'HTTP %d, finish=%s, model=%s, jawaban=%d karakter, reasoning=%d karakter',
        $status,
        $finish !== '' ? $finish : '-',
        $modelUsed !== '' ? $modelUsed : $cfg['model'],
        strlen((string) $text),
        strlen($reasoningText)
    );
    error_log(sprintf(
        '[ai-generate] percobaan=%d provider=%s model=%s %s preview="%s"',
        $attemptIdx + 1, $provider, $cfg['model'], $lastDiag, $preview
    ));

    if (is_array($parsed) && !empty($parsed['isi'])) {
        $article = $parsed;
        break;
    }
}

if (!is_array($article) || empty($article['isi'])) {
    jsonResponse([
        'error' => 'Format jawaban AI tidak valid setelah 2 percobaan (' . $lastDiag . '). '
            . 'Biasanya jawaban kosong atau JSON terpotong karena token habis untuk reasoning. '
            . 'Coba lagi, persingkat topik, atau ganti model di /admin/ai.'
    ], 502);
}

// ── Kirim hasil ke frontend ─────────────────────────────────
$successPayload = [
    'article' => [
        'judul'     => sanitizeString($article['judul'] ?? $topic),
        'ringkasan' => sanitizeString($article['ringkasan'] ?? ''),
        'isi'       => sanitizeRichHtml($article['isi']),
    ],
];
if (!empty($imagesSkipped)) {
    $successPayload['warning'] = $imagesSkipped . ' foto referensi tidak dikirim karena provider ' . $provider
        . ' tidak memakai input gambar pada pengaturan ini. Gunakan OpenRouter, OpenAI, atau Gemini untuk foto.';
    error_log('[ai-generate] foto dilewati provider=' . $provider . ' jumlah=' . $imagesSkipped);
}
jsonResponse($successPayload);

/** Ubah entri $_FILES (tunggal atau multiple) menjadi daftar file tunggal. */
function uploadedFilesList(array $field): array
{
    if (empty($field) || !isset($field['name'])) {
        return [];
    }
    if (!is_array($field['name'])) {
        return (($field['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) ? [] : [$field];
    }
    $list = [];
    foreach ($field['name'] as $i => $name) {
        if (($field['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $list[] = [
            'name'     => $name,
            'type'     => $field['type'][$i] ?? '',
            'tmp_name' => $field['tmp_name'][$i] ?? '',
            'error'    => $field['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size'     => $field['size'][$i] ?? 0,
        ];
    }
    return $list;
}

/**
 * Deteksi teks rencana internal model, misalnya "Generating Indonesian
 * JSON article...", "word counting...", atau "fictional event". Butuh
 * minimal dua sinyal agar artikel biasa yang sekadar menyebut kata
 * JSON atau HTML tidak ikut tertolak.
 */
function looksLikeAiReasoning(string $text): bool
{
    if (str_contains($text, '"judul"') || str_starts_with(ltrim($text), '{')) {
        return false;
    }
    $signals = [
        '/\bGenerating\b.{0,80}\bJSON\s+article\b/is',
        '/\bEnforcing\b.{0,80}\bHTML\b/is',
        '/output format constraints/i',
        '/line-escaped\s+JSON/i',
        '/\bword counting\b/i',
        '/\bfictional event\b/i',
        '/\bDrafting\s+an?\s+(Indonesian\s+)?article\b/is',
        '/\bContinuing\s+Indonesian\s+word\s+counting\b/is',
        '/HTML\s+tag\s+whitelisting/i',
        '/estimated\s+word\s+count/i',
    ];
    $hits = 0;
    foreach ($signals as $pattern) {
        if (preg_match($pattern, $text)) {
            $hits++;
        }
    }
    return $hits >= 2;
}

/**
 * Ekstrak dan parse artikel yang dihasilkan oleh AI (JSON, Reasoning, Markdown, atau HTML)
 */
function parseAiArticleJson(string $rawText, string $defaultTopic = ''): ?array {
    $text = trim($rawText);
    if ($text === '') {
        return null;
    }

    // 1. Bersihkan tag <think>...</think> dari model reasoning (DeepSeek R1, Nemotron, dll)
    $cleanText = preg_replace('/<think>[\s\S]*?<\/think>/i', '', $text);
    $cleanText = trim($cleanText !== null ? $cleanText : $text);
    if ($cleanText === '') {
        $cleanText = $text;
    }

    // 1b. Tolak teks yang isinya rencana internal model (bukan artikel).
    // Gejalanya: model membicarakan format JSON, batas kata, dan daftar
    // HTML, bukan membicarakan topik artikel. Teks seperti ini muncul
    // saat jawaban akhir kosong dan proses berpikir berhenti di tengah.
    if (looksLikeAiReasoning($cleanText)) {
        return null;
    }

    // 2. Cari semua blok kode markdown ```json ... ``` (coba dari blok paling akhir backwards)
    if (preg_match_all('/```(?:json)?\s*([\s\S]*?)\s*```/i', $cleanText, $matches)) {
        for ($i = count($matches[1]) - 1; $i >= 0; $i--) {
            $parsed = tryParseJsonString($matches[1][$i]);
            if ($parsed !== null) {
                return $parsed;
            }
        }
    }

    // 3. Coba parse langsung $cleanText
    $parsed = tryParseJsonString($cleanText);
    if ($parsed !== null) {
        return $parsed;
    }

    // 4. Cari blok { ... } dari belakang
    if (preg_match_all('/\{[\s\S]*?\}(?=\s*$|\s*```|\s*\n\n)/', $cleanText, $blocks)) {
        for ($i = count($blocks[0]) - 1; $i >= 0; $i--) {
            $parsed = tryParseJsonString($blocks[0][$i]);
            if ($parsed !== null) {
                return $parsed;
            }
        }
    }

    // Blok kurung kurawal terluar terakhir
    $lastOpen = strrpos($cleanText, '{');
    $lastClose = strrpos($cleanText, '}');
    if ($lastOpen !== false && $lastClose !== false && $lastClose > $lastOpen) {
        $sub = substr($cleanText, $lastOpen, $lastClose - $lastOpen + 1);
        $parsed = tryParseJsonString($sub);
        if ($parsed !== null) {
            return $parsed;
        }
    }

    // 5. Ekstraksi per-field berbasis regex jika struktur JSON sedikit cacat
    $fallback = extractFieldsByRegex($cleanText);
    if ($fallback !== null) {
        return $fallback;
    }

    // 6. Jaminan: Jika AI tidak mengeluarkan format JSON melainkan teks artikel / markdown / HTML biasa
    return parseRawArticleText($cleanText, $defaultTopic);
}

function tryParseJsonString(string $str): ?array {
    $str = trim($str);
    if ($str === '' || !str_starts_with($str, '{')) {
        return null;
    }

    $data = json_decode($str, true);
    if (is_array($data) && !empty($data['isi']) && is_string($data['isi']) && trim($data['isi']) !== '...') {
        return [
            'judul'     => (string) ($data['judul'] ?? ''),
            'ringkasan' => (string) ($data['ringkasan'] ?? ''),
            'isi'       => (string) $data['isi'],
        ];
    }

    // Perbaiki unescaped newlines/tabs di dalam string JSON
    $fixed = preg_replace_callback('/"((?:[^"\\\\]|\\\\.)*)"/s', function ($m) {
        return '"' . str_replace(["\r\n", "\r", "\n", "\t"], ['\n', '\n', '\n', '\t'], $m[1]) . '"';
    }, $str);

    $data = json_decode($fixed, true);
    if (is_array($data) && !empty($data['isi']) && is_string($data['isi']) && trim($data['isi']) !== '...') {
        return [
            'judul'     => (string) ($data['judul'] ?? ''),
            'ringkasan' => (string) ($data['ringkasan'] ?? ''),
            'isi'       => (string) $data['isi'],
        ];
    }

    return null;
}

function extractFieldsByRegex(string $str): ?array {
    $judul = '';
    $ringkasan = '';
    $isi = '';

    if (preg_match('/"(?:judul|title)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/si', $str, $m)) {
        $judul = stripcslashes($m[1]);
    }
    if (preg_match('/"(?:ringkasan|summary|excerpt)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/si', $str, $m)) {
        $ringkasan = stripcslashes($m[1]);
    }
    if (preg_match('/"(?:isi|content|body)"\s*:\s*"(.*)"\s*\}?\s*$/s', $str, $m)) {
        $isi = stripcslashes($m[1]);
    } elseif (preg_match('/"(?:isi|content|body)"\s*:\s*"([\s\S]*?)(?:"\s*,\s*"|"\s*\}|$)/s', $str, $m)) {
        $isi = stripcslashes($m[1]);
    } elseif (preg_match('/"(?:isi|content|body)"\s*:\s*"(.*)$/s', $str, $m)) {
        // JSON terpotong di tengah isi (token habis): ambil sampai akhir
        // teks lalu buang sisa tanda kutip/kurung penutup yang tertinggal.
        $isi = rtrim(stripcslashes($m[1]), "\\\"} \t\n\r");
    }

    if (trim($isi) !== '' && trim($isi) !== '...') {
        return [
            'judul'     => trim($judul),
            'ringkasan' => trim($ringkasan),
            'isi'       => trim($isi),
        ];
    }

    return null;
}

function parseRawArticleText(string $raw, string $defaultTopic): ?array {
    $clean = trim(str_replace(["\r\n", "\r"], "\n", $raw));
    if (strlen($clean) < 80) {
        return null;
    }

    $clean = preg_replace('/^(?:Tentu|Berikut|Baik|Halo)[\s\S]*?:\s*\n+/iu', '', $clean);

    $judul = '';
    $lines = explode("\n", $clean);
    $firstLine = trim($lines[0] ?? '');
    if (preg_match('/^#+\s*(.+)$/', $firstLine, $jm)) {
        $judul = trim($jm[1]);
        array_shift($lines);
    } elseif (strlen($firstLine) < 120 && !str_ends_with($firstLine, '.') && !str_ends_with($firstLine, ':')) {
        $judul = $firstLine;
        array_shift($lines);
    }

    if ($judul === '') {
        $judul = $defaultTopic ?: 'Artikel Santri Ash-Shiddiq';
    }

    $body = trim(implode("\n", $lines));

    if (str_contains($body, '<p>') || str_contains($body, '<article>') || str_contains($body, '<div>')) {
        preg_match('/<p>(.*?)<\/p>/is', $body, $pm);
        $ringkasan = mb_substr(strip_tags($pm[1] ?? $body), 0, 300);
        return [
            'judul'     => $judul,
            'ringkasan' => $ringkasan,
            'isi'       => $body,
        ];
    }

    $html = '';
    $inList = false;
    $currP = '';

    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '') {
            if ($currP !== '') {
                $html .= '<p>' . $currP . '</p>';
                $currP = '';
            }
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            continue;
        }

        if (preg_match('/^(#{1,4})\s*(.+)$/', $t, $hm)) {
            if ($currP !== '') {
                $html .= '<p>' . $currP . '</p>';
                $currP = '';
            }
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            $level = min(4, max(2, strlen($hm[1]) + 1));
            $html .= "<h{$level}>" . htmlspecialchars($hm[2]) . "</h{$level}>";
        } elseif (preg_match('/^[-*•]\s*(.+)$/', $t, $lm)) {
            if ($currP !== '') {
                $html .= '<p>' . $currP . '</p>';
                $currP = '';
            }
            if (!$inList) {
                $html .= '<ul>';
                $inList = true;
            }
            $html .= '<li>' . htmlspecialchars($lm[1]) . '</li>';
        } else {
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            $currP = $currP === '' ? htmlspecialchars($t) : $currP . '<br>' . htmlspecialchars($t);
        }
    }
    if ($currP !== '') {
        $html .= '<p>' . $currP . '</p>';
    }
    if ($inList) {
        $html .= '</ul>';
    }

    $plain = strip_tags($html);
    $ringkasan = mb_substr(trim($plain), 0, 300);

    return [
        'judul'     => $judul,
        'ringkasan' => $ringkasan,
        'isi'       => $html,
    ];
}
