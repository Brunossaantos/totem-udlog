<?php

/**
 * Atendimento em andamento ANTES do deploy (sem veiculo_tipo_talent) chegando em `finalizar` com
 * VEICULO_CARRETA_ATIVO=true e Talent ativo (mock local 127.0.0.1; BD qa_ descartavel via
 * qa_carreta_infra). Documenta e trava o comportamento HOJE: HTTP, mensagem, estado do atendimento
 * e ausencia de chamada ao Talent. Nunca toca udlog_totem nem o Talent real.
 * Uso: php tests/manual/teste_carreta_finalizar_sem_tipo.php
 */
require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('carreta_final_sem_tipo');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dao = new AtendimentoDao($pdo);
    $ano = (int) date('Y');
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar (127.0.0.1)', $mock !== null);
    if ($mock === null) {
        throw new RuntimeException('mock indisponivel');
    }
    $amb['talent_url'] = $mock['url'];
    $_ENV['STORAGE_PATH'] = $amb['storage'];
    $cnpjCli = '11222333000181';
    $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem) VALUES ('CLI E2E', 'CLI E2E', :c, 1, 0)")->execute(['c' => $cnpjCli]);
    $envFin = ['TALENT_CHECKIN_ATIVO' => 'true'];
    $msg = 'Nao foi possivel concluir o check-in. Chame o atendimento.';

    $cenarios = [
        'expedicao sem carreta' => ['expedicao', 'FSE1A23', false],
        'expedicao com carreta' => ['expedicao', 'FSE2B34', true],
        'recebimento sem carreta' => ['recebimento', 'FSE3C45', false],
    ];
    foreach ($cenarios as $nome => [$tipo, $placa, $carreta]) {
        hdSecao($nome);
        $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, $placa, $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-FST' : null);
        $id = $f['id_atendimento'];
        if ($tipo === 'recebimento') {
            $notaDao = new App\Dao\AtendimentoNotaDao($pdo);
            talentInserirNotaComNumero($notaDao, $id, 1, '12345');
        }
        if ($carreta) {
            $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = 'REB1A23', crlv_reboque_uf = 'MG', crlv_reboque_rntc = '87654321', crlv_reboque_ano = :a, crlv_reboque_origem_validacao = 'MANUAL' WHERE id_atendimento = :i")->execute(['a' => $ano - 1, 'i' => $id]);
        }
        $antes = carRow($amb, $id);
        carAfirmar("{$nome}: pre-condicao veiculo_tipo_talent NULL (atendimento anterior ao deploy)", $antes['veiculo_tipo_talent'] === null && $antes['status'] === 'em_andamento');
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $id], $envFin);
        $row = carRow($amb, $id);
        echo "    [evidencia] HTTP {$r['status']} corpo=" . substr($r['corpo'], 0, 200) . ' talent_checkin_status=' . $row['talent_checkin_status'] . "\n";
        carAfirmar("{$nome}: HTTP 202 (ERRO_REPROCESSAVEL), sucesso=false", $r['status'] === 202 && ($r['json']['sucesso'] ?? null) === false);
        carAfirmar("{$nome}: mensagem generica \"{$msg}\" (sem expor a causa)", ($r['json']['erro'] ?? null) === $msg);
        carAfirmar("{$nome}: nenhuma chamada ao Talent", count(carTalentCapturas($mock)) === 0);
        carAfirmar("{$nome}: talent_checkin_status = ERRO_REPROCESSAVEL, atendimento segue em_andamento/confirmacao (sem senha)", $row['talent_checkin_status'] === 'ERRO_REPROCESSAVEL' && $row['status'] === 'em_andamento' && $row['talent_senha'] === null);
        $logs = (string) $pdo->query("SELECT GROUP_CONCAT(CONCAT(categoria, ':', detalhe) SEPARATOR ' | ') FROM tb_log_sistema WHERE id_atendimento = {$id}")->fetchColumn();
        carAfirmar("{$nome}: log registra categoria erro_montagem_payload (sem payload/CPF)", str_contains($logs, 'erro_montagem_payload') && !str_contains($logs, '11144477735'));
    }

    hdSecao('flag desligada: mesmo atendimento sem tipo segue o fluxo legado');
    $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'FSE4D56', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FST2');
    $r = carAt($amb, 'finalizar', ['id_atendimento' => $f['id_atendimento']], $envFin + ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('flag false: finalizar nao falha por tipo (usa crlv_tipo_veiculo): HTTP 200 e 1 chamada ao Talent', $r['status'] === 200 && count(carTalentCapturas($mock)) === 1);
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_finalizar_sem_tipo');
