<?php

/**
 * Router do mock LOCAL do SIC (php -S 127.0.0.1) da suite teste_sic_envio_unico.
 * Captura metodo, caminho, header X-Api-Token e corpo JSON de CADA requisicao em
 * QA_SIC_CAPTURAS (uma linha por requisicao) e responde conforme o modo gravado em
 * QA_SIC_MODO (arquivo; relido a cada requisicao). NUNCA e a URL real do SIC.
 */
$capturas = getenv('QA_SIC_CAPTURAS');
$arquivoModo = getenv('QA_SIC_MODO');
$modo = is_string($arquivoModo) && is_file($arquivoModo) ? trim((string) file_get_contents($arquivoModo)) : 'ok';
$bruto = (string) file_get_contents('php://input');

if (is_string($capturas) && $capturas !== '') {
    $token = $_SERVER['HTTP_X_API_TOKEN'] ?? null;
    $registro = [
        'metodo' => $_SERVER['REQUEST_METHOD'] ?? '',
        'caminho' => parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH),
        'query' => parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY),
        'token_header' => $token,
        'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        'content_type' => $_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? null),
        'token_no_corpo' => is_string($token) && $token !== '' && str_contains($bruto, $token),
        'corpo_cru' => $bruto,
        'corpo' => json_decode($bruto, true),
    ];
    file_put_contents($capturas, json_encode($registro, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json; charset=utf-8');
$erro = static function (int $http, string $codigo, string $texto = 'erro simulado'): void {
    http_response_code($http);
    echo json_encode(['sucesso' => false, 'codigo' => $codigo, 'erro' => $texto]);
};

switch ($modo) {
    case 'ok':
        http_response_code(200);
        echo json_encode(['sucesso' => true, 'dados' => ['id_fac' => '720999', 'numero_pre_entrada' => '158305', 'ja_existia' => false, 'simulacao' => false, 'avisos' => []]]);
        break;
    case 'ok_ja_existia':
        http_response_code(200);
        echo json_encode(['sucesso' => true, 'dados' => ['id_fac' => '720999', 'numero_pre_entrada' => '158305', 'ja_existia' => true, 'simulacao' => false, 'avisos' => ['Motorista Fulano criado']]]);
        break;
    case '400':
        $erro(400, 'MOTORISTA_INVALIDO', 'motorista.nrCNH ausente de Fulano 12345678901');
        break;
    case '401':
        $erro(401, 'NAO_AUTORIZADO', 'Token invalido.');
        break;
    case '404':
        $erro(404, 'PRE_ENTRADA_NAO_ENCONTRADA');
        break;
    case '409':
        $erro(409, 'PRE_ENTRADA_AMBIGUA');
        break;
    case '422':
        $erro(422, 'CLIENTE_NAO_CADASTRADO');
        break;
    case '500':
        $erro(500, 'ERRO_INTERNO');
        break;
    case '503':
        $erro(503, 'BANCO_INDISPONIVEL');
        break;
    case 'codigo_desconhecido':
        $erro(400, 'CODIGO_QUE_NAO_EXISTE');
        break;
    case 'ilegivel':
        http_response_code(200);
        echo 'isto nao e JSON {{{';
        break;
    case 'html_502':
        http_response_code(502);
        header('Content-Type: text/html');
        echo '<html>Bad gateway</html>';
        break;
    case 'sucesso_false':
        http_response_code(200);
        echo json_encode(['sucesso' => false, 'codigo' => 'ERRO_INTERNO', 'erro' => 'x']);
        break;
    case 'vazio_200':
        http_response_code(200);
        break;
    case 'lento':
        sleep(11);
        http_response_code(200);
        echo json_encode(['sucesso' => true, 'dados' => ['id_fac' => '1', 'ja_existia' => false, 'simulacao' => false, 'avisos' => []]]);
        break;
    default:
        $erro(500, 'ERRO_INTERNO', 'modo desconhecido');
}
