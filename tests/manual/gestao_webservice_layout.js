// Layout e modal da tela Web Service da Gestao Totem (/gestao/webservice.php), 360 a 1920 px.
// Sobe o mesmo servidor QA descartavel do gestao_layout.js (gestao_layout_servidor.php: bancos qa_*, removidos no fim;
// nunca udlog_totem) com chamadas Talent/SIC semeadas (mensagens com dados pessoais FAKES) e dirige o Chrome headless.
// Para cada largura: sem rolagem horizontal da pagina, nada fora da tela, alvos >= 44px, campos >= 16px, tabela de colunas
// no desktop e cartoes com rotulo abaixo de 1100 px, status por texto+icone, so cores da paleta, aviso permanente, sem
// dado pessoal na LISTA. Modal: abre ao clicar em Visualizar, mostra os dois JSON, ESC/fechar/clique fora fecham, foco volta
// ao link, texto hostil nao executa, rolagem interna, cabe na tela; fallback sem JS abre a pagina de detalhe.
// Capturas em GESTAO_CAPTURAS.   node tests/manual/gestao_webservice_layout.js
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
const CAPTURAS = process.env.GESTAO_CAPTURAS || path.join(os.tmpdir(), 'gestao_webservice');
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

function medirGeral() {
    const de = document.documentElement;
    const larg = de.clientWidth;
    const estouros = [], pequenos = [], fontes = [];
    const visivel = el => {
        if (el.closest('.gestao-sr, .gestao-sprite, dialog:not([open])')) { return false; }
        const cs = getComputedStyle(el);
        const r = el.getBoundingClientRect();
        return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none';
    };
    const menuOculto = getComputedStyle(document.querySelector('.gestao-sidebar')).visibility === 'hidden';
    for (const el of document.querySelectorAll('body *')) {
        if (!visivel(el) || el.closest('thead.gestao-sr')) { continue; }
        if (menuOculto && el.closest('.gestao-sidebar')) { continue; }
        const r = el.getBoundingClientRect();
        const wrapRola = el.closest('.gestao-tabela-wrap--webservice');
        if ((r.right > larg + 1 || r.left < -1) && !(wrapRola && wrapRola.scrollWidth > wrapRola.clientWidth + 1 && wrapRola.getBoundingClientRect().right <= larg + 1)) {
            estouros.push((el.id ? '#' + el.id : el.tagName.toLowerCase() + '.' + String(el.className && el.className.baseVal !== undefined ? el.className.baseVal : el.className).split(' ')[0]) + ' ' + Math.round(r.left) + '..' + Math.round(r.right));
        }
        if (el.matches('a.gestao-botao, button.gestao-botao, .gestao-menu__link, select, input:not([type=hidden])') && r.height < 43.5) {
            pequenos.push((el.id || el.tagName) + ' h=' + Math.round(r.height));
        }
        if (el.matches('input:not([type=hidden]), select') && parseFloat(getComputedStyle(el).fontSize) < 16) { fontes.push(el.id + ' ' + getComputedStyle(el).fontSize); }
    }
    return { scrollW: de.scrollWidth, clientW: larg, estouros: estouros.slice(0, 6), pequenos: pequenos.slice(0, 6), fontes };
}

function medirTabela() {
    const wrap = document.querySelector('.gestao-tabela-wrap--webservice');
    const tabela = document.getElementById('webservice-tabela');
    const larg = document.documentElement.clientWidth;
    const linhas = Array.from(tabela.querySelectorAll('tbody tr'));
    const cartao = getComputedStyle(linhas[0]).display === 'grid';
    const rotulos = [];
    const cortados = [];
    for (const tr of linhas) {
        for (const td of tr.querySelectorAll('td')) {
            if (cartao) { rotulos.push(getComputedStyle(td, '::before').content.replace(/"/g, '')); }
            const r = td.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) { cortados.push('td sem area ' + td.className); }
            if (td.scrollWidth > td.clientWidth + 1) { cortados.push('td ' + td.className + ' ' + td.scrollWidth + '>' + td.clientWidth); }
            for (const f of td.querySelectorAll('.gestao-selo, .gestao-ws-status, time, code')) {
                if (f.scrollWidth > f.clientWidth + 1 && getComputedStyle(f).display !== 'inline') { cortados.push(f.className + ' ' + f.scrollWidth + '>' + f.clientWidth); }
            }
        }
        const r = tr.getBoundingClientRect();
        if ((r.right > larg + 1 || r.left < -1) && !(wrap.scrollWidth > wrap.clientWidth + 1 && wrap.getBoundingClientRect().right <= larg + 1)) { cortados.push('linha fora da tela'); }
    }
    const ths = Array.from(tabela.querySelectorAll('thead th a')).map(a => ({ t: a.textContent.trim(), h: a.getBoundingClientRect().height, v: getComputedStyle(a).display !== 'none' }));
    return { cartao, n: linhas.length, wrapRolagem: wrap.scrollWidth - wrap.clientWidth, rotulos: Array.from(new Set(rotulos)), cortados: cortados.slice(0, 6), ordenar: ths, theadVisivel: getComputedStyle(tabela.querySelector('thead')).position !== 'absolute' };
}

function coresForaDaPaleta() {
    const permitidas = new Set(['rgb(1, 121, 173)', 'rgb(58, 58, 58)', 'rgb(135, 135, 137)', 'rgb(155, 160, 165)', 'rgb(176, 176, 177)', 'rgb(255, 255, 255)', 'rgba(0, 0, 0, 0)', 'rgba(1, 121, 173, 0.05)', 'rgba(1, 121, 173, 0.1)']);
    const fora = new Set();
    for (const el of document.querySelectorAll('#webservice-painel, #webservice-painel *')) {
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

async function entrar(page, senha) {
    await page.type('#login', 'ana.admin');
    await page.type('#senha', senha);
    await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('#btn-entrar')]);
}

// o modal cabe na janela e o conteudo rola por dentro (corpo ou o proprio bloco JSON, que tem altura maxima)
function medirModal() {
    const d = document.getElementById('gestao-chamada');
    const r = d.getBoundingClientRect();
    const corpo = document.getElementById('gestao-chamada-corpo');
    const pres = Array.from(d.querySelectorAll('pre.gestao-json')).map(p => ({ id: p.id, ov: getComputedStyle(p).overflowX, wrap: getComputedStyle(p).whiteSpace, w: p.getBoundingClientRect().width }));
    return {
        aberto: d.open, l: Math.round(r.left), r: Math.round(r.right), t: Math.round(r.top), b: Math.round(r.bottom),
        vw: window.innerWidth, vh: window.innerHeight,
        corpoRola: corpo.scrollHeight > corpo.clientHeight, preRola: Array.from(d.querySelectorAll('pre.gestao-json')).some(p => p.scrollHeight > p.clientHeight + 1), corpoOverflow: getComputedStyle(corpo).overflowY,
        scrollX: d.scrollWidth - d.clientWidth, pres,
        titulo: d.querySelector('#gestao-chamada-titulo').textContent,
        fechar: Math.round(document.getElementById('gestao-chamada-fechar').getBoundingClientRect().height),
        fecharTopo: Math.round(document.getElementById('gestao-chamada-fechar-topo').getBoundingClientRect().height),
        foco: document.activeElement && document.activeElement.id,
        labels: Array.from(d.querySelectorAll('dt')).map(e => e.textContent.trim()),
        subs: Array.from(d.querySelectorAll('h3')).map(e => e.textContent.trim()),
    };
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
        await entrar(page, info.senha);

        for (const [w, h] of VIEWPORTS) {
            const v = w + 'x' + h;
            await page.setViewport({ width: w, height: h, hasTouch: w < 1000, isMobile: w < 700, deviceScaleFactor: 1 });
            const r = await page.goto(base + '/gestao/webservice.php', { waitUntil: 'networkidle0' });
            ok(r && r.status() === 200, v + ': HTTP 200 (' + (r && r.status()) + ')');
            const g = await page.evaluate(medirGeral);
            ok(g.scrollW <= g.clientW, v + ': sem rolagem horizontal da pagina (scrollWidth ' + g.scrollW + ' <= ' + g.clientW + ')');
            ok(g.estouros.length === 0, v + ': nenhum elemento fora da largura' + (g.estouros.length ? ' -> ' + g.estouros.join(' | ') : ''));
            ok(g.pequenos.length === 0, v + ': alvos de toque >= 44px' + (g.pequenos.length ? ' -> ' + g.pequenos.join(' | ') : ''));
            ok(g.fontes.length === 0, v + ': fonte dos campos >= 16px' + (g.fontes.length ? ' -> ' + g.fontes.join(' | ') : ''));

            const t = await page.evaluate(medirTabela);
            ok(t.n === 25, v + ': 25 linhas na 1a pagina (' + t.n + ')');
            ok(t.cortados.length === 0, v + ': nenhum texto cortado nas celulas' + (t.cortados.length ? ' -> ' + t.cortados.join(' | ') : ''));
            if (w >= 1100) {
                ok(!t.cartao, v + ': desktop = tabela de colunas');
                if (w >= 1366) { ok(t.wrapRolagem <= 0, v + ': tabela cabe sem rolagem interna (sobra ' + t.wrapRolagem + ')'); } else { console.log('info ' + v + ': rolagem interna da regiao da tabela = ' + t.wrapRolagem + ' px (permitida; a pagina nao rola)'); }
            } else {
                ok(t.cartao, v + ': celular/tablet = cartoes');
                ok(t.rotulos.filter(x => x !== 'none').sort().join(',') === ['CNPJ acesso', 'Fim', 'Início', 'Endpoint', 'Item', 'Nr. docto integração', 'Status', 'Web Service'].sort().join(','), v + ': todo valor do cartao tem rotulo; o botao Visualizar dispensa (' + t.rotulos.join(',') + ')');
                ok(t.theadVisivel && t.ordenar.length === 5 && t.ordenar.every(o => o.v && o.h >= 44), v + ': links de ordenacao visiveis e com 44px (' + t.ordenar.length + ')');
            }
            const st = await page.evaluate(() => Array.from(document.querySelectorAll('.gestao-ws-status')).map(e => ({ c: e.className, t: e.textContent.trim(), svg: !!e.querySelector('svg'), bg: getComputedStyle(e).backgroundColor, bs: getComputedStyle(e).borderTopStyle })));
            const sSuc = st.find(x => x.c.includes('--sucesso')), sErr = st.find(x => x.c.includes('--erro')), sInd = st.find(x => x.c.includes('--indeterminado'));
            ok(sSuc && sErr && sInd && sSuc.svg && sErr.svg && sInd.svg && /^Sucesso/.test(sSuc.t) && /^Erro/.test(sErr.t) && /^Indeterminado/.test(sInd.t), v + ': 3 estados com texto + icone');
            ok(sSuc && sErr && sInd && new Set([sSuc.bg + sSuc.bs, sErr.bg + sErr.bs, sInd.bg + sInd.bs]).size === 3, v + ': os 3 estados se distinguem por forma/preenchimento, nao so por cor');
            const nota = await page.evaluate(() => { const e = document.getElementById('webservice-nota'); const r = e.getBoundingClientRect(); return { vis: r.height > 0, t: e.textContent }; });
            ok(nota.vis && /inclusive dados pessoais/.test(nota.t) && /não são apagados/.test(nota.t), v + ': aviso permanente visivel (dados pessoais, so admin, sem exclusao)');
            const fora = await page.evaluate(coresForaDaPaleta);
            ok(fora.length === 0, v + ': so cores da paleta UDLOG' + (fora.length ? ' -> ' + fora.join(' | ') : ''));
            const texto = await page.evaluate(() => document.body.innerText);
            ok(!/11144477735|12345678901|52998224725|MOTORISTA TESTE|SENHA-QA|nrRegAcesso/.test(texto), v + ': nenhum dado pessoal/mensagem na LISTA');
            ok(!(await page.evaluate(() => window.__xss !== undefined)), v + ': texto hostil nao executou');
            ok(await page.evaluate(() => /^Mostrando de 1 até 25 de \d+ registros\.$/.test(document.getElementById('webservice-contador').textContent.trim())), v + ': contador "Mostrando de 1 até 25 de N registros."');
            if (CAPTURAR.has(w)) { await page.screenshot({ path: path.join(CAPTURAS, 'webservice-' + w + '.png'), fullPage: true }); await page.screenshot({ path: path.join(CAPTURAS, 'webservice-' + w + '-topo.png'), clip: { x: 0, y: 0, width: w, height: Math.min(h, 1100) } }); }
        }

        // ---------- modal ----------
        for (const [w, h] of [[1366, 768], [360, 740]]) {
            const v = w + 'x' + h + ' modal';
            await page.setViewport({ width: w, height: h, hasTouch: w < 1000, isMobile: w < 700, deviceScaleFactor: 1 });
            await page.goto(base + '/gestao/webservice.php?docto=OC-2026-0001&servico=talent', { waitUntil: 'networkidle0' });
            const alvo = 'a[data-chamada-id]';
            const idLink = await page.$eval(alvo, a => a.getAttribute('data-chamada-id'));
            await page.click(alvo);
            await page.waitForSelector('#chamada-enviada', { timeout: 8000 });
            const m = await page.evaluate(medirModal);
            ok(m.aberto && page.url().indexOf('webservice-chamada') < 0, v + ': abre o modal SEM navegar');
            ok(m.titulo === 'Mensagens da chamada' && m.foco === 'gestao-chamada-fechar', v + ': titulo "Mensagens da chamada" e foco inicial no botao Fechar (' + m.foco + ')');
            ok(['Serviço', 'Início', 'Fim', 'Situação', 'CNPJ de acesso', 'Nr. docto integração', 'Item', 'Atendimento'].join() === m.labels.join() && m.subs.join() === 'Mensagem enviada,Mensagem retornada', v + ': campos Servico/Inicio/Fim/Situacao/CNPJ/docto/Item e blocos Enviada/Retornada (' + m.labels.join('|') + ')');
            ok(m.l >= 0 && m.r <= m.vw && m.t >= 0 && m.b <= m.vh, v + ': modal cabe na janela (' + m.l + ',' + m.t + ' ' + m.r + ',' + m.b + ' em ' + m.vw + 'x' + m.vh + ')');
            ok(m.scrollX <= 0 && m.pres.every(p => p.w <= m.vw), v + ': sem rolagem horizontal no modal');
            ok(m.fechar >= 44 && m.fecharTopo >= 44, v + ': botoes de fechar com 44px (' + m.fecharTopo + '/' + m.fechar + ')');
            const conteudo = await page.evaluate(() => ({ env: document.getElementById('chamada-enviada').textContent, ret: document.getElementById('chamada-retornada').textContent, ctx: document.getElementById('chamada-contexto').textContent }));
            ok(/"cpf": "11144477735"/.test(conteudo.env) && /"nrCNH": "12345678901"/.test(conteudo.env) && /"tamanhoKb": 148\.7/.test(conteudo.env) && !/valueBase64/.test(conteudo.env) && conteudo.env.split('\n').length > 10, v + ': JSON enviado formatado, completo (CPF/CNH sem mascara) e anexos so com nome+KB');
            ok(/"nrRegAcesso": "SENHA-QA-77"/.test(conteudo.ret) && /8,0 s|8 s/.test(conteudo.ctx) && /HTTP 200/.test(conteudo.ctx), v + ': JSON retornado com nrRegAcesso e duracao no contexto (' + conteudo.ctx.replace(/\s+/g, ' ').slice(0, 140) + ')');
            if (w === 1366 || w === 360) { await page.screenshot({ path: path.join(CAPTURAS, 'webservice-modal-' + w + '.png') }); }
            await page.keyboard.press('Escape');
            await espera(150);
            const aposEsc = await page.evaluate(() => ({ aberto: document.getElementById('gestao-chamada').open, foco: document.activeElement && document.activeElement.getAttribute('data-chamada-id') }));
            ok(!aposEsc.aberto && aposEsc.foco === idLink, v + ': ESC fecha e devolve o foco ao link Visualizar (' + aposEsc.foco + ')');
            await page.click(alvo);
            await page.waitForSelector('#chamada-enviada', { timeout: 8000 });
            await page.click('#gestao-chamada-fechar');
            await espera(100);
            ok(!(await page.evaluate(() => document.getElementById('gestao-chamada').open)), v + ': botao Fechar fecha');
            await page.click(alvo);
            await page.waitForSelector('#chamada-enviada', { timeout: 8000 });
            await page.click('#gestao-chamada-fechar-topo');
            await espera(100);
            ok(!(await page.evaluate(() => document.getElementById('gestao-chamada').open)), v + ': X do cabecalho fecha');
            // clique no fundo (backdrop) fecha
            await page.click(alvo);
            await page.waitForSelector('#chamada-enviada', { timeout: 8000 });
            await page.mouse.click(2, 2);
            await espera(150);
            ok(!(await page.evaluate(() => document.getElementById('gestao-chamada').open)), v + ': clique fora (fundo) fecha');
            // foco preso no modal (Tab nao sai)
            await page.click(alvo);
            await page.waitForSelector('#chamada-enviada', { timeout: 8000 });
            for (let i = 0; i < 6; i++) { await page.keyboard.press('Tab'); }
            ok(await page.evaluate(() => document.getElementById('gestao-chamada').contains(document.activeElement) || document.activeElement === document.body), v + ': Tab nao alcanca nada fora do modal (o resto da pagina fica inerte)');
            await page.keyboard.press('Escape');
            await espera(100);
        }

        // modal com mensagens longas e hostis
        await page.setViewport({ width: 1366, height: 768 });
        await page.goto(base + '/gestao/webservice.php?por_pagina=100&de=&ate=', { waitUntil: 'networkidle0' });
        const idLongo = await page.evaluate(() => { const l = Array.from(document.querySelectorAll('tbody tr')).find(tr => /LONG-/.test(tr.textContent)); return l && l.getAttribute('data-id'); });
        await page.click('a[data-chamada-id="' + idLongo + '"]');
        await page.waitForSelector('#chamada-enviada', { timeout: 8000 });
        const mm = await page.evaluate(medirModal);
        ok((mm.corpoRola || mm.preRola) && mm.corpoOverflow === 'auto' && mm.b <= mm.vh && mm.scrollX <= 0, 'modal com JSON grande: corpo rola por dentro, modal continua na janela ' + JSON.stringify({ rola: mm.corpoRola, preRola: mm.preRola, ov: mm.corpoOverflow, b: mm.b, vh: mm.vh, sx: mm.scrollX, pres: mm.pres }));
        await page.screenshot({ path: path.join(CAPTURAS, 'webservice-modal-longo-1366.png') });
        await page.keyboard.press('Escape');
        await espera(100);
        const idHostil = await page.evaluate(() => { const l = Array.from(document.querySelectorAll('tbody tr')).find(tr => tr.getAttribute('data-status') === 'erro' && /onerror/.test(tr.textContent)); return l && l.getAttribute('data-id'); });
        ok(!!idHostil, 'linha hostil aparece escapada na lista (texto visivel, sem executar)');
        await page.click('a[data-chamada-id="' + idHostil + '"]');
        await page.waitForSelector('#chamada-enviada', { timeout: 8000 });
        const hostil = await page.evaluate(() => ({ env: document.getElementById('chamada-enviada').textContent, ret: document.getElementById('chamada-retornada').textContent, xss: window.__xss, imgs: document.querySelectorAll('#gestao-chamada img, #gestao-chamada script').length }));
        ok(/<img src=x onerror=window\.__xss=74>/.test(hostil.env) && /<script>window\.__xss=73<\/script>/.test(hostil.ret) && hostil.xss === undefined && hostil.imgs === 0, 'modal com JSON hostil: aparece como TEXTO, nenhum img/script criado, nada executou');
        await page.keyboard.press('Escape');
        await espera(100);
        // indeterminado: sem resposta
        const idInd = await page.evaluate(() => { const l = Array.from(document.querySelectorAll('tbody tr')).find(tr => tr.getAttribute('data-status') === 'indeterminado'); return l && l.getAttribute('data-id'); });
        await page.click('a[data-chamada-id="' + idInd + '"]');
        await page.waitForSelector('#chamada-enviada', { timeout: 8000 });
        ok(await page.evaluate(() => !!document.getElementById('chamada-retornada-vazia') && !document.getElementById('chamada-retornada') && /Sem resposta/.test(document.getElementById('chamada-retornada-vazia').textContent)), 'modal de chamada indeterminada: "Sem resposta" e sem bloco retornado');
        await page.keyboard.press('Escape');
        await espera(100);
        // erro do servidor no modal (id inexistente via fetch direto no link alterado)
        await page.evaluate(() => { const a = document.querySelector('a[data-chamada-id]'); a.setAttribute('href', '/gestao/webservice-chamada.php?id=99999999'); });
        const antes404 = erros.length;
        await page.click('a[data-chamada-id]');
        await page.waitForSelector('#chamada-modal-erro', { timeout: 8000 });
        ok(await page.evaluate(() => /não encontrada/i.test(document.getElementById('chamada-modal-erro').textContent) && !!document.querySelector('#gestao-chamada a.gestao-link')), 'modal com id inexistente: mensagem amigavel + link para abrir em pagina');
        for (let i = erros.length - 1; i >= antes404; i--) { if (/status of 404/.test(erros[i])) { erros.splice(i, 1); } } // o 404 e provocado de proposito neste passo
        await page.keyboard.press('Escape');
        await espera(100);

        // ---------- interacoes de lista ----------
        for (const [w, h] of [[1366, 768], [360, 740]]) {
            const v = w + 'x' + h + ' interacao';
            await page.setViewport({ width: w, height: h, hasTouch: w < 1000, isMobile: w < 700, deviceScaleFactor: 1 });
            await page.goto(base + '/gestao/webservice.php', { waitUntil: 'networkidle0' });
            const clicar = async seletor => { await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click(seletor)]); };
            await clicar('#webservice-tabela th.col-ws-servico a');
            ok(page.url().includes('ordem=servico') && await page.evaluate(() => document.querySelector('th.col-ws-servico').getAttribute('aria-sort') !== 'none'), v + ': clicar em Web Service ordena (aria-sort)');
            await page.goto(base + '/gestao/webservice.php', { waitUntil: 'networkidle0' });
            await clicar('#pag-proxima');
            ok(page.url().includes('pagina=2') && (await page.$eval('#webservice-contador', e => e.textContent)).startsWith('Mostrando de 26 até 50 de '), v + ': Proxima vai para a pagina 2 ("Mostrando de 26 até 50 de ...")');
            await page.goto(base + '/gestao/webservice.php', { waitUntil: 'networkidle0' });
            await page.select('#filtro-servico', 'sic');
            await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('#btn-aplicar-filtros')]);
            ok(await page.evaluate(() => Array.from(document.querySelectorAll('#webservice-tabela tbody tr')).every(r => r.dataset.servico === 'sic') && document.querySelectorAll('#webservice-tabela tbody tr').length > 5), v + ': filtro Web Service = SIC mostra so SIC');
            await page.goto(base + '/gestao/webservice.php?docto=NF-889900&status=erro', { waitUntil: 'networkidle0' });
            ok(await page.evaluate(() => document.querySelectorAll('#webservice-tabela tbody tr').length === 1), v + ': busca por docto + status acha 1 linha');
            await page.goto(base + '/gestao/webservice.php?docto=%22%3E%3Cb%3E&atendimento=x', { waitUntil: 'networkidle0' });
            ok(await page.evaluate(() => !!document.getElementById('erro-atendimento') && document.getElementById('filtro-atendimento').getAttribute('aria-invalid') === 'true'), v + ': valor invalido mostra mensagem no campo com aria-invalid');
            await page.goto(base + '/gestao/webservice.php', { waitUntil: 'networkidle0' });
            await clicar('#periodo-7d');
            ok(page.url().includes('de=') && await page.evaluate(() => document.getElementById('periodo-7d').getAttribute('aria-current') === 'true'), v + ': atalho "Ultimos 7 dias" aplica e fica marcado');
        }

        // ---------- fallback sem JS ----------
        const semJs = await browser.newPage();
        await semJs.setJavaScriptEnabled(false);
        await semJs.setViewport({ width: 1366, height: 768 });
        await semJs.setCookie(...(await page.cookies()));
        await semJs.goto(base + '/gestao/webservice.php?docto=OC-2026-0001&servico=talent', { waitUntil: 'networkidle0' });
        await Promise.all([semJs.waitForNavigation({ waitUntil: 'networkidle0' }), semJs.click('a[data-chamada-id]')]);
        const fb = await semJs.evaluate(() => ({ u: location.pathname, env: !!document.getElementById('chamada-enviada'), ret: !!document.getElementById('chamada-retornada'), voltar: !!document.getElementById('chamada-voltar'), t: (document.getElementById('chamada-enviada') || {}).textContent || '' }));
        ok(fb.u === '/gestao/webservice-chamada.php' && fb.env && fb.ret && fb.voltar && /"cpf": "11144477735"/.test(fb.t), 'sem JavaScript: Visualizar abre a pagina de detalhe com os dois JSON e o link Voltar');
        await semJs.screenshot({ path: path.join(CAPTURAS, 'webservice-detalhe-sem-js-1366.png'), fullPage: true });
        await semJs.setViewport({ width: 360, height: 740, isMobile: true, hasTouch: true });
        const g360 = await semJs.evaluate(() => ({ sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth }));
        ok(g360.sw <= g360.cw, 'detalhe sem JS em 360 px: sem rolagem horizontal (' + g360.sw + ' <= ' + g360.cw + ')');
        await semJs.screenshot({ path: path.join(CAPTURAS, 'webservice-detalhe-sem-js-360.png'), fullPage: true });
        await semJs.close();

        // ---------- estado vazio ----------
        await comandoServidor(srv, 'esvaziar-webservice', 'WEBSERVICE-ESVAZIADO');
        for (const [w, h] of [[360, 740], [1366, 768]]) {
            const v = w + 'x' + h + ' vazio';
            await page.setViewport({ width: w, height: h, hasTouch: w < 1000, isMobile: w < 700, deviceScaleFactor: 1 });
            const r = await page.goto(base + '/gestao/webservice.php', { waitUntil: 'networkidle0' });
            ok(r.status() === 200 && await page.evaluate(() => !!document.getElementById('webservice-vazio') && !document.getElementById('webservice-tabela') && document.getElementById('webservice-contador').textContent.trim() === 'Nenhum registro.'), v + ': estado vazio amigavel (sem tabela, "Nenhum registro.")');
            const g = await page.evaluate(medirGeral);
            ok(g.scrollW <= g.clientW && g.estouros.length === 0 && g.pequenos.length === 0, v + ': estado vazio sem estouro e com alvos de 44px');
            if (CAPTURAR.has(w)) { await page.screenshot({ path: path.join(CAPTURAS, 'webservice-vazio-' + w + '.png'), fullPage: true }); }
        }

        ok(erros.length === 0, 'nenhum erro de console/JS/CSP em toda a navegacao' + (erros.length ? ' -> ' + erros.slice(0, 4).join(' | ') : ''));
        console.log('RESULTADO webservice layout: ' + passou + ' ok, ' + falhou + ' falhas');
    } catch (e) {
        falhou++;
        console.log('ERRO: ' + (e && e.stack || e));
    } finally {
        try { if (browser) { await browser.close(); } } catch (e) { /* ignorado */ }
        await pararServidor(srv);
    }
    process.exit(falhou === 0 ? 0 : 1);
})();
