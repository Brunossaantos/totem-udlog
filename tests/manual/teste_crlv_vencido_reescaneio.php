<?php

/**
 * Suite QA: reescaneio do CRLV vencido a partir da CONFIRMACAO (cavalo e carreta, Expedicao e Recebimento).
 * Sequencia: confirmacao -> 422 CRLV_VENCIDO -> iniciar-processamento/status-processamento (VIO FALSO)
 * -> aprovado -> avancar-etapa-documentos volta a CONFIRMACAO -> salvar-etapa 200 -> finalizar 200.
 * Guardas: IDOR/token, talent_checkin_status != NAO_ENVIADO (409), concluido imutavel, exige_carreta/flag,
 * CNH fora da lista, imagem invalida nao altera, CAS do DAO, documento aprovado e valido nao e reaberto.
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; VIO FALSO por factory (nunca rede);
 * Talent = php -S local; prepend fail-closed. Nunca toca em udlog_totem.
 * Uso: php tests/manual/teste_crlv_vencido_reescaneio.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('crlv_venc_reesc');
    $pdo = $amb['pdo'];
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock Talent no ar', $mock !== null);
    if ($mock === null) {
        throw new \RuntimeException('mock Talent indisponivel');
    }
    $amb['talent_url'] = $mock['url'];
    $dao = new AtendimentoDao($pdo);
    $_ENV['STORAGE_PATH'] = $amb['storage'];

    $dia = ['QA_HOJE' => '2026-12-20', 'TALENT_CHECKIN_ATIVO' => 'true'];
    $conf = static fn (int $ano): array => ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    $vio = static fn (string $placa, int $ex): array => [
        'ok' => true, 'estado_leitura' => 'completed', 'qr_type' => 'vio',
        'dados_leitura' => ['Placa' => $placa, 'Exercício' => $ex, 'UF' => 'MG', 'RNTRC' => 'RNTRC-NOVO', 'Tipo' => 'SEMIRREBOQUE', 'Renavam' => 'RN123'],
        'comparacao' => ['status' => 'pending', 'summary' => ['reliable' => false, 'mismatched' => 99]],
    ];
    $dados = static fn (array $r): array => is_array($r['json']['dados'] ?? null) ? $r['json']['dados'] : [];
    $enviar = static fn (int $id, array $d, array $env) => carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $d], $env);
    $iniciar = static fn (int $id, string $doc, array $env = []) => carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $id, 'tipo' => $doc], null, $env);
    $status = static fn (int $id, string $doc, ?array $res, array $env = []) => carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $id, 'tipo' => $doc], $res, $env);
    $criar = static function (string $tipo, string $placa, string $sufixo, array $extra) use ($pdo, $dao, $amb): int {
        $f = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], $tipo, $placa, '11222333000181', 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-' . $sufixo : null);
        $id = (int) $f['id_atendimento'];
        $sets = [];
        $bind = ['i' => $id];
        foreach ($extra as $col => $val) {
            $sets[] = "`{$col}` = :{$col}";
            $bind[$col] = $val;
        }
        $pdo->prepare('UPDATE tb_atendimento SET ' . implode(', ', $sets) . ' WHERE id_atendimento = :i')->execute($bind);
        if ($tipo === 'recebimento') {
            talentInserirNotaComNumero(new AtendimentoNotaDao($pdo), $id, 1, '12345');
        }

        return $id;
    };
    $reb = ['exige_carreta' => 1, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'MANUAL', 'veiculo_tipo_talent' => 'Cavalo Mecânico', 'reboque_tipo_talent' => 'Sider'];

    foreach (['expedicao' => 'exp', 'recebimento' => 'rec'] as $tipo => $pref) {
        $etapa = $pref . '_confirmacao';

        hdSecao("1. {$tipo}: carreta vencida -> 422 -> reescaneio QR -> volta a confirmacao -> 200 -> finalizar");
        $id = $criar($tipo, 'SQA1A30', "{$pref}1", $reb + ['placa_reboque' => 'SQA1A39', 'crlv_reboque_ano' => 2025, 'crlv_reboque_origem_validacao' => 'VIO_API_BR']);
        $r = $enviar($id, $conf(2026), $dia);
        carAfirmar("{$tipo}/carreta: confirmacao -> 422 CRLV_VENCIDO documento crlv_reboque", $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO' && ($r['json']['dados']['documento'] ?? null) === 'crlv_reboque');
        $r = $iniciar($id, 'crlv_reboque', $dia);
        $row = carRow($amb, $id);
        carAfirmar("{$tipo}/carreta: iniciar-processamento na confirmacao -> 200 e envia a leitura", $r['status'] === 200 && $row['crlv_reboque_status_processamento'] === 'PROCESSANDO_LEITURA' && $row['crlv_reboque_vio_api_id'] === 'qa-vio-carreta');
        carAfirmar("{$tipo}/carreta: documento vencido foi reaberto (origem NAO_VALIDADO, ano/uf NULL) e etapa intacta", $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_reboque_ano'] === null && $row['crlv_reboque_uf'] === null && $row['etapa_atual'] === $etapa && $row['status'] === 'em_andamento' && $row['talent_checkin_status'] === 'NAO_ENVIADO');
        carAfirmar("{$tipo}/carreta: CRLV do cavalo e CNH intactos", (int) $row['crlv_ano'] === 2025 && $row['crlv_origem_validacao'] === 'MANUAL' && $row['cnh_origem_validacao'] === 'MANUAL');
        $r = $status($id, 'crlv_reboque', $vio('SQA1A39', 2026), $dia);
        $row = carRow($amb, $id);
        carAfirmar("{$tipo}/carreta: status-processamento aprova (VIO_API_BR, ano 2026) na confirmacao", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && $row['crlv_reboque_origem_validacao'] === 'VIO_API_BR' && (int) $row['crlv_reboque_ano'] === 2026 && $row['etapa_atual'] === $etapa);
        $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $id], $dia);
        carAfirmar("{$tipo}/carreta: avancar-etapa-documentos volta a CONFIRMACAO com o ano novo", $r['status'] === 200 && ($dados($r)['etapa'] ?? null) === $etapa && ($dados($r)['proxima_tela'] ?? null) === $pref . '_confirma' && (string) ($dados($r)['dados_confirmacao']['reboque_ano'] ?? '') === '2026' && carRow($amb, $id)['etapa_atual'] === $etapa);
        $r = $enviar($id, $conf(2026), $dia);
        carAfirmar("{$tipo}/carreta: salvar-etapa confirmacao -> 200", $r['status'] === 200);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $id], $dia);
        carAfirmar("{$tipo}/carreta: finalizar -> 200 " . substr((string) $r['corpo'], 0, 140), $r['status'] === 200);
        $antes = carRow($amb, $id);
        $r = $iniciar($id, 'crlv_reboque', $dia);
        carAfirmar("{$tipo}/carreta: concluido imutavel (iniciar-processamento 400, nada alterado)", $r['status'] === 400 && carRow($amb, $id) === $antes);

        hdSecao("2. {$tipo}: cavalo vencido -> 422 -> reescaneio QR -> volta a confirmacao -> 200 -> finalizar");
        $id = $criar($tipo, 'SQA2A39', "{$pref}2", ['crlv_ano' => 2025, 'crlv_uf' => 'SP', 'crlv_origem_validacao' => 'VIO_API_BR', 'veiculo_tipo_talent' => 'Cavalo Mecânico']);
        $r = $enviar($id, $conf(2025), $dia);
        carAfirmar("{$tipo}/cavalo: confirmacao com ano vencido -> 422 CRLV_VENCIDO sem marca de carreta", $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO' && !isset($r['json']['dados']['documento']));
        $r = $iniciar($id, 'crlv', $dia);
        $row = carRow($amb, $id);
        carAfirmar("{$tipo}/cavalo: iniciar-processamento na confirmacao reabre e envia a leitura", $r['status'] === 200 && $row['crlv_status_processamento'] === 'PROCESSANDO_LEITURA' && $row['crlv_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_ano'] === null && $row['etapa_atual'] === $etapa);
        $r = $status($id, 'crlv', $vio('SQA2A39', 2026), $dia);
        $row = carRow($amb, $id);
        carAfirmar("{$tipo}/cavalo: aprovado com a placa digitada e exercicio 2026", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && $row['crlv_origem_validacao'] === 'VIO_API_BR' && (int) $row['crlv_ano'] === 2026 && $row['placa'] === 'SQA2A39');
        $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $id], $dia);
        carAfirmar("{$tipo}/cavalo: avancar-etapa-documentos volta a CONFIRMACAO com crlv_ano 2026", $r['status'] === 200 && ($dados($r)['etapa'] ?? null) === $etapa && ($dados($r)['proxima_tela'] ?? null) === $pref . '_confirma' && (string) ($dados($r)['dados_confirmacao']['crlv_ano'] ?? '') === '2026');
        $r = $enviar($id, $conf(2026), $dia);
        carAfirmar("{$tipo}/cavalo: salvar-etapa confirmacao -> 200", $r['status'] === 200);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $id], $dia);
        carAfirmar("{$tipo}/cavalo: finalizar -> 200", $r['status'] === 200);

        hdSecao("3. {$tipo}: reescaneio reprovado nao quebra o fluxo e permite nova tentativa");
        $id = $criar($tipo, 'SQA3A39', "{$pref}3", $reb + ['placa_reboque' => 'SQA3A29', 'crlv_reboque_ano' => 2025]);
        $iniciar($id, 'crlv_reboque', $dia);
        $r = $status($id, 'crlv_reboque', $vio('SQA3A29', 2025), $dia);
        carAfirmar("{$tipo}/carreta: leitura ainda vencida -> pode_avancar=false motivo_usuario crlv_vencido", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');
        $row = carRow($amb, $id);
        carAfirmar("{$tipo}/carreta: nada aprovado e etapa intacta", $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_reboque_ano'] === null && $row['etapa_atual'] === $etapa);
        $r = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $id], $dia);
        carAfirmar("{$tipo}/carreta: avancar recusa enquanto o CRLV da carreta nao estiver aprovado (400)", $r['status'] === 400);
        $r = $iniciar($id, 'crlv_reboque', $dia);
        carAfirmar("{$tipo}/carreta: segunda tentativa permitida (CONCLUIDO sem validar volta a ENVIANDO/PROCESSANDO)", $r['status'] === 200 && carRow($amb, $id)['crlv_reboque_status_processamento'] === 'PROCESSANDO_LEITURA');
        $r = $status($id, 'crlv_reboque', $vio('SQA3A39', 2026), $dia);
        carAfirmar("{$tipo}/carreta: placa igual a do cavalo -> placa_reboque_igual_cavalo (regra existente)", ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo');
        $iniciar($id, 'crlv_reboque', $dia);
        $r = $status($id, 'crlv_reboque', $vio('SQA3A29', 2026), $dia);
        carAfirmar("{$tipo}/carreta: terceira tentativa aprovada", ($dados($r)['pode_avancar'] ?? null) === true && (int) carRow($amb, $id)['crlv_reboque_ano'] === 2026);

        $idP = $criar($tipo, 'SQA3B39', "{$pref}3b", ['crlv_ano' => 2025, 'crlv_origem_validacao' => 'VIO_API_BR']);
        $iniciar($idP, 'crlv', $dia);
        $r = $status($idP, 'crlv', $vio('XXX9X99', 2026), $dia);
        carAfirmar("{$tipo}/cavalo: placa do CRLV diferente da digitada -> placa_divergente (regra existente)", ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'placa_divergente');

        hdSecao("4. {$tipo}: guardas");
        foreach (['ENVIANDO', 'ENVIO_INDETERMINADO', 'ERRO_REPROCESSAVEL', 'ENVIADO'] as $st) {
            foreach (['crlv_reboque' => $reb + ['placa_reboque' => 'SQA4A29', 'crlv_reboque_ano' => 2025], 'crlv' => ['crlv_ano' => 2025, 'crlv_origem_validacao' => 'VIO_API_BR']] as $doc => $ex) {
                $g = $criar($tipo, 'SQA4A39', "{$pref}4{$st}{$doc}", $ex + ['talent_checkin_status' => $st]);
                $antes = carRow($amb, $g);
                $r = $iniciar($g, $doc, $dia);
                carAfirmar("{$tipo}/{$doc}/{$st}: iniciar-processamento -> 409 e nada alterado", $r['status'] === 409 && carRow($amb, $g) === $antes);
                $g2 = $dao->reabrirCrlvVencidoParaReescaneio($g, $doc, 2025, $etapa);
                carAfirmar("{$tipo}/{$doc}/{$st}: CAS do DAO recusa (false) e nada alterado", $g2 === false && carRow($amb, $g) === $antes);
            }
        }

        $g = $criar($tipo, 'SQA5A39', "{$pref}5", $reb + ['placa_reboque' => 'SQA5A29', 'crlv_reboque_ano' => 2026, 'crlv_reboque_origem_validacao' => 'VIO_API_BR', 'crlv_ano' => 2026, 'crlv_origem_validacao' => 'VIO_API_BR']);
        $antes = carRow($amb, $g);
        foreach (['crlv', 'crlv_reboque'] as $doc) {
            $r = $iniciar($g, $doc, $dia);
            carAfirmar("{$tipo}/{$doc}: documento aprovado e VALIDO nao e reaberto (200 idempotente, nada alterado)", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $g) === $antes);
        }
        $g = $criar($tipo, 'SQA6A39', "{$pref}6", ['crlv_ano' => 2025, 'crlv_origem_validacao' => 'VIO_API_BR']);
        $antes = carRow($amb, $g);
        $r = $iniciar($g, 'crlv', $dia + ['CRLV_VALIDA_EXERCICIO' => 'false']);
        carAfirmar("{$tipo}/crlv: CRLV_VALIDA_EXERCICIO=false -> exercicio antigo nao e vencido, nao reabre (nada alterado)", $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === true && carRow($amb, $g) === $antes);

        $g = $criar($tipo, 'SQA7A39', "{$pref}7", $reb + ['placa_reboque' => 'SQA7A29', 'crlv_reboque_ano' => 2025]);
        $antes = carRow($amb, $g);
        $r = carDoc($amb, 'iniciar-processamento', ['id_atendimento' => $g, 'tipo' => 'crlv_reboque', 'imagem_qr_base64' => 'AAAA'], $dia);
        carAfirmar("{$tipo}: imagem invalida -> 400 e o documento NAO e reaberto (nada alterado)", $r['status'] === 400 && carRow($amb, $g) === $antes);
        $r = carDoc($amb, 'iniciar-processamento', ['id_atendimento' => $g, 'tipo' => 'crlv_reboque', 'imagem_qr_base64' => 'AAAA'], $dia, $amb['outro_token']);
        carAfirmar("{$tipo}: IDOR (token de outro totem) -> 404 e nada alterado", in_array($r['status'], [401, 403, 404], true) && carRow($amb, $g) === $antes);
        $r = carDoc($amb, 'status-processamento', ['id_atendimento' => $g, 'tipo' => 'crlv_reboque'], $dia, $amb['outro_token']);
        carAfirmar("{$tipo}: IDOR no status-processamento -> 404", in_array($r['status'], [401, 403, 404], true));
        $r = carDoc($amb, 'iniciar-processamento', ['id_atendimento' => $g, 'tipo' => 'cnh', 'imagem_qr_base64' => 'AAAA'], $dia);
        carAfirmar("{$tipo}: CNH fora da lista na confirmacao -> 400", $r['status'] === 400 && carRow($amb, $g) === $antes);
        $r = $status($g, 'cnh', null, $dia);
        carAfirmar("{$tipo}: status-processamento da CNH na confirmacao -> 400", $r['status'] === 400);
        $r = $status($g, 'crlv', null, $dia);
        carAfirmar("{$tipo}: status-processamento do crlv na confirmacao -> 200", $r['status'] === 200);

        $g = $criar($tipo, 'SQA8A39', "{$pref}8", ['exige_carreta' => 0, 'placa_reboque' => 'SQA8A29', 'crlv_reboque_ano' => 2025, 'crlv_reboque_origem_validacao' => 'MANUAL', 'crlv_reboque_uf' => 'MG']);
        $antes = carRow($amb, $g);
        $r = $iniciar($g, 'crlv_reboque', $dia);
        carAfirmar("{$tipo}: exige_carreta=0 -> 400 (nao se aplica), nada alterado", $r['status'] === 400 && carRow($amb, $g) === $antes);
        $g = $criar($tipo, 'SQA9A39', "{$pref}9", $reb + ['placa_reboque' => 'SQA9A29', 'crlv_reboque_ano' => 2025]);
        $antes = carRow($amb, $g);
        $r = $iniciar($g, 'crlv_reboque', $dia + ['VEICULO_CARRETA_ATIVO' => 'false']);
        carAfirmar("{$tipo}: flag da carreta off -> 400, nada alterado", $r['status'] === 400 && carRow($amb, $g) === $antes);

        $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = :e WHERE id_atendimento = :i")->execute(['e' => $pref . '_impressao', 'i' => $g]);
        $antes = carRow($amb, $g);
        $r = $iniciar($g, 'crlv_reboque', $dia);
        carAfirmar("{$tipo}: etapa fora da lista (impressao) -> 400, nada alterado", $r['status'] === 400 && carRow($amb, $g) === $antes);

        $g = $criar($tipo, 'SQD9A39', "{$pref}A", ['crlv_ano' => 2025, 'crlv_origem_validacao' => 'VIO_API_BR']);
        $antes = carRow($amb, $g);
        carAfirmar("{$tipo}: CAS do DAO com ano diferente do gravado -> false e nada alterado", $dao->reabrirCrlvVencidoParaReescaneio($g, 'crlv', 2024, $etapa) === false && carRow($amb, $g) === $antes);
        carAfirmar("{$tipo}: CAS do DAO com etapa diferente -> false e nada alterado", $dao->reabrirCrlvVencidoParaReescaneio($g, 'crlv', 2025, $pref . '_ajudante') === false && carRow($amb, $g) === $antes);
        $pdo->prepare("UPDATE tb_atendimento SET crlv_status_processamento = 'PROCESSANDO_LEITURA' WHERE id_atendimento = :i")->execute(['i' => $g]);
        $antes = carRow($amb, $g);
        carAfirmar("{$tipo}: CAS do DAO com leitura em curso -> false e nada alterado", $dao->reabrirCrlvVencidoParaReescaneio($g, 'crlv', 2025, $etapa) === false && carRow($amb, $g) === $antes);
        $pdo->prepare("UPDATE tb_atendimento SET crlv_status_processamento = 'CONCLUIDO' WHERE id_atendimento = :i")->execute(['i' => $g]);
        carAfirmar("{$tipo}: CAS do DAO feliz -> true", $dao->reabrirCrlvVencidoParaReescaneio($g, 'crlv', 2025, $etapa) === true && carRow($amb, $g)['crlv_origem_validacao'] === 'NAO_VALIDADO');
        $pdo->prepare("UPDATE tb_atendimento SET status = 'concluido' WHERE id_atendimento = :i")->execute(['i' => $g]);
        carAfirmar("{$tipo}: CAS do DAO em atendimento concluido -> false", $dao->reabrirCrlvVencidoParaReescaneio($g, 'crlv', 2025, $etapa) === false);
        try {
            $dao->reabrirCrlvVencidoParaReescaneio($g, 'cnh', 2025, $etapa);
            carAfirmar("{$tipo}: DAO recusa documento invalido (cnh)", false);
        } catch (\InvalidArgumentException $e) {
            carAfirmar("{$tipo}: DAO recusa documento invalido (cnh)", true);
        }
    }

    hdSecao('5. comportamento anterior preservado');
    $g = $criar('expedicao', 'SQB1A39', 'B1', ['exige_carreta' => 1, 'placa_reboque' => 'SQB1A29', 'crlv_reboque_ano' => 2025, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_origem_validacao' => 'MANUAL', 'crlv_ano' => 2025, 'crlv_origem_validacao' => 'MANUAL']);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $g, 'tipo' => 'crlv', 'placa' => 'SQB1A39', 'exercicio' => 2026, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'Truck'], $dia);
    carAfirmar('cavalo: preencher-manual na confirmacao continua recusado (400)', $r['status'] === 400);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $g, 'tipo' => 'cnh', 'nome' => 'JOAO DA SILVA', 'cpf' => '11144477735', 'validade' => '2035-12-31'], $dia);
    carAfirmar('CNH: preencher-manual na confirmacao continua recusado (400)', $r['status'] === 400);
    $r = carDoc($amb, 'preencher-manual', ['id_atendimento' => $g, 'tipo' => 'crlv_reboque', 'placa' => 'SQB1A29', 'exercicio' => 2025, 'uf' => 'MG', 'tipo_veiculo' => 'Sider'], $dia);
    carAfirmar('carreta: preencher-manual com ano vencido continua reprovado pelas regras (200 pode_avancar=false crlv_vencido)', $r['status'] === 200 && ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');
    $x = carAtendimento($amb, 'expedicao', 'exp_crlv', 'SQB2A39', ['ordem_coleta' => 'OC-X']);
    $r = carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $x['id'], 'tipo' => 'crlv'], null, $dia);
    carAfirmar('iniciar-processamento crlv em exp_crlv (fluxo normal) continua aceito', $r['status'] === 200);
} finally {
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_crlv_vencido_reescaneio');
