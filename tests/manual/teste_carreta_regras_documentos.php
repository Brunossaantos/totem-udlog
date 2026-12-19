<?php

/**
 * Suite QA das regras de documentos (2026-12):
 *   A) placa da carreta == placa do cavalo reconhece formato antigo x Mercosul (Util\Placa),
 *      nos 3 pontos (DocumentoRn::avaliarCrlv manual e VIO, finalizar 422, TalentRn::montarReboque);
 *   B) preencher-manual (crlv, crlv_reboque, cnh): guarda de estado, CAS/transacao, 409 para
 *      documento aprovado pela VIO (inclusive corrida deterministica com lock), reprovacao nao
 *      marca CONCLUIDO;
 *   C) validade do CRLV pelo final da placa (Util\LicenciamentoCrlv), relogio injetavel (Util\Relogio).
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; VIO FALSO por factory; Talent = php -S
 * local; prepend fail-closed. Nunca toca em udlog_totem.
 * Uso: php tests/manual/teste_carreta_regras_documentos.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Rn\DocumentoRn;
use App\Rn\TalentRn;
use Util\LicenciamentoCrlv;
use Util\Placa;

$amb = null;
$mock = null;
try {
    $amb = carAmbiente('carreta_regras');
    $pdo = $amb['pdo'];
    $dao = new AtendimentoDao($pdo);
    $erro = static fn (array $r): string => (string) ($r['json']['erro'] ?? '');
    $dados = static fn (array $r): array => is_array($r['json']['dados'] ?? null) ? $r['json']['dados'] : [];
    $pa = static fn (array $r): mixed => ($r['json']['dados']['pode_avancar'] ?? null);

    $reb = ['exige_carreta' => 1, 'veiculo_tipo_talent' => 'Cavalo Mecânico', 'reboque_tipo_talent' => 'Sider'];
    $novo = static fn (string $tipo, string $etapa, string $placa, array $extra = []): array => carAtendimento($amb, $tipo, $etapa, $placa, $reb + $extra);
    $mReb = static fn (array $at, array $c = [], array $env = []) => carDoc($amb, 'preencher-manual', array_replace([
        'id_atendimento' => $at['id'], 'tipo' => 'crlv_reboque', 'placa' => 'REB1A23', 'exercicio' => 2026, 'uf' => 'MG', 'rntc' => '87654321', 'tipo_veiculo' => 'Sider',
    ], $c), $env + ['QA_HOJE' => '2026-12-07']);
    $mCrlv = static fn (array $at, array $c = [], array $env = []) => carDoc($amb, 'preencher-manual', array_replace([
        'id_atendimento' => $at['id'], 'tipo' => 'crlv', 'placa' => 'CAV1A23', 'exercicio' => 2026, 'uf' => 'SP', 'rntc' => '12345678', 'tipo_veiculo' => 'Truck',
    ], $c), $env + ['QA_HOJE' => '2026-12-07']);
    $mCnh = static fn (array $at, array $c = [], array $env = []) => carDoc($amb, 'preencher-manual', array_replace([
        'id_atendimento' => $at['id'], 'tipo' => 'cnh', 'nome' => 'JOAO DA SILVA', 'cpf' => '11144477735', 'validade' => '2035-12-31',
    ], $c), $env);
    $vio = static fn (string $placa, int $ex, string $uf = 'MG'): array => [
        'ok' => true, 'estado_leitura' => 'completed', 'qr_type' => 'vio',
        'dados_leitura' => ['Placa' => $placa, 'Exercício' => $ex, 'UF' => $uf, 'RNTRC' => 'REB-RNTRC', 'Tipo' => 'SEMIRREBOQUE', 'Renavam' => 'RN123'],
        'comparacao' => ['status' => 'pending', 'summary' => ['reliable' => false, 'mismatched' => 99]],
    ];
    $msgIgual = 'A placa da carreta nao pode ser igual a placa do cavalo. Confira o CRLV da carreta';

    // ============================================================
    hdSecao('A1. Util\\Placa: forma canonica (antiga x Mercosul)');
    // ============================================================
    carAfirmar('antiga ABC1234 e Mercosul ABC1C34 sao a mesma placa', Placa::equivalentes('ABC1234', 'ABC1C34') && Placa::equivalentes('ABC1C34', 'ABC1234'));
    carAfirmar('canonica de ABC1C34 = ABC1234; de ABC1234 = ABC1234', Placa::canonica('ABC1C34') === 'ABC1234' && Placa::canonica('ABC1234') === 'ABC1234');
    $mapa = ['A' => 0, 'B' => 1, 'C' => 2, 'D' => 3, 'E' => 4, 'F' => 5, 'G' => 6, 'H' => 7, 'I' => 8, 'J' => 9];
    $okMapa = true;
    foreach ($mapa as $letra => $dig) {
        $okMapa = $okMapa && Placa::canonica("XYZ9{$letra}88") === "XYZ9{$dig}88" && Placa::equivalentes("XYZ9{$letra}88", "XYZ9{$dig}88") && Placa::equivalentes("XYZ9{$dig}88", "XYZ9{$letra}88");
    }
    carAfirmar('mapeamento A=0..J=9 na 5a posicao (ida e volta, 10 letras)', $okMapa);
    $okFora = true;
    foreach (range('K', 'Z') as $letra) {
        $okFora = $okFora && Placa::canonica("XYZ9{$letra}88") === "XYZ9{$letra}88" && !Placa::equivalentes("XYZ9{$letra}88", 'XYZ9088') && !Placa::equivalentes("XYZ9{$letra}88", 'XYZ9988');
    }
    carAfirmar('letras K-Z na 5a posicao NAO convertem e nao igualam nenhuma placa numerica', $okFora);
    carAfirmar('letras K-Z: igualdade apenas de texto (ABC1K34 == abc-1k34)', Placa::equivalentes('ABC1K34', 'abc-1k34') && !Placa::equivalentes('ABC1K34', 'ABC1L34'));
    carAfirmar('placas realmente diferentes nao igualam (ABC1234 x ABC1235, ABC1C34 x ABC1D34)', !Placa::equivalentes('ABC1234', 'ABC1235') && !Placa::equivalentes('ABC1C34', 'ABC1D34') && !Placa::equivalentes('ABC1C34', 'ABD1234'));
    carAfirmar('vazia nunca e igual (vazia x vazia, vazia x placa, null)', !Placa::equivalentes('', '') && !Placa::equivalentes('', 'ABC1234') && !Placa::equivalentes(null, null) && !Placa::equivalentes('---', ''));
    carAfirmar('formato inesperado (6 chars, so letras) compara por texto normalizado', Placa::equivalentes('abc12', 'ABC-12') && !Placa::equivalentes('ABC12', 'ABC1C'));
    carAfirmar('DocumentoRn::placaReboqueIgualCavalo delega ao helper (antiga x Mercosul nos dois sentidos)', DocumentoRn::placaReboqueIgualCavalo('ABC1C34', 'abc-1234') && DocumentoRn::placaReboqueIgualCavalo('ABC1234', 'ABC1C34') && !DocumentoRn::placaReboqueIgualCavalo('ABC1K34', 'ABC1034'));
    carAfirmar('digitoFinal: ultimo digito da placa; nao digito/vazia = null', Placa::digitoFinal('ABC1C30') === '0' && Placa::digitoFinal('abc-1239') === '9' && Placa::digitoFinal('ABC1C3X') === null && Placa::digitoFinal('') === null);

    // ============================================================
    hdSecao('A2. manual crlv_reboque: cavalo antigo x carreta Mercosul (ida e volta)');
    // ============================================================
    $a = $novo('expedicao', 'exp_crlv_reboque', 'ABC1234');
    $r = $mReb($a, ['placa' => 'ABC1C34']);
    $row = carRow($amb, $a['id']);
    carAfirmar('cavalo ABC1234 / carreta ABC1C34: pode_avancar=false, mensagem fixa, motivo_usuario placa_reboque_igual_cavalo', $r['status'] === 200 && $pa($r) === false && ($dados($r)['motivo'] ?? null) === $msgIgual && ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo');
    carAfirmar('nada gravado (placa_reboque NULL, origem NAO_VALIDADO)', $row['placa_reboque'] === null && $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_reboque_ano'] === null);
    $a = $novo('expedicao', 'exp_crlv_reboque', 'ABC1C34');
    $r = $mReb($a, ['placa' => 'abc-1234']);
    carAfirmar('cavalo Mercosul ABC1C34 / carreta antiga abc-1234: reprovado, nada gravado', $r['status'] === 200 && $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo' && carRow($amb, $a['id'])['placa_reboque'] === null);
    $r = $mReb($a, ['placa' => 'ABC1K34']);
    carAfirmar('carreta ABC1K34 (letra K nao converte) e outra placa -> aprovada', $pa($r) === true && carRow($amb, $a['id'])['placa_reboque'] === 'ABC1K34');
    $a = $novo('recebimento', 'rec_crlv_reboque', 'DEF1234');
    $r = $mReb($a, ['placa' => 'DEF1C34']);
    carAfirmar('recebimento: cavalo DEF1234 / carreta DEF1C34 -> reprovado', $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo' && carRow($amb, $a['id'])['placa_reboque'] === null);

    // ============================================================
    hdSecao('A3. VIO crlv_reboque: antiga x Mercosul');
    // ============================================================
    foreach (['cavalo antigo/carreta Mercosul' => ['GHI1234', 'GHI1C34'], 'cavalo Mercosul/carreta antiga' => ['GHJ1C34', 'GHJ1234']] as $nome => [$pc, $pr]) {
        $ax = $novo('expedicao', 'exp_crlv_reboque', $pc);
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $ax['id'], 'tipo' => 'crlv_reboque'], null);
        $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $ax['id'], 'tipo' => 'crlv_reboque'], $vio($pr, 2026), ['QA_HOJE' => '2026-12-07']);
        $row = carRow($amb, $ax['id']);
        carAfirmar("VIO {$nome}: reprovado com motivo_usuario placa_reboque_igual_cavalo, nada gravado", $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'placa_reboque_igual_cavalo' && $row['placa_reboque'] === null && $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['crlv_reboque_snapshot_placa'] === null);
    }

    // ============================================================
    hdSecao('A4. finalizar 422 e TalentRn::montarReboque com placas equivalentes');
    // ============================================================
    $mock = carIniciarTalentCaptura($amb);
    carAfirmar('mock local do Talent no ar', $mock !== null);
    if ($mock !== null) {
        $amb['talent_url'] = $mock['url'];
        $_ENV['STORAGE_PATH'] = $amb['storage'];
        $envFin = ['TALENT_CHECKIN_ATIVO' => 'true'];
        $n = 0;
        foreach (['cavalo antigo/carreta Mercosul' => ['JKL1234', 'JKL1C34'], 'cavalo Mercosul/carreta antiga' => ['JKM1C34', 'JKM1234']] as $nome => [$pc, $pr]) {
            $n++;
            $fw = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', $pc, '11222333000181', 'SP', true, '12345678', 'CAMINHAO', 'OC-EQ-' . $n);
            $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = :p, crlv_reboque_uf = 'MG', crlv_reboque_ano = 2026, crlv_reboque_origem_validacao = 'MANUAL', veiculo_tipo_talent = 'Cavalo Mecânico', reboque_tipo_talent = 'Sider' WHERE id_atendimento = :i")->execute(['p' => $pr, 'i' => $fw['id_atendimento']]);
            $r = carAt($amb, 'finalizar', ['id_atendimento' => $fw['id_atendimento']], $envFin);
            carAfirmar("finalizar {$nome}: 422 com a mensagem fixa e ZERO chamada ao Talent", $r['status'] === 422 && $erro($r) === $msgIgual && count(carTalentCapturas($mock)) === 0);
        }
        $fw = talentCriarAtendimentoPronto($pdo, $dao, $amb['totem'], 'expedicao', 'JKN1K34', '11222333000181', 'SP', true, '12345678', 'CAMINHAO', 'OC-EQ-3');
        $pdo->prepare("UPDATE tb_atendimento SET exige_carreta = 1, placa_reboque = 'JKN1034', crlv_reboque_uf = 'MG', crlv_reboque_ano = 2026, crlv_reboque_origem_validacao = 'MANUAL', veiculo_tipo_talent = 'Cavalo Mecânico', reboque_tipo_talent = 'Sider' WHERE id_atendimento = :i")->execute(['i' => $fw['id_atendimento']]);
        $r = carAt($amb, 'finalizar', ['id_atendimento' => $fw['id_atendimento']], $envFin);
        carAfirmar('finalizar com cavalo ABC1K34 / carreta ABC1034 (K nao converte): NAO barra por igualdade, envia ao Talent (200)', $r['status'] === 200 && count(carTalentCapturas($mock)) === 1);
    }
    $_ENV['VEICULO_CARRETA_ATIVO'] = 'true';
    $talentRn = (new \ReflectionClass(TalentRn::class))->newInstanceWithoutConstructor();
    $montar = new \ReflectionMethod(TalentRn::class, 'montarReboque');
    $montar->setAccessible(true);
    $base = ['exige_carreta' => 1, 'crlv_reboque_uf' => 'MG', 'reboque_tipo_talent' => 'Sider', 'crlv_reboque_ano' => 2026];
    foreach ([['QRS1234', 'QRS1C34'], ['QRT1C34', 'QRT1234']] as [$pc, $pr]) {
        $lancou = null;
        try {
            $montar->invoke($talentRn, $base + ['placa' => $pc, 'placa_reboque' => $pr]);
        } catch (\RuntimeException $e) {
            $lancou = $e->getMessage();
        }
        carAfirmar("montarReboque cavalo {$pc} / carreta {$pr}: reboque_invalido", $lancou === 'reboque_invalido');
    }
    $ok = $montar->invoke($talentRn, $base + ['placa' => 'QRU1K34', 'placa_reboque' => 'QRU1034']);
    carAfirmar('montarReboque com K34 x 034 (diferentes): monta o reboque normalmente', ($ok['placa'] ?? null) === 'QRU1034');

    // ============================================================
    hdSecao('B1. preencher-manual: guarda de estado de processamento (409 em validacao)');
    // ============================================================
    foreach (['ENVIANDO', 'PROCESSANDO_LEITURA', 'PROCESSANDO_COMPARACAO'] as $st) {
        $ax = $novo('expedicao', 'exp_crlv_reboque', 'EST1A23', ['crlv_reboque_status_processamento' => $st, 'crlv_status_processamento' => $st, 'cnh_status_processamento' => $st]);
        $antes = carRow($amb, $ax['id']);
        $r = $mReb($ax);
        carAfirmar("crlv_reboque com status {$st} -> 409 'em validacao' e nada alterado", $r['status'] === 409 && str_contains($erro($r), 'em validacao') && carRow($amb, $ax['id']) === $antes);
        $ay = carAtendimento($amb, 'expedicao', 'exp_crlv', 'EST2B34', ['crlv_status_processamento' => $st]);
        $antes = carRow($amb, $ay['id']);
        $r = $mCrlv($ay, ['placa' => 'EST2B34']);
        carAfirmar("crlv com status {$st} -> 409 e nada alterado", $r['status'] === 409 && carRow($amb, $ay['id']) === $antes);
        $az = carAtendimento($amb, 'expedicao', 'exp_cnh', 'EST3C45', ['cnh_status_processamento' => $st]);
        $antes = carRow($amb, $az['id']);
        $r = $mCnh($az);
        carAfirmar("cnh com status {$st} -> 409 e nada alterado", $r['status'] === 409 && carRow($amb, $az['id']) === $antes);
    }
    foreach (['PENDENTE', 'ERRO', 'INDETERMINADO', 'CONCLUIDO'] as $st) {
        $ax = $novo('expedicao', 'exp_crlv_reboque', 'EST4D56', ['crlv_reboque_status_processamento' => $st]);
        $r = $mReb($ax);
        carAfirmar("crlv_reboque com status {$st} -> aprovado e status CONCLUIDO", $r['status'] === 200 && $pa($r) === true && carRow($amb, $ax['id'])['crlv_reboque_status_processamento'] === 'CONCLUIDO');
        $ay = carAtendimento($amb, 'expedicao', 'exp_crlv', 'EST5E67', ['crlv_status_processamento' => $st]);
        $r = $mCrlv($ay, ['placa' => 'EST5E67']);
        carAfirmar("crlv com status {$st} -> aprovado e CONCLUIDO", $r['status'] === 200 && $pa($r) === true && carRow($amb, $ay['id'])['crlv_status_processamento'] === 'CONCLUIDO');
        $az = carAtendimento($amb, 'expedicao', 'exp_cnh', 'EST6F78', ['cnh_status_processamento' => $st]);
        $r = $mCnh($az);
        carAfirmar("cnh com status {$st} -> aprovada e CONCLUIDO, origem MANUAL", $r['status'] === 200 && $pa($r) === true && carRow($amb, $az['id'])['cnh_status_processamento'] === 'CONCLUIDO' && carRow($amb, $az['id'])['cnh_origem_validacao'] === 'MANUAL');
    }
    $enc = $novo('expedicao', 'exp_crlv_reboque', 'EST7G89');
    $pdo->prepare("UPDATE tb_atendimento SET status = 'concluido' WHERE id_atendimento = :i")->execute(['i' => $enc['id']]);
    $r = $mReb($enc);
    carAfirmar('atendimento nao em_andamento -> 400 e nada gravado', $r['status'] === 400 && carRow($amb, $enc['id'])['crlv_reboque_ano'] === null);

    // ============================================================
    hdSecao('B2. reprovacao no manual NAO marca CONCLUIDO (estado preservado)');
    // ============================================================
    foreach (['PENDENTE', 'ERRO', 'INDETERMINADO'] as $st) {
        $ax = $novo('expedicao', 'exp_crlv_reboque', 'REP1A23', ['crlv_reboque_status_processamento' => $st]);
        $antes = carRow($amb, $ax['id']);
        $r = $mReb($ax, ['exercicio' => 2024]);
        carAfirmar("crlv_reboque vencido (status {$st}): pode_avancar=false e linha IDENTICA (status continua {$st})", $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido' && carRow($amb, $ax['id']) === $antes);
        $r = $mReb($ax, ['uf' => 'XX']);
        carAfirmar("crlv_reboque UF invalida (status {$st}): reprovado e linha identica", $pa($r) === false && carRow($amb, $ax['id']) === $antes);
        $r = $mReb($ax, ['placa' => 'REP1A23']);
        carAfirmar("crlv_reboque placa igual ao cavalo (status {$st}): reprovado e linha identica", $pa($r) === false && carRow($amb, $ax['id']) === $antes);
    }
    $ay = carAtendimento($amb, 'expedicao', 'exp_crlv', 'REP2B34', ['crlv_status_processamento' => 'ERRO']);
    $antes = carRow($amb, $ay['id']);
    $r = $mCrlv($ay, ['placa' => 'OUT9X99']);
    carAfirmar('crlv placa divergente: reprovado e linha identica (status ERRO preservado)', $pa($r) === false && carRow($amb, $ay['id']) === $antes);
    $az = carAtendimento($amb, 'expedicao', 'exp_cnh', 'REP3C45', ['cnh_status_processamento' => 'INDETERMINADO']);
    $antes = carRow($amb, $az['id']);
    $r = $mCnh($az, ['validade' => '2001-01-01']);
    carAfirmar('cnh vencida alem da tolerancia: reprovada e linha identica (status INDETERMINADO preservado)', $pa($r) === false && carRow($amb, $az['id']) === $antes);
    $r = $mCnh($az, ['cpf' => '11111111111']);
    carAfirmar('cnh com CPF invalido: reprovada e linha identica', $pa($r) === false && carRow($amb, $az['id']) === $antes);
    $r = $mReb($ax, ['uf' => 'MG']);
    carAfirmar('apos reprovacoes, novo envio valido aprova e conclui', $pa($r) === true && carRow($amb, $ax['id'])['crlv_reboque_status_processamento'] === 'CONCLUIDO');
    $ax2 = $novo('expedicao', 'exp_crlv_reboque', 'REP4D56', ['crlv_reboque_status_processamento' => 'ERRO']);
    $r = carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $ax2['id'], 'tipo' => 'crlv_reboque'], null);
    carAfirmar('apos manual reprovado (ERRO preservado) o re-escaneio VIO ainda e aceito (iniciar-processamento 200, PROCESSANDO_LEITURA)', $r['status'] === 200 && carRow($amb, $ax2['id'])['crlv_reboque_status_processamento'] === 'PROCESSANDO_LEITURA');

    // ============================================================
    hdSecao('B3. documento aprovado pela VIO: 409 (CRLV, CRLV reboque e CNH) e nada alterado');
    // ============================================================
    $cnhVio = ['cnh_origem_validacao' => 'VIO_API_BR', 'motorista_nome' => 'MARIA VIO', 'motorista_cpf' => '11144477735', 'cnh_validade' => '2035-12-31', 'cnh_status_processamento' => 'CONCLUIDO'];
    foreach (['VIO_API_BR', 'VIO_VALIDADO', 'VIO_TRIAL', 'VIO_CACHE'] as $orig) {
        $ac = carAtendimento($amb, 'expedicao', 'exp_cnh', 'VIO1A23', ['cnh_origem_validacao' => $orig] + $cnhVio);
        $antes = carRow($amb, $ac['id']);
        $r = $mCnh($ac, ['nome' => 'JOSE MANUAL']);
        carAfirmar("cnh origem {$orig} aprovada -> 409 'validado automaticamente' e linha identica", $r['status'] === 409 && str_contains($erro($r), 'validado automaticamente') && carRow($amb, $ac['id']) === $antes);
    }
    $acRec = carAtendimento($amb, 'recebimento', 'rec_cnh', 'VIO2B34', $cnhVio);
    $antes = carRow($amb, $acRec['id']);
    $r = $mCnh($acRec);
    carAfirmar('recebimento: cnh aprovada pela VIO -> 409 e linha identica', $r['status'] === 409 && carRow($amb, $acRec['id']) === $antes);
    $acInc = carAtendimento($amb, 'expedicao', 'exp_cnh', 'VIO3C45', ['cnh_origem_validacao' => 'VIO_API_BR']);
    $r = $mCnh($acInc);
    carAfirmar('cnh origem VIO porem SEM dados aprovados (nome/cpf/validade vazios): manual permitido', $r['status'] === 200 && $pa($r) === true);
    $acExp = carAtendimento($amb, 'expedicao', 'exp_cnh', 'VIO4D56', ['cnh_validade' => '2001-01-01'] + $cnhVio);
    $r = $mCnh($acExp, ['nome' => 'MARIA NOVA']);
    carAfirmar('cnh VIO cuja validade ja venceu alem da tolerancia (nao e mais "aprovada"): manual permitido, rebaixa para MANUAL', $r['status'] === 200 && $pa($r) === true && carRow($amb, $acExp['id'])['cnh_origem_validacao'] === 'MANUAL');
    $acMan = carAtendimento($amb, 'expedicao', 'exp_cnh', 'VIO5E67', ['cnh_origem_validacao' => 'MANUAL'] + $cnhVio);
    $r = $mCnh($acMan, ['nome' => 'JOSE REPREENCHIDO']);
    carAfirmar('cnh origem MANUAL: repreenchimento permitido', $r['status'] === 200 && $pa($r) === true && carRow($amb, $acMan['id'])['motorista_nome'] === 'JOSE REPREENCHIDO');
    $ar = $novo('expedicao', 'exp_crlv_reboque', 'VIO6F78', ['placa_reboque' => 'VRB6F78', 'crlv_reboque_origem_validacao' => 'VIO_API_BR', 'crlv_reboque_ano' => 2026, 'crlv_reboque_uf' => 'MG', 'crlv_reboque_status_processamento' => 'CONCLUIDO']);
    $antes = carRow($amb, $ar['id']);
    $r = $mReb($ar, ['placa' => 'ZZZ9Z99']);
    carAfirmar('crlv_reboque aprovado pela VIO -> 409 e linha identica (contrato anterior preservado)', $r['status'] === 409 && str_contains($erro($r), 'validado automaticamente') && carRow($amb, $ar['id']) === $antes);
    $av = carAtendimento($amb, 'expedicao', 'exp_crlv', 'VIO7G89', ['crlv_origem_validacao' => 'VIO_API_BR', 'crlv_ano' => 2026, 'crlv_uf' => 'SP', 'crlv_status_processamento' => 'CONCLUIDO']);
    $antes = carRow($amb, $av['id']);
    $r = $mCrlv($av, ['placa' => 'VIO7G89']);
    carAfirmar('crlv aprovado pela VIO -> 409 e linha identica', $r['status'] === 409 && carRow($amb, $av['id']) === $antes);

    // ============================================================
    hdSecao('B4. CAS no DAO: WHERE barra VIO aprovada e processamento em curso mesmo sem a guarda do controller');
    // ============================================================
    $ar = $novo('expedicao', 'exp_crlv_reboque', 'CAS1A23', ['placa_reboque' => 'CRB1A23', 'crlv_reboque_origem_validacao' => 'VIO_API_BR', 'crlv_reboque_ano' => 2026, 'crlv_reboque_uf' => 'MG']);
    $antes = carRow($amb, $ar['id']);
    carAfirmar('DAO crlv_reboque manual sobre VIO aprovada -> false e nada alterado', $dao->atualizarValidacaoCrlvManual($ar['id'], 'ZZZ9Z99', 2026, 'SP', '', '', 'crlv_reboque') === false && carRow($amb, $ar['id']) === $antes);
    $av = carAtendimento($amb, 'expedicao', 'exp_crlv', 'CAS2B34', ['crlv_origem_validacao' => 'VIO_VALIDADO', 'crlv_ano' => 2026, 'crlv_uf' => 'SP']);
    $antes = carRow($amb, $av['id']);
    carAfirmar('DAO crlv manual sobre VIO aprovada -> false e nada alterado', $dao->atualizarValidacaoCrlvManual($av['id'], 'CAS2B34', 2026, 'RJ', '', '', 'crlv') === false && carRow($amb, $av['id']) === $antes);
    $ac = carAtendimento($amb, 'expedicao', 'exp_cnh', 'CAS3C45', $cnhVio);
    $antes = carRow($amb, $ac['id']);
    carAfirmar('DAO cnh manual sobre VIO aprovada -> false e nada alterado', $dao->atualizarValidacaoCnhManual($ac['id'], 'X', '11144477735', '2035-12-31', '2001-01-01') === false && carRow($amb, $ac['id']) === $antes);
    $ap = carAtendimento($amb, 'expedicao', 'exp_cnh', 'CAS4D56', ['cnh_status_processamento' => 'PROCESSANDO_LEITURA']);
    $antes = carRow($amb, $ap['id']);
    carAfirmar('DAO cnh manual com PROCESSANDO_LEITURA -> false e nada alterado', $dao->atualizarValidacaoCnhManual($ap['id'], 'X', '11144477735', '2035-12-31', '2001-01-01') === false && carRow($amb, $ap['id']) === $antes);
    $ap2 = $novo('expedicao', 'exp_crlv_reboque', 'CAS5E67', ['crlv_reboque_status_processamento' => 'ENVIANDO']);
    $antes = carRow($amb, $ap2['id']);
    carAfirmar('DAO crlv_reboque manual com ENVIANDO -> false e nada alterado', $dao->atualizarValidacaoCrlvManual($ap2['id'], 'CRB5E67', 2026, 'MG', '', '', 'crlv_reboque') === false && carRow($amb, $ap2['id']) === $antes);
    $ae = $novo('expedicao', 'exp_crlv_reboque', 'CAS6F78');
    $pdo->prepare("UPDATE tb_atendimento SET status = 'cancelado' WHERE id_atendimento = :i")->execute(['i' => $ae['id']]);
    carAfirmar('DAO crlv_reboque manual com atendimento nao em_andamento -> false', $dao->atualizarValidacaoCrlvManual($ae['id'], 'CRB6F78', 2026, 'MG', '', '', 'crlv_reboque') === false);
    $ao = $novo('expedicao', 'exp_crlv_reboque', 'CAS7G89');
    carAfirmar('DAO crlv_reboque manual valido -> true (mesmo reaplicado no mesmo segundo, sem depender de rowCount)', $dao->atualizarValidacaoCrlvManual($ao['id'], 'CRB7G89', 2026, 'MG', '', '', 'crlv_reboque') === true && $dao->atualizarValidacaoCrlvManual($ao['id'], 'CRB7G89', 2026, 'MG', '', '', 'crlv_reboque') === true);

    // ============================================================
    hdSecao('B5. corrida deterministica: VIO aprova DEPOIS da leitura inicial e ANTES do UPDATE do manual');
    // ============================================================
    $corrida = static function (string $doc, array $corpoManual, string $sqlVio, array $bindVio, int $idAt) use ($amb, $pdo): array {
        $pdo->beginTransaction();
        $pdo->query("SELECT 1 FROM tb_atendimento WHERE id_atendimento = {$idAt} FOR UPDATE")->fetchAll();
        $h = carApiIniciar($amb, 'documento', 'preencher-manual', $amb['token'], $corpoManual, ['QA_HOJE' => '2026-12-07']);
        $esperando = false;
        for ($i = 0; $i < 40 && !$esperando; $i++) {
            usleep(100000);
            $esperando = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->fetchColumn() > 0;
        }
        $GLOBALS['corridaEsperou'] = $esperando;
        $pdo->prepare($sqlVio)->execute($bindVio);
        $pdo->commit();

        return carApiAguardar($h);
    };
    $ar = $novo('expedicao', 'exp_crlv_reboque', 'RAC1A23');
    $r = $corrida('crlv_reboque', ['id_atendimento' => $ar['id'], 'tipo' => 'crlv_reboque', 'placa' => 'MAN1A23', 'exercicio' => 2026, 'uf' => 'SP'],
        "UPDATE tb_atendimento SET placa_reboque = 'VRB1A23', crlv_reboque_origem_validacao = 'VIO_API_BR', crlv_reboque_ano = 2026, crlv_reboque_uf = 'MG', crlv_reboque_status_processamento = 'CONCLUIDO' WHERE id_atendimento = :i", ['i' => $ar['id']], $ar['id']);
    $row = carRow($amb, $ar['id']);
    carAfirmar('crlv_reboque: o manual realmente ficou bloqueado no lock da linha (SELECT ... FOR UPDATE) antes do commit da VIO', $GLOBALS['corridaEsperou'] === true);
    carAfirmar('crlv_reboque: manual que ja tinha lido "nao aprovado" recebe 409 apos o commit da VIO', $r['status'] === 409);
    carAfirmar('crlv_reboque: a aprovacao VIO NAO foi sobrescrita (origem VIO_API_BR, placa VRB1A23, UF MG)', $row['crlv_reboque_origem_validacao'] === 'VIO_API_BR' && $row['placa_reboque'] === 'VRB1A23' && $row['crlv_reboque_uf'] === 'MG');
    $av = carAtendimento($amb, 'expedicao', 'exp_crlv', 'RAC2B34');
    $r = $corrida('crlv', ['id_atendimento' => $av['id'], 'tipo' => 'crlv', 'placa' => 'RAC2B34', 'exercicio' => 2026, 'uf' => 'RJ'],
        "UPDATE tb_atendimento SET crlv_origem_validacao = 'VIO_API_BR', crlv_ano = 2026, crlv_uf = 'SP', crlv_status_processamento = 'CONCLUIDO' WHERE id_atendimento = :i", ['i' => $av['id']], $av['id']);
    $row = carRow($amb, $av['id']);
    carAfirmar('crlv: 409 e aprovacao VIO preservada (UF SP, origem VIO_API_BR)', $r['status'] === 409 && $row['crlv_origem_validacao'] === 'VIO_API_BR' && $row['crlv_uf'] === 'SP');
    $ac = carAtendimento($amb, 'expedicao', 'exp_cnh', 'RAC3C45');
    $r = $corrida('cnh', ['id_atendimento' => $ac['id'], 'tipo' => 'cnh', 'nome' => 'JOSE MANUAL', 'cpf' => '11144477735', 'validade' => '2035-12-31'],
        "UPDATE tb_atendimento SET cnh_origem_validacao = 'VIO_API_BR', motorista_nome = 'MARIA VIO', motorista_cpf = '11144477735', cnh_validade = '2035-12-31', cnh_status_processamento = 'CONCLUIDO' WHERE id_atendimento = :i", ['i' => $ac['id']], $ac['id']);
    $row = carRow($amb, $ac['id']);
    carAfirmar('cnh: 409 e aprovacao VIO preservada (nome MARIA VIO, origem VIO_API_BR)', $r['status'] === 409 && $row['cnh_origem_validacao'] === 'VIO_API_BR' && $row['motorista_nome'] === 'MARIA VIO');
    $ar = $novo('expedicao', 'exp_crlv_reboque', 'RAC4D56');
    $r = $corrida('crlv_reboque', ['id_atendimento' => $ar['id'], 'tipo' => 'crlv_reboque', 'placa' => 'MAN4D56', 'exercicio' => 2026, 'uf' => 'SP'],
        "UPDATE tb_atendimento SET crlv_reboque_status_processamento = 'PROCESSANDO_LEITURA' WHERE id_atendimento = :i", ['i' => $ar['id']], $ar['id']);
    $row = carRow($amb, $ar['id']);
    carAfirmar('crlv_reboque: leitura VIO iniciada durante a espera -> 409 em validacao e nada gravado', $r['status'] === 409 && str_contains($erro($r), 'em validacao') && $row['crlv_reboque_origem_validacao'] === 'NAO_VALIDADO' && $row['placa_reboque'] === null);
    $ar = $novo('expedicao', 'exp_crlv_reboque', 'RAC5E67');
    $h1 = carApiIniciar($amb, 'documento', 'preencher-manual', $amb['token'], ['id_atendimento' => $ar['id'], 'tipo' => 'crlv_reboque', 'placa' => 'MXA5E67', 'exercicio' => 2026, 'uf' => 'SP', 'tipo_veiculo' => 'Sider'], ['QA_HOJE' => '2026-12-07']);
    $h2 = carApiIniciar($amb, 'documento', 'preencher-manual', $amb['token'], ['id_atendimento' => $ar['id'], 'tipo' => 'crlv_reboque', 'placa' => 'MXB5E67', 'exercicio' => 2026, 'uf' => 'RJ', 'tipo_veiculo' => 'Sider'], ['QA_HOJE' => '2026-12-07']);
    $r1 = carApiAguardar($h1);
    $r2 = carApiAguardar($h2);
    $row = carRow($amb, $ar['id']);
    carAfirmar('dois manuais simultaneos: ambos 200 (serializados), estado final coerente (MANUAL, CONCLUIDO, placa e UF do MESMO envio)', $r1['status'] === 200 && $r2['status'] === 200 && $row['crlv_reboque_origem_validacao'] === 'MANUAL' && $row['crlv_reboque_status_processamento'] === 'CONCLUIDO' && (($row['placa_reboque'] === 'MXA5E67' && $row['crlv_reboque_uf'] === 'SP') || ($row['placa_reboque'] === 'MXB5E67' && $row['crlv_reboque_uf'] === 'RJ')));

    // ============================================================
    hdSecao('B6. limite de tentativas: sem padrao no backend (P52); NAO ha teto implementado no manual');
    // ============================================================
    $ax = $novo('expedicao', 'exp_crlv_reboque', 'TNT1A23');
    $reprovados = 0;
    for ($i = 0; $i < 5; $i++) {
        $r = $mReb($ax, ['exercicio' => 2024]);
        $reprovados += $pa($r) === false && $r['status'] === 200 ? 1 : 0;
    }
    carAfirmar('5 reprovacoes seguidas: todas 200 pode_avancar=false (sem 429/bloqueio novo; o teto de 3 segue so no front)', $reprovados === 5);

    // ============================================================
    hdSecao('C1. Util\\LicenciamentoCrlv: prazo por final da placa (todos os finais, limites e viradas de ano)');
    // ============================================================
    $prazos = ['1' => '07-31', '2' => '07-31', '3' => '08-31', '4' => '08-31', '5' => '09-30', '6' => '09-30', '7' => '10-31', '8' => '10-31', '9' => '11-30', '0' => '12-31'];
    foreach ($prazos as $final => $md) {
        $placa = 'ABC123' . $final;
        $dia = new \DateTimeImmutable("2026-{$md}");
        carAfirmar("final {$final}: prazo 2026-{$md}", LicenciamentoCrlv::prazo(2026, $placa) === "2026-{$md}");
        carAfirmar("final {$final}: exercicio 2025 no DIA do prazo ({$md}) -> valido", LicenciamentoCrlv::motivo(2025, $placa, $dia) === null);
        carAfirmar("final {$final}: exercicio 2025 no dia SEGUINTE ao prazo -> crlv_vencido", LicenciamentoCrlv::motivo(2025, $placa, $dia->modify('+1 day')) === 'crlv_vencido');
        carAfirmar("final {$final}: exercicio 2025 na VESPERA do prazo -> valido", LicenciamentoCrlv::motivo(2025, $placa, $dia->modify('-1 day')) === null);
        carAfirmar("final {$final}: exercicio 2026 (atual) valido em qualquer data (1/jan e prazo+1)", LicenciamentoCrlv::motivo(2026, $placa, new \DateTimeImmutable('2026-01-01')) === null && LicenciamentoCrlv::motivo(2026, $placa, $dia->modify('+1 day')) === null);
        carAfirmar("final {$final}: exercicio 2024 (anterior ao ano-1) sempre vencido, mesmo antes do prazo", LicenciamentoCrlv::motivo(2024, $placa, new \DateTimeImmutable('2026-01-02')) === 'crlv_vencido');
        carAfirmar("final {$final}: exercicio 2027 (futuro) -> crlv_exercicio_futuro", LicenciamentoCrlv::motivo(2027, $placa, $dia) === 'crlv_exercicio_futuro');
    }
    $d = static fn (string $s): \DateTimeImmutable => new \DateTimeImmutable($s);
    carAfirmar('exemplo do usuario: exercicio 2025, final 0, 20/dez/2026 -> AINDA VALIDO', LicenciamentoCrlv::motivo(2025, 'ABC1230', $d('2026-12-20')) === null);
    carAfirmar('mesmo exemplo com final 9 (prazo 30/nov) em 20/dez/2026 -> vencido', LicenciamentoCrlv::motivo(2025, 'ABC1239', $d('2026-12-20')) === 'crlv_vencido');
    carAfirmar('virada de ano: 31/dez/2026 final 0, exercicio 2025 valido; 01/jan/2027 vira vencido (E < ano-1)', LicenciamentoCrlv::motivo(2025, 'ABC1230', $d('2026-12-31')) === null && LicenciamentoCrlv::motivo(2025, 'ABC1230', $d('2027-01-01')) === 'crlv_vencido');
    carAfirmar('virada de ano: 01/jan/2027, exercicio 2026 (agora ano-1) valido ate o prazo de 2027 (final 0 ate 31/dez/2027)', LicenciamentoCrlv::motivo(2026, 'ABC1230', $d('2027-01-01')) === null && LicenciamentoCrlv::motivo(2026, 'ABC1230', $d('2027-12-31')) === null && LicenciamentoCrlv::motivo(2026, 'ABC1230', $d('2028-01-01')) === 'crlv_vencido');
    carAfirmar('virada de ano: 01/jan/2027, exercicio 2027 (atual) valido; 2028 futuro', LicenciamentoCrlv::motivo(2027, 'ABC1234', $d('2027-01-01')) === null && LicenciamentoCrlv::motivo(2028, 'ABC1234', $d('2027-01-01')) === 'crlv_exercicio_futuro');
    carAfirmar('ano bissexto 29/fev/2028: final 1, exercicio 2027 valido (prazo 31/jul)', LicenciamentoCrlv::motivo(2027, 'ABC1231', $d('2028-02-29')) === null);
    carAfirmar('placa Mercosul usa o mesmo digito final (ABC1C30 final 0, ABC1C39 final 9)', LicenciamentoCrlv::prazo(2026, 'ABC1C30') === '2026-12-31' && LicenciamentoCrlv::prazo(2026, 'abc-1c39') === '2026-11-30');
    carAfirmar('placa sem digito final / vazia / nula: sem carencia (regra antiga: ano anterior = vencido)', LicenciamentoCrlv::prazo(2026, 'ABC1C3X') === null && LicenciamentoCrlv::motivo(2025, 'ABC1C3X', $d('2026-01-02')) === 'crlv_vencido' && LicenciamentoCrlv::motivo(2025, null, $d('2026-01-02')) === 'crlv_vencido' && LicenciamentoCrlv::motivo(2025, '', $d('2026-01-02')) === 'crlv_vencido');
    carAfirmar('flag desligada (validaVencido=false): qualquer exercicio ate o atual aceito; futuro SEMPRE barrado', LicenciamentoCrlv::motivo(2010, 'ABC1239', $d('2026-12-20'), false) === null && LicenciamentoCrlv::motivo(2025, 'ABC1239', $d('2026-12-20'), false) === null && LicenciamentoCrlv::motivo(2027, 'ABC1239', $d('2026-12-20'), false) === 'crlv_exercicio_futuro');

    // ============================================================
    hdSecao('C2. Util\\Relogio e DocumentoRn::crlvExercicioMotivo / exercicioAtual');
    // ============================================================
    $rn = new DocumentoRn(new \App\Dao\VioCacheDao($pdo), $dao);
    \Util\Relogio::fixar(new \DateTimeImmutable('2026-12-20'));
    $_ENV['CRLV_VALIDA_EXERCICIO'] = 'true';
    carAfirmar('relogio fixo: exercicioAtual=2026; 2025 final 0 valido; 2025 final 9 vencido; sem placa: vencido (regra antiga)', $rn->exercicioAtual() === 2026 && $rn->crlvExercicioMotivo(2025, 'ABC1230') === null && $rn->crlvExercicioMotivo(2025, 'ABC1239') === 'crlv_vencido' && $rn->crlvExercicioMotivo(2025) === 'crlv_vencido');
    $_ENV['CRLV_VALIDA_EXERCICIO'] = 'false';
    carAfirmar('CRLV_VALIDA_EXERCICIO=false: 2025/2010 aceitos, futuro barrado', $rn->crlvExercicioMotivo(2025, 'ABC1239') === null && $rn->crlvExercicioMotivo(2010, 'ABC1239') === null && $rn->crlvExercicioMotivo(2027, 'ABC1239') === 'crlv_exercicio_futuro');
    $_ENV['CRLV_VALIDA_EXERCICIO'] = 'true';
    \Util\Relogio::fixar(null);
    carAfirmar('relogio liberado volta ao ano real', $rn->exercicioAtual() === (int) date('Y'));

    // ============================================================
    hdSecao('C3. rotas (relogio fixo por QA_HOJE): manual crlv_reboque e crlv');
    // ============================================================
    $hoje = static fn (string $dia): array => ['QA_HOJE' => $dia];
    $a = $novo('expedicao', 'exp_crlv_reboque', 'CAV3A10');
    $r = $mReb($a, ['placa' => 'RBA1A20', 'exercicio' => 2025], $hoje('2026-12-20'));
    carAfirmar('reboque final 0, exercicio 2025, 20/dez/2026 -> APROVADO e gravado (crlv_reboque_ano 2025)', $pa($r) === true && (int) carRow($amb, $a['id'])['crlv_reboque_ano'] === 2025 && carRow($amb, $a['id'])['placa_reboque'] === 'RBA1A20');
    $a = $novo('expedicao', 'exp_crlv_reboque', 'CAV3A11');
    $r = $mReb($a, ['placa' => 'RBA1A29', 'exercicio' => 2025], $hoje('2026-12-20'));
    $row = carRow($amb, $a['id']);
    carAfirmar('reboque final 9, exercicio 2025, 20/dez/2026 -> reprovado crlv_vencido, nada gravado', $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido' && $row['crlv_reboque_ano'] === null && $row['placa_reboque'] === null && $row['crlv_reboque_status_processamento'] === 'PENDENTE');
    carAfirmar('resposta mantem exercicio_informado/exercicio_atual e informa prazo_licenciamento 2026-11-30 e final_placa 9', ($dados($r)['exercicio_informado'] ?? null) === 2025 && ($dados($r)['exercicio_atual'] ?? null) === 2026 && ($dados($r)['prazo_licenciamento'] ?? null) === '2026-11-30' && ($dados($r)['final_placa'] ?? null) === '9');
    carAfirmar('mensagem clara cita prazo e final da placa', str_contains((string) ($dados($r)['motivo'] ?? ''), '30/11/2026') && str_contains((string) ($dados($r)['motivo'] ?? ''), 'placa final 9'));
    $r = $mReb($a, ['placa' => 'RBA1A29', 'exercicio' => 2025], $hoje('2026-11-30'));
    carAfirmar('mesma placa final 9 no DIA do prazo (30/nov/2026) -> aprovada', $pa($r) === true);
    $a = $novo('expedicao', 'exp_crlv_reboque', 'CAV3A12');
    $r = $mReb($a, ['placa' => 'RBA1A33', 'exercicio' => 2025], $hoje('2026-09-01'));
    carAfirmar('final 3: 01/set/2026 (dia seguinte a 31/ago) -> vencido', $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');
    $r = $mReb($a, ['placa' => 'RBA1A33', 'exercicio' => 2025], $hoje('2026-08-31'));
    carAfirmar('final 3: 31/ago/2026 -> aprovada', $pa($r) === true);
    $a = $novo('expedicao', 'exp_crlv_reboque', 'CAV3A13');
    $r = $mReb($a, ['placa' => 'RBA1A30', 'exercicio' => 2025], $hoje('2027-01-01'));
    carAfirmar('virada de ano: 01/jan/2027 exercicio 2025 final 0 -> vencido (E < ano-1)', $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido' && !array_key_exists('prazo_licenciamento', $dados($r)));
    $r = $mReb($a, ['placa' => 'RBA1A30', 'exercicio' => 2026], $hoje('2027-01-01'));
    carAfirmar('virada de ano: 01/jan/2027 exercicio 2026 final 0 -> aprovada', $pa($r) === true);
    $r = $mReb($a, ['placa' => 'RBA1A30', 'exercicio' => 2027], $hoje('2026-12-31'));
    carAfirmar('exercicio futuro (2027 em 31/dez/2026) -> crlv_exercicio_futuro', $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_exercicio_futuro');
    $r = $mReb($a, ['placa' => 'RBA1A39', 'exercicio' => 2024], $hoje('2026-01-02') + ['CRLV_VALIDA_EXERCICIO' => 'false']);
    carAfirmar('CRLV_VALIDA_EXERCICIO=false: exercicio 2024 aceito (como antes)', $pa($r) === true);
    $r = $mReb($a, ['placa' => 'RBA1A39', 'exercicio' => 2028], $hoje('2026-01-02') + ['CRLV_VALIDA_EXERCICIO' => 'false']);
    carAfirmar('CRLV_VALIDA_EXERCICIO=false: exercicio futuro continua barrado', $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_exercicio_futuro');

    $a = carAtendimento($amb, 'expedicao', 'exp_crlv', 'CVL1A30', $reb);
    $r = $mCrlv($a, ['placa' => 'CVL1A30', 'exercicio' => 2025], $hoje('2026-12-20'));
    carAfirmar('CRLV do cavalo final 0, exercicio 2025, 20/dez/2026 -> APROVADO', $pa($r) === true && (int) carRow($amb, $a['id'])['crlv_ano'] === 2025);
    $a = carAtendimento($amb, 'expedicao', 'exp_crlv', 'CVL1A29', $reb);
    $r = $mCrlv($a, ['placa' => 'CVL1A29', 'exercicio' => 2025], $hoje('2026-12-01'));
    carAfirmar('CRLV do cavalo final 9, exercicio 2025, 01/dez/2026 -> vencido, nada gravado', $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido' && carRow($amb, $a['id'])['crlv_ano'] === null);
    $r = $mCrlv($a, ['placa' => 'CVL1A29', 'exercicio' => 2025], $hoje('2026-11-30'));
    carAfirmar('CRLV do cavalo final 9 em 30/nov/2026 -> aprovado', $pa($r) === true);
    $a = carAtendimento($amb, 'recebimento', 'rec_crlv', 'CVL2B31', $reb);
    $r = $mCrlv($a, ['placa' => 'CVL2B31', 'exercicio' => 2025], $hoje('2026-08-01'));
    carAfirmar('recebimento: CRLV do cavalo final 1, 2025, 01/ago/2026 (prazo 31/jul) -> vencido', $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === 'crlv_vencido');

    // ============================================================
    hdSecao('C4. rotas VIO (VIO falso, relogio fixo): CRLV do cavalo e da carreta');
    // ============================================================
    $cenVio = [
        ['reboque final 0, 2025, 20/dez -> aprovado', 'crlv_reboque', 'CVA1A10', 'RVA1A20', 2025, '2026-12-20', true, null],
        ['reboque final 9, 2025, 20/dez -> crlv_vencido', 'crlv_reboque', 'CVA1A11', 'RVA1A29', 2025, '2026-12-20', false, 'crlv_vencido'],
        ['reboque final 9, 2025, 30/nov (dia do prazo) -> aprovado', 'crlv_reboque', 'CVA1A12', 'RVA1A39', 2025, '2026-11-30', true, null],
        ['reboque final 2, 2025, 01/ago (dia seguinte) -> crlv_vencido', 'crlv_reboque', 'CVA1A13', 'RVA1A42', 2025, '2026-08-01', false, 'crlv_vencido'],
        ['cavalo final 0, 2025, 20/dez -> aprovado', 'crlv', 'CVB1A30', 'CVB1A30', 2025, '2026-12-20', true, null],
        ['cavalo final 5, 2025, 01/out -> crlv_vencido', 'crlv', 'CVB1A35', 'CVB1A35', 2025, '2026-10-01', false, 'crlv_vencido'],
        ['cavalo final 5, 2025, 30/set -> aprovado', 'crlv', 'CVB1A45', 'CVB1A45', 2025, '2026-09-30', true, null],
        ['cavalo 2024 (ano-2) -> crlv_vencido mesmo em jan', 'crlv', 'CVB1A50', 'CVB1A50', 2024, '2026-01-02', false, 'crlv_vencido'],
        ['reboque 2027 futuro -> crlv_exercicio_futuro', 'crlv_reboque', 'CVA1A14', 'RVA1A60', 2027, '2026-12-20', false, 'crlv_exercicio_futuro'],
    ];
    foreach ($cenVio as [$nome, $doc, $placaCavalo, $placaDoc, $ex, $dia, $aprovar, $motivo]) {
        $ax = $doc === 'crlv_reboque'
            ? $novo('expedicao', 'exp_crlv_reboque', $placaCavalo)
            : carAtendimento($amb, 'expedicao', 'exp_crlv', $placaCavalo, $reb);
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $ax['id'], 'tipo' => $doc], null, $hoje($dia));
        $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $ax['id'], 'tipo' => $doc], $vio($placaDoc, $ex, 'SP'), $hoje($dia));
        $row = carRow($amb, $ax['id']);
        $pref = $doc === 'crlv_reboque' ? 'crlv_reboque' : 'crlv';
        if ($aprovar) {
            carAfirmar("VIO {$nome}: gravado ({$pref}_origem VIO_API_BR, ano {$ex})", $pa($r) === true && $row[$pref . '_origem_validacao'] === 'VIO_API_BR' && (int) $row[$pref . '_ano'] === $ex);
        } else {
            carAfirmar("VIO {$nome}: motivo_usuario {$motivo}, nada gravado", $pa($r) === false && ($dados($r)['motivo_usuario'] ?? null) === $motivo && $row[$pref . '_origem_validacao'] === 'NAO_VALIDADO' && $row[$pref . '_ano'] === null);
        }
    }

    // ============================================================
    hdSecao('C5. confirmacao (salvar-etapa) usa a placa do atendimento para o prazo');
    // ============================================================
    $conf = static fn (int $anoCrlv): array => ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $anoCrlv, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    $aC = carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'CNF1A30', ['ordem_coleta' => 'OC-X', 'exige_carreta' => 0]);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC['id'], 'etapa' => 'confirmacao', 'dados' => $conf(2025)], $hoje('2026-12-20'));
    carAfirmar('confirmacao: placa do atendimento final 0, crlv_ano 2025, 20/dez/2026 -> 200', $r['status'] === 200);
    $aC = carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'CNF1A39', ['ordem_coleta' => 'OC-X', 'exige_carreta' => 0]);
    $antes = carRow($amb, $aC['id']);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC['id'], 'etapa' => 'confirmacao', 'dados' => $conf(2025)], $hoje('2026-12-20'));
    carAfirmar('confirmacao: placa final 9, crlv_ano 2025, 20/dez/2026 -> 422 CRLV_VENCIDO com exercicio_informado/atual e nada gravado', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_VENCIDO' && ($r['json']['dados']['exercicio_informado'] ?? null) === 2025 && ($r['json']['dados']['exercicio_atual'] ?? null) === 2026 && carRow($amb, $aC['id']) === $antes);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC['id'], 'etapa' => 'confirmacao', 'dados' => $conf(2025)], $hoje('2026-11-30'));
    carAfirmar('confirmacao: placa final 9 no dia do prazo (30/nov/2026) -> 200', $r['status'] === 200);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $aC['id'], 'etapa' => 'confirmacao', 'dados' => $conf(2027)], $hoje('2026-12-20'));
    carAfirmar('confirmacao: exercicio futuro -> 422 CRLV_EXERCICIO_FUTURO', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CRLV_EXERCICIO_FUTURO');
} finally {
    \Util\Relogio::fixar(null);
    carPararTalent($mock);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_regras_documentos');
