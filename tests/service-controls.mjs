import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import vm from 'node:vm';

const html=execFileSync('php',[fileURLToPath(new URL('settings-tabs.php',import.meta.url)),'running'],{encoding:'utf8'});
const script=html.match(/function checkRUNNING\(\)[\s\S]*?(?=<\/script>)/)[0];
function controls(answer, sweet) {
    const events={}, calls=[], disabled={};
    const values={'#SERVICE':'enable','#command':html.match(/id="command"[^>]*value="([^"]+)"/)[1]};
    function $(id) {
        if (typeof id==='function') return id();
        return {val(value){if(value===undefined)return values[id];values[id]=value;},
            prop(key,value){if(key==='disabled')disabled[id]=value;},
            submit(){calls.push(values['#command']);},click(fn){events[id]=fn;},
            each(){},keydown(){},on(){},change(fn){events[id+'.change']=fn;}};
    }
    const ctx={$, DVMSettings:{mount(){}},DVMOutcomes:{create(){return {};}},
        document:{getElementById(){}},openBox(command){calls.push(command);}};
    ctx.window=ctx;
    if (sweet) ctx.swal=(_,callback)=>callback(answer);
    else if (answer!==undefined) ctx.confirm=()=>answer;
    vm.runInNewContext(script,ctx);
    return {events,values,calls,disabled};
}
for (const sweet of [false,true]) {
    for (const answer of [false,undefined,true]) {
        const {events,calls}=controls(answer,sweet);
        events['#RESETALL']();events['#RESETCONF']();
        assert.deepEqual(calls.map(c=>c.split('/').pop()),answer===true?['resetall','resetconf']:[]);
    }
}
const {events,values,calls,disabled}=controls(false,false);
assert.match(values['#command'],/\/apply_service$/);
values['#SERVICE']='disable';
events['#SERVICE.change']();
assert.equal(disabled['#RESTART'],true);
events['#RESTART']();
assert.equal(calls.length,0);
assert.match(values['#command'],/\/apply_service$/);
values['#SERVICE']='enable';
events['#SERVICE.change']();
events['#RESTART']();
assert.match(calls[0],/\/restart$/);
assert.match(values['#command'],/\/apply_service$/);
console.log('PASS explicit reset confirmation and saved service commands');
