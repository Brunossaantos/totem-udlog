// Teste front do Recebimento sem limite de notas e sem a pergunta "Quantas notas fiscais voce possui?".
// Chrome headless (puppeteer), api e Tesseract STUBADOS, so rede local (qualquer outro host e abortado e
// conta como falha). Sem banco, sem Talent/VIO/SIC/impressao.
//   node tests/manual/recebimento_sem_limite_front.js
// Variaveis opcionais: APPJS=<arquivo> APPCSS=<arquivo> CHROME=<exe>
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
const APPCSS = process.env.APPCSS || path.join(ASSETS, 'app.css');
const CHROME = process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined);

const INDEX = `<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
<link rel="stylesheet" href="assets/app.css"></head>
<body data-totem-token="TOKEN-FALSO-SEM-LIMITE" data-totem-nome="sem-limite"><div id="app"></div>
<script type="application/json" id="lgpd-termo-dados">{"versao":"v","hash":"h","texto":"t"}</script>
<script type="application/json" id="assets-versoes">{}</script>
<script src="assets/app.js"></script></body></html>`;

let PORT = 0;
const server = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    if (u.pathname === '/') { res.setHeader('Content-Type', 'text/html; charset=utf-8'); return res.end(INDEX); }
    if (u.pathname === '/assets/app.js') { res.setHeader('Content-Type', 'text/javascript'); return res.end(fs.readFileSync(APPJS)); }
    if (u.pathname === '/assets/app.css') { res.setHeader('Content-Type', 'text/css'); return res.end(fs.readFileSync(APPCSS)); }
    res.statusCode = 404; res.end('nf');
});

let passou = 0, falhou = 0; const falhas = [];
function ok(cond, msg) { if (cond) passou++; else { falhou++; falhas.push(msg); console.log('  FALHA: ' + msg); } }
function titulo(t) { console.log('\n== ' + t); }
const espera = ms => new Promise(r => setTimeout(r, ms));
function resp(status, sucesso, corpo) { return { status, contentType: 'application/json', body: JSON.stringify(sucesso ? { sucesso: true, dados: corpo } : corpo) }; }

function novoSrv() {
    return { notas: [], proxId: 1, calls: [], externos: 0, catalogoAtivo: false, iniciarAtrasoMs: 0 };
}
async function handlerApi(srv, arquivo, acao, b) {
    srv.calls.push({ arquivo, acao, body: b });
    if (arquivo === 'atendimento.php') {
        if (acao === 'tipos-veiculo') {
            return srv.catalogoAtivo
                ? resp(200, true, { ativo: true, tipos: [{ id: 1 }], tipos_veiculo_talent: ['Truck'], tipos_reboque_talent: ['Aberta'] })
                : resp(200, true, { ativo: false, tipos: [] });
        }
        if (acao === 'iniciar') {
            if (srv.iniciarAtrasoMs) await espera(srv.iniciarAtrasoMs);
            return resp(200, true, { id_atendimento: 4242 });
        }
        return resp(200, true, {});
    }
    if (arquivo === 'nota.php') {
        if (acao === 'processar') {
            let n = b.uid ? srv.notas.find(x => x.uid === b.uid) : null;
            if (!n) {
                let ordem = 1; while (srv.notas.some(x => x.ordem === ordem)) ordem++;
                n = { id_nota: srv.proxId++, ordem, numero: null, uid: b.uid || null }; srv.notas.push(n);
            }
            return resp(200, true, { cliente_identificado: false, cliente: null, id_nota: n.id_nota, ordem: n.ordem, uid: n.uid, reaproveitada: false });
        }
        if (acao === 'listar') {
            const notas = srv.notas.slice().sort((a, c) => a.ordem - c.ordem).map(n => ({ id_nota: n.id_nota, ordem: n.ordem, uid: n.uid, numero_definido: n.numero !== null }));
            return resp(200, true, { total_notas: notas.length, notas });
        }
        if (acao === 'definir-numero') {
            const n = srv.notas.find(x => x.id_nota === b.id_nota);
            if (!n) return resp(404, false, { sucesso: false, erro: 'Nota nao encontrada' });
            n.numero = String(parseInt(b.numero, 10));
            return resp(200, true, { numero_nota: n.numero, id_nota: n.id_nota, ordem: n.ordem });
        }
        if (acao === 'identificar-cliente') return resp(200, true, { status: 'NAO_IDENTIFICADA', cliente_atendimento: { estado: 'NAO_IDENTIFICADO', cliente: null } });
    }
    return resp(200, true, {});
}

async function abrir(browser, viewport) {
    const page = await browser.newPage();
    await page.setViewport(viewport);
    const srv = novoSrv(); const erros = [];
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
        return req.continue();
    });
    await page.evaluateOnNewDocument(() => {
        window.__ocr = { chamadas: 0 };
        window.Tesseract = { createWorker: async () => ({ recognize: () => {
            window.__ocr.chamadas++;
            return Promise.resolve({ data: { text: 'NF-e\nN\u00ba 10' + String(window.__ocr.chamadas).padStart(5, '0') + '\n' } });
        } }) };
    });
    await page.goto('http://127.0.0.1:' + PORT + '/');
    return { page, srv, erros };
}
const chamadas = (srv, acao) => srv.calls.filter(c => c.acao === acao);
const toast = page => page.evaluate(() => { const e = document.getElementById('toastErro'); return e ? { t: e.textContent, v: e.classList.contains('visivel') } : null; });
async function irPlacaRec(page) {
    await page.evaluate(() => { selecionarTipo('recebimento'); });
    await page.waitForSelector('#inputPlacaRec');
}
async function esperaCaptura(page) { await page.waitForFunction(() => { const b = document.getElementById('btnCapturarNota'); return b && !b.disabled; }, { timeout: 20000 }); }
async function capturar(page) {
    await esperaCaptura(page);
    const n0 = await page.evaluate(() => state.notasNumeros.length);
    await page.click('#btnCapturarNota');
    await page.waitForSelector('#btnUsarImagem', { timeout: 10000 });
    await page.click('#btnUsarImagem');
    await page.waitForFunction(n => state.notasNumeros.length > n, { timeout: 10000 }, n0);
    await page.waitForFunction(() => !state.capturaNotaEmAndamento);
}
const estadoCaptura = page => page.evaluate(() => {
    const cap = document.getElementById('btnCapturarNota');
    const st = document.getElementById('scannerStatus');
    return { capDesab: cap ? cap.disabled : null, contador: (document.getElementById('contadorNotas') || {}).textContent, status: st ? st.textContent : '', sub: (document.querySelector('#tela .subtitulo') || {}).textContent };
});

async function main() {
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    PORT = server.address().port;
    const browser = await puppeteer.launch({ executablePath: CHROME, headless: true, args: ['--no-sandbox', '--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
    let externos = 0; const errosTotal = [];
    const fim = async c => { externos += c.srv.externos; errosTotal.push(...c.erros); await c.page.close(); };
    let ctx, page, srv, r;

    titulo('Codigo: sem NOTAS_LIMITE, rec_bloqueado, "Mais de 5", pergunta, bloqueio');
    const fonte = fs.readFileSync(APPJS, 'utf8');
    ok(!/NOTAS_LIMITE/.test(fonte), 'app.js sem NOTAS_LIMITE');
    ok(!/rec_bloqueado|telaBloqueado/.test(fonte), 'app.js sem rec_bloqueado/telaBloqueado');
    ok(!/Mais de 5|5 ou menos|Quantas notas fiscais/.test(fonte), 'app.js sem "Mais de 5", "5 ou menos" e a pergunta');
    ok(!/bloquear-excesso-notas/.test(fonte), 'app.js nao chama bloquear-excesso-notas');
    ok(!/Limite de \d+ notas|de \$\{NOTAS|Notas digitalizadas: .* de \d/.test(fonte), 'app.js sem textos de limite');

    for (const vp of [{ width: 768, height: 1366 }, { width: 1152, height: 1846 }]) {
        const V = vp.width + 'x' + vp.height;
        titulo('Tela da placa do Recebimento ' + V);
        ctx = await abrir(browser, vp); page = ctx.page; srv = ctx.srv;
        await irPlacaRec(page);
        r = await page.evaluate(() => {
            const tela = document.getElementById('tela');
            const botoes = [...tela.querySelectorAll('button')].map(b => b.textContent.trim());
            const btn = document.getElementById('btnAvancarPlacaRec');
            const c = btn ? btn.getBoundingClientRect() : null;
            return { tela: state.tela, texto: tela.textContent, botoes, avancar: !!btn, cls: btn && btn.className, onclick: btn && btn.getAttribute('onclick'), visivel: !!c && c.width > 0 && c.bottom <= window.innerHeight, max: document.getElementById('inputPlacaRec').getAttribute('maxlength'), bg: btn && getComputedStyle(btn).backgroundColor };
        });
        ok(r.tela === 'rec_placa_qtd', V + ': tela da placa e rec_placa_qtd');
        ok(!/Quantas notas/.test(r.texto) && !/Mais de 5|5 ou menos/.test(r.texto), V + ': sem a pergunta e sem os botoes de quantidade');
        ok(r.avancar && r.botoes.filter(b => b === 'Avançar').length === 1, V + ': exatamente um botao Avançar (' + JSON.stringify(r.botoes) + ')');
        ok(/btn-primario/.test(r.cls) && r.bg !== 'rgba(0, 0, 0, 0)', V + ': Avançar com classe primaria e cor solida (' + r.bg + ')');
        ok(r.visivel && r.max === '7', V + ': Avançar visivel no viewport e placa com maxlength 7');
        await fim(ctx);
    }

    titulo('Avançar: placa vazia e curta mostram erro e nao chamam a API');
    ctx = await abrir(browser, { width: 768, height: 1366 }); page = ctx.page; srv = ctx.srv;
    await irPlacaRec(page);
    await page.click('#btnAvancarPlacaRec');
    r = await toast(page);
    ok(r && r.v && r.t === 'Digite a placa', 'placa vazia: "Digite a placa" (' + JSON.stringify(r) + ')');
    await page.evaluate(() => { document.getElementById('inputPlacaRec').value = 'ABC1D2'; });
    await page.click('#btnAvancarPlacaRec');
    r = await toast(page);
    ok(r && r.t === 'A placa deve ter 7 caracteres', 'placa curta: "A placa deve ter 7 caracteres" (' + JSON.stringify(r) + ')');
    ok(chamadas(srv, 'tipos-veiculo').length === 0 && chamadas(srv, 'iniciar').length === 0, 'sem chamadas de API com placa invalida');
    await fim(ctx);

    titulo('Avançar com placa valida, catalogo desligado: vai direto a digitalizacao; duplo toque = 1 iniciar');
    ctx = await abrir(browser, { width: 768, height: 1366 }); page = ctx.page; srv = ctx.srv;
    srv.iniciarAtrasoMs = 300;
    await irPlacaRec(page);
    await page.evaluate(() => { document.getElementById('inputPlacaRec').value = 'ABC1D23'; const b = document.getElementById('btnAvancarPlacaRec'); b.click(); b.click(); b.click(); });
    await page.waitForFunction(() => state.tela === 'rec_digitaliza', { timeout: 10000 });
    ok(chamadas(srv, 'iniciar').length === 1, 'duplo/triplo toque: iniciar chamado 1 vez (' + chamadas(srv, 'iniciar').length + ')');
    ok(chamadas(srv, 'iniciar')[0].body.tipo === 'recebimento' && chamadas(srv, 'iniciar')[0].body.placa === 'ABC1D23', 'iniciar com tipo recebimento e placa');
    ok(chamadas(srv, 'salvar-etapa').some(c => c.body.etapa === 'digitalizacao_notas'), 'salvar-etapa digitalizacao_notas');
    ok(chamadas(srv, 'bloquear-excesso-notas').length === 0, 'nunca chama bloquear-excesso-notas');
    ok(await page.evaluate(() => state.idAtendimento === 4242 && state.rec.possuiCarreta === ''), 'idAtendimento guardado e possuiCarreta zerado');
    await fim(ctx);

    titulo('Avançar com catalogo ativo: modal Possui carreta? antes de iniciar');
    ctx = await abrir(browser, { width: 768, height: 1366 }); page = ctx.page; srv = ctx.srv;
    srv.catalogoAtivo = true;
    await irPlacaRec(page);
    await page.evaluate(() => { document.getElementById('inputPlacaRec').value = 'ABC1D23'; });
    await page.click('#btnAvancarPlacaRec');
    await page.waitForSelector('#btnPossuiCarretaNao');
    ok(chamadas(srv, 'iniciar').length === 0 && /Possui carreta\?/.test(await page.evaluate(() => document.getElementById('modalCaixa').textContent)), 'modal aberto e iniciar ainda nao chamado');
    await page.click('#btnPossuiCarretaNao');
    await page.waitForFunction(() => state.tela === 'rec_digitaliza', { timeout: 10000 });
    ok(chamadas(srv, 'iniciar').length === 1 && await page.evaluate(() => state.rec.possuiCarreta === 'nao'), 'apos responder, iniciar 1 vez e possuiCarreta=nao');
    await fim(ctx);

    titulo('1, 5 e 8 notas: captura nunca desabilitada, sem "de 5" nem "Limite"; Adicionar outra nota sempre');
    ctx = await abrir(browser, { width: 768, height: 1366 }); page = ctx.page; srv = ctx.srv;
    await irPlacaRec(page);
    await page.evaluate(() => { document.getElementById('inputPlacaRec').value = 'ABC1D23'; });
    await page.click('#btnAvancarPlacaRec');
    await page.waitForFunction(() => state.tela === 'rec_digitaliza', { timeout: 10000 });
    for (let i = 1; i <= 8; i++) {
        await capturar(page);
        await espera(400);
        r = await estadoCaptura(page);
        const bom = r.capDesab === false && r.contador === String(i) && r.status === 'Nota ' + i + ' salva! Coloque a próxima nota no scanner ou toque em Finalizar digitalização.' && !/de 5|Limite/i.test(r.status + ' ' + r.sub);
        ok(bom, 'nota ' + i + ': captura habilitada, contador ' + i + ', mensagem sem limite (' + JSON.stringify(r) + ')');
        if (i === 1 || i === 5) {
            ok(r.sub === 'Notas digitalizadas: ' + i, 'nota ' + i + ': subtitulo "Notas digitalizadas: ' + i + '" (' + r.sub + ')');
        }
    }
    ok(srv.notas.length === 8, '8 notas enviadas ao servidor (' + srv.notas.length + ')');
    await page.waitForFunction(() => state.notasNumeros.every(n => n.ocrConcluido), { timeout: 10000 });
    ok(await page.evaluate(() => !document.getElementById('btnFinalizarDigitalizacao').disabled), 'Finalizar digitalizacao habilitado');
    await page.click('#btnFinalizarDigitalizacao');
    await page.waitForSelector('#revisaoLista');
    r = await page.evaluate(() => {
        const add = document.getElementById('btnAdicionarNota');
        const tela = document.getElementById('tela');
        const rodape = document.querySelector('.rev-rodape').getBoundingClientRect();
        return { cartoes: document.querySelectorAll('#revisaoLista .rev-cartao').length, add: add && getComputedStyle(add).display !== 'none' && !add.disabled, texto: document.getElementById('revisaoLista').textContent, rola: tela.scrollHeight > tela.clientHeight, overflowY: getComputedStyle(tela).overflowY, rodapeNoViewport: rodape.bottom <= window.innerHeight + 1 && rodape.top >= 0 };
    });
    ok(r.cartoes === 8 && r.add, 'revisao com 8 cartoes e "Adicionar outra nota" visivel/habilitado');
    ok(/Nota 8 de 8/.test(r.texto) && /Nota 1 de 8/.test(r.texto), 'rotulos "Nota N de M" com M = total real (8)');
    ok(r.overflowY === 'auto' && r.rodapeNoViewport, 'revisao com 8 cartoes: area rolavel e rodape (Continuar) visivel (rola=' + r.rola + ')');
    await page.evaluate(() => { const t = document.getElementById('tela'); t.scrollTop = t.scrollHeight; });
    await page.click('#btnAdicionarNota');
    await page.waitForFunction(() => state.tela === 'rec_digitaliza', { timeout: 5000 });
    await esperaCaptura(page);
    await capturar(page);
    r = await estadoCaptura(page);
    ok(r.capDesab === false && r.contador === '9' && /^Nota 9 salva!/.test(r.status), 'a 9a nota tambem e salva (contador 9)');
    await fim(ctx);

    titulo('Reconciliacao: notas do servidor com ordem 6, 7 e 8 nao sao descartadas');
    ctx = await abrir(browser, { width: 768, height: 1366 }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { state.tipo = 'recebimento'; state.idAtendimento = 777; atendimentoGeracao++; ir('rec_digitaliza'); });
    for (let i = 1; i <= 8; i++) srv.notas.push({ id_nota: srv.proxId++, ordem: i, numero: null, uid: 'servidor_nota_000' + i });
    r = await page.evaluate(async () => { const ok = await reconciliarNotasComServidor(); return { ok, ordens: state.notasNumeros.map(n => n.ordem) }; });
    ok(r.ok && r.ordens.length === 8 && r.ordens.includes(6) && r.ordens.includes(7) && r.ordens.includes(8), 'reconciliacao com 8 notas: ordens ' + JSON.stringify(r.ordens));
    r = await page.evaluate(() => ordensValidasDe({ ordens_pendentes: [1, 6, 9, 255, 0, -1, 2.5, '3', 6] }, 'ordens_pendentes'));
    ok(JSON.stringify(r) === JSON.stringify([1, 6, 9, 255]), 'ordensValidasDe aceita qualquer inteiro >= 1, sem duplicar (' + JSON.stringify(r) + ')');
    await fim(ctx);

    titulo('Expedicao inalterada');
    ctx = await abrir(browser, { width: 768, height: 1366 }); page = ctx.page; srv = ctx.srv;
    await page.evaluate(() => { selecionarTipo('expedicao'); });
    await page.waitForSelector('#inputPlaca');
    r = await page.evaluate(() => ({ tela: state.tela, botoes: [...document.querySelectorAll('#tela button')].map(b => b.textContent.trim()), titulo: document.querySelector('#tela .titulo').textContent, fn: typeof consultarPlacaExpedicao, rec: typeof telaRecPlacaQtd }));
    ok(r.tela === 'exp_placa' && r.titulo === 'Digite a placa do veículo' && JSON.stringify(r.botoes) === JSON.stringify(['Consultar']) && r.fn === 'function', 'Expedicao: tela da placa com botao Consultar (' + JSON.stringify(r.botoes) + ')');
    await fim(ctx);

    await browser.close(); server.close();
    console.log('\nexternos abortados: ' + externos + '; erros de pagina: ' + errosTotal.length);
    errosTotal.forEach(e => console.log('  ' + e));
    ok(externos === 0, 'nenhuma requisicao externa');
    ok(errosTotal.length === 0, 'sem erros de pagina');
    console.log('\nTOTAL: ' + passou + ' ok, ' + falhou + ' falhas');
    process.exit(falhou ? 1 : 0);
}
main().catch(e => { console.error('ERRO NO TESTE', e); process.exit(2); });
