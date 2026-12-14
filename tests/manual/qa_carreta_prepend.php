<?php

/**
 * auto_prepend_file das suites da demanda tipo-veiculo/carreta (2026-12):
 * forca, em TODO subprocesso PHP/CGI das suites teste_carreta_*, o banco QA
 * descartavel (DB_NAME e GESTAO_COLETAS_DB_NAME = o mesmo banco qa_), o
 * STORAGE_PATH temporario, o Talent apontado para localhost e os interruptores
 * de ambiente que cada cenario precisa. O Dotenv imutavel NAO sobrescreve chaves
 * ja presentes em $_ENV, entao nada aqui cai no .env local (udlog_totem, Talent
 * real, banco externo real).
 *
 * Fail-closed: sem QA_CARRETA_DB valido (qa_ + minusculas/digitos/_), ou com
 * TALENT apontando para host que nao seja 127.0.0.1/localhost, o processo aborta
 * antes de qualquer conexao.
 *
 * Interruptores por cenario: variaveis de ambiente QA_CARRETA_ENV_<NOME>=<valor>
 * viram $_ENV[<NOME>]. O valor especial __VAZIO__ vira '' (variavel vazia nao e
 * confiavel no CGI do Windows; '' e o mesmo caminho de codigo de "ausente").
 *
 * Tambem define getallheaders() se o SAPI nao tiver (php-cgi tem; CLI nao).
 */
$qaDb = getenv('QA_CARRETA_DB');
if ($qaDb === false || preg_match('/\Aqa_[a-z0-9_]{3,60}\z/', $qaDb) !== 1 || $qaDb === 'udlog_totem') {
    fwrite(STDERR, "QA prepend carreta: QA_CARRETA_DB ausente ou invalido; abortando.\n");
    exit(3);
}
$qaTalentUrl = getenv('QA_CARRETA_TALENT_URL');
if ($qaTalentUrl === false || !in_array(parse_url($qaTalentUrl, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "QA prepend carreta: QA_CARRETA_TALENT_URL ausente ou nao-local; abortando.\n");
    exit(3);
}
$qaPares = [
    'DB_NAME' => $qaDb,
    'GESTAO_COLETAS_DB_NAME' => $qaDb,
    'TALENT_API_URL' => $qaTalentUrl,
    'TALENT_API_KEY' => 'chave-falsa-qa',
    'VIO_API_BR_BASE_URL' => 'https://127.0.0.1:9',
    'VIO_API_BR_API_KEY' => 'chave-falsa-qa',
    'IMPRESSAO_LOCAL_URL' => 'http://127.0.0.1:9',
    'SIC_API_URL' => 'http://127.0.0.1:9',
    'SIC_API_TOKEN' => 'token-falso-qa',
    'SIC_ENVIO_ATIVO' => 'false',
];
$qaStorage = getenv('QA_CARRETA_STORAGE');
if ($qaStorage !== false && $qaStorage !== '') {
    $qaPares['STORAGE_PATH'] = $qaStorage;
}
foreach (getenv() as $qaChave => $qaValor) {
    if (strpos($qaChave, 'QA_CARRETA_ENV_') === 0) {
        $qaPares[substr($qaChave, strlen('QA_CARRETA_ENV_'))] = $qaValor === '__VAZIO__' ? '' : $qaValor;
    }
}
if (!in_array(parse_url((string) $qaPares['SIC_API_URL'], PHP_URL_HOST), ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "QA prepend carreta: SIC_API_URL nao-local; abortando.\n");
    exit(3);
}
foreach ($qaPares as $qaChave => $qaValor) {
    $_ENV[$qaChave] = $qaValor;
    $_SERVER[$qaChave] = $qaValor;
}
$qaHoje = getenv('QA_CARRETA_HOJE');
if ($qaHoje !== false && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $qaHoje) === 1) {
    require_once __DIR__ . '/../../util/Relogio.php';
    \Util\Relogio::fixar(new \DateTimeImmutable($qaHoje));
}
unset($qaHoje);
if (!function_exists('getallheaders')) {
    function getallheaders(): array
    {
        $h = [];
        foreach ($_SERVER as $k => $v) {
            if (strpos($k, 'HTTP_') === 0) {
                $h[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))))] = $v;
            }
        }
        return $h;
    }
}
unset($qaDb, $qaTalentUrl, $qaPares, $qaStorage, $qaChave, $qaValor);
