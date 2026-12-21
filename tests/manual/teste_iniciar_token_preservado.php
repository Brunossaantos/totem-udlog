<?php

/**
 * Teste: o aceite LGPD (token de uso unico, validade de 10 min) NAO e consumido quando a consulta de
 * ordens da Expedicao falha (placa sem OC = 400, banco externo indisponivel = 502). Antes, o token era
 * consumido e o atendimento criado ANTES da consulta: a placa sem OC deixava um atendimento 'em_andamento'
 * orfao (o front nunca recebia o id) e a nova tentativa na mesma tela voltava ao termo (409).
 * Roda SO em banco QA descartavel `qa_qr_exclusivo_<hex>` (nunca udlog_totem). Cada cenario do controller roda
 * em subprocesso (Resposta::erro()/sucesso() chamam exit()). Sem Talent/VIO/SIC.
 *
 * Uso: php tests/manual/teste_iniciar_token_preservado.php
 */

if (($argv[1] ?? '') === '--caso') {
    require_once __DIR__ . '/../../vendor/autoload.php';

    $dotenv = \Dotenv\Dotenv::createImmutable(__DIR__ . '/../../');
    $dotenv->load();

    $pdo = \Util\Conexao::obter();
    $idTotem = (int) $argv[2];
    $tipo = $argv[3];
    $placa = $argv[4];
    $token = $argv[5];
    if (($argv[6] ?? '') === 'banco_externo_fora') {
        $_ENV['DB_HOST'] = '127.0.0.1';
        $_ENV['DB_PORT'] = '1';
        $_ENV['GESTAO_COLETAS_DB_NAME'] = 'inexistente_para_teste';
    }

    $lgpdRn = new \App\Rn\LgpdRn(new \App\Dao\AceiteLgpdDao($pdo));
    $atendimentoRn = new \App\Rn\AtendimentoRn(new \App\Dao\AtendimentoDao($pdo), new \App\Rn\OrdemColetaClient(new \App\Dao\OrdemColetaDao()));
    $talentRn = new \App\Rn\TalentRn(new \App\Rn\TalentClient('', ''), new \App\Dao\AtendimentoDao($pdo), $_ENV['STORAGE_PATH']);
    $controller = new \App\Controller\AtendimentoController($atendimentoRn, $talentRn, new \App\Dao\AtendimentoNotaDao($pdo), null, null, null, null, null, $lgpdRn, $pdo);
    $controller->iniciar($idTotem, ['tipo' => $tipo, 'placa' => $placa, 'token_aceite' => $token]);
    exit(0);
}

require_once __DIR__ . '/qa_oc_anexo_infra.php';

use Util\Conexao;
use Util\ConexaoGestaoColetas;

[$pdoQaAdm, $bancoQa, $storageQa] = ocQaCriarAmbiente();
register_shutdown_function(static function () use ($bancoQa, $storageQa): void {
    ocQaLimpar($bancoQa, $storageQa);
});
$pdo = Conexao::obter();
$pdoExterno = ConexaoGestaoColetas::obter();
if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $bancoQa || $pdoExterno->query('SELECT DATABASE()')->fetchColumn() !== $bancoQa) {
    fwrite(STDERR, "banco nao e o QA\n");
    exit(3);
}
$pdoExterno->exec('ALTER TABLE tb_ordens_coleta ADD COLUMN email_recebido_id BIGINT UNSIGNED NOT NULL DEFAULT 1');
$pdoExterno->exec("INSERT INTO tb_clientes (id, razao_social, cnpj, status) VALUES (8, 'AKRO-PLASTIC', '08888888000188', 'ATIVO')");
$pdoExterno->exec("INSERT INTO tb_ordens_coleta (numero_ordem_coleta, cliente_id, placa_prevista, status) VALUES ('OC-TESTE-005', 8, 'TST0A01', 'ATIVA')");

$pdo->exec("INSERT INTO tb_totem (codigo, nome, token_api, ativo) VALUES ('TESTE_TOKEN_PRESERVADO', 'Totem Teste Token', 'token_" . bin2hex(random_bytes(8)) . "', 1)");
$idTotem = (int) $pdo->lastInsertId();
$pdo->exec("INSERT INTO tb_totem (codigo, nome, token_api, ativo) VALUES ('TESTE_TOKEN_OUTRO', 'Outro Totem', 'token_" . bin2hex(random_bytes(8)) . "', 1)");
$idOutro = (int) $pdo->lastInsertId();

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

function rodar(int $idTotem, string $tipo, string $placa, string $token, string $modo = ''): string
{
    $cmd = escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg(__DIR__ . '/qa_oc_anexo_prepend.php') . ' ' . escapeshellarg(__FILE__) . ' --caso ' . $idTotem . ' ' . escapeshellarg($tipo) . ' ' . escapeshellarg($placa) . ' ' . escapeshellarg($token) . ($modo !== '' ? ' ' . escapeshellarg($modo) : '');
    exec($cmd, $saida);
    return implode("\n", $saida);
}

function novoToken(PDO $pdo, int $idTotem): string
{
    return (new \App\Rn\LgpdRn(new \App\Dao\AceiteLgpdDao($pdo)))->emitir($idTotem)['token_aceite'];
}
function statusToken(PDO $pdo, string $token): ?string
{
    $s = $pdo->prepare('SELECT status FROM tb_lgpd_aceite WHERE token_hash = :h');
    $s->execute(['h' => hash('sha256', $token)]);
    $v = $s->fetchColumn();
    return $v === false ? null : (string) $v;
}
function atendimentos(PDO $pdo, int $idTotem): int
{
    $s = $pdo->prepare('SELECT COUNT(*) FROM tb_atendimento WHERE id_totem = :t');
    $s->execute(['t' => $idTotem]);
    return (int) $s->fetchColumn();
}

echo "== Expedicao: placa sem OC (400) preserva o token e nao cria atendimento\n";
$t1 = novoToken($pdo, $idTotem);
$o = rodar($idTotem, 'expedicao', 'ZZZ9Z99', $t1);
afirmar('placa sem OC: 400 com a mensagem de nenhuma ordem', str_contains($o, 'Nenhuma ordem de coleta em aberto'));
afirmar('placa sem OC: token continua PENDENTE_USO (' . statusToken($pdo, $t1) . ')', statusToken($pdo, $t1) === 'PENDENTE_USO');
afirmar('placa sem OC: nenhum atendimento criado (orfao) (' . atendimentos($pdo, $idTotem) . ')', atendimentos($pdo, $idTotem) === 0);
$o = rodar($idTotem, 'expedicao', 'ZZZ9Z98', $t1);
afirmar('2a placa errada com o MESMO token: ainda 400 (e nao 409)', str_contains($o, 'Nenhuma ordem de coleta em aberto') && !str_contains($o, 'Aceite de privacidade'));
afirmar('2a placa errada: token ainda PENDENTE_USO e 0 atendimentos', statusToken($pdo, $t1) === 'PENDENTE_USO' && atendimentos($pdo, $idTotem) === 0);
$o = rodar($idTotem, 'expedicao', 'TST0A01', $t1);
afirmar('placa certa com o MESMO token: segue para dados_encontrados', str_contains($o, '"proxima_tela":"dados_encontrados"') && str_contains($o, 'OC-TESTE-005'));
afirmar('apos sucesso: token USADO e 1 atendimento', statusToken($pdo, $t1) === 'USADO' && atendimentos($pdo, $idTotem) === 1);
$st = $pdo->query("SELECT status, etapa_atual FROM tb_atendimento WHERE id_totem = " . $idTotem)->fetch(PDO::FETCH_ASSOC);
afirmar('atendimento criado em_andamento/placa com a OC selecionada', $st && $st['status'] === 'em_andamento');
$o = rodar($idTotem, 'expedicao', 'TST0A01', $t1);
afirmar('uso unico: reutilizar o token usado = 409', str_contains($o, 'Aceite de privacidade invalido ou expirado') && atendimentos($pdo, $idTotem) === 1);

echo "\n== Expedicao: banco externo indisponivel (502) preserva o token\n";
$t2 = novoToken($pdo, $idTotem);
$antes = atendimentos($pdo, $idTotem);
$o = rodar($idTotem, 'expedicao', 'TST0A01', $t2, 'banco_externo_fora');
afirmar('banco externo fora: 502 generico', str_contains($o, 'Nao foi possivel consultar as ordens de coleta agora'));
afirmar('banco externo fora: token PENDENTE_USO, sem atendimento novo', statusToken($pdo, $t2) === 'PENDENTE_USO' && atendimentos($pdo, $idTotem) === $antes);
$o = rodar($idTotem, 'expedicao', 'TST0A01', $t2);
afirmar('banco externo de volta: mesmo token funciona', str_contains($o, '"proxima_tela":"dados_encontrados"') && statusToken($pdo, $t2) === 'USADO');

echo "\n== Token invalido, expirado ou de outro totem: 409 sem consultar nem consumir\n";
$t3 = novoToken($pdo, $idTotem);
$pdo->exec("UPDATE tb_lgpd_aceite SET expira_em = NOW() - INTERVAL 1 SECOND WHERE token_hash = '" . hash('sha256', $t3) . "'");
$antes = atendimentos($pdo, $idTotem);
$o = rodar($idTotem, 'expedicao', 'TST0A01', $t3);
afirmar('token expirado (placa com OC): 409', str_contains($o, 'Aceite de privacidade invalido ou expirado'));
afirmar('token expirado: continua PENDENTE_USO e nao cria atendimento', statusToken($pdo, $t3) === 'PENDENTE_USO' && atendimentos($pdo, $idTotem) === $antes);
$o = rodar($idTotem, 'expedicao', 'ZZZ9Z99', $t3);
afirmar('token expirado (placa sem OC): 409 e nao revela se existe OC', str_contains($o, 'Aceite de privacidade invalido ou expirado') && !str_contains($o, 'Nenhuma ordem'));
$t4 = novoToken($pdo, $idOutro);
$o = rodar($idTotem, 'expedicao', 'ZZZ9Z99', $t4);
afirmar('token emitido para OUTRO totem: 409 e nao revela OC', str_contains($o, 'Aceite de privacidade invalido ou expirado') && !str_contains($o, 'Nenhuma ordem') && statusToken($pdo, $t4) === 'PENDENTE_USO');
$o = rodar($idTotem, 'expedicao', 'ZZZ9Z99', str_repeat('a', 64));
afirmar('token bem formado mas inexistente: 409', str_contains($o, 'Aceite de privacidade invalido ou expirado'));
$o = rodar($idTotem, 'expedicao', 'TST0A01', 'curto');
afirmar('token mal formado: 409', str_contains($o, 'Aceite de privacidade invalido ou expirado'));

echo "\n== Termo de outra versao: nao utilizavel\n";
$t5 = novoToken($pdo, $idTotem);
$pdo->exec("UPDATE tb_lgpd_aceite SET versao_termo = 'versao-antiga' WHERE token_hash = '" . hash('sha256', $t5) . "'");
$o = rodar($idTotem, 'expedicao', 'ZZZ9Z99', $t5);
afirmar('versao do termo diferente da vigente: 409', str_contains($o, 'Aceite de privacidade invalido ou expirado') && !str_contains($o, 'Nenhuma ordem'));

echo "\n== Recebimento: comportamento inalterado (consome e cria)\n";
$t6 = novoToken($pdo, $idTotem);
$antes = atendimentos($pdo, $idTotem);
$o = rodar($idTotem, 'recebimento', 'ABC1D23', $t6);
afirmar('recebimento: digitalizacao_notas', str_contains($o, '"proxima_tela":"digitalizacao_notas"'));
afirmar('recebimento: token USADO e atendimento criado', statusToken($pdo, $t6) === 'USADO' && atendimentos($pdo, $idTotem) === $antes + 1);
$o = rodar($idTotem, 'recebimento', 'ABC1D23', $t6);
afirmar('recebimento: reutilizar o token = 409', str_contains($o, 'Aceite de privacidade invalido ou expirado'));

echo "\n$total verificacoes: " . ($total - $falhas) . " ok, $falhas falhas\n";
exit($falhas > 0 ? 1 : 0);
