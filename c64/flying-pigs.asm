; =====================================================================
; FLYING PIGS CW TRAINER -- Commodore 64 version
; 6502 assembly, ca65 syntax. Assembles to a PRG loaded at $0801.
;
; You are the pig at the rig in a Flying Pig QRP Club International
; contest. Stations call CQ FP in Morse (SID sidetone). Copy the
; callsign, answer, copy the exchange (RST / name / state / FP number
; or power), and log it. Accuracy = points. 10 QSOs per sprint.
;
; Splash screen: big gold W8PIG (Indiana-Jones style movie title,
; large block lettering) while the SID loops "CQ CQ FP W8PIG K"
; at 40 WPM until a key is pressed. The splash and title screens
; use the club call W8PIG; Wayne's own call AC9HP lives on the
; credits page and the final "73 AND OINK! DE AC9HP" sign-off.
; Press C on the title screen for a credits page (Wayne AC9HP
; and the Flying Pigs International QRP Club, club call W8PIG).
;
; Controls (keyboard only):
;   any key ............ dismiss splash / continue past screens
;   callsign entry ..... A-Z 0-9, DEL to correct, RETURN to finish
;                        (blank = a random US-style call is assigned)
;   1 / 2 / 3 .......... speed select: 10 / 15 / 20 WPM
;   H .................. hear the CQ (first time, free)
;   H or R ............. replay the CQ (-5 points)
;   A .................. answer (keys your call + the exchange in CW)
;   R .................. replay the exchange (-5 points)
;   RETURN ............. after the exchange, go on to logging
;   log fields ......... type RST, name, state, FP no. / power,
;                        RETURN after each one
;   R .................. play again (final screen)
;
; Memory: code + data live from $0810 up, well below $8000.
; Screen $0400, colour RAM $D800, SID $D400, KERNAL CHROUT $FFD2,
; GETIN $FFE4, jiffy clock low byte $A2 (50 Hz on PAL).
; =====================================================================

CHROUT  = $FFD2
GETIN   = $FFE4
SCREEN  = $0400
COLOUR  = $D800
JIFFY   = $A2                 ; low byte of the KERNAL jiffy clock
SIDBASE = $D400
SIDFREQLO = $D400
SIDFREQHI = $D401
SIDPWLO = $D402
SIDPWHI = $D403
SIDCTRL = $D404
SIDATDC = $D405
SIDSURE = $D406
SIDVOL  = $D418
SIDOSC3 = $D41B               ; voice 3 oscillator (noise = random source)

        .segment "CODE"

; --- BASIC stub: 10 SYS 2061 --------------------------------------
        .word   stub_next
        .word   10
        .byte   $9E, "2061", 0
stub_next:
        .word   0

; --- program entry ($080D = 2061) ----------------------------------
start:
        cli                     ; IRQs MUST stay on: the KERNAL jiffy
                                ; clock ($A2, Morse timing) and the
                                ; keyboard scan (GETIN) both run from
                                ; the IRQ handler. SEI here would hang
                                ; the game at the first dit, forever.
        lda #$00
        sta $D020               ; border black
        sta $D021               ; background black
        lda #$07
        sta $0286               ; text colour yellow (gold-ish)
        jsr sid_init
        jsr flush_keys

        jsr splash_screen       ; gold W8PIG + looping CQ at 40 WPM

game_start:
        jsr title_screen
        jsr callsign_entry
        jsr speed_select

        lda #$00
        sta score_lo
        sta score_hi
        sta streak
        jsr shuffle_order

        lda #$00
        sta qso_num
qso_loop:
        lda qso_num
        cmp #10
        bcs final_screen

        jsr load_station        ; station = order[qso_num]
        lda #$00
        sta replay_cnt
        sta qso_score
        sta call_pts
        sta rst_pts
        sta name_pts
        sta state_pts
        sta val_pts
        sta bonus_pts

        jsr qso_header
        jsr hear_cq_phase       ; hear CQ, type callsign
        jsr answer_phase        ; key answer + exchange, optional replay
        jsr log_phase           ; type RST / name / state / FP or power
        jsr score_qso           ; totals, streak, bonus
        jsr feedback_screen     ; what was sent vs what you logged

        inc qso_num
        jmp qso_loop

final_screen:
        jsr show_final
        jsr wait_key
        cmp #'R'
        bne end_game
        jmp game_start          ; play again (keeps your callsign)
end_game:
        lda #$93
        jsr CHROUT
        ldx #<txt_73
        ldy #>txt_73
        jsr print_xy
        rts                     ; back to BASIC

; =====================================================================
; SID / random
; =====================================================================
sid_init:
        lda #$0F
        sta SIDVOL              ; volume max, no filter
        lda #$8E
        sta SIDFREQLO           ; ~700 Hz sidetone (PAL clock)
        lda #$2E
        sta SIDFREQHI
        lda #$00
        sta SIDATDC             ; fast attack, fast decay
        lda #$F0
        sta SIDSURE             ; full sustain, fast release
        lda #$10
        sta SIDCTRL             ; triangle, gate off
        ; voice 3 as noise source for random numbers
        lda #$FF
        sta $D40E
        sta $D40F
        lda #$80
        sta $D412               ; noise waveform, gate off
        rts

tone_on:
        lda #$11                ; triangle + gate
        sta SIDCTRL
        rts
tone_off:
        lda #$10                ; triangle, gate off
        sta SIDCTRL
        rts

; Random byte in A: SID noise oscillator XOR jiffy clock.
rand_byte:
        lda SIDOSC3
        eor JIFFY
        rts

; A = random number 0..(n-1), n in X (n <= 16). Rejection sampling.
rand_range:
        stx rand_n
rr_loop:
        jsr rand_byte
        and #$0F
        cmp rand_n
        bcc rr_done
        jmp rr_loop
rr_done:
        rts

; A = random number 0..(n-1), n in A (n <= 26). For letters.
rand_mod_a:
        sta rand_n
rm_loop:
        jsr rand_byte
        cmp rand_n
        bcc rm_done
        sec
        sbc rand_n
        jmp rm_loop
rm_done:
        rts

; =====================================================================
; Timing -- dit length in jiffies, set from WPM
;   10 WPM = 120 ms = 6 jiffies (PAL 50 Hz)
;   15 WPM =  80 ms = 4 jiffies
;   20 WPM =  60 ms = 3 jiffies
;   40 WPM =  30 ms = 2 jiffies (splash only)
; =====================================================================
wait_ticks:                      ; wait X jiffies (blocking)
        lda JIFFY
        sta tick_last
wt_loop:
        lda JIFFY
        cmp tick_last
        beq wt_loop
        sta tick_last
        dex
        bne wt_loop
        rts

; Wait X jiffies, polling the keyboard. If a key is pressed, set
; abort_flag=1 and return at once (used by the splash screen).
wait_ticks_poll:
        lda JIFFY
        sta tick_last
wtp_tick:
        lda JIFFY
        sta tick_last
wtp_loop:
        jsr GETIN
        bne wtp_key
        lda JIFFY
        cmp tick_last
        beq wtp_loop
        dex
        bne wtp_tick
        rts
wtp_key:
        lda #$01
        sta abort_flag
        rts

wait_dit:                       ; wait one dit (poll or blocking)
        ldx dit_ticks
        lda poll_mode
        beq wd_block
        jmp wait_ticks_poll
wd_block:
        jmp wait_ticks

wait_2dit:
        lda dit_ticks
        asl a
        tax
        lda poll_mode
        beq w2_block
        jmp wait_ticks_poll
w2_block:
        jmp wait_ticks

wait_4dit:
        lda dit_ticks
        asl a
        asl a
        tax
        lda poll_mode
        beq w4_block
        jmp wait_ticks_poll
w4_block:
        jmp wait_ticks

wait_3dit:                      ; 3 dits (dah length)
        lda dit_ticks
        sta tmp
        asl a
        clc
        adc tmp
        tax
        lda poll_mode
        beq w3_block
        jmp wait_ticks_poll
w3_block:
        jmp wait_ticks

; =====================================================================
; Morse
;   morse_bits: bit 7 = first element (0=dit, 1=dah), then bit 6, ...
;   morse_len:  number of elements
; =====================================================================
play_dit:
        jsr tone_on
        jsr wait_dit
        jsr tone_off
        jsr wait_dit            ; inter-element gap
        rts
play_dah:
        jsr tone_on
        jsr wait_3dit
        jsr tone_off
        jsr wait_dit
        rts

; Play one character in A (A-Z, 0-9, or space). Aborts early if
; abort_flag is set (splash mode).
play_char:
        cmp #' '
        bne pc_notspace
        jsr wait_4dit           ; word gap (char gap already paid)
        rts
pc_notspace:
        sta tmp_char
        cmp #'0'
        bcc pc_done             ; not alphanumeric: skip
        cmp #'9'+1
        bcc pc_digit
        cmp #'A'
        bcc pc_done
        cmp #'Z'+1
        bcs pc_done
        sec
        sbc #'A'
        tax
        lda morse_len, x
        sta tmp_len
        lda morse_bits, x
        jmp pc_play
pc_digit:
        sec
        sbc #'0'
        tax
        lda dmorse_len, x
        sta tmp_len
        lda dmorse_bits, x
pc_play:
        sta tmp_bits
pc_elem:
        lda abort_flag
        bne pc_done
        asl tmp_bits            ; first element bit -> carry
        bcs pc_dah
        jsr play_dit
        jmp pc_next
pc_dah:
        jsr play_dah
pc_next:
        dec tmp_len
        bne pc_elem
        jsr wait_2dit           ; inter-character gap (total 3 dits)
pc_done:
        rts

; Play a NUL-terminated string pointed to by $FB/$FC.
play_string:
        ldy #$00
ps_loop:
        lda abort_flag
        bne ps_done
        lda ($FB), y
        beq ps_done
        jsr play_char
        iny
        bne ps_loop
        inc $FC
        jmp ps_loop
ps_done:
        rts

morse_bits:
        .byte $40,$80,$A0,$80,$00,$20,$C0,$00,$00,$70
        .byte $A0,$40,$C0,$80,$E0,$60,$D0,$40,$00,$80
        .byte $20,$10,$60,$90,$B0,$C0
morse_len:
        .byte 2,4,4,3,1,4,3,4,2,4
        .byte 3,4,2,2,3,4,4,3,3,1
        .byte 3,4,3,4,4,4
dmorse_bits:
        .byte $F8,$78,$38,$18,$08,$00,$80,$C0,$E0,$F0
dmorse_len:
        .byte 5,5,5,5,5,5,5,5,5,5

; =====================================================================
; Screen / printing helpers
; =====================================================================
; Print NUL-terminated string at X=lo, Y=hi (uses $FB/$FC).
print_xy:
        stx $FB
        sty $FC
        ldy #$00
pr_loop:
        lda ($FB), y
        beq pr_done
        jsr CHROUT
        iny
        bne pr_loop
        inc $FC
        jmp pr_loop
pr_done:
        rts

; Print a string followed by CR (X=lo, Y=hi).
print_line:
        jsr print_xy
        lda #$0D
        jmp CHROUT

clear_screen:
        lda #$93
        jmp CHROUT

; Wait for any key, return it in A.
wait_key:
        jsr GETIN
        beq wait_key
        rts

; Empty the keyboard buffer.
flush_keys:
        jsr GETIN
        bne flush_keys
        rts

; Print "PRESS ANY KEY..." and wait.
press_any_key:
        ldx #<txt_presskey
        ldy #>txt_presskey
        jsr print_line
        jsr flush_keys
        jsr wait_key
        jsr flush_keys
        rts

; --- decimal printing ------------------------------------------------
; Print 16-bit value in pr_lo/pr_hi (no leading zeroes).
print_u16:
        lda pr_lo
        sta div_lo
        lda pr_hi
        sta div_hi
        lda #$00
        sta pr_digit
        ldx #$00
pu_loop:
        lda div_tab_lo, x
        sta sub_lo
        lda div_tab_hi, x
        sta sub_hi
        lda #$00
        sta pr_cnt
pu_sub:
        lda div_lo
        cmp sub_lo
        lda div_hi
        sbc sub_hi
        bcc pu_next
        lda div_lo
        sec
        sbc sub_lo
        sta div_lo
        lda div_hi
        sbc sub_hi
        sta div_hi
        inc pr_cnt
        jmp pu_sub
pu_next:
        lda pr_cnt
        ora pr_digit
        beq pu_skip
        lda pr_cnt
        ora #$30
        jsr CHROUT
        lda #$01
        sta pr_digit
pu_skip:
        inx                     ; NOTE: div_tab_lo/hi are separate 1-byte
        cpx #3                  ; tables, so stride is 1, not 2. (A stride
                                ; of 2 read divisors 1000, 10, garbage,
                                ; so 1065 printed as "1605" and 100 as
                                ; ":00".) Units digit is the remainder,
                                ; printed after the loop.
        bne pu_loop
        lda div_lo
        ora #$30
        jmp CHROUT

div_tab_lo:
        .byte <1000, <100, <10
div_tab_hi:
        .byte >1000, >100, >10

; Print A as a 2-digit-ish decimal (0-255) via print_u16.
print_a:
        sta pr_lo
        lda #$00
        sta pr_hi
        jmp print_u16

; =====================================================================
; Splash screen -- big gold W8PIG, Indiana-Jones style title
; Letters are drawn as 5x7 block bitmaps in gold ($07) on black.
; While it shows, the SID loops "CQ CQ FP W8PIG K" at 40 WPM
; until any key is pressed.
; =====================================================================
splash_screen:
        lda #$07
        sta $D020               ; gold border
        lda #$00
        sta $D021               ; black background
        lda #$07
        sta $0286
        jsr clear_screen

        ; gold rule lines top and bottom
        ldx #<txt_rule
        ldy #>txt_rule
        jsr print_line
        ldx #<txt_blank
        ldy #>txt_blank
        jsr print_line

        ; draw W8PIG big: 5 chars x 6 cols = 29 wide, start col 5, row 4
        lda #<big_letters
        sta big_ptr
        lda #>big_letters
        sta big_ptr+1
        lda #$05
        sta big_x
        lda #$04
        sta big_y
        ldx #$00
splash_chars:
        lda big_letters, x
        jsr draw_big_char
        lda big_x
        clc
        adc #$06
        sta big_x
        inx
        cpx #$05
        bne splash_chars

        ; caption lines (CHROUT cursor is after the rule lines; move
        ; down by printing blank lines, then the captions)
        ldx #<txt_splash_cap
        ldy #>txt_splash_cap
        jsr print_xy
        ldx #<txt_presskey2
        ldy #>txt_presskey2
        jsr print_line

        ; loop the Morse ident until a key is pressed
        lda #$01
        sta poll_mode
        lda #$00
        sta abort_flag
        lda #$02                ; 40 WPM = 2 jiffies per dit
        sta dit_ticks
splash_loop:
        lda #<splash_msg
        sta $FB
        lda #>splash_msg
        sta $FC
        jsr play_string
        lda abort_flag
        bne splash_done
        ldx #50                 ; ~1 second pause between loops
        jsr wait_ticks_poll
        lda abort_flag
        bne splash_done
        jmp splash_loop
splash_done:
        jsr tone_off
        lda #$00
        sta poll_mode
        sta abort_flag
        lda #$00
        sta $D020
        jsr flush_keys
        rts

; Draw one big letter: A = 'A','C','9','H','P','W','8','I' or 'G'.
; big_x = screen column, big_y = screen row. Uses big_ptr (unused here,
; bitmaps are looked up from big_font by letter index).
draw_big_char:
        sta tmp_char
        stx save_x              ; preserve caller's X (letter index)
        ; find bitmap index: A=0 C=1 9=2 H=3 P=4 W=5 8=6 I=7 G=8
        cmp #'A'
        beq dbc_a
        cmp #'C'
        beq dbc_c
        cmp #'9'
        beq dbc_9
        cmp #'H'
        beq dbc_h
        cmp #'P'
        beq dbc_p
        cmp #'W'
        beq dbc_w
        cmp #'8'
        beq dbc_8
        cmp #'I'
        beq dbc_i
        lda #$08                ; G
        jmp dbc_go
dbc_a:  lda #$00
        jmp dbc_go
dbc_c:  lda #$01
        jmp dbc_go
dbc_9:  lda #$02
        jmp dbc_go
dbc_h:  lda #$03
        jmp dbc_go
dbc_p:  lda #$04
        jmp dbc_go
dbc_w:  lda #$05
        jmp dbc_go
dbc_8:  lda #$06
        jmp dbc_go
dbc_i:  lda #$07
dbc_go:
        sta tmp                 ; bitmap index
        asl a
        asl a
        asl a                   ; *8
        sec
        sbc tmp                 ; *8 - index = index*7
        tax                     ; X = index*7
        lda #$00
        sta big_row
dbc_row:
        lda big_font, x
        sta tmp_bits
        lda #$00
        sta big_col
dbc_col:
        asl tmp_bits
        bcc dbc_off
        ; screen addr = $0400 + (big_y+row)*40 + big_x+col
        lda big_y
        clc
        adc big_row
        jsr scr_addr            ; $FB/$FC = screen addr
        ldy big_x
        tya
        clc
        adc big_col
        tay
        lda #$A0                ; solid block
        sta ($FB), y
        ; colour RAM = $D800 + same offset
        lda $FB
        clc
        adc #<($D800-$0400)
        sta $FB
        lda $FC
        adc #>($D800-$0400)
        sta $FC
        lda #$07                ; gold
        sta ($FB), y
dbc_off:
        inc big_col
        lda big_col
        cmp #$05
        bne dbc_col
        inx
        inc big_row
        lda big_row
        cmp #$07
        bne dbc_row
        ldx save_x              ; restore caller's X
        rts

; scr_addr: A = row (0-24). Returns $FB/$FC = $0400 + row*40.
scr_addr:
        sta tmp
        txa                     ; preserve X (caller's bitmap index)
        pha
        lda #$00
        sta $FB
        lda #$04
        sta $FC
        ldx tmp
        beq sa_done
sa_loop:
        lda $FB
        clc
        adc #40
        sta $FB
        lda $FC
        adc #$00
        sta $FC
        dex
        bne sa_loop
sa_done:
        pla
        tax
        rts

; 5x7 bitmaps, bits in the top 5 bits of each byte (1 = block).
; A, C, 9, H, P, W, 8, I, G
big_font:
        .byte $70,$88,$88,$F8,$88,$88,$88  ; A
        .byte $70,$88,$80,$80,$80,$88,$70  ; C
        .byte $70,$88,$88,$78,$08,$88,$70  ; 9
        .byte $88,$88,$88,$F8,$88,$88,$88  ; H
        .byte $F0,$88,$88,$F0,$80,$80,$80  ; P
        .byte $88,$88,$88,$88,$A8,$A8,$50  ; W
        .byte $70,$88,$88,$70,$88,$88,$70  ; 8
        .byte $F8,$20,$20,$20,$20,$20,$F8  ; I
        .byte $70,$88,$80,$B8,$88,$88,$70  ; G
big_letters:
        .byte "W8PIG"
splash_msg:
        .byte "CQ CQ FP W8PIG K", 0

; =====================================================================
; Title screen
; =====================================================================
title_screen:
        lda #$00
        sta $D020
        sta $D021
        lda #$07
        sta $0286
        jsr clear_screen
        ldx #<txt_title
        ldy #>txt_title
        jsr print_xy
        ldx #<txt_title_keys
        ldy #>txt_title_keys
        jsr print_line
        jsr flush_keys
        jsr wait_key
        cmp #'C'
        beq ts_credits
        cmp #'c'
        beq ts_credits
        jsr flush_keys
        rts
ts_credits:
        jsr credits_screen
        jmp title_screen        ; back to the title after credits

; =====================================================================
; Credits screen -- reached from the title screen with C.
; Any key returns to the title screen.
; =====================================================================
credits_screen:
        jsr clear_screen
        ldx #<txt_credits
        ldy #>txt_credits
        jsr print_xy
        jsr press_any_key
        rts

; =====================================================================
; Callsign entry -- blank = random US-style callsign
; =====================================================================
callsign_entry:
        jsr clear_screen
        ldx #<txt_call_prompt
        ldy #>txt_call_prompt
        jsr print_xy
        lda #<mycall
        sta in_ptr
        lda #>mycall
        sta in_ptr+1
        lda #10
        sta in_max
        jsr input_line
        lda in_len
        bne ce_done
        jsr random_callsign
        ldx #<txt_youare
        ldy #>txt_youare
        jsr print_xy
        ldx #<mycall
        ldy #>mycall
        jsr print_line
ce_done:
        rts

; Build a random callsign into mycall, e.g. K3AB, W7XY, N2PIG-style.
; First letter K/W/N, then a digit, then 2-3 letters.
random_callsign:
        ldx #$03
        jsr rand_range          ; 0..2 in A
        tax
        lda rand_prefix, x
        sta mycall
        lda #10
        jsr rand_mod_a          ; digit 0..9
        clc
        adc #'0'
        sta mycall+1
        lda #26
        jsr rand_mod_a
        clc
        adc #'A'
        sta mycall+2
        lda #26
        jsr rand_mod_a
        clc
        adc #'A'
        sta mycall+3
        lda #$00
        sta mycall+4
        ; sometimes a 3rd letter
        jsr rand_byte
        and #$01
        beq rc_done
        lda #26
        jsr rand_mod_a
        clc
        adc #'A'
        sta mycall+4
        lda #$00
        sta mycall+5
rc_done:
        rts
rand_prefix:
        .byte "KWN"

; =====================================================================
; Speed select: 1=10, 2=15, 3=20 WPM
; =====================================================================
speed_select:
        ldx #<txt_speed
        ldy #>txt_speed
        jsr print_xy
ss_loop:
        jsr wait_key
        cmp #'1'
        beq ss_10
        cmp #'2'
        beq ss_15
        cmp #'3'
        beq ss_20
        jmp ss_loop
ss_10:  lda #$06
        sta dit_ticks
        rts
ss_15:  lda #$04
        sta dit_ticks
        rts
ss_20:  lda #$03
        sta dit_ticks
        rts

; =====================================================================
; Station pool (10 stations, 21 bytes each)
;   call 6, name 6, state 2, RST 3, type 1 (0=FP member, 1=power),
;   value 3 (FP number, or power like "5W ")
; =====================================================================
station_table:
        .byte "W3FOM ", "FRANK ", "PA", "599", 0, "042"
        .byte "KA3X  ", "ALICE ", "OH", "579", 0, "117"
        .byte "N2PIG ", "BOB   ", "NY", "599", 1, "5W "
        .byte "K0HAM ", "CAROL ", "MN", "589", 0, "023"
        .byte "W7FLY ", "DAVE  ", "WA", "599", 0, "256"
        .byte "KB9ZZ ", "ERIN  ", "IL", "579", 1, "10W"
        .byte "N4HOG ", "GARY  ", "GA", "599", 0, "089"
        .byte "W5OINK", "HELEN ", "TX", "589", 0, "301"
        .byte "K6STY ", "IVAN  ", "CA", "599", 1, "5W "
        .byte "AA1PQ ", "JUNE  ", "MA", "579", 0, "077"

; Fisher-Yates shuffle of order[0..9].
shuffle_order:
        ldx #$00
so_init:
        txa
        sta order, x
        inx
        cpx #10
        bne so_init
        lda #$09
        sta shuf_i
so_loop:
        ldx shuf_i
        inx                     ; n = i+1
        jsr rand_range          ; A = j, 0..i
        tay                     ; j
        ldx shuf_i
        lda order, x
        pha
        lda order, y
        sta order, x
        pla
        sta order, y
        dec shuf_i
        bne so_loop
        rts

; Load station order[qso_num] into cur_* buffers (trimmed, NUL-ended).
; Record layout (21 bytes): call 6 @0, name 6 @6, state 2 @12,
; RST 3 @14, type 1 @17, value 3 @18.
load_station:
        ldx qso_num
        lda order, x
        tax                     ; station index
        ; ptr = station_table + index*21
        lda #<station_table
        sta $FB
        lda #>station_table
        sta $FC
ls_mul:
        cpx #$00
        beq ls_copy
        lda $FB
        clc
        adc #21
        sta $FB
        lda $FC
        adc #$00
        sta $FC
        dex
        jmp ls_mul
ls_copy:
        ldx #$00
        ldy #$00                ; call @0, 6 chars
ls_call:
        lda ($FB), y
        sta cur_call, x
        iny
        inx
        cpx #$06
        bne ls_call
        lda #$00
        sta cur_call+6
        jsr trim_call
        ldx #$00
        ldy #$06                ; name @6, 6 chars
ls_name:
        lda ($FB), y
        sta cur_name, x
        iny
        inx
        cpx #$06
        bne ls_name
        lda #$00
        sta cur_name+6
        jsr trim_name           ; "ALICE " -> "ALICE" (score what is heard)
        ldx #$00
        ldy #12                 ; state @12, 2 chars
ls_state:
        lda ($FB), y
        sta cur_state, x
        iny
        inx
        cpx #$02
        bne ls_state
        lda #$00
        sta cur_state+2
        ldx #$00
        ldy #14                 ; RST @14, 3 chars
ls_rst:
        lda ($FB), y
        sta cur_rst, x
        iny
        inx
        cpx #$03
        bne ls_rst
        lda #$00
        sta cur_rst+3
        ldy #17                 ; type @17
        lda ($FB), y
        sta cur_type
        ldx #$00
        ldy #18                 ; value @18, 3 chars
ls_val:
        lda ($FB), y
        sta cur_val, x
        iny
        inx
        cpx #$03
        bne ls_val
        lda #$00
        sta cur_val+3
        jsr trim_val
        rts

; Trim trailing spaces of cur_call in place.
trim_call:
        ldx #$00
tc_scan:
        lda cur_call, x
        beq tc_found
        inx
        bne tc_scan
tc_found:
        dex
        bmi tc_done
        lda cur_call, x
        cmp #' '
        bne tc_done
        lda #$00
        sta cur_call, x
        jmp tc_found
tc_done:
        rts

; Trim trailing spaces of cur_name in place ("ALICE " -> "ALICE").
; Without this, a player typing the name exactly as heard in Morse
; lost points for the record's padding spaces.
trim_name:
        ldx #$00
tn_scan:
        lda cur_name, x
        beq tn_found
        inx
        bne tn_scan
tn_found:
        dex
        bmi tn_done
        lda cur_name, x
        cmp #' '
        bne tn_done
        lda #$00
        sta cur_name, x
        jmp tn_found
tn_done:
        rts

; Trim trailing spaces of cur_val in place ("5W " -> "5W").
trim_val:
        ldx #$00
tv_scan:
        lda cur_val, x
        beq tv_found
        inx
        bne tv_scan
tv_found:
        dex
        bmi tv_done
        lda cur_val, x
        cmp #' '
        bne tv_done
        lda #$00
        sta cur_val, x
        jmp tv_found
tv_done:
        rts

; =====================================================================
; Line input: in_ptr = buffer, in_max = max chars.
; Echoes, DEL corrects, RETURN finishes. Returns in_len.
; first_char (0 = none, else a char already typed) is consumed first.
; =====================================================================
input_line:
        lda in_ptr
        sta $FB
        lda in_ptr+1
        sta $FC
        lda #$00
        sta in_len
        lda first_char
        beq il_loop
        lda first_char
        ldy in_len
        sta ($FB), y
        inc in_len
        jsr CHROUT
        lda #$00
        sta first_char
il_loop:
        jsr GETIN
        beq il_loop
        cmp #$0D                ; RETURN
        beq il_done
        cmp #$14                ; DEL
        beq il_del
        cmp #' '
        beq il_char
        cmp #'0'
        bcc il_loop
        cmp #'9'+1
        bcc il_char
        cmp #'a'
        bcc il_upper
        cmp #'z'+1
        bcs il_loop
        sec                     ; lowercase -> uppercase
        sbc #$20
        jmp il_char
il_upper:
        cmp #'A'
        bcc il_loop
        cmp #'Z'+1
        bcs il_loop
il_char:
        ldy in_len
        cpy in_max
        bcs il_loop             ; buffer full: ignore
        sta ($FB), y
        inc in_len
        jsr CHROUT
        jmp il_loop
il_del:
        ldy in_len
        beq il_loop
        dec in_len
        lda #$9D                ; cursor left
        jsr CHROUT
        lda #' '
        jsr CHROUT
        lda #$9D
        jsr CHROUT
        jmp il_loop
il_done:
        ldy in_len
        lda #$00
        sta ($FB), y
        lda #$0D
        jsr CHROUT
        rts

; =====================================================================
; String compare: $FB/$FC = str1, $FD/$FE = str2 (NUL-terminated).
; Returns diff count in A (positions differing, incl. length diff).
; =====================================================================
str_diff:
        ldy #$00
        sty diff_cnt
        sty len1
        sty len2
sd_len1:
        lda ($FB), y
        beq sd_l1done
        iny
        bne sd_len1
sd_l1done:
        sty len1
        ldy #$00
sd_len2:
        lda ($FD), y
        beq sd_l2done
        iny
        bne sd_len2
sd_l2done:
        sty len2
        lda len1
        cmp len2
        bcs sd_max1
        lda len2
sd_max1:
        sta tmp                 ; max length
        ldy #$00
sd_loop:
        cpy tmp
        bcs sd_done
        lda ($FB), y
        cmp ($FD), y
        beq sd_same
        inc diff_cnt
sd_same:
        iny
        jmp sd_loop
sd_done:
        lda diff_cnt
        rts

; Compare typed buffer (X=lo,Y=hi) with target (in $FD/$FE already set
; by caller via set_target). Returns diff in A.
compare_typed:
        stx $FB
        sty $FC
        jmp str_diff

; =====================================================================
; String building helpers (for Morse strings)
; Destination pointer is $FB/$FC (advanced as bytes are appended);
; source pointer is $FD/$FE. Y is always 0 here.
; =====================================================================
append_lit:                     ; X=lo, Y=hi of NUL-terminated literal
        stx $FD
        sty $FE
        ldy #$00
ap_loop:
        lda ($FD), y
        beq ap_done
        sta ($FB), y
        inc $FD
        bne ap_nocarry
        inc $FE
ap_nocarry:
        inc $FB
        bne ap_loop
        inc $FC
        jmp ap_loop
ap_done:
        rts
append_buf:                     ; X=lo, Y=hi of NUL-terminated buffer
        jmp append_lit
append_char:                    ; A = char to append, advances $FB/$FC
        ldy #$00
        sta ($FB), y
        inc $FB
        bne ac_done
        inc $FC
ac_done:
        rts
append_term:                    ; store NUL at $FB/$FC
        ldy #$00
        lda #$00
        sta ($FB), y
        rts

build_cq:
        lda #<cqbuf
        sta $FB
        lda #>cqbuf
        sta $FC
        ldx #<lit_cq
        ldy #>lit_cq
        jsr append_lit
        ldx #<cur_call
        ldy #>cur_call
        jsr append_buf
        ldx #<lit_k
        ldy #>lit_k
        jsr append_lit
        jmp append_term

build_exch:
        lda #<exchbuf
        sta $FB
        lda #>exchbuf
        sta $FC
        ldx #<cur_call
        ldy #>cur_call
        jsr append_buf
        ldx #<lit_de
        ldy #>lit_de
        jsr append_lit
        ldx #<mycall
        ldy #>mycall
        jsr append_buf
        lda #' '
        jsr append_char
        ldx #<cur_rst
        ldy #>cur_rst
        jsr append_buf
        lda #' '
        jsr append_char
        ldx #<cur_name
        ldy #>cur_name
        jsr append_buf
        lda #' '
        jsr append_char
        ldx #<cur_state
        ldy #>cur_state
        jsr append_buf
        lda #' '
        jsr append_char
        lda cur_type
        bne be_power
        ldx #<lit_fp
        ldy #>lit_fp
        jsr append_lit
        ldx #<cur_val
        ldy #>cur_val
        jsr append_buf
        jmp append_term
be_power:
        ldx #<cur_val
        ldy #>cur_val
        jsr append_buf
        jmp append_term

; Play a NUL-terminated string at X=lo, Y=hi.
play_str_xy:
        stx $FB
        sty $FC
        jmp play_string

; =====================================================================
; QSO header
; =====================================================================
qso_header:
        jsr clear_screen
        ldx #<txt_qso
        ldy #>txt_qso
        jsr print_xy
        lda qso_num
        clc
        adc #$01
        jsr print_a
        ldx #<txt_of10
        ldy #>txt_of10
        jsr print_xy
        ldx #<txt_score_lbl
        ldy #>txt_score_lbl
        jsr print_xy
        lda score_lo
        sta pr_lo
        lda score_hi
        sta pr_hi
        jsr print_u16
        ldx #<txt_streak_lbl
        ldy #>txt_streak_lbl
        jsr print_xy
        lda streak
        jsr print_a
        lda #$0D
        jsr CHROUT
        lda #$0D
        jsr CHROUT
        rts

; =====================================================================
; Hear-CQ phase: H hears the CQ, then type the callsign.
; H/R replays the CQ (-5 each). The first typed letter/digit starts
; the callsign entry (it becomes first_char for input_line).
; =====================================================================
hear_cq_phase:
        jsr build_cq
        lda #$00
        sta heard_flag
        ldx #<txt_hear
        ldy #>txt_hear
        jsr print_line
hq_wait:
        jsr wait_key
        cmp #'H'
        beq hq_play
        cmp #'R'
        beq hq_play
        jmp hq_wait
hq_play:
        lda heard_flag
        beq hq_first
        inc replay_cnt
hq_first:
        lda #$01
        sta heard_flag
        ldx #<cqbuf
        ldy #>cqbuf
        jsr play_str_xy
        ldx #<txt_typecall
        ldy #>txt_typecall
        jsr print_line
hq_type:
        jsr wait_key
        cmp #'H'
        beq hq_replay
        cmp #'R'
        beq hq_replay
        cmp #$0D
        beq hq_type             ; RETURN alone: ignore
        ; start of a callsign?
        cmp #'0'
        bcc hq_type
        cmp #'9'+1
        bcc hq_start
        cmp #'A'
        bcc hq_type
        cmp #'Z'+1
        bcs hq_type
hq_start:
        sta first_char
        lda #<typed_call
        sta in_ptr
        lda #>typed_call
        sta in_ptr+1
        lda #$06
        sta in_max
        jsr input_line
        rts
hq_replay:
        inc replay_cnt
        ldx #<cqbuf
        ldy #>cqbuf
        jsr play_str_xy
        jmp hq_type

; =====================================================================
; Answer phase: A keys your call + the exchange; R replays it (-5).
; =====================================================================
answer_phase:
        ldx #<txt_answer
        ldy #>txt_answer
        jsr print_line
ap_wait:
        jsr wait_key
        cmp #'A'
        beq ap_go
        jmp ap_wait
ap_go:
        jsr build_exch
        ldx #<exchbuf
        ldy #>exchbuf
        jsr play_str_xy
ap_replay:
        ldx #<txt_replay
        ldy #>txt_replay
        jsr print_line
ap_key:
        jsr wait_key
        cmp #'R'
        beq ap_rp
        cmp #$0D
        beq ap_end
        jmp ap_key
ap_rp:
        inc replay_cnt
        ldx #<exchbuf
        ldy #>exchbuf
        jsr play_str_xy
        jmp ap_replay
ap_end:
        rts

; =====================================================================
; Log phase: type RST, name, state, FP number / power.
; =====================================================================
log_phase:
        ldx #<txt_log_rst
        ldy #>txt_log_rst
        jsr print_xy
        lda #<typed_rst
        sta in_ptr
        lda #>typed_rst
        sta in_ptr+1
        lda #$03
        sta in_max
        jsr input_line
        ldx #<txt_log_name
        ldy #>txt_log_name
        jsr print_xy
        lda #<typed_name
        sta in_ptr
        lda #>typed_name
        sta in_ptr+1
        lda #$06
        sta in_max
        jsr input_line
        ldx #<txt_log_state
        ldy #>txt_log_state
        jsr print_xy
        lda #<typed_state
        sta in_ptr
        lda #>typed_state
        sta in_ptr+1
        lda #$02
        sta in_max
        jsr input_line
        lda cur_type
        bne lp_power
        ldx #<txt_log_fp
        ldy #>txt_log_fp
        jmp lp_go
lp_power:
        ldx #<txt_log_pwr
        ldy #>txt_log_pwr
lp_go:
        jsr print_xy
        lda #<typed_val
        sta in_ptr
        lda #>typed_val
        sta in_ptr+1
        lda #$03
        sta in_max
        jsr input_line
        rts

; =====================================================================
; Scoring: call 40, name 20, state 15, FP/power 15, RST 10 = 100.
; Callsign: 1 char wrong = 20, 2 wrong = 10. Name: 1 wrong = 10.
; Replays: -5 each. Clean 100 with no replays: streak++, and every
; perfect QSO after the first in a streak adds +10.
; =====================================================================
score_qso:
        ; callsign
        lda #<typed_call
        sta $FB
        lda #>typed_call
        sta $FC
        lda #<cur_call
        sta $FD
        lda #>cur_call
        sta $FE
        jsr str_diff
        cmp #$00
        beq sq_call40
        cmp #$01
        beq sq_call20
        cmp #$02
        beq sq_call10
        lda #$00
        sta call_pts
        jmp sq_rst
sq_call40:
        lda #40
        sta call_pts
        jmp sq_rst
sq_call20:
        lda #20
        sta call_pts
        jmp sq_rst
sq_call10:
        lda #10
        sta call_pts
sq_rst:
        lda #<typed_rst
        sta $FB
        lda #>typed_rst
        sta $FC
        lda #<cur_rst
        sta $FD
        lda #>cur_rst
        sta $FE
        jsr str_diff
        cmp #$00
        bne sq_name
        lda #10
        sta rst_pts
        jmp sq_name
sq_name:
        lda #<typed_name
        sta $FB
        lda #>typed_name
        sta $FC
        lda #<cur_name
        sta $FD
        lda #>cur_name
        sta $FE
        jsr str_diff
        cmp #$00
        beq sq_name20
        cmp #$01
        beq sq_name10
        lda #$00
        sta name_pts
        jmp sq_state
sq_name20:
        lda #20
        sta name_pts
        jmp sq_state
sq_name10:
        lda #10
        sta name_pts
sq_state:
        lda #<typed_state
        sta $FB
        lda #>typed_state
        sta $FC
        lda #<cur_state
        sta $FD
        lda #>cur_state
        sta $FE
        jsr str_diff
        cmp #$00
        bne sq_val
        lda #15
        sta state_pts
        jmp sq_val
sq_val:
        lda #<typed_val
        sta $FB
        lda #>typed_val
        sta $FC
        lda #<cur_val
        sta $FD
        lda #>cur_val
        sta $FE
        jsr str_diff
        cmp #$00
        bne sq_sum
        lda #15
        sta val_pts
sq_sum:
        ; sum the five fields
        lda call_pts
        clc
        adc rst_pts
        adc name_pts
        adc state_pts
        adc val_pts
        sta qso_score
        ; clean-copy test: 100 points and no replays
        cmp #100
        bne sq_notclean
        lda replay_cnt
        bne sq_notclean
        inc streak
        lda streak
        cmp #$02
        bcc sq_penalty
        lda #10
        sta bonus_pts
        lda qso_score
        clc
        adc #10
        sta qso_score
        jmp sq_penalty
sq_notclean:
        lda #$00
        sta streak
sq_penalty:
        ; subtract 5 per replay, floor at 0
        lda replay_cnt
        beq sq_total
        asl a
        asl a
        clc
        adc replay_cnt          ; replay*5
        sta tmp
        lda qso_score
        sec
        sbc tmp
        bcs sq_pen_ok
        lda #$00
sq_pen_ok:
        sta qso_score
sq_total:
        ; add to running total (16-bit)
        lda score_lo
        clc
        adc qso_score
        sta score_lo
        lda score_hi
        adc #$00
        sta score_hi
        ; remember this QSO's score for the log
        ldx qso_num
        lda qso_score
        sta qso_scores, x
        rts

; =====================================================================
; Feedback screen: sent vs logged, per-field points, running log.
; =====================================================================
feedback_screen:
        jsr clear_screen
        ldx #<txt_fb_head
        ldy #>txt_fb_head
        jsr print_xy
        lda qso_num
        clc
        adc #$01
        jsr print_a
        ldx #<txt_fb_pts
        ldy #>txt_fb_pts
        jsr print_xy
        lda qso_score
        jsr print_a
        lda #$0D
        jsr CHROUT
        ; sent line
        ldx #<txt_sent
        ldy #>txt_sent
        jsr print_xy
        ldx #<cur_call
        ldy #>cur_call
        jsr print_xy
        lda #' '
        jsr CHROUT
        ldx #<cur_rst
        ldy #>cur_rst
        jsr print_xy
        lda #' '
        jsr CHROUT
        ldx #<cur_name
        ldy #>cur_name
        jsr print_xy
        lda #' '
        jsr CHROUT
        ldx #<cur_state
        ldy #>cur_state
        jsr print_xy
        lda #' '
        jsr CHROUT
        lda cur_type
        bne fb_pwr
        ldx #<lit_fp
        ldy #>lit_fp
        jsr print_xy
fb_val:
        ldx #<cur_val
        ldy #>cur_val
        jsr print_line
        jmp fb_you
fb_pwr:
        ldx #<cur_val
        ldy #>cur_val
        jsr print_line
fb_you:
        ldx #<txt_you
        ldy #>txt_you
        jsr print_xy
        ldx #<typed_call
        ldy #>typed_call
        jsr print_xy
        lda #' '
        jsr CHROUT
        ldx #<typed_rst
        ldy #>typed_rst
        jsr print_xy
        lda #' '
        jsr CHROUT
        ldx #<typed_name
        ldy #>typed_name
        jsr print_xy
        lda #' '
        jsr CHROUT
        ldx #<typed_state
        ldy #>typed_state
        jsr print_xy
        lda #' '
        jsr CHROUT
        ldx #<typed_val
        ldy #>typed_val
        jsr print_line
        ; per-field points
        ldx #<txt_pts_line
        ldy #>txt_pts_line
        jsr print_xy
        lda call_pts
        jsr print_a
        ldx #<txt_pts_mid
        ldy #>txt_pts_mid
        jsr print_xy
        lda rst_pts
        jsr print_a
        ldx #<txt_pts_mid2
        ldy #>txt_pts_mid2
        jsr print_xy
        lda name_pts
        jsr print_a
        ldx #<txt_pts_mid3
        ldy #>txt_pts_mid3
        jsr print_xy
        lda state_pts
        jsr print_a
        ldx #<txt_pts_mid4
        ldy #>txt_pts_mid4
        jsr print_xy
        lda val_pts
        jsr print_a
        lda #$0D
        jsr CHROUT
        lda bonus_pts
        beq fb_nobonus
        ldx #<txt_bonus
        ldy #>txt_bonus
        jsr print_line
fb_nobonus:
        lda replay_cnt
        beq fb_noreplay
        ldx #<txt_replays
        ldy #>txt_replays
        jsr print_xy
        lda replay_cnt
        jsr print_a
        lda #$0D
        jsr CHROUT
fb_noreplay:
        ldx #<txt_total_lbl
        ldy #>txt_total_lbl
        jsr print_xy
        lda score_lo
        sta pr_lo
        lda score_hi
        sta pr_hi
        jsr print_u16
        lda #$0D
        jsr CHROUT
        jsr print_log
        jsr press_any_key
        rts

; Print the contest log so far: call + score for QSOs 0..qso_num.
print_log:
        ldx #<txt_log_head
        ldy #>txt_log_head
        jsr print_line
        lda #$00
        sta log_i
pl_loop:
        lda log_i
        cmp qso_num
        bcc pl_show
        beq pl_show
        rts
pl_show:
        ; load station order[log_i] (save qso_num first)
        lda qso_num
        pha
        lda log_i
        sta qso_num
        jsr load_station
        pla
        sta qso_num
        lda #' '
        jsr CHROUT
        ldx #<cur_call
        ldy #>cur_call
        jsr print_xy
        lda #' '
        jsr CHROUT
        ldx log_i
        lda qso_scores, x
        jsr print_a
        lda #$0D
        jsr CHROUT
        inc log_i
        jmp pl_loop

; =====================================================================
; Final screen: total, rank, full log.
; =====================================================================
show_final:
        jsr clear_screen
        ldx #<txt_final
        ldy #>txt_final
        jsr print_xy
        lda score_lo
        sta pr_lo
        lda score_hi
        sta pr_hi
        jsr print_u16
        lda #$0D
        jsr CHROUT
        lda #$0D
        jsr CHROUT
        ldx #<txt_rank_lbl
        ldy #>txt_rank_lbl
        jsr print_xy
        ; rank thresholds (16-bit, checked high to low)
        lda #<900
        sta thr_lo
        lda #>900
        sta thr_hi
        jsr check_ge
        bcs sf_r1
        lda #<750
        sta thr_lo
        lda #>750
        sta thr_hi
        jsr check_ge
        bcs sf_r2
        lda #<600
        sta thr_lo
        lda #>600
        sta thr_hi
        jsr check_ge
        bcs sf_r3
        lda #<400
        sta thr_lo
        lda #>400
        sta thr_hi
        jsr check_ge
        bcs sf_r4
        lda #<200
        sta thr_lo
        lda #>200
        sta thr_hi
        jsr check_ge
        bcs sf_r5
        ldx #<rank_0
        ldy #>rank_0
        jmp sf_rank
sf_r1:  ldx #<rank_1
        ldy #>rank_1
        jmp sf_rank
sf_r2:  ldx #<rank_2
        ldy #>rank_2
        jmp sf_rank
sf_r3:  ldx #<rank_3
        ldy #>rank_3
        jmp sf_rank
sf_r4:  ldx #<rank_4
        ldy #>rank_4
        jmp sf_rank
sf_r5:  ldx #<rank_5
        ldy #>rank_5
sf_rank:
        jsr print_line
        ; full log, all 10 QSOs
        lda #$09
        sta qso_num
        jsr print_log
        lda #$0D
        jsr CHROUT
        ldx #<txt_again
        ldy #>txt_again
        jsr print_line
        rts

; check_ge: carry set if score >= thr (thr_lo/thr_hi).
check_ge:
        lda score_lo
        sec
        sbc thr_lo
        sta tmp
        lda score_hi
        sbc thr_hi
        rts                     ; carry = score >= thr

; =====================================================================
; Text
; =====================================================================
lit_cq: .byte "CQ FP DE ", 0
lit_k:  .byte " K", 0
lit_de: .byte " DE ", 0
lit_fp: .byte "FP", 0

txt_rule:
        .byte "========================================", 13, 0
txt_blank:
        .byte 13, 0
txt_splash_cap:
        .byte 13,13,13,13,13,13,13,13,13,13
        .byte "         WAYNE R. MICHAEL", 13
        .byte "  FLYING PIGS INTERNATIONAL QRP CLUB", 13
        .byte "         PRESENTS THE CW SPRINT", 13, 0
txt_presskey2:
        .byte "         PRESS ANY KEY TO START", 13, 0
txt_presskey:
        .byte "PRESS ANY KEY TO CONTINUE", 13, 0

txt_title:
        .byte "    _____", 13
        .byte "   / o o \\", 13
        .byte "  |   -   |   _______", 13
        .byte "   \\ ___ /   | . . . |", 13
        .byte "    |   |    |_______|", 13
        .byte "  __|   |__  | [___] |", 13
        .byte " |  FLYING  ||_______|", 13
        .byte " |   PIGS   |", 13
        .byte "  ----------", 13
        .byte 13
        .byte "  FLYING PIGS CW TRAINER", 13
        .byte "  FLYING PIG QRP CLUB INTERNATIONAL", 13
        .byte "  CLUB CALL: W8PIG", 13
        .byte 13
        .byte "  YOU ARE THE PIG AT THE RIG, 5 WATTS", 13
        .byte "  ON 40 METRES. STATIONS CALL CQ FP.", 13
        .byte "  COPY THE CALL, ANSWER, COPY THE", 13
        .byte "  EXCHANGE, AND LOG IT CLEAN.", 13
        .byte 13
        .byte "  10 QSOS PER SPRINT. CLEAN COPY WINS.", 13
        .byte 13, 0

txt_title_keys:
        .byte "  PRESS C FOR CREDITS,", 13
        .byte "  ANY OTHER KEY TO PLAY", 13, 0

txt_credits:
        .byte "  FLYING PIGS CW TRAINER", 13
        .byte 13
        .byte "  CREDITS", 13
        .byte 13
        .byte "  CREATED BY", 13
        .byte "  WAYNE R. MICHAEL", 13
        .byte "  AC9HP", 13
        .byte 13
        .byte "  FLYING PIGS INTERNATIONAL", 13
        .byte "  QRP CLUB", 13
        .byte "  CLUB CALL: W8PIG", 13
        .byte 13
        .byte "  6502 ASSEMBLY FOR THE", 13
        .byte "  COMMODORE 64", 13
        .byte 13
        .byte "  73 AND OINK!", 13, 0

txt_call_prompt:
        .byte "YOUR CALLSIGN (10 CHARS MAX).", 13
        .byte "LEAVE IT BLANK AND ONE WILL BE", 13
        .byte "ASSIGNED TO YOU.", 13
        .byte 13
        .byte "CALLSIGN: ", 0
txt_youare:
        .byte "NO CALLSIGN? NO PROBLEM.", 13
        .byte "YOU ARE OPERATING AS: ", 0
txt_speed:
        .byte 13
        .byte "PICK YOUR SPEED:", 13
        .byte "  1 = 10 WPM   2 = 15 WPM   3 = 20 WPM", 13
        .byte "SPEED: ", 0

txt_qso:
        .byte "QSO ", 0
txt_of10:
        .byte " OF 10   ", 0
txt_score_lbl:
        .byte "SCORE ", 0
txt_streak_lbl:
        .byte "  STREAK ", 0
txt_hear:
        .byte "PRESS H TO HEAR THE CQ...", 13, 0
txt_typecall:
        .byte "TYPE THE CALLSIGN YOU HEARD.", 13
        .byte "(H = HEAR IT AGAIN, -5 PTS)", 13
        .byte "CALL: ", 0
txt_answer:
        .byte 13
        .byte "PRESS A TO ANSWER. YOUR CALL AND THE", 13
        .byte "EXCHANGE WILL BE KEYED IN MORSE.", 13, 0
txt_replay:
        .byte "R = REPLAY THE EXCHANGE (-5)", 13
        .byte "RETURN = LOG THIS QSO", 13, 0
txt_log_rst:
        .byte "LOG IT! RST (3 DIGITS): ", 0
txt_log_name:
        .byte "NAME: ", 0
txt_log_state:
        .byte "STATE (2 LETTERS): ", 0
txt_log_fp:
        .byte "FP NUMBER: ", 0
txt_log_pwr:
        .byte "POWER (E.G. 5W): ", 0

txt_fb_head:
        .byte "QSO ", 0
txt_fb_pts:
        .byte " -- POINTS: ", 0
txt_sent:
        .byte "SENT: ", 0
txt_you:
        .byte "YOU : ", 0
txt_pts_line:
        .byte "POINTS: CALL ", 0
txt_pts_mid:
        .byte "  RST ", 0
txt_pts_mid2:
        .byte "  NAME ", 0
txt_pts_mid3:
        .byte "  STATE ", 0
txt_pts_mid4:
        .byte "  FP/PWR ", 0
txt_bonus:
        .byte "+10 CLEAN-COPY STREAK BONUS!", 13, 0
txt_replays:
        .byte "REPLAYS: ", 0
txt_total_lbl:
        .byte "TOTAL SCORE: ", 0
txt_log_head:
        .byte "CONTEST LOG:", 13, 0

txt_final:
        .byte "  SPRINT COMPLETE!  10 QSOS LOGGED.", 13
        .byte 13
        .byte "  TOTAL SCORE: ", 0
txt_rank_lbl:
        .byte "  YOUR PIG RANK: ", 0
rank_0: .byte "PIGLET IN TRAINING", 13, 0
rank_1: .byte "GRAND HOG OF THE STY", 13, 0
rank_2: .byte "FLYING ACE PIG", 13, 0
rank_3: .byte "SENIOR SWINE", 13, 0
rank_4: .byte "PIGLET PRO", 13, 0
rank_5: .byte "PIGLET", 13, 0
txt_again:
        .byte "PRESS R TO PLAY AGAIN,", 13
        .byte "ANY OTHER KEY TO END.", 13, 0
txt_73:
        .byte "73 AND OINK! DE AC9HP", 13
        .byte "FLYING PIGS INTERNATIONAL QRP CLUB", 13, 0

; =====================================================================
; Variables (RAM, after the code)
; =====================================================================
score_lo:       .res 1
score_hi:       .res 1
streak:         .res 1
qso_num:        .res 1
replay_cnt:     .res 1
qso_score:      .res 1
call_pts:       .res 1
rst_pts:        .res 1
name_pts:       .res 1
state_pts:      .res 1
val_pts:        .res 1
bonus_pts:      .res 1
heard_flag:     .res 1
dit_ticks:       .res 1
poll_mode:      .res 1
abort_flag:     .res 1
tick_last:      .res 1
tmp:            .res 1
tmp_char:       .res 1
tmp_bits:       .res 1
tmp_len:        .res 1
rand_n:         .res 1
shuf_i:         .res 1
log_i:          .res 1
thr_lo:         .res 1
thr_hi:         .res 1
big_x:          .res 1
big_y:          .res 1
big_row:        .res 1
big_col:        .res 1
big_ptr:        .res 2
save_x:         .res 1
in_ptr:         .res 2
in_max:         .res 1
in_len:         .res 1
first_char:     .res 1
app_ptr:        .res 2
app_idx:        .res 1
diff_cnt:       .res 1
len1:           .res 1
len2:           .res 1
pr_lo:          .res 1
pr_hi:          .res 1
div_lo:         .res 1
div_hi:         .res 1
sub_lo:         .res 1
sub_hi:         .res 1
pr_cnt:         .res 1
pr_digit:       .res 1
order:          .res 10
qso_scores:     .res 10
cur_type:       .res 1
cur_call:       .res 7
cur_name:       .res 7
cur_state:      .res 3
cur_rst:        .res 4
cur_val:        .res 4
mycall:         .res 11
typed_call:     .res 7
typed_rst:      .res 4
typed_name:     .res 7
typed_state:    .res 3
typed_val:      .res 4
cqbuf:          .res 24
exchbuf:        .res 48
