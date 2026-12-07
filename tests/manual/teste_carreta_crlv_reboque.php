<?php

/**
 * Suite QA do CRLV do REBOQUE (tipo de documento `crlv_reboque`) e do exercicio do CRLV
 * (pacote tipo-veiculo/carreta, 2026-12):
 *   - preencher-manual / iniciar-processamento / status-processamento com tipo crlv_reboque
 *     (a placa do CRLV da carreta e GRAVADA em placa_reboque, sem comparar com nenhuma placa digitada;
 *     grava crlv_reboque_*, nunca crlv_*), aplicabilidade (flag + exige_carreta, SEM exigir
 *     placa_reboque previa), etapas permitidas, IDOR/token;
 *   - exercicio do CRLV: anterior ao ano atual -> crlv_vencido; futuro -> crlv_exercicio_futuro
 *     (sempre); CRLV_VALIDA_EXERCICIO=false desliga SO o vencido; na confirmacao a rota devolve
 *     422 CRLV_VENCIDO / CRLV_EXERCICIO_FUTURO;
 *   - rate limit de status com tipo crlv_reboque (contador separado do crlv);
 *   - gates ambos_aprovados / finalizar exigem o CRLV do reboque; e2e do finalizar contra o
 *     mock LOCAL do Talent leva o reboque no corpo.
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; VIO FALSO por factory (nunca rede);
 * Talent = php -S local; prepend fail-closed. Nunca toca em udlog_totem.
 * Uso: php tests/manual/teste_carreta_crlv_reboque.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\RateLimitVioStatusDao;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('carreta_crlv');
    $pdo = $amb['pdo'];
    $ano = (int) date('Y');
    $erro = static fn (array $r): string => (string) ($r['json']['erro'] ?? '');
    $dados = static fn (array $r): array => is_array($r['json']['dados'] ?? null) ? $r['json']['dados'] : [];

    $reb = ['exige_carreta' => 1, 'veiculo_tipo_talent' => 'Cavalo Mecânico', 'reboque_tipo_talent' => 'Sider'];
    $rebComPlaca = $reb + ['placa_reboque' => 'REB1A23'];
    $novo = static fn (string $tipo, string $etapa, string $placa = 'CAV1A23', array $extra = []): array => carAtendimento($amb, $tipo, $etapa, $placa, $reb + $extra);
    $manual = static fn (array $at, array $c = [], array $env = [], ?string $tk = null, string $docTipo = 'crlv_reboque') => carDoc($amb, 'preencher-manual', array_replace([
        'id_atendimento' => $at['id'], 'tipo' => $docTipo, 'placa' => 'REB1A23', 'exercicio' => $GLOBALS['anoAtual'], 'uf' => 'MG', 'rntc' => '87654321', 'tipo_veiculo' => 'SEMIRREBOQUE',
    ], $c), $env, $tk);
    $GLOBALS['anoAtual'] = $ano;
    $vio = static fn (string $placa, int $ex, string $uf = 'MG'): array => [
        'ok' => true, 'estado_leitura' => 'completed', 'qr_type' => 'vio',
        'dados_leitura' => ['Placa' => $placa, 'Exercício' => $ex, 'UF' => $uf, 'RNTRC' => 'REB-RNTRC', 'Tipo' => 'SEMIRREBOQUE', 'Renavam' => 'RN123'],
        'comparacao' => ['status' => 'pending', 'summary' => ['reliable' => false, 'mismatched' => 99]],
    ];

    // ============================================================
    hdSecao('1. preencher-manual crlv_reboque: caminho feliz e isolamento do CRLV do veiculo');
    // ============================================================
    $a = $novo('expedicao', 'exp_crlv_reboque');
    carAfirmar('atendimento com carreta ainda SEM placa_reboque (a placa vem do CRLV da carreta)', carRow($amb, $a['id'])['placa_reboque'] === null);
    $r = $manual($a);
    $row = carRow($amb, $a['id']);
    carAfirmar('200 ok/pode_avancar, origem MANUAL, status_revisao PENDENTE_REVISAO', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && ($dados($r)['origem'] ?? null) === 'MANUAL' && ($dados($r)['status_revisao'] ?? null) === 'PENDENTE_REVISAO');
    carAfirmar('grava crlv_reboque_ano/uf/rntc/tipo_veiculo/origem', (int) $row['crlv_reboque_ano'] === $ano && $row['crlv_reboque_uf'] === 'MG' && $row['crlv_reboque_rntc'] === '87654321' && $row['crlv_reboque_tipo_veiculo'] === 'SEMIRREBOQUE' && $row['crlv_reboque_origem_validacao'] === 'MANUAL' && $row['crlv_reboque_validado_em'] !== null);
    // Snapshots so existem para origem VIO (servem ao rebaixamento VIO->MANUAL na confirmacao); no manual ficam NULL, como no CRLV do veiculo.
    carAfirmar('preenchimento MANUAL nao grava snapshots do reboque (so a origem VIO grava)', $row['crlv_reboque_snapshot_placa'] === null && $row['crlv_reboque_snapshot_exercicio'] === null && $row['crlv_reboque_snapshot_uf'] === null);
    carAfirmar('crlv_reboque_status_processamento = CONCLUIDO', $row['crlv_reboque_status_processamento'] === 'CONCLUIDO');
    carAfirmar('NAO toca no CRLV do veiculo (crlv_ano/uf/origem/status_processamento intactos)', $row['crlv_ano'] === null && $row['crlv_uf'] === null && $row['crlv_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_status_processamento'] === 'PENDENTE');
    carAfirmar('placa do CRLV da carreta gravada em placa_reboque (REB1A23) e a placa do veiculo (atendimento.placa) continua CAV1A23', $row['placa'] === 'CAV1A23' && $row['placa_reboque'] === 'REB1A23');
    $r = $manual($a, ['placa' => 'reb-1a23', 'uf' => 'mg']);
    carAfirmar('placa/UF em minuscula e com hifen normalizadas (repreenchimento aceito)', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $a['id'])['placa_reboque'] === 'REB1A23' && carRow($amb, $a['id'])['crlv_reboque_uf'] === 'MG');
    $r = $manual($a, ['placa' => 'ZZZ9Z99']);
    carAfirmar('repreenchimento com OUTRA placa valida: aceito (sem comparacao com placa anterior) e placa_reboque passa a ZZZ9Z99', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $a['id'])['placa_reboque'] === 'ZZZ9Z99');
    $aPv = $novo('expedicao', 'exp_crlv_reboque', 'CAV1A24');
    $r = $manual($aPv, ['placa' => 'CAV1A24']);
    carAfirmar('placa do CRLV da carreta igual a do veiculo e REPROVADA (pode_avancar=false) e nada gravado', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && carRow($amb, $aPv['id'])['placa_reboque'] === null && carRow($amb, $aPv['id'])['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO');
    $aRc = $novo('recebimento', 'rec_crlv_reboque', 'REC1B34');
    $r = $manual($aRc, ['placa' => 'RBC1D23']);
    carAfirmar('recebimento: placa Mercosul gravada em placa_reboque', $r['status'] === 200 && carRow($amb, $aRc['id'])['placa_reboque'] === 'RBC1D23');

    // ============================================================
    hdSecao('2. preencher-manual crlv_reboque: placa, UF, campos obrigatorios (nada gravado em reprovacao)');
    // ============================================================
    $a = $novo('expedicao', 'exp_crlv_reboque');
    $antes = carRow($amb, $a['id']);
    foreach (['curta (ABC12)' => 'ABC12', 'longa (ABC12345)' => 'ABC12345', 'so letras' => 'ABCDEFG', 'so numeros' => '1234567', 'padrao invalido (1ABC234)' => '1ABC234', 'com SQL' => "ABC1D23'; DROP TABLE tb_atendimento;--", 'com tag' => '<b>AB</b>', 'placeholder (AAAAAAA)' => 'AAAAAAA'] as $nomeP => $placaP) {
        $r = $manual($a, ['placa' => $placaP]);
        carAfirmar("placa {$nomeP} no reboque -> 200 pode_avancar=false (formato invalido, mesmo padrao de reprovacao da placa divergente)", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['ok'] ?? null) === false);
    }
    $r = $manual($a, ['placa' => 'ABC12']);
    carAfirmar('motivo cita a placa da carreta/formato', str_contains((string) ($dados($r)['motivo'] ?? ''), 'Placa da carreta'));
    carAfirmar('placa invalida nao gravou placa_reboque', carRow($amb, $a['id'])['placa_reboque'] === null);
    carAfirmar('tabela tb_atendimento continua existindo (SQL injection inerte)', (int) $pdo->query('SELECT COUNT(*) FROM tb_atendimento')->fetchColumn() > 0);
    $r = $manual($a, ['uf' => 'XX']);
    carAfirmar('UF invalida (XX) -> pode_avancar=false', ($dados($r)['pode_avancar'] ?? null) === false);
    $r = $manual($a, ['exercicio' => 'abcd']);
    carAfirmar('exercicio nao numerico -> pode_avancar=false', ($dados($r)['pode_avancar'] ?? null) === false);
    carAfirmar('reprovacoes nao gravaram crlv_reboque_* nem placa_reboque (origem segue NAO_VALIDADO, ano NULL)', carRow($amb, $a['id'])['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && carRow($amb, $a['id'])['crlv_reboque_ano'] === null && carRow($amb, $a['id'])['crlv_reboque_uf'] === null && carRow($amb, $a['id'])['placa_reboque'] === null);
    foreach (['sem placa' => ['placa' => ''], 'sem exercicio' => ['exercicio' => ''], 'sem uf' => ['uf' => '']] as $nome => $c) {
        $r = $manual($a, $c);
        carAfirmar("{$nome} -> 400 'Dados incompletos'", $r['status'] === 400 && $erro($r) === 'Dados incompletos');
    }

    // ============================================================
    hdSecao('3. aplicabilidade (flag + exige_carreta + placa_reboque), etapas, IDOR e token');
    // ============================================================
    $a = $novo('expedicao', 'exp_crlv_reboque');
    $r = $manual($a, [], [], null, 'crlv_reboque');
    carAfirmar('controle: aplicavel -> 200', $r['status'] === 200);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $a['id'], 'tipo' => 'crlv_reboque', 'placa' => 'REB1A23', 'exercicio' => $ano, 'uf' => 'MG'], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('flag false -> 400 "Documento nao se aplica a este atendimento"', $r['status'] === 400 && str_contains($erro($r), 'nao se aplica'));
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $a['id'], 'tipo' => 'crlv_reboque', 'placa' => 'REB1A23', 'exercicio' => $ano, 'uf' => 'MG'], ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('(g) flag ausente -> 400 nao se aplica', $r['status'] === 400 && str_contains($erro($r), 'nao se aplica'));
    $semCarreta = carAtendimento($amb, 'expedicao', 'exp_crlv_reboque', 'CAV2B34', ['exige_carreta' => 0, 'placa_reboque' => 'REB2B34']);
    $r = $manual($semCarreta);
    carAfirmar('exige_carreta=0 -> 400 nao se aplica', $r['status'] === 400 && str_contains($erro($r), 'nao se aplica'));
    carAfirmar('nao aplicavel (exige_carreta=0) nao gravou nada', carRow($amb, $semCarreta['id'])['crlv_reboque_ano'] === null && carRow($amb, $semCarreta['id'])['placa_reboque'] === 'REB2B34');
    $semResposta = carAtendimento($amb, 'expedicao', 'exp_crlv_reboque', 'CAV3C45', ['exige_carreta' => null]);
    $r = $manual($semResposta);
    carAfirmar('exige_carreta NULL (pergunta nao respondida) -> 400 nao se aplica', $r['status'] === 400 && str_contains($erro($r), 'nao se aplica') && carRow($amb, $semResposta['id'])['crlv_reboque_ano'] === null);
    $semPlaca = carAtendimento($amb, 'expedicao', 'exp_crlv_reboque', 'CAV3C46', ['exige_carreta' => 1, 'placa_reboque' => null]);
    $r = $manual($semPlaca);
    carAfirmar('exige_carreta=1 SEM placa_reboque previa -> 200 (aplicavel) e a placa do CRLV preenche placa_reboque', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $semPlaca['id'])['placa_reboque'] === 'REB1A23');
    $etapaErrada = $novo('expedicao', 'exp_crlv', 'CAV4D56');
    $r = $manual($etapaErrada);
    carAfirmar('etapa exp_crlv (ainda do CRLV do veiculo) -> 400 etapa esperada para esse documento', $r['status'] === 400 && str_contains($erro($r), 'etapa esperada'));
    $etapaAg = $novo('expedicao', 'exp_aguarde_documentos', 'CAV5E67');
    $r = $manual($etapaAg);
    carAfirmar('etapa exp_aguarde_documentos permite repreencher o reboque (200)', $r['status'] === 200);
    $recEtapaExp = $novo('recebimento', 'exp_crlv_reboque', 'REC1A23');
    $r = $manual($recEtapaExp);
    carAfirmar('recebimento com etapa exp_crlv_reboque (mistura de fluxos) -> 400', $r['status'] === 400);
    $rec = $novo('recebimento', 'rec_crlv_reboque', 'REC2B34');
    $r = $manual($rec);
    carAfirmar('recebimento em rec_crlv_reboque -> 200 MANUAL', $r['status'] === 200 && ($dados($r)['origem'] ?? null) === 'MANUAL' && carRow($amb, $rec['id'])['crlv_reboque_ano'] !== null);
    $r = $manual($a, [], [], $amb['outro_token']);
    carAfirmar('IDOR: token de outro totem -> 404', $r['status'] === 404);
    $r = carApi($amb, 'documento', 'preencher-manual', null, ['id_atendimento' => $a['id'], 'tipo' => 'crlv_reboque']);
    carAfirmar('sem token -> 401', $r['status'] === 401);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $a['id'], 'tipo' => 'crlv_xyz', 'placa' => 'REB1A23', 'exercicio' => $ano, 'uf' => 'MG']);
    carAfirmar("tipo de documento desconhecido (crlv_xyz) -> 400 'Dados incompletos'", $r['status'] === 400 && $erro($r) === 'Dados incompletos');

    // ============================================================
    hdSecao('4. exercicio do CRLV (manual): vencido / futuro / CRLV_VALIDA_EXERCICIO');
    // ============================================================
    $a = $novo('expedicao', 'exp_crlv_reboque');
    $r = $manual($a, ['exercicio' => $ano - 2]);
    carAfirmar('exercicio anterior ao atual (reboque), default ATIVO -> pode_avancar=false com motivo_usuario crlv_vencido', ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido' && ($dados($r)['exercicio_informado'] ?? null) === $ano - 2 && ($dados($r)['exercicio_atual'] ?? null) === $ano);
    carAfirmar('exercicio vencido nao gravou crlv_reboque_*', carRow($amb, $a['id'])['crlv_reboque_ano'] === null);
    $r = $manual($a, ['exercicio' => $ano - 2], ['CRLV_VALIDA_EXERCICIO' => 'false']);
    carAfirmar('CRLV_VALIDA_EXERCICIO=false: exercicio anterior ACEITO', ($dados($r)['pode_avancar'] ?? null) === true && (int) carRow($amb, $a['id'])['crlv_reboque_ano'] === $ano - 2);
    $a = $novo('expedicao', 'exp_crlv_reboque', 'CAV6F78');
    foreach (['true', 'FALSE', '0', ''] as $v) {
        $r = $manual($a, ['exercicio' => $ano - 2], ['CRLV_VALIDA_EXERCICIO' => $v]);
        carAfirmar('CRLV_VALIDA_EXERCICIO=' . var_export($v, true) . ' (so o literal "false" desliga) -> vencido barrado', ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');
    }
    $r = $manual($a, ['exercicio' => $ano + 1]);
    carAfirmar('exercicio FUTURO -> pode_avancar=false, motivo_usuario crlv_exercicio_futuro', ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_exercicio_futuro');
    $r = $manual($a, ['exercicio' => $ano + 1], ['CRLV_VALIDA_EXERCICIO' => 'false']);
    carAfirmar('exercicio FUTURO e barrado MESMO com CRLV_VALIDA_EXERCICIO=false', ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_exercicio_futuro');
    $r = $manual($a, ['exercicio' => $ano]);
    carAfirmar('exercicio = ano atual aceito', ($dados($r)['pode_avancar'] ?? null) === true);
    $r = $manual($a, ['exercicio' => (string) $ano]);
    carAfirmar('exercicio como string numerica aceito', ($dados($r)['pode_avancar'] ?? null) === true);
    $aV = $novo('expedicao', 'exp_crlv', 'CAV7G89', ['crlv_origem_validacao' => 'NAO_VALIDADO']);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $aV['id'], 'tipo' => 'crlv', 'placa' => 'CAV7G89', 'exercicio' => $ano - 2, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'CAMINHAO']);
    carAfirmar('CRLV do VEICULO tambem barra exercicio vencido (regra vale para o fluxo antigo, sem depender da flag de carreta)', ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $aV['id'], 'tipo' => 'crlv', 'placa' => 'CAV7G89', 'exercicio' => $ano - 2, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'CAMINHAO'], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag de carreta false: exercicio vencido do CRLV do veiculo continua barrado (regra independente da flag)', ($dados($r)['pode_avancar'] ?? null) === false);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $aV['id'], 'tipo' => 'crlv', 'placa' => 'CAV7G89', 'exercicio' => $ano, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'CAMINHAO'], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false: CRLV do veiculo normal (exercicio atual) aprovado, grava crlv_*, nao crlv_reboque_*', ($dados($r)['pode_avancar'] ?? null) === true && (int) carRow($amb, $aV['id'])['crlv_ano'] === $ano && carRow($amb, $aV['id'])['crlv_reboque_ano'] === null);

    // ============================================================
    hdSecao('5. confirmacao: 422 CRLV_VENCIDO / CRLV_EXERCICIO_FUTURO');
    // ============================================================
    $conf = static fn (int $anoCrlv): array => ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $anoCrlv, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    $aC = carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'CNF1A23', ['ordem_coleta' => 'OC-X', 'exige_carreta' => 0]);
    $antesC = carRow($amb, $aC['id']);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC['id'], 'etapa' => 'confirmacao', 'dados' => $conf($ano - 2)]);
    carAfirmar('confirmacao com crlv_ano anterior -> 422 CRLV_VENCIDO com exercicio_informado/exercicio_atual', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO' && ($r['json']['dados']['exercicio_informado'] ?? null) === $ano - 2 && ($r['json']['dados']['exercicio_atual'] ?? null) === $ano);
    carAfirmar('422 CRLV_VENCIDO: nada gravado', carRow($amb, $aC['id']) === $antesC);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC['id'], 'etapa' => 'confirmacao', 'dados' => $conf($ano + 1)]);
    carAfirmar('confirmacao com crlv_ano futuro -> 422 CRLV_EXERCICIO_FUTURO', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_EXERCICIO_FUTURO' && carRow($amb, $aC['id']) === $antesC);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC['id'], 'etapa' => 'confirmacao', 'dados' => $conf($ano - 2)], ['CRLV_VALIDA_EXERCICIO' => 'false']);
    carAfirmar('CRLV_VALIDA_EXERCICIO=false: confirmacao com exercicio anterior aceita (200)', $r['status'] === 200);
    $aC2 = carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'CNF2B34', ['ordem_coleta' => 'OC-X']);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC2['id'], 'etapa' => 'confirmacao', 'dados' => $conf($ano + 1)], ['CRLV_VALIDA_EXERCICIO' => 'false']);
    carAfirmar('CRLV_VALIDA_EXERCICIO=false: exercicio futuro continua 422 CRLV_EXERCICIO_FUTURO', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_EXERCICIO_FUTURO');
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC2['id'], 'etapa' => 'confirmacao', 'dados' => $conf($ano)]);
    carAfirmar('confirmacao com exercicio atual -> 200', $r['status'] === 200);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC2['id'], 'etapa' => 'confirmacao', 'dados' => $conf(0)]);
    carAfirmar('confirmacao com crlv_ano 0/ausente -> 422 CONFIRMACAO_INCOMPLETA (ano do CRLV), nao CRLV_VENCIDO', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CONFIRMACAO_INCOMPLETA');

    // ============================================================
    hdSecao('6. iniciar-processamento / status-processamento (VIO FALSO) com crlv_reboque');
    // ============================================================
    $a = $novo('expedicao', 'exp_crlv_reboque', 'CAV8H90');
    $r = carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $a['id'], 'tipo' => 'crlv_reboque'], null);
    $row = carRow($amb, $a['id']);
    carAfirmar('iniciar crlv_reboque -> 200 e envia para leitura (PROCESSANDO_LEITURA, tentativa_id e vio_api_id do reboque)', $r['status'] === 200 && $row['crlv_reboque_status_processamento'] === 'PROCESSANDO_LEITURA' && $row['crlv_reboque_tentativa_id'] !== null && $row['crlv_reboque_vio_api_id'] === 'qa-vio-carreta');
    carAfirmar('iniciar crlv_reboque NAO altera o processamento do CRLV do veiculo nem da CNH', $row['crlv_status_processamento'] === 'PENDENTE' && $row['crlv_tentativa_id'] === null && $row['cnh_status_processamento'] === 'PENDENTE');
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $a['id'], 'tipo' => 'crlv_reboque'], $vio('REB1A23', $ano));
    $row = carRow($amb, $a['id']);
    carAfirmar('status com leitura valida do reboque -> CONCLUIDO, pode_avancar true, origem VIO_API_BR', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && ($dados($r)['status_processamento'] ?? null) === 'CONCLUIDO' && ($dados($r)['origem'] ?? null) === 'VIO_API_BR');
    carAfirmar('gravou crlv_reboque_* (ano/uf/rntc/tipo/origem VIO_API_BR, status OK) e nao o crlv_*', (int) $row['crlv_reboque_ano'] === $ano && $row['crlv_reboque_uf'] === 'MG' && $row['crlv_reboque_rntc'] === 'REB-RNTRC' && $row['crlv_reboque_tipo_veiculo'] === 'SEMIRREBOQUE' && $row['crlv_reboque_origem_validacao'] === 'VIO_API_BR' && $row['crlv_reboque_status_revisao'] === 'OK' && $row['crlv_ano'] === null && $row['crlv_origem_validacao'] === 'NAO_VALIDADO');
    $r = carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $a['id'], 'tipo' => 'crlv_reboque'], null);
    carAfirmar('reenviar apos aprovado: idempotente (devolve o status atual, sem novo envio)', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true);

    carAfirmar('VIO aprovado: placa do CRLV da carreta gravada em placa_reboque (e no snapshot do reboque)', carRow($amb, $a['id'])['placa_reboque'] === 'REB1A23' && carRow($amb, $a['id'])['crlv_reboque_snapshot_placa'] === 'REB1A23');
    $aNp = $novo('expedicao', 'exp_crlv_reboque', 'CAV8H91');
    carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $aNp['id'], 'tipo' => 'crlv_reboque'], null);
    carAfirmar('controle: atendimento VIO sem placa_reboque previa', carRow($amb, $aNp['id'])['placa_reboque'] === null);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $aNp['id'], 'tipo' => 'crlv_reboque'], $vio('rbc-1d23', $ano));
    carAfirmar('VIO sem placa_reboque previa: aprovado e placa (normalizada RBC1D23) gravada em placa_reboque', ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $aNp['id'])['placa_reboque'] === 'RBC1D23' && carRow($amb, $aNp['id'])['placa'] === 'CAV8H91');
    $aNv = $novo('expedicao', 'exp_crlv_reboque', 'CAV8H92', ['placa_reboque' => 'OLD1A23']);
    carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $aNv['id'], 'tipo' => 'crlv_reboque'], null);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $aNv['id'], 'tipo' => 'crlv_reboque'], $vio('ZZZ9Z99', $ano));
    carAfirmar('VIO com placa DIFERENTE da placa_reboque anterior (legado digitado): aprovado, sem conferencia, placa_reboque = a do documento', ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $aNv['id'])['placa_reboque'] === 'ZZZ9Z99');

    $cenariosVio = [
        'placa do CRLV da carreta vazia' => [$vio('', $ano), [], 'dados_invalidos'],
        'placa do CRLV da carreta fora do formato (ABC12)' => [$vio('ABC12', $ano), [], 'dados_invalidos'],
        'placa do CRLV da carreta fora do formato (1234567)' => [$vio('1234567', $ano), [], 'dados_invalidos'],
        'exercicio anterior (default ATIVO)' => [$vio('REB1A23', $ano - 2), [], 'crlv_vencido'],
        'exercicio futuro' => [$vio('REB1A23', $ano + 1), [], 'crlv_exercicio_futuro'],
        'exercicio futuro com CRLV_VALIDA_EXERCICIO=false' => [$vio('REB1A23', $ano + 1), ['CRLV_VALIDA_EXERCICIO' => 'false'], 'crlv_exercicio_futuro'],
    ];
    $n = 0;
    foreach ($cenariosVio as $nome => [$res, $env, $motivo]) {
        $n++;
        $placaCavalo = 'CAV9I' . str_pad((string) $n, 2, '0', STR_PAD_LEFT);
        $ax = $novo('expedicao', 'exp_crlv_reboque', $placaCavalo);
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $ax['id'], 'tipo' => 'crlv_reboque'], null, $env);
        $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $ax['id'], 'tipo' => 'crlv_reboque'], $res, $env);
        $row = carRow($amb, $ax['id']);
        carAfirmar("VIO: {$nome} -> pode_avancar=false com motivo_usuario {$motivo}, nada aprovado/gravado (placa_reboque NULL)", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === $motivo && $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_reboque_ano'] === null && $row['placa_reboque'] === null);
    }
    $ax = $novo('expedicao', 'exp_crlv_reboque', 'CAV9J10');
    carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $ax['id'], 'tipo' => 'crlv_reboque'], null, ['CRLV_VALIDA_EXERCICIO' => 'false']);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $ax['id'], 'tipo' => 'crlv_reboque'], $vio('REB1A23', $ano - 2), ['CRLV_VALIDA_EXERCICIO' => 'false']);
    carAfirmar('VIO: exercicio anterior com CRLV_VALIDA_EXERCICIO=false -> aprovado', ($dados($r)['pode_avancar'] ?? null) === true && (int) carRow($amb, $ax['id'])['crlv_reboque_ano'] === $ano - 2);

    // CRLV do veiculo continua exigindo a placa do veiculo e usa crlv_*
    $av = $novo('expedicao', 'exp_crlv', 'CAV9K11');
    carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $av['id'], 'tipo' => 'crlv'], null);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $av['id'], 'tipo' => 'crlv'], $vio('REB1A23', $ano, 'SP'));
    carAfirmar('CRLV do VEICULO com a placa da CARRETA -> placa_divergente (cada documento valida a sua placa)', ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'placa_divergente');
    $av2 = $novo('expedicao', 'exp_crlv', 'CAV9L12');
    carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $av2['id'], 'tipo' => 'crlv'], null);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $av2['id'], 'tipo' => 'crlv'], $vio('CAV9L12', $ano, 'SP'));
    $rowV = carRow($amb, $av2['id']);
    carAfirmar('CRLV do VEICULO com a placa correta -> aprovado em crlv_* (e crlv_reboque_* intacto)', ($dados($r)['pode_avancar'] ?? null) === true && (int) $rowV['crlv_ano'] === $ano && $rowV['crlv_reboque_ano'] === null && $rowV['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO');
    $r = carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $a['id'], 'tipo' => 'crlv_reboque'], null, ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) iniciar crlv_reboque com flag false -> 400 nao se aplica', $r['status'] === 400 && str_contains((string) ($r['json']['erro'] ?? ''), 'nao se aplica'));
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $a['id'], 'tipo' => 'crlv_reboque'], null, ['VEICULO_CARRETA_ATIVO' => '']);
    carAfirmar('(g) status crlv_reboque com flag ausente -> 400 nao se aplica', $r['status'] === 400);

    // ============================================================
    hdSecao('7. rate limit de status (tipo crlv_reboque)');
    // ============================================================
    $arl = $novo('expedicao', 'exp_crlv_reboque', 'CAV9M13');
    $rl = new RateLimitVioStatusDao($pdo);
    $janela = intdiv(time(), 5);
    $ultimo = 0;
    for ($i = 0; $i < 20; $i++) {
        $ultimo = $rl->incrementarEContar($arl['id'], 'crlv_reboque', $janela);
    }
    carAfirmar('DAO aceita tipo crlv_reboque e conta por janela (20)', $ultimo === 20);
    carAfirmar('contador do crlv_reboque e SEPARADO do crlv e da cnh (1a chamada = 1)', $rl->incrementarEContar($arl['id'], 'crlv', $janela) === 1 && $rl->incrementarEContar($arl['id'], 'cnh', $janela) === 1);
    // semeia o contador (20) tambem na proxima janela: o resultado nao depende de cruzar o limite de 5 s
    $pdo->prepare("INSERT INTO tb_rate_limit_vio_status (id_atendimento, tipo_documento, janela, contador) VALUES (:i, 'crlv_reboque', :j, 20) ON DUPLICATE KEY UPDATE contador = 20")->execute(['i' => $arl['id'], 'j' => $janela + 1]);
    $r = carDoc($amb, 'status-processamento', ['id_atendimento' => $arl['id'], 'tipo' => 'crlv_reboque']);
    carAfirmar('21a consulta de status do reboque na janela -> 429 "Muitas consultas"', $r['status'] === 429 && str_contains($erro($r), 'Muitas consultas'));
    $r = carDoc($amb, 'status-processamento', ['id_atendimento' => $arl['id'], 'tipo' => 'crlv']);
    carAfirmar('o mesmo atendimento consultando tipo crlv (contador separado) NAO leva 429', $r['status'] !== 429);

    // ============================================================
    hdSecao('8. gates ambos_aprovados / finalizar exigem o CRLV do reboque');
    // ============================================================
    $aprov = ['cnh_origem_validacao' => 'MANUAL', 'cnh_validade' => '2035-12-31', 'motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'crlv_origem_validacao' => 'MANUAL', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    $g = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'GAT1A23', $rebComPlaca + $aprov + ['ordem_coleta' => 'OC-G']);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $g['id']]);
    carAfirmar('CNH e CRLV do veiculo aprovados, reboque NAO: avancar aguarde -> 400 documentos pendentes', $r['status'] === 400 && str_contains($erro($r), 'documentos pendentes') && carRow($amb, $g['id'])['etapa_atual'] === 'exp_aguarde_documentos');
    $gSemPlaca = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'GAT1A24', $reb + $aprov + ['ordem_coleta' => 'OC-G', 'crlv_reboque_origem_validacao' => 'MANUAL', 'crlv_reboque_ano' => $ano, 'crlv_reboque_uf' => 'MG']);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $gSemPlaca['id']]);
    carAfirmar('CRLV da carreta aprovado MAS placa_reboque vazia: avancar aguarde -> 400 documentos pendentes (nao libera sem a placa)', $r['status'] === 400 && str_contains($erro($r), 'documentos pendentes') && carRow($amb, $gSemPlaca['id'])['etapa_atual'] === 'exp_aguarde_documentos');
    $pdo->prepare("UPDATE tb_atendimento SET crlv_reboque_origem_validacao = 'MANUAL', crlv_reboque_ano = :a, crlv_reboque_uf = 'MG' WHERE id_atendimento = :i")->execute(['a' => $ano, 'i' => $g['id']]);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $g['id']]);
    carAfirmar('reboque aprovado: avancar aguarde -> exp_confirmacao com dados_confirmacao do reboque', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_confirmacao' && ($r['json']['dados']['dados_confirmacao']['reboque_placa'] ?? null) === 'REB1A23' && ($r['json']['dados']['dados_confirmacao']['reboque_uf'] ?? null) === 'MG');
    $g0 = carAtendimento($amb, 'expedicao', 'exp_aguarde_documentos', 'GAT2B34', $rebComPlaca + $aprov + ['ordem_coleta' => 'OC-G']);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $g0['id']], ['VEICULO_CARRETA_ATIVO' => 'false']);
    carAfirmar('(g) flag false: reboque nao e exigido (fluxo antigo) -> exp_confirmacao', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_confirmacao' && !array_key_exists('reboque_placa', $r['json']['dados']['dados_confirmacao'] ?? []));
    $gc = carAtendimento($amb, 'expedicao', 'exp_crlv', 'GAT3C45', $reb + $aprov);
    carAfirmar('(controle) fixture da transicao exp_crlv SEM placa_reboque previa', carRow($amb, $gc['id'])['placa_reboque'] === null);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $gc['id']]);
    carAfirmar('com carreta, de exp_crlv avanca para exp_crlv_reboque (nao para aguarde)', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_crlv_reboque');
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $gc['id']]);
    carAfirmar('de exp_crlv_reboque avanca para exp_aguarde_documentos', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_aguarde_documentos');
    $gn = carAtendimento($amb, 'expedicao', 'exp_crlv', 'GAT4D56', $aprov + ['exige_carreta' => 0]);
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $gn['id']]);
    carAfirmar('sem carreta: de exp_crlv avanca direto para exp_aguarde_documentos (sem etapa de reboque)', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'exp_aguarde_documentos');
    $gr = carAtendimento($amb, 'recebimento', 'rec_crlv', 'REC9X99', $reb + $aprov + ['cliente_nome' => 'CLI', 'cliente_cnpj' => '11222333000181']);
    $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $gr['id']]);
    carAfirmar('recebimento com carreta: rec_crlv -> rec_crlv_reboque', $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === 'rec_crlv_reboque');

    // finalizar: e2e no mock local
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar', $mock !== null);
    if ($mock !== null) {
        $amb['talent_url'] = $mock['url'];
        $dao = new AtendimentoDao($pdo);
        $idTotem = $amb['totem'];
        $_ENV['STORAGE_PATH'] = $amb['storage'];
        $cnpjCli = '11222333000181';
        $pdo->prepare("INSERT INTO tb_cliente (nome, razao_social_normalizada, cnpj, ativo, exige_pesagem) VALUES ('CLI E2E', 'CLI E2E', :c, 1, 0)")->execute(['c' => $cnpjCli]);
        $fx = talentCriarAtendimentoPronto($pdo, $dao, $idTotem, 'expedicao', 'FIN1A23', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FIN-1');
        $pdo->prepare('UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = :p, crlv_reboque_uf = :u, crlv_reboque_rntc = :r, crlv_reboque_ano = :a WHERE id_atendimento = :i')
            ->execute(['p' => 'REB1A23', 'u' => 'MG', 'r' => '87654321', 'a' => $ano, 'i' => $fx['id_atendimento']]);
        $pdo->prepare("UPDATE tb_atendimento SET veiculo_tipo_talent = 'Cavalo Mecânico', reboque_tipo_talent = 'Sider' WHERE id_atendimento = :i")->execute(['i' => $fx['id_atendimento']]);
        $envFin = ['TALENT_CHECKIN_ATIVO' => 'true'];
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fx['id_atendimento']], $envFin);
        carAfirmar('finalizar com carreta e reboque NAO aprovado -> 400 documentos pendentes e ZERO chamada ao Talent', $r['status'] === 400 && str_contains($erro($r), 'Documentos obrigatorios') && count(carTalentCapturas($mock)) === 0);
        $pdo->prepare('UPDATE tb_atendimento SET placa_reboque = NULL WHERE id_atendimento = :i')->execute(['i' => $fx['id_atendimento']]);
        $pdo->prepare("UPDATE tb_atendimento SET crlv_reboque_origem_validacao = 'MANUAL' WHERE id_atendimento = :i")->execute(['i' => $fx['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fx['id_atendimento']], $envFin);
        carAfirmar('finalizar com CRLV da carreta aprovado MAS placa_reboque vazia -> 400 documentos pendentes e ZERO chamada ao Talent', $r['status'] === 400 && str_contains($erro($r), 'Documentos obrigatorios') && count(carTalentCapturas($mock)) === 0);
        $pdo->prepare("UPDATE tb_atendimento SET placa_reboque = 'REB1A23' WHERE id_atendimento = :i")->execute(['i' => $fx['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fx['id_atendimento']], $envFin);
        $cap = carTalentCapturas($mock);
        carAfirmar('finalizar com reboque aprovado -> 200 (senha do mock) e 1 requisicao ao Talent local', $r['status'] === 200 && ($r['json']['dados']['senha'] ?? null) === 'SENHA-QA-1' && count($cap) === 1);
        carAfirmar('corpo ao Talent traz reboque {placa,uf,rntc,tipo=Sider,anoLicenciamento inteiro}', ($cap[0]['reboque'] ?? null) === ['placa' => 'REB1A23', 'uf' => 'MG', 'rntc' => '87654321', 'tipo' => 'Sider', 'anoLicenciamento' => $ano]);
        carAfirmar('corpo ao Talent traz exigePesagem=false (tb_cliente.exige_pesagem=0 via rota real) e temPernoite=false', ($cap[0]['exigePesagem'] ?? null) === false && ($cap[0]['temPernoite'] ?? null) === false);

        $fy = talentCriarAtendimentoPronto($pdo, $dao, $idTotem, 'expedicao', 'FIN2B34', '45723174000110', 'SP', true, '12345678', 'CAMINHAO', 'OC-FIN-2');
        $pdo->prepare("UPDATE tb_atendimento SET veiculo_tipo_talent = 'Truck' WHERE id_atendimento = :i")->execute(['i' => $fy['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fy['id_atendimento']], $envFin);
        $cap = carTalentCapturas($mock);
        carAfirmar('(g) sem carreta (exige_carreta=0): 200, corpo SEM reboque; cliente inexistente -> exigePesagem=true (fallback)', $r['status'] === 200 && count($cap) === 2 && !array_key_exists('reboque', $cap[1]) && ($cap[1]['exigePesagem'] ?? null) === true);
        $fz = talentCriarAtendimentoPronto($pdo, $dao, $idTotem, 'expedicao', 'FIN3C45', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FIN-3');
        $pdo->prepare('UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = :p, crlv_reboque_uf = :u, crlv_reboque_origem_validacao = :o WHERE id_atendimento = :i')->execute(['p' => 'REB3C45', 'u' => 'MG', 'o' => 'MANUAL', 'i' => $fz['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fz['id_atendimento']], $envFin + ['VEICULO_CARRETA_ATIVO' => 'false']);
        $cap = carTalentCapturas($mock);
        carAfirmar('(g) flag false com exige_carreta=1 no banco: finalizar segue o fluxo antigo (sem reboque no corpo)', $r['status'] === 200 && count($cap) === 3 && !array_key_exists('reboque', $cap[2]));

        $fq = talentCriarAtendimentoPronto($pdo, $dao, $idTotem, 'expedicao', 'FIN4D56', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-FIN-4');
        $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = NULL, veiculo_tipo_talent = 'Cavalo Mecânico', reboque_tipo_talent = 'Sider', etapa_atual = 'exp_aguarde_documentos' WHERE id_atendimento = :i")->execute(['i' => $fq['id_atendimento']]);
        $rq = carDoc($amb, 'preencher-manual', ['id_atendimento' => $fq['id_atendimento'], 'tipo' => 'crlv_reboque', 'placa' => 'cdr-2e34', 'exercicio' => $ano, 'uf' => 'GO', 'rntc' => '55512345', 'tipo_veiculo' => 'SEMIRREBOQUE']);
        $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = 'exp_confirmacao' WHERE id_atendimento = :i")->execute(['i' => $fq['id_atendimento']]);
        carAfirmar('e2e CRLV da carreta: placa preenchida SO pelo CRLV manual (cdr-2e34 -> CDR2E34 em placa_reboque)', ($dados($rq)['pode_avancar'] ?? null) === true && carRow($amb, $fq['id_atendimento'])['placa_reboque'] === 'CDR2E34');
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fq['id_atendimento']], $envFin);
        $cap = carTalentCapturas($mock);
        carAfirmar('e2e CRLV da carreta: finalizar 200 e reboque.placa no corpo ao Talent = placa do CRLV da carreta (CDR2E34), uf GO', $r['status'] === 200 && count($cap) === 4 && ($cap[3]['reboque']['placa'] ?? null) === 'CDR2E34' && ($cap[3]['reboque']['uf'] ?? null) === 'GO' && ($cap[3]['reboque']['rntc'] ?? null) === '55512345' && ($cap[3]['reboque']['tipo'] ?? null) === 'Sider');
        carAfirmar('e2e CRLV da carreta: placa do veiculo no corpo continua a do cavalo (FIN4D56)', ($cap[3]['veiculo']['placa'] ?? null) === 'FIN4D56');
    }

    // ============================================================
    hdSecao('9. placa da carreta igual a do cavalo (rejeitada) e bloqueio do manual sobre VIO aprovado');
    // ============================================================
    $msgIgual = 'A placa da carreta nao pode ser igual a placa do cavalo. Confira o CRLV da carreta';
    foreach (['igual' => 'CAV1A23', 'minuscula com hifen' => 'cav-1a23', 'com espacos' => ' CAV 1A23 '] as $nomeI => $placaI) {
        $ai = $novo('expedicao', 'exp_crlv_reboque', 'CAV1A23');
        $r = $manual($ai, ['placa' => $placaI]);
        $rowI = carRow($amb, $ai['id']);
        carAfirmar("manual: placa da carreta {$nomeI} a do cavalo -> 200 pode_avancar=false, mensagem fixa, motivo_usuario placa_reboque_igual_cavalo", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['ok'] ?? null) === false && ($dados($r)['motivo'] ?? null) === $msgIgual && ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo');
        carAfirmar("manual: {$nomeI} nao gravou placa_reboque nem crlv_reboque_*", $rowI['placa_reboque'] === null && $rowI['crlv_reboque_ano'] === null && $rowI['crlv_reboque_uf'] === null && $rowI['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO');
    }
    $ai = $novo('expedicao', 'exp_crlv_reboque', 'CAV1A23');
    $manual($ai, ['placa' => 'CAV1A23']);
    $r = $manual($ai, ['placa' => 'REB1A23']);
    carAfirmar('manual: tentar de novo com placa diferente apos a recusa -> aprovado e gravado', ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $ai['id'])['placa_reboque'] === 'REB1A23');
    $ai = $novo('recebimento', 'rec_crlv_reboque', 'REC5A55');
    $r = $manual($ai, ['placa' => 'REC5A55']);
    carAfirmar('manual recebimento: placa igual a do cavalo -> reprovada, nada gravado', ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo'] ?? null) === $msgIgual && carRow($amb, $ai['id'])['placa_reboque'] === null);

    $ai = $novo('expedicao', 'exp_crlv_reboque', 'CAV1B24');
    carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $ai['id'], 'tipo' => 'crlv_reboque'], null);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $ai['id'], 'tipo' => 'crlv_reboque'], $vio('cav-1b24', $ano));
    $rowI = carRow($amb, $ai['id']);
    carAfirmar('VIO: placa da carreta igual a do cavalo -> pode_avancar=false, motivo_usuario placa_reboque_igual_cavalo', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo');
    carAfirmar('VIO: nao aprovou nem gravou (placa_reboque NULL, origem NAO_VALIDADO, ano NULL, snapshot NULL)', $rowI['placa_reboque'] === null && $rowI['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $rowI['crlv_reboque_ano'] === null && $rowI['crlv_reboque_snapshot_placa'] === null);
    $r = carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $ai['id'], 'tipo' => 'crlv_reboque'], null);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $ai['id'], 'tipo' => 'crlv_reboque'], $vio('REB1B24', $ano));
    carAfirmar('VIO: reescanear com placa diferente -> aprovado', ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $ai['id'])['placa_reboque'] === 'REB1B24');
    $ai = $novo('expedicao', 'exp_crlv_reboque', 'CAV1C25');
    carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $ai['id'], 'tipo' => 'crlv_reboque'], null);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $ai['id'], 'tipo' => 'crlv_reboque'], $vio('CAV1C25', $ano), ['CRLV_VALIDA_EXERCICIO' => 'false']);
    carAfirmar('VIO: placa igual a do cavalo tambem barrada com CRLV_VALIDA_EXERCICIO=false', ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo' && carRow($amb, $ai['id'])['placa_reboque'] === null);

    $aV = carAtendimento($amb, 'expedicao', 'exp_crlv_reboque', 'CAV2A10', $reb + ['placa_reboque' => 'REB2A10', 'crlv_reboque_origem_validacao' => 'VIO_API_BR', 'crlv_reboque_ano' => $ano, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_rntc' => 'REB-RNTRC', 'crlv_reboque_tipo_veiculo' => 'SEMIRREBOQUE']);
    $antesV = carRow($amb, $aV['id']);
    $r = $manual($aV, ['placa' => 'ZZZ9Z99', 'uf' => 'SP']);
    carAfirmar('manual crlv_reboque sobre origem VIO aprovada -> 409 com mensagem clara', $r['status'] === 409 && str_contains($erro($r), 'validado automaticamente'));
    carAfirmar('manual recusado sobre VIO nao alterou NADA da linha', carRow($amb, $aV['id']) === $antesV);
    foreach (['VIO_VALIDADO', 'VIO_TRIAL', 'VIO_CACHE'] as $origV) {
        $pdo->prepare('UPDATE tb_atendimento SET crlv_reboque_origem_validacao = :o WHERE id_atendimento = :i')->execute(['o' => $origV, 'i' => $aV['id']]);
        $r = $manual($aV, ['placa' => 'ZZZ9Z99']);
        carAfirmar("manual crlv_reboque sobre origem {$origV} aprovada -> 409", $r['status'] === 409 && carRow($amb, $aV['id'])['placa_reboque'] === 'REB2A10');
    }
    $pdo->prepare("UPDATE tb_atendimento SET crlv_reboque_origem_validacao = 'MANUAL' WHERE id_atendimento = :i")->execute(['i' => $aV['id']]);
    $r = $manual($aV, ['placa' => 'ZZZ9Z99']);
    carAfirmar('manual sobre origem MANUAL continua permitido (repreenchimento)', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $aV['id'])['placa_reboque'] === 'ZZZ9Z99');
    $aVc = carAtendimento($amb, 'expedicao', 'exp_crlv', 'CAV2B11', $reb + ['crlv_origem_validacao' => 'VIO_API_BR', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO']);
    $antesVc = carRow($amb, $aVc['id']);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $aVc['id'], 'tipo' => 'crlv', 'placa' => 'CAV2B11', 'exercicio' => $ano, 'uf' => 'RJ', 'rntc' => '99999999', 'tipo_veiculo' => 'Truck']);
    carAfirmar('manual crlv (cavalo) sobre origem VIO aprovada -> 409 e nada alterado', $r['status'] === 409 && carRow($amb, $aVc['id']) === $antesVc);
    $aVn = carAtendimento($amb, 'expedicao', 'exp_crlv_reboque', 'CAV2C12', $reb + ['crlv_reboque_origem_validacao' => 'VIO_API_BR']);
    $r = $manual($aVn, ['placa' => 'ZZZ9Z99']);
    carAfirmar('origem VIO porem NAO aprovada (sem ano/uf/placa): manual segue permitido', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true);

    $mock2 = carIniciarTalentCaptura($amb);
    carAfirmar('mock Talent (secao 9) no ar', $mock2 !== null);
    if ($mock2 !== null) {
        $amb['talent_url'] = $mock2['url'];
        $dao = new AtendimentoDao($pdo);
        $_ENV['STORAGE_PATH'] = $amb['storage'];
        $cnpjCli = '11222333000181';
        $fw = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'DUP1A23', $cnpjCli, 'SP', true, '12345678', 'CAMINHAO', 'OC-DUP-1');
        $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = 'DUP1A23', crlv_reboque_uf = 'MG', crlv_reboque_ano = :a, crlv_reboque_origem_validacao = 'MANUAL', veiculo_tipo_talent = 'Cavalo Mecânico', reboque_tipo_talent = 'Sider' WHERE id_atendimento = :i")->execute(['a' => $ano, 'i' => $fw['id_atendimento']]);
        $envFin = ['TALENT_CHECKIN_ATIVO' => 'true'];
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fw['id_atendimento']], $envFin);
        carAfirmar('finalizar com placa_reboque == placa do cavalo -> 422 com a mensagem fixa e ZERO chamada ao Talent', $r['status'] === 422 && $erro($r) === $msgIgual && count(carTalentCapturas($mock2)) === 0);
        $pdo->prepare("UPDATE tb_atendimento SET placa_reboque = 'dup-1a23' WHERE id_atendimento = :i")->execute(['i' => $fw['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fw['id_atendimento']], $envFin);
        carAfirmar('finalizar: comparacao normalizada (minuscula/hifen) tambem -> 422 e ZERO chamada ao Talent', $r['status'] === 422 && $erro($r) === $msgIgual && count(carTalentCapturas($mock2)) === 0);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fw['id_atendimento']], $envFin + ['VEICULO_CARRETA_ATIVO' => 'false']);
        carAfirmar('(g) flag false: a defesa da carreta nao se aplica (fluxo antigo segue, 200 sem reboque)', $r['status'] === 200 && count(carTalentCapturas($mock2)) === 1 && !array_key_exists('reboque', carTalentCapturas($mock2)[0]));
        $pdo->prepare("UPDATE tb_atendimento SET placa_reboque = 'REB1A23' WHERE id_atendimento = :i")->execute(['i' => $fw['id_atendimento']]);
    }
    carPararTalent($mock2);
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_crlv_reboque');
