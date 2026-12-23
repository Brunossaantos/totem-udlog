<?php

/**
 * Router do mock LOCAL do Talent (php -S 127.0.0.1) da suite teste_sic_envio_unico.
 * Captura o corpo JSON (sem os anexos base64) em QA_TALENT_CAPTURAS e responde conforme o
 * modo gravado em QA_TALENT_MODO (arquivo; relido a cada requisicao). NUNCA e o Talent real.
 */
$capturas = getenv('QA_TALENT_CAPTURAS');
$arquivoModo = getenv('QA_TALENT_MODO');
$modo = is_string($arquivoModo) && is_file($arquivoModo) ? trim((string) file_get_contents($arquivoModo)) : 'ok';
$corpo = (string) file_get_contents('php://input');

if (is_string($capturas) && $capturas !== '') {
    $d = json_decode($corpo, true);
    if (is_array($d)) {
        foreach (['anexosGZip'] as $k) {
            if (isset($d[$k]) && is_array($d[$k])) {
                $d[$k] = array_map(static fn ($a) => is_array($a) ? ['nome' => $a['nome'] ?? null, 'prefixo_base64' => substr((string) ($a['valueBase64'] ?? ''), 0, 4)] : null, $d[$k]);
            }
        }
    }
    file_put_contents($capturas, json_encode($d ?? ['_ilegivel' => true], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json; charset=utf-8');
switch ($modo) {
    case 'erro_500':
        http_response_code(500);
        echo json_encode(['erro' => 'falha simulada']);
        break;
    case 'erro_400':
        http_response_code(400);
        echo json_encode(['msg' => 'validacao simulada']);
        break;
    case 'sem_registro':
        http_response_code(200);
        echo json_encode(['msg' => 'ok sem nrRegAcesso']);
        break;
    case 'lento':
        header('Content-Length: 500');
        http_response_code(200);
        echo '{"nrRegAcesso":"SENHA-TRUNCADA"';
        break;
    default:
        http_response_code(200);
        echo json_encode(['nrRegAcesso' => 'SENHA-QA-1', 'msg' => null]);
}
