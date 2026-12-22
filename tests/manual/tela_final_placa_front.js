// Teste front: a tela final (concluido) mostra a PLACA e NAO mostra mais o "Numero de acesso" (senha), em
// Expedicao e Recebimento. Cobre: placa em destaque, ausencia do rotulo e do valor da senha, fallback sem placa,
// escape de HTML, instrucao de 1/2 etiquetas, motorista, botoes e que o front nao mostra CPF/CNH.
// Chrome headless (puppeteer), api e servico local de impressao STUBADOS, so rede local. Sem banco/Talent/VIO/SIC.
//   node tests/manual/tela_final_placa_front.js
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
<body data-totem-token="TOKEN-FALSO-TELA-FINAL" data-totem-nome="telafinal"><div id="app"></div>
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
function resp(status, sucesso, corpo) { return { status, contentType: 'application/json', body: JSON.stringify(sucesso ? { sucesso: true, dados: corpo } : corpo) }; }

const SENHA = '98765';

function handlerApi(cfg, arquivo, acao) {
    if (arquivo === 'atendimento.php') {
        if (acao === 'finalizar') return resp(200, true, { senha: cfg.senha === undefined ? SENHA : cfg.senha, protocolo: null, motorista_nome: cfg.motorista === undefined ? 'MOTORISTA TESTE' : cfg.motorista });
        return resp(200, true, { ok: true });
    }
    if (arquivo === 'impressao.php') {
        if (acao === 'configuracao-servico-local') return resp(200, true, { url: 'http://127.0.0.1:' + PORT + '/svc', token: 'tk', frontend_timeout_ms: 3000 });
        if (acao === 'gerar-etiqueta') return resp(200, true, { pdf_base64: 'QUJD', identificador: 'ident-1', tem_etiqueta_ajudante: !!cfg.ajudante });
    }
    return resp(200, true, {});
}
function handlerSvc(caminho) {
    if (caminho === '/impressoras') return { status: 200, contentType: 'application/json', body: JSON.stringify({ impressoras: [{ nome: 'EPSON TESTE', padrao: true }] }) };
    if (caminho === '/imprimir') return { status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'impresso' }) };
    return { status: 404, contentType: 'application/json', body: '{}' };
}

async function abrir(browser, cfg) {
    const page = await browser.newPage();
    await page.setViewport({ width: 768, height: 1366 });
    const ctx = { page, externos: 0, erros: [] };
    page.on('pageerror', e => ctx.erros.push('pageerror: ' + e.message));
    await page.setRequestInterception(true);
    page.on('request', async req => {
        const u = new URL(req.url());
        if (u.protocol === 'data:' || u.protocol === 'blob:') return req.continue();
        if (u.host !== '127.0.0.1:' + PORT) { ctx.externos++; return req.abort(); }
        if (u.pathname.startsWith('/api/')) {
            try { return await req.respond(handlerApi(cfg, u.pathname.replace('/api/', ''), u.searchParams.get('acao'))); } catch (e) { return; }
        }
        if (u.pathname.startsWith('/svc/')) {
            try { return await req.respond(Object.assign({ headers: { 'Access-Control-Allow-Origin': '*' } }, handlerSvc(u.pathname.replace('/svc', '')))); } catch (e) { return; }
        }
        return req.continue();
    });
    await page.evaluateOnNewDocument(() => { localStorage.setItem('totem_impressora_nome', 'EPSON TESTE'); });
    await page.goto('http://127.0.0.1:' + PORT + '/');
    return ctx;
}

async function telaFinal(browser, cfg, tipo, placa, dadosPlaca) {
    const ctx = await abrir(browser, cfg);
    await ctx.page.evaluate((t, p, dp) => {
        state.tipo = t; state.idAtendimento = 4321; state.placa = p;
        state.dados = Object.assign({}, state.dados, { cnh_numero: '12345678900', cpf: '11122233344' }, dp ? { placa: dp } : {});
        ir(t === 'expedicao' ? 'exp_impressao' : 'rec_impressao');
    }, tipo, placa, dadosPlaca || null);
    await ctx.page.waitForFunction(() => imprState.tela === 'concluido', { timeout: 15000 });
    ctx.html = await ctx.page.evaluate(() => document.getElementById('app').innerHTML);
    ctx.texto = await ctx.page.evaluate(() => document.getElementById('app').innerText);
    return ctx;
}

async function main() {
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    PORT = server.address().port;
    const browser = await puppeteer.launch({ executablePath: CHROME, headless: true, args: ['--no-sandbox'] });
    let externos = 0; const erros = [];
    const fim = async c => { externos += c.externos; erros.push(...c.erros); await c.page.close(); };
    let c;

    for (const [nome, tipo] of [['Expedicao', 'expedicao'], ['Recebimento', 'recebimento']]) {
        titulo(nome + ': placa em destaque, sem Numero de acesso');
        c = await telaFinal(browser, {}, tipo, 'ABC1D23');
        ok(c.html.includes('<div class="rotulo">Placa</div><div class="valor">ABC1D23</div>'), nome + ': bloco Placa/valor presente');
        ok(c.html.includes('senha-caixa'), nome + ': placa dentro da caixa de destaque (.senha-caixa)');
        const dest = await c.page.evaluate(() => { const v = document.querySelector('.senha-caixa .valor'); const s = getComputedStyle(v); return { fs: s.fontSize, fw: s.fontWeight, t: v.textContent }; });
        ok(dest.fs === '40px' && Number(dest.fw) >= 700 && dest.t === 'ABC1D23', nome + ': valor 40px/700 (' + JSON.stringify(dest) + ')');
        ok(!/N(ú|u)mero de acesso/i.test(c.html) && !/N(ú|u)mero de acesso/i.test(c.texto), nome + ': sem "Numero de acesso"');
        ok(!c.html.includes(SENHA) && !c.texto.includes(SENHA), nome + ': valor da senha NAO aparece');
        ok(c.html.includes('Tudo certo!'), nome + ': "Tudo certo!" mantido');
        ok(c.html.includes('Motorista: MOTORISTA TESTE'), nome + ': motorista mantido');
        ok(c.html.includes('Retire o comprovante na bandeja abaixo'), nome + ': instrucao de 1 etiqueta');
        ok(!c.html.includes('Check-in registrado com sucesso.'), nome + ': sem fallback quando ha placa');
        ok(c.html.includes('Imprimir novamente') && c.html.includes('Novo atendimento'), nome + ': botoes mantidos');
        ok(!c.html.includes('12345678900') && !c.html.includes('11122233344'), nome + ': sem CNH/CPF');
        ok(!/undefined|null/.test(c.texto), nome + ': sem undefined/null no texto');
        const guardado = await c.page.evaluate(() => imprState.resultadoFinalizar.nrRegAcesso);
        ok(guardado === SENHA, nome + ': nrRegAcesso continua guardado internamente (nao exibido)');
        await fim(c);
    }

    titulo('Duas etiquetas (ajudante): instrucao mantida, placa mostrada, sem senha');
    c = await telaFinal(browser, { ajudante: true }, 'expedicao', 'XYZ9K88');
    ok(c.html.includes('Retire as duas etiquetas.'), 'instrucao de 2 etiquetas');
    ok(c.html.includes('XYZ9K88') && !c.html.includes(SENHA) && !/N(ú|u)mero de acesso/i.test(c.html), 'placa sim; senha/rotulo nao');
    await fim(c);

    titulo('Placa vem de state.dados.placa quando state.placa esta vazia');
    c = await telaFinal(browser, {}, 'expedicao', '', 'DEF4G56');
    ok(c.html.includes('<div class="valor">DEF4G56</div>'), 'usa state.dados.placa');
    await fim(c);

    titulo('Placa vazia: fallback "Check-in registrado com sucesso." sem undefined/null e sem senha');
    c = await telaFinal(browser, {}, 'recebimento', '   ');
    ok(c.html.includes('Check-in registrado com sucesso.'), 'fallback exibido');
    ok(!c.html.includes('senha-caixa') && !c.html.includes(SENHA) && !/N(ú|u)mero de acesso/i.test(c.html), 'sem caixa, sem senha, sem rotulo');
    ok(!/undefined|null/.test(c.texto), 'sem undefined/null');
    await fim(c);

    titulo('Sem senha do Talent e com placa: placa mostrada normalmente');
    c = await telaFinal(browser, { senha: null }, 'expedicao', 'ABC1D23');
    ok(c.html.includes('ABC1D23') && !c.html.includes('Check-in registrado'), 'placa mostrada sem senha');
    await fim(c);

    titulo('Escape de HTML na placa e no motorista');
    c = await telaFinal(browser, { motorista: '<i id="m">X</i>' }, 'expedicao', '<b id="p">A&B</b>');
    ok(!c.html.includes('<b id="p">') && c.html.includes('&lt;b id="p"&gt;A&amp;B&lt;/b&gt;'), 'placa escapada');
    ok(await c.page.evaluate(() => !document.getElementById('p') && !document.getElementById('m')), 'nenhum elemento injetado no DOM');
    await fim(c);

    titulo('Placa capturada antes do await: mudar state.placa depois nao altera a tela');
    c = await abrir(browser, {});
    await c.page.evaluate(() => { state.tipo = 'expedicao'; state.idAtendimento = 4321; state.placa = 'AAA1A11'; ir('exp_impressao'); state.placa = 'ZZZ9Z99'; });
    await c.page.waitForFunction(() => imprState.tela === 'concluido', { timeout: 15000 });
    ok(await c.page.evaluate(() => document.getElementById('app').innerHTML.includes('AAA1A11') && !document.getElementById('app').innerHTML.includes('ZZZ9Z99')), 'placa da finalizacao');
    await fim(c);

    ok(externos === 0, 'nenhuma requisicao externa (' + externos + ')');
    ok(erros.length === 0, 'sem erros de pagina: ' + erros.join(' | '));
    await browser.close(); server.close();
    console.log('\nOK: ' + passou + '  FALHAS: ' + falhou);
    process.exit(falhou ? 1 : 0);
}
main().catch(e => { console.error(e); process.exit(2); });
