<?php

/**
 * Contrato front<->back da demanda carreta/tipo Talent. Captura as respostas REAIS (php-cgi + rota
 * public/api/atendimento.php, BD qa_ descartavel via qa_carreta_infra) de `tipos-veiculo` e
 * `salvar-tipo-talent` e as entrega ao harness Node (carreta_contrato_front_back.js), que roda o
 * app.js real (puppeteer) contra elas. Nunca toca udlog_totem; Talent nao e chamado.
 * Uso: php tests/manual/teste_carreta_contrato_front_back.php
 */
require_once __DIR__ . '/qa_carreta_infra.php';

$amb = null;
$arquivo = null;
try {
    $amb = carAmbiente('carreta_contrato_fb');
    $T = $amb['tipo'];
    $comCarreta = ['exige_carreta' => 1, 'placa_reboque' => 'REB1A23', 'id_tipo_veiculo' => $T['CAVALO + CARRETA'], 'tipo_veiculo_nome' => 'CAVALO + CARRETA'];
    $semCarreta = ['exige_carreta' => 0, 'id_tipo_veiculo' => $T['TRUCK'], 'tipo_veiculo_nome' => 'TRUCK'];

    $capturar = static function (string $acao, array $pedido, ?string $token = null) use ($amb): array {
        $r = carApi($amb, 'atendimento', $acao, $token ?? $amb['token'], $pedido);

        return ['pedido' => $pedido, 'status' => $r['status'], 'corpo' => $r['corpo']];
    };

    $cap = [];
    $atC = carAtendimento($amb, 'expedicao', 'exp_crlv_reboque', 'CTR1A23', $comCarreta);
    $cap['carreta']['tipos-veiculo'] = $capturar('tipos-veiculo', []);
    $cap['carreta']['tipos-veiculo']['pedido'] = null;
    $cap['carreta']['salvar-tipo-talent'] = $capturar('salvar-tipo-talent', ['id_atendimento' => $atC['id'], 'veiculo_tipo' => 'CAVALO', 'reboque_tipo' => 'CARRETA']);

    $atS = carAtendimento($amb, 'expedicao', 'exp_crlv', 'CTR2B34', $semCarreta);
    $cap['semcarreta']['tipos-veiculo'] = $cap['carreta']['tipos-veiculo'];
    $cap['semcarreta']['salvar-tipo-talent'] = $capturar('salvar-tipo-talent', ['id_atendimento' => $atS['id'], 'veiculo_tipo' => 'TRUCK']);

    // erro real: atendimento ja gravado, fora do estado em que o tipo pode ser alterado (reenvio)
    $atE = carAtendimento($amb, 'expedicao', 'exp_dados', 'CTR3C45', $semCarreta);
    $cap['erro']['salvar-tipo-talent'] = $capturar('salvar-tipo-talent', ['id_atendimento' => $atE['id'], 'veiculo_tipo' => 'TRUCK']);

    hdSecao('Premissas da captura (backend real)');
    $c1 = json_decode($cap['carreta']['salvar-tipo-talent']['corpo'], true);
    $c2 = json_decode($cap['semcarreta']['salvar-tipo-talent']['corpo'], true);
    $c3 = json_decode($cap['carreta']['tipos-veiculo']['corpo'], true);
    carAfirmar('salvar-tipo-talent (com carreta) = 200 {sucesso:true, dados:{veiculo_tipo:CAVALO, reboque_tipo:CARRETA}}', $cap['carreta']['salvar-tipo-talent']['status'] === 200 && ($c1['sucesso'] ?? null) === true && ($c1['dados'] ?? null) === ['veiculo_tipo' => 'CAVALO', 'reboque_tipo' => 'CARRETA']);
    carAfirmar('salvar-tipo-talent (sem carreta) = 200 {sucesso:true, dados:{veiculo_tipo:TRUCK, reboque_tipo:""}}', $cap['semcarreta']['salvar-tipo-talent']['status'] === 200 && ($c2['dados'] ?? null) === ['veiculo_tipo' => 'TRUCK', 'reboque_tipo' => '']);
    carAfirmar('tipos-veiculo = 200 com tipos_veiculo_talent e tipos_reboque_talent nao vazios', $cap['carreta']['tipos-veiculo']['status'] === 200 && ($c3['dados']['tipos_veiculo_talent'] ?? []) !== [] && ($c3['dados']['tipos_reboque_talent'] ?? []) !== []);
    carAfirmar('erro real capturado e envelope {sucesso:false, erro} com 4xx', $cap['erro']['salvar-tipo-talent']['status'] >= 400 && (json_decode($cap['erro']['salvar-tipo-talent']['corpo'], true)['sucesso'] ?? null) === false);

    $arquivo = $amb['tmp'] . DIRECTORY_SEPARATOR . 'capturas_contrato.json';
    file_put_contents($arquivo, json_encode($cap, JSON_UNESCAPED_UNICODE));

    hdSecao('app.js real x respostas reais (node + puppeteer)');
    $saida = [];
    $rc = 1;
    exec('node ' . escapeshellarg(__DIR__ . '/carreta_contrato_front_back.js') . ' ' . escapeshellarg($arquivo) . ' 2>&1', $saida, $rc);
    foreach ($saida as $l) {
        echo '    ' . $l . "\n";
        if (str_starts_with($l, 'OK   - ')) {
            hdAfirmar('[js] ' . substr($l, 7), true);
        } elseif (str_starts_with($l, 'FALHA - ')) {
            hdAfirmar('[js] ' . substr($l, 8), false);
        }
    }
    carAfirmar('harness JS terminou com codigo 0', $rc === 0);
} finally {
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_carreta_contrato_front_back');
