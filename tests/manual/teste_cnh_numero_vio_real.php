<?php

/**
 * Chave REAL do VIO para o numero da CNH ("N\u{00BA} Registro"): fluxo VIO -> avancar-etapa-documentos ->
 * confirmacao (Recebimento e Expedicao) e matching robusto da chave. Dados ficticios; banco qa_ descartavel.
 * Uso: php tests/manual/teste_cnh_numero_vio_real.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';

$amb = null;
try {
    $amb = carAmbiente('cnh_vio_real');
    $pdo = $amb['pdo'];
    $seq = 0;
    $NUM = '01234567890';
    $envConf = ['VEICULO_CARRETA_ATIVO' => 'false', 'CRLV_VALIDA_EXERCICIO' => 'false'];
    $chaveReal = "N\u{00BA} Registro";
    $vio = static fn (array $extra): array => [
        'ok' => true, 'estado_leitura' => 'completed', 'qr_type' => 'vio',
        'dados_leitura' => [
            'Nome' => 'JOAO DA SILVA', 'Nome Civil' => 'JOAO DA SILVA', 'CPF' => '529.982.247-25', 'Cat. Hab.' => 'AB',
            'Validade' => '31/12/2035', 'Número Validação CNH' => '99900011122', 'Número Formulário RENACH' => 'SP000000001',
        ] + $extra,
        'comparacao' => ['status' => 'pending', 'summary' => ['reliable' => false, 'mismatched' => 99]],
    ];
    $crlvOk = ['crlv_origem_validacao' => 'MANUAL', 'crlv_status_revisao' => 'PENDENTE_REVISAO', 'crlv_status_processamento' => 'CONCLUIDO', 'crlv_ano' => 2026, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];

    foreach (['recebimento', 'expedicao'] as $tipo) {
        $pre = $tipo === 'expedicao' ? 'exp' : 'rec';
        $base = $tipo === 'expedicao' ? ['ordem_coleta' => 'OC-X'] : ['cliente_nome' => 'CLIENTE QA', 'cliente_cnpj' => '11222333000181'];
        $seq++;
        $at = carAtendimento($amb, $tipo, $pre . '_cnh', 'VRL' . $seq . 'A' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT), $base);
        $id = $at['id'];
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $id, 'tipo' => 'cnh'], null);
        carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $id, 'tipo' => 'cnh'], $vio([$chaveReal => $NUM]));
        carAfirmar("{$tipo}: chave real 'Nº Registro' grava cnh_numero", carRow($amb, $id)['cnh_numero'] === $NUM);

        $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = '{$pre}_aguarde_documentos', placa = 'VRL{$seq}A0{$seq}' WHERE id_atendimento = :i")->execute(['i' => $id]);
        $set = [];
        foreach ($crlvOk as $c => $v) { $set[] = "`$c` = " . $pdo->quote((string) $v); }
        $pdo->exec('UPDATE tb_atendimento SET ' . implode(', ', $set) . ' WHERE id_atendimento = ' . (int) $id);
        $av = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $id], $envConf);
        $dc = $av['json']['dados']['dados_confirmacao'] ?? [];
        carAfirmar("{$tipo}: dados_confirmacao mostra o numero (status {$av['status']})", ($dc['cnh_numero'] ?? null) === $NUM);
        $dados = ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '52998224725', 'cnh_validade' => '2035-12-31', 'cnh_numero' => $dc['cnh_numero'] ?? '',
            'crlv_ano' => '2026', 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
        $c = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $dados], $envConf);
        carAfirmar("{$tipo}: confirmacao grava cnh_numero (status {$c['status']})", $c['status'] === 200 && carRow($amb, $id)['cnh_numero'] === $NUM);

        // somente "Numero Validacao CNH" / "Numero Formulario RENACH": NAO sao o numero da CNH
        $seq++;
        $at2 = carAtendimento($amb, $tipo, $pre . '_cnh', 'VRL' . $seq . 'B' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT), $base);
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $at2['id'], 'tipo' => 'cnh'], null);
        carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $at2['id'], 'tipo' => 'cnh'], $vio([]));
        carAfirmar("{$tipo}: Número Validação CNH / Formulário RENACH nao viram cnh_numero", carRow($amb, $at2['id'])['cnh_numero'] === null);
    }

    // matching robusto da chave (unidade)
    $ex = static fn (array $d): ?string => \Util\CnhNumero::extrairDeLeitura($d);
    $variantes = ["N\u{00BA} Registro", "N\u{00B0} Registro", "\u{2116} Registro", "No Registro", "N. Registro", "N\u{006F}\u{0301} Registro", "  nº   registro ", "NO REGISTRO"];
    foreach ($variantes as $k) {
        carAfirmar('variante aceita: ' . bin2hex($k), $ex([$k => $NUM]) === $NUM);
    }
    foreach (['Número Validação CNH', 'Número Formulário RENACH', 'Numero Registro Foo', 'Registro', 'Nº Registro Extra', 'No'] as $k) {
        carAfirmar('chave NAO aceita: ' . $k, $ex([$k => $NUM]) === null);
    }
    carAfirmar('valor invalido (letras) -> null', $ex(["N\u{00BA} Registro" => 'ABC123']) === null);
    carAfirmar('valor 11 digitos com zero a esquerda', $ex(["N\u{00BA} Registro" => '07610110566']) === '07610110566');
    carAfirmar('leitura sem a chave -> null', $ex(['Nome' => 'X']) === null);
} catch (\Throwable $e) {
    echo 'ERRO: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    if ($amb !== null) { hdDestruirAmbiente($amb); }
}
hdEncerrar("teste_cnh_numero_vio_real");
