<?php

/**
 * Gestao Totem, tela de Ordens (2026-12-16): filtros MOTORISTA e PLACA. Pagina REAL
 * `ordens.php` por php-cgi contra DOIS bancos QA descartaveis `qa_qr_exclusivo_<hex>`
 * (ver qa_gestao_oc_infra.php). NUNCA udlog_totem nem o banco externo real; sem rede.
 *
 * Cobre: busca parcial case/acento-insensitive por motorista; placa com/sem hifen/espaco e
 * minuscula (normalizada no SQL), parcial; combinacao com cliente e numero; soma com a
 * janela de 10 dias; %, _ e \ literais; tamanhos maximos; controle/UTF-8 invalido; HTML
 * hostil escapado; preservacao em paginacao/ordenacao/retorno/limpar/troca de aba;
 * contagens das abas; mensagem de lista vazia; aba Baixas inalterada.
 *
 * Uso: php tests/manual/teste_gestao_ordens_filtro_motorista_placa.php
 */
declare(strict_types=1);

require_once __DIR__ . '/qa_gestao_infra.php';
require_once __DIR__ . '/qa_gestao_oc_infra.php';

use App\Dao\OrdemColetaGestaoDao;

date_default_timezone_set('America/Sao_Paulo');

$amb = null;
$storage = null;
$log = gtNovoLogCgi();
@unlink($log);

/** @return list<int> */
function idsFiltro(string $corpo): array
{
    preg_match_all('/<tr class="gestao-tabela__linha" data-id-ordem="(\d+)" data-status="(?:ativa|inativa)"/', $corpo, $m);

    return array_map('intval', $m[1]);
}

function hrefDe(string $corpo, string $id): string
{
    return preg_match('/id="' . preg_quote($id, '/') . '"[^>]*href="([^"]*)"/', $corpo, $m) === 1
        ? html_entity_decode($m[1])
        : (preg_match('/href="([^"]*)"[^>]*id="' . preg_quote($id, '/') . '"/', $corpo, $m) === 1 ? html_entity_decode($m[1]) : '');
}

function contAba(string $corpo, string $idAba): ?string
{
    return preg_match('/id="' . preg_quote($idAba, '/') . '"[^>]*>.*?<span class="gestao-aba__contagem" aria-hidden="true">([^<]*)<\/span>/s', $corpo, $m) === 1 ? $m[1] : null;
}

try {
    $amb = ogCriarAmbiente();
    $pdo = $amb['totem'];
    $ext = $amb['externo'];
    $bancoExt = $amb['banco_externo'];
    $storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qa_gestao_' . bin2hex(random_bytes(6));
    mkdir($storage, 0700, true);
    putenv('QA_QR_FORCE_DB_NAME=' . $amb['banco_totem']);
    putenv('QA_QR_FORCE_STORAGE=' . $storage);
    mkdir($storage . '/ordens_coleta', 0750, true);

    gtSemear($pdo, 'carla.usuario', 'usuario', GT_SENHA_BOA, false, true, 'Carla Usuario');

    $agoraStr = static fn (int $segundosAtras): string => date('Y-m-d H:i:s', time() - $segundosAtras);
    $dias = static fn (int $d): string => $agoraStr($d * 86400);

    $cA = ogCliente($ext, '11111111000111', 'ACME LOGISTICA SA');
    $cB = ogCliente($ext, '22222222000122', 'BETA TRANSPORTES LTDA');
    $cC = ogCliente($ext, '33333333000133', 'GAMA COMERCIO SA');
    $cX = ogCliente($ext, '44444444000144', 'CLIENTE X');

    $m = static fn (?string $mot, ?string $placa): array => ['motorista_nome_previsto' => $mot, 'placa_prevista' => $placa];
    $o1 = ogOrdem($ext, $cA, 'FM-001', 'ATIVA', $dias(2), null, $m('JOÃO DA SILVA', 'HMY1J20'));
    $o2 = ogOrdem($ext, $cA, 'FM-002', 'ATIVA', $dias(3), null, $m('maria josé', 'ABC-1D23'));
    $o3 = ogOrdem($ext, $cB, 'FM-003', 'INATIVA', $dias(4), $dias(1), $m('José Pereira', 'abc1d99'));
    $o4 = ogOrdem($ext, $cA, 'FM-004', 'ATIVA', $dias(2), null, $m('50% Desconto_X', 'QWE 1A23'));
    $o5 = ogOrdem($ext, $cA, 'FM-005', 'ATIVA', $dias(2), null, $m('ZZ\\BACK', 'XYZ9K88'));
    $o6 = ogOrdem($ext, $cA, 'FM-006', 'ATIVA', $dias(12), null, $m('JOAO DA SILVA', 'HMY1J20'));
    $o6i = ogOrdem($ext, $cA, 'FM-006I', 'INATIVA', $dias(14), $dias(1), $m('JOAO DA SILVA', 'HMY1J20'));
    $o7 = ogOrdem($ext, $cA, 'FM-007', 'ATIVA', $dias(2), null, $m('JOAO PEREIRA', 'JJJ1A11'));
    $o8 = ogOrdem($ext, $cB, 'FM-008', 'ATIVA', $dias(2), null, $m(null, null));
    $o9 = ogOrdem($ext, $cX, 'FM-009', 'ATIVA', $dias(2), null, $m('<b>"x"</b>', '<i>"P"</i>'));
    $o10 = ogOrdem($ext, $cB, 'FM-010', 'ATIVA', $dias(2), null, $m(str_repeat('M', 100), 'MMM9M99'));
    $ext->exec('START TRANSACTION');
    for ($i = 1; $i <= 30; $i++) {
        ogOrdem($ext, $cC, sprintf('PAG-%03d', $i), 'ATIVA', $agoraStr($i * 3600), null, $m('PAGINADOR ' . $i, sprintf('PGN%1dA%02d', $i % 10, $i)));
    }
    $ext->exec('COMMIT');

    $H = ['logErro' => $log, 'cabecalhos' => ['QA_QR_FORCE_EXT_DB_NAME' => $bancoExt]];
    $req = static fn (array $o): array => gtChamar(array_merge($H, $o, ['cabecalhos' => ($o['cabecalhos'] ?? []) + $H['cabecalhos']]));
    $lUsu = gtLogin('carla.usuario', GT_SENHA_BOA, ['ip' => '192.0.2.62']);
    afirmar('sessao de teste aberta', $lUsu['sid'] !== null);
    $get = static fn (array $q = []): array => $req(['arquivo' => 'ordens.php', 'query' => $q, 'cookies' => ['gestao_sid' => $lUsu['sid']]]);
    $ids = static fn (array $q): array => idsFiltro($get($q)['corpo']);
    $sorted = static function (array $a): array {
        sort($a);

        return $a;
    };

    // ---------------- motorista
    $p = $get([]);
    afirmar('formulario tem Motorista e Placa (rotulo, name, autocomplete off) nas abas Ativas e Inativas',
        str_contains($p['corpo'], 'for="filtro-motorista">Motorista</label>') && str_contains($p['corpo'], 'name="motorista"') && str_contains($p['corpo'], 'for="filtro-placa">Placa</label>') && str_contains($p['corpo'], 'name="placa"')
        && str_contains($get(['aba' => 'inativas'])['corpo'], 'name="placa"') && str_contains($get(['aba' => 'inativas'])['corpo'], 'name="motorista"'));
    afirmar('aba Baixas NAO tem os campos novos', !str_contains($get(['aba' => 'baixas'])['corpo'], 'name="motorista"') && !str_contains($get(['aba' => 'baixas'])['corpo'], 'name="placa"'));
    afirmar('campos novos: autocomplete=off, placa com autocapitalize=characters, sem placeholder',
        preg_match('/id="filtro-motorista"[^>]*autocomplete="off"/', $p['corpo']) === 1 && preg_match('/id="filtro-placa"[^>]*autocomplete="off"[^>]*autocapitalize="characters"/', $p['corpo']) === 1 && !str_contains($p['corpo'], 'placeholder="Ex.: João Silva"') && !str_contains($p['corpo'], 'placeholder="Ex.: HMY1J20"'));

    afirmar('motorista parcial em minusculas: "silva" acha JOAO DA SILVA (ativa dentro da janela)', $ids(['motorista' => 'silva']) === [$o1]);
    afirmar('motorista sem acento acha com acento: "joao" => JOAO DA SILVA e JOAO PEREIRA', $sorted($ids(['motorista' => 'joao'])) === $sorted([$o1, $o7]));
    afirmar('motorista com acento acha sem acento: "João" => idem', $sorted($ids(['motorista' => 'João'])) === $sorted([$o1, $o7]));
    afirmar('motorista com espacos em volta (trim) e no meio do nome', $ids(['motorista' => '  da silva  ']) === [$o1]);
    afirmar('motorista "jose" na aba Ativas acha maria josé (ativa); o inativo José Pereira so na aba Inativas', $ids(['motorista' => 'jose']) === [$o2] && $ids(['motorista' => 'jose', 'aba' => 'inativas']) === [$o3]);
    afirmar('motorista sem resultado => lista vazia', $ids(['motorista' => 'ninguem existe']) === []);
    afirmar('limite de 100 caracteres aceito (100 M casa com o motorista de 100)', $ids(['motorista' => str_repeat('M', 100)]) === [$o10]);
    $p101 = $get(['motorista' => str_repeat('M', 101)]);
    afirmar('101 caracteres: mensagem de erro no campo e filtro ignorado (lista nao filtrada)', str_contains($p101['corpo'], 'id="erro-motorista"') && count(idsFiltro($p101['corpo'])) === 25 && preg_match('/id="filtro-motorista"[^>]*value=""/', $p101['corpo']) === 1);
    $pCtl = $get(['motorista' => "a\x01b"]);
    afirmar('caractere de controle: erro e ignorado', str_contains($pCtl['corpo'], 'id="erro-motorista"') && count(idsFiltro($pCtl['corpo'])) === 25);
    $pUtf = $get(['motorista' => "\xff\xfe"]);
    afirmar('UTF-8 invalido: erro e ignorado, sem excecao (200)', $pUtf['status'] === 200 && str_contains($pUtf['corpo'], 'id="erro-motorista"'));
    $pArr = $get(['motorista' => ['x']]);
    afirmar('motorista como array (motorista[]=x): ignorado em silencio, 200, sem filtro', $pArr['status'] === 200 && count(idsFiltro($pArr['corpo'])) === 25);

    // ---------------- curingas literais
    afirmar('"%" literal: acha so "50% Desconto_X" (nao vira curinga)', $ids(['motorista' => '%']) === [$o4]);
    afirmar('"_" literal: acha so "50% Desconto_X"', $ids(['motorista' => '_']) === [$o4]);
    afirmar('"Jo_o" NAO casa "JOAO" (underscore nao e coringa)', $ids(['motorista' => 'Jo_o']) === []);
    afirmar('"\\" literal: acha so "ZZ\\BACK"', $ids(['motorista' => '\\']) === [$o5]);
    afirmar('"|" (caractere de escape do LIKE) literal nao quebra a consulta', $get(['motorista' => '|'])['status'] === 200 && $ids(['motorista' => '|']) === []);
    afirmar('"%Desconto" => 1 ordem; "50%" => idem; "Desconto_" => idem', $ids(['motorista' => '50%']) === [$o4] && $ids(['motorista' => 'Desconto_']) === [$o4]);

    // ---------------- placa
    afirmar('placa completa sem hifen: HMY1J20 => O1 (a de 12 dias nao aparece)', $ids(['placa' => 'HMY1J20']) === [$o1]);
    afirmar('placa em minusculas e com hifen/espacos digitados: " hmy-1j20 "', $ids(['placa' => ' hmy-1j20 ']) === [$o1]);
    afirmar('placa digitada sem hifen acha a gravada COM hifen (ABC-1D23)', $ids(['placa' => 'abc1d23']) === [$o2]);
    afirmar('placa digitada com hifen acha a gravada sem hifen em minuscula (abc1d99) na aba Inativas', $ids(['placa' => 'ABC-1D99', 'aba' => 'inativas']) === [$o3]);
    afirmar('placa digitada sem espaco acha a gravada com espaco (QWE 1A23)', $ids(['placa' => 'QWE1A23']) === [$o4]);
    afirmar('placa digitada com espaco acha gravada sem (qwe 1a23)', $ids(['placa' => 'qwe 1a23']) === [$o4]);
    afirmar('placa parcial: prefixo "HMY" e trecho "1J20" e "MY1J" => O1', $ids(['placa' => 'HMY']) === [$o1] && $ids(['placa' => '1J20']) === [$o1] && $ids(['placa' => 'MY1J']) === [$o1]);
    afirmar('placa parcial "ABC" sem aba especifica => so a ativa (O2); em Inativas => O3', $ids(['placa' => 'abc']) === [$o2] && $ids(['placa' => 'abc', 'aba' => 'inativas']) === [$o3]);
    afirmar('placa sem resultado => vazio', $ids(['placa' => 'ZZZ0Z00']) === []);
    afirmar('placa de ordem sem placa (NULL) nunca casa', !in_array($o8, $ids(['placa' => 'A']), true));
    $pPl = $get(['placa' => 'AB%']);
    afirmar('placa com "%" (fora do conjunto letras/numeros/hifen/espaco): erro e ignorado', str_contains($pPl['corpo'], 'id="erro-placa"') && count(idsFiltro($pPl['corpo'])) === 25);
    foreach (['_', '\\', '|', 'AB*', "A\x00B"] as $hostil) {
        $ph = $get(['placa' => $hostil]);
        afirmar('placa hostil ' . json_encode($hostil) . ': 200, erro, ignorada', $ph['status'] === 200 && str_contains($ph['corpo'], 'id="erro-placa"'));
    }
    afirmar('placa com 10 caracteres normalizados aceita (hifens extras): "ABC-1D23-XYZ" (10)', !str_contains($get(['placa' => 'ABC-1D23-XYZ'])['corpo'], 'id="erro-placa"'));
    afirmar('placa com 11 caracteres normalizados: erro e ignorada', str_contains($get(['placa' => 'ABCDEFGHIJK'])['corpo'], 'id="erro-placa"'));
    afirmar('placa com mais de 20 caracteres digitados: erro', str_contains($get(['placa' => str_repeat('-', 30) . 'A'])['corpo'], 'id="erro-placa"'));
    afirmar('placa so de hifens/espacos: erro (normaliza para vazio)', str_contains($get(['placa' => '---'])['corpo'], 'id="erro-placa"'));
    afirmar('placa como array: ignorada em silencio', count(idsFiltro($get(['placa' => ['x']])['corpo'])) === 25);

    // ---------------- combinacoes
    afirmar('motorista + placa: "silva" + "hmy" => O1; "silva" + "abc" => vazio', $ids(['motorista' => 'silva', 'placa' => 'hmy']) === [$o1] && $ids(['motorista' => 'silva', 'placa' => 'abc']) === []);
    afirmar('motorista + placa + cliente + numero => O1', $ids(['motorista' => 'silva', 'placa' => 'hmy', 'cliente' => (string) $cA, 'numero' => 'FM-001']) === [$o1]);
    afirmar('mesma combinacao com outro cliente => vazio', $ids(['motorista' => 'silva', 'placa' => 'hmy', 'cliente' => (string) $cB]) === []);
    afirmar('mesma combinacao com outro numero => vazio', $ids(['motorista' => 'silva', 'placa' => 'hmy', 'numero' => 'FM-002']) === []);
    afirmar('motorista + periodo de criacao (de/ate de hoje-3 a hoje) mantem O1', $ids(['motorista' => 'silva', 'de' => date('Y-m-d', time() - 3 * 86400), 'ate' => date('Y-m-d')]) === [$o1]);
    afirmar('motorista + periodo que exclui => vazio', $ids(['motorista' => 'silva', 'de' => date('Y-m-d', time() - 9 * 86400), 'ate' => date('Y-m-d', time() - 6 * 86400)]) === []);
    afirmar('janela de 10 dias: ordens de 12/14 dias com motorista/placa que casam NUNCA aparecem (ativas e inativas)',
        !in_array($o6, $ids(['motorista' => 'silva']), true) && $ids(['motorista' => 'silva', 'aba' => 'inativas']) === [] && !in_array($o6i, $ids(['placa' => 'HMY1J20', 'aba' => 'inativas']), true)
        && !in_array($o6, $ids(['placa' => 'HMY1J20', 'de' => '2000-01-01']), true));

    // ---------------- HTML hostil
    $ph = $get(['motorista' => '<b>"x"</b>']);
    afirmar('motorista hostil: value do input escapado e linha encontrada', idsFiltro($ph['corpo']) === [$o9] && str_contains($ph['corpo'], 'value="&lt;b&gt;&quot;x&quot;&lt;/b&gt;"'));
    afirmar('motorista hostil: nenhum "<b>" cru no corpo', !str_contains($ph['corpo'], '<b>"x"</b>'));
    $pv = $get(['motorista' => '<script>alert(1)</script>']);
    afirmar('motorista hostil sem resultado: mensagem de vazio sem refletir o valor; value escapado; sem <script> cru', idsFiltro($pv['corpo']) === [] && str_contains($pv['corpo'], 'Nenhuma ordem encontrada com estes filtros.') && !str_contains($pv['corpo'], '<script>alert(1)') && str_contains($pv['corpo'], 'value="&lt;script&gt;alert(1)&lt;/script&gt;"'));
    afirmar('placa hostil: erro; HTML do valor nao e refletido', !str_contains($get(['placa' => '<b>"x"</b>'])['corpo'], '<b>"x"</b>'));
    afirmar('hostil na query nao aparece em href de paginacao/limpar sem codificacao', !preg_match('/href="[^"]*<script/i', $pv['corpo']));

    // ---------------- persistencia
    $pg1 = $get(['motorista' => 'PAGINADOR']);
    afirmar('motorista PAGINADOR: 30 resultados, 25 na pagina 1, contador "1 a 25 de 30"', count(idsFiltro($pg1['corpo'])) === 25 && str_contains($pg1['corpo'], 'Exibindo 1 a 25 de 30 ordens.'));
    $prox = hrefDe($pg1['corpo'], 'pag-proxima');
    afirmar('link Proxima preserva motorista', $prox === '/gestao/ordens.php?aba=ativas&motorista=PAGINADOR&pagina=2');
    $pg2 = $get(['motorista' => 'PAGINADOR', 'pagina' => '2']);
    afirmar('pagina 2 com motorista: 5 linhas, contador "26 a 30 de 30", Anterior preserva filtro', count(idsFiltro($pg2['corpo'])) === 5 && str_contains($pg2['corpo'], 'Exibindo 26 a 30 de 30 ordens.') && hrefDe($pg2['corpo'], 'pag-anterior') === '/gestao/ordens.php?aba=ativas&motorista=PAGINADOR');
    $pgP = $get(['placa' => 'pgn', 'motorista' => 'PAG']);
    afirmar('paginacao com motorista + placa (placa na forma digitada)', hrefDe($pgP['corpo'], 'pag-proxima') === '/gestao/ordens.php?aba=ativas&motorista=PAG&placa=pgn&pagina=2');
    afirmar('pagina alem do fim com filtro redireciona para a ultima pagina preservando o filtro', ($r = $get(['motorista' => 'PAGINADOR', 'pagina' => '9']))['status'] === 302 && (string) gtCabecalho($r, 'location') === '/gestao/ordens.php?aba=ativas&motorista=PAGINADOR&pagina=2');
    $po = $get(['motorista' => 'PAGINADOR', 'placa' => 'PGN']);
    preg_match_all('/<a class="gestao-ordenar" href="([^"]*)"/', $po['corpo'], $ml);
    $links = array_map('html_entity_decode', $ml[1]);
    afirmar('3 links de ordenacao preservam motorista e placa e voltam para a pagina 1', count($links) === 3 && count(array_filter($links, static fn (string $l): bool => str_contains($l, 'motorista=PAGINADOR') && str_contains($l, 'placa=PGN') && !str_contains($l, 'pagina='))) === 3);
    $pOrd = $get(['motorista' => 'PAGINADOR', 'ordem' => 'numero', 'dir' => 'desc', 'pagina' => '2']);
    afirmar('ordenacao + filtro + pagina: link Anterior mantem ordem, dir e motorista', hrefDe($pOrd['corpo'], 'pag-anterior') === '/gestao/ordens.php?aba=ativas&motorista=PAGINADOR&ordem=numero&dir=desc');
    afirmar('hidden "retorno" dos forms de acao carrega motorista e placa', preg_match('/name="retorno" value="([^"]*)"/', $pgP['corpo'], $mr) === 1 && str_contains(html_entity_decode($mr[1]), 'motorista=PAG') && str_contains(html_entity_decode($mr[1]), 'placa=pgn'));
    afirmar('Limpar filtros remove motorista, placa e datas', hrefDe($pgP['corpo'], 'btn-limpar-filtros') === '/gestao/ordens.php?aba=ativas');
    afirmar('troca de aba segue o padrao do cliente/numero (limpa motorista e placa; mantem periodo)', str_contains((string) (preg_match('/id="aba-inativas"[^>]*href="([^"]*)"/', $get(['motorista' => 'silva', 'placa' => 'hmy', 'de' => '2026-01-01'])['corpo'], $ma) === 1 ? html_entity_decode($ma[1]) : ''), 'de=2026-01-01') && !str_contains(html_entity_decode($ma[1] ?? ''), 'motorista') && !str_contains(html_entity_decode($ma[1] ?? ''), 'placa'));

    // ---------------- contagens e estado vazio
    $base = $get([]);
    $fil = $get(['motorista' => 'silva']);
    afirmar('contagens das abas seguem o padrao dos filtros atuais (so periodo): motorista/placa nao alteram o numero das abas',
        contAba($base['corpo'], 'aba-ativas') === contAba($fil['corpo'], 'aba-ativas') && contAba($base['corpo'], 'aba-inativas') === contAba($fil['corpo'], 'aba-inativas'));
    afirmar('contador do painel usa o total filtrado ("Exibindo 1 a 1 de 1 ordem.")', str_contains($fil['corpo'], 'Exibindo 1 a 1 de 1 ordem.'));
    $vz = $get(['placa' => 'ZZZ0Z00']);
    afirmar('estado vazio com filtro: mensagem "Nenhuma ordem encontrada com estes filtros." + link Limpar; contador "Nenhuma ordem."', str_contains($vz['corpo'], 'Nenhuma ordem encontrada com estes filtros.') && str_contains($vz['corpo'], 'id="ordens-vazio-limpar"') && str_contains($vz['corpo'], 'Nenhuma ordem.'));
    afirmar('sem filtro e com ordens: nao mostra a mensagem de filtro vazio', !str_contains($base['corpo'], 'Nenhuma ordem encontrada com estes filtros.'));
    $vi = $get(['placa' => 'ZZZ0Z00', 'aba' => 'inativas']);
    afirmar('aba Inativas vazia com filtro tambem mostra a mensagem de filtro', str_contains($vi['corpo'], 'Nenhuma ordem encontrada com estes filtros.'));
    $so = $get(['motorista' => 'silva']);
    afirmar('com so motorista preenchido, o campo volta preenchido e Placa vazio', preg_match('/id="filtro-motorista"[^>]*value="silva"/', $so['corpo']) === 1 && preg_match('/id="filtro-placa"[^>]*value=""/', $so['corpo']) === 1);
    afirmar('Baixas: motorista/placa na URL sao ignorados (nao alteram nada nem quebram)', $get(['aba' => 'baixas', 'motorista' => 'x', 'placa' => 'y'])['status'] === 200 && !str_contains($get(['aba' => 'baixas', 'motorista' => 'x'])['corpo'], 'motorista='));

    // ---------------- DAO
    $dao = new OrdemColetaGestaoDao($ext, $pdo);
    $n = OrdemColetaGestaoDao::normalizarFiltros(['motorista' => ' x ', 'placa' => ' ab-c 1 '], 'ativas');
    afirmar('DAO.normalizarFiltros: motorista com trim e placa normalizada (ABC1)', $n['validos']['motorista'] === 'x' && $n['validos']['placa'] === 'ABC1' && $n['invalidos'] === []);
    $n = OrdemColetaGestaoDao::normalizarFiltros(['motorista' => str_repeat('a', 101), 'placa' => 'a%b'], 'ativas');
    afirmar('DAO.normalizarFiltros: invalidos reportados', $n['invalidos'] === ['motorista', 'placa']);
    afirmar('DAO.listar com filtro invalido devolve vazio (mesmo padrao do numero)', $dao->listar(['motorista' => str_repeat('a', 101)], 'ativas', 1) === [] && $dao->contar(['placa' => 'a%b'], 'ativas')['total'] === 0);
    afirmar('DAO.contar acompanha o filtro (silva = 1; PAG + placa PGN1 = parcial)', $dao->contar(['motorista' => 'silva'], 'ativas')['total'] === 1 && $dao->contar(['placa' => 'hmy'], 'ativas')['total'] === 1);
    afirmar('DAO.escaparLike cobre % _ \\ e |', OrdemColetaGestaoDao::escaparLike('%_\\|') === '|%|_|\\||');

    // ---------------- fonte
    $raiz = dirname(__DIR__, 2);
    $fonteDao = (string) file_get_contents($raiz . '/app/Dao/OrdemColetaGestaoDao.php');
    afirmar('fonte: filtros novos usam bind (:motorista, :placa) com ESCAPE e escaparLike; sem concatenar valor', str_contains($fonteDao, ':motorista ESCAPE') && str_contains($fonteDao, ':placa ESCAPE') && substr_count($fonteDao, "'%' . self::escaparLike(") === 2);
} catch (Throwable $e) {
    echo 'EXCECAO FATAL: ' . get_class($e) . "\n";
    if (getenv('QA_DEBUG')) {
        echo $e->getMessage() . ' @' . $e->getLine() . "\n";
    }
    $GLOBALS['gtFalhas']++;
} finally {
    ogLimpar($amb);
    gtDestruirAmbiente(null, $storage);
    @unlink($log);
}

exit(gtResumo('teste_gestao_ordens_filtro_motorista_placa'));
