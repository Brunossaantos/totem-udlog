<?php

/**
 * Retencao de 10 dias das ordens de coleta (2026-12-16), em processo e por CLI, contra
 * DOIS bancos QA descartaveis `qa_qr_exclusivo_<hex>` (totem + externo; ver qa_gestao_oc_infra.php).
 * Nunca toca em udlog_totem nem no banco externo real; sem rede.
 *
 * Cobre: cron `cron/inativar-ordens-coleta-antigas.php` (so ATIVA com criado_em ha mais de 10
 * dias vira INATIVA; nao toca INATIVA nem recentes; --dry-run nao escreve; lote de 500; lock;
 * NUNCA apaga linha de tb_ordens_coleta; idempotente; log so com contagens) e a limpeza de
 * anexos (PDF + linha) pela IDADE DA ORDEM (criado_em, em qualquer status) e dos orfaos.
 *
 * Uso: php tests/manual/teste_oc_retencao_10_dias.php
 */
declare(strict_types=1);

require_once __DIR__ . '/qa_gestao_oc_infra.php';

use App\Dao\OrdemColetaArquivoDao;
use App\Dao\OrdemColetaGestaoDao;
use App\Rn\OrdemColetaArquivoRn;
use Util\OrdemColetaArquivoStorage;

date_default_timezone_set('America/Sao_Paulo');

$RAIZ = dirname(__DIR__, 2);
$total = 0;
$falhas = 0;
function afirmar(string $d, bool $c): void
{
    global $total, $falhas;
    $total++;
    echo ($c ? 'OK   - ' : 'FALHA - ') . $d . "\n";
    if (!$c) {
        $falhas++;
    }
}

/** Roda um cron em CLI contra os bancos QA (prepend QA). @return array{codigo:int,log:string} */
function rodarCron(string $arquivo, array $args = []): array
{
    $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_cron_ret_' . bin2hex(random_bytes(5)) . '.log';
    file_put_contents($log, '');
    $cmd = array_merge([PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/qa_gestao_prepend.php', '-d', 'display_errors=0', '-d', 'error_log="' . $log . '"', dirname(__DIR__, 2) . '/cron/' . $arquivo], $args);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
    $saida = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $codigo = proc_close($proc);
    $texto = (string) file_get_contents($log);
    @unlink($log);

    return ['codigo' => $codigo, 'log' => $texto, 'saida' => $saida];
}

$bancos = [];
$storage = null;
register_shutdown_function(static function () use (&$bancos, &$storage): void {
    register_shutdown_function(static function () use (&$bancos, &$storage): void {
        foreach ($bancos as $b) {
            qaQrDroparBanco($b);
        }
        if ($storage !== null) {
            ocQaLimpar(null, $storage);
        }
    });
});

try {
    $amb = ogCriarAmbiente();
    $bancos = [$amb['banco_totem'], $amb['banco_externo']];
    /** @var PDO $totem */
    $totem = $amb['totem'];
    /** @var PDO $ext */
    $ext = $amb['externo'];
    $bancoExt = $amb['banco_externo'];
    $bancoTotem = $amb['banco_totem'];

    $storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_oc_ret_' . bin2hex(random_bytes(6));
    mkdir($storage . DIRECTORY_SEPARATOR . 'ordens_coleta', 0750, true);
    $cfg = qaQrConfiguracao();
    $_ENV['DB_HOST'] = $cfg['host'];
    $_ENV['DB_PORT'] = $cfg['port'];
    $_ENV['DB_USER'] = $cfg['user'];
    $_ENV['DB_PASS'] = $cfg['pass'];
    $_ENV['DB_NAME'] = $bancoTotem;
    $_ENV['GESTAO_COLETAS_DB_NAME'] = $bancoExt;
    $_ENV['STORAGE_PATH'] = $storage;
    putenv('QA_QR_FORCE_DB_NAME=' . $bancoTotem);
    putenv('QA_QR_FORCE_EXT_DB_NAME=' . $bancoExt);
    putenv('QA_QR_FORCE_STORAGE=' . $storage);

    afirmar('ambiente: dois bancos QA distintos com nome qa_qr_exclusivo_<hex>', $bancoTotem !== $bancoExt && preg_match('/\Aqa_qr_exclusivo_[a-f0-9]{8}\z/', $bancoTotem) === 1 && preg_match('/\Aqa_qr_exclusivo_[a-f0-9]{8}\z/', $bancoExt) === 1);
    afirmar('constante unica: DIAS_RETENCAO_ORDEM = 10 e a retencao de anexos reaproveita a mesma constante', OrdemColetaGestaoDao::DIAS_RETENCAO_ORDEM === 10 && OrdemColetaArquivoRn::DIAS_RETENCAO === OrdemColetaGestaoDao::DIAS_RETENCAO_ORDEM);

    $cA = ogCliente($ext, '11111111000111', 'ALFA LTDA');
    $cB = ogCliente($ext, '22222222000122', 'BETA SA');
    $setCriado = static function (int $id, string $expr) use ($ext): void {
        $ext->exec("UPDATE tb_ordens_coleta SET criado_em = $expr WHERE id = $id");
    };
    $statusDe = static fn (int $id): array => $ext->query("SELECT status, inativada_em, criado_em FROM tb_ordens_coleta WHERE id = $id")->fetch();

    // =====================================================================
    // A. Cron de inativacao
    // =====================================================================
    $a1 = ogOrdem($ext, $cA, 'CR-ATV-11D', 'ATIVA');
    $setCriado($a1, 'NOW() - INTERVAL 11 DAY');
    $a2 = ogOrdem($ext, $cA, 'CR-ATV-30D', 'ATIVA');
    $setCriado($a2, 'NOW() - INTERVAL 30 DAY');
    $a3 = ogOrdem($ext, $cA, 'CR-ATV-9D', 'ATIVA');
    $setCriado($a3, 'NOW() - INTERVAL 9 DAY');
    $a4 = ogOrdem($ext, $cA, 'CR-ATV-FRONT-DENTRO', 'ATIVA');
    $setCriado($a4, 'NOW() - INTERVAL 10 DAY + INTERVAL 10 MINUTE');
    $a5 = ogOrdem($ext, $cB, 'CR-ATV-FRONT-FORA', 'ATIVA');
    $setCriado($a5, 'NOW() - INTERVAL 10 DAY - INTERVAL 10 MINUTE');
    $a6 = ogOrdem($ext, $cB, 'CR-ATV-HOJE', 'ATIVA');
    $i1 = ogOrdem($ext, $cA, 'CR-INA-30D', 'INATIVA', null, '2026-01-02 08:00:00');
    $setCriado($i1, 'NOW() - INTERVAL 30 DAY');
    $i2 = ogOrdem($ext, $cB, 'CR-INA-3D', 'INATIVA', null, '2026-02-03 09:00:00');
    $setCriado($i2, 'NOW() - INTERVAL 3 DAY');
    $ext->exec('CREATE TABLE digitos (i TINYINT NOT NULL)');
    $ext->exec('INSERT INTO digitos VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $ext->exec("INSERT INTO tb_ordens_coleta (numero_ordem_coleta, cliente_id, email_recebido_id, status, criado_em)
        SELECT CONCAT('LOTE-', a.i, b.i, c.i, d.i), $cA, 1, 'ATIVA', NOW() - INTERVAL 20 DAY
        FROM digitos a, digitos b, digitos c, digitos d ORDER BY a.i, b.i, c.i, d.i LIMIT 1200");
    $ext->exec("INSERT INTO tb_ordens_coleta (numero_ordem_coleta, cliente_id, email_recebido_id, status, criado_em)
        SELECT CONCAT('NOVA-', a.i, b.i, c.i), $cB, 1, 'ATIVA', NOW() - INTERVAL 2 DAY
        FROM digitos a, digitos b, digitos c ORDER BY a.i, b.i, c.i LIMIT 50");

    $contarTudo = static fn (): int => (int) $ext->query('SELECT COUNT(*) FROM tb_ordens_coleta')->fetchColumn();
    $contarAtivasVelhas = static fn (): int => (int) $ext->query("SELECT COUNT(*) FROM tb_ordens_coleta WHERE status = 'ATIVA' AND criado_em < DATE_SUB(NOW(), INTERVAL 10 DAY)")->fetchColumn();
    $contarAtivas = static fn (): int => (int) $ext->query("SELECT COUNT(*) FROM tb_ordens_coleta WHERE status = 'ATIVA'")->fetchColumn();
    $linhasLog = static fn (string $cat): array => $totem->query("SELECT * FROM tb_log_sistema WHERE categoria = " . $totem->quote($cat) . ' ORDER BY id_log')->fetchAll();
    $linhasTotal = $contarTudo();
    $elegiveis = $contarAtivasVelhas();
    afirmar('fixture: 1203 ATIVAs com mais de 10 dias (3 nomeadas + 1200 em lote) e 1258 ordens no total', $elegiveis === 1203 && $linhasTotal === 1258 && $contarAtivas() === 1203 + 3 + 50);
    $antesEstado = $ext->query('SELECT id, status, inativada_em, criado_em FROM tb_ordens_coleta ORDER BY id')->fetchAll();

    $r = rodarCron('inativar-ordens-coleta-antigas.php', ['--dry-run']);
    $depoisDry = $ext->query('SELECT id, status, inativada_em, criado_em FROM tb_ordens_coleta ORDER BY id')->fetchAll();
    afirmar('--dry-run: exit 0, informa 1203 elegiveis e dias=10, e NAO escreve nada (todas as linhas identicas)', $r['codigo'] === 0 && str_contains($r['log'], 'dry-run elegiveis=1203 dias=10 (nada foi alterado)') && $depoisDry === $antesEstado);
    afirmar('--dry-run: nenhuma linha em tb_log_sistema (cron_resumo/cron_falhou)', $linhasLog('cron_resumo') === [] && $linhasLog('cron_falhou') === []);

    $r = rodarCron('inativar-ordens-coleta-antigas.php', ['--invalido']);
    afirmar('argumento desconhecido: exit 2, nada alterado', $r['codigo'] === 2 && str_contains($r['log'], 'argumento desconhecido') && $ext->query('SELECT COUNT(*) FROM tb_ordens_coleta WHERE status = \'INATIVA\'')->fetchColumn() == 2);

    // lock: outra execucao em andamento (outra conexao segura o mesmo GET_LOCK)
    $nomeLock = 'totem_inativar_oc_' . substr(sha1($bancoExt), 0, 16);
    $seguraLock = ogAbrir($bancoExt);
    $obteve = (int) $seguraLock->query('SELECT GET_LOCK(' . $seguraLock->quote($nomeLock) . ', 0)')->fetchColumn();
    $r = rodarCron('inativar-ordens-coleta-antigas.php');
    afirmar('lock ocupado: 2a execucao simultanea sai com exit 0, avisa e NAO altera nenhuma ordem', $obteve === 1 && $r['codigo'] === 0 && str_contains($r['log'], 'outra execucao em andamento -- nada foi feito') && $contarAtivasVelhas() === 1203 && $ext->query('SELECT COUNT(*) FROM tb_ordens_coleta WHERE status = \'INATIVA\'')->fetchColumn() == 2);
    $seguraLock->query('SELECT RELEASE_LOCK(' . $seguraLock->quote($nomeLock) . ')')->fetchColumn();

    $r = rodarCron('inativar-ordens-coleta-antigas.php');
    afirmar('execucao real: exit 0 e log "concluido inativadas=1203 lotes=3 dias=10" (lotes de 500)', $r['codigo'] === 0 && str_contains($r['log'], 'concluido inativadas=1203 lotes=3 dias=10'));
    afirmar('NUNCA apaga: o total de linhas de tb_ordens_coleta e o mesmo antes e depois (1258)', $contarTudo() === $linhasTotal);
    afirmar('nenhuma ATIVA com mais de 10 dias sobra', $contarAtivasVelhas() === 0);
    $s1 = $statusDe($a1);
    $s2 = $statusDe($a2);
    $s5 = $statusDe($a5);
    afirmar('inativou as ATIVAs de 11 dias, de 30 dias e 10 dias + 10 min (inativada_em = agora)', $s1['status'] === 'INATIVA' && $s2['status'] === 'INATIVA' && $s5['status'] === 'INATIVA'
        && abs(strtotime((string) $s1['inativada_em']) - time()) < 60 && abs(strtotime((string) $s5['inativada_em']) - time()) < 60);
    afirmar('NAO inativou ATIVA de 9 dias, de 10 dias menos 10 min, de hoje, nem as 50 recentes', $statusDe($a3)['status'] === 'ATIVA' && $statusDe($a4)['status'] === 'ATIVA' && $statusDe($a6)['status'] === 'ATIVA' && $contarAtivas() === 53);
    afirmar('NAO tocou nas INATIVAs (inativada_em original preservada; criado_em intacto)', $statusDe($i1)['inativada_em'] === '2026-01-02 08:00:00' && $statusDe($i2)['inativada_em'] === '2026-02-03 09:00:00' && $statusDe($i1)['status'] === 'INATIVA' && $statusDe($i2)['status'] === 'INATIVA');
    $criadoInalterado = true;
    foreach ($antesEstado as $l) {
        $criadoInalterado = $criadoInalterado && $statusDe((int) $l['id'])['criado_em'] === $l['criado_em'];
    }
    afirmar('criado_em de TODAS as ordens permanece intacto (o cron so mexe em status/inativada_em)', $criadoInalterado);
    $resumo = $linhasLog('cron_resumo');
    $detalhe = (string) ($resumo[0]['detalhe'] ?? '');
    afirmar('log: 1 cron_resumo (CRON/INFO) com SO contagens: job=inativar_ordens_antigas;lotes=3;itens=1203;falhas=0', count($resumo) === 1 && $detalhe === 'job=inativar_ordens_antigas;lotes=3;itens=1203;falhas=0' && $resumo[0]['origem'] === 'CRON' && $resumo[0]['nivel'] === 'INFO');
    $todoLog = $r['log'] . "\n" . json_encode($totem->query('SELECT * FROM tb_log_sistema')->fetchAll(), JSON_UNESCAPED_UNICODE);
    afirmar('log (error_log + tb_log_sistema): sem numero de OC, CNPJ, placa ou nome de cliente', preg_match('/CR-ATV|CR-INA|LOTE-|NOVA-|11111111000111|22222222000122|ALFA|BETA|ABC1D23/i', $todoLog) !== 1);

    $r2 = rodarCron('inativar-ordens-coleta-antigas.php');
    afirmar('2a execucao (idempotente): exit 0, 0 inativadas, 0 lotes, nada muda e o total de linhas segue o mesmo', $r2['codigo'] === 0 && str_contains($r2['log'], 'concluido inativadas=0 lotes=0 dias=10') && $contarTudo() === $linhasTotal && $statusDe($a1)['inativada_em'] === $s1['inativada_em'] && $contarAtivasVelhas() === 0);
    $r3 = rodarCron('inativar-ordens-coleta-antigas.php', ['--dry-run']);
    afirmar('--dry-run depois da execucao: 0 elegiveis', $r3['codigo'] === 0 && str_contains($r3['log'], 'dry-run elegiveis=0 dias=10'));

    // fronteira: uma ordem que COMPLETA 10 dias passa a ser elegivel (o mesmo criterio da Gestao: criado_em < NOW() - 10 dias)
    $f = ogOrdem($ext, $cA, 'CR-FRONT-2', 'ATIVA');
    $setCriado($f, 'NOW() - INTERVAL 10 DAY - INTERVAL 1 SECOND');
    $dao = new OrdemColetaGestaoDao($ext, $totem);
    afirmar('fronteira: ordem com 10 dias e 1 segundo e elegivel para inativar E ja nao aparece na Gestao (mesma regra)', $dao->contarAtivasParaInativar() === 1 && $dao->buscarPorId($f) === null);
    afirmar('inativarAntigasLote(0/negativo) = 0 e nada muda; lote respeita o limite pedido', $dao->inativarAntigasLote(0) === 0 && $dao->inativarAntigasLote(-3) === 0 && $statusDe($f)['status'] === 'ATIVA' && $dao->inativarAntigasLote(1) === 1 && $statusDe($f)['status'] === 'INATIVA' && $dao->inativarAntigasLote(500) === 0);

    // banco externo indisponivel: exit 1 e cron_falhou
    putenv('QA_QR_FORCE_EXT_DB_NAME=qa_qr_exclusivo_00000000');
    $rf = rodarCron('inativar-ordens-coleta-antigas.php');
    $rfd = rodarCron('inativar-ordens-coleta-antigas.php', ['--dry-run']);
    putenv('QA_QR_FORCE_EXT_DB_NAME=' . $bancoExt);
    $falhou = $linhasLog('cron_falhou');
    $dets = array_column($falhou, 'detalhe');
    afirmar('banco externo indisponivel: exit 1 (real e dry-run), error_log sem dados e cron_falhou job=inativar_ordens_antigas;motivo=indisponivel', $rf['codigo'] === 1 && $rfd['codigo'] === 1 && count(array_filter($dets, static fn ($d): bool => str_contains((string) $d, 'job=inativar_ordens_antigas;motivo=indisponivel'))) === 1);

    // estatico: nunca DELETE em tb_ordens_coleta
    $srcCron = (string) file_get_contents($RAIZ . '/cron/inativar-ordens-coleta-antigas.php');
    $srcDao = (string) file_get_contents($RAIZ . '/app/Dao/OrdemColetaGestaoDao.php');
    afirmar('estatico: nem o cron nem o DAO de gestao tem DELETE FROM tb_ordens_coleta; o cron e CLI-only e aceita so --dry-run', !preg_match('/DELETE\s+FROM\s+tb_ordens_coleta/i', $srcCron . $srcDao) && str_contains($srcCron, "PHP_SAPI !== 'cli'") && str_contains($srcCron, "'--dry-run'") && str_contains($srcCron, 'GET_LOCK'));
    $srcUpdate = [];
    preg_match_all('/UPDATE tb_ordens_coleta SET status = \'INATIVA\', inativada_em = NOW\(\)\s+WHERE status = \'ATIVA\' AND criado_em < DATE_SUB\(NOW\(\), INTERVAL :dias DAY\)\s+ORDER BY id\s+LIMIT :limite/', $srcDao, $srcUpdate);
    afirmar('estatico: o UPDATE do cron usa bind (:dias/:limite), so ATIVA e criado_em < NOW() - 10 dias', count($srcUpdate[0]) === 1);

    // =====================================================================
    // B. Anexos (PDF + linha) pela idade da ORDEM e orfaos
    // =====================================================================
    $cnpjA = '11111111000111';
    $cnpjB = '22222222000122';
    $cC = ogCliente($ext, '33333333000133', 'GAMA ME');
    $cnpjC = '33333333000133';
    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    $anexo = static function (string $cnpj, string $numero, string $criadoExpr) use ($ext, $storage, $pdf): array {
        $rel = $cnpj . '/' . $numero . '_20260101000000.pdf';
        @mkdir($storage . '/ordens_coleta/' . $cnpj, 0750, true);
        file_put_contents($storage . '/ordens_coleta/' . $rel, $pdf);
        $id = ogArquivo($ext, $cnpj, $numero, $rel);
        $ext->exec("UPDATE tb_ordem_coleta_arquivos SET criado_em = $criadoExpr WHERE id = $id");

        return ['id' => $id, 'rel' => $rel];
    };
    $existe = static fn (array $a): bool => is_file($storage . '/ordens_coleta/' . $a['rel']);
    $linhaExiste = static fn (array $a): bool => (int) $ext->query('SELECT COUNT(*) FROM tb_ordem_coleta_arquivos WHERE id = ' . (int) $a['id'])->fetchColumn() === 1;

    $o = static function (int $cliente, string $numero, string $status, string $criadoExpr, ?string $inativada) use ($ext, $setCriado): int {
        $id = ogOrdem($ext, $cliente, $numero, $status, null, $inativada);
        $setCriado($id, $criadoExpr);

        return $id;
    };
    $o($cC, 'AX-ATV-11D', 'ATIVA', 'NOW() - INTERVAL 11 DAY', null);
    $x1 = $anexo($cnpjC, 'AX-ATV-11D', 'NOW() - INTERVAL 11 DAY');
    $o($cC, 'AX-INA-11D-1D', 'INATIVA', 'NOW() - INTERVAL 11 DAY', date('Y-m-d H:i:s', time() - 86400));
    $x2 = $anexo($cnpjC, 'AX-INA-11D-1D', 'NOW() - INTERVAL 11 DAY');
    $o($cC, 'AX-ATV-9D', 'ATIVA', 'NOW() - INTERVAL 9 DAY', null);
    $x3 = $anexo($cnpjC, 'AX-ATV-9D', 'NOW() - INTERVAL 9 DAY');
    $o($cC, 'AX-INA-9D', 'INATIVA', 'NOW() - INTERVAL 9 DAY', date('Y-m-d H:i:s', time() - 8 * 86400));
    $x4 = $anexo($cnpjC, 'AX-INA-9D', 'NOW() - INTERVAL 9 DAY');
    $o($cC, 'AX-INA-30D', 'INATIVA', 'NOW() - INTERVAL 30 DAY', date('Y-m-d H:i:s', time() - 20 * 86400));
    $x5 = $anexo($cnpjC, 'AX-INA-30D', 'NOW() - INTERVAL 30 DAY');
    $o($cC, 'AX-REENVIO', 'ATIVA', 'NOW() - INTERVAL 11 DAY', null);
    $x6 = $anexo($cnpjC, 'AX-REENVIO', 'NOW()');
    $x7 = $anexo($cnpjC, 'AX-ORFAO-11D', 'NOW() - INTERVAL 11 DAY');
    $x8 = $anexo($cnpjC, 'AX-ORFAO-9D', 'NOW() - INTERVAL 9 DAY');
    $o($cC, 'AX-ATV-FRONT', 'ATIVA', 'NOW() - INTERVAL 10 DAY + INTERVAL 10 MINUTE', null);
    $x9 = $anexo($cnpjC, 'AX-ATV-FRONT', 'NOW() - INTERVAL 10 DAY + INTERVAL 10 MINUTE');
    $totalAntes = $contarTudo();

    $daoArq = new OrdemColetaArquivoDao($ext);
    $ids = array_column($daoArq->listarExpirados(200), 'id');
    sort($ids);
    afirmar('listarExpirados (padrao 10 dias): so os anexos das ordens com mais de 10 dias (ATIVA 11d, INATIVA 11d, INATIVA 30d, ATIVA 11d com anexo reenviado hoje) e o orfao de 11 dias', $ids === [$x1['id'], $x2['id'], $x5['id'], $x6['id'], $x7['id']]);
    $rn = new OrdemColetaArquivoRn($daoArq, new OrdemColetaArquivoStorage($storage));
    $res = $rn->limparExpirados();
    afirmar('limparExpirados: 5 elegiveis, 5 apagados, 0 ausentes, 0 falhas (lote 200, 10 dias)', $res === ['elegiveis' => 5, 'apagados' => 5, 'ausentes' => 0, 'falhas' => 0] && OrdemColetaArquivoRn::LOTE_RETENCAO === 200);
    afirmar('expirados: arquivo no disco E linha em tb_ordem_coleta_arquivos apagados (ATIVA 11d, INATIVA 11d inativada ontem, INATIVA 30d, reenvio, orfao 11d)', array_reduce([$x1, $x2, $x5, $x6, $x7], static fn (bool $c, array $a): bool => $c && !$existe($a) && !$linhaExiste($a), true));
    afirmar('preservados com menos de 10 dias: ATIVA 9d, INATIVA 9d (inativada ha 8d), orfao 9d e ATIVA de 10 dias menos 10 min (arquivo E linha)', array_reduce([$x3, $x4, $x8, $x9], static fn (bool $c, array $a): bool => $c && $existe($a) && $linhaExiste($a), true));
    afirmar('limpeza de anexos NAO apaga nenhuma ordem (tb_ordens_coleta com a mesma contagem) e a 2a execucao nao tem elegiveis', $contarTudo() === $totalAntes && $rn->limparExpirados() === ['elegiveis' => 0, 'apagados' => 0, 'ausentes' => 0, 'falhas' => 0]);
    $semArquivoNoDisco = $anexo($cnpjC, 'AX-AUSENTE', 'NOW() - INTERVAL 12 DAY');
    unlink($storage . '/ordens_coleta/' . $semArquivoNoDisco['rel']);
    afirmar('anexo expirado cujo arquivo ja sumiu do disco: conta como ausente e a linha e apagada', $rn->limparExpirados() === ['elegiveis' => 1, 'apagados' => 0, 'ausentes' => 1, 'falhas' => 0] && !$linhaExiste($semArquivoNoDisco));

    // cron de anexos (CLI): log so com contagens, sem numero de OC/CNPJ
    $x10 = $anexo($cnpjC, 'AX-CRON-SECRETO', 'NOW() - INTERVAL 15 DAY');
    $rc = rodarCron('limpar-anexos-ordem-coleta.php');
    $logCron = $rc['log'] . "\n" . json_encode($totem->query('SELECT * FROM tb_log_sistema')->fetchAll(), JSON_UNESCAPED_UNICODE);
    afirmar('cron limpar-anexos-ordem-coleta: exit 0, 1 apagado, preservados continuam, e nenhum numero de OC/CNPJ/arquivo no log', $rc['codigo'] === 0 && str_contains($rc['log'], '1 elegivel(is), 1 arquivo(s) apagado(s)') && !$existe($x10) && !$linhaExiste($x10) && $existe($x3) && preg_match('/AX-|33333333000133|\.pdf/i', $logCron) !== 1);
    $srcRn = (string) file_get_contents($RAIZ . '/app/Dao/OrdemColetaArquivoDao.php');
    afirmar('estatico: a expiracao de anexos nao depende mais de inativada_em e usa criado_em da ordem + bind :dias', !str_contains((string) preg_replace('/\s+/', ' ', substr($srcRn, (int) strpos($srcRn, 'function listarExpirados'), 1400)), 'inativada_em') && str_contains($srcRn, 'oc.criado_em >= DATE_SUB(NOW(), INTERVAL :dias_a DAY)'));
} catch (Throwable $e) {
    afirmar('execucao sem excecao inesperada (' . get_class($e) . ' em ' . basename($e->getFile()) . ':' . $e->getLine() . ': ' . $e->getMessage() . ')', false);
}

echo "\n{$total} verificacoes, {$falhas} falha(s)\n";
exit($falhas === 0 ? 0 : 1);
