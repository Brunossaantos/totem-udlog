// Medicao de responsividade da Gestao Totem (celular e tablet). Sobe o mesmo servidor QA descartavel do
// gestao_layout.js (gestao_layout_servidor.php: bancos qa_*, removidos no fim; nunca udlog_totem) e dirige o Chrome
// headless (puppeteer ja instalado em %APPDATA%\npm). Para cada tela e viewport verifica: sem overflow horizontal do
// documento, nenhum elemento visivel estourando a direita, alvos de toque >= 44px de altura, campos com fonte >= 16px.
// Tambem exercita o menu (gaveta) e um dialogo de confirmacao no celular. Capturas em GESTAO_CAPTURAS (padrao: tmp).
//   node tests/manual/gestao_responsivo.js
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
const CAPTURAS = process.env.GESTAO_CAPTURAS || path.join(os.tmpdir(), 'gestao_resp');
const CHROME = process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined);
fs.mkdirSync(CAPTURAS, { recursive: true });

const VIEWPORTS = [[360, 740], [412, 915], [768, 1024], [1024, 768]];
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
        const t = setTimeout(() => rej(new Error('servidor nao ficou pronto')), 90000);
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

function medir() {
    const de = document.documentElement;
    const larg = de.clientWidth;
    const estouros = [];
    const pequenos = [];
    const fontes = [];
    const visivel = el => {
        if (el.closest('.gestao-sr, .gestao-sprite, thead')) { return false; }
        const r = el.getBoundingClientRect();
        if (r.width === 0 || r.height === 0) { return false; }
        const cs = getComputedStyle(el);
        return cs.visibility !== 'hidden' && cs.display !== 'none';
    };
    for (const el of document.querySelectorAll('body *')) {
        if (!visivel(el)) { continue; }
        if (el.closest('.gestao-sidebar') && !document.getElementById('gestao-app').classList.contains('gestao-app--menu-aberto') && getComputedStyle(document.querySelector('.gestao-sidebar')).visibility === 'hidden') { continue; }
        const r = el.getBoundingClientRect();
        if (r.right > larg + 1 || r.left < -1) {
            estouros.push((el.id ? '#' + el.id : el.tagName.toLowerCase() + '.' + String(el.className && el.className.baseVal !== undefined ? el.className.baseVal : el.className).split(' ')[0]) + ' ' + Math.round(r.left) + '..' + Math.round(r.right));
        }
        if (el.matches('a.gestao-botao, button.gestao-botao, .gestao-aba, .gestao-menu__link, select, input:not([type=hidden]):not([type=checkbox])') && r.height < 43.5) {
            pequenos.push((el.id || el.tagName) + ' ' + (el.textContent || '').trim().slice(0, 18) + ' h=' + Math.round(r.height));
        }
        if (el.matches('input:not([type=hidden]):not([type=checkbox]), select, textarea') && parseFloat(getComputedStyle(el).fontSize) < 16) {
            fontes.push((el.id || el.name) + ' ' + getComputedStyle(el).fontSize);
        }
    }
    const semRotulo = [];
    if (larg < 1100) {
        for (const td of document.querySelectorAll('.gestao-tabela tbody tr:not(.gestao-tabela__vazio) td')) {
            if (td.matches('.col-acoes, .col-detalhe') || !visivel(td)) { continue; }
            const c = getComputedStyle(td, '::before').content;
            if (!c || c === 'none' || c === 'normal' || c === '""') { semRotulo.push(td.className); }
        }
    }
    return { scrollW: de.scrollWidth, clientW: larg, estouros: estouros.slice(0, 6), pequenos: pequenos.slice(0, 6), fontes, semRotulo: semRotulo.slice(0, 6) };
}

async function nova(browser, w, h) {
    const page = await browser.newPage();
    await page.setViewport({ width: w, height: h, hasTouch: w < 1000, isMobile: w < 700, deviceScaleFactor: 1 });
    return page;
}

async function checar(page, rotulo, arq) {
    const m = await page.evaluate(medir);
    ok(m.scrollW <= m.clientW, rotulo + ': sem overflow horizontal do documento (scrollWidth ' + m.scrollW + ' <= ' + m.clientW + ')');
    ok(m.estouros.length === 0, rotulo + ': nenhum elemento fora da largura' + (m.estouros.length ? ' -> ' + m.estouros.join(' | ') : ''));
    ok(m.pequenos.length === 0, rotulo + ': alvos de toque >= 44px' + (m.pequenos.length ? ' -> ' + m.pequenos.join(' | ') : ''));
    ok(m.semRotulo.length === 0, rotulo + ': celulas dos cartoes com rotulo' + (m.semRotulo.length ? ' -> ' + m.semRotulo.join(' | ') : ''));
    ok(m.fontes.length === 0, rotulo + ': fonte dos campos >= 16px' + (m.fontes.length ? ' -> ' + m.fontes.join(' | ') : ''));
    if (arq) { await page.screenshot({ path: path.join(CAPTURAS, arq + '.png'), fullPage: true }); }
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

        for (const [w, h] of VIEWPORTS) {
            const v = w + 'x' + h;
            const page = await nova(browser, w, h);
            // login (anonimo)
            const c = await page.createCDPSession(); await c.send('Network.clearBrowserCookies'); await c.detach();
            await page.goto(base + '/gestao/login.php', { waitUntil: 'networkidle0' });
            await checar(page, v + ' login', v + '-login');
            await entrar(page, base, info.senha);

            const rotas = [
                ['painel', '/gestao/'],
                ['totens', '/gestao/totens.php'],
                ['totem-form', '/gestao/totem-form.php'],
                ['clientes', '/gestao/clientes.php'],
                ['cliente-form', '/gestao/cliente-form.php'],
                ['empresas', '/gestao/empresas.php'],
                ['empresa-form', '/gestao/empresa-form.php'],
                ['ordens-ativas', '/gestao/ordens.php'],
                ['ordens-15d', '/gestao/ordens.php?aba=ativas_15d'],
                ['ordens-inativas', '/gestao/ordens.php?aba=inativas'],
                ['ordens-baixas', '/gestao/ordens.php?aba=baixas'],
                ['logs', '/gestao/logs.php'],
                ['usuarios', '/gestao/usuarios.php'],
                ['usuario-form', '/gestao/usuario-form.php'],
                ['conta', '/gestao/conta.php'],
            ];
            for (const [nome, rota] of rotas) {
                const r = await page.goto(base + rota, { waitUntil: 'networkidle0' });
                ok(r && r.status() === 200, v + ' ' + nome + ': HTTP 200 (' + (r && r.status()) + ')');
                await checar(page, v + ' ' + nome, v + '-' + nome);
            }
            // paginas de detalhe, achadas pelos links das listas
            const detalhes = [
                ['ordem', '/gestao/ordens.php', 'a[href*="ordem.php?"]'],
                ['log', '/gestao/logs.php', 'a[href*="log.php?"]'],
                ['cliente-edicao', '/gestao/clientes.php', 'a[href*="cliente-form.php?id="]'],
                ['totem-url', '/gestao/totens.php', '[data-id-totem]'],
                ['usuario-edicao', '/gestao/usuarios.php', 'a[href*="usuario-form.php?id="]'],
            ];
            for (const [nome, lista, seletor] of detalhes) {
                await page.goto(base + lista, { waitUntil: 'networkidle0' });
                let href = null;
                if (nome === 'totem-url') {
                    const id = await page.$eval('[data-id-totem]', e => e.getAttribute('data-id-totem'));
                    href = '/gestao/totem-url.php?id=' + id;
                } else {
                    href = await page.$eval(seletor, a => a.getAttribute('href'));
                }
                const r = await page.goto(base + href, { waitUntil: 'networkidle0' });
                ok(r && r.status() === 200, v + ' ' + nome + ': HTTP 200 (' + (r && r.status()) + ')');
                await checar(page, v + ' ' + nome, v + '-' + nome);
            }

            if (w < 768) {
                // menu em gaveta
                await page.goto(base + '/gestao/totens.php', { waitUntil: 'networkidle0' });
                const sidebarOculta = await page.evaluate(() => getComputedStyle(document.querySelector('.gestao-sidebar')).visibility === 'hidden');
                ok(sidebarOculta, v + ' menu: gaveta fechada por padrao');
                ok(await page.$('#gestao-menu-abrir') !== null, v + ' menu: botao Menu existe');
                await page.tap('#gestao-menu-abrir');
                await espera(400);
                const aberta = await page.evaluate(() => {
                    const s = document.querySelector('.gestao-sidebar').getBoundingClientRect();
                    const links = Array.from(document.querySelectorAll('.gestao-menu__link')).map(a => ({ t: a.textContent.trim(), h: a.getBoundingClientRect().height, v: a.getBoundingClientRect().width > 80 }));
                    return { vis: getComputedStyle(document.querySelector('.gestao-sidebar')).visibility, left: s.left, w: s.width, exp: document.getElementById('gestao-menu-abrir').getAttribute('aria-expanded'), links };
                });
                ok(aberta.vis === 'visible' && aberta.left >= 0 && aberta.w <= w, v + ' menu: abre dentro da tela (' + Math.round(aberta.left) + ', ' + Math.round(aberta.w) + ')');
                ok(aberta.exp === 'true' && aberta.links.length >= 4 && aberta.links.every(l => l.h >= 44 && l.v), v + ' menu: ' + aberta.links.length + ' itens com rotulo e >= 44px');
                await page.screenshot({ path: path.join(CAPTURAS, v + '-menu-aberto.png') });
                ok(await page.evaluate(() => document.activeElement && document.activeElement.classList.contains('gestao-menu__link')), v + ' menu: foco vai para o menu ao abrir');
                await page.keyboard.press('Escape');
                await espera(400);
                ok(await page.evaluate(() => getComputedStyle(document.querySelector('.gestao-sidebar')).visibility === 'hidden'), v + ' menu: Escape fecha');
                ok(await page.evaluate(() => document.activeElement && document.activeElement.id === 'gestao-menu-abrir' && document.activeElement.getAttribute('aria-expanded') === 'false'), v + ' menu: Escape devolve o foco ao botao e aria-expanded=false');
                await page.focus('#gestao-menu-abrir'); await page.keyboard.press('Enter'); await espera(300);
                ok(await page.evaluate(() => getComputedStyle(document.querySelector('.gestao-sidebar')).visibility === 'visible'), v + ' menu: Enter no botao abre (teclado)');
                await page.tap('#gestao-menu-fechar'); await espera(400);
                ok(await page.evaluate(() => getComputedStyle(document.querySelector('.gestao-sidebar')).visibility === 'hidden'), v + ' menu: botao Fechar menu fecha');
                await page.tap('#gestao-menu-abrir');
                await espera(300);
                await page.tap('#gestao-menu-fundo').catch(() => { });
                await espera(400);
                ok(await page.evaluate(() => getComputedStyle(document.querySelector('.gestao-sidebar')).visibility === 'hidden'), v + ' menu: toque no fundo fecha');
                await page.tap('#gestao-menu-abrir');
                await espera(300);
                const alvo = await page.$('.gestao-menu__item:not(.gestao-menu__item--atual) .gestao-menu__link');
                const dest = await page.evaluate(a => a.getAttribute('href'), alvo);
                await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), alvo.tap()]);
                ok(page.url().includes(dest.replace(/^\/gestao\/?/, '')) || page.url().includes(dest), v + ' menu: item navega (' + dest + ')');

                // dialogo de confirmacao
                await page.goto(base + '/gestao/usuarios.php', { waitUntil: 'networkidle0' });
                const btn = await page.$('button[data-confirmar-destrutivo="1"]');
                await btn.evaluate(b => b.scrollIntoView({ block: 'center' }));
                await btn.tap();
                await espera(300);
                const d = await page.evaluate(() => { const e = document.querySelector('dialog[open]'); if (!e) { return null; } const r = e.getBoundingClientRect(); return { l: r.left, r: r.right, t: r.top, b: r.bottom, vh: innerHeight, vw: innerWidth }; });
                ok(d && d.l >= 0 && d.r <= d.vw && d.t >= 0 && d.b <= d.vh, v + ' dialogo: dentro da tela ' + JSON.stringify(d));
                await page.screenshot({ path: path.join(CAPTURAS, v + '-dialogo.png') });
                await page.keyboard.press('Escape');
            }
            await page.close();
        }
        console.log('RESULTADO responsivo: ' + passou + ' ok, ' + falhou + ' falhas');
    } catch (e) {
        falhou++;
        console.log('ERRO: ' + (e && e.stack || e));
    } finally {
        try { if (browser) { await browser.close(); } } catch (e) { /* ignorado */ }
        await pararServidor(srv);
    }
    process.exit(falhou === 0 ? 0 : 1);
})();
