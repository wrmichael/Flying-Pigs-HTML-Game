<?php
// Chat page. The login form is mode-aware: in shared mode
// (the awards database) FP members sign in with callsign +
// password; in standalone mode they sign in with callsign +
// FP number. Javelina (non-FP members) sign in or register
// with callsign + password in either mode. The mode and the
// awards-page link are passed to chat.js below.
require_once __DIR__ . '/db.php';
$chatShared = fpchat_is_shared();
$chatAwardsUrl = FPCHAT_AWARDS_URL;
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Flying Pigs Chat - The Sty</title>
<link rel="stylesheet" href="assets/chat.css">
<script>
var CHAT_MODE = <?php echo $chatShared ? "'shared'" : "'standalone'"; ?>;
var CHAT_AWARDS_URL = <?php echo json_encode($chatAwardsUrl); ?>;
</script>
</head>
<body>
<header class="banner">
  <img src="assets/banner.svg" alt="Flying pig at a radio in a farm field">
  <div class="banner-text">
    <h1>Flying Pigs Chat</h1>
    <p class="tagline" id="banner-tagline">Club station W8PIG &middot; copy the Morse, click the stars to peek</p>
    <p class="credit">Graphics by Tess &mdash; K3TEA, FP#-5173</p>
  </div>
</header>

<!-- ============ LOGIN ============ -->
<section id="login-view" class="panel">
  <h2>Enter the Sty</h2>
  <div id="fp-login">
  <?php if ($chatShared): ?>
  <p>FP members sign in with your callsign and the same
     password you use on the awards page. No account yet?
     <a id="awards-link" href="<?php echo htmlspecialchars($chatAwardsUrl, ENT_QUOTES, 'UTF-8'); ?>">Request a password on the awards page</a>.</p>
  <?php else: ?>
  <p>Club members only. Enter your callsign and your Flying Pigs
     membership number (FP#) as they appear on the club roster.
     FP numbers are negative, e.g. -4286 (the minus sign is
     optional when typing it).</p>
  <?php endif; ?>
  <form id="login-form">
    <label>Callsign
      <input id="login-call" type="text" autocomplete="off" autocapitalize="characters"
             placeholder="W8PIG" required>
    </label>
    <?php if ($chatShared): ?>
    <label>Password
      <input id="login-password" type="password" autocomplete="current-password"
             placeholder="Your awards-page password" required>
    </label>
    <?php else: ?>
    <label>FP number
      <input id="login-fp" type="text" inputmode="numeric" autocomplete="off"
             placeholder="-2000" required>
    </label>
    <?php endif; ?>
    <button type="submit">Enter the shack</button>
    <p id="login-error" class="error" hidden></p>
  </form>
  <p class="fineprint">Not an FP member?
    <button id="show-javelina" type="button" class="linklike">Sign in or register as a Javelina</button></p>
  </div>
  <div id="javelina-login" hidden>
    <p>Javelina are friends of the club without an FP number.
       You sign in with a callsign and password, and you show
       up in the sty marked <strong>Javelina</strong>, with no
       FP number. (FP members: use the member login above.)</p>
    <form id="javelina-form">
      <label>Callsign
        <input id="jav-call" type="text" autocomplete="off" autocapitalize="characters"
               placeholder="W1ABC" required>
      </label>
      <label>Password
        <input id="jav-password" type="password" autocomplete="current-password" required>
      </label>
      <button type="submit">Enter as a Javelina</button>
      <p id="jav-error" class="error" hidden></p>
    </form>
    <p class="fineprint">No Javelina account yet?
      <button id="show-jav-register" type="button" class="linklike">Register one</button>
      &middot; <button id="show-fp-login" type="button" class="linklike">Back to FP member login</button></p>
  </div>
  <div id="javelina-register" hidden>
    <p>Register as a Javelina: pick a callsign that is
       <strong>not</strong> on the club roster, give an email
       address and a password (at least 8 characters). Your
       account lives in the chat itself.</p>
    <form id="jav-register-form">
      <label>Callsign
        <input id="jav-reg-call" type="text" autocomplete="off" autocapitalize="characters"
               placeholder="W1ABC" required>
      </label>
      <label>Email
        <input id="jav-reg-email" type="email" autocomplete="email"
               placeholder="you@example.com" required>
      </label>
      <label>Password
        <input id="jav-reg-password" type="password" autocomplete="new-password" required>
      </label>
      <label>Password again
        <input id="jav-reg-password2" type="password" autocomplete="new-password" required>
      </label>
      <button type="submit">Register as a Javelina</button>
      <p id="jav-reg-error" class="error" hidden></p>
    </form>
    <p class="fineprint"><button id="show-jav-login" type="button" class="linklike">Back to Javelina sign-in</button></p>
  </div>
</section>

<!-- ============ CHAT ============ -->
<section id="chat-view" hidden>
  <div class="chat-layout">
    <div class="chat-main panel">
      <div class="chat-head">
        <span id="you-label"></span>
        <span id="idle-warning" class="idle-warning" hidden></span>
        <button id="logout-btn" type="button">Leave</button>
      </div>
      <div id="queue-status" class="queue-status" hidden></div>
      <div id="readout-wrap" hidden>
        <div class="readout-label">Copying: <span id="readout-call"></span></div>
        <div id="readout" aria-hidden="true"></div>
      </div>
      <div id="messages" aria-live="polite"></div>
      <form id="send-form">
        <input id="send-input" type="text" maxlength="500" autocomplete="off"
               placeholder="Type a message - the sty hears it in Morse...">
        <button type="submit">Send</button>
      </form>
    </div>
    <aside class="online panel">
      <h3>In the sty (<span id="online-count">0</span>)</h3>
      <ul id="online-list"></ul>
      <p class="fineprint">Members idle over 5 minutes are marked
        &#x1F4A4; idle. Idle over 15 minutes and you are booted
        back to the gate.</p>
      <div id="bots-panel" hidden>
        <h4>Alone in the sty?</h4>
        <p class="fineprint">You are the only member here. Add bots
          to listen to &mdash; simulated piggies who join the list
          and chat away in Morse, just like real members. They
          leave on their own if another member checks in.</p>
        <label>How many bots
          <select id="bots-count">
            <option value="1">1</option>
            <option value="2">2</option>
            <option value="3" selected>3</option>
            <option value="4">4</option>
            <option value="5">5</option>
          </select>
        </label>
        <button id="bots-toggle" type="button">Add bots to listen to</button>
        <p id="bots-status" class="fineprint" hidden></p>
      </div>
    </aside>
  </div>
</section>

<!-- ============ CONTROLS ============ -->
<section class="panel controls">
  <label>Morse speed
    <input id="ctl-wpm" type="range" min="5" max="60" step="1" value="18">
    <span id="ctl-wpm-val">18 WPM</span>
  </label>
  <label>Tone pitch
    <input id="ctl-pitch" type="range" min="300" max="1000" step="10" value="600">
    <span id="ctl-pitch-val">600 Hz</span>
  </label>
  <label>Theme
    <select id="ctl-theme">
      <option value="light">Light</option>
      <option value="dark" selected>Dark</option>
      <option value="vice">Vice Sty</option>
    </select>
  </label>
  <label class="check">
    <input id="ctl-sound" type="checkbox" checked> Morse sound on
  </label>
  <label class="check">
    <input id="ctl-morse" type="checkbox" checked> Morse code mode
  </label>
  <label class="check" id="ctl-readout-label">
    <input id="ctl-readout" type="checkbox"> Show Morse readout (dots &amp; dashes) &mdash; off by default
  </label>
  <label class="check" id="ctl-show-replay-label">
    <input id="ctl-show-replay" type="checkbox"> Show text after replay &mdash; off by default
  </label>
  <button id="ctl-test" type="button">Test tone (CQ)</button>
</section>

<footer class="fineprint center">
  Flying Pigs International QRP Club &middot; 73 and oink!
</footer>
<script src="assets/chat.js"></script>
</body>
</html>
