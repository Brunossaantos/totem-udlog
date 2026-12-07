// CRLV vencido: sem opcao de edicao manual; o motorista escaneia de novo o documento atualizado ou vai ao balcao.
// Cobre QR (reprovacao), manual (reprovacao) e confirmacao, cavalo e carreta, Expedicao e Recebimento,
// o limite de tentativas, os outros motivos (manual mantido), 768/1152 sem estouro e a camera simulada (canvas.captureStream) reabrindo.
// API mockada por servidor HTTP local. Uso: node tests/manual/crlv_vencido_reescaneio.js
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) { puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer')); }
const RAIZ = path.join(__dirname, '..', '..');
const A = path.join(RAIZ, 'public', 'totem', 'assets');
const INDEX = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"></head><body data-totem-token="TESTE" data-totem-nome="qa"><div id="app"></div><script type="application/json" id="lgpd-termo-dados">{"versao":"t","hash":"t","texto":"t"}</script><script type="application/json" id="assets-versoes">{}</script><script src="/assets/app.js"></script></body></html>`;

const cfg = { salvar: [], iniciar: null };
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
            if (acao === 'salvar-etapa') {
                const r = cfg.salvar.length ? cfg.salvar.shift() : { status: 200, corpo: { sucesso: true, dados: {} } };
                res.statusCode = r.status;
                return res.end(JSON.stringify(r.corpo));
            }
            if (acao === 'iniciar-processamento') return res.end(JSON.stringify({ sucesso: true, dados: cfg.iniciar }));
            if (acao === 'status-processamento') return res.end(JSON.stringify({ sucesso: true, dados: cfg.iniciar }));
            if (acao === 'avancar-etapa-documentos') {
                const pref = (cfg.prefixo || 'exp');
                return res.end(JSON.stringify({ sucesso: true, dados: { proxima_tela: pref + '_confirma', etapa: pref + '_confirmacao', dados_confirmacao: { crlv_ano: '2026', reboque_ano: '2026', crlv_uf: 'SP' } } }));
            }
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
const APROVADO = { ok: true, pode_avancar: true, terminal: true, status_processamento: 'CONCLUIDO', origem: 'VIO_API_BR', motivo_usuario: null };
const reprovado = (m) => ({ ok: false, pode_avancar: false, terminal: true, status_processamento: 'CONCLUIDO', origem: 'NAO_VALIDADO', motivo_usuario: m });
const futuro422 = (doc, extra) => ({ status: 422, corpo: { sucesso: false, erro: 'CRLV exercicio futuro', codigo: 'CRLV_EXERCICIO_FUTURO', dados: Object.assign({ exercicio_informado: 2030, exercicio_atual: 2026 }, doc === 'crlv_reboque' ? { documento: 'crlv_reboque' } : {}, extra || {}) } });
const vencidoGravadoValido422 = (extra) => ({ status: 422, corpo: { sucesso: false, erro: 'CRLV vencido', codigo: 'CRLV_VENCIDO', dados: Object.assign({ exercicio_informado: 2024, exercicio_atual: 2026 }, extra) } });
const vencido422 = (doc) => ({ status: 422, corpo: { sucesso: false, erro: 'CRLV vencido', codigo: 'CRLV_VENCIDO', dados: Object.assign({ exercicio_informado: 2024, exercicio_atual: 2026 }, doc === 'crlv_reboque' ? { documento: 'crlv_reboque' } : {}) } });

const modalInfo = (pg) => pg.evaluate(() => {
    const f = document.getElementById('modalFundo');
    const c = document.getElementById('modalCaixa');
    const btns = [...c.querySelectorAll('button')];
    return {
        aberto: f.classList.contains('aberto'),
        texto: c.textContent,
        botoes: btns.map((b) => ({ id: b.id, texto: b.textContent.trim(), h: Math.round(b.getBoundingClientRect().height), bg: getComputedStyle(b).backgroundColor, cor: getComputedStyle(b).color, estoura: b.scrollWidth > b.clientWidth + 1 || b.getBoundingClientRect().right > window.innerWidth + 1 || b.getBoundingClientRect().left < -1 })),
        rolagemH: document.documentElement.scrollWidth > window.innerWidth + 1,
        caixaDentro: (() => { const r = c.getBoundingClientRect(); return r.left >= -1 && r.right <= window.innerWidth + 1; })(),
    };
});

const CAMERA_SIMULADA = () => {
    const md = navigator.mediaDevices;
    md.enumerateDevices = async () => [{ kind: 'videoinput', deviceId: 'cam-simulada', label: 'Camera simulada', groupId: 'g' }];
    md.getUserMedia = async () => {
        const c = document.createElement('canvas');
        c.width = 640; c.height = 480;
        const x = c.getContext('2d');
        const t = setInterval(() => { x.fillStyle = '#' + Math.floor(Math.random() * 0xffffff).toString(16).padStart(6, '0'); x.fillRect(0, 0, 640, 480); }, 50);
        const stream = c.captureStream(20);
        stream.getTracks().forEach((tr) => { const parar = tr.stop.bind(tr); tr.stop = () => { clearInterval(t); parar(); }; });
        return stream;
    };
};
let B, pg;
let vpAtual = { width: 768, height: 1366 };
const erros = [];
const novaPagina = async () => {
    const p = await B.newPage();
    await p.evaluateOnNewDocument(CAMERA_SIMULADA);
    await p.setViewport(vpAtual);
    p.on('pageerror', (e) => erros.push(e.message));
    await p.goto(`http://127.0.0.1:${srv.address().port}/`);
    return p;
};
const fecharPagina = async (p) => {
    await p.evaluate(() => { try { pararCamera(); } catch (e) {} }).catch(() => null);
    await esp(200);
    await p.close();
};

const lancar = () => puppeteer.launch({ executablePath: process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined), headless: 'new', args: ['--no-sandbox'] });

async function preparar(_p, fluxo, doc, extra) {
    if (pg) await fecharPagina(pg);
    pg = await novaPagina();
    chamadas.length = 0;
    cfg.prefixo = fluxo;
    cfg.salvar = [];
    cfg.iniciar = APROVADO;
    await pg.evaluate((fluxo, doc, extra) => {
        iniciarApp();
        state.idAtendimento = 7;
        state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento';
        state.placa = 'ABC1D23';
        state[fluxo] = Object.assign(fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio(), { exigeCarreta: doc === 'crlv_reboque' }, extra || {});
        state.dados = { motorista_nome: 'JOAO DA SILVA', motorista_cpf: '11144477735', cnh_validade: '31/12/2035', crlv_ano: '2024', crlv_uf: 'SP', crlv_rntc: '12345678', crlv_tipo_veiculo: 'CAMINHAO', numero: 'OC-1', cliente_nome: 'CLIENTE QA', reboque_placa: 'XYZ1A23', reboque_ano: '2024', reboque_uf: 'MG', exige_carreta: doc === 'crlv_reboque' ? '1' : '0', placa_reboque: 'XYZ1A23' };
        window.lerQrEmVariosFrames = async () => ({ toDataURL: () => 'data:image/jpeg;base64,QUJD' });
        fecharModal();
    }, fluxo, doc, extra);
}

const esperarCamera = (pg, fluxo) => pg.waitForFunction((f) => { const v = document.getElementById(f + 'CamVideo'); const bt = document.getElementById(f + 'CamBtnCapturar'); return !!v && !!v.srcObject && !!bt && !bt.disabled; }, { polling: 100, timeout: 8000 }, fluxo);

const botaoTexto = (m, re) => m.botoes.find((b) => re.test(b.texto));

(async () => {
    await new Promise((r) => srv.listen(0, '127.0.0.1', r));
    B = await lancar();

    for (const fluxo of ['exp', 'rec']) {
        for (const doc of ['crlv', 'crlv_reboque']) {
            const V = `${fluxo}/${doc}`;

            await preparar(pg, fluxo, doc);
            await pg.evaluate((fluxo, doc) => { state.tela = fluxo + '_aguarde_documentos'; state[fluxo].motivos[doc] = 'crlv_vencido'; abrirModalReprovacaoDocumento(fluxo, doc); }, fluxo, doc);
            let m = await modalInfo(pg);
            ok(m.aberto && /vencido/.test(m.texto), `${V} QR: alerta de CRLV vencido aberto`);
            ok(!!botaoTexto(m, /Tenho o documento atualizado/) && /escanear novamente/i.test(botaoTexto(m, /Tenho o documento/).texto), `${V} QR: botao "Tenho o documento atualizado - escanear novamente"`);
            ok(!/Corrigir data/.test(m.texto) && !/Preencher manualmente/.test(m.texto) && !/Escanear novamente</.test(m.texto), `${V} QR: sem opcao de editar/preencher manual`);
            ok(!!botaoTexto(m, /guichê da Portaria/) && /Encerrar/.test(botaoTexto(m, /guichê/).texto), `${V} QR: opcao de ir ao balcao/guiche mantida`);
            ok(/dirija-se ao balcão/.test(m.texto), `${V} QR: texto orienta o balcao`);
            ok(m.botoes.length === 2 && m.botoes.every((x) => x.h >= 64 && x.bg !== 'rgba(0, 0, 0, 0)' && x.bg !== 'transparent'), `${V} QR: 2 botoes grandes com cor solida (${m.botoes.map((x) => x.h + ':' + x.bg)})`);

            await pg.waitForSelector('#btnCrlvReescanear', { visible: true, timeout: 8000 });
            await pg.evaluate(() => document.getElementById('btnCrlvReescanear').click());
            await esperarCamera(pg, fluxo);
            const r1 = await pg.evaluate((fluxo, doc) => ({ tela: state.tela, ree: state[fluxo].reescaneio[doc], tent: state[fluxo].qrTentativas[doc], modal: document.getElementById('modalFundo').classList.contains('aberto'), retomada: state[fluxo].retomadaConfirmacao || null, srcObj: !!(document.getElementById(fluxo + 'CamVideo') || {}).srcObject, btn: !!document.getElementById(fluxo + 'CamBtnCapturar') }), fluxo, doc);
            ok(r1.tela === `${fluxo}_${doc}_qr` && r1.ree === true && r1.tent === 1 && !r1.modal && r1.retomada === null, `${V} QR: reabre a captura do documento correto (${JSON.stringify(r1)})`);
            ok(r1.srcObj && r1.btn, `${V} QR: camera simulada reaberta (video com stream)`);
            ok(!acoes().includes('preencher-manual'), `${V} QR: nenhuma chamada de preencher-manual`);

            await preparar(pg, fluxo, doc, { qrTentativas: { cnh: 0, crlv: 2, crlv_reboque: 2 } });
            await pg.evaluate((fluxo, doc) => { state.tela = fluxo + '_aguarde_documentos'; state[fluxo].motivos[doc] = 'crlv_vencido'; abrirModalReprovacaoDocumento(fluxo, doc); }, fluxo, doc);
            m = await modalInfo(pg);
            ok(m.aberto && !botaoTexto(m, /Tenho o documento/) && !/Preencher manualmente/.test(m.texto) && m.botoes.length === 1 && /guichê/.test(m.botoes[0].texto), `${V} QR: tentativas esgotadas -> so o balcao (${m.botoes.map((x) => x.texto)})`);
            ok(/Para continuar, dirija-se ao balcão/.test(m.texto), `${V} QR: esgotado, texto so orienta o balcao`);

            await preparar(pg, fluxo, doc);
            await pg.evaluate((fluxo, doc) => { state.tela = fluxo + '_aguarde_documentos'; state[fluxo].motivos[doc] = 'placa_divergente'; abrirModalReprovacaoDocumento(fluxo, doc); }, fluxo, doc);
            m = await modalInfo(pg);
            ok(!!botaoTexto(m, /^Escanear novamente$/) && !!botaoTexto(m, /Preencher manualmente/) && !!botaoTexto(m, /Cancelar atendimento/), `${V} outro motivo (placa divergente): escanear + manual + cancelar mantidos`);

            await preparar(pg, fluxo, doc);
            await pg.evaluate((fluxo, doc) => { state.tela = fluxo + '_aguarde_documentos'; state[fluxo].motivos[doc] = 'crlv_exercicio_futuro'; abrirModalReprovacaoDocumento(fluxo, doc); }, fluxo, doc);
            m = await modalInfo(pg);
            ok(m.aberto && /maior que o exercício atual/.test(m.texto) && !!botaoTexto(m, /Tenho o documento atualizado/) && /escanear novamente/i.test(botaoTexto(m, /Tenho o documento/).texto) && !!botaoTexto(m, /guichê da Portaria/), `${V} QR: exercicio futuro oferece reescanear e balcao`);
            ok(!/Corrigir data/.test(m.texto) && !/Preencher manualmente/.test(m.texto) && m.botoes.length === 2 && m.botoes.every((x) => x.h >= 64 && x.bg !== 'rgba(0, 0, 0, 0)'), `${V} QR: exercicio futuro sem corrigir data/manual, 2 botoes grandes solidos`);
            ok(/dirija-se ao balcão/.test(m.texto), `${V} QR: exercicio futuro orienta o balcao`);
            await pg.waitForSelector('#btnCrlvReescanear', { visible: true, timeout: 8000 });
            await pg.evaluate(() => document.getElementById('btnCrlvReescanear').click());
            await esperarCamera(pg, fluxo);
            const rf = await pg.evaluate((fluxo, doc) => ({ tela: state.tela, ree: state[fluxo].reescaneio[doc], tent: state[fluxo].qrTentativas[doc] }), fluxo, doc);
            ok(rf.tela === `${fluxo}_${doc}_qr` && rf.ree === true && rf.tent === 1, `${V} QR: futuro -> reescanear abre o QR do documento correto (${JSON.stringify(rf)})`);
            await preparar(pg, fluxo, doc, { qrTentativas: { cnh: 0, crlv: 2, crlv_reboque: 2 } });
            await pg.evaluate((fluxo, doc) => { state.tela = fluxo + '_aguarde_documentos'; state[fluxo].motivos[doc] = 'crlv_exercicio_futuro'; abrirModalReprovacaoDocumento(fluxo, doc); }, fluxo, doc);
            m = await modalInfo(pg);
            ok(m.botoes.length === 1 && /guichê/.test(m.botoes[0].texto) && /Para continuar, dirija-se ao balcão/.test(m.texto), `${V} QR: futuro com tentativas esgotadas -> so o balcao`);

            await preparar(pg, fluxo, doc);
            await pg.evaluate((fluxo, doc) => {
                state.tela = fluxo + '_' + doc + '_manual';
                const f = window[(fluxo === 'exp' ? 'telaExp' : 'telaRec') + (doc === 'crlv' ? 'CrlvManual' : 'CrlvReboqueManual')];
                document.getElementById('tela').innerHTML = f();
                alertarCrlvVencidoManual(doc, { motivo_usuario: 'crlv_vencido', exercicio_informado: 2020, exercicio_atual: 2026 }, fluxo);
            }, fluxo, doc);
            m = await modalInfo(pg);
            const statusManual = await pg.evaluate((fluxo) => document.getElementById(fluxo + 'ManualStatus').textContent, fluxo);
            ok(!!botaoTexto(m, /Tenho o documento atualizado/) && !!botaoTexto(m, /guichê/) && !/Corrigir data/.test(m.texto), `${V} manual: vencido oferece reescanear e balcao, sem corrigir data`);
            ok(statusManual === 'O CRLV informado está vencido.', `${V} manual: texto de status neutro (${statusManual})`);
            await pg.waitForSelector('#btnCrlvReescanear', { visible: true, timeout: 8000 });
            await pg.evaluate(() => document.getElementById('btnCrlvReescanear').click());
            await esperarCamera(pg, fluxo);
            const r2 = await pg.evaluate((fluxo, doc) => ({ tela: state.tela, ree: state[fluxo].reescaneio[doc], srcObj: !!(document.getElementById(fluxo + 'CamVideo') || {}).srcObject }), fluxo, doc);
            ok(r2.tela === `${fluxo}_${doc}_qr` && r2.ree === true && r2.srcObj, `${V} manual: reescanear volta ao QR com camera (${JSON.stringify(r2)})`);

            await preparar(pg, fluxo, doc, { qrTentativas: { cnh: 0, crlv: 3, crlv_reboque: 3 } });
            await pg.evaluate((fluxo, doc) => {
                state.tela = fluxo + '_' + doc + '_manual';
                alertarCrlvVencidoManual(doc, { motivo_usuario: 'crlv_vencido' }, fluxo);
            }, fluxo, doc);
            m = await modalInfo(pg);
            ok(!botaoTexto(m, /Tenho o documento/) && m.botoes.length === 1 && /guichê/.test(m.botoes[0].texto), `${V} manual: tentativas esgotadas -> so o balcao`);

            await preparar(pg, fluxo, doc);
            await pg.evaluate((fluxo, doc) => {
                state.tela = fluxo + '_' + doc + '_manual';
                const f = window[(fluxo === 'exp' ? 'telaExp' : 'telaRec') + (doc === 'crlv' ? 'CrlvManual' : 'CrlvReboqueManual')];
                document.getElementById('tela').innerHTML = f();
                alertarCrlvVencidoManual(doc, { motivo_usuario: 'crlv_exercicio_futuro' }, fluxo);
            }, fluxo, doc);
            m = await modalInfo(pg);
            const statusFuturo = await pg.evaluate((fluxo) => document.getElementById(fluxo + 'ManualStatus').textContent, fluxo);
            ok(!!botaoTexto(m, /Tenho o documento atualizado/) && !!botaoTexto(m, /guichê/) && !/Corrigir data/.test(m.texto) && m.botoes.length === 2, `${V} manual: exercicio futuro oferece reescanear e balcao, sem corrigir data`);
            ok(statusFuturo === 'O exercício do CRLV é maior que o ano atual.', `${V} manual: texto de status do futuro neutro (${statusFuturo})`);
            await pg.evaluate(() => document.getElementById('btnCrlvReescanear').click());
            await esperarCamera(pg, fluxo);
            const rm = await pg.evaluate((fluxo, doc) => ({ tela: state.tela, ree: state[fluxo].reescaneio[doc] }), fluxo, doc);
            ok(rm.tela === `${fluxo}_${doc}_qr` && rm.ree === true, `${V} manual: futuro -> reescanear volta ao QR (${JSON.stringify(rm)})`);

            await preparar(pg, fluxo, doc);
            await pg.evaluate((fluxo, doc) => { document.getElementById('tela').innerHTML = ''; ir(fluxo + '_confirma'); }, fluxo, doc);
            await pg.waitForSelector('.conf-confirmar', { timeout: 8000 });
            cfg.salvar = [vencido422(doc), { status: 200, corpo: { sucesso: true, dados: {} } }];
            await pg.evaluate(() => { document.getElementById('confCrlvAno').value = '2024'; });
            await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
            await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
            m = await modalInfo(pg);
            ok(m.aberto && /vencido/.test(m.texto) && !!botaoTexto(m, /Tenho o documento atualizado/) && !!botaoTexto(m, /guichê/) && !/Corrigir data/.test(m.texto), `${V} confirmacao: 422 vencido mostra reescanear e balcao, sem corrigir data`);
            ok(/fora do prazo de licenciamento \(exercício atual: 2026\)/.test(m.texto), `${V} confirmacao: texto do exercicio mantido`);

            await pg.waitForSelector('#btnCrlvReescanear', { visible: true, timeout: 8000 });
            ok(doc === 'crlv' ? await pg.evaluate(() => document.getElementById('confCrlvAno').value === '2024') : true, `${V} confirmacao: 422 vencido sem ano gravado valido nao mexe no campo`);
            await pg.evaluate(() => document.getElementById('btnCrlvReescanear').click());
            await esperarCamera(pg, fluxo);
            const r3 = await pg.evaluate((fluxo, doc) => ({ tela: state.tela, retomada: state[fluxo].retomadaConfirmacao || null, srcObj: !!(document.getElementById(fluxo + 'CamVideo') || {}).srcObject }), fluxo, doc);
            ok(r3.tela === `${fluxo}_${doc}_qr` && r3.retomada === doc && r3.srcObj, `${V} confirmacao: reabre QR do documento correto com camera (${JSON.stringify(r3)})`);

            await pg.evaluate((fluxo) => document.getElementById(fluxo + 'CamBtnCapturar').click(), fluxo);
            await pg.waitForFunction((t) => state.tela === t && !!document.querySelector('.conf-confirmar'), { polling: 100, timeout: 10000 }, fluxo + '_confirma');
            const r4 = await pg.evaluate((fluxo, doc) => ({ tela: state.tela, retomada: state[fluxo].retomadaConfirmacao || null, ano: (document.getElementById('confCrlvAno') || {}).value, modal: document.getElementById('modalFundo').classList.contains('aberto'), origem: state[fluxo][doc + 'Origem'] }), fluxo, doc);
            const ac = acoes();
            const ini = chamadas.find((c) => c.acao === 'iniciar-processamento');
            ok(ini && ini.corpo.tipo === doc && ini.corpo.id_atendimento === 7, `${V} confirmacao: iniciar-processamento do documento certo (${ini && ini.corpo.tipo})`);
            ok(r4.tela === `${fluxo}_confirma` && r4.retomada === null && !r4.modal, `${V} confirmacao: aprovado volta a CONFIRMACAO (${JSON.stringify(r4)})`);
            ok(ac.includes('avancar-etapa-documentos') && !ac.includes('preencher-manual') && !ac.some((a) => a === 'status-processamento'), `${V} confirmacao: usa avancar-etapa-documentos, sem manual nem polling de outros docs (${ac})`);
            ok(!ac.slice(ac.indexOf('iniciar-processamento')).includes('salvar-tipo-talent') && ac.indexOf('avancar-etapa-documentos') > ac.indexOf('iniciar-processamento'), `${V} confirmacao: ordem 422 -> iniciar -> avancar`);
            ok(r4.ano === '2026', `${V} confirmacao: ano do CRLV atualizado a partir do documento (${r4.ano})`);

            await pg.waitForSelector('.conf-confirmar', { timeout: 8000 });
            await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
            await pg.waitForFunction((t) => state.tela === t, { polling: 100, timeout: 10000 }, fluxo + '_ajudante').catch(() => null);
            const r5 = await pg.evaluate(() => state.tela);
            ok(r5 === `${fluxo}_ajudante`, `${V} confirmacao: salvar-etapa 200 segue para ajudante (${r5})`);
            ok(acoes().filter((a) => a === 'salvar-etapa').length === 2, `${V} confirmacao: salvar-etapa chamado 2x (422 e 200)`);

            await preparar(pg, fluxo, doc);
            await pg.evaluate((fluxo, doc) => { ir(fluxo + '_confirma'); }, fluxo, doc);
            await pg.waitForSelector('.conf-confirmar', { timeout: 8000 });
            cfg.salvar = [vencido422(doc)];
            cfg.iniciar = reprovado('placa_divergente');
            await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
            await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
            await pg.waitForSelector('#btnCrlvReescanear', { visible: true, timeout: 8000 });
            await pg.evaluate(() => document.getElementById('btnCrlvReescanear').click());
            await esperarCamera(pg, fluxo);
            await pg.evaluate((fluxo) => document.getElementById(fluxo + 'CamBtnCapturar').click(), fluxo);
            await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
            m = await modalInfo(pg);
            const telaFalha = await pg.evaluate(() => state.tela);
            ok(telaFalha === `${fluxo}_aguarde_documentos` && m.aberto && /não aprovado/.test(m.texto), `${V} reescaneio reprovado por outro motivo: modal de reprovacao (${telaFalha})`);
            ok(!!botaoTexto(m, /^Escanear novamente$/) && !!botaoTexto(m, /Cancelar atendimento/), `${V} reescaneio reprovado: escanear novamente e cancelar`);
            ok(doc === 'crlv_reboque' ? !!botaoTexto(m, /Preencher manualmente/) : !botaoTexto(m, /Preencher manualmente/), `${V} reescaneio reprovado: manual so onde o backend aceita (${m.botoes.map((x) => x.texto)})`);

            await preparar(pg, fluxo, doc, { retomadaConfirmacao: doc });
            cfg.iniciar = reprovado('crlv_vencido');
            await pg.evaluate((fluxo, doc) => { reescanearDocumento(fluxo, doc); }, fluxo, doc);
            await esperarCamera(pg, fluxo);
            await pg.evaluate((fluxo) => document.getElementById(fluxo + 'CamBtnCapturar').click(), fluxo);
            await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
            m = await modalInfo(pg);
            ok(m.aberto && /vencido/.test(m.texto) && !!botaoTexto(m, /Tenho o documento atualizado/) && !!botaoTexto(m, /guichê/), `${V} reescaneio ainda vencido: alerta com nova tentativa e balcao`);

            await preparar(pg, fluxo, doc);
            await pg.evaluate((fluxo) => { ir(fluxo + '_confirma'); }, fluxo);
            await pg.waitForSelector('.conf-confirmar', { timeout: 8000 });
            cfg.salvar = [futuro422(doc)];
            await pg.evaluate(() => { document.getElementById('confCrlvAno').value = '2030'; });
            await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
            await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
            m = await modalInfo(pg);
            ok(m.aberto && /maior que o exercício atual/.test(m.texto) && !!botaoTexto(m, /Tenho o documento atualizado/) && !!botaoTexto(m, /guichê/) && !/Corrigir data/.test(m.texto) && m.botoes.length === 2, `${V} confirmacao: 422 futuro mostra reescanear e balcao, sem corrigir data`);
            await pg.evaluate(() => document.getElementById('btnCrlvReescanear').click());
            await esperarCamera(pg, fluxo);
            const rcf = await pg.evaluate((fluxo, doc) => ({ tela: state.tela, retomada: state[fluxo].retomadaConfirmacao || null }), fluxo, doc);
            ok(rcf.tela === `${fluxo}_${doc}_qr` && rcf.retomada === doc, `${V} confirmacao: futuro -> reescanear abre o QR do documento correto (${JSON.stringify(rcf)})`);

            if (doc === 'crlv') {
                for (const [rotulo, codigo422] of [['vencido', (e) => vencidoGravadoValido422(e)], ['futuro', (e) => futuro422('crlv', e)]]) {
                    await preparar(pg, fluxo, doc);
                    await pg.evaluate((fluxo) => { ir(fluxo + '_confirma'); }, fluxo);
                    await pg.waitForSelector('.conf-confirmar', { timeout: 8000 });
                    chamadas.length = 0;
                    cfg.salvar = [codigo422({ ano_gravado_valido: true, ano_gravado: 2026 }), { status: 200, corpo: { sucesso: true, dados: {} } }];
                    await pg.evaluate(() => { document.getElementById('confCrlvAno').value = '2030'; });
                    await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
                    await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
                    m = await modalInfo(pg);
                    const campoRest = await pg.evaluate(() => document.getElementById('confCrlvAno').value);
                    ok(campoRest === '2026', `${V} ano editado ${rotulo} + gravado valido: campo restaurado para 2026 (${campoRest})`);
                    ok(/O ano informado está fora do prazo\. Voltamos ao ano do documento: 2026\./.test(m.texto), `${V} ${rotulo}: mensagem curta e clara (${m.texto.trim()})`);
                    ok(m.botoes.length === 1 && /Continuar/.test(m.botoes[0].texto) && m.botoes[0].h >= 64 && m.botoes[0].bg !== 'rgba(0, 0, 0, 0)' && !m.botoes[0].estoura && !m.rolagemH && m.caixaDentro, `${V} ${rotulo}: um botao Continuar grande e solido, sem estouro (${m.botoes.map((x) => x.texto + ':' + x.h)})`);
                    ok(!/escanear novamente/i.test(m.texto) && !/guichê/.test(m.texto) && !/Corrigir data/.test(m.texto), `${V} ${rotulo}: sem reescaneio, sem balcao, sem corrigir data`);
                    ok(!acoes().includes('iniciar-processamento') && !acoes().includes('status-processamento') && !acoes().includes('cancelar') && !acoes().includes('preencher-manual'), `${V} ${rotulo}: nenhuma chamada de reescaneio/cancelar/manual (${acoes()})`);
                    await pg.evaluate(() => document.getElementById('btnAnoCrlvContinuar').click());
                    const fechado = await pg.evaluate(() => !document.getElementById('modalFundo').classList.contains('aberto'));
                    const telaAntes = await pg.evaluate(() => state.tela);
                    ok(fechado && telaAntes === `${fluxo}_confirma`, `${V} ${rotulo}: Continuar fecha o aviso e permanece na confirmacao (${telaAntes})`);
                    await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
                    await pg.waitForFunction((t) => state.tela === t, { polling: 100, timeout: 10000 }, fluxo + '_ajudante').catch(() => null);
                    const sal = chamadas.filter((c) => c.acao === 'salvar-etapa');
                    ok(sal.length === 2 && String(sal[1].corpo.dados.crlv_ano) === '2026' && (await pg.evaluate(() => state.tela)) === `${fluxo}_ajudante`, `${V} ${rotulo}: segundo envio leva o ano 2026 e segue para o ajudante`);
                }

                for (const forjado of [{ ano_gravado_valido: false, ano_gravado: 2026 }, { ano_gravado_valido: true }, { ano_gravado_valido: true, ano_gravado: '2026' }, { ano_gravado_valido: true, ano_gravado: 0 }, { ano_gravado_valido: 'true', ano_gravado: 2026 }]) {
                    await preparar(pg, fluxo, doc);
                    await pg.evaluate((fluxo) => { ir(fluxo + '_confirma'); }, fluxo);
                    await pg.waitForSelector('.conf-confirmar', { timeout: 8000 });
                    cfg.salvar = [vencidoGravadoValido422(forjado)];
                    await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
                    await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
                    m = await modalInfo(pg);
                    ok(!!botaoTexto(m, /Tenho o documento atualizado/) && !!botaoTexto(m, /guichê/) && !/Voltamos ao ano/.test(m.texto) && (await pg.evaluate(() => document.getElementById('confCrlvAno').value)) === '2024', `${V} indicacao incompleta/invalida (${JSON.stringify(forjado)}): segue o fluxo de reescaneio`);
                }
            } else {
                await preparar(pg, fluxo, doc);
                await pg.evaluate((fluxo) => { ir(fluxo + '_confirma'); }, fluxo);
                await pg.waitForSelector('.conf-confirmar', { timeout: 8000 });
                cfg.salvar = [vencidoGravadoValido422({ documento: 'crlv_reboque', ano_gravado_valido: true, ano_gravado: 2026 })];
                await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
                await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
                m = await modalInfo(pg);
                ok(!!botaoTexto(m, /Tenho o documento atualizado/) && !/Voltamos ao ano/.test(m.texto), `${V} carreta: ano vem do banco, a indicacao do cavalo nunca restaura campo (comportamento atual mantido)`);
            }

            await preparar(pg, fluxo, doc, { qrTentativas: { cnh: 0, crlv: 2, crlv_reboque: 2 } });
            await pg.evaluate((fluxo, doc) => { ir(fluxo + '_confirma'); }, fluxo, doc);
            await pg.waitForSelector('.conf-confirmar', { timeout: 8000 });
            cfg.salvar = [vencido422(doc)];
            await pg.evaluate(() => document.querySelector('.conf-confirmar').click());
            await pg.waitForFunction(() => document.getElementById('modalFundo').classList.contains('aberto'), { polling: 100, timeout: 10000 });
            m = await modalInfo(pg);
            ok(m.aberto && !botaoTexto(m, /Tenho o documento/) && m.botoes.length === 1 && /guichê/.test(m.botoes[0].texto), `${V} confirmacao: tentativas esgotadas -> so o balcao`);
            await pg.evaluate(() => document.getElementById('btnCrlvEncerrar').click());
            for (let t = 0; t < 50 && !acoes().includes('cancelar'); t++) await esp(100);
            ok(acoes().includes('cancelar'), `${V} confirmacao: balcao cancela o atendimento e volta ao inicio`);
        }
    }

    await preparar(pg, 'exp', 'crlv');
    for (const vp of [{ width: 768, height: 1366 }, { width: 1152, height: 1846 }, { width: 768, height: 1024 }]) {
        vpAtual = vp;
        await esp(150);
        for (const doc of ['crlv', 'crlv_reboque']) {
            await preparar(pg, 'exp', doc);
            await pg.evaluate((doc) => { state.tela = 'exp_aguarde_documentos'; state.exp.motivos[doc] = 'crlv_vencido'; abrirModalReprovacaoDocumento('exp', doc); }, doc);
            const m = await modalInfo(pg);
            const alt = m.botoes.map((x) => x.h);
            ok(!m.rolagemH && m.caixaDentro && m.botoes.every((x) => !x.estoura), `${vp.width}x${vp.height} ${doc}: alerta sem estouro horizontal (${JSON.stringify(m.botoes.map((x) => x.estoura))})`);
            ok(alt.every((h) => h >= (vp.width >= 1000 ? 88 : 64)), `${vp.width}x${vp.height} ${doc}: botoes grandes (${alt})`);
            const cores = m.botoes.map((x) => x.bg);
            ok(cores[0] === 'rgb(1, 121, 173)' && cores[1] === 'rgb(163, 45, 45)' && m.botoes[1].cor === 'rgb(255, 255, 255)', `${vp.width}x${vp.height} ${doc}: mesma identidade (azul/vermelho solidos) (${cores})`);
        }
    }
    await fecharPagina(pg);

    ok(erros.length === 0, 'sem excecoes na pagina ' + erros.join(';'));

    const { execFileSync } = require('child_process');
    let diff = '';
    try { diff = execFileSync('git', ['diff', 'HEAD', '-U0', '--', 'public/totem/assets/app.js', 'app/Controller/DocumentoController.php', 'app/Dao/AtendimentoDao.php'], { cwd: RAIZ, encoding: 'utf8', maxBuffer: 1 << 26 }); } catch (e) { diff = ''; }
    const novas = diff.split('\n').filter((l) => l.startsWith('+') && !l.startsWith('+++')).map((l) => l.slice(1));
    const comentarios = novas.filter((l) => /^\s*\/\//.test(l) || /\/\*/.test(l) || /(^|[^:'"\w])\/\/\s/.test(l) || /\s\/\/\S/.test(l.replace(/https?:\/\/\S+/g, '')));
    ok(diff !== '' && comentarios.length === 0, `sem comentarios adicionados (${comentarios.slice(0, 3).join(' | ')})`);
    const fonte = fs.readFileSync(path.join(A, 'app.js'), 'utf8');
    ok(!fonte.includes('\r'), 'app.js em LF');
    try { execFileSync(process.execPath, ['--check', path.join(A, 'app.js')]); ok(true, 'sintaxe'); } catch (e) { ok(false, 'node --check app.js'); }

    console.log(`crlv_vencido_reescaneio: ${passou + falhou} verificacoes, ${falhou} falhas`);
    await B.close(); srv.close();
    process.exit(falhou ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
