<?php

namespace App\Rn;

use App\Dao\OrdemColetaGestaoDao;
use Generator;
use Throwable;
use Util\OrdemColetaArquivoStorage;

class SicConsultaOrdemRn
{
    public const MAX_ORDENS_PADRAO = 5;

    public const MAX_BYTES_TOTAL_PADRAO = 10485760;

    public const FUSO_DB = '-03:00';

    public function __construct(
        private OrdemColetaGestaoDao $dao,
        private OrdemColetaArquivoStorage $storage,
        private int $maxOrdens = self::MAX_ORDENS_PADRAO,
        private int $maxBytesTotal = self::MAX_BYTES_TOTAL_PADRAO,
        private int $maxBytesArquivo = OrdemColetaArquivoRn::LIMITE_PADRAO_BYTES
    ) {}

    public static function maxOrdensDoAmbiente(?string $valor): int
    {
        if ($valor !== null && preg_match('/\A[1-9]\d{0,2}\z/D', $valor) === 1) {
            return (int) $valor;
        }

        return self::MAX_ORDENS_PADRAO;
    }

    public static function maxBytesTotalDoAmbiente(?string $valor): int
    {
        if ($valor !== null && preg_match('/\A[1-9]\d{0,9}\z/D', $valor) === 1) {
            return (int) $valor;
        }

        return self::MAX_BYTES_TOTAL_PADRAO;
    }

    public static function validarPlaca(mixed $bruta): ?string
    {
        if (!is_string($bruta) || preg_match('/\A[A-Za-z0-9]{3}-?[A-Za-z0-9]{4}\z/D', $bruta) !== 1) {
            return null;
        }
        $normalizada = OrdemColetaGestaoDao::normalizarPlaca($bruta);

        return preg_match('/\A[A-Z0-9]{7}\z/D', $normalizada) === 1 ? $normalizada : null;
    }

    public function consultar(string $placaNormalizada): array
    {
        $r = $this->dao->listarAtivasPorPlaca($placaNormalizada, $this->maxOrdens);
        $total = (int) $r['total'];
        $linhas = array_values($r['linhas']);

        return [
            'total' => count($linhas),
            'total_encontradas' => $total,
            'truncado' => $total > count($linhas),
            'linhas' => $linhas,
        ];
    }

    public function ordensParaResposta(array $linhas): Generator
    {
        $acumulado = 0;
        foreach ($linhas as $l) {
            $pdf = $this->prepararPdf($l, $acumulado);
            $bytes = $pdf['bytes'];
            unset($pdf['bytes']);
            if ($bytes !== null) {
                $acumulado += strlen($bytes);
            }

            yield [
                'ordem' => [
                    'numero_ordem_coleta' => self::texto($l['numero_ordem_coleta'] ?? null),
                    'criado_em' => self::dataIso($l['criado_em'] ?? null),
                    'transportadora' => [
                        'nome' => self::texto($l['transportadora_nome'] ?? null),
                        'cnpj' => self::texto($l['transportadora_cnpj'] ?? null),
                    ],
                    'motorista_nome' => self::texto($l['motorista_nome_previsto'] ?? null),
                    'placa' => ($l['placa_prevista'] ?? null) === null
                        ? null
                        : self::texto(OrdemColetaGestaoDao::normalizarPlaca((string) $l['placa_prevista'])),
                    'cliente' => [
                        'nome' => self::texto($l['cliente_nome'] ?? null),
                        'cnpj' => self::texto($l['cliente_cnpj'] ?? null),
                    ],
                ],
                'pdf' => $pdf,
                'bytes' => $bytes,
            ];
            unset($bytes);
        }
    }

    private function prepararPdf(array $l, int $acumulado): array
    {
        $indisponivel = static fn (string $motivo): array => ['disponivel' => false, 'motivo' => $motivo, 'bytes' => null];

        $caminho = $l['arquivo_caminho'] ?? null;
        $sha = $l['arquivo_sha256'] ?? null;
        if (!is_string($caminho) || $caminho === '' || !is_string($sha) || $sha === '') {
            return $indisponivel('nao_disponivel');
        }

        $declarado = (int) ($l['arquivo_tamanho'] ?? 0);
        if ($declarado > $this->maxBytesArquivo || ($declarado > 0 && $acumulado + $declarado > $this->maxBytesTotal)) {
            return $indisponivel('limite_resposta');
        }

        try {
            $lido = $this->storage->ler($caminho, $this->maxBytesArquivo, $sha);
        } catch (Throwable) {
            return $indisponivel('nao_disponivel');
        }
        $bytes = $lido['bytes'] ?? null;
        if (!is_string($bytes)) {
            return $indisponivel('nao_disponivel');
        }
        if ($acumulado + strlen($bytes) > $this->maxBytesTotal) {
            return $indisponivel('limite_resposta');
        }

        return [
            'disponivel' => true,
            'nome' => OrdemColetaArquivoStorage::parteDoNumero((string) ($l['numero_ordem_coleta'] ?? '')) . '.pdf',
            'tamanho_bytes' => strlen($bytes),
            'sha256' => $sha,
            'bytes' => $bytes,
        ];
    }

    private static function texto(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $t = trim((string) $v);

        return $t === '' ? null : $t;
    }

    private static function dataIso(mixed $v): ?string
    {
        if (!is_string($v) || preg_match('/\A(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})\z/D', $v, $m) !== 1) {
            return null;
        }

        return $m[1] . 'T' . $m[2] . self::FUSO_DB;
    }
}
