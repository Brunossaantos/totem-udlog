const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) { puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer')); }
const RAIZ = path.join(__dirname, '..', '..');
const A = path.join(RAIZ, 'public', 'totem', 'assets');
const CHROME = process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined);
const INDEX = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"></head><body data-totem-token="TESTE" data-totem-nome="qa"><div id="app"></div><script type="application/json" id="lgpd-termo-dados">{"versao":"t","hash":"t","texto":"t"}</script><script type="application/json" id="assets-versoes">{}</script><script src="/assets/app.js"></script><script src="/assets/impressao.js"></script></body></html>`;

let resp = { status: 200, corpo: { sucesso: true, dados: {} } };
const chamadas = [];
const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    if (u.pathname === '/') { res.setHeader('Content-Type', 'text/html; charset=utf-8'); return res.end(INDEX); }
    if (u.pathname === '/assets/app.js') { res.setHeader('Content-Type', 'text/javascript'); return res.end(fs.readFileSync(A + '/app.js')); }
    if (u.pathname === '/assets/impressao.js') { res.setHeader('Content-Type', 'text/javascript'); return res.end(fs.readFileSync(A + '/impressao.js')); }
    if (u.pathname === '/assets/app.css') { res.setHeader('Content-Type', 'text/css'); return res.end(fs.readFileSync(A + '/app.css')); }
    if (u.pathname === '/api/atendimento.php') {
        req.on('data', () => {});
        req.on('end', () => {
            chamadas.push(u.searchParams.get('acao'));
            res.statusCode = resp.status;
            res.setHeader('Content-Type', 'application/json');
            res.end(JSON.stringify(resp.corpo));
        });
        return;
    }
    res.statusCode = 404; res.end('x');
});

let passou = 0, falhou = 0;
const ok = (c, t) => { if (c) passou++; else { falhou++; console.log('FALHA: ' + t); } };
const GEN = 'Não foi possível concluir o check-in agora. Chame o atendente.';
const MSGS = [
    'Selecione o tipo do veiculo antes de concluir',
    'Selecione o tipo do veiculo e da carreta antes de concluir',
    'Selecione o tipo da carreta antes de concluir',
];

(async () => {
    await new Promise((r) => srv.listen(0, r));
    const b = await puppeteer.launch({ headless: 'new', executablePath: CHROME, args: ['--no-sandbox'] });
    const pg = await b.newPage();
    await pg.setViewport({ width: 768, height: 1366 });
    const erros = [];
    pg.on('pageerror', (e) => erros.push(String(e)));
    await pg.goto(`http://127.0.0.1:${srv.address().port}/`);
    await pg.waitForSelector('#tela');

    async function rodar(tipo, r) {
        resp = r;
        chamadas.length = 0;
        return pg.evaluate(async (tipo) => {
            iniciarApp();
            const k = tipo === 'expedicao' ? 'exp' : 'rec';
            Object.assign(state, { idAtendimento: 7, tipo, tela: k + '_impressao', dados: {}, ajudanteCorrecao: false });
            document.getElementById('tela').innerHTML = telaImpressao();
            imprResetarEtiquetas();
            console.error = () => {};
            await processarImpressao();
            const el = document.getElementById('imprConteudo');
            const v = document.getElementById('imprMensagemValidacao');
            const bs = [...el.querySelectorAll('button')];
            return {
                tela: imprState.tela, texto: el.textContent, html: el.innerHTML,
                validacao: v ? v.textContent : null,
                temB: !!el.querySelector('b'),
                botoes: bs.map((x) => ({ t: x.textContent.trim(), h: Math.round(x.getBoundingClientRect().height), fundo: getComputedStyle(x).backgroundColor })),
            };
        }, tipo);
    }
    const erroApi = (status, erro, extra) => ({ status, corpo: Object.assign({ sucesso: false, erro }, extra || {}) });

    for (const tipo of ['expedicao', 'recebimento']) {
        for (const m of MSGS) {
            const x = await rodar(tipo, erroApi(422, m));
            ok(x.tela === 'erro_finalizar', `${tipo} 422 "${m}": tela erro_finalizar`);
            ok(x.validacao === m, `${tipo} 422 "${m}": mensagem exibida`);
            ok(!x.texto.includes('Chame o atendente.') && x.texto.includes('Procure o atendente na Portaria.'), `${tipo} 422: orientacao Portaria, sem texto generico`);
            ok(x.botoes.length === 2 && x.botoes.every((y) => y.h >= 72), `${tipo} 422: 2 botoes com alvo >= 72px (${x.botoes.map((y) => y.h)})`);
            ok(x.botoes.some((y) => y.t === 'Tentar novamente') && x.botoes.some((y) => y.t === 'Novo atendimento'), `${tipo} 422: botoes atuais`);
            ok(x.botoes.every((y) => y.fundo !== 'rgba(0, 0, 0, 0)' && y.fundo !== 'transparent'), `${tipo} 422: botoes com cor solida`);
            ok(chamadas.join(',') === 'finalizar', `${tipo} 422: so chamou finalizar`);
        }
        const xs = await rodar(tipo, erroApi(422, '<b>negrito</b> & <img src=x onerror=1>'));
        ok(xs.validacao === '<b>negrito</b> & <img src=x onerror=1>' && !xs.temB && !xs.html.includes('<img'), `${tipo}: mensagem escapada (textContent, sem HTML)`);
        const longa = await rodar(tipo, erroApi(422, 'x'.repeat(500)));
        ok(longa.validacao.length === 300, `${tipo}: mensagem limitada a 300`);
        const vazia = await rodar(tipo, erroApi(422, '   '));
        ok(vazia.tela === 'erro_finalizar' && vazia.validacao === null && vazia.texto.includes(GEN), `${tipo}: 422 com mensagem vazia mantem generico`);
        const semMsg = await rodar(tipo, { status: 422, corpo: { sucesso: false } });
        ok(semMsg.validacao === null && semMsg.texto.includes(GEN), `${tipo}: 422 sem campo erro mantem generico`);

        for (const [st, nome] of [[400, '400'], [500, '500'], [202, '202']]) {
            const r = st === 202 ? { status: 202, corpo: { sucesso: false, erro: 'Mensagem do backend 202', codigo: 'ERRO_REPROCESSAVEL' } } : erroApi(st, 'Mensagem do backend ' + st);
            const x = await rodar(tipo, r);
            ok(x.tela === 'erro_finalizar' && x.validacao === null && x.texto.includes(GEN) && !x.texto.includes('Mensagem do backend'), `${tipo} ${nome}: texto generico mantido`);
        }
        const mapi = await rodar(tipo, erroApi(422, 'Mensagem fixa', { dados: { mensagem_api: 'Motivo Talent X' } }));
        ok(mapi.validacao === null && mapi.texto.includes('Motivo Talent X') && mapi.texto.includes('Motivo informado pelo sistema:'), `${tipo}: 422 com mensagem_api da Talent mantem bloco do motivo`);

        const sr = await rodar(tipo, erroApi(422, 'Nao foi possivel concluir seu check-in. Dirija-se ao guiche da portaria.', { codigo: 'TALENT_SEM_REGISTRO', dados: { acao: 'guiche_portaria', tentar_novamente: false } }));
        ok(sr.tela === 'guiche_portaria' && sr.validacao === null, `${tipo}: TALENT_SEM_REGISTRO continua na tela de guiche`);
        ok(await pg.evaluate(() => imprGuicheAtivo()) === true, `${tipo}: guiche ativo`);

        await rodar(tipo, erroApi(422, MSGS[0]));
        const apos = await pg.evaluate(async () => {
            window.api = async () => ({ senha: '123', motorista_nome: 'X' });
            window.imprIniciarImpressao = async () => {};
            await processarImpressao();
            return { v: imprState.mensagemValidacao, tela: imprState.tela };
        });
        ok(apos.v === '' && apos.tela !== 'erro_finalizar', `${tipo}: novo finalizar com sucesso limpa a mensagem`);
        await pg.reload(); await pg.waitForSelector('#tela');
    }
    ok(erros.length === 0, 'sem excecoes na pagina ' + erros.join(';'));

    const { execFileSync } = require('child_process');
    try { execFileSync(process.execPath, ['--check', path.join(A, 'impressao.js')]); ok(true, 'sintaxe'); } catch (e) { ok(false, 'node --check impressao.js'); }
    let diff = '';
    try { diff = execFileSync('git', ['diff', 'de5d52f', '-U0', '--', 'public/totem/assets/impressao.js'], { cwd: RAIZ, encoding: 'utf8' }); } catch (e) { diff = ''; }
    const com = diff.split('\n').filter((l) => l.startsWith('+') && !l.startsWith('+++') && /\/\/|\/\*/.test(l));
    ok(diff !== '' && com.length === 0, 'impressao.js sem comentarios adicionados');

    console.log(`finalizar_422_front: ${passou + falhou} verificacoes, ${falhou} falhas`);
    await b.close(); srv.close();
    process.exit(falhou ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
