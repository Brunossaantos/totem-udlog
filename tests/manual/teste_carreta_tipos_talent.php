<?php

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('carreta_tipos_talent');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $T = $amb['tipo'];
    $erro = static fn (array $r): string => (string) ($r['json']['erro'] ?? '');
    $ano = (int) date('Y');
    $salvar = static fn (int $id, array $extra = [], array $env = [], ?string $token = null): array => carAt($amb, 'salvar-tipo-talent', array_replace(['id_atendimento' => $id, 'veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Sider'], $extra), $env, $token);
    $semReboque = static fn (int $id, array $extra = [], array $env = []): array => carAt($amb, 'salvar-tipo-talent', array_replace(['id_atendimento' => $id, 'veiculo_tipo' => 'Truck'], $extra), $env);
    $comCarreta = ['exige_carreta' => 1, 'placa_reboque' => 'REB1A23', 'id_tipo_veiculo' => $T['Sider'], 'tipo_veiculo_nome' => 'Sider'];
    $semCarreta = ['exige_carreta' => 0, 'id_tipo_veiculo' => $T['Truck'], 'tipo_veiculo_nome' => 'Truck'];

    hdSecao('1. tipos-veiculo: listas dos catalogos Talent');
    $pdo->exec("INSERT INTO tb_tipo_veiculos (tipo_veiculo, veiculo_tipo_talent, reboque_tipo_talent, qtd_placas, ordem, status) VALUES
        ('INATIVO FANTASMA', 'VEIC FANTASMA', 'REB FANTASMA', 2, 70, 0),
        ('REB VAZIO', 'ZETA', '', 2, 80, 1),
        ('DUPLICADO', 'Cavalo Mecânico', 'Sider', 2, 90, 1)");
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', null, []);
    carAfirmar('sem token -> 401', $r['status'] === 401);
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], []);
    $d = $r['json']['dados'] ?? [];
    carAfirmar('flag true: tipos_veiculo_talent = distintos e ordenados de linhas ativas 1-2 placas (13 do catalogo + ZETA, sem repetir Cavalo Mecânico)', ($d['tipos_veiculo_talent'] ?? null) === ['3/4', 'Bitruck', 'Carreta', 'Cavalo Mecânico', 'Furgão', 'Moto (coleta)', 'Outros', 'Pick-up', 'Toco', 'Truck', 'Utilitário', 'VAN', 'Veículo passeio', 'ZETA']);
    carAfirmar('flag true: tipos_reboque_talent = distintos, nao nulos/vazios, ativos e qtd_placas=2 (15 reboques do catalogo, sem repetir Sider)', ($d['tipos_reboque_talent'] ?? null) === ['Aberta', 'Bitrem', 'Container 20', 'Container 40', 'Fechada/Baú', 'Grade Baixa', 'Granelera', 'Porta Container', 'Rodotrem Graneleiro', 'Rodotrem Porta Container', 'Rodotrem Porta Container 20', 'Rodotrem Porta Container 40', 'Rodotrem Sider', 'Sider', 'Silo']);
    carAfirmar('reboque so de linha com 4 placas, inativo, qtd 0 e reboque vazio fora das listas', !in_array('REB QTD4', $d['tipos_reboque_talent'] ?? [], true) && !in_array('REB FANTASMA', $d['tipos_reboque_talent'] ?? [], true) && !in_array('VEIC FANTASMA', $d['tipos_veiculo_talent'] ?? [], true) && !in_array('X', $d['tipos_veiculo_talent'] ?? [], true) && !in_array('', $d['tipos_reboque_talent'] ?? [], true));
    $textosSeed = $pdo->query("SELECT veiculo_tipo_talent AS v, COALESCE(reboque_tipo_talent, '') AS r FROM tb_tipo_veiculos WHERE login = 'ajuste-tipos-talent'")->fetchAll();
    carAfirmar('seed do schema.sql: 28 linhas (13 veiculo qtd 1 + 15 reboque qtd 2), todas ativas, textos de ate 30 caracteres (mb) e UTF-8 sem mojibake', count($textosSeed) === 28 && (int) $pdo->query("SELECT COUNT(*) FROM tb_tipo_veiculos WHERE login = 'ajuste-tipos-talent' AND status = 1 AND qtd_placas = 1 AND reboque_tipo_talent IS NULL")->fetchColumn() === 13 && (int) $pdo->query("SELECT COUNT(*) FROM tb_tipo_veiculos WHERE login = 'ajuste-tipos-talent' AND status = 1 AND qtd_placas = 2 AND veiculo_tipo_talent = 'Cavalo Mecânico' AND reboque_tipo_talent = tipo_veiculo")->fetchColumn() === 15 && count(array_filter($textosSeed, static fn (array $l): bool => mb_strlen($l['v']) <= 30 && mb_strlen($l['r']) <= 30 && mb_check_encoding($l['v'] . $l['r'], 'UTF-8') && !str_contains($l['v'] . $l['r'], 'Ã'))) === 28);
    carAfirmar('chaves anteriores preservadas (ativo, tipos)', ($d['ativo'] ?? null) === true && count($d['tipos'] ?? []) === 30 && array_keys($d['tipos'][0] ?? []) === ['id', 'nome', 'qtd_placas', 'veiculo_tipo', 'reboque_tipo']);
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 0 WHERE tipo_veiculo = 'Bitrem'");
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], []);
    carAfirmar('inativar Bitrem no banco reflete na lista de reboque (sem cache)', !in_array('Bitrem', $r['json']['dados']['tipos_reboque_talent'] ?? [], true) && count($r['json']['dados']['tipos_reboque_talent'] ?? []) === 14);
    $pdo->exec("UPDATE tb_tipo_veiculos SET status = 1 WHERE tipo_veiculo = 'Bitrem'");
    $r = carApi($amb, 'atendimento', 'tipos-veiculo', $amb['token'], [], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('flag false: {ativo:false, tipos:[]} sem as listas Talent', ($r['json']['dados'] ?? null) === ['ativo' => false, 'tipos' => []]);

    hdSecao('2. salvar-tipo-talent: autenticacao, posse (IDOR), flag e validacao');
    $at = carAtendimento($amb, 'expedicao', 'exp_crlv_reboque', 'TAL1A23', $comCarreta);
    $id = $at['id'];
    $antes = carRow($amb, $id);
    $r = carApi($amb, 'atendimento', 'salvar-tipo-talent', null, ['id_atendimento' => $id, 'veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Sider']);
    carAfirmar('sem token -> 401', $r['status'] === 401);
    $r = $salvar($id, [], [], 'token_invalido_xyz');
    carAfirmar('token invalido -> 401', $r['status'] === 401);
    $pdo->exec('UPDATE tb_totem SET ativo = 0 WHERE id_totem = ' . $amb['outro_totem']);
    $r = $salvar($id, [], [], $amb['outro_token']);
    carAfirmar('totem INATIVO -> 401', $r['status'] === 401);
    $pdo->exec('UPDATE tb_totem SET ativo = 1 WHERE id_totem = ' . $amb['outro_totem']);
    $r = $salvar($id, [], [], $amb['outro_token']);
    carAfirmar('IDOR: token de OUTRO totem -> 404 "Atendimento nao encontrado"', $r['status'] === 404 && $erro($r) === 'Atendimento nao encontrado');
    carAfirmar('IDOR: nada gravado no atendimento alheio', carRow($amb, $id) === $antes);
    $r = $salvar(99999999);
    carAfirmar('atendimento inexistente -> 404 (mesma mensagem do IDOR)', $r['status'] === 404 && $erro($r) === 'Atendimento nao encontrado');
    $r = $salvar($id, [], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('flag false -> 409 "Recurso indisponivel" e nada gravado', $r['status'] === 409 && carRow($amb, $id) === $antes);
    $r = $salvar($id, [], ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('flag ausente -> 409', $r['status'] === 409 && carRow($amb, $id) === $antes);

    foreach ([
        'corpo vazio' => [],
        'sem id_atendimento' => ['veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Sider'],
        'sem veiculo_tipo' => ['id_atendimento' => $id, 'reboque_tipo' => 'Sider'],
        'veiculo_tipo vazio' => ['id_atendimento' => $id, 'veiculo_tipo' => '', 'reboque_tipo' => 'Sider'],
        'veiculo_tipo array' => ['id_atendimento' => $id, 'veiculo_tipo' => ['Cavalo Mecânico'], 'reboque_tipo' => 'Sider'],
        'veiculo_tipo numero' => ['id_atendimento' => $id, 'veiculo_tipo' => 1, 'reboque_tipo' => 'Sider'],
    ] as $nome => $c) {
        $r = carApi($amb, 'atendimento', 'salvar-tipo-talent', $amb['token'], $c);
        carAfirmar("{$nome} -> 400 'Dados incompletos'", $r['status'] === 400 && $erro($r) === 'Dados incompletos');
    }
    $r = carApi($amb, 'atendimento', 'salvar-tipo-talent', $amb['token'], '{json quebrado');
    carAfirmar('JSON invalido -> 400', $r['status'] === 400);
    $r = carApi($amb, 'atendimento', 'salvar-tipo-talent', $amb['token'], ['id_atendimento' => $id, 'veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => ['Sider']]);
    carAfirmar('reboque_tipo array -> 400', $r['status'] === 400);

    foreach ([
        'valor fora do catalogo (CAMINHAO)' => 'CAMINHAO',
        'so existe em linha INATIVA (VEIC FANTASMA)' => 'VEIC FANTASMA',
        'so existe em linha qtd 0 (X)' => 'X',
        'caixa diferente (cavalo mecânico)' => 'cavalo mecânico',
        'sem acento (Cavalo Mecanico)' => 'Cavalo Mecanico',
        'espaco no fim' => 'Cavalo Mecânico ',
        'espaco no inicio' => ' Cavalo Mecânico',
        'prefixo (Cavalo Mecanic)' => 'Cavalo Mecanic',
        'curinga SQL (%)' => '%',
        'injecao SQL' => "Cavalo Mecânico' OR '1'='1",
        'valor do REBOQUE no campo do veiculo (Bitrem)' => 'Bitrem',
        'valor so de reboque com barra e acento (Fechada/Baú)' => 'Fechada/Baú',
        'sem acento (Utilitario)' => 'Utilitario',
    ] as $nome => $valor) {
        $r = $salvar($id, ['veiculo_tipo' => $valor]);
        carAfirmar("veiculo_tipo {$nome} -> 400 'Tipo de veiculo invalido'", $r['status'] === 400 && $erro($r) === 'Tipo de veiculo invalido');
    }
    foreach ([
        'fora do catalogo (CAMINHAO)' => 'CAMINHAO',
        'so em linha INATIVA (REB FANTASMA)' => 'REB FANTASMA',
        'so em linha com 4 placas (REB QTD4)' => 'REB QTD4',
        'caixa diferente (sider)' => 'sider',
        'sem acento e barra (Fechada/Bau)' => 'Fechada/Bau',
        'valor do VEICULO no campo do reboque (Truck)' => 'Truck',
        'valor do VEICULO com parenteses no campo do reboque (Moto (coleta))' => 'Moto (coleta)',
        'curinga SQL (%)' => '%',
    ] as $nome => $valor) {
        $r = $salvar($id, ['reboque_tipo' => $valor]);
        carAfirmar("reboque_tipo {$nome} -> 400 'Tipo de carreta invalido'", $r['status'] === 400 && $erro($r) === 'Tipo de carreta invalido');
    }
    $r = $salvar($id, ['reboque_tipo' => null]);
    carAfirmar('exige_carreta=1 sem reboque_tipo -> 400 "Informe o tipo da carreta"', $r['status'] === 400 && $erro($r) === 'Informe o tipo da carreta');
    $r = $salvar($id, ['reboque_tipo' => '']);
    carAfirmar('exige_carreta=1 com reboque_tipo vazio -> 400', $r['status'] === 400 && $erro($r) === 'Informe o tipo da carreta');
    carAfirmar('entradas invalidas nao gravaram nada', carRow($amb, $id) === $antes && (int) $pdo->query('SELECT COUNT(*) FROM tb_atendimento')->fetchColumn() > 0);

    $atSem = carAtendimento($amb, 'expedicao', 'exp_crlv', 'TAL2B34', $semCarreta);
    $antesSem = carRow($amb, $atSem['id']);
    $r = $semReboque($atSem['id'], ['reboque_tipo' => 'Sider']);
    carAfirmar('exige_carreta=0 com reboque_tipo enviado -> 400 (rejeitado) e nada gravado', $r['status'] === 400 && $erro($r) === 'Este veiculo nao possui carreta' && carRow($amb, $atSem['id']) === $antesSem);
    $r = $semReboque($atSem['id'], ['reboque_tipo' => '']);
    carAfirmar('exige_carreta=0 com reboque_tipo "" -> 400 (so null/ausente e aceito)', $r['status'] === 400);

    hdSecao('3. salvar-tipo-talent: etapa e estado (409)');
    foreach (['dados_encontrados', 'exp_cnh', 'exp_confirmacao', 'impressao'] as $etapa) {
        $a = carAtendimento($amb, 'expedicao', $etapa, 'ETE' . random_int(1000, 9999), $comCarreta);
        $ant = carRow($amb, $a['id']);
        $r = $salvar($a['id']);
        carAfirmar("expedicao em {$etapa} -> 409 e nada gravado", $r['status'] === 409 && str_contains($erro($r), 'etapa esperada') && carRow($amb, $a['id']) === $ant);
    }
    foreach (['rec_cnh', 'rec_confirmacao', 'cliente', 'rec_digitaliza'] as $etapa) {
        $a = carAtendimento($amb, 'recebimento', $etapa, 'ERE' . random_int(1000, 9999), $comCarreta);
        $ant = carRow($amb, $a['id']);
        $r = $salvar($a['id']);
        carAfirmar("recebimento em {$etapa} -> 409 e nada gravado", $r['status'] === 409 && carRow($amb, $a['id']) === $ant);
    }
    $a = carAtendimento($amb, 'expedicao', 'rec_crlv', 'EXC1A23', $comCarreta);
    carAfirmar('expedicao numa etapa do recebimento (rec_crlv) -> 409', $salvar($a['id'])['status'] === 409);
    $a = carAtendimento($amb, 'recebimento', 'exp_crlv', 'EXC2B34', $comCarreta);
    carAfirmar('recebimento numa etapa da expedicao (exp_crlv) -> 409', $salvar($a['id'])['status'] === 409);
    foreach (['cancelado', 'concluido', 'bloqueado'] as $st) {
        $a = carAtendimento($amb, 'expedicao', 'exp_crlv', 'EST' . random_int(1000, 9999), $comCarreta);
        $pdo->prepare('UPDATE tb_atendimento SET status = :s WHERE id_atendimento = :i')->execute(['s' => $st, 'i' => $a['id']]);
        $ant = carRow($amb, $a['id']);
        $r = $salvar($a['id']);
        carAfirmar("atendimento {$st} -> 409 e nada gravado", $r['status'] === 409 && carRow($amb, $a['id']) === $ant);
    }

    hdSecao('4. salvar-tipo-talent: gravacao nas etapas permitidas');
    foreach ([['expedicao', 'exp_crlv'], ['expedicao', 'exp_crlv_reboque'], ['expedicao', 'exp_aguarde_documentos'], ['recebimento', 'rec_crlv'], ['recebimento', 'rec_crlv_reboque'], ['recebimento', 'rec_aguarde_documentos']] as [$tp, $etapa]) {
        $a = carAtendimento($amb, $tp, $etapa, 'OK' . random_int(10000, 99999), $comCarreta);
        $r = $salvar($a['id'], ['veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Bitrem']);
        $row = carRow($amb, $a['id']);
        carAfirmar("{$tp} em {$etapa}: 200 e grava veiculo_tipo_talent=Cavalo Mecânico / reboque_tipo_talent=Bitrem", $r['status'] === 200 && $row['veiculo_tipo_talent'] === 'Cavalo Mecânico' && $row['reboque_tipo_talent'] === 'Bitrem');
    }
    $r = $salvar($id, ['veiculo_tipo' => 'ZETA', 'reboque_tipo' => 'Sider']);
    $row = carRow($amb, $id);
    carAfirmar('resposta {sucesso:true, dados:{veiculo_tipo, reboque_tipo}}', $r['status'] === 200 && ($r['json']['sucesso'] ?? null) === true && ($r['json']['dados'] ?? null) === ['veiculo_tipo' => 'ZETA', 'reboque_tipo' => 'Sider']);
    carAfirmar('gravado o valor canonico do catalogo; id_tipo_veiculo/placa_reboque/exige_carreta intactos', $row['veiculo_tipo_talent'] === 'ZETA' && $row['reboque_tipo_talent'] === 'Sider' && (int) $row['id_tipo_veiculo'] === $T['Sider'] && $row['placa_reboque'] === 'REB1A23' && (int) $row['exige_carreta'] === 1);
    $r = $salvar($id, ['veiculo_tipo' => 'Truck', 'reboque_tipo' => 'Bitrem']);
    carAfirmar('reescolha na mesma etapa permitida: sobrescreve (200)', $r['status'] === 200 && carRow($amb, $id)['veiculo_tipo_talent'] === 'Truck' && carRow($amb, $id)['reboque_tipo_talent'] === 'Bitrem');
    foreach ([['Cavalo Mecânico', 'Fechada/Baú'], ['Cavalo Mecânico', 'Rodotrem Porta Container 20'], ['Cavalo Mecânico', 'Rodotrem Porta Container 40'], ['Carreta', 'Grade Baixa']] as [$vOk, $rOk]) {
        $a = carAtendimento($amb, 'expedicao', 'exp_crlv_reboque', 'ACE' . random_int(10000, 99999), $comCarreta);
        $r = $salvar($a['id'], ['veiculo_tipo' => $vOk, 'reboque_tipo' => $rOk]);
        $row = carRow($amb, $a['id']);
        carAfirmar("valor com acento/barra/numero ({$vOk} / {$rOk}): 200, gravado byte a byte e devolvido na resposta", $r['status'] === 200 && $row['veiculo_tipo_talent'] === $vOk && $row['reboque_tipo_talent'] === $rOk && ($r['json']['dados'] ?? null) === ['veiculo_tipo' => $vOk, 'reboque_tipo' => $rOk]);
    }
    foreach (['Moto (coleta)', '3/4', 'Veículo passeio', 'Furgão', 'Utilitário', 'Pick-up'] as $vOk) {
        $a = carAtendimento($amb, 'recebimento', 'rec_crlv', 'ASP' . random_int(10000, 99999), $semCarreta);
        $r = $semReboque($a['id'], ['veiculo_tipo' => $vOk]);
        $row = carRow($amb, $a['id']);
        carAfirmar("veiculo sem carreta com caractere especial ({$vOk}): 200 e gravado byte a byte", $r['status'] === 200 && $row['veiculo_tipo_talent'] === $vOk && $row['reboque_tipo_talent'] === null && ($r['json']['dados'] ?? null) === ['veiculo_tipo' => $vOk, 'reboque_tipo' => '']);
    }
    $r = $semReboque($atSem['id'], ['veiculo_tipo' => 'Truck']);
    $row = carRow($amb, $atSem['id']);
    carAfirmar('sem carreta: 200 {veiculo_tipo:TRUCK, reboque_tipo:""}, reboque_tipo_talent NULL', $r['status'] === 200 && ($r['json']['dados'] ?? null) === ['veiculo_tipo' => 'Truck', 'reboque_tipo' => ''] && $row['veiculo_tipo_talent'] === 'Truck' && $row['reboque_tipo_talent'] === null);
    $r = carAt($amb, 'salvar-tipo-talent', ['id_atendimento' => $atSem['id'], 'veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => null]);
    carAfirmar('sem carreta: reboque_tipo null explicito e aceito', $r['status'] === 200 && carRow($amb, $atSem['id'])['veiculo_tipo_talent'] === 'Cavalo Mecânico');
    $pdo->prepare("UPDATE tb_atendimento SET reboque_tipo_talent = 'LIXO' WHERE id_atendimento = :i")->execute(['i' => $atSem['id']]);
    $semReboque($atSem['id'], ['veiculo_tipo' => 'Truck']);
    carAfirmar('sem carreta: reboque_tipo_talent residual e zerado ao gravar', carRow($amb, $atSem['id'])['reboque_tipo_talent'] === null);

    hdSecao('5. CAS / transacao (DAO e corrida deterministica)');
    $dao = new AtendimentoDao($pdo);
    $etapasExp = ['exp_crlv', 'exp_crlv_reboque', 'exp_aguarde_documentos'];
    $aC = carAtendimento($amb, 'expedicao', 'exp_cnh', 'CAS1A23', $comCarreta);
    $antC = carRow($amb, $aC['id']);
    carAfirmar('DAO: etapa fora da lista -> false, sem transacao pendente e nada gravado', $dao->salvarTipoTalent($aC['id'], 'Cavalo Mecânico', 'Sider', $etapasExp) === false && !$pdo->inTransaction() && carRow($amb, $aC['id']) === $antC);
    $aC2 = carAtendimento($amb, 'expedicao', 'exp_crlv', 'CAS2B34', $comCarreta);
    carAfirmar('DAO: exige_carreta=1 com reboque null -> false (CAS pelo valor sob lock)', $dao->salvarTipoTalent($aC2['id'], 'Cavalo Mecânico', null, $etapasExp) === false && carRow($amb, $aC2['id'])['veiculo_tipo_talent'] === null);
    $aC3 = carAtendimento($amb, 'expedicao', 'exp_crlv', 'CAS3C45', $semCarreta);
    carAfirmar('DAO: exige_carreta=0 com reboque informado -> false', $dao->salvarTipoTalent($aC3['id'], 'Truck', 'Sider', $etapasExp) === false && carRow($amb, $aC3['id'])['veiculo_tipo_talent'] === null);
    carAfirmar('DAO: inexistente -> false', $dao->salvarTipoTalent(99999999, 'Truck', null, $etapasExp) === false);
    carAfirmar('DAO: caminho feliz -> true', $dao->salvarTipoTalent($aC3['id'], 'Truck', null, $etapasExp) === true && carRow($amb, $aC3['id'])['veiculo_tipo_talent'] === 'Truck');

    $aR = carAtendimento($amb, 'expedicao', 'exp_crlv', 'COR1A23', $comCarreta);
    $segura = hdSegurarLock($amb, $aR['id']);
    $h = carApiIniciar($amb, 'atendimento', 'salvar-tipo-talent', $amb['token'], ['id_atendimento' => $aR['id'], 'veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Sider']);
    usleep(1500000);
    $segura->exec("UPDATE tb_atendimento SET etapa_atual = 'exp_confirmacao' WHERE id_atendimento = {$aR['id']}");
    $segura->commit();
    $r = carApiAguardar($h);
    $rowR = carRow($amb, $aR['id']);
    carAfirmar('CORRIDA (etapa mudou apos a validacao): 409 e nada gravado', $r['status'] === 409 && $rowR['etapa_atual'] === 'exp_confirmacao' && $rowR['veiculo_tipo_talent'] === null && $rowR['reboque_tipo_talent'] === null);
    $aR2 = carAtendimento($amb, 'expedicao', 'exp_crlv', 'COR2B34', $comCarreta);
    $segura = hdSegurarLock($amb, $aR2['id']);
    $h = carApiIniciar($amb, 'atendimento', 'salvar-tipo-talent', $amb['token'], ['id_atendimento' => $aR2['id'], 'veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Sider']);
    usleep(1500000);
    $segura->exec("UPDATE tb_atendimento SET status = 'cancelado' WHERE id_atendimento = {$aR2['id']}");
    $segura->commit();
    $r = carApiAguardar($h);
    carAfirmar('CORRIDA (cancelado apos a validacao): 409 e nada gravado', $r['status'] === 409 && carRow($amb, $aR2['id'])['veiculo_tipo_talent'] === null);

    hdSecao('6. gate aguarde_documentos -> confirmacao exige a selecao');
    $aprov = ['cnh_origem_validacao' => 'MANUAL', 'cnh_validade' => '2035-12-31', 'motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'crlv_origem_validacao' => 'MANUAL', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO', 'ordem_coleta' => 'OC-G', 'cliente_nome' => 'CLI', 'cliente_cnpj' => '11222333000181'];
    $rebOk = ['crlv_reboque_origem_validacao' => 'MANUAL', 'crlv_reboque_ano' => $ano, 'crlv_reboque_uf' => 'MG'];
    $g = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'GAT1A23', $comCarreta + $aprov + $rebOk);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $g['id']]);
    carAfirmar('flag true, docs aprovados, SEM tipo Talent -> 400 "Selecione o tipo do veiculo e da carreta" e etapa nao muda', $r['status'] === 400 && str_contains($erro($r), 'Selecione o tipo do veiculo e da carreta') && carRow($amb, $g['id'])['etapa_atual'] === 'exp_aguarde_documentos');
    $pdo->prepare("UPDATE tb_atendimento SET veiculo_tipo_talent = 'Cavalo Mecânico' WHERE id_atendimento = :i")->execute(['i' => $g['id']]);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $g['id']]);
    carAfirmar('com carreta, so veiculo_tipo_talent (sem reboque) -> ainda 400', $r['status'] === 400 && str_contains($erro($r), 'Selecione o tipo'));
    $salvar($g['id'], ['veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Sider']);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $g['id']]);
    $dc = $r['json']['dados']['dados_confirmacao'] ?? [];
    carAfirmar('apos salvar-tipo-talent: avanca para exp_confirmacao', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_confirmacao');
    carAfirmar('dados_confirmacao expoe veiculo_tipo_talent e reboque_tipo_talent escolhidos', ($dc['veiculo_tipo_talent'] ?? null) === 'Cavalo Mecânico' && ($dc['reboque_tipo_talent'] ?? null) === 'Sider');

    $gs = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'GAT2B34', $semCarreta + $aprov);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $gs['id']]);
    carAfirmar('sem carreta e sem tipo Talent -> 400 "Selecione o tipo do veiculo antes de avancar" (sem "e da carreta")', $r['status'] === 400 && $erro($r) === 'Selecione o tipo do veiculo antes de avancar');
    $semReboque($gs['id']);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $gs['id']]);
    carAfirmar('sem carreta com veiculo_tipo_talent: avanca (reboque nao exigido)', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_confirmacao');

    $gr = carAtendimento($amb, 'recebimento', 'rec_aguarde_documentos', 'GAT3C45', $semCarreta + $aprov);
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $gr['id']]);
    carAfirmar('recebimento: sem tipo Talent -> 400 "Selecione o tipo"', $r['status'] === 400 && str_contains($erro($r), 'Selecione o tipo'));
    $semReboque($gr['id']);
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $gr['id']]);
    carAfirmar('recebimento: com tipo Talent -> rec_confirmacao', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'rec_confirmacao');

    $g0 = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'GAT4D56', $semCarreta + $aprov);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $g0['id']], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false: avanca sem tipo Talent (legado) e dados_confirmacao sem chaves Talent', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_confirmacao' && !array_key_exists('veiculo_tipo_talent', $r['json']['dados']['dados_confirmacao'] ?? []));
    $r = carApi($amb, 'atendimento', 'avancar-etapa-expedicao', $amb['outro_token'], ['id_atendimento' => $g['id']]);
    carAfirmar('IDOR no avancar: outro totem -> 404', $r['status'] === 404);

    hdSecao('7. pergunta "possui carreta?" e fluxo manual do CRLV (a placa da carreta vem do CRLV)');
    $s = carAtendimento($amb, 'expedicao', 'dados_encontrados', 'SEL1A23');
    $r = carAt($amb, 'salvar-veiculo', ['id_atendimento' => $s['id'], 'possui_carreta' => true]);
    $row = carRow($amb, $s['id']);
    carAfirmar('salvar-veiculo (possui_carreta=true) define a carreta, NAO grava placa nem preenche os tipos Talent', $r['status'] === 200 && (int) $row['exige_carreta'] === 1 && $row['placa_reboque'] === null && $row['veiculo_tipo_talent'] === null && $row['reboque_tipo_talent'] === null);
    $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = 'exp_crlv' WHERE id_atendimento = :i")->execute(['i' => $s['id']]);
    $salvar($s['id'], ['veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Bitrem']);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $s['id'], 'tipo' => 'crlv', 'placa' => 'SEL1A23', 'exercicio' => $ano, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'Truck']);
    $row = carRow($amb, $s['id']);
    carAfirmar('preencher-manual crlv grava crlv_tipo_veiculo=Truck sem tocar nos tipos Talent (CAVALO/BITREM)', ($r['json']['dados']['pode_avancar'] ?? null) === true && $row['crlv_tipo_veiculo'] === 'Truck' && $row['veiculo_tipo_talent'] === 'Cavalo Mecânico' && $row['reboque_tipo_talent'] === 'Bitrem' && (int) $row['crlv_ano'] === $ano);
    $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = 'exp_crlv_reboque' WHERE id_atendimento = :i")->execute(['i' => $s['id']]);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $s['id'], 'tipo' => 'crlv_reboque', 'placa' => 'REB9Z99', 'exercicio' => $ano, 'uf' => 'MG', 'rntc' => '', 'tipo_veiculo' => 'Sider']);
    $row = carRow($amb, $s['id']);
    carAfirmar('preencher-manual crlv_reboque (RNTRC vazio) tambem nao toca nos tipos Talent, e a placa do CRLV da carreta preenche placa_reboque', $row['veiculo_tipo_talent'] === 'Cavalo Mecânico' && $row['reboque_tipo_talent'] === 'Bitrem' && $row['crlv_reboque_tipo_veiculo'] === 'Sider' && $row['placa_reboque'] === 'REB9Z99');
    $r = $salvar($s['id'], ['veiculo_tipo' => 'ZETA', 'reboque_tipo' => 'Sider']);
    carAfirmar('tipo Talent gravado depois do preenchimento manual (mesmo mecanismo): 200', $r['status'] === 200 && carRow($amb, $s['id'])['veiculo_tipo_talent'] === 'ZETA' && carRow($amb, $s['id'])['crlv_tipo_veiculo'] === 'Truck');

    $c = carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'SEL2B34', $semCarreta + ['veiculo_tipo_talent' => 'Truck', 'ordem_coleta' => 'OC-CF', 'cliente_nome' => 'CLI', 'cliente_cnpj' => '11222333000181']);
    $idToco = $T['Toco'];
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO', 'id_tipo_veiculo' => $idToco]]);
    $row = carRow($amb, $c['id']);
    carAfirmar('id_tipo_veiculo enviado na confirmacao (front antigo) e ignorado: escolha do modal (Truck) preservada e id/nome do tipo antigo INALTERADOS', $r['status'] === 200 && (int) $row['id_tipo_veiculo'] === $T['Truck'] && $row['tipo_veiculo_nome'] === 'Truck' && $row['veiculo_tipo_talent'] === 'Truck');

    hdSecao('8. e2e no MOCK LOCAL do Talent (finalizar)');
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar (127.0.0.1)', $mock !== null);
    if ($mock !== null) {
        $amb['talent_url'] = $mock['url'];
        $_ENV['STORAGE_PATH'] = $amb['storage'];
        $cnpjCli = '11222333000181';
        $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem) VALUES ('CLI E2E', 'CLI E2E', :c, 1, 0)")->execute(['c' => $cnpjCli]);
        $envFin = ['TALENT_CHECKIN_ATIVO' => 'true'];

        $fx = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'FIN1A23', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FIN-1');
        $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = 'REB1A23', crlv_reboque_uf = 'MG', crlv_reboque_rntc = '87654321', crlv_reboque_ano = :a, crlv_reboque_origem_validacao = 'MANUAL', crlv_ano = 2025 WHERE id_atendimento = :i")->execute(['a' => $ano - 1, 'i' => $fx['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fx['id_atendimento']], $envFin);
        carAfirmar('finalizar flag ativa SEM tipo Talent: nao chama o Talent (falha de montagem fechada)', $r['status'] !== 200 && count(carTalentCapturas($mock)) === 0);
        $pdo->prepare("UPDATE tb_atendimento SET talent_checkin_status = 'NAO_ENVIADO', status = 'em_andamento', etapa_atual = 'exp_confirmacao' WHERE id_atendimento = :i")->execute(['i' => $fx['id_atendimento']]);
        $pdo->prepare("UPDATE tb_atendimento SET veiculo_tipo_talent = 'Cavalo Mecânico' WHERE id_atendimento = :i")->execute(['i' => $fx['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fx['id_atendimento']], $envFin);
        carAfirmar('finalizar com carreta e SEM reboque_tipo_talent: nao chama o Talent', $r['status'] !== 200 && count(carTalentCapturas($mock)) === 0);
        $pdo->prepare("UPDATE tb_atendimento SET talent_checkin_status = 'NAO_ENVIADO', status = 'em_andamento', etapa_atual = 'exp_confirmacao' WHERE id_atendimento = :i")->execute(['i' => $fx['id_atendimento']]);
        $salvarEtapa = $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = 'exp_crlv' WHERE id_atendimento = :i");
        $salvarEtapa->execute(['i' => $fx['id_atendimento']]);
        $r = $salvar($fx['id_atendimento'], ['veiculo_tipo' => 'Cavalo Mecânico', 'reboque_tipo' => 'Fechada/Baú']);
        carAfirmar('salvar-tipo-talent no atendimento pronto (exp_crlv): 200', $r['status'] === 200);
        $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = 'exp_confirmacao' WHERE id_atendimento = :i")->execute(['i' => $fx['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fx['id_atendimento']], $envFin);
        $cap = carTalentCapturas($mock);
        carAfirmar('finalizar com tipos escolhidos -> 200 (senha do mock) e 1 requisicao ao Talent local', $r['status'] === 200 && count($cap) === 1);
        carAfirmar('corpo: veiculo {placa,uf,rntc,tipo=Cavalo Mecânico (modal; nao CAMINHAO),anoLicenciamento=2025}', ($cap[0]['veiculo'] ?? null) === ['placa' => 'FIN1A23', 'uf' => 'SP', 'rntc' => '12345678', 'tipo' => 'Cavalo Mecânico', 'anoLicenciamento' => 2025]);
        carAfirmar('corpo: reboque {placa,uf,rntc,tipo=Fechada/Baú,anoLicenciamento=ano-1 (do CRLV do reboque)}', ($cap[0]['reboque'] ?? null) === ['placa' => 'REB1A23', 'uf' => 'MG', 'rntc' => '87654321', 'tipo' => 'Fechada/Baú', 'anoLicenciamento' => $ano - 1]);
        file_put_contents($amb['tmp'] . DIRECTORY_SEPARATOR . 'payload_exemplo.json', json_encode(array_diff_key($cap[0] ?? [], ['anexosGZip' => 1, '_caminho' => 1]), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fwrite(STDOUT, "\n--- payload de exemplo (dados ficticios; anexos omitidos) ---\n" . (string) file_get_contents($amb['tmp'] . DIRECTORY_SEPARATOR . 'payload_exemplo.json') . "\n---\n");

        $fy = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'FIN2B34', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FIN-2');
        $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = 'REB2B34', crlv_reboque_uf = 'MG', crlv_reboque_origem_validacao = 'MANUAL', crlv_reboque_rntc = NULL, crlv_reboque_ano = :a, veiculo_tipo_talent = 'Cavalo Mecânico', reboque_tipo_talent = 'Rodotrem Porta Container 20' WHERE id_atendimento = :i")->execute(['a' => $ano, 'i' => $fy['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fy['id_atendimento']], $envFin);
        $cap = carTalentCapturas($mock);
        carAfirmar('RNTRC do reboque ausente NAO bloqueia: 200 e reboque {placa,uf,tipo=Rodotrem Porta Container 20,anoLicenciamento} com rntc 0 inteiro', $r['status'] === 200 && count($cap) === 2 && ($cap[1]['reboque'] ?? null) === ['placa' => 'REB2B34', 'uf' => 'MG', 'rntc' => 0, 'tipo' => 'Rodotrem Porta Container 20', 'anoLicenciamento' => $ano]);

        $fz = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'FIN3C45', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FIN-3');
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fz['id_atendimento']], $envFin + ['VEICULO_CARRETA_ATIVO' => 'false']);
        $cap = carTalentCapturas($mock);
        carAfirmar('LEGADO (flag false): finalizar 200, veiculo.tipo = crlv_tipo_veiculo (CAMINHAO), sem reboque, anoLicenciamento=2025', $r['status'] === 200 && count($cap) === 3 && ($cap[2]['veiculo']['tipo'] ?? null) === 'CAMINHAO' && !array_key_exists('reboque', $cap[2]) && ($cap[2]['veiculo']['anoLicenciamento'] ?? null) === 2025);
    }
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_tipos_talent');
