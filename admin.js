(() => {
  const studio=document.getElementById('alg-studio');
  if(!studio)return;
  const $=s=>studio.querySelector(s), form=$('form'), img=$('img'), status=$('[role=status]');
  const previous=JSON.parse($('#alg-zones').dataset.zones);
  let rows=structuredClone(previous), busy=false;
  const box=(x,y,x1,y1,W,H)=>({x:100*x/W,y:100*y/H,w:100*(x1-x)/W,h:100*(y1-y)/H});
  function paint(){
    studio.querySelectorAll('.alg-wall b').forEach(b=>b.remove());
    rows.forEach((r,i)=>{
      const b=document.createElement('b'); b.textContent=i+1;
      Object.assign(b.style,{left:r.x+'%',top:r.y+'%',width:r.w+'%',height:r.h+'%'});
      $('.alg-wall').append(b);
    });
  }
  function render(){
    $('#alg-zones').replaceChildren();
    rows.forEach((r,i)=>{
      const row=document.createElement('div');row.className='alg-row alg-card';
      const num=document.createElement('strong');num.textContent='#'+(i+1);row.append(num);
      for(const [k,name] of Object.entries({label:'Libellé',url:'Destination',x:'Gauche',y:'Haut',w:'Largeur',h:'Hauteur'})){
        const l=document.createElement('label'), el=document.createElement('input');
        l.textContent=name;
        el.name='algoria_affiches_zones['+i+']['+k+']';
        if(typeof r[k]==='number'){el.type='number';el.min=0;el.max=100;el.step='any';el.value=r[k].toFixed(3);}
        else el.value=r[k];
        el.required=true;el.oninput=()=>{r[k]=el.type==='number'?Number(el.value):el.value;paint();};
        l.append(el);row.append(l);
      }
      const del=document.createElement('button');del.type='button';del.textContent='Retirer';del.onclick=()=>{rows.splice(i,1);render();};row.append(del);$('#alg-zones').append(row);
    });paint();
  }
  const link=(t)=>{
    const mail=t.replace(/\s*@\s*/g,'@').match(/[\w.+-]+@[\w.-]+\.[a-z]{2,}/i);
    const date=t.match(/\b(\d{1,2})[./-](\d{1,2})[./-](20\d{2})\b/);
    const url=t.match(/(?:https?:\/\/|www\.)[^\s]+/i);
    const tel=t.match(/\+?\d[\d ()-]{6,21}\d/);
    if(mail)return 'mailto:'+mail[0];
    if(url)return url[0].startsWith('www.')?'https://'+url[0]:url[0];
    if(date){
      const d=new Date(Date.UTC(+date[3],date[2]-1,+date[1]));
      if(d.getUTCDate()!==+date[1]||d.getUTCMonth()!==date[2]-1)return '';
      const stamp=v=>v.toISOString().slice(0,10).replaceAll('-','');
      return 'https://calendar.google.com/calendar/render?action=TEMPLATE&text='+encodeURIComponent(form.elements.title.value)+'&dates='+stamp(d)+'/'+stamp(new Date(+d+86400000));
    }
    if(tel)return 'tel:'+tel[0].replace(/[^\d+]/g,'');
    if(/\b(rue|av\.|avenue|place|chemin|route|quai|boulevard)\s/i.test(t))return 'https://www.google.com/maps/search/?api=1&query='+encodeURIComponent(t);
    return '';
  };
  async function scan(){
    if(busy||!img.src)return;
    busy=true; form.querySelectorAll('button').forEach(b=>b.disabled=true);
    status.textContent='Lecture locale du visuel…';
    let worker;
    try{
      await img.decode();
      const c=document.createElement('canvas'), ctx=c.getContext('2d',{willReadFrequently:true});
      const factor=Math.min(1,2200/Math.max(img.naturalWidth,img.naturalHeight));
      const W=c.width=Math.round(img.naturalWidth*factor),H=c.height=Math.round(img.naturalHeight*factor);
      ctx.fillStyle='white';ctx.fillRect(0,0,W,H);ctx.drawImage(img,0,0,W,H);
      const found=[];
      for(let i=0;i<6;i++){
        const qr=window.jsQR(ctx.getImageData(0,0,W,H).data,W,H);
        if(!qr)break;
        const corners=Object.entries(qr.location).filter(([k])=>k.endsWith('Corner')).map(([,v])=>v);
        const xs=corners.map(v=>v.x),ys=corners.map(v=>v.y),x=Math.max(0,Math.min(...xs)),y=Math.max(0,Math.min(...ys));
        const right=Math.min(W,Math.max(...xs)), bottom=Math.min(H,Math.max(...ys));
        if(/^https?:\/\//i.test(qr.data))found.push({...box(x,y,right,bottom,W,H),label:'Ouvrir le QR code',url:qr.data});
        ctx.fillRect(x,y,right-x,bottom-y);
      }
      const dir=new URL('ocr/',studio.dataset.base);
      if(dir.origin!==location.origin)throw Error('Le moteur doit être servi par ce site.');
      const {default:ocr}=await import(new URL('tesseract.esm.min.js',dir).href);
      worker=await ocr.createWorker('fra',1,{
        workerPath:new URL('worker.min.js',dir).href,
        corePath:new URL('tesseract-core-lstm.wasm.js',dir).href,
        langPath:dir.href.slice(0,-1),workerBlobURL:false,gzip:false
      });
      await worker.setParameters({tessedit_pageseg_mode:'11'});
      const {data}=await worker.recognize(c,{}, {blocks:true});
      const lines=[];
      for(const block of data.blocks||[])for(const para of block.paragraphs)for(const line of para.lines){
        const label=line.text.trim(),{x0,y0,x1,y1}=line.bbox;
        const item={...box(x0,y0,x1,y1,W,H),label,url:link(label)};
        if(item.url)found.push(item);else if(label)lines.push(item);
      }
      const info={previous,found,lines,changes:[]};
      studio.dispatchEvent(new CustomEvent('algoria:scan',{detail:info}));
      rows=found;render();status.textContent=rows.length+' zone(s) détectée(s). '+info.changes.join(' · ');
    }catch(e){status.textContent='Lecture impossible. Vérifiez le format et l’origine du fichier ou ajoutez les zones à la main.';}
    finally{if(worker)await worker.terminate();busy=false;form.querySelectorAll('button').forEach(b=>b.disabled=false);}
  }
  $('#alg-media').onclick=()=>{
    const frame=wp.media({title:'Affiche',library:{type:'image'},multiple:false});
    frame.on('select',()=>{
      const a=frame.state().get('selection').first().toJSON();
      form.elements.image.value=a.id;img.src=a.url;rows=[];render();if(!form.elements.title.value)form.elements.title.value=a.title;scan();
    });frame.open();
  };
  $('#alg-add').onclick=()=>{rows.push({label:'',url:'',x:10,y:10,w:35,h:10});render();};
  $('#alg-scan').onclick=scan;
  if(img.dataset.src)img.src=img.dataset.src;
  render();
})();
