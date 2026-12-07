<?php

/**
 * Suite QA da tolerancia de CNH vencida e do limite de 60 caracteres do nome (pacote
 * tipo-veiculo/carreta, 2026-12):
 *   - CNH_TOLERANCIA_DIAS (padrao 30; 0 desliga; so 1 a 3 digitos; invalido/vazio cai em 30):
 *     preencher-manual e leitura VIO com 0, 1, 29, 30 e 31 dias de vencimento; mensagem; gate
 *     do avancar (cnhAprovada) e dados_confirmacao (cnh_dias_vencida / cnh_tolerancia_dias);
 *   - nome do motorista (preencher-manual e confirmacao) e do ajudante com 60 e 61 caracteres
 *     (multibyte conta por caractere); CPF do ajudante com 11 digitos.
 * A tolerancia e a regra "art. 162, V, CTB" do pacote e esta PENDENTE de confirmacao com o dono
 * do produto (ver .env.example): estes testes fixam o comportamento ATUAL (30 dias, inclusive).
 *
 * SEGURANCA: banco qa_ descartavel + storage temporario; VIO FALSO por factory; prepend
 * fail-closed. Nunca toca em udlog_totem. Uso: php tests/manual/teste_carreta_cnh_nome.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';

$amb = null;
try {
    $amb = carAmbiente('carreta_cnh');
    $pdo = $amb['pdo'];
    $erro = static fn (array $r): string => (string) ($r['json']['erro'] ?? '');
    $dados = static fn (array $r): array => is_array($r['json']['dados'] ?? null) ? $r['json']['dados'] : [];
    $hoje = new DateTimeImmutable('today');
    $iso = static fn (int $diasVencida): string => $hoje->modify('-' . $diasVencida . ' days')->format('Y-m-d');
    $br = static fn (int $diasVencida): string => $hoje->modify('-' . $diasVencida . ' days')->format('d/m/Y');
    $seq = 0;
    $novo = static function (string $etapa = 'exp_cnh', array $extra = []) use ($amb, &$seq): array {
        $seq++;

        return carAtendimento($amb, 'expedicao', $etapa, 'TOL' . $seq . 'A' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT), $extra);
    };
    $cnh = static fn (array $at, string $validade, array $env = [], string $nome = 'JOAO DA SILVA') => carDoc($amb, 'preencher-manual', ['id_atendimento' => $at['id'], 'tipo' => 'cnh', 'nome' => $nome, 'cpf' => '11144477735', 'validade' => $validade], $env);

    // ============================================================
    hdSecao('1. tolerancia padrao (30 dias): fronteira 0, 1, 29, 30, 31 (preencher-manual)');
    // ============================================================
    foreach ([-5 => 'valida (vence em 5 dias)', 0 => 'vence HOJE (0 dias)', 1 => '1 dia vencida', 29 => '29 dias vencida', 30 => '30 dias vencida (limite inclusivo)'] as $dias => $nome) {
        $at = $novo();
        $r = $cnh($at, $br($dias));
        $d = $dados($r);
        $row = carRow($amb, $at['id']);
        carAfirmar("CNH {$nome}: APROVADA e gravada (validade, origem MANUAL)", $r['status'] === 200 && ($d['pode_avancar'] ?? null) === true && $row['cnh_validade'] === $iso($dias) && $row['cnh_origem_validacao'] === 'MANUAL');
        if ($dias >= 1) {
            carAfirmar("CNH {$nome}: resposta informa cnh_vencida_dias={$dias}", ($d['cnh_vencida_dias'] ?? null) === $dias);
        } else {
            carAfirmar("CNH {$nome}: sem cnh_vencida_dias (nao esta vencida)", !array_key_exists('cnh_vencida_dias', $d));
        }
    }
    foreach ([31 => '31 dias vencida', 90 => '90 dias vencida', 3650 => '10 anos vencida'] as $dias => $nome) {
        $at = $novo();
        $r = $cnh($at, $br($dias));
        $d = $dados($r);
        $row = carRow($amb, $at['id']);
        carAfirmar("CNH {$nome}: REPROVADA, nada gravado", $r['status'] === 200 && ($d['pode_avancar'] ?? null) === false && $row['cnh_validade'] === null && $row['cnh_origem_validacao'] === 'NAO_VALIDADO');
        carAfirmar("CNH {$nome}: mensagem cita os dias vencidos, o art. 162 do CTB e o limite de 30 dias", str_contains((string) ($d['motivo'] ?? ''), "ha {$dias} dias") && str_contains((string) ($d['motivo'] ?? ''), 'art. 162') && str_contains((string) ($d['motivo'] ?? ''), 'ate 30 dias'));
    }
    $at = $novo();
    $r = $cnh($at, $iso(29));
    carAfirmar('validade em ISO (AAAA-MM-DD) tambem aceita (29 dias)', ($dados($r)['pode_avancar'] ?? null) === true);
    $at = $novo();
    $r = $cnh($at, '31/02/2030');
    carAfirmar('data inexistente (31/02/2030) -> reprovada (nao e tratada como tolerada)', ($dados($r)['pode_avancar'] ?? null) === false && carRow($amb, $at['id'])['cnh_validade'] === null);
    $at = $novo();
    $r = $cnh($at, 'amanha');
    carAfirmar('data ilegivel -> reprovada', ($dados($r)['pode_avancar'] ?? null) === false);

    // ============================================================
    hdSecao('2. CNH_TOLERANCIA_DIAS: 0 / invalido / 1 a 3 digitos');
    // ============================================================
    $casos = [
        // valor => [dias aprovados, dias reprovados, tolerancia efetiva]
        '0' => [[0], [1, 29], 0],
        '5' => [[0, 5], [6, 30], 5],
        '45' => [[44, 45], [46], 45],
        '030' => [[30], [31], 30],
        '999' => [[500, 999], [1000], 999],
        '' => [[30], [31], 30],
        'abc' => [[30], [31], 30],
        '-5' => [[30], [31], 30],
        '1000' => [[30], [31], 30],
        '1.5' => [[30], [31], 30],
        ' 30' => [[30], [31], 30],
        '30 ' => [[30], [31], 30],
        '3e1' => [[30], [31], 30],
    ];
    foreach ($casos as $valor => [$aprov, $reprov, $efetivo]) {
        $rotulo = 'CNH_TOLERANCIA_DIAS=' . var_export((string) $valor, true) . ' (efetivo ' . $efetivo . ')';
        $ok = true;
        foreach ($aprov as $dias) {
            $at = $novo();
            $d = $dados($cnh($at, $br($dias), ['CNH_TOLERANCIA_DIAS' => (string) $valor]));
            $ok = $ok && ($d['pode_avancar'] ?? null) === true;
        }
        carAfirmar("{$rotulo}: aprova " . implode('/', $aprov) . ' dias', $ok);
        $ok = true;
        foreach ($reprov as $dias) {
            $at = $novo();
            $d = $dados($cnh($at, $br($dias), ['CNH_TOLERANCIA_DIAS' => (string) $valor]));
            $ok = $ok && ($d['pode_avancar'] ?? null) === false;
        }
        carAfirmar("{$rotulo}: reprova " . implode('/', $reprov) . ' dias', $ok);
    }
    $at = $novo();
    $d = $dados($cnh($at, $br(3), ['CNH_TOLERANCIA_DIAS' => '0']));
    carAfirmar('tolerancia 0: mensagem simples "CNH vencida" (sem art. 162 / sem numero de dias)', ($d['motivo'] ?? null) === 'CNH vencida');
    $at = $novo();
    $d = $dados($cnh($at, $br(0), ['CNH_TOLERANCIA_DIAS' => '0']));
    carAfirmar('tolerancia 0: CNH que vence HOJE ainda e valida', ($d['pode_avancar'] ?? null) === true);
    $at = $novo();
    $d = $dados($cnh($at, $br(9), ['CNH_TOLERANCIA_DIAS' => '7']));
    carAfirmar('tolerancia 7: mensagem cita 9 dias e o limite de 7 dias', str_contains((string) ($d['motivo'] ?? ''), 'ha 9 dias') && str_contains((string) ($d['motivo'] ?? ''), 'ate 7 dias'));

    // ============================================================
    hdSecao('3. leitura VIO (QR) da CNH respeita a tolerancia');
    // ============================================================
    $vioCnh = static fn (string $validade): array => [
        'ok' => true, 'estado_leitura' => 'completed', 'qr_type' => 'vio',
        'dados_leitura' => ['Nome' => 'JOAO DA SILVA', 'CPF' => '52998224725', 'Validade' => $validade],
        'comparacao' => ['status' => 'pending', 'summary' => ['reliable' => false, 'mismatched' => 99]],
    ];
    foreach ([29 => true, 30 => true, 31 => false] as $dias => $aprova) {
        $at = $novo();
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $at['id'], 'tipo' => 'cnh'], null);
        $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $at['id'], 'tipo' => 'cnh'], $vioCnh($iso($dias)));
        $d = $dados($r);
        $row = carRow($amb, $at['id']);
        if ($aprova) {
            carAfirmar("VIO: CNH {$dias} dias vencida -> APROVADA (origem VIO_API_BR, validade gravada)", ($d['pode_avancar'] ?? null) === true && $row['cnh_origem_validacao'] === 'VIO_API_BR' && $row['cnh_validade'] === $iso($dias));
        } else {
            carAfirmar("VIO: CNH {$dias} dias vencida -> REPROVADA (motivo_usuario cnh_vencida, nada aprovado)", ($d['pode_avancar'] ?? null) === false && ($d['motivo_usuario'] ?? null) === 'cnh_vencida' && $row['cnh_origem_validacao'] === 'NAO_VALIDADO');
        }
    }
    $at = $novo();
    carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $at['id'], 'tipo' => 'cnh'], null, ['CNH_TOLERANCIA_DIAS' => '0']);
    $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $at['id'], 'tipo' => 'cnh'], $vioCnh($iso(1)), ['CNH_TOLERANCIA_DIAS' => '0']);
    carAfirmar('VIO com CNH_TOLERANCIA_DIAS=0: 1 dia vencida -> reprovada', ($dados($r)['pode_avancar'] ?? null) === false && ($dados($r)['motivo_usuario'] ?? null) === 'cnh_vencida');

    // ============================================================
    hdSecao('4. gate do avancar e dados_confirmacao (dias vencidos e tolerancia)');
    // ============================================================
    $ano = (int) date('Y');
    $docsOk = static fn (string $validade): array => ['cnh_origem_validacao' => 'MANUAL', 'cnh_validade' => $validade, 'motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '11144477735', 'crlv_origem_validacao' => 'MANUAL', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO', 'ordem_coleta' => 'OC-T', 'id_tipo_veiculo' => $amb['tipo']['Truck'], 'exige_carreta' => 0, 'veiculo_tipo_talent' => 'Truck'];
    $at = $novo('exp_aguarde_documentos', $docsOk($iso(10)));
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $at['id']]);
    $dc = $r['json']['dados']['dados_confirmacao'] ?? [];
    carAfirmar('CNH 10 dias vencida: gate libera e dados_confirmacao traz cnh_dias_vencida="10" e cnh_tolerancia_dias="30"', $r['status'] === 200 && ($dc['cnh_dias_vencida'] ?? null) === '10' && ($dc['cnh_tolerancia_dias'] ?? null) === '30');
    $at = $novo('exp_aguarde_documentos', $docsOk($iso(30)));
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $at['id']]);
    carAfirmar('CNH exatamente 30 dias vencida: gate libera', $r['status'] === 200 && ($r['json']['dados']['dados_confirmacao']['cnh_dias_vencida'] ?? null) === '30');
    $at = $novo('exp_aguarde_documentos', $docsOk($iso(31)));
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $at['id']]);
    carAfirmar('CNH 31 dias vencida: gate BLOQUEIA (400 documentos pendentes) e a etapa nao muda', $r['status'] === 400 && str_contains($erro($r), 'documentos pendentes') && carRow($amb, $at['id'])['etapa_atual'] === 'exp_aguarde_documentos');
    $at = $novo('exp_aguarde_documentos', $docsOk($iso(31)));
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $at['id']], ['CNH_TOLERANCIA_DIAS' => '40']);
    carAfirmar('CNH 31 dias com tolerancia 40: gate libera e dados_confirmacao traz tolerancia "40"', $r['status'] === 200 && ($r['json']['dados']['dados_confirmacao']['cnh_tolerancia_dias'] ?? null) === '40');
    $at = $novo('exp_aguarde_documentos', $docsOk($hoje->modify('+400 days')->format('Y-m-d')));
    $r = carAt($amb, 'avancar-etapa-expedicao', ['id_atendimento' => $at['id']]);
    carAfirmar('CNH valida (futura): cnh_dias_vencida="0"', $r['status'] === 200 && ($r['json']['dados']['dados_confirmacao']['cnh_dias_vencida'] ?? null) === '0');
    $at = $novo('exp_confirmacao', $docsOk($iso(31)));
    $r = carAt($amb, 'finalizar', ['id_atendimento' => $at['id']]);
    carAfirmar('finalizar com CNH 31 dias vencida -> 400 documentos obrigatorios (gate repete a tolerancia)', $r['status'] === 400 && str_contains($erro($r), 'Documentos obrigatorios'));

    // ============================================================
    hdSecao('5. nome do motorista: 60 e 61 caracteres (preencher-manual e confirmacao)');
    // ============================================================
    // nomes variados (uma sequencia de caracteres repetidos, ex. AAAA, e tratada como placeholder pelo DocumentoRn)
    $mkNome = static fn (int $n, string $base = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'): string => mb_substr(str_repeat($base, 20), 0, $n);
    $n60 = $mkNome(60);
    $n61 = $mkNome(61);
    $at = $novo();
    $d = $dados($cnh($at, $br(-100), [], $n60));
    carAfirmar('preencher-manual: nome com 60 caracteres -> APROVADO e gravado inteiro', ($d['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['motorista_nome'] === $n60);
    $at = $novo();
    $r = $cnh($at, $br(-100), [], $n61);
    $d = $dados($r);
    carAfirmar('preencher-manual: nome com 61 caracteres -> REPROVADO com motivo "maximo 60 caracteres"', $r['status'] === 200 && ($d['pode_avancar'] ?? null) === false && str_contains((string) ($d['motivo'] ?? ''), '60 caracteres'));
    carAfirmar('preencher-manual 61: nada gravado (motorista_nome NULL, CNH nao validada)', carRow($amb, $at['id'])['motorista_nome'] === null && carRow($amb, $at['id'])['cnh_origem_validacao'] === 'NAO_VALIDADO');
    $acentos60 = $mkNome(60, 'ÇÃÕÉÍÚ');
    $at = $novo();
    $d = $dados($cnh($at, $br(-100), [], $acentos60));
    carAfirmar('preencher-manual: 60 caracteres MULTIBYTE (120 bytes) -> aprovado (conta caracteres, nao bytes)', ($d['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['motorista_nome'] === $acentos60);
    $at = $novo();
    $d = $dados($cnh($at, $br(-100), [], $mkNome(61, 'ÇÃÕÉÍÚ')));
    carAfirmar('preencher-manual: 61 caracteres multibyte -> reprovado', ($d['pode_avancar'] ?? null) === false);
    $at = $novo();
    $d = $dados($cnh($at, $br(-100), [], '  ' . $n60 . '  '));
    carAfirmar('preencher-manual: 60 caracteres com espacos nas bordas (trim) -> aprovado', ($d['pode_avancar'] ?? null) === true && carRow($amb, $at['id'])['motorista_nome'] === $n60);

    $conf = static fn (string $nome): array => ['motorista_nome' => $nome, 'motorista_cpf' => '11144477735', 'cnh_validade' => '31/12/2035', 'crlv_ano' => $ano, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
    $novaConf = static fn (): array => carAtendimento($amb, 'expedicao', 'exp_confirmacao', 'NM' . random_int(10000, 99999), ['ordem_coleta' => 'OC-N']);
    $c = $novaConf();
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => $conf($n60)]);
    carAfirmar('confirmacao: nome com 60 caracteres -> 200 e gravado', $r['status'] === 200 && carRow($amb, $c['id'])['motorista_nome'] === $n60);
    $c = $novaConf();
    $antes = carRow($amb, $c['id']);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => $conf($n61)]);
    carAfirmar('confirmacao: nome com 61 caracteres -> 422 CONFIRMACAO_INCOMPLETA apontando motorista_nome (maximo de 60)', $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'CONFIRMACAO_INCOMPLETA' && in_array('motorista_nome', $r['json']['dados']['campos'] ?? [], true) && str_contains(implode(' ', $r['json']['dados']['rotulos'] ?? []), '60 caracteres'));
    carAfirmar('confirmacao 61: nada gravado', carRow($amb, $c['id']) === $antes);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => $conf($acentos60)]);
    carAfirmar('confirmacao: 60 caracteres multibyte -> 200', $r['status'] === 200);
    $r = carAt($amb, 'salvar-etapa', ['id_atendimento' => $c['id'], 'etapa' => 'confirmacao', 'dados' => $conf('')]);
    carAfirmar('confirmacao: nome vazio -> 422 CONFIRMACAO_INCOMPLETA', $r['status'] === 422 && in_array('motorista_nome', $r['json']['dados']['campos'] ?? [], true));

    // ============================================================
    hdSecao('6. ajudante: nome 60/61 caracteres e CPF de 11 digitos');
    // ============================================================
    $aj = static fn (array $at, mixed $nome, mixed $cpf) => carAt($amb, 'salvar-etapa', ['id_atendimento' => $at['id'], 'etapa' => 'ajudante', 'dados' => ['nome' => $nome, 'cpf' => $cpf]]);
    $c = $novaConf();
    $r = $aj($c, $n60, '52998224725');
    $row = carRow($amb, $c['id']);
    carAfirmar('ajudante: nome com 60 caracteres e CPF valido -> 200 e gravado', $r['status'] === 200 && $row['ajudante_nome'] === $n60 && $row['ajudante_cpf'] === '52998224725' && (int) $row['possui_ajudante'] === 1);
    $c = $novaConf();
    $r = $aj($c, $n61, '52998224725');
    carAfirmar('ajudante: nome com 61 caracteres -> 422 "ate 60 caracteres" e nada gravado', $r['status'] === 422 && str_contains($erro($r), 'ate 60 caracteres') && carRow($amb, $c['id'])['ajudante_nome'] === null);
    $r = $aj($c, $mkNome(60, 'ÇÃÕÉÍÚ'), '52998224725');
    carAfirmar('ajudante: 60 caracteres multibyte -> 200', $r['status'] === 200);
    $c = $novaConf();
    foreach (['10 digitos' => '5299822472', '12 digitos' => '529982247251', 'letras' => 'abcdefghijk', 'vazio com nome' => ''] as $nome => $cpf) {
        $r = $aj($c, 'MARIA SOUZA', $cpf);
        carAfirmar("ajudante: CPF {$nome} -> 422 e nada gravado", $r['status'] === 422 && carRow($amb, $c['id'])['ajudante_cpf'] === null);
    }
    $r = $aj($c, 'MARIA SOUZA', '529.982.247-25');
    carAfirmar('ajudante: CPF com pontuacao (11 digitos) -> 200 e gravado so com digitos', $r['status'] === 200 && carRow($amb, $c['id'])['ajudante_cpf'] === '52998224725');
    $r = $aj($c, '', '52998224725');
    carAfirmar('ajudante: CPF sem nome -> 422', $r['status'] === 422);
    $r = $aj($c, ['MARIA'], '52998224725');
    carAfirmar('ajudante: nome nao-string (array) -> 422', $r['status'] === 422);
    $r = $aj($c, "MARIA\x07SOUZA", '52998224725');
    carAfirmar('ajudante: nome com caractere de controle -> 422', $r['status'] === 422);
    $r = $aj($c, null, null);
    carAfirmar('ajudante: nome e CPF nulos -> 200 (remove o ajudante)', $r['status'] === 200 && carRow($amb, $c['id'])['ajudante_nome'] === null && carRow($amb, $c['id'])['ajudante_cpf'] === null);
} finally {
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_cnh_nome');
