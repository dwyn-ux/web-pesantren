<?php
require_once __DIR__ . '/bootstrap.php';
require_once ROOT_PATH . '/includes/ai-config.php';
requireAdmin();

$pdo = getDB();
$providers = aiProviders();

/** Ambil isian model dari form (dipakai tes tanpa harus menyimpan dulu). */
$modelDariForm = static function () use ($providers): array {
    $models = [];
    foreach ($providers as $code => $meta) {
        $models[$code] = trim((string) ($_POST['model_' . $code] ?? ''));
    }
    return $models;
};

// ── Proses POST ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrf();
    $aksi = sanitizeString($_POST['action'] ?? '');

    if ($aksi === 'simpan') {
        $errors = aiSaveSettings($pdo, [
            'model_openai'     => $_POST['model_openai'] ?? '',
            'model_deepseek'   => $_POST['model_deepseek'] ?? '',
            'model_openrouter' => $_POST['model_openrouter'] ?? '',
            'model_gemini'     => $_POST['model_gemini'] ?? '',
            'default_provider' => sanitizeString($_POST['default_provider'] ?? ''),
            'fallback'         => (string) ($_POST['fallback'] ?? ''),
        ]);
        if ($errors) {
            setFlash('error', implode(' ', $errors));
        } else {
            setFlash('success', 'Pengaturan model AI tersimpan. Generator artikel langsung memakai nilai ini.');
        }
        redirect('/admin/ai');
    }

    if ($aksi === 'tes_satu' || $aksi === 'tes_semua') {
        $posted = $modelDariForm();
        $tersimpan = aiGetSettings($pdo);
        $fallback = aiParseFallbacks((string) ($_POST['fallback'] ?? ''));

        $targets = [];
        if ($aksi === 'tes_satu') {
            $code = sanitizeString($_POST['tes_provider'] ?? '');
            if (isset($providers[$code])) {
                $targets = [$code];
            }
        } else {
            $targets = array_keys($providers);
        }

        if (!$targets) {
            setFlash('error', 'Provider yang dites tidak dikenali. Tekan lagi tombol Tes pada baris providernya.');
            redirect('/admin/ai');
        }

        $rows = [];
        foreach ($targets as $code) {
            // Model kosong di form berarti pakai nilai efektif yang tersimpan.
            $model = aiSanitizeModel($posted[$code] ?? '')
                ?: $tersimpan['models'][$code];
            $rows[] = aiTestOne($code, $model, $fallback);
        }

        $okCount = count(array_filter($rows, static fn ($r) => $r['ok']));
        $_SESSION['ai_test_laporan'] = [
            'waktu'     => date('Y-m-d H:i:s'),
            'sumber'    => $aksi === 'tes_semua' ? 'Tes semua provider' : 'Tes satu provider',
            'rows'      => $rows,
        ];
        setFlash(
            $okCount === count($rows) ? 'success' : 'error',
            'Tes selesai: ' . $okCount . ' berhasil, ' . (count($rows) - $okCount) . ' gagal dari ' . count($rows) . ' provider. Detailnya di Laporan Tes bawah.'
        );
        redirect('/admin/ai#laporan-tes');
    }

    redirect('/admin/ai');
}

// ── Baca nilai tersimpan ───────────────────────────────────────
$settings = aiGetSettings($pdo);
$laporan = $_SESSION['ai_test_laporan'] ?? null;
unset($_SESSION['ai_test_laporan']);

$sumberLabel = [
    'admin'   => 'Dari admin',
    'env'     => 'Dari .env',
    'bawaan'  => 'Bawaan',
];

// Slug resmi per provider untuk saran isian, supaya tidak tertukar antarpenyedia.
$aiSuggest = [
    'openai'     => ['gpt-4.1-mini', 'gpt-4o-mini'],
    'deepseek'   => ['deepseek-chat', 'deepseek-reasoner'],
    'openrouter' => ['meta/muse-ember-1.1:free', 'particle-ai/particle-1:free', 'nvidia/nemotron-3.5-lightning:free', 'google/gemma-4-31b-it:free', 'google/gemma-4-26b-a4b-it:free'],
    'gemini'     => ['gemini-2.5-flash', 'gemini-2.5-flash-lite'],
];

$adminTitle = 'Model AI';
$adminPage  = 'admin/ai';
require __DIR__ . '/includes/header.php';
?>

<div class="admin-form-card ai-admin-card">
    <h2 class="admin-form-title">Model AI per Provider</h2>
    <p class="muted">
        Nama model bisa diganti di sini dan langsung dipakai generator artikel, tanpa mengubah file server.
        API key tidak ditampilkan dan tidak disimpan di halaman ini, key tetap diatur lewat file <strong>.env</strong> di server.
        Kosongkan isian model bila ingin memakai nilai dari .env atau bawaan.
    </p>

    <form method="post" action="<?= e(BASE_URL . '/admin/ai') ?>" class="admin-form" id="formAi">
        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">

        <div class="ai-table-scroll">
        <table class="admin-table ai-model-table">
            <thead>
                <tr>
                    <th scope="col">Provider</th>
                    <th scope="col">Nama Model</th>
                    <th scope="col">API Key di .env</th>
                    <th scope="col">Sumber Nilai</th>
                    <th scope="col">Aksi</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($providers as $code => $meta): ?>
                <tr>
                    <td class="ai-provider-cell"><strong><?= e($meta['label']) ?></strong></td>
                    <td>
                        <label class="ai-sr-only" for="ai-model-<?= e($code) ?>">Model <?= e($meta['label']) ?></label>
                        <input class="form-control" id="ai-model-<?= e($code) ?>" name="model_<?= e($code) ?>" list="ai-suggest-<?= e($code) ?>"
                               value="<?= e($settings['admin_models'][$code] ?? '') ?>" maxlength="100" autocomplete="off"
                               placeholder="<?= e($meta['model_bawaan']) ?>">
                        <datalist id="ai-suggest-<?= e($code) ?>">
                            <?php foreach (($aiSuggest[$code] ?? []) as $slug): ?>
                            <option value="<?= e($slug) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <?php if ($code === 'openrouter'): ?>
                        <div class="muted" style="font-size:11px;margin-top:4px;">Slug free Muse Ember di OpenRouter: <span class="ai-mono">meta/muse-ember-1.1:free</span></div>
                        <?php endif; ?>
                        <?php if (($settings['admin_models'][$code] ?? '') === ''): ?>
                        <div class="muted" style="font-size:11px;margin-top:4px;">Efektif saat ini: <span class="ai-mono"><?= e($settings['models'][$code]) ?></span> (<?= e($sumberLabel[$settings['sumber'][$code]] ?? '') ?>)</div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (aiKeyConfigured($code)): ?>
                        <span class="badge badge-diterima">Terkonfigurasi</span>
                        <?php else: ?>
                        <span class="badge badge-draft">Belum diatur</span><br>
                        <span class="muted">Isi <?= e($meta['key_env']) ?> di .env</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="muted"><?= e($sumberLabel[$settings['sumber'][$code]] ?? $settings['sumber'][$code]) ?></span></td>
                    <td>
                        <button type="submit" class="btn-sm btn-sm-secondary ai-test-btn" name="action" value="tes_satu"
                                formaction="<?= e(BASE_URL . '/admin/ai') ?>"
                                onclick="document.getElementById('tesProvider').value='<?= e($code) ?>'">
                            Tes <?= e($meta['label']) ?>
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <input type="hidden" id="tesProvider" name="tes_provider" value="">

        <div class="form-row ai-opts-row">
            <div class="form-group">
                <label for="aiDefaultProvider">Provider bawaan di editor artikel</label>
                <select class="form-control" id="aiDefaultProvider" name="default_provider">
                    <?php foreach ($providers as $code => $meta): ?>
                    <option value="<?= e($code) ?>" <?= $settings['default_provider'] === $code ? 'selected' : '' ?>><?= e($meta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label for="aiFallback">Fallback OpenRouter (satu model per baris. OpenRouter hanya menerima maksimal 3 model sekaligus, jadi hanya model utama dan 2 fallback pertama yang dikirim.)</label>
            <textarea class="form-control ai-fallback" id="aiFallback" name="fallback" rows="5" placeholder="particle-ai/particle-1:free"><?= e(implode("\n", $settings['fallback'])) ?></textarea>
        </div>

        <p class="muted">Tes memakai isian form saat ini, jadi model bisa diuji sebelum disimpan. Hasil tes hanya tampil sekali setelah halaman dimuat ulang.</p>

        <div class="form-actions ai-form-actions">
            <button type="submit" class="btn-sm btn-sm-primary" name="action" value="simpan">Simpan Model</button>
            <button type="submit" class="btn-sm btn-sm-warning" name="action" value="tes_semua">Tes Semua Provider</button>
        </div>
    </form>
</div>

<div class="admin-form-card ai-admin-card" id="laporan-tes">
    <h2 class="admin-form-title">Laporan Tes Terakhir</h2>
    <?php if ($laporan && !empty($laporan['rows'])): ?>
        <?php
        $okCount = count(array_filter($laporan['rows'], static fn ($r) => !empty($r['ok'])));
        $gagalCount = count($laporan['rows']) - $okCount;
        ?>
        <p class="ai-laporan-summary" role="status">
            <strong><?= e($laporan['sumber'] ?? 'Tes provider') ?></strong> pada <?= e($laporan['waktu'] ?? '') ?>:
            <?= $okCount ?> berhasil, <?= $gagalCount ?> gagal, dari <?= count($laporan['rows']) ?> provider yang diuji.
        </p>
        <div class="ai-table-scroll">
        <table class="admin-table ai-laporan-table">
            <thead>
                <tr>
                    <th scope="col">Provider</th>
                    <th scope="col">Model Diuji</th>
                    <th scope="col">Hasil</th>
                    <th scope="col">HTTP</th>
                    <th scope="col">Durasi</th>
                    <th scope="col">Menjawab Sebagai</th>
                    <th scope="col">Pesan</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($laporan['rows'] as $r): ?>
                <tr>
                    <td><strong><?= e($r['label']) ?></strong></td>
                    <td class="ai-mono"><?= e($r['model']) ?></td>
                    <td>
                        <?php if (!empty($r['ok'])): ?>
                        <span class="badge badge-diterima">Berhasil</span>
                        <?php else: ?>
                        <span class="badge badge-ditolak">Gagal</span>
                        <?php endif; ?>
                    </td>
                    <td><?= (int) ($r['http'] ?? 0) > 0 ? (int) $r['http'] : 'Tidak ada' ?></td>
                    <td><?= (int) ($r['durasi_ms'] ?? 0) > 0 ? number_format((int) $r['durasi_ms']) . ' ms' : 'Tidak ada' ?></td>
                    <td class="ai-mono"><?= e($r['model_terjawab'] ?: '-') ?></td>
                    <td class="ai-laporan-pesan"><?= e($r['pesan']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php else: ?>
        <p class="muted">Belum ada tes yang dijalankan pada kunjungan ini. Tekan Tes pada satu provider, atau Tes Semua Provider di atas, lalu laporan lengkapnya akan muncul di sini.</p>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
