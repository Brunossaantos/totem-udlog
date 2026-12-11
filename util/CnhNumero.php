<?php

namespace Util;

final class CnhNumero
{
    public const TAMANHO_MAXIMO = 20;

    public static function analisar(mixed $bruto): array
    {
        if ($bruto === null) {
            return ['valor' => null, 'valido' => true];
        }
        if (is_int($bruto)) {
            $bruto = (string) $bruto;
        }
        if (!is_string($bruto)) {
            return ['valor' => null, 'valido' => false];
        }
        $texto = trim($bruto);
        if ($texto === '') {
            return ['valor' => null, 'valido' => true];
        }
        if (preg_match('/\A[0-9]{1,' . self::TAMANHO_MAXIMO . '}\z/D', $texto) !== 1) {
            return ['valor' => null, 'valido' => false];
        }

        return ['valor' => $texto, 'valido' => true];
    }

    public static function normalizar(mixed $bruto): ?string
    {
        return self::analisar($bruto)['valor'];
    }

    public static function validadeParaBr(mixed $iso): ?string
    {
        if (!is_string($iso) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})(?:[ T]\d{2}:\d{2}:\d{2})?\z/D', trim($iso), $m) !== 1) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return $m[3] . '/' . $m[2] . '/' . $m[1];
    }
}
