<?php

/**
 * Subprocesso das suites teste_carreta_*: chama DocumentoController com VIO
 * FALSO injetado so pela factory do construtor (nada do request injeta). Sem
 * rede. Roda SEMPRE com qa_carreta_prepend.php (banco qa_ forcado); aborta se
 * DB_NAME nao for qa_ (nunca contra o banco real).
 *
 * Uso: php qa_carreta_runner.php <base64(json{acao,id_totem,entrada,vio})>
 *   acao: iniciar-processamento | status-processamento | preencher-manual
 * Imprime o JSON da Resposta seguido de "HTTP_CODE:<n>".
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dotenv\Dotenv;
use Util\Conexao;
use App\Dao\AtendimentoDao;
use App\Dao\RateLimitVioStatusDao;
use App\Dao\VioCacheDao;
use App\Rn\DocumentoRn;
use App\Controller\DocumentoController;

(Dotenv::createImmutable(__DIR__ . '/../../'))->load();

if (strpos((string) ($_ENV['DB_NAME'] ?? ''), 'qa_') !== 0) {
    fwrite(STDERR, "Abortado: DB_NAME nao e banco QA descartavel.\n");
    exit(3);
}

$cfg = json_decode((string) base64_decode($argv[1] ?? '', true), true);
if (!is_array($cfg)) {
    fwrite(STDERR, "config invalida\n");
    exit(2);
}

final class VioFalsoCarreta
{
    public function __construct(private ?array $resultado) {}
    public function enviarParaLeitura(string $jpeg): array { return ['ok' => true, 'id_externo' => 'qa-vio-carreta']; }
    public function consultarResultado(string $id): array { return $this->resultado ?? ['ok' => false, 'ambiguo' => true]; }
}

$im = imagecreatetruecolor(8, 8);
ob_start();
imagejpeg($im, null, 85);
$jpegDataUrl = 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
imagedestroy($im);

$pdo = Conexao::obter();
$dao = new AtendimentoDao($pdo);
$rn = new DocumentoRn(new VioCacheDao($pdo), $dao);
$resultado = is_array($cfg['vio'] ?? null) ? $cfg['vio'] : null;
$controller = new DocumentoController($dao, $rn, $pdo, new RateLimitVioStatusDao($pdo), fn () => new VioFalsoCarreta($resultado));

register_shutdown_function(static function (): void {
    echo "\nHTTP_CODE:" . (http_response_code() ?: 200) . "\n";
});

$entrada = $cfg['entrada'] ?? [];
if (($entrada['imagem_qr_base64'] ?? '__auto__') === '__auto__' && ($cfg['acao'] ?? '') === 'iniciar-processamento') {
    $entrada['imagem_qr_base64'] = $jpegDataUrl;
}
$idTotem = (int) ($cfg['id_totem'] ?? 0);
switch ($cfg['acao'] ?? '') {
    case 'iniciar-processamento':
        $controller->iniciarProcessamento($entrada, $idTotem);
        break;
    case 'status-processamento':
        $controller->statusProcessamento($entrada, $idTotem);
        break;
    case 'preencher-manual':
        $controller->preencherManual($entrada, $idTotem);
        break;
}
fwrite(STDERR, "acao invalida\n");
exit(2);
