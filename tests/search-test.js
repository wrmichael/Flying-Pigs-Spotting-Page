// Table-search unit tests: node tests/search-test.js
'use strict';
const S = require('../assets/table-search.js');
let pass = 0, fail = 0;
function check(name, cond) {
  if (cond) { pass++; console.log('ok - ' + name); }
  else { fail++; console.log('FAIL - ' + name); }
}
const sty = { callsign: 'KB9BVN', fpn: -57, name: 'Brian', state: 'IN',
  freq_khz: 7030, band: '40M', mode: 'CW', power_w: 5,
  comment: 'CQ FP sprint', spotted_utc: '19:11', minutes_left: 25 };
const wild = { callsign: 'F8PIG', fpn: -4022, name: 'Pierre',
  state: 'FRANCE', freq_khz: 14074.5, band: '20M', mode: 'FT8',
  sources: ['psk', 'cluster'], spotter: 'OK1ABC', skimmer: 'K1ABC',
  snr: -7, psk_rx: 14, psk_snr: -7, psk_heard_by: 'K1ABC',
  comment: 'QRP', age_min: 3 };
const jav = { callsign: 'W9JAV', fpn: 0, is_javelina: 1, name: '',
  state: 'OH', freq_khz: 3560, band: '80M', mode: 'SSB' };

check('empty query matches everything',
  S.matchesSearch(sty, '') && S.matchesSearch(wild, '  ')
  && S.matchesSearch(jav, null));
check('partial callsign, any case',
  S.matchesSearch(sty, 'bvn') && S.matchesSearch(sty, 'KB9'));
check('partial name', S.matchesSearch(sty, 'bri')
  && S.matchesSearch(wild, 'pier'));
check('FP# bare, negative, fp and fp- prefixes',
  S.matchesSearch(sty, '57') && S.matchesSearch(sty, '-57')
  && S.matchesSearch(sty, 'fp57') && S.matchesSearch(sty, 'FP-57')
  && S.matchesSearch(sty, 'fp -57')
  && S.matchesSearch(wild, '4022') && S.matchesSearch(wild, '-4022')
  && S.matchesSearch(wild, 'fp4022') && S.matchesSearch(wild, 'fp-4022'));
check('state and country', S.matchesSearch(sty, 'in')
  && S.matchesSearch(wild, 'france'));
check('freq kHz and MHz', S.matchesSearch(sty, '7030')
  && S.matchesSearch(sty, '7.030') && S.matchesSearch(wild, '14074'));
check('band and mode', S.matchesSearch(sty, '40m')
  && S.matchesSearch(wild, 'ft8'));
check('comment and power', S.matchesSearch(sty, 'sprint')
  && S.matchesSearch(sty, '5w'));
check('source and spotter detail', S.matchesSearch(wild, 'psk')
  && S.matchesSearch(wild, 'cluster') && S.matchesSearch(wild, 'ok1')
  && S.matchesSearch(wild, 'heard by 14')
  && S.matchesSearch(wild, '-7'));
check('javelina label', S.matchesSearch(jav, 'javelina'));
check('multi-term AND across fields',
  S.matchesSearch(sty, 'brian 40m cw')
  && S.matchesSearch(wild, 'pierre ft8 france'));
check('multi-term fails if any term misses',
  !S.matchesSearch(sty, 'brian 20m')
  && !S.matchesSearch(wild, 'pierre cw'));
check('no match', !S.matchesSearch(sty, 'xyzzy')
  && !S.matchesSearch(wild, 'kb9bvn'));
console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
