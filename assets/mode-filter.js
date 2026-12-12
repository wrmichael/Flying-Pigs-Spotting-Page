// Mode classification for filter chips: All / CW / SSB / FT8-Digi.
// Pure functions, no DOM - loaded by the page and unit-tested
// under node (tests/filter-test.js). Mirrored in PHP
// (fpspot_mode_class / fphunt_mode_class) - keep in sync.
// Voice modes (SSB/USB/LSB/AM/FM) group under the SSB chip;
// every digital mode (FT8, FT4, PSK, RTTY, JS8, ...) groups
// under FT8-Digi. Unknown/blank mode matches only "All".
(function (root) {
  var DIGI = ['FT8','FT4','FT2','PSK','PSK31','PSK63','PSK125','RTTY',
    'DIGI','DIGITAL','DATA','JS8','JT65','JT9','MSK144','SSTV','OLIVIA',
    'CONTESTIA','MFSK','FT8/FT4'];
  var VOICE = ['SSB','USB','LSB','AM','FM'];
  function classifyMode(mode) {
    var m = String(mode == null ? '' : mode).toUpperCase().trim();
    if (m === 'CW') return 'CW';
    if (VOICE.indexOf(m) >= 0) return 'SSB';
    if (DIGI.indexOf(m) >= 0 || m.indexOf('PSK') === 0) return 'DIGI';
    return '';
  }
  // filter: '' (all) | 'CW' | 'SSB' | 'DIGI'
  function matchesMode(mode, filter) {
    if (!filter) return true;
    return classifyMode(mode) === filter;
  }
  var api = { classifyMode: classifyMode, matchesMode: matchesMode };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.FPModeFilter = api;
})(typeof window !== 'undefined' ? window : this);
