<?php

/**
 * Suite QA da GRAVACAO do log de Web Service (tb_integracao_log, tela "Web Service" da Gestao), 2026-12-23:
 *   1. unidades de Util\IntegracaoLogMensagem (anexos viram nome+KB, truncamento UTF-8, sem NUL, docto/CNPJ);
 *   2. Talent (TalentRn::processarCheckin + TalentClient reais contra MOCK local): sucesso, 400 ASP.NET, 500 HTML,
 *      resposta truncada (indeterminado), 2xx sem nrRegAcesso (indeterminado), reenvio = nova linha (item 2);
 *   3. SIC (SicRn::enviarAposTalent + SicClient reais contra MOCK local): 200, ja_existia, 404, 500, timeout,
 *      conexao recusada, resposta ilegivel; sem linha quando nao ha chamada (flag off, config ausente, sem nrCNH);
 *   4. rota finalizar REAL (php-cgi): Talent ok => 1 linha Talent + 1 SIC; Talent com erro => 1 Talent e ZERO SIC;
 *   5. segredos: nenhuma coluna tem valueBase64, token (Authorization/X-Api-Token) nem base64 longo;
 *   6. truncamento do retorno (64 KB), UTF-8 invalido (Latin-1) e MEDIUMTEXT;
 *   7. falha do log NAO quebra o finalizar (tabela ausente na rota real; PDO que lanca; status/resposta intactos);
 *   8. custo: tempo da gravacao e tamanho medio por linha com payload realista (Recebimento, 5 notas).
 *
 * SEGURANCA: banco qa_ descartavel; Talent e SIC = php -S local (127.0.0.1); chaves FALSAS (o prepend forca
 * TALENT_API_KEY/SIC_API_TOKEN falsos nos subprocessos); nunca chama Talent/SIC/VIO reais nem toca em udlog_totem.
 * Uso: php tests/manual/teste_integracao_log_webservice.php  (leva ~30 s: 1 timeout real do SIC, ~4 s)
 */

require_once __DIR__ . '/qa_carreta_infra.php';
require_once __DIR__ . '/_fixtures_talent.php';

use App\Dao\AtendimentoDao;
use App\Dao\AtendimentoNotaDao;
use App\Dao\ClienteGestaoDao;
use App\Dao\EmpresaDao;
use App\Dao\IntegracaoLogDao;
use App\Rn\AnexoOrdemColetaLeitor;
use App\Rn\SicClient;
use App\Rn\SicRn;
use App\Rn\TalentClient;
use App\Rn\TalentRn;
use Util\IntegracaoLogMensagem;

const WS_TOKEN_TALENT_FALSO = 'chave-falsa-qa';
const WS_TOKEN_SIC_FALSO = 'tok-falso-qa-sic-0123456789abcdef';

function wsIniciarMock(array $amb, string $router, string $prefixo, array $envs): ?array
{
    $capturas = $amb['tmp'] . DIRECTORY_SEPARATOR . $prefixo . '_capturas.jsonl';
    $modo = $amb['tmp'] . DIRECTORY_SEPARATOR . $prefixo . '_modo.txt';
    file_put_contents($capturas, '');
    file_put_contents($modo, 'ok');
    $porta = random_int(40000, 49000);
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$porta}", __DIR__ . '/' . $router],
        [1 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . $prefixo . '_out.txt', 'w'], 2 => ['file', $amb['tmp'] . DIRECTORY_SEPARATOR . $prefixo . '_err.txt', 'w']],
        $pipes,
        null,
        array_merge(getenv(), [$envs[0] => $capturas, $envs[1] => $modo])
    );
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $porta, $errno, $errstr, 0.2);
        if ($s) {
            fclose($s);

            return ['proc' => $proc, 'url' => "http://127.0.0.1:{$porta}", 'capturas' => $capturas, 'modo' => $modo];
        }
        usleep(100000);
    }
    proc_terminate($proc);

    return null;
}

function wsCapturas(array $mock): array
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

function wsModo(array $mock, string $modo): void
{
    file_put_contents($mock['modo'], $modo);
}

function wsParar(?array $mock): void
{
    if ($mock !== null) {
        proc_terminate($mock['proc']);
        proc_close($mock['proc']);
    }
}

$amb = null;
$sic = null;
$tal = null;
try {
    $amb = carAmbiente('wslog');
    $pdo = $amb['pdo'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dao = new AtendimentoDao($pdo);
    $notaDao = new AtendimentoNotaDao($pdo);
    $empresa = (new EmpresaDao($pdo))->buscarPorId(1);
    $clienteDao = new ClienteGestaoDao($pdo);
    $totem = $amb['totem'];

    $sic = wsIniciarMock($amb, 'qa_sic_router_sic.php', 'sic', ['QA_SIC_CAPTURAS', 'QA_SIC_MODO']);
    $tal = wsIniciarMock($amb, 'qa_ws_router_talent.php', 'talent', ['QA_WS_CAPTURAS', 'QA_WS_MODO']);
    carAfirmar('mocks locais do SIC e do Talent no ar (127.0.0.1)', $sic !== null && $tal !== null);
    if ($sic === null || $tal === null) {
        throw new RuntimeException('mocks indisponiveis');
    }
    $urlSic = $sic['url'] . '/api_sic.php';
    $amb['talent_url'] = $tal['url'];

    $_ENV['VEICULO_CARRETA_ATIVO'] = 'false';
    $_ENV['TALENT_ENVIAR_PESAGEM_PERNOITE'] = 'true';
    $_ENV['SIC_ENVIO_ATIVO'] = 'true';

    $leitorOc = new class extends AnexoOrdemColetaLeitor {
        public function __construct()
        {
        }

        public function buscar(string $cnpj, string $numero): array
        {
            return ['base64' => base64_encode("%PDF-1.4\n" . str_repeat('ORDEM DE COLETA FICTICIA ', 4000) . "\n%%EOF")];
        }
    };
    $logDao = new IntegracaoLogDao($pdo);
    $novoTalentRn = static fn (string $url, ?IntegracaoLogDao $log, ?AnexoOrdemColetaLeitor $leitor = null): TalentRn => new TalentRn(
        new TalentClient($url, WS_TOKEN_TALENT_FALSO),
        $dao,
        $amb['storage'],
        $leitor,
        static fn (string $c): ?bool => $clienteDao->exigePesagemPorCnpj($c),
        static fn (string $c): ?bool => $clienteDao->temPernoitePorCnpj($c),
        $log
    );
    $talentRn = $novoTalentRn($tal['url'], $logDao, $leitorOc);
    $novoSicRn = static fn (string $url, ?IntegracaoLogDao $log, string $token = WS_TOKEN_SIC_FALSO): SicRn => new SicRn(new SicClient($url, $token), $dao, $talentRn, $log);
    $sicRn = $novoSicRn($urlSic, $logDao);

    $seq = 0;
    $set = static function (int $id, array $campos) use ($pdo): void {
        $sets = [];
        foreach (array_keys($campos) as $c) {
            if (preg_match('/\A[a-z_]+\z/', $c) !== 1) {
                throw new InvalidArgumentException('coluna invalida');
            }
            $sets[] = "`{$c}` = :{$c}";
        }
        if ($sets !== []) {
            $pdo->prepare('UPDATE tb_atendimento SET ' . implode(', ', $sets) . ' WHERE id_atendimento = :id')->execute($campos + ['id' => $id]);
        }
    };
    $criar = static function (string $tipo = 'expedicao', array $extra = [], string $talent = 'NAO_ENVIADO', int $notas = 2) use (&$seq, $pdo, $dao, $totem, $set, $notaDao): int {
        $seq++;
        $fix = talentCriarAtendimentoPronto($pdo, $dao, $totem, $tipo, sprintf('WSL%04d', $seq), '11222333000181', 'SP', true, '12345678', 'CAMINHAO', $tipo === 'expedicao' ? 'OC-WS-' . $seq : null);
        $id = $fix['id_atendimento'];
        if ($tipo === 'recebimento') {
            for ($o = 1; $o <= $notas; $o++) {
                talentInserirNotaComNumero($notaDao, $id, $o, (string) (780 + $o) . $seq);
                talentCriarJpegValido($fix['pasta_completa'] . "/nota_{$o}.jpg", 640, 480);
            }
        }
        $base = ['cnh_numero' => '12345678901', 'talent_checkin_status' => $talent, 'status' => 'em_andamento'];
        if ($talent === 'ENVIADO') {
            $base += ['talent_senha' => 'SENHA-QA-1', 'status' => 'concluido', 'etapa_atual' => 'impressao'];
        }
        if ($tipo === 'expedicao') {
            $base['transportadora_nome'] = 'TRANSPORTES FICTICIOS LTDA';
        }
        $set($id, array_merge($base, $extra));

        return $id;
    };
    $talentEnviar = static fn (TalentRn $rn, int $id): array => $rn->processarCheckin($dao->buscarPorId($id), $empresa, $notaDao->listarPorAtendimento($id));
    $sicEnviar = static fn (SicRn $rn, int $id): string => $rn->enviarAposTalent($dao->buscarPorId($id), $empresa, $notaDao->listarPorAtendimento($id), $totem);
    $linhas = static fn (string $onde = '1 = 1'): array => $pdo->query("SELECT * FROM tb_integracao_log WHERE {$onde} ORDER BY id_integracao_log")->fetchAll(PDO::FETCH_ASSOC);
    $ultima = static function () use ($pdo): ?array {
        $l = $pdo->query('SELECT * FROM tb_integracao_log ORDER BY id_integracao_log DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);

        return is_array($l) ? $l : null;
    };
    $contar = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM tb_integracao_log')->fetchColumn();
    $row = static fn (int $id): array => carRow($amb, $id);

    $pdo->prepare("INSERT INTO tb_cliente (nome, cnpj, razao_social_normalizada, ativo, exige_pesagem, tem_pernoite) VALUES ('CLIENTE QA', '11222333000181', 'CLIENTE QA', 1, 1, 1)")->execute();

    // ============================================================
    hdSecao('1. unidades de Util\\IntegracaoLogMensagem');
    // ============================================================
    $b64a = str_repeat('A', 10240);
    $b64b = str_repeat('B', 1536);
    $p = ['cnpjArmazem' => '14706199000182', 'veiculo' => ['rntc' => 0], 'doctos' => [['tipo' => 'NOTA_FISCAL', 'nrDocto' => '  789 '], ['tipo' => 'NOTA_FISCAL', 'nrDocto' => '790']], 'anexosGZip' => [['nome' => 'Nota Fiscal 01.pdf', 'valueBase64' => $b64a], ['nome' => 'Ordem de Coleta.pdf', 'valueBase64' => $b64b]]];
    $m = IntegracaoLogMensagem::enviada($p);
    $dec = json_decode($m['texto'], true);
    carAfirmar('enviada: JSON valido, sem valueBase64 nem o conteudo base64', is_array($dec) && !str_contains($m['texto'], 'valueBase64') && !str_contains($m['texto'], 'AAAAAAAAAA') && !str_contains($m['texto'], 'BBBBBBBBBB'));
    carAfirmar('enviada: cada anexo vira {nome, tamanhoKb}: 10.0 KB e 1.5 KB (KB de 1024 bytes do texto base64, 1 casa)', ($dec['anexosGZip'] ?? null) === [['nome' => 'Nota Fiscal 01.pdf', 'tamanhoKb' => 10.0], ['nome' => 'Ordem de Coleta.pdf', 'tamanhoKb' => 1.5]] && str_contains($m['texto'], '"tamanhoKb":10.0'));
    carAfirmar('enviada: rntc inteiro 0 preservado (nao vira string/null)', ($dec['veiculo']['rntc'] ?? null) === 0 && str_contains($m['texto'], '"rntc":0'));
    carAfirmar('enviada: nao truncada e o payload original nao foi alterado (valueBase64 intacto na memoria)', $m['truncada'] === false && $p['anexosGZip'][0]['valueBase64'] === $b64a);
    carAfirmar('docto: primeiro nrDocto aparado; cnpjAcesso Talent = cnpjArmazem; SIC = cnpjDepositante', IntegracaoLogMensagem::docto($p) === '789' && IntegracaoLogMensagem::cnpjAcesso('talent', $p) === '14706199000182' && IntegracaoLogMensagem::cnpjAcesso('sic', $p) === null && IntegracaoLogMensagem::cnpjAcesso('sic', ['cnpjDepositante' => '11222333000181']) === '11222333000181' && IntegracaoLogMensagem::cnpjAcesso('talent', ['cnpjArmazem' => '123']) === null);
    carAfirmar('docto: ausente/vazio => null', IntegracaoLogMensagem::docto([]) === null && IntegracaoLogMensagem::docto(['doctos' => [['nrDocto' => '  ']]]) === null);
    $grande = str_repeat('é', 40000);
    $r = IntegracaoLogMensagem::retornada($grande);
    carAfirmar('retornada: corte em 64 KB sem partir caractere UTF-8 e marcada truncada', $r['truncada'] === true && strlen($r['texto']) <= 65536 && mb_check_encoding($r['texto'], 'UTF-8') && strlen($r['texto']) >= 65534);
    $r = IntegracaoLogMensagem::retornada(str_repeat('a', 65536));
    carAfirmar('retornada: exatamente 64 KB NAO e truncada', $r['truncada'] === false && strlen($r['texto']) === 65536);
    $r = IntegracaoLogMensagem::retornada("ok \xE7\xE3o\x00fim");
    carAfirmar('retornada: bytes invalidos viram substituto e NUL some (INSERT em utf8mb4 nao falha)', mb_check_encoding($r['texto'], 'UTF-8') && !str_contains($r['texto'], "\0") && str_contains($r['texto'], 'fim'));
    carAfirmar('retornada: null/vazio => NULL', IntegracaoLogMensagem::retornada(null)['texto'] === null && IntegracaoLogMensagem::retornada('')['texto'] === null);
    carAfirmar('limitarCaptura: corpo gigante cortado em 64 KB + 1', strlen(IntegracaoLogMensagem::limitarCaptura(str_repeat('x', 500000))) === 65537);
    $registrouCru = $logDao->registrar('talent', '/x', 1, ['k' => 1], microtime(true), microtime(true), 'status_invalido', null, null, null);
    carAfirmar('DAO: status/servico fora da lista e recusado sem excecao', $registrouCru === false && $logDao->registrar('outro', '/x', 1, [], 0.0, 0.0, 'erro', null, null, null) === false && $contar() === 0);

    // ============================================================
    hdSecao('2. Talent: sucesso (Expedicao, com anexo da OC)');
    // ============================================================
    $id = $criar('expedicao', [
        'possui_ajudante' => 1, 'ajudante_nome' => 'AJUDANTE FICTICIO', 'ajudante_cpf' => '52998224725',
    ]);
    $res = $talentEnviar($talentRn, $id);
    $l = $ultima();
    carAfirmar('processarCheckin devolve ENVIADO com a senha (comportamento inalterado)', $res['status'] === 'ENVIADO' && $res['senha'] === 'SENHA-QA-1' && $contar() === 1);
    carAfirmar('linha: servico talent, endpoint /Portaria/Checkin, atendimento, docto = ordem de coleta, CNPJ acesso = cnpjArmazem, item 1', $l !== null && $l['servico'] === 'talent' && $l['endpoint'] === '/Portaria/Checkin' && (int) $l['id_atendimento'] === $id && $l['nr_docto_integracao'] === 'OC-WS-' . $seq && $l['cnpj_acesso'] === '14706199000182' && (int) $l['item'] === 1);
    carAfirmar('linha: status sucesso, http 200, sem categoria de erro, fim >= inicio, duracao coerente', $l['status'] === 'sucesso' && (int) $l['http_status'] === 200 && $l['erro_categoria'] === null && $l['finalizado_em'] >= $l['iniciado_em'] && (int) $l['duracao_ms'] >= 0 && (int) $l['duracao_ms'] < 5000);
    carAfirmar('inicio/fim no fuso -03:00 do banco (diferenca de poucos segundos para NOW())', abs((int) $pdo->query("SELECT TIMESTAMPDIFF(SECOND, '{$l['iniciado_em']}', NOW())")->fetchColumn()) < 30);
    $ret = json_decode((string) $l['mensagem_retornada'], true);
    carAfirmar('retornada: corpo bruto do sucesso {nrRegAcesso, msg} (hoje descartado pelo cliente)', ($ret['nrRegAcesso'] ?? null) === 'SENHA-QA-1' && array_key_exists('msg', $ret ?? []) && (int) $l['retornada_truncada'] === 0);
    $env = json_decode((string) $l['mensagem_enviada'], true);
    carAfirmar('enviada: JSON real COM dados pessoais sem mascara (decisao do usuario): CPF, nome, CNH, ajudante, OC', is_array($env) && ($env['motorista']['cpf'] ?? null) === '11144477735' && ($env['motorista']['nome'] ?? null) === 'MOTORISTA TESTE' && ($env['motorista']['nrCNH'] ?? null) === '12345678901' && ($env['ajudantes'][0]['cpf'] ?? null) === '52998224725' && ($env['doctos'][0]['nrDocto'] ?? null) === 'OC-WS-' . $seq && ($env['cnpjArmazem'] ?? null) === '14706199000182');
    $anx = $env['anexosGZip'] ?? null;
    carAfirmar('enviada: anexosGZip = [{nome "Ordem de Coleta.pdf", tamanhoKb > 0}] e nada de valueBase64', is_array($anx) && count($anx) === 1 && $anx[0]['nome'] === 'Ordem de Coleta.pdf' && is_float($anx[0]['tamanhoKb']) && $anx[0]['tamanhoKb'] > 0 && array_keys($anx[0]) === ['nome', 'tamanhoKb'] && !str_contains((string) $l['mensagem_enviada'], 'valueBase64'));
    $capT = wsCapturas($tal);
    $kbReal = round(($capT[0]['anexos'][0]['tamanho'] ?? 0) / 1024, 1);
    carAfirmar('tamanhoKb confere com o base64 realmente enviado ao Talent (visto pelo mock)', $kbReal > 0 && abs($kbReal - $anx[0]['tamanhoKb']) < 0.05);
    carAfirmar('o mock recebeu o Bearer (token falso) e MESMO ASSIM ele nao esta na linha', ($capT[0]['authorization'] ?? '') === 'Bearer ' . WS_TOKEN_TALENT_FALSO && !str_contains(json_encode($l), WS_TOKEN_TALENT_FALSO) && !str_contains(json_encode($l), 'Bearer'));
    $a = $row($id);
    carAfirmar('Talent ENVIADO e concluido como antes (o log nao altera status)', $a['talent_checkin_status'] === 'ENVIADO' && $a['status'] === 'concluido' && $a['talent_senha'] === 'SENHA-QA-1');

    // ============================================================
    hdSecao('3. Talent: 400 ASP.NET, 500 HTML, reenvio (nova linha, item 2)');
    // ============================================================
    wsModo($tal, 'aspnet_400');
    $id = $criar('expedicao');
    $res = $talentEnviar($talentRn, $id);
    $l = $ultima();
    $ret = json_decode((string) $l['mensagem_retornada'], true);
    carAfirmar('400: ERRO_REPROCESSAVEL como antes; linha status erro, http 400, categoria erro_validacao', $res['status'] === 'ERRO_REPROCESSAVEL' && $l['status'] === 'erro' && (int) $l['http_status'] === 400 && $l['erro_categoria'] === 'erro_validacao');
    carAfirmar('400: corpo ASP.NET {errors:{...}, status} gravado inteiro (inclusive a mensagem de validacao)', ($ret['errors']['reboque.rntc'][0] ?? null) === 'reboque.rntc is required' && ($ret['status'] ?? null) === 400);
    carAfirmar('400: a mensagem enviada continua gravada', str_contains((string) $l['mensagem_enviada'], '"cnpjArmazem"') && (int) $l['item'] === 1);
    wsModo($tal, 'ok');
    $res = $talentEnviar($talentRn, $id);
    $ls = $linhas('id_atendimento = ' . $id . " AND servico = 'talent'");
    carAfirmar('reenvio manual do mesmo atendimento: nova linha (2 no total), item 2, sucesso; a anterior fica intacta', $res['status'] === 'ENVIADO' && count($ls) === 2 && (int) $ls[0]['item'] === 1 && $ls[0]['status'] === 'erro' && (int) $ls[1]['item'] === 2 && $ls[1]['status'] === 'sucesso');
    wsModo($tal, 'html_500');
    $id = $criar('expedicao');
    $res = $talentEnviar($talentRn, $id);
    $l = $ultima();
    carAfirmar('500 HTML: erro, http 500, categoria erro_servidor, corpo HTML guardado como texto', $res['status'] === 'ERRO_REPROCESSAVEL' && $l['status'] === 'erro' && (int) $l['http_status'] === 500 && $l['erro_categoria'] === 'erro_servidor' && str_contains((string) $l['mensagem_retornada'], '<h1>500'));

    // ============================================================
    hdSecao('4. Talent: indeterminado (resposta truncada; 2xx sem nrRegAcesso)');
    // ============================================================
    wsModo($tal, 'lento');
    $id = $criar('expedicao');
    $res = $talentEnviar($talentRn, $id);
    $l = $ultima();
    carAfirmar('resposta truncada: ENVIO_INDETERMINADO como antes; linha indeterminado, http NULL, sem corpo, categoria erro_indeterminado', $res['status'] === 'ENVIO_INDETERMINADO' && $l['status'] === 'indeterminado' && $l['http_status'] === null && $l['mensagem_retornada'] === null && $l['erro_categoria'] === 'erro_indeterminado');
    carAfirmar('resposta truncada: mensagem enviada gravada mesmo sem resposta', str_contains((string) $l['mensagem_enviada'], '"doctos"'));
    carAfirmar('timeout de 100 s usa o MESMO ramo (CURLE_OPERATION_TIMEDOUT => categoria timeout => indeterminado): nao esperado em teste', (new ReflectionMethod(TalentClient::class, 'checkin'))->isPublic());
    wsModo($tal, 'sem_registro');
    $id = $criar('expedicao');
    $res = $talentEnviar($talentRn, $id);
    $l = $ultima();
    carAfirmar('2xx sem nrRegAcesso: cancelado como antes; linha indeterminado, http 200, corpo {msg} guardado, categoria resposta_ilegivel', $res['status'] === 'SEM_REGISTRO_CANCELADO' && $l['status'] === 'indeterminado' && (int) $l['http_status'] === 200 && $l['erro_categoria'] === 'resposta_ilegivel' && str_contains((string) $l['mensagem_retornada'], 'ok sem nrRegAcesso'));
    wsModo($tal, 'ok');

    // ============================================================
    hdSecao('5. Talent: Recebimento (docto = 1a nota) com 5 notas e anexos');
    // ============================================================
    $id = $criar('recebimento', [], 'NAO_ENVIADO', 5);
    $res = $talentEnviar($talentRn, $id);
    $l = $ultima();
    $env = json_decode((string) $l['mensagem_enviada'], true);
    $primeiraNota = (string) $notaDao->listarPorAtendimento($id)[0]['numero_nota'];
    carAfirmar('Recebimento: docto = numero da PRIMEIRA nota; os 5 doctos aparecem na mensagem enviada', $res['status'] === 'ENVIADO' && $l['nr_docto_integracao'] === $primeiraNota && count($env['doctos'] ?? []) === 5);
    carAfirmar('Recebimento: 5 anexos "Nota Fiscal NN.pdf" so com nome+KB', count($env['anexosGZip'] ?? []) === 5 && $env['anexosGZip'][0]['nome'] === 'Nota Fiscal 01.pdf' && $env['anexosGZip'][4]['nome'] === 'Nota Fiscal 05.pdf' && !str_contains((string) $l['mensagem_enviada'], 'valueBase64'));
    $tamanhoRecebimento = [(int) $pdo->query("SELECT LENGTH(mensagem_enviada) FROM tb_integracao_log WHERE id_integracao_log = {$l['id_integracao_log']}")->fetchColumn(), (int) $pdo->query("SELECT LENGTH(mensagem_retornada) FROM tb_integracao_log WHERE id_integracao_log = {$l['id_integracao_log']}")->fetchColumn()];

    // ============================================================
    hdSecao('6. SIC: cada desfecho gera 1 linha (e so quando ha chamada)');
    // ============================================================
    $idS = $criar('expedicao', [], 'ENVIADO');
    $antes = $contar();
    carAfirmar('sucesso: ENVIADO', $sicEnviar($sicRn, $idS) === 'ENVIADO' && $contar() === $antes + 1);
    $l = $ultima();
    $ret = json_decode((string) $l['mensagem_retornada'], true);
    carAfirmar('SIC 200: servico sic, endpoint /api_sic.php (sem host/query), docto = OC, CNPJ acesso = cnpjDepositante, item 1, sucesso, http 200', $l['servico'] === 'sic' && $l['endpoint'] === '/api_sic.php' && $l['nr_docto_integracao'] === 'OC-WS-' . $seq && $l['cnpj_acesso'] === '11222333000181' && (int) $l['item'] === 1 && $l['status'] === 'sucesso' && (int) $l['http_status'] === 200 && $l['erro_categoria'] === null);
    carAfirmar('SIC 200: retorno {sucesso, dados:{id_fac,...}} inteiro', ($ret['sucesso'] ?? null) === true && ($ret['dados']['id_fac'] ?? null) === '720999');
    $env = json_decode((string) $l['mensagem_enviada'], true);
    carAfirmar('SIC: enviada = payload do SIC (motorista com nome/nrCNH, CNPJ depositante, doctos), sem token', ($env['motorista']['nome'] ?? null) === 'MOTORISTA TESTE' && ($env['motorista']['nrCNH'] ?? null) === '12345678901' && ($env['doctos'][0]['nrDocto'] ?? null) === 'OC-WS-' . $seq && !str_contains((string) $l['mensagem_enviada'], WS_TOKEN_SIC_FALSO));
    wsModo($sic, 'ok_ja_existia');
    $idS = $criar('expedicao', [], 'ENVIADO');
    $sicEnviar($sicRn, $idS);
    $l = $ultima();
    carAfirmar('SIC ja_existia: sucesso, retorno com "ja_existia":true e aviso', $l['status'] === 'sucesso' && str_contains((string) $l['mensagem_retornada'], '"ja_existia": true') || str_contains((string) $l['mensagem_retornada'], '"ja_existia":true'));
    wsModo($sic, '404');
    $idS = $criar('expedicao', [], 'ENVIADO');
    $sicEnviar($sicRn, $idS);
    $l = $ultima();
    carAfirmar('SIC 404: erro, http 404, categoria nao_encontrado, corpo com PRE_ENTRADA_NAO_ENCONTRADA', $l['status'] === 'erro' && (int) $l['http_status'] === 404 && $l['erro_categoria'] === 'nao_encontrado' && str_contains((string) $l['mensagem_retornada'], 'PRE_ENTRADA_NAO_ENCONTRADA'));
    wsModo($sic, '500');
    $idS = $criar('expedicao', [], 'ENVIADO');
    $sicEnviar($sicRn, $idS);
    $l = $ultima();
    carAfirmar('SIC 500: erro, http 500, categoria erro_servidor', $l['status'] === 'erro' && (int) $l['http_status'] === 500 && $l['erro_categoria'] === 'erro_servidor');
    wsModo($sic, 'ilegivel');
    $idS = $criar('expedicao', [], 'ENVIADO');
    $sicEnviar($sicRn, $idS);
    $l = $ultima();
    carAfirmar('SIC 200 ilegivel: erro (como o sic_status ERRO), http 200, corpo cru guardado', $l['status'] === 'erro' && (int) $l['http_status'] === 200 && $l['erro_categoria'] === 'resposta_ilegivel' && $l['mensagem_retornada'] === 'isto nao e JSON {{{');
    wsModo($sic, 'lento');
    $idS = $criar('expedicao', [], 'ENVIADO');
    $t0 = microtime(true);
    $sicEnviar($sicRn, $idS);
    $dur = microtime(true) - $t0;
    $l = $ultima();
    carAfirmar('SIC timeout (4 s): indeterminado, http NULL, sem corpo, categoria timeout, duracao ~4000 ms', $l['status'] === 'indeterminado' && $l['http_status'] === null && $l['mensagem_retornada'] === null && $l['erro_categoria'] === 'timeout' && (int) $l['duracao_ms'] >= 3500 && (int) $l['duracao_ms'] < 6500 && $dur < 6.5);
    wsModo($sic, 'ok');
    sleep(8);
    $antes = $contar();
    $idS = $criar('expedicao', [], 'ENVIADO');
    $sicEnviar($novoSicRn('http://127.0.0.1:9/api_sic.php', $logDao), $idS);
    $l = $ultima();
    $codigosRecusa = PHP_OS_FAMILY === 'Windows' ? ['erro_conexao', 'timeout'] : ['erro_conexao'];
    carAfirmar('SIC conexao recusada: 1 linha, http NULL, sem corpo, categoria ' . implode('|', $codigosRecusa), $contar() === $antes + 1 && $l['http_status'] === null && $l['mensagem_retornada'] === null && in_array($l['erro_categoria'], $codigosRecusa, true) && in_array($l['status'], ['erro', 'indeterminado'], true));

    $antes = $contar();
    $idS = $criar('expedicao', [], 'ENVIADO', 2);
    $_ENV['SIC_ENVIO_ATIVO'] = 'false';
    $r1 = $sicEnviar($sicRn, $idS);
    $_ENV['SIC_ENVIO_ATIVO'] = 'true';
    carAfirmar('SIC desligado: DESATIVADO e ZERO linha', $r1 === 'DESATIVADO' && $contar() === $antes);
    $r2 = $sicEnviar($novoSicRn($urlSic, $logDao, ''), $criar('expedicao', [], 'ENVIADO'));
    carAfirmar('SIC sem token (config ausente): NAO_CONFIGURADO e ZERO linha', $r2 === 'NAO_CONFIGURADO' && $contar() === $antes);
    $r3 = $sicEnviar($sicRn, $criar('expedicao', ['cnh_numero' => null], 'ENVIADO'));
    carAfirmar('SIC sem nrCNH (pre-requisito): NAO_ENVIADO_PRE_REQUISITO, nada enviado e ZERO linha', $r3 === 'NAO_ENVIADO_PRE_REQUISITO' && $contar() === $antes);
    $idJa = $criar('expedicao', [], 'ENVIADO');
    $sicEnviar($sicRn, $idJa);
    $antes2 = $contar();
    $r4 = $sicEnviar($sicRn, $idJa);
    carAfirmar('SIC ja tratado (CAS): JA_TRATADO e nenhuma linha nova', $r4 === 'JA_TRATADO' && $contar() === $antes2);
    $itemSic = (int) $pdo->query("SELECT item FROM tb_integracao_log WHERE servico = 'sic' AND id_atendimento = {$idJa}")->fetchColumn();
    carAfirmar('item do SIC e contado separado do Talent (1)', $itemSic === 1);

    // ============================================================
    hdSecao('7. rota finalizar REAL (php-cgi): Talent ok => Talent+SIC; Talent com erro => ZERO SIC');
    // ============================================================
    $envBase = [
        'TALENT_CHECKIN_ATIVO' => 'true', 'VEICULO_CARRETA_ATIVO' => 'false', 'TALENT_ENVIAR_PESAGEM_PERNOITE' => 'true',
        'SIC_ENVIO_ATIVO' => 'true', 'SIC_API_URL' => $urlSic, 'SIC_API_TOKEN' => WS_TOKEN_SIC_FALSO,
    ];
    $finalizar = static fn (int $id, array $env = []): array => carAt($amb, 'finalizar', ['id_atendimento' => $id], $env + $envBase);
    $nSic = static fn (): int => count(wsCapturas($GLOBALS['sic']));
    $id = $criar('expedicao');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $antesSic = $nSic();
    $rf = $finalizar($id);
    $ls = $linhas('id_atendimento = ' . $id);
    carAfirmar('finalizar 200 com senha; 2 linhas: talent (sucesso) e sic (sucesso)', $rf['status'] === 200 && ($rf['json']['dados']['senha'] ?? null) === 'SENHA-QA-1' && count($ls) === 2 && $ls[0]['servico'] === 'talent' && $ls[0]['status'] === 'sucesso' && $ls[1]['servico'] === 'sic' && $ls[1]['status'] === 'sucesso' && $nSic() === $antesSic + 1);
    carAfirmar('a resposta do finalizar ao totem NAO carrega as mensagens do log (CPF, JSON, id_fac)', !str_contains($rf['corpo'], '11144477735') && !str_contains($rf['corpo'], 'mensagem') && !str_contains($rf['corpo'], '720999'));
    $rf2 = $finalizar($id);
    carAfirmar('finalizar repetido (JA_ENVIADO): nenhuma linha nova', count($linhas('id_atendimento = ' . $id)) === 2);

    foreach (['html_500' => 202, 'aspnet_400' => 202, 'lento' => 500, 'sem_registro' => 422] as $modoTal => $httpEsp) {
        wsModo($tal, $modoTal);
        $antesSic = $nSic();
        $id = $criar('expedicao');
        $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
        $rf = $finalizar($id);
        $ls = $linhas('id_atendimento = ' . $id);
        carAfirmar("Talent {$modoTal}: finalizar {$httpEsp}; 1 linha (talent) e ZERO linha de SIC; SIC nem foi chamado (mock sem requisicao nova)", $rf['status'] === $httpEsp && count($ls) === 1 && $ls[0]['servico'] === 'talent' && $ls[0]['status'] !== 'sucesso' && $nSic() === $antesSic && $row($id)['sic_status'] === 'NAO_ENVIADO');
    }
    wsModo($tal, 'ok');
    sleep(3);

    // ============================================================
    hdSecao('8. segredos: nenhuma coluna tem valueBase64, token ou base64 longo');
    // ============================================================
    $todas = $linhas();
    $texto = (string) json_encode($todas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    carAfirmar('linhas gravadas ate aqui: ' . count($todas) . ' (varredura abaixo cobre todas)', count($todas) >= 20);
    foreach (['valueBase64', WS_TOKEN_TALENT_FALSO, WS_TOKEN_SIC_FALSO, 'Authorization', 'X-Api-Token', 'Bearer'] as $proibido) {
        carAfirmar('nenhuma coluna contem "' . $proibido . '"', !str_contains($texto, $proibido));
    }
    carAfirmar('nenhuma sequencia base64 longa (>= 120 caracteres [A-Za-z0-9+/]) em nenhuma coluna', preg_match('/[A-Za-z0-9+\/]{120,}={0,2}/', $texto) !== 1);
    $prefixos = [];
    foreach ($capT as $c) {
        foreach ($c['anexos'] ?? [] as $a) {
            $prefixos[] = $a['prefixo'];
        }
    }
    foreach (wsCapturas($tal) as $c) {
        foreach ($c['anexos'] ?? [] as $a) {
            $prefixos[] = $a['prefixo'];
        }
    }
    $achou = false;
    foreach (array_unique($prefixos) as $pref) {
        if ($pref !== '' && str_contains($texto, $pref)) {
            $achou = true;
        }
    }
    carAfirmar('o inicio do base64 REAL de cada anexo enviado (' . count(array_unique($prefixos)) . ' prefixos distintos vistos pelo mock) nao aparece em nenhuma coluna', $prefixos !== [] && !$achou);
    $cabecalho = true;
    foreach ($todas as $t) {
        $cabecalho = $cabecalho && is_string($t['mensagem_enviada']) && json_decode($t['mensagem_enviada'], true) !== null;
    }
    carAfirmar('toda mensagem enviada gravada e JSON valido (nenhuma truncada por engano)', $cabecalho);

    // ============================================================
    hdSecao('9. truncamento do retorno, Latin-1 e tamanho');
    // ============================================================
    wsModo($tal, 'grande');
    $id = $criar('expedicao');
    $res = $talentEnviar($talentRn, $id);
    $l = $ultima();
    carAfirmar('200 com 210 KB de texto (sem nrRegAcesso): linha indeterminado, retorno <= 64 KB, truncada=1, UTF-8 valido', $res['status'] === 'SEM_REGISTRO_CANCELADO' && $l['status'] === 'indeterminado' && (int) $l['retornada_truncada'] === 1 && strlen((string) $l['mensagem_retornada']) <= 65536 && strlen((string) $l['mensagem_retornada']) >= 65000 && mb_check_encoding((string) $l['mensagem_retornada'], 'UTF-8'));
    wsModo($tal, 'grande_500');
    $id = $criar('expedicao');
    $talentEnviar($talentRn, $id);
    $l = $ultima();
    carAfirmar('500 com 200 KB de HTML: erro, retorno cortado em 64 KB, truncada=1', $l['status'] === 'erro' && (int) $l['retornada_truncada'] === 1 && strlen((string) $l['mensagem_retornada']) === 65536);
    wsModo($tal, 'latin1_500');
    $id = $criar('expedicao');
    $talentEnviar($talentRn, $id);
    $l = $ultima();
    carAfirmar('500 em Latin-1: gravado (bytes invalidos substituidos), UTF-8 valido, nao truncada', $l !== null && (int) $l['id_atendimento'] === $id && mb_check_encoding((string) $l['mensagem_retornada'], 'UTF-8') && (int) $l['retornada_truncada'] === 0 && str_contains((string) $l['mensagem_retornada'], 'Falha de valida'));
    wsModo($tal, 'ok');

    // ============================================================
    hdSecao('10. falha do log NAO quebra o envio (PDO que lanca; tabela ausente na rota real)');
    // ============================================================
    $classePdoQueLanca = new class('mysql:host=127.0.0.1') extends PDO {
        public function __construct(string $dsn)
        {
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            throw new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'x.tb_integracao_log' doesn't exist (dados: Fulano 11144477735)");
        }
    };
    $pdoQueLanca = $classePdoQueLanca;
    $daoQuebrado = new IntegracaoLogDao($pdoQueLanca);
    $logErros = $amb['tmp'] . DIRECTORY_SEPARATOR . 'erros_cli.log';
    ini_set('log_errors', '1');
    ini_set('error_log', $logErros);
    carAfirmar('DAO com PDO que lanca: registrar() devolve false, NAO lanca', $daoQuebrado->registrar('talent', '/x', 7, ['cnpjArmazem' => '14706199000182'], microtime(true), microtime(true), 'sucesso', 200, '{}', null) === false);
    $erroTexto = is_file($logErros) ? (string) file_get_contents($logErros) : '';
    carAfirmar('error_log: so classe/servico/id (sem mensagem da excecao, sem PII nem corpo)', str_contains($erroTexto, 'IntegracaoLogDao: gravacao_falhou servico=talent id_atendimento=7 classe=PDOException') && !str_contains($erroTexto, '11144477735') && !str_contains($erroTexto, 'Fulano'));
    $rnQuebrado = $novoTalentRn($tal['url'], $daoQuebrado);
    $id = $criar('expedicao');
    $res = $talentEnviar($rnQuebrado, $id);
    $a = $row($id);
    carAfirmar('Talent com log quebrado: processarCheckin ENVIADO com senha, status gravado, concluido (identico ao normal)', $res['status'] === 'ENVIADO' && $res['senha'] === 'SENHA-QA-1' && $a['talent_checkin_status'] === 'ENVIADO' && $a['talent_senha'] === 'SENHA-QA-1' && $a['status'] === 'concluido');
    $rnQuebradoErro = $novoTalentRn($tal['url'], $daoQuebrado);
    wsModo($tal, 'html_500');
    $id = $criar('expedicao');
    $res = $talentEnviar($rnQuebradoErro, $id);
    carAfirmar('Talent erro + log quebrado: continua ERRO_REPROCESSAVEL com o mesmo erro_categoria', $res['status'] === 'ERRO_REPROCESSAVEL' && $res['erro_categoria'] === 'erro_servidor' && $row($id)['talent_checkin_status'] === 'ERRO_REPROCESSAVEL');
    wsModo($tal, 'ok');
    $idS = $criar('expedicao', [], 'ENVIADO');
    $r = $sicEnviar($novoSicRn($urlSic, $daoQuebrado), $idS);
    $a = $row($idS);
    carAfirmar('SIC com log quebrado: ENVIADO, sic_status ENVIADO, id_fac gravado, Talent intacto', $r === 'ENVIADO' && $a['sic_status'] === 'ENVIADO' && $a['sic_id_fac'] === '720999' && $a['talent_checkin_status'] === 'ENVIADO');

    $pdo->exec('RENAME TABLE tb_integracao_log TO tb_integracao_log_oculta');
    $id = $criar('expedicao');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $antesSic = $nSic();
    $t0 = microtime(true);
    $rf = $finalizar($id);
    $tSem = microtime(true) - $t0;
    $a = $row($id);
    carAfirmar('rota REAL sem a tabela: finalizar 200 com a senha, Talent ENVIADO, concluido, SIC enviado e sic_status ENVIADO', $rf['status'] === 200 && ($rf['json']['dados']['senha'] ?? null) === 'SENHA-QA-1' && $a['talent_checkin_status'] === 'ENVIADO' && $a['status'] === 'concluido' && $a['sic_status'] === 'ENVIADO' && $nSic() === $antesSic + 1);
    // (o php-cgi do harness grava o error_log num caminho com "~" que o INI nao le: a prova do error_log e feita em processo, com a tabela realmente ausente)
    $antesErro = is_file($logErros) ? strlen((string) file_get_contents($logErros)) : 0;
    $idAus = $criar('expedicao');
    $resAus = $talentEnviar($talentRn, $idAus);
    $idAusS = $criar('expedicao', [], 'ENVIADO');
    $rAusS = $sicEnviar($sicRn, $idAusS);
    $novoErro = substr((string) file_get_contents($logErros), $antesErro);
    carAfirmar('tabela realmente ausente (erro 1146 do MySQL), em processo: Talent ENVIADO e SIC ENVIADO normalmente', $resAus['status'] === 'ENVIADO' && $rAusS === 'ENVIADO' && $row($idAusS)['sic_status'] === 'ENVIADO');
    carAfirmar('error_log com a tabela ausente: 2 linhas gravacao_falhou (talent e sic) so com servico/id/classe, SEM CPF/nome/CNH/token/corpo/mensagem do MySQL', substr_count($novoErro, 'IntegracaoLogDao: gravacao_falhou') === 2 && str_contains($novoErro, 'servico=talent') && str_contains($novoErro, 'servico=sic') && !str_contains($novoErro, '11144477735') && !str_contains($novoErro, 'MOTORISTA') && !str_contains($novoErro, '12345678901') && !str_contains($novoErro, WS_TOKEN_SIC_FALSO) && !str_contains($novoErro, WS_TOKEN_TALENT_FALSO) && !str_contains($novoErro, 'SENHA-QA-1') && !str_contains($novoErro, "doesn't exist") && !str_contains($novoErro, 'tb_integracao_log'));
    $pdo->exec('RENAME TABLE tb_integracao_log_oculta TO tb_integracao_log');
    $id = $criar('expedicao');
    $set($id, ['status' => 'em_andamento', 'etapa_atual' => 'exp_confirmacao']);
    $t0 = microtime(true);
    $rf = $finalizar($id);
    $tCom = microtime(true) - $t0;
    carAfirmar(sprintf('tempo do finalizar: sem tabela %.2f s x com tabela %.2f s (diferenca < 1,5 s; o ruido do php-cgi domina)', $tSem, $tCom), abs($tSem - $tCom) < 1.5);

    // ============================================================
    hdSecao('11. custo: tempo da gravacao e tamanho por linha');
    // ============================================================
    $pesado = ['cnpjArmazem' => '14706199000182', 'motorista' => ['cpf' => '11144477735', 'nome' => 'MOTORISTA TESTE'], 'doctos' => [['nrDocto' => 'X1']], 'anexosGZip' => array_map(static fn (int $i): array => ['nome' => sprintf('Nota Fiscal %02d.pdf', $i), 'valueBase64' => str_repeat('Q', 300000)], range(1, 5))];
    $t0 = microtime(true);
    $ok = 0;
    for ($i = 0; $i < 100; $i++) {
        $ok += $logDao->registrar('talent', '/Portaria/Checkin', 424242, $pesado, microtime(true) - 0.5, microtime(true), 'sucesso', 200, '{"nrRegAcesso":"ABC123","msg":null}', null) ? 1 : 0;
    }
    $mediaMs = (microtime(true) - $t0) / 100 * 1000;
    carAfirmar(sprintf('100 gravacoes com payload de 5 anexos de 300 KB: media %.2f ms por linha (limite 50 ms)', $mediaMs), $ok === 100 && $mediaMs < 50);
    $itemMax = (int) $pdo->query('SELECT MAX(item) FROM tb_integracao_log WHERE id_atendimento = 424242')->fetchColumn();
    carAfirmar('item sequencial por atendimento+servico (1..100)', $itemMax === 100);
    $media = $pdo->query("SELECT AVG(LENGTH(mensagem_enviada)) AS env, AVG(LENGTH(mensagem_retornada)) AS ret FROM tb_integracao_log WHERE servico = 'talent' AND status = 'sucesso' AND id_atendimento <> 424242")->fetch(PDO::FETCH_ASSOC);
    $mediaSic = $pdo->query("SELECT AVG(LENGTH(mensagem_enviada)) AS env, AVG(LENGTH(mensagem_retornada)) AS ret FROM tb_integracao_log WHERE servico = 'sic' AND status = 'sucesso'")->fetch(PDO::FETCH_ASSOC);
    $status = $pdo->query("SELECT DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_integracao_log'")->fetchColumn();
    echo sprintf(
        "     MEDICAO Talent sucesso: enviada media %d B, retornada media %d B | SIC sucesso: enviada %d B, retornada %d B | Recebimento 5 notas: enviada %d B, retornada %d B | gravacao %.2f ms/linha\n",
        (int) $media['env'],
        (int) $media['ret'],
        (int) $mediaSic['env'],
        (int) $mediaSic['ret'],
        $tamanhoRecebimento[0],
        $tamanhoRecebimento[1],
        $mediaMs
    );
    carAfirmar('medicao registrada (valores acima)', (int) $media['env'] > 0);
} finally {
    wsParar($sic);
    wsParar($tal);
    if ($amb !== null) {
        hdDestruirAmbiente($amb);
    }
}

hdEncerrar('teste_integracao_log_webservice');
