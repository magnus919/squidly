// Dependency-free synthetic MCP Apps host for a local Chromium browser.
// No external resources, real credentials, or FreshRSS account needed.
import fs from 'node:fs';
const ui=fs.readFileSync(new URL('../xExtension-Squidly/ui/reader.html',import.meta.url),'utf8');
const escaped=JSON.stringify(ui).replaceAll('<','\\u003c');
const html='<!doctype html><meta charset="utf-8"><title>Squidly UI verification</title><p id="result">PENDING</p><iframe id="view"></iframe><script>\n'+`
const doc=${escaped};
const view=document.getElementById('view'), result=document.getElementById('result');
const article={id:'123',title:'Synthetic <b>article</b>',published_at:'2026-12-24',read:false,starred:false,source_url:null,text:'<img src=x onerror="document.body.dataset.unsafe=1"> Safe text.'};
let mutationCount=0, initialized=false, organize=false, phase=0;
function send(m){view.contentWindow.postMessage({jsonrpc:'2.0',...m},'*');}
function queue(){return {articles:[article],can_organize:organize,filters:{query:'',unread:false,starred:false},next_cursor:null};}
function toolResult(data){return {structuredContent:data,content:[{type:'text',text:'Synthetic fixture'}]};}
function fail(s){result.textContent='FAIL: '+s;}
function check(v,s){if(!v)throw new Error(s);}
window.addEventListener('message',e=>{
 if(e.source!==view.contentWindow)return;
 const m=e.data;
 if(m.method==='ui/initialize'){
   initialized=true;send({id:m.id,result:{protocolVersion:'2026-01-26',hostCapabilities:{},hostInfo:{name:'Fixture host',version:'1'},hostContext:{}}});return;
 }
 if(m.method==='ui/notifications/initialized'){send({method:'ui/notifications/tool-result',params:toolResult(queue())});return;}
 if(m.method!=='tools/call')return;
 if(m.params.name==='get_article'){send({id:m.id,result:toolResult(article)});return;}
 if(m.params.name==='search_articles'){send({id:m.id,result:toolResult(queue())});return;}
 if(m.params.name==='set_read'){mutationCount++;if(!organize||m.params.arguments.id!=='123'){fail('Unauthorized mutation');return;}article.read=m.params.arguments.read;send({id:m.id,result:toolResult({id:'123',read:article.read})});return;}
 fail('Unexpected tool request');
});
view.srcdoc=doc;
const run=setInterval(()=>{
 if(result.textContent.startsWith('FAIL')){clearInterval(run);return;}
 try{
  const d=view.contentDocument;
  if(phase===0&&d.querySelector('.item-title')){
   check(initialized,'Handshake missing');check(d.querySelector('.item-title').textContent===article.title,'Title not rendered safely');
   check(!d.querySelector('.item-title b'),'Article HTML became markup');d.querySelector('.item-title').click();phase=1;
  }else if(phase===1&&!d.querySelector('#preview').hidden){
   check(d.querySelector('#article-text').textContent.includes('<img'),'Article text not escaped');
   check(!d.querySelector('#article-text img'),'Article HTML became markup');
   check(d.querySelector('#article-actions').children.length===0,'Read-only controls not removed');
   check(mutationCount===0,'Preview mutated article');organize=true;send({method:'ui/notifications/tool-result',params:toolResult(queue())});phase=2;
  }else if(phase===2&&d.querySelector('.item-title')){
   d.querySelector('.item-title').click();phase=3;
  }else if(phase===3&&d.querySelector('#article-actions button')){
   check(d.querySelector('#article-actions button').textContent==='Mark read','Expected explicit action');d.querySelector('#article-actions button').click();phase=4;
  }else if(phase===4&&article.read&&d.querySelector('#article-actions button')?.textContent==='Mark unread'){
   check(mutationCount===1,'Unexpected mutation count');result.textContent='PASS: native UI handshake, safe preview, read-only controls, explicit read mutation';clearInterval(run);
  }
 }catch(e){fail(e.message);clearInterval(run);}
},50);
setTimeout(()=>{if(result.textContent==='PENDING')fail('Timed out');clearInterval(run);},5000);
`+'</script>';
fs.writeFileSync(process.argv[2],html);
