<?php

/**
 * Fluxo completo do numero da CNH (Recebimento e Expedicao), na ordem real do totem:
 * leitura VIO (com e sem "No Registro") -> avancar-etapa-documentos -> confirmacao -> ajudante -> releitura.
 * Banco qa_ descartavel; VIO falso. Uso: php tests/manual/teste_cnh_numero_fluxo_completo.php
 */

require_once __DIR__ . '/qa_carreta_infra.php';

$amb = null;
try {
    $amb = carAmbiente('cnh_fluxo');
    $pdo = $amb['pdo'];
    $seq = 0;
    $NUM = '98765432109';
    $envConf = ['VEICULO_CARRETA_ATIVO' => 'false', 'CRLV_VALIDA_EXERCICIO' => 'false'];
    $vio = static fn (array $extra): array => [
        'ok' => true, 'estado_leitura' => 'completed', 'qr_type' => 'vio',
        'dados_leitura' => ['Nome' => 'JOAO DA SILVA', 'CPF' => '52998224725', 'Validade' => '2035-12-31'] + $extra,
        'comparacao' => ['status' => 'pending', 'summary' => ['reliable' => false, 'mismatched' => 99]],
    ];
    $crlvOk = ['crlv_origem_validacao' => 'MANUAL', 'crlv_status_revisao' => 'PENDENTE_REVISAO', 'crlv_status_processamento' => 'CONCLUIDO', 'crlv_ano' => 2026, 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];

    foreach (['recebimento', 'expedicao'] as $tipo) {
        $pre = $tipo === 'expedicao' ? 'exp' : 'rec';
        $base = $tipo === 'expedicao' ? ['ordem_coleta' => 'OC-X'] : ['cliente_nome' => 'CLIENTE QA', 'cliente_cnpj' => '11222333000181'];
        $seq++;
        $at = carAtendimento($amb, $tipo, $pre . '_cnh', 'FLU' . $seq . 'A' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT), $base);
        $id = $at['id'];
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $id, 'tipo' => 'cnh'], null);
        $r = carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $id, 'tipo' => 'cnh'], $vio(['No Registro' => $NUM]));
        carAfirmar("{$tipo}: leitura VIO grava cnh_numero", carRow($amb, $id)['cnh_numero'] === $NUM);

        $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = '{$pre}_aguarde_documentos', placa = 'FLU{$seq}A0{$seq}' WHERE id_atendimento = :i")->execute(['i' => $id]);
        $set = [];
        foreach ($crlvOk as $c => $v) { $set[] = "`$c` = " . $pdo->quote((string) $v); }
        $pdo->exec('UPDATE tb_atendimento SET ' . implode(', ', $set) . ' WHERE id_atendimento = ' . (int) $id);
        $av = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $id], $envConf);
        $dc = $av['json']['dados']['dados_confirmacao'] ?? [];
        carAfirmar("{$tipo}: dados_confirmacao devolve o numero lido (status {$av['status']})", ($dc['cnh_numero'] ?? null) === $NUM);

        // o totem reenvia o que esta no campo da tela (preenchido a partir de dados_confirmacao)
        $dados = ['motorista_nome' => 'JOAO DA SILVA', 'motorista_cpf' => '52998224725', 'cnh_validade' => '2035-12-31', 'cnh_numero' => $dc['cnh_numero'] ?? '',
            'crlv_ano' => '2026', 'crlv_uf' => 'SP', 'crlv_rntc' => '12345678', 'crlv_tipo_veiculo' => 'CAMINHAO'];
        $c = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'confirmacao', 'dados' => $dados], $envConf);
        $row = carRow($amb, $id);
        carAfirmar("{$tipo}: confirmacao mantem o numero (status {$c['status']})", $c['status'] === 200 && $row['cnh_numero'] === $NUM);
        carAfirmar("{$tipo}: origem VIO preservada", $row['cnh_origem_validacao'] === 'VIO_API_BR');

        $aj = carAt($amb, 'salvar-etapa', ['id_atendimento' => $id, 'etapa' => 'ajudante', 'dados' => ['nome' => 'MARIA SOUZA', 'cpf' => '11144477735']], $envConf);
        carAfirmar("{$tipo}: ajudante nao altera o numero (status {$aj['status']})", carRow($amb, $id)['cnh_numero'] === $NUM);

        // CNH digitada na confirmacao quando a leitura nao trouxe numero
        $seq++;
        $at2 = carAtendimento($amb, $tipo, $pre . '_cnh', 'FLU' . $seq . 'B' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT), $base);
        carRunnerDoc($amb, 'iniciar-processamento', ['id_atendimento' => $at2['id'], 'tipo' => 'cnh'], null);
        carRunnerDoc($amb, 'status-processamento', ['id_atendimento' => $at2['id'], 'tipo' => 'cnh'], $vio([]));
        $pdo->prepare("UPDATE tb_atendimento SET etapa_atual = '{$pre}_aguarde_documentos' WHERE id_atendimento = :i")->execute(['i' => $at2['id']]);
        $pdo->exec('UPDATE tb_atendimento SET ' . implode(', ', $set) . ' WHERE id_atendimento = ' . (int) $at2['id']);
        $av2 = carAt($amb, 'avancar-etapa-documentos', ['id_atendimento' => $at2['id']], $envConf);
        carAfirmar("{$tipo}: sem No Registro -> dados_confirmacao.cnh_numero vazio (status {$av2['status']})", ($av2['json']['dados']['dados_confirmacao']['cnh_numero'] ?? null) === '');
        $c2 = carAt($amb, 'salvar-etapa', ['id_atendimento' => $at2['id'], 'etapa' => 'confirmacao', 'dados' => ['cnh_numero' => $NUM] + $dados], $envConf);
        carAfirmar("{$tipo}: digitado na confirmacao e gravado (status {$c2['status']})", carRow($amb, $at2['id'])['cnh_numero'] === $NUM);
    }
} catch (\Throwable $e) {
    echo 'ERRO: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    if ($amb !== null) { hdDestruirAmbiente($amb); }
}
hdEncerrar("teste_cnh_numero_fluxo_completo");
