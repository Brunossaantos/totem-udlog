// Tipo do veiculo/carreta no CRLV MANUAL (Expedicao e Recebimento): com o catalogo ativo (VEICULO_CARRETA_ATIVO)
// o campo e uma SELECAO (<select>) com os tipos do catalogo (cavalo = tipos_veiculo_talent, carreta = tipos_reboque_talent),
// sem digitar texto livre; vazio e bloqueado no front; o tipo escolhido e enviado em preencher-manual e gravado por
// salvar-tipo-talent sem reabrir o modal; flag desligada mantem o campo de texto legado. API mockada por servidor local.
// Uso: node tests/manual/tipo_manual_selecao_front.js
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) { puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer')); }
const A = path.join(__dirname, '..', '..', 'public', 'totem', 'assets');
const INDEX = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"></head><body data-totem-token="TESTE" data-totem-nome="qa"><div id="app"></div><script type="application/json" id="lgpd-termo-dados">{"versao":"t","hash":"t","texto":"t"}</script><script type="application/json" id="assets-versoes">{}</script><script src="/assets/app.js"></script></body></html>`;

const VEICULOS = ['3/4', 'Bitruck', 'Carreta', 'Cavalo Mecânico', 'Furgão', 'Moto (coleta)', 'Outros', 'Pick-up', 'Toco', 'Truck', 'Utilitário', 'VAN', 'Veículo passeio'];
const REBOQUES = ['Aberta', 'Bitrem', 'Container 20', 'Container 40', 'Fechada/Baú', 'Grade Baixa', 'Granelera', 'Porta Container', 'Rodotrem Graneleiro', 'Rodotrem Porta Container', 'Rodotrem Porta Container 20', 'Rodotrem Porta Container 40', 'Rodotrem Sider', 'Sider', 'Silo'];
const cfg = { ativo: true };
const chamadas = [];
const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    if (u.pathname === '/') { res.setHeader('Content-Type', 'text/html; charset=utf-8'); return res.end(INDEX); }
    if (u.pathname === '/assets/app.js') { res.setHeader('Content-Type', 'text/javascript'); return res.end(fs.readFileSync(A + '/app.js')); }
    if (u.pathname === '/assets/app.css') { res.setHeader('Content-Type', 'text/css'); return res.end(fs.readFileSync(A + '/app.css')); }
    if (u.pathname === '/api/atendimento.php' || u.pathname === '/api/documento.php') {
        let b = '';
        req.on('data', (c) => b += c);
        req.on('end', () => {
            const acao = u.searchParams.get('acao');
            const corpo = JSON.parse(b || '{}');
            chamadas.push({ acao, corpo });
            res.setHeader('Content-Type', 'application/json');
            if (acao === 'tipos-veiculo') {
                return res.end(JSON.stringify({ sucesso: true, dados: cfg.ativo
                    ? { ativo: true, tipos: [{ id: 1, nome: 'Truck', qtd_placas: 1, veiculo_tipo: 'Truck' }], tipos_veiculo_talent: VEICULOS, tipos_reboque_talent: REBOQUES }
                    : { ativo: false, tipos: [] } }));
            }
            if (acao === 'salvar-tipo-talent') return res.end(JSON.stringify({ sucesso: true, dados: { veiculo_tipo: corpo.veiculo_tipo, reboque_tipo: corpo.reboque_tipo || null } }));
            if (acao === 'preencher-manual') return res.end(JSON.stringify({ sucesso: true, dados: { pode_avancar: true } }));
            if (acao === 'avancar-etapa-documentos') return res.end(JSON.stringify({ sucesso: true, dados: { proxima_tela: 'impressao' } }));
            return res.end(JSON.stringify({ sucesso: true, dados: {} }));
        });
        return;
    }
    res.statusCode = 404; res.end('x');
});

const esp = (ms) => new Promise((r) => setTimeout(r, ms));
let passou = 0, falhou = 0;
const ok = (c, t) => { if (c) passou++; else { falhou++; console.log('FALHA: ' + t); } };
const acoes = () => chamadas.map((c) => c.acao);

async function preparar(pg, fluxo, extra, comCache) {
    chamadas.length = 0;
    await pg.evaluate((fluxo, extra, comCache) => {
        window.ir = (t) => { state.tela = t; };
        fecharModal();
        state.idAtendimento = 7;
        state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento';
        state.placa = 'ABC1D23';
        state[fluxo] = Object.assign(fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio(), extra || {});
        if (!comCache) delete state.catalogoTipos;
    }, fluxo, extra, comCache);
}

async function abrirManual(pg, fluxo, doc) {
    await pg.evaluate((fluxo, doc) => {
        state.tela = fluxo + '_' + (doc === 'crlv' ? 'crlv' : 'crlv_reboque') + '_manual';
        renderTela();
    }, fluxo, doc);
    await esp(200);
}

const campo = (pg, fluxo) => pg.evaluate((fluxo) => {
    const el = document.getElementById(fluxo + 'ManualCrlvTipoVeiculo');
    if (!el) return null;
    return {
        tag: el.tagName, tipoInput: el.type || '', kb: el.classList.contains('kb-input'),
        opcoes: el.tagName === 'SELECT' ? [...el.options].map((o) => o.textContent) : [],
        valores: el.tagName === 'SELECT' ? [...el.options].map((o) => o.value) : [],
        rotulo: el.closest('.campo').querySelector('label').textContent.trim(),
    };
}, fluxo);

const preencherEEnviar = (pg, fluxo, doc, tipo) => pg.evaluate((fluxo, doc, tipo) => {
    const set = (id, v) => { document.getElementById(id).value = v; };
    set(fluxo + 'ManualCrlvPlaca', 'ABC1D23');
    set(fluxo + 'ManualCrlvExercicio', '2026');
    set(fluxo + 'ManualCrlvUf', 'SP');
    set(fluxo + 'ManualCrlvRntc', '');
    set(fluxo + 'ManualCrlvTipoVeiculo', tipo);
    const f = fluxo === 'exp' ? (doc === 'crlv' ? expConfirmarCrlvManual : expConfirmarCrlvReboqueManual) : (doc === 'crlv' ? recConfirmarCrlvManual : recConfirmarCrlvReboqueManual);
    window.__p = f();
    return document.getElementById('toastErro').textContent;
}, fluxo, doc, tipo);

(async () => {
    await new Promise((r) => srv.listen(0, '127.0.0.1', r));
    const b = await puppeteer.launch({ executablePath: process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined), headless: 'new', args: ['--no-sandbox'] });
    const pg = await b.newPage();
    await pg.setViewport({ width: 768, height: 1366 });
    const erros = [];
    pg.on('pageerror', (e) => erros.push(e.message));
    await pg.goto(`http://127.0.0.1:${srv.address().port}/`);
    await esp(300);
    await pg.evaluate(() => { iniciarApp(); });

    for (const fluxo of ['exp', 'rec']) {
        const R = fluxo.toUpperCase();
        for (const doc of ['crlv', 'crlv_reboque']) {
            const papel = doc === 'crlv' ? 'veiculo' : 'reboque';
            const lista = papel === 'veiculo' ? VEICULOS : REBOQUES;
            const msgSelecione = papel === 'veiculo' ? 'Selecione o tipo do veículo' : 'Selecione o tipo da carreta';

            // catalogo ativo ja em cache (carregado na tela da placa)
            await preparar(pg, fluxo, doc === 'crlv_reboque' ? { exigeCarreta: true, tipoTalentVeiculo: 'Cavalo Mecânico' } : {}, false);
            await pg.evaluate(async () => { guardarCatalogoTipos(await api('atendimento.php', 'tipos-veiculo', {})); });
            chamadas.length = 0;
            await abrirManual(pg, fluxo, doc);
            let c = await campo(pg, fluxo);
            ok(c && c.tag === 'SELECT' && !c.kb, `${R} ${doc}: tipo e uma SELECAO (select), sem teclado de texto livre (${JSON.stringify(c && [c.tag, c.kb])})`);
            ok(c && JSON.stringify(c.opcoes.slice(1)) === JSON.stringify(lista) && c.opcoes[0] === 'Selecione' && c.valores[0] === '', `${R} ${doc}: opcoes = tipos do catalogo (${papel}) e a primeira e 'Selecione'`);
            ok(c && c.rotulo === (papel === 'reboque' ? 'Tipo da carreta' : 'Tipo de veículo'), `${R} ${doc}: rotulo (${c && c.rotulo})`);
            ok(!acoes().includes('tipos-veiculo'), `${R} ${doc}: com catalogo em cache nao consulta de novo`);
            if (papel === 'veiculo') ok(!c.opcoes.includes('Aberta'), `${R} ${doc}: lista do cavalo nao traz tipos so de carreta`);
            else ok(!c.opcoes.includes('Truck'), `${R} ${doc}: lista da carreta nao traz tipos so de veiculo`);

            // digitar texto livre nao e possivel: valor fora da lista nao seleciona nada
            let toast = await preencherEEnviar(pg, fluxo, doc, 'TEXTO LIVRE');
            await esp(200);
            toast = await pg.evaluate(() => document.getElementById('toastErro').textContent);
            ok(toast === msgSelecione && !acoes().includes('preencher-manual'), `${R} ${doc}: sem selecao nao envia e mostra '${msgSelecione}' (${toast})`);

            // selecao valida: envia o tipo e grava sem reabrir o modal
            chamadas.length = 0;
            await abrirManual(pg, fluxo, doc);
            const escolhido = papel === 'veiculo' ? 'Truck' : 'Sider';
            await preencherEEnviar(pg, fluxo, doc, escolhido);
            await esp(400);
            const pm = chamadas.find((x) => x.acao === 'preencher-manual');
            ok(pm && pm.corpo.tipo === doc && pm.corpo.tipo_veiculo === escolhido, `${R} ${doc}: preencher-manual envia o tipo selecionado (${pm && pm.corpo.tipo_veiculo})`);
            const st = chamadas.filter((x) => x.acao === 'salvar-tipo-talent');
            const esperado = papel === 'veiculo' ? { id_atendimento: 7, veiculo_tipo: 'Truck' } : { id_atendimento: 7, veiculo_tipo: 'Cavalo Mecânico', reboque_tipo: 'Sider' };
            ok(st.length === 1 && JSON.stringify(st[0].corpo) === JSON.stringify(esperado), `${R} ${doc}: salvar-tipo-talent com a selecao do formulario (${JSON.stringify(st.map((s) => s.corpo))})`);
            const aberto = await pg.evaluate(() => document.getElementById('modalFundo').classList.contains('aberto'));
            ok(!aberto && acoes().includes('avancar-etapa-documentos'), `${R} ${doc}: nao reabre o modal de tipo e avanca`);
        }
    }

    // sem cache: a tela busca o catalogo e re-renderiza como selecao
    await preparar(pg, 'exp', {}, false);
    await abrirManual(pg, 'exp', 'crlv');
    await esp(400);
    let c = await campo(pg, 'exp');
    ok(acoes().includes('tipos-veiculo') && c && c.tag === 'SELECT' && c.opcoes.length === VEICULOS.length + 1, `sem cache: busca tipos-veiculo e mostra a selecao (${JSON.stringify(c && c.tag)})`);

    // flag desligada: catalogo nao em uso, campo de texto legado
    cfg.ativo = false;
    for (const fluxo of ['exp', 'rec']) {
        await preparar(pg, fluxo, {}, false);
        await abrirManual(pg, fluxo, 'crlv');
        await esp(400);
        c = await campo(pg, fluxo);
        ok(c && c.tag === 'INPUT', `${fluxo.toUpperCase()} flag desligada: campo de texto legado mantido (${c && c.tag})`);
        await preencherEEnviar(pg, fluxo, 'crlv', 'CAMINHAO');
        await esp(300);
        const pm = chamadas.find((x) => x.acao === 'preencher-manual');
        ok(pm && pm.corpo.tipo_veiculo === 'CAMINHAO' && !acoes().includes('salvar-tipo-talent'), `${fluxo.toUpperCase()} flag desligada: envia o texto e nao chama salvar-tipo-talent`);
    }
    ok(erros.length === 0, 'sem erros de pagina ' + erros.join('|'));
    await b.close(); srv.close();
    console.log(`tipo_manual_selecao_front: ${passou} ok, ${falhou} falha(s)`);
    process.exit(falhou ? 1 : 0);
})();
