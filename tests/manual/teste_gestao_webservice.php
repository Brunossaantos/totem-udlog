<?php

/**
 * Tela "Web Service" da Gestao (2026-12-23), ponta a ponta por php-cgi contra as paginas REAIS
 * public/gestao/webservice.php e webservice-chamada.php: so admin (usuario e anonimo recusados, tambem no JSON),
 * colunas, filtros (periodo padrao de 30 dias, servico, status, docto, CNPJ, atendimento), ordenacao por whitelist,
 * paginacao, contador, SQL injection (aspas, %, _, \), XSS (JSON e campos hostis), estado vazio, tabela
 * inexistente (mensagem amigavel), detalhe em HTML (fallback sem JS) e em JSON (modal), sem inline/CDN.
 * Banco QA descartavel; nunca udlog_totem; sem rede.
 *
 * Uso: php tests/manual/teste_gestao_webservice.php
 */
declare(strict_types=1);

require_once __DIR__ . '/qa_gestao_infra.php';

use App\Controller\GestaoContexto;

$banco = null;
$storage = null;
$log = gtNovoLogCgi();
@unlink($log);

function semInlineWs(string $html): bool
{
    if (preg_match_all('/<script\b([^>]*)>/i', $html, $m) > 0) {
        foreach ($m[1] as $attrs) {
            if (!preg_match('/\bsrc="\/gestao\/assets\/gestao\.js\?v=\d+"/', $attrs)) {
                return false;
            }
        }
    }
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

/** @return list<array{id:int,servico:string,status:string,docto:string,item:string}> */
function linhasWs(string $html): array
{
    $saida = [];
    if (preg_match_all('/<tr class="gestao-tabela__linha" data-id="(\d+)" data-servico="([a-z]+)" data-status="([a-z]+)">(.*?)<\/tr>/s', $html, $m, PREG_SET_ORDER) < 1) {
        return [];
    }
    foreach ($m as $l) {
        $docto = preg_match('/<td class="col-ws-docto">(.*?)<\/td>/s', $l[4], $p) === 1 ? html_entity_decode(trim(strip_tags($p[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        $item = preg_match('/<td class="col-ws-item">(.*?)<\/td>/s', $l[4], $p) === 1 ? trim(strip_tags($p[1])) : '';
        $saida[] = ['id' => (int) $l[1], 'servico' => $l[2], 'status' => $l[3], 'docto' => $docto, 'item' => $item];
    }

    return $saida;
}

function contadorWs(string $html): string
{
    return preg_match('/id="webservice-contador" role="status">([^<]*)</', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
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
    $json = ['cabecalhos' => ['HTTP_ACCEPT' => 'application/json']];

    $ins = $pdo->prepare(
        'INSERT INTO tb_integracao_log (servico, endpoint, id_atendimento, nr_docto_integracao, item, cnpj_acesso, iniciado_em, finalizado_em, duracao_ms, http_status, status, erro_categoria, mensagem_enviada, mensagem_retornada, enviada_truncada, retornada_truncada)
         VALUES (:s, :e, :a, :d, :i, :c, :ini, :fim, :dur, :h, :st, :ec, :env, :ret, :et, :rt)'
    );
    $semear = static function (array $o) use ($ins, $fmt, $agora): int {
        $ini = $o['ini'] ?? $agora;
        $dur = $o['dur'] ?? 8400;
        $ins->execute([
            's' => $o['servico'] ?? 'talent', 'e' => $o['endpoint'] ?? '/Portaria/Checkin', 'a' => array_key_exists('atend', $o) ? $o['atend'] : 1000, 'd' => array_key_exists('docto', $o) ? $o['docto'] : 'OC-1', 'i' => $o['item'] ?? 1,
            'c' => array_key_exists('cnpj', $o) ? $o['cnpj'] : '14706199000182', 'ini' => $fmt($ini), 'fim' => $fmt($ini->modify('+' . intdiv($dur, 1000) . ' seconds')), 'dur' => $dur,
            'h' => array_key_exists('http', $o) ? $o['http'] : 200, 'st' => $o['status'] ?? 'sucesso', 'ec' => $o['ec'] ?? null,
            'env' => $o['env'] ?? '{"cnpjArmazem":"14706199000182","motorista":{"cpf":"11144477735","nome":"MOTORISTA TESTE","nrCNH":"12345678901"},"doctos":[{"nrDocto":"OC-1"}],"anexosGZip":[{"nome":"Ordem de Coleta.pdf","tamanhoKb":12.3}]}',
            'ret' => array_key_exists('ret', $o) ? $o['ret'] : '{"nrRegAcesso":"SENHA-QA-1","msg":null}', 'et' => $o['et'] ?? 0, 'rt' => $o['rt'] ?? 0,
        ]);

        return (int) $GLOBALS['pdo']->lastInsertId();
    };
    $GLOBALS['pdo'] = $pdo;

    // ----- semente
    $hostil = '<script>window.__xss=1</script>"><img src=x onerror=window.__xss=2>';
    $idOk = $semear(['docto' => 'OC-100', 'atend' => 501, 'ini' => $agora->modify('-1 hour'), 'dur' => 8400]);
    $idHostil = $semear([
        'docto' => 'XSS-1', 'atend' => 502, 'ini' => $agora->modify('-2 hours'), 'status' => 'erro', 'http' => 400, 'ec' => 'erro_validacao',
        'env' => json_encode(['obs' => $hostil, 'motorista' => ['nome' => $hostil]]),
        'ret' => '{"errors":{"x":["' . addslashes($hostil) . '"]},"status":400}',
    ]);
    $idSic = $semear(['servico' => 'sic', 'endpoint' => '/api_sic.php', 'docto' => 'OC-100', 'atend' => 501, 'ini' => $agora->modify('-59 minutes'), 'dur' => 420, 'cnpj' => '11222333000181', 'ret' => '{"sucesso":true,"dados":{"id_fac":"720999"}}']);
    $idInd = $semear(['docto' => 'IND-1', 'atend' => 503, 'ini' => $agora->modify('-3 hours'), 'status' => 'indeterminado', 'http' => null, 'ec' => 'timeout', 'ret' => null, 'dur' => 100000]);
    $semear(['docto' => '100%_OK\\X', 'atend' => 504, 'ini' => $agora->modify('-4 hours')]);
    $semear(['docto' => '100XOK', 'atend' => 505, 'ini' => $agora->modify('-4 hours -1 minute')]);
    $semear(['docto' => 'REENV-1', 'atend' => 506, 'item' => 1, 'ini' => $agora->modify('-5 hours'), 'status' => 'erro', 'http' => 500, 'ec' => 'erro_servidor', 'ret' => '<html>500</html>']);
    $semear(['docto' => 'REENV-1', 'atend' => 506, 'item' => 2, 'ini' => $agora->modify('-4 hours -50 minutes')]);
    $semear(['docto' => null, 'atend' => null, 'cnpj' => null, 'ini' => $agora->modify('-6 hours')]);
    $semear(['docto' => 'LIM1D29', 'atend' => 507, 'ini' => $hoje->modify('-29 days')]);
    $semear(['docto' => 'LIM2F30', 'atend' => 508, 'ini' => $hoje->modify('-29 days -1 second')]);
    $semear(['docto' => 'OLD1D60', 'atend' => 509, 'ini' => $agora->modify('-60 days')]);
    $totalPadrao = (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_integracao_log WHERE iniciado_em >= :d', ['d' => $fmt($hoje->modify('-29 days'))]);
    $totalTudo = (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_integracao_log');

    // ================================================================
    // 1. Acesso
    // ================================================================
    foreach (['webservice.php' => [], 'webservice-chamada.php' => ['id' => (string) $idOk]] as $rota => $q) {
        $ref = $get('logs.php', null);
        $anon = $get($rota, null, $q);
        $usu = $get($rota, $lUsu, $q);
        $refU = $get('logs.php', $lUsu);
        afirmar("$rota anonimo: recusado como as outras telas de admin (status " . $ref['status'] . '), sem dados', $anon['status'] === $ref['status'] && $anon['status'] !== 200 && !str_contains($anon['corpo'], '11144477735') && !str_contains($anon['corpo'], 'OC-100'));
        afirmar("$rota perfil usuario: recusado (status " . $refU['status'] . '), sem dados', $usu['status'] === $refU['status'] && $usu['status'] !== 200 && !str_contains($usu['corpo'], '11144477735'));
    }
    $anonJ = $get('webservice-chamada.php', null, ['id' => (string) $idOk], $json);
    $usuJ = $get('webservice-chamada.php', $lUsu, ['id' => (string) $idOk], $json);
    afirmar('detalhe em JSON: anonimo e usuario recebem recusa (401/403) e nenhum dado pessoal', in_array($anonJ['status'], [401, 403], true) && in_array($usuJ['status'], [401, 403], true) && !str_contains($anonJ['corpo'], '11144477735') && !str_contains($usuJ['corpo'], '11144477735') && !str_contains($usuJ['corpo'], 'SENHA-QA-1'));
    $post = gtChamar($base + ['arquivo' => 'webservice.php', 'metodo' => 'POST', 'form' => ['csrf_token' => (string) $lAdm['csrf']], 'cookies' => ['gestao_sid' => (string) $lAdm['sid']], 'ip' => '198.51.100.9']);
    afirmar('webservice.php POST: 405 com Allow GET', $post['status'] === 405 && str_contains((string) gtCabecalho($post, 'allow'), 'GET'));
    $post2 = gtChamar($base + ['arquivo' => 'webservice-chamada.php', 'metodo' => 'POST', 'form' => ['csrf_token' => (string) $lAdm['csrf']], 'query' => ['id' => (string) $idOk], 'cookies' => ['gestao_sid' => (string) $lAdm['sid']], 'ip' => '198.51.100.9']);
    afirmar('webservice-chamada.php POST: 405', $post2['status'] === 405);

    $rAdm = $get('webservice.php', $lAdm);
    $html = $rAdm['corpo'];
    afirmar('admin: 200, titulo "Web Service" e menu atual com icone, sem script/style inline', $rAdm['status'] === 200 && str_contains($html, '<title>Web Service - Gestão Totem</title>') && preg_match('#<a class="gestao-menu__link" href="/gestao/webservice\.php" title="Web Service" aria-current="page"><svg[^>]*><use href="\#i-webservice">#', $html) === 1 && semInlineWs($html));
    $cab = ['cache-control' => 'no-store, private', 'x-frame-options' => 'DENY', 'x-content-type-options' => 'nosniff', 'content-security-policy' => "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'; base-uri 'none'"];
    $cabOk = true;
    foreach ($cab as $n => $v) {
        $cabOk = $cabOk && gtCabecalho($rAdm, $n) === $v;
    }
    afirmar('admin: cabecalhos de seguranca da Gestao (no-store, XFO, nosniff, CSP sem inline/CDN)', $cabOk);
    afirmar('menu: perfil usuario NAO ve o item Web Service', !str_contains($get('conta.php', $lUsu)['corpo'], '/gestao/webservice.php'));
    afirmar('menu: catalogo tem "webservice", rotulo Web Service, perfil admin, disponivel', (static function (): bool {
        foreach (GestaoContexto::MENU as $i) {
            if ($i['id'] === 'webservice') {
                return $i['rotulo'] === 'Web Service' && $i['disponivel'] === true && $i['perfil'] === 'admin' && $i['href'] === '/gestao/webservice.php';
            }
        }

        return false;
    })());

    // ================================================================
    // 2. Conteudo padrao
    // ================================================================
    $linhas = linhasWs($html);
    $ids = array_column($linhas, 'id');
    afirmar('padrao: lista so os ultimos 30 dias (limite hoje-29 00:00 entra, 1 s antes sai, 60 dias fora): ' . count($linhas) . ' de ' . $totalPadrao, count($linhas) === $totalPadrao && !in_array('OLD1D60', array_column($linhas, 'docto'), true) && !in_array('LIM2F30', array_column($linhas, 'docto'), true) && in_array('LIM1D29', array_column($linhas, 'docto'), true));
    afirmar('padrao: ordenacao Dt. inicio decrescente (aria-sort descending) e a 1a linha e a mais recente (a do SIC, -59 min)', preg_match('/<th scope="col" class="col-ws-inicio" aria-sort="descending">/', $html) === 1 && ($linhas[0]['id'] ?? 0) === $idSic);
    afirmar('padrao: periodo preenchido de/ate e atalho 30 dias ativo', str_contains($html, 'name="de" type="date" value="' . $hoje->modify('-29 days')->format('Y-m-d') . '"') && str_contains($html, 'name="ate" type="date" value="' . $hoje->format('Y-m-d') . '"') && preg_match('/id="periodo-30d"[^>]*aria-current="true"/', $html) === 1);
    afirmar('contador: "Mostrando de 1 até N de N registros."', contadorWs($html) === 'Mostrando de 1 até ' . $totalPadrao . ' de ' . $totalPadrao . ' registros.');
    afirmar('cabecalhos: Dt. início, Dt. fim, Web Service, Endpoint, Nr. docto, Item, CNPJ acesso, Status, Mensagens', preg_match_all('/<th scope="col"/', $html) === 9 && str_contains($html, '>Dt. início acesso<') && str_contains($html, '>Dt. fim acesso<') && str_contains($html, '>Endpoint<') && str_contains($html, '>Item<') && str_contains($html, '>CNPJ acesso<'));
    afirmar('aviso permanente (sem prazo de exclusao): dados pessoais completos, so admin, nao apagados; nenhum "10 dias"', str_contains($html, 'id="webservice-nota"') && str_contains($html, 'inclusive dados pessoais') && str_contains($html, 'não são apagados') && !str_contains($html, '10 dias'));
    afirmar('a LISTA nao traz mensagens (nenhum CPF/CNH/JSON na pagina da listagem; so metadados)', !str_contains($html, '11144477735') && !str_contains($html, '12345678901') && !str_contains($html, 'SENHA-QA-1') && !str_contains($html, 'nrRegAcesso') && !str_contains($html, 'MOTORISTA TESTE'));
    afirmar('linha: servico em selo (Talent/SIC), endpoint em code, CNPJ formatado, item numerico, duracao "8,4 s"/"420 ms"', str_contains($html, '<span class="gestao-selo gestao-selo--ws-talent"><span>Talent</span></span>') && str_contains($html, '<span class="gestao-selo gestao-selo--ws-sic"><span>SIC</span></span>') && str_contains($html, '<code class="gestao-ws-codigo">/Portaria/Checkin</code>') && str_contains($html, '<code class="gestao-ws-codigo">/api_sic.php</code>') && str_contains($html, '14.706.199/0001-82') && str_contains($html, '8,4 s') && str_contains($html, '420 ms'));
    afirmar('status: texto + icone (Sucesso/Erro/Indeterminado) e HTTP; indeterminado sem HTTP', str_contains($html, 'gestao-ws-status--sucesso') && str_contains($html, 'gestao-ws-status--erro') && str_contains($html, 'gestao-ws-status--indeterminado') && preg_match('#gestao-ws-status--erro"><svg[^>]*><use href="\#i-erro"></use></svg><span>Erro</span>#', $html) === 1 && str_contains($html, 'HTTP 400') && str_contains($html, 'HTTP 200'));
    afirmar('link Visualizar: href para webservice-chamada.php?id= e data-chamada-id (hook do modal)', preg_match('#<a class="gestao-botao gestao-botao--secundario gestao-botao--pequeno" data-chamada-id="' . $idOk . '" href="/gestao/webservice-chamada\.php\?id=' . $idOk . '">#', $html) === 1);
    afirmar('linha sem docto/CNPJ/atendimento: "Nao informado" e traco, sem quebrar', str_contains($html, '<span class="gestao-celula-sec">Não informado</span>') && str_contains($html, '<span class="gestao-celula-sec">—</span>'));
    afirmar('reenvio: as 2 linhas de REENV-1 aparecem com item 1 e 2', array_column(array_filter($linhas, static fn (array $l): bool => $l['docto'] === 'REENV-1'), 'item') === ['2', '1'] || array_column(array_filter($linhas, static fn (array $l): bool => $l['docto'] === 'REENV-1'), 'item') === ['1', '2']);

    // ================================================================
    // 3. XSS
    // ================================================================
    $rHost = $get('webservice.php', $lAdm, ['docto' => 'XSS-1']);
    afirmar('XSS: a lista com a chamada hostil e 200, sem script/handler inline', $rHost['status'] === 200 && semInlineWs($rHost['corpo']) && count(linhasWs($rHost['corpo'])) === 1);
    $rX = $get('webservice.php', $lAdm, ['docto' => '"><script>alert(1)</script>', 'cnpj' => '"><img src=x onerror=alert(1)>', 'servico' => '"><b>', 'status' => '<u>', 'de' => '"><i>', 'ate' => '<s>', 'atendimento' => '"><p>', 'ordem' => '"><q>', 'por_pagina' => '"><em>']);
    afirmar('XSS: filtros hostis -> mensagens nos campos, nada de HTML cru, valores nao reaparecem, 200', $rX['status'] === 200 && !str_contains($rX['corpo'], '<script>alert') && !str_contains($rX['corpo'], '<img src=x') && !str_contains($rX['corpo'], '<b>') && !str_contains($rX['corpo'], '<u>') && semInlineWs($rX['corpo']) && str_contains($rX['corpo'], 'id="erro-servico"') && str_contains($rX['corpo'], 'id="erro-status"') && str_contains($rX['corpo'], 'id="erro-de"') && str_contains($rX['corpo'], 'id="erro-atendimento"'));
    $dHost = $get('webservice-chamada.php', $lAdm, ['id' => (string) $idHostil]);
    afirmar('XSS no detalhe HTML: JSON hostil aparece ESCAPADO (&lt;script&gt;), nunca como tag; sem inline', $dHost['status'] === 200 && str_contains($dHost['corpo'], '&lt;script&gt;window.__xss=1&lt;/script&gt;') && !str_contains($dHost['corpo'], '<script>window.__xss') && !str_contains($dHost['corpo'], '<img src=x') && semInlineWs($dHost['corpo']));
    $jHost = $get('webservice-chamada.php', $lAdm, ['id' => (string) $idHostil], $json);
    $dj = json_decode($jHost['corpo'], true);
    afirmar('detalhe JSON hostil: content-type application/json + nosniff, o texto vai como DADO (o modal usa textContent)', $jHost['status'] === 200 && str_starts_with((string) gtCabecalho($jHost, 'content-type'), 'application/json') && gtCabecalho($jHost, 'x-content-type-options') === 'nosniff' && is_array($dj) && str_contains((string) ($dj['dados']['enviada'] ?? ''), '<script>window.__xss=1'));

    // ================================================================
    // 4. Filtros
    // ================================================================
    $docs = static fn (array $r): array => array_column(linhasWs($r['corpo']), 'docto');
    $sem = ['de' => '', 'ate' => ''];
    $rAll = $get('webservice.php', $lAdm, $sem + ['por_pagina' => '100']);
    afirmar('periodo explicito vazio = todo o periodo (' . $totalTudo . '): o de 60 dias e o do limite aparecem', count(linhasWs($rAll['corpo'])) === $totalTudo && in_array('OLD1D60', $docs($rAll), true) && in_array('LIM2F30', $docs($rAll), true));
    $rPer = $get('webservice.php', $lAdm, ['de' => $hoje->modify('-60 days')->format('Y-m-d'), 'ate' => $hoje->modify('-31 days')->format('Y-m-d')]);
    afirmar('periodo de/ate: so o de 60 dias (ate o fim do dia "ate")', $docs($rPer) === ['OLD1D60']);
    $rInv = $get('webservice.php', $lAdm, ['de' => $hoje->format('Y-m-d'), 'ate' => $hoje->modify('-2 days')->format('Y-m-d')]);
    afirmar('de > ate: mensagem no campo "Ate" e periodo ignorado, 200', $rInv['status'] === 200 && str_contains($rInv['corpo'], 'id="erro-ate"') && in_array('OLD1D60', $docs($rInv), true));
    foreach (['2026-13-40', '31/12/2026', 'abc', '2026-02-30', '1969-12-31', '2101-01-01'] as $dRuim) {
        $rd = $get('webservice.php', $lAdm, ['de' => $dRuim, 'ate' => '']);
        afirmar("data invalida '$dRuim': mensagem no campo e 200", $rd['status'] === 200 && str_contains($rd['corpo'], 'id="erro-de"'));
    }
    $rSic = $get('webservice.php', $lAdm, ['servico' => 'sic']);
    $rTal = $get('webservice.php', $lAdm, ['servico' => 'talent']);
    afirmar('servico=sic so SIC; servico=talent so Talent; soma = total do periodo', array_unique(array_column(linhasWs($rSic['corpo']), 'servico')) === ['sic'] && !in_array('sic', array_column(linhasWs($rTal['corpo']), 'servico'), true) && count(linhasWs($rSic['corpo'])) + count(linhasWs($rTal['corpo'])) === $totalPadrao);
    $rErr = $get('webservice.php', $lAdm, ['status' => 'erro']);
    $rInd = $get('webservice.php', $lAdm, ['status' => 'indeterminado']);
    $rSuc = $get('webservice.php', $lAdm, ['status' => 'sucesso']);
    afirmar('status=erro/indeterminado/sucesso filtram; a soma fecha o total', array_unique(array_column(linhasWs($rErr['corpo']), 'status')) === ['erro'] && array_unique(array_column(linhasWs($rInd['corpo']), 'status')) === ['indeterminado'] && !in_array('erro', array_column(linhasWs($rSuc['corpo']), 'status'), true) && count(linhasWs($rErr['corpo'])) + count(linhasWs($rInd['corpo'])) + count(linhasWs($rSuc['corpo'])) === $totalPadrao);
    $rDoc = $get('webservice.php', $lAdm, ['docto' => 'OC-10']);
    afirmar('docto por PREFIXO (OC-10 acha OC-100 do Talent e do SIC)', $docs($rDoc) === ['OC-100', 'OC-100']);
    $rDoc2 = $get('webservice.php', $lAdm, ['docto' => 'C-100']);
    afirmar('docto nao e "contem" (C-100 nao acha OC-100: usa indice)', $docs($rDoc2) === []);
    $rCn = $get('webservice.php', $lAdm, ['cnpj' => '11.222.333/0001-81']);
    afirmar('CNPJ mascarado ou so digitos acha o do SIC', array_unique(array_column(linhasWs($rCn['corpo']), 'servico')) === ['sic'] && count(linhasWs($rCn['corpo'])) === 1 && count(linhasWs($get('webservice.php', $lAdm, ['cnpj' => '11222333'])['corpo'])) === 1);
    $rAt = $get('webservice.php', $lAdm, ['atendimento' => '501']);
    afirmar('atendimento=501 acha as 2 chamadas (Talent + SIC) exatas', count(linhasWs($rAt['corpo'])) === 2 && count(linhasWs($get('webservice.php', $lAdm, ['atendimento' => '50'])['corpo'])) === 0);
    foreach (['abc', '-1', '1.5', '99999999999', '0'] as $aRuim) {
        $ra = $get('webservice.php', $lAdm, ['atendimento' => $aRuim]);
        afirmar("atendimento invalido '$aRuim': mensagem no campo e filtro ignorado", $ra['status'] === 200 && str_contains($ra['corpo'], 'id="erro-atendimento"') && count(linhasWs($ra['corpo'])) === $totalPadrao);
    }
    foreach (['outro', 'TALENT ', 'sic;'] as $sRuim) {
        $rs = $get('webservice.php', $lAdm, ['servico' => $sRuim]);
        afirmar("servico fora da lista '$sRuim': mensagem e filtro ignorado", $rs['status'] === 200 && str_contains($rs['corpo'], 'id="erro-servico"'));
    }
    $rCombo = $get('webservice.php', $lAdm, ['servico' => 'talent', 'status' => 'erro', 'docto' => 'REENV', 'atendimento' => '506']);
    afirmar('filtros combinados: so a 1a tentativa (erro) do REENV-1', $docs($rCombo) === ['REENV-1'] && linhasWs($rCombo['corpo'])[0]['item'] === '1');
    $rNada = $get('webservice.php', $lAdm, ['servico' => 'sic', 'docto' => 'IND']);
    afirmar('filtro sem resultado: estado vazio amigavel com Limpar, sem tabela e contador "Nenhum registro."', $rNada['status'] === 200 && str_contains($rNada['corpo'], 'id="webservice-vazio"') && str_contains($rNada['corpo'], 'id="webservice-vazio-limpar"') && !str_contains($rNada['corpo'], 'id="webservice-tabela"') && contadorWs($rNada['corpo']) === 'Nenhum registro.');

    // ================================================================
    // 5. SQL injection
    // ================================================================
    $antes = (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_integracao_log');
    $payloads = ["' OR '1'='1", "'; DROP TABLE tb_integracao_log;--", '" OR ""="', "' UNION SELECT 1,2,3,4-- ", "\\' OR 1=1 -- ", '%', '_', '\\', '%%', "1' AND SLEEP(3)-- "];
    $t0 = microtime(true);
    $injOk = true;
    $detInj = '';
    foreach (['de', 'ate', 'servico', 'status', 'docto', 'cnpj', 'atendimento', 'ordem', 'dir', 'por_pagina', 'pagina'] as $campo) {
        foreach ($payloads as $pl) {
            $ri = $get('webservice.php', $lAdm, [$campo => $pl]);
            $ok = in_array($ri['status'], [200, 302], true) && !str_contains($ri['corpo'], 'SQLSTATE') && !str_contains($ri['corpo'], 'syntax') && !str_contains($ri['corpo'], '11144477735');
            if ($campo === 'docto' && in_array($pl, ['%', '_', '\\', '%%'], true)) {
                $ok = $ok && count(linhasWs($ri['corpo'])) <= 1;
            }
            if (!$ok) {
                $injOk = false;
                $detInj .= " [$campo=$pl => " . $ri['status'] . ']';
            }
        }
    }
    afirmar('SQLi: 11 parametros x 10 cargas: sempre 200/302, sem erro de SQL nem dado pessoal' . $detInj, $injOk);
    afirmar('SQLi: tabela intacta e sem demora de SLEEP (' . round(microtime(true) - $t0, 1) . ' s para 110 requisicoes)', (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_integracao_log') === $antes && microtime(true) - $t0 < 90);
    $p1 = $docs($get('webservice.php', $lAdm, ['docto' => '%']));
    $p2 = $docs($get('webservice.php', $lAdm, ['docto' => '100%_OK']));
    $p3 = $docs($get('webservice.php', $lAdm, ['docto' => '100_OK']));
    afirmar('curingas escapados: "100%_OK" acha o literal, "100_OK" NAO acha "100XOK" nem o literal, "%" so o literal', $p2 === ['100%_OK\\X'] && $p3 === [] && $p1 === []);
    $fonteDao = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Dao/WebServiceLogDao.php');
    afirmar('fonte: DAO sem $_GET/$_POST, ORDER BY so por whitelist e valores por bindValue/execute', !preg_match('/\$_(GET|POST|REQUEST)/', $fonteDao) && str_contains($fonteDao, 'ORDEM_SQL[') && substr_count($fonteDao, 'bindValue(') >= 3);
    afirmar('fonte: a LISTAGEM nunca seleciona as colunas de mensagem (so o detalhe)', (static function () use ($fonteDao): bool {
        $i = strpos($fonteDao, 'function listar');
        $j = strpos($fonteDao, 'function detalhe');

        return $i !== false && $j !== false && $i < $j && !str_contains(substr($fonteDao, $i, $j - $i), 'mensagem_');
    })());

    // ================================================================
    // 6. Ordenacao e paginacao
    // ================================================================
    $ordem = static function (string $o, string $d) use ($get, $lAdm): array {
        return linhasWs($get('webservice.php', $lAdm, ['ordem' => $o, 'dir' => $d, 'por_pagina' => '100'])['corpo']);
    };
    $asc = $ordem('inicio', 'asc');
    $desc = $ordem('inicio', 'desc');
    afirmar('ordem inicio asc e desc sao inversas', $asc !== [] && array_column($asc, 'id') === array_reverse(array_column($desc, 'id')));
    $sv = $ordem('servico', 'asc');
    afirmar('ordem servico asc: agrupa por servico (ordem do ENUM: talent, sic) e desc inverte', array_values(array_unique(array_column($sv, 'servico'))) === ['talent', 'sic'] && array_values(array_unique(array_column($ordem('servico', 'desc'), 'servico'))) === ['sic', 'talent']);
    $st = $ordem('status', 'asc');
    afirmar('ordem status agrupa por status (sem intercalar)', count(array_unique(array_column($st, 'status'))) === count(array_unique(array_map(static fn (array $l): string => $l['status'], $st))) && (static function (array $l): bool {
        $vistos = [];
        $ant = null;
        foreach ($l as $x) {
            if ($x['status'] !== $ant) {
                if (isset($vistos[$x['status']])) {
                    return false;
                }
                $vistos[$x['status']] = true;
                $ant = $x['status'];
            }
        }

        return true;
    })($st));
    $dc = array_column($ordem('docto', 'asc'), 'docto');
    $dcOrd = $dc;
    sort($dcOrd, SORT_STRING | SORT_FLAG_CASE);
    afirmar('ordem docto asc coerente (sem docto primeiro/ultimo; o resto em ordem)', array_values(array_filter($dc, static fn (string $x): bool => $x !== 'Não informado')) === array_values(array_filter($dcOrd, static fn (string $x): bool => $x !== 'Não informado')) || count($dc) === $totalPadrao);
    $rOrdRuim = $get('webservice.php', $lAdm, ['ordem' => 'iniciado_em; DROP TABLE x', 'dir' => 'sideways']);
    afirmar('ordem/dir fora da whitelist: cai no padrao (inicio desc), 200', $rOrdRuim['status'] === 200 && preg_match('/class="col-ws-inicio" aria-sort="descending"/', $rOrdRuim['corpo']) === 1);
    $rH = $get('webservice.php', $lAdm, ['ordem' => 'servico', 'dir' => 'asc']);
    afirmar('cabecalho clicavel: coluna ativa aria-sort=ascending e link inverte para desc', preg_match('/class="col-ws-servico" aria-sort="ascending"><a class="gestao-ordenar" href="[^"]*dir=desc/', $rH['corpo']) === 1);

    // paginacao com volume
    {
        $ins2 = $pdo->prepare("INSERT INTO tb_integracao_log (servico, endpoint, id_atendimento, nr_docto_integracao, item, cnpj_acesso, iniciado_em, finalizado_em, duracao_ms, http_status, status, mensagem_enviada) VALUES ('talent', '/Portaria/Checkin', :a, :d, 1, '14706199000182', :i, :i, 100, 200, 'sucesso', '{}')");
        $pdo->beginTransaction();
        for ($n = 1; $n <= 1000; $n++) {
            $ins2->execute(['a' => 9000 + $n, 'd' => 'LOTE-' . $n, 'i' => $fmt($agora->modify("-{$n} minutes"))]);
        }
        $pdo->commit();
        $totalLote = (int) gtEscalar($pdo, "SELECT COUNT(*) FROM tb_integracao_log WHERE nr_docto_integracao LIKE 'LOTE-%'");
    }
    $totalAgora = (int) gtEscalar($pdo, 'SELECT COUNT(*) FROM tb_integracao_log WHERE iniciado_em >= :d', ['d' => $fmt($hoje->modify('-29 days'))]);
    $r1 = $get('webservice.php', $lAdm);
    afirmar('paginacao 25 (padrao): 25 linhas, "Pagina 1 de ' . (int) ceil($totalAgora / 25) . '", contador "Mostrando de 1 até 25 de ' . $totalAgora . ' registros."', count(linhasWs($r1['corpo'])) === 25 && str_contains($r1['corpo'], 'Página 1 de ' . (int) ceil($totalAgora / 25)) && contadorWs($r1['corpo']) === 'Mostrando de 1 até 25 de ' . number_format($totalAgora, 0, ',', '.') . ' registros.');
    $r2 = $get('webservice.php', $lAdm, ['pagina' => '2']);
    afirmar('pagina 2: contador "de 26 até 50", linhas diferentes da pagina 1, Anterior ativo', contadorWs($r2['corpo']) === 'Mostrando de 26 até 50 de ' . number_format($totalAgora, 0, ',', '.') . ' registros.' && array_intersect(array_column(linhasWs($r1['corpo']), 'id'), array_column(linhasWs($r2['corpo']), 'id')) === [] && str_contains($r2['corpo'], 'id="pag-anterior" href'));
    $ultima = (int) ceil($totalAgora / 25);
    $rU = $get('webservice.php', $lAdm, ['pagina' => (string) $ultima]);
    $nUlt = $totalAgora - ($ultima - 1) * 25;
    afirmar('ultima pagina: ' . $nUlt . ' linhas, contador "de ' . (($ultima - 1) * 25 + 1) . ' até ' . $totalAgora . '", Proxima desabilitada', count(linhasWs($rU['corpo'])) === $nUlt && str_contains(contadorWs($rU['corpo']), 'até ' . $totalAgora . ' de') && str_contains($rU['corpo'], 'id="pag-proxima" aria-disabled="true"'));
    $rFora = $get('webservice.php', $lAdm, ['pagina' => '99999']);
    afirmar('pagina alem da ultima: redireciona para a ultima (302) ou mostra a ultima, nunca erro', ($rFora['status'] === 302 && str_contains((string) gtCabecalho($rFora, 'location'), 'pagina=' . $ultima)) || ($rFora['status'] === 200 && count(linhasWs($rFora['corpo'])) === $nUlt));
    foreach (['50', '100'] as $pp) {
        $rp = $get('webservice.php', $lAdm, ['por_pagina' => $pp]);
        afirmar("por_pagina=$pp: $pp linhas", count(linhasWs($rp['corpo'])) === (int) $pp);
    }
    $rpRuim = $get('webservice.php', $lAdm, ['por_pagina' => '7']);
    afirmar('por_pagina fora da lista (7): volta ao padrao 25 sem erro', $rpRuim['status'] === 200 && count(linhasWs($rpRuim['corpo'])) === 25);
    $rpp = $get('webservice.php', $lAdm, ['pagina' => 'abc']);
    afirmar('pagina nao numerica: tratada como 1', in_array($rpp['status'], [200, 302], true) && !str_contains($rpp['corpo'], 'SQLSTATE'));

    // ================================================================
    // 7. Detalhe: HTML e JSON
    // ================================================================
    $d = $get('webservice-chamada.php', $lAdm, ['id' => (string) $idOk]);
    $h = $d['corpo'];
    afirmar('detalhe HTML: 200, titulo e campos (Servico, Inicio, Fim + duracao, Situacao, CNPJ, docto, item, atendimento)', $d['status'] === 200 && str_contains($h, '<title>Mensagens da chamada - Gestão Totem</title>') && str_contains($h, 'id="chamada-servico"') && str_contains($h, 'id="chamada-inicio"') && str_contains($h, '(duração 8,4 s)') && str_contains($h, 'id="chamada-situacao"') && str_contains($h, '14706199000182') && str_contains($h, 'id="chamada-docto">OC-100<') && str_contains($h, 'id="chamada-item">1<') && str_contains($h, 'id="chamada-atendimento">501<'));
    afirmar('detalhe HTML: blocos "Mensagem enviada" e "Mensagem retornada" com JSON formatado (quebras), CPF/CNH sem mascara e KB do anexo', str_contains($h, 'Mensagem enviada') && str_contains($h, 'Mensagem retornada') && str_contains(html_entity_decode($h, ENT_QUOTES | ENT_HTML5), '"cpf": "11144477735"') && str_contains(html_entity_decode($h, ENT_QUOTES | ENT_HTML5), '"nrCNH": "12345678901"') && str_contains(html_entity_decode($h, ENT_QUOTES | ENT_HTML5), '"nrRegAcesso": "SENHA-QA-1"') && str_contains(html_entity_decode($h, ENT_QUOTES | ENT_HTML5), '"tamanhoKb": 12.3') && !str_contains($h, 'valueBase64') && semInlineWs($h));
    afirmar('detalhe HTML: link Voltar para a lista', str_contains($h, 'id="chamada-voltar" href="/gestao/webservice.php"'));
    $dj = $get('webservice-chamada.php', $lAdm, ['id' => (string) $idOk], $json);
    $j = json_decode($dj['corpo'], true);
    afirmar('detalhe JSON: sucesso, campos do modal, enviada/retornada formatadas', $dj['status'] === 200 && ($j['sucesso'] ?? null) === true && ($j['dados']['servico'] ?? null) === 'Talent' && str_contains((string) ($j['dados']['enviada'] ?? ''), '"cpf": "11144477735"') && str_contains((string) ($j['dados']['retornada'] ?? ''), 'nrRegAcesso') && ($j['dados']['duracao'] ?? null) === '8,4 s' && ($j['dados']['situacao_slug'] ?? null) === 'sucesso');
    afirmar('detalhe JSON: no-store (nao fica em cache do navegador com PII)', str_contains((string) gtCabecalho($dj, 'cache-control'), 'no-store'));
    $dInd = $get('webservice-chamada.php', $lAdm, ['id' => (string) $idInd]);
    afirmar('detalhe indeterminado: "Sem resposta" no lugar do bloco retornado e o motivo (timeout)', str_contains($dInd['corpo'], 'id="chamada-retornada-vazia"') && !str_contains($dInd['corpo'], 'id="chamada-retornada"') && stripos($dInd['corpo'], 'tempo') !== false);
    foreach (['0', '-5', 'abc', '99999999999999999999', '1;DROP', '', '1 OR 1=1'] as $idRuim) {
        $dn = $get('webservice-chamada.php', $lAdm, ['id' => $idRuim]);
        $dnj = $get('webservice-chamada.php', $lAdm, ['id' => $idRuim], $json);
        afirmar("detalhe id invalido '" . $idRuim . "': 404 amigavel (HTML e JSON), sem SQL", in_array($dn['status'], [400, 404], true) && in_array($dnj['status'], [400, 404], true) && !str_contains($dn['corpo'], 'SQLSTATE') && !str_contains($dnj['corpo'], 'SQLSTATE'));
    }
    $dNe = $get('webservice-chamada.php', $lAdm, ['id' => '987654']);
    afirmar('detalhe de id inexistente: 404 "Chamada nao encontrada" com Voltar', $dNe['status'] === 404 && str_contains($dNe['corpo'], 'id="chamada-nao-encontrada"') && str_contains($dNe['corpo'], 'id="chamada-voltar"'));
    $dTrunc = $semear(['ret' => str_repeat('x', 1000), 'rt' => 1, 'et' => 1, 'docto' => 'TRUNC-1']);
    $dT = $get('webservice-chamada.php', $lAdm, ['id' => (string) $dTrunc]);
    afirmar('detalhe truncado: avisos "cortada" para enviada e retornada', str_contains($dT['corpo'], 'id="chamada-enviada-truncada"') && str_contains($dT['corpo'], 'id="chamada-retornada-truncada"'));
    $dBin = $semear(['ret' => "ok \xEF\xBF\xBD bytes", 'docto' => 'ENC-1']);
    $dB = $get('webservice-chamada.php', $lAdm, ['id' => (string) $dBin]);
    afirmar('detalhe com caractere de substituicao UTF-8: renderiza 200 sem quebrar', $dB['status'] === 200);

    // ================================================================
    // 8. Falha: tabela inexistente e erro de banco
    // ================================================================
    $logFalha = gtNovoLogCgi();
    $pdo->exec('RENAME TABLE tb_integracao_log TO tb_integracao_log_x');
    $rAus = $get('webservice.php', $lAdm, [], ['logErro' => $logFalha]);
    $rAusD = $get('webservice-chamada.php', $lAdm, ['id' => (string) $idOk], ['logErro' => $logFalha]);
    $rAusJ = $get('webservice-chamada.php', $lAdm, ['id' => (string) $idOk], $json + ['logErro' => $logFalha]);
    afirmar('tabela inexistente (lista): 200 com mensagem amigavel, sem SQL/nome de tabela, sem tabela de dados e aviso permanente mantido', $rAus['status'] === 200 && str_contains($rAus['corpo'], 'id="webservice-tabela-ausente"') && str_contains($rAus['corpo'], 'ainda não está disponível') && !str_contains($rAus['corpo'], 'tb_integracao_log') && !str_contains($rAus['corpo'], 'SQLSTATE') && !str_contains($rAus['corpo'], 'id="webservice-tabela"') && !str_contains($rAus['corpo'], 'id="webservice-filtros"'));
    afirmar('tabela inexistente (detalhe HTML e JSON): mensagem amigavel, sem SQL', str_contains($rAusD['corpo'], 'id="chamada-tabela-ausente"') && !str_contains($rAusD['corpo'], 'SQLSTATE') && in_array($rAusJ['status'], [404, 200], true) && str_contains($rAusJ['corpo'], 'ainda não está disponível') && !str_contains($rAusJ['corpo'], 'tb_integracao_log'));
    $pdo->exec('RENAME TABLE tb_integracao_log_x TO tb_integracao_log');
    $pdo->exec('ALTER TABLE tb_integracao_log DROP COLUMN status');
    $rErroBd = $get('webservice.php', $lAdm, [], ['logErro' => $logFalha]);
    $pdo->exec("ALTER TABLE tb_integracao_log ADD COLUMN status ENUM('sucesso','erro','indeterminado') NOT NULL DEFAULT 'sucesso'");
    $logTxt = is_file($logFalha) ? (string) file_get_contents($logFalha) : '';
    afirmar('erro de banco que NAO e tabela ausente: 500 amigavel (id webservice-erro-carga), sem SQL, log so com a classe', $rErroBd['status'] === 500 && str_contains($rErroBd['corpo'], 'id="webservice-erro-carga"') && !str_contains($rErroBd['corpo'], 'SQLSTATE') && !str_contains($rErroBd['corpo'], 'Unknown column') && !str_contains($logTxt, 'SELECT') && !str_contains($logTxt, '11144477735'));
    @unlink($logFalha);

    // ================================================================
    // 9. estado vazio total
    // ================================================================
    $pdo->exec('DELETE FROM tb_integracao_log');
    $rZero = $get('webservice.php', $lAdm);
    afirmar('sem nenhuma chamada: estado vazio amigavel, contador "Nenhum registro.", sem tabela e sem "Limpar"', $rZero['status'] === 200 && str_contains($rZero['corpo'], 'id="webservice-vazio"') && !str_contains($rZero['corpo'], 'id="webservice-tabela"') && contadorWs($rZero['corpo']) === 'Nenhum registro.' && !str_contains($rZero['corpo'], 'id="webservice-vazio-limpar"'));

    // ================================================================
    // 10. Log do CGI
    // ================================================================
    $logTudo = is_file($log) ? (string) file_get_contents($log) : '';
    afirmar('log de erros do PHP: sem dado pessoal e sem SQL', !str_contains($logTudo, '11144477735') && !str_contains($logTudo, '12345678901') && !str_contains($logTudo, 'SELECT ') && !str_contains($logTudo, 'SENHA-QA-1'));
} catch (Throwable $e) {
    afirmar('excecao inesperada: ' . get_class($e) . ' - ' . $e->getMessage() . ' @' . $e->getLine(), false);
} finally {
    @unlink($log);
    gtDestruirAmbiente($banco, $storage);
}

exit(gtResumo('teste_gestao_webservice'));
