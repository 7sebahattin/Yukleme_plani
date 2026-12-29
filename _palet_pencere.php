<?php
// =========================================================
// _palet_pencere.php — Palet ekleme / düzenleme penceresi (v700'de _form.php'den ayrıldı; yalnız include).
// Kullananlar: _form.php (Kayıt Ekle / Düzenle, Çıkma) ve record_view.php?sebo=REF (ypsf_pencere_formu: palet fişi satırına tıklayınca).
// Davranış: assets/app.js (openModal / saveModal). Seçmeli alanlar aramaliSecim() ile yazarak aranır; <select> değer deposudur.
// v700 (sahip isteği): Cinsi ve Size kutuları yok; düzenlenen paletin kayıtlı Cinsi / Size değeri korunur.
// =========================================================
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
?>
<div id="pmOverlay" class="pm-overlay" style="display:none" role="dialog" aria-modal="true" aria-labelledby="pmTitle">
  <div class="pm-dialog pm-palet pt">
    <div class="pm-header">
      <h2 class="pm-title" id="pmTitle">Yeni Palet Ekle</h2>
      <button type="button" class="pm-close" id="pmClose" aria-label="Kapat">✕</button>
    </div>
    <div class="pm-body">
      <div class="pm-grid">
        <label class="pm-label">
          <span>Palet No</span>
          <input type="text" id="pmPaletNo" placeholder="Palet No">
        </label>
        <div class="pm-label">
          <span>Depo <span class="req">*</span></span>
          <select id="pmDepo" data-zorunlu aria-label="Depo"><option value="">-- Depo seçiniz --</option></select>
        </div>
        <div class="pm-label">
          <span>Palet Tipi <span class="req">*</span></span>
          <select id="pmPaletTipi" data-zorunlu aria-label="Palet Tipi"><option value="">-- palet tipi seçiniz --</option></select>
        </div>
        <div class="pm-label">
          <span>Kasa Cinsi <span class="req">*</span></span>
          <select id="pmKasaCinsi" data-zorunlu aria-label="Kasa Cinsi"><option value="">-- kasa cinsi seçiniz --</option></select>
        </div>
        <div class="pm-label pm-span2">
          <span>Ürün</span>
          <select id="pmUrunCinsi" aria-label="Ürün"><option value="">-- ürün seçiniz --</option></select>
        </div>
      </div>

      <!-- Kasa adeti · Brüt · Dara · Net: her genişlikte tek satır (Dara ve Net canlı hesap) -->
      <div class="pm-tartim">
        <label class="pm-label">
          <span>Kasa Adeti <span class="req">*</span></span>
          <input type="text" inputmode="numeric" id="pmKasaAdeti" class="num kasa-adeti" placeholder="0">
        </label>
        <label class="pm-label">
          <span>Brüt KG <span class="req">*</span></span>
          <input type="text" inputmode="decimal" id="pmBrutKg" class="num brut-kg" placeholder="0">
        </label>
        <div class="pm-label">
          <span>Dara KG</span>
          <output class="pm-sonuc" id="pmDara">0</output>
        </div>
        <div class="pm-label">
          <span>Net KG</span>
          <output class="pm-sonuc pm-sonuc-net" id="pmNet">0</output>
        </div>
      </div>

      <!-- Ek malzemeler: tek satır, düğmeyle açılır -->
      <div class="materials-block">
        <div class="materials-block-head">
          <span>Ek malzemeler / dara kalemleri</span>
          <button type="button" class="btn btn-sm" id="pmAddMaterial">+ Malzeme Ekle</button>
        </div>
        <div id="pmMaterialsList" class="mat-selected-list"></div>
        <div id="pmMatTableWrap" class="mat-table-wrap table-wrap" style="display:none">
          <table class="mat-pick-table" id="pmMatTable">
            <thead>
              <tr>
                <th>Malzeme Cinsi</th>
                <th>Malzeme Adı</th>
                <th>Adet</th>
                <th class="mat-col-act"></th>
              </tr>
            </thead>
            <tbody id="pmMatTbody"></tbody>
          </table>
          <div class="mat-table-foot">
            <button type="button" class="btn btn-sm btn-ghost mat-add-extra-row" id="pmAddMatRow">+ Satır Ekle</button>
          </div>
        </div>
      </div>
      <div class="pm-hata" id="pmHata" role="alert" hidden></div>
    </div>
    <div class="pm-footer">
      <button type="button" class="btn btn-danger pm-del-btn" id="pmDelete" style="display:none">✕ Paleti Sil</button>
      <button type="button" class="btn btn-ghost" id="pmCancel">İptal</button>
      <button type="button" class="btn btn-primary" id="pmSave">Kaydet</button>
    </div>
  </div>
</div>
