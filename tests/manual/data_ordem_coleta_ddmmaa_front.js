// Teste front: data da ordem de coleta em dd/mm/aa e destacada na selecao de ordem da Expedicao.
// Chrome headless (puppeteer), api STUBADA, so rede local. Sem banco, sem Talent/VIO/SIC.
//   node tests/manual/data_ordem_coleta_ddmmaa_front.js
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
<body data-totem-token="TOKEN-FALSO-DATA-OC" data-totem-nome="data-oc"><div id="app"></div>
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

let passou = 0, falhou = 0;
function ok(cond, msg) { if (cond) passou++; else { falhou++; console.log('  FALHA: ' + msg); } }
function titulo(t) { console.log('\n== ' + t); }
const CLIENTE_LONGO = 'COMERCIAL DISTRIBUIDORA DE PRODUTOS ALIMENTICIOS E BEBIDAS DO NORDESTE BRASILEIRO LTDA ME';

async function abrir(browser, viewport, ordens, proximaTela) {
    const page = await browser.newPage();
    await page.setViewport(viewport);
    const ctx = { page, erros: [], externos: 0, calls: [] };
    page.on('pageerror', e => ctx.erros.push('pageerror: ' + e.message));
    await page.setRequestInterception(true);
    page.on('request', async req => {
        const u = new URL(req.url());
        if (u.protocol === 'data:' || u.protocol === 'blob:') return req.continue();
        if (u.host !== '127.0.0.1:' + PORT) { ctx.externos++; return req.abort(); }
        if (u.pathname.startsWith('/api/')) {
            ctx.calls.push(u.searchParams.get('acao'));
            const dados = u.searchParams.get('acao') === 'iniciar'
                ? (proximaTela === 'selecionar_ordem'
                    ? { id_atendimento: 77, proxima_tela: 'selecionar_ordem', ordens }
                    : { id_atendimento: 77, proxima_tela: 'dados', dados: { numero: ordens[0].numero } })
                : {};
            return req.respond({ status: 200, contentType: 'application/json', body: JSON.stringify({ sucesso: true, dados }) });
        }
        return req.continue();
    });
    await page.goto('http://127.0.0.1:' + PORT + '/');
    return ctx;
}

async function main() {
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    PORT = server.address().port;
    const browser = await puppeteer.launch({ executablePath: CHROME, headless: true, args: ['--no-sandbox'] });
    let externos = 0; const erros = [];
    const fim = async c => { externos += c.externos; erros.push(...c.erros); await c.page.close(); };

    titulo('Formatacao dd/mm/aa');
    let c = await abrir(browser, { width: 768, height: 1366 }, [], 'selecionar_ordem');
    const casos = [
        ['2026-12-19 10:00:00', '19/12/26'], ['2026-12-19', '19/12/26'], ['2026-01-05 23:59:59', '05/01/26'],
        ['2026-12-31 23:59:59', '31/12/26'], ['2027-02-03T08:00:00', '03/02/27'], ['  2026-12-19 10:00:00 ', '19/12/26'],
        ['', ''], [null, ''], [undefined, ''], [12345, ''], ['lixo', ''], ['19/12/2026', ''],
        ['2026-13-01 00:00:00', ''], ['2026-12-32', ''], ['<script>x</script>', ''], ['0000-00-00 00:00:00', ''], ['2026-12-19 10:00:00 extra', ''],
    ];
    for (const [ent, esp] of casos) {
        const r = await c.page.evaluate(v => formatarDataOrdemDdMmAa(v), ent);
        ok(r === esp, `formatar(${JSON.stringify(ent)}) = ${JSON.stringify(r)}, esperado ${JSON.stringify(esp)}`);
    }
    await fim(c);

    const ORD3 = [
        { numero: 'OC-1001', data: '2026-12-19 10:00:00', cliente_nome: 'Cliente A' },
        { numero: 'OC-1002', data: '2026-12-18 08:30:00', cliente_nome: CLIENTE_LONGO },
        { numero: 'OC-1003', data: '<script>window.__xss=1</script>', cliente_nome: '<b>Cliente C</b>' },
        { numero: 'OC-1004', data: null, cliente_nome: 'Cliente D' },
    ];
    for (const vp of [{ width: 768, height: 1366 }, { width: 1152, height: 1846 }]) {
        const V = vp.width + 'x' + vp.height;
        for (const n of [2, 4]) {
            titulo(`Selecao com ${n} ordens ${V}`);
            const ordens = n === 2 ? ORD3.slice(0, 2) : ORD3;
            c = await abrir(browser, vp, ordens, 'selecionar_ordem');
            await c.page.evaluate(() => executarConsultaPlacaExpedicao('ABC1D23'));
            await c.page.waitForSelector('.cartao-oc');
            const r = await c.page.evaluate(() => {
                const tela = document.getElementById('tela') || document.body;
                const cartoes = [...document.querySelectorAll('.cartao-oc')].map(b => {
                    const d = b.querySelector('.data-oc'), num = b.querySelector('.numero'), det = b.querySelector('.detalhe');
                    const rb = b.getBoundingClientRect();
                    const cs = el => el ? getComputedStyle(el) : null;
                    return {
                        numero: num && num.textContent, data: d ? d.textContent : null, detalhe: det && det.textContent,
                        h: rb.height, w: rb.width, cor: d ? cs(d).color : null, peso: d ? cs(d).fontWeight : null,
                        fData: d ? parseFloat(cs(d).fontSize) : 0, fNum: parseFloat(cs(num).fontSize), fDet: parseFloat(cs(det).fontSize),
                        corte: [num, d, det].filter(Boolean).some(e => e.scrollWidth > e.clientWidth + 1),
                        transborda: b.scrollWidth > b.clientWidth + 1,
                        temSeparador: b.textContent.includes('·'),
                        html: b.innerHTML,
                    };
                });
                return { cartoes, titulo: (document.querySelector('.titulo') || {}).textContent, xss: window.__xss === 1, brand: getComputedStyle(document.documentElement).getPropertyValue('--brand-primary').trim() };
            });
            ok(r.titulo === 'Mais de uma ordem em aberto', 'titulo da selecao');
            ok(r.cartoes.length === n, `${n} cartoes`);
            ok(!r.xss, 'data com <script> nao executa');
            r.cartoes.forEach((k, i) => {
                const o = ordens[i];
                ok(k.numero === o.numero, `cartao ${i}: numero`);
                ok(k.detalhe === o.cliente_nome, `cartao ${i}: cliente (texto literal, escapado)`);
                ok(!k.temSeparador, `cartao ${i}: sem separador solto`);
                ok(!/undefined|null/.test(k.html), `cartao ${i}: sem undefined/null`);
                ok(k.h >= 100, `cartao ${i}: alvo de toque >= 100px (${Math.round(k.h)})`);
                ok(!k.corte && !k.transborda, `cartao ${i}: nenhum texto cortado/transbordando`);
                if (i === 0) {
                    ok(k.data === '19/12/26', 'cartao 0: data 19/12/26');
                    ok(k.peso === '700', 'cartao 0: peso 700');
                    ok(k.cor === 'rgb(1, 121, 173)', 'cartao 0: cor da marca (' + k.cor + ')');
                    ok(k.fData >= k.fNum && k.fData > k.fDet, `cartao 0: data (${k.fData}) >= numero (${k.fNum}) e > cliente (${k.fDet})`);
                }
                if (i === 1) ok(k.data === '18/12/26', 'cartao 1: data 18/12/26');
                if (i === 2) ok(k.data === null && !/<script/.test(k.html), 'cartao 2: data invalida nao imprime nada e sem <script> no HTML');
                if (i === 3) ok(k.data === null, 'cartao 3: data null -> sem elemento de data');
            });
            await fim(c);
        }
    }

    titulo('Cliques seguem escolhendo a ordem certa');
    c = await abrir(browser, { width: 768, height: 1366 }, ORD3.slice(0, 2), 'selecionar_ordem');
    await c.page.evaluate(() => executarConsultaPlacaExpedicao('ABC1D23'));
    await c.page.waitForSelector('.cartao-oc');
    await c.page.evaluate(() => { window.__ord = null; const o = escolherOrdem; escolherOrdem = async x => { window.__ord = x.numero; }; ligarCartoesOrdem(); });
    await c.page.click('.cartao-oc[data-ordem-index="1"] .data-oc');
    ok((await c.page.evaluate(() => window.__ord)) === 'OC-1002', 'toque na data do 2o cartao escolhe OC-1002');
    await fim(c);

    titulo('Com 1 ordem a selecao nao aparece');
    c = await abrir(browser, { width: 768, height: 1366 }, [ORD3[0]], 'dados');
    await c.page.evaluate(() => executarConsultaPlacaExpedicao('ABC1D23'));
    await new Promise(r => setTimeout(r, 500));
    ok((await c.page.evaluate(() => document.querySelectorAll('.cartao-oc').length)) === 0, 'sem cartoes com 1 ordem');
    ok((await c.page.evaluate(() => state.telaAtual || '')) !== 'exp_selecionar_ordem', 'nao foi para exp_selecionar_ordem');
    await fim(c);

    ok(externos === 0, 'nenhuma requisicao externa (' + externos + ')');
    ok(erros.length === 0, 'sem erros de pagina: ' + erros.join(' | '));
    await browser.close(); server.close();
    console.log(`\nResultado: ${passou} ok, ${falhou} falhas`);
    process.exit(falhou ? 1 : 0);
}
main().catch(e => { console.error(e); process.exit(2); });
