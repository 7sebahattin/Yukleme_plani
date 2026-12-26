/* Mal Kabul Fişi: grupların brüt / dara / net payı — formdaki canlı hesap.
 * config/helpers.php › kantar_grup_dist() ile BİREBİR aynı kural (kayıt ekranı = fiş detayı = rapor); biri değişirse diğeri de değişir.
 * - Brütü elle girilen grup o kiloyu alır; kalan brüt, elle girilmeyenlere seçime göre (kasa ya da palet sayısıyla) bölünür.
 * - Seçilen sayı bu grupların HİÇBİRİNDE yoksa diğerine göre bölünür (kilo kaybolmaz); ikisi de yoksa brüt dağıtılmaz (birim '').
 * - Özel dara: kasa ya da palet darasından biri doluysa grubun İKİ darası da kendi değeridir (boş = 0); ikisi de boşsa genel dara. */
(function (kok) {
    'use strict';
    /** gruplar: [{palet, kasa, brut, kasaDara, paletDara}] (sayı) → {birim:'kasa'|'palet'|'', bosPay:[grup sırası…], satirlar:[{brut,dara,net,elle}]} */
    function hesapla(gruplar, brut, kasaDaraU, paletDaraU, dagitim) {
        var elleTop = 0, kasaTop = 0, paletTop = 0;
        gruplar.forEach(function (g) {
            if (g.brut > 0) { elleTop += g.brut; return; }
            kasaTop += g.kasa; paletTop += g.palet;
        });
        var birim = dagitim === 'palet' ? (paletTop > 0 ? 'palet' : (kasaTop > 0 ? 'kasa' : ''))
                                        : (kasaTop > 0 ? 'kasa' : (paletTop > 0 ? 'palet' : ''));
        var top = birim === 'palet' ? paletTop : kasaTop;
        var pay = birim ? Math.max(0, brut - elleTop) / top : 0;
        var bosPay = [];
        var satirlar = gruplar.map(function (g, i) {
            var elle = g.brut > 0, say = birim === 'palet' ? g.palet : g.kasa;
            var ozel = g.kasaDara > 0 || g.paletDara > 0;
            var b = elle ? g.brut : (birim ? say * pay : 0);
            var d = g.palet * (ozel ? g.paletDara : paletDaraU) + g.kasa * (ozel ? g.kasaDara : kasaDaraU);
            if (!elle && birim && say <= 0 && (g.kasa > 0 || g.palet > 0)) bosPay.push(i);
            return { brut: b, dara: d, net: Math.max(0, b - d), elle: elle };
        });
        return { birim: birim, bosPay: bosPay, satirlar: satirlar };
    }
    var api = { hesapla: hesapla };
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    else kok.KantarDagit = api;
})(typeof window !== 'undefined' ? window : this);
