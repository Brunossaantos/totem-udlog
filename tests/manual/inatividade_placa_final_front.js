// Teste front: inatividade de 15 s (10 s + aviso de 5 s) so na tela da placa (Expedicao e Recebimento) e na
// tela final de impressao (concluido); as demais telas mantem 180 s + 30 s. Cobre cancelamento ao expirar na
// placa, nao cancelar apos finalizar, consulta de placa em andamento (nao expira no meio) e LGPD: falha na
// consulta da placa (sem OC / 502) nao descarta o token (so 409 volta ao termo).
// Chrome headless (puppeteer), api e servico local de impressao STUBADOS, so rede local. Sem banco, sem
// Talent/VIO/SIC/impressao real. Os testes de tempo usam setTimeout comprimido (fator) so para os quatro
// valores de inatividade; os dois testes de tempo real (15 s) rodam sem compressao.
//   node tests/manual/inatividade_placa_final_front.js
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
<body data-totem-token="TOKEN-FALSO-INATIVIDADE" data-totem-nome="inatividade"><div id="app"></div>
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
function erro(status, msg) { return resp(status, false, { sucesso: false, erro: msg || 'Erro simulado' }); }

function novoSrv() {
    return { calls: [], externos: 0, proxId: 1000, iniciar: 'ok', iniciarAtrasoMs: 0, iniciarCount: 0 };
}
async function handlerApi(srv, arquivo, acao, b) {
    srv.calls.push({ arquivo, acao, body: b });
    if (arquivo === 'atendimento.php') {
        if (acao === 'tipos-veiculo') return resp(200, true, { ativo: false, tipos: [] });
        if (acao === 'iniciar') {
            srv.iniciarCount++;
            if (srv.iniciarAtrasoMs) await espera(srv.iniciarAtrasoMs);
            if (srv.iniciar === 'sem_oc_depois_ok' && srv.iniciarCount === 1) return erro(400, 'Nenhuma ordem de coleta em aberto para essa placa');
            if (srv.iniciar === '502_depois_ok' && srv.iniciarCount === 1) return erro(502, 'Nao foi possivel consultar as ordens de coleta agora');
            if (srv.iniciar === '409') return erro(409, 'Aceite de privacidade invalido ou expirado');
            return resp(200, true, { id_atendimento: srv.proxId++, proxima_tela: 'selecionar_ordem', ordens: [] });
        }
        if (acao === 'cancelar') return resp(200, true, { ok: true });
        if (acao === 'finalizar') return resp(200, true, { senha: '12345', protocolo: null, motorista_nome: 'MOTORISTA TESTE' });
        if (acao === 'salvar-etapa') return resp(200, true, { ok: true });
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
    await page.evaluateOnNewDocument((fator) => {
        localStorage.setItem('totem_impressora_nome', 'EPSON TESTE');
        window.__atrasos = [];
        if (fator > 1) {
            const orig = window.setTimeout.bind(window);
            window.setTimeout = (fn, ms, ...a) => {
                if (ms === 10000 || ms === 5000 || ms === 180000 || ms === 30000) {
                    window.__atrasos.push(ms);
                    return orig(fn, ms / fator, ...a);
                }
                return orig(fn, ms, ...a);
            };
        }
    }, cfg.fator || 1);
    await page.goto('http://127.0.0.1:' + PORT + '/');
    return { page, srv, erros };
}
const cancelares = srv => srv.calls.filter(c => c.acao === 'cancelar');
const estado = page => page.evaluate(() => ({ tela: state.tela, id: state.idAtendimento, token: state.lgpdTokenAceite }));
const avisoAberto = page => page.evaluate(() => document.getElementById('modalInatividadeFundo').classList.contains('aberto'));
const ultimoAtraso = page => page.evaluate(() => window.__atrasos[window.__atrasos.length - 1]);
const tocar = page => page.evaluate(() => document.dispatchEvent(new Event('click')));

async function iniciarExp(page) {
    await page.evaluate(async () => { state.lgpdTokenAceite = 'tok'; await executarConsultaPlacaExpedicao('ABC1D23'); });
    await page.waitForFunction(() => state.idAtendimento !== null);
    return page.evaluate(() => state.idAtendimento);
}
async function irImpressaoConcluida(page) {
    await page.evaluate(() => { state.tipo = 'expedicao'; ir('exp_impressao'); });
    await page.waitForFunction(() => imprState.tela === 'concluido', { timeout: 15000 });
}

async function main() {
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    PORT = server.address().port;
    const browser = await puppeteer.launch({ executablePath: CHROME, headless: true, args: ['--no-sandbox', '--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
    let externos = 0; const errosTotal = [];
    const fim = async c => { externos += c.srv.externos; errosTotal.push(...c.erros); await c.page.close(); };
    let ctx, page, srv, e, id;
    const FATOR = 20;

    titulo('Constantes: 10 s + 5 s = 15 s nas duas telas; demais 180 s + 30 s');
    ctx = await abrir(browser); page = ctx.page;
    const k = await page.evaluate(() => ({ c: typeof IDLE_CURTO_MS === 'undefined' ? 0 : IDLE_CURTO_MS, ca: typeof IDLE_CURTO_ABANDONO_MS === 'undefined' ? 0 : IDLE_CURTO_ABANDONO_MS, n: IDLE_MS, na: IDLE_ABANDONO_MS }));
    ok(k.c + k.ca === 15000 && k.c === 10000 && k.ca === 5000, 'curto: 10000 + 5000 = 15000 (' + JSON.stringify(k) + ')');
    ok(k.n === 180000 && k.na === 30000, 'normal inalterado: 180000 + 30000');
    const fonte = fs.readFileSync(APPJS, 'utf8');
    ok(!/^\s*\/\//m.test(fonte), 'app.js sem linhas de comentario');
    await fim(ctx);

    for (const [nome, tela, tipo] of [['Expedicao', 'exp_placa', 'expedicao'], ['Recebimento', 'rec_placa_qtd', 'recebimento']]) {
        titulo(nome + ': tela da placa expira em 10 s + aviso 5 s e volta ao inicio (tempo comprimido x' + FATOR + ')');
        ctx = await abrir(browser, { fator: FATOR }); page = ctx.page; srv = ctx.srv;
        await page.evaluate((t, tl) => { state.tipo = t; state.lgpdTokenAceite = 'tok'; ir(tl); }, tipo, tela);
        ok(await ultimoAtraso(page) === 10000, nome + ': timer armado com 10000 (' + (await ultimoAtraso(page)) + ')');
        await espera(300);
        ok(!(await avisoAberto(page)), nome + ': sem aviso antes dos 10 s (aos 6 s equivalentes)');
        await espera(300);
        ok(await avisoAberto(page), nome + ': aviso "Ainda esta ai?" aos 10 s equivalentes');
        ok(await ultimoAtraso(page) === 5000, nome + ': contagem do aviso de 5000 (' + (await ultimoAtraso(page)) + ')');
        await espera(350);
        e = await estado(page);
        ok(e.tela === 'lgpd' && e.id === null && e.token === null, nome + ': voltou ao inicio (lgpd), sem token (' + JSON.stringify(e) + ')');
        ok(!(await avisoAberto(page)), nome + ': aviso fechado apos voltar');
        ok(cancelares(srv).length === 0, nome + ': sem atendimento aberto, nenhum cancelar (' + cancelares(srv).length + ')');
        await fim(ctx);
    }

    titulo('Placa com atendimento aberto: expirar cancela com origem inatividade');
    ctx = await abrir(browser, { fator: FATOR }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; state.idAtendimento = 4321; ir('exp_placa'); });
    await espera(1000);
    e = await estado(page);
    const cs = cancelares(srv);
    ok(e.tela === 'lgpd' && e.id === null, 'voltou ao inicio');
    ok(cs.length === 1 && cs[0].body.id_atendimento === 4321 && cs[0].body.origem === 'inatividade', 'cancelar UMA vez, id 4321, origem inatividade (' + JSON.stringify(cs.map(c => c.body)) + ')');
    await fim(ctx);

    titulo('Toque reinicia os 10 s; Continuar no aviso reinicia');
    ctx = await abrir(browser, { fator: FATOR }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; ir('exp_placa'); });
    await espera(300); await tocar(page); await espera(300);
    ok(!(await avisoAberto(page)), 'toque aos 6 s equivalentes: sem aviso aos 12 s (reiniciou)');
    await espera(350);
    ok(await avisoAberto(page), 'aviso abre 10 s depois do ultimo toque');
    await page.evaluate(() => document.querySelector('#modalInatividadeCaixa button').click());
    ok(!(await avisoAberto(page)) && (await estado(page)).tela === 'exp_placa', 'Continuar fecha o aviso e permanece na placa');
    await espera(300);
    ok(!(await avisoAberto(page)), 'apos Continuar o ciclo de 10 s recomeca');
    await espera(350);
    ok(await avisoAberto(page), 'novo aviso depois de 10 s sem toque');
    await fim(ctx);

    titulo('Demais telas mantem 180 s + 30 s');
    ctx = await abrir(browser, { fator: FATOR }); page = ctx.page; srv = ctx.srv;
    for (const tela of ['exp_selecionar_ordem', 'exp_dados', 'exp_ajudante', 'rec_cliente', 'rec_digitaliza']) {
        await page.evaluate(t => { state.tipo = t.indexOf('rec_') === 0 ? 'recebimento' : 'expedicao'; state.ordens = []; ir(t); }, tela);
        ok(await ultimoAtraso(page) === 180000, tela + ': timer armado com 180000 (' + (await ultimoAtraso(page)) + ')');
        await espera(700);
        ok(!(await avisoAberto(page)) && (await estado(page)).tela === tela, tela + ': sem aviso aos 14 s equivalentes (permanece)');
    }
    await fim(ctx);

    titulo('Tela final de impressao (concluido): expira em 10 s + 5 s, volta ao inicio e NAO cancela');
    ctx = await abrir(browser, { fator: FATOR }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await irImpressaoConcluida(page);
    ok(await page.evaluate(() => imprAtendimentoConcluido()) === true, 'atendimento concluido');
    ok(await ultimoAtraso(page) === 10000, 'concluido: timer rearmado com 10000 (' + (await ultimoAtraso(page)) + ')');
    srv.calls.length = 0;
    await espera(300);
    ok(!(await avisoAberto(page)), 'sem aviso antes dos 10 s equivalentes');
    await espera(300);
    ok(await avisoAberto(page), 'aviso aos 10 s equivalentes');
    await espera(350);
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.id === null, 'voltou ao inicio (lgpd) (' + JSON.stringify(e) + ')');
    ok(cancelares(srv).length === 0, 'NAO chama cancelar apos finalizar (' + cancelares(srv).length + ')');
    ok(await page.evaluate(() => sessionStorage.getItem('totem_atendimento_aberto')) === null, 'chave de atendimento aberto limpa');
    await fim(ctx);

    titulo('Finalizar em andamento (enviando) e impressao usam 180 s; so o concluido usa 10 s');
    ctx = await abrir(browser, { fator: FATOR }); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await page.evaluate(() => { state.tipo = 'expedicao'; ir('exp_impressao'); });
    await page.waitForFunction(() => imprState.tela === 'concluido', { timeout: 15000 });
    await page.evaluate(() => imprTentarNovamente());
    await page.waitForFunction(() => imprState.tela === 'concluido', { timeout: 15000 });
    ok(await ultimoAtraso(page) === 10000, 'apos Imprimir novamente o concluido rearma 10000');
    await fim(ctx);

    titulo('Consulta de placa em andamento: nao expira no meio da requisicao (Exp)');
    ctx = await abrir(browser, { fator: FATOR, srv: { iniciarAtrasoMs: 1500 } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'tok'; ir('exp_placa'); });
    await page.evaluate(() => { executarConsultaPlacaExpedicao('ABC1D23'); });
    await espera(1100);
    e = await estado(page);
    ok(e.tela === 'exp_placa' && !(await avisoAberto(page)), 'aos 22 s equivalentes ainda na placa, sem aviso, requisicao pendente (' + e.tela + ')');
    await page.waitForFunction(() => state.idAtendimento !== null, { timeout: 5000 });
    e = await estado(page);
    ok(e.tela === 'exp_selecionar_ordem' && e.id !== null, 'resposta aplicada: segue para a selecao com id (' + JSON.stringify(e) + ')');
    ok(await ultimoAtraso(page) === 180000, 'apos avancar volta a 180000');
    await fim(ctx);

    titulo('Consulta de placa em andamento (Rec)');
    ctx = await abrir(browser, { fator: FATOR, srv: { iniciarAtrasoMs: 1500 } }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'recebimento'; state.lgpdTokenAceite = 'tok'; ir('rec_placa_qtd'); });
    await page.evaluate(() => { executarInicioRecebimento('ABC1D23'); });
    await espera(1100);
    e = await estado(page);
    ok(e.tela === 'rec_placa_qtd' && !(await avisoAberto(page)), 'Rec: ainda na placa durante a requisicao');
    await page.waitForFunction(() => state.tela === 'rec_digitaliza', { timeout: 6000 });
    ok(true, 'Rec: segue para digitalizacao');
    await fim(ctx);

    titulo('LGPD: falha na consulta da placa (sem OC / 502) nao descarta o token; so 409 volta ao termo');
    for (const modo of ['sem_oc_depois_ok', '502_depois_ok']) {
        ctx = await abrir(browser, { srv: { iniciar: modo } }); page = ctx.page; srv = ctx.srv;
        await page.evaluate(() => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'tokenvalido'; state.lgpdAceito = true; ir('exp_placa'); });
        await page.evaluate(() => executarConsultaPlacaExpedicao('ABC1D23'));
        e = await estado(page);
        ok(e.tela === 'exp_placa' && e.token === 'tokenvalido' && e.id === null, modo + ': 1a tentativa falha, continua na placa, token mantido (' + JSON.stringify(e) + ')');
        await page.evaluate(() => executarConsultaPlacaExpedicao('XYZ9K88'));
        e = await estado(page);
        const inis = srv.calls.filter(c => c.acao === 'iniciar');
        ok(inis.length === 2 && inis[0].body.token_aceite === 'tokenvalido' && inis[1].body.token_aceite === 'tokenvalido', modo + ': 2a tentativa reenvia o MESMO token (' + inis.length + ')');
        ok(e.tela === 'exp_selecionar_ordem' && e.id !== null && e.token === null, modo + ': 2a tentativa segue; token so some apos sucesso (' + JSON.stringify(e) + ')');
        await fim(ctx);
    }
    ctx = await abrir(browser, { srv: { iniciar: '409' } }); page = ctx.page;
    await page.evaluate(() => { state.tipo = 'expedicao'; state.lgpdTokenAceite = 'expirado'; state.lgpdAceito = true; ir('exp_placa'); });
    await page.evaluate(() => executarConsultaPlacaExpedicao('ABC1D23'));
    e = await estado(page);
    ok(e.tela === 'lgpd' && e.token === null, '409 (token invalido/expirado/usado) volta ao termo, como antes');
    await fim(ctx);

    titulo('Tempo REAL: placa expira aos 15 s (10 s + aviso 5 s)');
    ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'expedicao'; ir('exp_placa'); });
    const t0 = Date.now();
    await espera(9000);
    ok(!(await avisoAberto(page)), 'aos 9 s: sem aviso');
    await page.waitForFunction(() => document.getElementById('modalInatividadeFundo').classList.contains('aberto'), { timeout: 4000 });
    const tAviso = (Date.now() - t0) / 1000;
    ok(tAviso >= 9.5 && tAviso <= 11, 'aviso entre 9,5 e 11 s (' + tAviso.toFixed(2) + ')');
    await espera(3500);
    ok((await estado(page)).tela === 'exp_placa', 'aos ~14 s: ainda na placa (aviso aberto)');
    await page.waitForFunction(() => state.tela === 'lgpd', { timeout: 4000 });
    const tFim = (Date.now() - t0) / 1000;
    ok(tFim >= 14.5 && tFim <= 16.5, 'voltou ao inicio entre 14,5 e 16,5 s (' + tFim.toFixed(2) + ')');
    await fim(ctx);

    titulo('Tempo REAL: tela final expira aos 15 s e nao cancela');
    ctx = await abrir(browser); page = ctx.page; srv = ctx.srv;
    id = await iniciarExp(page);
    await irImpressaoConcluida(page);
    srv.calls.length = 0;
    const t1 = Date.now();
    await page.waitForFunction(() => state.tela === 'lgpd', { timeout: 20000 });
    const tFim2 = (Date.now() - t1) / 1000;
    ok(tFim2 >= 14 && tFim2 <= 16.5, 'tela final: voltou ao inicio em ~15 s (' + tFim2.toFixed(2) + ')');
    ok(cancelares(srv).length === 0, 'tela final: nenhum cancelar (' + cancelares(srv).length + ')');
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
