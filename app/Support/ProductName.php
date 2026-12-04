<?php

namespace App\Support;

/** Comparable keys for vendor and product names from NVD, CISA KEV and user input. */
class ProductName
{
    /** "Palo Alto Networks" → "paloaltonetworks", "PAN-OS" → "panos". */
    public static function key(?string $name): string
    {
        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower((string) $name)) ?? '';
    }

    /**
     * Split a CPE 2.3 string into vendor and product, readable form.
     * "cpe:2.3:o:paloaltonetworks:pan-os:10.2.0:..." → ["paloaltonetworks", "pan-os"]
     *
     * @return array{0: string, 1: string}|null
     */
    public static function fromCpe(string $cpe): ?array
    {
        // Fields are ':'-separated; '\:' is an escaped colon inside a field.
        $fields = preg_split('/(?<!\\\\):/', $cpe);

        if (! $fields || count($fields) < 5 || $fields[0] !== 'cpe' || $fields[1] !== '2.3') {
            return null;
        }

        $clean = fn (string $field) => trim(str_replace('_', ' ', stripslashes($field)));
        [$vendor, $product] = [$clean($fields[3]), $clean($fields[4])];

        return $vendor !== '' && $vendor !== '*' && $product !== '' && $product !== '*' ? [$vendor, $product] : null;
    }

    /**
     * A product's CPE identity, "vendor:product", from what a user enters: a CPE 2.3 name
     * ("cpe:2.3:a:citrix:netscaler_adc:13.1:*:…"), a CPE 2.2 URI ("cpe:/a:citrix:netscaler_adc") or "citrix:netscaler_adc".
     */
    public static function cpe(string $input): ?string
    {
        $input = mb_strtolower(trim($input));

        if (str_starts_with($input, 'cpe:2.3:')) {
            $fields = preg_split('/(?<!\\\\):/', $input) ?: [];
            [$vendor, $product] = [$fields[3] ?? '', $fields[4] ?? ''];
        } elseif (str_starts_with($input, 'cpe:/')) {
            $fields = explode(':', substr($input, 5));
            [$vendor, $product] = [$fields[1] ?? '', $fields[2] ?? ''];
        } else {
            $fields = explode(':', $input);

            if (count($fields) !== 2) {
                return null;
            }

            [$vendor, $product] = $fields;
        }

        $clean = fn (string $field): string => str_replace(' ', '_', trim(stripslashes(rawurldecode($field))));
        [$vendor, $product] = [$clean($vendor), $clean($product)];

        foreach ([$vendor, $product] as $field) {
            if ($field === '' || $field === '*' || $field === '-' || mb_strlen($field) > 120 || self::key($field) === '' || str_contains($field, ':')) {
                return null;
            }
        }

        return "{$vendor}:{$product}";
    }
}
