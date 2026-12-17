<?php

/**
 * auto_prepend_file do teste da API de consulta de ordens do SIC
 * (teste_sic_consulta_ordem.php): forca, em TODO subprocesso PHP/CGI, os DOIS
 * bancos QA descartaveis `qa_qr_exclusivo_<hex>` (totem e externo de coletas),
 * o STORAGE_PATH temporario e a configuracao da API. Fail-closed: sem nome QA
 * valido o processo aborta antes de qualquer conexao (nunca cai em
 * udlog_totem nem no banco externo real). Opcionalmente grava o pico de
 * memoria do processo em QA_SIC_PEAK_FILE ao terminar.
 */
$qaTotem = getenv('QA_SIC_DB_TOTEM');
$qaExterno = getenv('QA_SIC_DB_EXTERNO');
foreach ([$qaTotem, $qaExterno] as $nome) {
    if ($nome === false || preg_match('/\Aqa_qr_exclusivo_[a-f0-9]{8}\z/', $nome) !== 1) {
        fwrite(STDERR, "QA prepend SIC: banco QA ausente ou invalido; abortando.\n");
        exit(3);
    }
}
$_ENV['DB_NAME'] = $_SERVER['DB_NAME'] = $qaTotem;
$_ENV['GESTAO_COLETAS_DB_NAME'] = $_SERVER['GESTAO_COLETAS_DB_NAME'] = $qaExterno;

$qaStorage = getenv('QA_SIC_STORAGE');
if ($qaStorage !== false && $qaStorage !== '') {
    $_ENV['STORAGE_PATH'] = $_SERVER['STORAGE_PATH'] = $qaStorage;
}

foreach ([
    'QA_SIC_KEY' => 'SIC_CONSULTA_ORDEM_API_KEY',
    'QA_SIC_MAX_ORDENS' => 'SIC_CONSULTA_ORDEM_MAX_ORDENS',
    'QA_SIC_MAX_TOTAL' => 'SIC_CONSULTA_ORDEM_MAX_BYTES_TOTAL',
    'QA_SIC_MAX_ARQUIVO' => 'ORDEM_COLETA_ANEXO_MAX_BYTES',
] as $de => $para) {
    $v = getenv($de);
    if ($v !== false) {
        $_ENV[$para] = $_SERVER[$para] = $v;
    }
}
if (getenv('QA_SIC_CHAVE_VAZIA') === '1') {
    $_ENV['SIC_CONSULTA_ORDEM_API_KEY'] = $_SERVER['SIC_CONSULTA_ORDEM_API_KEY'] = '';
}

$qaPico = getenv('QA_SIC_PEAK_FILE');
if ($qaPico !== false && $qaPico !== '') {
    register_shutdown_function(static function () use ($qaPico): void {
        @file_put_contents($qaPico, memory_get_peak_usage(true) . ' ' . memory_get_peak_usage(false));
    });
}
unset($qaTotem, $qaExterno, $qaStorage, $nome, $de, $para, $v, $qaPico);
