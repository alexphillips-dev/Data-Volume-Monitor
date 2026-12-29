import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {spawnSync} from 'node:child_process';

const root = new URL('../source/usr/local/emhttp/plugins/dvm/', import.meta.url);
const footer = fs.readFileSync(new URL('DVMfooter.page', root), 'utf8').replace(/\r\n/g, '\n');
const inline = footer.match(/<script type="text\/javascript">([\s\S]*?)<\/script>/)[1]
    .split('$(function()')[0].replace(/<\?[\s\S]*?\?>/g, '30000');
const helperPath = new URL('js/dvm-poll.js', root);

function harness(script = inline, entry = 'getDVMFooter') {
    let clock = 1000, nextTimer = 1;
    const scheduled = new Map(), requests = [], elements = {}, events = {};
    function $(selector) {
        if (typeof selector === 'function') return selector();
        const item = elements[selector] ??= {attrs:{}, content:'', label:''};
        const api = {length:1,
            html(value) { if (arguments.length) { item.content=value; return api; } return item.content; },
            text(value) { item.label=value; return api; },
            attr(name,value) { if (arguments.length===1) return item.attrs[name]; item.attrs[name]=value; return api; },
            toggleClass() { return api; }, removeClass() { return api; }, addClass() { return api; },
            append() { return api; }, remove() { return api; }
        };
        return api;
    }
    function request(options, success) {
        const item = {options, success, fail:null, always:null, aborted:false};
        const api = {done(fn) {item.success=fn;return api;}, fail(fn) {item.fail=fn;return api;}, always(fn) {item.always=fn;return api;},
            abort() {item.aborted=true;item.fail?.({},'abort');item.always?.();}};
        requests.push(item);return api;
    }
    $.get=(url,data,success)=>request({url,data},success);
    $.ajax=options=>request(options);
    class ClockDate extends Date { constructor(...args) {super(...(args.length?args:[clock]));} static now(){return clock;} }
    const context={$,Date:ClockDate,timers:{},console,document:{hidden:false},DVMDetails:{update(){},visible:()=>true},
        setTimeout(fn,delay) {const id=nextTimer++;scheduled.set(id,{fn,delay});return id;},
        clearTimeout(id) {scheduled.delete(id);},
        addEventListener(name,fn) {(events[name]??=[]).push(fn);},
        removeEventListener() {}
    };
    context.window=context;vm.createContext(context);
    if (fs.existsSync(helperPath)) vm.runInContext(fs.readFileSync(helperPath,'utf8'),context);
    vm.runInContext(script,context);
    if (entry) context[entry]();
    return {context,requests,elements,scheduled,
        tick() {const next=scheduled.entries().next().value;if(!next)return;scheduled.delete(next[0]);clock+=next[1].delay;next[1].fn();},
        resolve(index,body) {requests[index].success?.(body);requests[index].always?.();},
        fail(index) {requests[index].fail?.({},'timeout');requests[index].always?.();},
        leave() {(events.pagehide??[]).forEach(fn=>fn());},
        restore() {(events.pageshow??[]).forEach(fn=>fn({persisted:true}));}
    };
}

const cases={
    'a pending request does not overlap the next refresh'() {
        const h=harness();h.tick();assert.equal(h.requests.length,1);
    },
    'requests have a finite timeout'() {
        const h=harness();assert.ok(h.requests[0].options.timeout>0 && h.requests[0].options.timeout<=30000);
    },
    'failed initial loads have an explicit unavailable state'() {
        const h=harness();h.fail(0);assert.equal(h.elements['#dvm_footer'].attrs['data-dvm-state'],'stale');
    },
    'failure preserves last-success data and recovery clears stale state'() {
        const h=harness();h.resolve(0,{success:{dataAvailable:true,response:'first'}});
        const target=h.elements['#dvm_footer'];
        const timestamp=target.attrs['data-dvm-last-success'];assert.ok(timestamp);
        h.tick();h.fail(1);
        assert.equal(target.content,'first');assert.equal(target.attrs['data-dvm-state'],'stale');
        assert.equal(target.attrs['data-dvm-last-success'],timestamp);
        h.tick();h.resolve(2,{success:{dataAvailable:true,response:'new'}});
        assert.equal(target.content,'new');assert.equal(target.attrs['data-dvm-state'],'fresh');
    },
    'late responses after leaving the page cannot update the display'() {
        const h=harness();h.leave();h.resolve(0,{success:{dataAvailable:true,response:'late'}});
        assert.notEqual(h.elements['#dvm_footer']?.content,'late');
    },
    'invalid backend responses retain prior values and mark them stale'() {
        const h=harness();h.resolve(0,{success:{dataAvailable:true,response:'first'}});h.tick();
        h.resolve(1,{error:{response:'fixture failure'}});
        assert.equal(h.elements['#dvm_footer'].content,'first');
        assert.equal(h.elements['#dvm_footer'].attrs['data-dvm-state'],'stale');
    },
    'successful refreshes preserve the backend collection time and stale status'() {
        const h = harness();
        const firstSample = 1750000000;
        h.resolve(0, {success:{dataAvailable:true,response:'cached sample',collectedAt:firstSample,sampleStale:true}});
        const target = h.elements['#dvm_footer'];
        assert.equal(target.attrs['data-dvm-state'], 'stale');
        assert.match(target.attrs.title, /Last collected/);
        assert.ok(target.attrs.title.includes(new Date(firstSample * 1000).toLocaleString()));
        h.tick();
        h.resolve(1, {success:{dataAvailable:true,response:'new sample',collectedAt:firstSample + 60,sampleStale:false}});
        assert.equal(target.attrs['data-dvm-state'], 'fresh');
        assert.equal(target.content, 'new sample');
    },
    'outcome responses with a boolean success flag remain fresh'() {
        const source = `function openOutcomes() {
            DVMPoll.create({
                key: 'outcomes',
                requests: [{key: 'outcomes', validate: data => data.success === true}],
                render: () => {},
                onState: state => DVMPoll.annotate($('#outcomes'), null, state)
            }).start();
        }`;
        const h = harness(source, 'openOutcomes');
        h.resolve(0, {success:true,outcomes:[]});
        assert.equal(h.elements['#outcomes'].attrs['data-dvm-state'], 'fresh');
    },
    'metric query failure preserves last valid measurement while threshold-only errors remain fresh'() {
        const h=harness();h.resolve(0,{success:{dataAvailable:true,response:'first'}});
        const target=h.elements['#dvm_footer'], timestamp=target.attrs['data-dvm-last-success'];
        h.tick();h.resolve(1,{success:{dataAvailable:false,response:'backend error icons'}});
        assert.equal(target.content,'first');assert.equal(target.attrs['data-dvm-state'],'stale');
        assert.equal(target.attrs['data-dvm-last-success'],timestamp);
        h.tick();h.resolve(2,{success:{dataAvailable:true,response:'valid metrics with dvm-threshold-error'}});
        assert.equal(target.attrs['data-dvm-state'],'fresh');
        assert.equal(target.content,'valid metrics with dvm-threshold-error');
    },
    'dashboard keeps complete snapshots, isolates selections and suspends sampling'() {
        const h = harness(fs.readFileSync(new URL('js/dvm-dashboard.js',root),'utf8'), null);
        const listeners = new Set();
        const handlers = {}, nodes = {}, values = Array.from({length:10}, () => ({}));
        let expanded = true;
        function node(name) {
            return nodes[name] ??= {
                dataset:{}, append(){}, value:'eth0', isConnected:true, classList:{toggle(){}},
                getClientRects:()=>name === '.dvm-volumes' && !expanded ? [] : [1],
                addEventListener(event,fn) {handlers[event]=fn;listeners.add(fn);},
                removeEventListener(event,fn) {listeners.delete(fn);},
                setAttribute(key,value){this[key]=value;}, getAttribute(key){return this[key];},
                removeAttribute(key){delete this[key];}, querySelector:node,
                querySelectorAll(sel) {return sel === '.dvm-value' ? values : [];},
                replaceChildren(...opts) {this.options=opts;this.length=opts.length;}
            };
        }
        Object.assign(h.context, {
            document:node('document'), matchMedia:()=>({matches:true}),
            ResizeObserver:class {constructor(fn){handlers.resize=fn;} observe(){} disconnect(){}},
            Option:class {constructor(label,value){this.value=value;}}
        });
        const budget=Object.assign(node('.dvm-budget'),{hidden:true,firstChild:{},lastChild:{}});
        h.context.DVMDashboard.mount(node('tile'),30000,'Last Day',h.context.timers);
        const snapshot=(iface, value)=>({success:{dataAvailable:true,response:Array(10).fill(value).join(';'),
            iface,interfaces:['eth0','eth1'],sampleStale:false,collectedAt:1000}});
        assert.equal(h.requests.length,2);
        h.resolve(0,{success:{...snapshot('eth0','').success,dataAvailable:false}});
        assert.equal(node('select').options[1].value,'eth1');
        h.tick(); // position host control
        h.tick();
        const sample=snapshot('eth0','initial');
        sample.success.allowance={percent:60,remaining:400,size:1000,unit:'GB',reset:'2026-12-31'};
        h.resolve(2,sample);
        assert.match(budget.firstChild.textContent,/60.0% used/);
        assert.equal(budget.lastChild.value,60);
        assert.equal(values[0].innerHTML,'initial');
        h.tick();
        h.resolve(3,{success:{...snapshot('eth0','bad').success,response:'too;few'}});
        assert.equal(values[0].innerHTML,'initial');
        assert.equal(node('.dvm-collected').dataset.state,'stale');
        assert.match(budget.firstChild.textContent,/stale/);
        h.tick();
        node('select').value='eth1';
        handlers.change();
        assert.ok(budget.hidden);
        assert.ok(h.requests[1].aborted && h.requests[4].aborted);
        h.resolve(4,snapshot('eth0','late'));
        h.fail(5);
        assert.equal(node('.dvm-collected').textContent,'Unavailable');
        assert.equal(node('.dvm-wait').textContent,'Sampling…');
        expanded=false; handlers.resize();
        assert.ok(h.requests[6].aborted);
        h.tick(); h.resolve(7,snapshot('eth1','recovered'));
        assert.equal(values[9].innerHTML,'recovered');
        assert.equal(node('.dvm-collected').dataset.state,'fresh');
        expanded=true; handlers.resize();
        assert.equal(h.requests[8].options.data.iface,'eth1');
        h.resolve(8,{sample:null});
        assert.equal(node('.dvm-wait').textContent,'Live traffic unavailable');
        h.context.document.hidden=true; handlers.visibilitychange();
        assert.equal(h.scheduled.size,0);
        h.context.document.hidden=false; handlers.visibilitychange();
        assert.equal(h.requests.length,11);
        h.leave();
        assert.ok(h.requests[9].aborted && h.requests[10].aborted);
        h.context.DVMDashboard.dispose();
        assert.equal(listeners.size,0,'all graph and control listeners released');
        assert.equal(h.scheduled.size,0);
    },
    'collapsed details make no requests and overview keeps its last complete sample'() {
        const settings=fs.readFileSync(new URL('DVMsettings.page',root),'utf8');
        const script=settings.match(/<script type="text\/javascript">([\s\S]*?)<\/script>/)[1]
            .split('$(function()')[0].replace(/let filters = <\?[\s\S]*?\?>;/,'let filters = "";')
            .replace(/<\?[\s\S]*?\?>/g,'');
        const normalized=script.replace(/interval:\s*,/,'interval:30000,');
        const h=harness(normalized,'getDVMReports');
        assert.equal(h.requests.length,1);
        assert.equal(h.requests[0].options.data.mode,'lightreport');
        h.resolve(0,{success:{dataAvailable:true,response:'light first'}});
        assert.equal(h.elements['.dvm_lightreport'].content,'light first');
        h.tick();h.fail(1);
        assert.equal(h.elements['.dvm_lightreport'].content,'light first');
        assert.match(h.elements['#dvm_reports_status'].label,/stale/);
    },
    'back-forward cache restoration resumes polling with old requests fenced out'() {
        const h=harness();h.leave();h.restore();
        assert.equal(h.requests.length,2);
        h.resolve(1,{success:{dataAvailable:true,response:'current'}});h.resolve(0,{success:{dataAvailable:true,response:'old'}});
        assert.equal(h.elements['#dvm_footer'].content,'current');
    },
    'footer title preserves backslash sequences as plain attribute text'() {
        const line=footer.split('\n').find(line=>line.includes('var dvm_footer ='));
        const value='A\\x27 onclick=bad';
        const encoded=Buffer.from(value).toString('base64');
        const php=`<?php $dvm_config_primary=htmlspecialchars(base64_decode('${encoded}'),ENT_QUOTES,'UTF-8'); $dvm_footer_descr='Last Day'; ?>${line}`;
        const rendered=spawnSync('php',{input:php,encoding:'utf8'});
        assert.equal(rendered.status,0,rendered.stderr);
        let title;
        const $=markup=>{
            title=markup.match(/title='([^']*)'/)?.[1];
            const item={attr(name,value){if(name==='title')title=value;return item;}};
            return item;
        };
        new Function('$',rendered.stdout)($);
        assert.equal(title,value+' / Last Day');
    }
};
let failures=0;
for(const [name,test] of Object.entries(cases)) {
    try {test();console.log(`PASS ${name}`);}
    catch(error) {failures++;console.error(`FAIL ${name}: ${error.message}`);}
}
if(failures)process.exitCode=1;
