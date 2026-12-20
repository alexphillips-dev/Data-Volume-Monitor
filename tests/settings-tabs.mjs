import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const base = new URL('../source/usr/local/emhttp/plugins/dvm/', import.meta.url);
const source = fs.readFileSync(new URL('js/dvm-settings.js', base), 'utf8');
const page = fs.readFileSync(new URL('DVMcontrol.page', base), 'utf8');
const saved = new Map();

function mount(storage) {
    let focus, active, syncs = 0;
    const panels = Array.from(page.matchAll(/id="(dvm-panel-[a-z]+)" data-dvm-tab="([^"]+)"/g),
        ([,id,dvmTab]) => ({id,dataset:{dvmTab},contains:form=>['service','editor'].includes(form.id) && id==='dvm-panel-'+form.id,
            setAttribute(name,value){this[name]=value;}}));
    const forms = [['service'],['display','allowance','automation'],['primary','secondary'],['editor']].map(keys => ({
        id:keys[0], contains:panel=>keys.length>1 && keys.includes(panel.id.slice(10))
    }));
    const purge = {dataset:{dvmFor:'dvm-panel-display'}};
    const tabs = [];
    const list = {get childElementCount(){return tabs.length;}, append:tab=>tabs.push(tab)};
    const control = {
        querySelector:()=>list,
        querySelectorAll:name=>({'[data-dvm-tab]':panels,form:forms,'[data-dvm-for]':[purge]})[name],
        addEventListener(event,fn,capture){assert.ok(capture);this[event]=fn;}
    };
    const document = {createElement:()=>({
        setAttribute(name,value){this[name]=value;},
        addEventListener(event,fn){this[event]=fn;},
        focus(){focus=this.id;}
    })};
    const window = {sessionStorage:storage};
    vm.runInNewContext(source,{window,document});
    const init = () => window.DVMSettings.mount(control,panel=>{active=panel;syncs++;});
    init(); init();
    assert.equal(tabs.length,10);
    assert.equal(syncs,1);
    function expect(index, form) {
        assert.equal(active,panels[index]);
        assert.deepEqual(panels.filter(p=>!p.hidden),[panels[index]]);
        assert.deepEqual(forms.filter(f=>!f.hidden).map(f=>f.id),form ? [form] : []);
        assert.equal(purge.hidden,index!==1);
        tabs.forEach((tab,i)=>{
            assert.equal(tab.type,'button');
            assert.equal(tab['aria-selected'],String(i===index));
            assert.equal(tab.tabIndex,i===index ? 0 : -1);
            assert.equal(tab['aria-controls'],panels[i].id);
            assert.equal(panels[i]['aria-labelledby'],tab.id);
        });
    }
    function key(index,key,next) {
        tabs[index].keydown({key,preventDefault(){}});
        assert.equal(focus,tabs[next].id);
    }
    return {expect,key,click:i=>tabs[i].click(),invalid:i=>control.invalid({target:{closest:()=>panels[i]}})};
}
const storage = {getItem:k=>saved.get(k),setItem:(k,v)=>saved.set(k,v)};
const ui = mount(storage);
ui.expect(0,'service');
ui.key(0,'ArrowLeft',9);ui.expect(9);
ui.key(9,'ArrowRight',0);
ui.key(0,'End',9);ui.key(9,'Home',0);
ui.click(7);ui.expect(7,'editor');
ui.key(7,'ArrowRight',8);ui.expect(8);
mount(storage).expect(8);
ui.click(1);ui.expect(1,'display');
ui.click(3);ui.expect(3,'display');
ui.invalid(2);ui.expect(2,'display');
ui.click(4);ui.expect(4,'primary');
ui.click(5);ui.expect(5,'primary');
mount(storage).expect(5,'primary');
const blocked = mount({getItem(){throw Error();},setItem(){throw Error();}});
blocked.expect(0,'service');blocked.click(6);blocked.expect(6);
console.log('PASS settings tabs, shared forms, validation, keyboard navigation and session restoration');
