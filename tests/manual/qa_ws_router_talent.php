<?php

/**
 * Router do mock LOCAL do Talent (php -S 127.0.0.1) da suite teste_integracao_log_webservice. NUNCA e o Talent real.
 * Captura (em QA_WS_CAPTURAS, uma linha JSON por requisicao): caminho, header Authorization, tamanho do corpo e, de
 * cada anexo, so nome e os 24 primeiros caracteres do valueBase64 (para a suite provar que o base64 nao foi gravado).
 * Responde conforme o modo gravado em QA_WS_MODO (arquivo; relido a cada requisicao).
 */
$capturas = getenv('QA_WS_CAPTURAS');
$arquivoModo = getenv('QA_WS_MODO');
$modo = is_string($arquivoModo) && is_file($arquivoModo) ? trim((string) file_get_contents($arquivoModo)) : 'ok';
$corpo = (string) file_get_contents('php://input');

if (is_string($capturas) && $capturas !== '') {
    $d = json_decode($corpo, true);
    $anexos = [];
    foreach (is_array($d) && is_array($d['anexosGZip'] ?? null) ? $d['anexosGZip'] : [] as $a) {
        if (is_array($a)) {
            $anexos[] = ['nome' => $a['nome'] ?? null, 'prefixo' => substr((string) ($a['valueBase64'] ?? ''), 0, 24), 'tamanho' => strlen((string) ($a['valueBase64'] ?? ''))];
        }
    }
    file_put_contents($capturas, json_encode([
        'caminho' => parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH),
        'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        'bytes' => strlen($corpo),
        'anexos' => $anexos,
        'json_valido' => is_array($d),
    ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json; charset=utf-8');
switch ($modo) {
    case 'aspnet_400':
        http_response_code(400);
        echo json_encode(['type' => 'https://tools.ietf.org/html/rfc7231#section-6.5.1', 'title' => 'One or more validation errors occurred.', 'status' => 400, 'errors' => ['reboque.rntc' => ['reboque.rntc is required']], 'traceId' => '00-abc-def-00']);
        break;
    case 'html_500':
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        echo '<html><body><h1>500 - Erro interno</h1><script>alert("x")</script></body></html>';
        break;
    case 'sem_registro':
        http_response_code(200);
        echo json_encode(['msg' => 'ok sem nrRegAcesso']);
        break;
    case 'grande':
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        echo str_repeat('Çã ', 70000);
        break;
    case 'grande_500':
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        echo '<pre>' . str_repeat('X', 200000) . '</pre>';
        break;
    case 'latin1_500':
        http_response_code(500);
        header('Content-Type: text/plain; charset=iso-8859-1');
        echo "Falha de valida\xE7\xE3o \xE9 inv\xE1lida";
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
