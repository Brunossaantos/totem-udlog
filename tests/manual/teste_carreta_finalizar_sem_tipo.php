<?php

/**
 * Atendimento em andamento ANTES do deploy (sem veiculo_tipo_talent) chegando em `finalizar` com
 * VEICULO_CARRETA_ATIVO=true e Talent ativo (mock local 127.0.0.1; BD qa_ descartavel via
 * qa_carreta_infra). Trava o comportamento: HTTP 422 com mensagem fixa, checagem antes do Talent, estado do atendimento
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
        $msgEsperada = $carreta ? 'Selecione o tipo do veiculo e da carreta antes de concluir' : 'Selecione o tipo do veiculo antes de concluir';
        carAfirmar("{$nome}: HTTP 422, sucesso=false", $r['status'] === 422 && ($r['json']['sucesso'] ?? null) === false);
        carAfirmar("{$nome}: mensagem fixa \"{$msgEsperada}\"", ($r['json']['erro'] ?? null) === $msgEsperada);
        carAfirmar("{$nome}: resposta sem dados extras", !isset($r['json']['dados']) && !str_contains($r['corpo'], '11144477735'));
        carAfirmar("{$nome}: nenhuma chamada ao Talent", count(carTalentCapturas($mock)) === 0);
        carAfirmar("{$nome}: talent_checkin_status segue NAO_ENVIADO, atendimento em_andamento/confirmacao (sem senha)", $row['talent_checkin_status'] === 'NAO_ENVIADO' && $row['status'] === 'em_andamento' && $row['talent_senha'] === null);
        $logs = (string) $pdo->query("SELECT GROUP_CONCAT(CONCAT(categoria, ':', detalhe) SEPARATOR ' | ') FROM tb_log_sistema WHERE id_atendimento = {$id}")->fetchColumn();
        carAfirmar("{$nome}: nenhum log de erro de montagem/Talent", !str_contains($logs, 'erro_montagem_payload') && !str_contains($logs, 'talent_'));
    }

    hdSecao('so o tipo da carreta falta (veiculo escolhido)');
    $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'FSE5E67', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FST3');
    $idR = $f['id_atendimento'];
    $pdo->prepare("UPDATE tb_atendimento SET veiculo_tipo_talent = 'CAMINHAO', exige_carreta = 1, placa_reboque = 'REB2B34', crlv_reboque_uf = 'MG', crlv_reboque_rntc = '87654321', crlv_reboque_ano = :a, crlv_reboque_origem_validacao = 'MANUAL' WHERE id_atendimento = :i")->execute(['a' => $ano - 1, 'i' => $idR]);
    $r = carAt($amb, 'finalizar', ['id_atendimento' => $idR], $envFin);
    $row = carRow($amb, $idR);
    carAfirmar('so reboque: HTTP 422 "Selecione o tipo da carreta antes de concluir"', $r['status'] === 422 && ($r['json']['erro'] ?? null) === 'Selecione o tipo da carreta antes de concluir');
    carAfirmar('so reboque: sem chamada ao Talent, status NAO_ENVIADO, em_andamento', count(carTalentCapturas($mock)) === 0 && $row['talent_checkin_status'] === 'NAO_ENVIADO' && $row['status'] === 'em_andamento');

    hdSecao('Talent desligado: a checagem de tipo vem antes do 503');
    $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'FSE6F78', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FST4');
    $r = carAt($amb, 'finalizar', ['id_atendimento' => $f['id_atendimento']], ['TALENT_CHECKIN_ATIVO' => 'false']);
    carAfirmar('Talent off + sem tipo: HTTP 422 (nao 503)', $r['status'] === 422 && count(carTalentCapturas($mock)) === 0);

    hdSecao('flag desligada: mesmo atendimento sem tipo segue o fluxo legado');
    $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'FSE4D56', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FST2');
    $r = carAt($amb, 'finalizar', ['id_atendimento' => $f['id_atendimento']], $envFin + ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('flag false: legado, HTTP 200 e 1 chamada ao Talent', $r['status'] === 200 && count(carTalentCapturas($mock)) === 1);
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_finalizar_sem_tipo');
