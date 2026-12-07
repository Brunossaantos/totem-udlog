<?php

/**
 * Suite QA das rotas do pacote tipo-veiculo/carreta (2026-12), via php-cgi nas rotas
 * REAIS (public/api/atendimento.php, com Util\Auth do totem). Contrato atual (decisao do usuario):
 * a etapa "Veiculo" so pergunta "possui carreta?"; o tipo vem dos modais Talent e a placa da
 * carreta vem do CRLV da carreta (nao e mais digitada):
 *   - tipos-veiculo: token, flag, filtro (4 placas / inativo / qtd 0 nao listados), ordem;
 *   - salvar-veiculo {id_atendimento, possui_carreta}: token (401), posse/IDOR (404), validacoes 400,
 *     Sim/Nao, idempotencia, limpeza da carreta ao mudar para Nao, flag (409), CAS/corrida (409);
 *   - gate 'veiculo_escolhido' (exige_carreta NOT NULL ou id_tipo_veiculo legado; flag off = fluxo antigo);
 *   - confirmacao: id_tipo_veiculo ignorado sem erro (front antigo em cache), CAS/transacao/corrida;
 *   - dados_confirmacao expoe exige_carreta e placa_reboque.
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
    carAfirmar('flag true -> 200 {ativo:true} com 28 tipos ativos 1-2 placas', $r['status'] === 200 && ($r['json']['dados']['ativo'] ?? null) === true && count($lista) === 28);
    carAfirmar('ordem do select = coluna ordem (13 veiculos e depois 15 reboques do catalogo)', $nomes === ['Truck', 'Toco', 'Cavalo Mecânico', 'VAN', 'Utilitário', 'Carreta', '3/4', 'Moto (coleta)', 'Veículo passeio', 'Pick-up', 'Furgão', 'Bitruck', 'Outros', 'Aberta', 'Fechada/Baú', 'Granelera', 'Porta Container', 'Sider', 'Grade Baixa', 'Silo', 'Container 20', 'Container 40', 'Bitrem', 'Rodotrem Graneleiro', 'Rodotrem Porta Container', 'Rodotrem Sider', 'Rodotrem Porta Container 20', 'Rodotrem Porta Container 40']);
    carAfirmar('tipo com 4 placas NAO listado', !in_array('TESTE QTD 4 PLACAS', $nomes, true));
    carAfirmar('tipo inativo (status=0) NAO listado', !in_array('TESTE INATIVO', $nomes, true));
    carAfirmar('tipo com qtd_placas=0 NAO listado', !in_array('TESTE QTD ZERO', $nomes, true));
    $porNome = array_column($lista, null, 'nome');
    carAfirmar('nomes com acento, barra, parenteses e numero chegam intactos no JSON (UTF-8)', isset($porNome['Fechada/Baú'], $porNome['Moto (coleta)'], $porNome['3/4'], $porNome['Veículo passeio'], $porNome['Rodotrem Porta Container 20']) && !str_contains($r['corpo'], 'Ã') && ($porNome['Fechada/Baú']['reboque_tipo'] ?? null) === 'Fechada/Baú' && ($porNome['Fechada/Baú']['veiculo_tipo'] ?? null) === 'Cavalo Mecânico' && ($porNome['Moto (coleta)']['qtd_placas'] ?? null) === 1);
    $primeiro = $lista[0] ?? [];
    carAfirmar('item expoe so id/nome/qtd_placas/veiculo_tipo/reboque_tipo (inteiros/strings)', array_keys($primeiro) === ['id', 'nome', 'qtd_placas', 'veiculo_tipo', 'reboque_tipo'] && is_int($primeiro['id']) && is_int($primeiro['qtd_placas']));
    carAfirmar('Truck: qtd_placas=1, reboque_tipo vazio ("")', ($lista[0]['qtd_placas'] ?? null) === 1 && ($lista[0]['reboque_tipo'] ?? null) === '');
    carAfirmar('Sider: qtd_placas=2, veiculo_tipo Cavalo Mecânico, reboque_tipo Sider', ($porNome['Sider']['qtd_placas'] ?? null) === 2 && ($porNome['Sider']['veiculo_tipo'] ?? null) === 'Cavalo Mecânico' && ($porNome['Sider']['reboque_tipo'] ?? null) === 'Sider');
    carAfirmar('resposta nao vaza token/hash/colunas internas', !str_contains($r['corpo'], $amb['token']) && !str_contains($r['corpo'], 'login') && !str_contains($r['corpo'], 'status'));
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 1 WHERE tipo_veiculo = 'TESTE INATIVO'");
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 0 WHERE tipo_veiculo = 'Bitrem'");
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], []);
    carAfirmar('reativar/inativar no banco reflete na lista (sem cache)', in_array('TESTE INATIVO', array_column($r['json']['dados']['tipos'] ?? [], 'nome'), true) && !in_array('Bitrem', array_column($r['json']['dados']['tipos'] ?? [], 'nome'), true));
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 0 WHERE tipo_veiculo = 'TESTE INATIVO'");
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 1 WHERE tipo_veiculo = 'Bitrem'");


    // ============================================================
    hdSecao('2. salvar-veiculo (novo contrato {id_atendimento, possui_carreta}): autenticacao, posse (IDOR) e validacao');
    // ============================================================
    $atExp = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'CAV1A23');
    $idExp = $atExp['id'];
    $corpoOk = ['id_atendimento' => $idExp, 'possui_carreta' => false];
    $antes = carRow($amb, $idExp);
    carAfirmar('atendimento novo: exige_carreta NULL (pergunta ainda nao respondida)', $antes['exige_carreta'] === null && $antes['id_tipo_veiculo'] === null);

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
        'sem id_atendimento' => ['possui_carreta' => true],
        'sem possui_carreta' => ['id_atendimento' => $idExp],
        'contrato ANTIGO (so id_tipo_veiculo)' => ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['Truck']],
        'contrato antigo (tipo + placa_reboque)' => ['id_atendimento' => $idExp, 'id_tipo_veiculo' => $T['Sider'], 'placa_reboque' => 'REB1234'],
        'possui_carreta null' => ['id_atendimento' => $idExp, 'possui_carreta' => null],
        'possui_carreta string "true"' => ['id_atendimento' => $idExp, 'possui_carreta' => 'true'],
        'possui_carreta numero 1' => ['id_atendimento' => $idExp, 'possui_carreta' => 1],
        'possui_carreta numero 0' => ['id_atendimento' => $idExp, 'possui_carreta' => 0],
        'possui_carreta array' => ['id_atendimento' => $idExp, 'possui_carreta' => [true]],
        'id_atendimento 0' => ['id_atendimento' => 0, 'possui_carreta' => true],
    ] as $nome => $c) {
        $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], $c);
        carAfirmar("{$nome} -> 400 'Dados incompletos'", $r['status'] === 400 && $erro($r) === 'Dados incompletos');
    }
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], '{json quebrado');
    carAfirmar('JSON invalido -> 400 (corpo tratado como vazio)', $r['status'] === 400);
    carAfirmar('entradas invalidas nao gravaram nada (exige_carreta segue NULL)', carRow($amb, $idExp) === $antes);

    // ============================================================
    hdSecao('3. salvar-veiculo: etapa/estado do atendimento');
    // ============================================================
    $atEtapaErrada = carAtendimento($amb, 'expedicao', 'exp_cnh', 'CAV2B34');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atEtapaErrada['id'], 'possui_carreta' => false]);
    carAfirmar('expedicao fora de dados_encontrados (exp_cnh) -> 400 etapa esperada', $r['status'] === 400 && str_contains($erro($r), 'etapa esperada'));
    $atRecEtapaExp = carAtendimento($amb, 'recebimento', 'dados_encontrados', 'REC1A23');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRecEtapaExp['id'], 'possui_carreta' => false]);
    carAfirmar('recebimento em dados_encontrados (etapa da expedicao) -> 400', $r['status'] === 400 && str_contains($erro($r), 'etapa esperada'));
    $atExpEtapaRec = carAtendimento($amb, 'expedicao', 'rec_cnh', 'CAV3C45');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atExpEtapaRec['id'], 'possui_carreta' => true]);
    carAfirmar('expedicao em rec_cnh (etapa do recebimento) -> 400', $r['status'] === 400);
    foreach (['cancelado', 'concluido', 'bloqueado'] as $st) {
        $a = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'CAV9X9' . strlen($st));
        $pdo->prepare('UPDATE tb_atendimento SET status = :s WHERE id_atendimento = :i')->execute(['s' => $st, 'i' => $a['id']]);
        $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $a['id'], 'possui_carreta' => true]);
        carAfirmar("atendimento {$st} -> 400 'nao esta em andamento' e nada gravado", $r['status'] === 400 && str_contains($erro($r), 'em andamento') && carRow($amb, $a['id'])['exige_carreta'] === null);
    }
    carAfirmar('atendimentos de etapa errada nao receberam resposta', carRow($amb, $atEtapaErrada['id'])['exige_carreta'] === null && carRow($amb, $atRecEtapaExp['id'])['exige_carreta'] === null && carRow($amb, $atExpEtapaRec['id'])['exige_carreta'] === null);

    // ============================================================
    hdSecao('4. salvar-veiculo: Sim / Nao, idempotencia, limpeza da carreta, flag, CAS e corrida');
    // ============================================================
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'possui_carreta' => false]);
    $row = carRow($amb, $idExp);
    carAfirmar('Nao: 200 com dados exatamente {exige_carreta:false}', $r['status'] === 200 && ($r['json']['sucesso'] ?? null) === true && ($r['json']['dados'] ?? null) === ['exige_carreta' => false]);
    carAfirmar('Nao gravado: exige_carreta=0 (nao NULL), placa_reboque NULL, reboque_tipo_talent NULL, id_tipo_veiculo/tipo_veiculo_nome NAO gravados', $row['exige_carreta'] !== null && (int) $row['exige_carreta'] === 0 && $row['placa_reboque'] === null && $row['reboque_tipo_talent'] === null && $row['id_tipo_veiculo'] === null && $row['tipo_veiculo_nome'] === null);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'possui_carreta' => false]);
    carAfirmar('Nao repetido (idempotente): 200 e registro identico', $r['status'] === 200 && carRow($amb, $idExp) === $row);

    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'possui_carreta' => true]);
    $row = carRow($amb, $idExp);
    carAfirmar('Sim (mudando de Nao para Sim na mesma etapa): 200 com dados exatamente {exige_carreta:true}', $r['status'] === 200 && ($r['json']['dados'] ?? null) === ['exige_carreta' => true]);
    carAfirmar('Sim gravado: exige_carreta=1, placa_reboque NULL (vem do CRLV da carreta), tipos Talent NULL, id_tipo_veiculo NULL', (int) $row['exige_carreta'] === 1 && $row['placa_reboque'] === null && $row['veiculo_tipo_talent'] === null && $row['reboque_tipo_talent'] === null && $row['id_tipo_veiculo'] === null && $row['tipo_veiculo_nome'] === null);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'possui_carreta' => true]);
    carAfirmar('Sim repetido (idempotente): 200 e registro identico', $r['status'] === 200 && carRow($amb, $idExp) === $row);

    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $idExp, 'possui_carreta' => true, 'id_tipo_veiculo' => $T['Truck'], 'placa_reboque' => 'ZZZ9Z99', 'tipo_veiculo_nome' => 'X']);
    $row = carRow($amb, $idExp);
    carAfirmar('campos antigos id_tipo_veiculo/placa_reboque/tipo_veiculo_nome no corpo sao IGNORADOS (nao gravados)', $r['status'] === 200 && ($r['json']['dados'] ?? null) === ['exige_carreta' => true] && $row['id_tipo_veiculo'] === null && $row['placa_reboque'] === null && $row['tipo_veiculo_nome'] === null);

    // limpeza ao mudar para Nao: tudo da carreta zerado
    $suja = [
        'exige_carreta' => 1, 'placa_reboque' => 'REB1A23', 'reboque_tipo_talent' => 'Sider', 'veiculo_tipo_talent' => 'Cavalo Mecânico',
        'crlv_reboque_ano' => 2026, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_rntc' => '87654321', 'crlv_reboque_tipo_veiculo' => 'SEMIRREBOQUE',
        'crlv_reboque_origem_validacao' => 'MANUAL', 'crlv_reboque_status_revisao' => 'PENDENTE_REVISAO', 'crlv_reboque_validado_em' => date('Y-m-d H:i:s'),
        'crlv_reboque_snapshot_placa' => 'REB1A23', 'crlv_reboque_snapshot_exercicio' => 2026, 'crlv_reboque_snapshot_uf' => 'MG',
        'crlv_reboque_snapshot_rntc' => '87654321', 'crlv_reboque_snapshot_tipo_veiculo' => 'SEMIRREBOQUE',
        'crlv_reboque_status_processamento' => 'CONCLUIDO', 'crlv_reboque_processamento_iniciado_em' => date('Y-m-d H:i:s'),
        'crlv_reboque_tentativa_id' => 'abc123', 'crlv_reboque_vio_api_id' => 'vio-x', 'crlv_reboque_vio_api_enviado_em' => date('Y-m-d H:i:s'),
        'crlv_reboque_vio_api_fingerprint' => str_repeat('a', 64), 'crlv_reboque_vio_api_fingerprint_versao' => 1,
    ];
    $aSuja = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'CAV4D56', $suja);
    $antesSuja = carRow($amb, $aSuja['id']);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $aSuja['id'], 'possui_carreta' => true]);
    carAfirmar('Sim -> Sim com carreta ja preenchida: nada muda (reboque_tipo_talent e CRLV da carreta preservados)', $r['status'] === 200 && carRow($amb, $aSuja['id']) === $antesSuja);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $aSuja['id'], 'possui_carreta' => false]);
    $row = carRow($amb, $aSuja['id']);
    $zerados = true;
    foreach (array_keys($suja) as $col) {
        if (in_array($col, ['exige_carreta', 'veiculo_tipo_talent', 'crlv_reboque_origem_validacao', 'crlv_reboque_status_revisao', 'crlv_reboque_status_processamento'], true)) {
            continue;
        }
        $zerados = $zerados && $row[$col] === null;
    }
    carAfirmar('Sim -> Nao: 200 e placa_reboque, reboque_tipo_talent e TODAS as colunas crlv_reboque_* voltam a NULL', $r['status'] === 200 && $zerados && $row['placa_reboque'] === null && $row['reboque_tipo_talent'] === null);
    carAfirmar('Sim -> Nao: enums do reboque voltam ao padrao (NAO_VALIDADO / OK / PENDENTE) e exige_carreta=0', (int) $row['exige_carreta'] === 0 && $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_reboque_status_revisao'] === 'OK' && $row['crlv_reboque_status_processamento'] === 'PENDENTE');
    carAfirmar('Sim -> Nao: nao toca no veiculo nem no CRLV do veiculo (veiculo_tipo_talent, crlv_*, placa preservados)', $row['veiculo_tipo_talent'] === 'Cavalo Mecânico' && $row['placa'] === 'CAV4D56' && $row['crlv_ano'] === $antesSuja['crlv_ano'] && $row['crlv_origem_validacao'] === $antesSuja['crlv_origem_validacao'] && $row['cnh_origem_validacao'] === $antesSuja['cnh_origem_validacao']);

    // Nao -> Sim: reboque_tipo_talent residual eh limpo; mesmo atendimento
    $aRes = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'CAV5E67', ['exige_carreta' => 0, 'reboque_tipo_talent' => 'Sider']);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $aRes['id'], 'possui_carreta' => true]);
    carAfirmar('Nao -> Sim: reboque_tipo_talent residual e limpo (o modal escolhe de novo) e exige_carreta=1', $r['status'] === 200 && carRow($amb, $aRes['id'])['reboque_tipo_talent'] === null && (int) carRow($amb, $aRes['id'])['exige_carreta'] === 1);

    // recebimento
    $atRec = carAtendimento($amb, 'recebimento', 'rec_cnh', 'REC2B34');
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRec['id'], 'possui_carreta' => true]);
    carAfirmar('recebimento em rec_cnh aceita Sim', $r['status'] === 200 && (int) carRow($amb, $atRec['id'])['exige_carreta'] === 1);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRec['id'], 'possui_carreta' => false]);
    carAfirmar('recebimento: Sim -> Nao zera a carreta', $r['status'] === 200 && (int) carRow($amb, $atRec['id'])['exige_carreta'] === 0 && carRow($amb, $atRec['id'])['placa_reboque'] === null);

    // flag
    $antesFlag = carRow($amb, $atRec['id']);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRec['id'], 'possui_carreta' => true], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false -> 409 "Recurso indisponivel" (nao grava)', $r['status'] === 409 && carRow($amb, $atRec['id']) === $antesFlag);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRec['id'], 'possui_carreta' => true], ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('(g) flag ausente -> 409', $r['status'] === 409 && carRow($amb, $atRec['id']) === $antesFlag);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $atRec['id'], 'possui_carreta' => true], ['VEICULO_CARRETA_ATIVO' => 'TRUE']);
    carAfirmar('(g) flag "TRUE" (so o literal true liga) -> 409', $r['status'] === 409 && carRow($amb, $atRec['id']) === $antesFlag);

    // atendimento antigo (id_tipo_veiculo preenchido) pode ser respondido de novo; id_tipo_veiculo/tipo_veiculo_nome ficam como estao
    $aLeg = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'CAV6F78', ['id_tipo_veiculo' => $T['Sider'], 'tipo_veiculo_nome' => 'Sider', 'exige_carreta' => 1, 'placa_reboque' => 'REB6F78']);
    $r = carApi($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $aLeg['id'], 'possui_carreta' => false]);
    $row = carRow($amb, $aLeg['id']);
    carAfirmar('atendimento antigo com id_tipo_veiculo: salvar-veiculo funciona e NAO apaga id_tipo_veiculo/tipo_veiculo_nome (colunas sem uso)', $r['status'] === 200 && (int) $row['id_tipo_veiculo'] === $T['Sider'] && $row['tipo_veiculo_nome'] === 'Sider' && (int) $row['exige_carreta'] === 0 && $row['placa_reboque'] === null);

    // CAS no DAO (a rota mapeia false -> 409)
    $dao = new AtendimentoDao($pdo);
    $atCas = carAtendimento($amb, 'recebimento', 'rec_crlv', 'REC3C45');
    $okCas = $dao->salvarVeiculoEscolhido($atCas['id'], true, 'rec_cnh');
    carAfirmar('DAO CAS: salvarVeiculoEscolhido com etapa diferente da esperada -> false, sem transacao pendente', $okCas === false && !$pdo->inTransaction());
    carAfirmar('DAO CAS: nada gravado', carRow($amb, $atCas['id'])['exige_carreta'] === null);
    $pdo->prepare("UPDATE tb_atendimento SET status = 'cancelado' WHERE id_atendimento = :i")->execute(['i' => $atCas['id']]);
    carAfirmar('DAO CAS: atendimento cancelado -> false', $dao->salvarVeiculoEscolhido($atCas['id'], true, 'rec_crlv') === false && carRow($amb, $atCas['id'])['exige_carreta'] === null);
    carAfirmar('DAO CAS: atendimento inexistente -> false', $dao->salvarVeiculoEscolhido(99999999, false, 'rec_cnh') === false && !$pdo->inTransaction());

    // corrida: a etapa muda ENTRE a validacao da rota e a gravacao -> 409 e nada gravado
    $aCor = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'CAV7G89');
    $segura = hdSegurarLock($amb, $aCor['id']);
    $h = carApiIniciar($amb, 'atendimento', 'salvar-veiculo', $amb['token'], ['id_atendimento' => $aCor['id'], 'possui_carreta' => true]);
    usleep(1500000);
    $segura->exec("UPDATE tb_atendimento SET etapa_atual = 'exp_cnh' WHERE id_atendimento = {$aCor['id']}");
    $segura->commit();
    $r = carApiAguardar($h);
    $rowCor = carRow($amb, $aCor['id']);
    carAfirmar('CORRIDA (etapa mudou apos a validacao): rota responde 409 "etapa esperada para informar o veiculo"', $r['status'] === 409 && str_contains($erro($r), 'etapa esperada para informar o veiculo'));
    carAfirmar('CORRIDA: nada gravado (exige_carreta segue NULL; etapa fica a do concorrente)', $rowCor['etapa_atual'] === 'exp_cnh' && $rowCor['exige_carreta'] === null);

    // ============================================================
    hdSecao('5. gate "veiculo_escolhido" no avancar etapa (pergunta "possui carreta?" respondida)');
    // ============================================================
    $atG = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'GAT1A23');
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $atG['id']]);
    carAfirmar('flag true, sem resposta (exige_carreta NULL e sem id_tipo_veiculo): avancar -> 400 "Informe se o veiculo possui carreta"', $r['status'] === 400 && str_contains($erro($r), 'possui carreta') && carRow($amb, $atG['id'])['etapa_atual'] === 'dados_encontrados');
    carAt($amb, 'salvar-veiculo', ['id_atendimento' => $atG['id'], 'possui_carreta' => false]);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $atG['id']]);
    carAfirmar('respondido "Nao" (exige_carreta=0): avancar -> exp_cnh, SEM id_tipo_veiculo', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_cnh' && carRow($amb, $atG['id'])['id_tipo_veiculo'] === null);
    $atGS = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'GAT5E67');
    carAt($amb, 'salvar-veiculo', ['id_atendimento' => $atGS['id'], 'possui_carreta' => true]);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $atGS['id']]);
    carAfirmar('respondido "Sim": avancar -> exp_cnh', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_cnh');
    $atGR = carAtendimento($amb, 'recebimento', 'rec_cnh', 'GAT2B34');
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $atGR['id']]);
    carAfirmar('recebimento: sem resposta, rec_cnh -> 400 "Informe se o veiculo possui carreta"', $r['status'] === 400 && str_contains($erro($r), 'possui carreta'));
    carAt($amb, 'salvar-veiculo', ['id_atendimento' => $atGR['id'], 'possui_carreta' => false]);
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $atGR['id']]);
    carAfirmar('recebimento: respondido, rec_cnh -> rec_crlv', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'rec_crlv');
    $atGL = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'GAT6F78', ['id_tipo_veiculo' => $T['Truck'], 'tipo_veiculo_nome' => 'Truck']);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $atGL['id']]);
    carAfirmar('compat: atendimento antigo com id_tipo_veiculo (exige_carreta NULL) continua valido -> exp_cnh', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_cnh');
    $atGL2 = carAtendimento($amb, 'recebimento', 'rec_cnh', 'GAT7G89', ['id_tipo_veiculo' => $T['Sider'], 'tipo_veiculo_nome' => 'Sider', 'exige_carreta' => 1, 'placa_reboque' => 'REB7G89']);
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $atGL2['id']]);
    carAfirmar('compat: atendimento antigo com tipo + carreta (placa digitada) -> rec_crlv', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'rec_crlv');
    $atG0 = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'GAT3C45');
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $atG0['id']], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false: avancar sem resposta continua liberado (fluxo antigo) -> exp_cnh', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_cnh');
    $atG1 = carAtendimento($amb, 'recebimento', 'rec_cnh', 'GAT4D56');
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $atG1['id']], ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('(g) flag ausente: recebimento rec_cnh -> rec_crlv sem resposta (fluxo antigo)', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'rec_crlv');
    $r = carApi($amb, 'atendimento', 'avancar-etapa-expedicao', $amb['outro_token'], ['id_atendimento' => $atG['id']]);
    carAfirmar('IDOR no avancar: outro totem -> 404', $r['status'] === 404);

    // ============================================================
    hdSecao('6. confirmacao: id_tipo_veiculo ignorado (compat com front antigo), CAS e transacao');
    // ============================================================
    $ano = (int) date('Y');
    $dadosConf = static fn (array $extra = []): array => array_replace([
        'motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035',
        'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO',
    ], $extra);
    $novaConf = static function (string $tipo, string $placa, array $tipoDados) use ($amb): array {
        $etapa = $tipo === 'expedicao' ? 'exp_confirmacao' : 'rec_confirmacao';
        $extra = ['ordem_coleta' => 'OC-CF-1', 'cliente_nome' => 'CLIENTE CF', 'cliente_cnpj' => '11222333000181'] + $tipoDados;

        return carAtendimento($amb, $tipo, $etapa, $placa, $extra);
    };
    $trk = ['veiculo_tipo_talent' => 'Truck', 'exige_carreta' => 0];
    $car = ['veiculo_tipo_talent' => 'Cavalo Mecânico', 'reboque_tipo_talent' => 'Sider', 'exige_carreta' => 1, 'placa_reboque' => 'REB4D56', 'crlv_reboque_ano' => 2026, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'MANUAL'];
    $leg = ['id_tipo_veiculo' => $T['Truck'], 'tipo_veiculo_nome' => 'Truck', 'veiculo_tipo_talent' => 'Truck', 'exige_carreta' => 0];
    $sal = static fn (array $at, array $dados, array $env = [], ?string $tk = null) => carAt($amb, 'salvar-etapa', ['id_atendimento' => $at['id'], 'etapa' => 'confirmacao', 'dados' => $dados], $env, $tk);

    $a1 = $novaConf('expedicao', 'CNF1A23', $leg);
    $r = $sal($a1, $dadosConf(['id_tipo_veiculo' => $T['Truck']]));
    carAfirmar('confirmacao com id_tipo_veiculo igual ao legado: 200 e dados do motorista gravados', $r['status'] === 200 && carRow($amb, $a1['id'])['motorista_nome'] === 'JOAO DA SILVA');
    $a2 = $novaConf('expedicao', 'CNF2B34', $leg);
    $r = $sal($a2, $dadosConf(['id_tipo_veiculo' => $T['Bitrem']]));
    $row = carRow($amb, $a2['id']);
    carAfirmar('id_tipo_veiculo DIFERENTE (e de 2 placas) e ignorado sem erro: 200, id/nome do tipo e exige_carreta INALTERADOS', $r['status'] === 200 && (int) $row['id_tipo_veiculo'] === $T['Truck'] && $row['tipo_veiculo_nome'] === 'Truck' && (int) $row['exige_carreta'] === 0 && $row['veiculo_tipo_talent'] === 'Truck');
    carAfirmar('dados do motorista gravados normalmente', $row['motorista_nome'] === 'JOAO DA SILVA' && $row['motorista_cpf'] === '11144477735');
    foreach (['inexistente' => 999999, 'inativo' => $T['TESTE INATIVO'], '4 placas' => $T['TESTE QTD 4 PLACAS'], 'negativo' => -3, 'texto' => 'abc', 'array' => [1]] as $nome => $idT) {
        $a = $novaConf('expedicao', 'CNF5E' . random_int(10, 99), $leg);
        $antesI = carRow($amb, $a['id']);
        $r = $sal($a, $dadosConf(['id_tipo_veiculo' => $idT]));
        $rowI = carRow($amb, $a['id']);
        carAfirmar("id_tipo_veiculo {$nome} ignorado: 200, tipo/carreta inalterados, motorista gravado", $r['status'] === 200 && $rowI['id_tipo_veiculo'] === $antesI['id_tipo_veiculo'] && $rowI['tipo_veiculo_nome'] === $antesI['tipo_veiculo_nome'] && $rowI['exige_carreta'] === $antesI['exige_carreta'] && $rowI['motorista_nome'] === 'JOAO DA SILVA');
    }
    $a3 = $novaConf('expedicao', 'CNF3C45', $trk);
    $r = $sal($a3, $dadosConf(['id_tipo_veiculo' => $T['Sider']]));
    carAfirmar('veiculo de 1 placa com id_tipo_veiculo de 2 placas: NAO ha mais checagem de qtd_placas (200, exige_carreta segue 0)', $r['status'] === 200 && (int) carRow($amb, $a3['id'])['exige_carreta'] === 0 && carRow($amb, $a3['id'])['id_tipo_veiculo'] === null);
    $a4 = $novaConf('expedicao', 'CNF4D56', $car);
    $r = $sal($a4, $dadosConf(['id_tipo_veiculo' => $T['Truck']]));
    $row4 = carRow($amb, $a4['id']);
    carAfirmar('carreta com id_tipo_veiculo de 1 placa: 200 e carreta intacta (exige_carreta=1, placa_reboque e reboque_tipo_talent preservados)', $r['status'] === 200 && (int) $row4['exige_carreta'] === 1 && $row4['placa_reboque'] === 'REB4D56' && $row4['reboque_tipo_talent'] === 'Sider' && $row4['id_tipo_veiculo'] === null);
    $a5 = $novaConf('recebimento', 'CNF5F67', $car);
    $r = $sal($a5, $dadosConf(['id_tipo_veiculo' => $T['Bitrem']]));
    carAfirmar('recebimento: id_tipo_veiculo tambem ignorado (200)', $r['status'] === 200 && carRow($amb, $a5['id'])['id_tipo_veiculo'] === null);

    // etapa errada
    $aEt = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'CNF6F67', ['ordem_coleta' => 'OC-CF-1', 'exige_carreta' => 0, 'id_tipo_veiculo' => $T['Truck']]);
    $antesEt = carRow($amb, $aEt['id']);
    $r = $sal($aEt, $dadosConf(['id_tipo_veiculo' => $T['Truck']]));
    carAfirmar('etapa errada (exp_aguarde_documentos): rejeitada ANTES de gravar (HTTP 400 na pre-checagem) e nada gravado', $r['status'] === 400 && str_contains($erro($r), 'etapa esperada') && carRow($amb, $aEt['id']) === $antesEt);
    $rn = new AtendimentoRn($dao, new OrdemColetaClient(new OrdemColetaDao()));
    carAfirmar('RN: salvarConfirmacao em etapa errada -> false e NADA gravado (nem motorista: rollback)', $rn->salvarConfirmacao($aEt['id'], $dadosConf(), 'exp_confirmacao') === false && carRow($amb, $aEt['id']) === $antesEt && !$pdo->inTransaction());

    // rollback: falha na gravacao do motorista desfaz tudo
    $aRb = $novaConf('expedicao', 'CNF7G78', $leg);
    $antesRb = carRow($amb, $aRb['id']);
    $falhou = false;
    try {
        $rn->salvarConfirmacao($aRb['id'], $dadosConf(['motorista_nome' => str_repeat('A', 200), 'motorista_cpf' => '00000000000']), 'exp_confirmacao');
    } catch (\Throwable $e) {
        $falhou = true;
    }
    carAfirmar('transacao: se salvarDadosMotorista lanca, nada fica gravado (rollback, sem transacao pendente)', !$pdo->inTransaction() && ($falhou ? carRow($amb, $aRb['id']) === $antesRb : true));

    // corrida: etapa muda ENTRE a validacao da rota e a gravacao -> 409
    $aRc = $novaConf('expedicao', 'CNF8H89', $leg);
    $segura = hdSegurarLock($amb, $aRc['id']);
    $h = carApiIniciar($amb, 'atendimento', 'salvar-etapa', $amb['token'], ['id_atendimento' => $aRc['id'], 'etapa' => 'confirmacao', 'dados' => $dadosConf(['id_tipo_veiculo' => $T['Bitrem']])], ['VEICULO_CARRETA_ATIVO' => 'true']);
    usleep(1500000);
    $segura->exec("UPDATE tb_atendimento SET etapa_atual = 'impressao' WHERE id_atendimento = {$aRc['id']}");
    $segura->commit();
    $r = carApiAguardar($h);
    $rowRc = carRow($amb, $aRc['id']);
    carAfirmar('CORRIDA (etapa mudou apos a validacao): rota responde 409 "etapa esperada para confirmar"', $r['status'] === 409 && str_contains($erro($r), 'etapa esperada para confirmar'));
    carAfirmar('CORRIDA: nada gravado (tipo e motorista intactos; etapa fica a do concorrente)', $rowRc['etapa_atual'] === 'impressao' && (int) $rowRc['id_tipo_veiculo'] === $T['Truck'] && $rowRc['motorista_nome'] === null);

    // flag desligada: id_tipo_veiculo ignorado tambem (nao ha mais 409)
    $aG = $novaConf('expedicao', 'CNF9I90', $leg);
    $r = $sal($aG, $dadosConf(['id_tipo_veiculo' => $T['Bitrem']]), ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false + id_tipo_veiculo: ignorado, 200 (sem 409) e motorista gravado', $r['status'] === 200 && carRow($amb, $aG['id'])['motorista_nome'] === 'JOAO DA SILVA' && (int) carRow($amb, $aG['id'])['id_tipo_veiculo'] === $T['Truck']);
    $aG2 = $novaConf('recebimento', 'CNFAJ01', $leg);
    $r = $sal($aG2, $dadosConf(), ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('(g) flag ausente, recebimento sem id_tipo_veiculo -> 200 (fluxo antigo)', $r['status'] === 200);
    $r = $sal($a1, $dadosConf(), []);
    carAfirmar('confirmacao sem id_tipo_veiculo com flag ligada: 200 (nada de tipo e exigido/gravado)', $r['status'] === 200 && (int) carRow($amb, $a1['id'])['id_tipo_veiculo'] === $T['Truck']);
    $r = $sal($a1, $dadosConf(['id_tipo_veiculo' => $T['Truck']]), [], $amb['outro_token']);
    carAfirmar('IDOR na confirmacao: outro totem -> 404', $r['status'] === 404);

    // confirmacao: status/etapa relidos sob lock dentro da transacao
    $aS1 = $novaConf('expedicao', 'CNFBK12', $trk);
    $pdo->exec("UPDATE tb_atendimento SET status = 'concluido' WHERE id_atendimento = {$aS1['id']}");
    $antesS1 = carRow($amb, $aS1['id']);
    carAfirmar('RN: atendimento concluido -> false e NENHUMA coluna alterada', $rn->salvarConfirmacao($aS1['id'], $dadosConf(), 'exp_confirmacao') === false && carRow($amb, $aS1['id']) === $antesS1 && !$pdo->inTransaction());
    $aS2 = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'CNFCL23', ['ordem_coleta' => 'OC-CF-1', 'exige_carreta' => 0, 'id_tipo_veiculo' => $T['Truck']]);
    $antesS2 = carRow($amb, $aS2['id']);
    carAfirmar('RN: etapa errada -> false e NENHUMA coluna alterada', $rn->salvarConfirmacao($aS2['id'], $dadosConf(), 'exp_confirmacao') === false && carRow($amb, $aS2['id']) === $antesS2);
    $aS3 = $novaConf('expedicao', 'CNFDM34', $trk);
    carAfirmar('RN: etapa correta -> true e dados do motorista gravados', $rn->salvarConfirmacao($aS3['id'], $dadosConf(), 'exp_confirmacao') === true && carRow($amb, $aS3['id'])['motorista_nome'] === 'JOAO DA SILVA' && !$pdo->inTransaction());

    $aS4 = $novaConf('expedicao', 'CNFEN45', $trk);
    $segura = hdSegurarLock($amb, $aS4['id']);
    $h = carApiIniciar($amb, 'atendimento', 'salvar-etapa', $amb['token'], ['id_atendimento' => $aS4['id'], 'etapa' => 'confirmacao', 'dados' => $dadosConf()], []);
    usleep(1500000);
    $segura->exec("UPDATE tb_atendimento SET status = 'concluido' WHERE id_atendimento = {$aS4['id']}");
    $segura->commit();
    $r = carApiAguardar($h);
    $rowS4 = carRow($amb, $aS4['id']);
    carAfirmar('CORRIDA (concluido apos a validacao): rota 409 "etapa esperada para confirmar"', $r['status'] === 409 && str_contains($erro($r), 'etapa esperada para confirmar'));
    carAfirmar('CORRIDA: motorista/CNH/CRLV NAO reescritos no atendimento concluido', $rowS4['status'] === 'concluido' && $rowS4['motorista_nome'] === null && $rowS4['motorista_cpf'] === null && $rowS4['cnh_validade'] === null && $rowS4['crlv_ano'] === null);
    $aS5 = $novaConf('expedicao', 'CNFFO56', $trk);
    $r = $sal($aS5, $dadosConf());
    carAfirmar('confirmacao normal: 200 e dados gravados como antes', $r['status'] === 200 && carRow($amb, $aS5['id'])['motorista_nome'] === 'JOAO DA SILVA' && (int) carRow($amb, $aS5['id'])['crlv_ano'] === $ano);

    // ============================================================
    hdSecao('7. dados_confirmacao expoe exige_carreta e placa_reboque');
    // ============================================================
    $aprov = ['cnh_origem_validacao' => 'MANUAL', 'cnh_validade' => '2035-12-31', 'motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'crlv_origem_validacao' => 'MANUAL', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO', 'veiculo_tipo_talent' => 'Cavalo Mecânico', 'ordem_coleta' => 'OC-DC'];
    $dcC = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'DCF1A23', $aprov + ['exige_carreta' => 1, 'reboque_tipo_talent' => 'Sider', 'placa_reboque' => 'REB8H90', 'crlv_reboque_origem_validacao' => 'MANUAL', 'crlv_reboque_ano' => $ano, 'crlv_reboque_uf' => 'MG']);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $dcC['id']]);
    $dc = $r['json']['dados']['dados_confirmacao'] ?? [];
    carAfirmar('com carreta: dados_confirmacao traz exige_carreta "1", placa_reboque e reboque_tipo_talent/veiculo_tipo_talent', $r['status'] === 200 && ($dc['exige_carreta'] ?? null) === '1' && ($dc['placa_reboque'] ?? null) === 'REB8H90' && ($dc['reboque_tipo_talent'] ?? null) === 'Sider' && ($dc['veiculo_tipo_talent'] ?? null) === 'Cavalo Mecânico');
    $dcS = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'DCF2B34', $aprov + ['exige_carreta' => 0]);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $dcS['id']]);
    $dc = $r['json']['dados']['dados_confirmacao'] ?? [];
    carAfirmar('sem carreta: dados_confirmacao traz exige_carreta "0" e placa_reboque ""', $r['status'] === 200 && ($dc['exige_carreta'] ?? null) === '0' && ($dc['placa_reboque'] ?? null) === '');
    $dcF = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'DCF3C45', $aprov + ['exige_carreta' => 0]);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $dcF['id']], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false: dados_confirmacao NAO traz exige_carreta/placa_reboque (fluxo antigo)', $r['status'] === 200 && !array_key_exists('exige_carreta', $r['json']['dados']['dados_confirmacao'] ?? []) && !array_key_exists('placa_reboque', $r['json']['dados']['dados_confirmacao'] ?? []));
} finally {
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_rotas_veiculo');
