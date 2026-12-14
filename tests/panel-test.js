// Spot-panel sync unit tests: node tests/panel-test.js
'use strict';
const fs = require('fs');
const vm = require('vm');
let pass = 0, fail = 0;
function check(name, cond) {
  if (cond) { pass++; console.log('ok - ' + name); }
  else { fail++; console.log('FAIL - ' + name); }
}
// Minimal DOM stubs: spot.js only needs panelState exposed.
const el = () => ({ hidden: false, textContent: '', innerHTML: '',
  addEventListener() {}, focus() {}, classList: { add() {}, remove() {} } });
const sandbox = {
  console,
  document: {
    getElementById: () => el(),
    querySelectorAll: () => [],
    addEventListener() {}, hidden: false,
  },
  fetch: () => Promise.resolve({ json: () => Promise.resolve({ ok: false }) }),
  setInterval: () => 0,
};
sandbox.window = sandbox;
sandbox.window.localStorage = { getItem: () => '1', setItem() {} };
sandbox.window.addEventListener = () => {};
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(__dirname + '/../assets/spot.js', 'utf8'), sandbox);
const P = sandbox.window.FPSpotPanel;
check('panelState exposed', !!P);
const active = P.panelState({ freq_khz: 10106.7, band: '30M', mode: 'CW', minutes_left: 9 });
check('active: notice+QRT shown, QSY label',
  !active.noticeHidden && !active.qrtHidden &&
  active.submitLabel === 'Update my spot (QSY)');
check('active: notice text', /10106\.7 kHz \(30M CW\), 9 min left/.test(active.notice));
const expired = P.panelState(null);
check('expired: notice+QRT hidden, Spot me label',
  expired.noticeHidden && expired.qrtHidden &&
  expired.submitLabel === 'Spot me' && expired.notice === '');
console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
