<?php

/**
 * Infra compartilhada das suites teste_carreta_* (demanda tipo-veiculo/carreta,
 * 2026-12). Regras NAO negociaveis (mesmo padrao de hardening_helpers.php):
 *   - SO banco `qa_`-prefixado DESCARTAVEL (qaDbCriar -> sql/schema.sql) e
 *     STORAGE temporario proprio; nunca o banco/storage do .env;
 *   - subprocessos (php-cgi e runner CLI) recebem o banco por QA_CARRETA_DB e o
 *     prepend qa_carreta_prepend.php (fail-closed) sobrepoe DB_NAME,
 *     GESTAO_COLETAS_DB_NAME, STORAGE_PATH e TALENT_API_URL antes do Dotenv;
 *   - o Talent e SEMPRE um `php -S` local (127.0.0.1) que captura o corpo da
 *     requisicao; nunca a URL real; VIO e sempre falso (factory) ou inalcancavel.
 * Este arquivo nao comeca com "_": fica versionado.
 */

require_once __DIR__ . '/hardening_helpers.php';

/** Cria banco qa_ + storage + totem (empresa 1) + tipos de veiculo de teste. */
function carAmbiente(string $prefixo): array
{
    $amb = hdCriarAmbiente($prefixo);
    $pdo = $amb['pdo'];
    // Defesa em profundidade no PROCESSO PAI: qualquer Conexao::obter()/LogSistema indireto
    // cai no banco qa_ (nunca em udlog_totem), e o Talent/VIO ficam inalcancaveis.
    $_ENV['DB_NAME'] = $amb['banco'];
    $_ENV['GESTAO_COLETAS_DB_NAME'] = $amb['banco'];
    $_ENV['STORAGE_PATH'] = $amb['storage'];
    $_ENV['TALENT_API_URL'] = 'http://127.0.0.1:9';
    $_ENV['TALENT_CHECKIN_ATIVO'] = 'false';
    $_ENV['VIO_API_BR_BASE_URL'] = 'https://127.0.0.1:9';
    $pdo->exec("INSERT INTO tb_empresa (nome, cnpj) VALUES ('Maua I', '14706199000182')");
    $amb['totem'] = hdCriarTotem($pdo, 'CAR' . strtoupper(bin2hex(random_bytes(2))));
    $pdo->prepare('UPDATE tb_totem SET id_empresa = 1 WHERE id_totem = :t')->execute(['t' => $amb['totem']]);
    $amb['token'] = (string) $pdo->query('SELECT token_api FROM tb_totem WHERE id_totem = ' . $amb['totem'])->fetchColumn();
    $amb['outro_totem'] = hdCriarTotem($pdo, 'OUT' . strtoupper(bin2hex(random_bytes(2))));
    $amb['outro_token'] = (string) $pdo->query('SELECT token_api FROM tb_totem WHERE id_totem = ' . $amb['outro_totem'])->fetchColumn();

    $ins = $pdo->prepare('INSERT INTO tb_tipo_veiculos (tipo_veiculo, veiculo_tipo_talent, reboque_tipo_talent, qtd_placas, ordem, status) VALUES (:n, :v, :r, :q, :o, :s)');
    $tipos = [
        'TRUCK'             => ['TRUCK', null, 1, 10, 1],
        'CAVALO + CARRETA'  => ['CAVALO', 'CARRETA', 2, 20, 1],
        'BITREM'            => ['CAVALO', 'BITREM', 2, 30, 1],
        'RODOTREM 4 PLACAS' => ['CAVALO', 'RODOTREM', 4, 40, 1],
        'CARRETA INATIVA'   => ['CAVALO', 'CARRETA', 2, 50, 0],
        'QTD ZERO'          => ['X', null, 0, 60, 1],
    ];
    $amb['tipo'] = [];
    foreach ($tipos as $nome => [$v, $r, $q, $o, $s]) {
        $ins->execute(['n' => $nome, 'v' => $v, 'r' => $r, 'q' => $q, 'o' => $o, 's' => $s]);
        $amb['tipo'][$nome] = (int) $pdo->lastInsertId();
    }
    $amb['tmp'] = $amb['dir_tmp'];
    @mkdir($amb['tmp'], 0777, true);

    return $amb;
}

function carAfirmar(string $d, bool $c): void
{
    hdAfirmar($d, $c);
}

/** Atendimento direto no banco (campos extras opcionais) numa etapa/tipo. */
function carAtendimento(array $amb, string $tipo, string $etapa, string $placa, array $extra = [], ?int $idTotem = null): array
{
    $at = hdCriarAtendimento($amb, $idTotem ?? $amb['totem'], $placa, 'em_andamento', $etapa, $tipo);
    if ($extra !== []) {
        $sets = [];
        $bind = ['id' => $at['id']];
        foreach ($extra as $col => $val) {
            if (preg_match('/\A[a-z_]+\z/', $col) !== 1) {
                throw new \InvalidArgumentException('coluna invalida');
            }
            $sets[] = "`{$col}` = :{$col}";
            $bind[$col] = $val;
        }
        $amb['pdo']->prepare('UPDATE tb_atendimento SET ' . implode(', ', $sets) . ' WHERE id_atendimento = :id')->execute($bind);
    }

    return $at;
}

/**
 * Chama public/api/<script>.php via php-cgi (rota REAL, com Auth\Totem).
 * $env = interruptores por cenario (NOME => valor; '__VAZIO__' = ausente/vazio).
 *
 * @return array{status:int, json:?array, corpo:string}
 */
function carApi(array $amb, string $script, string $acao, ?string $token, array|string $corpo, array $env = [], string $metodo = 'POST'): array
{
    return carApiAguardar(carApiIniciar($amb, $script, $acao, $token, $corpo, $env, $metodo));
}

/** Inicia a chamada CGI sem bloquear (para corridas deterministicas com lock). */
function carApiIniciar(array $amb, string $script, string $acao, ?string $token, array|string $corpo, array $env = [], string $metodo = 'POST'): array
{
    $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi.exe';
    if (!is_file($cgi)) {
        $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi';
    }
    $raiz = dirname(__DIR__, 2);
    $rota = $raiz . '/public/api/' . $script . '.php';
    $txt = is_array($corpo) ? json_encode($corpo, JSON_UNESCAPED_UNICODE) : $corpo;
    $tmp = tempnam(sys_get_temp_dir(), 'qa_car_body_');
    file_put_contents($tmp, $txt);
    $e = [
        'REDIRECT_STATUS' => '200', 'REQUEST_METHOD' => $metodo, 'SCRIPT_FILENAME' => $rota,
        'SCRIPT_NAME' => '/api/' . $script . '.php', 'QUERY_STRING' => 'acao=' . rawurlencode($acao),
        'CONTENT_TYPE' => 'application/json', 'CONTENT_LENGTH' => (string) strlen($txt), 'REMOTE_ADDR' => '192.0.2.10',
        'HTTPS' => 'on',
        'QA_CARRETA_DB' => $amb['banco'], 'QA_CARRETA_STORAGE' => $amb['storage'],
        'QA_CARRETA_TALENT_URL' => $amb['talent_url'] ?? 'http://127.0.0.1:9',
        'SystemRoot' => (string) getenv('SystemRoot'), 'windir' => (string) getenv('windir'),
        'TEMP' => sys_get_temp_dir(), 'TMP' => sys_get_temp_dir(),
    ];
    if ($token !== null) {
        $e['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    }
    $base = ['TALENT_CHECKIN_ATIVO' => 'false', 'VEICULO_CARRETA_ATIVO' => 'true', 'CRLV_VALIDA_EXERCICIO' => 'true', 'CNH_TOLERANCIA_DIAS' => '30'];
    if (isset($env['QA_HOJE'])) {
        $e['QA_CARRETA_HOJE'] = (string) $env['QA_HOJE'];
        unset($env['QA_HOJE']);
    }
    foreach ($env + $base as $k => $v) {
        $e['QA_CARRETA_ENV_' . $k] = (string) $v === '' ? '__VAZIO__' : (string) $v;
    }
    $log = $amb['tmp'] . DIRECTORY_SEPARATOR . 'cgi_erros.log';
    $cmd = [$cgi, '-q', '-d', 'auto_prepend_file=' . __DIR__ . '/qa_carreta_prepend.php', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $log];
    $proc = proc_open($cmd, [0 => ['file', $tmp, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $raiz . '/public/api', $e);

    return ['proc' => $proc, 'pipes' => $pipes, 'tmp' => $tmp];
}

/** @return array{status:int, json:?array, corpo:string} */
function carApiAguardar(array $h): array
{
    $pipes = $h['pipes'];
    $proc = $h['proc'];
    $tmp = $h['tmp'];
    $saida = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($tmp);
    $status = 200;
    if (preg_match('/^Status:\s*(\d{3})/mi', $saida, $m) === 1) {
        $status = (int) $m[1];
    }
    $partes = preg_split("/\r?\n\r?\n/", $saida, 2);
    $json = json_decode($partes[1] ?? '', true);

    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'corpo' => $partes[1] ?? ''];
}

/** Atalho: rota do atendimento com o token do totem da suite. */
function carAt(array $amb, string $acao, array $corpo, array $env = [], ?string $token = null): array
{
    return carApi($amb, 'atendimento', $acao, $token ?? $amb['token'], $corpo, $env);
}

/** Atalho: rota de documento com o token do totem da suite. */
function carDoc(array $amb, string $acao, array $corpo, array $env = [], ?string $token = null): array
{
    return carApi($amb, 'documento', $acao, $token ?? $amb['token'], $corpo, $env);
}

/**
 * Runner CLI (qa_carreta_runner.php): controller de documento com VIO FALSO
 * injetado pela factory. Cobre iniciar-processamento/status-processamento.
 *
 * @return array{status:int, json:?array, corpo:string}
 */
function carRunnerDoc(array $amb, string $acao, array $entrada, ?array $resultadoVio, array $env = []): array
{
    $cfg = base64_encode(json_encode(['acao' => $acao, 'id_totem' => $amb['totem'], 'entrada' => $entrada, 'vio' => $resultadoVio], JSON_THROW_ON_ERROR));
    $base = ['TALENT_CHECKIN_ATIVO' => 'false', 'VEICULO_CARRETA_ATIVO' => 'true', 'CRLV_VALIDA_EXERCICIO' => 'true', 'CNH_TOLERANCIA_DIAS' => '30'];
    $vars = ['QA_CARRETA_DB' => $amb['banco'], 'QA_CARRETA_STORAGE' => $amb['storage'], 'QA_CARRETA_TALENT_URL' => $amb['talent_url'] ?? 'http://127.0.0.1:9'];
    if (isset($env['QA_HOJE'])) {
        $vars['QA_CARRETA_HOJE'] = (string) $env['QA_HOJE'];
        unset($env['QA_HOJE']);
    }
    foreach ($env + $base as $k => $v) {
        $vars['QA_CARRETA_ENV_' . $k] = (string) $v === '' ? '__VAZIO__' : (string) $v;
    }
    $anteriores = [];
    foreach ($vars as $k => $v) {
        $anteriores[$k] = getenv($k);
        putenv($k . '=' . $v);
    }
    $cmd = escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg(__DIR__ . '/qa_carreta_prepend.php')
        . ' ' . escapeshellarg(__DIR__ . '/qa_carreta_runner.php') . ' ' . escapeshellarg($cfg) . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    exec($cmd, $linhas, $codigo);
    foreach ($anteriores as $k => $v) {
        putenv($v === false ? $k : $k . '=' . $v);
    }
    $saida = implode("\n", $linhas);
    $status = 200;
    if (preg_match('/HTTP_CODE:(\d{3})/', $saida, $m) === 1) {
        $status = (int) $m[1];
    }
    $corpo = preg_replace('/\s*HTTP_CODE:\d{3}\s*\z/', '', $saida);
    $json = json_decode((string) $corpo, true);

    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'corpo' => (string) $corpo];
}

/** Sobe o mock local do Talent que CAPTURA o corpo recebido. @return array|null */
function carIniciarTalentCaptura(array $amb): ?array
{
    $capturas = $amb['tmp'] . DIRECTORY_SEPARATOR . 'talent_capturas.jsonl';
    file_put_contents($capturas, '');
    $porta = random_int(30000, 39000);
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$porta}", __DIR__ . '/qa_carreta_router_talent.php'],
        [1 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . 'talent_out.txt', 'w'], 2 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . 'talent_err.txt', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['QA_TALENT_CAPTURAS' => $capturas])
    );
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $porta, $errno, $errstr, 0.2);
        if ($s) {
            fclose($s);

            return ['proc' => $proc, 'url' => "http://127.0.0.1:{$porta}", 'capturas' => $capturas];
        }
        usleep(100000);
    }
    proc_terminate($proc);

    return null;
}

/** @return list<array> corpos JSON recebidos pelo mock (na ordem). */
function carTalentCapturas(array $mock): array
{
    $r = [];
    foreach (file($mock['capturas'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
        $d = json_decode($l, true);
        if (is_array($d)) {
            $r[] = $d;
        }
    }

    return $r;
}

function carPararTalent(?array $mock): void
{
    if ($mock !== null) {
        proc_terminate($mock['proc']);
        proc_close($mock['proc']);
    }
}

/** Linha completa do atendimento. */
function carRow(array $amb, int $id): array
{
    return hdAtendimento($amb['pdo'], $id);
}
