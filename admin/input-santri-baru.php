<?php
/**
 * Input Santri Baru dari WhatsApp — admin paste teks formulir WA,
 * sistem mengurai (parsePendaftaranWa), admin memeriksa/mengoreksi
 * di form pratinjau lalu menyimpan sebagai data PSB (status pending).
 *
 * Field yang tidak ada di format WA (jenis kelamin, jenjang,
 * gelombang, kemampuan Qur'an) wajib dilengkapi admin di form.
 * Akun portal dibuat otomatis: email dari input (atau sintetis dari
 * nomor pendaftaran) + password dari input (atau dibuat acak),
 * lalu ditampilkan sekali untuk diteruskan ke orang tua via WA.
 */
require_once __DIR__ . '/bootstrap.php';
requireAdmin();

$pdo = getDB();

$adminTitle = 'Input Santri Baru (WA)';
$adminPage  = 'admin/input-santri-baru';

// ── Gelombang pilihan ─────────────────────────────────────────
try {
    $gelombangList = getAllGelombang($pdo);
} catch (Throwable $e) {
    $gelombangList = [];
}
$gelombangAktif = null;
try {
    $gelombangAktif = autoDetectGelombang($pdo);
} catch (Throwable $e) {
    // tabel gelombang belum ada — daftar pilihan tetap bisa kosong
}
$gelombangIdDefault = (int) ($gelombangAktif['id'] ?? ($gelombangList[0]['id'] ?? 0));

// ── Data awal form ────────────────────────────────────────────
$data = [
    'nama_lengkap'    => '', 'tempat_lahir' => '', 'tanggal_lahir' => '',
    'jenis_kelamin'   => '', 'jenjang' => '', 'gelombang_id' => $gelombangIdDefault,
    'whatsapp'        => '', 'hp_ortu' => '', 'email' => '', 'password' => '',
    'nama_ayah'       => '', 'nama_ibu' => '', 'pekerjaan_ortu' => '',
    'alamat'          => '', 'asal_sekolah' => '', 'kemampuan_quran' => '',
    'catatan_admin'   => '',
];
$teksWa = '';
$errors = [];
$mode = 'paste'; // 'paste' | 'form'
$sukses = $_SESSION['input_wa_sukses'] ?? null;
unset($_SESSION['input_wa_sukses']);

// ── Proses POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCsrf();
    $act = sanitizeString($_POST['act'] ?? '');

    if ($act === 'parse') {
        $teksWa = (string) ($_POST['teks_wa'] ?? '');
        if (trim($teksWa) === '') {
            $errors['_global'] = 'Tempel teks formulir dari WhatsApp terlebih dahulu.';
        } else {
            $hasil = parsePendaftaranWa($teksWa);
            foreach (array_keys($data) as $k) {
                if (isset($hasil[$k]) && $hasil[$k] !== '') {
                    $data[$k] = $hasil[$k];
                }
            }
            if (empty(array_filter($hasil))) {
                $errors['_global'] = 'Tidak ada field yang dikenali dari teks. Periksa format labelnya (mis. "Nama Anak : ..."), lalu coba lagi.';
            }
        }
        $mode = 'form';
    } elseif ($act === 'simpan') {
        $mode = 'form';
        $teksWa = (string) ($_POST['teks_wa'] ?? '');
        $data = [
            'nama_lengkap'    => sanitizeString($_POST['nama_lengkap'] ?? ''),
            'tempat_lahir'    => sanitizeString($_POST['tempat_lahir'] ?? ''),
            'tanggal_lahir'   => sanitizeString($_POST['tanggal_lahir'] ?? ''),
            'jenis_kelamin'   => sanitizeString($_POST['jenis_kelamin'] ?? ''),
            'jenjang'         => sanitizeString($_POST['jenjang'] ?? ''),
            'gelombang_id'    => sanitizeInt($_POST['gelombang_id'] ?? 0),
            'whatsapp'        => normalisasiNomorHp(sanitizeString($_POST['whatsapp'] ?? '')),
            'hp_ortu'         => normalisasiNomorHp(sanitizeString($_POST['hp_ortu'] ?? '')),
            'email'           => strtolower(trim($_POST['email'] ?? '')),
            'password'        => (string) ($_POST['password'] ?? ''),
            'nama_ayah'       => sanitizeString($_POST['nama_ayah'] ?? ''),
            'nama_ibu'        => sanitizeString($_POST['nama_ibu'] ?? ''),
            'pekerjaan_ortu'  => sanitizeString($_POST['pekerjaan_ortu'] ?? ''),
            'alamat'          => sanitizeString($_POST['alamat'] ?? ''),
            'asal_sekolah'    => sanitizeString($_POST['asal_sekolah'] ?? ''),
            'kemampuan_quran' => sanitizeString($_POST['kemampuan_quran'] ?? ''),
            'catatan_admin'   => sanitizeString($_POST['catatan_admin'] ?? ''),
        ];

        // Validasi wajib (mengikuti form PSB publik)
        $wajib = [
            'nama_lengkap' => 'Nama lengkap', 'tempat_lahir' => 'Tempat lahir',
            'tanggal_lahir' => 'Tanggal lahir', 'jenis_kelamin' => 'Jenis kelamin',
            'jenjang' => 'Jenjang', 'whatsapp' => 'Nomor WhatsApp',
            'nama_ayah' => 'Nama ayah', 'nama_ibu' => 'Nama ibu',
            'hp_ortu' => 'No. HP orang tua', 'alamat' => 'Alamat',
            'asal_sekolah' => 'Asal sekolah', 'kemampuan_quran' => "Kemampuan membaca Al-Qur'an",
        ];
        if (!empty($gelombangList)) {
            $wajib['gelombang_id'] = 'Gelombang';
        }
        foreach ($wajib as $field => $label) {
            if (empty($data[$field])) {
                $errors[$field] = "$label wajib diisi.";
            }
        }
        if (!empty($data['tanggal_lahir'])) {
            $tgl = DateTime::createFromFormat('Y-m-d', $data['tanggal_lahir']);
            if (!$tgl || $tgl->format('Y-m-d') !== $data['tanggal_lahir']) {
                $errors['tanggal_lahir'] = 'Format tanggal tidak valid.';
            }
        }
        if ($data['jenis_kelamin'] && !in_array($data['jenis_kelamin'], ['L', 'P'], true)) {
            $errors['jenis_kelamin'] = 'Jenis kelamin tidak valid.';
        }
        if ($data['jenjang'] && !in_array($data['jenjang'], ['smp', 'sma'], true)) {
            $errors['jenjang'] = 'Jenjang tidak valid.';
        }
        if ($data['kemampuan_quran'] && !in_array($data['kemampuan_quran'],
            ['belum-bisa', 'bisa-membaca', 'tartil', 'hafal-juz-30', 'hafal-lebih'], true)) {
            $errors['kemampuan_quran'] = 'Kemampuan Al-Qur\'an tidak valid.';
        }
        foreach (['whatsapp', 'hp_ortu'] as $fHp) {
            if (!empty($data[$fHp]) && !preg_match('/^[0-9]{9,15}$/', $data[$fHp])) {
                $errors[$fHp] = 'Nomor HP tidak valid (9–15 digit angka).';
            }
        }
        if ($data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Format email tidak valid.';
        }
        if ($data['password'] !== '' && strlen($data['password']) < 8) {
            $errors['password'] = 'Password minimal 8 karakter (atau kosongkan untuk dibuatkan otomatis).';
        }
        if (!empty($gelombangList) && $data['gelombang_id'] > 0) {
            $idValid = array_column($gelombangList, 'id');
            if (!in_array((string) $data['gelombang_id'], array_map('strval', $idValid), true)) {
                $errors['gelombang_id'] = 'Gelombang tidak valid.';
            }
        }

        if (empty($errors)) {
            // Cegah input ganda dari WA yang sama
            $stmtDup = $pdo->prepare(
                "SELECT nomor_daftar FROM pendaftaran
                 WHERE LOWER(nama_lengkap) = LOWER(?) AND (hp_ortu = ? OR whatsapp = ?) LIMIT 1"
            );
            $stmtDup->execute([$data['nama_lengkap'], $data['hp_ortu'], $data['whatsapp']]);
            if ($dup = $stmtDup->fetch()) {
                $errors['_global'] = "Santri ini tampaknya sudah terdaftar (nomor {$dup['nomor_daftar']}). Periksa Data PSB sebelum menyimpan lagi.";
            }
        }
        if (!isset($errors['email']) && $data['email'] !== '') {
            $stmtEmail = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
            $stmtEmail->execute([$data['email']]);
            if ($stmtEmail->fetch()) {
                $errors['email'] = 'Email sudah terdaftar. Kosongkan email untuk memakai email otomatis dari nomor pendaftaran.';
            }
        }

        if (empty($errors)) {
            $nomorDaftar = generateNomorDaftar($pdo, $data['jenjang']);
            $emailFinal  = $data['email'] !== '' ? $data['email'] : strtolower($nomorDaftar) . '@wa-input.local';
            $passwordFinal = $data['password'];
            if ($passwordFinal === '') {
                $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789abcdefghjkmnpqrstuvwxyz';
                $passwordFinal = '';
                for ($i = 0; $i < 8; $i++) {
                    $passwordFinal .= $chars[random_int(0, strlen($chars) - 1)];
                }
            }
            $labelGelombang = '';
            foreach ($gelombangList as $g) {
                if ((int) $g['id'] === (int) $data['gelombang_id']) $labelGelombang = $g['label'];
            }

            $pdo->beginTransaction();
            try {
                $pdo->prepare(
                    "INSERT INTO users (name, email, password, role, is_active)
                     VALUES (?,?,?,'calon-santri',1)"
                )->execute([$data['nama_lengkap'], $emailFinal, password_hash($passwordFinal, PASSWORD_BCRYPT)]);
                $userId = (int) $pdo->lastInsertId();

                $catatan = trim('Input manual via WA oleh admin.' . ($data['catatan_admin'] !== '' ? ' ' . $data['catatan_admin'] : ''));

                // tahun_lulus: NULL bila kolom nullable (migrasi 026),
                // fallback tahun berjalan bila belum dimigrasi — pola sama dengan pages/psb.php.
                $tahunLulusNullable = true;
                try {
                    $colNull = $pdo->query(
                        "SELECT IS_NULLABLE FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pendaftaran' AND COLUMN_NAME = 'tahun_lulus'
                         LIMIT 1"
                    )->fetchColumn();
                    if ($colNull === 'NO') {
                        $tahunLulusNullable = false;
                    }
                } catch (Throwable $ignored) {
                    // Biarkan default true bila information_schema tidak terbaca.
                }

                $colsPendaftaran = "user_id, nomor_daftar, nama_lengkap, tempat_lahir, tanggal_lahir,
                     jenis_kelamin, jenjang, gelombang_id, whatsapp,
                     nama_ayah, nama_ibu, hp_ortu, pekerjaan_ortu, alamat,
                     asal_sekolah, kemampuan_quran, catatan_admin,
                     jalur, jalur_status, status";
                $valsPendaftaran = "?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'reguler', 'none', 'pending'";
                $paramsPendaftaran = [
                    $userId,
                    $nomorDaftar,
                    $data['nama_lengkap'],
                    $data['tempat_lahir'],
                    $data['tanggal_lahir'],
                    $data['jenis_kelamin'],
                    $data['jenjang'],
                    $data['gelombang_id'] > 0 ? (int) $data['gelombang_id'] : null,
                    $data['whatsapp'],
                    $data['nama_ayah'],
                    $data['nama_ibu'],
                    $data['hp_ortu'],
                    $data['pekerjaan_ortu'] ?: null,
                    $data['alamat'],
                    $data['asal_sekolah'],
                    $data['kemampuan_quran'],
                    $catatan,
                ];
                if (!$tahunLulusNullable) {
                    $colsPendaftaran .= ", tahun_lulus";
                    $valsPendaftaran .= ", ?";
                    $paramsPendaftaran[] = (int) date('Y');
                }
                $pdo->prepare("INSERT INTO pendaftaran ($colsPendaftaran) VALUES ($valsPendaftaran)")
                    ->execute($paramsPendaftaran);
                $pendaftaranId = (int) $pdo->lastInsertId();
                $pdo->commit();

                try {
                    snapshotPembiayaan($pdo, $pendaftaranId, $data['jenis_kelamin']);
                } catch (Throwable $e) {
                    error_log('Snapshot pembiayaan input WA gagal: ' . $e->getMessage());
                }

                kirimTelegram(
                    "Pendaftar baru (input WA admin): {$data['nama_lengkap']} ({$nomorDaftar})\n"
                    . 'Jenjang: ' . strtoupper($data['jenjang']) . ($labelGelombang ? " | Gelombang: {$labelGelombang}" : '') . "\n"
                    . "WA: {$data['whatsapp']} | Cek: " . BASE_URL . '/admin/psb',
                    $pdo
                );

                $_SESSION['input_wa_sukses'] = [
                    'nomor'     => $nomorDaftar,
                    'nama'      => $data['nama_lengkap'],
                    'email'     => $emailFinal,
                    'password'  => $passwordFinal,
                    'gelombang' => $labelGelombang,
                ];
                redirect('/admin/input-santri-baru');
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Input santri WA error: ' . $e->getMessage());
                $errors['_global'] = 'Gagal menyimpan. Silakan coba lagi.';
            }
        }
    }
}

$labelJenjang = ['smp' => 'SMP', 'sma' => 'SMA'];
$labelQuran = [
    'belum-bisa'   => 'Belum Bisa Membaca',
    'bisa-membaca' => 'Bisa Membaca',
    'tartil'       => 'Tartil',
    'hafal-juz-30' => 'Hafal Juz 30',
    'hafal-lebih'  => 'Hafal Lebih dari Juz 30',
];
// Penanda field yang belum terisi dari WA (wajib dilengkapi admin)
$belumDiisi = static function (string $field) use ($data, $mode): string {
    return ($mode === 'form' && ($data[$field] ?? '') === '')
        ? ' <span class="badge badge-pending">belum terisi dari WA</span>' : '';
};
$errHtml = static function (string $field) use ($errors): string {
    return isset($errors[$field])
        ? '<p style="color:#b3261e;font-size:12px;margin-top:4px;">' . e($errors[$field]) . '</p>' : '';
};

require_once __DIR__ . '/includes/header.php';
?>

<?php if (!empty($errors['_global'])): ?>
<div class="flash-message flash-error" role="alert" style="margin-bottom:16px;"><?= e($errors['_global']) ?></div>
<?php endif; ?>

<!-- ── BERHASIL ─────────────────────────────────────────────── -->
<?php if ($sukses): ?>
<?php
$pesanWa = "Assalamu'alaikum Warahmatullahi Wabarakatuh Ayah/Bunda,\n\n"
    . "Alhamdulillah, pendaftaran ananda *{$sukses['nama']}* telah kami terima.\n\n"
    . "Nomor Pendaftaran : {$sukses['nomor']}\n"
    . "Password awal portal: {$sukses['password']}\n\n"
    . "Silakan login ke Portal Santri di " . BASE_URL . "/login-santri menggunakan Nomor Pendaftaran dan password awal tersebut, "
    . "lalu lengkapi berkas wajib (KK, akta kelahiran, KTP orang tua, foto).\n\n"
    . "Terima kasih. — Panitia PSB Pondok Pesantren Ash-Shiddiq";
?>
<div class="admin-form-card" style="border:2px solid #0d7a4a;">
    <h3 class="admin-form-title">✅ Santri Tersimpan — <?= e($sukses['nama']) ?></h3>
    <p style="font-size:14px;line-height:1.7;margin-bottom:12px;">
        Nomor Pendaftaran: <strong><?= e($sukses['nomor']) ?></strong>
        <?php if (!empty($sukses['gelombang'])): ?>· Gelombang: <strong><?= e($sukses['gelombang']) ?></strong><?php endif; ?><br>
        Akun portal — login pakai Nomor Pendaftaran / email <strong><?= e($sukses['email']) ?></strong> dengan password awal:
        <strong style="font-size:16px;"><?= e($sukses['password']) ?></strong>
    </p>
    <p class="muted" style="margin-bottom:8px;">Salin pesan berikut ke WhatsApp orang tua (password hanya ditampilkan sekali di halaman ini):</p>
    <textarea id="pesanWa" class="form-control" rows="7" readonly><?= e($pesanWa) ?></textarea>
    <div class="form-actions">
        <button type="button" class="btn-sm btn-sm-primary" onclick="salinPesanWa()">Salin Pesan WA</button>
        <a href="<?= e(BASE_URL . '/admin/psb?cari=' . urlencode($sukses['nomor'])) ?>" class="btn-sm btn-sm-secondary" style="text-decoration:none;">Lihat di Data PSB</a>
    </div>
</div>
<script>
function salinPesanWa() {
    var t = document.getElementById('pesanWa');
    t.select();
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(t.value);
    } else {
        document.execCommand('copy');
    }
}
</script>
<?php endif; ?>

<!-- ── LANGKAH 1: PASTE TEKS WA ─────────────────────────────── -->
<div class="admin-form-card">
    <div class="admin-form-title">1. Tempel Formulir dari WhatsApp</div>
    <form method="post" class="admin-form">
        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
        <input type="hidden" name="act" value="parse">
        <div class="form-group">
            <textarea name="teks_wa" class="form-control" rows="9"
                      placeholder="*Formulir Pendaftaran :*&#10;Nama Anak : ...&#10;Tempat, Tanggal Lahir: ... / 19 Agustus 2014&#10;Asal Sekolah: ...&#10;Nama Ayah: ...&#10;Nama Ibu: ...&#10;Alamat: ...&#10;No HP: 08xxxxxxxxxx"><?= e($teksWa) ?></textarea>
            <p class="muted" style="margin-top:6px;">Label yang dikenali: Nama Anak, Tempat/Tanggal Lahir, Asal Sekolah, Nama Ayah, Nama Ibu, Alamat, No HP (WA). Format WA (tebal *) boleh ada atau tidak.</p>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn-sm btn-sm-primary">Urai &amp; Periksa →</button>
        </div>
    </form>
</div>

<!-- ── LANGKAH 2: FORM PRATINJAU ────────────────────────────── -->
<?php if ($mode === 'form'): ?>
<div class="admin-form-card">
    <div class="admin-form-title">2. Periksa &amp; Lengkapi, Lalu Simpan</div>
    <p class="muted" style="margin-bottom:16px;">Field bertanda <strong>belum terisi dari WA</strong> tidak ada di teks WhatsApp — lengkapi sebelum menyimpan. Status awal santri: <strong>pending</strong> (menunggu), seperti daftar mandiri.</p>
    <form method="post" class="admin-form">
        <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
        <input type="hidden" name="act" value="simpan">
        <input type="hidden" name="teks_wa" value="<?= e($teksWa) ?>">

        <h4 style="margin:8px 0 12px;">Data Calon Santri</h4>
        <div class="form-group">
            <label>Nama Lengkap <span style="color:#b3261e;">*</span><?= $belumDiisi('nama_lengkap') ?></label>
            <input type="text" name="nama_lengkap" class="form-control" required maxlength="100" value="<?= e((string) $data['nama_lengkap']) ?>">
            <?= $errHtml('nama_lengkap') ?>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label>Tempat Lahir <span style="color:#b3261e;">*</span><?= $belumDiisi('tempat_lahir') ?></label>
                <input type="text" name="tempat_lahir" class="form-control" required maxlength="100" value="<?= e((string) $data['tempat_lahir']) ?>">
                <?= $errHtml('tempat_lahir') ?>
            </div>
            <div class="form-group">
                <label>Tanggal Lahir <span style="color:#b3261e;">*</span><?= $belumDiisi('tanggal_lahir') ?></label>
                <input type="date" name="tanggal_lahir" class="form-control" required value="<?= e((string) $data['tanggal_lahir']) ?>">
                <?= $errHtml('tanggal_lahir') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label>Jenis Kelamin <span style="color:#b3261e;">*</span><?= $belumDiisi('jenis_kelamin') ?></label>
                <div>
                    <label style="font-weight:400;"><input type="radio" name="jenis_kelamin" value="L" <?= $data['jenis_kelamin'] === 'L' ? 'checked' : '' ?>> Laki-laki</label>
                    <label style="font-weight:400;margin-left:16px;"><input type="radio" name="jenis_kelamin" value="P" <?= $data['jenis_kelamin'] === 'P' ? 'checked' : '' ?>> Perempuan</label>
                </div>
                <?= $errHtml('jenis_kelamin') ?>
            </div>
            <div class="form-group">
                <label>Jenjang <span style="color:#b3261e;">*</span><?= $belumDiisi('jenjang') ?></label>
                <select name="jenjang" class="form-control" required>
                    <option value="">-- Pilih Jenjang --</option>
                    <?php foreach ($labelJenjang as $val => $lbl): ?>
                    <option value="<?= e($val) ?>" <?= $data['jenjang'] === $val ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $errHtml('jenjang') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label>Asal Sekolah <span style="color:#b3261e;">*</span><?= $belumDiisi('asal_sekolah') ?></label>
                <input type="text" name="asal_sekolah" class="form-control" required maxlength="150" value="<?= e((string) $data['asal_sekolah']) ?>">
                <?= $errHtml('asal_sekolah') ?>
            </div>
            <div class="form-group">
                <label>Kemampuan Membaca Al-Qur'an <span style="color:#b3261e;">*</span><?= $belumDiisi('kemampuan_quran') ?></label>
                <select name="kemampuan_quran" class="form-control" required>
                    <option value="">-- Pilih Kemampuan --</option>
                    <?php foreach ($labelQuran as $val => $lbl): ?>
                    <option value="<?= e($val) ?>" <?= $data['kemampuan_quran'] === $val ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $errHtml('kemampuan_quran') ?>
            </div>
        </div>
        <div class="form-group">
            <label>Gelombang <span style="color:#b3261e;">*</span></label>
            <?php if (!empty($gelombangList)): ?>
            <select name="gelombang_id" class="form-control" required>
                <option value="">-- Pilih Gelombang --</option>
                <?php foreach ($gelombangList as $g): ?>
                <option value="<?= (int) $g['id'] ?>" <?= (int) $data['gelombang_id'] === (int) $g['id'] ? 'selected' : '' ?>>
                    <?= e($g['label']) ?> (<?= e(formatTanggalId((string) $g['tanggal_buka'])) ?> – <?= e(formatTanggalId((string) $g['tanggal_tutup'])) ?>)
                </option>
                <?php endforeach; ?>
            </select>
            <?php else: ?>
            <p class="muted">Belum ada gelombang aktif di sistem — santri tersimpan tanpa gelombang. Atur di menu Gelombang bila perlu.</p>
            <?php endif; ?>
            <?= $errHtml('gelombang_id') ?>
        </div>

        <h4 style="margin:20px 0 12px;">Data Orang Tua</h4>
        <div class="form-row">
            <div class="form-group">
                <label>Nama Ayah <span style="color:#b3261e;">*</span><?= $belumDiisi('nama_ayah') ?></label>
                <input type="text" name="nama_ayah" class="form-control" required maxlength="100" value="<?= e((string) $data['nama_ayah']) ?>">
                <?= $errHtml('nama_ayah') ?>
            </div>
            <div class="form-group">
                <label>Nama Ibu <span style="color:#b3261e;">*</span><?= $belumDiisi('nama_ibu') ?></label>
                <input type="text" name="nama_ibu" class="form-control" required maxlength="100" value="<?= e((string) $data['nama_ibu']) ?>">
                <?= $errHtml('nama_ibu') ?>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label>No. HP Orang Tua <span style="color:#b3261e;">*</span><?= $belumDiisi('hp_ortu') ?></label>
                <input type="tel" name="hp_ortu" class="form-control" required maxlength="20" value="<?= e((string) $data['hp_ortu']) ?>">
                <?= $errHtml('hp_ortu') ?>
            </div>
            <div class="form-group">
                <label>Nomor WhatsApp <span style="color:#b3261e;">*</span><?= $belumDiisi('whatsapp') ?></label>
                <input type="tel" name="whatsapp" class="form-control" required maxlength="20" value="<?= e((string) $data['whatsapp']) ?>">
                <p class="muted" style="margin-top:4px;">Otomatis sama dengan No. HP di WA — pisahkan bila WA santri/ortu berbeda.</p>
                <?= $errHtml('whatsapp') ?>
            </div>
        </div>
        <div class="form-group">
            <label>Pekerjaan Orang Tua</label>
            <input type="text" name="pekerjaan_ortu" class="form-control" maxlength="100" value="<?= e((string) $data['pekerjaan_ortu']) ?>">
        </div>
        <div class="form-group">
            <label>Alamat Lengkap <span style="color:#b3261e;">*</span><?= $belumDiisi('alamat') ?></label>
            <textarea name="alamat" class="form-control" rows="3" required><?= e((string) $data['alamat']) ?></textarea>
            <?= $errHtml('alamat') ?>
        </div>

        <h4 style="margin:20px 0 12px;">Akun Portal Santri</h4>
        <p class="muted" style="margin-bottom:12px;">Boleh dikosongkan: email dibuat otomatis dari nomor pendaftaran dan password awal dibuat acak — keduanya ditampilkan setelah simpan untuk diteruskan ke orang tua via WA.</p>
        <div class="form-row">
            <div class="form-group">
                <label>Email Portal</label>
                <input type="email" name="email" class="form-control" maxlength="150" value="<?= e((string) $data['email']) ?>" placeholder="Kosongkan jika tidak ada">
                <?= $errHtml('email') ?>
            </div>
            <div class="form-group">
                <label>Password Portal</label>
                <input type="text" name="password" class="form-control" maxlength="100" value="<?= e((string) $data['password']) ?>" placeholder="Kosongkan untuk dibuatkan otomatis" autocomplete="off">
                <?= $errHtml('password') ?>
            </div>
        </div>

        <div class="form-group">
            <label>Catatan Admin (opsional)</label>
            <textarea name="catatan_admin" class="form-control" rows="2" placeholder="Tercatat di Data PSB, mis. daftar via WA panitia, belum ada email"><?= e((string) $data['catatan_admin']) ?></textarea>
        </div>

        <div class="form-actions">
            <a href="<?= e(BASE_URL . '/admin/input-santri-baru') ?>" class="btn-sm btn-sm-secondary" style="text-decoration:none;">Batal</a>
            <button type="submit" class="btn-sm btn-sm-primary">Simpan Santri Baru</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
