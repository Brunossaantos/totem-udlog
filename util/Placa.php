<?php

namespace Util;

class Placa
{
    private const PADRAO_MERCOSUL = '/\A[A-Z]{3}[0-9][A-J][0-9]{2}\z/';

    public static function normalizar(mixed $placa): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $placa));
    }

    public static function canonica(mixed $placa): string
    {
        $p = self::normalizar($placa);
        if (preg_match(self::PADRAO_MERCOSUL, $p) === 1) {
            $p[4] = (string) (ord($p[4]) - ord('A'));
        }

        return $p;
    }

    public static function equivalentes(mixed $a, mixed $b): bool
    {
        $ca = self::canonica($a);

        return $ca !== '' && $ca === self::canonica($b);
    }

    public static function digitoFinal(mixed $placa): ?string
    {
        $p = self::normalizar($placa);
        if ($p === '') {
            return null;
        }
        $ultimo = substr($p, -1);

        return ctype_digit($ultimo) ? $ultimo : null;
    }
}
