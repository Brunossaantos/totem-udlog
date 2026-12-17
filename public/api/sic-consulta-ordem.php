<?php

require_once __DIR__ . '/../../vendor/autoload.php';

use Dotenv\Dotenv;
use Util\AuthServidor;
use Util\LogSistema;
use Util\OrdemColetaArquivoStorage;
use Util\Resposta;
use App\Controller\SicConsultaOrdemController;
use App\Dao\OrdemColetaGestaoDao;
use App\Rn\OrdemColetaArquivoRn;
use App\Rn\SicConsultaOrdemRn;

try {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    Dotenv::createImmutable(__DIR__ . '/../../')->safeLoad();

    $env = static function (string $nome): ?string {
        $v = $_ENV[$nome] ?? getenv($nome);

        return is_string($v) ? $v : null;
    };

    $chave = $env('SIC_CONSULTA_ORDEM_API_KEY') ?? '';
    $maxOrdens = SicConsultaOrdemRn::maxOrdensDoAmbiente($env('SIC_CONSULTA_ORDEM_MAX_ORDENS'));
    $maxBytesTotal = SicConsultaOrdemRn::maxBytesTotalDoAmbiente($env('SIC_CONSULTA_ORDEM_MAX_BYTES_TOTAL'));
    $maxBytesArquivo = OrdemColetaArquivoRn::limiteDoAmbiente($env('ORDEM_COLETA_ANEXO_MAX_BYTES'));

    $storagePath = rtrim((string) ($env('STORAGE_PATH') ?? ''), '/\\');
    $dirRateLimit = $storagePath !== '' ? $storagePath . DIRECTORY_SEPARATOR . 'sic_consulta_ratelimit' : null;

    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
    if ($authorization === null && function_exists('getallheaders')) {
        foreach (getallheaders() as $nome => $valor) {
            if (strcasecmp((string) $nome, 'Authorization') === 0) {
                $authorization = (string) $valor;
                break;
            }
        }
    }

    $controller = new SicConsultaOrdemController(
        new AuthServidor($chave, false, $dirRateLimit),
        new SicConsultaOrdemRn(
            new OrdemColetaGestaoDao(),
            new OrdemColetaArquivoStorage(),
            $maxOrdens,
            $maxBytesTotal,
            $maxBytesArquivo
        )
    );
    $controller->processar($_SERVER, $_GET, is_string($authorization) ? $authorization : null);
} catch (\Throwable $e) {
    error_log('sic-consulta-ordem: falha_inesperada ' . get_class($e));
    LogSistema::registrar('sic_consulta_erro', ['excecao' => $e, 'http' => 500, 'motivo' => 'falha_inesperada']);
    Resposta::erroComDados('Erro interno ao consultar as ordens.', 'ERRO_INTERNO', [], 500);
}
