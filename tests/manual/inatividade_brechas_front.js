// Teste front: brechas de inatividade/atendimento aberto (A1, A2, M1, M2, M3, M5, B1, B3, B4, B5, B6).
// Chrome headless (puppeteer), api e servico local de impressao STUBADOS, so rede local. Sem banco, sem
// Talent/VIO/SIC/impressao real; nenhum atendimento real e concluido.
//   node tests/manual/inatividade_brechas_front.js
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
<body data-totem-token="TOKEN-FALSO-BRECHAS" data-totem-nome="brechas"><div id="app"></div>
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

let passou = 0, falhou = 0;
function ok(cond, msg) { if (cond) passou++; else { falhou++; console.log('  FALHA: ' + msg); } }
function titulo(t) { console.log('\n== ' + t); }
const espera = ms => new Promise(r => setTimeout(r, ms));
function resp(status, sucesso, corpo) { return { status, contentType: 'application/json', body: JSON.stringify(sucesso ? { sucesso: true, dados: corpo } : corpo) }; }
function erro(status, msg, extra) { return resp(status, false, Object.assign({ sucesso: false, erro: msg || 'Erro simulado' }, extra || {})); }

function novoSrv() {
    return {
        calls: [], externos: 0, proxId: 1000,
        iniciar: 'ok', iniciarAtrasoMs: 0, iniciarCount: 0,
        cancelar: 'ok', selecionarAtrasoMs: 0, avancarAtrasoMs: 0, salvarAjudanteAtrasoMs: 0,
        salvarNotas: 'ok', salvarNotasAtrasoMs: 0,
    };
}
async function handlerApi(srv, arquivo, acao, b) {
    srv.calls.push({ arquivo, acao, body: b });
    if (arquivo === 'atendimento.php') {
        if (acao === 'tipos-veiculo') return resp(200, true, { ativo: false, tipos: [] });
        if (acao === 'iniciar') {
            srv.iniciarCount++;
            if (srv.iniciar === 'hang') await new Promise(() => { });
            if (srv.iniciarAtrasoMs) await espera(srv.iniciarAtrasoMs);
            if (srv.iniciar === '409') return erro(409, 'Aceite de privacidade invalido ou expirado');
            return resp(200, true, { id_atendimento: srv.proxId++, proxima_tela: 'selecionar_ordem', ordens: [] });
        }
        if (acao === 'cancelar') {
            if (srv.cancelar === 'hang') await new Promise(() => { });
            if (srv.cancelar === '500') return erro(500);
            if (srv.cancelar === '409') return erro(409, 'Atendimento ja concluido');
            if (srv.cancelar === '404') return erro(404, 'Atendimento nao encontrado');
            return resp(200, true, { ok: true });
        }
        if (acao === 'selecionar-ordem') {
            if (srv.selecionarAtrasoMs) await espera(srv.selecionarAtrasoMs);
            return resp(200, true, { dados: { cliente_nome: 'CLIENTE X' } });
        }
        if (acao === 'avancar-etapa-documentos') {
            if (srv.avancarAtrasoMs) await espera(srv.avancarAtrasoMs);
            return resp(200, true, { proxima_tela: 'exp_confirma', dados_confirmacao: { motorista_nome: 'FULANO' } });
        }
        if (acao === 'salvar-etapa') {
            if (b.etapa === 'ajudante' && srv.salvarAjudanteAtrasoMs) await espera(srv.salvarAjudanteAtrasoMs);
            if (b.etapa === 'digitalizacao_notas') {
                if (srv.salvarNotasAtrasoMs) await espera(srv.salvarNotasAtrasoMs);
                if (srv.salvarNotas === '500') return erro(500, 'Falha ao salvar etapa');
                if (srv.salvarNotas === 'hang') await new Promise(() => { });
            }
            return resp(200, true, { ok: true });
        }
        if (acao === 'finalizar') return resp(200, true, { senha: '12345', protocolo: null, motorista_nome: 'MOTORISTA TESTE' });
    }
    if (arquivo === 'impressao.php') {
        if (acao === 'configuracao-servico-local') return resp(200, true, { url: 'http://127.0.0.1:' + PORT + '/svc', token: 'tk', frontend_timeout_ms: 3000 });
        if (acao === 'gerar-etiqueta') return resp(200, true, { pdf_base64: 'QUJD', identificador: 'ident-' + srv.calls.length, tem_etiqueta_ajudante: false });
    }
    return resp(200, true, {});
}
function handlerSvc(caminho) {
    if (caminho === '/impressoras') return { status: 200, contentType: 'application/json', body: JSON.stringify({ impressoras: [{ nome: 'EPSON TESTE', padrao: true }] }) };
    if (caminho === '/imprimir') return { status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'impresso' }) };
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
            try { return await req.respond(Object.assign({ headers: { 'Access-Control-Allow-Origin': '*' } }, handlerSvc(u.pathname.replace('/svc', '')))); } catch (e) { return; }
        }
        return req.continue();
    });
    await page.evaluateOnNewDocument((fator, comprimir, impressora) => {
        if (impressora) localStorage.setItem('totem_impressora_nome', 'EPSON TESTE');
        else localStorage.removeItem('totem_impressora_nome');
        if (fator > 1) {
            const orig = window.setTimeout.bind(window);
            window.setTimeout = (fn, ms, ...a) => (comprimir.indexOf(ms) !== -1 ? orig(fn, ms / fator, ...a) : orig(fn, ms, ...a));
        }
    }, cfg.fator || 1, cfg.comprimir || [], cfg.impressora !== false);
    if (cfg.antes) await cfg.antes(page);
    await page.goto('http://127.0.0.1:' + PORT + '/');
    return { page, srv, erros };
}
const cancelares = srv => srv.calls.filter(c => c.acao === 'cancelar');
const iniciares = srv => srv.calls.filter(c => c.acao === 'iniciar');
const estado = page => page.evaluate(() => ({ tela: state.tela, id: state.idAtendimento, token: state.lgpdTokenAceite, tipo: state.tipo, aceito: state.lgpdAceito }));
const chave = page => page.evaluate(() => sessionStorage.getItem('totem_atendimento_aberto'));
const avisoAberto = page => page.evaluate(() => document.getElementById('modalInatividadeFundo').classList.contains('aberto'));
const toast = page => page.evaluate(() => { const e = document.getElementById('toastErro'); return e && e.classList.contains('visivel') ? e.textContent : ''; });

async function iniciarExp(page) {
    await page.evaluate(async () => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'tok'; await executarConsultaPlacaExpedicao('ABC1D23'); });
    return page.evaluate(() => state.idAtendimento);
}

async function main() {
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    PORT = server.address().port;
    const browser = await puppeteer.launch({ executablePath: CHROME, headless: true, args: ['--no-sandbox', '--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
    let externos = 0; const errosTotal = [];
    const fim = async c => { externos += c.srv.externos; errosTotal.push(...c.erros); await c.page.close(); };
    let ctx, page, srv, e, id, n;
    const FATOR = 20;

    titulo('A1: duplo toque em Consultar (Expedicao) dispara UM iniciar so');
    ctx = await abrir(browser, { srv: { iniciarAtrasoMs: 500 } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'tok'; ir('exp_placa'); document.getElementById('inputPlaca').value = 'ABC1D23'; });
    await page.evaluate(() => { const b = document.querySelector('#tela .btn-primario'); b.click(); b.click(); b.click(); });
    await page.waitForFunction(() => state.idAtendimento !== null, { timeout: 5000 });
    await espera(300);
    ok(iniciares(srv).length === 1, 'UM iniciar apos 3 toques (' + iniciares(srv).length + ')');
    ok(srv.calls.filter(c => c.acao === 'tipos-veiculo').length === 1, 'UM tipos-veiculo');
    e = await estado(page);
    ok(e.tela === 'exp_selecionar_ordem' && e.id === 1000, 'segue para a selecao com o id unico (' + JSON.stringify(e) + ')');
    ok(await chave(page) === '1000', 'so um id guardado (' + await chave(page) + ')');
    ok(cancelares(srv).length === 0, 'nenhum cancelar');
    await page.evaluate(() => { executarConsultaPlacaExpedicao('XYZ9K88'); executarConsultaPlacaExpedicao('XYZ9K88'); });
    await espera(900);
    ok(iniciares(srv).length === 2, 'chamada direta duas vezes seguidas: so mais UM iniciar (' + iniciares(srv).length + ')');
    await fim(ctx);

    titulo('A1: 409 com id ja definido cancela o atendimento aberto (segundo plano, sem erro de cancelamento)');
    for (const modoCancelar of ['ok', '500', 'hang']) {
        ctx = await abrir(browser, { srv: { cancelar: modoCancelar } }); page = ctx.page; srv = ctx.srv;
        id = await iniciarExp(page);
        srv.iniciar = '409';
        const t0 = Date.now();
        await page.evaluate(() => { state.lgpdTokenAceite = 'tok2'; return executarConsultaPlacaExpedicao('ABC1D23'); });
        ok(Date.now() - t0 < 1500, modoCancelar + ': 409 nao espera o cancelar (' + (Date.now() - t0) + ' ms)');
        e = await estado(page);
        ok(e.tela === 'lgpd' && e.id === null && e.token === null, modoCancelar + ': volta ao termo, id nulo, token nulo (' + JSON.stringify(e) + ')');
        await espera(300);
        const cs = cancelares(srv);
        ok(cs.length === 1 && cs[0].body.id_atendimento === id, modoCancelar + ': cancelou o id aberto ' + id + ' (' + JSON.stringify(cs.map(c => c.body)) + ')');
        ok(/Aceite de privacidade/.test(await toast(page)), modoCancelar + ': unico aviso e o do aceite, nunca erro do cancelamento (' + await toast(page) + ')');
        ok(modoCancelar === 'ok' ? await chave(page) === null : await chave(page) === String(id), modoCancelar + ': id ' + (modoCancelar === 'ok' ? 'removido' : 'mantido para nova tentativa') + ' (' + await chave(page) + ')');
        await fim(ctx);
    }

    titulo('A2: home e lgpd descartam o aceite em 15 s, sem aviso e sem API (tempo comprimido x' + FATOR + ')');
    ctx = await abrir(browser, { fator: FATOR, comprimir: [15000, 10000, 5000, 180000, 30000] }); page = ctx.page; srv = ctx.srv;
    ok(await page.evaluate(() => IDLE_ACEITE_MS) === 15000, 'IDLE_ACEITE_MS = 15000');
    await page.evaluate(() => {
        const cb = document.getElementById('lgpdCheckbox'); cb.checked = true; cb.dispatchEvent(new Event('change', { bubbles: true }));
    });
    ok(await page.evaluate(() => state.lgpdAceito === true && !document.getElementById('lgpdBtnContinuar').disabled), 'lgpd: aceite marcado, botao habilitado');
    await espera(500);
    ok(await page.evaluate(() => state.lgpdAceito === true), 'lgpd: aos 10 s equivalentes ainda marcado');
    await espera(400);
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.aceito === false, 'lgpd: aos 15 s equivalentes aceite descartado (' + JSON.stringify(e) + ')');
    ok(await page.evaluate(() => !document.getElementById('lgpdCheckbox').checked && document.getElementById('lgpdBtnContinuar').disabled), 'lgpd: checkbox desmarcado e Iniciar desabilitado');
    ok(!(await avisoAberto(page)), 'lgpd: sem aviso de inatividade');
    await page.evaluate(() => { state.lgpdTokenAceite = 'tok'; state.lgpdAceito = true; ir('home'); });
    await espera(500);
    await page.evaluate(() => document.dispatchEvent(new Event('click')));
    await espera(500);
    e = await estado(page);
    ok(e.tela === 'home' && e.token === 'tok', 'home: toque reinicia os 15 s (10 s apos o toque ainda com token) (' + JSON.stringify(e) + ')');
    await espera(500);
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.token === null && e.aceito === false, 'home: 15 s sem toque descarta token e volta ao termo (' + JSON.stringify(e) + ')');
    ok(!(await avisoAberto(page)), 'home: sem aviso');
    ok(srv.calls.length === 0, 'nenhuma chamada de API em home/lgpd (' + srv.calls.length + ')');
    await fim(ctx);

    titulo('M1: cancelarESair com o cancelar pendurado: UI reseta na hora e o id fica para nova tentativa');
    ctx = await abrir(browser, { srv: { cancelar: 'hang' } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await page.evaluate(() => { window.__fimSair = false; cancelarESair('motorista').then(() => { window.__fimSair = true; }); });
    await espera(200);
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.id === null && e.tipo === null, 'reset imediato (' + JSON.stringify(e) + ')');
    ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.origem === 'motorista', 'cancelar enviado com origem motorista');
    ok(await chave(page) === String(id), 'id mantido na lista');
    ok(await page.evaluate(() => window.__fimSair) === false, 'cancelarESair ainda aguardando (cancelar pendurado)');
    await page.waitForFunction(() => window.__fimSair === true, { timeout: 8000 });
    ok(true, 'timeout de 5 s libera a promessa');
    ok(await chave(page) === String(id), 'apos o timeout o id continua na lista');
    srv.cancelar = 'ok';
    await page.evaluate(() => novoAtendimento());
    await espera(400);
    ok(cancelares(srv).length === 2 && cancelares(srv)[1].body.id_atendimento === id, 'novoAtendimento seguinte tenta cancelar de novo o id guardado');
    ok(await chave(page) === null, 'id removido apos 200');
    ok(!(await toast(page)), 'sem erro mostrado');
    await fim(ctx);

    titulo('M2: respostas tardias apos o reset nao abrem tela (5 pontos)');
    ctx = await abrir(browser, { srv: { iniciarAtrasoMs: 700 } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'tok'; ir('exp_placa'); executarConsultaPlacaExpedicao('ABC1D23'); });
    await espera(200);
    await page.evaluate(() => novoAtendimento());
    await espera(1000);
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.id === null && e.tipo === null, '1 iniciar Exp tardio: continua em lgpd, sem id (' + JSON.stringify(e) + ')');
    ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.id_atendimento === 1000, '1 iniciar Exp tardio: id recem-criado cancelado em segundo plano (' + JSON.stringify(cancelares(srv).map(c => c.body)) + ')');
    ok(await chave(page) === null, '1 id removido da lista apos o cancelar');
    ok(!(await toast(page)), '1 sem erro');
    await fim(ctx);

    ctx = await abrir(browser, { srv: { iniciarAtrasoMs: 700 } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'recebimento'; state.lgpdTokenAceite = 'tok'; ir('rec_placa_qtd'); executarInicioRecebimento('ABC1D23'); });
    await espera(200);
    await page.evaluate(() => novoAtendimento());
    await espera(1000);
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.id === null, '2 iniciar Rec tardio: continua em lgpd (' + JSON.stringify(e) + ')');
    ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.id_atendimento === 1000, '2 iniciar Rec tardio: id cancelado');
    ok(srv.calls.filter(c => c.acao === 'salvar-etapa').length === 0, '2 sem salvar-etapa depois do reset');
    await fim(ctx);

    ctx = await abrir(browser, { srv: { selecionarAtrasoMs: 700 } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await page.evaluate(() => { escolherOrdem({ numero: 'OC-1' }); });
    await espera(200);
    await page.evaluate(() => novoAtendimento());
    await espera(1000);
    e = await estado(page);
    ok(e.tela === 'lgpd' && await page.evaluate(() => Object.keys(state.dados).length === 0), '3 selecionar-ordem tardio: continua em lgpd e sem dados (' + JSON.stringify(e) + ')');
    await fim(ctx);

    ctx = await abrir(browser, { srv: { avancarAtrasoMs: 700 } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await page.evaluate(() => { tentarAvancarEtapaDocumentos('exp_cnh_manual', 'exp_crlv_manual'); });
    await espera(200);
    await page.evaluate(() => novoAtendimento());
    await espera(1000);
    e = await estado(page);
    ok(e.tela === 'lgpd', '4 avancar-etapa-documentos tardio: continua em lgpd (' + JSON.stringify(e) + ')');
    ok(await page.evaluate(() => !state.dados.motorista_nome), '4 dados da confirmacao nao aplicados');
    await fim(ctx);

    ctx = await abrir(browser, { srv: { salvarAjudanteAtrasoMs: 700 } }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await page.evaluate(() => { state.tipo = 'expedicao'; salvarAjudanteEAvancar(null, null); });
    await espera(200);
    await page.evaluate(() => novoAtendimento());
    await espera(1000);
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.tipo === null, '5 salvar-etapa do ajudante tardio: continua em lgpd, tipo nulo (' + JSON.stringify(e) + ')');
    await fim(ctx);

    titulo('M2/B3: iniciar tardio nao desbalanceia o contador de consultas; flags liberadas no reset');
    ctx = await abrir(browser, { srv: { iniciarAtrasoMs: 900 } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'tok'; ir('exp_placa'); executarConsultaPlacaExpedicao('ABC1D23'); });
    await espera(200);
    await page.evaluate(() => novoAtendimento());
    ok(await page.evaluate(() => placaEmConsulta === 0 && iniciandoPlacaExp === false), 'reset zera o contador e libera a flag');
    await page.evaluate(() => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'tok'; ir('exp_placa'); executarConsultaPlacaExpedicao('XYZ9K88'); });
    await espera(900);
    ok(await page.evaluate(() => placaEmConsulta === 1), 'resposta tardia antiga nao decrementa o contador do novo (' + await page.evaluate(() => placaEmConsulta) + ')');
    await page.waitForFunction(() => placaEmConsulta === 0, { timeout: 4000 });
    ok(await page.evaluate(() => placaEmConsulta === 0 && iniciandoPlacaExp === false), 'ao final contador 0 e flag liberada');
    await fim(ctx);

    titulo('B3/B4: contadores e flags zerados em novoAtendimento');
    ctx = await abrir(browser); page = ctx.page;
    await page.evaluate(() => { placaEmConsulta = 3; identificacoesEmVoo = 2; ocrProcessando = true; iniciandoRecebimento = true; ajudanteSalvando = true; consultandoPlacaExp = true; iniciandoPlacaExp = true; novoAtendimento(); });
    ok(await page.evaluate(() => placaEmConsulta === 0 && identificacoesEmVoo === 0 && ocrProcessando === false && iniciandoRecebimento === false && ajudanteSalvando === false && consultandoPlacaExp === false && iniciandoPlacaExp === false), 'todos zerados');
    ok(await page.evaluate(() => trabalhoAtivoNotas() === false), 'trabalhoAtivoNotas() falso: idle do proximo motorista nao fica suspenso');
    await fim(ctx);

    titulo('B3: iniciar pendurado do motorista anterior nao trava o proximo (Recebimento)');
    ctx = await abrir(browser, { srv: { iniciar: 'hang' } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'recebimento'; state.lgpdTokenAceite = 'tok'; ir('rec_placa_qtd'); document.getElementById('inputPlacaRec').value = 'ABC1D23'; iniciarRecebimento(); });
    await espera(300);
    ok(await page.evaluate(() => iniciandoRecebimento === true), 'flag ligada durante a chamada');
    await page.evaluate(() => novoAtendimento());
    srv.iniciar = 'ok';
    await page.evaluate(() => { state.tipo = 'recebimento'; state.lgpdTokenAceite = 'tok'; ir('rec_placa_qtd'); document.getElementById('inputPlacaRec').value = 'XYZ9K88'; iniciarRecebimento(); });
    await page.waitForFunction(() => state.tela === 'rec_digitaliza', { timeout: 5000 });
    ok(iniciares(srv).length === 2, 'o proximo motorista conseguiu iniciar (' + iniciares(srv).length + ' iniciar)');
    await fim(ctx);

    titulo('B3: timeout no iniciar (tempo comprimido): libera flags, mostra mensagem generica, sem id');
    ctx = await abrir(browser, { fator: FATOR, comprimir: [25000, 12000], srv: { iniciar: 'hang' } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'tok'; ir('exp_placa'); executarConsultaPlacaExpedicao('ABC1D23'); });
    await page.waitForFunction(() => iniciandoPlacaExp === false && placaEmConsulta === 0, { timeout: 5000 });
    e = await estado(page);
    ok(e.id === null && e.tela === 'exp_placa' && e.token === 'tok', 'permanece na placa, sem id, token mantido (' + JSON.stringify(e) + ')');
    ok(/Não foi possível continuar agora/.test(await toast(page)), 'mensagem generica (' + await toast(page) + ')');
    await fim(ctx);

    titulo('M3: Recebimento, salvar-etapa digitalizacao_notas falha depois do iniciar: cancela o id e volta ao termo');
    ctx = await abrir(browser, { srv: { salvarNotas: '500' } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'recebimento'; state.lgpdTokenAceite = 'tok'; ir('rec_placa_qtd'); return executarInicioRecebimento('ABC1D23'); });
    await espera(400);
    e = await estado(page);
    ok(iniciares(srv).length === 1 && srv.calls.filter(c => c.acao === 'salvar-etapa').length === 1, 'um iniciar e um salvar-etapa');
    ok(e.tela === 'lgpd' && e.id === null && e.token === null && e.tipo === null, 'volta ao termo, sem id e sem token (' + JSON.stringify(e) + ')');
    ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.id_atendimento === 1000, 'id recebido cancelado (' + JSON.stringify(cancelares(srv).map(c => c.body)) + ')');
    ok(/Confirme o aviso de privacidade/.test(await toast(page)), 'orienta confirmar o aviso de novo (' + await toast(page) + ')');
    ok(await chave(page) === null, 'lista limpa apos o cancelar');
    await fim(ctx);

    ctx = await abrir(browser, { srv: { salvarNotas: '500', cancelar: '500' } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'recebimento'; state.lgpdTokenAceite = 'tok'; ir('rec_placa_qtd'); return executarInicioRecebimento('ABC1D23'); });
    await espera(400);
    ok(await chave(page) === '1000', 'cancelar falhou (500): id fica na lista para nova tentativa');
    srv.cancelar = 'ok';
    await page.evaluate(() => novoAtendimento());
    await espera(300);
    ok(await chave(page) === null && cancelares(srv).length === 2, 'proxima volta ao inicio cancela e limpa');
    await fim(ctx);

    titulo('M5: lista de ids pendentes (sobrescrita, formato antigo, validacao, limite)');
    ctx = await abrir(browser, { srv: { cancelar: '500' } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(async () => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'a'; await executarConsultaPlacaExpedicao('ABC1D23'); state.lgpdTokenAceite = 'b'; await executarConsultaPlacaExpedicao('XYZ9K88'); });
    ok(await chave(page) === '[1000,1001]', 'segundo iniciar NAO sobrescreve o primeiro (' + await chave(page) + ')');
    await page.evaluate(() => novoAtendimento());
    await espera(400);
    ok(cancelares(srv).map(c => c.body.id_atendimento).sort().join() === '1000,1001', 'novoAtendimento tenta cancelar os dois (' + JSON.stringify(cancelares(srv).map(c => c.body.id_atendimento)) + ')');
    ok(await chave(page) === '[1000,1001]', 'com 500 os dois permanecem');
    srv.cancelar = '404';
    await page.evaluate(() => novoAtendimento());
    await espera(400);
    ok(await chave(page) === null, '404 remove da lista');
    srv.cancelar = '409'; srv.calls.length = 0;
    await page.evaluate(() => { guardarIdAtendimentoAberto(2000); guardarIdAtendimentoAberto(2001); novoAtendimento(); });
    await espera(400);
    ok(await chave(page) === null, '409 remove da lista');
    await page.evaluate(() => { sessionStorage.clear(); for (let i = 1; i <= 14; i++) guardarIdAtendimentoAberto(3000 + i); });
    const lista = JSON.parse(await chave(page));
    ok(lista.length === 10 && lista[0] === 3005 && lista[9] === 3014, 'limite de 10 ids (mantem os mais recentes) (' + JSON.stringify(lista) + ')');
    await page.evaluate(() => { sessionStorage.setItem('totem_atendimento_aberto', '[7,"8",-1,"abc",0,1.5,null,{},"9x",7,"12345678901234567890"]'); });
    ok(JSON.stringify(await page.evaluate(() => lerIdsAtendimentoAberto())) === '[7,8]', 'so numeros validados por regex, sem duplicata');
    await page.evaluate(() => sessionStorage.setItem('totem_atendimento_aberto', 'lixo<script>'));
    ok(JSON.stringify(await page.evaluate(() => lerIdsAtendimentoAberto())) === '[]' && await chave(page) === null, 'conteudo invalido e descartado');
    await fim(ctx);

    ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => sessionStorage.setItem('totem_atendimento_aberto', '777'));
    await page.reload();
    await espera(500);
    ok(cancelares(srv).length === 1 && cancelares(srv)[0].body.id_atendimento === 777 && cancelares(srv)[0].body.origem === 'voltar_inicio', 'formato antigo (um id) cancelado na carga (' + JSON.stringify(cancelares(srv).map(c => c.body)) + ')');
    ok(await chave(page) === null, 'e removido apos 200');
    await page.evaluate(() => sessionStorage.setItem('totem_atendimento_aberto', '[41,42,43]'));
    srv.calls.length = 0;
    await page.reload();
    await espera(600);
    ok(cancelares(srv).map(c => c.body.id_atendimento).sort().join() === '41,42,43', 'lista cancelada toda na carga (' + JSON.stringify(cancelares(srv).map(c => c.body.id_atendimento)) + ')');
    ok(new Set(cancelares(srv).map(c => c.body.id_atendimento)).size === cancelares(srv).length, 'sem cancelamento duplicado do mesmo id');
    await fim(ctx);

    titulo('B1: selecionar_impressora participa da suspensao (atendimento ja concluido; nao apaga a tela)');
    ctx = await abrir(browser, { impressora: false }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await page.evaluate(() => { state.tipo = 'expedicao'; ir('exp_impressao'); });
    await page.waitForFunction(() => imprState.tela === 'selecionar_impressora', { timeout: 10000 });
    ok(await page.evaluate(() => imprAtendimentoConcluido() === true && imprInatividadeSuspensa() === true), 'concluido e suspensa');
    srv.calls.length = 0;
    await page.evaluate(() => mostrarInatividade());
    ok(!(await avisoAberto(page)) && (await estado(page)).tela === 'exp_impressao', 'mostrarInatividade nao abre aviso nem sai da tela');
    ok(cancelares(srv).length === 0, 'nenhum cancelar');
    await page.evaluate(() => { clearTimeout(idleTimerPrincipal); });
    await fim(ctx);

    titulo('B5: qualquer toque no overlay do aviso fecha e rearma');
    ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; ir('exp_dados'); mostrarInatividade(); });
    ok(await avisoAberto(page) && await page.evaluate(() => idleEstado === 'aviso'), 'aviso aberto');
    await page.evaluate(() => document.querySelector('#modalInatividadeCaixa .titulo').click());
    ok(!(await avisoAberto(page)) && await page.evaluate(() => idleEstado === 'normal' && idleTimerAbandono === null), 'toque no titulo fecha, rearma e limpa o abandono');
    await page.evaluate(() => mostrarInatividade());
    await page.evaluate(() => document.getElementById('modalInatividadeFundo').click());
    ok(!(await avisoAberto(page)) && await page.evaluate(() => idleEstado === 'normal'), 'toque no fundo fecha');
    await page.evaluate(() => mostrarInatividade());
    await page.evaluate(() => document.querySelector('#modalInatividadeCaixa button').click());
    ok(!(await avisoAberto(page)) && await page.evaluate(() => idleEstado === 'normal'), 'botao Continuar segue funcionando');
    ok(cancelares(srv).length === 0, 'nenhum cancelamento');
    await page.evaluate(() => { state.idAtendimento = null; mostrarInatividade(); });
    await page.mouse.click(300, 300);
    ok(!(await avisoAberto(page)), 'clique real no overlay fecha');
    await fim(ctx);

    titulo('B6: pointerdown e touchmove reiniciam; mousemove/scroll/resize nao');
    ctx = await abrir(browser); page = ctx.page;
    await page.evaluate(() => { state.tipo = 'expedicao'; ir('exp_dados'); window.__n = 0; const orig = window.reiniciarIdle; window.reiniciarIdle = function () { window.__n++; return orig.apply(this, arguments); }; });
    for (const ev of ['pointerdown', 'touchmove', 'touchstart', 'click', 'keydown']) {
        n = await page.evaluate((nome) => { const a = window.__n; document.dispatchEvent(new Event(nome, { bubbles: true })); return window.__n - a; }, ev);
        ok(n === 1, ev + ' reinicia a inatividade (' + n + ')');
    }
    for (const ev of ['mousemove', 'scroll', 'resize', 'pointermove', 'wheel']) {
        n = await page.evaluate((nome) => { const a = window.__n; document.dispatchEvent(new Event(nome, { bubbles: true })); window.dispatchEvent(new Event(nome)); return window.__n - a; }, ev);
        ok(n === 0, ev + ' NAO reinicia (' + n + ')');
    }
    await page.evaluate(() => { window.__n = 0; });
    await espera(1500);
    ok(await page.evaluate(() => window.__n) === 0, 'nenhum reset sem acao humana em 1,5 s ocioso');
    const fonte = fs.readFileSync(APPJS, 'utf8');
    ok(!/^\s*\/\//m.test(fonte), 'app.js sem linhas de comentario');
    await fim(ctx);

    titulo('Rede local apenas / sem erros de pagina');
    ok(externos === 0, 'nenhuma requisicao externa (' + externos + ')');
    ok(errosTotal.length === 0, 'sem pageerror (' + errosTotal.join('|') + ')');

    await browser.close();
    server.close();
    console.log('\n' + (passou + falhou) + ' verificacoes: ' + passou + ' ok, ' + falhou + ' falhas');
    process.exit(falhou ? 1 : 0);
}
main().catch(e => { console.error(e); process.exit(2); });
