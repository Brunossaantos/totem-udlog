// Front do campo "Numero da CNH (opcional)": CNH manual (Expedicao e Recebimento) e tela "Confirme os dados".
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

    const dadosConf = (extra) => Object.assign({ motorista_nome: 'JOAO DA SILVA', motorista_cpf: '11144477735', cnh_validade: '2035-12-31', crlv_ano: '2026', crlv_uf: 'SP', crlv_rntc: '12345678', crlv_tipo_veiculo: 'CAMINHAO', numero: 'OC1', cliente_nome: 'ACME', cnh_numero: '' }, extra);

    // ---- CNH manual (Exp e Rec) ----
    for (const fluxo of ['exp', 'rec']) {
        const id = fluxo + 'ManualCnhNumero';
        const info = await pg.evaluate((fluxo, id) => {
            state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento'; state.placa = 'ABC1D23';
            state[fluxo] = fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio();
            state.tela = fluxo + '_cnh_manual'; renderTela();
            const el = document.getElementById(id);
            const lab = el && el.closest('.campo') && el.closest('.campo').querySelector('label');
            const antes = el ? el.value : null;
            el.value = 'AB-12 3.4x5/67890123456789012345678';
            aplicarFiltroEntrada(el, 'cnhNumero');
            return { existe: !!el, rotulo: lab && lab.textContent, inputmode: el.getAttribute('inputmode'), maxlength: el.getAttribute('maxlength'), oninput: el.getAttribute('oninput'), antes, filtrado: el.value, ordem: [...document.querySelectorAll('#tela .campo input')].map((i) => i.id) };
        }, fluxo, id);
        ok(info.existe && info.rotulo === 'Número da CNH (opcional)', `${fluxo} manual: campo "Número da CNH (opcional)" (${info.rotulo})`);
        ok(info.inputmode === 'numeric' && info.maxlength === '20' && /cnhNumero/.test(info.oninput || ''), `${fluxo} manual: teclado numerico, maxlength 20 e filtro cnhNumero`);
        ok(info.antes === '', `${fluxo} manual: comeca vazio`);
        ok(info.filtrado === '12345678901234567890' && /^\d{1,20}$/.test(info.filtrado), `${fluxo} manual: filtro deixa so digitos e corta em 20 (${info.filtrado})`);
        ok(info.ordem.join() === `${fluxo}ManualCnhNome,${fluxo}ManualCnhCpf,${fluxo}ManualCnhValidade,${id}`, `${fluxo} manual: campo depois da validade (${info.ordem})`);

        const conf = fluxo === 'exp' ? 'expConfirmarCnhManual' : 'recConfirmarCnhManual';
        const preencher = (numero) => pg.evaluate(async (fluxo, conf, numero) => {
            window.ir = (t) => { state.tela = t; };
            state.idAtendimento = 3;
            state[fluxo] = fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio();
            state.tela = fluxo + '_cnh_manual'; renderTela();
            const set = (sufixo, v) => { const el = document.getElementById(fluxo + 'ManualCnh' + sufixo); el.value = v; el.dispatchEvent(new Event('input')); };
            set('Nome', 'JOAO DA SILVA'); set('Cpf', '11144477735'); set('Validade', '31122035'); set('Numero', numero);
            await window[conf]();
        }, fluxo, conf, numero);

        chamadas.length = 0;
        await preencher('04123456789');
        let pm = chamadas.find((c) => c.acao === 'preencher-manual');
        ok(pm && pm.corpo.tipo === 'cnh' && pm.corpo.numero_cnh === '04123456789', `${fluxo} manual com numero: preencher-manual.numero_cnh string com zeros (${pm && JSON.stringify(pm.corpo)})`);
        chamadas.length = 0;
        await preencher('');
        pm = chamadas.find((c) => c.acao === 'preencher-manual');
        ok(pm && pm.corpo.numero_cnh === '' && pm.corpo.nome === 'JOAO DA SILVA' && pm.corpo.validade === '2035-12-31', `${fluxo} manual vazio: NAO bloqueia, envia numero_cnh '' (${pm && JSON.stringify(pm.corpo)})`);
        chamadas.length = 0;
        await preencher('ABC');
        pm = chamadas.find((c) => c.acao === 'preencher-manual');
        ok(pm && pm.corpo.numero_cnh === '', `${fluxo} manual: letras digitadas viram vazio (nunca enviadas)`);
    }

    // ---- confirmacao ----
    for (const fluxo of ['exp', 'rec']) {
        const r = await pg.evaluate((fluxo, d) => {
            state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento'; state.placa = 'ABC1D23';
            state[fluxo] = fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio();
            state.dados = d; state.tela = fluxo + '_confirma'; renderTela();
            const el = document.getElementById('confCnhNumero');
            const campo = el && el.closest('.conf-campo');
            const rot = campo && campo.querySelector('label');
            return {
                existe: !!el, rotulo: rot && rot.textContent.trim(), valor: el && el.value, placeholder: el && el.getAttribute('placeholder'), ariaReq: el && el.getAttribute('aria-required'),
                marca: !!(campo && campo.querySelector('.obrig-marca')), inputmode: el && el.getAttribute('inputmode'), maxlength: el && el.getAttribute('maxlength'),
                naLista: camposObrigatoriosConfirma().some((c) => c.id === 'confCnhNumero'),
                ordem: [...document.querySelectorAll('#confCpf, #confCnhValidade, #confCnhNumero')].map((e) => e.id),
            };
        }, fluxo, dadosConf({ cnh_numero: '00555123' }));
        ok(r.existe && r.valor === '00555123', `${fluxo} confirmacao: preenchido de dados_confirmacao.cnh_numero, zeros preservados (${r.valor})`);
        ok(r.rotulo === 'Número da CNH (opcional)' && !r.marca && !r.ariaReq && r.placeholder === null && !r.naLista, `${fluxo} confirmacao: opcional (sem asterisco/obrigatorio e fora de camposObrigatoriosConfirma) (${r.rotulo})`);
        ok(r.inputmode === 'numeric' && r.maxlength === '20', `${fluxo} confirmacao: numerico, maxlength 20`);
        ok(r.ordem.join() === 'confCpf,confCnhValidade,confCnhNumero', `${fluxo} confirmacao: campo depois da validade (${r.ordem})`);

        const confirmar = (numero, atribuir = true) => pg.evaluate(async (fluxo, d, numero, atribuir) => {
            window.ir = (t) => { state.tela = t; };
            state.idAtendimento = 4; state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento';
            state.dados = d; state.tela = fluxo + '_confirma'; renderTela();
            const el = document.getElementById('confCnhNumero');
            if (atribuir) { el.value = numero; el.dispatchEvent(new Event('input')); }
            await confirmarDados();
            return document.getElementById('confCnhNumero') ? document.getElementById('confCnhNumero').value : null;
        }, fluxo, dadosConf({ cnh_numero: '1234567' }), numero, atribuir);

        chamadas.length = 0;
        await confirmar('99887766554433', true);
        let se = chamadas.find((c) => c.acao === 'salvar-etapa');
        ok(se && se.corpo.dados.cnh_numero === '99887766554433' && se.corpo.etapa === 'confirmacao', `${fluxo} confirmacao: editado e enviado em dados.cnh_numero (${se && se.corpo.dados.cnh_numero})`);
        chamadas.length = 0;
        await confirmar('', true);
        se = chamadas.find((c) => c.acao === 'salvar-etapa');
        ok(se && se.corpo.dados.cnh_numero === '' && se.corpo.dados.motorista_cpf === '11144477735', `${fluxo} confirmacao: VAZIO nao bloqueia, envia '' (${se && JSON.stringify(se.corpo.dados.cnh_numero)})`);
        ok(!(await pg.evaluate(() => !!document.querySelector('#confCnhNumero.campo-invalido'))), `${fluxo} confirmacao: campo vazio nao marcado como invalido`);
        chamadas.length = 0;
        await confirmar('', false);
        se = chamadas.find((c) => c.acao === 'salvar-etapa');
        ok(se && se.corpo.dados.cnh_numero === '1234567', `${fluxo} confirmacao: sem editar, reenvia o numero ja existente (${se && se.corpo.dados.cnh_numero})`);
        chamadas.length = 0;
        await confirmar('12ab 34-56', true);
        se = chamadas.find((c) => c.acao === 'salvar-etapa');
        ok(se && /^\d*$/.test(se.corpo.dados.cnh_numero), `${fluxo} confirmacao: se letras passarem pelo campo, so digitos sao enviados (${se && se.corpo.dados.cnh_numero})`);
        const semNumero = await pg.evaluate((fluxo, d) => {
            delete d.cnh_numero; state.dados = d; state.tela = fluxo + '_confirma'; renderTela();
            return document.getElementById('confCnhNumero').value;
        }, fluxo, dadosConf({}));
        ok(semNumero === '', `${fluxo} confirmacao: dados_confirmacao sem cnh_numero -> campo vazio (${JSON.stringify(semNumero)})`);
    }

    // ---- layout (sem sobreposicao, dentro da tela) ----
    for (const vp of [{ width: 768, height: 1366 }, { width: 1152, height: 1920 }, { width: 600, height: 1366 }]) {
        await pg.setViewport(vp);
        await esp(100);
        const V = vp.width;
        const lay = await pg.evaluate((d) => {
            iniciarApp();
            const caixa = (el) => { const r = el.getBoundingClientRect(); return { l: r.left, t: r.top + scrollY, r: r.right, b: r.bottom + scrollY, w: r.width, h: r.height }; };
            const inter = (a, b) => a.l < b.r - 0.5 && b.l < a.r - 0.5 && a.t < b.b - 0.5 && b.t < a.b - 0.5;
            const res = {};
            for (const fluxo of ['exp', 'rec']) {
                state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento'; state.placa = 'ABC1D23';
                state[fluxo] = fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio();
                state.dados = d;
                state.tela = fluxo + '_cnh_manual'; renderTela();
                const ids = ['Nome', 'Cpf', 'Validade', 'Numero'].map((s) => fluxo + 'ManualCnh' + s);
                const els = ids.map((i) => document.getElementById(i));
                const cx = els.map((e) => caixa(e));
                const btn = caixa(document.getElementById(fluxo + 'ManualBtn'));
                let sobrepoe = false;
                for (let i = 0; i < cx.length; i++) { for (let j = i + 1; j < cx.length; j++) if (inter(cx[i], cx[j])) sobrepoe = true; if (inter(cx[i], btn)) sobrepoe = true; }
                res[fluxo + 'Manual'] = { sobrepoe, dentro: cx.every((c) => c.l >= 0 && c.r <= innerWidth), altNum: cx[3].h, altCpf: cx[1].h, larg: cx[3].w, cam: document.querySelectorAll('video, canvas').length };
                state.tela = fluxo + '_confirma'; renderTela();
                const campos = ['confMotorista', 'confCpf', 'confCnhValidade', 'confCnhNumero', 'confCrlvUf', 'confCrlvAno'].map((i) => caixa(document.getElementById(i)));
                let so2 = false;
                for (let i = 0; i < campos.length; i++) for (let j = i + 1; j < campos.length; j++) if (inter(campos[i], campos[j])) so2 = true;
                res[fluxo + 'Conf'] = { sobrepoe: so2, dentro: campos.every((c) => c.l >= 0 && c.r <= innerWidth), altNum: campos[3].h, altCpf: campos[1].h, largNum: campos[3].w, rolagemH: document.documentElement.scrollWidth <= innerWidth + 1 };
            }
            return res;
        }, dadosConf({ cnh_numero: '12345678901234567890' }));
        for (const fluxo of ['exp', 'rec']) {
            const m = lay[fluxo + 'Manual'], c = lay[fluxo + 'Conf'];
            ok(!m.sobrepoe && m.dentro, `${V} ${fluxo} CNH manual: 4 campos e botao sem sobreposicao e dentro da tela`);
            ok(m.cam === 0, `${V} ${fluxo} CNH manual: sem area de camera/video na tela (${m.cam})`);
            ok(Math.abs(m.altNum - m.altCpf) <= 1, `${V} ${fluxo} CNH manual: numero com a mesma altura do CPF (${m.altNum} x ${m.altCpf})`);
            ok(!c.sobrepoe && c.dentro && c.rolagemH, `${V} ${fluxo} confirmacao: campo do numero sem sobreposicao, dentro da tela e sem rolagem horizontal`);
            ok(Math.abs(c.altNum - c.altCpf) <= 1 && c.largNum > 100, `${V} ${fluxo} confirmacao: numero com altura do CPF e largura util (${c.altNum} x ${c.altCpf}; ${Math.round(c.largNum)}px)`);
        }
    }
    await pg.setViewport({ width: 768, height: 1366 });

    const fonte = fs.readFileSync(path.join(A, 'app.js'), 'utf8');
    ok(/cnhNumero: \(v\) => apenasDigitos\(v, 20\)/.test(fonte), 'filtro cnhNumero = so digitos, 20');
    ok(!/console\.(log|info|debug)\([^)]*(cnh_numero|numeroCnh|confCnhNumero)/.test(fonte), 'front nao escreve o numero da CNH no console');
    ok(!/(localStorage|sessionStorage)[^;\n]*(cnh_numero|numeroCnh)/.test(fonte), 'front nao grava o numero da CNH em storage do navegador');
    ok(erros.length === 0, `sem erros de JS na pagina (${erros.slice(0, 2)})`);

    await b.close(); srv.close();
    console.log(`cnh_numero_front: ${passou} verificacoes, ${falhou} falha(s)`);
    process.exit(falhou ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
