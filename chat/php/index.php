<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Flying Pigs Chat - The Sty</title>
<link rel="stylesheet" href="assets/chat.css">
</head>
<body>
<header class="banner">
  <img src="assets/banner.svg" alt="Flying pig at a radio in a farm field">
  <div class="banner-text">
    <h1>Flying Pigs Chat</h1>
    <p class="tagline">Club station W8PIG &middot; copy the Morse, click the stars to peek</p>
    <p class="credit">Artwork by Tess &mdash; K3TEA, FP-5173</p>
  </div>
</header>

<!-- ============ LOGIN ============ -->
<section id="login-view" class="panel">
  <h2>Enter the Sty</h2>
  <p>Club members only. Enter your callsign and your Flying Pigs
     membership number (FP#) as they appear on the club roster.</p>
  <form id="login-form">
    <label>Callsign
      <input id="login-call" type="text" autocomplete="off" autocapitalize="characters"
             placeholder="AC9HP" required>
    </label>
    <label>FP number
      <input id="login-fp" type="text" inputmode="numeric" autocomplete="off"
             placeholder="4286" required>
    </label>
    <button type="submit">Enter the shack</button>
    <p id="login-error" class="error" hidden></p>
  </form>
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
    <input id="ctl-wpm" type="range" min="5" max="40" step="1" value="18">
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
    <input id="ctl-readout" type="checkbox"> Show Morse readout (dots &amp; dashes) &mdash; off by default
  </label>
  <button id="ctl-test" type="button">Test tone (CQ)</button>
</section>

<footer class="fineprint center">
  Flying Pigs International QRP Club &middot; 73 and oink!
</footer>
<script src="assets/chat.js"></script>
</body>
</html>
