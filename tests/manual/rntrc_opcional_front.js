// RNTRC opcional na tela "Confirme os dados" (Exp e Rec): vazio nao bloqueia nem gera mensagem; preenchido e enviado. API mockada local.
// (base copiada de cnh_numero_front.js) Uso: node tests/manual/rntrc_opcional_front.js
// ref:: CNH manual (Expedicao e Recebimento) e tela "Confirme os dados".
// So digitos, maximo 20, opcional (vazio nao bloqueia), enviado como numero_cnh (preencher-manual) e cnh_numero
// (salvar-etapa confirmacao), preenchido a partir de dados_confirmacao.cnh_numero, sem sobreposicao de layout.
// API mockada por servidor HTTP local (nenhuma chamada externa). Uso: node tests/manual/cnh_numero_front.js
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) { puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer')); }
const A = path.join(__dirname, '..', '..', 'public', 'totem', 'assets');
const INDEX = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"></head><body data-totem-token="TESTE" data-totem-nome="qa"><div id="app"></div><script type="application/json" id="lgpd-termo-dados">{"versao":"t","hash":"t","texto":"t"}</script><script type="application/json" id="assets-versoes">{}</script><script src="/assets/app.js"></script></body></html>`;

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
            chamadas.push({ acao, corpo: JSON.parse(b || '{}') });
            res.setHeader('Content-Type', 'application/json');
            if (acao === 'preencher-manual') return res.end(JSON.stringify({ sucesso: true, dados: { pode_avancar: true } }));
            if (acao === 'avancar-etapa-documentos') return res.end(JSON.stringify({ sucesso: true, dados: { proxima_tela: 'x' } }));
            return res.end(JSON.stringify({ sucesso: true, dados: {} }));
        });
        return;
    }
    res.statusCode = 404; res.end('x');
});

const esp = (ms) => new Promise((r) => setTimeout(r, ms));
let passou = 0, falhou = 0;
const ok = (c, t) => { if (c) passou++; else { falhou++; console.log('FALHA: ' + t); } };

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
    const dados = { motorista_nome: 'JOAO DA SILVA', motorista_cpf: '11144477735', cnh_validade: '2035-12-31', crlv_ano: '2026', crlv_uf: 'SP', crlv_rntc: '', crlv_tipo_veiculo: 'CAMINHAO', numero: 'OC1', cliente_nome: 'ACME', cnh_numero: '' };
    for (const fluxo of ['exp', 'rec']) {
        const r = await pg.evaluate((fluxo, d) => {
            state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento'; state.placa = 'ABC1D23';
            state[fluxo] = fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio();
            state.dados = d; state.tela = fluxo + '_confirma'; renderTela();
            const el = document.getElementById('confCrlvRntc');
            const campo = el.closest('.conf-campo');
            return { rotulo: campo.querySelector('label').textContent.trim(), marca: !!campo.querySelector('.obrig-marca'), ariaReq: el.getAttribute('aria-required'), ph: el.getAttribute('placeholder'), ro: el.readOnly, naLista: camposObrigatoriosConfirma().some((c) => c.id === 'confCrlvRntc'), valida: validarCamposObrigatoriosConfirma() };
        }, fluxo, dados);
        ok(r.rotulo === 'RNTRC (opcional)' && !r.marca && !r.ariaReq && r.ph === null && !r.ro, `${fluxo}: RNTRC opcional, digitavel, sem asterisco/obrigatorio (${r.rotulo})`);
        ok(!r.naLista && !r.valida.includes('RNTRC'), `${fluxo}: fora da validacao de obrigatorios`);
        const conf = (valor) => pg.evaluate(async (fluxo, d, valor) => {
            window.ir = (t) => { state.tela = t; };
            state.idAtendimento = 4; state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento';
            state.dados = d; state.tela = fluxo + '_confirma'; renderTela();
            const el = document.getElementById('confCrlvRntc'); el.value = valor; el.dispatchEvent(new Event('input'));
            await confirmarDados();
            return { modal: !!document.querySelector('.modal-nao-continuar'), invalido: document.querySelectorAll('.campo-invalido,.erro-campo').length, tela: state.tela };
        }, fluxo, dados, valor);
        chamadas.length = 0;
        let x = await conf('');
        let se = chamadas.find((c) => c.acao === 'salvar-etapa');
        ok(se && se.corpo.etapa === 'confirmacao' && se.corpo.dados.crlv_rntc === '', `${fluxo}: vazio envia salvar-etapa com crlv_rntc '' (${se && JSON.stringify(se.corpo.dados.crlv_rntc)})`);
        ok(!x.modal && x.invalido === 0 && /_ajudante$/.test(x.tela), `${fluxo}: vazio sem mensagem, avanca (${x.tela})`);
        chamadas.length = 0;
        x = await conf('12345678');
        se = chamadas.find((c) => c.acao === 'salvar-etapa');
        ok(se && se.corpo.dados.crlv_rntc === '12345678' && /_ajudante$/.test(x.tela), `${fluxo}: preenchido envia o valor`);
    }
    ok(erros.length === 0, 'sem erros de pagina ' + erros.join('|'));
    await b.close(); srv.close();
    console.log(`rntrc_opcional_front: ${passou} ok, ${falhou} falha(s)`);
    process.exit(falhou ? 1 : 0);
})();
