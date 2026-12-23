<?php

namespace Util;

/**
 * Monta o texto que vai para tb_integracao_log (log de Web Service da Gestao).
 *
 * DECISAO DO USUARIO (2026-12-23): o JSON enviado e o retornado sao guardados COM todos os dados
 * (CPF, CNH, nomes), sem mascara, sem retencao, so admin ve. Regras fixas que continuam valendo:
 *  - header de autenticacao nunca entra aqui (so o corpo do payload e o corpo da resposta);
 *  - `anexosGZip[].valueBase64` NUNCA e gravado: cada item vira {"nome", "tamanhoKb"} (KB de 1024 bytes
 *    do TEXTO base64 enviado, que ja esta em gzip; 1 casa decimal);
 *  - o corpo retornado e cortado em LIMITE_RETORNO_BYTES (corte em fronteira de caractere UTF-8).
 */
final class IntegracaoLogMensagem
{
    public const LIMITE_RETORNO_BYTES = 65536;

    /** Teto defensivo da mensagem enviada (sem anexos ela tem poucos KB). */
    public const LIMITE_ENVIADA_BYTES = 262144;

    public const CHAVE_ANEXOS = 'anexosGZip';

    /** @return array{texto:string,truncada:bool} */
    public static function enviada(array $payload): array
    {
        if (isset($payload[self::CHAVE_ANEXOS]) && is_array($payload[self::CHAVE_ANEXOS])) {
            $resumo = [];
            foreach ($payload[self::CHAVE_ANEXOS] as $anexo) {
                if (!is_array($anexo)) {
                    continue;
                }
                $nome = is_string($anexo['nome'] ?? null) ? $anexo['nome'] : '';
                $base64 = is_string($anexo['valueBase64'] ?? null) ? $anexo['valueBase64'] : '';
                $resumo[] = ['nome' => $nome, 'tamanhoKb' => round(strlen($base64) / 1024, 1)];
            }
            $payload[self::CHAVE_ANEXOS] = $resumo;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($json)) {
            return ['texto' => '{"erro":"payload nao serializavel"}', 'truncada' => false];
        }

        return self::cortar($json, self::LIMITE_ENVIADA_BYTES);
    }

    /**
     * @param string|null $corpo corpo bruto da resposta (ja limitado a LIMITE_RETORNO_BYTES + 1 pelo cliente)
     * @return array{texto:?string,truncada:bool}
     */
    public static function retornada(?string $corpo): array
    {
        if ($corpo === null || $corpo === '') {
            return ['texto' => null, 'truncada' => false];
        }

        return self::cortar($corpo, self::LIMITE_RETORNO_BYTES);
    }

    /** Primeiro nrDocto do payload (Expedicao: a ordem de coleta; Recebimento: a primeira nota). */
    public static function docto(array $payload): ?string
    {
        foreach (is_array($payload['doctos'] ?? null) ? $payload['doctos'] : [] as $d) {
            if (is_array($d) && is_string($d['nrDocto'] ?? null) && trim($d['nrDocto']) !== '') {
                return mb_substr(trim($d['nrDocto']), 0, 60);
            }
        }

        return null;
    }

    /** Talent: cnpjArmazem. SIC: cnpjDepositante (o payload do SIC nao leva o armazem). So 14 digitos. */
    public static function cnpjAcesso(string $servico, array $payload): ?string
    {
        $chave = $servico === 'talent' ? 'cnpjArmazem' : 'cnpjDepositante';
        $v = $payload[$chave] ?? null;

        return is_string($v) && preg_match('/\A\d{14}\z/D', $v) === 1 ? $v : null;
    }

    /** Corpo capturado pelos clientes HTTP: corta em LIMITE_RETORNO_BYTES + 1 (o +1 permite detectar o excesso). */
    public static function limitarCaptura(string $corpo): string
    {
        return strlen($corpo) > self::LIMITE_RETORNO_BYTES + 1 ? substr($corpo, 0, self::LIMITE_RETORNO_BYTES + 1) : $corpo;
    }

    /** @return array{texto:string,truncada:bool} */
    private static function cortar(string $texto, int $limite): array
    {
        $truncada = strlen($texto) > $limite;
        if ($truncada) {
            $texto = mb_strcut($texto, 0, $limite, 'UTF-8');
        }
        // MEDIUMTEXT utf8mb4: bytes invalidos (ex.: pagina em Latin-1) fariam o INSERT falhar.
        $limpo = mb_scrub($texto, 'UTF-8');
        $limpo = str_replace("\0", '', $limpo);

        return ['texto' => $limpo, 'truncada' => $truncada];
    }
}
