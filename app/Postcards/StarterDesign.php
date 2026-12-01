<?php

namespace App\Postcards;

use App\Enums\PostcardSize;
use App\Models\Brand;

/**
 * The built-in postcard layout: a brand's details plus a few fields become
 * print-ready HTML for Lob (front + back), at the card size with 1/8" bleed.
 *
 * - Front: brand colour (or a photo on top), the headline, the offer, the
 *   phone number.
 * - Back: brand, short text, call to action, phone, website, return address,
 *   all on the LEFT; the right side stays blank because Lob prints the
 *   "Current Resident" address block and postage there.
 * - "{street}" in the headline or text becomes Lob's {{street}} merge
 *   variable: each home sees its own street ("...on Maple Ave").
 * - Every text value is HTML-escaped; photos must be https. Fonts are
 *   Helvetica/Arial, which Lob's renderer always has.
 */
final class StarterDesign
{
    /** Card size with bleed, in inches. */
    public const DIMENSIONS = ['4x6' => [6.25, 4.25], '6x9' => [9.25, 6.25], '6x11' => [11.25, 6.25]];

    /** Back: width kept clear on the right for Lob's address block and postage. */
    public const CLEAR_RIGHT = ['4x6' => 3.6, '6x9' => 4.6, '6x11' => 4.6];

    /** Lob's limit for an HTML front/back. */
    public const MAX_HTML = 10000;

    public const FIELDS = [
        'headline' => 70, 'offer' => 60, 'body' => 280, 'cta' => 50, 'phone' => 20, 'website' => 60,
    ];

    public const SAMPLE_STREET = 'Maple Ave';

    /**
     * @param  array<string, string|null>  $f  starter fields
     */
    public static function html(string $side, PostcardSize $size, array $f, Brand $brand, bool $preview = false): string
    {
        [$w, $h] = self::DIMENSIONS[$size->value];
        $s = $w / 9.25; // scale relative to 6x9
        $color = self::color($f['color'] ?? null, $brand->primary_color);
        $t = fn (string $key) => self::text($f[$key] ?? '', $preview);

        $css = '*{margin:0;padding:0;box-sizing:border-box}'
            ."body{width:{$w}in;height:{$h}in;font-family:Helvetica,Arial,sans-serif;color:#111}"
            .".p{position:relative;width:{$w}in;height:{$h}in;overflow:hidden}";

        if ($side === 'front') {
            $photo = self::photo($f['photo_url'] ?? null);
            $band = $photo ? 'top:'.round($h * 0.55, 2).'in' : 'top:0';
            $body = ($photo ? '<div style="position:absolute;left:0;top:0;width:100%;height:'.round($h * 0.58, 2).'in;background:url(\''.$photo.'\') center/cover"></div>' : '')
                ."<div style=\"position:absolute;left:0;right:0;bottom:0;{$band};background:{$color};color:#fff;padding:".round(0.4 * $s, 2).'in '.round(0.45 * $s, 2).'in">'
                .'<div style="font-size:'.round(($photo ? 26 : 38) * $s).'pt;font-weight:bold;line-height:1.1">'.$t('headline').'</div>'
                .($t('offer') !== '' ? '<div style="display:inline-block;margin-top:'.round(0.15 * $s, 2).'in;background:#fff;color:'.$color.';font-weight:bold;font-size:'.round(16 * $s).'pt;padding:'.round(0.06 * $s, 2).'in '.round(0.15 * $s, 2).'in;border-radius:'.round(0.08 * $s, 2).'in">'.$t('offer').'</div>' : '')
                .'<div style="position:absolute;left:'.round(0.45 * $s, 2).'in;bottom:'.round(0.38 * $s, 2).'in;font-size:'.round(13 * $s).'pt;opacity:.95">'.e($brand->name).'</div>'
                .'<div style="position:absolute;right:'.round(0.45 * $s, 2).'in;bottom:'.round(0.32 * $s, 2).'in;font-size:'.round(22 * $s).'pt;font-weight:bold">'.$t('phone').'</div>'
                .'</div>';
        } else {
            $left = $w - self::CLEAR_RIGHT[$size->value];
            $pad = round(0.4 * $s, 2);
            $body = '<div style="position:absolute;left:0;top:0;bottom:0;width:'.round($left, 2).'in;padding:'.$pad.'in;border-right:'.round(0.04 * $s, 2).'in solid '.$color.'">'
                .'<div style="font-size:'.round(16 * $s).'pt;font-weight:bold;color:'.$color.'">'.e($brand->name).'</div>'
                .($t('body') !== '' ? '<div style="margin-top:'.round(0.15 * $s, 2).'in;font-size:'.round(11 * $s).'pt;line-height:1.35">'.nl2br($t('body')).'</div>' : '')
                .($t('cta') !== '' ? '<div style="margin-top:'.round(0.18 * $s, 2).'in;font-size:'.round(12 * $s).'pt;font-weight:bold">'.$t('cta').'</div>' : '')
                .'<div style="margin-top:'.round(0.08 * $s, 2).'in;font-size:'.round(20 * $s).'pt;font-weight:bold;color:'.$color.'">'.$t('phone').'</div>'
                .($t('website') !== '' ? '<div style="font-size:'.round(10 * $s).'pt">'.$t('website').'</div>' : '')
                .'<div style="position:absolute;left:'.$pad.'in;bottom:'.$pad.'in;font-size:'.round(7.5 * $s, 1).'pt;color:#555;line-height:1.3">'
                .nl2br(e(trim((string) $brand->return_address))).'</div>'
                .'</div>'
                .($preview ? '<div style="position:absolute;right:'.round(0.3 * $s, 2).'in;bottom:'.round(0.3 * $s, 2).'in;width:'.round(self::CLEAR_RIGHT[$size->value] - 0.6, 2).'in;height:'.round(2.4 * min(1, $s * 1.1), 2).'in;border:1px dashed #999;color:#999;font-size:9pt;padding:6px">Lob prints here:<br><b>Current Resident</b><br>14 MAPLE AVE<br>PARSIPPANY NJ 07054<br>+ postage</div>' : '');
        }

        return '<html><head><meta charset="UTF-8"><style>'.$css.'</style></head><body><div class="p">'.$body.'</div></body></html>';
    }

    /** "14 N MAIN ST" -> "N Main St" (the {street} merge value; no house number). */
    public static function streetName(?string $siteAddress): string
    {
        $street = trim((string) preg_replace('/^\S*\d\S*\s+/', '', trim((string) $siteAddress)));

        return $street === '' ? 'your street' : ucwords(strtolower($street));
    }

    private static function text(string $value, bool $preview): string
    {
        $escaped = e(trim($value));

        return str_replace('{street}', $preview ? self::SAMPLE_STREET : '{{street}}', $escaped);
    }

    private static function color(?string $color, ?string $fallback): string
    {
        foreach ([$color, $fallback] as $c) {
            if (is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c)) {
                return $c;
            }
        }

        return '#0f4c81';
    }

    private static function photo(?string $url): ?string
    {
        $url = trim((string) $url);

        return str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) && ! preg_match('/[\'"()\s<>\\\\]/', $url) ? $url : null;
    }
}
