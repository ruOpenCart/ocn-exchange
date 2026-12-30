// Optional local Playwright check. Run only through clean.py --flow.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
(async()=>{
    const browser = await chromium.launch({headless:true});
    try {
        const page = await browser.newPage({viewport:{width:1520,height:1024}});
        const errors=[];
        page.on('pageerror',e=>errors.push(e.message));
        page.setDefaultTimeout(8000);
        const loc = s=>page.locator(s);
        await page.goto(process.env.TEST_URL);
        await page.fill('#input-username','tester');
        await page.fill('#input-password',process.env.LAB_PASS);
        await page.click('#form-login button[type=submit]');
        await page.waitForSelector('#menu-ocn');
        await page.goto(await loc('#menu-ocn a[href*="ocn_exchange/module/exchange"]').first().evaluate(a=>a.href));
        const click = id=>loc('#fx-'+id).click();
        const wait = async()=> {
            await page.waitForSelector('#fx-work:not([inert])');
            assert.equal(await loc('#fx-msg.fx-error').count(),0,await loc('#fx-msg').textContent());
        };
        try {
            assert(await loc('#exchange-simple').isVisible());
            assert.equal(await loc('#fx-visual').textContent(),process.env.LAB_LANG==='ru-ru'?'Конструктор обмена':'Exchange builder');
            await click('visual');
            await wait();
            assert.equal(await loc('#fx-table tbody tr').count(),8);
            assert.equal(await loc('#fx-table td.fx-highlight').first().textContent(),'125');
            const block = loc('#fx-canvas .fx-formula');
            const pos = await block.boundingBox();
            await page.mouse.move(pos.x+40,pos.y+27);
            await page.mouse.down();
            await page.mouse.move(pos.x+55,pos.y+58,{steps:6});
            await page.mouse.up();
            assert((await block.boundingBox()).y > pos.y+20);
            await click('undo');
            await click('replace');
            await click('undo');
            await click('redo');
            await click('undo');
            await click('save');
            await wait();
            await click('history');
            await loc('#fx-list button').first().waitFor();
            await click('close');
            await click('schedule');
            await click('close');
            await loc('#fx-select').selectOption('n1');
            await loc('#fx-upload').setInputFiles({name:'test.csv',mimeType:'text/csv',buffer:Buffer.from('product_id;price;quantity\n100001;20;3\n')});
            await click('test');
            await wait();
            await loc('#fx-select').selectOption('n3');
            assert.equal(await loc('#fx-table td.fx-highlight').first().textContent(),'25');
            await click('run');
            await loc('#exchange-import.active').waitFor();
            await click('visual');
            await page.setViewportSize({width:390,height:860});
            assert(await loc('#fx-test').isVisible());
            await page.waitForFunction(()=>window.innerWidth===390 && document.querySelector('#flow-root').clientWidth>260);
            await page.evaluate(()=>Promise.allSettled(document.getAnimations().filter(a=>a instanceof CSSTransition).map(a=>a.finished)));
            const sizes=await loc('#flow-root').evaluate(el=>[el.clientWidth,el.scrollWidth,...[...el.children].map(x=>x.offsetWidth)]);
            assert(sizes[1]<=sizes[0]+1, JSON.stringify(sizes));
            await click('save');
            await wait();
            await click('open');
            await loc('#fx-list button').filter({hasText:'Flow Vendor'}).click();
            await loc('#fx-select').selectOption('n2');
            assert.match(await loc('#fx-fields').textContent(),/#\d+/);
            await click('simple');
            assert(await loc('#exchange-simple').isVisible());
            assert.deepEqual(errors,[]);
            console.log('UI OK',process.env.LAB_LANG);
        } catch(e) {
            console.log('UI failure',errors,await loc('#fx-msg').allTextContents());
            throw e;
        }
    } finally {
        await browser.close();
    }
})().catch(e=>{console.error(e.message.split('Call log')[0].slice(0,200));process.exitCode=1;});
