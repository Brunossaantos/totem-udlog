// Teste front: toda volta a tela inicial cancela o atendimento em andamento (origem 'voltar_inicio'),
// sem bloquear a UI e sem nunca mostrar erro ao motorista. Cobre o id guardado em sessionStorage (reload).
// Chrome headless (puppeteer), api e servico local de impressao STUBADOS, so rede local (outro host e
// abortado e conta como falha). Sem banco, sem Talent/VIO/SIC/impressao real.
//   node tests/manual/cancelar_ao_voltar_inicio_front.js
// Variaveis opcionais: APPJS=<arquivo> IMPRJS=<arquivo> APPCSS=<arquivo> CHROME=<exe>
const http = require('http');
const fs = require('fs');
const path = require('path');
const os = require('os');

let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) {
    puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer'));
}
const ASSETS = path.join(__dirname, '..', '..', 'public', 'totem', 'assets');
const APPJS = process.env.APPJS || path.join(ASSETS, 'app.js');
const IMPRJS = process.env.IMPRJS || path.join(ASSETS, 'impressao.js');
const APPCSS = process.env.APPCSS || path.join(ASSETS, 'app.css');
const CHROME = process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined);

const INDEX = `<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
<link rel="stylesheet" href="assets/app.css"></head>
<body data-totem-token="TOKEN-FALSO-CANCELAR-VOLTAR" data-totem-nome="cancelar-voltar"><div id="app"></div>
<script type="application/json" id="lgpd-termo-dados">{"versao":"v","hash":"h","texto":"t"}</script>
<script type="application/json" id="assets-versoes">{}</script>
<script src="assets/app.js"></script><script src="assets/impressao.js"></script></body></html>`;

let PORT = 0;
const server = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    if (u.pathname === '/') { res.setHeader('Content-Type', 'text/html; charset=utf-8'); return res.end(INDEX); }
    if (u.pathname === '/assets/app.js') { res.setHeader('Content-Type', 'text/javascript'); return res.end(fs.readFileSync(APPJS)); }
    if (u.pathname === '/assets/impressao.js') { res.setHeader('Content-Type', 'text/javascript'); return res.end(fs.readFileSync(IMPRJS)); }
    if (u.pathname === '/assets/app.css') { res.setHeader('Content-Type', 'text/css'); return res.end(fs.readFileSync(APPCSS)); }
    res.statusCode = 404; res.end('nf');
});

let passou = 0, falhou = 0; const falhas = [];
function ok(cond, msg) { if (cond) passou++; else { falhou++; falhas.push(msg); console.log('  FALHA: ' + msg); } }
function titulo(t) { console.log('\n== ' + t); }
const espera = ms => new Promise(r => setTimeout(r, ms));
function resp(status, sucesso, corpo) { return { status, contentType: 'application/json', body: JSON.stringify(sucesso ? { sucesso: true, dados: corpo } : corpo) }; }
function erro(status, extra) { return resp(status, false, Object.assign({ sucesso: false, erro: 'Erro simulado' }, extra || {})); }

function novoSrv() {
    return { calls: [], externos: 0, proxId: 1000, cancelar: 'ok', cancelarAtrasoMs: 0, finalizar: 'ok', config: 'ok', impressao: 'ok', impressoras: true };
}
async function handlerApi(srv, arquivo, acao, b) {
    srv.calls.push({ arquivo, acao, body: b });
    if (arquivo === 'atendimento.php') {
        if (acao === 'tipos-veiculo') return resp(200, true, { ativo: false, tipos: [] });
        if (acao === 'iniciar') return resp(200, true, { id_atendimento: srv.proxId++, proxima_tela: 'selecionar_ordem', ordens: [] });
        if (acao === 'cancelar') {
            if (srv.cancelarAtrasoMs) await espera(srv.cancelarAtrasoMs);
            if (srv.cancelar === 'hang') await new Promise(() => { });
            if (srv.cancelar === '500') return erro(500);
            if (srv.cancelar === '409') return erro(409, { erro: 'Atendimento ja concluido' });
            if (srv.cancelar === '404') return erro(404, { erro: 'Atendimento nao encontrado' });
            return resp(200, true, { ok: true });
        }
        if (acao === 'finalizar') {
            if (srv.finalizar === 'guiche') return erro(422, { codigo: 'TALENT_SEM_REGISTRO', dados: { acao: 'guiche_portaria', tentar_novamente: false } });
            if (srv.finalizar === 'erro') return erro(500);
            if (srv.finalizar === 'ajudante') return erro(202, { dados: { mensagem_api: 'Reg. acesso ajudante. Erro.' } });
            return resp(200, true, { senha: '12345', protocolo: null, motorista_nome: 'MOTORISTA TESTE' });
        }
        if (acao === 'salvar-etapa') return resp(200, true, { ok: true });
    }
    if (arquivo === 'impressao.php') {
        if (acao === 'configuracao-servico-local') {
            if (srv.config === 'erro') return erro(500);
            return resp(200, true, { url: 'http://127.0.0.1:' + PORT + '/svc', token: 'tk', frontend_timeout_ms: 3000 });
        }
        if (acao === 'gerar-etiqueta') return resp(200, true, { pdf_base64: 'QUJD', identificador: 'ident-' + srv.calls.length, tem_etiqueta_ajudante: false });
    }
    return resp(200, true, {});
}
function handlerSvc(srv, caminho) {
    if (caminho === '/impressoras') return { status: 200, contentType: 'application/json', body: JSON.stringify({ impressoras: [{ nome: 'EPSON TESTE', padrao: true }] }) };
    if (caminho === '/imprimir') {
        if (srv.impressao === 'indeterminado') return { status: 504, contentType: 'application/json', body: JSON.stringify({ status: 'indeterminado' }) };
        return { status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'impresso' }) };
    }
    return { status: 404, contentType: 'application/json', body: '{}' };
}

async function abrir(browser, cfg) {
    cfg = cfg || {};
    const page = await browser.newPage();
    await page.setViewport({ width: 768, height: 1366 });
    const srv = Object.assign(novoSrv(), cfg.srv || {}); const erros = [];
    page.on('pageerror', e => erros.push('pageerror: ' + e.message));
    await page.setRequestInterception(true);
    page.on('request', async req => {
        const u = new URL(req.url());
        if (u.protocol === 'data:' || u.protocol === 'blob:') return req.continue();
        if (u.host !== '127.0.0.1:' + PORT) { srv.externos++; return req.abort(); }
        if (u.pathname.startsWith('/api/')) {
            let b = {}; try { b = JSON.parse(req.postData() || '{}'); } catch (e) { b = {}; }
            const r = await handlerApi(srv, u.pathname.replace('/api/', ''), u.searchParams.get('acao'), b);
            try { return await req.respond(r); } catch (e) { return; }
        }
        if (u.pathname.startsWith('/svc/')) {
            try { return await req.respond(Object.assign({ headers: { 'Access-Control-Allow-Origin': '*' } }, handlerSvc(srv, u.pathname.replace('/svc', '')))); } catch (e) { return; }
        }
        return req.continue();
    });
    const sessionQuebrado = !!cfg.sessionQuebrado;
    await page.evaluateOnNewDocument((quebrado, impressora) => {
        if (quebrado) Object.defineProperty(window, 'sessionStorage', { get() { throw new Error('SecurityError simulado'); } });
        if (impressora) localStorage.setItem('totem_impressora_nome', 'EPSON TESTE');
        else localStorage.removeItem('totem_impressora_nome');
    }, sessionQuebrado, cfg.impressora !== false);
    if (cfg.antesDoCarregar) await cfg.antesDoCarregar(page);
    await page.goto('http://127.0.0.1:' + PORT + '/');
    return { page, srv, erros };
}
const cancelares = srv => srv.calls.filter(c => c.acao === 'cancelar');
const chave = page => page.evaluate(() => { try { return sessionStorage.getItem('totem_atendimento_aberto'); } catch (e) { return 'INACESSIVEL'; } });
const toastVisivel = page => page.evaluate(() => { const e = document.getElementById('toastErro'); return e ? e.classList.contains('visivel') : false; });
const estado = page => page.evaluate(() => ({ tela: state.tela, id: state.idAtendimento, tipo: state.tipo }));

async function iniciarExp(page) {
    await page.evaluate(async () => { state.lgpdTokenAceite = 'tok'; await executarConsultaPlacaExpedicao('ABC1D23'); });
    await page.waitForFunction(() => state.idAtendimento !== null);
    return page.evaluate(() => state.idAtendimento);
}
async function irImpressao(page, esperado) {
    await page.evaluate(() => { state.tipo = 'expedicao'; ir('exp_impressao'); });
    await page.waitForFunction(t => imprState.tela === t, { timeout: 15000 }, esperado);
}
function botao(page, texto) {
    return page.evaluate(t => {
        const b = [...document.querySelectorAll('#imprConteudo button, #tela button')].find(x => x.textContent.trim() === t);
        if (!b) return false;
        b.click();
        return true;
    }, texto);
}

async function main() {
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    PORT = server.address().port;
    const browser = await puppeteer.launch({ executablePath: CHROME, headless: true, args: ['--no-sandbox', '--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
    let externos = 0; const errosTotal = [];
    const fim = async c => { externos += c.srv.externos; errosTotal.push(...c.erros); await c.page.close(); };
    let ctx, page, srv, id, e;

    titulo('Codigo: sem comentarios novos e chamada com origem voltar_inicio e timeout');
    const fonte = fs.readFileSync(APPJS, 'utf8');
    ok(/origem: origemEnvio \}, \{ timeoutMs: CANCELAR_VOLTAR_TIMEOUT_MS \}/.test(fonte) && /: 'voltar_inicio';/.test(fonte), 'app.js cancela em segundo plano com origem (padrao voltar_inicio) e timeout');
    ok(/CANCELAR_VOLTAR_TIMEOUT_MS = 5000/.test(fonte), 'timeout de 5000 ms');
    ok(!/^\s*\/\//m.test(fonte), 'app.js sem linhas de comentario');

    titulo('Iniciar grava so o numero do id em sessionStorage');
    ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
    ok(await chave(page) === null, 'sem chave antes do iniciar');
    id = await iniciarExp(page);
    ok(await chave(page) === String(id), 'Expedicao: chave igual ao id (' + (await chave(page)) + ' / ' + id + ')');
    const todas = await page.evaluate(() => Object.keys(sessionStorage).map(k => k + '=' + sessionStorage.getItem(k)));
    ok(todas.length === 1 && /^totem_atendimento_aberto=\d+$/.test(todas[0]), 'so uma chave, so numero: ' + todas.join(';'));
    await fim(ctx);

    titulo('Recebimento: iniciar grava a chave');
    ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.lgpdTokenAceite = 'tok'; executarInicioRecebimento('ABC1D23'); });
    await page.waitForFunction(() => state.idAtendimento !== null);
    id = await page.evaluate(() => state.idAtendimento);
    ok(await chave(page) === String(id), 'Recebimento: chave igual ao id');
    await page.evaluate(() => novoAtendimento()); await espera(300);
    ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.id_atendimento === id && cancelares(srv)[0].body.origem === 'voltar_inicio', 'Recebimento: volta ao inicio cancela uma vez com voltar_inicio');
    ok(await chave(page) === null, 'Recebimento: chave limpa apos cancelar');
    await fim(ctx);

    const casos = [
        { nome: 'erro_finalizar (Novo atendimento)', srv: { finalizar: 'erro' }, tela: 'erro_finalizar', botao: 'Novo atendimento', cancela: true },
        { nome: 'erro (config do servico local; apos finalizar)', srv: { config: 'erro' }, tela: 'erro', botao: 'Novo atendimento', cancela: false },
        { nome: 'indeterminado (apos finalizar)', srv: { impressao: 'indeterminado' }, tela: 'indeterminado', botao: 'Novo atendimento', cancela: false },
        { nome: 'selecionar_impressora (apos finalizar)', srv: {}, impressora: false, tela: 'selecionar_impressora', botao: 'Novo atendimento', cancela: false },
        { nome: 'concluido (apos finalizar)', srv: {}, tela: 'concluido', botao: 'Novo atendimento', cancela: false },
        { nome: 'guiche_portaria (Voltar ao inicio)', srv: { finalizar: 'guiche' }, tela: 'guiche_portaria', botao: 'Voltar ao início', cancela: false },
    ];
    for (const c of casos) {
        titulo('Volta ao inicio: ' + c.nome);
        ctx = await abrir(browser, { srv: c.srv, impressora: c.impressora }); page = ctx.page; srv = ctx.srv;
        id = await iniciarExp(page);
        await irImpressao(page, c.tela);
        const chaveAntes = await chave(page);
        if (c.cancela) ok(chaveAntes === String(id), c.nome + ': chave mantida enquanto o atendimento esta aberto');
        else ok(chaveAntes === null, c.nome + ': chave ja limpa (atendimento concluido/guiche) (' + chaveAntes + ')');
        srv.calls.length = 0;
        ok(await botao(page, c.botao), c.nome + ': botao "' + c.botao + '" existe');
        e = await estado(page);
        ok(e.tela === 'lgpd' && e.id === null, c.nome + ': voltou a lgpd na hora (' + e.tela + ')');
        await espera(400);
        const cs = cancelares(srv);
        if (c.cancela) {
            ok(cs.length === 1 && cs[0].body.id_atendimento === id && cs[0].body.origem === 'voltar_inicio', c.nome + ': cancelar UMA vez, voltar_inicio, id correto (' + JSON.stringify(cs.map(x => x.body)) + ')');
            ok(await chave(page) === null, c.nome + ': chave limpa apos cancelar');
        } else {
            ok(cs.length === 0, c.nome + ': NAO chama cancelar (' + cs.length + ')');
            ok(await chave(page) === null, c.nome + ': chave limpa');
        }
        ok(!(await toastVisivel(page)), c.nome + ': sem toast de erro');
        await fim(ctx);
    }

    titulo('Guiche: inatividade de 180 s volta ao inicio sem cancelar');
    ctx = await abrir(browser, { srv: { finalizar: 'guiche' } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await irImpressao(page, 'guiche_portaria');
    srv.calls.length = 0;
    await page.evaluate(() => mostrarInatividade()); await espera(300);
    e = await estado(page);
    ok(e.tela === 'lgpd' && cancelares(srv).length === 0, 'guiche + inatividade: lgpd sem cancelar');
    await fim(ctx);

    titulo('Correcao do ajudante: Novo atendimento cancela');
    ctx = await abrir(browser, { srv: { finalizar: 'ajudante' } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await irImpressao(page, 'erro_finalizar');
    await page.evaluate(() => imprCorrigirAjudante());
    await page.waitForFunction(() => state.tela === 'exp_ajudante' && state.ajudanteCorrecao === true);
    srv.calls.length = 0;
    await page.evaluate(() => document.getElementById('ajudanteBtnNovo').click());
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.id === null, 'correcao: voltou a lgpd na hora');
    await espera(400);
    ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.origem === 'voltar_inicio' && cancelares(srv)[0].body.id_atendimento === id, 'correcao: cancelar UMA vez, voltar_inicio');
    await fim(ctx);

    titulo('Retentativa do finalizar depois de erro nao marca concluido; apos sucesso marca');
    ctx = await abrir(browser, { srv: { finalizar: 'erro' } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await irImpressao(page, 'erro_finalizar');
    ok(await page.evaluate(() => imprAtendimentoConcluido()) === false, 'erro_finalizar: nao concluido');
    srv.finalizar = 'ok';
    await page.evaluate(() => processarImpressao());
    await page.waitForFunction(() => imprState.tela === 'concluido', { timeout: 15000 });
    ok(await page.evaluate(() => imprAtendimentoConcluido()) === true, 'apos sucesso do finalizar: concluido');
    ok(await chave(page) === null, 'apos sucesso do finalizar: chave limpa');
    await page.evaluate(() => novoAtendimento());
    ok(await page.evaluate(() => imprAtendimentoConcluido()) === false, 'apos voltar: conclusao zerada (nao vaza para o proximo atendimento)');
    srv.calls.length = 0;
    await page.evaluate(() => { state.lgpdTokenAceite = 'tok'; return executarConsultaPlacaExpedicao('ABC1D23'); });
    await page.evaluate(() => novoAtendimento()); await espera(300);
    ok(cancelares(srv).length === 1, 'atendimento novo cancelado ao voltar (conclusao anterior nao vaza)');
    await fim(ctx);

    titulo('cancelarESair nao duplica');
    for (const [origem, esperada] of [[undefined, 'motorista'], ['inatividade', 'inatividade'], ['guiche_crlv', 'guiche_crlv']]) {
        ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
        id = await iniciarExp(page);
        srv.calls.length = 0;
        await page.evaluate(o => cancelarESair(o), origem === undefined ? null : origem); await espera(400);
        const cs = cancelares(srv);
        ok(cs.length === 1 && cs[0].body.origem === esperada, 'cancelarESair(' + origem + '): uma chamada, origem ' + esperada + ' (' + JSON.stringify(cs.map(x => x.body.origem)) + ')');
        e = await estado(page);
        ok(e.tela === 'lgpd' && await chave(page) === null, 'cancelarESair(' + origem + '): lgpd e chave limpa');
        await fim(ctx);
    }
    ctx = await abrir(browser, { srv: { cancelar: '500' } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    srv.calls.length = 0;
    await page.evaluate(() => cancelarESair()); await espera(400);
    ok(cancelares(srv).length === 1, 'cancelarESair com 500: nao repete como voltar_inicio (' + cancelares(srv).length + ')');
    e = await estado(page);
    ok(e.tela === 'lgpd' && !(await toastVisivel(page)), 'cancelarESair com 500: volta ao inicio sem erro');
    ok(await chave(page) === String(id), 'cancelarESair com 500: chave mantida para nova tentativa no proximo carregamento');
    await fim(ctx);

    titulo('Falha do cancelar nao impede a volta nem mostra erro');
    for (const modo of ['500', '409', '404', 'hang']) {
        ctx = await abrir(browser, { srv: { cancelar: modo } }); page = ctx.page; srv = ctx.srv;
        id = await iniciarExp(page);
        srv.calls.length = 0;
        await page.evaluate(() => novoAtendimento());
        e = await estado(page);
        ok(e.tela === 'lgpd' && e.id === null, 'cancelar ' + modo + ': voltou a lgpd na hora');
        await espera(modo === 'hang' ? 5800 : 500);
        ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.origem === 'voltar_inicio', 'cancelar ' + modo + ': uma chamada voltar_inicio');
        ok(!(await toastVisivel(page)) && ctx.erros.length === 0, 'cancelar ' + modo + ': sem toast nem erro de pagina (' + ctx.erros.join('|') + ')');
        const k = await chave(page);
        if (modo === '409' || modo === '404') ok(k === null, 'cancelar ' + modo + ': chave limpa');
        else ok(k === String(id), 'cancelar ' + modo + ': chave mantida (' + k + ')');
        e = await estado(page);
        ok(e.tela === 'lgpd', 'cancelar ' + modo + ': segue na tela inicial');
        await fim(ctx);
    }

    titulo('Cancelamento tardio do anterior nao afeta o atendimento novo');
    ctx = await abrir(browser, { srv: { cancelarAtrasoMs: 1500 } }); page = ctx.page; srv = ctx.srv;
    const id1 = await iniciarExp(page);
    srv.calls.length = 0;
    await page.evaluate(() => novoAtendimento());
    await page.evaluate(() => { state.lgpdTokenAceite = 'tok'; return executarConsultaPlacaExpedicao('XYZ9K88'); });
    const id2 = await page.evaluate(() => state.idAtendimento);
    ok(id2 !== null && id2 !== id1, 'novo atendimento iniciado logo depois (id ' + id2 + ')');
    await espera(2200);
    const cs = cancelares(srv);
    ok(cs.length === 1 && cs[0].body.id_atendimento === id1, 'so o anterior foi cancelado (' + JSON.stringify(cs.map(x => x.body)) + ')');
    e = await estado(page);
    ok(e.id === id2 && e.tela === 'exp_selecionar_ordem', 'estado do atendimento novo intacto (' + JSON.stringify(e) + ')');
    ok(await chave(page) === String(id2), 'chave do atendimento novo preservada (' + (await chave(page)) + ')');
    await fim(ctx);

    titulo('Reload: id guardado e cancelado no proximo iniciarApp');
    for (const [modo, limpa] of [['ok', true], ['409', true], ['404', true], ['500', false], ['hang', false]]) {
        ctx = await abrir(browser, { srv: { cancelar: modo } }); page = ctx.page; srv = ctx.srv;
        id = await iniciarExp(page);
        srv.calls.length = 0;
        await page.reload();
        await espera(modo === 'hang' ? 5800 : 600);
        const cs2 = cancelares(srv);
        ok(cs2.length === 1 && cs2[0].body.id_atendimento === id && cs2[0].body.origem === 'voltar_inicio', 'reload (' + modo + '): cancelar do id guardado, voltar_inicio (' + JSON.stringify(cs2.map(x => x.body)) + ')');
        const k = await chave(page);
        ok(limpa ? k === null : k === String(id), 'reload (' + modo + '): chave ' + (limpa ? 'limpa' : 'mantida') + ' (' + k + ')');
        e = await estado(page);
        ok(e.tela === 'lgpd' && !(await toastVisivel(page)), 'reload (' + modo + '): tela inicial sem erro');
        await fim(ctx);
    }
    ctx = await abrir(browser, { srv: { cancelar: '500' } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await page.reload(); await espera(500);
    srv.cancelar = 'ok'; srv.calls.length = 0;
    await page.reload(); await espera(500);
    ok(cancelares(srv).length === 1 && await chave(page) === null, 'falha no 1o reload mantem a chave; 2o reload cancela e limpa');
    await fim(ctx);
    ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => sessionStorage.setItem('totem_atendimento_aberto', 'lixo<script>'));
    srv.calls.length = 0;
    await page.reload(); await espera(400);
    ok(cancelares(srv).length === 0 && await chave(page) === null, 'valor invalido na chave: nao chama a API e e removido');
    await fim(ctx);
    ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
    srv.calls.length = 0;
    await page.reload(); await espera(400);
    ok(cancelares(srv).length === 0, 'sem chave: reload nao chama cancelar');
    await fim(ctx);

    titulo('Reload apos concluir ou guiche: nada a cancelar');
    for (const f of ['ok', 'guiche']) {
        ctx = await abrir(browser, { srv: { finalizar: f } }); page = ctx.page; srv = ctx.srv;
        id = await iniciarExp(page);
        await irImpressao(page, f === 'ok' ? 'concluido' : 'guiche_portaria');
        srv.calls.length = 0;
        await page.reload(); await espera(400);
        ok(cancelares(srv).length === 0, 'reload apos ' + f + ': sem cancelar');
        await fim(ctx);
    }

    titulo('sessionStorage inacessivel (modo restrito)');
    ctx = await abrir(browser, { sessionQuebrado: true }); page = ctx.page; srv = ctx.srv;
    ok(await chave(page) === 'INACESSIVEL', 'sessionStorage realmente lanca no teste');
    id = await iniciarExp(page);
    srv.calls.length = 0;
    await page.evaluate(() => novoAtendimento()); await espera(400);
    ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.origem === 'voltar_inicio' && cancelares(srv)[0].body.id_atendimento === id, 'sem sessionStorage: volta ao inicio ainda cancela');
    e = await estado(page);
    ok(e.tela === 'lgpd' && ctx.erros.length === 0 && !(await toastVisivel(page)), 'sem sessionStorage: sem erro (' + ctx.erros.join('|') + ')');
    await page.reload(); await espera(300);
    ok(ctx.erros.length === 0, 'sem sessionStorage: iniciarApp nao quebra no reload');
    await fim(ctx);
    ctx = await abrir(browser, { sessionQuebrado: true, srv: { finalizar: 'ok' } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await irImpressao(page, 'concluido');
    ok(ctx.erros.length === 0, 'sem sessionStorage: finalizar e concluido sem erro');
    await fim(ctx);

    titulo('Rede local apenas');
    ok(externos === 0, 'nenhuma requisicao a host externo (' + externos + ')');
    ok(errosTotal.length === 0, 'sem pageerror (' + errosTotal.join('|') + ')');

    await browser.close();
    server.close();
    console.log('\n' + (passou + falhou) + ' verificacoes: ' + passou + ' ok, ' + falhou + ' falhas');
    if (falhou) { console.log(falhas.join('\n')); process.exit(1); }
}
main().catch(err => { console.error(err); process.exit(1); });
