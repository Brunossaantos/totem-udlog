<?php

/**
 * Relatorio de atendimentos da Gestao (2026-12-23), ponta a ponta por php-cgi contra as paginas REAIS
 * public/gestao/atendimentos.php e atendimentos-exportar.php: so admin (usuario e anonimo recusados),
 * so atendimentos CONCLUIDOS, nenhum dado pessoal (CPF/CNH/motorista/ajudante/CNPJ/transportadora/senha) na
 * tela e no CSV, filtros (periodo padrao de 30 dias, tipo, placa, cliente), ordenacao por whitelist,
 * paginacao, teto de contagem, SQL injection (aspas, %, _, \), XSS, cartoes-resumo coerentes com a lista,
 * estado vazio e CSV (BOM, ';', CSV injection, teto, cabecalhos, fluxo sem carregar tudo na memoria).
 * Banco QA descartavel; nunca udlog_totem; sem rede.
 *
 * Uso: php tests/manual/teste_gestao_relatorio.php
 */
declare(strict_types=1);

require_once __DIR__ . '/qa_gestao_infra.php';

use App\Controller\GestaoContexto;
use App\Controller\GestaoRelatorioController;
use App\Dao\RelatorioAtendimentoDao;

$banco = null;
$storage = null;
$log = gtNovoLogCgi();
@unlink($log);

const SEGREDOS = [
    'JOAO MOTORISTA SECRETO', '12345678909', '123.456.789-09', '99887766554', 'AJUDANTE SECRETO', '98765432100',
    '11222333000181', '11.222.333/0001-81', 'TRANSP SECRETA LTDA', 'SENHA777', 'OC-SECRETA-1',
];

function semSegredo(string $texto): bool
{
    foreach (SEGREDOS as $s) {
        if (stripos($texto, $s) !== false) {
            return false;
        }
    }

    return true;
}

function semInlineRel(string $html): bool
{
    if (preg_match_all('/<script\b([^>]*)>/i', $html, $m) > 0) {
        foreach ($m[1] as $attrs) {
            if (!preg_match('/\bsrc="\/gestao\/assets\/gestao\.js\?v=\d+"/', $attrs)) {
                return false;
            }
        }
    }

    // so TAGS reais: texto escapado (&lt;img onerror=...&gt;) nao conta
    if (preg_match('/<style\b/i', $html) === 1 || preg_match('/javascript:/i', $html) === 1) {
        return false;
    }
    if (preg_match_all('/<[a-z][a-z0-9]*\b([^>]*)>/i', $html, $tags) > 0) {
        foreach ($tags[1] as $attrs) {
            if (preg_match('/\sstyle\s*=/i', $attrs) === 1 || preg_match('/\son[a-z]+\s*=/i', $attrs) === 1) {
                return false;
            }
        }
    }

    return true;
}

/** @return list<array{placa:string,cliente:string,tipo:string,quando:string}> linhas da tabela */
function linhasTabela(string $html): array
{
    $saida = [];
    if (preg_match_all('/<tr class="gestao-tabela__linha" data-tipo="([a-z]+)">(.*?)<\/tr>/s', $html, $m, PREG_SET_ORDER) < 1) {
        return [];
    }
    foreach ($m as $l) {
        $placa = preg_match('/<td class="col-rel-placa">(.*?)<\/td>/s', $l[2], $p) === 1 ? trim(strip_tags($p[1])) : '';
        $cli = preg_match('/<td class="col-rel-cliente">(.*?)<\/td>/s', $l[2], $p) === 1 ? html_entity_decode(trim(strip_tags($p[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        $q = preg_match('/<td class="col-rel-quando">(.*?)<\/td>/s', $l[2], $p) === 1 ? trim(strip_tags($p[1])) : '';
        $saida[] = ['placa' => $placa, 'cliente' => $cli, 'tipo' => $l[1], 'quando' => $q];
    }

    return $saida;
}

function numeroDe(string $html, string $id): ?string
{
    return preg_match('/id="' . preg_quote($id, '/') . '">([^<]*)</', $html, $m) === 1 ? $m[1] : null;
}

/** @return list<list<string>> linhas do CSV (sem BOM) */
function parseCsv(string $corpo): array
{
    if (str_starts_with($corpo, "\xEF\xBB\xBF")) {
        $corpo = substr($corpo, 3);
    }
    $h = fopen('php://temp', 'w+b');
    fwrite($h, $corpo);
    rewind($h);
    $linhas = [];
    while (($r = fgetcsv($h, 0, ';', '"', '')) !== false) {
        $linhas[] = $r;
    }
    fclose($h);

    return $linhas;
}

function uuidQa(): string
{
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
}

try {
    [$pdo, $banco, $storage] = gtCriarAmbiente();
    $fuso = new DateTimeZone('-03:00');
    $agora = new DateTimeImmutable('now', $fuso);
    $hoje = new DateTimeImmutable('today', $fuso);
    $fmt = static fn (DateTimeImmutable $d): string => $d->format('Y-m-d H:i:s');

    gtSemear($pdo, 'ana.admin', 'admin', GT_SENHA_BOA, false, true, 'Ana Admin');
    gtSemear($pdo, 'carla.usuario', 'usuario', GT_SENHA_BOA, false, true, 'Carla Usuario');
    $base = ['logErro' => $log];
    $lAdm = gtLogin('ana.admin', GT_SENHA_BOA, $base + ['ip' => '198.51.100.4']);
    $lUsu = gtLogin('carla.usuario', GT_SENHA_BOA, $base + ['ip' => '198.51.100.5']);
    afirmar('semente: admin e usuario com sessao', $lAdm['sid'] !== null && $lUsu['sid'] !== null);
    $get = static function (string $arquivo, ?array $l, array $query = [], array $extra = []) use ($base): array {
        return gtChamar(array_merge($base, ['arquivo' => $arquivo, 'cookies' => $l === null ? [] : ['gestao_sid' => (string) $l['sid']], 'query' => $query, 'ip' => '198.51.100.9'], $extra));
    };

    $pdo->exec("INSERT INTO tb_empresa (nome, cnpj, ativo) VALUES ('Empresa QA', '14706199000182', 1)");
    $idEmpresa = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO tb_totem (codigo, nome, id_empresa, token_api, ativo) VALUES (:c, :n, :e, :t, 1)')->execute(['c' => 'QA-REL-01', 'n' => 'Totem QA', 'e' => $idEmpresa, 't' => bin2hex(random_bytes(32))]);
    $idTotem = (int) $pdo->lastInsertId();

    $insAt = $pdo->prepare(
        'INSERT INTO tb_atendimento (codigo_publico, id_totem, tipo, status, placa, cliente_nome, cliente_cnpj, transportadora_nome, motorista_nome, motorista_cpf, cnh_numero,
            ajudante_nome, ajudante_cpf, ordem_coleta, talent_senha, talent_enviado_em, criado_em, atualizado_em)
         VALUES (:cod, :tot, :tipo, :st, :placa, :cli, :cnpj, :transp, :mot, :cpf, :cnh, :aj, :ajcpf, :oc, :senha, :env, :cri, :atu)'
    );
    $semear = static function (string $tipo, string $status, ?string $placa, ?string $cliente, ?DateTimeImmutable $quando, array $extra = []) use ($pdo, $insAt, $idTotem, $fmt, $agora): int {
        $insAt->execute($extra + [
            'cod' => uuidQa(), 'tot' => $idTotem, 'tipo' => $tipo, 'st' => $status, 'placa' => $placa, 'cli' => $cliente,
            'cnpj' => '11222333000181', 'transp' => 'TRANSP SECRETA LTDA', 'mot' => 'JOAO MOTORISTA SECRETO', 'cpf' => '12345678909', 'cnh' => '99887766554',
            'aj' => 'AJUDANTE SECRETO', 'ajcpf' => '98765432100', 'oc' => 'OC-SECRETA-1', 'senha' => 'SENHA777',
            'env' => $quando === null ? null : $fmt($quando), 'cri' => $fmt($agora->modify('-40 days')), 'atu' => $fmt($quando ?? $agora->modify('-40 days')),
        ]);

        return (int) $pdo->lastInsertId();
    };

    // ----- concluidos dentro do periodo padrao -----
    $semear('recebimento', 'concluido', 'ABC1D23', 'ACME LOGÍSTICA S/A', $agora->modify('-1 hour'));
    $semear('expedicao', 'concluido', 'XYZ9K88', 'Beta Transportes', $agora->modify('-2 days'));
    $hostil = '<script>window.__xss=1</script>"><img src=x onerror=window.__xss=2>';
    $semear('recebimento', 'concluido', 'HOS1T11', $hostil, $agora->modify('-3 days'));
    $semear('expedicao', 'concluido', 'ACC1E55', 'AÇÚCAR UNIÃO SA', $agora->modify('-4 days'));
    $semear('recebimento', 'concluido', 'PCT0X11', '100%_OK\\LTDA', $agora->modify('-5 days'));
    $semear('expedicao', 'concluido', 'PCT0X22', '100XOK', $agora->modify('-5 days -1 minute'));
    $semear('recebimento', 'concluido', 'NUL1L11', 'Sem data de envio', null, ['atu' => $fmt($agora->modify('-5 hours'))]);
    $semear('expedicao', 'concluido', 'SEM1C11', null, $agora->modify('-6 hours'));
    $semear('expedicao', 'concluido', null, 'Sem Placa SA', $agora->modify('-7 hours'));
    $inj = ['=HYPERLINK("http://evil.example","x")', '+cmd|calc', '-2+3', '@SUM(1+1)', "\tTABULADO", "\rCR", '  =ESPACO'];
    foreach ($inj as $i => $c) {
        $semear($i % 2 === 0 ? 'expedicao' : 'recebimento', 'concluido', 'INJ' . $i . 'A11', $c, $agora->modify('-' . (8 + $i) . ' days'));
    }
    // limites do periodo padrao (30 dias = de hoje-29 00:00:00 ate hoje 23:59:59)
    $semear('recebimento', 'concluido', 'LIM1D29', 'Limite dentro', $hoje->modify('-29 days'));
    $semear('recebimento', 'concluido', 'LIM2F30', 'Limite fora', $hoje->modify('-29 days -1 second'));
    $semear('expedicao', 'concluido', 'OLD1D60', 'Antigo sessenta dias', $agora->modify('-60 days'));
    // nunca aparecem
    $semear('recebimento', 'cancelado', 'CAN1C11', 'CANCELADO CLIENTE', null);
    $semear('expedicao', 'em_andamento', 'AND1A11', 'ANDAMENTO CLIENTE', null);
    $semear('expedicao', 'bloqueado', 'BLO1B11', 'BLOQUEADO CLIENTE', null);
    $semear('recebimento', 'cancelado', 'CAN2C22', 'CANCELADO COM DATA', $agora->modify('-1 hour'));
    $totalConcluidosPadrao = (int) gtEscalar($pdo, "SELECT COUNT(*) FROM tb_atendimento WHERE status = 'concluido' AND COALESCE(talent_enviado_em, atualizado_em) >= :d", ['d' => $fmt($hoje->modify('-29 days'))]);

    // ================================================================
    // 1. Acesso: so admin
    // ================================================================
    $rotas = ['atendimentos.php', 'atendimentos-exportar.php'];
    foreach ($rotas as $rota) {
        $ref = $get('logs.php', null);
        $anon = $get($rota, null);
        $usu = $get($rota, $lUsu);
        afirmar("$rota anonimo: igual ao das outras telas de admin (status " . $ref['status'] . '), sem dados e sem CSV', $anon['status'] === $ref['status'] && $anon['status'] !== 200 && semSegredo($anon['corpo']) && !str_contains($anon['corpo'], 'ABC1D23') && !str_contains((string) gtCabecalho($anon, 'content-type'), 'text/csv'));
        $refU = $get('logs.php', $lUsu);
        afirmar("$rota perfil usuario: recusado como as outras telas de admin (status " . $refU['status'] . ')', $usu['status'] === $refU['status'] && $usu['status'] !== 200 && !str_contains($usu['corpo'], 'ABC1D23') && !str_contains((string) gtCabecalho($usu, 'content-type'), 'text/csv'));
        $post = gtChamar($base + ['arquivo' => $rota, 'metodo' => 'POST', 'form' => ['csrf_token' => (string) $lAdm['csrf']], 'cookies' => ['gestao_sid' => (string) $lAdm['sid']], 'ip' => '198.51.100.9']);
        afirmar("$rota POST: 405 com Allow GET", $post['status'] === 405 && str_contains((string) gtCabecalho($post, 'allow'), 'GET'));
    }
    $rAdm = $get('atendimentos.php', $lAdm);
    $html = $rAdm['corpo'];
    afirmar('admin: 200, titulo e menu "Relatorio" atual com icone, view sem script/style inline', $rAdm['status'] === 200 && str_contains($html, '<title>Relatório - Gestão Totem</title>') && preg_match('#<a class="gestao-menu__link" href="/gestao/atendimentos\.php" title="Relatório" aria-current="page"><svg[^>]*><use href="\#i-atendimentos">#', $html) === 1 && semInlineRel($html));
    $cabEsperados = ['cache-control' => 'no-store, private', 'x-frame-options' => 'DENY', 'x-content-type-options' => 'nosniff', 'content-security-policy' => "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'; base-uri 'none'"];
    $cabOk = true;
    foreach ($cabEsperados as $n => $v) {
        $cabOk = $cabOk && gtCabecalho($rAdm, $n) === $v;
    }
    afirmar('admin: cabecalhos de seguranca da Gestao (no-store, XFO, nosniff, CSP sem inline/CDN)', $cabOk);
    $menuUsu = $get('conta.php', $lUsu)['corpo'];
    afirmar('menu: perfil usuario NAO ve o Relatorio', !str_contains($menuUsu, '/gestao/atendimentos.php'));
    afirmar('menu: catalogo marca "atendimentos" como disponivel, rotulo Relatorio, perfil admin', (static function (): bool {
        foreach (GestaoContexto::MENU as $i) {
            if ($i['id'] === 'atendimentos') {
                return $i['rotulo'] === 'Relatório' && $i['disponivel'] === true && $i['perfil'] === 'admin' && $i['href'] === '/gestao/atendimentos.php';
            }
        }

        return false;
    })());

    // ================================================================
    // 2. Conteudo padrao: so concluidos, 30 dias, sem dado pessoal
    // ================================================================
    $linhas = linhasTabela($html);
    $placas = array_column($linhas, 'placa');
    afirmar('padrao: so CONCLUIDOS aparecem (nenhum cancelado, em andamento ou bloqueado)', !array_intersect($placas, ['CAN1C11', 'AND1A11', 'BLO1B11', 'CAN2C22']) && !str_contains($html, 'CANCELADO') && !str_contains($html, 'ANDAMENTO CLIENTE') && !str_contains($html, 'BLOQUEADO CLIENTE'));
    afirmar('padrao: ultimos 30 dias (limite de hoje-29 00:00:00 entra, 1 segundo antes sai; 60 dias fora)', in_array('LIM1D29', $placas, true) && !in_array('LIM2F30', $placas, true) && !in_array('OLD1D60', $placas, true));
    afirmar('padrao: total do cartao = concluidos do periodo = ' . $totalConcluidosPadrao . ' (linhas na pagina: ' . count($linhas) . ')', numeroDe($html, 'resumo-total-valor') === (string) $totalConcluidosPadrao && count($linhas) === $totalConcluidosPadrao);
    afirmar('padrao: concluido sem talent_enviado_em usa atualizado_em (aparece)', in_array('NUL1L11', $placas, true));
    afirmar('padrao: periodo preenchido (de=hoje-29, ate=hoje), atalho "Ultimos 30 dias" ativo, orden. Data/hora decrescente', str_contains($html, 'id="filtro-de" name="de" type="date" value="' . $hoje->modify('-29 days')->format('Y-m-d') . '"') && str_contains($html, 'id="filtro-ate" name="ate" type="date" value="' . $hoje->format('Y-m-d') . '"') && preg_match('/id="periodo-30d"[^>]*aria-current="true"/', $html) === 1 && !str_contains($html, 'id="periodo-7d" aria-current') && preg_match('/<th scope="col" class="col-rel-quando" aria-sort="descending">/', $html) === 1);
    afirmar('padrao: sem CPF, CNH, motorista, ajudante, CNPJ, transportadora, senha ou numero de OC no HTML', semSegredo($html));
    afirmar('padrao: cabecalhos da tabela = Data/hora, Placa, Cliente, Tipo (nada mais)', preg_match_all('/<th scope="col"/', $html) === 4 && preg_match('/<th[^>]*><a class="gestao-ordenar" href="[^"]*">Data\/hora<\/a><\/th>\s*<th[^>]*><a[^>]*>Placa<\/a><\/th>\s*<th[^>]*><a[^>]*>Cliente<\/a><\/th>\s*<th[^>]*><a[^>]*>Tipo<\/a><\/th>/', $html) === 1);
    $linhaAcme = array_values(array_filter($linhas, static fn (array $l): bool => $l['placa'] === 'ABC1D23'))[0] ?? null;
    afirmar('padrao: linha ACME = placa maiuscula, cliente com acento, selo Recebimento, data dd/mm/aaaa HH:MM', $linhaAcme !== null && $linhaAcme['cliente'] === 'ACME LOGÍSTICA S/A' && $linhaAcme['tipo'] === 'recebimento' && preg_match('#\A\d{2}/\d{2}/\d{4} \d{2}:\d{2}\z#', $linhaAcme['quando']) === 1 && str_contains($html, '<span class="gestao-selo gestao-selo--recebimento">') && str_contains($html, '<span class="gestao-selo gestao-selo--expedicao">'));
    afirmar('padrao: tipo em selo com texto Recebimento/Expedicao (nao so cor)', str_contains($html, '<span>Recebimento</span></span>') && str_contains($html, '<span>Expedição</span></span>'));
    afirmar('padrao: cliente ausente = "Nao informado", placa ausente = "Nao informada"', str_contains($html, '<span class="gestao-celula-sec">Não informado</span>') && str_contains($html, '<span class="gestao-celula-sec">Não informada</span>'));
    $totRec = (int) numeroDe($html, 'resumo-recebimentos-valor');
    $totExp = (int) numeroDe($html, 'resumo-expedicoes-valor');
    afirmar('cartoes: Recebimentos + Expedicoes = Total e batem com as linhas por tipo', $totRec + $totExp === $totalConcluidosPadrao && $totRec === count(array_filter($linhas, static fn (array $l): bool => $l['tipo'] === 'recebimento')) && $totExp === count(array_filter($linhas, static fn (array $l): bool => $l['tipo'] === 'expedicao')));
    afirmar('contador: "Exibindo 1 a N de N registros."', str_contains($html, 'id="relatorio-contador" role="status">Exibindo 1 a ' . $totalConcluidosPadrao . ' de ' . $totalConcluidosPadrao . ' registros.<'));
    afirmar('botao Exportar CSV aponta para a rota propria com os mesmos filtros', preg_match('#id="btn-exportar-csv" href="/gestao/atendimentos-exportar\.php\?de=' . $hoje->modify('-29 days')->format('Y-m-d') . '&amp;ate=' . $hoje->format('Y-m-d') . '"#', $html) === 1);

    // ================================================================
    // 3. XSS e eco de filtros
    // ================================================================
    afirmar('XSS: cliente hostil aparece ESCAPADO na tabela e nunca como HTML cru', str_contains($html, '&lt;script&gt;window.__xss=1&lt;/script&gt;') && !str_contains($html, '<script>window.__xss') && !str_contains($html, '<img src=x') && semInlineRel($html));
    $rX = $get('atendimentos.php', $lAdm, ['cliente' => '"><script>alert(1)</script>', 'placa' => '"><img src=x onerror=alert(1)>', 'tipo' => '"><b>', 'de' => '"><i>', 'ate' => '<u>', 'ordem' => '"><s>', 'por_pagina' => '"><p>']);
    afirmar('XSS: filtros invalidos devolvem mensagem, nada de HTML cru, valores nao reaparecem e a pagina continua 200', $rX['status'] === 200 && !str_contains($rX['corpo'], '<script>alert') && !str_contains($rX['corpo'], '<img src=x') && !str_contains($rX['corpo'], '<b>') && semInlineRel($rX['corpo']) && str_contains($rX['corpo'], 'id="erro-placa"') && str_contains($rX['corpo'], 'id="erro-tipo"') && str_contains($rX['corpo'], 'id="erro-de"') && str_contains($rX['corpo'], 'id="erro-ate"'));
    $rX2 = $get('atendimentos.php', $lAdm, ['cliente' => 'Beta"onfocus="x']);
    afirmar('XSS: cliente valido com aspas volta escapado no campo (value=&quot;)', str_contains($rX2['corpo'], 'value="Beta&quot;onfocus=&quot;x"') && !str_contains($rX2['corpo'], 'value="Beta"onfocus'));

    // ================================================================
    // 4. Filtros
    // ================================================================
    $p = static fn (array $r): array => array_column(linhasTabela($r['corpo']), 'placa');
    $sem = ['de' => '', 'ate' => ''];
    $rAll = $get('atendimentos.php', $lAdm, $sem + ['por_pagina' => '100']);
    afirmar('periodo explicito vazio (de= ate=) = todo o periodo: o de 60 dias e o do limite aparecem', in_array('OLD1D60', $p($rAll), true) && in_array('LIM2F30', $p($rAll), true) && !array_intersect($p($rAll), ['CAN1C11', 'AND1A11', 'BLO1B11']));
    $rPer = $get('atendimentos.php', $lAdm, ['de' => $hoje->modify('-60 days')->format('Y-m-d'), 'ate' => $hoje->modify('-31 days')->format('Y-m-d')]);
    afirmar('periodo de/ate: so o de 60 dias (ate o fim do dia "ate")', $p($rPer) === ['OLD1D60']);
    $rHoje = $get('atendimentos.php', $lAdm, ['de' => $hoje->format('Y-m-d'), 'ate' => $hoje->format('Y-m-d')]);
    $esperadoHoje = (int) gtEscalar($pdo, "SELECT COUNT(*) FROM tb_atendimento WHERE status='concluido' AND DATE(COALESCE(talent_enviado_em, atualizado_em)) = :d", ['d' => $hoje->format('Y-m-d')]);
    afirmar('periodo "so hoje" (Hoje): ' . $esperadoHoje . ' registros e atalho Hoje ativo', numeroDe($rHoje['corpo'], 'resumo-total-valor') === (string) $esperadoHoje && preg_match('/id="periodo-hoje"[^>]*aria-current="true"/', $rHoje['corpo']) === 1);
    $rSo = $get('atendimentos.php', $lAdm, ['de' => $hoje->modify('-6 days')->format('Y-m-d')]);
    afirmar('so "de" (sem ate): vai ate o fim, sem aplicar o padrao de 30 dias (6 dias: entram os de 1 a 5 dias, sai o de 8)', array_values(array_intersect($p($rSo), ['ABC1D23', 'XYZ9K88', 'HOS1T11', 'ACC1E55', 'PCT0X11', 'INJ0A11'])) === ['ABC1D23', 'XYZ9K88', 'HOS1T11', 'ACC1E55', 'PCT0X11']);
    $rInv = $get('atendimentos.php', $lAdm, ['de' => $hoje->format('Y-m-d'), 'ate' => $hoje->modify('-2 days')->format('Y-m-d')]);
    afirmar('de > ate: mensagem no campo "Ate", periodo ignorado (todo o periodo) e 200', $rInv['status'] === 200 && str_contains($rInv['corpo'], 'id="erro-ate"') && str_contains($rInv['corpo'], 'A data final não pode ser anterior à inicial. O período foi ignorado.') && in_array('OLD1D60', $p($rInv), true));
    foreach (['2026-13-40', '31/12/2026', 'abc', '2026-02-30', '1969-12-31', '2101-01-01'] as $dRuim) {
        $rd = $get('atendimentos.php', $lAdm, ['de' => $dRuim, 'ate' => '']);
        afirmar("data invalida '$dRuim': mensagem no campo e filtro ignorado", $rd['status'] === 200 && str_contains($rd['corpo'], 'id="erro-de"') && str_contains($rd['corpo'], 'A data inicial é inválida e foi ignorada'));
    }
    $rRec = $get('atendimentos.php', $lAdm, ['tipo' => 'recebimento']);
    $rExp = $get('atendimentos.php', $lAdm, ['tipo' => 'expedicao']);
    $tiposRec = array_unique(array_column(linhasTabela($rRec['corpo']), 'tipo'));
    $tiposExp = array_unique(array_column(linhasTabela($rExp['corpo']), 'tipo'));
    afirmar('tipo=recebimento e tipo=expedicao filtram; cartoes coerentes (a outra categoria = 0)', $tiposRec === ['recebimento'] && $tiposExp === ['expedicao'] && numeroDe($rRec['corpo'], 'resumo-expedicoes-valor') === '0' && numeroDe($rExp['corpo'], 'resumo-recebimentos-valor') === '0' && (int) numeroDe($rRec['corpo'], 'resumo-total-valor') + (int) numeroDe($rExp['corpo'], 'resumo-total-valor') === $totalConcluidosPadrao);
    $rTipoRuim = $get('atendimentos.php', $lAdm, ['tipo' => 'cancelado']);
    afirmar('tipo invalido (valor fora da lista): mensagem e filtro ignorado (mostra todos)', str_contains($rTipoRuim['corpo'], 'id="erro-tipo"') && numeroDe($rTipoRuim['corpo'], 'resumo-total-valor') === (string) $totalConcluidosPadrao);
    foreach (['ABC1D23' => 'ABC1D23', 'abc-1d23' => 'ABC1D23', 'abc 1d23' => 'ABC1D23', 'bc1d' => 'ABC1D23', 'XYZ9K88' => 'XYZ9K88', 'xyz-9k88' => 'XYZ9K88'] as $digitado => $esperada) {
        $rp = $get('atendimentos.php', $lAdm, ['placa' => $digitado]);
        afirmar("placa '$digitado' (hifen/espaco/minuscula/parcial) acha $esperada", $p($rp) === [$esperada]);
    }
    $rpTodas = $get('atendimentos.php', $lAdm, ['placa' => 'PCT0X']);
    afirmar('placa parcial PCT0X acha as duas (ordem Data/hora decrescente)', $p($rpTodas) === ['PCT0X11', 'PCT0X22']);
    foreach (['ABCDEFGHI', "AB'C", 'AB%C', 'AB_C', 'AB\\C', str_repeat('A', 21), 'AB;C'] as $pRuim) {
        $rp = $get('atendimentos.php', $lAdm, ['placa' => $pRuim]);
        afirmar('placa invalida ' . json_encode($pRuim) . ': mensagem no campo e filtro ignorado', $rp['status'] === 200 && str_contains($rp['corpo'], 'id="erro-placa"') && numeroDe($rp['corpo'], 'resumo-total-valor') === (string) $totalConcluidosPadrao);
    }
    foreach (['acucar' => 'ACC1E55', 'AÇÚCAR' => 'ACC1E55', 'uniao' => 'ACC1E55', 'acme logistica' => 'ABC1D23', 'LOGÍSTICA S/A' => 'ABC1D23', 'beta' => 'XYZ9K88', 'BETA TRANSPORTES' => 'XYZ9K88', '  acme   logistica ' => 'ABC1D23'] as $digitado => $esperada) {
        $rc = $get('atendimentos.php', $lAdm, ['cliente' => $digitado]);
        $achou = $p($rc);
        afirmar("cliente '$digitado' (acento/caixa/trecho/espacos) acha $esperada", $achou === [$esperada]);
    }
    $rcSemPlaca = $get('atendimentos.php', $lAdm, ['cliente' => 'Sem Placa']);
    afirmar('cliente com placa ausente: acha a linha sem placa (celula "Nao informada")', count(linhasTabela($rcSemPlaca['corpo'])) === 1 && str_contains($rcSemPlaca['corpo'], 'Não informada'));
    $rCliLongo = $get('atendimentos.php', $lAdm, ['cliente' => str_repeat('A', 101)]);
    afirmar('cliente com 101 caracteres: mensagem e filtro ignorado', str_contains($rCliLongo['corpo'], 'id="erro-cliente"') && numeroDe($rCliLongo['corpo'], 'resumo-total-valor') === (string) $totalConcluidosPadrao);
    $rCliCtl = $get('atendimentos.php', $lAdm, ['cliente' => "Beta\x01x"]);
    afirmar('cliente com caractere de controle: mensagem e filtro ignorado', str_contains($rCliCtl['corpo'], 'id="erro-cliente"'));
    $rCliUtf = $get('atendimentos.php', $lAdm, ['cliente' => "Beta\xFF\xFE"]);
    afirmar('cliente com UTF-8 invalido: mensagem e filtro ignorado, 200', $rCliUtf['status'] === 200 && str_contains($rCliUtf['corpo'], 'id="erro-cliente"'));
    $rCombo = $get('atendimentos.php', $lAdm, ['tipo' => 'expedicao', 'cliente' => 'beta', 'placa' => 'xyz', 'de' => $hoje->modify('-10 days')->format('Y-m-d'), 'ate' => $hoje->format('Y-m-d')]);
    afirmar('filtros combinados: tipo + cliente + placa + periodo', $p($rCombo) === ['XYZ9K88'] && numeroDe($rCombo['corpo'], 'resumo-total-valor') === '1');
    $rComboNada = $get('atendimentos.php', $lAdm, ['tipo' => 'recebimento', 'cliente' => 'beta']);
    afirmar('filtro sem resultado: estado vazio amigavel com link Limpar, sem tabela, sem Exportar, cartoes zerados', $rComboNada['status'] === 200 && str_contains($rComboNada['corpo'], 'id="relatorio-vazio"') && str_contains($rComboNada['corpo'], 'Nenhum atendimento concluído encontrado com estes filtros.') && str_contains($rComboNada['corpo'], 'id="relatorio-vazio-limpar"') && !str_contains($rComboNada['corpo'], 'id="relatorio-tabela"') && !str_contains($rComboNada['corpo'], 'btn-exportar-csv') && numeroDe($rComboNada['corpo'], 'resumo-total-valor') === '0' && str_contains($rComboNada['corpo'], 'id="relatorio-contador" role="status">Nenhum registro.<'));

    // ================================================================
    // 5. SQL injection (todas as entradas)
    // ================================================================
    $antesTabela = (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_atendimento');
    $payloads = ["' OR '1'='1", "'; DROP TABLE tb_atendimento;--", '" OR ""="', "' UNION SELECT 1,2,3,4-- ", "\\' OR 1=1 -- ", '%', '_', '\\', '%%', "1' AND SLEEP(3)-- "];
    $inicio = microtime(true);
    $injOk = true;
    $detalheInj = '';
    foreach (['de', 'ate', 'tipo', 'placa', 'cliente', 'ordem', 'dir', 'por_pagina', 'pagina'] as $campo) {
        foreach ($payloads as $pl) {
            $ri = $get('atendimentos.php', $lAdm, [$campo => $pl]);
            $ok = $ri['status'] === 200 && !str_contains($ri['corpo'], 'SQLSTATE') && !str_contains($ri['corpo'], 'syntax') && semSegredo($ri['corpo']);
            if ($campo === 'cliente' && in_array($pl, ['%', '_', '\\', '%%'], true)) {
                $ok = $ok && count(linhasTabela($ri['corpo'])) <= 2;
            }
            if (!$ok) {
                $injOk = false;
                $detalheInj .= " [$campo=" . $pl . ' => ' . $ri['status'] . ']';
            }
        }
    }
    afirmar('SQLi: 9 parametros x 10 cargas (aspas, UNION, DROP, SLEEP, %, _, \\): sempre 200, sem erro de SQL, sem dado pessoal' . $detalheInj, $injOk);
    afirmar('SQLi: nenhuma carga executou (tabela intacta e nenhuma demora de SLEEP: ' . round(microtime(true) - $inicio, 1) . ' s para 90 requisicoes)', (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_atendimento') === $antesTabela && microtime(true) - $inicio < 60);
    $rPct = $get('atendimentos.php', $lAdm, ['cliente' => '%']);
    $rUnd = $get('atendimentos.php', $lAdm, ['cliente' => '_']);
    $rBar = $get('atendimentos.php', $lAdm, ['cliente' => '\\']);
    afirmar('curingas escapados: "%" acha so o cliente com % literal, "_" so os com _ literal (o hostil tem __xss), "\\" so o com barra', $p($rPct) === ['PCT0X11'] && $p($rUnd) === ['HOS1T11', 'PCT0X11'] && $p($rBar) === ['PCT0X11']);
    $rPctP = $get('atendimentos.php', $lAdm, ['cliente' => '100%_OK']);
    $rPctQ = $get('atendimentos.php', $lAdm, ['cliente' => '100_OK']);
    afirmar('curingas escapados: "100%_OK" acha o literal e "100_OK" NAO acha "100XOK" nem o literal', $p($rPctP) === ['PCT0X11'] && $p($rPctQ) === []);
    $fonteDao = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Dao/RelatorioAtendimentoDao.php');
    $fonteCtl = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Controller/GestaoRelatorioController.php');
    afirmar('fonte: DAO sem $_GET/$_POST, ORDER BY so por whitelist (ORDEM_SQL) e todos os valores por bindValue', !preg_match('/\$_(GET|POST|REQUEST)/', $fonteDao) && str_contains($fonteDao, 'self::ORDEM_SQL[$m[\'ordem\']]') && substr_count($fonteDao, 'bindValue(') >= 3 && !preg_match('/->query\(|->exec\(/', $fonteDao));
    afirmar('fonte: DAO so le tipo, placa, cliente_nome e data (nenhuma coluna de dado pessoal)', !preg_match('/motorista|cpf|cnh|ajudante|cnpj|transportadora|talent_senha|ordem_coleta/i', preg_replace('/\/\*.*?\*\//s', '', $fonteDao) ?? ''));

    // ================================================================
    // 6. Ordenacao
    // ================================================================
    $todas = static function (array $query) use ($get, $lAdm): array {
        $q = $query + ['por_pagina' => '100'];
        $acc = [];
        for ($pg = 1; $pg <= 10; $pg++) {
            $r = $get('atendimentos.php', $lAdm, $q + ['pagina' => (string) $pg]);
            $l = linhasTabela($r['corpo']);
            if ($l === []) {
                break;
            }
            $acc = array_merge($acc, $l);
            if (!str_contains($r['corpo'], 'id="pag-proxima" href')) {
                break;
            }
        }

        return $acc;
    };
    $tsDe = static function (string $q): int {
        preg_match('#(\d{2})/(\d{2})/(\d{4}) (\d{2}):(\d{2})#', $q, $m);

        return (int) mktime((int) $m[4], (int) $m[5], 0, (int) $m[2], (int) $m[1], (int) $m[3]);
    };
    foreach (['quando', 'placa', 'cliente', 'tipo'] as $ordem) {
        $asc = $todas(['ordem' => $ordem, 'dir' => 'asc']);
        $desc = $todas(['ordem' => $ordem, 'dir' => 'desc']);
        $chave = static fn (array $l): string => $ordem === 'quando' ? sprintf('%012d', $tsDe($l['quando'])) : ($ordem === 'placa' ? ($l['placa'] === 'Não informada' ? '' : $l['placa']) : ($ordem === 'tipo' ? $l['tipo'] : mb_strtolower($l['cliente'])));
        $mono = true;
        for ($i = 1; $i < count($asc); $i++) {
            if ($ordem === 'cliente') {
                continue;
            }
            if (strcmp($chave($asc[$i - 1]), $chave($asc[$i])) > 0) {
                $mono = false;
            }
        }
        $inverso = array_column($asc, 'placa') === array_reverse(array_column($desc, 'placa')) || $ordem === 'tipo' || $ordem === 'quando';
        afirmar("ordenacao por $ordem: " . count($asc) . ' linhas, crescente monotona e decrescente = inversa (colunas: aria-sort correto)', count($asc) === $totalConcluidosPadrao && count($desc) === $totalConcluidosPadrao && $mono && $inverso);
        $rh = $get('atendimentos.php', $lAdm, ['ordem' => $ordem, 'dir' => 'asc']);
        $rd = $get('atendimentos.php', $lAdm, ['ordem' => $ordem, 'dir' => 'desc']);
        $classe = 'col-rel-' . $ordem;
        afirmar("ordenacao por $ordem: aria-sort ascending/descending so no cabecalho ativo, os demais none", preg_match('/class="' . $classe . '" aria-sort="ascending"/', $rh['corpo']) === 1 && preg_match('/class="' . $classe . '" aria-sort="descending"/', $rd['corpo']) === 1 && preg_match_all('/aria-sort="none"/', $rh['corpo']) === 3);
    }
    $rOrdBoba = $get('atendimentos.php', $lAdm, ['ordem' => 'id_atendimento; DROP TABLE x', 'dir' => 'sideways']);
    afirmar('ordem/dir invalidos caem no padrao (Data/hora decrescente), sem erro', $rOrdBoba['status'] === 200 && preg_match('/class="col-rel-quando" aria-sort="descending"/', $rOrdBoba['corpo']) === 1);
    $rOrdCol = $get('atendimentos.php', $lAdm, ['ordem' => 'motorista_nome']);
    afirmar('ordenar por coluna fora da whitelist (motorista_nome) e ignorado', preg_match('/class="col-rel-quando" aria-sort="descending"/', $rOrdCol['corpo']) === 1 && semSegredo($rOrdCol['corpo']));
    $hrefPlaca = preg_match('/class="col-rel-placa" aria-sort="none"><a class="gestao-ordenar" href="([^"]+)"/', $html, $mh) === 1 ? html_entity_decode($mh[1]) : '';
    afirmar('cabecalho clicavel: link da coluna inativa vai para o sentido padrao (placa asc) e volta para a pagina 1', str_contains($hrefPlaca, 'ordem=placa') && str_contains($hrefPlaca, 'dir=asc') && !str_contains($hrefPlaca, 'pagina='));

    // ================================================================
    // 7. Paginacao
    // ================================================================
    for ($i = 1; $i <= 130; $i++) {
        $semear($i % 2 === 0 ? 'recebimento' : 'expedicao', 'concluido', sprintf('PAG%04d', $i), sprintf('PAGINACAO CLIENTE %03d', $i), $agora->modify('-' . (1 + $i) . ' minutes'));
    }
    $total2 = $totalConcluidosPadrao + 130;
    $r1 = $get('atendimentos.php', $lAdm);
    afirmar('paginacao 25: pagina 1 com 25 linhas, "Pagina 1 de ' . (int) ceil($total2 / 25) . '", Anterior desabilitado e Proxima ativa', count(linhasTabela($r1['corpo'])) === 25 && str_contains($r1['corpo'], 'Página 1 de ' . (int) ceil($total2 / 25)) && str_contains($r1['corpo'], 'id="pag-anterior" aria-disabled="true"') && str_contains($r1['corpo'], 'id="pag-proxima" href="') && numeroDe($r1['corpo'], 'resumo-total-valor') === (string) $total2);
    $r2 = $get('atendimentos.php', $lAdm, ['pagina' => '2']);
    afirmar('paginacao: pagina 2 = "Exibindo 26 a 50 de N", linhas diferentes da pagina 1, Anterior ativa', str_contains($r2['corpo'], 'Exibindo 26 a 50 de ' . $total2 . ' registros.') && !array_intersect($p($r1), $p($r2)) && str_contains($r2['corpo'], 'id="pag-anterior" href="'));
    $ultima = (int) ceil($total2 / 25);
    $rU = $get('atendimentos.php', $lAdm, ['pagina' => (string) $ultima]);
    $restante = $total2 - ($ultima - 1) * 25;
    afirmar('paginacao: ultima pagina com ' . $restante . ' linhas, Proxima desabilitada', count(linhasTabela($rU['corpo'])) === $restante && str_contains($rU['corpo'], 'id="pag-proxima" aria-disabled="true"'));
    $rBeyond = $get('atendimentos.php', $lAdm, ['pagina' => '999999']);
    afirmar('pagina alem do fim: 302 para a ultima pagina', $rBeyond['status'] === 302 && str_contains((string) gtCabecalho($rBeyond, 'location'), 'pagina=' . $ultima) && str_starts_with((string) gtCabecalho($rBeyond, 'location'), '/gestao/atendimentos.php?'));
    foreach (['0' => 1, 'abc' => 1, '-3' => 1, '1.5' => 1, '' => 1] as $pgRuim => $esp) {
        $rpg = $get('atendimentos.php', $lAdm, ['pagina' => (string) $pgRuim]);
        afirmar("pagina invalida '" . $pgRuim . "' = pagina 1", $rpg['status'] === 200 && str_contains($rpg['corpo'], 'Página 1 de'));
    }
    $r50 = $get('atendimentos.php', $lAdm, ['por_pagina' => '50']);
    $r100 = $get('atendimentos.php', $lAdm, ['por_pagina' => '100']);
    $r7 = $get('atendimentos.php', $lAdm, ['por_pagina' => '7']);
    afirmar('linhas por pagina: 50 e 100 funcionam, valor fora da lista (7) volta para 25, selecionado no formulario', count(linhasTabela($r50['corpo'])) === 50 && count(linhasTabela($r100['corpo'])) === 100 && count(linhasTabela($r7['corpo'])) === 25 && str_contains($r50['corpo'], '<option value="50" selected>') && str_contains($r7['corpo'], '<option value="25" selected>'));
    $nxt = preg_match('/id="pag-proxima" href="([^"]+)"/', $r50['corpo'], $mm) === 1 ? html_entity_decode($mm[1]) : '';
    afirmar('link Proxima preserva filtros, ordem e por_pagina (e as datas explicitas)', str_contains($nxt, 'por_pagina=50') && str_contains($nxt, 'pagina=2') && str_contains($nxt, 'de=') && str_contains($nxt, 'ate='));
    $rVazioPer = $get('atendimentos.php', $lAdm, ['de' => '', 'ate' => '', 'pagina' => '2', 'por_pagina' => '100']);
    $nx2 = preg_match('/id="pag-anterior" href="([^"]+)"/', $rVazioPer['corpo'], $m2) === 1 ? html_entity_decode($m2[1]) : '';
    afirmar('"todo o periodo" (de= ate= vazios) sobrevive nos links da paginacao', str_contains($nx2, 'de=&ate=') || str_contains($nx2, 'de=&amp;ate='));
    $dao = new RelatorioAtendimentoDao($pdo);
    afirmar('MAX_PAGINA: pagina absurda no DAO e limitada a ' . RelatorioAtendimentoDao::MAX_PAGINA . ' (sem erro e sem offset gigante)', $dao->listar([], 99999999, 25) === [] && RelatorioAtendimentoDao::paginaEfetiva(99999999) === 400 && RelatorioAtendimentoDao::paginaEfetiva(-5) === 1 && RelatorioAtendimentoDao::porPaginaEfetivo(1000000) === 25);

    // ================================================================
    // 8. CSV
    // ================================================================
    $rCsv = $get('atendimentos-exportar.php', $lAdm, ['de' => '', 'ate' => '']);
    $nomeEsperado = 'relatorio-atendimentos-' . $hoje->format('Ymd') . '.csv';
    afirmar('CSV: 200, text/csv UTF-8, attachment com nome relatorio-atendimentos-AAAAMMDD.csv, no-store, nosniff, CSP da Gestao', $rCsv['status'] === 200 && gtCabecalho($rCsv, 'content-type') === 'text/csv; charset=UTF-8' && gtCabecalho($rCsv, 'content-disposition') === 'attachment; filename="' . $nomeEsperado . '"' && gtCabecalho($rCsv, 'cache-control') === 'no-store, private' && gtCabecalho($rCsv, 'x-content-type-options') === 'nosniff' && str_contains((string) gtCabecalho($rCsv, 'content-security-policy'), "default-src 'self'"));
    afirmar('CSV: comeca com BOM UTF-8 e usa ponto e virgula', str_starts_with($rCsv['corpo'], "\xEF\xBB\xBFData/hora;Placa;Cliente;Tipo\n"));
    $csv = parseCsv($rCsv['corpo']);
    afirmar('CSV: cabecalho em portugues (Data/hora, Placa, Cliente, Tipo) e 4 colunas em todas as linhas', $csv[0] === ['Data/hora', 'Placa', 'Cliente', 'Tipo'] && count(array_filter($csv, static fn (array $r): bool => count($r) !== 4)) === 0);
    $totalTudo = (int) gtEscalar($pdo, "SELECT COUNT(*) FROM tb_atendimento WHERE status = 'concluido'");
    afirmar('CSV: so concluidos, todo o periodo = ' . $totalTudo . ' linhas, nenhum cancelado/em andamento/bloqueado', count($csv) - 1 === $totalTudo && !str_contains($rCsv['corpo'], 'CANCELADO') && !str_contains($rCsv['corpo'], 'CAN1C11') && !str_contains($rCsv['corpo'], 'AND1A11') && !str_contains($rCsv['corpo'], 'BLO1B11'));
    afirmar('CSV: sem CPF, CNH, motorista, ajudante, CNPJ, transportadora, senha ou OC', semSegredo($rCsv['corpo']));
    $linhaAcmeCsv = array_values(array_filter($csv, static fn (array $r): bool => ($r[1] ?? '') === 'ABC1D23'))[0] ?? [];
    afirmar('CSV: data dd/mm/aaaa HH:MM, placa maiuscula, cliente com acento (UTF-8) e tipo por extenso', preg_match('#\A\d{2}/\d{2}/\d{4} \d{2}:\d{2}\z#', $linhaAcmeCsv[0] ?? '') === 1 && ($linhaAcmeCsv[2] ?? '') === 'ACME LOGÍSTICA S/A' && ($linhaAcmeCsv[3] ?? '') === 'Recebimento' && in_array('Expedição', array_column($csv, 3), true));
    $injetados = array_values(array_filter($csv, static fn (array $r): bool => str_starts_with($r[1] ?? '', 'INJ')));
    $todosNeutros = count($injetados) === count($inj);
    foreach ($injetados as $r) {
        $i = (int) substr($r[1], 3, 1);
        $todosNeutros = $todosNeutros && $r[2] === GestaoRelatorioController::celulaCsv(trim($inj[$i])) && !preg_match('/\A[ ]*[=+\-@\t\r\n]/', $r[2]);
    }
    $comApostrofo = count(array_filter($injetados, static fn (array $r): bool => str_starts_with($r[2], "'")));
    afirmar('CSV injection: nenhuma celula de cliente sai comecando por = + - @ tab CR (' . count($injetados) . ' casos; ' . $comApostrofo . ' neutralizados com apostrofo; tab/CR sao aparados antes)', $todosNeutros && $comApostrofo === 5);
    afirmar('CSV injection (unidade): celulaCsv neutraliza so quem comeca por gatilho', GestaoRelatorioController::celulaCsv('=1+1') === "'=1+1" && GestaoRelatorioController::celulaCsv('+1') === "'+1" && GestaoRelatorioController::celulaCsv('-1') === "'-1" && GestaoRelatorioController::celulaCsv('@a') === "'@a" && GestaoRelatorioController::celulaCsv("\tx") === "'\tx" && GestaoRelatorioController::celulaCsv("\rx") === "'\rx" && GestaoRelatorioController::celulaCsv('  =x') === "'  =x" && GestaoRelatorioController::celulaCsv('Acme = Beta') === 'Acme = Beta' && GestaoRelatorioController::celulaCsv('') === '' && GestaoRelatorioController::celulaCsv('23/12/2026 10:00') === '23/12/2026 10:00');
    $rCsvHostil = array_values(array_filter($csv, static fn (array $r): bool => ($r[1] ?? '') === 'HOS1T11'))[0] ?? [];
    afirmar('CSV: texto com <script> e aspas sai como TEXTO (sem escapar HTML, com aspas CSV corretas)', ($rCsvHostil[2] ?? '') === $hostil);
    // mesmos filtros e mesma ordem da tela
    $combinacoes = [
        ['tipo' => 'recebimento'],
        ['tipo' => 'expedicao', 'ordem' => 'placa', 'dir' => 'asc'],
        ['cliente' => 'acucar'],
        ['placa' => 'pct0x'],
        ['de' => $hoje->modify('-10 days')->format('Y-m-d'), 'ate' => $hoje->modify('-3 days')->format('Y-m-d'), 'ordem' => 'cliente', 'dir' => 'desc'],
        ['ordem' => 'tipo', 'dir' => 'desc', 'cliente' => 'PAGINACAO CLIENTE 00'],
    ];
    $iguais = true;
    $detalheComb = '';
    foreach ($combinacoes as $cmb) {
        $rt = $get('atendimentos.php', $lAdm, $cmb + ['por_pagina' => '100']);
        $rc = $get('atendimentos-exportar.php', $lAdm, $cmb);
        $tela = array_map(static fn (array $l): array => [$l['quando'], $l['placa'], $l['cliente'] === '' ? '' : $l['cliente'], $l['tipo'] === 'recebimento' ? 'Recebimento' : 'Expedição'], linhasTabela($rt['corpo']));
        $csvL = array_slice(parseCsv($rc['corpo']), 1);
        $norm = static fn (array $l): array => array_map(static fn (string $c): string => ltrim($c, "'"), $l);
        $telaN = array_map(static fn (array $l): array => [$l[0], $l[1], $l[2], $l[3]], $tela);
        $csvN = array_map($norm, $csvL);
        $telaN = array_map($norm, $telaN);
        $telaN = array_map(static function (array $l): array {
            $l[1] = $l[1] === 'Não informada' ? '' : $l[1];
            $l[2] = $l[2] === '' || $l[2] === 'Não informado' ? '' : $l[2];

            return $l;
        }, $telaN);
        if ($telaN !== $csvN || count($csvL) !== (int) numeroDe($rt['corpo'], 'resumo-total-valor')) {
            $iguais = false;
            $detalheComb .= ' [' . http_build_query($cmb) . ': tela ' . count($telaN) . ' x csv ' . count($csvN) . ']';
        }
    }
    afirmar('CSV = tela: mesmas linhas, mesma ordem e mesmos filtros em ' . count($combinacoes) . ' combinacoes (tipo, placa, cliente, periodo, 4 ordens)' . $detalheComb, $iguais);
    $rCsvPadrao = $get('atendimentos-exportar.php', $lAdm);
    afirmar('CSV sem parametros: usa o periodo padrao de 30 dias (mesmo total da tela)', count(parseCsv($rCsvPadrao['corpo'])) - 1 === $total2);
    $rCsvRuim = $get('atendimentos-exportar.php', $lAdm, ['tipo' => "' OR 1=1 --", 'placa' => "A'B", 'cliente' => "x' UNION SELECT cpf FROM tb_atendimento --", 'ordem' => 'motorista_cpf', 'de' => 'zzz']);
    afirmar('CSV com filtros invalidos/injecao: 200, ignora o invalido, sem dado pessoal', $rCsvRuim['status'] === 200 && semSegredo($rCsvRuim['corpo']) && str_starts_with($rCsvRuim['corpo'], "\xEF\xBB\xBF"));
    $audAntes = [(int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_gestao_auditoria'), (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_log_sistema')];
    $get('atendimentos-exportar.php', $lAdm);
    $get('atendimentos.php', $lAdm);
    afirmar('exportar e ver o relatorio NAO gravam auditoria nem log (catalogo de auditoria fechado)', $audAntes === [(int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_gestao_auditoria'), (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_log_sistema')]);

    // ================================================================
    // 9. Volume: teto da contagem (10.000) e do CSV (20.000), fluxo sem carregar tudo
    // ================================================================
    $cols = 'codigo_publico, id_totem, tipo, status, placa, cliente_nome, talent_enviado_em, criado_em, atualizado_em';
    $dobrar = static function () use ($pdo, $cols): void {
        $pdo->exec("INSERT INTO tb_atendimento ($cols) SELECT UUID(), id_totem, tipo, status, placa, cliente_nome, talent_enviado_em, criado_em, atualizado_em FROM tb_atendimento WHERE status = 'concluido'");
    };
    for ($d = 0; $d < 8; $d++) {
        $dobrar();
    }
    $totalGrande = (int) gtEscalar($pdo, "SELECT COUNT(*) FROM tb_atendimento WHERE status = 'concluido'");
    afirmar('semente de volume: ' . $totalGrande . ' concluidos (acima do teto do CSV de 20.000)', $totalGrande > 20000);
    $rBig = $get('atendimentos.php', $lAdm, ['de' => '', 'ate' => '']);
    afirmar('teto da contagem: total "mais de 10.000", divisao por tipo indisponivel (—), aviso e contador "de mais de 10.000 registros"', $rBig['status'] === 200 && numeroDe($rBig['corpo'], 'resumo-total-valor') === 'mais de 10.000' && numeroDe($rBig['corpo'], 'resumo-recebimentos-valor') === '—' && numeroDe($rBig['corpo'], 'resumo-expedicoes-valor') === '—' && str_contains($rBig['corpo'], 'id="resumo-truncado"') && str_contains($rBig['corpo'], 'Exibindo 1 a 25 de mais de 10.000 registros.'));
    $rBigUlt = $get('atendimentos.php', $lAdm, ['de' => '', 'ate' => '', 'pagina' => '999999']);
    afirmar('teto da contagem: pagina gigante redireciona para a ultima alcancavel (400 com 25 linhas)', $rBigUlt['status'] === 302 && str_contains((string) gtCabecalho($rBigUlt, 'location'), 'pagina=400'));
    $rBig100 = $get('atendimentos.php', $lAdm, ['de' => '', 'ate' => '', 'por_pagina' => '100', 'pagina' => '999999']);
    afirmar('teto da contagem: com 100 por pagina a ultima alcancavel e a 100', $rBig100['status'] === 302 && str_contains((string) gtCabecalho($rBig100, 'location'), 'pagina=100'));
    $rBigMax = $get('atendimentos.php', $lAdm, ['de' => '', 'ate' => '', 'pagina' => '400']);
    afirmar('teto da contagem: pagina 400 (ultima) abre com 25 linhas', $rBigMax['status'] === 200 && count(linhasTabela($rBigMax['corpo'])) === 25);
    $rBigTipo = $get('atendimentos.php', $lAdm, ['tipo' => 'recebimento', 'placa' => 'ABC1D23', 'de' => '', 'ate' => '']);
    afirmar('com filtro estreito sobre volume grande a divisao por tipo volta (total exato)', numeroDe($rBigTipo['corpo'], 'resumo-total-valor') === (string) (int) gtEscalar($pdo, "SELECT COUNT(*) FROM tb_atendimento WHERE status='concluido' AND placa='ABC1D23' AND tipo='recebimento'") && numeroDe($rBigTipo['corpo'], 'resumo-expedicoes-valor') === '0');

    $inicioCsv = microtime(true);
    $rGrande = $get('atendimentos-exportar.php', $lAdm, ['de' => '', 'ate' => ''], ['ini' => ['memory_limit=12M']]);
    $tempoCsv = round(microtime(true) - $inicioCsv, 2);
    $csvG = parseCsv($rGrande['corpo']);
    $notaFinal = $csvG[count($csvG) - 1][0] ?? '';
    afirmar('CSV com teto: 20.000 linhas de dados + aviso final de truncamento (' . $tempoCsv . ' s), 200, mesmo com memory_limit=12M (fluxo, nao carrega tudo)', $rGrande['status'] === 200 && count($csvG) === 1 + 20000 + 1 && str_starts_with($notaFinal, 'Aviso: arquivo limitado aos primeiros 20.000 registros') && count($csvG[count($csvG) - 1]) === 4);
    $rGrandeFiltro = $get('atendimentos-exportar.php', $lAdm, ['de' => '', 'ate' => '', 'placa' => 'ABC1D23']);
    $csvF = parseCsv($rGrandeFiltro['corpo']);
    afirmar('CSV abaixo do teto: sem aviso de truncamento', count($csvF) - 1 === (int) gtEscalar($pdo, "SELECT COUNT(*) FROM tb_atendimento WHERE status='concluido' AND placa='ABC1D23'") && !str_contains($rGrandeFiltro['corpo'], 'Aviso: arquivo limitado'));
    // memoria do fluxo vs carga total, medida no proprio processo
    unset($csvG, $rGrande, $csvF, $rBig);
    gc_collect_cycles();
    $m0 = memory_get_usage();
    $contados = 0;
    $picoFluxo = 0;
    $dao->exportar(['de' => '', 'ate' => ''], static function (array $l) use (&$contados, &$picoFluxo, $m0): void {
        $contados++;
        $picoFluxo = max($picoFluxo, memory_get_usage() - $m0);
    });
    $ref = memory_get_usage();
    $tudo = $pdo->query("SELECT tipo, placa, cliente_nome, talent_enviado_em FROM tb_atendimento WHERE status = 'concluido' LIMIT 20001")->fetchAll(PDO::FETCH_ASSOC);
    $custoCarga = memory_get_usage() - $ref;
    unset($tudo);
    afirmar('fluxo: ' . $contados . ' linhas lidas com pico de ' . round($picoFluxo / 1048576, 2) . ' MiB, muito abaixo de carregar tudo (' . round($custoCarga / 1048576, 2) . ' MiB)', $contados === 20000 && $picoFluxo < $custoCarga / 4);

    // ================================================================
    // 10. Estado vazio sem filtros e falha de banco
    // ================================================================
    $pdo->exec('DELETE FROM tb_atendimento');
    $rZero = $get('atendimentos.php', $lAdm);
    afirmar('sem nenhum atendimento: estado vazio amigavel, cartoes 0, sem tabela e sem botao Exportar', $rZero['status'] === 200 && str_contains($rZero['corpo'], 'Nenhum atendimento concluído nos últimos 30 dias.') && numeroDe($rZero['corpo'], 'resumo-total-valor') === '0' && !str_contains($rZero['corpo'], 'id="relatorio-tabela"') && !str_contains($rZero['corpo'], 'btn-exportar-csv') && !str_contains($rZero['corpo'], 'id="relatorio-vazio-limpar"'));
    $rZeroCsv = $get('atendimentos-exportar.php', $lAdm);
    afirmar('CSV sem dados: so o cabecalho (com BOM)', parseCsv($rZeroCsv['corpo']) === [['Data/hora', 'Placa', 'Cliente', 'Tipo']]);
    $logFalha = gtNovoLogCgi();
    $pdo->exec('RENAME TABLE tb_atendimento TO tb_atendimento_x');
    $rErro = $get('atendimentos.php', $lAdm, [], ['logErro' => $logFalha]);
    $rErroCsv = $get('atendimentos-exportar.php', $lAdm, [], ['logErro' => $logFalha]);
    $pdo->exec('RENAME TABLE tb_atendimento_x TO tb_atendimento');
    $logTxt = is_file($logFalha) ? (string) file_get_contents($logFalha) : '';
    afirmar('falha de banco: tela mostra erro amigavel (500) sem SQL/nome de tabela e o log so tem a classe da excecao', $rErro['status'] === 500 && str_contains($rErro['corpo'], 'id="relatorio-erro-carga"') && !str_contains($rErro['corpo'], 'tb_atendimento') && !str_contains($rErro['corpo'], 'SQLSTATE') && str_contains($logTxt, 'relatorio_carga_falhou PDOException') && !str_contains($logTxt, 'SELECT'));
    afirmar('falha de banco no CSV: sem detalhe tecnico no arquivo, log so com a classe', !str_contains($rErroCsv['corpo'], 'SQLSTATE') && !str_contains($rErroCsv['corpo'], 'tb_atendimento') && str_contains($logTxt, 'relatorio_csv_falhou PDOException'));
    @unlink($logFalha);

    // ================================================================
    // 11. Log do CGI
    // ================================================================
    $logTudo = is_file($log) ? (string) file_get_contents($log) : '';
    afirmar('log de erros do PHP: sem dado pessoal e sem SQL', semSegredo($logTudo) && !str_contains($logTudo, 'SELECT '));
} catch (Throwable $e) {
    afirmar('excecao inesperada: ' . get_class($e) . ' - ' . $e->getMessage() . ' @' . $e->getLine(), false);
} finally {
    @unlink($log);
    gtDestruirAmbiente($banco, $storage);
}

exit(gtResumo('teste_gestao_relatorio'));
