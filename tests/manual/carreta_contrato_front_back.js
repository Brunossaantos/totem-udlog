// Contrato front<->back (carreta/tipo Talent): o app.js REAL le as respostas REAIS do backend, capturadas
// por teste_carreta_contrato_front_back.php (php-cgi + rota real, BD qa_). Nada e escrito a mao no
// payload: cada resposta e o corpo/status devolvido pelo PHP. Uso (via PHP): node carreta_contrato_front_back.js <capturas.json>
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) { puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer')); }
const A = path.join(__dirname, '..', '..', 'public', 'totem', 'assets');
const cap = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const INDEX = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><link rel="stylesheet" href="/assets/app.css"></head><body data-totem-token="TESTE" data-totem-nome="qa"><div id="app"></div><script type="application/json" id="lgpd-termo-dados">{"versao":"t","hash":"t","texto":"t"}</script><script type="application/json" id="assets-versoes">{}</script><script src="/assets/app.js"></script></body></html>`;

const chamadas = [];
let cenario = 'carreta';
const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    if (u.pathname === '/') { res.setHeader('Content-Type', 'text/html; charset=utf-8'); return res.end(INDEX); }
    if (u.pathname === '/assets/app.js') { res.setHeader('Content-Type', 'text/javascript'); return res.end(fs.readFileSync(A + '/app.js')); }
    if (u.pathname === '/assets/app.css') { res.setHeader('Content-Type', 'text/css'); return res.end(fs.readFileSync(A + '/app.css')); }
    if (u.pathname === '/api/atendimento.php') {
        let b = '';
        req.on('data', (c) => b += c);
        req.on('end', () => {
            const acao = u.searchParams.get('acao');
            const corpo = JSON.parse(b || '{}');
            chamadas.push({ acao, corpo });
            const c = cap[cenario][acao];
            res.setHeader('Content-Type', 'application/json');
            if (!c) { res.statusCode = 599; return res.end('{"sucesso":false,"erro":"sem captura para ' + acao + '"}'); }
            // so devolve a captura real se o front enviou EXATAMENTE o corpo com que ela foi capturada
            if (c.pedido && JSON.stringify(c.pedido) !== JSON.stringify(corpo)) {
                res.statusCode = 598; return res.end('{"sucesso":false,"erro":"corpo diferente do capturado: ' + JSON.stringify(corpo).replace(/"/g, "'") + '"}');
            }
            res.statusCode = c.status;
            return res.end(c.corpo);
        });
        return;
    }
    res.statusCode = 404; res.end('x');
});

const esp = (ms) => new Promise((r) => setTimeout(r, ms));
let passou = 0, falhou = 0;
const ok = (c, t) => { if (c) { passou++; console.log('OK   - ' + t); } else { falhou++; console.log('FALHA - ' + t); } };
const modal = (pg) => pg.evaluate(() => {
    const c = document.getElementById('modalCaixa');
    const alvo = c.querySelector('[data-tipo-talent]');
    return { papel: alvo ? alvo.getAttribute('data-tipo-talent') : null, opcoes: [...c.querySelectorAll('.tipo-talent-opcao')].map((b) => b.textContent), erro: (document.getElementById('tipoTalentErro') || {}).textContent || '' };
});
const clicar = (pg, texto) => pg.evaluate((t) => { const b = [...document.querySelectorAll('#tipoTalentOpcoes .tipo-talent-opcao')].find((x) => x.textContent === t); if (b) b.click(); return !!b; }, texto);
const continuar = async (pg) => { await pg.evaluate(() => document.getElementById('btnTipoTalentContinuar').click()); await esp(300); };

(async () => {
    await new Promise((r) => srv.listen(0, '127.0.0.1', r));
    const b = await puppeteer.launch({ executablePath: process.env.CHROME || (fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe') ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : undefined), headless: 'new', args: ['--no-sandbox'] });
    const pg = await b.newPage();
    const erros = [];
    pg.on('pageerror', (e) => erros.push(e.message));
    await pg.goto(`http://127.0.0.1:${srv.address().port}/`);
    await esp(300);

    // 0. a forma real da resposta (premissa do teste)
    for (const k of ['carreta', 'semcarreta']) {
        const tv = JSON.parse(cap[k]['tipos-veiculo'].corpo);
        const st = JSON.parse(cap[k]['salvar-tipo-talent'].corpo);
        ok(tv.sucesso === true && tv.dados && Array.isArray(tv.dados.tipos_veiculo_talent) && Array.isArray(tv.dados.tipos_reboque_talent), `${k}: tipos-veiculo real = {sucesso:true, dados:{tipos_veiculo_talent[], tipos_reboque_talent[]}}`);
        ok(st.sucesso === true && st.dados && typeof st.dados.veiculo_tipo === 'string' && typeof st.dados.reboque_tipo === 'string' && st.veiculo_tipo === undefined, `${k}: salvar-tipo-talent real = {sucesso:true, dados:{veiculo_tipo, reboque_tipo}} (nada no topo)`);
    }

    // 0b. salvar-veiculo (novo contrato {id_atendimento, possui_carreta}): resposta real {exige_carreta:boolean}
    for (const [k, flag] of [['carreta', true], ['semcarreta', false]]) {
        cenario = k;
        const pedidoV = cap[k]['salvar-veiculo'].pedido;
        const realV = JSON.parse(cap[k]['salvar-veiculo'].corpo);
        ok(realV.sucesso === true && realV.dados && typeof realV.dados.exige_carreta === 'boolean' && JSON.stringify(Object.keys(realV.dados)) === '["exige_carreta"]', `${k}: salvar-veiculo real = {sucesso:true, dados:{exige_carreta:boolean}}`);
        ok(JSON.stringify(Object.keys(pedidoV)) === '["id_atendimento","possui_carreta"]' && pedidoV.possui_carreta === flag, `${k}: pedido de salvar-veiculo = {id_atendimento, possui_carreta:${flag}} (sem id_tipo_veiculo/placa_reboque)`);
        const rV = await pg.evaluate(async (corpo) => api('atendimento.php', 'salvar-veiculo', corpo), pedidoV);
        ok(rV.exige_carreta === flag && rV.sucesso === undefined && rV.dados === undefined, `${k}: api(salvar-veiculo) devolve {exige_carreta:${flag}} (envelope desembrulhado)`);
    }
    if (cap.erro && cap.erro['salvar-veiculo']) {
        cenario = 'erro';
        const eV = await pg.evaluate(async (corpo) => { try { await api('atendimento.php', 'salvar-veiculo', corpo); return null; } catch (x) { return { m: x.message, s: x.status }; } }, cap.erro['salvar-veiculo'].pedido);
        const realEV = JSON.parse(cap.erro['salvar-veiculo'].corpo);
        ok(eV && eV.m === realEV.erro && eV.s === cap.erro['salvar-veiculo'].status, `erro real de salvar-veiculo (${cap.erro['salvar-veiculo'].status}): api() lanca Error(message="${realEV.erro}", status)`);
    }
    cenario = 'carreta';

    // 1. api() desembrulha 'dados' (funcao REAL do app.js)
    cenario = 'carreta';
    const r1 = await pg.evaluate(async () => { const d = await api('atendimento.php', 'tipos-veiculo', {}); return d; });
    const real1 = JSON.parse(cap.carreta['tipos-veiculo'].corpo).dados;
    ok(JSON.stringify(r1) === JSON.stringify(real1), 'api(tipos-veiculo) devolve exatamente o objeto "dados" real (sem sucesso/dados no retorno)');
    ok(r1.sucesso === undefined && r1.dados === undefined, 'retorno de api() nao carrega o envelope (r.tipos_veiculo_talent resolve direto)');
    const carregado = await pg.evaluate(() => carregarTiposTalent());
    ok(JSON.stringify(carregado) === JSON.stringify({ veiculo: real1.tipos_veiculo_talent, reboque: real1.tipos_reboque_talent }) && carregado.veiculo.length > 0 && carregado.reboque.length > 0, `carregarTiposTalent() le tipos_veiculo_talent/tipos_reboque_talent reais (${JSON.stringify(carregado)})`);
    const pedidoSv = cap.carreta['salvar-tipo-talent'].pedido;
    const r2 = await pg.evaluate(async (corpo) => api('atendimento.php', 'salvar-tipo-talent', corpo), pedidoSv);
    const real2 = JSON.parse(cap.carreta['salvar-tipo-talent'].corpo).dados;
    ok(r2.veiculo_tipo === real2.veiculo_tipo && r2.reboque_tipo === real2.reboque_tipo && r2.veiculo_tipo === pedidoSv.veiculo_tipo, `api(salvar-tipo-talent): r.veiculo_tipo/r.reboque_tipo resolvem para dados (${JSON.stringify(r2)})`);

    // 2. fluxo completo com carreta pelo codigo REAL (modal -> salvar -> estado)
    for (const fluxo of ['exp', 'rec']) {
        await pg.evaluate((fluxo) => {
            fecharModal();
            state.idAtendimento = 7;
            state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento';
            state[fluxo] = Object.assign(fluxo === 'exp' ? estadoExpVazio() : estadoRecVazio(), { exigeCarreta: true });
            window.__idPedido = 7;
        }, fluxo);
        // o id real do atendimento capturado e outro: ajusta state para o id usado na captura
        await pg.evaluate((id) => { state.idAtendimento = id; }, pedidoSv.id_atendimento);
        chamadas.length = 0;
        cenario = 'carreta';
        await pg.evaluate(() => { window.__p = garantirTipoTalent(state.tipo === 'expedicao' ? 'exp' : 'rec', 'crlv'); });
        await esp(300);
        let m = await modal(pg);
        ok(m.papel === 'veiculo' && JSON.stringify(m.opcoes) === JSON.stringify(real1.tipos_veiculo_talent), `${fluxo}: modal do veiculo lista as opcoes de tipos_veiculo_talent real (${m.opcoes})`);
        ok(await clicar(pg, pedidoSv.veiculo_tipo), `${fluxo}: opcao ${pedidoSv.veiculo_tipo} existe no modal`);
        await continuar(pg);
        await pg.evaluate(() => { window.__p2 = garantirTipoTalent(state.tipo === 'expedicao' ? 'exp' : 'rec', 'crlv_reboque'); });
        await esp(300);
        m = await modal(pg);
        ok(m.papel === 'reboque' && JSON.stringify(m.opcoes) === JSON.stringify(real1.tipos_reboque_talent), `${fluxo}: modal da carreta lista as opcoes de tipos_reboque_talent real (${m.opcoes})`);
        ok(await clicar(pg, pedidoSv.reboque_tipo), `${fluxo}: opcao ${pedidoSv.reboque_tipo} existe no modal`);
        await continuar(pg);
        const est = await pg.evaluate((f) => ({ v: state[f].tipoTalentVeiculo, r: state[f].tipoTalentReboque, s: state[f].tipoTalentSalvo, modal: document.getElementById('modalFundo').classList.contains('aberto') }), fluxo);
        const salvos = chamadas.filter((c) => c.acao === 'salvar-tipo-talent');
        ok(salvos.length === 1 && JSON.stringify(salvos[0].corpo) === JSON.stringify(pedidoSv), `${fluxo}: 1 unica chamada salvar-tipo-talent com o corpo capturado (${JSON.stringify(salvos.map((s) => s.corpo))})`);
        ok(est.s === true && est.v === real2.veiculo_tipo && est.r === real2.reboque_tipo && !est.modal, `${fluxo}: estado le a resposta real (tipoTalentVeiculo=${est.v}, tipoTalentReboque=${est.r}, salvo=${est.s})`);
    }

    // 3. sem carreta: o backend devolve reboque_tipo '' (string vazia) e o front nao quebra nem inventa carreta
    cenario = 'semcarreta';
    const pedidoSc = cap.semcarreta['salvar-tipo-talent'].pedido;
    const real3 = JSON.parse(cap.semcarreta['salvar-tipo-talent'].corpo).dados;
    ok(real3.reboque_tipo === '', 'sem carreta: backend real devolve reboque_tipo = "" (string vazia)');
    for (const fluxo of ['exp', 'rec']) {
        await pg.evaluate((fluxo, id) => {
            fecharModal();
            state.idAtendimento = id;
            state.tipo = fluxo === 'exp' ? 'expedicao' : 'recebimento';
            state[fluxo] = estadoExpVazioOuRec(fluxo);
            function estadoExpVazioOuRec(f) { return f === 'exp' ? estadoExpVazio() : estadoRecVazio(); }
        }, fluxo, pedidoSc.id_atendimento);
        chamadas.length = 0;
        await pg.evaluate(() => { window.__p = garantirTipoTalent(state.tipo === 'expedicao' ? 'exp' : 'rec', 'crlv'); });
        await esp(300);
        const m = await modal(pg);
        ok(m.papel === 'veiculo', `${fluxo} sem carreta: modal do veiculo abre com o catalogo real`);
        await clicar(pg, pedidoSc.veiculo_tipo);
        await continuar(pg);
        const est = await pg.evaluate((f) => ({ v: state[f].tipoTalentVeiculo, r: state[f].tipoTalentReboque, s: state[f].tipoTalentSalvo }), fluxo);
        const salvos = chamadas.filter((c) => c.acao === 'salvar-tipo-talent');
        ok(salvos.length === 1 && JSON.stringify(salvos[0].corpo) === JSON.stringify(pedidoSc), `${fluxo} sem carreta: corpo enviado = {id_atendimento, veiculo_tipo} sem reboque_tipo (${JSON.stringify(salvos.map((s) => s.corpo))})`);
        ok(est.s === true && est.v === real3.veiculo_tipo && (est.r === undefined || est.r === '' || est.r === null), `${fluxo} sem carreta: estado salvo, tipoTalentVeiculo=${est.v}, sem tipoTalentReboque inventado (${est.r})`);
    }

    // 4. erro real do backend (flag/etapa) chega ao usuario via erro.message (envelope {sucesso:false, erro})
    if (cap.erro && cap.erro['salvar-tipo-talent']) {
        cenario = 'erro';
        const e = await pg.evaluate(async (corpo) => { try { await api('atendimento.php', 'salvar-tipo-talent', corpo); return null; } catch (x) { return { m: x.message, s: x.status }; } }, cap.erro['salvar-tipo-talent'].pedido);
        const realErr = JSON.parse(cap.erro['salvar-tipo-talent'].corpo);
        ok(e && e.m === realErr.erro && e.s === cap.erro['salvar-tipo-talent'].status, `erro real (${cap.erro['salvar-tipo-talent'].status}): api() lanca Error(message="${realErr.erro}", status)`);
    }

    ok(erros.length === 0, 'sem pageerror no navegador (' + erros.join(' | ') + ')');
    await b.close();
    srv.close();
    console.log(`\ncarreta_contrato_front_back.js: ${passou + falhou} verificacoes, ${falhou} falhas`);
    process.exit(falhou ? 1 : 0);
})().catch((e) => { console.log('FALHA - excecao: ' + e.stack); process.exit(1); });
