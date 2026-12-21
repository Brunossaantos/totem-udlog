<?php

namespace Util;

use App\Dao\LogSistemaDao;
use Throwable;

final class LogMotivo
{
    private const PADRAO_ULTIMA_REPROVACAO = '/\Adocumento=([a-z_]+);fluxo=([a-z]+);(?:tentativa=\d+;)?motivo_codigo=([a-z_]+)/D';

    public static function documentoReprovado(array $atendimento, string $documento, string $fluxo, ?string $motivoCodigo, array $exercicio = []): void
    {
        try {
            $ctx = self::base($atendimento);
            if ($ctx === null
                || !in_array($documento, LogCatalogo::DOCUMENTOS, true)
                || !in_array($fluxo, LogCatalogo::FLUXOS_DOCUMENTO, true)) {
                return;
            }
            $ctx['documento'] = $documento;
            $ctx['fluxo'] = $fluxo;
            $ctx['motivo_codigo'] = $motivoCodigo !== null && in_array($motivoCodigo, LogCatalogo::MOTIVOS_DOCUMENTO, true)
                ? $motivoCodigo
                : 'motivo_indisponivel';

            if ($fluxo !== 'confirmacao') {
                $tentativa = self::proximaTentativa($ctx['id_atendimento'], $documento);
                if ($tentativa !== null) {
                    $ctx['tentativa'] = $tentativa;
                }
            }
            foreach (['exercicio_informado', 'exercicio_atual', 'final_digito'] as $chave) {
                $regra = LogCatalogo::DOMINIO[$chave] ?? null;
                if ($regra !== null && isset($exercicio[$chave]) && is_int($exercicio[$chave])
                    && $exercicio[$chave] >= $regra[1] && $exercicio[$chave] <= $regra[2]) {
                    $ctx[$chave] = $exercicio[$chave];
                }
            }

            LogSistema::registrar('documento_reprovado', $ctx);
        } catch (Throwable $e) {
        }
    }

    public static function documentoReescaneado(array $atendimento, string $documento, string $fluxo): void
    {
        try {
            $ctx = self::base($atendimento);
            if ($ctx === null
                || !in_array($documento, LogCatalogo::DOCUMENTOS, true)
                || !in_array($fluxo, ['qr', 'confirmacao'], true)) {
                return;
            }
            $ctx['documento'] = $documento;
            $ctx['fluxo'] = $fluxo;

            if ($fluxo === 'qr') {
                $tentativa = self::proximaTentativa($ctx['id_atendimento'], $documento);
                if ($tentativa === null || $tentativa < 2) {
                    return;
                }
                $ctx['tentativa'] = $tentativa;
            }

            LogSistema::registrar('documento_reescaneado', $ctx);
        } catch (Throwable $e) {
        }
    }

    public static function atendimentoEncerrado(array $atendimento, string $encerradoPor): void
    {
        try {
            $ctx = self::base($atendimento);
            if ($ctx === null) {
                return;
            }
            $etapa = (string) ($atendimento['etapa_atual'] ?? '');
            $ctx['etapa'] = in_array($etapa, LogCatalogo::ETAPAS, true) ? $etapa : 'outra';
            $ctx['encerrado_por'] = in_array($encerradoPor, LogCatalogo::ENCERRADO_POR, true) ? $encerradoPor : 'nao_informado';

            $ultima = self::ultimaReprovacao($ctx['id_atendimento'], $atendimento);
            if ($ultima !== null) {
                $ctx['ultimo_documento'] = $ultima[0];
                $ctx['ultimo_motivo'] = $ultima[1];
            }

            LogSistema::registrar('atendimento_cancelado', $ctx);
        } catch (Throwable $e) {
        }
    }

    public static function origemCancelamento(mixed $valor): string
    {
        return is_string($valor) && in_array($valor, ['motorista', 'inatividade', 'guiche_crlv', 'voltar_inicio'], true) ? $valor : 'nao_informado';
    }

    private static function base(array $atendimento): ?array
    {
        $id = (int) ($atendimento['id_atendimento'] ?? 0);
        if ($id < 1) {
            return null;
        }
        $ctx = ['id_atendimento' => $id];
        $idTotem = (int) ($atendimento['id_totem'] ?? 0);
        if ($idTotem > 0) {
            $ctx['id_totem'] = $idTotem;
        }
        $tipo = $atendimento['tipo'] ?? null;
        if ($tipo === 'expedicao' || $tipo === 'recebimento') {
            $ctx['tipo'] = $tipo;
        }

        return $ctx;
    }

    private static function proximaTentativa(int $idAtendimento, string $documento): ?int
    {
        try {
            $anteriores = (new LogSistemaDao(Conexao::obter()))->contarReprovacoesDocumento($idAtendimento, $documento);
        } catch (Throwable $e) {
            return null;
        }
        $tentativa = $anteriores + 1;

        return $tentativa <= 999 ? $tentativa : null;
    }

    private static function ultimaReprovacao(int $idAtendimento, array $atendimento): ?array
    {
        try {
            $detalhe = (new LogSistemaDao(Conexao::obter()))->detalheUltimaReprovacaoDocumento($idAtendimento);
        } catch (Throwable $e) {
            return null;
        }
        if ($detalhe === null || preg_match(self::PADRAO_ULTIMA_REPROVACAO, $detalhe, $m) !== 1) {
            return null;
        }
        [, $documento, $fluxo, $motivo] = $m;
        if (!in_array($documento, LogCatalogo::DOCUMENTOS, true) || !in_array($motivo, LogCatalogo::MOTIVOS_DOCUMENTO, true)) {
            return null;
        }
        if ($fluxo !== 'confirmacao' && array_key_exists($documento . '_origem_validacao', $atendimento)
            && ($atendimento[$documento . '_origem_validacao'] ?? 'NAO_VALIDADO') !== 'NAO_VALIDADO') {
            return null;
        }

        return [$documento, $motivo];
    }
}
