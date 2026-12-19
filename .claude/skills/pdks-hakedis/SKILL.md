---
name: pdks-hakedis
description: Çavuş ücreti (Yöntem A/B), kapanış/ödeme, saat bazlı yevmiye/çift yevmiye, servis ücreti, Şeritçi, saat başı toleransı, Mesai Özeti/Değerlendirme, Çavuş Ekstresi, Toplu Döküm (config/pdks_faz8b*, pdks_hakedis, pdks_cari, pdks_servis, cavus_*, mesai_*). Hakediş/fiyat/FM/cari hesabına dokunurken kullan.
---

# PDKS — Çavuş Ücreti, Hakediş, Mesai Özeti

> CLAUDE.md'den taşındı (v503). Çekirdek kurallar (Critical Rules, mobil, CSRF, migration, deploy) CLAUDE.md'de kalır.

**v503 — Hakediş kuralları (sahip kararı; migration ÇALIŞTIRILMADI, açık GO bekler):**
- **Mesai = 9 saat** (`foremen.normal_work_minutes` DEFAULT 540) — değişmedi. Rampacı yevmiye (v463, adet × Tam) ve Şeritçi (mevcut süre mantığı) AYNEN.
- **FM TEK ücret:** `pdks_faz8b_oran_ekle()` FM tipi/ücretini kaydeder, sonra `pdks_faz8b_fm_tek_esitle()` çavuşun DİĞER tiplerinin GÜNCEL (en son aktif) fiyat satırlarına aynı `overtime_mode/overtime_rate`'i yazar (yalnız farklıysa; Tam/Yarım/saat ayarlarına dokunmaz; fiyatı olmayan tipe satır YARATMAZ; o aralıktaki TASLAK hakedişler `needs_recalculation`; KESİN hakediş donmuştur; audit `update` + neden `fm_tek_ucret`). Otomatik toplu geçmiş değişikliği YOK: farklı eski FM'ler yalnız formda yeniden kaydedilince eşitlenir. Sonuçta `fm_esitlenen`. `cavus_fiyatlari.php` FM grubu "(tüm işçi tipleri için TEK ücret)" der. ⚠ Eski testler tip bazlı farklı FM kuruyorsa `oran_ekle` sonrası doğrudan `UPDATE foreman_worker_rates` ile yazar (bkz. `pdks_faz8b_finans_smoke`, `pdks_fis_yaz_smoke`).
- **Yarım minimum 3 saat:** `PDKS_FAZ8B_YARIM_MIN_DK=180`. Süre (etkin) < 3 sa olan dönem Yarım ONAYLANAMAZ (`pdks_faz8b_degerlendirme_kaydet` net hata, toplu da satır satır reddeder); DB'de eski Yarım onayı varsa sınıflandırıcı `yarim_min_ihlal=true` verir ve hakediş satırı **0,00** yazılır (hesap durmaz, ücret yok); Mesai Değerlendirme/yazdırmada kırmızı uyarı. ≥ 3 sa Yarım = Yarım ücreti. Açık/çıkışsız dönem etkilenmez.
- **ÇİFT YEVMİYE = KİŞİ BAŞI BAYRAK, ücret = Tam (`daily_rate`) × 2:** kolon `daily_worker_work_periods.cift_yevmiye` TINYINT UNSIGNED NULL (1 = çift) — `PDKS_CIFT_KOLON`; kendi çifti `pdks_cift_kolon_tanimi/_migrate/pdks_cift_hazir`, `pdks_faz8b_sema_hazir()`'e BİLEREK EKLENMEZ, kurulum yalnız migrate.php › «Çift yevmiye alanı» kartı (`ne=pdks_cift`). TEK düşük seviye yazıcı `pdks_cift_yevmiye_yaz($pdo,$periodId,bool)` (tx/yetki/kesin hakediş çağıranda; kolon yoksa false = fail-closed). Sınıflandırıcıda bayrak 1 ise sonuç EZİLİR (`etkin_sinif='cift'`, `cift_isaret=true`, FM yok, onay gerekmez; Rampacı yevmiyeli kayıt bayraktan ÖNCELİKLİ); hakediş `baseKurus *= 2`, satır `attendance_class_snapshot='cift'`, `worker_count=1` (Yöntem B 1 kişi-gün). Cari/rapor/yazdırma/Excel `total_amount`/satır sınıfından kendiliğinden yansır. Giriş: Mesai Detayı › Düzenle penceresinde kutu (`cift_form=1` + `cift_yevmiye`) → `pdks_faz8j_duzelt` → `pdks_faz8j_duzelt_satir(..., $cift)`; toplu ekran aynı kolon adıyla INSERT eder.
- **Süre bazlı çift DEVRE DIŞI:** `pdks_faz8b_esikler()` `cift_dk/cift_ucret`'i HEP null döner (`double_day_minutes/double_day_rate` kolonları ve eski veri durur, okunmaz); Çavuş Ücretleri formundan çift alanları kalktı (not var), `oran_saat_duzelt` artık yalnız 3 saat kolonunu yazar (eski çift verisi korunur). Eski sürüm test beklentileri (`pdks_cift_yovmiye_smoke`, `pdks_fm_senaryo_smoke` K5, `pdks_mesai_ozeti_smoke` 9b/9c, `pdks_yevmiye_smoke` B4, `pdks_fis_yaz_smoke` B7/L4) yeni gerçeğe çekildi. Geri ekleme.
- **Buçuklu Çıkışlar** (`bucuklu_cikislar.php`, yalnız `is_admin()`, Personel Takibi ailesi `nav_ptak_sayfalari`, Günlük Puantaj başlığından bağlantı): çıkış dakikası `:30` (`SUBSTR(exit_time,15,2)='30'`) olan dönemleri tarih aralığıyla (varsayılan son 7 gün, aktif depo) listeler; satıra tıklayınca `<dialog>` ile yeni çıkış saati + gerekçe. İKİNCİ YAZMA YOLU YOK: `pdks_faz8j_duzelt()` (depo kapısı, kesin hakediş reddi, audit `puantaj_duzeltme`, taslak yeniden hesap); dönem/kart/tip/giriş SUNUCUDA okunur, istemciden yalnız `period_id`/`exit_clock`/`reason`. Test: `php scripts/pdks_bucuklu_cikis_smoke.php`.
- Test: `php scripts/pdks_cift_isaret_smoke.php` (40: bayrak/migrate/Tam×2/Yarım min/FM tek/statik) · `pdks_cift_yovmiye_smoke` · `pdks_fm_senaryo_smoke` · `pdks_mesai_ozeti_smoke` · `pdks_yevmiye_smoke` · `pdks_faz8b_finans_smoke` · `pdks_fis_yaz_smoke` · `migrate_panel_smoke` (25 kart).

**v562 — düzen (migration YOK):** Toplu İşlem penceresinde Çavuş + Tarih yan yana (`.tv-ust > .tv-tarih`, mobilde alt alta); «Sadece fazla mesai» kutuları (`#tpSfm`) «Gelişmiş» `<details>` İÇİNDE (varsayılan kapalı; kapalıyken de yük gönderilir). Çavuş Toplu Döküm (ekran + yazdır + XLSX) sütun sırası: Tarih · Çavuş · tipler · Toplam İşçi · 1.–5+ Saat · Çift Yevmiye · **Toplam FM (saat)** (satır `fm_saat`) · Servis B/K · Hakediş · İlk Giriş · Son Çıkış · Eksik Çıkış. XLSX'te eski 'FM Toplam Saat' sütunu 'Toplam FM (saat)' oldu (aynı yerde değil: Çift'in sağında).

**v561 — Elle girilen kayıt KAYIT ANINDA onaylı + «Sadece fazla mesai» sınıfı (sahip kararları; migration YOK, yeni yetki YOK):**
- **Sorun:** elle girilen (Toplu İşlem / Çalışma Ekle) dönemler «Bekliyor N/M» kalıp hakedişi durduruyordu; ayrıca yalnız mesai için gelip 1 saat çalışan kişi (ör. 17:00–18:00) ne Tam ne Yarım (<3 sa) olabildiği için kilitleniyordu.
- **SADECE FM sınıfı (`etkin_sinif='fm'`):** Tam/Yarım ücreti YOK; ücret = çalışılan süre × FM ücreti (TEK sınıflandırıcıda `pdks_faz8b_donem_siniflandir`; FM saati TÜM süreden aynı FM kuralıyla = `pdks_faz8b_fm_saat($toplam_dk)`: 15 dk tolerans + başlayan saat yukarı, etkin saat başı toleransı geçerli). İki işaret: beyan `declared_attendance_class='fm'` (Toplu İşlem «Sadece fazla mesai» kutusu — süre ne olursa olsun) YA DA süre Tam eşiğinin altındayken onaylı `approved_attendance_class='fm'` (otomatik onay, <3 sa). Süre ≥ Tam eşiği + yalnız onaylı 'fm' → otomatik Tam kazanır. Çıkışsız → hazır DEĞİL. `fazla_mesai_saat` 0 (≤15 dk) → hazır (ücret doğmaz). Sonuç alanı `sadece_fm`. Hakediş satırı: `attendance_class_snapshot='fm'`, `unit_rate`=0, **`worker_count`=0** (Yöntem B kişi-gün havuzuna girmez), yalnız FM ücreti (`hourly` saat×ücret, `fixed` tek sabit); Tam fiyatı olmasa da hesap geçer. `pdks_faz8b_degerlendirme_kaydet()` 'fm' kararını kabul eder; zaten 'fm' olanın onaylı sınıfı KORUR (sıfırlanırsa tekrar bekler). Mesai Özeti: `['sadece_fm'][tip adı]` (tanim satır biçimi DEĞİŞMEDİ); Mesai Detayı'nda «Sadece FM» sütunu yalnız o mesaide varsa açılır.
- **KAYIT ANINDA OTOMATİK ONAY:** `pdks_faz8j_satir_yaz()` — `source='manual'` + çıkışlı dönem yazılır yazılmaz `pdks_toplu_onay_kayit_aninda($pid,$user,$pdo)` (config/pdks_toplu_onay.php) «otomatik» planı (`pdks_toplu_onay_plan(...,$otomatik=true)`) uygular: ≥ Tam eşiği → Tam (+ hesaplanan FM'in tamamı) · 3 sa–Tam eşiği → Yarım · **3 sa altı → Sadece FM** · Yarım kutusu → Yarım · Çift/Rampacı yevmiye zaten hazır. Plan 'onay' vermezse (çıkışsız, FM doğmayacak kadar kısa, kesin hakediş) HİÇBİR ŞEY yazılmaz → dönem eskisi gibi bekler. İKİNCİ YAZMA YOLU YOK: yazma yalnız `pdks_faz8b_degerlendirme_kaydet()` (config gövdesinde UPDATE/INSERT yok, test denetler). `pdks_faz8j_duzelt_satir()` (düzeltme onayları sıfırlar) de elle dönemi yeniden onaylar. Kart okutan (scan/tanimli/ters) dönemlere ASLA dokunmaz. **Fiş Excel KAPALI** (`'oto_onay'=>false` — kendi onay_fm/onay_yarim seçenekleri var). `oto_onay` yalnız kod parametresi (HTTP ucu geçirmez).
- **«Elle girilenleri otomatik onayla» düğmesi (Toplu Mesai Onayı)** artık eski bekleyenler içindir; kural aynı: tahmin edilen sınıf = süreden. İşaretli Yarım kutusu < 3 sa / çıkışsız / bayat işaret / kart okutmuş → «karar gerekli» KALIR. Sayaç `sadece_fm`.
- **Toplu İşlem eklemeleri:** (a) Tarih kutusu (`#tpTarih`, ≤ bugün; ajax istemci tarihini yalnız geçerli + ≤ bugün ise alır, kesin doğrulama `pdks_faz8j_toplu_hazirla`); (b) «Sadece fazla mesai» Kadın/Erkek/Şeritçi kişi+saat (`hizli.sadece_fm`, giriş 17:00, çıkış = 17:00 + saat, grup `fm`=true → beyan 'fm'; Tam/Yarım/FM havuzundan DÜŞMEZ); (c) Servis Büyük/Küçük (`pdks_servis_yaz()` TEK yazma yeri — `pdks_servis_ekle` de bunu çağırır; kişi kayıtlarıyla AYNI transaction; Servis tabloları kurulu değilse alan gizli); (d) «daha önce ekleme» koruması: aynı çavuş+gün+depoda `source='manual'` iptal edilmemiş dönem varsa (`pdks_faz8j_toplu_onceki`) önizleme sarı uyarı + «Yine de ekle» kutusu, işaretlenmeden Kaydet kapalı; SUNUCU da mesai kilidi altında zorunlu kılar (`tekrar_kontrol`+`onceki_onay`, ajax opt-in; Fiş Excel/kod yolu etkilenmez); onay audit'te `onceki_onay`.
- **Çavuş listeleri:** Günlük Puantaj + Çavuş Hakediş'e «Fazla Mesai (sa)» (onaylı; bekleyen `+N sa bekliyor`, Sadece FM kişi sayısı) ve «Servis (B / K)» sütunları — TEK toplu sorgu `pdks_faz8b_oturum_fm_servis_toplu()` (FM hesabı burada YAZILMAZ). CSV/XLSX'e sütun EKLENMEDİ.
- **Gezinme:** `pdks_gun_gezin('geri'|'ileri',$tarih,$filtreler)` (config/pdks_liste_ui.php) — Günlük Puantaj, Çavuş Hakediş, Toplu Mesai Onayı tarih kutusunun yanında takvim günü ◀ ▶ (ileri bugünü geçmez). Buçuklu Çıkışlar → «✅ Toplu Mesai Onayı» butonu (tarih = bitiş; yalnız `entitlements_finalize` + mesai read).
- Test: `php scripts/pdks_elle_onay_sadece_fm_smoke.php` (48) · `node scripts/pdks_toplu_v560_smoke.js` (pencere: tarih/Sadece FM/servis/uyarı kapısı) · `pdks_toplu_onay_smoke` (76; kurallar yeni sınıfa çekildi) · `pdks_servis_smoke` · `pdks_fis_*_smoke` (Fiş Excel DEĞİŞMEDİ).

**v507 — Toplu Mesai Onayı (sahip isteği: elle girilen dönemler "Bekliyor N/M" kalıp hakedişi durduruyordu; migration YOK, yeni yetki YOK):** `mesai_toplu_onay.php` (+ ekran parçası `_toplu_onay_ekran.php`, include-only) — `cavus_hakedis.php` başlığında "✅ Toplu Onay" (tarih/çavuş taşınır). Kapsam = gün + (isteğe bağlı) çavuş + AKTİF DEPO (boş depolu oturum dahil); filtre "Yalnız elle eklenenler" = dönem `source='manual'`. Akış: listele (kutular + Tümünü seç) → "Seçilenleri önizle" → önizleme (Onaylanacak / Karar gerekli / Onaylanmaz sayaçları + satır satır neden) → "N kaydı onayla". Mantık `config/pdks_toplu_onay.php`: `pdks_toplu_onay_bekleyenler()` (salt okunur), `pdks_toplu_onay_plan()` (SAF), `pdks_toplu_onay_calistir(..., $uygula)` (önizleme ile uygulama AYNI plan; uygulamada sunucu yeniden hesaplar, istemciden plan ALINMAZ).
- **İkinci yazma yolu YOK:** her onay `pdks_faz8b_degerlendirme_kaydet()`'ten geçer (kesin hakediş reddi, Yarım ≥ 3 sa, taslağı bayat işaretleme, satır audit'i orada); config gövdesinde UPDATE/INSERT yok (test denetler). Tek transaction, HEP-YA-HİÇ (beklenmedik hata → tümü geri); sonda özet audit `toplu_onay` (+ `adet`, `period_ids`). Yetki = tekli onayla aynı (`entitlements_finalize`; rol matrisi `mesai_toplu_onay.php`: önizle = mesai read, uygula = mesai edit), CSRF, `pdks_faz8b_sayfa_kapisi`, her dönemin oturumu için `pdks_gunluk_depo_kontrol` (başka depo id'si "Onaylanmaz").
- **Seçili akışta hiçbir şey otomatik onaylanmaz (v508'de değişti, aşağıya bak):** Tam/Yarım kararı ve FM kararı (Onayla = hesaplanan saatin tamamı / Reddet = 0) seçicileri varsayılan BOŞ; boşsa o satırlar "Karar gerekli" olur, yazılmaz. Onaylanmayan ("uygunsuz") satırlar: kesin hakediş · Karışık atanmamış · Yarım seçilip süre < 3 sa · başka depo. (v508: çıkışsız ve fiyatsız artık engel DEĞİL.) "Zaten hazır"/yevmiyeli dönem atlanır. Zaten verilmiş FM kararı AYNEN geçirilir (ezilmez). Sınır `PDKS_TOPLU_ONAY_LIMIT`=500.
- **v508 — Toplu Onay genişletmesi (sahip kararları; sürüm/migration YOK):**
  - **"⚡ Elle girilenleri otomatik onayla"** (ayrı kart/düğme, `action=oto_onizle` → `oto_uygula`; rol matrisi: önizle = mesai read, uygula = mesai edit). Kapsam SUNUCUDA çözülür (gün + çavuş + aktif depo, YALNIZ `source='manual'`; istemciden id ALINMAZ). Karar seçicileri yok sayılır. Yalnız kararı GEREKTİRMEYENLER onaylanır: süre Tam eşiğini karşılıyorsa (zaten otomatik Tam) ve FM adayı varsa FM = hesaplanan saatin TAMAMI (verilmiş FM kararı ezilmez). Tam/Yarım ayırt edilemeyen (3 sa altı · 3 sa–Tam eşiği arası · çıkışsız) → "Karar gerekli" + neden; sınıf ASLA tahmin edilmez (`approved_attendance_class` otomatik yolda yazılmaz). Kart okutmuş (scan/tanimli/ters) dönem → "Karar gerekli" ("Kart okutulmuş kayıt — otomatik onaylanmaz"). Önizleme ZORUNLU: "N kayıt onaylanacak: X Tam, Y Yarım, Z sa FM" + `beklenen` adet gizli alanı; uygulamada sunucunun yeniden hesapladığı onay adedi farklıysa HİÇBİR ŞEY yazılmaz. Mantık `pdks_toplu_onay_plan(..., $otomatik)` / `pdks_toplu_onay_calistir(..., $otomatik, $beklenenOnay)`; audit `toplu_onay` + `mod`:`otomatik_elle`/`secili`, `tam/yarim/fm_saat/fiyatsiz`.
  - **Çıkışsız dönem seçili akışta onaylanabilir** — eski akış (`pdks_faz8b_degerlendirme_kaydet`, `toplu_kaydet`) zaten izin verir: süre bilinmez → FM adayı yok, Yarım ≥ 3 sa kuralı UYGULANAMAZ (sonradan çıkış eklenirse `yarim_min_ihlal` devreye girer), hakediş sınıfın sabit ücretini yazar. Satırda sarı uyarı. Finalize hâlâ mesai kapalı + eksik çıkış onayı ister.
  - **Fiyatsız tip engel değil, UYARI:** "fiyat girilene dek hakediş hesaplanamaz" (satırda + önizleme üstünde sarı); onay yazılır, hakediş hesabı fail-closed durmaya devam eder (testte doğrulanır). Uyarı yalnız onay/karar satırlarında gösterilir.
  - **v509 — Toplu Ekle «Yarım» kutusundan gelen dönem OTOMATİK Yarım onaylanır (sahip kararı; migration YOK, yeni kolon YOK):** işaret = `daily_worker_work_periods.declared_attendance_class='yarim'` (kolon zaten VARCHAR(10); toplu ekrandan Yarım dışındaki HER yol 'auto' yazmaya devam eder — eski kayıtlar 'auto'/'tam' = işaretsiz). Okuyucu taraması: Faz 8B sınıflandırıcı/hakediş/rapor `declared`'ı OKUMAZ; yalnız ekran etiketleri (Mesai Değerlendirme "Beyan: Yarım", Mesai Detayı "Mesai" sütunu "Yarım Mesai") ve eski Faz 4 motoru kapısı (`<> 'tam'` → zaten 'auto' için de reddediyordu; Faz 8B kuruluyken kullanılmaz) — yan etki yok. `pdks_toplu_onay_plan(..., $otomatik)`: işaretli + `sinif_onayi_gerekli` + süre ≥ 3 sa (`PDKS_FAZ8B_YARIM_MIN_DK`) → sınıf `yarim` (karar seçmeden; `approved_attendance_class='yarim'` GERÇEK tekli yolla yazılır). İşaretsiz eski kısa kayıt → "karar gerekli" (geriye dönük tahmin YOK); işaretli ama < 3 sa / çıkışsız / süre Tam eşiğinde (saatler sonradan değişmiş = bayat işaret) / kart okutmuş (scan) → "karar gerekli". Yarım + ek süre (süre > 270 dk, FM girişi): onaylanır ama sarı uyarı "ek süre ücrete yansımaz" — FM yalnız Tam eşiği (9 sa) SONRASI sayıldığı için tekli mantıkta Yarım'ın FM adayı hiç oluşmaz (FM saati yazılmaz). Seçili akış DEĞİŞMEDİ (işareti görmez). Önizleme özeti `sayac.yarim` doğru. Test: `pdks_toplu_onay_smoke.php` bölüm 10.
  - CSS `.tvo-oto*`, `.tvo-uyari*` (v507 `.tvo-*` bloğunda). Test: `pdks_toplu_onay_smoke.php` (75) · `.js` (`TO_OTO=1` render).
- **v510 (sürüm artırılmadı) — Eski Yarım kayıtlar için elle toplu yol:** SEÇİLİ akış zaten bunu karşılıyordu (kutular + «Kısa / çıkışı belirsiz mesai kararı» = Yarım → önizleme: <3 sa «Onaylanmaz» → onay). Kısayol eklendi: «Karar gerekli» (Tam/Yarım kararı bekleyen) satır varsa `#tvoYarimKisayol` kartı — «☑ Tam/Yarım kararı bekleyenleri seç» (`data-sinif-karar`) + «🌓 Seçilenleri Yarım olarak önizle» (seçicideki kararı `yarim` yapıp AYNI `onizle` formunu gönderir; yazma YOK, onay yine önizlemeden sonra). Yeni otomatik varsayım/yazma yolu YOK. ⚠ YARIM + FM ÜCRETİ HÂLÂ KODLANMADI (sahip sorusu bekliyor): FM yalnız Tam eşiği sonrası sayılır, Yarım'da FM adayı oluşmaz; formül (a/b/c) sahip kararı ister — kararsız KODLAMA.
- "Bekliyor 0/0" = o oturumda HİÇ dönem yok (`tam_hazir` toplam>0 ister) — onaylanacak bir şey yoktur, bu ekranda çıkmaz.
- Rol matrisi düzeltmesi (aynı sürüm): `mesai_degerlendirme.php` için `fm_toplu_kaydet` (v493) eylemi de `['mesai','edit']` — eskiden eşlenmediği için admin dışı roller reddediliyordu.
- CSS: pdks.css `.tvo-*` (v507; v446 Fiş Excel bloğundan ÖNCE — `pdks_fis_static_smoke` #2). Test: `php scripts/pdks_toplu_onay_smoke.php` (42) · `node scripts/pdks_toplu_onay_smoke.js` (render: `scripts/pdks_toplu_onay_render.php`, `TO_ONIZLE=1`).

**v493 — Mesai Değerlendirme: toplu fazla mesai onayı/reddi + filtre (sahip isteği, migration YOK, yeni yetki YOK):** `mesai_degerlendirme.php` üstünde "⏱ Toplu fazla mesai" çubuğu: Göster filtresi (Onay bekleyen · Onaylı · Reddedilen · FM'si olan hepsi · Tüm satırlar; varsayılan Onay bekleyen) + FM saati filtresi + "Görünenlerin tümünü seç" + **✅ Seçilenleri Onayla** (= hesaplanan saatin TAMAMI) / **❌ Seçilenleri Reddet** (= 0 saat), onay penceresiyle. Filtre istemcide (satırlarda `data-fm-durum/-saat`; gizlenen satırın seçimi düşer). Kısmi saat toplu verilmez (satırdaki Kaydet). POST `action=fm_toplu_kaydet` (CSRF + `entitlements_finalize`) → `pdks_faz8b_toplu_fm_kaydet()` (config/pdks_faz8b.php): ikinci yazma yolu YOK, her dönem `pdks_faz8b_degerlendirme_kaydet()`'e devredilir (kesin hakediş reddi/audit orada); başka oturum/FM adayı olmayan atlanır; Tam/Yarım kararı bekleyen satır hata verir; mevcut sınıf kararı aynen geçirilir. Mevcut Tam/Yarım toplu işlemi (`toplu_kaydet`) AYNEN. Test: `pdks_faz8b_toplu_degerlendirme_smoke` (8).

**v492 — Çavuş Ekstresi: Borç / Alacak + tip bazlı kırılım (sahip isteği, migration YOK, yeni yetki YOK):** `cavus_ekstre.php` (+ `_yazdir.php`, XLSX) sütunları artık Tarih · Tip · Belge/Açıklama · **işçi tipi başına kişi + hakediş** (Kadın, Erkek, Rampacı, Şeritçi; yalnız verisi olanlar) · **Fazla mesai (saat) + Fazla mesai hakediş** (tek kalem) · Diğer (çavuş ücreti/servis) · **Alacak** (= hakediş, toplam tutar) · **Borç** (= ödeme) · **Bakiye** (+ "Alacak" / − "Borç"). Eski "Artış/Azalış" başlıkları gitti (geri ekleme). Tablo sonunda TOPLAM satırı. Kırılım `foreman_daily_entitlement_lines`'tan okunur (tip satırı = line_total − overtime_total, FM ayrı; `worker_type_id` NULL = Diğer); yalnız GÖSTERİM, bakiye/hakediş toplamı DEĞİŞMEDİ; `overtime_*` kolonları yoksa kırılım sütunları çıkmaz (fail-soft). Mantık `config/pdks_cari.php` `pdks_cari_kirilim_*` (ekran/yazdırma/XLSX TEK kaynak — adı `pdks_cari_ekstre…` ile BAŞLATMA: statik test `function pdks_cari_ekstre.*?` regex'i ilk eşleşmeye bakar). CSV AYNEN (kural: CSV'ye dokunma). Test: `pdks_cari_smoke` (24) · `pdks_cari_ui_smoke` (7d).


**Çavuş tarihli normal süre (v351):** `cavus_form.php` ayrı süre formu + aynı ekranda geçmiş. `config/pdks_cavus_sure.php`, mevcut `audit_log` üzerinde `normal_sure_donemi` olayları; bu kayıtlar işlevsel veri, silinmez. Dahil tarih aralığı / süresiz, son kayıt önceliği; geçmiş snapshot ve onay düzeltmesi, taslak yeniden hesaplama; final varsa tam RED. Fiyat Tam/FM saatlerinden öncelikli, parasal ücret değişmez. Migration yok. Ayrıntı: `docs/CAVUS_SURE_DONEMLERI.md`.


## Çavuş Ücreti (Faz 8B eki)

Çavuşun KENDİ günlük ücreti — **zorunlu değil**. Tablo `foreman_daily_rates`
(`foreman_worker_rates`'in worker_type_id'siz eşdeğeri, tarihli valid_from/valid_to).
Giriş: `cavus_fiyatlari.php`'de Tam/Yarım/FM kartının ALTINDA ayrı kart
(`form=cavus_ucret`; mevcut form `form=oran`). Kod: `config/pdks_faz8b.php`
`pdks_faz8b_cavus_ucret_*`. Test: `php scripts/pdks_cavus_ucret_smoke.php`.

- **Otomatik satır:** `pdks_faz8b_hakedis_hesapla()` o oturumda ≥1 işlenmiş (voided
  olmayan) dönem varsa ve o tarihte geçerli ücret tanımlıysa 1 satır ekler
  (`worker_type_id=NULL`, `work_period_id=NULL`, "Çavuş Ücreti"). Çavuş kart basmaz.
  Ücret yoksa satır da yoktur ve **eksik SAYILMAZ**. Tutar Tam/Yarım'dan bağımsız,
  günlük sabit. Cari/ekstre/rapor/toplu döküm `total_amount` okuduğu için oralara
  kendiliğinden yansır — tüketicilere satır bazlı kod EKLEME.
- **Aynı gün İKİ oturum olabilir** (foreman+work_date+depo UNIQUE): ücret YALNIZ o
  günün en küçük id'li, dönemi olan oturumuna ("ankor") yazılır; bir oturum ücreti
  FİNAL olarak içerdiyse başka oturum ASLA almaz (çift ödeme yapısal olarak engelli).
  Dönem değişince kardeş taslak da `needs_recalculation` alır
  (`pdks_faz8b_cavus_ucret_kardes_isaretle()` — faz8e/8h/8j çağırır).
- **Para birimi** işçi satırlarından farklıysa mevcut `karisik_para_birimi` kapısı
  hesaplamayı durdurur (ayrı mesaj yok).
- **Kendi migrasyonu var** (`pdks_faz8b_cavus_ucret_migrate()`; `cavus_fiyatlari.php`
  tablo yoksa açılışta çağırır, `migrate.php`'de de kart var). `pdks_faz8b_sema_hazir()`'e
  BİLEREK EKLENMEDİ — eklenseydi bu opsiyonel tablo yokken TÜM Faz 8B kilitlenirdi.
  Tablo yoksa hesap "ücret tanımsız" gibi davranır.

## Çavuş Ücreti — Yöntem B (25 kişi-gün = 1 hakediş)

Çavuşun kendi ücretini hesaplamanın **ikinci** yolu (varsayılan hâlâ Yöntem A —
yukarıdaki günlük sabit ücret). Yöntem **çavuş bazında** seçilir
(`cavus_fiyatlari.php`, "Hesaplama Yöntemi" kutusu), tarihe göre DEĞİL —
geçmişi zaman damgalı tutulur, geriye dönük **değildir**.

- **Dosyalar:** yöntem seçimi + 3 yeni tablo `config/pdks_faz8b.php`'nin
  "ÇAVUŞ ÜCRETİ — YÖNTEM SEÇİMİ" bloğunda; kapanış motoru/orkestratörler/
  listeler YENİ `config/pdks_faz8b_cavus_b.php`'de (`pdks_faz8b.php` +
  `pdks_cari.php`'yi require eder). `pdks_cari.php`/`pdks_rapor.php`/
  `pdks_hakedis.php` yeni tabloları yalnız ham SQL + "tablo yoksa atla"
  deseniyle okur — bu yeni dosyayı require ETMEZ. Sayfalar: `cavus_fiyatlari.php`
  (yöntem seçimi), `cavus_odeme.php` (kapanış tetiği + önizleme), YENİ
  `cavus_donem_raporu.php` (dönem raporu, yalnız `raporlar.php`'den link).
- **3 yeni tablo** (`pdks_faz8b_cavus_ucret_b_tablolar()`; kendi migrate/
  sema_hazir çifti, `pdks_faz8b_sema_hazir()`'e BİLEREK EKLENMEZ, önkoşulu
  Hakediş+Cari Hesap tabloları): `foreman_rate_method_log` (yöntem geçmişi,
  zaman damgalı), `foreman_period_closures` (dönem kapanışı = tahakkuk),
  `foreman_period_closure_items` (hangi KESİN hakediş hangi kapanışa dahil —
  kişi-gün DONMUŞ, ASLA yeniden hesaplanmaz).
- **Sayım kuralı:** `SUM(worker_count) WHERE worker_type_id IS NOT NULL`
  (Çavuş Ücreti satırını ve gelecekteki "worker olmayan" satırları güvenle
  dışlar). Bir final hakediş B havuzuna girer ⇔ `status='final'` VE
  `finalized_at` dolu VE **finalize ANINDA** çavuşun yöntemi B'ydi
  (`pdks_faz8b_cavus_ucret_yontem_anda()` — iş TARİHİNE değil, KESİNLEŞME
  ANINA bakar) VE hakedişte "Çavuş Ücreti" satırı YOK VE hiçbir GEÇERLİ
  kapanışın kalemi değil. A'dayken kesinleşen günler ASLA B'ye girmez (çift
  ödeme); B→A→B geçişinde ARADA (A iken) kesinleşen günler de asla sayılmaz.
- **Kapanış = ödeme, TEK transaction:** `pdks_faz8b_cavus_ucret_odeme_kaydet()`
  tx açar → `pdks_faz8b_cavus_ucret_b_kilit()` (tx'in İLK sorgusu,
  `SELECT ... FOR UPDATE`, yalnız MySQL) → `pdks_cari_odeme_ekle()` → yöntem
  B ise `pdks_faz8b_cavus_ucret_b_kapat()` → commit. Biri başarısızsa HİÇBİRİ
  yazılmaz. Eşzamanlılık AYRICA `chain_key` (`'F{çavuş}:P{önceki kapanış id
  ya da 0}'`) + `UNIQUE uq_fpc_chain` ile korunur — 23000 → "eşzamanlı işlem"
  Türkçe mesajı.
- **Ücret tanımsız:** ödeme YİNE DE kaydedilir, kapanış YAPILMAZ (kişi-gün/
  devir açıkta bekler, `audit closure_skipped`); sonraki ödemede (o tarihteki
  ücretle) kapanır. **Adet 0 ama kişi-gün var** (ör. 24): kapanış YAZILIR,
  tutar 0.00, devir 24. **Yeni kişi-gün YOK**: kapanış hiç YAZILMAZ.
- **İptal yalnız orkestratörden** (`pdks_faz8b_cavus_ucret_odeme_iptal()`) —
  `pdks_cari_odeme_iptal()` DOĞRUDAN çağrılırsa (bu ödemeye bağlı geçerli
  kapanış varsa) `kapanis_bagli` ile REDDEDİLİR. Yalnız EN SON GEÇERLİ
  kapanış geri alınabilir (`kapanis_en_son_degil` — daha yeni kapanış varsa
  önce o iptal edilmeli). İptal → kapanış `status='cancelled'` + `chain_key
  NULL` (satır SİLİNMEZ), kişi-günler sonraki kapanışta yeniden sayılır.
- **Cari:** `pdks_cari_bakiye()` / `pdks_rapor_bakiye_toplu()` /
  `pdks_rapor_cavus_bakiye_toplu()` ÜÇÜ de geçerli kapanışları `hakedis_kurus`'a
  (+ bilgi amaçlı `cavus_hakedis_kurus`) ekler. **Kullanıcı cevabı:**
  `pdks_rapor_finansal_kpi()` / `pdks_rapor_gunluk_trend()` /
  `pdks_rapor_cavus_ozeti()` dönem hakedişi DE B kapanışlarını içerir (tarih
  filtresi `closure_date`, **depo filtresi UYGULANMAZ** — bir kapanış birden
  çok gün/depoyu kapsayabilir). `pdks_hakedis_yeniden_ac()`'a YALNIZ EKLEME:
  geçerli bir B kapanışının kalemi olan hakediş `b_kapanisina_dahil` ile
  yeniden açılamaz.
- **Yeniden açma korumaları `function_exists()`'e GÜVENMEZ:** tek çağıran
  `cavus_hakedis_detay.php` `pdks_cari.php`'yi yüklemez; eski "geçerli ödemesi
  olan çavuş" kontrolü (`function_exists('pdks_cari_odeme_var_mi')`) o ekranda
  sessizce atlanıyordu. Artık aynı sorgu `pdks_hakedis_tablo_var($pdo,
  'foreman_payments')` ile doğrudan yapılır (tablo yoksa Faz 4 tek başına
  çalışır). Test: `php scripts/pdks_hakedis_yeniden_ac_guard_smoke.php`
  (her senaryo YALNIZ `pdks_hakedis.php` yüklü ayrı alt süreçte).
- **Ekstre:** `CAVUS_HAKEDIS` satırı `pdks_cari_ekstre()`'ye AYRI bir satır
  türü olarak eklenir, ödemeyle AYNI tarihte ama `siralama_oncelik=0` ile o
  ödeme satırından ÖNCE sıralanır. Açıklama biçimi sabit: "Çavuş Hakedişi —
  N kişi-gün (+D devir) → K hakediş × ücret, devir R".
- **Toplu döküm** (`cavus_toplu_dokum.php` + `_yazdir.php`): ay içindeki B
  kapanışları mevcut günlük tablonun ALTINDA ayrı bir bölümdür (kapanış
  ödeme tarihine göre o aya düşer, depo filtresiz).
- **Dönem raporu** yalnız `raporlar.php`'den link alır (`personel_takip.php`'ye
  kart EKLENMEZ — kullanıcı cevabı). Yetki: `require_pdks_rapor()` +
  `pdks_rapor_can('financial')` + export'ta `reports.export`.
- **Test:** `php scripts/pdks_cavus_b_smoke.php` (bellek içi SQLite, gerçek
  DDL çevirici + gerçek fonksiyonlar — canlı DB'ye dokunmaz). Yöntem B'ye
  dokunan HERHANGİ bir değişiklikten sonra çalıştır.


### Saat Bazlı Yevmiye + Çift Yevmiye (v299)

- **Şema** (sahip GO verdi — YALNIZ ADD COLUMN): `foreman_worker_rates` + `full_day_minutes` ·
  `half_day_max_minutes` (yalnız bilgi) · `overtime_start_minutes` · `double_day_minutes` · `double_day_rate`,
  hepsi NULL. Kendi çifti `pdks_faz8b_saat_kolonlari_migrate/_hazir` — `pdks_faz8b_sema_hazir()`'e BİLEREK
  EKLENMEZ. Kurulum yalnız migrate.php kartı; `cavus_fiyatlari.php` migrate ÇAĞIRMAZ (kolon yoksa not gösterir).
- **NULL = bugünkü davranış birebir:** Tam eşiği = mesainin `normal_work_minutes_snapshot`'ı, FM Tam'dan 15 dk
  tolerans sonra, çift yok. `foremen.normal_work_minutes` kalır (formda Tam saatinin varsayılanı + kiosk uyarısı).
- **TEK sınıflandırıcı `pdks_faz8b_donem_siniflandir($donem, $oran)`** — Mesai Değerlendirme, tekli/toplu
  değerlendirme (`pdks_faz8b_donem_getir`), hakediş, Mesai Tanımı sütunu hepsi bunu kullanır. Süre/FM/çift
  hesabını başka yerde YAZMA; `pdks_faz8b_sure_karari` yalnız oradan çağrılır (test denetler).
- **Çift** (sahip kararı: çift Tam'ın YERİNE + sonrası FM; onay FM onayına bağlı): toplam ≥ çift eşiği VE onaylı
  süre (FM başı + onaylı FM × 60) ≥ eşik → sınıf `cift`, temel = çift ücret, FM = eşikten SONRAKİ onaylı saat;
  Tam–çift arası ayrıca ödenmez. Sabit FM'de çift gününe FM EKLENMEZ. FM red → Tam, bekliyor → hazır değil.
  Eşik değişince onaylı FM adaya KIRPILIR. Ayrı onay/şema YOK.
- Yarım saati sınıfı DEĞİŞTİRMEZ (sahip kararı: otomatik Yarım yok, karar muhasebede), yalnız ipucu. Satır
  `attendance_class_snapshot='cift'`, `worker_count=1` (Yöntem B'de 1 kişi-gün). Faz 4 motoru çift bilmez.
- **Mesai Detayı "Mesai Tanımı"** (DURUM'un yanında; MESAİ beyan sütunu KALIR): `pdks_faz8b_mesai_tanimi_etiketi()`
  — Tam/Yarım/Çift + FM; faz8b şeması yoksa gizli. DURUM "✅ Çıkış yapıldı" (CSS kodu `tam` aynı).
- Test: `php scripts/pdks_cift_yovmiye_smoke.php` · `PUANTAJ_FAZ8B=1 php scripts/pdks_puantaj_dialog_render.php
  > _test_puantaj_dialog.html` → `node scripts/pdks_puantaj_dialog_smoke.js` · `CAVUS_FIYAT_SENARYO=dolu|bos php
  scripts/pdks_cavus_fiyat_render.php > _test_cavus_fiyat[_bos].html` → `node scripts/pdks_cavus_fiyat_smoke.js`.

### Servis Ücreti (v299)
Mesai Detayı "🚌 Servis Ücreti" (Çalışma Ekle/Toplu İşlem yanında) → BÜYÜK/KÜÇÜK adet; fiyat çavuş bazında
`cavus_fiyatlari.php` "🚌 Servis Ücreti" kartında (tarihli, geçmişli; önceki dönem bir gün önce kapanır).
- **Tablolar** `foreman_service_rates` + `daily_session_services` (sahip GO — yalnız 2 yeni tablo, ALTER YOK); kendi
  `pdks_servis_tablolar/_migrate/_sema_hazir` (config/pdks_servis.php), genel sema_hazir'lere EKLENMEZ, kurulum yalnız
  migrate.php kartı. Tablo yoksa özellik GİZLİ, hesap servisi yok sayar. pdks_faz8b.php dosya sonunda yükler.
- **Hakediş** (sahip kararı: çavuş hakedişine ek satır): `pdks_faz8b_hakedis_hesapla` Çavuş Ücreti bloğunun ALTINDA tür
  başına 1 satır (worker_type_id/work_period_id NULL, kod `SERVIS_BUYUK|SERVIS_KUCUK`, worker_count=adet). Fiyat yoksa
  eksik → hesap DURUR; para birimi karışık para kapısına katılır; Yöntem A/B fark etmez. Tüketicilere satır kodu EKLEME
  (total_amount okurlar). Faz 4 motoru servisi bilmez.
- **Dedektör tuzağı:** Çavuş Ücreti satırı = NULL/NULL **ve kod ''**. `baska_final_var_mi` ve B `aday_kalemler.cavus_satiri`
  `worker_type_code_snapshot = ''` ister — kaldırma (servis A'da günlük ücreti engeller, B'de günü havuzdan düşürür).
- **Yazma** `pdks_servis_ekle/_iptal`: yalnız admin, aktif depo = mesai deposu, mesai kilidi tx'in İLK sorgusu, kesin
  hakediş red, taslağa needs_recalculation, istek_id (UNIQUE + ön kontrol), gelecek gün yok.
  Düzenleme YOK; iptal soft + gerekçe. Audit `servis_ekle/servis_iptal` (modül daily_work_sessions, record_id=mesai).
  Yalnız servisi olan (işçi dönemi olmayan) mesai hakediş hesaplanamaz (`kart_yok`, mevcut kural).
- Partial `_puantaj_servis.php` (fonksiyon tanımlamaz, native dialog#servis). Gün Sonu Fişi yalnız ADET basar.
- **Fiyat yokken de giriş YAPILIR (v300, sahip kararı: servis kalkıyor, fiyat sonradan girilir):** `pdks_servis_ekle()`
  fiyat kapısı YOK, yanıtta `fiyatsiz` (tür adları) döner; pencerede sayaçlar açık + mavi `.sv-bilgi-kutu` (kırmızı engel
  YOK). Hakediş KORUNUR: fiyat yoksa eksik → bu mesainin hakedişi hesaplanamaz (işçi fiyatı olmayan mesaiyle AYNI
  fail-closed kural) — servis sessizce ödenmemiş kalmaz. Fiyat tanımlanınca hesap kendiliğinden geçer.
  `pdks_servis_ucret_ekle()` o çavuşun, bu tarihten itibaren servisi olan TASLAK hakedişlerini
  (`pdks_servis_taslaklari_isaretle`) yeniden hesaplamaya işaretler (kesin hakedişe dokunmaz; yanıtta `isaretlenen`).
  Fiyat formunun "Geçerlilik Başlangıcı" varsayılanı = fiyatsız en eski servis günü (`pdks_servis_fiyatsiz_en_eski_tarih`);
  fiyat servis gününü KAPSAMALI (`valid_from <= work_date`), yoksa o gün hâlâ fiyatsız sayılır.
  Test: `php scripts/pdks_servis_smoke.php` (bölüm L) · `PUANTAJ_SERVIS=nofiyat php scripts/pdks_puantaj_dialog_render.php >
  _test_servis_fiyatsiz.html` → `node scripts/pdks_servis_fiyatsiz_smoke.js`.
- Test: `php scripts/pdks_servis_smoke.php` · `PUANTAJ_SERVIS=1 php scripts/pdks_puantaj_dialog_render.php >
  _test_servis_dialog.html` → `node scripts/pdks_servis_dialog_smoke.js` · `pdks_cavus_fiyat_smoke.js`.


### Şeritçi İşçi Tipi + Geçmişe Dönük Fiyat (v455, W1)
Rampacı emsali 4. SABİT sistem tipi: `worker_types` SERITCI/"Şeritçi" (sahip GO verdi — yalnız veri satırı, şema YOK; migrate.php'ye dokunulmadı).
- `pdks_gunluk_desteklenen_tip_kodlari()` = KADIN, ERKEK, RAMPACI, SERITCI (Karışık YİNE politikada değil). Satır: migrate seed (sort_order 5) + tembel idempotent `pdks_gunluk_seritci_tip_garanti()` (pasifse yeniden AÇMAZ; `desteklenen_tip_listele()` ve `isci_tipleri.php` çağırır). `pdks_gunluk_tip_kayit()` sırası Kadın, Erkek, Rampacı, **Şeritçi**, Karışık (renk son eki `seritci`, TEAL); rapor sütunları/Toplu Döküm/Mesai Özeti/kiosk `TIP_KAYIT` döngüyle gelir — elle sütun YAZMA. Fiş Excel'de Şeritçi sütunları v456'da geldi (aşağıdaki «Fiş Excel yorum kuralları»); `pdks_fis_tip_kodlari()` artık kayıt defterinden, FM «Tümü» havuzu Şeritçi'yi KAPSAMAZ (`pdks_fis_fm_varsayilan_kodlar()`).
- **Kiosk tip ekranı 5 düğme:** `#giTipSec` popup'ı `max-height + overflow-y:auto`; `(max-height:820px),(max-width:767px)` altında sistem tipleri 2 kolon grid (Karışık + Vazgeç tam satır, markup değişmedi). YALNIZ bu popup — `<768px` genel kiosk kurallarına dokunma. Ölçüm: `pdks_kiosk_v293_smoke.js` (390×700 / 768×900 / 1280×720).
- **Geçmişe dönük fiyat:** `oran_ekle` kronolojik kuralı (yeni dönem mevcut en son başlangıçtan SONRA) DEĞİŞMEDİ. Yeni `pdks_faz8b_oran_baslangic_geriye_cek($rateId,$yeni,$gerekce,$user)` (Çavuş Ücretleri › Fiyat Geçmişi › «⏪ Başlangıcı geriye çek», `form=baslangic_geri`): YALNIZ `is_admin()`, gerekçe zorunlu, tarih ≥2020-01-01 ve ≤bugün, dönem çavuş+tipin EN ESKİ aktif dönemi olmalı; eklenen aralıkta BU TİPE ait kesin hakediş satırı varsa RED (başka tipin final'i engel DEĞİL); yalnız `valid_from` değişir; aralıktaki TASLAK hakedişler `needs_recalculation` (`pdks_faz8b_oran_taslak_isaretle()`); audit `rate_baslangic_geri`. `oran_ekle` de geçmiş tarihli başlangıçta taslakları işaretler (yanıtta `isaretlenen`). `pdks_hakedis.php`'ye SATIR SİLME eklenmez (cari static smoke korur).
- **Önizleme uyarısı (engel değil):** bir tipin iş tarihinde geçerli fiyatı yoksa fiş önizlemesi + Toplu İşlem önizlemesi "«Tip» için gg.aa.yyyy tarihinde geçerli fiyat YOK" der (`pdks_faz8j_fiyatsiz_tip_uyarilari()`); hakediş yine fail-closed durur.
- Test: `php scripts/pdks_seritci_smoke.php` · `pdks_oran_geri_cek_smoke.php` · `pdks_rampaci_smoke.php` · `pdks_fis_plan_smoke.php` (14b) · `pdks_fis_yaz_smoke.php` (N) · `node scripts/pdks_kiosk_v293_smoke.js` · `pdks_kiosk_renk_smoke.js`.


### Mesai Özeti (v313 → v314 taşındı)
Çavuşun kendi mesai sayfası **Mesai Detayı** (`gunluk_isci_puantaj_detay.php`), Kart Hareketleri'nin üstünde **📊 Mesai Özeti** (v313'te yanlışlıkla Günlük Puantaj listesine konmuştu; v314'te oradan KALDIRILDI — geri ekleme). Migration YOK, yeni yetki YOK.
- **Mesai Tanımı tablosu** sütunları SABİT (sahip kararı): İşçi · Tam · Yarım · Çift · 1. Saat · 2. Saat · 3. Saat · 4. Saat · 5+ Saat · Bekliyor · İçeride · Toplam; satırlar sistem tipleri (Kadın/Erkek/Rampacı) + Toplam. "N. Saat" = o kadar saat fazla mesai yapan İŞÇİ SAYISI (`PDKS_FAZ8B_OZET_FM_SUTUN`=5, son sütun 5 ve üzeri). Ayrıca Servis (Büyük/Küçük adet) ve Çalışma Saatleri (toleranslı toplam çalışma + toplam FM).
- **v318 — sayaç kartı KALDIRILDI** (sahip kararı): Mesai Detayı'ndaki Kadın/Erkek/Rampacı/Toplam Giriş/Toplam Çıkış/Eksik Çıkış kutuları gitti (geri ekleme); yerine tabloya **Eksik Çıkış** sütunu geldi (sıra: … Bekliyor · İçeride · Eksik Çıkış · Toplam). Çıkışsız dönem: mesai AÇIK → "İçeride", mesai KAPALI → "Eksik Çıkış" (`_s_status`). Durum rozeti (Açık Mesai/Tamamlandı) sayfa başlığında.
- **v319 — Bir gün geri / ileri** (Mesai Detayı, başlığın altı `.pdks-gun-nav`): AYNI çavuş + AYNI depodaki önceki/sonraki mesai günü (başka çavuş/depo sayılmaz). Aradaki günde mesai yoksa en yakın mesaiye gider, etikette "(3 gün sonra)" yazar; yoksa düğme pasif. Salt okunur bağlantı — hedef sayfa kendi depo/yetki kapılarını uygular. Test: `php scripts/pdks_gun_nav_smoke.php` (render: `PUANTAJ_GUN_NAV=1`).
- **v320 — "11 sa → 1 FM" şikâyeti (5 ajanlı inceleme):** hesap DOĞRU; eşik 10 sa idi (fiyat döneminde saat değeri). Kök tuzak: `cavus_fiyatlari.php` "Tam Yevmiye Saati"ni çavuşun o anki süresiyle ÖN-DOLDURUYOR ve her fiyat kaydı bunu kalıcı yazıyordu → artık BOŞ gelir (boş = NULL = mesainin kendi süresi; placeholder "boş = çavuş süresi (9 sa)"). GERİ ALMA. Mesai Özeti eşiğin KAYNAĞINI yazar (`fm_kaynak`: fm_fiyat / tam_fiyat / mesai) + Çavuş Ücretleri bağlantısı; açıklama örneği eşikten üretilir; kapalı mesaide çıkışsız satır "Eksik çıkış". Saat girdisi: tek haneli ondalık = ondalık saat ("9,5"/"9.5" → 9:30), iki hane = dakika ("9.30" → 9:30). Testler: `pdks_fm_senaryo_smoke.php` (5 ayar × 9 dönem, sınıflandırıcı = özet = hakediş) · `pdks_fm_onay_zincir_smoke.php`.
- **v320 — Saatleri Düzelt (geçmiş fiyat dönemi):** Çavuş Ücretleri › Fiyat Geçmişi her satırda "✏ Saatleri Düzelt" (native `dialog#cfSaatDuzelt`, POST `form=saat_duzelt` + CSRF + `require_pdks_hakedis('rates')`, dönemin çavuşa ait olduğu denetlenir) → `pdks_faz8b_oran_saat_duzelt()`: YALNIZ 5 saat kolonu (ücretlere dokunmaz), gerekçe zorunlu, dönem aralığında KESİN hakediş varsa red, taslaklara `needs_recalculation=1`, audit `saat_duzelt` (modül foreman_worker_rates). Yeni dönem eklemek geçmişi düzeltmediği için (dönem yalnız ileri tarihli açılır) bu yol var. Test: `php scripts/pdks_saat_duzelt_smoke.php`.
- **FM kuralı:** (v315 saat başı toleransıyla etkin süre) çavuşun mesai süresi (ör. 9 sa; fiyat döneminde FM başlangıcı varsa o) aşıldıktan sonra 15 dk tolerans, başlayan her saat yukarı — 10:11 → Tam + 1 sa, 12:00 → 3 sa, 9:15 → 0. Reddedilen FM sayılmaz; Çift günde çift eşiğinden sonraki onaylı saat. Tam/Yarım/Çift sınıfı hakedişle AYNI kuraldır (Tam ≥ mesai süresi; alttan tolerans YOK).
- **Hesap TEK yerde:** `pdks_faz8b_gun_mesai_ozeti()` (config/pdks_faz8b.php) her dönemi `pdks_faz8b_donem_siniflandir()`'dan geçirir — sayfada kendi süre/FM hesabı YAZMA. Servis: `pdks_servis_toplamlar_toplu()`. Faz 8B şeması yoksa özet gizli. Çıkışsız (içeride) ve atanmamış Karışık süre/FM'ye KATILMAZ.
- CSV/XLSX'e eklenmedi. Test: `php scripts/pdks_mesai_ozeti_smoke.php` · `PUANTAJ_FAZ8B=1 PUANTAJ_SERVIS=1 php scripts/pdks_puantaj_dialog_render.php`.

### Çavuş Toplu Döküm — Fazla Mesai + XLSX (v407)
`cavus_toplu_dokum.php` (+ `_yazdir.php`) her çavuş-gün satırında **Fazla Mesai** sütunu (N sa + "1 sa: 15 kişi · 2 sa: 3 kişi"), ay özetinde **Toplam FM (saat)** kutusu, yazdırmada aynısı (tfoot toplam FM). Migration YOK, yeni yetki YOK.
- **FM hesabı YALNIZ sınıflandırıcıda:** gösterim kuralı `pdks_faz8b_fm_goster($f)` (reddedilen 0; Çift günde `odenecek_fm_saat`) — `pdks_faz8b_gun_mesai_ozeti` de bunu çağırır. Ay verisi `pdks_faz8b_ay_fm_dagilimi($start,$end,$depo,$foremanId)` = TEK `pdks_faz8b_donem_sorgu` çağrısı (N+1 YOK; oturum başına `gun_mesai_ozeti` ÇAĞIRMA). Karışık/sistem dışı tip ve çıkışsız dönem atlanır. `pdks_rapor_cavus_toplu_dokum()` satırlara `fm_saat/fm_kisi/fm_dagilim` ekler (finansal kapıya BAĞLI DEĞİL); sayfalar/pdks_rapor.php'de FM hesabı YAZMA (test denetler).
- **XLSX kolu** (`?xlsx=1`, `render_header`'dan ÖNCE; `require_perm('reports.export')`, audit `export_audit`): düz `<a class="btn">📊 XLSX İndir</a>` Yazdır'ın yanında, `can('reports.export')` kapılı. **CSV EKLEME.** Hakediş/Para Birimi/Durum sütunları yalnız finansal yetkide; topla yalnız sayı sütunlarında (hakediş tutarı TOPLANMAZ). Renkler: koyu başlık, Kadın pembe / Erkek mavi / Rampacı turuncu, FM yeşil, gün bandı `#e2ecfa` (ekrandaki `$gNo/$gYeni` mantığı), gün başı üst çizgi.
- **`xlsx_olustur()` opsiyonel renk anahtarları** (verilmezse çıktı eskisiyle aynı): sütun `baslik_dolgu/baslik_yazi/dolgu`, blok `satir_bant/bant_dolgu/satir_ust_cizgi/ust_cizgi_renk/toplam_dolgu`; `xlsx_veri_stili()` önbellek anahtarı tip|dolgu|üst çizgi (satır başına `getStyle(range)` YOK).
- **v408 — FM sütunları 1. · 2. · 3. · 4. · 5+ Saat** (sahip isteği; Mesai Özeti ile aynı kural): her sütun o kadar saat FM yapan KİŞİ sayısı (0 soluk); `pdks_faz8b_fm_kovalari($fm_dagilim)` TEK kova kuralı (`PDKS_FAZ8B_OZET_FM_SUTUN`). Ekran/yazdırma/XLSX aynı sütunlar (XLSX: FM Toplam Saat + 5 sütun; eski "FM Kişi"/"FM Dağılımı" sütunları kalktı). Yazdırma tfoot kova toplamı.
- Test: `php scripts/pdks_toplu_dokum_fm_smoke.php` · `php scripts/pdks_toplu_dokum_xlsx_smoke.php` (gerçek sayfa alt süreçte).

### Çavuş Toplu Döküm — gün aralığı süzgeci (v618; migration YOK, yeni yetki YOK)
Sahip isteği: sayfa yine AYLIK açılır, ama Başlangıç/Bitiş günleri değiştirilip belirli gün aralığına bakılabilir.
- **TEK kural** `pdks_rapor_toplu_dokum_aralik($_GET)` (config/pdks_rapor.php): `ay` (varsayılan bu ay) → ayın tamamı; `bas`/`bit` (YYYY-AA-GG, `pdks_rapor_gecerli_gun`) verilirse o aralık — aylar arası olabilir, ters girilirse yer değişir, en çok `PDKS_RAPOR_TOPLU_DOKUM_MAX_GUN`=366 gün; yalnız biri verilirse diğeri ayın sınırı; `ay` verilmiş ama ne bas ne bit o ayda ise (JS'siz ay değişimi) ayın tamamı. Dönüş `ay` (= bas'ın ayı) · `bas` · `bit` · `tam_ay` · `etiket` ("11/2026" ya da "10.11.2026 – 20.11.2026").
- `pdks_rapor_cavus_toplu_dokum(..., $pdo, ?$bas, ?$bit)` — iki uç da geçerliyse ay yerine aralık (FM dağılımı da aynı aralık). Eski çağıranlar DEĞİŞMEDİ (puantaj çizelgesi vb. ay ile çağırır).
- Ekran: Ay · **Başlangıç** · **Bitiş** · Çavuş; Ay değişince satır içi betik bas/bit'i o ayın sınırlarına çeker (sonra oto-filtre gönderir). Aralık ayın tamamı değilse «↺ Tüm ay» bağlantısı. Ayın tamamında URL'lere bas/bit YAZILMAZ. Yazdır, XLSX (dosya adı `…_{bas}_{bit}.xlsx`, başlık etiketi, audit'e bas/bit), satır → kart dökümü ve detay(+yazdır) geri bağlantıları aralığı taşır. Yöntem B kapanış listesi de aralığa göre.
- Test: `php scripts/pdks_toplu_dokum_aralik_smoke.php` (42; `TD_DUMP=<dosya>` ekran HTML'ini Playwright için yazar).

### Çavuş Toplu Döküm — Yarım Gün sütunu + giriş/çıkış sütunları kalktı (v661; migration YOK, yeni yetki YOK)
Sahip şikâyeti: yarım gün çalışan kişi Toplu Döküm'de listelenmiyor, Kadın/Erkek sütununda Tam gibi görünüyordu.
- **Yarım Gün** sütunu (Toplam İşçi'nin HEMEN sağında, 1. Saat'ten önce; HEP görünür, 0 soluk) + özet kutusu; çok tipte soluk kırılım (`pdks_rapor_cift_tip_metni`). Toplam İşçi yarımları İÇERİR (AYNEN). Ekran · yazdırma (th + tfoot) · XLSX `Yarım Gün (kişi)` (SUBTOTAL) · kart dökümü detayı (+yazdır) kutusu (yalnız > 0).
- **TEK kaynak** `pdks_rapor_yarim_oturum_toplu($sessionIds,$tipIds,$pdo)` (config/pdks_rapor.php): ön süzgeç `approved_attendance_class='yarim'` (otomatik Yarım yok) + tek `pdks_faz8b_donem_sorgu`; sayılan = `etkin_sinif==='yarim'`, yevmiyesiz, çıkışlı (`toplam_dk` dolu), sistem tipi — Mesai Özeti «Yarım» ile AYNI kural (test eşitliği denetler). Onaylı Yarım ama süre Tam eşiğinde → Tam (sayılmaz); Yarım < 3 sa (ücret 0) yine Yarım sayılır. Tip id'leri `pdks_rapor_toplu_dokum_tip_idleri($pdo)`. Sayfalarda yarım hesabı/SQL YAZMA.
- **Kalkan sütunlar (sahip kararı, geri ekleme):** İlk Giriş · Son Çıkış · Eksik Çıkış (ekran tablo + özet kutusu, yazdırma tablo + tfoot + özet kutusu, XLSX) ve XLSX'teki **Çavuş Kodu**. Rapor fonksiyonu `ilk_giris/son_cikis/eksik_cikis` alanlarını HÂLÂ döner (puantaj çizelgesi kullanır). Kart dökümü detayı (kişi bazlı giriş/çıkış + Manuel Çıkış) DEĞİŞMEDİ.
- Ana tablo + Yöntem B tablosu `tablo-kart` (telefonda kart).
- Test: `php scripts/pdks_toplu_dokum_yarim_smoke.php` (39) · `pdks_toplu_dokum_{cift,servis,xlsx,fm,aralik}_smoke`.

### Çavuş Toplu Döküm — Servis Büyük / Küçük (v512 sürümüyle gelecek; sürüm artırılmadı, migration YOK)
Sahip isteği: Toplu Döküm raporlarında servis Büyük/Küçük ayrı listelensin (öncesinde servis HİÇ gösterilmiyordu; yalnız Hakediş toplamına gömülüydü).
- **TEK kaynak** `pdks_rapor_servis_oturum_toplu($sessionIds,$finansal,$pdo)` (config/pdks_rapor.php): adet = `daily_session_services` (iptal hariç, `pdks_servis_toplamlar_toplu` ile AYNI kural, oturum başına, tek sorgu); tutar (yalnız finansal yetkide) = hakedişin DONDURULMUŞ `SERVIS_BUYUK/KUCUK` satırı `line_total`. `pdks_rapor_cavus_toplu_dokum()` satırlara `servis_buyuk/kucuk` (adet) + `servis_buyuk/kucuk_tutar` (string|null) ekler. Sayfalarda servis hesabı/SQL YAZMA (test denetler).
- **Gösterim:** ayda en az 1 servis varsa "Servis — Büyük" / "Servis — Küçük" sütunları (Toplam İşçi'nin yanında, adet; finansal yetkide altında tutar + para birimi) + özet kutuları; servissiz ayda sütun açılmaz. Ekran, yazdırma (tfoot adet toplamı), XLSX (adet sütunları SUBTOTAL, tutar sütunları 'tutar' tipi ve TOPLANMAZ — para birimleri karışabilir), kart dökümü detayı + yazdırması (yalnız adet kutuları). **Toplam İşçi servisi İÇERMEZ.** Hakediş sütunu zaten servisi içerir (total_amount) → rapor toplamı = hakediş toplamı korunur; tutarı yeniden hesaplama.
- Adet canlıdır (taslak bayatsa hakediş satırından sapabilir; tutar donmuş satırdan gelir — taslak yeniden hesaplanınca eşitlenir). CSS eklenmedi (tablo `.table-wrap` içinde).
- Test: `php scripts/pdks_toplu_dokum_servis_smoke.php` (42; gerçek servis girişi + gerçek hakediş + gerçek sayfalar alt süreçte). `TD_DUMP=<dosya>` ekran HTML'ini Playwright ölçümü için yazar.

### Saat Başı Toleransı (v315 → v317)
Sahip kararı (v317 kesin kural): `pdks_faz8b_sure_karari()` süreyi ham değil **etkin** saatlerle hesaplar
(`pdks_faz8b_saat_basi()` / `pdks_faz8b_etkin_saatler()`): giriş VE çıkış tam saate **±15 dk** (önce de sonra da) yakınsa
o tam saate çekilir — **07:57 → 08:00 · 08:14 → 08:00 · 16:46 → 17:00 · 17:13 → 17:00**; 15 dk'dan uzaksa (07:44, 08:16,
16:44, 17:16) dokunulmaz. 08:02–17:00 = 9 sa Tam; 07:57–17:16 = 9 sa 16 dk → FM 1; 08:16–16:44 = 8 sa 28 dk → karar bekler.
Saat KİLİDİ DEĞİL (08-17/09-18/12-21 aynı çalışır). Ham kart kayıtları DEĞİŞMEZ. (v315 yalnız erken giriş/geç çıkışı,
v316 ek bir kısaltma koruması yuvarlıyordu — v317'de ikisi de bu simetrik kurala indirildi, GERİ EKLEME.)
- TEK yer sınıflandırıcı olduğu için Tam/FM/Çift, hakediş, Mesai Değerlendirme, Mesai Tanımı, Mesai Özeti hepsi
  kendiliğinden etkilenir. `toplam_dk` = etkin süre; `ham_dk`, `giris_etkin`, `cikis_etkin` ayrıca döner. Kesin
  (final) hakedişler donmuştur, değişmez; taslaklar yeniden hesaplanınca yeni kuralı alır.
- Ekran süresi: `pdks_faz8b_sure_metni()` → "9s 00dk (ham 9s 16dk)"; Mesai Detayı Süre sütunu da etkin süre + `.pdks-sure-ham` notu.
- Test: `php scripts/pdks_saat_basi_tolerans_smoke.php`.

### Çift Yevmiye — rapor görünürlüğü ve kalıntı temizliği (v523)
- Sahip kararları (13.11.2026): çift = Tam × 2, saat ekranlarında 9 sa / FM 0 (18 sa eşdeğeri YOK), çift kişinin 9 sa üstü FM'si ÖDENMEZ, Yöntem B'de çift gün 1 kişi-gün.
- Toplu Döküm: tek "Çift Yevmiye" sütunu (Toplam İşçi'den sonra, Servis'ten önce) + çok tipte soluk kırılım; tek kaynak `pdks_rapor_cift_oturum_toplu()` (config/pdks_rapor.php; ön süzgeç SQL + tek `pdks_faz8b_donem_sorgu`, N+1 yok). Toplam İşçi = COUNT(p.id) AYNEN (çiftleri içerir). Çiftsiz ayda sütun açılmaz. Ekran/yazdır/XLSX/detay/detay yazdır.
- Çavuş Ekstresi: kırılımda `cift` sayacı (donmuş `attendance_class_snapshot='cift'`), ekranda "Kadın 37 (5 çift)"; XLSX'te satır toplamı Yarım (kişi) / Çift Yevmiye (kişi) sütunları (yalnız o sınıf varsa).
- Dikkat: Toplu Döküm çift sayısı CANLI dönemden, Ekstre DONMUŞ hakedişten gelir; kesinleşmeden sonra bayrak değişirse farklı görünebilir.
- K5: Tam fiyatı yokken çift kişide eksik mesajı "… — Tam Mesai fiyatı yok (çift yevmiye Tam × 2 ödenir)".
- K6: Fiyat Geçmişi'nde eski `double_day_*` → "devre dışı (v503)" (eski değer title'da); POST `double_day_*` okumaları ve `data-cift*` kaldırıldı. Doğrulayıcı/`oran_ekle` double_day dalı testlerle sabit — SİLME. Mesai Değerlendirme'deki ölü "Çift adayı"/"Çift sonrası FM" dalları kaldırıldı.
- Test: `php scripts/pdks_toplu_dokum_cift_smoke.php` · `pdks_cari_smoke` · `pdks_cift_isaret_smoke` · `node scripts/pdks_cavus_fiyat_smoke.js`

### Servis Hesabı — servisçi cari, çavuştan AYRI (v532; migration ÇALIŞTIRILMADI, açık GO bekler)
Sahip kararı: servisçi ile ayrı hesaplaşılır. Servis GİRİŞİ ve FİYATI aynen (Mesai Detayı › Servis Ücreti, Çavuş Ücretleri › Servis Ücreti) ama tutar çavuş hakedişine/bakiyesine **YAZILMAZ**: `PDKS_SERVIS_HAKEDISTE=false` (config/pdks_servis.php; `pdks_servis_hakedis_satirlari` boş döner; true = eski davranış, testler `pdks_servis_smoke`/`pdks_toplu_dokum_servis_smoke` başında true tanımlar). Fiyatsız servis artık hakedişi DURDURMAZ.
- `servis_hesabi.php` (+ `config/pdks_servis_hesap.php`): ay/çavuş filtreli günlük döküm (adet × o gün geçerli fiyat, CANLI türetilir), servisçi ödeme defteri `servis_odemeleri` (DEĞİŞMEZ; yalnız gerekçeli iptal, SİLME YOK; kendi migrate çifti, yalnız migrate.php «Servis Ödemeleri» kartı) ve bakiye (servis − geçerli ödeme, para birimi ayrı). Yetki: `foreman_accounts` (görme) / `foreman_payments` (ödeme/iptal); rol matrisi rotası eklendi. Kart Personel Takibi ana sayfasında (`home-card-ek`).
- **Çift ödeme koruması:** v532 ÖNCESİ KESİN hakedişte `SERVIS_*` satırı olan mesai "çavuş hakedişinde ödendi" diye işaretlenir, servisçi bakiyesine KATILMAZ. Taslak hakedişteki bayat servis satırı yeniden hesaplanınca düşer.
- Toplu Döküm servis adedi aynen; tutarı yalnız eski dondurulmuş satırlardan gelir (yeni servis tutarı Servis Hesabı'nda).
- **v662 (Servis Hesabı ekranı):** üstte **Çavuş Toplamları** (`pdks_servis_hesap_cavus_ozet($satirlar)`: çavuş×para başına gün/büyük/küçük/tutar; `hakedis_eski` gün adet/tutara GİRMEZ, `eski_kurus`'ta durur) + altta **Günlük Döküm** gün bandlı (`sv-g0/sv-g1/sv-gyeni`, Toplu Döküm deseni; telefonda bant kartın tamamını boyar); iki tablo `tablo-kart`. Açık temada sabit renk yok (kutular `var(--card)`, etiket `var(--muted)`). **XLSX** (`?xlsx=1`, `reports.export`, render_header'dan önce; iki blok, Çavuş Kodu YOK, tutar yalnız tek para biriminde toplanır; `export_audit('pdks','servis_hesabi',…)`). Test: `scripts/servis_hesabi_ui_smoke.php` (`SH_DUMP=<dosya>` ekran HTML'i).
- Test: `php scripts/pdks_servis_hesap_smoke.php` (23).

### Çavuş Toplu Döküm — Günlük İşçi çizelgesi kopyası (v669; migration YOK, yeni yetki YOK)
Sahip isteği: Aylık Puantaj › Günlük İşçi tablosunun kopyası Toplu Döküm'de özet kutusunun ÜSTÜNDE. `pc_gunluk_blok_ciz($tablo,$ay)` (config/puantaj_cizelgesi.php; salt okunur, ≥768px ızgara + <768px çavuş listesi) — veri ekstra sorgu YOK: sayfanın `$satirlar`'ından `pc_tablo_gunluk_kur($ay,$satirlar)`; seçili çavuş/depo/gün aralığı süzgeci aynen geçerli (ay dışı satırlar çizelgeye girmez). `puantaj_cizelgesi.css` sayfaya eklenir (`.pc-gomulu` sığdırma yapmaz; `puantaj_cizelgesi.js` yüklenmez). Toplu Döküm sayfasını harness eden smoke'larda `puantaj_cizelgesi` require beyaz listesindedir.

**v669 (devam):** Toplu Döküm sayfasına **👥 Toplu İşlem** düğmesi (yalnız yönetici + aktif depo + faz8j şeması; Günlük Puantaj'daki `_puantaj_toplu.php` penceresi + `_puantaj_toplu_ajax.php` uçları AYNEN, uçlar `cavus_toplu_dokum.php?ajax=toplu_onizle|toplu_ekle`; çavuş pencerede seçilir, tarih varsayılanı bugün). Pencerede **Açıklama alanı KALKTI** (istek `note` hep boş), **Ekleme nedeni tek satır `<input id="tpReason">`**, **Servis** Servis Ücreti penceresindeki `sv-sayac` görünümünde (− / sayı / +; ids `tpSvBuyuk`/`tpSvKucuk` aynı; fiyat satırı yalnız `$topluServisFiyat` verilince — Mesai Detayı'nda verilir). Toplu Döküm **satırları artık Mesai Detayı'na** (`gunluk_isci_puantaj_detay.php?id=<session_id>`) gider; kart dökümü sayfaları (`cavus_toplu_dokum_detay.php`) yerinde durur. Toplu Döküm sayfasını harness eden smoke'larda `pdks_faz8j` + `puantaj_cizelgesi` require beyaz listesindedir.
