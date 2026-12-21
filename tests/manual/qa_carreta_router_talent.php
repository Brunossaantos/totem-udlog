<?php

/**
 * Router do mock LOCAL do Talent das suites teste_carreta_* (php -S 127.0.0.1).
 * Captura o corpo JSON de cada POST em QA_TALENT_CAPTURAS (uma linha por
 * requisicao) e responde sucesso {nrRegAcesso}. NUNCA e a URL real do Talent.
 */
$arquivo = getenv('QA_TALENT_CAPTURAS');
$corpo = (string) file_get_contents('php://input');
if (is_string($arquivo) && $arquivo !== '') {
    $d = json_decode($corpo, true);
    // remove os anexos (base64 grandes) da captura; o resto do payload fica integral
    if (is_array($d)) {
        foreach (['anexosGZip'] as $k) {
            if (isset($d[$k]) && is_array($d[$k])) {
                $d[$k] = array_map(static fn ($a) => is_array($a) ? ['nome' => $a['nome'] ?? null, 'prefixo_base64' => substr((string) ($a['valueBase64'] ?? ''), 0, 4)] : null, $d[$k]);
            }
        }
        $d['_caminho'] = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    }
    file_put_contents($arquivo, json_encode($d ?? ['_ilegivel' => true]) . "\n", FILE_APPEND | LOCK_EX);
}
header('Content-Type: application/json; charset=utf-8');
http_response_code(200);
echo json_encode(['nrRegAcesso' => 'SENHA-QA-1', 'msg' => null]);
