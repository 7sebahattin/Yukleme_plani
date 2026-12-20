<?php
// =========================================================
// config/whatsapp_config.php — WhatsApp beyan ayrıştırması: yapay zekâ AYARI (sabitler)
//
// v683 (sahip kararı): eski Evolution API "WhatsApp Senkron" modülü kaldırıldı; Evolution / webhook /
// grup listesi sabitleri silindi. Mesajlar şirket sunucusundaki WhatsApp Dinleyici'den gelir.
//
// Gizli değerler depoya GİRMEZ: config/local.php (gitignore'lu) içinde define('AI_API_KEY', '…');
// ya da ortam değişkeni. Panelden (WhatsApp Beyan › Ayarlar) kaydedilen sağlayıcı/anahtar bunları ezer.
//
// Sabitler:
//   AI_PROVIDER   'groq' | 'gemini'                                   (varsayılan groq)
//   AI_API_KEY    Groq / Google AI Studio anahtarı                    (varsayılan '')
//   AI_MODEL      Model adı (groq: openai/gpt-oss-120b, gemini: gemini-3.5-flash-lite)
//   AI_YEDEK_API_KEY  v686: DİĞER sağlayıcının anahtarı (groq birincilse Gemini, gemini birincilse Groq)  (varsayılan '')
// =========================================================
declare(strict_types=1);

if (!defined('AI_API_KEY') && is_file(__DIR__ . '/local.php')) {
    require_once __DIR__ . '/local.php';
}

/** Ortam değişkeni (boş/yoksa varsayılan). */
function wa_env(string $ad, string $varsayilan = ''): string
{
    $v = getenv($ad);
    return ($v === false || $v === '') ? $varsayilan : (string)$v;
}

if (!defined('AI_PROVIDER')) {
    $__p = strtolower(wa_env('AI_PROVIDER', 'groq'));
    define('AI_PROVIDER', in_array($__p, ['groq', 'gemini'], true) ? $__p : 'groq');
    unset($__p);
}
if (!defined('AI_API_KEY'))  define('AI_API_KEY', wa_env('AI_API_KEY'));
// v686: diğer sağlayıcının anahtarı (birincil limit dolunca / hata verince otomatik geçilir; sağlayıcı = birincilin tersi)
if (!defined('AI_YEDEK_API_KEY')) define('AI_YEDEK_API_KEY', wa_env('AI_YEDEK_API_KEY'));
if (!defined('AI_MODEL'))    define('AI_MODEL', wa_env('AI_MODEL', AI_PROVIDER === 'gemini' ? 'gemini-3.5-flash-lite' : 'openai/gpt-oss-120b'));

/** Sağlayıcıya göre varsayılan model (panelden sağlayıcı değişince AI_MODEL başka sağlayıcıya ait kalmasın). */
function wa_varsayilan_model(string $saglayici): string
{
    return $saglayici === 'gemini' ? 'gemini-3.5-flash-lite' : 'openai/gpt-oss-120b';
}

/** Sağlayıcının kapattığı modeller (HTTP 404 "model does not exist" / yeni kullanıcıya kapalı) → güncel varsayılana yönlendirilir. */
function wa_kapali_model_mi(string $model): bool
{
    return (bool)preg_match('#^(meta-llama/llama-4-|qwen/qwen3-32b$|llama-3\.[13]-|llama3-|gemma2-|deepseek-r1-distill|moonshotai/kimi-k2-instruct|gemini-1\.|gemini-2\.0-|gemini-2\.5-(flash|pro)$)#', $model);
}

/**
 * Etkin AI modeli: sabitteki model, sabitteki sağlayıcıyla uyumluysa o; panelden sağlayıcı değiştirilmişse
 * (sabit başka sağlayıcıya aitse) yeni sağlayıcının varsayılan modeli.
 */
function wa_etkin_model(string $saglayici): string
{
    if ($saglayici === AI_PROVIDER && !wa_kapali_model_mi((string)AI_MODEL)) return AI_MODEL;
    return wa_varsayilan_model($saglayici);
}

/** v686: birincil sağlayıcının yedeği (diğeri). */
function wa_yedek_saglayici(string $birincil): string
{
    return $birincil === 'gemini' ? 'groq' : 'gemini';
}
