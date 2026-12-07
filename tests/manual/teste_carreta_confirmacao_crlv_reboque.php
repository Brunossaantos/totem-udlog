<?php

/**
 * Suite QA: revalidacao do CRLV da carreta (crlv_reboque) na confirmacao (salvar-etapa 'confirmacao'),
 * com o mesmo padrao do CRLV do cavalo (exercicio por final da placa, relogio QA_CARRETA_HOJE).
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; Talent mock local; nunca toca em udlog_totem.
 * Uso: php tests/manual/teste_carreta_confirmacao_crlv_reboque.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;

$amb = null;
$mock = null;
$mock2 = null;
try {
    $amb = carAmbiente('carreta_conf_reb');
    $hoje = static fn (string $dia, array $env = []): array => ['QA_HOJE' => $dia] + $env;
    $conf = static fn (int $anoCavalo = 2026, array $extra = []): array => $extra + ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $anoCavalo, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    $novo = static function (string $tipo, string $placaCavalo, ?string $placaReb, ?int $anoReb, array $extra = []) use ($amb): array {
        $etapa = $tipo === 'expedicao' ? 'exp_confirmacao' : 'rec_confirmacao';
        $base = $tipo === 'expedicao' ? ['ordem_coleta' => 'OC-X'] : ['cliente_nome' => 'CLIENTE QA'];
        $reb = ['exige_carreta' => 1, 'placa_reboque' => $placaReb, 'crlv_reboque_ano' => $anoReb, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'MANUAL'];

        return carAtendimento($amb, $tipo, $etapa, $placaCavalo, $extra + $reb + $base);
    };
    $conf422 = static fn (array $r, string $codigo): bool => $r['status'] === 422 && ($r['json']['codigo'] ?? null) === $codigo && ($r['json']['dados']['documento'] ?? null) === 'crlv_reboque';
    $enviar = static fn (array $a, array $dados, array $env) => carAt($amb, 'salvar-etapa', ['id_atendimento' => $a['id'], 'etapa' => 'confirmacao', 'dados' => $dados], $env);

    hdSecao('1. limites de prazo por final da placa da carreta (exercicio persistido 2025)');
    $cen = [
        ['final 0, 20/dez/2026 (prazo 31/dez) -> 200', 'REB1A20', '2026-12-20', true],
        ['final 0, 31/dez/2026 (dia do prazo) -> 200', 'REB1A20', '2026-12-31', true],
        ['final 9, 30/nov/2026 (dia do prazo) -> 200', 'REB1A29', '2026-11-30', true],
        ['final 9, 01/dez/2026 (dia seguinte) -> 422 CRLV_VENCIDO', 'REB1A29', '2026-12-01', false],
        ['final 5, 30/set/2026 (dia do prazo) -> 200', 'REB1A25', '2026-09-30', true],
        ['final 5, 01/out/2026 -> 422 CRLV_VENCIDO', 'REB1A25', '2026-10-01', false],
        ['final 1, 31/jul/2026 (dia do prazo) -> 200', 'REB1A21', '2026-07-31', true],
        ['final 1, 01/ago/2026 -> 422 CRLV_VENCIDO', 'REB1A21', '2026-08-01', false],
    ];
    foreach (['expedicao', 'recebimento'] as $tipo) {
        foreach ($cen as [$nome, $placaReb, $dia, $ok]) {
            $a = $novo($tipo, 'CNF1A30', $placaReb, 2025);
            $antes = carRow($amb, $a['id']);
            $r = $enviar($a, $conf(), $hoje($dia));
            if ($ok) {
                carAfirmar("{$tipo}: {$nome}", $r['status'] === 200);
            } else {
                carAfirmar("{$tipo}: {$nome} (exercicio_informado 2025, exercicio_atual 2026, nada gravado)", $conf422($r, 'CRLV_VENCIDO') && ($r['json']['dados']['exercicio_informado'] ?? null) === 2025 && ($r['json']['dados']['exercicio_atual'] ?? null) === 2026 && carRow($amb, $a['id']) === $antes);
            }
        }
    }

    hdSecao('2. ano-1 (jan), ano-2, futuro e mensagem');
    $a = $novo('expedicao', 'CNF1A30', 'REB1A29', 2025);
    $r = $enviar($a, $conf(), $hoje('2026-01-02'));
    carAfirmar('ano-1: 2025 final 9 em 02/jan/2026 -> 200', $r['status'] === 200);
    $a = $novo('expedicao', 'CNF1A30', 'REB1A20', 2024);
    $r = $enviar($a, $conf(), $hoje('2026-01-02'));
    carAfirmar('ano-2 (2024) em jan/2026 -> 422 CRLV_VENCIDO', $conf422($r, 'CRLV_VENCIDO'));
    carAfirmar('mensagem identifica CRLV da carreta vencido', str_starts_with((string) ($r['json']['erro'] ?? ''), 'CRLV da carreta vencido: o exercicio 2024'));
    $a = $novo('expedicao', 'CNF1A30', 'REB1A20', 2027);
    $antes = carRow($amb, $a['id']);
    $r = $enviar($a, $conf(), $hoje('2026-12-20'));
    carAfirmar('exercicio futuro (2027) -> 422 CRLV_EXERCICIO_FUTURO, nada gravado', $conf422($r, 'CRLV_EXERCICIO_FUTURO') && carRow($amb, $a['id']) === $antes);
    carAfirmar('mensagem do futuro identifica a carreta', str_starts_with((string) ($r['json']['erro'] ?? ''), 'CRLV da carreta: o exercicio 2027'));

    hdSecao('3. CRLV_VALIDA_EXERCICIO=false (mesmo comportamento do cavalo)');
    $a = $novo('expedicao', 'CNF1A30', 'REB1A29', 2020);
    $r = $enviar($a, $conf(), $hoje('2026-12-20', ['CRLV_VALIDA_EXERCICIO' => 'false']));
    carAfirmar('flag false: exercicio 2020 aceito -> 200', $r['status'] === 200);
    $a = $novo('expedicao', 'CNF1A30', 'REB1A29', 2027);
    $r = $enviar($a, $conf(), $hoje('2026-12-20', ['CRLV_VALIDA_EXERCICIO' => 'false']));
    carAfirmar('flag false: futuro continua 422 CRLV_EXERCICIO_FUTURO', $conf422($r, 'CRLV_EXERCICIO_FUTURO'));

    hdSecao('4. ano vem do banco, nunca do cliente');
    $a = $novo('expedicao', 'CNF1A30', 'REB1A29', 2025);
    $r = $enviar($a, $conf(2026, ['crlv_reboque_ano' => 2026, 'reboque_ano' => 2026, 'placa_reboque' => 'REB1A20']), $hoje('2026-12-20'));
    carAfirmar('corpo com crlv_reboque_ano/reboque_ano/placa_reboque forjados e ignorado: 422 CRLV_VENCIDO pelo valor persistido', $conf422($r, 'CRLV_VENCIDO'));

    hdSecao('5. placa da carreta equivalente a do cavalo, e CRLV da carreta nao aprovado');
    $msgIgual = 'A placa da carreta nao pode ser igual a placa do cavalo. Confira o CRLV da carreta';
    foreach ([['mesma placa', 'CNF1A30', 'CNF1A30'], ['antiga x Mercosul', 'ABC1234', 'ABC1C34'], ['Mercosul x antiga', 'ABC1C34', 'ABC1234']] as [$nome, $pc, $pr]) {
        $a = $novo('expedicao', $pc, $pr, 2026);
        $antes = carRow($amb, $a['id']);
        $r = $enviar($a, $conf(), $hoje('2026-12-20'));
        carAfirmar("placa igual ({$nome}) -> 422 com a mensagem existente, nada gravado", $r['status'] === 422 && ($r['json']['erro'] ?? null) === $msgIgual && carRow($amb, $a['id']) === $antes);
    }
    $a = $novo('expedicao', 'CNF1A30', 'REB1A29', 2026, ['crlv_reboque_origem_validacao' => 'NAO_VALIDADO']);
    $antes = carRow($amb, $a['id']);
    $r = $enviar($a, $conf(), $hoje('2026-12-20'));
    carAfirmar('crlv_reboque NAO_VALIDADO -> 400 Documentos obrigatorios pendentes/invalidos, nada gravado', $r['status'] === 400 && ($r['json']['erro'] ?? null) === 'Documentos obrigatorios pendentes/invalidos' && carRow($amb, $a['id']) === $antes);
    $a = $novo('expedicao', 'CNF1A30', '', 2026);
    $r = $enviar($a, $conf(), $hoje('2026-12-20'));
    carAfirmar('placa_reboque vazia -> 400 Documentos obrigatorios pendentes/invalidos', $r['status'] === 400 && ($r['json']['erro'] ?? null) === 'Documentos obrigatorios pendentes/invalidos');
    $a = $novo('expedicao', 'CNF1A30', 'REB1A29', 2026, ['crlv_reboque_uf' => null]);
    $r = $enviar($a, $conf(), $hoje('2026-12-20'));
    carAfirmar('crlv_reboque sem UF (nao aprovado) -> 400', $r['status'] === 400);

    hdSecao('6. Sim->Nao e flag da carreta desligada: sem revalidar');
    foreach ([['exige_carreta 0 com reboque vencido residual', ['exige_carreta' => 0]], ['exige_carreta NULL com reboque vencido residual', ['exige_carreta' => null]], ['exige_carreta 0, placa igual e NAO_VALIDADO residuais', ['exige_carreta' => 0, 'placa_reboque' => 'CNF1A30', 'crlv_reboque_origem_validacao' => 'NAO_VALIDADO']]] as [$nome, $extra]) {
        $a = $novo('expedicao', 'CNF1A30', 'REB1A29', 2020, $extra);
        $r = $enviar($a, $conf(), $hoje('2026-12-20'));
        carAfirmar("{$nome} -> 200", $r['status'] === 200);
    }
    $a = $novo('expedicao', 'CNF1A30', 'REB1A29', 2020);
    $r = $enviar($a, $conf(), $hoje('2026-12-20', ['VEICULO_CARRETA_ATIVO' => 'false']));
    carAfirmar('VEICULO_CARRETA_ATIVO=false, exige_carreta=1 e reboque vencido -> 200 (comportamento atual)', $r['status'] === 200);
    $a = $novo('expedicao', 'CNF1A30', 'CNF1A30', 2020, ['crlv_reboque_origem_validacao' => 'NAO_VALIDADO']);
    $r = $enviar($a, $conf(), $hoje('2026-12-20', ['VEICULO_CARRETA_ATIVO' => 'false']));
    carAfirmar('flag carreta off: placa igual e NAO_VALIDADO tambem nao bloqueiam -> 200', $r['status'] === 200);

    hdSecao('7. CRLV do cavalo inalterado');
    $a = $novo('expedicao', 'CNF1A39', 'REB1A20', 2026);
    $r = $enviar($a, $conf(2025), $hoje('2026-12-20'));
    carAfirmar('cavalo final 9, crlv_ano 2025 do corpo, 20/dez -> 422 CRLV_VENCIDO sem marca de carreta', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO' && !isset($r['json']['dados']['documento']) && str_starts_with((string) ($r['json']['erro'] ?? ''), 'CRLV vencido: o exercicio 2025'));
    $r = $enviar($a, $conf(2027), $hoje('2026-12-20'));
    carAfirmar('cavalo exercicio futuro -> 422 CRLV_EXERCICIO_FUTURO sem marca de carreta', ($r['json']['codigo'] ?? null) === 'CRLV_EXERCICIO_FUTURO' && !isset($r['json']['dados']['documento']));
    $a = $novo('expedicao', 'CNF1A30', 'REB1A20', 2026);
    $r = $enviar($a, $conf(2026), $hoje('2026-12-20'));
    carAfirmar('cavalo e carreta validos -> 200', $r['status'] === 200);
    hdSecao('8. sequencia completa: confirmacao -> 422 -> Corrigir (manual) -> volta a confirmacao -> 200 -> finalizar');
    $pdo = $amb['pdo'];
    $mock2 = carIniciarTalentCaptura($amb);
    carAfirmar('mock Talent no ar', $mock2 !== null);
    if ($mock2 !== null) {
        $amb['talent_url'] = $mock2['url'];
        $dao = new AtendimentoDao($pdo);
        $_ENV['STORAGE_PATH'] = $amb['storage'];
        $dia = ['QA_HOJE' => '2026-12-20', 'TALENT_CHECKIN_ATIVO' => 'true'];
        $manual = static fn (int $id, int $ano, array $env = [], string $placa = 'SEQ1A29') => carDoc($amb, 'preencher-manual', ['id_atendimento' => $id, 'tipo' => 'crlv_reboque', 'placa' => $placa, 'exercicio' => $ano, 'uf' => 'MG', 'rntc' => '', 'tipo_veiculo' => 'Sider'] + [], $env);
        $erro = static fn (array $r): string => (string) ($r['json']['erro'] ?? '');
        foreach (['expedicao' => 'exp', 'recebimento' => 'rec'] as $tipo => $pref) {
            $etapa = $pref . '_confirmacao';
            $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, 'SEQ1A30', '11222333000181', 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-SEQ-1' : null);
            $id = (int) $f['id_atendimento'];
            $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = 'SEQ1A29', crlv_reboque_uf = 'MG', crlv_reboque_ano = 2025, crlv_reboque_origem_validacao = 'MANUAL', veiculo_tipo_talent = 'Cavalo Mecânico', reboque_tipo_talent = 'Sider' WHERE id_atendimento = :i")->execute(['i' => $id]);
            $at = ['id' => $id];
            if ($tipo === 'recebimento') {
                talentInserirNotaComNumero(new AtendimentoNotaDao($pdo), $id, 1, '12345');
            }

            $r = $enviar($at, $conf(), $dia);
            carAfirmar("{$tipo}: confirmacao com carreta vencida -> 422 CRLV_VENCIDO (documento crlv_reboque)", $conf422($r, 'CRLV_VENCIDO'));
            carAfirmar("{$tipo}: etapa segue {$etapa}", carRow($amb, $id)['etapa_atual'] === $etapa);

            $r = $manual($id, 2025, $dia);
            carAfirmar("{$tipo}: preencher-manual crlv_reboque na confirmacao com ano ainda vencido -> 200 pode_avancar=false (crlv_vencido)", $r['status'] === 200 && ($r['json']['dados']['pode_avancar'] ?? null) === false && ($r['json']['dados']['motivo_usuario'] ?? null) === 'crlv_vencido');
            carAfirmar("{$tipo}: ano vencido nao gravado e etapa intacta", (int) carRow($amb, $id)['crlv_reboque_ano'] === 2025 && carRow($amb, $id)['etapa_atual'] === $etapa);

            $r = $manual($id, 2026, $dia);
            carAfirmar("{$tipo}: preencher-manual com o ano certo (2026) -> pode_avancar=true", $r['status'] === 200 && ($r['json']['dados']['pode_avancar'] ?? null) === true);
            $row = carRow($amb, $id);
            carAfirmar("{$tipo}: ano 2026 gravado, etapa continua {$etapa}", (int) $row['crlv_reboque_ano'] === 2026 && $row['etapa_atual'] === $etapa && $row['status'] === 'em_andamento');

            $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $id], $dia);
            carAfirmar("{$tipo}: avancar-etapa-documentos volta a CONFIRMACAO (nao a impressao) com dados atualizados", $r['status'] === 200 && ($r['json']['dados']['etapa'] ?? null) === $etapa && ($r['json']['dados']['proxima_tela'] ?? null) === $pref . '_confirma' && (string) ($r['json']['dados']['dados_confirmacao']['reboque_ano'] ?? '') === '2026');
            carAfirmar("{$tipo}: etapa no banco continua {$etapa}", carRow($amb, $id)['etapa_atual'] === $etapa);

            $r = $enviar($at, $conf(), $dia);
            carAfirmar("{$tipo}: confirmacao reenviada -> 200", $r['status'] === 200);

            $r = carAt($amb, 'finalizar', ['id_atendimento' => $id], $dia);
            carAfirmar("{$tipo}: finalizar -> 200 " . substr((string) $r['corpo'], 0, 160), $r['status'] === 200);
            carAfirmar("{$tipo}: Talent recebeu 1 check-in com reboque", count(carTalentCapturas($mock2)) === ($tipo === 'expedicao' ? 1 : 2) && is_array(carTalentCapturas($mock2)[count(carTalentCapturas($mock2)) - 1]['reboque'] ?? null));

            $antesC = carRow($amb, $id);
            $r = $manual($id, 2026, $dia);
            carAfirmar("{$tipo}: atendimento concluido e imutavel (preencher-manual crlv_reboque -> 400/409, nada alterado)", in_array($r['status'], [400, 409], true) && carRow($amb, $id) === $antesC);

            $g = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, 'SEQ2A30', '11222333000181', 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-SEQ-2' : null);
            $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = 'SEQ2A29', crlv_reboque_uf = 'MG', crlv_reboque_ano = 2026, crlv_reboque_origem_validacao = 'VIO_API_BR' WHERE id_atendimento = :i")->execute(['i' => $g['id_atendimento']]);
            $antesG = carRow($amb, (int) $g['id_atendimento']);
            $r = $manual((int) $g['id_atendimento'], 2026, $dia, 'SEQ2A29');
            carAfirmar("{$tipo}: CRLV da carreta aprovado por VIO nao e sobrescrito na confirmacao (409, nada alterado)", $r['status'] === 409 && carRow($amb, (int) $g['id_atendimento']) === $antesG);

            $h = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, 'SEQ3A30', '11222333000181', 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-SEQ-3' : null);
            $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 0, etapa_atual = :e WHERE id_atendimento = :i")->execute(['i' => $h['id_atendimento'], 'e' => $etapa]);
            $antesH = carRow($amb, (int) $h['id_atendimento']);
            $r = $manual((int) $h['id_atendimento'], 2026, $dia);
            carAfirmar("{$tipo}: exige_carreta=0 -> preencher-manual crlv_reboque segue recusado (400), nada alterado", $r['status'] === 400 && carRow($amb, (int) $h['id_atendimento']) === $antesH);
            $r = $manual((int) $g['id_atendimento'], 2026, ['VEICULO_CARRETA_ATIVO' => 'false'] + $dia, 'SEQ2A29');
            carAfirmar("{$tipo}: flag da carreta off -> recusado (400)", $r['status'] === 400);
        }

        $o = carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'IDR1A30', ['ordem_coleta' => 'OC-X', 'exige_carreta' => 1, 'placa_reboque' => 'IDR1A29', 'crlv_reboque_ano' => 2025, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'MANUAL']);
        $antesO = carRow($amb, $o['id']);
        $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $o['id'], 'tipo' => 'crlv_reboque', 'placa' => 'IDR1A29', 'exercicio' => 2026, 'uf' => 'MG'], $dia, 'token-de-outro-totem-invalido');
        carAfirmar('IDOR/token: token invalido -> 401 e nada alterado', in_array($r['status'], [401, 403], true) && carRow($amb, $o['id']) === $antesO);

        $x = carAtendimento($amb, 'expedicao', 'exp_cnh', 'ETP1A30', ['ordem_coleta' => 'OC-X', 'exige_carreta' => 1]);
        $r = $manual($x['id'], 2026, $dia);
        carAfirmar('etapa fora da lista (exp_cnh) segue recusada (400 etapa nao esperada)', $r['status'] === 400);
        $y = carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'ETP2A30', ['ordem_coleta' => 'OC-X', 'exige_carreta' => 1, 'placa_reboque' => 'ETP2A29', 'crlv_reboque_ano' => 2025, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'MANUAL']);
        $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $y['id'], 'tipo' => 'crlv', 'placa' => 'ETP2A30', 'exercicio' => 2026, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'CAMINHAO'], $dia);
        carAfirmar('cavalo: preencher-manual crlv na confirmacao continua recusado (400, comportamento inalterado)', $r['status'] === 400);
        $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $y['id'], 'tipo' => 'cnh', 'nome' => 'JOAO DA SILVA', 'cpf' => '11144477735', 'validade' => '2035-12-31'], $dia);
        carAfirmar('CNH: preencher-manual na confirmacao continua recusado (400)', $r['status'] === 400);
        $antesY = carRow($amb, $y['id']);
        $r = carDoc($amb, 'iniciar-processamento', ['id_atendimento' => $y['id'], 'tipo' => 'crlv_reboque', 'imagem_qr_base64' => 'AAAA'], $dia);
        carAfirmar('QR (iniciar-processamento) crlv_reboque na confirmacao: etapa aceita para o reescaneio; imagem invalida -> 400 e nada alterado', $r['status'] === 400 && $erro($r) === 'Imagem do QR invalida' && carRow($amb, $y['id']) === $antesY);

        hdSecao('9. preencher-manual crlv_reboque bloqueado quando o envio ao Talent ja foi iniciado (guarda sob lock + CAS no UPDATE)');
        $msgTalent = 'Envio ao Talent ja iniciado; nao e possivel alterar o CRLV da carreta';
        $rebExtra = ['ordem_coleta' => 'OC-X', 'cliente_nome' => 'CLIENTE QA', 'exige_carreta' => 1, 'placa_reboque' => 'TLT1A29', 'crlv_reboque_ano' => 2025, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'MANUAL'];
        foreach (['expedicao' => 'exp_confirmacao', 'recebimento' => 'rec_confirmacao'] as $tipo => $etapa) {
            foreach (['ENVIANDO', 'ENVIO_INDETERMINADO', 'ERRO_REPROCESSAVEL', 'ENVIADO'] as $st) {
                $t = carAtendimento($amb, $tipo, $etapa, 'TLT1A30', $rebExtra + ['talent_checkin_status' => $st]);
                $antesT = carRow($amb, $t['id']);
                $r = $manual($t['id'], 2026, $dia, 'TLT1A29');
                carAfirmar("{$tipo}/{$st}: preencher-manual crlv_reboque -> 409 com mensagem fixa", $r['status'] === 409 && $erro($r) === $msgTalent);
                carAfirmar("{$tipo}/{$st}: nada gravado na linha", carRow($amb, $t['id']) === $antesT);
                $dao9 = new AtendimentoDao($pdo);
                carAfirmar("{$tipo}/{$st}: CAS do DAO -> false e nada alterado", $dao9->atualizarValidacaoCrlvManual($t['id'], 'TLT1A29', 2026, 'MG', '', '', 'crlv_reboque') === false && carRow($amb, $t['id']) === $antesT);
            }
            $t = carAtendimento($amb, $tipo, $etapa, 'TLT2A30', ['talent_checkin_status' => 'NAO_ENVIADO'] + $rebExtra);
            $r = $manual($t['id'], 2026, $dia, 'TLT1A29');
            carAfirmar("{$tipo}/NAO_ENVIADO: preencher-manual segue permitido -> 200 pode_avancar=true", $r['status'] === 200 && ($r['json']['dados']['pode_avancar'] ?? null) === true && (int) carRow($amb, $t['id'])['crlv_reboque_ano'] === 2026);

            $t = carAtendimento($amb, $tipo, $etapa, 'TLT3A30', $rebExtra);
            $r = $manual($t['id'], 2026, $dia, 'TLT1A29');
            carAfirmar("{$tipo}/status padrao do banco (NAO_ENVIADO): permitido -> 200", $r['status'] === 200 && (int) carRow($amb, $t['id'])['crlv_reboque_ano'] === 2026);

            $t = carAtendimento($amb, $tipo, $etapa, 'TLT4A30', $rebExtra);
            $antesR = carRow($amb, $t['id']);
            $pdo->prepare("UPDATE tb_atendimento SET talent_checkin_status = 'ENVIANDO' WHERE id_atendimento = :i")->execute(['i' => $t['id']]);
            $okCas = $dao9->atualizarValidacaoCrlvManual($t['id'], 'TLT1A29', 2026, 'MG', '', '', 'crlv_reboque');
            $linhaR = carRow($amb, $t['id']);
            carAfirmar("{$tipo}: corrida (status muda para ENVIANDO depois da leitura) -> CAS recusa e linha so difere no status do Talent", $okCas === false && (int) $linhaR['crlv_reboque_ano'] === 2025 && $linhaR['placa_reboque'] === $antesR['placa_reboque']);
        }

        $t = carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'TLT5A30', ['ordem_coleta' => 'OC-X', 'talent_checkin_status' => 'ENVIANDO', 'crlv_origem_validacao' => 'MANUAL', 'crlv_ano' => 2025, 'crlv_uf' => 'SP']);
        $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $t['id'], 'tipo' => 'crlv', 'placa' => 'TLT5A30', 'exercicio' => 2026, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'CAMINHAO'], $dia);
        carAfirmar('cavalo com ENVIANDO: resposta inalterada (400 por etapa, sem a mensagem do Talent)', $r['status'] === 400 && $erro($r) !== $msgTalent);
    }
} finally {
    carPararTalent($mock2);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_confirmacao_crlv_reboque');
