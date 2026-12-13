<?php

namespace App\Support;

class TemporaryPasswordGenerator
{
    private const UPPERCASE = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const LOWERCASE = 'abcdefghijkmnopqrstuvwxyz';

    private const DIGITS = '23456789';

    private const SYMBOLS = '!@#$%^&*()-_=+[]{};:,.?';

    public function generate(int $minimumLength): string
    {
        $length = max(32, $minimumLength);
        $characters = [
            $this->randomCharacter(self::UPPERCASE),
            $this->randomCharacter(self::LOWERCASE),
            $this->randomCharacter(self::DIGITS),
            $this->randomCharacter(self::SYMBOLS),
        ];
        $alphabet = self::UPPERCASE.self::LOWERCASE.self::DIGITS.self::SYMBOLS;

        while (count($characters) < $length) {
            $characters[] = $this->randomCharacter($alphabet);
        }

        for ($index = count($characters) - 1; $index > 0; $index--) {
            $otherIndex = random_int(0, $index);
            [$characters[$index], $characters[$otherIndex]] = [
                $characters[$otherIndex],
                $characters[$index],
            ];
        }

        return implode('', $characters);
    }

    private function randomCharacter(string $alphabet): string
    {
        return $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
}
