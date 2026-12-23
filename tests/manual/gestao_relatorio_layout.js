// Layout do Relatorio de atendimentos da Gestao Totem (/gestao/atendimentos.php), 360 a 1920 px.
// Sobe o mesmo servidor QA descartavel do gestao_layout.js (gestao_layout_servidor.php: bancos qa_*, removidos no fim;
// nunca udlog_totem) com atendimentos concluidos semeados e dirige o Chrome headless (puppeteer em %APPDATA%\npm).
// Para cada largura verifica: sem rolagem horizontal da pagina, nenhum elemento fora da tela, alvos de toque >= 44px,
// campos >= 16px, tabela legivel (colunas no desktop; cartoes com rotulo no celular/tablet), cabecalho fixo no desktop,
// cartoes-resumo, selos, ordenacao por clique, filtro, linhas por pagina, exportar (fetch do CSV no navegador),
// so cores da paleta, nada de dado pessoal na pagina e nenhum erro de console/CSP. Capturas em GESTAO_CAPTURAS.
//   node tests/manual/gestao_relatorio_layout.js
const fs = require('fs');
const os = require('os');
const net = require('net');
const path = require('path');
const { spawn } = require('child_process');

let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) {
    puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer'));
}
const RAIZ = path.join(__dirname, '..', '..');
const CAPTURAS = process.env.GESTAO_CAPTURAS || path.join(os.tmpdir(), 'gestao_relatorio');
const CHROME = process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined);
fs.mkdirSync(CAPTURAS, { recursive: true });

const VIEWPORTS = [[360, 740], [412, 915], [768, 1024], [1024, 768], [1100, 800], [1280, 800], [1366, 768], [1536, 864], [1920, 1080]];
const CAPTURAR = new Set([360, 768, 1366]);
let passou = 0, falhou = 0;
function ok(cond, texto) { if (cond) { passou++; } else { falhou++; console.log('FALHA: ' + texto); } }
const espera = ms => new Promise(r => setTimeout(r, ms));

function portaLivre() {
    return new Promise((res, rej) => {
        const s = net.createServer();
        s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => res(p)); });
        s.on('error', rej);
    });
}

async function subirServidor() {
    const porta = await portaLivre();
    const proc = spawn(process.env.PHP || 'php', [path.join(__dirname, 'gestao_layout_servidor.php'), String(porta)], { cwd: RAIZ, stdio: ['pipe', 'pipe', 'inherit'] });
    const info = await new Promise((res, rej) => {
        let buf = '';
        const t = setTimeout(() => rej(new Error('servidor nao ficou pronto')), 120000);
        proc.stdout.on('data', d => {
            buf += d.toString();
            const linha = buf.split('\n').find(l => l.startsWith('{'));
            if (linha) { clearTimeout(t); res(JSON.parse(linha)); }
        });
        proc.on('exit', () => rej(new Error('servidor encerrou antes de ficar pronto')));
    });
    return { proc, info, base: 'http://127.0.0.1:' + porta };
}

async function pararServidor(srv) {
    if (!srv) { return; }
    const fim = new Promise(r => srv.proc.on('exit', r));
    try { srv.proc.stdin.write('fim\n'); srv.proc.stdin.end(); } catch (e) { /* ja fechou */ }
    await Promise.race([fim, espera(30000)]);
    try { srv.proc.kill(); } catch (e) { /* ignorado */ }
}

function comandoServidor(srv, comando, resposta) {
    const pronto = new Promise((res, rej) => {
        const t = setTimeout(() => rej(new Error('servidor nao confirmou ' + comando)), 30000);
        let buf = '';
        const h = d => { buf += d.toString(); const i = buf.indexOf(resposta); if (i >= 0 && buf.indexOf('\n', i) >= 0) { clearTimeout(t); srv.proc.stdout.off('data', h); res(buf.slice(i).split('\n')[0]); } };
        srv.proc.stdout.on('data', h);
    });
    srv.proc.stdin.write(comando + '\n');
    return pronto;
}

// roda no navegador: medidas gerais da pagina (mesmos criterios do gestao_responsivo.js)
function medirGeral() {
    const de = document.documentElement;
    const larg = de.clientWidth;
    const estouros = [], pequenos = [], fontes = [];
    const visivel = el => {
        if (el.closest('.gestao-sr, .gestao-sprite')) { return false; }
        const cs = getComputedStyle(el);
        const r = el.getBoundingClientRect();
        return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none';
    };
    const menuOculto = getComputedStyle(document.querySelector('.gestao-sidebar')).visibility === 'hidden';
    for (const el of document.querySelectorAll('body *')) {
        if (!visivel(el) || el.closest('thead.gestao-sr')) { continue; }
        if (menuOculto && el.closest('.gestao-sidebar')) { continue; }
        // a rolagem interna da regiao da tabela (wrap) e permitida; o que importa e o documento
        const r = el.getBoundingClientRect();
        if ((r.right > larg + 1 || r.left < -1) && !el.closest('.gestao-tabela-wrap--relatorio[data-rolagem]')) {
            estouros.push((el.id ? '#' + el.id : el.tagName.toLowerCase() + '.' + String(el.className && el.className.baseVal !== undefined ? el.className.baseVal : el.className).split(' ')[0]) + ' ' + Math.round(r.left) + '..' + Math.round(r.right));
        }
        if (el.matches('a.gestao-botao, button.gestao-botao, .gestao-menu__link, select, input:not([type=hidden])') && r.height < 43.5) {
            pequenos.push((el.id || el.tagName) + ' h=' + Math.round(r.height));
        }
        if (el.matches('input:not([type=hidden]), select') && parseFloat(getComputedStyle(el).fontSize) < 16) { fontes.push(el.id + ' ' + getComputedStyle(el).fontSize); }
    }
    return { scrollW: de.scrollWidth, clientW: larg, estouros: estouros.slice(0, 6), pequenos: pequenos.slice(0, 6), fontes };
}

// roda no navegador: a tabela do relatorio
function medirTabela() {
    const wrap = document.querySelector('.gestao-tabela-wrap--relatorio');
    const tabela = document.getElementById('relatorio-tabela');
    const larg = document.documentElement.clientWidth;
    const linhas = Array.from(tabela.querySelectorAll('tbody tr'));
    const cartao = getComputedStyle(linhas[0]).display === 'grid';
    const rotulos = [];
    const cortados = [];
    const pequenas = [];
    for (const tr of linhas) {
        for (const td of tr.querySelectorAll('td')) {
            const c = getComputedStyle(td, '::before').content;
            if (cartao) { rotulos.push(c.replace(/"/g, '')); }
            const r = td.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) { cortados.push('td sem area ' + td.className); }
            for (const f of td.querySelectorAll('.gestao-celula-principal, .gestao-placa, .gestao-selo, time')) {
                if (f.scrollWidth > f.clientWidth + 1 && getComputedStyle(f).display !== 'inline') { cortados.push(f.className + ' ' + f.scrollWidth + '>' + f.clientWidth); }
                if (parseFloat(getComputedStyle(f).fontSize) < 13) { pequenas.push(f.className); }
            }
            if (td.scrollWidth > td.clientWidth + 1) { cortados.push('td ' + td.className + ' ' + td.scrollWidth + '>' + td.clientWidth); }
        }
        const r = tr.getBoundingClientRect();
        if (r.right > larg + 1 || r.left < -1) { cortados.push('linha fora da tela'); }
    }
    const th = tabela.querySelector('thead th');
    const ths = Array.from(tabela.querySelectorAll('thead th a')).map(a => ({ t: a.textContent.trim(), h: a.getBoundingClientRect().height, w: a.getBoundingClientRect().width, v: getComputedStyle(a).display !== 'none' }));
    return {
        cartao, n: linhas.length,
        wrapRolagem: wrap.scrollWidth - wrap.clientWidth,
        wrapOverflow: getComputedStyle(wrap).overflowX,
        sticky: getComputedStyle(th).position,
        rotulos: Array.from(new Set(rotulos)), cortados: cortados.slice(0, 6), pequenas: pequenas.slice(0, 3),
        theadVisivel: getComputedStyle(tabela.querySelector('thead')).position !== 'absolute',
        ordenar: ths,
        larguraTabela: tabela.getBoundingClientRect().width,
    };
}

// roda no navegador: toda cor usada na area do relatorio precisa ser da paleta (ou transparente, ou o tom de zebra/hover)
function coresForaDaPaleta() {
    const permitidas = new Set(['rgb(1, 121, 173)', 'rgb(58, 58, 58)', 'rgb(135, 135, 137)', 'rgb(155, 160, 165)', 'rgb(176, 176, 177)', 'rgb(255, 255, 255)', 'rgba(0, 0, 0, 0)', 'rgba(1, 121, 173, 0.05)', 'rgba(1, 121, 173, 0.1)']);
    const fora = new Set();
    for (const el of document.querySelectorAll('#relatorio-painel, #relatorio-painel *')) {
        const cs = getComputedStyle(el);
        const r = el.getBoundingClientRect();
        if (r.width === 0 || r.height === 0) { continue; }
        const props = [['color', cs.color], ['background-color', cs.backgroundColor]];
        for (const lado of ['Top', 'Right', 'Bottom', 'Left']) {
            if (parseFloat(cs['border' + lado + 'Width']) > 0 && cs['border' + lado + 'Style'] !== 'none') { props.push(['border-' + lado, cs['border' + lado + 'Color']]); }
        }
        for (const [p, v] of props) {
            if (!permitidas.has(v)) { fora.add((el.id || el.className || el.tagName) + ' ' + p + ' ' + v); }
        }
    }
    return Array.from(fora).slice(0, 8);
}

async function entrar(page, base, senha) {
    await page.type('#login', 'ana.admin');
    await page.type('#senha', senha);
    await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('#btn-entrar')]);
}

(async () => {
    let srv = null, browser = null;
    try {
        srv = await subirServidor();
        const { base, info } = srv;
        console.log('servidor QA em ' + base + ' (banco ' + info.banco + ')');
        browser = await puppeteer.launch({ executablePath: CHROME, headless: 'new', args: ['--no-sandbox', '--disable-gpu'] });
        const page = await browser.newPage();
        const erros = [];
        page.on('pageerror', e => erros.push('pageerror ' + e.message));
        page.on('console', m => { if (m.type() === 'error') { erros.push('console ' + m.text()); } });
        await page.setViewport({ width: 1366, height: 768 });
        await page.goto(base + '/gestao/login.php', { waitUntil: 'networkidle0' });
        await entrar(page, base, info.senha);

        for (const [w, h] of VIEWPORTS) {
            const v = w + 'x' + h;
            await page.setViewport({ width: w, height: h, hasTouch: w < 1000, isMobile: w < 700, deviceScaleFactor: 1 });
            const r = await page.goto(base + '/gestao/atendimentos.php', { waitUntil: 'networkidle0' });
            ok(r && r.status() === 200, v + ': HTTP 200 (' + (r && r.status()) + ')');

            const g = await page.evaluate(medirGeral);
            ok(g.scrollW <= g.clientW, v + ': sem rolagem horizontal da pagina (scrollWidth ' + g.scrollW + ' <= ' + g.clientW + ')');
            ok(g.estouros.length === 0, v + ': nenhum elemento fora da largura' + (g.estouros.length ? ' -> ' + g.estouros.join(' | ') : ''));
            ok(g.pequenos.length === 0, v + ': alvos de toque >= 44px' + (g.pequenos.length ? ' -> ' + g.pequenos.join(' | ') : ''));
            ok(g.fontes.length === 0, v + ': fonte dos campos >= 16px' + (g.fontes.length ? ' -> ' + g.fontes.join(' | ') : ''));

            const t = await page.evaluate(medirTabela);
            ok(t.n === 25, v + ': 25 linhas na 1a pagina (' + t.n + ')');
            ok(t.cortados.length === 0, v + ': nenhum texto cortado nas celulas' + (t.cortados.length ? ' -> ' + t.cortados.join(' | ') : ''));
            ok(t.pequenas.length === 0, v + ': texto da tabela >= 13px');
            if (w >= 1100) {
                ok(!t.cartao, v + ': desktop = tabela de colunas');
                ok(t.wrapRolagem <= 0, v + ': tabela cabe sem rolagem interna (sobra ' + t.wrapRolagem + ')');
                ok(t.sticky === 'sticky' && t.wrapOverflow === 'clip', v + ': cabecalho fixo (position ' + t.sticky + ', overflow ' + t.wrapOverflow + ')');
                await page.evaluate(() => window.scrollTo(0, 1100));
                await espera(150);
                const diag = await page.evaluate(() => ({ sy: Math.round(window.scrollY), th: Math.round(document.querySelector('#relatorio-tabela thead th').getBoundingClientRect().top), tab: Math.round(document.getElementById('relatorio-tabela').getBoundingClientRect().top), alt: document.documentElement.scrollHeight }));
                ok(diag.th >= -1 && diag.th <= 2, v + ': apos rolar a pagina o cabecalho continua no topo ' + JSON.stringify(diag));
                await page.evaluate(() => window.scrollTo(0, 0));
                // hover sutil (a linha precisa estar a vista)
                await page.evaluate(() => document.querySelector('#relatorio-tabela tbody tr:nth-child(2)').scrollIntoView({ block: 'center' }));
                await espera(100);
                const box = await (await page.$('#relatorio-tabela tbody tr:nth-child(2)')).boundingBox();
                await page.mouse.move(box.x + 30, box.y + box.height / 2);
                await espera(100);
                ok(await page.evaluate(() => getComputedStyle(document.querySelector('#relatorio-tabela tbody tr:nth-child(2)')).backgroundColor) === 'rgba(1, 121, 173, 0.1)', v + ': linha sob o mouse ganha o tom sutil da cor de acao');
                ok(await page.evaluate(() => getComputedStyle(document.querySelector('#relatorio-tabela tbody tr:nth-child(4)')).backgroundColor) === 'rgba(1, 121, 173, 0.05)', v + ': zebra nas linhas pares');
                await page.mouse.move(2, 2);
            } else {
                ok(t.cartao, v + ': celular/tablet = cartoes (uma linha, um cartao)');
                ok(t.rotulos.sort().join(',') === 'Cliente,Data/hora,Placa,Tipo', v + ': todo valor do cartao tem rotulo (' + t.rotulos.join(',') + ')');
                ok(t.theadVisivel && t.ordenar.length === 4 && t.ordenar.every(o => o.v && o.h >= 44), v + ': links de ordenacao ("Ordenar por:") visiveis e com 44px');
            }

            // cartoes-resumo
            const resumo = await page.evaluate(() => ['total', 'recebimentos', 'expedicoes'].map(k => { const e = document.getElementById('resumo-' + k + '-valor'); const r = e.getBoundingClientRect(); return { t: e.textContent.trim(), w: r.width, fs: parseFloat(getComputedStyle(e).fontSize), vis: r.width > 0 }; }));
            ok(resumo.every(x => x.vis && /^\d+$/.test(x.t) && x.fs >= 28), v + ': 3 cartoes-resumo visiveis com numero grande (' + resumo.map(x => x.t).join('/') + ')');
            ok(Number(resumo[0].t) === Number(resumo[1].t) + Number(resumo[2].t), v + ': Total = Recebimentos + Expedicoes');
            const larguras = await page.evaluate(() => ['total', 'recebimentos', 'expedicoes'].map(k => Math.round(document.getElementById('resumo-' + k).getBoundingClientRect().width)));
            ok(larguras.every(x => x > 100), v + ': cartoes com largura util (' + larguras.join('/') + ')');

            // selos e cores
            const selos = await page.evaluate(() => Array.from(document.querySelectorAll('.gestao-selo')).map(s => ({ c: s.className, bg: getComputedStyle(s).backgroundColor, fg: getComputedStyle(s).color, t: s.textContent.trim(), svg: !!s.querySelector('svg') })));
            const rec = selos.find(s => s.c.includes('--recebimento')), exp = selos.find(s => s.c.includes('--expedicao'));
            ok(rec && exp && rec.bg === 'rgb(1, 121, 173)' && rec.fg === 'rgb(255, 255, 255)' && exp.bg === 'rgb(58, 58, 58)' && exp.fg === 'rgb(255, 255, 255)' && rec.t === 'Recebimento' && exp.t === 'Expedição' && rec.svg && exp.svg, v + ': selos Recebimento (azul UDLOG) e Expedicao (grafite) com texto e icone');
            const fora = await page.evaluate(coresForaDaPaleta);
            ok(fora.length === 0, v + ': so cores da paleta UDLOG' + (fora.length ? ' -> ' + fora.join(' | ') : ''));

            // placa em destaque, monoespacada, maiuscula
            const pl = await page.evaluate(() => { const e = document.querySelector('.gestao-placa'); const cs = getComputedStyle(e); return { f: cs.fontFamily, w: cs.fontWeight, t: e.textContent, up: e.textContent === e.textContent.toUpperCase() }; });
            ok(/Consolas|Courier|monospace/.test(pl.f) && Number(pl.w) >= 700 && pl.up, v + ': placa em fonte monoespacada, negrito e maiuscula (' + pl.t + ')');

            // sem dado pessoal
            const texto = await page.evaluate(() => document.body.innerText);
            ok(!/SECRETO|SECRETA|12345678909|123\.456\.789|99887766554|98765432100|11222333000181|11\.222\.333|SENHA777/.test(texto), v + ': nenhum dado pessoal na pagina');
            ok(!(await page.evaluate(() => window.__xss !== undefined)), v + ': texto hostil nao executou');

            // exportar: link e CSV real buscado pelo navegador (com a sessao)
            const exp2 = await page.evaluate(async () => {
                const a = document.getElementById('btn-exportar-csv');
                const r = a.getBoundingClientRect();
                const resp = await fetch(a.getAttribute('href'), { credentials: 'same-origin' });
                const buf = new Uint8Array(await resp.clone().arrayBuffer());
                const txt = await resp.text();
                return { st: resp.status, ct: resp.headers.get('content-type'), cd: resp.headers.get('content-disposition'), bom: buf[0] === 0xEF && buf[1] === 0xBB && buf[2] === 0xBF, linhas: txt.trim().split('\n').length, cab: txt.replace(/^\uFEFF/, '').split('\n')[0], h: r.height, w: r.width };
            });
            ok(exp2.st === 200 && /^text\/csv/.test(exp2.ct) && /attachment; filename="relatorio-atendimentos-\d{8}\.csv"/.test(exp2.cd) && exp2.bom && exp2.cab === 'Data/hora;Placa;Cliente;Tipo' && exp2.linhas > 60 && exp2.h >= 44, v + ': Exportar CSV (botao ' + Math.round(exp2.w) + 'x' + Math.round(exp2.h) + ') entrega CSV com BOM e ' + (exp2.linhas - 1) + ' linhas');

            if (CAPTURAR.has(w)) { await page.screenshot({ path: path.join(CAPTURAS, 'relatorio-' + w + '.png'), fullPage: true }); await page.screenshot({ path: path.join(CAPTURAS, 'relatorio-' + w + '-topo.png'), clip: { x: 0, y: 0, width: w, height: Math.min(h, 1100) } }); }
        }

        // ---------- interacoes (desktop e celular) ----------
        for (const [w, h] of [[1366, 768], [360, 740]]) {
            const v = w + 'x' + h + ' interacao';
            await page.setViewport({ width: w, height: h, hasTouch: w < 1000, isMobile: w < 700, deviceScaleFactor: 1 });
            await page.goto(base + '/gestao/atendimentos.php', { waitUntil: 'networkidle0' });
            const clicar = async seletor => { await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click(seletor)]); };

            await clicar('#relatorio-tabela th.col-rel-placa a');
            ok(page.url().includes('ordem=placa') && page.url().includes('dir=asc') && await page.evaluate(() => document.querySelector('th.col-rel-placa').getAttribute('aria-sort') === 'ascending'), v + ': clicar em Placa ordena crescente (aria-sort)');
            await clicar('#relatorio-tabela th.col-rel-placa a');
            ok(page.url().includes('dir=desc') && await page.evaluate(() => document.querySelector('th.col-rel-placa').getAttribute('aria-sort') === 'descending'), v + ': segundo clique inverte (descending)');
            const placas = await page.evaluate(() => Array.from(document.querySelectorAll('#relatorio-tabela td.col-rel-placa')).map(e => e.textContent.trim()).filter(x => x !== 'Não informada'));
            ok(placas.length > 10 && placas.every((p, i) => i === 0 || placas[i - 1] >= p), v + ': linhas realmente em ordem decrescente de placa (' + placas.slice(0, 3).join(',') + '...)');

            await page.goto(base + '/gestao/atendimentos.php', { waitUntil: 'networkidle0' });
            await clicar('#pag-proxima');
            ok(page.url().includes('pagina=2') && (await page.$eval('#relatorio-contador', e => e.textContent)).startsWith('Exibindo 26 a 50 de '), v + ': Proxima vai para a pagina 2 ("Exibindo 26 a 50 de ...")');

            await page.goto(base + '/gestao/atendimentos.php', { waitUntil: 'networkidle0' });
            await page.select('#filtro-tipo', 'recebimento');
            await page.select('#filtro-por-pagina', '50');
            await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('#btn-aplicar-filtros')]);
            const so = await page.evaluate(() => ({ tipos: Array.from(new Set(Array.from(document.querySelectorAll('#relatorio-tabela tbody tr')).map(r => r.dataset.tipo))), n: document.querySelectorAll('#relatorio-tabela tbody tr').length, exp: document.getElementById('resumo-expedicoes-valor').textContent.trim(), tot: document.getElementById('resumo-total-valor').textContent.trim() }));
            ok(so.tipos.join() === 'recebimento' && so.exp === '0' && so.n === Math.min(50, Number(so.tot)), v + ': filtro Recebimento + 50 por pagina (' + so.n + ' linhas de ' + so.tot + ', expedicoes ' + so.exp + ')');

            await page.type('#filtro-placa', 'abc-1d');
            await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('#btn-aplicar-filtros')]);
            ok(await page.evaluate(() => Array.from(document.querySelectorAll('#relatorio-tabela td.col-rel-placa')).map(e => e.textContent.trim()).join() === 'ABC1D23'), v + ': busca de placa "abc-1d" (hifen e minuscula) acha ABC1D23');
            await page.goto(base + '/gestao/atendimentos.php?cliente=acucar', { waitUntil: 'networkidle0' });
            const ac = await page.evaluate(() => ({ n: document.querySelectorAll('#relatorio-tabela tbody tr').length, c: Array.from(document.querySelectorAll('td.col-rel-cliente')).map(e => e.textContent.trim()).slice(0, 3) }));
            ok(ac.n === 1 && ac.c[0].includes('AÇÚCAR UNIÃO'), v + ': busca de cliente "acucar" acha "AÇÚCAR UNIÃO SA" ' + JSON.stringify(ac));
            await page.goto(base + '/gestao/atendimentos.php?placa=%22%3E%3Cb%3E&tipo=x', { waitUntil: 'networkidle0' });
            const err = await page.evaluate(() => ({ p: !!document.getElementById('erro-placa'), t: !!document.getElementById('erro-tipo'), ar: document.getElementById('filtro-placa').getAttribute('aria-invalid') }));
            ok(err.p && err.t && err.ar === 'true', v + ': valor invalido mostra mensagem no campo com aria-invalid');
            await page.goto(base + '/gestao/atendimentos.php?de=&ate=', { waitUntil: 'networkidle0' });
            ok(await page.evaluate(() => Array.from(document.querySelectorAll('#relatorio-tabela td.col-rel-placa')).length > 0 && document.getElementById('filtro-de').value === ''), v + ': periodo vazio = todo o periodo');
            await page.goto(base + '/gestao/atendimentos.php', { waitUntil: 'networkidle0' });
            await clicar('#periodo-7d');
            ok(page.url().includes('de=') && await page.evaluate(() => document.getElementById('periodo-7d').getAttribute('aria-current') === 'true'), v + ': atalho "Ultimos 7 dias" aplica e fica marcado');
            // teclado: foco visivel nos controles e regiao rolavel focalizavel
            await page.goto(base + '/gestao/atendimentos.php', { waitUntil: 'networkidle0' });
            ok(await page.evaluate(() => document.querySelector('.gestao-tabela-wrap--relatorio').getAttribute('tabindex') === '0' && document.querySelector('.gestao-tabela-wrap--relatorio').getAttribute('role') === 'region' && !!document.querySelector('#relatorio-tabela caption')), v + ': regiao da tabela focalizavel, com legenda');
        }

        // ---------- estado vazio ----------
        await comandoServidor(srv, 'esvaziar-ordens', 'ORDENS-ESVAZIADAS');
        await comandoServidor(srv, 'esvaziar', 'ESVAZIADO');
        for (const [w, h] of [[360, 740], [1366, 768]]) {
            const v = w + 'x' + h + ' vazio';
            await page.setViewport({ width: w, height: h, hasTouch: w < 1000, isMobile: w < 700, deviceScaleFactor: 1 });
            const r = await page.goto(base + '/gestao/atendimentos.php', { waitUntil: 'networkidle0' });
            ok(r.status() === 200 && await page.evaluate(() => !!document.getElementById('relatorio-vazio') && !document.getElementById('relatorio-tabela') && !document.getElementById('btn-exportar-csv') && document.getElementById('resumo-total-valor').textContent.trim() === '0'), v + ': estado vazio amigavel (sem tabela, sem Exportar, cartoes 0)');
            const g = await page.evaluate(medirGeral);
            ok(g.scrollW <= g.clientW && g.estouros.length === 0 && g.pequenos.length === 0, v + ': estado vazio sem estouro e com alvos de 44px');
            if (CAPTURAR.has(w)) { await page.screenshot({ path: path.join(CAPTURAS, 'relatorio-vazio-' + w + '.png'), fullPage: true }); }
        }

        ok(erros.length === 0, 'nenhum erro de console/JS/CSP em toda a navegacao' + (erros.length ? ' -> ' + erros.slice(0, 4).join(' | ') : ''));
        console.log('RESULTADO relatorio layout: ' + passou + ' ok, ' + falhou + ' falhas');
    } catch (e) {
        falhou++;
        console.log('ERRO: ' + (e && e.stack || e));
    } finally {
        try { if (browser) { await browser.close(); } } catch (e) { /* ignorado */ }
        await pararServidor(srv);
    }
    process.exit(falhou === 0 ? 0 : 1);
})();
