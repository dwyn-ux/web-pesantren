<?php
require_once __DIR__ . '/bootstrap.php';
requireAdmin();

$pdo = getDB();
backfillNomorDaftar9Digit($pdo);
$adminJalur = getJalurPotonganAdmin($pdo);

// ── Proses update status & terima santri ──────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    validateCsrf();

    $terimaSantri = function (int $id, ?string $catatan = null, bool $updateCatatan = false) use ($pdo): void {
        $q = $pdo->prepare('SELECT jalur, jalur_status FROM pendaftaran WHERE id = ?');
        $q->execute([$id]);
        $row = $q->fetch();
        if (!$row) {
            setFlash('error', 'Data pendaftar tidak ditemukan.');
            return;
        }
        if (in_array($row['jalur'], jalurPerluVerifikasi(), true) && $row['jalur_status'] !== 'disetujui') {
            setFlash('error', 'Jalur ' . (jalurPendaftaran()[$row['jalur']] ?? $row['jalur']) . ' harus disetujui atau ditolak dulu di menu Detail / Verifikasi Berkas.');
            return;
        }
        applyTarifToSnapshot($pdo, $id);
        if ($updateCatatan) {
            $pdo->prepare("UPDATE pendaftaran SET status = 'diterima', catatan_admin = ? WHERE id = ?")
                ->execute([$catatan ?: null, $id]);
        } else {
            $pdo->prepare("UPDATE pendaftaran SET status = 'diterima' WHERE id = ?")
                ->execute([$id]);
        }
        setFlash('success', 'Santri diterima dan tagihan pendaftaran sudah dibuat.');
        kirimTelegram('DITERIMA: ' . telegramInfoPendaftar($pdo, $id), $pdo);
    };

    if ($_POST['action'] === 'terima_santri') {
        $id = sanitizeInt($_POST['id'] ?? 0);
        if ($id > 0) $terimaSantri($id);
    } elseif ($_POST['action'] === 'update_status') {
        $id     = sanitizeInt($_POST['id'] ?? 0);
        $status = sanitizeString($_POST['status'] ?? '');
        $catatan= sanitizeString($_POST['catatan'] ?? '');

        $validStatus = ['pending', 'menunggu-verifikasi', 'tes-selesai', 'diterima', 'ditolak', 'daftar-ulang'];
        if ($id > 0 && in_array($status, $validStatus, true)) {
            if ($status === 'diterima') {
                $terimaSantri($id, $catatan, true);
            } else {
                $pdo->prepare(
                    "UPDATE pendaftaran SET status = ?, catatan_admin = ? WHERE id = ?"
                )->execute([$status, $catatan ?: null, $id]);
                setFlash('success', 'Status pendaftaran berhasil diperbarui.');
                kirimTelegram('Status → ' . strtoupper($status) . ': ' . telegramInfoPendaftar($pdo, $id), $pdo);
            }
        }
    } elseif ($_POST['action'] === 'verifikasi_jalur') {
        $id        = sanitizeInt($_POST['id'] ?? 0);
        $keputusan = sanitizeString($_POST['keputusan'] ?? '');
        $potongan  = $_POST['potongan'] !== '' && $_POST['potongan'] !== null ? sanitizeFloat($_POST['potongan']) : null;
        if ($id > 0) {
            $res = jalurTerapkanKeputusan($pdo, $id, $keputusan, $potongan);
            setFlash($res['ok'] ? 'success' : 'error', $res['pesan']);
            if ($res['ok']) {
                kirimTelegram(
                    'Jalur ' . strtoupper($keputusan) . ($potongan !== null ? " ({$potongan}%)" : '')
                    . ': ' . telegramInfoPendaftar($pdo, $id),
                    $pdo
                );
            }
        }
    } elseif ($_POST['action'] === 'issue_portal') {
        $id          = sanitizeInt($_POST['id'] ?? 0);
        $nomorInduk  = strtoupper(sanitizeString($_POST['nomor_induk'] ?? ''));
        $password    = $_POST['portal_password'] ?? '';
        $konfirmasi  = $_POST['portal_password_confirm'] ?? '';

        if ($id <= 0 || !preg_match('/^[A-Z0-9.\/-]{4,40}$/', $nomorInduk)) {
            setFlash('error', 'Nomor induk tidak valid.');
        } elseif ($password !== '' && $password !== $konfirmasi) {
            setFlash('error', 'Konfirmasi password tidak cocok.');
        } elseif ($password !== '' && strlen($password) < 8) {
            setFlash('error', 'Password baru minimal 8 karakter.');
        } else {
            $hash = $password !== '' ? password_hash($password, PASSWORD_BCRYPT) : null;
            // ponytail: sesi login lama tidak di-revoke karena tabel users belum
            // punya kolom token/sesi. Tambahkan password_changed_at + cek di
            // isLoggedIn() hanya kalau ada indikasi akun dibajak.
            $pdo->beginTransaction();
            try {
                if ($hash !== null) {
                    $q = $pdo->prepare("SELECT user_id FROM pendaftaran WHERE id = ?");
                    $q->execute([$id]);
                    $userId = (int) $q->fetchColumn();
                    if ($userId <= 0) throw new PDOException('pendaftaran tanpa user');
                    $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $userId]);
                }
                $pdo->prepare(
                    "UPDATE pendaftaran SET nomor_induk = ?, portal_password = COALESCE(?, portal_password), status = 'diterima' WHERE id = ?"
                )->execute([$nomorInduk, $hash, $id]);
                $pdo->commit();
                setFlash('success', $hash !== null
                    ? 'Nomor induk dan password portal berhasil diperbarui.'
                    : 'Nomor induk berhasil disimpan.');
                if ($hash !== null) {
                    kirimTelegram('Password portal direset: ' . telegramInfoPendaftar($pdo, $id), $pdo);
                }
            } catch (PDOException $e) {
                $pdo->rollBack();
                setFlash('error', 'Gagal menyimpan. Nomor induk mungkin sudah digunakan atau akun tidak ditemukan.');
            }
        }
    } elseif ($_POST['action'] === 'update_payment') {
        $itemId=sanitizeInt($_POST['item_id']??0);$payment=sanitizeString($_POST['status_pembayaran']??'');
        if($itemId>0&&in_array($payment,['belum','menunggu','lunas','ditolak'],true)){
            $pdo->prepare('UPDATE pembiayaan SET status=? WHERE id=?')->execute([$payment,$itemId]);
            $pdo->prepare("UPDATE berkas_santri SET status=CASE WHEN ?='lunas' THEN 'verified' WHEN ?='ditolak' THEN 'rejected' ELSE status END WHERE pembiayaan_id=? AND jenis='bukti-bayar'")->execute([$payment,$payment,$itemId]);
            setFlash('success','Status pembiayaan diperbarui.');
            $q = $pdo->prepare('SELECT pendaftaran_id, nama, nominal FROM pembiayaan WHERE id=?');
            $q->execute([$itemId]);
            if ($r = $q->fetch()) {
                kirimTelegram(
                    'Tagihan ' . strtoupper($payment) . ' (' . $r['nama'] . ' Rp ' . number_format((float) $r['nominal'], 0, ',', '.') . ')'
                    . ': ' . telegramInfoPendaftar($pdo, (int) $r['pendaftaran_id']),
                    $pdo
                );
            }
        }
    } elseif ($_POST['action'] === 'wa_log') {
        // Jejak klik follow-up WA (fetch dari dropdown Follow Up, tanpa reload halaman)
        $idWa = sanitizeInt($_POST['id'] ?? 0);
        if ($idWa > 0) {
            try {
                $pdo->prepare(
                    "INSERT INTO notif_log (pendaftaran_id, kanal, nomor, isi, status, oleh)
                     VALUES (?, 'wa', ?, ?, 'klik-kirim', ?)"
                )->execute([
                    $idWa,
                    preg_replace('/\D/', '', sanitizeString($_POST['nomor'] ?? '')),
                    sanitizeString($_POST['isi'] ?? ''),
                    $_SESSION['user_id'] ?? null,
                ]);
            } catch (PDOException $e) {
                error_log('WA log gagal: ' . $e->getMessage());
            }
        }
        http_response_code(204);
        exit;
    }
    redirect('/admin/psb');
}

// ── Filter & pagination ───────────────────────────────────────
$halaman    = max(1, sanitizeInt($_GET['halaman'] ?? 1));
$perHalaman = 20;
$offset     = paginationOffset($halaman, $perHalaman);
$filterStat = sanitizeString($_GET['status'] ?? '');
$cari       = sanitizeString($_GET['cari'] ?? '');
$filterJenjang = strtolower(sanitizeString($_GET['jenjang'] ?? ''));
$filterJk      = strtoupper(sanitizeString($_GET['jenis_kelamin'] ?? ''));

$validStatus = ['pending', 'menunggu-verifikasi', 'tes-selesai', 'diterima', 'ditolak', 'daftar-ulang'];
if ($filterStat && !in_array($filterStat, $validStatus, true)) {
    $filterStat = '';
}
if (!in_array($filterJenjang, ['smp', 'sma'], true)) {
    $filterJenjang = '';
}
if (!in_array($filterJk, ['L', 'P'], true)) {
    $filterJk = '';
}

$where  = "WHERE 1=1";
$params = [];
if ($filterStat) {
    $where    .= " AND p.status = ?";
    $params[]  = $filterStat;
}
if ($cari) {
    $where    .= " AND (p.nama_lengkap LIKE ? OR p.nomor_daftar LIKE ? OR p.whatsapp LIKE ?)";
    $kw        = '%' . $cari . '%';
    $params[] = $kw; $params[] = $kw; $params[] = $kw;
}
if ($filterJenjang) {
    $where    .= " AND p.jenjang = ?";
    $params[]  = $filterJenjang;
}
if ($filterJk) {
    $where    .= " AND p.jenis_kelamin = ?";
    $params[]  = $filterJk;
}

$exportFmt = sanitizeString($_GET['export'] ?? '');
if (in_array($exportFmt, ['excel', 'pdf'], true)) {
    require __DIR__ . '/includes/psb-export.php';
    exit;
}

$stmtCount = $pdo->prepare("SELECT COUNT(*) FROM pendaftaran p $where");
$stmtCount->execute($params);
$total = (int) $stmtCount->fetchColumn();
$totalHalaman = (int) ceil($total / $perHalaman);

$stmtData = $pdo->prepare(
    "SELECT p.* FROM pendaftaran p $where
     ORDER BY FIELD(p.status, 'menunggu-verifikasi', 'tes-selesai', 'pending', 'diterima', 'daftar-ulang', 'ditolak'), p.created_at DESC
     LIMIT $perHalaman OFFSET $offset"
);
$stmtData->execute($params);
$pendaftaran = $stmtData->fetchAll();

$adminTitle = 'Data Pendaftar PSB';
$adminPage  = 'admin/psb';

$labelJenjang = [
    'smp'              => 'SMP',
    'sma'              => 'SMA',
];
$labelJk = ['L' => 'Laki-laki', 'P' => 'Perempuan'];
$labelStatus = [];
foreach ($validStatus as $stKey) {
    $labelStatus[$stKey] = statusLabel($stKey);
}
$optsJalur = jalurDetailOptions();
// Format persen aman: "20.00" → "20", "27.50" → "27.5"
$formatPersen = function ($nilai): string {
    $s = (string) $nilai;
    return strpos($s, '.') !== false ? rtrim(rtrim($s, '0'), '.') : $s;
};

require_once __DIR__ . '/includes/header.php';
?>

<!-- Filter & search -->
<div class="admin-table-wrap psb-wrap">
    <?php
    $expQ = ($filterStat ? '&status=' . urlencode($filterStat) : '')
        . ($cari ? '&cari=' . urlencode($cari) : '')
        . ($filterJenjang ? '&jenjang=' . urlencode($filterJenjang) : '')
        . ($filterJk ? '&jenis_kelamin=' . urlencode($filterJk) : '');
    ?>
    <div class="psb-head">
        <div class="psb-title">
            <h2>Data Pendaftar</h2>
            <span class="psb-count"><?= $total ?> data</span>
        </div>
        <div class="psb-export">
            <a href="<?= e(BASE_URL . '/admin/input-santri-baru') ?>" class="btn-sm btn-sm-primary">+ Input dari WA</a>
            <a href="<?= e(BASE_URL . '/admin/psb?export=excel' . $expQ) ?>" class="btn-sm btn-sm-secondary">Export Excel</a>
            <a href="<?= e(BASE_URL . '/admin/psb?export=pdf' . $expQ) ?>" class="btn-sm btn-sm-secondary">Export PDF</a>
        </div>
    </div>
    <div class="table-head psb-filters">
        <form method="GET" action="<?= e(BASE_URL . '/admin/psb') ?>" class="filter-toolbar psb-filter-form">
            <input type="search" name="cari" class="psb-search" aria-label="Cari pendaftar" placeholder="Cari nama, nomor daftar, atau WA..."
                   value="<?= e($cari) ?>" maxlength="100">
            <select name="status" onchange="this.form.submit()" aria-label="Filter status">
                <option value="">Semua Status</option>
                <?php foreach ($labelStatus as $val => $lbl): ?>
                <option value="<?= e($val) ?>" <?= $filterStat === $val ? 'selected' : '' ?>>
                    <?= e($lbl) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <select name="jenjang" onchange="this.form.submit()" aria-label="Filter jenjang">
                <option value="">Semua Jenjang</option>
                <?php foreach ($labelJenjang as $val => $lbl): ?>
                <option value="<?= e($val) ?>" <?= $filterJenjang === $val ? 'selected' : '' ?>>
                    <?= e($lbl) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <select name="jenis_kelamin" onchange="this.form.submit()" aria-label="Filter jenis kelamin">
                <option value="">Semua Jenis Kelamin</option>
                <?php foreach ($labelJk as $val => $lbl): ?>
                <option value="<?= e($val) ?>" <?= $filterJk === $val ? 'selected' : '' ?>>
                    <?= e($lbl) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn-sm btn-sm-primary psb-filter-btn">Cari</button>
            <?php if ($cari || $filterStat || $filterJenjang || $filterJk): ?>
            <a href="<?= e(BASE_URL . '/admin/psb') ?>" class="btn-sm btn-sm-secondary psb-filter-btn">Reset</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="psb-scroll">
    <table class="admin-table psb-table">
        <thead>
            <tr>
                <th>Nama Calon Santri</th>
                <th>Jenjang</th>
                <th>Jalur</th>
                <th>Kontak WA</th>
                <th>Status</th>
                <th>Aksi</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($pendaftaran)): ?>
            <tr><td colspan="6" class="table-empty">
                <strong>Tidak ada pendaftar yang cocok.</strong><br>
                <span class="muted">Ubah kata kunci atau filter, lalu tekan Cari.</span>
                <?php if ($cari || $filterStat || $filterJenjang || $filterJk): ?><br>
                <a href="<?= e(BASE_URL . '/admin/psb') ?>" class="btn-sm btn-sm-secondary" style="margin-top:10px;">Reset filter</a>
                <?php endif; ?>
            </td></tr>
            <?php else: ?>
            <?php foreach ($pendaftaran as $p): ?>
            <?php $fuOptions = waFollowupOptions($pdo, $p); ?>
            <tr class="psb-row">
                <td class="psb-name-cell">
                    <div class="psb-name"><?= e($p['nama_lengkap']) ?></div>
                    <div class="psb-sub"><span class="psb-nomor"><?= e($p['nomor_daftar']) ?></span></div>
                    <div class="psb-sub muted"><?= e($p['tempat_lahir']) ?>, <?= $p['tanggal_lahir'] ? e(formatTanggal($p['tanggal_lahir'])) : '-' ?></div>
                </td>
                <td class="psb-jenjang-cell">
                    <span class="psb-jenjang"><?= e($labelJenjang[strtolower((string) ($p['jenjang'] ?? ''))] ?? strtoupper((string) ($p['jenjang'] ?? '-'))) ?></span>
                    <div class="psb-sub muted"><?= e($labelJk[$p['jenis_kelamin']] ?? $p['jenis_kelamin']) ?></div>
                </td>
                <td>
                    <?php if (($p['jalur'] ?? 'reguler') !== 'reguler'): ?>
                    <span class="badge badge-pending">
                        <?= e(jalurPendaftaran()[$p['jalur']] ?? $p['jalur']) ?>
                    </span>
                    <?php if (in_array($p['jalur'], jalurPerluVerifikasi(), true) && $p['jalur_status'] !== 'none'): ?>
                    <div class="psb-sub muted">
                        <?= e(jalurStatusLabel($p['jalur_status'])) ?><?= $p['jalur_status'] === 'disetujui' && $p['jalur_potongan'] !== null ? ' (' . e($formatPersen($p['jalur_potongan'])) . '%)' : '' ?>
                    </div>
                    <?php endif; ?>
                    <?php else: ?>
                    <span class="muted">Reguler</span>
                    <?php endif; ?>
                </td>
                <td class="psb-wa-cell">
                    <a class="psb-wa-number" href="https://wa.me/<?= e(preg_replace('/^0/', '62', preg_replace('/\D/', '', $p['whatsapp']))) ?>"
                       target="_blank" rel="noopener noreferrer">
                        <?= e($p['whatsapp'] ?: '-') ?>
                    </a>
                    <select class="fu-select psb-fu" aria-label="Follow up WA <?= e($p['nama_lengkap']) ?>"
                            data-id="<?= (int) $p['id'] ?>"
                            data-nomor="<?= e($p['whatsapp'] ?: ($p['hp_ortu'] ?? '')) ?>"
                            onchange="followUpWa(this)">
                        <option value="">Follow Up WA</option>
                        <?php foreach ($fuOptions as $fu): ?>
                        <option value="<?= e($fu['url']) ?>" data-pesan="<?= e($fu['pesan']) ?>"><?= e($fu['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <td class="psb-status-cell">
                    <span class="badge badge-<?= e($p['status']) ?>">
                        <?= e($labelStatus[$p['status']] ?? $p['status']) ?>
                    </span>
                    <div class="psb-sub muted"><?= e(formatTanggal($p['created_at'])) ?></div>
                </td>
                <td class="psb-aksi-cell">
                    <div class="psb-aksi">
                        <?php if (in_array($p['status'], ['pending', 'menunggu-verifikasi', 'tes-selesai'], true)): ?>
                        <form method="post" action="<?= e(BASE_URL . '/admin/psb') ?>" class="psb-aksi-form"
                              data-confirm="Terima santri <?= e($p['nama_lengkap']) ?> dan buat tagihan pendaftaran?">
                            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
                            <input type="hidden" name="action" value="terima_santri">
                            <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                            <button type="submit" class="btn-sm btn-sm-primary">Terima</button>
                        </form>
                        <?php endif; ?>
                        <button type="button" class="btn-sm btn-sm-warning"
                                data-psb-id="<?= (int) $p['id'] ?>"
                                data-psb-nama="<?= e($p['nama_lengkap']) ?>"
                                data-psb-status="<?= e($p['status']) ?>"
                                data-psb-catatan="<?= e($p['catatan_admin'] ?? '') ?>"
                                onclick="openPsbModalFromBtn(this)">
                            Ubah Status
                        </button>
                        <a href="<?= e(BASE_URL . '/kartu-santri?id=' . (int) $p['id']) ?>" target="_blank" rel="noopener"
                           class="btn-sm btn-sm-secondary">Kartu Santri</a>
                        <button type="button" class="btn-sm btn-sm-secondary" aria-expanded="false" aria-controls="detail-<?= (int) $p['id'] ?>"
                                onclick="openPsbDetail(<?= (int) $p['id'] ?>, this)">
                            Detail
                        </button>
                    </div>
                </td>
            </tr>
            <!-- Detail row (hidden) -->
            <tr id="detail-<?= $p['id'] ?>" class="psb-detail-row" hidden>
                <td colspan="6">
                    <div class="detail-grid">
                        <div>
                            <strong>Orang Tua</strong><br>
                            Ayah: <?= e($p['nama_ayah']) ?><br>
                            Ibu: <?= e($p['nama_ibu']) ?><br>
                            HP: <?= e($p['hp_ortu']) ?><br>
                            Pekerjaan: <?= e($p['pekerjaan_ortu'] ?? '-') ?>
                        </div>
                        <div>
                            <strong>Akademik</strong><br>
                            Asal: <?= e($p['asal_sekolah']) ?><br>
                            Lulus: <?= e($p['tahun_lulus'] ?: '-') ?><br>
                            Kemampuan Qur'an: <?= e(str_replace('-', ' ', $p['kemampuan_quran'])) ?><br>
                            Hafalan: <?= e($p['jumlah_hafalan'] ?? '-') ?>
                            <?php if (!empty($p['tinggi_badan']) || !empty($p['berat_badan'])): ?><br>
                            Seragam: <?= !empty($p['tinggi_badan']) ? e((float)$p['tinggi_badan']) . ' cm' : '-' ?> / <?= !empty($p['berat_badan']) ? e((float)$p['berat_badan']) . ' kg' : '-' ?>
                            <?php endif; ?>
                            <br><br><strong>Jalur:</strong> <?= e(jalurPendaftaran()[$p['jalur']] ?? $p['jalur']) ?><?= $p['jalur_detail'] ? ' — ' . e($optsJalur[$p['jalur']][$p['jalur_detail']]['label'] ?? $p['jalur_detail']) : '' ?>
                            <?php if (in_array($p['jalur'], jalurPerluVerifikasi(), true) && $p['jalur_status'] === 'pending'): ?>
                            <form method="post" class="filter-toolbar">
                                <input type="hidden" name="csrf_token" value="<?=generateCsrfToken()?>">
                                <input type="hidden" name="action" value="verifikasi_jalur">
                                <input type="hidden" name="id" value="<?=$p['id']?>">
                                <?php
                                $minP = $p['jalur'] === 'alumni-sdmua' ? 25 : 20;
                                $maxP = $p['jalur'] === 'alumni-sdmua' ? 50 : 60;
                                $defP = ($adminJalur[$p['jalur']]['potongan'] ?? null);
                                ?>
                                <input type="number" class="form-control" name="potongan" min="<?= $minP ?>" max="<?= $maxP ?>" step="0.5"
                                       placeholder="<?= $defP !== null ? e($formatPersen($defP)) : 'Potongan %' ?>"
                                       <?= $defP !== null ? ' value="' . e($formatPersen($defP)) . '"' : '' ?>
                                       required>
                                <button name="keputusan" value="disetujui" class="btn-sm btn-sm-primary">Setujui</button>
                                <button name="keputusan" value="ditolak" class="btn-sm btn-sm-secondary">Tolak</button>
                            </form>
                            <span class="muted">
                                <?= $p['jalur'] === 'alumni-sdmua' ? 'Alumni' : 'Dhuafa' ?> <?= $p['jalur'] === 'alumni-sdmua' ? '25–50%' : '20–60%' ?>.
                                <?php if ($defP !== null): ?>Default global: <?= e($formatPersen($defP)) ?>% (bisa diganti).<?php endif; ?>
                                Berkas syarat: <?= e(implode(', ', array_map(fn($j) => berkasLabel($j), jalurBerkasUntuk($p['jalur'])))) ?>.
                            </span>
                            <?php elseif (in_array($p['jalur'], jalurPerluVerifikasi(), true) && $p['jalur_status'] === 'disetujui'): ?>
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?=generateCsrfToken()?>">
                                <input type="hidden" name="action" value="verifikasi_jalur">
                                <input type="hidden" name="id" value="<?=$p['id']?>">
                                <input type="hidden" name="keputusan" value="ditolak">
                                <button class="btn-sm btn-sm-secondary">Batalkan persetujuan (kembali reguler)</button>
                            </form>
                            <?php elseif (($p['jalur'] ?? 'reguler') !== 'reguler'): ?>
                            <span class="muted">Potongan otomatis sesuai juknis.</span>
                            <form method="post" style="display:inline-block;margin-top:4px;">
                                <input type="hidden" name="csrf_token" value="<?=generateCsrfToken()?>">
                                <input type="hidden" name="action" value="verifikasi_jalur">
                                <input type="hidden" name="id" value="<?=$p['id']?>">
                                <input type="hidden" name="keputusan" value="ditolak">
                                <button class="btn-sm btn-sm-secondary" onclick="return confirm('Kembalikan santri ini ke jalur Reguler (hapus potongan)?')">Batalkan jalur (kembali reguler)</button>
                            </form>
                            <?php endif; ?>
                            <br><br><strong>Pembiayaan:</strong><br>
                            <?php syncPembiayaan($pdo,(int)$p['id'],$p['jenis_kelamin']);
                            $bi=$pdo->prepare('SELECT * FROM pembiayaan WHERE pendaftaran_id=? ORDER BY urutan,id');$bi->execute([$p['id']]);$biayaP=$bi->fetchAll(); ?>
                            <table class="admin-table">
                                <thead><tr><th>Item</th><th>Nominal</th><th>Status</th><th></th></tr></thead>
                                <tbody>
                                <?php foreach($biayaP as $biaya): ?>
                                <tr>
                                    <td><?=e(pembiayaanLabel($biaya['jenis']))?><?=$biaya['nama']?'<br><em>'.e($biaya['nama']).'</em>':''?><?=$biaya['dipilih']?'<br><span class="badge badge-diterima">dipilih</span>':''?></td>
                                    <td>
                                        <?php if($biaya['gratis']):?>GRATIS
                                        <?php else:?><?=($biaya['harga_diskon']!==null && (float)$biaya['harga_diskon']<(float)$biaya['harga_asli'])?'<s>'.formatRupiah((float)$biaya['harga_asli']).'</s> ':''?><?=formatRupiah((float)$biaya['nominal'])?>
                                        <?php endif;?>
                                    </td>
                                    <td>
                                        <span class="badge badge-<?=$biaya['status']==='lunas'||$biaya['status']==='gratis'?'diterima':($biaya['status']==='menunggu'?'pending':'ditolak')?>"><?=e(pembiayaanStatusLabel($biaya['status']))?></span>
                                        <?=$biaya['kesanggupan']?'<br><span class="muted">disanggupi</span>':''?>
                                    </td>
                                    <td>
                                        <?php if($biaya['gratis']):?>
                                        <span class="muted">otomatis</span>
                                        <?php else:?>
                                        <form method="post" class="filter-toolbar">
                                            <input type="hidden" name="csrf_token" value="<?=generateCsrfToken()?>">
                                            <input type="hidden" name="action" value="update_payment">
                                            <input type="hidden" name="item_id" value="<?=$biaya['id']?>">
                                            <select name="status_pembayaran">
                                                <option value="belum" <?=($biaya['status']??'belum')==='belum'?'selected':''?>>Belum</option>
                                                <option value="menunggu" <?=($biaya['status']??'')==='menunggu'?'selected':''?>>Menunggu</option>
                                                <option value="lunas" <?=($biaya['status']??'')==='lunas'?'selected':''?>>Lunas</option>
                                                <option value="ditolak" <?=($biaya['status']??'')==='ditolak'?'selected':''?>>Ditolak</option>
                                            </select>
                                            <button class="btn-sm btn-sm-primary">Simpan</button>
                                        </form>
                                        <?php endif;?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <?php if(!empty($p['kesanggupan_at'])): ?>
                            <br><strong>Kesanggupan:</strong> tanda tangan <a href="<?=BASE_URL?>/api/signature.php?id=<?=$p['id']?>" target="_blank" rel="noopener">lihat</a> · <?=e($p['kesanggupan_at'])?>
                            <?php endif; ?>
                            <br><a href="<?=BASE_URL?>/kartu-santri?id=<?=$p['id']?>&download=pdf" style="text-decoration:none;margin-right:6px;" class="btn-sm btn-sm-primary">Download Kartu Santri (PDF)</a><a href="<?=BASE_URL?>/surat-kesanggupan?id=<?=$p['id']?>" target="_blank" rel="noopener" style="text-decoration:none;" class="btn-sm btn-sm-secondary">Download Ringkasan</a>
                            <?php $bf=$pdo->prepare('SELECT id,jenis,nama_asli,status FROM berkas_santri WHERE pendaftaran_id=? ORDER BY created_at DESC');$bf->execute([$p['id']]);$berkasP=$bf->fetchAll(); ?>
                            <br><br><strong>Berkas Masuk (<?=count($berkasP)?>):</strong><br>
                            <?php foreach($berkasP as $file): ?><a target="_blank" href="<?=BASE_URL?>/admin/berkas-lihat?id=<?=$file['id']?>"><?=e(ucwords(str_replace('-',' ',$file['jenis'])))?> — <?=e($file['nama_asli'])?></a> (<?=e($file['status'])?>)<br><?php endforeach; ?>
                        </div>
                        <div>
                            <strong>Alamat</strong><br>
                            <?= e($p['alamat']) ?><br>
                            <?php if ($p['motivasi']): ?>
                            <br><strong>Motivasi:</strong><br>
                            <span class="muted"><?= e($p['motivasi']) ?></span>
                            <?php endif; ?>
                            <?php if ($p['catatan_admin']): ?>
                            <br><strong>Catatan Admin:</strong><br>
                            <?= e($p['catatan_admin']) ?>
                            <?php endif; ?>
                            <br><br><strong>Portal Santri</strong><br>
                            <?php if(!empty($p['nomor_induk'])):?><span class="badge badge-diterima">Aktif: <?=e($p['nomor_induk'])?></span><?php endif;?>
                            <form method="post" class="admin-form"><input type="hidden" name="csrf_token" value="<?=generateCsrfToken()?>"><input type="hidden" name="action" value="issue_portal"><input type="hidden" name="id" value="<?=$p['id']?>"><input class="form-control" name="nomor_induk" placeholder="Nomor induk" value="<?=e($p['nomor_induk']??'')?>" required><input class="form-control" type="password" name="portal_password" placeholder="Password baru (kosongkan jika tidak diubah)" autocomplete="new-password"><input class="form-control" type="password" name="portal_password_confirm" placeholder="Ulangi password baru" autocomplete="new-password"><button class="btn-sm btn-sm-primary">Simpan Nomor Induk</button></form>
                        </div>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
    </div>

    <!-- Pagination -->
    <?php if ($totalHalaman > 1): ?>
    <?php $filterQs = ($filterStat ? '&status=' . urlencode($filterStat) : '')
        . ($cari ? '&cari=' . urlencode($cari) : '')
        . ($filterJenjang ? '&jenjang=' . urlencode($filterJenjang) : '')
        . ($filterJk ? '&jenis_kelamin=' . urlencode($filterJk) : ''); ?>
    <div class="admin-pagination">
        <span>Halaman <?= $halaman ?> dari <?= $totalHalaman ?> (<?= $total ?> data)</span>
        <ul>
            <?php if ($halaman > 1): ?>
            <li><a href="?halaman=<?= $halaman - 1 ?><?= $filterQs ?>">&laquo;</a></li>
            <?php endif; ?>
            <?php for ($p = max(1, $halaman - 2); $p <= min($totalHalaman, $halaman + 2); $p++): ?>
            <li>
                <?php if ($p === $halaman): ?>
                <span aria-current="page"><?= $p ?></span>
                <?php else: ?>
                <a href="?halaman=<?= $p ?><?= $filterQs ?>"><?= $p ?></a>
                <?php endif; ?>
            </li>
            <?php endfor; ?>
            <?php if ($halaman < $totalHalaman): ?>
            <li><a href="?halaman=<?= $halaman + 1 ?><?= $filterQs ?>">&raquo;</a></li>
            <?php endif; ?>
        </ul>
    </div>
    <?php endif; ?>
</div>

<!-- ── MODAL UPDATE STATUS ──────────────────────────────────── -->
<div id="psbModal" style="position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:999;align-items:center;justify-content:center;padding:20px;" hidden>
    <div class="admin-form-card" style="width:100%;max-width:440px;margin-bottom:0;">
        <h3 class="admin-form-title">
            Update Status — <span id="modalNama"></span>
        </h3>
        <form method="POST" action="<?= e(BASE_URL . '/admin/psb') ?>" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= generateCsrfToken() ?>">
            <input type="hidden" name="action" value="update_status">
            <input type="hidden" name="id" id="modalId">

            <div class="form-group">
                <label>Status</label>
                <select name="status" id="modalStatus" class="form-control">
                    <?php foreach ($labelStatus as $val => $lbl): ?>
                    <option value="<?= e($val) ?>"><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Catatan (opsional)</label>
                <textarea name="catatan" id="modalCatatan" rows="3" class="form-control"></textarea>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn-sm btn-sm-primary">Simpan</button>
                <button type="button" class="btn-sm btn-sm-secondary" onclick="closePsbModal()">Batal</button>
            </div>
        </form>
    </div>
</div>

<script>
function openPsbModalFromBtn(btn) {
    document.getElementById('modalId').value = btn.dataset.psbId || '';
    document.getElementById('modalNama').textContent = btn.dataset.psbNama || '';
    document.getElementById('modalStatus').value = btn.dataset.psbStatus || 'pending';
    document.getElementById('modalCatatan').value = btn.dataset.psbCatatan || '';
    var modal = document.getElementById('psbModal');
    modal.removeAttribute('hidden');
    modal.style.display = 'flex';
}
function closePsbModal() {
    var modal = document.getElementById('psbModal');
    modal.setAttribute('hidden', '');
    modal.style.display = 'none';
}
function openPsbDetail(id, btn) {
    var row = document.getElementById('detail-' + id);
    if (row) {
        row.hidden = !row.hidden;
        if (btn) {
            btn.setAttribute('aria-expanded', !row.hidden);
            btn.textContent = row.hidden ? 'Detail' : 'Tutup';
        }
    }
}
function followUpWa(sel) {
    var url = sel.value;
    if (!url) return;
    var opt = sel.options[sel.selectedIndex];
    window.open(url, '_blank', 'noopener');
    try {
        var fd = new FormData();
        fd.append('csrf_token', '<?= generateCsrfToken() ?>');
        fd.append('action', 'wa_log');
        fd.append('id', sel.dataset.id || '');
        fd.append('nomor', sel.dataset.nomor || '');
        fd.append('isi', (opt && opt.dataset.pesan) || '');
        fetch('<?= e(BASE_URL . '/admin/psb') ?>', { method: 'POST', body: fd, credentials: 'same-origin' });
    } catch (err) { /* log bersifat best-effort */ }
    sel.value = '';
}
document.getElementById('psbModal').addEventListener('click', function(e) {
    if (e.target === this) closePsbModal();
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
