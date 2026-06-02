<?php

namespace App\Support;

/**
 * Tiny string normalizer used to make text comparisons survive the
 * smart-quote / curly-quote variation that WordPress applies on import.
 *
 * Stories imported from WP have their titles converted to typographer's
 * quotes (e.g. `Emperor's` → `Emperor'\u{2019}s`, `"Older Sister"` →
 * `\u{201C}Older Sister\u{201D}`), but Categories were created on a
 * different path where the same words use plain ASCII apostrophes and
 * quotes. Without normalising, exact-match lookups fail.
 *
 * Add other normalisations here as we hit them (e.g. trimming whitespace,
 * collapsing internal whitespace, NFC unicode normalisation).
 */
class TextNormalizer
{
    /**
     * Replace curly/smart quotes with their straight ASCII equivalents so
     * `Emperor\u{2019}s` and `Emperor's` compare as equal.
     */
    public static function quotes(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return strtr($value, [
            "\u{2018}" => "'",   // LEFT SINGLE QUOTATION MARK
            "\u{2019}" => "'",   // RIGHT SINGLE QUOTATION MARK (apostrophe)
            "\u{201C}" => '"',   // LEFT DOUBLE QUOTATION MARK
            "\u{201D}" => '"',   // RIGHT DOUBLE QUOTATION MARK
            "\u{2032}" => "'",   // PRIME (sometimes used as apostrophe)
            "\u{2033}" => '"',   // DOUBLE PRIME
        ]);
    }
}
