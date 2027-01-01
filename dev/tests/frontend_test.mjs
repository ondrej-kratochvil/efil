/**
 * Testy vykreslování: údaje od uživatelů se do stránky nesmí dostat jako HTML.
 * Spuštění: node dev/tests/frontend_test.mjs
 */
import { readFile } from 'node:fs/promises';

const PAYLOAD = `"'><img src=x onerror=alert(1)>`;

class El {
    constructor() {
        this.innerHTML = '';
        this.children = [];
        this.style = {};
        this.classList = { add() {}, remove() {}, toggle() {}, contains: () => false };
    }
    appendChild(child) { this.children.push(child); return child; }
    insertAdjacentHTML(_, html) { this.innerHTML += html; }
    setAttribute() {}
    addEventListener() {}
    querySelector() { return new El(); }
    querySelectorAll() { return []; }
    html() { return this.innerHTML + this.children.map(c => c.html()).join(''); }
}

const responses = {};
globalThis.window = globalThis;
globalThis.__BASE_PATH__ = '';
globalThis.location = { pathname: '/', search: '' };
globalThis.addEventListener = () => {};
globalThis.matchMedia = () => ({ matches: false });
globalThis.requestAnimationFrame = () => {};
globalThis.document = {
    createElement: () => new El(),
    getElementById: () => null,
    querySelectorAll: () => [],
    documentElement: new El(),
    body: new El(),
    hasFocus: () => false,
};
globalThis.fetch = async (url) => ({ ok: true, json: async () => responses[url.split('?')[0]] ?? [] });

const views = '../../assets/js/views/';
const state = await import('../../assets/js/state.js');
const { escapeHtml } = await import('../../assets/js/escape.js');

let failed = 0;
function check(name, ok, detail = '') {
    if (!ok) failed++;
    console.log(`[${ok ? 'PASS' : 'FAIL'}] ${name}${ok ? '' : ' | ' + detail}`);
}
function checkSafe(name, html) {
    const i = html.indexOf('<img');
    check(`${name}: bez cizího HTML`, i === -1, html.slice(Math.max(0, i - 80), i + 40));
    // uvozovka z údaje nesmí ukončit atribut
    check(`${name}: uvozovky převedené`, !html.includes(`"'>`), 'neošetřená uvozovka');
    check(`${name}: údaj se vykreslil`, html.includes('&lt;img'), 'údaj ve výstupu chybí');
}

// Pozvánka z e-mailu: kód se odešle až po přihlášení a potvrzení, a jen jednou
{
    const store = new Map();
    globalThis.sessionStorage = { getItem: k => store.get(k) ?? null, setItem: (k, v) => store.set(k, v), removeItem: k => store.delete(k) };
    globalThis.history = { replaceState() {}, pushState() {} };
    const api = await import('../../assets/js/api.js');
    const puvodniFetch = globalThis.fetch;
    const odeslano = [];
    globalThis.fetch = async (url, init) => { if (url.includes('join.php')) odeslano.push(JSON.parse(init.body).code); return { ok: true, json: async () => [] }; };
    location.search = '?invite=inv-abc';
    api.rememberInvite();
    location.search = '';
    check('pozvánka čeká na přihlášení', store.size === 1 && odeslano.length === 0);
    globalThis.confirm = () => true;
    await api.acceptInvite();
    await api.acceptInvite();
    check('pozvánka se po potvrzení odešle jednou', odeslano.join() === 'inv-abc', odeslano.join());
    location.search = '?invite=inv-def';
    api.rememberInvite();
    location.search = '';
    globalThis.confirm = () => false;
    await api.acceptInvite();
    check('bez potvrzení se pozvánka neodešle', odeslano.length === 1);
    globalThis.fetch = puvodniFetch;
}

check('escapeHtml', escapeHtml(PAYLOAD) === '&quot;&#39;&gt;&lt;img src=x onerror=alert(1)&gt;' && escapeHtml(null) === '' && escapeHtml(0) === '0');

const filament = { id: 1, user_display_id: 1, mat: PAYLOAD, man: PAYLOAD, man_id: 5, color: PAYLOAD, hex: PAYLOAD, loc: PAYLOAD, seller: PAYLOAD, price: 100, date: PAYLOAD, spool_id: 7, spool_weight: 200, initial_weight_grams: 1000, g: '900' };
const record = { id: 1, consumed_weight: 10, amount_grams: -10, consumption_date: PAYLOAD, note: PAYLOAD, manufacturer: PAYLOAD, material: PAYLOAD, color: PAYLOAD, inventory_name: PAYLOAD, user_email: PAYLOAD };
state.setFilaments([filament, { ...filament, id: 2 }]);
state.setOptions({ materials: { top: [PAYLOAD], others: [PAYLOAD] }, manufacturers: { top: [{ id: 5, name: PAYLOAD }], others: [] }, locations: [PAYLOAD], sellers: [PAYLOAD] });
state.setSpoolTemplates([{ id: 7, label: PAYLOAD, color: PAYLOAD, material: PAYLOAD, visual_description: PAYLOAD, manufacturers: [{ id: 5, name: PAYLOAD }] }]);
state.setUser({ id: 1, email: PAYLOAD, role: 'admin_efil' });
state.setStats({ total_weight_grams: 1, total_value_czk: 1, total_count: 1, consumed_30_days_grams: 1, material_distribution: [{ material: PAYLOAD, remaining_weight: 5 }], consumption_by_day: [] });

Object.assign(responses, {
    '/api/consumption/list.php': [record],
    '/api/consumption/get.php': record,
    '/api/users/list.php': [{ id: 2, email: PAYLOAD, is_owner: 0, inventory_role: 'read' }],
    '/api/inventory/list.php': [{ id: 1, name: PAYLOAD, role: PAYLOAD, is_owner: 0 }],
    '/api/spools/list.php': [{ id: 7, label: PAYLOAD, visual_description: PAYLOAD, manufacturers: [{ id: 5, name: PAYLOAD }] }],
    '/api/data/options.php': { manufacturers: [{ id: 5, name: PAYLOAD }] },
    '/api/manufacturers/list.php': [{ id: 5, name: PAYLOAD }],
    '/api/manufacturers/pending.php': [{ id: 5, proposed_name: PAYLOAD, current_approved_name: PAYLOAD, proposed_by_email: PAYLOAD }],
    '/api/admin/stats.php': { total_filaments: 1, top_inventories: [{ name: PAYLOAD, filament_count: 1, total_weight: 1 }], material_distribution: [{ material: PAYLOAD, count: 1, total_weight: 1 }], recent_activity: [record] },
});

async function view(name, file, fn, before = () => {}) {
    const el = new El();
    before(state.state);
    globalThis.document.getElementById = () => new El();
    const module = await import(views + file);
    await module[fn](el);
    checkSafe(name, el.html());
}

await view('materiály', 'wizard.js', 'renderMaterials');
await view('barvy', 'wizard.js', 'renderColors');
await view('seskupené filamenty', 'wizard.js', 'renderDetails');
await view('rozbalené filamenty', 'wizard.js', 'renderDetails', s => s.expandedGroups.add(`${PAYLOAD}|${PAYLOAD}|${PAYLOAD}`));
await view('čerpání', 'consume.js', 'renderConsume', s => { s.view = 'consume'; s.consumeId = 1; });
await view('přehled', 'stats.js', 'renderStats');
await view('uživatelé', 'users.js', 'renderUsers');
await view('přepnutí evidence', 'inventory-switch.js', 'renderInventorySwitch');
await view('účet', 'account.js', 'renderAccount');
await view('statistiky správce', 'admin-stats.js', 'renderAdminStats');
await view('typy cívek', 'spools.js', 'renderSpools');
await view('výrobci', 'manufacturers.js', 'renderManufacturers');
await view('formulář', 'form-view.js', 'renderForm', s => { s.editingId = 1; });
await view('formulář, vlastní vstup', 'form-view.js', 'renderForm', s => {
    s.formFieldsStatus = { mat: 'input', man: 'input', loc: 'input', seller: 'input', spool: 'input' };
    s.spoolInputValues = { color: PAYLOAD, material: PAYLOAD, desc: PAYLOAD };
});

// Úprava záznamu čerpání se vkládá přímo do body
document.body = new El();
const consume = await import(views + 'consume.js');
await consume.editConsumption(1);
checkSafe('úprava čerpání', document.body.html());

// Cívky vybraného výrobce se mají nabídnout ve skupině „Pro výrobce“
state.setOptions({ manufacturers: [{ id: 5, name: 'Prusament' }] });
state.setSpoolTemplates([{ id: 7, color: 'černá', manufacturers: [{ id: 5, name: 'Prusament' }] }]);
state.state.formFieldsStatus.spool = 'select';
globalThis.document.getElementById = id => (id === 'f-man' ? { value: '5' } : null);
const form = await import(views + 'form.js');
let html = '';
try { html = form.renderSpoolInput(null); } catch (e) { html = String(e); }
check('cívky vybraného výrobce ve vlastní skupině', html.includes('Pro výrobce Prusament'), html.slice(0, 120));

// Překlady: stejné klíče v obou jazycích
const keys = (o, p = '') => Object.entries(o).flatMap(([k, v]) => (typeof v === 'object' ? keys(v, `${p}${k}.`) : [p + k]));
const load = async lang => keys(JSON.parse(await readFile(new URL(`../../assets/i18n/${lang}.json`, import.meta.url), 'utf8')));
const [cs, en] = [await load('cs'), await load('en')];
const diff = [...cs.filter(k => !en.includes(k)), ...en.filter(k => !cs.includes(k))];
check('stejné klíče v cs.json a en.json', diff.length === 0, diff.join(', '));

console.log(`\nSelhalo: ${failed}`);
process.exit(failed ? 1 : 0);
