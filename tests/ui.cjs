// Optional browser-free DOM smoke test. Use jsdom 26.x in a separate development directory.
const {JSDOM} = require('jsdom');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const dir = path.join(__dirname,'../modules/Oppricing/templates/admin');
const read = id => fs.readFileSync(path.join(dir,'mod_oppricing_' + id + '.html.twig'),'utf8');
const source = read('index').match(/<div id="oppricing"[\s\S]*?<\/div>\s*<script/)[0].split('<script')[0];
const dom = new JSDOM(source,{url:'https://example.invalid/admin/oppricing',runScripts:'outside-only'});
const w = dom.window;
const doc = w.document;
const root = doc.getElementById('oppricing');
root.dataset.endpoint = '/api/admin/oppricing/dashboard';
root.dataset.token = 'synthetic';
const settingsEntry = process.env.OPPRICING_UI_SETTINGS || '';
root.dataset.openConfig = settingsEntry ? '1' : '0';
const $ = key => doc.getElementById('op-' + key);
$('dialog').showModal = function () { this.open = true; };
$('dialog').close = function () { this.open = false; };
const calls = [];
const example = {id:3,tld:'.example',operation:'register',status:'pending',cost:'10',cost_currency:'GBP',old:'12.00',
    new:'13.50',currency:'GBP',profit:'1.46',margin:'10.81',years:1,approvable:true,reason:'<img src=x onerror=1>'};
const model = {
    settings:{revision:1,mode:'review',account:7,sandbox:true,tlds:{},rules:{target:'10',fee:'4',processing:'1.50',step:'0.50',method:'margin'}},
    accounts:[{id:7,name:'Example <img>',test_mode:1}],permissions:{configure:true,export:true,automate:true,sync:true,approve:true,rollback:true},
    impact:'Existing renewals can change.',currency:'GBP',tax:'0',assigned:['.example'],assignment_ids:{'.example':9},rows:[example],page:1,total:1,
    last:{id:1,status:'ready'},counts:{pending:1},eligible:true
};
if (settingsEntry === 'denied') model.permissions.configure=false;
const respond = {
    dashboard:model,configure:true,approve:1,sync:{status:'ready'},calculate:{price:'13.50',profit:'1.46',margin:'10.81',payment:'0.54',processing:'1.50'},
    history:[{action:'applied',status:'applied',snapshot:{cost:{amount:example.cost,currency:'GBP'},calculation:{by_year:{1:example}},
        quotes:{portfolio:{done:true,reason:'',checked:1,after:42,digest:'customer-label-oracle'}}},operation:'register',actor:'staff:1',detail:example,id:8}],
    rollback_preview:{event:8,tld:example.tld,operation:'register',old:'13.50',new:'10.00',currency:'GBP',risk:{reason:'Below cost',by_year:{1:{price:'10.00',profit:'-1.90',margin:'-19.00',below_cost:true}},
        registration_impact:{by_year:{2:{price:'11.00',profit:'-10.00',below_cost:true}}}}}
};
w.fetch = async (url,options) => {
    const method = url.split('/').pop();
    assert.equal(options.method,'POST');
    assert.equal(options.headers['X-CSRF-TOKEN'],'synthetic');
    assert.equal(options.credentials,'same-origin');
    assert.equal(options.body.get('CSRFToken'),'synthetic');
    calls.push([method,JSON.parse(options.body.get('payload'))]);
    assert.ok(method in respond);
    return {ok:true,headers:{get:()=>'application/json'},json:async()=>({result:respond[method],error:null})};
};
const wait = ms => new Promise(resolve=>setTimeout(resolve,ms));
const click = async button => { button.click(); await wait(5); };
const action = name => [...$('dialog-body').querySelectorAll('button')].find(n => n.textContent === name);
(async () => {
    new w.Function(read('script').replace(/{%[^%]+%}/g,''))();
    await wait(10);
    if (settingsEntry === 'allowed') {
        assert.equal($('dialog').open,true);
        assert.equal($('heading').textContent,'Pricing configuration');
        assert.deepEqual(calls.map(c=>c[0]),['dashboard']);
        await click($('close'));
    } else if (settingsEntry === 'denied') {
        assert.equal($('dialog').open,false);
        assert.equal($('config').hidden,true);
        assert.match($('message').textContent,/requires the module configure/);
        assert.deepEqual(calls.map(c=>c[0]),['dashboard']);
        console.log('PASS native settings entry cannot open configuration without existing permission or submit writes');
        w.close();return;
    } else assert.equal($('dialog').open,false);
    assert.equal($('rows').querySelectorAll('tr').length,1);
    assert.equal(root.querySelectorAll('img').length,0);
    assert.ok($('rows').textContent.includes('10.81%'));
    await click($('all'));
    assert.equal($('approve').disabled,false);
    await click($('approve'));
    assert.ok(action('Apply these prices'));
    assert.equal(calls.length,1);
    await click(action('Apply these prices'));
    assert.deepEqual(calls.find(c=>c[0]==='approve')[1].ids,['3']);
    await click($('rows').querySelector('button'));
    assert.match($('dialog-body').textContent,/Term totals in GBP/);
    assert.ok($('dialog-body').querySelector('details details pre'));
    const evidence = $('dialog-body').querySelector('details details pre').textContent;
    assert.doesNotMatch(evidence,/customer-label-oracle|"after"/);
    assert.match(evidence,/"checked": 1/);
    await click(action('Preview rollback'));
    assert.equal($('dialog-body').querySelectorAll('table').length,2);
    assert.match($('dialog-body').textContent,/Affected registration totals/);
    assert.equal($('dialog-body').querySelectorAll('td.text-danger').length,2);
    assert.equal(action('Confirm rollback'),undefined);
    assert.match($('dialog-body').textContent,/Below cost/);
    await click($('close'));
    await click($('history'));
    assert.ok(action('Preview rollback'));
    assert.equal($('dialog-body').querySelector('select').value,'.example');
    await click($('close'));
    await click($('calculator'));
    const field = $('dialog-body').querySelector('input');
    field.value='10.00';
    field.dispatchEvent(new w.Event('input',{bubbles:true}));
    await wait(400);
    assert.match($('dialog-body').textContent,/13\.50 GBP/);
    await click($('close'));
    await click($('config'));
    const mode = $('dialog-body').querySelectorAll('select')[1];
    mode.value = 'automatic';
    mode.dispatchEvent(new w.Event('change'));
    assert.equal($('dialog-body').querySelector('input[type=checkbox]').checked,false);
    assert.ok($('dialog-body').textContent.includes(model.impact));
    await click($('close'));
    await click($('rules'));
    assert.ok(action('Save TLD rules'));
    await click(action('Save TLD rules'));
    const saved = calls.find(c=>c[0]==='configure')[1];
    assert.deepEqual(saved.opt,[]);
    assert.equal(saved.tld,'.example');
    assert.equal(saved.revision,1);
    assert.equal(saved.tld_id,9);
    await click($('sync'));
    assert.ok(calls.some(c=>c[0]==='sync'));
    assert.ok($('warning').hidden);
    assert.equal(new Set([...doc.querySelectorAll('[id]')].map(n=>n.id)).size,doc.querySelectorAll('[id]').length);
    console.log('PASS private staff DOM, selection, confirmation, held rollback, calculator, overrides, sync and escaping');
    w.close();
})().catch(e=>{ console.error(e); process.exitCode=1; });
