<?php

namespace Util;

class LicenciamentoCrlv
{
    public const MOTIVO_FUTURO = 'crlv_exercicio_futuro';
    public const MOTIVO_VENCIDO = 'crlv_vencido';

    private const PRAZO_POR_FINAL = [
        '1' => '07-31', '2' => '07-31',
        '3' => '08-31', '4' => '08-31',
        '5' => '09-30', '6' => '09-30',
        '7' => '10-31', '8' => '10-31',
        '9' => '11-30',
        '0' => '12-31',
    ];

    public static function prazo(int $anoCorrente, mixed $placa): ?string
    {
        $final = Placa::digitoFinal($placa);
        if ($final === null) {
            return null;
        }

        return sprintf('%04d-%s', $anoCorrente, self::PRAZO_POR_FINAL[$final]);
    }

    public static function motivo(int $exercicio, mixed $placa, \DateTimeImmutable $hoje, bool $validaVencido = true): ?string
    {
        $atual = (int) $hoje->format('Y');
        if ($exercicio > $atual) {
            return self::MOTIVO_FUTURO;
        }
        if ($exercicio === $atual || !$validaVencido) {
            return null;
        }
        if ($exercicio === $atual - 1) {
            $prazo = self::prazo($atual, $placa);
            if ($prazo !== null && $hoje->format('Y-m-d') <= $prazo) {
                return null;
            }
        }

        return self::MOTIVO_VENCIDO;
    }
}
