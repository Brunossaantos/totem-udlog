<?php

/**
 * Teste da API GET public/api/sic-consulta-ordem.php (consulta de ordens de
 * coleta pelo SIC) via php-cgi, contra DOIS bancos QA descartaveis
 * `qa_qr_exclusivo_<hex>` (totem e externo de coletas) e storage temporario.
 * Nunca toca em udlog_totem nem no banco externo real; sem rede.
 * Hermetico: chave, limites e bancos sao SEMPRE fixados pelo teste.
 *
 * Uso: php tests/manual/teste_sic_consulta_ordem.php
 */
declare(strict_types=1);

require_once __DIR__ . '/qa_gestao_oc_infra.php';

use Util\OrdemColetaArquivoStorage;

$total = 0;
$falhas = 0;
function afirmar(string $d, bool $c): void
{
    global $total, $falhas;
    $total++;
    echo ($c ? 'OK   - ' : 'FALHA - ') . $d . "\n";
    if (!$c) {
        $falhas++;
    }
}

$cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi.exe';
if (!is_file($cgi)) {
    $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi';
}
if (!is_file($cgi)) {
    fwrite(STDERR, "php-cgi nao encontrado; abortando.\n");
    exit(2);
}
$raiz = dirname(__DIR__, 2);
$rota = $raiz . '/public/api/sic-consulta-ordem.php';
$chave = 'QA-' . bin2hex(random_bytes(24));
$logCgi = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_sic_cgi_' . bin2hex(random_bytes(4)) . '.log';

/**
 * @param array<string,mixed> $o metodo, query (string crua), auth (null = sem header), https, ip, chave_cfg
 *        (null = nao configurada), max_ordens, max_total, max_arquivo, mem (memory_limit), pico (arquivo), externo
 */
function chamar(array $o): array
{
    global $cgi, $raiz, $rota, $chave, $logCgi, $amb, $storage;
    $env = [
        'REDIRECT_STATUS' => '200',
        'REQUEST_METHOD' => $o['metodo'] ?? 'GET',
        'SCRIPT_FILENAME' => $rota,
        'SCRIPT_NAME' => '/api/sic-consulta-ordem.php',
        'QUERY_STRING' => $o['query'] ?? '',
        'REMOTE_ADDR' => $o['ip'] ?? '192.0.2.10',
        'QA_SIC_DB_TOTEM' => $amb['banco_totem'],
        'QA_SIC_DB_EXTERNO' => $o['externo'] ?? $amb['banco_externo'],
        'QA_SIC_STORAGE' => $storage,
        'QA_SIC_MAX_ORDENS' => (string) ($o['max_ordens'] ?? '5'),
        'QA_SIC_MAX_TOTAL' => (string) ($o['max_total'] ?? '10485760'),
        'QA_SIC_MAX_ARQUIVO' => (string) ($o['max_arquivo'] ?? '5242880'),
        'SystemRoot' => (string) getenv('SystemRoot'),
    ];
    if (($o['https'] ?? true) === true) {
        $env['HTTPS'] = 'on';
    }
    $cfg = array_key_exists('chave_cfg', $o) ? $o['chave_cfg'] : $chave;
    if ($cfg === null) {
        $env['QA_SIC_CHAVE_VAZIA'] = '1';
    } else {
        $env['QA_SIC_KEY'] = $cfg;
    }
    if (array_key_exists('auth', $o)) {
        if ($o['auth'] !== null) {
            $env['HTTP_AUTHORIZATION'] = $o['auth'];
        }
    } else {
        $env['HTTP_AUTHORIZATION'] = 'Bearer ' . $chave;
    }
    if (isset($o['pico'])) {
        $env['QA_SIC_PEAK_FILE'] = $o['pico'];
    }
    $cmd = [$cgi, '-q', '-d', 'auto_prepend_file=' . __DIR__ . '/qa_sic_consulta_prepend.php', '-d', 'display_errors=0',
        '-d', 'log_errors=1', '-d', 'error_log=' . $logCgi, '-d', 'memory_limit=' . ($o['mem'] ?? '256M')];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $raiz . '/public/api', $env);
    fclose($pipes[0]);
    $saida = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $status = 200;
    if (preg_match('/^Status:\s*(\d{3})/mi', $saida, $m) === 1) {
        $status = (int) $m[1];
    }
    $partes = preg_split("/\r?\n\r?\n/", $saida, 2);
    $corpo = $partes[1] ?? '';
    $json = json_decode($corpo, true);

    return ['status' => $status, 'cabecalhos' => $partes[0] ?? '', 'corpo' => $corpo, 'json' => is_array($json) ? $json : null,
        'ordens' => is_array($json['dados']['ordens'] ?? null) ? $json['dados']['ordens'] : []];
}

function agoraMenos(PDO $ext, string $intervalo): string
{
    return (string) $ext->query("SELECT DATE_FORMAT(DATE_SUB(NOW(), INTERVAL $intervalo), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
}

function nums(array $r): array
{
    return array_map(static fn (array $o): string => (string) $o['numero_ordem_coleta'], $r['ordens']);
}

function snapshot(PDO $ext): string
{
    $s = '';
    foreach (['tb_clientes', 'tb_ordens_coleta', 'tb_ordem_coleta_arquivos'] as $t) {
        $s .= $t . ':' . md5(json_encode($ext->query("SELECT * FROM $t ORDER BY id")->fetchAll(), JSON_PARTIAL_OUTPUT_ON_ERROR)) . ';';
    }

    return $s;
}

function arquivoOc(PDO $ext, OrdemColetaArquivoStorage $st, string $cnpj, string $numero, string $bytes, ?int $tamanhoDb = null, ?string $shaDb = null): string
{
    $rel = $st->gravar($cnpj, $numero, $bytes);
    $ext->prepare('INSERT INTO tb_ordem_coleta_arquivos (cnpj_cliente, numero_ordem_coleta, caminho_relativo, tamanho_bytes, sha256) VALUES (:c, :n, :p, :t, :h)')
        ->execute(['c' => $cnpj, 'n' => $numero, 'p' => $rel, 't' => $tamanhoDb ?? strlen($bytes), 'h' => $shaDb ?? hash('sha256', $bytes)]);

    return $rel;
}

$amb = null;
$storage = null;
try {
    $amb = ogCriarAmbiente();
    $ext = $amb['externo'];
    $tot = $amb['totem'];
    $storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_oc_storage_' . bin2hex(random_bytes(6));
    mkdir($storage, 0750, true);
    $st = new OrdemColetaArquivoStorage($storage);

    $cnpjA = '11222333000181';
    $cnpjB = '45997418000153';
    $cnpjT = '99888777000166';
    $cliA = ogCliente($ext, $cnpjA, 'CLIENTE ALFA QA SA');
    $cliB = ogCliente($ext, $cnpjB, 'CLIENTE BETA INATIVO QA', 'INATIVO');
    $cnhSecreta = '98765432100';
    $base = ['transportadora_nome' => 'TRANSP QA LTDA', 'transportadora_cnpj' => $cnpjT, 'motorista_nome_previsto' => 'MOTORISTA QA SILVA', 'cnh_prevista' => $cnhSecreta];
    $ord = static function (string $placa, string $num, int $cli = 0, ?string $criado = null, string $status = 'ATIVA', array $extra = []) use ($ext, $cliA, $base): int {
        return ogOrdem($ext, $cli ?: $cliA, $num, $status, $criado, $status === 'INATIVA' ? agoraMenos($ext, '1 HOUR') : null, array_merge($base, ['placa_prevista' => $placa], $extra));
    };

    // G1 janela / status / cliente inativo
    $ord('AAA1A11', 'OC-G1-9D', 0, agoraMenos($ext, '9 DAY'));
    $ord('AAA1A11', 'OC-G1-11D', 0, agoraMenos($ext, '11 DAY'));
    $ord('AAA1A11', 'OC-G1-INAT', 0, agoraMenos($ext, '1 DAY'), 'INATIVA');
    $ord('AAA1A11', 'OC-G1-CLI-INAT', $cliB, agoraMenos($ext, '2 DAY'));
    // G2 ordenacao com desempate (mesmo criado_em)
    $t = agoraMenos($ext, '3 DAY');
    $i1 = $ord('BBB2B22', 'OC-G2-A', 0, $t);
    $i2 = $ord('BBB2B22', 'OC-G2-B', 0, $t);
    $i3 = $ord('BBB2B22', 'OC-G2-C', 0, $t);
    $ord('BBB2B22', 'OC-G2-OLD', 0, agoraMenos($ext, '5 DAY'));
    $ord('BBB2B22', 'OC-G2-NEW', 0, agoraMenos($ext, '1 HOUR'));
    // G3 formatos de armazenamento
    $ord('CCC-3333', 'OC-G3-HIFEN');
    $ord('ddd4d44', 'OC-G3-MINUSC');
    // G4 PDFs
    $pdfOk = ocQaPdf(4096, 'ok');
    $ord('EEE5E55', 'OC-G4-OK', 0, agoraMenos($ext, '1 HOUR'));
    arquivoOc($ext, $st, $cnpjA, 'OC-G4-OK', $pdfOk);
    $ord('EEE5E55', 'OC-G4-SEM', 0, agoraMenos($ext, '2 HOUR'));
    $ord('EEE5E55', 'OC-G4-APAGADO', 0, agoraMenos($ext, '3 HOUR'));
    $relApagado = arquivoOc($ext, $st, $cnpjA, 'OC-G4-APAGADO', ocQaPdf(2048, 'apag'));
    @unlink($st->caminhoAbsoluto($relApagado));
    $ord('EEE5E55', 'OC-G4-SHA', 0, agoraMenos($ext, '4 HOUR'));
    arquivoOc($ext, $st, $cnpjA, 'OC-G4-SHA', ocQaPdf(2048, 'sha'), null, str_repeat('a', 64));
    $ord('EEE5E55', 'OC-G4-GRANDE', 0, agoraMenos($ext, '5 HOUR'));
    arquivoOc($ext, $st, $cnpjA, 'OC-G4-GRANDE', ocQaPdf(5242881, 'big'));
    // G4b: arquivo no disco maior que o limite, banco declara pequeno; e arquivo que nao e PDF
    $ord('III9I99', 'OC-G4B-MENTE', 0, agoraMenos($ext, '1 HOUR'));
    arquivoOc($ext, $st, $cnpjA, 'OC-G4B-MENTE', ocQaPdf(5242881, 'mente'), 1000);
    $ord('III9I99', 'OC-G4B-NAOPDF', 0, agoraMenos($ext, '2 HOUR'));
    arquivoOc($ext, $st, $cnpjA, 'OC-G4B-NAOPDF', 'NAO E PDF ' . str_repeat('x', 500));
    // G5 soma acima do teto (4 MiB cada; teto 10 MiB)
    foreach (['1', '2', '3'] as $k) {
        $ord('FFF6F66', 'OC-G5-' . $k, 0, agoraMenos($ext, $k . ' HOUR'));
        arquivoOc($ext, $st, $cnpjA, 'OC-G5-' . $k, ocQaPdf(4194304, 'g5' . $k));
    }
    // G6 mais de 5 ordens
    for ($k = 1; $k <= 7; $k++) {
        $ord('GGG7G77', 'OC-G6-' . $k, 0, agoraMenos($ext, $k . ' HOUR'));
    }
    // G7 memoria: 5 ordens com PDF de exatamente 5 MiB
    for ($k = 1; $k <= 5; $k++) {
        $ord('HHH8H88', 'OC-G7-' . $k, 0, agoraMenos($ext, $k . ' HOUR'));
        arquivoOc($ext, $st, $cnpjA, 'OC-G7-' . $k, ocQaPdf(5242880, 'g7' . $k));
    }
    // G8: campos nulos
    ogOrdem($ext, $cliA, 'OC-G8-NULOS', 'ATIVA', null, null, ['placa_prevista' => 'JJJ0J00']);

    $proibidos = [$cnhSecreta];
    $antes = snapshot($ext);
    $arquivosAntes = ocQaArquivos($storage . DIRECTORY_SEPARATOR . 'ordens_coleta');

    // ---- G1
    $r = chamar(['query' => 'placa=AAA1A11']);
    afirmar('G1: 200 com sucesso:true', $r['status'] === 200 && ($r['json']['sucesso'] ?? null) === true);
    afirmar('G1: janela 9 dias entra, 11 dias nao; INATIVA nao; cliente INATIVO entra; mais recente primeiro', nums($r) === ['OC-G1-CLI-INAT', 'OC-G1-9D']);
    afirmar('G1: total=2, total_encontradas=2, truncado=false', ($r['json']['dados']['total'] ?? null) === 2 && ($r['json']['dados']['total_encontradas'] ?? null) === 2 && ($r['json']['dados']['truncado'] ?? null) === false);
    afirmar('G1: cabecalhos Cache-Control no-store, nosniff, JSON utf-8, SEM CORS', stripos($r['cabecalhos'], 'Cache-Control: no-store') !== false && stripos($r['cabecalhos'], 'X-Content-Type-Options: nosniff') !== false && stripos($r['cabecalhos'], 'application/json') !== false && stripos($r['cabecalhos'], 'Access-Control-Allow') === false);
    $o = $r['ordens'][1] ?? [];
    afirmar('G1: campos da ordem exatamente os combinados, na ordem', array_keys($o) === ['numero_ordem_coleta', 'criado_em', 'transportadora', 'motorista_nome', 'placa', 'cliente', 'pdf']);
    afirmar('G1: transportadora/cliente com nome e cnpj; motorista e placa', ($o['transportadora'] ?? null) === ['nome' => 'TRANSP QA LTDA', 'cnpj' => $cnpjT] && ($o['cliente'] ?? null) === ['nome' => 'CLIENTE ALFA QA SA', 'cnpj' => $cnpjA] && ($o['motorista_nome'] ?? null) === 'MOTORISTA QA SILVA' && ($o['placa'] ?? null) === 'AAA1A11');
    afirmar('G1: criado_em ISO 8601 com fuso -03:00', preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}-03:00\z/D', (string) ($o['criado_em'] ?? '')) === 1);
    afirmar('G1: sem PDF => pdf.disponivel=false motivo nao_disponivel', ($o['pdf'] ?? null) === ['disponivel' => false, 'motivo' => 'nao_disponivel']);
    afirmar('G1: sem CNH, sem ids internos, sem caminho/storage no corpo', !str_contains($r['corpo'], $cnhSecreta) && stripos($r['corpo'], 'cnh') === false && !str_contains($r['corpo'], 'cliente_id') && !str_contains($r['corpo'], '"id"') && !str_contains($r['corpo'], 'email_recebido') && !str_contains($r['corpo'], 'caminho') && !str_contains($r['corpo'], basename($storage)) && !str_contains($r['corpo'], 'ordens_coleta'));

    // ---- G2
    $r = chamar(['query' => 'placa=BBB2B22']);
    afirmar('G2: ordenacao criado_em DESC, id DESC (desempate pelo id maior)', nums($r) === ['OC-G2-NEW', 'OC-G2-C', 'OC-G2-B', 'OC-G2-A', 'OC-G2-OLD']);

    // ---- G3 variacoes de placa
    foreach (['placa=aaa1a11', 'placa=AAA-1A11', 'placa=aaa-1a11'] as $q) {
        $r = chamar(['query' => $q]);
        afirmar("G3: $q => mesma resposta (2 ordens)", $r['status'] === 200 && nums($r) === ['OC-G1-CLI-INAT', 'OC-G1-9D']);
    }
    $r = chamar(['query' => 'placa=CCC3333']);
    afirmar('G3: placa armazenada com hifen (CCC-3333) e achada por CCC3333; resposta normalizada', nums($r) === ['OC-G3-HIFEN'] && ($r['ordens'][0]['placa'] ?? null) === 'CCC3333');
    $r = chamar(['query' => 'placa=ccc-3333']);
    afirmar('G3: ccc-3333 tambem acha', nums($r) === ['OC-G3-HIFEN']);
    $r = chamar(['query' => 'placa=DDD4D44']);
    afirmar('G3: placa armazenada em minuscula achada por maiuscula', nums($r) === ['OC-G3-MINUSC']);

    // ---- placas invalidas
    $invalidas = ['' => 'placa=', 'ausente' => '', '%' => 'placa=%25', '%%%%%%%' => 'placa=%25%25%25%25%25%25%25', '_' => 'placa=_', 'AB_1A11' => 'placa=AB_1A11', 'AAA%A11' => 'placa=AAA%25A11',
        '6 chars' => 'placa=AAA1A1', '8 chars' => 'placa=AAA1A112', 'array' => 'placa[]=AAA1A11', 'array assoc' => 'placa[x]=AAA1A11', 'unicode' => 'placa=%C3%81AA1A11', 'espaco' => 'placa=AAA%201A11',
        'hifen no fim' => 'placa=AAA1A11-', 'dois hifens' => 'placa=AA--1A11', 'curinga *' => 'placa=AAA*A11', 'nulo' => 'placa=AAA%001A1', 'maior' => 'placa=' . str_repeat('A', 300)];
    foreach ($invalidas as $rot => $q) {
        $r = chamar(['query' => $q]);
        afirmar("placa invalida ($rot) => 422 PLACA_INVALIDA, sem dados", $r['status'] === 422 && ($r['json']['codigo'] ?? null) === 'PLACA_INVALIDA' && ($r['json']['sucesso'] ?? null) === false && !isset($r['json']['dados']['ordens']));
    }

    // ---- sem ordem
    $r = chamar(['query' => 'placa=ZZZ9Z99']);
    afirmar('sem ordem => 200 total 0, total_encontradas 0, truncado false, ordens []', $r['status'] === 200 && ($r['json']['dados'] ?? null) === ['total' => 0, 'total_encontradas' => 0, 'truncado' => false, 'ordens' => []]);
    $r = chamar(['query' => 'placa=JJJ0J00']);
    $o = $r['ordens'][0] ?? [];
    afirmar('campos ausentes/NULL => null (transportadora, motorista, pdf nao disponivel)', ($o['transportadora'] ?? 0) === ['nome' => null, 'cnpj' => null] && array_key_exists('motorista_nome', $o) && $o['motorista_nome'] === null && ($o['pdf']['disponivel'] ?? null) === false);

    // ---- autenticacao
    $r = chamar(['query' => 'placa=AAA1A11', 'auth' => null]);
    afirmar('sem Authorization => 401 NAO_AUTORIZADO, sem ordens', $r['status'] === 401 && ($r['json']['codigo'] ?? null) === 'NAO_AUTORIZADO' && stripos($r['corpo'], 'OC-G1') === false);
    $r = chamar(['query' => 'placa=AAA1A11', 'auth' => 'Bearer chave-errada']);
    afirmar('chave errada => 401', $r['status'] === 401 && ($r['json']['codigo'] ?? null) === 'NAO_AUTORIZADO');
    $r = chamar(['query' => 'placa=AAA1A11', 'auth' => $chave]);
    afirmar('sem prefixo Bearer => 401', $r['status'] === 401);
    $r = chamar(['query' => 'placa=AAA1A11', 'chave_cfg' => null]);
    afirmar('chave nao configurada => 503 INDISPONIVEL (fail-closed), mesmo com Bearer', $r['status'] === 503 && ($r['json']['codigo'] ?? null) === 'INDISPONIVEL');
    $r = chamar(['query' => 'placa=AAA1A11', 'chave_cfg' => null, 'auth' => 'Bearer ']);
    afirmar('chave nao configurada + Bearer vazio => 503 (nao autoriza)', $r['status'] === 503);
    $r = chamar(['query' => 'placa=AAA1A11', 'https' => false]);
    afirmar('HTTP sem TLS => 403 HTTPS_OBRIGATORIO', $r['status'] === 403 && ($r['json']['codigo'] ?? null) === 'HTTPS_OBRIGATORIO');
    $r = chamar(['query' => 'placa=INVALIDA', 'auth' => 'Bearer x']);
    afirmar('autenticacao antes da validacao da placa (401 e nao 422)', $r['status'] === 401);

    // ---- metodos
    foreach (['POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS'] as $m) {
        $r = chamar(['metodo' => $m, 'query' => 'placa=AAA1A11']);
        afirmar("metodo $m => 405 com Allow: GET e sem ordens", $r['status'] === 405 && stripos($r['cabecalhos'], 'Allow: GET') !== false && ($m === 'HEAD' || ($r['json']['codigo'] ?? null) === 'METODO_NAO_PERMITIDO') && stripos($r['corpo'], 'OC-G1') === false);
    }

    // ---- PDF
    $r = chamar(['query' => 'placa=EEE5E55']);
    $m = [];
    foreach ($r['ordens'] as $o) {
        $m[$o['numero_ordem_coleta']] = $o['pdf'];
    }
    afirmar('G4: 5 ordens, todas com os dados mesmo sem PDF utilizavel', count($r['ordens']) === 5 && nums($r) === ['OC-G4-OK', 'OC-G4-SEM', 'OC-G4-APAGADO', 'OC-G4-SHA', 'OC-G4-GRANDE']);
    $p = $m['OC-G4-OK'] ?? [];
    $dec = base64_decode((string) ($p['base64'] ?? ''), true);
    afirmar('G4: PDF presente: base64 decodifica e confere com sha256, tamanho e conteudo original', ($p['disponivel'] ?? null) === true && $dec === $pdfOk && hash('sha256', (string) $dec) === ($p['sha256'] ?? '') && ($p['tamanho_bytes'] ?? 0) === strlen($pdfOk) && ($p['nome'] ?? '') === 'OC-G4-OK.pdf');
    afirmar('G4: pdf disponivel tem so as chaves combinadas', array_keys($p) === ['disponivel', 'nome', 'tamanho_bytes', 'sha256', 'base64']);
    afirmar('G4: sem registro => nao_disponivel', ($m['OC-G4-SEM'] ?? null) === ['disponivel' => false, 'motivo' => 'nao_disponivel']);
    afirmar('G4: arquivo apagado do disco => nao_disponivel', ($m['OC-G4-APAGADO'] ?? null) === ['disponivel' => false, 'motivo' => 'nao_disponivel']);
    afirmar('G4: sha256 divergente (adulterado) => nao_disponivel', ($m['OC-G4-SHA'] ?? null) === ['disponivel' => false, 'motivo' => 'nao_disponivel']);
    afirmar('G4: PDF > 5 MiB => limite_resposta (ordem permanece)', ($m['OC-G4-GRANDE'] ?? null) === ['disponivel' => false, 'motivo' => 'limite_resposta']);
    afirmar('G4: nenhum caminho de arquivo vaza', !str_contains($r['corpo'], '20260') && !str_contains($r['corpo'], $cnpjA . '/') && !str_contains($r['corpo'], '.tmp_'));
    $r = chamar(['query' => 'placa=III9I99']);
    $m = [];
    foreach ($r['ordens'] as $o) {
        $m[$o['numero_ordem_coleta']] = $o['pdf'];
    }
    afirmar('G4b: banco declara pequeno mas arquivo no disco > limite => nao_disponivel (nunca entrega)', ($m['OC-G4B-MENTE'] ?? null) === ['disponivel' => false, 'motivo' => 'nao_disponivel']);
    afirmar('G4b: arquivo sem %PDF- => nao_disponivel', ($m['OC-G4B-NAOPDF'] ?? null) === ['disponivel' => false, 'motivo' => 'nao_disponivel']);

    // ---- soma acima do teto
    $r = chamar(['query' => 'placa=FFF6F66']);
    $mot = array_map(static fn (array $o): string => ($o['pdf']['disponivel'] ?? false) ? 'pdf' : (string) ($o['pdf']['motivo'] ?? '?'), $r['ordens']);
    afirmar('G5: 3 PDFs de 4 MiB com teto de 10 MiB => 2 entregues, o 3o limite_resposta; 3 ordens', $mot === ['pdf', 'pdf', 'limite_resposta'] && nums($r) === ['OC-G5-1', 'OC-G5-2', 'OC-G5-3']);
    $somaEntregue = 0;
    foreach ($r['ordens'] as $o) {
        $somaEntregue += strlen((string) base64_decode((string) ($o['pdf']['base64'] ?? ''), true));
    }
    afirmar('G5: soma entregue <= teto', $somaEntregue === 8388608 && $somaEntregue <= 10485760);
    $r = chamar(['query' => 'placa=FFF6F66', 'max_total' => '4194304']);
    $mot = array_map(static fn (array $o): string => ($o['pdf']['disponivel'] ?? false) ? 'pdf' : (string) ($o['pdf']['motivo'] ?? '?'), $r['ordens']);
    afirmar('G5: teto configuravel via env (4 MiB exato) => 1 entregue', $mot === ['pdf', 'limite_resposta', 'limite_resposta']);

    // ---- mais de 5 ordens
    $r = chamar(['query' => 'placa=GGG7G77']);
    afirmar('G6: 7 ordens => retorna 5 mais recentes, total=5, total_encontradas=7, truncado=true', nums($r) === ['OC-G6-1', 'OC-G6-2', 'OC-G6-3', 'OC-G6-4', 'OC-G6-5'] && ($r['json']['dados']['total'] ?? null) === 5 && ($r['json']['dados']['total_encontradas'] ?? null) === 7 && ($r['json']['dados']['truncado'] ?? null) === true);
    $r = chamar(['query' => 'placa=GGG7G77', 'max_ordens' => '7']);
    afirmar('G6: teto configuravel (7) => 7 ordens, truncado=false', count($r['ordens']) === 7 && ($r['json']['dados']['truncado'] ?? null) === false);
    $r = chamar(['query' => 'placa=GGG7G77', 'max_ordens' => 'abc']);
    afirmar('G6: valor invalido de teto => padrao 5', count($r['ordens']) === 5);

    // ---- memoria
    $pico = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_sic_pico_' . bin2hex(random_bytes(4)) . '.txt';
    $r = chamar(['query' => 'placa=HHH8H88', 'max_total' => '52428800', 'mem' => '64M', 'pico' => $pico]);
    $picoReal = is_file($pico) ? array_map('intval', explode(' ', (string) file_get_contents($pico))) : [0, 0];
    $okPdf = 0;
    foreach ($r['ordens'] as $o) {
        $d = base64_decode((string) ($o['pdf']['base64'] ?? ''), true);
        if (($o['pdf']['disponivel'] ?? false) === true && is_string($d) && strlen($d) === 5242880 && hash('sha256', $d) === $o['pdf']['sha256']) {
            $okPdf++;
        }
    }
    afirmar('MEM: 5 ordens x PDF de 5 MiB (teto liberado a 50 MiB) com memory_limit=64M => 200, 5 PDFs integros', $r['status'] === 200 && $okPdf === 5);
    echo sprintf("INFO - pico de memoria (5 PDFs de 5 MiB): real=%.1f MiB, usado=%.1f MiB; resposta=%.1f MiB\n", $picoReal[0] / 1048576, $picoReal[1] / 1048576, strlen($r['corpo']) / 1048576);
    @unlink($pico);
    $r = chamar(['query' => 'placa=HHH8H88', 'mem' => '64M', 'pico' => $pico]);
    $picoPadrao = is_file($pico) ? array_map('intval', explode(' ', (string) file_get_contents($pico))) : [0, 0];
    $disp = count(array_filter($r['ordens'], static fn (array $o): bool => ($o['pdf']['disponivel'] ?? false) === true));
    afirmar('MEM: mesma placa com teto padrao 10 MiB => 2 PDFs entregues e 3 limite_resposta', $r['status'] === 200 && $disp === 2 && count($r['ordens']) === 5);
    echo sprintf("INFO - pico de memoria (teto padrao, 2 PDFs): real=%.1f MiB, usado=%.1f MiB\n", $picoPadrao[0] / 1048576, $picoPadrao[1] / 1048576);
    @unlink($pico);

    // ---- 429
    $ipRl = '198.51.100.77';
    for ($k = 0; $k < 10; $k++) {
        chamar(['query' => 'placa=AAA1A11', 'auth' => 'Bearer errada' . $k, 'ip' => $ipRl]);
    }
    $r = chamar(['query' => 'placa=AAA1A11', 'ip' => $ipRl]);
    afirmar('429 apos 10 falhas: MUITAS_TENTATIVAS + Retry-After, mesmo com chave correta', $r['status'] === 429 && ($r['json']['codigo'] ?? null) === 'MUITAS_TENTATIVAS' && stripos($r['cabecalhos'], 'Retry-After: 900') !== false && stripos($r['corpo'], 'OC-G1') === false);
    $r = chamar(['query' => 'placa=AAA1A11', 'ip' => '198.51.100.78']);
    afirmar('429 e por IP: outro IP continua 200', $r['status'] === 200);
    afirmar('rate limit em diretorio proprio (sic_consulta_ratelimit), sem tocar ordens_coleta_ratelimit', is_dir($storage . DIRECTORY_SEPARATOR . 'sic_consulta_ratelimit') && !is_dir($storage . DIRECTORY_SEPARATOR . 'ordens_coleta_ratelimit'));

    // ---- 500
    $r = chamar(['query' => 'placa=AAA1A11', 'externo' => 'qa_qr_exclusivo_00000000']);
    afirmar('banco externo indisponivel => 500 ERRO_INTERNO generico, sem vazar excecao/host/banco', $r['status'] === 500 && ($r['json']['codigo'] ?? null) === 'ERRO_INTERNO' && stripos($r['corpo'], 'SQLSTATE') === false && stripos($r['corpo'], 'qa_qr') === false && stripos($r['corpo'], 'PDO') === false);

    // ---- somente leitura
    $depois = snapshot($ext);
    afirmar('SOMENTE LEITURA: tb_clientes/tb_ordens_coleta/tb_ordem_coleta_arquivos identicos antes e depois (hash de todas as linhas, status e atualizado_em)', $antes === $depois);
    afirmar('SOMENTE LEITURA: PDFs em ordens_coleta/ identicos antes e depois', $arquivosAntes === ocQaArquivos($storage . DIRECTORY_SEPARATOR . 'ordens_coleta'));
    $statusDepois = $ext->query("SELECT SUM(status='ATIVA'), SUM(status='INATIVA'), COUNT(*) FROM tb_ordens_coleta")->fetchAll(PDO::FETCH_NUM)[0];
    afirmar('SOMENTE LEITURA: contagem de ordens inalterada (ATIVA/INATIVA)', (int) $statusDepois[2] === (int) $ext->query('SELECT COUNT(*) FROM tb_ordens_coleta')->fetchColumn() && (int) $statusDepois[1] === 1);

    // ---- logs sem PII
    $linhasLog = $tot->query('SELECT * FROM tb_log_sistema')->fetchAll();
    $textoLog = json_encode($linhasLog, JSON_PARTIAL_OUTPUT_ON_ERROR) . (is_file($logCgi) ? (string) file_get_contents($logCgi) : '');
    $cats = array_unique(array_map(static fn (array $l): string => (string) $l['categoria'], $linhasLog));
    sort($cats);
    afirmar('LOGS: registrou recusadas e erro da API SIC (e a indisponibilidade do banco)', in_array('sic_consulta_recusada', $cats, true) && in_array('sic_consulta_erro', $cats, true));
    $proibidos = array_merge($proibidos, [$chave, $cnpjA, $cnpjB, $cnpjT, 'CLIENTE ALFA', 'TRANSP QA', 'MOTORISTA QA', 'OC-G', 'AAA1A11', 'aaa1a11', 'AAA-1A11', 'BBB2B22', 'EEE5E55', 'INVALIDA', 'Bearer', 'errada']);
    $vazou = [];
    foreach ($proibidos as $p) {
        if (stripos($textoLog, (string) $p) !== false) {
            $vazou[] = strlen((string) $p) . 'ch';
        }
    }
    afirmar('LOGS: tb_log_sistema e error_log sem placa, CNPJ, nome, numero de ordem, CNH nem chave (vazou=' . implode(',', $vazou) . ')', $vazou === []);
    echo 'INFO - categorias no log: ' . implode(', ', $cats) . "\n";

    // ---- EXPLAIN com volume
    $ext->beginTransaction();
    $ins = $ext->prepare("INSERT INTO tb_ordens_coleta (numero_ordem_coleta, cliente_id, email_recebido_id, placa_prevista, status, criado_em) VALUES (:n, :c, 1, :p, :s, DATE_SUB(NOW(), INTERVAL :d DAY))");
    for ($k = 0; $k < 4000; $k++) {
        $ins->execute(['n' => 'FILL-' . $k, 'c' => $cliA, 'p' => 'F' . str_pad((string) ($k % 2500), 6, '0', STR_PAD_LEFT), 's' => $k % 3 === 0 ? 'INATIVA' : 'ATIVA', 'd' => $k % 40]);
    }
    $ext->commit();
    $ext->query('ANALYZE TABLE tb_ordens_coleta')->fetchAll();
    $plano = $ext->query("EXPLAIN SELECT oc.numero_ordem_coleta FROM tb_ordens_coleta oc INNER JOIN tb_clientes c ON c.id = oc.cliente_id
        LEFT JOIN tb_ordem_coleta_arquivos a ON a.cnpj_cliente = c.cnpj AND a.numero_ordem_coleta = oc.numero_ordem_coleta
        WHERE oc.placa_prevista IN ('F000001', 'F-000001') AND oc.status = 'ATIVA' AND oc.criado_em >= DATE_SUB(NOW(), INTERVAL 10 DAY)
        ORDER BY oc.criado_em DESC, oc.id DESC LIMIT 5")->fetchAll();
    echo 'INFO - EXPLAIN: ' . json_encode(array_map(static fn (array $l): array => ['table' => $l['table'], 'type' => $l['type'], 'key' => $l['key'], 'rows' => $l['rows']], $plano)) . "\n";
    $planoOc = array_values(array_filter($plano, static fn (array $l): bool => $l['table'] === 'oc'))[0] ?? [];
    afirmar('EXPLAIN: tb_ordens_coleta usa indice por placa (idx_ordens_placa_*), nao varre a tabela (type != ALL)', in_array($planoOc['key'] ?? '', ['idx_ordens_placa_status', 'idx_ordens_placa_prevista'], true) && ($planoOc['type'] ?? '') !== 'ALL');
    $r = chamar(['query' => 'placa=AAA1A11']);
    afirmar('com volume (4000 linhas extras) a resposta continua correta', nums($r) === ['OC-G1-CLI-INAT', 'OC-G1-9D']);
} catch (Throwable $e) {
    $falhas++;
    echo 'FALHA - excecao no teste: ' . get_class($e) . ' ' . $e->getMessage() . "\n";
} finally {
    ocQaLimpar(null, $storage);
    ogLimpar($amb);
    @unlink($logCgi);
}

echo "\nTotal: $total verificacoes, $falhas falha(s).\n";
exit($falhas === 0 ? 0 : 1);
