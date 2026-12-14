<?php

namespace Util;

final class TextoExterno
{
    public static function limpar(mixed $bruto, int $maximo): ?string
    {
        if (!is_string($bruto) || $maximo < 1) {
            return null;
        }
        if (preg_match('//u', $bruto) !== 1) {
            $bruto = mb_convert_encoding($bruto, 'UTF-8', 'UTF-8');
        }
        $texto = preg_replace('/[\p{C}\p{Z}]+/u', ' ', $bruto);
        if (!is_string($texto)) {
            return null;
        }
        $texto = trim($texto);
        if ($texto === '') {
            return null;
        }

        return trim(mb_substr($texto, 0, $maximo));
    }
}
