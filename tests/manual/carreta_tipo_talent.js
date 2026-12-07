// Regressao do front para a demanda carreta/tipo Talent, sem banco nem API reais (atendimento.php e
// documento.php mockados por servidor HTTP local). Cobre: modal de tipo do veiculo/carreta (QR e manual,
// Expedicao e Recebimento), obrigatoriedade, flag desligada, botoes Sim/Nao, Cancelar 72px,
// cores da timeline e dos alertas, e ausencia de comentarios novos. Uso: node tests/manual/carreta_tipo_talent.js
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) { puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer')); }
const RAIZ = path.join(__dirname, '..', '..');
const A = path.join(RAIZ, 'public', 'totem', 'assets');
const INDEX = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"></head><body data-totem-token="TESTE" data-totem-nome="qa"><div id="app"></div><script type="application/json" id="lgpd-termo-dados">{"versao":"t","hash":"t","texto":"t"}</script><script type="application/json" id="assets-versoes">{}</script><script src="/assets/app.js"></script></body></html>`;

const VEICULOS = ['3/4', 'Bitruck', 'Carreta', 'Cavalo Mecânico', 'Furgão', 'Moto (coleta)', 'Outros', 'Pick-up', 'Toco', 'Truck', 'Utilitário', 'VAN', 'Veículo passeio'];
const REBOQUES = ['Aberta', 'Bitrem', 'Container 20', 'Container 40', 'Fechada/Baú', 'Grade Baixa', 'Granelera', 'Porta Container', 'Rodotrem Graneleiro', 'Rodotrem Porta Container', 'Rodotrem Porta Container 20', 'Rodotrem Porta Container 40', 'Rodotrem Sider', 'Sider', 'Silo'];
const cfg = { ativo: true, veiculo: [...VEICULOS], reboque: [...REBOQUES], falharSalvar: 0 };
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
                    ? { ativo: true, tipos: [{ id: 1, nome: 'Truck', qtd_placas: 1, veiculo_tipo: 'Truck' }], tipos_veiculo_talent: cfg.veiculo, tipos_reboque_talent: cfg.reboque }
                    : { ativo: false, tipos: [] } }));
            }
            if (acao === 'salvar-tipo-talent') {
                if (cfg.falharSalvar > 0) {
                    cfg.falharSalvar--;
                    res.statusCode = 409;
                    return res.end(JSON.stringify({ sucesso: false, erro: 'Atendimento nao permite alterar o tipo agora.' }));
                }
                return res.end(JSON.stringify({ sucesso: true, dados: { veiculo_tipo: corpo.veiculo_tipo, reboque_tipo: corpo.reboque_tipo || null } }));
            }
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

async function preparar(pg, fluxo, extra) {
    chamadas.length = 0;
    await pg.evaluate((fluxo, extra) => {
        window.__irLog = [];
        window.ir = (t) => { window.__irLog.push(t); state.tela = t; };
        window.lerQrEmVariosFrames = async () => ({ toDataURL: () => 'data:image/jpeg;base64,QUJD' });
        window.iniciarProcessamentoDocumento = async () => ({});
        fecharModal();
        state.idAtendimento = 7;
        state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento';
        state[fluxo] = Object.assign(fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio(), extra || {});
    }, fluxo, extra);
}

async function montarQr(pg, fluxo, doc) {
    await pg.evaluate((fluxo, doc) => {
        const nome = { crlv: 'Crlv', crlv_reboque: 'CrlvReboque', cnh: 'Cnh' }[doc];
        const f = window[(fluxo === 'exp' ? 'telaExp' : 'telaRec') + nome + 'Qr'];
        state.tela = fluxo + '_' + doc + '_qr';
        document.getElementById('tela').innerHTML = f();
        const video = document.getElementById(fluxo + 'CamVideo');
        Object.defineProperty(video, 'readyState', { configurable: true, value: 4 });
        Object.defineProperty(video, 'videoWidth', { configurable: true, value: 1280 });
        Object.defineProperty(video, 'videoHeight', { configurable: true, value: 720 });
    }, fluxo, doc);
}

async function capturar(pg, fluxo, doc) {
    await montarQr(pg, fluxo, doc);
    await pg.evaluate((fluxo, doc) => { window.__p = (fluxo === 'exp' ? expCapturarQr : recCapturarQr)(doc); }, fluxo, doc);
    await esp(250);
}

async function manual(pg, fluxo, doc) {
    await pg.evaluate((fluxo, doc) => {
        const f = window[(fluxo === 'exp' ? 'telaExp' : 'telaRec') + (doc === 'crlv' ? 'CrlvManual' : 'CrlvReboqueManual')];
        state.tela = fluxo + '_' + doc + '_manual';
        document.getElementById('tela').innerHTML = f();
        const set = (id, v) => { const el = document.getElementById(id); el.value = v; };
        set(fluxo + 'ManualCrlvPlaca', 'ABC1D23');
        set(fluxo + 'ManualCrlvExercicio', '2026');
        set(fluxo + 'ManualCrlvUf', 'SP');
        set(fluxo + 'ManualCrlvRntc', '12345678');
        set(fluxo + 'ManualCrlvTipoVeiculo', 'TIPO DO CRLV');
        window.__p = (fluxo === 'exp' ? (doc === 'crlv' ? expConfirmarCrlvManual : expConfirmarCrlvReboqueManual) : (doc === 'crlv' ? recConfirmarCrlvManual : recConfirmarCrlvReboqueManual))();
    }, fluxo, doc);
    await esp(250);
}

const modal = (pg) => pg.evaluate(() => {
    const f = document.getElementById('modalFundo');
    const c = document.getElementById('modalCaixa');
    const alvo = c.querySelector('[data-tipo-talent]');
    const ops = [...c.querySelectorAll('.tipo-talent-opcao')];
    const cont = document.getElementById('btnTipoTalentContinuar');
    return {
        aberto: f.classList.contains('aberto'),
        papel: alvo ? alvo.getAttribute('data-tipo-talent') : null,
        titulo: alvo ? c.querySelector('.titulo').textContent : '',
        opcoes: ops.map((b) => b.textContent),
        pressionados: ops.filter((b) => b.getAttribute('aria-pressed') === 'true').length,
        alturas: ops.map((b) => Math.round(b.getBoundingClientRect().height)),
        contAlt: cont ? Math.round(cont.getBoundingClientRect().height) : 0,
        temCancelar: [...c.querySelectorAll('button')].some((b) => /cancelar/i.test(b.textContent)),
        erro: (document.getElementById('tipoTalentErro') || {}).textContent || '',
    };
});
const clicarOpcao = (pg, i) => pg.evaluate((i) => document.querySelectorAll('#tipoTalentOpcoes .tipo-talent-opcao')[i].click(), i);
const continuar = async (pg) => { await pg.evaluate(() => document.getElementById('btnTipoTalentContinuar').click()); await esp(250); };

(async () => {
    await new Promise((r) => srv.listen(0, '127.0.0.1', r));
    const b = await puppeteer.launch({ executablePath: process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined), headless: 'new', args: ['--no-sandbox'] });
    const pg = await b.newPage();
    await pg.setViewport({ width: 768, height: 1366 });
    const erros = [];
    pg.on('pageerror', (e) => erros.push(e.message));
    await pg.goto(`http://127.0.0.1:${srv.address().port}/`);
    await esp(300);

    for (const fluxo of ['exp', 'rec']) {
        const R = fluxo.toUpperCase();
        for (const via of ['qr', 'manual']) {
            const disparar = via === 'qr' ? (d) => capturar(pg, fluxo, d) : (d) => manual(pg, fluxo, d);
            cfg.ativo = true; cfg.falharSalvar = 0;

            await preparar(pg, fluxo);
            await disparar('crlv');
            let m = await modal(pg);
            ok(m.aberto && m.papel === 'veiculo' && m.titulo === 'Tipo do veículo', `${R} ${via}: modal Tipo do veiculo abre apos o CRLV do veiculo`);
            ok(JSON.stringify(m.opcoes) === JSON.stringify(cfg.veiculo), `${R} ${via}: opcoes vem de tipos_veiculo_talent (${m.opcoes})`);
            ok(m.pressionados === 0, `${R} ${via}: sem pre-selecao`);
            ok(m.alturas.every((h) => h >= 72) && m.contAlt >= 72, `${R} ${via}: botoes do modal >= 72px (${m.alturas},${m.contAlt})`);
            ok(!m.temCancelar, `${R} ${via}: modal sem botao que feche sem escolher`);
            ok(!acoes().includes('avancar-etapa-documentos') && !acoes().includes('salvar-tipo-talent'), `${R} ${via}: nao avanca nem grava antes da escolha (${acoes()})`);
            await continuar(pg);
            m = await modal(pg);
            ok(m.aberto && /Selecione o tipo do veículo/.test(m.erro) && !acoes().includes('salvar-tipo-talent'), `${R} ${via}: Continuar sem escolher mostra erro e mantem modal`);
            await pg.mouse.click(2, 2);
            await pg.keyboard.press('Escape');
            await esp(100);
            ok((await modal(pg)).aberto, `${R} ${via}: toque fora e Escape nao fecham o modal`);
            cfg.falharSalvar = 1;
            await clicarOpcao(pg, cfg.veiculo.indexOf('Truck'));
            m = await modal(pg);
            ok(m.pressionados === 1, `${R} ${via}: toque marca exatamente uma opcao`);
            await continuar(pg);
            m = await modal(pg);
            ok(m.aberto && /nao permite alterar/.test(m.erro) && !acoes().includes('avancar-etapa-documentos'), `${R} ${via}: erro do salvar (409) mantem modal aberto com a mensagem e nao avanca`);
            await continuar(pg);
            m = await modal(pg);
            const salvos = chamadas.filter((c) => c.acao === 'salvar-tipo-talent');
            ok(!m.aberto && salvos.length === 2 && JSON.stringify(salvos[1].corpo) === JSON.stringify({ id_atendimento: 7, veiculo_tipo: 'Truck' }), `${R} ${via}: sem carreta grava {id_atendimento, veiculo_tipo} sem reboque_tipo (${JSON.stringify(salvos.map((s) => s.corpo))})`);
            const a = acoes();
            ok(a.lastIndexOf('salvar-tipo-talent') < a.indexOf('avancar-etapa-documentos') && a.includes('avancar-etapa-documentos'), `${R} ${via}: avanca somente depois de salvar (${a})`);
            if (via === 'manual') {
                const pm = chamadas.find((c) => c.acao === 'preencher-manual');
                ok(pm && pm.corpo.tipo_veiculo === 'TIPO DO CRLV' && pm.corpo.tipo === 'crlv', `${R} manual: campo Tipo de veiculo do CRLV segue como estava`);
                ok(!JSON.stringify(salvos).includes('TIPO DO CRLV'), `${R} manual: texto do CRLV nao alimenta o tipo Talent`);
            }
            const antes = chamadas.length;
            await disparar('crlv');
            ok(!(await modal(pg)).aberto && !chamadas.slice(antes).some((c) => c.acao === 'tipos-veiculo' || c.acao === 'salvar-tipo-talent'), `${R} ${via}: segunda leitura/reenvio do CRLV nao repete o modal`);

            await preparar(pg, fluxo, { exigeCarreta: true });
            await disparar('crlv');
            m = await modal(pg);
            ok(m.aberto && m.papel === 'veiculo', `${R} ${via} com carreta: modal do veiculo apos o CRLV do veiculo`);
            await clicarOpcao(pg, cfg.veiculo.indexOf('Cavalo Mecânico'));
            await continuar(pg);
            ok(!(await modal(pg)).aberto && !acoes().includes('salvar-tipo-talent') && acoes().includes('avancar-etapa-documentos'), `${R} ${via} com carreta: veiculo fica retido e segue para o CRLV da carreta sem gravar parcial (${acoes()})`);
            chamadas.length = 0;
            await disparar('crlv_reboque');
            m = await modal(pg);
            ok(m.aberto && m.papel === 'reboque' && m.titulo === 'Tipo da carreta', `${R} ${via} com carreta: modal Tipo da carreta apos o CRLV da carreta`);
            ok(JSON.stringify(m.opcoes) === JSON.stringify(cfg.reboque) && m.pressionados === 0, `${R} ${via} com carreta: opcoes de tipos_reboque_talent sem pre-selecao (${m.opcoes})`);
            ok(m.alturas.every((h) => h >= 72), `${R} ${via} com carreta: botoes do reboque >= 72px (${m.alturas})`);
            await continuar(pg);
            m = await modal(pg);
            ok(m.aberto && /Selecione o tipo da carreta/.test(m.erro) && !acoes().includes('salvar-tipo-talent') && !acoes().includes('avancar-etapa-documentos'), `${R} ${via} com carreta: reboque obrigatorio`);
            await clicarOpcao(pg, cfg.reboque.indexOf('Fechada/Baú'));
            await continuar(pg);
            const s2 = chamadas.filter((c) => c.acao === 'salvar-tipo-talent');
            ok(!(await modal(pg)).aberto && s2.length === 1 && JSON.stringify(s2[0].corpo) === JSON.stringify({ id_atendimento: 7, veiculo_tipo: 'Cavalo Mecânico', reboque_tipo: 'Fechada/Baú' }), `${R} ${via} com carreta: uma unica gravacao com veiculo e reboque (${JSON.stringify(s2.map((s) => s.corpo))})`);
            const a2 = acoes();
            ok(a2.lastIndexOf('salvar-tipo-talent') < a2.indexOf('avancar-etapa-documentos'), `${R} ${via} com carreta: avanca somente apos gravar`);

            await preparar(pg, fluxo);
            cfg.ativo = false;
            await disparar('crlv');
            ok(!(await modal(pg)).aberto && !acoes().includes('salvar-tipo-talent') && acoes().includes('avancar-etapa-documentos'), `${R} ${via} flag off: sem modal, sem salvar-tipo-talent, fluxo legado avanca (${acoes()})`);
            await preparar(pg, fluxo, { exigeCarreta: true });
            await disparar('crlv_reboque');
            ok(!(await modal(pg)).aberto && !acoes().includes('salvar-tipo-talent') && acoes().includes('avancar-etapa-documentos'), `${R} ${via} flag off: reboque sem modal`);
            cfg.ativo = true;
        }
        await preparar(pg, fluxo);
        await capturar(pg, fluxo, 'cnh');
        ok(!(await modal(pg)).aberto && !acoes().includes('salvar-tipo-talent') && acoes().includes('avancar-etapa-documentos'), `${R}: CNH nao abre modal de tipo`);

        await preparar(pg, fluxo);
        cfg.reboque = [];
        await capturar(pg, fluxo, 'crlv');
        cfg.veiculo = [];
        await preparar(pg, fluxo);
        await capturar(pg, fluxo, 'crlv');
        ok(!(await modal(pg)).aberto && !acoes().includes('avancar-etapa-documentos'), `${R}: flag ligada sem opcoes do BD nao avanca (bloqueio, sem modal vazio)`);
        cfg.veiculo = [...VEICULOS]; cfg.reboque = [...REBOQUES];
    }

    // Modal com 13 opcoes: Continuar e erro sempre visiveis, check, orientacao, escape
    const treze = ['Truck', 'Toco', 'Cavalo Mecânico', 'VAN', 'Utilitário', 'Carreta', '3/4', 'Moto (coleta)', 'Veículo passeio', 'Pick-up', 'Furgão', 'Bitruck', 'Outros <b>X</b>'];
    for (const vp of [{ width: 768, height: 1024 }, { width: 1152, height: 1920 }, { width: 1366, height: 768 }]) {
        await pg.setViewport(vp);
        await esp(100);
        const r = await pg.evaluate(async (treze) => {
            fecharModal();
            abrirModalTipoTalent('veiculo', treze, async () => { throw new Error('Atendimento nao permite alterar o tipo agora'); });
            const dentro = (el) => { const b = el.getBoundingClientRect(); return b.top >= 0 && b.left >= 0 && b.bottom <= window.innerHeight && b.right <= window.innerWidth; };
            const caixa = document.getElementById('modalCaixa');
            const cont = document.getElementById('btnTipoTalentContinuar');
            const erro = document.getElementById('tipoTalentErro');
            const ops = [...document.querySelectorAll('.tipo-talent-opcao')];
            const lista = document.getElementById('tipoTalentOpcoes');
            const r = {};
            r.cols = new Set(ops.map((o) => Math.round(o.getBoundingClientRect().left))).size;
            r.alt = Math.min(...ops.map((o) => o.getBoundingClientRect().height));
            r.caixaLarg = Math.round(caixa.getBoundingClientRect().width);
            r.caixaDentro = dentro(caixa);
            r.contDentro = dentro(cont);
            r.erroDentro = dentro(erro);
            r.rola = lista.scrollHeight > lista.clientHeight;
            r.escapado = ops[12].innerHTML.includes('&lt;b&gt;') && !ops[12].querySelector('b');
            r.antes = getComputedStyle(ops[1], '::before').content;
            escolherTipoTalent(1);
            r.depois = getComputedStyle(ops[1], '::before').content;
            r.outro = getComputedStyle(ops[2], '::before').content;
            r.bg = getComputedStyle(ops[1]).backgroundColor;
            ops[12].scrollIntoView();
            escolherTipoTalent(12);
            await confirmarTipoTalent();
            r.msg = erro.textContent;
            r.contDentroErro = dentro(cont);
            r.erroDentroErro = dentro(erro) && erro.getBoundingClientRect().height > 0;
            r.aberto = document.getElementById('modalFundo').classList.contains('aberto');
            r.cont2 = !cont.disabled;
            r.outroModal = (() => { fecharModal(); abrirModalPossuiCarreta('exp', () => {}); const c = document.getElementById('modalCaixa'); const l = Math.round(c.getBoundingClientRect().width); const cls = c.classList.contains('modal-caixa-tipo-talent'); fecharModal(); return { l, cls }; })();
            return r;
        }, treze);
        const V = `${vp.width}x${vp.height}`;
        ok(r.cols === 2, `${V}: opcoes em 2 colunas (${r.cols})`);
        ok(r.alt >= 72, `${V}: opcoes >= 72px (${r.alt})`);
        ok(r.caixaDentro && r.contDentro && r.erroDentro, `${V}: caixa, Continuar e area de erro dentro do viewport sem rolar (${r.caixaDentro},${r.contDentro},${r.erroDentro})`);
        ok(r.contDentroErro && r.erroDentroErro, `${V}: com erro exibido, Continuar e mensagem seguem dentro do viewport`);
        ok(r.caixaLarg > 560 && r.caixaLarg <= 960, `${V}: caixa mais larga que 560px so neste modal (${r.caixaLarg})`);
        ok(r.outroModal.l <= 560 && !r.outroModal.cls, `${V}: outros modais mantem largura de ate 560px (${r.outroModal.l})`);
        ok(r.escapado, `${V}: texto da opcao escapado`);
        ok(r.antes === 'none' && /✓/.test(r.depois) && r.outro === 'none', `${V}: check so na opcao selecionada (${r.antes}|${r.depois}|${r.outro})`);
        ok(r.bg === 'rgb(1, 121, 173)', `${V}: selecionada na cor primaria aprovada (${r.bg})`);
        ok(/Atendimento nao permite alterar o tipo agora\./.test(r.msg) && /procure o atendente na Portaria/.test(r.msg), `${V}: erro mantem msg do backend e orienta Portaria (${r.msg})`);
        ok(r.aberto && r.cont2, `${V}: modal segue aberto e Continuar reabilitado apos falha`);
        await pg.evaluate(() => { tipoTalentCtx = null; fecharModal(); });
    }
    for (const vp of [{ width: 768, height: 1024 }, { width: 1152, height: 1920 }, { width: 1366, height: 768 }]) {
        await pg.setViewport(vp);
        await esp(100);
        const r = await pg.evaluate(async (quinze) => {
            fecharModal();
            let salvo = null;
            abrirModalTipoTalent('reboque', quinze, async (v) => { salvo = v; });
            const dentro = (el) => { const b = el.getBoundingClientRect(); return b.top >= 0 && b.left >= 0 && b.bottom <= window.innerHeight && b.right <= window.innerWidth; };
            const ops = [...document.querySelectorAll('.tipo-talent-opcao')];
            const r = { n: ops.length, textos: ops.map((o) => o.textContent), htmlOk: ops.every((o) => !o.querySelector('*')), contDentro: dentro(document.getElementById('btnTipoTalentContinuar')), erroDentro: dentro(document.getElementById('tipoTalentErro')), caixaDentro: dentro(document.getElementById('modalCaixa')), larguraOk: ops.every((o) => o.scrollWidth <= o.clientWidth + 1) };
            const i = quinze.indexOf('Rodotrem Porta Container 20');
            escolherTipoTalent(i);
            await confirmarTipoTalent();
            r.salvo = salvo;
            return r;
        }, REBOQUES);
        const V = `${vp.width}x${vp.height}`;
        ok(r.n === 15 && JSON.stringify(r.textos) === JSON.stringify(REBOQUES), `${V}: modal de reboque com 15 opcoes e textos com acento/barra/numero intactos (${r.n})`);
        ok(r.htmlOk && r.larguraOk, `${V}: opcoes sem HTML injetado e sem estourar o botao (${r.htmlOk},${r.larguraOk})`);
        ok(r.caixaDentro && r.contDentro && r.erroDentro, `${V}: com 15 opcoes, caixa, Continuar e erro dentro do viewport (${r.caixaDentro},${r.contDentro},${r.erroDentro})`);
        ok(r.salvo === 'Rodotrem Porta Container 20', `${V}: valor entregue ao salvar e o texto exato da opcao (${r.salvo})`);
        await pg.evaluate(() => { tipoTalentCtx = null; fecharModal(); });
    }
    const msgSemBackend = await pg.evaluate(() => mensagemFalhaTipoTalent(new Error('')));
    ok(/Portaria/.test(msgSemBackend) && /Não foi possível salvar/.test(msgSemBackend), 'erro sem mensagem do backend: texto padrao com orientacao Portaria');
    await pg.setViewport({ width: 768, height: 1366 });
    const fonte = fs.readFileSync(A + '/app.js', 'utf8');
    ok(!/value="\$\{t\.id\}"/.test(fonte) && (fonte.match(/value="\$\{escapeHtml\(String\(t\.id\)\)\}"/g) || []).length === 0, 'selects de tipo de veiculo (exp_dados, rec_veiculo, confirmacao) removidos: nenhum value por t.id');

    // Possui carreta?
    const pc = await pg.evaluate(async () => {
        const r = {};
        r.cb = [];
        for (const fluxo of ['exp', 'rec']) {
            for (const v of ['sim', 'nao']) {
                state[fluxo].possuiCarreta = '';
                abrirModalPossuiCarreta(fluxo, () => { r.cb.push(fluxo + ':' + v); });
                const c = document.getElementById('modalCaixa');
                r.select = r.select || !!c.querySelector('select');
                const sim = document.getElementById('btnPossuiCarretaSim'), nao = document.getElementById('btnPossuiCarretaNao');
                r.alturas = [Math.round(sim.getBoundingClientRect().height), Math.round(nao.getBoundingClientRect().height)];
                r.textos = [sim.textContent, nao.textContent];
                r.mesmaLargura = Math.abs(sim.getBoundingClientRect().width - nao.getBoundingClientRect().width) < 1;
                r.bg = [getComputedStyle(sim).backgroundColor, getComputedStyle(nao).backgroundColor];
                (v === 'sim' ? sim : nao).click();
                await new Promise((res) => setTimeout(res, 50));
                r[fluxo + v] = { valor: state[fluxo].possuiCarreta, aberto: document.getElementById('modalFundo').classList.contains('aberto') };
            }
        }
        abrirModalPossuiCarreta('exp', () => { r.cb.push('duplo'); });
        const sim = document.getElementById('btnPossuiCarretaSim');
        sim.click(); sim.click();
        await new Promise((res) => setTimeout(res, 50));
        return r;
    });
    ok(pc.select === undefined || pc.select === false, 'Possui carreta: sem select');
    ok(pc.textos.join() === 'Sim,Não', `Possui carreta: botoes Sim e Nao (${pc.textos})`);
    ok(pc.alturas.every((h) => h >= 72) && pc.mesmaLargura, `Possui carreta: botoes >= 72px (${pc.alturas}) e mesma largura`);
    ok(pc.bg.every((c) => c === 'rgb(1, 121, 173)'), `Possui carreta: botoes de cor solida visivel (${pc.bg})`);
    ok(pc.expsim.valor === 'sim' && pc.expnao.valor === 'nao' && pc.recsim.valor === 'sim' && pc.recnao.valor === 'nao', 'Possui carreta: Sim/Nao gravam o valor em exp e rec');
    ok(!pc.expsim.aberto && pc.cb.join() === 'exp:sim,exp:nao,rec:sim,rec:nao,duplo', `Possui carreta: modal fecha e segue uma unica vez (${pc.cb})`);

    // Cancelar 72px, timeline, alertas
    for (const vp of [{ width: 768, height: 1366 }, { width: 1152, height: 1846 }]) {
        await pg.setViewport(vp);
        await esp(100);
        const t = await pg.evaluate(() => {
            state.tela = 'exp_crlv_qr';
            state.exp.exigeCarreta = false;
            document.getElementById('barraCancelar').style.display = 'block';
            atualizarTimeline();
            const btn = document.querySelector('.btn-cancelar');
            const li = document.querySelector('.timeline li:not(.feito):not(.atual)');
            const feito = document.querySelector('.timeline li.feito');
            const atual = document.querySelector('.timeline li.atual');
            const rail = getComputedStyle(li, '::before').backgroundColor;
            const bol = li.querySelector('.bolinha');
            const r = btn.getBoundingClientRect();
            return {
                h: Math.round(r.height), fonte: getComputedStyle(btn).fontSize,
                corLi: getComputedStyle(li).color, corAtual: getComputedStyle(atual).color,
                rail, bolBorda: getComputedStyle(bol).borderTopColor, bolNum: getComputedStyle(bol).color,
                feitoBg: feito ? getComputedStyle(feito.querySelector('.bolinha')).backgroundColor : null,
                temTimeline: document.querySelectorAll('.timeline li').length,
            };
        });
        ok(t.h >= 72 && t.fonte === '28px', `${vp.width}: Cancelar atendimento 72px (${t.h}px, ${t.fonte})`);
        ok(t.corLi === 'rgb(58, 58, 58)' && t.corAtual === 'rgb(58, 58, 58)', `${vp.width}: texto da timeline #3A3A3A (${t.corLi})`);
        ok(t.rail === 'rgb(176, 176, 177)' && t.bolBorda === 'rgb(176, 176, 177)' && t.bolNum === 'rgb(58, 58, 58)', `${vp.width}: elementos secundarios da timeline #B0B0B1 (${t.rail},${t.bolBorda},${t.bolNum})`);
        ok(t.temTimeline > 0, `${vp.width}: timeline renderizada`);
    }
    await pg.setViewport({ width: 768, height: 1366 });

    const al = await pg.evaluate(() => {
        const lum = (rgb) => { const [r, g, b] = rgb.match(/\d+/g).map(Number).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
        const contraste = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
        const r = {};
        abrirAlertaCrlvVencido({ doc: 'crlv', origem: 'manual', motivo: 'futuro', exercicioInformado: '2030', exercicioAtual: '2026', aoReescanear: () => {} });
        const enc = document.getElementById('btnCrlvEncerrar');
        const cor = document.getElementById('btnCrlvReescanear');
        r.enc = { texto: enc.textContent, bg: getComputedStyle(enc).backgroundColor, cor: getComputedStyle(enc).color, borda: getComputedStyle(enc).borderTopColor, alt: Math.round(enc.getBoundingClientRect().height), contraste: contraste(getComputedStyle(enc).backgroundColor, getComputedStyle(enc).color) };
        r.corrigir = { texto: cor.textContent, bg: getComputedStyle(cor).backgroundColor };
        r.titulo = getComputedStyle(document.querySelector('#modalCaixa .titulo')).color;
        r.html = document.getElementById('modalCaixa').innerHTML;
        fecharModal();
        state.dados = { cnh_dias_vencida: 12, cnh_tolerancia_dias: 30 };
        const host = document.createElement('div');
        host.innerHTML = avisoCnhVencidaHtml(state.dados);
        document.getElementById('tela').appendChild(host);
        const aviso = document.getElementById('avisoCnhVencida');
        const cs = getComputedStyle(aviso);
        r.aviso = { borda: cs.borderTopColor, larg: cs.borderTopWidth, bg: cs.backgroundColor, cor: cs.color, forte: getComputedStyle(aviso.querySelector('strong')).color, contraste: contraste(cs.color, cs.backgroundColor), contrasteForte: contraste(getComputedStyle(aviso.querySelector('strong')).color, cs.backgroundColor) };
        host.remove();
        cnhAvisoMostradoPara = null;
        state.idAtendimento = 99;
        avisarCnhVencidaConfirma();
        const tit = document.querySelector('#modalCaixa .titulo');
        r.modalCnh = { cor: getComputedStyle(tit).color, contraste: contraste(getComputedStyle(tit).color, 'rgb(255, 255, 255)'), btn: document.querySelector('#modalCaixa button').textContent };
        fecharModal();
        return r;
    });
    ok(al.enc.bg === 'rgb(163, 45, 45)' && al.enc.borda === 'rgb(163, 45, 45)' && al.enc.cor === 'rgb(255, 255, 255)', `Alerta CRLV: botao vermelho #a32d2d com texto branco (${al.enc.bg})`);
    ok(al.enc.contraste >= 4.5 && al.enc.alt >= 72, `Alerta CRLV: contraste ${al.enc.contraste.toFixed(2)}:1 e altura ${al.enc.alt}px`);
    ok(al.enc.texto.length <= 36 && /Encerrar/.test(al.enc.texto) && /guichê/.test(al.enc.texto) && /Portaria/.test(al.enc.texto), `Alerta CRLV: texto curto e acao clara ("${al.enc.texto}")`);
    ok(!/c62828/i.test(al.html), 'Alerta CRLV: vermelho fora da paleta removido');
    ok(al.corrigir.texto === 'Tenho o documento atualizado — escanear novamente' && al.corrigir.bg === 'rgb(1, 121, 173)' && !/Corrigir data/.test(al.html), 'Alerta CRLV (exercicio futuro): botao de reescanear azul, sem Corrigir data');
    ok(al.titulo === 'rgb(163, 45, 45)', 'Alerta CRLV: titulo #a32d2d');
    ok(al.aviso.borda === 'rgb(163, 45, 45)' && al.aviso.larg === '3px' && al.aviso.bg === 'rgb(255, 255, 255)' && al.aviso.cor === 'rgb(58, 58, 58)' && al.aviso.forte === 'rgb(163, 45, 45)', `CNH vencida (aviso): borda #a32d2d, fundo branco, texto #3A3A3A (${JSON.stringify(al.aviso)})`);
    ok(al.aviso.contraste >= 7 && al.aviso.contrasteForte >= 4.5, `CNH vencida (aviso): contraste ${al.aviso.contraste.toFixed(2)}:1 / destaque ${al.aviso.contrasteForte.toFixed(2)}:1`);
    ok(al.modalCnh.cor === 'rgb(163, 45, 45)' && al.modalCnh.contraste >= 4.5 && al.modalCnh.btn === 'Entendi', `CNH vencida (modal): titulo #a32d2d, contraste ${al.modalCnh.contraste.toFixed(2)}:1`);

    // rec_cliente intacto
    const rc = await pg.evaluate(() => {
        state.idAtendimento = 7; state.tipo = 'recebimento';
        document.getElementById('tela').innerHTML = telaCliente();
        const el = document.getElementById('inputCliente');
        return { ph: el.placeholder, al: el.getAttribute('aria-label') };
    });
    ok(rc.ph === 'Digite o nome ou CNPJ para buscar' && rc.al === 'Nome ou CNPJ do cliente', 'rec_cliente: placeholder e aria-label intactos');

    ok(erros.length === 0, 'sem excecoes na pagina ' + erros.join(';'));

    // Sem comentarios novos e sintaxe
    const { execFileSync } = require('child_process');
    let diff = '';
    try { diff = execFileSync('git', ['diff', 'de5d52f', '-U0', '--', 'public/totem/assets/app.js'], { cwd: RAIZ, encoding: 'utf8', maxBuffer: 1 << 26 }); } catch (e) { diff = ''; }
    const novas = diff.split('\n').filter((l) => l.startsWith('+') && !l.startsWith('+++')).map((l) => l.slice(1));
    const comentarios = novas.filter((l) => /^\s*\/\//.test(l) || /\/\*/.test(l) || /(^|[^:'"\w])\/\/\s/.test(l) || /\s\/\/\S/.test(l.replace(/https?:\/\/\S+/g, '')));
    ok(diff !== '' && comentarios.length === 0, `app.js sem comentarios adicionados (${comentarios.slice(0, 3).join(' | ')})`);
    try { execFileSync(process.execPath, ['--check', path.join(A, 'app.js')]); ok(true, 'sintaxe'); } catch (e) { ok(false, 'node --check app.js'); }

    console.log(`carreta_tipo_talent: ${passou + falhou} verificacoes, ${falhou} falhas`);
    await b.close(); srv.close();
    process.exit(falhou ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
