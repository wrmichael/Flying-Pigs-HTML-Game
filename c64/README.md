# Flying Pigs CW Trainer — Commodore 64 version

A CW (Morse code) trainer for the Commodore 64, written in 6502
assembly. You're the pig at the rig in a Flying Pig QRP Club
International contest: stations call **CQ FP**, you copy the
callsign, answer, copy the exchange, and log it. Clean copy wins
the sty.

## What you need

- A Commodore 64 (any model) with a 1541 disk drive (or SD2IEC /
  Ultimate II+ / Pi1541 — any device that reads a `.d64` image), or
- The VICE emulator (`x64` / `x64sc`), and
- A TV/monitor and a keyboard. No joystick needed.

## How to play on a real C64

1. Copy `flying-pigs-cw-trainer.d64` to your disk / SD card.
2. At the READY prompt type:

   ```
   LOAD"*",8,1
   RUN
   ```

   (On an SD2IEC the device number may be 8, 9, 10 or 11 — use
   whichever yours is. The program loads at $0801 and autostarts
   with a `SYS 2061` BASIC stub, so plain `RUN` works.)
3. The splash screen appears: big gold **W8PIG** lettering,
   Indiana-Jones movie-title style, while the SID repeatedly sends
   `CQ CQ FP W8PIG K` in Morse at 40 WPM — the club call, matching
   the web version. (Wayne's own call, AC9HP, is on the credits
   page and the final sign-off.)
4. Press any key to go to the title screen. It shows the club
   call **W8PIG** — the Flying Pigs International QRP Club
   station. Press **C** for a credits page (created by Wayne R.
   Michael, **AC9HP**, for the Flying Pigs International QRP
   Club, club call **W8PIG**); any key on the credits page
   takes you back to the title screen. Any other key on the
   title screen starts the game.
5. Enter **your callsign** (up to 10 characters, A–Z and 0–9).
   Leave it blank and press RETURN — a random US-style callsign
   (e.g. `K3AB`, `W7XY`) is assigned to you for the sprint.
6. Pick your speed: `1` = 10 WPM, `2` = 15 WPM, `3` = 20 WPM.
7. Play 10 QSOs:
   - Press `H` to hear the CQ (`CQ FP DE <callsign> K`).
     You may press `H` again to hear it again — each replay
     costs 5 points.
   - Type the callsign you heard and press RETURN.
   - Press `A` to answer. The game keys your callsign and the
     exchange in Morse: `<their call> DE <your call> <RST>
     <name> <state> <FP number or power>`.
     Press `R` to hear the exchange again (−5 points),
     or RETURN to go on to logging.
   - Log the QSO: type the **RST** (3 digits), **name**,
     **state** (2 letters), and **FP number** (for club members)
     or **power** (e.g. `5W`, for non-members), pressing RETURN
     after each one.
   - You get a score for the QSO, with the sent exchange shown
     next to what you logged, and the running contest log.
8. After 10 QSOs you get your total score and your pig rank,
   from **Piglet in Training** up to **Grand Hog of the Sty**.
   Press `R` to play again, or any other key to end
   (the game returns to BASIC with a `73 DE AC9HP`).

## Scoring (same as the web version)

- 100 points per QSO: callsign 40, name 20, state 15,
  FP number / power 15, RST 10.
- Partial credit: a callsign with one character wrong still
  earns 20, two wrong earns 10. A name with one character
  wrong earns 10.
- Replays cost 5 points each.
- A perfect 100-point QSO with no replays extends your
  clean-copy streak; every perfect QSO after the first in a
  streak adds a +10 bonus.

## How to play in VICE

```
x64sc -autostart flying-pigs-cw-trainer.d64 -autostartprgmode 1
```

or attach the disk image and type `LOAD"*",8,1` + `RUN` yourself.
Keyboard input is the C64 keyboard (your PC keyboard maps to it).
Sound: the Morse sidetone is SID voice 1, about 700 Hz, triangle
wave. If you hear nothing, check VICE's sound settings.

## How to rebuild from source

Requires the cc65 suite (`ca65`, `ld65`) and VICE's `c1541`:

```
./build.sh
```

That assembles `flying-pigs.asm`, links it to
`flying-pigs-cw-trainer.prg` (load address $0801, 5,663 bytes),
and writes it into a fresh `flying-pigs-cw-trainer.d64`
(disk name `flying pigs`, id `fp`) as file `FLYING PIGS`.

Files:

- `flying-pigs.asm` — the whole game, 6502 assembly, commented.
- `flying-pigs.cfg` — ld65 linker config (flat PRG at $0801).
- `build.sh` — assemble + link + build the disk image.
- `flying-pigs-cw-trainer.prg` — the assembled program.
- `flying-pigs-cw-trainer.d64` — the disk image (174,848 bytes,
  standard 35-track 1541 format).

The splash and title screens show the club call **W8PIG**; the
splash also keys `CQ CQ FP W8PIG K` at 40 WPM, matching the web
version. A credits page (press **C** on the title screen) credits
Wayne R. Michael, **AC9HP**, and the Flying Pigs International
QRP Club (club call **W8PIG**), and the game signs off with
`73 AND OINK! DE AC9HP`.

## What was simplified vs the web version

- **Graphics:** the web game's Vice City sunset scene is a
  PETSCII title screen (a pig face next to a radio, drawn in
  text) plus the big gold block-letter W8PIG splash. No
  scrolling, no sprites, no colour gradients — the C64 shows
  40×25 text, and that's what this uses.
- **Audio:** real Morse sidetone from the SID, but no band
  noise or QSB fading, and the sidetone is a fixed ~700 Hz.
  Morse timing uses the KERNAL jiffy clock, so it is
  approximate (a dit is 6/4/3 jiffies at 10/15/20 WPM on PAL).
- **Stations:** a fixed pool of 10 stations (callsigns, names,
  states, FP numbers / power), shuffled so the order is random
  with no repeats in a sprint. The web version generates
  stations procedurally; here they are a table in the source.
- **Exchange:** RST is always 579/589/599, and the exchange is
  sent as one Morse string. There is no waterfall, no S-meter,
  no scratch pad, and no Morse reference chart on screen.
- **Scoring:** identical in spirit; the only difference is that
  the web version's name near-miss is a little more generous.
- **Input:** keyboard only. There is no mouse, no touch, and
  the log fields are typed one at a time with on-screen prompts
  instead of a form.

## Honest notes / known limitations

- Tested in VICE (x64sc 3.7.1, PAL) — see Verification below.
  **Not tested on real hardware.** It uses only documented
  KERNAL calls (CHROUT/GETIN), the SID at $D400, and the jiffy
  clock at $A2, so it should run on a real C64, but nobody in
  this session has one to try it on.
- The Morse is played blocking (the game keys the whole
  message, then waits for your input). You can't type ahead
  while a message is playing.
- The splash screen's Morse loop is at 40 WPM and repeats
  until you press a key; a key pressed during a dit/dah is
  noticed between elements, so it may take a moment to
  dismiss.
- PAL timing: the jiffy clock runs at 50 Hz on PAL and 60 Hz
  on NTSC, so on an NTSC machine the Morse is about 20%
  faster than the selected WPM. The speeds are calibrated
  for PAL.

## Verification

- Assembled cleanly with ca65 2.18 / ld65 (cc65 2.19):
  `flying-pigs-cw-trainer.prg`, load address $0801, 5,698 bytes
  (5,696 bytes of code/data + 2-byte load header), BASIC stub
  `10 SYS 2061`.
- Disk image built with VICE `c1541`: `flying pigs,fp`,
  23 blocks used, 641 free, file `FLYING PIGS` (PRG) verified
  present with `c1541 -dir`, and the PRG re-read from the
  image matches the assembled file.
- Played end-to-end in VICE x64sc 3.7.1 (headless, via the
  remote monitor; test driver in `test/vice_test_w8pig.py`,
  log in `test/vice_test_w8pig.log` — 74 checks, 0 failures):
  booted to the splash screen (gold W8PIG block letters verified
  on screen and in RAM, splash Morse text confirmed as
  `CQ CQ FP W8PIG K`, no AC9HP anywhere on the splash), SID
  frequency registers confirmed at ~700 Hz with the gate
  toggling while Morse played, the title screen shows
  **CLUB CALL: W8PIG**, pressing
  **C** opens the credits page (Wayne R. Michael, **AC9HP**,
  Flying Pigs International QRP Club, club call **W8PIG**) and
  any key returns to the title screen, callsign entry accepted
  `AC9HP`, speed select accepted, and all 10 QSOs played by
  typing the exact answers read back from the station table.
  Scores: QSO 1 = 100, QSO 2 = 95 (a deliberate replay, −5),
  QSO 3 = 100, QSOs 4–10 = 110 each (clean-copy streak
  bonus +10), total **1065**, final rank **Grand Hog of the
  Sty**, contest log shown, and the game ended with
  `73 AND OINK! DE AC9HP` and returned to BASIC. (The automated
  playthrough used the remote monitor to read the station data
  from RAM, since the tester can't hear the Morse.) The earlier
  126-check playthrough of the pre-W8PIG build is in
  `test/vice_test.log`.
- Note for future edits: the test drivers read game variables
  from fixed RAM addresses (e.g. `MYCALL`, `SCORE_LO`). Adding
  code or text moves those variables, so after any change that
  grows the program, re-derive the addresses from the ca65
  listing (`ca65 -l`) and update `test/vice_test.py` and
  `test/vice_test_w8pig.py` before re-running them.
- Two real bugs were caught by that playthrough and fixed
  before delivery: station names were stored space-padded
  ("ALICE "), so typing the name as heard lost points — names
  are now trimmed on load, like callsigns and power values
  already were; and the 16-bit number printer stepped through
  its divisor table two bytes at a time instead of one, so
  1065 printed as "1605" and 100 as ":00" — the stride is
  now 1 and all scores print correctly.

73 and oink! — de AC9HP, Flying Pigs International QRP Club.
