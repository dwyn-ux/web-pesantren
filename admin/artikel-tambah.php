<?php
require_once __DIR__ . '/bootstrap.php';
requireAdmin();

$pdo    = getDB();
$user   = getCurrentUser();

// Provider bawaan editor mengikuti pengaturan di /admin/ai
$aiDefaultProvider = 'gemini';
try {
    require_once ROOT_PATH . '/includes/ai-config.php';
    $aiDefaultProvider = aiGetSettings($pdo)['default_provider'] ?? 'gemini';
} catch (Throwable $e) {
    error_log('AI default provider gagal dibaca: ' . $e->getMessage());
}

// Artikel terbit yang bisa dipilih sebagai bahan referensi AI
$aiRefArticles = [];
try {
    $qRefArt = $pdo->prepare("SELECT id, judul FROM artikel WHERE status = 'published' ORDER BY published_at DESC, id DESC LIMIT 100");
    $qRefArt->execute();
    $aiRefArticles = $qRefArt->fetchAll();
} catch (Throwable $e) {
    error_log('Referensi artikel AI gagal dibaca: ' . $e->getMessage());
}
$errors = [];
$data   = [];

// ── Proses POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrf();

    $data = [
        'judul'       => sanitizeString($_POST['judul']    ?? ''),
        'ringkasan'   => sanitizeString($_POST['ringkasan'] ?? ''),
        'isi'         => $_POST['isi'] ?? '',        // diproses terpisah
        'kategori'    => sanitizeString($_POST['kategori']  ?? ''),
        'status'      => sanitizeString($_POST['status']    ?? 'draft'),
    ];

    // Sanitasi isi artikel — cegah stored XSS
    $data['isi'] = sanitizeRichHtml($data['isi']);

    $validKategori = ['tahfidz','akhlak','kajian','kegiatan','psb-info','alumni'];
    $validStatus   = ['draft', 'published'];

    if (empty($data['judul']))    $errors['judul']    = 'Judul wajib diisi.';
    if (empty($data['isi']))      $errors['isi']      = 'Isi artikel wajib diisi.';
    if (!in_array($data['kategori'], $validKategori, true)) $errors['kategori'] = 'Pilih kategori yang valid.';
    if (!in_array($data['status'],   $validStatus,   true)) $data['status'] = 'draft';

    // Generate slug dari judul
    $slug = slugify($data['judul']);
    // Pastikan slug unik
    $stmtSlug = $pdo->prepare("SELECT COUNT(*) FROM artikel WHERE slug = ?");
    $stmtSlug->execute([$slug]);
    if ((int)$stmtSlug->fetchColumn() > 0) {
        $slug .= '-' . time();
    }

    // Upload foto (opsional)
    $fotoFile = null;
    if (!empty($_FILES['foto']['name'])) {
        $uploadErrors = validateUpload(
            $_FILES['foto'],
            ['jpg','jpeg','png','webp'],
            ['image/jpeg','image/png','image/webp'],
            10485760 // 10 MB (otomatis dikompres client-side & di-resize server-side)
        );
        if (!empty($uploadErrors)) {
            $errors['foto'] = implode(' ', $uploadErrors);
        } else {
            $destDir  = ROOT_PATH . '/uploads/artikel/';
            $fotoFile = saveUpload($_FILES['foto'], $destDir);
            if ($fotoFile) {
                // Re-encode wajib (hancurkan polyglot PHP di EXIF); gagal = tolak upload
                if (!resizeImage($destDir . $fotoFile, $destDir . $fotoFile, 1200)) {
                    @unlink($destDir . $fotoFile);
                    $errors['foto'] = 'File gambar tidak valid atau rusak.';
                    $fotoFile = null;
                }
            } else {
                $errors['foto'] = 'Gagal menyimpan foto.';
            }
        }
    }

    if (empty($errors)) {
        $rawPub = trim($_POST['published_at'] ?? '');
        $publishedAt = null;
        if ($data['status'] === 'published') {
            $ts = $rawPub !== '' ? strtotime($rawPub) : false;
            $publishedAt = $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');
        } elseif ($rawPub !== '') {
            $ts = strtotime($rawPub);
            $publishedAt = $ts ? date('Y-m-d H:i:s', $ts) : null;
        }

        $pdo->prepare(
            "INSERT INTO artikel
                (slug, judul, ringkasan, isi, foto, kategori, status, penulis_id, published_at)
             VALUES (?,?,?,?,?,?,?,?,?)"
        )->execute([
            $slug,
            $data['judul'],
            $data['ringkasan'] ?: null,
            $data['isi'],
            $fotoFile,
            $data['kategori'],
            $data['status'],
            $user['id'],
            $publishedAt,
        ]);

        setFlash('success', 'Artikel berhasil disimpan.');
        redirect('/admin/artikel');
    }
}

$adminTitle = 'Tulis Artikel Baru';
$adminPage  = 'admin/artikel';

$labelKategori = [
    'tahfidz'  => 'Tahfidz',        'akhlak'   => 'Akhlak & Adab',
    'kajian'   => 'Kajian Islam',   'kegiatan' => 'Kegiatan Pesantren',
    'psb-info' => 'PSB & Info',     'alumni'   => 'Profil Alumni',
];

require_once __DIR__ . '/includes/header.php';
?>

<div class="admin-form-card ai-writer-card">
  <h2 class="admin-form-title">Tulis dengan AI</h2>
  <p class="ai-note">Hasil AI masuk ke editor sebagai draft. Tetap cek fakta dan edit sebelum dipublikasikan. Model per provider bisa diatur di <a href="<?= e(BASE_URL . '/admin/ai') ?>">Model AI</a>.</p>
  <div class="form-row"><div class="form-group"><label for="aiProvider">Provider</label><select id="aiProvider" class="form-control"><?php foreach (['gemini' => 'Gemini', 'deepseek' => 'DeepSeek', 'openai' => 'OpenAI', 'openrouter' => 'OpenRouter', 'custom' => 'Custom Endpoint'] as $pv => $pl): ?><option value="<?= e($pv) ?>"<?= $aiDefaultProvider === $pv ? ' selected' : '' ?>><?= e($pl) ?></option><?php endforeach; ?></select></div><div class="form-group"><label for="aiTopic">Topik</label><input id="aiTopic" class="form-control" placeholder="Topik artikel, misalnya: manfaat murajaah harian"></div><div class="form-group"><label for="aiTone">Gaya</label><select id="aiTone" class="form-control"><option value="informatif dan hangat">Informatif</option><option value="inspiratif dan menyentuh">Inspiratif</option><option value="formal dan edukatif">Formal</option></select></div><div class="form-group"><label>&nbsp;</label><button type="button" id="aiGenerate" class="btn-sm btn-sm-primary">Generate</button></div></div><div class="form-row"><div class="form-group"><label for="aiRefArtikel">Artikel referensi terbit (opsional)</label><select id="aiRefArtikel" class="form-control"><option value="">Tidak ada</option><?php foreach ($aiRefArticles as $ra): ?><option value="<?= (int) $ra['id'] ?>"><?= e($ra['judul']) ?></option><?php endforeach; ?></select></div><div class="form-group"><label for="aiRefFile">File teks referensi (.txt/.md, maks 1 MB)</label><input type="file" id="aiRefFile" class="form-control" accept=".txt,.md,text/plain"></div></div><div class="form-row"><div class="form-group"><label for="aiRefFoto">Foto referensi (maks 3, 5 MB per foto, untuk OpenAI/OpenRouter/Gemini)</label><input type="file" id="aiRefFoto" class="form-control" accept="image/jpeg,image/png,image/webp" multiple></div><div class="form-group"><label for="aiRefText">Teks atau fakta referensi</label><textarea id="aiRefText" class="form-control" rows="3" placeholder="Contoh: Acara dilaksanakan 12 Desember 2026 di aula pondok, diikuti 120 santri. Tim futsal SMP juara 1 mengalahkan tim SMA dengan skor 3-2."></textarea></div></div><p class="ai-note">Bahan referensi dipakai sebagai satu-satunya sumber fakta. AI dilarang mengarang tanggal, nama, jumlah, dan juara di luar bahan ini.</p><div id="aiCustomFields" style="display:none;"><div class="form-row"><div class="form-group"><label for="aiCustomUrl">API URL</label><input id="aiCustomUrl" class="form-control" placeholder="API URL (contoh: https://api.groq.com/openai/v1/chat/completions)"></div><div class="form-group"><label for="aiCustomKey">API Key</label><input id="aiCustomKey" class="form-control" placeholder="API Key" type="password"></div><div class="form-group"><label for="aiCustomModel">Model</label><input id="aiCustomModel" class="form-control" placeholder="Model (contoh: llama-3.1-70b-versatile)"></div></div></div><p id="aiStatus" class="ai-status" role="status"></p>
</div>

<?php if (!empty($errors)): ?>
<div class="flash-message flash-error" role="alert" style="margin-bottom:16px;">
    Terdapat <?= count($errors) ?> kesalahan. Periksa kembali formulir.
</div>
<?php endif; ?>

<div class="admin-form-card">
<div class="admin-form-title">Tulis Artikel</div>
<form method="POST" action="<?= e(BASE_URL . '/admin/artikel-tambah') ?>"
      enctype="multipart/form-data" class="admin-form">
    <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">

    <div class="form-row">

        <!-- Konten utama -->
        <div>
                <div class="form-group">
                    <label for="judul">Judul <span class="req">*</span></label>
                    <input type="text" id="judul" name="judul"
                           class="form-control<?= isset($errors['judul']) ? ' is-error' : '' ?>"
                           value="<?= e($data['judul'] ?? '') ?>" maxlength="300" required autofocus>
                    <?php if (isset($errors['judul'])): ?>
                    <p class="field-error"><?= e($errors['judul']) ?></p>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label for="ringkasan">Ringkasan / Excerpt</label>
                    <textarea id="ringkasan" name="ringkasan" rows="3"
                              class="form-control"
                              placeholder="Deskripsi singkat artikel (tampil di list dan SEO meta description)"
                              maxlength="500"><?= e($data['ringkasan'] ?? '') ?></textarea>
                    <p class="muted">Maks. 500 karakter. Jika kosong, otomatis diambil dari isi artikel.</p>
                </div>

                <div class="form-group">
                    <label for="isi">Isi Artikel <span class="req">*</span></label>
                    <?php include __DIR__ . '/includes/article-toolbar.php'; ?>
                    <textarea id="isi" name="isi" rows="20"
                              placeholder="Tulis konten artikel di sini..."
                              class="form-control article-source<?= isset($errors['isi']) ? ' is-error' : '' ?>"><?= e($data['isi'] ?? '') ?></textarea>
                    <p class="muted">
                        Gunakan toolbar untuk mengatur format tulisan. Konten tetap dapat ditinjau sebelum dipublikasikan.
                    </p>
                    <?php if (isset($errors['isi'])): ?>
                    <p class="field-error"><?= e($errors['isi']) ?></p>
                    <?php endif; ?>
                </div>
        </div>

        <!-- Sidebar kanan -->
        <div>
                <div class="form-group">
                    <label for="kategori">Kategori <span class="req">*</span></label>
                    <select id="kategori" name="kategori"
                            class="form-control<?= isset($errors['kategori']) ? ' is-error' : '' ?>" required>
                        <option value="">-- Pilih --</option>
                        <?php foreach ($labelKategori as $val => $lbl): ?>
                        <option value="<?= e($val) ?>"
                            <?= ($data['kategori'] ?? '') === $val ? 'selected' : '' ?>>
                            <?= e($lbl) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($errors['kategori'])): ?>
                    <p class="field-error"><?= e($errors['kategori']) ?></p>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label for="published_at">Tanggal Tayang / Publikasi</label>
                    <input type="datetime-local" id="published_at" name="published_at"
                           class="form-control"
                           value="<?= e($_POST['published_at'] ?? date('Y-m-d\TH:i')) ?>">
                    <p class="muted">Bisa diatur tanggal lampau jika telat upload (backdate).</p>
                </div>

                <div class="form-group">
                    <label for="foto">Foto Sampul</label>
                    <input type="file" id="foto" name="foto" accept="image/jpeg,image/png,image/webp"
                           class="form-control<?= isset($errors['foto']) ? ' is-error' : '' ?>">
                    <p class="muted">Format: JPG, PNG, WebP. Gambar dikompres &amp; dioptimalkan otomatis untuk web.</p>
                    <?php if (isset($errors['foto'])): ?>
                    <p class="field-error"><?= e($errors['foto']) ?></p>
                    <?php endif; ?>
                </div>

                <div class="form-actions">
                    <button type="submit" name="status" value="published" class="btn-sm btn-sm-primary">
                        Publish Artikel
                    </button>
                    <button type="submit" name="status" value="draft" class="btn-sm btn-sm-secondary">
                        Simpan Draft
                    </button>
                    <a href="<?= e(BASE_URL . '/admin/artikel') ?>" class="btn-sm btn-sm-secondary" style="text-decoration:none;">
                        Batal
                    </a>
                </div>
        </div>
    </div>
</form>
</div>

<script>
(function(){var b=document.getElementById('aiGenerate'),sel=document.getElementById('aiProvider'),fields=document.getElementById('aiCustomFields');if(!b||!sel)return;
// Toggle custom fields
function toggleCustom(){fields.style.display=sel.value==='custom'?'block':'none';}
sel.addEventListener('change',toggleCustom);toggleCustom();
b.addEventListener('click',function(){
  var topic=document.getElementById('aiTopic').value.trim(),status=document.getElementById('aiStatus');
  var refText=document.getElementById('aiRefText'),refFoto=document.getElementById('aiRefFoto'),refFile=document.getElementById('aiRefFile'),refArtikel=document.getElementById('aiRefArtikel');
  var hasRef=(refText&&refText.value.trim())||(refFoto&&refFoto.files.length)||(refFile&&refFile.files.length)||(refArtikel&&refArtikel.value);
  if(!topic&&!hasRef){status.textContent='Topik wajib diisi, atau sertakan bahan referensi.';return;}
  var provider=sel.value;
  if(provider==='custom'){var cu=document.getElementById('aiCustomUrl').value.trim(),ck=document.getElementById('aiCustomKey').value.trim();if(!cu||!ck){status.textContent='Custom endpoint: URL dan API Key wajib diisi.';return;}}
  b.disabled=true;status.textContent=hasRef?'AI sedang menulis dari bahan referensi...':'AI sedang menulis...';
  var body=new FormData();
  body.append('csrf_token','<?= generateCsrfToken() ?>');body.append('provider',provider);body.append('topic',topic);body.append('tone',document.getElementById('aiTone').value);
  if(refText)body.append('ref_text',refText.value.trim());
  if(refArtikel&&refArtikel.value)body.append('ref_artikel_id',refArtikel.value);
  if(refFile&&refFile.files.length)body.append('ref_file',refFile.files[0]);
  if(refFoto)for(var i=0;i<refFoto.files.length;i++)body.append('ref_foto[]',refFoto.files[i]);
  if(provider==='custom'){body.append('custom_url',document.getElementById('aiCustomUrl').value.trim());body.append('custom_key',document.getElementById('aiCustomKey').value.trim());body.append('custom_model',document.getElementById('aiCustomModel').value.trim());}
  fetch('<?= BASE_URL ?>/api/generate-article.php',{method:'POST',body:body,credentials:'same-origin'})
    .then(function(r){return r.json().then(function(j){if(!r.ok)throw new Error(j.error||'Gagal');return j;});})
    .then(function(j){
      document.getElementById('judul').value=j.article.judul;
      document.getElementById('ringkasan').value=j.article.ringkasan;
      var isi=document.getElementById('isi');isi.value=j.article.isi;isi.dispatchEvent(new Event('input'));
      status.textContent=(j.warning?j.warning+' ':'')+'Draft AI siap. Silakan tinjau dan edit.';
    })
    .catch(function(e){status.textContent=e.message;})
    .finally(function(){b.disabled=false;});
});})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
