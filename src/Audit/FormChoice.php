<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * The levels and affiliations that the SPI-RT and SPI-RRT forms store under a
 * code. An audit can hold the code or the name, so a filter looks for both.
 */
final class FormChoice
{
    private const array CODES = [
        'Region/Province/Zone' => 'region',
        'Referral center' => 'ReferralCenter',
        'Health center' => 'HealthCenter',
        'Health Post' => 'HealthPost',
        'Faith-based Organization' => 'faith',
        'Non-governmental organization' => 'nongovt',
    ];

    /**
     * The values an audit can hold for the chosen names or codes.
     *
     * @return list<string>
     */
    public static function stored(mixed $choices): array
    {
        $stored = [];
        foreach ((array) $choices as $choice) {
            $choice = (string) $choice;
            $name = array_search($choice, self::CODES, true);
            $stored[] = $choice;
            if ($name !== false) {
                $stored[] = $name;
            } elseif (isset(self::CODES[$choice])) {
                $stored[] = self::CODES[$choice];
            }
        }
        return $stored;
    }
}
