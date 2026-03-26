<?php

/**
 * @file plugins/generic/editorialAnalytics/classes/CountryLookup.php
 *
 * @brief ISO 3166-1 alpha-2 country code to name mapping + regex extraction.
 */

namespace APP\plugins\generic\editorialAnalytics\classes;

class CountryLookup
{
    private static array $countries = [
        'AF' => 'Afghanistan', 'AL' => 'Albania', 'DZ' => 'Algeria', 'AE' => 'United Arab Emirates',
        'AR' => 'Argentina', 'AM' => 'Armenia', 'AU' => 'Australia', 'AT' => 'Austria', 'AZ' => 'Azerbaijan',
        'BH' => 'Bahrain', 'BD' => 'Bangladesh', 'BY' => 'Belarus', 'BE' => 'Belgium', 'BJ' => 'Benin',
        'BO' => 'Bolivia', 'BA' => 'Bosnia and Herzegovina', 'BW' => 'Botswana', 'BR' => 'Brazil',
        'BN' => 'Brunei', 'BG' => 'Bulgaria', 'BF' => 'Burkina Faso', 'KH' => 'Cambodia',
        'CM' => 'Cameroon', 'CA' => 'Canada', 'CL' => 'Chile', 'CN' => 'China', 'CO' => 'Colombia',
        'CD' => 'Congo', 'CR' => 'Costa Rica', 'HR' => 'Croatia', 'CU' => 'Cuba', 'CY' => 'Cyprus',
        'CZ' => 'Czech Republic', 'DK' => 'Denmark', 'EC' => 'Ecuador', 'EG' => 'Egypt',
        'SV' => 'El Salvador', 'EE' => 'Estonia', 'ET' => 'Ethiopia', 'FI' => 'Finland',
        'FR' => 'France', 'GA' => 'Gabon', 'GE' => 'Georgia', 'DE' => 'Germany', 'GH' => 'Ghana',
        'GR' => 'Greece', 'GT' => 'Guatemala', 'GN' => 'Guinea', 'HN' => 'Honduras', 'HK' => 'Hong Kong',
        'HU' => 'Hungary', 'IS' => 'Iceland', 'IN' => 'India', 'ID' => 'Indonesia',
        'IQ' => 'Iraq', 'IR' => 'Iran', 'IE' => 'Ireland', 'IL' => 'Israel',
        'IT' => 'Italy', 'JM' => 'Jamaica', 'JP' => 'Japan', 'JO' => 'Jordan', 'KZ' => 'Kazakhstan',
        'KE' => 'Kenya', 'KR' => 'South Korea', 'KW' => 'Kuwait', 'KG' => 'Kyrgyzstan',
        'LA' => 'Laos', 'LV' => 'Latvia', 'LB' => 'Lebanon', 'LY' => 'Libya', 'LT' => 'Lithuania',
        'LU' => 'Luxembourg', 'MG' => 'Madagascar', 'MW' => 'Malawi', 'MY' => 'Malaysia',
        'ML' => 'Mali', 'MT' => 'Malta', 'MX' => 'Mexico', 'MD' => 'Moldova', 'MN' => 'Mongolia',
        'ME' => 'Montenegro', 'MA' => 'Morocco', 'MZ' => 'Mozambique', 'MM' => 'Myanmar',
        'NA' => 'Namibia', 'NP' => 'Nepal', 'NL' => 'Netherlands', 'NZ' => 'New Zealand',
        'NI' => 'Nicaragua', 'NE' => 'Niger', 'NG' => 'Nigeria', 'MK' => 'North Macedonia',
        'NO' => 'Norway', 'OM' => 'Oman', 'PK' => 'Pakistan', 'PS' => 'Palestine', 'PA' => 'Panama',
        'PY' => 'Paraguay', 'PE' => 'Peru', 'PH' => 'Philippines', 'PL' => 'Poland', 'PT' => 'Portugal',
        'QA' => 'Qatar', 'RO' => 'Romania', 'RU' => 'Russia', 'RW' => 'Rwanda',
        'SA' => 'Saudi Arabia', 'SN' => 'Senegal', 'RS' => 'Serbia', 'SG' => 'Singapore',
        'SK' => 'Slovakia', 'SI' => 'Slovenia', 'SO' => 'Somalia', 'ZA' => 'South Africa',
        'ES' => 'Spain', 'LK' => 'Sri Lanka', 'SD' => 'Sudan', 'SE' => 'Sweden',
        'CH' => 'Switzerland', 'SY' => 'Syria', 'TW' => 'Taiwan', 'TJ' => 'Tajikistan',
        'TZ' => 'Tanzania', 'TH' => 'Thailand', 'TN' => 'Tunisia', 'TR' => 'Turkey',
        'TM' => 'Turkmenistan', 'UG' => 'Uganda', 'UA' => 'Ukraine', 'GB' => 'United Kingdom',
        'US' => 'United States', 'UY' => 'Uruguay', 'UZ' => 'Uzbekistan', 'VE' => 'Venezuela',
        'VN' => 'Vietnam', 'YE' => 'Yemen', 'ZM' => 'Zambia', 'ZW' => 'Zimbabwe',
    ];

    /**
     * Map of country name variants → ISO code (lowercase keys).
     * Includes common short forms, adjective forms, and transliterations.
     */
    private static ?array $nameToCode = null;

    public static function getName(string $code): string
    {
        return self::$countries[strtoupper($code)] ?? $code;
    }

    /**
     * Build the reverse mapping (lazy-loaded, cached).
     */
    private static function buildNameToCode(): array
    {
        if (self::$nameToCode !== null) {
            return self::$nameToCode;
        }

        $map = [];
        foreach (self::$countries as $code => $name) {
            $map[mb_strtolower($name)] = $code;
        }

        // Common aliases / alternate names / adjective forms
        $aliases = [
            'usa'                    => 'US', 'u.s.a.'              => 'US',
            'u.s.'                   => 'US', 'united states of america' => 'US',
            'uk'                     => 'GB', 'u.k.'                => 'GB',
            'england'                => 'GB', 'scotland'            => 'GB',
            'wales'                  => 'GB', 'northern ireland'    => 'GB',
            'great britain'          => 'GB',
            'korea'                  => 'KR', 'republic of korea'   => 'KR',
            'p.r. china'             => 'CN', 'p.r.china'           => 'CN',
            'peoples republic of china' => 'CN',
            "people's republic of china" => 'CN',
            'prc'                    => 'CN',
            'uae'                    => 'AE', 'emirates'            => 'AE',
            'ksa'                    => 'SA', 'kingdom of saudi arabia' => 'SA',
            'ivory coast'            => 'CI', "cote d'ivoire"       => 'CI',
            'czech'                  => 'CZ', 'czechia'             => 'CZ',
            'republic of iraq'       => 'IQ',
            'islamic republic of iran' => 'IR',
            'the netherlands'        => 'NL', 'holland'             => 'NL',
            'republic of turkey'     => 'TR', 'turkiye'             => 'TR', 'türkiye' => 'TR',
            'burma'                  => 'MM',
            'persia'                 => 'IR',
            'macau'                  => 'MO', 'macao'               => 'MO',
            'republic of south africa' => 'ZA',
            'srilanka'               => 'LK', 'sri-lanka'           => 'LK',
            'new-zealand'            => 'NZ',
            'palestinian territories' => 'PS', 'state of palestine' => 'PS',
            'hashemite kingdom of jordan' => 'JO',
            'republic of india'      => 'IN', 'bharat'              => 'IN',
        ];
        foreach ($aliases as $alias => $code) {
            $map[$alias] = $code;
        }

        self::$nameToCode = $map;
        return $map;
    }

    /**
     * Extract a country code from a raw affiliation string using
     * pattern matching. Returns ['code' => 'IQ', 'name' => 'Iraq']
     * or null if nothing found.
     *
     * Strategy:
     *   1. Check for obvious country names at the END of the string
     *      (affiliations usually end with "City, Country")
     *   2. Fall back to scanning the full string for any known country name
     *   3. Longest match wins to avoid "New" matching before "New Zealand"
     */
    public static function extractFromAffiliation(string $affiliation): ?array
    {
        $aff = trim($affiliation);
        if (empty($aff)) {
            return null;
        }

        $map = self::buildNameToCode();

        // Normalise: remove postal codes like "64001" at the end, extra spaces
        $cleaned = preg_replace('/\b\d{4,6}\b/', '', $aff);
        $cleaned = preg_replace('/\s+/', ' ', trim($cleaned));

        // Try the LAST segment first (after last comma)
        $segments = preg_split('/[,;]/', $cleaned);
        $lastSeg = mb_strtolower(trim(end($segments)));
        // Remove trailing dots / periods
        $lastSeg = rtrim($lastSeg, '. ');

        if (isset($map[$lastSeg])) {
            $code = $map[$lastSeg];
            return ['code' => $code, 'name' => self::$countries[$code] ?? $code];
        }

        // Try last two segments combined (for multi-word countries like "South Africa")
        if (count($segments) >= 2) {
            $lastTwo = mb_strtolower(trim($segments[count($segments) - 2]) . ' ' . trim(end($segments)));
            $lastTwo = rtrim($lastTwo, '. ');
            if (isset($map[$lastTwo])) {
                $code = $map[$lastTwo];
                return ['code' => $code, 'name' => self::$countries[$code] ?? $code];
            }
        }

        // Full-string scan: find the longest matching country name
        $affLower = mb_strtolower($aff);
        $bestCode = null;
        $bestLen  = 0;

        foreach ($map as $name => $code) {
            $len = mb_strlen($name);
            if ($len <= $bestLen) continue; // skip shorter matches
            // Word-boundary match to avoid partial matches
            $pattern = '/\b' . preg_quote($name, '/') . '\b/iu';
            if (preg_match($pattern, $affLower)) {
                $bestCode = $code;
                $bestLen  = $len;
            }
        }

        if ($bestCode) {
            return ['code' => $bestCode, 'name' => self::$countries[$bestCode] ?? $bestCode];
        }

        return null;
    }
}
