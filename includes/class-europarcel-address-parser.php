<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Splits the free text address of a WooCommerce order into what a courier label needs
 *
 * @link       https://eawb.ro
 * @since      2.0.0
 *
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */

/**
 * EuroParcel Address Parser Class
 *
 * @since      2.0.0
 * @package    Europarcel
 * @subpackage Europarcel/includes
 */
class EuroParcelComWC_Address_Parser {

    /** Digits, an optional letter and an optional range: 12, 12A, 12-14, 12/3 */
    const NUMBER = '[0-9]+[A-Za-z]?(?:\s*[-\/]\s*[0-9]+[A-Za-z]?)?';

    /** Written for a street without a number */
    const NO_NUMBER = 'FN';

    /**
     * Street, number and details from the two address lines of the order
     *
     * "Strada Doamnei 5, ap. 12" gives street Strada Doamnei, number 5, details ap. 12.
     *
     * @since    2.0.0
     * @param    string    $line1    address_1
     * @param    string    $line2    address_2
     * @return   array     street_name, street_number, street_details
     */
    public static function split($line1, $line2 = '') {
        $line1 = self::tidy($line1);
        $line2 = self::tidy($line2);
        $street = $line1;
        $number = '';
        $details = '';

        if (preg_match('/\b(?:nr|num[ăa]rul?)\.?\s*:?\s*(' . self::NUMBER . ')\b/iu', $line1, $match, PREG_OFFSET_CAPTURE)) {
            // "Str. Horea nr. 7 bl. A2": the number is marked, what follows it are details
            $street = self::tidy(substr($line1, 0, $match[0][1]));
            $number = $match[1][0];
            $details = self::tidy(substr($line1, $match[0][1] + strlen($match[0][0])));
        } else {
            // Without a mark, the number is the last one before the block, staircase or flat
            $head = $line1;
            $tail = '';
            if (preg_match('/[\s,]+(?:ap|apt|apartament|bl|bloc|sc|scara|et|etaj|int|interfon|camera)\b\.?\s*[0-9A-Z]/iu', $line1, $match, PREG_OFFSET_CAPTURE)) {
                $head = substr($line1, 0, $match[0][1]);
                $tail = self::tidy(substr($line1, $match[0][1]));
            }
            // At most three digits, so the year in "1 Decembrie 1918" stays in the name of the street
            if (preg_match('/^(.*\D)[\s,]+([0-9]{1,3}[A-Za-z]?(?:\s*[-\/]\s*[0-9]{1,3}[A-Za-z]?)?)$/u', self::tidy($head), $match)) {
                $street = self::tidy($match[1]);
                $number = $match[2];
                $details = $tail;
            } elseif ($tail !== '') {
                $street = self::tidy($head);
                $details = $tail;
            }
        }
        if ($street === '') {
            $street = $line1;
            $number = '';
            $details = '';
        }

        // The number is often alone in the second line: "28" or "nr. 28, ap. 4"
        if ($number === '' && preg_match('/^(?:(?:nr|num[ăa]rul?)\.?\s*:?\s*)?(' . self::NUMBER . ')(?:$|\s*,\s*(.*)$)/iu', $line2, $match)) {
            $number = $match[1];
            $line2 = isset($match[2]) ? self::tidy($match[2]) : '';
        }

        return array(
            'street_name' => $street,
            'street_number' => preg_replace('/\s+/', '', $number),
            'street_details' => implode(', ', array_filter(array($details, $line2), 'strlen')),
        );
    }

    /**
     * The Bucharest sector (1 to 6) named by the town or given by the postal code
     *
     * @since    2.0.0
     * @param    string    $city        Town, as the customer wrote it
     * @param    string    $postcode    Postal code
     * @return   int       0 when it cannot be told
     */
    public static function bucharest_sector($city, $postcode) {
        if (preg_match('/sect(?:or|orul)?\.?\s*([1-6])\b/iu', $city, $match)) {
            return (int) $match[1];
        }
        return preg_match('/^0([1-6])\d{4}$/', preg_replace('/\s/', '', $postcode), $match) ? (int) $match[1] : 0;
    }

    /**
     * Whether an address is in Bucharest
     *
     * @since    2.0.0
     * @param    string    $state    County code
     * @param    string    $city     Town
     * @return   bool
     */
    public static function is_bucharest($state, $city) {
        $city = strtolower(remove_accents($city));
        return strpos($city, 'bucurest') !== false || strpos($city, 'bucharest') !== false || preg_match('/^sect(?:or|orul)?\.?\s*[1-6]\b/', $city) === 1 || ($state === 'B' && trim($city) === '');
    }

    /**
     * Text with single spaces and without separators at its ends
     *
     * @since    2.0.0
     * @param    string    $text    Text
     * @return   string
     */
    private static function tidy($text) {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r\0\x0B,.;-");
    }
}
