// Table search for the Sty + Wild tables: whatever you type is
// matched against every displayed field (callsign, FP#, name,
// state/country, freq, band, mode, power, comment, source and
// spotter/SNR detail). Case-insensitive substring; a multi-word
// query requires every term to match somewhere (AND), so
// "brian 40m" and "fp-57 cw" both work. Pure functions, no DOM -
// loaded by the page and unit-tested under node
// (tests/search-test.js). The query is deliberately NOT persisted
// in localStorage: a stale search hiding piggies on the next
// visit would just confuse.
(function (root) {
  function norm(s) {
    return String(s == null ? '' : s).toLowerCase();
  }
  function fmtFreq(khz) {
    var n = Number(khz);
    if (!isFinite(n)) return '';
    return (Math.round(n * 10) / 10).toString().replace(/\.0$/, '');
  }
  // One searchable haystack per spot row, with the variants a
  // person might type: FP# as 4286 / -4286 / fp4286 / fp-4286,
  // freq in kHz (7030, 7030.0) and MHz (7.030), power as 5 / 5w.
  function searchText(s) {
    if (!s) return '';
    var bits = [s.callsign, s.name, s.state, s.country, s.band,
      s.mode, s.comment, s.spotter, s.skimmer, s.psk_heard_by,
      s.spotted_utc];
    if (s.fpn) {
      // Displayed negative (-4286); match every sign variant.
      var mag = Math.abs(s.fpn);
      bits.push(mag, '-' + mag, 'fp' + mag, 'fp-' + mag,
        'fp ' + mag, 'fp -' + mag);
    }
    if (s.is_javelina) bits.push('javelina');
    else if (!s.fpn) bits.push('club');
    if (s.freq_khz != null) {
      bits.push(fmtFreq(s.freq_khz), Number(s.freq_khz).toFixed(1),
        (Number(s.freq_khz) / 1000).toFixed(3));
    }
    if (s.power_w != null) bits.push(s.power_w, s.power_w + 'w',
      s.power_w + ' w');
    if (s.sources) {
      s.sources.forEach(function (src) {
        bits.push(src === 'rbn' ? 'rbn' : src === 'psk' ? 'psk'
          : 'cluster');
      });
    }
    if (s.snr != null) bits.push(s.snr + ' db', s.snr + 'db');
    if (s.psk_snr != null) bits.push(s.psk_snr + ' db',
      s.psk_snr + 'db');
    if (s.psk_rx) bits.push('heard by ' + s.psk_rx);
    if (s.age_min != null) bits.push(s.age_min + ' min ago');
    if (s.minutes_left != null) bits.push(s.minutes_left + ' min');
    return norm(bits.filter(function (b) {
      return b != null && b !== '';
    }).join(' '));
  }
  function matchesSearch(s, query) {
    var q = norm(query).trim();
    if (!q) return true;
    var hay = searchText(s);
    return q.split(/\s+/).every(function (term) {
      return hay.indexOf(term) !== -1;
    });
  }
  var api = { searchText: searchText, matchesSearch: matchesSearch };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.FPTableSearch = api;
})(typeof window !== 'undefined' ? window : this);
