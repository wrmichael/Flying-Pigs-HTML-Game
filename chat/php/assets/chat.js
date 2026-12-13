// Flying Pigs Chat - frontend
// Polls api.php; plays new messages as Morse (WebAudio);
// message text stays behind stars until clicked.
'use strict';

// ---------------- Morse ----------------
var MORSE = {
  A:'.-',B:'-...',C:'-.-.',D:'-..',E:'.',F:'..-.',G:'--.',H:'....',
  I:'..',J:'.---',K:'-.-',L:'.-..',M:'--',N:'-.',O:'---',P:'.--.',
  Q:'--.-',R:'.-.',S:'...',T:'-',U:'..-',V:'...-',
  W:'.--',X:'-..-',Y:'-.--',Z:'--..',
  '1':'.----','2':'..---','3':'...--','4':'....-','5':'.....',
  '6':'-....','7':'--...','8':'---..','9':'----.','0':'-----',
  '.':'.-.-.-',',':'--..--','?':'..--..',"'":'.----.','!':'-.-.--',
  '/':'-..-.','(':'-.--.',')':'-.--.-','&':'.-...',':':'---...',
  ';':'-.-.-.','=':'-...-','+':'.-.-.','-':'-....-','_':'..--.-',
  '"':'.-..-.','$':'...-..-','@':'.--.-.'
};
var audioCtx = null;
// Playback queue: exactly ONE message plays at a time. Messages
// that arrive while one is playing stay hidden in this queue
// (not rendered at all) until their turn comes up.
var playQueue = [];   // items: {m: message} or {raw: 'text'}
var playing = false;
var playingEl = null; // element of the message keying now (if any)

// Live dot/dash readout: session-only and OFF on every page
// load. It is deliberately NOT read from localStorage - an
// older version saved it, so a member who had ever turned it
// on got Morse instead of stars on every later visit. The
// checkbox turns it on for this visit only; reloading the
// page turns it off again.
var readoutOn = false;
try { localStorage.removeItem('fpchat_readout'); } catch (e) {}

function settings() {
  return {
    wpm:   parseInt(localStorage.getItem('fpchat_wpm') || '18', 10),
    pitch: parseInt(localStorage.getItem('fpchat_pitch') || '600', 10),
    theme: localStorage.getItem('fpchat_theme') || 'dark',
    sound: localStorage.getItem('fpchat_sound') !== '0',
    readout: readoutOn,
    // Morse mode: per-user, ON by default, persisted in
    // localStorage so it survives page reloads (unlike the
    // readout, which resets every visit). OFF = plain-text
    // chat: messages appear at once as readable text, with
    // no Morse audio, no queue and no stars.
    morse: localStorage.getItem('fpchat_morse') !== '0',
    // Show the text automatically after a replay finishes:
    // per-user, OFF by default, persisted in localStorage.
    // OFF = after a replay the text stays behind stars until
    // clicked (like the first play). ON = the text is shown
    // as soon as the replay's keying ends.
    showAfterReplay: localStorage.getItem('fpchat_show_replay') === '1'
  };
}
function ensureAudio() {
  if (!audioCtx) {
    var AC = window.AudioContext || window.webkitAudioContext;
    if (AC) audioCtx = new AC();
  }
  if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume();
}
// ---- Keyer ----
// ONE oscillator + ONE gain node for a whole transmission.
// Every element is scheduled on the audio clock up front and
// the gain is driven fully to zero at the exact end of each
// element, so the gaps are true silence:
//   dit = 1 unit, dah = 3 units, 1 unit between elements in
//   a letter, 3 units between letters, 7 units between words
//   ("PARIS " measures exactly 50 units).
// The old per-element oscillators stopped after their gain
// envelope ended and used long ramps that ate into the gaps,
// so the tone bled across the silences and dahs ran together
// and sounded too long.
var keyer = null; // {osc, gain, timer, generation, done}
var keyerGeneration = 0;

function gainRamp(param, value, when) {
  if (typeof param.linearRampToValueAtTime === 'function') {
    param.linearRampToValueAtTime(value, when);
  } else {
    param.setValueAtTime(value, when);
  }
}
// Silence the current transmission at once. If finish is
// true, its completion callback runs (once) so the playback
// queue advances and the message loses its "playing" mark.
function stopMorse(finish) {
  var k = keyer;
  keyer = null;
  keyerGeneration++;
  if (!k) return;
  if (k.timer) clearTimeout(k.timer);
  try {
    var now = audioCtx ? audioCtx.currentTime : 0;
    if (typeof k.gain.gain.cancelScheduledValues === 'function') {
      k.gain.gain.cancelScheduledValues(now);
    }
    k.gain.gain.setValueAtTime(0, now);
    k.osc.stop(now + 0.01);
  } catch (e) { /* already stopped */ }
  if (finish && k.done) { var d = k.done; k.done = null; d(); }
}
// Append one symbol to the live dot/dash readout after delayMs.
// Checked at fire time, so toggling the readout mid-message
// starts/stops it cleanly. No-op while the readout is off,
// and no-op in plain-text mode (no Morse is playing).
function readoutPush(text, delayMs) {
  setTimeout(function () {
    if (!settings().morse || !settings().readout) return;
    var el = document.getElementById('readout');
    if (!el) return;
    el.textContent += text;
    // Keep the strip bounded: show the tail of a long message.
    if (el.textContent.length > 220) {
      el.textContent = el.textContent.slice(-220);
    }
    el.scrollLeft = el.scrollWidth;
  }, Math.max(0, delayMs));
}
function readoutReset(label) {
  var wrap = document.getElementById('readout-wrap');
  var el = document.getElementById('readout');
  var call = document.getElementById('readout-call');
  if (el) el.textContent = '';
  if (call) call.textContent = label || '';
  if (wrap) wrap.hidden = !(settings().readout && settings().morse);
}

// Play one string as Morse; calls done() when finished.
// If the readout is enabled, dots/dashes appear in time with
// the tones (space between letters, ' / ' between words).
function playMorse(text, done) {
  if (!settings().sound || !text) { if (done) done(); return; }
  ensureAudio();
  if (!audioCtx) { if (done) done(); return; }
  var unit = (1200 / settings().wpm) / 1000; // seconds per dit
  // Short attack/release, always completed INSIDE the element
  // so a ramp can never spill into the following gap.
  var rise = Math.min(0.004, unit / 4);
  var startT = audioCtx.currentTime + 0.06;
  var t = startT;
  var osc = audioCtx.createOscillator();
  var gain = audioCtx.createGain();
  osc.type = 'sine';
  osc.frequency.value = settings().pitch;
  gain.gain.setValueAtTime(0, startT);
  osc.connect(gain); gain.connect(audioCtx.destination);
  var upper = text.toUpperCase();
  for (var i = 0; i < upper.length; i++) {
    var ch = upper[i];
    if (ch === ' ') { // word gap: a full 7 units of silence
      readoutPush(' / ', (t - startT) * 1000);
      t += unit * 7;
      continue;
    }
    var code = MORSE[ch];
    if (!code) continue;
    for (var j = 0; j < code.length; j++) {
      var dur = (code[j] === '.') ? unit : unit * 3;
      readoutPush(code[j], (t - startT) * 1000);
      // Element on at t, fully off again at t + dur.
      gain.gain.setValueAtTime(0, t);
      gainRamp(gain.gain, 0.25, t + rise);
      if (dur > rise * 2) gain.gain.setValueAtTime(0.25, t + dur - rise);
      gainRamp(gain.gain, 0, t + dur);
      t += dur;
      if (j < code.length - 1) t += unit; // 1 unit between elements
    }
    var next = upper[i + 1];
    if (next && next !== ' ') {
      readoutPush(' ', (t - startT) * 1000);
      t += unit * 3; // 3 units between letters
    } else if (next === ' ') {
      readoutPush(' ', (t - startT) * 1000);
      // The space itself adds the 7-unit word gap.
    }
  }
  gain.gain.setValueAtTime(0, t);
  var gen = ++keyerGeneration;
  var timer = setTimeout(function () {
    if (gen !== keyerGeneration) return; // superseded / stopped
    keyer = null;
    if (done) done();
  }, Math.max(0, (t - startT) * 1000) + 30);
  keyer = { osc: osc, gain: gain, timer: timer, generation: gen, done: done };
  osc.start(startT);
  osc.stop(t + 0.05);
}

// ---------------- Playback queue ----------------
// One message at a time. A queued message is rendered (as
// stars) only when its turn starts; until then it stays
// completely hidden and a "waiting" counter shows instead.
function updateQueueStatus() {
  var el = document.getElementById('queue-status');
  if (!el) return;
  var n = playQueue.length;
  el.hidden = n === 0;
  el.textContent = n === 0 ? '' :
    n + (n === 1 ? ' message' : ' messages') +
    ' waiting in the buffer to be copied...';
}
// The Test tone button must not play on top of a message being
// keyed: it is disabled while any Morse transmission is playing
// (a chat message, or a test tone itself) and in plain-text
// mode, where there is no Morse at all. Re-enabled as soon as
// the queue drains.
function updateTestButton() {
  var test = document.getElementById('ctl-test');
  if (!test) return;
  test.disabled = !settings().morse || playing;
  test.title = !settings().morse
    ? 'Turn Morse code mode on to test a tone'
    : (playing ? 'Copying a message — wait for the keying to finish' : '');
}
// Replay buttons: one per message. A button is disabled in
// plain-text mode (there is no Morse to replay), while its
// own message is the one being keyed, or while a replay of
// it is already queued or playing. It stays enabled while
// OTHER messages key: a replay joins the same one-at-a-time
// queue instead of playing on top.
function updateReplayButtons() {
  var box = document.getElementById('messages');
  if (!box) return;
  var kids = box.children;
  for (var i = 0; i < kids.length; i++) {
    var div = kids[i];
    var btn = div._replayBtn;
    if (!btn) continue;
    btn.disabled = !settings().morse || playingEl === div || !!div._replayPending;
    btn.title = !settings().morse
      ? 'Turn Morse code mode on to replay'
      : (playingEl === div ? 'Copying now — wait for the keying to finish'
      : (div._replayPending ? 'Replay queued — wait for it to play'
      : 'Replay this message in Morse'));
  }
}
// Drop the "replay queued/playing" mark from every message,
// e.g. on logout (the buffer is dropped with it) or when
// Morse mode is switched off (the buffer is flushed as text).
function clearReplayPending() {
  var box = document.getElementById('messages');
  if (!box) return;
  var kids = box.children;
  for (var i = 0; i < kids.length; i++) {
    kids[i]._replayPending = false;
  }
  updateReplayButtons();
}
function playNext() {
  var item = playQueue.shift();
  updateQueueStatus();
  if (!item) { playing = false; playingEl = null; updateTestButton(); updateReplayButtons(); return; }
  playing = true;
  updateTestButton();
  if (item.raw) { // test tone etc: sound only, nothing to render
    readoutReset('W8PIG');
    playMorse(item.raw, playNext);
    return;
  }
  if (item.replay) { // replay of a message already on screen
    var rm = item.m;
    var rel = item.replay;
    playingEl = rel;
    rel.classList.add('playing');
    // The keying plays behind stars again, exactly like the
    // first play - hide the text even if the reader peeked
    // while the replay was waiting in the buffer.
    if (rel._hideForReplay) rel._hideForReplay();
    if (rel._hint) rel._hint.textContent = 'replaying now - click to peek at the text';
    readoutReset(rm.callsign);
    playMorse('DE ' + rm.callsign + ' ' + rm.body, function () {
      playingEl = null;
      rel.classList.remove('playing');
      rel._replayPending = false;
      // The replay is over. By default the text stays behind
      // stars until clicked (like the first play); only when
      // the "show after replay" option is on is it shown at
      // once (unless the reader already peeked mid-replay).
      if (settings().showAfterReplay) {
        if (rel._revealAfterReplay) rel._revealAfterReplay();
      } else if (rel._hint && !rel._revealed()) {
        rel._hint.textContent = 'click to copy the text';
      }
      updateReplayButtons();
      playNext();
    });
    updateReplayButtons();
    return;
  }
  var m = item.m;
  var el = addMessage(m); // appears now, as stars, at its turn
  playingEl = el;
  el.classList.add('playing');
  if (el._hint) el._hint.textContent = 'copying now - click to peek at the text';
  readoutReset(m.callsign);
  playMorse('DE ' + m.callsign + ' ' + m.body, function () {
    playingEl = null;
    el.classList.remove('playing');
    if (el._hint && !el._revealed()) {
      el._hint.textContent = 'click to copy the text';
    }
    updateReplayButtons();
    playNext();
  });
  updateReplayButtons();
}
function enqueueMessage(m) {
  // Plain-text mode, own messages and sound-off arrivals are
  // shown at once; everything else waits its turn in the buffer.
  if (!settings().morse || (me && m.callsign === me.call) || !settings().sound) {
    addMessage(m);
    return;
  }
  playQueue.push({ m: m });
  updateQueueStatus();
  if (!playing) playNext();
}
function flushQueue() {
  // Sound turned off mid-stream: stop buffering and show
  // everything that was waiting, in order.
  var waiting = playQueue;
  playQueue = [];
  updateQueueStatus();
  waiting.forEach(function (item) {
    if (item.replay) {
      // A replay that never got to play: drop it, show the
      // message's text again and free its replay button.
      item.replay._replayPending = false;
      if (item.replay._revealNow) item.replay._revealNow();
      return;
    }
    if (item.m) addMessage(item.m);
  });
  updateReplayButtons();
}
// Replay a message already on screen: hide its text behind
// stars again and key it a second time. The replay joins the
// same one-at-a-time queue as new messages, so it never plays
// on top of a message being keyed. The button is disabled
// while its own message is keying or a replay of it is
// already queued, so a message can never have two replays
// waiting at once.
function requestReplay(div, m) {
  if (!settings().morse) return;
  if (playingEl === div || div._replayPending) return;
  if (div._hideForReplay) div._hideForReplay();
  div._replayPending = true;
  if (div._hint) div._hint.textContent = 'replay queued - click to peek at the text';
  updateReplayButtons();
  playQueue.push({ replay: div, m: m });
  updateQueueStatus();
  if (!playing) playNext();
}

// ---------------- API ----------------
function api(action, params) {
  var body = new URLSearchParams();
  body.set('action', action);
  Object.keys(params || {}).forEach(function (k) { body.set(k, params[k]); });
  return fetch('api.php', { method: 'POST', body: body })
    .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'bad_response' }; }); });
}

// ---------------- State ----------------
var me = null;          // {call, fp, name, state, admin}
var lastId = 0;
var pollTimer = null;
var heartbeatTimer = null;
var userActive = false; // set by any interaction, consumed by heartbeat
['keydown', 'mousedown', 'touchstart', 'click'].forEach(function (ev) {
  document.addEventListener(ev, function () { userActive = true; }, { passive: true });
});

var $ = function (id) { return document.getElementById(id); };

// ---------------- Messages ----------------
function starsFor(text) {
  // One star per character, spaces kept so word shape shows.
  return text.replace(/./g, function (c) { return c === ' ' ? '  ' : '*'; });
}
// FP numbers display negative (FP#-4286); 0 is a Javelina.
// Math.abs first so an already-negative value from the
// server is never double-negated.
function fmtFp(fp) {
  var n = Math.abs(parseInt(fp, 10) || 0);
  return n === 0 ? '' : '-' + n;
}
function fmtTime(ts) {
  var d = new Date(ts * 1000);
  return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}
function addMessage(m) {
  var box = $('messages');
  var div = document.createElement('div');
  div.className = 'msg' + (me && m.callsign === me.call ? ' own' : '');
  var meta = document.createElement('div');
  meta.className = 'meta';
  var call = document.createElement('span');
  call.className = 'call';
  call.textContent = m.callsign;
  meta.appendChild(call);
  meta.appendChild(document.createTextNode(
    (fmtFp(m.fpn) === '' ? ' · Javelina · ' : ' · FP#' + fmtFp(m.fpn) + ' · ') + fmtTime(m.created_at)));
  // Replay: re-keys this message in Morse (see requestReplay).
  // Disabled in plain-text mode and while this message is
  // keying or a replay of it is already queued - see
  // updateReplayButtons.
  var replay = document.createElement('button');
  replay.type = 'button';
  replay.className = 'replay';
  replay.textContent = '↻ Replay';
  replay.title = 'Replay this message in Morse';
  replay.addEventListener('click', function () {
    requestReplay(div, m);
    userActive = true;
  });
  meta.appendChild(replay);
  var body = document.createElement('div');
  // Plain-text mode: the message is readable text from the
  // start - no stars, no click-to-hide. Morse mode: stars
  // until clicked, as before.
  var plain = !settings().morse;
  body.className = 'body' + (plain ? '' : ' stars');
  body.textContent = plain ? m.body : starsFor(m.body);
  body.title = plain ? '' : 'Click to reveal';
  var hint = document.createElement('div');
  hint.className = 'hint';
  hint.textContent = plain ? '' : 'click to copy the text';
  var revealed = plain;
  body.addEventListener('click', function () {
    if (!settings().morse) return; // plain mode: text stays text
    revealed = !revealed;
    body.textContent = revealed ? m.body : starsFor(m.body);
    body.classList.toggle('stars', !revealed);
    hint.textContent = revealed ? 'click to hide again' : 'click to copy the text';
    userActive = true;
  });
  div.appendChild(meta); div.appendChild(body); div.appendChild(hint);
  box.appendChild(div);
  box.scrollTop = box.scrollHeight;
  div._hint = hint;
  div._revealed = function () { return revealed; };
  // Reveal a starred message at once, e.g. Morse mode
  // switched off mid-transmission. No-op when the text is
  // already shown (plain mode, or already clicked open).
  div._revealNow = function () {
    if (revealed) return;
    revealed = true;
    body.textContent = m.body;
    body.classList.remove('stars');
    body.title = '';
    hint.textContent = '';
  };
  // Hide the text behind stars again for a replay, and show
  // it again when the replay has finished. _hideForReplay is
  // also used when the replay's turn starts, so the keying
  // always plays behind stars even if the reader peeked
  // while the replay was waiting in the buffer.
  div._hideForReplay = function () {
    if (revealed) {
      revealed = false;
      body.textContent = starsFor(m.body);
      body.classList.add('stars');
      body.title = 'Click to reveal';
    }
  };
  div._revealAfterReplay = function () {
    if (revealed) return;
    revealed = true;
    body.textContent = m.body;
    body.classList.remove('stars');
    body.title = '';
    hint.textContent = 'click to hide again';
  };
  div._replayBtn = replay;
  updateReplayButtons();
  return div;
}

// ---------------- Online list ----------------
function renderOnline(list) {
  var ul = $('online-list');
  ul.innerHTML = '';
  $('online-count').textContent = list.length;
  list.forEach(function (p) {
    var li = document.createElement('li');
    if (p.idle) li.className = 'idle';
    var top = document.createElement('span');
    top.textContent = (p.idle ? '\u{1F4A4} ' : '') + p.call +
      (p.admin ? ' ' : '');
    if (p.admin) {
      var b = document.createElement('span');
      b.className = 'badge'; b.textContent = 'club leader';
      top.appendChild(b);
    }
    if (p.bot) {
      var bb = document.createElement('span');
      bb.className = 'badge bot'; bb.textContent = 'bot';
      top.appendChild(bb);
    }
    var sub = document.createElement('span');
    sub.className = 'sub';
    sub.textContent = p.javelina ? 'Javelina'
      : p.name + ' · ' + p.state + ' · FP#' + fmtFp(p.fp) +
      (p.bot ? ' · simulated piggy' : '') +
      (p.idle ? ' · idle' : '');
    if (p.javelina) {
      var jb = document.createElement('span');
      jb.className = 'badge javelina'; jb.textContent = 'Javelina';
      top.appendChild(jb);
    }
    li.appendChild(top); li.appendChild(sub);
    ul.appendChild(li);
  });
}

// ---------------- Solo bots ----------------
// Offered by the server only while you are the ONLY real
// member in the room. Bots join the online list flagged as
// bots and their messages arrive through the normal poll, so
// they key out in Morse one at a time behind stars, exactly
// like a real member's. The server removes them on its own
// if another real member checks in.
var botsState = null;
var botsWereOn = false;
function addSysMessage(text) {
  var box = $('messages');
  if (!box) return;
  var div = document.createElement('div');
  div.className = 'msg sys';
  div.textContent = text;
  box.appendChild(div);
  box.scrollTop = box.scrollHeight;
}
function renderBots(st) {
  if (!st) return;
  var wasOn = botsWereOn;
  botsState = st;
  botsWereOn = !!st.enabled;
  var panel = $('bots-panel');
  if (!panel) return;
  panel.hidden = !st.alone; // the offer exists only when alone
  var btn = $('bots-toggle');
  var status = $('bots-status');
  var sel = $('bots-count');
  if (st.enabled) {
    btn.textContent = 'Remove bots';
    sel.disabled = true;
    sel.value = String(st.bots.length || sel.value);
    status.hidden = false;
    status.textContent = 'Bots in the sty: ' + st.bots.join(', ') +
      ' - listen for them in Morse. Send a message and one will answer.';
    if (!wasOn && me) {
      addSysMessage(st.bots.join(', ') +
        ' checked into the sty (bots - simulated piggies to listen to).');
    }
  } else {
    btn.textContent = 'Add bots to listen to';
    sel.disabled = false;
    status.hidden = true;
    status.textContent = '';
    if (wasOn && me) addSysMessage('The bots have left the sty.');
  }
}
$('bots-toggle').addEventListener('click', function () {
  if (!me) return;
  ensureAudio();
  userActive = true;
  var turningOn = !(botsState && botsState.enabled);
  var params = turningOn
    ? { enabled: '1', count: $('bots-count').value }
    : { enabled: '0' };
  api('bots', params).then(function (res) {
    if (!res.ok) {
      if (res.booted) { bootedOut(); return; }
      var status = $('bots-status');
      if (status && res.error) {
        status.hidden = false;
        status.textContent = res.error;
      }
      if (res.bots) renderBots(res.bots);
      return;
    }
    renderOnline(res.online);
    renderBots(res.bots);
  }).catch(function () { /* next poll resyncs the panel */ });
});

// ---------------- Session flow ----------------
// Enter the room from a login/session payload (the same
// shape the login and session API actions return).
function enterRoom(res) {
  me = res.you;
  lastId = res.last_id;
  $('messages').innerHTML = '';
  res.history.forEach(function (m) { addMessage(m); });
  renderOnline(res.online);
  renderBots(res.bots);
  showChat();
  startLoops();
}
function showChat() {
  $('login-view').hidden = true;
  $('chat-view').hidden = false;
  $('you-label').textContent = me.javelina
    ? me.call + ' · Javelina'
    : me.call + ' · ' + me.name + ' · ' + me.state + ' · FP#' + fmtFp(me.fp);
  $('send-input').focus();
}
function showLogin(msg) {
  if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  if (heartbeatTimer) { clearInterval(heartbeatTimer); heartbeatTimer = null; }
  playQueue = []; // drop anything still buffered
  stopMorse(false); // and silence anything mid-transmission
  playing = false;
  playingEl = null;
  updateQueueStatus();
  updateTestButton();
  clearReplayPending();
  botsState = null;
  botsWereOn = false;
  var bp = $('bots-panel');
  if (bp) bp.hidden = true;
  me = null;
  $('chat-view').hidden = true;
  $('login-view').hidden = false;
  var err = $('login-error');
  if (msg) { err.textContent = msg; err.hidden = false; }
}
function bootedOut() {
  showLogin('You were idle too long and have been booted from the sty. Log in again to rejoin.');
}

function startLoops() {
  // Poll for new messages every 3 seconds.
  pollTimer = setInterval(function () {
    api('poll', { after: lastId }).then(function (res) {
      if (!res.ok) { if (res.booted) bootedOut(); return; }
      res.messages.forEach(function (m) { enqueueMessage(m); });
      lastId = res.last_id;
      renderOnline(res.online);
      renderBots(res.bots);
      var warn = $('idle-warning');
      if (res.you_idle) {
        warn.hidden = false;
        warn.textContent = 'You are marked idle - move or type within ' +
          Math.max(0, Math.round(res.idle_in / 60)) + ' min or you will be booted.';
      } else {
        warn.hidden = true;
      }
    }).catch(function () { /* network blip; next poll retries */ });
  }, 3000);
  // Heartbeat every 20 seconds; reports real activity only.
  heartbeatTimer = setInterval(function () {
    var wasActive = userActive;
    userActive = false;
    api('heartbeat', { active: wasActive ? '1' : '0' }).then(function (res) {
      if (!res.ok) { if (res.booted) bootedOut(); return; }
      renderOnline(res.online);
      renderBots(res.bots);
    }).catch(function () { /* ignore */ });
  }, 20000);
}

$('login-form').addEventListener('submit', function (e) {
  e.preventDefault();
  ensureAudio(); // unlock audio on the login click
  var err = $('login-error');
  err.hidden = true;
  // Shared mode: callsign + password. Standalone mode:
  // callsign + FP number. The form renders the right field
  // for the mode; send whichever is present.
  var params = { callsign: $('login-call').value };
  var pw = $('login-password');
  var fp = $('login-fp');
  if (pw) params.password = pw.value;
  if (fp) params.fp = fp.value;
  api('login', params).then(function (res) {
    if (!res.ok) {
      err.textContent = res.error || 'Login failed.';
      err.hidden = false;
      return;
    }
    enterRoom(res);
  });
});

// Javelina sign-in (callsign + password, either mode).
$('javelina-form').addEventListener('submit', function (e) {
  e.preventDefault();
  ensureAudio();
  var err = $('jav-error');
  err.hidden = true;
  api('login', {
    callsign: $('jav-call').value,
    password: $('jav-password').value
  }).then(function (res) {
    if (!res.ok) {
      err.textContent = res.error || 'Login failed.';
      err.hidden = false;
      return;
    }
    enterRoom(res);
  });
});

// Javelina registration (callsign + email + password).
$('jav-register-form').addEventListener('submit', function (e) {
  e.preventDefault();
  ensureAudio();
  var err = $('jav-reg-error');
  err.hidden = true;
  api('register_javelina', {
    callsign: $('jav-reg-call').value,
    email: $('jav-reg-email').value,
    password: $('jav-reg-password').value,
    password2: $('jav-reg-password2').value
  }).then(function (res) {
    if (!res.ok) {
      err.textContent = res.error || 'Registration failed.';
      err.hidden = false;
      return;
    }
    enterRoom(res);
  });
});

// Login-panel toggles (FP member / Javelina sign-in / register).
function showLoginPanel(which) {
  $('fp-login').hidden = which !== 'fp';
  $('javelina-login').hidden = which !== 'jav';
  $('javelina-register').hidden = which !== 'reg';
}
$('show-javelina').addEventListener('click', function () { showLoginPanel('jav'); });
$('show-jav-register').addEventListener('click', function () { showLoginPanel('reg'); });
$('show-fp-login').addEventListener('click', function () { showLoginPanel('fp'); });
$('show-jav-login').addEventListener('click', function () { showLoginPanel('jav'); });

// On load: if a session already exists (own login, or a
// login made on the awards page and adopted by single
// sign-on), go straight into the room.
api('session', {}).then(function (res) {
  if (res.ok) enterRoom(res);
}).catch(function () { /* not logged in; the form stays */ });

$('send-form').addEventListener('submit', function (e) {
  e.preventDefault();
  var input = $('send-input');
  var text = input.value.trim();
  if (!text) return;
  input.value = '';
  userActive = true;
  api('send', { body: text }).then(function (res) {
    if (!res.ok && res.booted) bootedOut();
    // The message itself arrives on the next poll.
  });
});

$('logout-btn').addEventListener('click', function () {
  api('logout', {}).then(function () { showLogin(); });
});

// ---------------- Controls ----------------
function applyControls() {
  var s = settings();
  document.documentElement.setAttribute('data-theme', s.theme);
  $('ctl-wpm').value = s.wpm;
  $('ctl-wpm-val').textContent = s.wpm + ' WPM';
  $('ctl-pitch').value = s.pitch;
  $('ctl-pitch-val').textContent = s.pitch + ' Hz';
  $('ctl-theme').value = s.theme;
  $('ctl-sound').checked = s.sound;
  $('ctl-morse').checked = s.morse;
  // The readout, the show-after-replay option and the test
  // tone only apply in Morse mode; in plain-text mode they
  // are disabled and the readout strip stays hidden. The
  // test tone is also disabled while a message is being
  // keyed (see updateTestButton).
  var ro = $('ctl-readout');
  ro.checked = s.readout;
  ro.disabled = !s.morse;
  var rol = $('ctl-readout-label');
  if (rol) rol.classList.toggle('disabled', !s.morse);
  var sr = $('ctl-show-replay');
  if (sr) {
    sr.checked = s.showAfterReplay;
    sr.disabled = !s.morse;
  }
  var srl = $('ctl-show-replay-label');
  if (srl) srl.classList.toggle('disabled', !s.morse);
  updateTestButton();
  updateReplayButtons();
  var wrap = $('readout-wrap');
  if (wrap) wrap.hidden = !(s.readout && s.morse);
  var tag = $('banner-tagline');
  if (tag) tag.textContent = s.morse
    ? 'Club station W8PIG · copy the Morse, click the stars to peek'
    : 'Club station W8PIG · plain-text chat, no Morse';
  var input = $('send-input');
  if (input) input.placeholder = s.morse
    ? 'Type a message - the sty hears it in Morse...'
    : 'Type a message to chat...';
}
$('ctl-wpm').addEventListener('input', function () {
  localStorage.setItem('fpchat_wpm', $('ctl-wpm').value); applyControls();
});
$('ctl-pitch').addEventListener('input', function () {
  localStorage.setItem('fpchat_pitch', $('ctl-pitch').value); applyControls();
});
$('ctl-theme').addEventListener('change', function () {
  localStorage.setItem('fpchat_theme', $('ctl-theme').value); applyControls();
});
$('ctl-sound').addEventListener('change', function () {
  localStorage.setItem('fpchat_sound', $('ctl-sound').checked ? '1' : '0');
  if (!$('ctl-sound').checked) {
    flushQueue();      // show everything waiting first...
    stopMorse(true);   // ...then silence the current message
  }
});
$('ctl-readout').addEventListener('change', function () {
  // Session only: never saved, so the next page load starts
  // with the readout off and messages masked as stars again.
  readoutOn = !!$('ctl-readout').checked;
  try { localStorage.removeItem('fpchat_readout'); } catch (e) {}
  applyControls();
});
$('ctl-show-replay').addEventListener('change', function () {
  // Per-user, persisted: survives page reloads. OFF by default.
  try { localStorage.setItem('fpchat_show_replay', $('ctl-show-replay').checked ? '1' : '0'); } catch (e) {}
  applyControls();
});
$('ctl-morse').addEventListener('change', function () {
  // Per-user, persisted: survives page reloads.
  var on = !!$('ctl-morse').checked;
  try { localStorage.setItem('fpchat_morse', on ? '1' : '0'); } catch (e) {}
  if (!on) {
    // Morse switched off mid-stream: show the message being
    // keyed as text at once, flush the buffer as text, then
    // silence the keyer. Messages already shown as text are
    // left alone - nothing is re-keyed when Morse comes back.
    if (playingEl && playingEl._revealNow) playingEl._revealNow();
    flushQueue();
    stopMorse(true);
  }
  applyControls();
});
$('ctl-test').addEventListener('click', function () {
  if (!settings().morse || playing) return; // no Morse audio in
  // plain-text mode, and never on top of a message being keyed
  ensureAudio();
  // Joins the same one-at-a-time queue as chat messages.
  playQueue.push({ raw: 'CQ CQ DE W8PIG K' });
  updateQueueStatus();
  if (!playing) playNext();
});
applyControls();
