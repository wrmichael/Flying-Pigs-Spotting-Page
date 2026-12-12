// Mode-filter unit tests: node tests/filter-test.js
'use strict';
const F = require('../assets/mode-filter.js');
let pass = 0, fail = 0;
function check(name, cond) {
  if (cond) { pass++; console.log('ok - ' + name); }
  else { fail++; console.log('FAIL - ' + name); }
}
check('CW classifies CW', F.classifyMode('CW') === 'CW');
check('SSB/USB/LSB/AM/FM are voice', ['SSB','USB','LSB','AM','FM']
  .every(m => F.classifyMode(m) === 'SSB'));
check('FT8/FT4 digi', F.classifyMode('FT8') === 'DIGI'
  && F.classifyMode('FT4') === 'DIGI');
check('PSK/RTTY/JS8 digi', ['PSK31','RTTY','JS8','DIGI','FT8/FT4']
  .every(m => F.classifyMode(m) === 'DIGI'));
check('lowercase handled', F.classifyMode(' ft8 ') === 'DIGI');
check('unknown/blank unclassified', F.classifyMode('') === ''
  && F.classifyMode('OTHER') === '' && F.classifyMode(null) === '');
check('All matches everything', F.matchesMode('CW', '')
  && F.matchesMode('', '') && F.matchesMode('FT8', ''));
check('CW chip only CW', F.matchesMode('CW', 'CW')
  && !F.matchesMode('FT8', 'CW') && !F.matchesMode('', 'CW'));
check('Digi chip catches FT8 not SSB', F.matchesMode('FT8', 'DIGI')
  && !F.matchesMode('SSB', 'DIGI'));
console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
