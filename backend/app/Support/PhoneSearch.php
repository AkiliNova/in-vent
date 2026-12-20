<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * Finding a buyer by the number they paid from.
 *
 * Phone numbers reach us in whatever shape the buyer typed. In production the
 * same column holds `+254712345678`, `0712345678`, `712345678` and worse, so a
 * plain `LIKE %0712345678%` matches the one shape and silently misses the rest
 * — which is exactly the moment somebody is standing at the gate saying they
 * paid.
 *
 * Every Kenyan shape ends in the same nine digits, so that is what we match on.
 */
class PhoneSearch
{
    /** Kenyan subscriber numbers are nine digits after the country code. */
    protected const SIGNIFICANT = 9;

    /**
     * The digits to search for, or null when the term is not phone-shaped.
     *
     * Short terms are rejected deliberately: "07" would match half the table
     * and bury the name and reference matches the same box also serves.
     */
    public static function needle(?string $term, int $minimum = 7): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $term);

        if (strlen($digits) < $minimum) {
            return null;
        }

        return substr($digits, -self::SIGNIFICANT);
    }

    /**
     * Add a phone clause to a search group when the term looks like a number.
     *
     * @param  Builder  $query  the inner `where` group
     */
    public static function apply($query, ?string $term, string $column = 'buyer_phone'): void
    {
        if ($needle = self::needle($term)) {
            $query->orWhere($column, 'like', '%'.$needle);
        }
    }
}
