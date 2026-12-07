// Regressao: busca unica de cliente em rec_cliente (nome OU CNPJ no mesmo campo) e destino
// apos Avancar com a flag VEICULO_CARRETA_ATIVO ligada (salvar-veiculo {possui_carreta} e direto para rec_cnh_qr). Sem banco/API reais:
// cliente.php e atendimento.php sao mockados por servidor HTTP local. Uso: node tests/manual/rec_cliente_busca.js
const http=require('http'),fs=require('fs'),path=require('path');
const os=require('os');
let puppeteer;
try { puppeteer = require('puppeteer'); } catch (e) { puppeteer = require(path.join(process.env.APPDATA || os.homedir(), 'npm', 'node_modules', 'puppeteer')); }
const A=path.join(__dirname,'..','..','public','totem','assets');
const INDEX=`<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><link rel="stylesheet" href="/assets/app.css"></head><body data-totem-token="TESTE" data-totem-nome="qa"><div id="app"></div><script type="application/json" id="lgpd-termo-dados">{"versao":"t","hash":"t","texto":"t"}</script><script type="application/json" id="assets-versoes">{}</script><script src="/assets/app.js"></script></body></html>`;
const termos=[],salvos=[];
const CLI={nome:'CARGILL S.A.',cnpj:'11111111000191'};
const srv=http.createServer((req,res)=>{const u=new URL(req.url,'http://x');
 if(u.pathname==='/'){res.setHeader('Content-Type','text/html; charset=utf-8');return res.end(INDEX);}
 if(u.pathname==='/assets/app.js'){res.setHeader('Content-Type','text/javascript');return res.end(fs.readFileSync(A+'/app.js'));}
 if(u.pathname==='/assets/app.css'){res.setHeader('Content-Type','text/css');return res.end(fs.readFileSync(A+'/app.css'));}
 if(u.pathname==='/api/cliente.php'){const t=u.searchParams.get('termo');termos.push(t);const d=t.replace(/\D/g,'');
   const casa=(d.length>0&&d===t.replace(/[.\/\-\s]/g,'')&&CLI.cnpj.startsWith(d))||CLI.nome.toLowerCase().includes(t.toLowerCase());
   res.setHeader('Content-Type','application/json');return res.end(JSON.stringify({sucesso:true,dados:{clientes:casa?[CLI]:[]}}));}
 if(u.pathname==='/api/atendimento.php'){let b='';req.on('data',c=>b+=c);req.on('end',()=>{const acao=u.searchParams.get('acao');salvos.push({acao,corpo:JSON.parse(b||'{}')});
   res.setHeader('Content-Type','application/json');const dados=acao==='tipos-veiculo'?{ativo:true,tipos:[{id:1,nome:'Truck',qtd_placas:1,veiculo_tipo:'Truck'}]}:{};res.end(JSON.stringify({sucesso:true,dados}));});return;}
 res.statusCode=404;res.end('x');});
const esp=ms=>new Promise(r=>setTimeout(r,ms));let p=0,f=0;const ok=(c,t)=>{if(c){p++;console.log('ok   '+t);}else{f++;console.log('FALHA '+t);}};
(async()=>{await new Promise(r=>srv.listen(0,'127.0.0.1',r));
 const b=await puppeteer.launch({executablePath:process.env.CHROME||(fs.existsSync('C:/Program Files/Google/Chrome/Application/chrome.exe')?'C:/Program Files/Google/Chrome/Application/chrome.exe':undefined),headless:'new',args:['--no-sandbox']});
 const pg=await b.newPage();await pg.setViewport({width:768,height:1366});const erros=[];pg.on('pageerror',e=>erros.push(e.message));
 await pg.goto(`http://127.0.0.1:${srv.address().port}/`);
 const abrir=async()=>{await pg.evaluate(()=>{state.idAtendimento=7;ir('rec_cliente');});await pg.click('#inputCliente');};
 const itens=()=>pg.$$eval('#listaSugestoes .item',n=>n.map(x=>x.textContent));
 const val=()=>pg.$eval('#inputCliente',e=>e.value);
 await abrir();
 const at=await pg.$eval('#inputCliente',e=>({ph:e.placeholder,ml:e.getAttribute('maxlength'),im:e.getAttribute('inputmode'),al:e.getAttribute('aria-label'),od:e.getAttribute('oninput')}));
 ok(at.ph==='Digite o nome ou CNPJ para buscar'&&at.ml===null&&at.im===null&&at.od===null&&at.al==='Nome ou CNPJ do cliente','atributos do campo '+JSON.stringify(at));
 ok(await pg.$eval('.cliente-aviso',e=>e.textContent)==='Não conseguimos identificar o cliente. Digite o nome ou CNPJ.','aviso original do HEAD');
 const cenarios=[['CARG','nome (trecho)',1],['car','nome em minusculas',1],['111111','CNPJ parcial',1],['11.111.111/0001-91','CNPJ completo com pontuacao',1],['11111111000191','CNPJ completo sem pontuacao',1],['ZZZ','sem resultado',0]];
 for(const [t,nome,n] of cenarios){termos.length=0;await abrir();await pg.type('#inputCliente',t);await esp(600);
   const v=await val();const it=await itens();
   ok(v===t&&it.length===n&&termos[termos.length-1]===t,`${nome}: "${t}" mantido no campo, ${n} sugestao(oes), termo enviado intacto (${JSON.stringify(it)})`);}
 await abrir();await pg.type('#inputCliente','ab');await esp(500);ok(termos.length===0||termos[termos.length-1]!=='ab','<3 caracteres nao busca');
 // avanco sem toque (texto digitado)
 salvos.length=0;await abrir();await pg.type('#inputCliente','Cliente Digitado 123');await esp(500);
 await pg.evaluate(()=>confirmarCliente());await esp(600);
 const se=salvos.find(s=>s.acao==='salvar-etapa');
 ok(se&&se.corpo.etapa==='cliente'&&se.corpo.dados.nome==='Cliente Digitado 123'&&se.corpo.dados.cnpj===null,'Avancar sem toque salva {nome digitado, cnpj:null} '+JSON.stringify(se&&se.corpo.dados));
 const tela=await pg.evaluate(()=>state.tela);ok(tela==='rec_cnh_qr','destino com flag ligada: direto para rec_cnh_qr, sem rec_veiculo ('+tela+')');
 const sv=salvos.filter(x=>x.acao==='salvar-veiculo');ok(sv.length===1&&JSON.stringify(sv[0].corpo)==='{"id_atendimento":7,"possui_carreta":false}','salvar-veiculo enviado com {id_atendimento, possui_carreta:false} e sem id_tipo_veiculo/placa_reboque '+JSON.stringify(sv.map(x=>x.corpo)));
 ok(await pg.evaluate(()=>typeof telaRecVeiculo==='undefined'&&typeof montarVeiculoDados==='undefined'&&!document.getElementById('campoTipoVeiculo')),'tela rec_veiculo e select de tipo removidos');
 // avanco com toque
 salvos.length=0;await abrir();await pg.type('#inputCliente','CARG');await esp(600);await pg.click('#listaSugestoes .item');
 await pg.evaluate(()=>confirmarCliente());await esp(600);
 const s2=salvos.find(s=>s.acao==='salvar-etapa');ok(s2&&s2.corpo.dados.nome==='CARGILL S.A.'&&s2.corpo.dados.cnpj==='11111111000191','Avancar apos tocar salva {nome,cnpj} do cliente');
  ok(erros.length===0,'sem excecoes na pagina '+erros.join(';'));
 console.log(`rec_cliente_busca: ${p} ok, ${f} falhas`);await b.close();srv.close();process.exit(f?1:0);})().catch(e=>{console.error(e);process.exit(2);});
