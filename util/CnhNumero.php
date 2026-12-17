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

    private const CHAVES_NUMERO_REGISTRO = ['noregistro', 'nregistro'];

    /**
     * Numero da CNH na leitura do VIO. A chave real e "N\u{00BA} Registro"; "No Registro" e variantes de
     * normalizacao do simbolo (N\u{00B0}, N\u{2116}, "N.", NFD/NFKC) tambem valem. O casamento e por chave
     * normalizada exata: "Numero Validacao CNH" e "Numero Formulario RENACH" NAO sao o numero da CNH.
     */
    public static function extrairDeLeitura(array $dados): ?string
    {
        foreach ($dados as $chave => $valor) {
            if (is_string($chave) && in_array(self::normalizarChave($chave), self::CHAVES_NUMERO_REGISTRO, true)) {
                return self::normalizar($valor);
            }
        }

        return null;
    }

    private static function normalizarChave(string $chave): string
    {
        if (function_exists('normalizer_normalize')) {
            $nfkc = normalizer_normalize($chave, \Normalizer::FORM_KC);
            $chave = is_string($nfkc) ? $nfkc : $chave;
        }
        $chave = str_replace(["\u{00BA}", "\u{00B0}", "\u{02DA}", "\u{2116}"], ['o', 'o', 'o', 'No'], $chave);
        $chave = preg_replace('/\p{Mn}+/u', '', $chave) ?? '';
        $chave = mb_strtolower($chave, 'UTF-8');

        return preg_replace('/[^a-z0-9]+/', '', $chave) ?? '';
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
