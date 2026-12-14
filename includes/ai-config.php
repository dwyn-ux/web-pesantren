<?php
/**
 * Konfigurasi model AI: dibaca/ditulis dari admin (/admin/ai).
 *
 * Nama model disimpan di tabel `pengaturan` (key_name ai_*), sehingga
 * bisa diganti tanpa menyentuh file server. API key TIDAK disimpan di
 * database dan tidak pernah ditampilkan: tetap hanya di .env, fungsi di
 * sini hanya mengecek apakah key terisi (aiKeyConfigured).
 *
 * Urutan nilai efektif per provider: isian admin > .env > bawaan kode.
 */

function aiProviders(): array
{
    return [
        'openai' => [
            'label'       => 'OpenAI',
            'key_env'     => 'OPENAI_API_KEY',
            'model_env'   => 'OPENAI_MODEL',
            'model_bawaan' => 'gpt-4.1-mini',
            'url'         => 'https://api.openai.com/v1/chat/completions',
        ],
        'deepseek' => [
            'label'       => 'DeepSeek',
            'key_env'     => 'DEEPSEEK_API_KEY',
            'model_env'   => 'DEEPSEEK_MODEL',
            'model_bawaan' => 'deepseek-chat',
            'url'         => 'https://api.deepseek.com/chat/completions',
        ],
        'openrouter' => [
            'label'       => 'OpenRouter',
            'key_env'     => 'OPENROUTER_API_KEY',
            'model_env'   => 'OPENROUTER_MODEL',
            'model_bawaan' => 'particle-ai/particle-1:free',
            'url'         => 'https://openrouter.ai/api/v1/chat/completions',
        ],
        'gemini' => [
            'label'       => 'Gemini',
            'key_env'     => 'GEMINI_API_KEY',
            'model_env'   => 'GEMINI_MODEL',
            'model_bawaan' => 'gemini-2.5-flash',
            'url'         => 'https://generativelanguage.googleapis.com/v1beta/models/',
        ],
    ];
}

function aiDefaultFallbacks(): array
{
    return [
        'particle-ai/particle-1:free',
        'nvidia/nemotron-3.5-lightning:free',
        'google/gemma-4-31b-it:free',
        'google/gemma-4-26b-a4b-it:free',
    ];
}

/** Nama model hanya boleh berisi huruf, angka, dan tanda ._-/: (maks 100). */
function aiSanitizeModel(string $model): string
{
    $model = trim($model);
    if ($model === '' || mb_strlen($model) > 100 || !preg_match('/^[A-Za-z0-9._\-:\/]+$/', $model)) {
        return '';
    }
    return $model;
}

/**
 * Alias slug yang sering tertukar antarpenyedia. Contohnya model free
 * Muse Ember: di OpenCode slugnya muse-ember-1.1-free, sedangkan di
 * katalog OpenRouter slug resminya meta/muse-ember-1.1:free. Tanpa
 * pemetaan ini, slug OpenCode yang ditempel ke OpenRouter selalu 404.
 */
function aiModelAliases(): array
{
    return [
        'muse-ember-1.1-free'          => 'meta/muse-ember-1.1:free',
        'muse-ember-free'              => 'meta/muse-ember-1.1:free',
        'muse-ember-1.1'               => 'meta/muse-ember-1.1:free',
        'opencode/muse-ember-1.1-free' => 'meta/muse-ember-1.1:free',
        'opencode/muse-ember-1.1'      => 'meta/muse-ember-1.1:free',
        'meta/muse-ember-1.1'          => 'meta/muse-ember-1.1:free',
    ];
}

function aiCanonicalModel(string $model): string
{
    return aiModelAliases()[strtolower(trim($model))] ?? $model;
}

/**
 * Daftar model untuk routing OpenRouter. OpenRouter menolak array
 * `models` lebih dari 3 item (HTTP 400), jadi yang dikirim selalu
 * maksimal 3: model utama ditambah fallback pertama yang tersedia.
 */
function aiOpenRouterModels(string $primary, array $fallback): array
{
    $list = [];
    foreach (array_merge([$primary], $fallback) as $model) {
        $m = aiSanitizeModel(aiCanonicalModel((string) $model));
        if ($m !== '' && !in_array($m, $list, true)) {
            $list[] = $m;
        }
        if (count($list) >= 3) {
            break;
        }
    }
    return $list;
}

function aiParseFallbacks(string $raw): array
{
    $list = [];
    foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
        $m = aiSanitizeModel(aiCanonicalModel($line));
        if ($m !== '' && !in_array($m, $list, true)) {
            $list[] = $m;
        }
    }
    return array_slice($list, 0, 10);
}

/**
 * Nilai efektif dari semua sumber.
 *
 * @return array{models: array<string,string>, sumber: array<string,string>,
 *               default_provider: string, fallback: string[]}
 *         sumber: 'admin' | 'env' | 'bawaan' untuk laporan yang jelas.
 */
function aiGetSettings(PDO $pdo): array
{
    $keys = ['ai_default_provider', 'ai_openrouter_fallbacks'];
    foreach (aiProviders() as $code => $meta) {
        $keys[] = 'ai_' . $code . '_model';
    }

    $db = [];
    $stmt = $pdo->prepare(
        'SELECT key_name, value FROM pengaturan WHERE key_name IN (' . implode(',', array_fill(0, count($keys), '?')) . ')'
    );
    $stmt->execute($keys);
    foreach ($stmt->fetchAll() as $row) {
        $db[$row['key_name']] = (string) ($row['value'] ?? '');
    }

    $models = [];
    $sumber = [];
    $adminModels = [];
    foreach (aiProviders() as $code => $meta) {
        $admin = aiSanitizeModel(aiCanonicalModel($db['ai_' . $code . '_model'] ?? ''));
        $adminModels[$code] = $admin;
        $env   = aiSanitizeModel(aiCanonicalModel((string) ($_ENV[$meta['model_env']] ?? '')));
        if ($admin !== '') {
            $models[$code] = $admin;
            $sumber[$code] = 'admin';
        } elseif ($env !== '') {
            $models[$code] = $env;
            $sumber[$code] = 'env';
        } else {
            $models[$code] = $meta['model_bawaan'];
            $sumber[$code] = 'bawaan';
        }
    }

    // Guard lama: model OpenRouter yang sudah tidak dipakai di .env lama.
    if ($models['openrouter'] === 'minimax/minimax-m3:free') {
        $models['openrouter'] = 'particle-ai/particle-1:free';
    }

    $defaultProvider = $db['ai_default_provider'] ?? '';
    if (!isset(aiProviders()[$defaultProvider])) {
        $defaultProvider = 'openrouter';
    }

    $fallbackRaw = trim($db['ai_openrouter_fallbacks'] ?? '');
    $fallback = $fallbackRaw !== '' ? aiParseFallbacks($fallbackRaw) : aiDefaultFallbacks();

    return [
        'models'           => $models,
        'admin_models'     => $adminModels,
        'sumber'           => $sumber,
        'default_provider' => $defaultProvider,
        'fallback'         => $fallback,
    ];
}

/** Apakah API key provider terisi di .env. Nilai key tidak pernah dikembalikan. */
function aiKeyConfigured(string $provider): bool
{
    $meta = aiProviders()[$provider] ?? null;
    return $meta !== null && trim((string) ($_ENV[$meta['key_env']] ?? '')) !== '';
}

/**
 * Simpan isian admin ke tabel pengaturan.
 * Model kosong berarti "tidak menimpa .env/bawaan", bukan error.
 *
 * @return string[] daftar masalah validasi (kosong = bersih)
 */
function aiSaveSettings(PDO $pdo, array $input): array
{
    $errors = [];
    $rows = [];

    foreach (aiProviders() as $code => $meta) {
        $raw = aiCanonicalModel(trim((string) ($input['model_' . $code] ?? '')));
        if ($raw !== '' && aiSanitizeModel($raw) === '') {
            $errors[] = 'Model ' . $meta['label'] . ' tidak valid (maks 100 karakter, hanya huruf, angka, dan tanda ._-/:).';
            continue;
        }
        $rows['ai_' . $code . '_model'] = $raw;
    }

    $defaultProvider = (string) ($input['default_provider'] ?? '');
    if (!isset(aiProviders()[$defaultProvider])) {
        $errors[] = 'Provider bawaan tidak dikenal.';
        $defaultProvider = 'openrouter';
    }
    $rows['ai_default_provider'] = $defaultProvider;

    $fallbackRaw = (string) ($input['fallback'] ?? '');
    $fallback = aiParseFallbacks($fallbackRaw);
    // Baris yang tidak lolos sanitasi dilaporkan, bukan dibuang diam-diam.
    $lineCount = count(array_filter(array_map('trim', preg_split('/\r?\n/', $fallbackRaw) ?: [])));
    if ($lineCount > count($fallback)) {
        $errors[] = 'Sebagian baris fallback OpenRouter tidak valid dan dilewati (maks 100 karakter per baris).';
    }
    $rows['ai_openrouter_fallbacks'] = implode("\n", $fallback);

    if ($errors) {
        return $errors;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO pengaturan (key_name, value, label) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)'
    );
    foreach ($rows as $key => $value) {
        $stmt->execute([$key, $value, $key]);
    }
    return [];
}

/**
 * Tes satu provider dengan prompt pendek. Hasilnya laporan lengkap,
 * bukan sekadar berhasil/gagal, agar admin bisa menindaklanjuti.
 *
 * @return array{provider:string,label:string,model:string,ok:bool,http:int,
 *               durasi_ms:int,model_terjawab:string,pesan:string}
 */
function aiTestOne(string $provider, string $model, array $fallback = []): array
{
    $meta = aiProviders()[$provider] ?? null;
    $base = [
        'provider'        => $provider,
        'label'           => $meta['label'] ?? ucfirst($provider),
        'model'           => $model,
        'ok'              => false,
        'http'            => 0,
        'durasi_ms'       => 0,
        'model_terjawab'  => '',
        'pesan'           => '',
    ];
    if ($meta === null) {
        $base['pesan'] = 'Provider tidak dikenal.';
        return $base;
    }

    $model = aiSanitizeModel(aiCanonicalModel($model)) ?: $meta['model_bawaan'];
    $base['model'] = $model;

    $key = trim((string) ($_ENV[$meta['key_env']] ?? ''));
    if ($key === '') {
        $base['pesan'] = 'API key belum diatur. Isi ' . $meta['key_env'] . ' di file .env server, lalu tes lagi.';
        return $base;
    }

    $prompt = 'Balas hanya dengan kata: OK';
    if ($provider === 'gemini') {
        $url = $meta['url'] . rawurlencode($model) . ':generateContent';
        $payload = [
            'contents'         => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 256],
        ];
        $headers = ['Content-Type: application/json', 'x-goog-api-key: ' . $key];
    } else {
        $url = $meta['url'];
        $payload = [
            'model'       => $model,
            'messages'    => [['role' => 'user', 'content' => $prompt]],
            'temperature' => 0,
            // Model reasoning (termasuk Muse Ember) memakai sebagian token
            // untuk berpikir, jadi jatah kecil membuat jawaban tampak kosong.
            'max_tokens'  => 512,
        ];
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $key];
        if ($provider === 'openrouter') {
            $headers[] = 'HTTP-Referer: ' . BASE_URL;
            $headers[] = 'X-Title: ' . APP_NAME;
            $payload['models'] = aiOpenRouterModels($model, $fallback);
            unset($payload['model']);
        }
    }

    $start = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $raw       = curl_exec($ch);
    $status    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    $base['durasi_ms'] = (int) round((microtime(true) - $start) * 1000);
    $base['http'] = $status;

    if ($raw === false || $status < 200 || $status >= 300) {
        $detail = '';
        if (!empty($raw)) {
            $errObj = json_decode((string) $raw, true);
            $detail = $errObj['error']['message'] ?? (is_string($errObj['error'] ?? null) ? $errObj['error'] : '');
        }
        $base['pesan'] = $curlError !== ''
            ? 'Tidak bisa menghubungi server provider: ' . $curlError
            : 'Provider menolak permintaan (HTTP ' . $status . '). ' . ($detail !== '' ? $detail : 'Periksa API key dan nama model.');
        if ($provider === 'openrouter' && $status === 404) {
            $base['pesan'] .= ' Untuk model free, pastikan slug persis dari katalog OpenRouter (contoh: meta/muse-ember-1.1:free) dan akun OpenRouter mengizinkan routing model free pada pengaturan data/provider akun tersebut.';
        }
        if ($provider === 'openrouter' && $status === 429) {
            $base['pesan'] .= ' Kuota free OpenRouter sedang penuh atau rate limit tercapai. Tunggu sebentar lalu tes lagi, atau tambahkan fallback lain.';
        }
        return $base;
    }

    $response = json_decode((string) $raw, true);
    $reasoningText = '';
    if ($provider === 'gemini') {
        $text = $response['candidates'][0]['content']['parts'][0]['text'] ?? '';
    } else {
        $msg = $response['choices'][0]['message'] ?? [];
        $content = $msg['content'] ?? '';
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_array($part)) {
                    $parts[] = (string) ($part['text'] ?? $part['content'] ?? '');
                }
            }
            $content = implode('', $parts);
        }
        $text = (string) $content;
        // Reasoning hanya dicatat sebagai petunjuk diagnosis, bukan jawaban.
        if (is_string($msg['reasoning'] ?? null)) {
            $reasoningText = $msg['reasoning'];
        }
        foreach (($msg['reasoning_details'] ?? []) as $detail) {
            if (is_array($detail) && isset($detail['text'])) {
                $reasoningText .= (string) $detail['text'];
            }
        }
        $base['model_terjawab'] = (string) ($response['choices'][0]['model'] ?? $response['model'] ?? '');
    }
    if ($base['model_terjawab'] === '') {
        $base['model_terjawab'] = $model;
    }
    $text = trim(preg_replace('/<think>[\s\S]*?<\/think>/i', '', (string) $text) ?? '');
    $base['ok'] = $text !== '';
    if ($base['ok']) {
        $base['pesan'] = 'Terhubung. Jawaban model: "' . mb_substr($text, 0, 120) . '"';
    } elseif ($reasoningText !== '') {
        $base['pesan'] = 'Terhubung, tetapi jawaban akhir kosong (' . strlen($reasoningText) . ' karakter reasoning terpakai). Token kemungkinan habis untuk berpikir sebelum menjawab. Coba tes lagi.';
    } else {
        $base['pesan'] = 'Terhubung, tetapi jawaban model kosong. Kemungkinan token habis untuk reasoning sebelum menjawab. Coba tes lagi.';
    }
    return $base;
}
