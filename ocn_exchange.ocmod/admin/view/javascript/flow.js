(() => {
    'use strict';
    const root = document.querySelector('#flow-root');
    if (!root || !window.Drawflow) return;
    const $ = id => root.querySelector('#fx-' + id);
    const t = JSON.parse(root.dataset.labels);
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const icon = name => '<i aria-hidden="true" class="fa-solid fa-' + name + '"></i>';
    const button = (id, fa, compact = false, style = '') => '<button type="button" class="fx-btn ' + style +
        '" id="fx-' + id + '" title="' + t[id] + '" aria-label="' + t[id] + '">' + icon(fa) + (compact ? '' : t[id]) + '</button>';
    const icons = {source:'file-lines', map:'right-left', filter:'filter', condition:'code-branch', formula:'calculator',
        replace:'rotate', concat:'link', dictionary:'book', text:'font', currency:'coins', plugin:'puzzle-piece', merge:'code-merge', output:'database'};
    const formats = {csv:'CSV',xlsx:'XLSX',xml:'XML',yml:'YML',json:'JSON'};
    const options = (items, current) => Object.entries(items).map(([v,label]) =>
        '<option value="' + esc(v) + '"' + (String(current) === v ? ' selected' : '') + '>' + esc(label) + '</option>').join('');
    const choices = items => Object.fromEntries(items.map(x => [x,t[x] || x]));
    const lookup = key => Object.fromEntries(JSON.parse(root.dataset[key]).map(x => [x.id,x.name]));
    const defaults = {
        source:{format:'csv',sheet:0,header:1,delimiter:';',encoding:'UTF-8'},
        filter:{field:'quantity',op:'gt',value:'0'}, condition:{field:'quantity',op:'gt',value:'0'},
        formula:{field:'price',op:'percent',value:'25'}, map:{fields:{'SKU':'sku'}},
        replace:{field:'name',find:'-',value:' '}, concat:{field:'name',left:'model',right:'sku',separator:' '},
        dictionary:{field:'manufacturer',entries:'Apple Inc.=Apple',missing:'keep'},text:{field:'name',op:'trim'},
        currency:{field:'price',from:'',to:'',value:'1'},plugin:{field:'name',block:'ocn_spaces'},
        merge:{key:'sku',field:'price',mode:'min'},
        output:{mode:'prices',key:'product_id',fields:['product_id','price','quantity'],format:'xlsx',decimal:'.',store_id:0,language_id:root.dataset.language}
    };
    const clone = x => JSON.parse(JSON.stringify(x));
    const node = (type, id) => ({id:'n'+id,type,config:clone(defaults[type]),x:0,y:0});
    const edge = (from,to,port='yes') => ({from,to,port});
    function preset(key, profile) {
        const types = {catalogExport:['source','formula','output'],normalize:['source','plugin','text','output'],basic:['source','filter','formula','output'], branch:['source','condition','formula','output'],
            compare:['source','source','merge','output'], convert:['source','output'], blank:['source','output']};
        const p = profile?.settings;
        const supplier = p?.supplier === '1';
        const nodes = (p && !supplier ? ['source','map','output'] : types[key]).map((type,i) => node(type,i+1));
        const edges = nodes.slice(1).map((n,i) => edge(nodes[i].id,n.id));
        const src = nodes[0].config, out = nodes.at(-1).config;
        if (key==='catalogExport' || key==='normalize') {
            Object.assign(src,{format:'catalog',language_id:root.dataset.language,store_id:0,since:''});
            Object.assign(out,{mode:'file',format:key==='normalize'?'xlsx':'json',fields:['product_id','name','price','quantity']});
        }
        if (key === 'branch') edges.push(edge('n2','n4','no'));
        if (key === 'compare') {
            edges[0].to = 'n3';
            out.key = out.fields[0] = 'sku';
        }
        if (key === 'convert') {
            src.format = 'xml';
            out.mode = 'file';
        }
        if (p) {
            for (const k of Object.keys(src)) if (p[k] !== undefined) src[k] = p[k];
            for (const k of ['mode','key','store_id','language_id','decimal']) if (p[k] !== undefined) out[k] = p[k];
            out.fields = p.mapping.filter(Boolean);
            if (supplier) {
                out.profile_id = profile.id;
                out.key = 'supplier_sku';
                out.mode = 'products';
            } else nodes[1].config.fields = Object.fromEntries(p.columns.map((v,i) => [v,p.mapping[i]]).filter(x => x[1]));
        }
        return {nodes,edges};
    }
    root.innerHTML = '<div class="fx-switch">' + button('simple','sliders') + button('visual','diagram-project') + '</div>' +
        '<section id="fx-work" hidden><div class="fx-bar">' + button('open','folder-open') +
        '<input id="fx-name" aria-label="' + t.name + '" maxlength="80"><small id="fx-state"></small>' +
        button('importFlow','file-import',true) + button('exportFlow','file-export',true) + '<input type="file" id="fx-json" accept=".json" hidden>' +
        button('history','clock-rotate-left',true) + button('runs','list-check',true) + button('schedule','clock',true) +
        button('copy','copy',true) + button('save','floppy-disk',false,'fx-primary') + '</div>' +
        '<div class="fx-main"><aside><strong>' + t.blocks + '</strong>' +
        Object.entries(icons).map(([k,v]) => button(k,v,false,'fx-'+k)).join('') + '</aside>' +
        '<div class="fx-board"><div id="fx-canvas"></div><div class="fx-tools">' +
        button('undo','rotate-left',true) + button('redo','rotate-right',true) + button('fit','expand',true) +
        button('zoomOut','minus',true) + button('zoomIn','plus',true) + button('full','maximize',true) + '</div><div id="fx-mini"></div><small>' + t.hint + '</small></div></div>' +
        '<div class="fx-bar fx-test"><span id="fx-msg" role="status"></span><select aria-label="' + t.count + '" id="fx-size">' +
        [10,50,100].map(i => '<option value="'+i+'">'+ t.count + ' · ' + i + '</option>').join('') + '</select>' +
        button('test','play',false,'fx-primary') + button('run','magnifying-glass') + '</div>' +
        '<div class="fx-bottom"><section><div class="fx-line"><strong>'+t.edit+'</strong><select id="fx-select" aria-label="'+t.select+'"></select>' +
        button('duplicate','clone',true) + button('remove','trash',true) + '</div><div id="fx-fields"></div></section><section id="fx-table"></section></div></section>' +
        '<dialog id="fx-dialog"><div class="fx-line"><strong id="fx-title"></strong>' + button('close','xmark',true) +
        '</div><div id="fx-list"></div></dialog>';
    const editor = new Drawflow($('canvas'));
    editor.start();
    // Drawflow emits removal callbacks while still mutating its own DOM.
    // Let our graph own deletion so an undo always restores the whole node.
    $('canvas').addEventListener('keydown',event=>{
        if (event.key==='Delete' && editor.node_selected) {
            event.stopImmediatePropagation();
            remove(active);
        }
    },true);
    const back = [], forward = [], files = new Map();
    let graph = preset('basic'), active = 'n3', current = {}, dirty = false, trace = {}, drawing = false, started = false;
    let ids = new Map(), reverse = new Map();
    const get = id => graph.nodes.find(n => n.id === id);
    const output = () => graph.nodes.find(n => n.type === 'output')?.config;
    const sources = () => graph.nodes.filter(n => n.type === 'source');
    const message = (s, bad=false) => {
        $('msg').textContent = s;
        $('msg').classList.toggle('fx-error',bad);
    };
    function state() {
        $('state').textContent = dirty ? t.changed : current.id ? t.saved + ' · v' + current.version : '';
        for (const id of ['history','runs','schedule','copy']) $(id).disabled = !current.id;
        $('schedule').hidden = root.dataset.schedule !== '1';
        $('schedule').disabled = !current.id || dirty;
        $('undo').disabled = !back.length;
        $('redo').disabled = !forward.length;
        $('run').textContent = output()?.mode === 'file' ? t.file : t.run;
        $('run').title = $('run').ariaLabel = $('run').textContent;
    }
    function change(fn, layout=false) {
        back.push(clone(graph));
        if (back.length > 30) back.shift();
        forward.length = 0;
        fn();
        dirty = true;
        trace = {};
        message(t.stale);
        if (layout) arrange();
        draw();
    }
    function travel(from,to) {
        if (!from.length) return;
        to.push(graph);
        graph = from.pop();
        dirty = true;
        trace = {};
        message(t.stale);
        draw();
    }
    function arrange() {
        const level = new Map(graph.nodes.map(n => [n.id,0]));
        for (let i=0; i<graph.nodes.length; i++) for (const e of graph.edges) {
            level.set(e.to,Math.min(graph.nodes.length-1,Math.max(level.get(e.to),level.get(e.from)+1)));
        }
        const columns = {};
        graph.nodes.forEach(n => (columns[level.get(n.id)] ??= []).push(n));
        const width = Math.max(...level.values()) * 221 + 176;
        const height = Math.max(...Object.values(columns).map(c => c.length))*140;
        const w = $('canvas').clientWidth, h = $('canvas').clientHeight;
        const scale = Math.max(.55,Math.min(1,(w-44)/width,(h-40)/height));
        editor.zoom = editor.zoom_last_value = scale;
        editor.canvas_x = editor.canvas_y = 0;
        editor.precanvas.style.transform = 'translate(0px, 0px) scale('+scale+')';
        for (const n of graph.nodes) {
            const i = level.get(n.id), col = columns[i];
            n.x = Math.round(Math.max(22,(w/scale-width)/2)+i*221);
            n.y = Math.round(Math.max(50,(h/scale-col.length*140)/2+20)+col.indexOf(n)*140);
        }
    }
    function card({id,type,config:c,group}) {
        const op = {gt:'>',lt:'<',eq:'=',ne:'≠',mul:'×',div:'÷',sub:'−',add:'+',percent:'+',set:'='}[c.op] || t[c.op];
        const caption = {text:c.field+' · '+t[c.op],plugin:c.field+' · '+c.block,dictionary:c.field,currency:c.from?c.from+' → '+c.to:c.field+' × '+c.value,
            source:c.format==='catalog'?t.catalog:files.get(id)?.name || String(c.format).toUpperCase(), output:t[c.mode],
            merge:c.key+' · '+t[c.mode], map:Object.values(c.fields || {}).join(', '), concat:c.left+' + '+c.right,
            replace:c.find+' → '+c.value}[type] ?? (c.field+' '+op+' '+c.value+(c.op==='percent'?'%':''));
        return '<div class="fx-card"><strong>'+icon(icons[type])+t[type]+'</strong><span>'+esc(caption)+'</span><small>' +
            (trace[id] ? t.count+' · '+trace[id].count : esc(id)) + (group?' · '+esc(group):'') + (type === 'condition' ? ' · '+t.yes+' / '+t.no : '') + '</small></div>';
    }
    function draw() {
        drawing = true;
        editor.clear();
        ids.clear();
        reverse.clear();
        for (const n of graph.nodes) {
            const num = editor.addNode(n.type,n.type==='source'?0:1,n.type==='output'?0:n.type==='condition'?2:1,
                n.x,n.y,'fx-'+n.type,{},card(n));
            ids.set(n.id,num);
            reverse.set(String(num),n.id);
        }
        for (const e of graph.edges) editor.addConnection(ids.get(e.from),ids.get(e.to),e.port==='no'?'output_2':'output_1','input_1');
        drawing = false;
        select(get(active) ? active : graph.nodes[0].id);
        state();
    }
    function select(id) {
        active = id;
        const n = get(id), c = n.config;
        for (const [key,num] of ids) root.querySelector('#node-'+num)?.classList.toggle('fx-active',key===id);
        $('select').innerHTML = options(Object.fromEntries(graph.nodes.map(x=>[x.id,t[x.type]+' · '+x.id])),id);
        $('remove').disabled = graph.nodes.length === 1;
        mini();
        $('duplicate').disabled=n.type==='output';
        let html = '';
        function input(k, opts, label=t[k], v=c[k]) {
            html += '<label>'+esc(label)+(opts ? '<select data-k="'+k+'">'+options(opts,v)+'</select>' :
                '<input data-k="'+k+'" value="'+esc(v)+'">')+'</label>';
        }
        if (n.type === 'source') {
            input('format',{...formats,catalog:t.catalog});
            if (c.format==='catalog') {
                input('store_id',lookup('stores')); input('language_id',lookup('languages')); input('since');
            } else {
            html += '<label class="fx-wide">'+esc(files.get(id)?.name || t.choose)+'<input type="file" accept=".xlsx,.csv,.xml,.yml,.json" id="fx-upload"></label>';
            if (files.has(id)) html += button('clear','xmark');
            if (c.format === 'xlsx') input('sheet');
            if (['csv','xlsx'].includes(c.format)) input('header');
            if (c.format === 'csv') {
                input('encoding',choices(['UTF-8','Windows-1251']));
                input('delimiter',{';':';',',':',',tab:'Tab'});
            }
            }
        } else if (n.type === 'output') {
            if (c.profile_id) html += '<strong>'+t.supplier+' #'+esc(c.profile_id)+'</strong>';
            else {
                input('mode',choices(['prices','products','categories','file']));
                if (c.mode === 'file') input('format',formats);
                else {
                    input('key',c.mode === 'categories' ? choices(['category_id']) : choices(['product_id','sku','model']));
                    input('store_id',lookup('stores'));
                    input('language_id',lookup('languages'));
                    if (c.mode==='products') input('download_images',{'0':t.no,'1':t.yes},t.download_images,c.download_images || '0');
                    input('decimal',{'.':'.',',':','});
                }
                input('fields',null,t.fields,c.fields.join(', '));
            }
        } else if (n.type === 'map') {
            html = '<div class="fx-wide" id="fx-pairs"></div><label class="fx-wide">'+t.mapHint+'<textarea data-k="mapping">'+
                esc(Object.entries(c.fields).map(pair=>pair.join('=')).join('\n'))+'</textarea></label>';
        } else {
            input('field');
            if (n.type==='dictionary') {
                input('missing',{keep:t.keep,error:t.fail},t.unknown);
                html+='<label class="fx-wide">'+t.entries+'<textarea data-k="entries">'+esc(c.entries)+'</textarea></label>';
            } else if (n.type==='currency') {
                input('from'); input('to'); input('value',null,t.factor);
            } else if (n.type==='plugin') input('block',JSON.parse(root.dataset.plugins));
            else if (n.type==='text') input('op',choices(['trim','lower','upper']));
            else if (n.type === 'merge') {
                input('key');
                input('mode',choices(['min','first']));
            } else if (n.type === 'concat') {
                input('left'); input('right'); input('separator');
            } else {
                if (n.type === 'replace') input('find');
                else input('op',choices(n.type === 'formula'?['percent','mul','div','add','sub','set','round','ending']:['gt','lt','eq','ne','contains']));
                input('value',null,n.type==='formula' && !['round','ending'].includes(c.op)?t.operand:t.value);
            }
        }
        if (n.type !== 'output') {
            const targets = {'':'—',...Object.fromEntries(graph.nodes.filter(x=>x.id!==id && x.type!=='source').map(x=>[x.id,t[x.type]+' · '+x.id]))};
            for (const port of n.type === 'condition' ? ['yes','no'] : ['yes']) {
                input(port,targets,n.type==='condition'?t[port]:t.next,graph.edges.find(e=>e.from===id && e.port===port)?.to || '');
            }
        }
        input('group',null,t.group,n.group || '');
        $('fields').innerHTML = html;
        if (n.type==='map') mapping(n);
        if ($('upload')) $('upload').onchange = e => {
            const file = e.target.files[0];
            if (file) change(() => {
                files.set(id,file);
                c.format = file.name.split('.').pop().toLowerCase();
            });
        };
        if ($('clear')) $('clear').onclick = () => change(()=>files.delete(id));
        $('fields').querySelectorAll('[data-k]').forEach(el => {
            el.onchange = () => {
                const k = el.dataset.k, v = el.value;
                change(()=>{
                    if (k==='group') n.group=v.trim().slice(0,80);
                    else if (k==='format' && v==='catalog') {
                        files.delete(id); Object.assign(c,{format:v,store_id:0,language_id:root.dataset.language,since:''});
                    }
                    else if (k==='yes' || k==='no') connect(id,v,k);
                    else if (k==='fields') c.fields = v.split(',').map(s=>s.trim()).filter(Boolean);
                    else if (k==='mapping') c.fields = Object.fromEntries(v.split('\n').filter(Boolean).map(line=>line.split('=').map(s=>s.trim())));
                    else {
                        c[k] = v;
                        if (n.type==='output' && k==='mode' && v==='categories') {
                            c.key='category_id';
                            c.fields=['category_id','name'];
                        } else if (n.type==='output' && k==='mode' && c.key==='category_id') Object.assign(c,clone(defaults.output),{mode:v});
                    }
                });
            };
        });
        const rows = trace[id]?.rows || [];
        const columns = [...new Set(rows.flatMap(r=>Object.keys(r)))];
        const render = (tag,row) => '<tr>'+columns.map(k=>'<'+tag+(c.field===k?' class="fx-highlight"':'')+'>'+
            esc(row ? row[k] : k)+'</'+tag+'>').join('')+'</tr>';
        $('table').innerHTML = '<div class="fx-line"><strong>'+t.preview+' · '+t[n.type]+'</strong><small>'+
            (sources().some(x=>x.config.format==='catalog') ? t.catalog : sources().some(x=>files.has(x.id)) ? t.local : t.demo) + '</small></div>' +
            (rows.length ? '<div class="fx-scroll"><table><thead>'+render('th')+'</thead><tbody>'+
                rows.map(r=>render('td',r)).join('')+'</tbody></table></div>' : '<p>'+(trace[id]?t.empty:t.stale)+'</p>');
        debug(n);
    }
    function connect(from,to,port) {
        graph.edges = graph.edges.filter(e=>!(e.from===from && e.port===port));
        if (to) graph.edges.push(edge(from,to,port));
    }
    function remove(id) {
        if (graph.nodes.length === 1) return draw();
        change(()=>{
            const next = graph.edges.find(e=>e.from===id && e.port==='yes')?.to;
            graph.edges = graph.edges.filter(e=>e.from!==id && (e.to!==id || next));
            for (const e of graph.edges) if (e.to===id) e.to=next;
            graph.nodes = graph.nodes.filter(n=>n.id!==id);
            active = next || graph.nodes[0].id;
        },true);
    }
    function add(type,copy) {
        if (graph.nodes.length>=32 || (type==='output' && output())) return message(t.limit,true);
        change(()=>{
            let i=1;
            while (get('n'+i) || files.has('n'+i)) i++;
            const n=node(type,i);
            if (copy) n.config=clone(copy);
            const end=graph.nodes.find(x=>x.type==='output');
            const prior=graph.edges.find(e=>get(active).type==='output'?e.to===active:e.from===active);
            graph.nodes.push(n);
            if (type==='source') {
                const merge=graph.nodes.find(x=>x.type==='merge');
                if (merge || end) graph.edges.push(edge(n.id,(merge || end).id));
            } else if (type==='output') {
                graph.edges.push(edge(active,n.id));
            } else {
                const target=prior?.to || end?.id;
                if (prior) prior.to=n.id;
                else if (active!==end?.id) graph.edges.push(edge(active,n.id));
                if (target) graph.edges.push(edge(n.id,target));
                if (type==='condition' && end) graph.edges.push(edge(n.id,end.id,'no'));
            }
            active=n.id;
        },true);
    }
    editor.on('nodeSelected',num=>{
        const id=reverse.get(String(num));
        if (!drawing && id) select(id);
    });
    editor.on('nodeMoved',num=>{
        const id=reverse.get(String(num)), pos=editor.getNodeFromId(num);
        if (!drawing && id) change(()=>{
            const cur=get(id), dx=pos.pos_x-cur.x, dy=pos.pos_y-cur.y;
            for (const x of graph.nodes) if (x===cur || (cur.group && x.group===cur.group)) { x.x+=dx; x.y+=dy; }
        });
    });
    editor.on('nodeRemoved',num=>{
        const id=reverse.get(String(num));
        if (!drawing && id) remove(id);
    });
    for (const action of ['connectionCreated','connectionRemoved']) editor.on(action,e=>{
        if (drawing) return;
        const from=reverse.get(String(e.output_id)), to=reverse.get(String(e.input_id));
        if (from && to) change(()=>connect(from,action==='connectionCreated'?to:'',e.output_class==='output_2'?'no':'yes'));
    });
    function mode(visual) {
        if (!visual) root.classList.remove('fx-full');
        $('work').hidden = !visual;
        document.querySelector('#exchange-simple').hidden = visual;
        $('visual').setAttribute('aria-pressed',String(visual));
        $('simple').setAttribute('aria-pressed',String(!visual));
        if (visual && !started) {
            started = true;
            $('name').value = t.basic;
            arrange();
            draw();
            execute(false);
        }
    }
    async function request(action, params={}, upload=false) {
        const body = new FormData();
        body.append('payload',JSON.stringify({action,...params}));
        if (upload) for (const {id} of sources()) if (files.has(id) && (!params.graph || params.graph.nodes.some(x=>x.id===id && x.config.format!=='catalog'))) body.append('file_'+id,files.get(id));
        const res = await fetch(root.dataset.url.replaceAll('&amp;','&'), {method:'POST',body});
        if (!res.ok) throw Error(t.error);
        if (res.headers.get('Content-Disposition')?.includes('attachment')) {
            const a=document.createElement('a');
            a.href=URL.createObjectURL(await res.blob());
            a.download='exchange.'+output().format;
            a.click();
            setTimeout(()=>URL.revokeObjectURL(a.href),30000);
            return {};
        }
        const data=await res.json();
        if (data.error) {
            if (get(data.node)) select(data.node);
            throw Error(data.error);
        }
        return data;
    }
    const ref = () => current.id ? {id:current.id,revision:current.revision} : {};
    async function busy(fn) {
        if ($('work').inert) return;
        $('dialog').close();
        $('work').inert=true;
        message(t.busy);
        try {
            await fn();
            if ($('msg').textContent===t.busy) message(t.ready);
        } catch (e) {
            message(e instanceof SyntaxError ? t.error : e.message,true);
        } finally {
            $('work').inert=false;
            state();
        }
    }
    function review(data, config) {
        mode(false);
        document.dispatchEvent(new CustomEvent('ocn-exchange-review',{detail:{job:data.job,revision:data.revision,flow:config}}));
    }
    function execute(full) {
        if (full && sources().some(n=>n.config.format!=='catalog' && !files.has(n.id))) {
            select(sources().find(n=>n.config.format!=='catalog' && !files.has(n.id)).id);
            return message(t.missing,true);
        }
        const images=full && output()?.mode==='products' && Number(output().download_images)===1;
        if (images && !confirm(t.imageRisk+'\n'+(window.ocnRiskText||''))) return;
        busy(async()=>{
            trace={};
            draw();
            const params = full && !dirty && current.id ? ref() : {graph};
            const data = await request(full?'run':'preview',{...params,confirm_images:images?'1':'0',sample:Number($('size').value)},true);
            trace=data.trace || {};
            draw();
            message(t.ready+(data.rows===undefined?'':' · '+t.count+' '+data.rows));
            if (data.job) review(data,output());
        });
    }
    function reset(g,name,record={},old=false) {
        if (dirty && !confirm(t.discard)) return;
        $('dialog').close();
        files.clear();
        back.length=forward.length=0;
        trace={};
        current=record;
        versus='';
        graph=clone(g);
        for (const n of graph.nodes) n.config={...clone(defaults[n.type]),...n.config};
        for (const e of graph.edges) e.port ??= 'yes';
        dirty=old;
        active=graph.nodes.find(x=>x.type==='formula')?.id || graph.nodes[0].id;
        $('name').value=name;
        if (!record.id || graph.nodes.some(n=>!Number.isFinite(n.x) || !Number.isFinite(n.y))) arrange();
        else {
            const right=Math.max(...graph.nodes.map(n=>n.x+200));
            const bottom=Math.max(...graph.nodes.map(n=>n.y+126));
            const scale=Math.max(.55,Math.min(1,$('canvas').clientWidth/right,$('canvas').clientHeight/bottom));
            editor.zoom=editor.zoom_last_value=scale;
            editor.canvas_x=editor.canvas_y=0;
            editor.precanvas.style.transform='scale('+scale+')';
        }
        draw();
        message(t.stale);
    }
    function save(copy) {
        if (!copy && current.schedule && !confirm(t.risk+'\n\n'+(window.ocnRiskText || ''))) return;
        busy(async()=>{
            const data=await request('save',{...(copy?{}:ref()),name:$('name').value,graph,ocn_risk_ack:'1'});
            current=data.flow;
            dirty=false;
            message(t.saved);
        });
    }
    function panel(key) {
        $('title').textContent=t[key];
        $('list').replaceChildren();
        $('dialog').showModal();
    }
    function line(label,fn) {
        const el=document.createElement(fn?'button':'p');
        el.textContent=label;
        if (fn) {
            el.type='button';
            el.onclick=fn;
        }
        $('list').append(el);
    }
    function load(id,version) {
        busy(async()=>{
            const {flow}=await request('load',{id,version});
            reset(flow.graph,flow.name,flow,!!version);
        });
    }
    function open() {
        busy(async()=>{
            const {flows,profiles}=await request('list');
            panel('open');
            line(t.templates);
            for (const key of ['basic','branch','compare','convert','catalogExport','normalize','blank']) line(t[key],()=>reset(preset(key),t[key]));
            if (flows.length) line(t.mine);
            for (const f of flows) line(f.name+' · '+f.updated+' UTC',()=>load(f.id));
            if (profiles.length) line(t.profiles);
            for (const p of profiles) line(p.name+(p.kind==='export'?' · '+t.simple:''),()=>{
                if (p.kind==='export') {
                    $('dialog').close();
                    mode(false);
                    document.dispatchEvent(new CustomEvent('ocn-flow-export',{detail:p}));
                } else reset(preset('blank',p),p.name,{},true);
            });
        });
    }
    function journal(key) {
        busy(async()=>{
            const data=await request(key,ref());
            panel(key);
            if (data.analytics) line(Object.entries(data.analytics).map(([k,v])=>(k==='missing'?t.absent:t[k]||k)+' '+v).join(' · '));
            if (!data[key].length) line(t.empty);
            for (const r of data[key]) {
                if (key==='history') line('v'+r.version+' · '+r.name+' · '+r.updated+' UTC',()=>load(current.id,r.version));
                else line([r.date+' UTC','v'+r.version,t[r.source],r.status==='ok'?t.ok:(t[r.reason]||t.task_failed),t.count+' '+r.rows,t.issues+' '+r.issues,t.absent+' '+(r.missing||0),t.applied+' '+(r.applied||0),t[r.notification]||t.off].join(' · '),
                    r.job ? ()=>busy(async()=>{
                        const {flow}=await request('load',{id:current.id,version:r.version});
                        review(r,flow.graph.nodes.find(n=>n.type==='output').config);
                    }) : null);
            }
            if (key==='history') line(t.remove,()=>{
                if (confirm(t.risk+'\n\n'+(window.ocnRiskText || ''))) busy(async()=>{
                    await request('delete',{...ref(),ocn_risk_ack:'1'});
                    dirty=false;
                    reset(preset('basic'),t.basic);
                });
            });
        });
    }
    function mini() {
        const box=$('mini');
        box.replaceChildren();
        const x=Math.min(...graph.nodes.map(n=>n.x)),y=Math.min(...graph.nodes.map(n=>n.y));
        const k=Math.min(132/(Math.max(...graph.nodes.map(n=>n.x))-x+176),54/(Math.max(...graph.nodes.map(n=>n.y))-y+106));
        for (const n of graph.nodes) {
            const b=document.createElement('button');
            b.type='button'; b.title=t[n.type]+' · '+n.id;
            b.setAttribute('aria-label',b.title);
            b.classList.toggle('current',active===n.id);
            Object.assign(b.style,{left:(6+(n.x-x)*k)+'px',top:(6+(n.y-y)*k)+'px',width:176*k+'px',height:100*k+'px'});
            b.onclick=()=>{
                editor.canvas_x=$('canvas').clientWidth/2-(n.x+88)*editor.zoom;
                editor.canvas_y=$('canvas').clientHeight/2-(n.y+50)*editor.zoom;
                editor.precanvas.style.transform='translate('+editor.canvas_x+'px,'+editor.canvas_y+'px) scale('+editor.zoom+')';
                select(n.id);
            };
            box.append(b);
        }
    }
    $('duplicate').onclick=()=>add(get(active).type,get(active).config);
    $('full').onclick=()=>{root.classList.toggle('fx-full');root.scrollTop=0;};
    document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!$('dialog').open) root.classList.remove('fx-full');});
    $('exportFlow').onclick=()=>busy(async()=>{
        if (output()?.profile_id) throw Error(t.portable);
        await request('validate',{graph});
        const a=document.createElement('a');
        a.href=URL.createObjectURL(new Blob([JSON.stringify({schema:1,name:$('name').value,graph},null,2)],{type:'application/json'}));
        a.download='ocn-flow.json';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),30000);
    });
    $('importFlow').onclick=()=>$('json').click();
    $('json').onchange=()=>busy(async()=>{
        const f=$('json').files[0]; $('json').value='';
        if (!f || f.size>1048576) throw Error(t.error);
        const doc=JSON.parse(await f.text());
        if (doc.schema!==1 || typeof doc.name!=='string') throw Error(t.error);
        await request('validate',{graph:doc.graph});
        if (doc.graph.nodes.some(x=>x.config?.profile_id)) throw Error(t.portable);
        reset(doc.graph,doc.name.slice(0,80),{},true);
    });
    function mapping(n) {
        const prev=graph.edges.find(e=>e.to===n.id)?.from;
        const show=keys=>{
            const panel=$('pairs');
            const targets=[...new Set([...(output()?.fields||[]),'product_id','sku','model','name','price','quantity','manufacturer','category','image','images','description'])];
            panel.innerHTML=button('readFields','table-columns')+'<small>'+t.drop+'</small>';
            $('readFields').onclick=()=>busy(async()=>{
                const g=clone(graph);
                const end=g.nodes.find(x=>x.type==='output');
                if (!end || !prev) throw Error(t.error);
                const keep=new Set([prev]);
                for (let i=0;i<32;i++) for(const e of g.edges) if(keep.has(e.to)) keep.add(e.from);
                g.nodes=g.nodes.filter(x=>keep.has(x.id)||x===end);
                g.edges=g.edges.filter(e=>keep.has(e.from));
                for (const e of g.edges) if(!keep.has(e.to)) e.to=end.id;
                end.config={...defaults.output,mode:'file',format:'csv',fields:[]};
                const data=await request('preview',{graph:g,sample:10},true);
                show(Object.keys(data.trace[prev]?.rows[0]||{}));
            });
            if (!keys.length) return;
            const put=(a,b)=>{
                if (!keys.includes(a)||!targets.includes(b)) return;
                change(()=>{
                    n.config.fields=Object.fromEntries(Object.entries(n.config.fields).filter(([k,v])=>keys.includes(k)&&v!==b));
                    n.config.fields[a]=b;
                });
                show(keys);
            };
            for (const [i,items] of [keys,targets].entries()) {
                const column=document.createElement('div');
                column.innerHTML='<select aria-label="'+(i?t.output:t.source)+'">'+options(Object.fromEntries(items.map(k=>[k,k])))+'</select>';
                for (const k of items) {
                    const b=document.createElement('button');
                    b.textContent=k; b.type='button'; b.draggable=!i;
                    b.onclick=()=>column.firstChild.value=k;
                    if (!i) b.ondragstart=e=>e.dataTransfer.setData('text/plain',k);
                    else {
                        b.ondragover=e=>e.preventDefault();
                        b.ondrop=e=>{e.preventDefault();put(e.dataTransfer.getData('text/plain'),k);};
                    }
                    column.append(b);
                }
                panel.append(column);
            }
            panel.insertAdjacentHTML('beforeend',button('pair','link'));
            $('pair').onclick=()=>put(...[...panel.querySelectorAll('select')].map(x=>x.value));
        };
        show(Object.keys(trace[prev]?.rows[0]||{}));
    }
    let versus='';
    function debug(n) {
        const order=sources().map(x=>x.id);
        for (let i=0;i<graph.nodes.length;i++) for(const x of graph.nodes) {
            if (!order.includes(x.id)&&graph.edges.filter(e=>e.to===x.id).every(e=>order.includes(e.from))) order.push(x.id);
        }
        const idx=order.indexOf(n.id);
        const el=$('table').firstChild;
        el.insertAdjacentHTML('beforeend',button('prevStep','chevron-left',true)+button('nextStep','chevron-right',true)+
            '<select id="fx-versus" aria-label="'+t.versus+'">'+options({'':t.versus,...Object.fromEntries(order.filter(k=>k!==n.id).map(k=>[k,t[get(k).type]+' · '+k]))},versus)+'</select>');
        $('prevStep').disabled=idx<=0; $('nextStep').disabled=idx<0||idx===order.length-1;
        $('prevStep').onclick=()=>select(order[idx-1]); $('nextStep').onclick=()=>select(order[idx+1]);
        $('versus').onchange=e=>{versus=e.target.value;select(n.id);};
        if (!versus || versus===n.id || !trace[versus] || !trace[n.id]) return;
        const left=trace[versus],right=trace[n.id];
        const keys=[...$('table').querySelectorAll('thead th')].map(x=>x.textContent);
        $('table').querySelectorAll('tbody tr').forEach((tr,i)=>{
            const j=left.origins?.indexOf(right.origins?.[i]);
            const before=left.rows[j];
            [...tr.children].forEach((td,col)=>{
                const v=before?.[keys[col]];
                if (v===undefined || String(v)!==String(right.rows[i][keys[col]])) {
                    td.classList.add('fx-highlight');td.textContent=(v??'—')+' → '+td.textContent;
                }
            });
        });
    }
    function schedule() {
        panel('schedule');
        const s=current.schedule, inputs=sources().filter(n=>n.config.format!=='catalog');
        const field=(key,value,id=key)=>'<label>'+t[key]+'<input autocomplete="off" id="fx-'+id+'" value="'+esc(value)+'"></label>';
        const flag=k=>'<label><input type="checkbox" id="fx-'+k+'" '+(Number(s?.[k])?'checked':'')+'>'+t[k]+'</label>';
        const keys=['url','secret','pin'],limits=['auto_rows','auto_price','auto_stock'];
        const ident=(i,k)=>i?i+'-'+k:k;
        $('list').innerHTML=inputs.map((n,i)=>'<strong>'+esc(n.id)+'</strong>'+keys.map(k=>field(k,s?.sources?.[n.id]?.[k],ident(i,k))).join('')).join('')+
            '<label>'+t.interval+'<select id="fx-interval">'+options(choices(['15','60','360','1440']),s?.interval || 60)+'</select></label>'+
            field('min_rows',s?.min_rows||1)+flag('notify')+(output()?.profile_id?flag('auto_apply')+limits.map(k=>field(k,s?.[k]??10)).join(''):'<p>'+t.safe+'</p>');
        const ack=()=>confirm(t.autoRisk+'\n'+(window.ocnRiskText||''));
        const act=(action,params={},ask=false)=>()=>{
            if(ask && !ack()) return;
            busy(async()=>{
                current=(await request(action,{...ref(),...params,...(ask?{auto_ack:'1',ocn_risk_ack:'1'}:{})})).flow;
                message(t.saved);
                if (current.schedule) schedule();
            });
        };
        if (s) {
            line(t.next+' · '+s.next+' UTC · '+(t[s.state]||s.state)+' '+s.progress+'%');
            line(t.refresh,()=>busy(async()=>{
                const {flow}=await request('load',{id:current.id});
                if (flow.version!==current.version) throw Error(t.stale);
                current=flow; schedule();
            }));
            const k=s.state==='paused'?'resume':s.state==='waiting'?'enqueue':'pause';
            line(t[k],act(k,{},k!=='pause'&&!!s.auto_apply));
        }
        line(t.save,()=>{
            const auto=$('auto_apply')?.checked;
            const fields=Object.fromEntries(['interval','min_rows',...(auto?limits:[])].map(k=>[k,$(k).value]));
            fields.sources=Object.fromEntries(inputs.map((n,i)=>[n.id,Object.fromEntries(keys.map(k=>[k,$(ident(i,k)).value]))]));
            if ($('notify').checked) fields.notify='1';
            if (auto) fields.auto_apply='1';
            act('schedule',fields,auto)();
        });
        if (s) line(t.stop,act('unschedule'));
    }
    for (const k of Object.keys(icons)) $(k).onclick=()=>add(k);
    $('simple').onclick=()=>mode(false);
    $('visual').onclick=()=>mode(true);
    $('open').onclick=open;
    $('close').onclick=()=>$('dialog').close();
    $('history').onclick=()=>journal('history');
    $('runs').onclick=()=>journal('runs');
    $('schedule').onclick=schedule;
    $('save').onclick=()=>save(false);
    $('copy').onclick=()=>save(true);
    $('test').onclick=()=>execute(false);
    $('run').onclick=()=>execute(true);
    $('remove').onclick=()=>remove(active);
    $('undo').onclick=()=>travel(back,forward);
    $('redo').onclick=()=>travel(forward,back);
    $('fit').onclick=()=>change(()=>{},true);
    $('zoomIn').onclick=()=>editor.zoom_in();
    $('zoomOut').onclick=()=>editor.zoom_out();
    $('select').onchange=e=>select(e.target.value);
    $('name').oninput=()=>{dirty=true; state();};
    mode(false);
})();
