<?php

declare(strict_types=1);

namespace KDuma\ConfigVault\Tests\Fixtures\Age;

/** Plain Bech32 encoding (BIP 173 constants), enough to make age recipients and plugin identities for a test plugin. */
final class Bech32
{
    private const CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';

    public static function encode(string $hrp, string $data): string
    {
        $values = [];
        $accumulator = 0;
        $bits = 0;

        foreach (str_split($data) as $char) {
            $accumulator = ($accumulator << 8) | ord($char);
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $values[] = ($accumulator >> $bits) & 31;
            }

            $accumulator &= (1 << $bits) - 1;
        }

        if ($bits > 0) {
            $values[] = ($accumulator << (5 - $bits)) & 31;
        }

        $expanded = [];

        foreach (str_split($hrp) as $char) {
            $expanded[] = ord($char) >> 5;
        }

        $expanded[] = 0;

        foreach (str_split($hrp) as $char) {
            $expanded[] = ord($char) & 31;
        }

        $checksum = self::polymod([...$expanded, ...$values, 0, 0, 0, 0, 0, 0]) ^ 1;
        $text = $hrp.'1';

        foreach ($values as $value) {
            $text .= self::CHARSET[$value];
        }

        for ($i = 0; $i < 6; $i++) {
            $text .= self::CHARSET[($checksum >> (5 * (5 - $i))) & 31];
        }

        return $text;
    }

    /** @param  list<int>  $values */
    private static function polymod(array $values): int
    {
        $generator = [0x3B6A57B2, 0x26508E6D, 0x1EA119FA, 0x3D4233DD, 0x2A1462B3];
        $checksum = 1;

        foreach ($values as $value) {
            $top = $checksum >> 25;
            $checksum = (($checksum & 0x1FFFFFF) << 5) ^ $value;

            for ($i = 0; $i < 5; $i++) {
                if (($top >> $i) & 1) {
                    $checksum ^= $generator[$i];
                }
            }
        }

        return $checksum;
    }
}
