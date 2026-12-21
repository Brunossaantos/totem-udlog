<?php

/**
 * Teste: reconciliacao de atendimentos orfaos na etapa 'placa' feita pelo `iniciar` (M5 da auditoria de
 * inatividade). Ao criar um atendimento novo, o servidor cancela (UPDATE condicional) os atendimentos do MESMO totem
 * em_andamento + etapa 'placa' + Talent NAO_ENVIADO + nada lido (cnh/crlv/crlv_reboque PENDENTE, 0 notas) criados ha
 * mais de AtendimentoRn::ORFAO_PLACA_MIN_SEGUNDOS, no maximo AtendimentoRn::ORFAO_PLACA_LOTE_MAX (10, igual ao teto de logs por requisicao) por chamada, com 1 log
 * `atendimento_cancelado` (encerrado_por=reconciliado_iniciar). A reconciliacao nunca falha o `iniciar`.
 *
 * Roda SO em banco `qa_` descartavel (nunca udlog_totem), Talent/VIO/SIC inalcancaveis; o `iniciar` roda na rota real
 * (php-cgi) com Recebimento (sem banco externo).
 *
 * Uso: php tests/manual/teste_reconciliar_orfaos_placa.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';

use App\Dao\AtendimentoDao;
use App\Rn\AtendimentoRn;
use App\Rn\LgpdRn;
use App\Dao\AceiteLgpdDao;

$amb = null;
try {
    $amb = carAmbiente('reconciliar_orfaos_placa');
    $pdo = $amb['pdo'];

    $envelhecer = static function (int $id, int $segundos) use ($pdo): void {
        $pdo->prepare('UPDATE tb_atendimento SET criado_em = DATE_SUB(NOW(), INTERVAL :s SECOND) WHERE id_atendimento = :i')->execute(['s' => $segundos, 'i' => $id]);
    };
    $orfao = static function (string $placa, array $extra = [], int $idade = 120, ?int $totem = null, string $etapa = 'placa') use ($amb, $envelhecer): int {
        $at = carAtendimento($amb, 'expedicao', $etapa, $placa, $extra, $totem);
        $envelhecer($at['id'], $idade);

        return $at['id'];
    };
    $status = static fn (int $id): string => (string) $pdo->query('SELECT status FROM tb_atendimento WHERE id_atendimento = ' . $id)->fetchColumn();
    $linhas = static function (int $id) use ($pdo): array {
        $s = $pdo->prepare("SELECT detalhe, nivel FROM tb_log_sistema WHERE id_atendimento = :i AND categoria = 'atendimento_cancelado'");
        $s->execute(['i' => $id]);

        return $s->fetchAll(PDO::FETCH_ASSOC);
    };
    $token = static fn (): string => (new LgpdRn(new AceiteLgpdDao($pdo)))->emitir($amb['totem'])['token_aceite'];
    $iniciar = static fn (?string $tk = null): array => carAt($amb, 'iniciar', ['tipo' => 'recebimento', 'placa' => 'NOV1A23', 'token_aceite' => $tk ?? $token()]);
    $rn = new AtendimentoRn(new AtendimentoDao($pdo), new \App\Rn\OrdemColetaClient(new \App\Dao\OrdemColetaDao()));

    hdSecao('1. constantes');
    carAfirmar('janela minima 30 s e lote maximo 10 (= LogSistema::TETO_POR_REQUISICAO)', AtendimentoRn::ORFAO_PLACA_MIN_SEGUNDOS === 30 && AtendimentoRn::ORFAO_PLACA_LOTE_MAX === 10 && AtendimentoRn::ORFAO_PLACA_LOTE_MAX <= \Util\LogSistema::TETO_POR_REQUISICAO);
    carAfirmar('encerrado_por reconciliado_iniciar esta no catalogo de logs', in_array('reconciliado_iniciar', \Util\LogCatalogo::ENCERRADO_POR, true));
    carAfirmar('o totem NAO consegue enviar reconciliado_iniciar como origem do cancelar', \Util\LogMotivo::origemCancelamento('reconciliado_iniciar') === 'nao_informado');

    hdSecao('2. iniciar (rota real) cancela os orfaos antigos do mesmo totem e so eles');
    $alvo1 = $orfao('RCO1A01');
    $alvo2 = $orfao('RCO1A02', ['tipo' => 'expedicao'], 31);
    $recente = $orfao('RCO2A01', [], 5);
    $limite = $orfao('RCO2A02', [], 29);
    $outroTotem = $orfao('RCO3A01', [], 120, $amb['outro_totem']);
    $outraEtapa = $orfao('RCO4A01', [], 120, null, 'dados_encontrados');
    $concluido = $orfao('RCO5A01', [], 120);
    $pdo->exec("UPDATE tb_atendimento SET status = 'concluido' WHERE id_atendimento = $concluido");
    $cancelado = $orfao('RCO5A02', [], 120);
    $pdo->exec("UPDATE tb_atendimento SET status = 'cancelado' WHERE id_atendimento = $cancelado");
    $talent = [];
    foreach (['ENVIANDO', 'ENVIO_INDETERMINADO', 'ENVIADO', 'ERRO_REPROCESSAVEL'] as $i => $ts) {
        $talent[$ts] = $orfao('RCO6A0' . $i, ['talent_checkin_status' => $ts]);
    }
    $cnhLida = $orfao('RCO7A01', ['cnh_status_processamento' => 'CONCLUIDO']);
    $crlvLido = $orfao('RCO7A02', ['crlv_status_processamento' => 'ERRO']);
    $reboqueLido = $orfao('RCO7A03', ['crlv_reboque_status_processamento' => 'ENVIANDO']);
    $comNota = $orfao('RCO7A04');
    hdCriarNota($pdo, ['id' => $comNota], 1, '1234', 'PENDENTE', null, false);

    $r = $iniciar();
    $idNovo = (int) ($r['json']['dados']['id_atendimento'] ?? ($r['json']['id_atendimento'] ?? 0));
    carAfirmar('iniciar responde 200 com id_atendimento e digitalizacao_notas', $r['status'] === 200 && $idNovo > 0 && str_contains($r['corpo'], 'digitalizacao_notas'));
    carAfirmar('orfaos antigos do mesmo totem (120 s e 31 s): cancelados', $status($alvo1) === 'cancelado' && $status($alvo2) === 'cancelado');
    carAfirmar('o proprio atendimento novo continua em_andamento', $status($idNovo) === 'em_andamento');
    carAfirmar('mais novo que 30 s (5 s e 29 s): intactos', $status($recente) === 'em_andamento' && $status($limite) === 'em_andamento');
    carAfirmar('outro totem: intacto', $status($outroTotem) === 'em_andamento');
    carAfirmar('outra etapa: intacto', $status($outraEtapa) === 'em_andamento');
    carAfirmar('concluido continua concluido; cancelado continua cancelado', $status($concluido) === 'concluido' && $status($cancelado) === 'cancelado');
    foreach ($talent as $ts => $id) {
        carAfirmar("talent {$ts}: intacto", $status($id) === 'em_andamento');
    }
    carAfirmar('cnh/crlv/crlv_reboque ja processados: intactos', $status($cnhLida) === 'em_andamento' && $status($crlvLido) === 'em_andamento' && $status($reboqueLido) === 'em_andamento');
    carAfirmar('com nota gravada: intacto', $status($comNota) === 'em_andamento');

    hdSecao('3. log: 1 por cancelamento, encerrado_por novo, sem PII');
    foreach ([$alvo1, $alvo2] as $id) {
        $l = $linhas($id);
        carAfirmar("atendimento {$id}: exatamente 1 log com etapa=placa;encerrado_por=reconciliado_iniciar", count($l) === 1 && $l[0]['detalhe'] === 'etapa=placa;encerrado_por=reconciliado_iniciar');
    }
    $todos = (string) $pdo->query("SELECT GROUP_CONCAT(CONCAT_WS('|', detalhe, mensagem)) FROM tb_log_sistema WHERE categoria = 'atendimento_cancelado'")->fetchColumn();
    carAfirmar('log sem placa, CPF ou nome', !str_contains($todos, 'RCO1A01') && !str_contains($todos, 'RCO1A02') && preg_match('/\d{11}/', $todos) !== 1);
    carAfirmar('nenhum log para os que nao foram cancelados', $linhas($recente) === [] && $linhas($outroTotem) === [] && $linhas($comNota) === [] && $linhas($talent['ENVIANDO']) === [] && $linhas($idNovo) === []);

    hdSecao('4. idempotencia: segundo iniciar nao recancela nem duplica log');
    $r2 = $iniciar();
    carAfirmar('segundo iniciar 200', $r2['status'] === 200);
    carAfirmar('logs dos ja cancelados continuam 1', count($linhas($alvo1)) === 1 && count($linhas($alvo2)) === 1);
    carAfirmar('o primeiro atendimento novo (> 30 s? nao: recem criado) continua em_andamento', $status($idNovo) === 'em_andamento');
    $envelhecer($idNovo, 120);
    $r3 = $iniciar();
    carAfirmar('com 120 s, o atendimento novo anterior (orfao em placa do mesmo totem) e cancelado pelo iniciar seguinte', $r3['status'] === 200 && $status($idNovo) === 'cancelado' && count($linhas($idNovo)) === 1);

    hdSecao('5. Rn direta: o proprio atendimento novo e excluido mesmo velho; contagem de rowCount');
    $velho = $orfao('RCO8A01', [], 300);
    carAfirmar('id_atual igual ao orfao: nao cancela', $rn->reconciliarOrfaosEmPlaca($amb['totem'], $velho) === 0 && $status($velho) === 'em_andamento');
    carAfirmar('com id_atual diferente: cancela 1 e devolve 1', $rn->reconciliarOrfaosEmPlaca($amb['totem'], $velho + 100000) === 1 && $status($velho) === 'cancelado');
    carAfirmar('chamada repetida: 0', $rn->reconciliarOrfaosEmPlaca($amb['totem'], $velho + 100000) === 0);

    hdSecao('6. limite de lote (rota real: logs gravados no fim da requisicao)');
    \Util\LogSistema::descarregar();
    $ids = [];
    for ($i = 0; $i < 15; $i++) {
        $ids[] = $orfao('RCL' . str_pad((string) $i, 4, '0', STR_PAD_LEFT), [], 500);
    }
    $contar = static fn (): int => count(array_filter($ids, static fn ($id) => $status($id) === 'cancelado'));
    $logsDe = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM tb_log_sistema WHERE categoria = 'atendimento_cancelado' AND detalhe LIKE '%reconciliado_iniciar%' AND id_atendimento IN (" . implode(',', $ids) . ')')->fetchColumn();
    $iniciar();
    carAfirmar('1o iniciar cancela no maximo 10 (cancelou ' . $contar() . ')', $contar() === 10);
    carAfirmar('1 log por cancelado no lote (' . $logsDe() . ')', $logsDe() === 10);
    $iniciar();
    carAfirmar('2o iniciar cancela os 5 restantes (' . $contar() . ')', $contar() === 15);
    carAfirmar('15 logs no total, 1 por atendimento (' . $logsDe() . ')', $logsDe() === 15);

    \Util\LogSistema::descarregar();
    hdSecao('7. falha da reconciliacao nao quebra o iniciar nem o atendimento novo');
    $falho = $orfao('RCF1A01', [], 500);
    $pdo->exec('RENAME TABLE tb_atendimento_nota TO tb_atendimento_nota_qa_off');
    try {
        carAfirmar('Rn captura a excecao e devolve 0', $rn->reconciliarOrfaosEmPlaca($amb['totem'], 999999999) === 0);
        $r4 = $iniciar();
        $idNovo4 = (int) ($r4['json']['dados']['id_atendimento'] ?? ($r4['json']['id_atendimento'] ?? 0));
        carAfirmar('iniciar segue 200 com id e proxima_tela', $r4['status'] === 200 && $idNovo4 > 0 && str_contains($r4['corpo'], 'digitalizacao_notas'));
        carAfirmar('atendimento novo criado e o orfao nao foi tocado', $status($idNovo4) === 'em_andamento' && $status($falho) === 'em_andamento');
    } finally {
        $pdo->exec('RENAME TABLE tb_atendimento_nota_qa_off TO tb_atendimento_nota');
    }
    $r5 = $iniciar();
    carAfirmar('restaurada a tabela, o proximo iniciar volta a reconciliar o orfao', $r5['status'] === 200 && $status($falho) === 'cancelado');
} finally {
    \Util\LogSistema::descarregar();
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_reconciliar_orfaos_placa');
