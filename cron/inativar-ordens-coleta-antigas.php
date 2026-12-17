<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Dao\OrdemColetaGestaoDao;
use Dotenv\Dotenv;
use Util\ConexaoGestaoColetas;
use Util\LogSistema;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

const LIMITE_LOTE = 500;
const MAX_LOTES = 100;
const MAX_SEGUNDOS = 240;
const JOB = 'inativar_ordens_antigas';

function executarInativacao(bool $dryRun): int
{
    try {
        Dotenv::createImmutable(__DIR__ . '/../')->safeLoad();
    } catch (\Throwable $e) {
        error_log('inativar-ordens-coleta-antigas: falha ao carregar .env (malformado) -- nada foi alterado');
        LogSistema::registrar('cron_falhou', ['job' => JOB, 'excecao' => $e, 'motivo' => 'config_invalida']);

        return 1;
    }

    $dao = new OrdemColetaGestaoDao();

    if ($dryRun) {
        try {
            error_log(sprintf(
                'inativar-ordens-coleta-antigas: dry-run elegiveis=%d dias=%d (nada foi alterado)',
                $dao->contarAtivasParaInativar(),
                OrdemColetaGestaoDao::DIAS_RETENCAO_ORDEM
            ));

            return 0;
        } catch (\Throwable $e) {
            error_log('inativar-ordens-coleta-antigas: dry-run falhou (' . get_class($e) . ')');

            return 1;
        }
    }

    $lockObtido = false;
    $pdo = null;
    $nomeLock = 'totem_inativar_oc_' . substr(sha1((string) ($_ENV['GESTAO_COLETAS_DB_NAME'] ?? '')), 0, 16);
    $inativadas = 0;
    $lotes = 0;

    try {
        $pdo = ConexaoGestaoColetas::obter();
        $stmt = $pdo->prepare('SELECT GET_LOCK(:nome, 0)');
        $stmt->execute(['nome' => $nomeLock]);
        if ((int) $stmt->fetchColumn() !== 1) {
            error_log('inativar-ordens-coleta-antigas: outra execucao em andamento -- nada foi feito');

            return 0;
        }
        $lockObtido = true;

        $prazo = microtime(true) + MAX_SEGUNDOS;
        while ($lotes < MAX_LOTES && microtime(true) < $prazo) {
            $n = $dao->inativarAntigasLote(LIMITE_LOTE);
            if ($n === 0) {
                break;
            }
            $inativadas += $n;
            $lotes++;
        }

        error_log(sprintf(
            'inativar-ordens-coleta-antigas: concluido inativadas=%d lotes=%d dias=%d',
            $inativadas,
            $lotes,
            OrdemColetaGestaoDao::DIAS_RETENCAO_ORDEM
        ));
        LogSistema::registrar('cron_resumo', ['job' => JOB, 'itens' => $inativadas, 'lotes' => $lotes, 'falhas' => 0]);

        return 0;
    } catch (\Throwable $e) {
        error_log('inativar-ordens-coleta-antigas: falhou (' . get_class($e) . ') inativadas=' . $inativadas . ' lotes=' . $lotes);
        LogSistema::registrar('cron_falhou', [
            'job' => JOB,
            'motivo' => $e instanceof \PDOException || $e instanceof \RuntimeException ? 'indisponivel' : 'falha_inesperada',
            'excecao' => $e,
            'itens' => $inativadas,
            'lotes' => $lotes,
            'falhas' => 1,
        ]);

        return 1;
    } finally {
        if ($lockObtido && $pdo !== null) {
            try {
                $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:nome)');
                $stmt->execute(['nome' => $nomeLock]);
            } catch (\Throwable $e) {
            }
        }
    }
}

$dryRun = false;
foreach (array_slice($argv ?? [], 1) as $argumento) {
    if ($argumento === '--dry-run') {
        $dryRun = true;
    } else {
        error_log('inativar-ordens-coleta-antigas: argumento desconhecido (aceita apenas --dry-run)');
        exit(2);
    }
}

$codigo = executarInativacao($dryRun);
LogSistema::descarregar();
exit($codigo);
