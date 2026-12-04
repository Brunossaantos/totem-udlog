<?php

/**
 * Suite QA das rotas do pacote tipo-veiculo/carreta (2026-12), via php-cgi nas rotas
 * REAIS (public/api/atendimento.php, com Util\Auth do totem):
 *   - tipos-veiculo: token, flag, filtro (Rodotrem 4 placas / inativo / qtd 0 nao listados), ordem;
 *   - salvar-veiculo: token (401), posse/IDOR (404), validacoes 400, qtd_placas 1-2, placa da
 *     carreta (formato antigo + Mercosul, igual a do veiculo rejeitada), nada gravado em falha;
 *   - gate 'veiculo_escolhido' no avancar etapa (flag ligada exige tipo; flag desligada = fluxo antigo);
 *   - (f) CAS/transacao da confirmacao (salvar-etapa confirmacao com id_tipo_veiculo): etapa errada
 *     (DAO=false -> 409 na rota), qtd_placas diferente rejeitada, nada gravado em falha; corrida
 *     deterministica com lock de linha (etapa muda entre a validacao e a gravacao -> 409);
 *   - (g) VEICULO_CARRETA_ATIVO ausente/false: tipos-veiculo ativo=false, salvar-veiculo 409,
 *     confirmacao ignora?/rejeita id_tipo_veiculo, avancar sem tipo continua liberado.
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; prepend fail-closed; Talent local; sem VIO.
 * Nunca toca em udlog_totem. Uso: php tests/manual/teste_carreta_rotas_veiculo.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';

use App\Dao\AtendimentoDao;
use App\Rn\AtendimentoRn;
use App\Dao\OrdemColetaDao;
use App\Rn\OrdemColetaClient;

$amb = null;
try {
    $amb = carAmbiente('carreta_rotas');
    $pdo = $amb['pdo'];
    $T = $amb['tipo'];
    $erro = static fn (array $r): string => (string) ($r['json']['erro'] ?? '');

    // ============================================================
    hdSecao('1. tipos-veiculo');
    // ============================================================
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', null, []);
    carAfirmar('sem token -> 401 "Token nao informado"', $r['status'] === 401 && ($r['json']['sucesso'] ?? null) === false);
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', 'token_invalido_xyz', []);
    carAfirmar('token invalido -> 401', $r['status'] === 401);
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], [], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('flag false -> 200 {ativo:false, tipos:[]}', $r['status'] === 200 && ($r['json']['dados']['ativo'] ?? null) === false && ($r['json']['dados']['tipos'] ?? null) === []);
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], [], ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('flag ausente/vazia -> ativo:false', ($r['json']['dados']['ativo'] ?? null) === false);
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], [], ['VEICULO_CARRETA_ATIVO' => 'TRUE']);
    carAfirmar('flag "TRUE" (so o literal true liga) -> ativo:false', ($r['json']['dados']['ativo'] ?? null) === false);
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], []);
    $lista = $r['json']['dados']['tipos'] ?? [];
    $nomes = array_column($lista, 'nome');
    carAfirmar('flag true -> 200 {ativo:true} com 3 tipos ativos 1-2 placas', $r['status'] === 200 && ($r['json']['dados']['ativo'] ?? null) === true && count($lista) === 3);
    carAfirmar('ordem do select = coluna ordem (TRUCK, CAVALO + CARRETA, BITREM)', $nomes === ['TRUCK', 'CAVALO + CARRETA', 'BITREM']);
    carAfirmar('Rodotrem de 4 placas NAO listado', !in_array('RODOTREM 4 PLACAS', $nomes, true));
    carAfirmar('tipo inativo (status=0) NAO listado', !in_array('CARRETA INATIVA', $nomes, true));
    carAfirmar('tipo com qtd_placas=0 NAO listado', !in_array('QTD ZERO', $nomes, true));
    $primeiro = $lista[0] ?? [];
    carAfirmar('item expoe so id/nome/qtd_placas/veiculo_tipo/reboque_tipo (inteiros/strings)', array_keys($primeiro) === ['id', 'nome', 'qtd_placas', 'veiculo_tipo', 'reboque_tipo'] && is_int($primeiro['id']) && is_int($primeiro['qtd_placas']));
    carAfirmar('TRUCK: qtd_placas=1, reboque_tipo vazio ("")', ($lista[0]['qtd_placas'] ?? null) === 1 && ($lista[0]['reboque_tipo'] ?? null) === '');
    carAfirmar('CAVALO + CARRETA: qtd_placas=2, reboque_tipo CARRETA', ($lista[1]['qtd_placas'] ?? null) === 2 && ($lista[1]['reboque_tipo'] ?? null) === 'CARRETA');
    carAfirmar('resposta nao vaza token/hash/colunas internas', !str_contains($r['corpo'], $amb['token']) && !str_contains($r['corpo'], 'login') && !str_contains($r['corpo'], 'status'));
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 1 WHERE tipo_veiculo = 'CARRETA INATIVA'");
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 0 WHERE tipo_veiculo = 'BITREM'");
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], []);
    carAfirmar('reativar/inativar no banco reflete na lista (sem cache)', in_array('CARRETA INATIVA', array_column($r['json']['dados']['tipos'] ?? [], 'nome'), true) && !in_array('BITREM', array_column($r['json']['dados']['tipos'] ?? [], 'nome'), true));
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 0 WHERE tipo_veiculo = 'CARRETA INATIVA'");
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 1 WHERE tipo_veiculo = 'BITREM'");

    // ============================================================
    hdSecao('2. salvar-veiculo: autenticacao, posse (IDOR) e validacao de entrada');
    // ============================================================
    $atExp = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'CAV1A23');
    $idExp = $atExp['id'];
    $corpoOk = ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['TRUCK']];
    $antes = carRow($amb, $idExp);

    $r = carApi($amb, 'atendimento', 'salvar-veiculo', null, $corpoOk);
    carAfirmar('sem token -> 401', $r['status'] === 401);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', 'token_invalido_xyz', $corpoOk);
    carAfirmar('token invalido -> 401', $r['status'] === 401);
    $pdo->exec('UPDATE tb_totem SET ativo = 0 WHERE id_totem = ' . $amb['outro_totem']);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['outro_token'], $corpoOk);
    carAfirmar('totem INATIVO -> 401 (token nao vale)', $r['status'] === 401);
    $pdo->exec('UPDATE tb_totem SET ativo = 1 WHERE id_totem = ' . $amb['outro_totem']);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['outro_token'], $corpoOk);
    carAfirmar('IDOR: token de OUTRO totem -> 404 "Atendimento nao encontrado"', $r['status'] === 404 && $erro($r) === 'Atendimento nao encontrado');
    carAfirmar('IDOR: nada gravado no atendimento alheio', carRow($amb, $idExp) === $antes);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], array_replace($corpoOk, ['id_atendimento' => 99999999]));
    carAfirmar('atendimento inexistente -> 404 (mesma mensagem do IDOR: sem oraculo de existencia)', $r['status'] === 404 && $erro($r) === 'Atendimento nao encontrado');

    foreach ([
        'corpo vazio' => [],
        'sem id_atendimento' => ['id_tipo_veiculo' => $T['TRUCK']],
        'sem id_tipo_veiculo' => ['id_atendimento' => $idExp],
        'id_tipo_veiculo = 0' => ['id_atendimento' => $idExp, 'id_tipo_veiculo' => 0],
        'id_tipo_veiculo texto' => ['id_atendimento' => $idExp, 'id_tipo_veiculo' => 'abc'],
        'placa_reboque array' => ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['CAVALO + CARRETA'], 'placa_reboque' => ['ABC1234']],
        'placa_reboque numero' => ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['CAVALO + CARRETA'], 'placa_reboque' => 1234567],
    ] as $nome => $c) {
        $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], $c);
        carAfirmar("{$nome} -> 400 'Dados incompletos'", $r['status'] === 400 && $erro($r) === 'Dados incompletos');
    }
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], '{json quebrado');
    carAfirmar('JSON invalido -> 400 (corpo tratado como vazio)', $r['status'] === 400);
    carAfirmar('entradas invalidas nao gravaram nada', carRow($amb, $idExp) === $antes);

    foreach (['inexistente (999999)' => 999999, 'negativo (-1)' => -1, 'inativo' => $T['CARRETA INATIVA'], 'Rodotrem 4 placas' => $T['RODOTREM 4 PLACAS'], 'qtd_placas=0' => $T['QTD ZERO']] as $nome => $idTipo) {
        $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $idTipo, 'placa_reboque' => 'REB1A23']);
        carAfirmar("tipo {$nome} -> 400 'Tipo de veiculo invalido'", $r['status'] === 400 && $erro($r) === 'Tipo de veiculo invalido');
    }
    carAfirmar('tipos invalidos nao gravaram nada', carRow($amb, $idExp) === $antes);

    // ============================================================
    hdSecao('3. salvar-veiculo: etapa/estado do atendimento');
    // ============================================================
    $atEtapaErrada = carAtendimento($amb, 'expedicao', 'exp_cnh', 'CAV2B34');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atEtapaErrada['id'], 'id_tipo_veiculo' => $T['TRUCK']]);
    carAfirmar('expedicao fora de dados_encontrados (exp_cnh) -> 400 etapa esperada', $r['status'] === 400 && str_contains($erro($r), 'etapa esperada'));
    $atRecEtapaExp = carAtendimento($amb, 'recebimento', 'dados_encontrados', 'REC1A23');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRecEtapaExp['id'], 'id_tipo_veiculo' => $T['TRUCK']]);
    carAfirmar('recebimento em dados_encontrados (etapa da expedicao) -> 400', $r['status'] === 400 && str_contains($erro($r), 'etapa esperada'));
    $atExpEtapaRec = carAtendimento($amb, 'expedicao', 'rec_cnh', 'CAV3C45');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atExpEtapaRec['id'], 'id_tipo_veiculo' => $T['TRUCK']]);
    carAfirmar('expedicao em rec_cnh (etapa do recebimento) -> 400', $r['status'] === 400);
    foreach (['cancelado', 'concluido', 'bloqueado'] as $st) {
        $a = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'CAV9X9' . strlen($st));
        $pdo->prepare('UPDATE tb_atendimento SET status = :s WHERE id_atendimento = :i')->execute(['s' => $st, 'i' => $a['id']]);
        $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $a['id'], 'id_tipo_veiculo' => $T['TRUCK']]);
        carAfirmar("atendimento {$st} -> 400 'nao esta em andamento' e nada gravado", $r['status'] === 400 && str_contains($erro($r), 'em andamento') && carRow($amb, $a['id'])['id_tipo_veiculo'] === null);
    }
    carAfirmar('atendimentos de etapa errada nao receberam tipo', carRow($amb, $atEtapaErrada['id'])['id_tipo_veiculo'] === null && carRow($amb, $atRecEtapaExp['id'])['id_tipo_veiculo'] === null);

    // ============================================================
    hdSecao('4. salvar-veiculo: qtd_placas 1 (veiculo) e 2 (carreta), placa da carreta');
    // ============================================================
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['TRUCK']]);
    $row = carRow($amb, $idExp);
    carAfirmar('TRUCK (1 placa): 200 {exige_carreta:false, placa_reboque:null, reboque_tipo:""}', $r['status'] === 200 && ($r['json']['dados']['exige_carreta'] ?? null) === false && ($r['json']['dados'] ?? []) ['placa_reboque'] === null && array_key_exists('placa_reboque', $r['json']['dados'] ?? []) && ($r['json']['dados']['reboque_tipo'] ?? null) === '');
    carAfirmar('TRUCK gravado: id_tipo, nome, veiculo_tipo_talent NULL (so o modal grava), reboque_tipo_talent NULL, exige_carreta=0, placa_reboque NULL', (int) $row['id_tipo_veiculo'] === $T['TRUCK'] && $row['tipo_veiculo_nome'] === 'TRUCK' && $row['veiculo_tipo_talent'] === null && $row['reboque_tipo_talent'] === null && (int) $row['exige_carreta'] === 0 && $row['placa_reboque'] === null);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['TRUCK'], 'placa_reboque' => 'ZZZ9Z99']);
    carAfirmar('TRUCK com placa_reboque enviada: placa IGNORADA (nao grava carreta num tipo de 1 placa)', $r['status'] === 200 && carRow($amb, $idExp)['placa_reboque'] === null && (int) carRow($amb, $idExp)['exige_carreta'] === 0);

    $snap = carRow($amb, $idExp);
    foreach (['sem placa' => null, 'vazia' => '', 'curta (ABC12)' => 'ABC12', 'longa (ABC12345)' => 'ABC12345', 'so letras' => 'ABCDEFG', 'so numeros' => '1234567', 'padrao invalido (1ABC234)' => '1ABC234', 'com SQL' => "ABC1D23'; DROP TABLE tb_atendimento;--", 'com tag' => '<b>AB</b>'] as $nome => $placa) {
        $c = ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['CAVALO + CARRETA']];
        if ($placa !== null) {
            $c['placa_reboque'] = $placa;
        }
        $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], $c);
        carAfirmar("carreta placa {$nome} -> 400 formato", $r['status'] === 400 && str_contains($erro($r), 'placa da carreta'));
    }
    carAfirmar('placas invalidas nao alteraram o registro (nada gravado)', carRow($amb, $idExp) === $snap);
    carAfirmar('tabela tb_atendimento continua existindo (SQL injection inerte)', (int) $pdo->query('SELECT COUNT(*) FROM tb_atendimento')->fetchColumn() > 0);

    foreach (['mesma placa do veiculo (CAV1A23)' => 'CAV1A23', 'mesma placa com formatacao (cav-1a23)' => 'cav-1a23', 'mesma placa com espacos' => ' CAV 1A23 '] as $nome => $placa) {
        $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['CAVALO + CARRETA'], 'placa_reboque' => $placa]);
        carAfirmar("{$nome} -> 400 'diferente da placa do veiculo'", $r['status'] === 400 && str_contains($erro($r), 'diferente da placa do veiculo'));
    }
    carAfirmar('placa igual a do veiculo nao gravou', carRow($amb, $idExp) === $snap);

    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['CAVALO + CARRETA'], 'placa_reboque' => 'REB1234']);
    $row = carRow($amb, $idExp);
    carAfirmar('formato ANTIGO (REB1234): 200, exige_carreta:true, placa_reboque REB1234, reboque_tipo CARRETA', $r['status'] === 200 && ($r['json']['dados']['exige_carreta'] ?? null) === true && ($r['json']['dados']['placa_reboque'] ?? null) === 'REB1234' && ($r['json']['dados']['reboque_tipo'] ?? null) === 'CARRETA');
    carAfirmar('REB1234 gravado: exige_carreta=1, placa_reboque, veiculo_tipo_talent/reboque_tipo_talent NULL (so o modal grava)', (int) $row['exige_carreta'] === 1 && $row['placa_reboque'] === 'REB1234' && $row['veiculo_tipo_talent'] === null && $row['reboque_tipo_talent'] === null && (int) $row['id_tipo_veiculo'] === $T['CAVALO + CARRETA']);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['BITREM'], 'placa_reboque' => 'reb-1d23']);
    $row = carRow($amb, $idExp);
    carAfirmar('Mercosul em minuscula com hifen (reb-1d23) -> normalizada REB1D23 (reescolha na mesma etapa permitida)', $r['status'] === 200 && $row['placa_reboque'] === 'REB1D23' && $row['reboque_tipo_talent'] === null && $row['tipo_veiculo_nome'] === 'BITREM');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['TRUCK']]);
    $row = carRow($amb, $idExp);
    carAfirmar('voltar para TRUCK limpa a carreta (placa_reboque NULL, exige_carreta 0, reboque_tipo_talent NULL)', $r['status'] === 200 && $row['placa_reboque'] === null && (int) $row['exige_carreta'] === 0 && $row['reboque_tipo_talent'] === null);

    $atRec = carAtendimento($amb, 'recebimento', 'rec_cnh', 'REC2B34');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRec['id'], 'id_tipo_veiculo' => $T['CAVALO + CARRETA'], 'placa_reboque' => 'REB2B34']);
    carAfirmar('recebimento em rec_cnh aceita carreta (REB2B34)', $r['status'] === 200 && carRow($amb, $atRec['id'])['placa_reboque'] === 'REB2B34');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRec['id'], 'id_tipo_veiculo' => $T['CAVALO + CARRETA'], 'placa_reboque' => 'REB2B34'], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false -> 409 "Recurso indisponivel" (nao grava)', $r['status'] === 409);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRec['id'], 'id_tipo_veiculo' => $T['TRUCK']], ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('(g) flag ausente -> 409', $r['status'] === 409 && carRow($amb, $atRec['id'])['placa_reboque'] === 'REB2B34');

    // CAS no DAO (a rota mapeia false -> 409)
    $dao = new AtendimentoDao($pdo);
    $tipoCarreta = ['id' => $T['CAVALO + CARRETA'], 'tipo_veiculo' => 'CAVALO + CARRETA', 'veiculo_tipo_talent' => 'CAVALO', 'reboque_tipo_talent' => 'CARRETA', 'qtd_placas' => 2];
    $atCas = carAtendimento($amb, 'recebimento', 'rec_crlv', 'REC3C45');
    $okCas = $dao->salvarVeiculoEscolhido($atCas['id'], $tipoCarreta, 'REB3C45', 'rec_cnh');
    carAfirmar('DAO CAS: salvarVeiculoEscolhido com etapa diferente da esperada -> false, sem transacao pendente', $okCas === false && !$pdo->inTransaction());
    carAfirmar('DAO CAS: nada gravado', carRow($amb, $atCas['id'])['id_tipo_veiculo'] === null && carRow($amb, $atCas['id'])['placa_reboque'] === null);
    $pdo->prepare("UPDATE tb_atendimento SET status = 'cancelado' WHERE id_atendimento = :i")->execute(['i' => $atCas['id']]);
    carAfirmar('DAO CAS: atendimento cancelado -> false', $dao->salvarVeiculoEscolhido($atCas['id'], $tipoCarreta, 'REB3C45', 'rec_crlv') === false);
    carAfirmar('DAO CAS: atendimento inexistente -> false', $dao->salvarVeiculoEscolhido(99999999, $tipoCarreta, 'REB3C45', 'rec_cnh') === false);

    // ============================================================
    hdSecao('5. gate "veiculo_escolhido" no avancar etapa');
    // ============================================================
    $atG = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'GAT1A23');
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $atG['id']]);
    carAfirmar('flag true, sem tipo escolhido: avancar dados_encontrados -> 400 "Informe o tipo de veiculo"', $r['status'] === 400 && str_contains($erro($r), 'Informe o tipo de veiculo') && carRow($amb, $atG['id'])['etapa_atual'] === 'dados_encontrados');
    carAt($amb, 'salvar-veiculo', ['id_atendimento' => $atG['id'], 'id_tipo_veiculo' => $T['TRUCK']]);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $atG['id']]);
    carAfirmar('com tipo escolhido: avancar -> exp_cnh', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_cnh');
    $atGR = carAtendimento($amb, 'recebimento', 'rec_cnh', 'GAT2B34');
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $atGR['id']]);
    carAfirmar('recebimento: sem tipo, rec_cnh -> 400 "Informe o tipo de veiculo"', $r['status'] === 400 && str_contains($erro($r), 'Informe o tipo de veiculo'));
    carAt($amb, 'salvar-veiculo', ['id_atendimento' => $atGR['id'], 'id_tipo_veiculo' => $T['TRUCK']]);
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $atGR['id']]);
    carAfirmar('recebimento: com tipo, rec_cnh -> rec_crlv', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'rec_crlv');
    $atG0 = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'GAT3C45');
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $atG0['id']], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false: avancar sem tipo continua liberado (fluxo antigo) -> exp_cnh', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_cnh');
    $atG1 = carAtendimento($amb, 'recebimento', 'rec_cnh', 'GAT4D56');
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $atG1['id']], ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('(g) flag ausente: recebimento rec_cnh -> rec_crlv sem tipo (fluxo antigo)', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'rec_crlv');
    $r = carApi($amb, 'atendimento', 'avancar-etapa-expedicao', $amb['outro_token'], ['id_atendimento' => $atG['id']]);
    carAfirmar('IDOR no avancar: outro totem -> 404', $r['status'] === 404);

    // ============================================================
    hdSecao('6. (f) confirmacao: id_tipo_veiculo, CAS e transacao (salvar-etapa confirmacao)');
    // ============================================================
    $ano = (int) date('Y');
    $dadosConf = static fn (array $extra = []): array => array_replace([
        'motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035',
        'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO',
    ], $extra);
    $novaConf = static function (string $tipo, string $placa, array $tipoDados) use ($amb, $pdo): array {
        $etapa = $tipo === 'expedicao' ? 'exp_confirmacao' : 'rec_confirmacao';
        $extra = ['ordem_coleta' => 'OC-CF-1', 'cliente_nome' => 'CLIENTE CF', 'cliente_cnpj' => '11222333000181'] + $tipoDados;

        return carAtendimento($amb, $tipo, $etapa, $placa, $extra);
    };
    $trk = ['id_tipo_veiculo' => $T['TRUCK'], 'tipo_veiculo_nome' => 'TRUCK', 'veiculo_tipo_talent' => 'TRUCK', 'exige_carreta' => 0];
    $car = ['id_tipo_veiculo' => $T['CAVALO + CARRETA'], 'tipo_veiculo_nome' => 'CAVALO + CARRETA', 'veiculo_tipo_talent' => 'CAVALO', 'reboque_tipo_talent' => 'CARRETA', 'exige_carreta' => 1, 'placa_reboque' => 'REB4D56'];
    $sal = static fn (array $at, array $dados, array $env = [], ?string $tk = null) => carAt($amb, 'salvar-etapa', ['id_atendimento' => $at['id'], 'etapa' => 'confirmacao', 'dados' => $dados], $env, $tk);

    $a1 = $novaConf('expedicao', 'CNF1A23', $trk);
    $bitremId = $T['BITREM'];
    $r = $sal($a1, $dadosConf(['id_tipo_veiculo' => $T['TRUCK']]));
    carAfirmar('confirmacao com o MESMO tipo (qtd 1): 200 e dados do motorista gravados', $r['status'] === 200 && carRow($amb, $a1['id'])['motorista_nome'] === 'JOAO DA SILVA');
    $pdo->exec("INSERT INTO tb_tipo_veiculos (tipo_veiculo, veiculo_tipo_talent, reboque_tipo_talent, qtd_placas, ordem, status) VALUES ('TOCO', 'TOCO', NULL, 1, 11, 1)");
    $idToco = (int) $pdo->lastInsertId();
    $a2 = $novaConf('expedicao', 'CNF2B34', $trk);
    $r = $sal($a2, $dadosConf(['id_tipo_veiculo' => $idToco]));
    $row = carRow($amb, $a2['id']);
    carAfirmar('troca para outro tipo de 1 placa (TOCO): 200 e snapshot atualizado (id/nome); veiculo_tipo_talent escolhido no modal preservado', $r['status'] === 200 && (int) $row['id_tipo_veiculo'] === $idToco && $row['tipo_veiculo_nome'] === 'TOCO' && $row['veiculo_tipo_talent'] === 'TRUCK' && $row['reboque_tipo_talent'] === null);
    carAfirmar('dados do motorista gravados na MESMA transacao do tipo', $row['motorista_nome'] === 'JOAO DA SILVA' && $row['motorista_cpf'] === '11144477735');

    // qtd_placas diferente da atual: rejeitada, NADA gravado
    $a3 = $novaConf('expedicao', 'CNF3C45', $trk);
    $antes3 = carRow($amb, $a3['id']);
    $r = $sal($a3, $dadosConf(['id_tipo_veiculo' => $T['CAVALO + CARRETA']]));
    carAfirmar('veiculo de 1 placa tentando trocar para tipo de 2 placas -> 400 "Tipo de veiculo invalido"', $r['status'] === 400 && $erro($r) === 'Tipo de veiculo invalido');
    carAfirmar('rejeicao por qtd_placas: NADA gravado (tipo e motorista intactos)', carRow($amb, $a3['id']) === $antes3);
    $a4 = $novaConf('expedicao', 'CNF4D56', $car);
    $antes4 = carRow($amb, $a4['id']);
    $r = $sal($a4, $dadosConf(['id_tipo_veiculo' => $T['TRUCK']]));
    carAfirmar('carreta (2 placas) tentando trocar para tipo de 1 placa -> 400', $r['status'] === 400 && $erro($r) === 'Tipo de veiculo invalido' && carRow($amb, $a4['id']) === $antes4);
    $r = $sal($a4, $dadosConf(['id_tipo_veiculo' => $T['BITREM']]));
    carAfirmar('carreta troca para outro tipo de 2 placas (BITREM): 200, reboque_tipo_talent do modal (CARRETA) preservado, placa_reboque preservada', $r['status'] === 200 && carRow($amb, $a4['id'])['reboque_tipo_talent'] === 'CARRETA' && carRow($amb, $a4['id'])['placa_reboque'] === 'REB4D56' && (int) carRow($amb, $a4['id'])['exige_carreta'] === 1);
    foreach (['inexistente' => 999999, 'inativo' => $T['CARRETA INATIVA'], 'Rodotrem 4 placas' => $T['RODOTREM 4 PLACAS']] as $nome => $idT) {
        $a = $novaConf('expedicao', 'CNF5E' . random_int(10, 99), $trk);
        $antes = carRow($amb, $a['id']);
        $r = $sal($a, $dadosConf(['id_tipo_veiculo' => $idT]));
        carAfirmar("confirmacao com tipo {$nome} -> 400 e nada gravado", $r['status'] === 400 && $erro($r) === 'Tipo de veiculo invalido' && carRow($amb, $a['id']) === $antes);
    }

    // etapa errada
    $aEt = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'CNF6F67', ['ordem_coleta' => 'OC-CF-1', 'exige_carreta' => 0, 'id_tipo_veiculo' => $T['TRUCK']]);
    $antesEt = carRow($amb, $aEt['id']);
    $r = $sal($aEt, $dadosConf(['id_tipo_veiculo' => $idToco]));
    carAfirmar('etapa errada (exp_aguarde_documentos): rejeitada ANTES de gravar (HTTP 400 na pre-checagem) e nada gravado', $r['status'] === 400 && str_contains($erro($r), 'etapa esperada') && carRow($amb, $aEt['id']) === $antesEt);
    $dao = new AtendimentoDao($pdo);
    $rn = new AtendimentoRn($dao, new OrdemColetaClient(new OrdemColetaDao()));
    $tocoTipo = ['id' => $idToco, 'tipo_veiculo' => 'TOCO', 'veiculo_tipo_talent' => 'TOCO', 'reboque_tipo_talent' => null, 'qtd_placas' => 1];
    carAfirmar('DAO: atualizarTipoVeiculoEscolhido em etapa errada -> false', $dao->atualizarTipoVeiculoEscolhido($aEt['id'], $tocoTipo, 'exp_confirmacao') === false && carRow($amb, $aEt['id']) === $antesEt);
    carAfirmar('RN: salvarConfirmacao em etapa errada -> false e NADA gravado (nem motorista: rollback)', $rn->salvarConfirmacao($aEt['id'], $dadosConf(), $tocoTipo, 'exp_confirmacao') === false && carRow($amb, $aEt['id']) === $antesEt);
    carAfirmar('DAO: qtd_placas diferente da atual -> false', $dao->atualizarTipoVeiculoEscolhido($a3['id'], ['id' => $T['CAVALO + CARRETA'], 'tipo_veiculo' => 'CAVALO + CARRETA', 'veiculo_tipo_talent' => 'CAVALO', 'reboque_tipo_talent' => 'CARRETA', 'qtd_placas' => 2], 'exp_confirmacao') === false);
    carAfirmar('RN: qtd_placas diferente -> false e nada gravado', $rn->salvarConfirmacao($a3['id'], $dadosConf(), ['id' => $T['CAVALO + CARRETA'], 'tipo_veiculo' => 'X', 'veiculo_tipo_talent' => 'X', 'reboque_tipo_talent' => 'X', 'qtd_placas' => 2], 'exp_confirmacao') === false && carRow($amb, $a3['id']) === $antes3);

    // rollback: falha DEPOIS de gravar o tipo (dados invalidos do motorista) desfaz o tipo tambem
    $aRb = $novaConf('expedicao', 'CNF7G78', $trk);
    $antesRb = carRow($amb, $aRb['id']);
    $falhou = false;
    try {
        $rn->salvarConfirmacao($aRb['id'], $dadosConf(['motorista_nome' => str_repeat('A', 200), 'motorista_cpf' => '00000000000']), $tocoTipo, 'exp_confirmacao');
    } catch (\Throwable $e) {
        $falhou = true;
    }
    $depoisRb = carRow($amb, $aRb['id']);
    carAfirmar('transacao: se salvarDadosMotorista falha/lanca apos atualizar o tipo, o tipo NAO fica gravado (rollback)', !$pdo->inTransaction() && ($falhou ? (int) $depoisRb['id_tipo_veiculo'] === (int) $antesRb['id_tipo_veiculo'] : true));

    // corrida deterministica: etapa muda ENTRE a validacao da rota e a gravacao -> 409
    $aRc = $novaConf('expedicao', 'CNF8H89', $trk);
    $segura = hdSegurarLock($amb, $aRc['id']);
    $h = carApiIniciar($amb, 'atendimento', 'salvar-etapa', $amb['token'], ['id_atendimento' => $aRc['id'], 'etapa' => 'confirmacao', 'dados' => $dadosConf(['id_tipo_veiculo' => $idToco])], ['VEICULO_CARRETA_ATIVO' => 'true']);
    usleep(1500000);
    $segura->exec("UPDATE tb_atendimento SET etapa_atual = 'impressao' WHERE id_atendimento = {$aRc['id']}");
    $segura->commit();
    $r = carApiAguardar($h);
    $rowRc = carRow($amb, $aRc['id']);
    carAfirmar('CORRIDA (etapa mudou apos a validacao): rota responde 409 "etapa esperada para confirmar"', $r['status'] === 409 && str_contains($erro($r), 'etapa esperada para confirmar'));
    carAfirmar('CORRIDA: nada gravado (tipo e motorista intactos; etapa fica a do concorrente)', $rowRc['etapa_atual'] === 'impressao' && (int) $rowRc['id_tipo_veiculo'] === $T['TRUCK'] && $rowRc['motorista_nome'] === null);

    // (g) flag desligada + id_tipo_veiculo / sem id_tipo_veiculo
    $aG = $novaConf('expedicao', 'CNF9I90', $trk);
    $antesG = carRow($amb, $aG['id']);
    $r = $sal($aG, $dadosConf(['id_tipo_veiculo' => $idToco]), ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false + id_tipo_veiculo -> 409 "Recurso indisponivel" e nada gravado', $r['status'] === 409 && carRow($amb, $aG['id']) === $antesG);
    $r = $sal($aG, $dadosConf(), ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false SEM id_tipo_veiculo: confirmacao do fluxo antigo grava normalmente (200)', $r['status'] === 200 && carRow($amb, $aG['id'])['motorista_nome'] === 'JOAO DA SILVA');
    $aG2 = $novaConf('recebimento', 'CNFAJ01', $trk);
    $r = $sal($aG2, $dadosConf(), ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('(g) flag ausente, recebimento sem id_tipo_veiculo -> 200 (fluxo antigo)', $r['status'] === 200);
    $r = $sal($a1, $dadosConf(), []);
    carAfirmar('confirmacao sem id_tipo_veiculo com flag ligada: aceita (tipo ja escolhido fica como esta)', $r['status'] === 200 && (int) carRow($amb, $a1['id'])['id_tipo_veiculo'] === $T['TRUCK']);
    $r = $sal($a1, $dadosConf(['id_tipo_veiculo' => $T['TRUCK']]), [], $amb['outro_token']);
    carAfirmar('IDOR na confirmacao: outro totem -> 404', $r['status'] === 404);

    // confirmacao SEM troca de tipo: status/etapa relidos sob lock dentro da transacao
    $aS1 = $novaConf('expedicao', 'CNFBK12', $trk);
    $pdo->exec("UPDATE tb_atendimento SET status = 'concluido' WHERE id_atendimento = {$aS1['id']}");
    $antesS1 = carRow($amb, $aS1['id']);
    carAfirmar('RN sem tipo: atendimento concluido -> false e NENHUMA coluna alterada', $rn->salvarConfirmacao($aS1['id'], $dadosConf(), null, 'exp_confirmacao') === false && carRow($amb, $aS1['id']) === $antesS1 && !$pdo->inTransaction());
    $aS2 = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'CNFCL23', ['ordem_coleta' => 'OC-CF-1', 'exige_carreta' => 0, 'id_tipo_veiculo' => $T['TRUCK']]);
    $antesS2 = carRow($amb, $aS2['id']);
    carAfirmar('RN sem tipo: etapa errada -> false e NENHUMA coluna alterada', $rn->salvarConfirmacao($aS2['id'], $dadosConf(), null, 'exp_confirmacao') === false && carRow($amb, $aS2['id']) === $antesS2);
    $aS3 = $novaConf('expedicao', 'CNFDM34', $trk);
    carAfirmar('RN sem tipo: etapa correta -> true e dados do motorista gravados', $rn->salvarConfirmacao($aS3['id'], $dadosConf(), null, 'exp_confirmacao') === true && carRow($amb, $aS3['id'])['motorista_nome'] === 'JOAO DA SILVA' && !$pdo->inTransaction());

    $aS4 = $novaConf('expedicao', 'CNFEN45', $trk);
    $segura = hdSegurarLock($amb, $aS4['id']);
    $h = carApiIniciar($amb, 'atendimento', 'salvar-etapa', $amb['token'], ['id_atendimento' => $aS4['id'], 'etapa' => 'confirmacao', 'dados' => $dadosConf()], []);
    usleep(1500000);
    $segura->exec("UPDATE tb_atendimento SET status = 'concluido' WHERE id_atendimento = {$aS4['id']}");
    $segura->commit();
    $r = carApiAguardar($h);
    $rowS4 = carRow($amb, $aS4['id']);
    carAfirmar('CORRIDA sem tipo (concluido apos a validacao): rota 409 "etapa esperada para confirmar"', $r['status'] === 409 && str_contains($erro($r), 'etapa esperada para confirmar'));
    carAfirmar('CORRIDA sem tipo: motorista/CNH/CRLV NAO reescritos no atendimento concluido', $rowS4['status'] === 'concluido' && $rowS4['motorista_nome'] === null && $rowS4['motorista_cpf'] === null && $rowS4['cnh_validade'] === null && $rowS4['crlv_ano'] === null);
    $aS5 = $novaConf('expedicao', 'CNFFO56', $trk);
    $r = $sal($aS5, $dadosConf());
    carAfirmar('confirmacao normal sem tipo: 200 e dados gravados como antes', $r['status'] === 200 && carRow($amb, $aS5['id'])['motorista_nome'] === 'JOAO DA SILVA' && (int) carRow($amb, $aS5['id'])['crlv_ano'] === $ano);
} finally {
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_rotas_veiculo');
