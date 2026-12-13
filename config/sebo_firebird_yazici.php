<?php
// =========================================================
// config/sebo_firebird_yazici.php — SEBO Faz 3: Yukleme_plani → SEBO palet fişi YAZMA yolu (YALNIZ köprü ajanı yükler)
//
// Okuma adaptöründen (config/sebo_firebird.php, SeboSqlBekcisi = yalnız SELECT) AYRIDIR: ayrı sınıf, ayrı bağlantı.
// - Sitede yüklenmez (sitede Firebird yok); ajan yalnız site "gönderim açık" dediğinde VE hedef veritabanı adı tutunca çağırır.
// - Çalıştırılabilen SQL YALNIZ SEBO_YAZMA_SQL sabitindeki deyimlerdir (ad ile seçilir; serbest SQL yolu YOK):
//   belge no hesabı (MAX + 1), REF ayırma (GEN_ID — SEBO'nun BEFORE INSERT tetikleyicisi verilen REF'i korur),
//   başlık + detay INSERT, belge no çakışma sayımı. UPDATE / DELETE / DDL YOK.
// - Tek fiş = tek Firebird transaction: başlık + tüm detaylar birlikte commit edilir ya da hiçbiri (yarım kayıt yok).
// - REF commit'ten ÖNCE ayrılır ve siteye bildirilir (çağıranın işi): commit yanıtı kaybolursa REF ile SEBO'da ARANIR,
//   körlemesine yeniden yazılmaz (idempotency; SeboIsDurumu::BELIRSIZ).
// - Yük ajan tarafında YENİDEN denetlenir (sebo_gonderim_yuk_dogrula; config/sebo_gonderim_ortak.php — site de aynı kuralı kullanır).
// Test: php scripts/sebo_gonderim_smoke.php · php scripts/sebo_firebird_sentetik_smoke.php (gerçek pdo_firebird)
// =========================================================
declare(strict_types=1);

require_once __DIR__ . '/sebo_gonderim_ortak.php';   // yük denetimi + karşılaştırma (site de kullanır)

/** Yazma yolunun çalıştırabildiği TÜM deyimler (başka SQL çalıştırılamaz). */
const SEBO_YAZMA_SQL = [
    'belge_max_sube' => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM IHRACATPALET WHERE SUBE_REF = ? AND TRN_SUBE_REF IS NULL',
    'belge_max_tum'  => 'SELECT COALESCE(MAX(BELGE_NO), 0) AS M FROM IHRACATPALET',
    'belge_say_sube' => 'SELECT COUNT(*) AS N FROM IHRACATPALET WHERE BELGE_NO = ? AND SUBE_REF = ? AND TRN_SUBE_REF IS NULL',
    'belge_say_tum'  => 'SELECT COUNT(*) AS N FROM IHRACATPALET WHERE BELGE_NO = ?',
    'ref_ayir'       => 'SELECT GEN_ID(GEN_IHRACATPALET, 1) AS R FROM RDB$DATABASE',
    'baslik_ekle'    => 'INSERT INTO IHRACATPALET (REF, TARIH, BELGE_NO, PARTI_NO, CARI_REF, PALET_REF, PLT_DARA, ACIKLAMA, ACIKLAMA2,'
                      . ' YUKLEME_REF, SUBE_REF, TRN_SUBE_REF, USER_NAME, USER_ACT, USER_TIME) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, NULL, ?, ?, CURRENT_TIMESTAMP)',
    'detay_ekle'     => 'INSERT INTO IHRACATPALETDETAY (BELGE_REF, CARI_REF, STOK_REF, AMBALAJ_REF, AMB_DARA, ADET, DARALI, DARA, SAFI)'
                      . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
];

/** Commit belirsizliği: yazma çağrısı commit'e ulaştı ama sonuç bilinmiyor (bağlantı koptu). REF siteye bildirilmiştir. */
final class SeboYazmaBelirsiz extends RuntimeException
{
    public function __construct(string $mesaj, public readonly int $ref, public readonly int $belgeNo)
    {
        parent::__construct($mesaj);
    }
}

/**
 * Palet fişi yazıcısı. Kendi bağlantısını açar (okuyucudan ayrı); yalnız SEBO_YAZMA_SQL deyimlerini çalıştırır.
 * Akış (yaz): tx başlat → belge no (MAX + 1) → REF ayır (GEN_ID) → $rezerv(ref, belge_no) geri çağrısı (site REF'i
 * kaydeder; hata atarsa geri alınır, hiçbir şey yazılmaz) → başlık + detay INSERT → belge no çakışma sayımı → commit.
 */
final class SeboPaletYazici
{
    private ?PDO $pdo = null;

    /** @param array<string,string> $ayar sebo_ayar_yukle() çıktısı */
    public function __construct(#[\SensitiveParameter] private readonly array $ayar) {}

    /** Hedef veritabanı dosya adı (yol değil): sitenin beklediği hedefle karşılaştırılır. */
    public static function dbAdi(array $ayar): string
    {
        return basename(str_replace('\\', '/', (string)($ayar['db'] ?? '')));
    }

    private function pdo(): PDO
    {
        if ($this->pdo !== null) return $this->pdo;
        if (!extension_loaded('pdo_firebird')) throw new SeboHata(SeboHata::SURUCU, 'pdo_firebird eklentisi yüklü değil.');
        try {
            $p = new PDO(sebo_dsn($this->ayar), $this->ayar['user'], $this->ayar['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_CASE => PDO::CASE_UPPER,
            ]);
            $p->setAttribute(PDO::FB_ATTR_DATE_FORMAT, '%Y-%m-%d');
            $p->setAttribute(PDO::FB_ATTR_TIMESTAMP_FORMAT, '%Y-%m-%d %H:%M:%S');
        } catch (PDOException $e) {
            throw sebo_pdo_hatasi($e, $this->ayar, 'yazma_baglanti');
        }
        return $this->pdo = $p;
    }

    /** Yalnız adı verilen sabit deyim. @return list<array<string,mixed>> (SELECT) ya da [] */
    private function calistir(string $ad, array $param = []): array
    {
        if (!isset(SEBO_YAZMA_SQL[$ad])) throw new SeboHata(SeboHata::BEKCI, 'Yazma yolunda tanımsız deyim: ' . $ad);
        $sql = SEBO_YAZMA_SQL[$ad];
        $st = $this->pdo()->prepare($sql);
        $st->execute(array_values($param));
        if (str_starts_with($sql, 'SELECT')) { $r = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); return $r; }
        return [];
    }

    /**
     * Tek fişi tek transaction'da yazar. $rezerv(int $ref, int $belgeNo): void — INSERT'ten ÖNCE çağrılır (site REF'i saklar).
     * @return array{ref:int,belge_no:int}
     * @throws InvalidArgumentException yük geçersiz (hiçbir şey yazılmadı) · SeboHata (geri alındı) · SeboYazmaBelirsiz (commit sonucu bilinmiyor)
     */
    public function yaz(array $yuk, callable $rezerv): array
    {
        $y = sebo_gonderim_yuk_dogrula($yuk);
        $b = $y['baslik'];
        $pdo = $this->pdo();
        try {
            $pdo->beginTransaction();
        } catch (PDOException $e) {
            throw sebo_pdo_hatasi($e, $this->ayar, 'yazma_tx');
        }
        $ref = 0; $belgeNo = 0;
        try {
            $max = $y['belge_kapsam'] === 'tum' ? $this->calistir('belge_max_tum') : $this->calistir('belge_max_sube', [$b['sube_ref']]);
            $belgeNo = (int)($max[0]['M'] ?? 0) + 1;
            if ($belgeNo > SEBO_YAZMA_SINIR['belge_no_azami']) throw new SeboHata(SeboHata::SORGU, 'Belge no sınırı (999999) aşıldı.');
            $ref = (int)($this->calistir('ref_ayir')[0]['R'] ?? 0);
            if ($ref <= 0) throw new SeboHata(SeboHata::SEMA, 'GEN_IHRACATPALET üreteci REF vermedi.');
            $rezerv($ref, $belgeNo);   // site REF'i kaydeder; atarsa aşağıda geri alınır (yazılmamış olur)
            $this->calistir('baslik_ekle', [$ref, $b['tarih'], $belgeNo, $b['parti_no'], $b['cari_ref'], $b['palet_ref'], $b['plt_dara'],
                $b['aciklama'], $b['aciklama2'], $b['sube_ref'], $b['user_name'], $b['user_act']]);
            foreach ($y['detay'] as $d) {
                $this->calistir('detay_ekle', [$ref, $d['cari_ref'], $d['stok_ref'], $d['ambalaj_ref'], $d['amb_dara'], $d['adet'], $d['darali'], $d['dara'], $d['safi']]);
            }
            $say = $y['belge_kapsam'] === 'tum' ? $this->calistir('belge_say_tum', [$belgeNo]) : $this->calistir('belge_say_sube', [$belgeNo, $b['sube_ref']]);
            if ((int)($say[0]['N'] ?? 0) !== 1) {
                throw new SeboHata(SeboHata::KILIT, 'Belge no ' . $belgeNo . ' aynı anda SEBO\'da da kullanıldı; geri alındı, yeniden denenecek.', null, true);
            }
        } catch (Throwable $e) {
            try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (PDOException) {}
            if ($e instanceof PDOException) throw sebo_pdo_hatasi($e, $this->ayar, 'yazma');
            throw $e;
        }
        try {
            $pdo->commit();
        } catch (PDOException $e) {
            $this->pdo = null;   // bağlantı durumu belirsiz; bir sonraki iş yeni bağlantı açar
            throw new SeboYazmaBelirsiz('Commit sonucu bilinmiyor: ' . sebo_mesaj_temizle($e->getMessage(), $this->ayar), $ref, $belgeNo);
        }
        return ['ref' => $ref, 'belge_no' => $belgeNo];
    }

    public function kapat(): void
    {
        $this->pdo = null;
    }
}
