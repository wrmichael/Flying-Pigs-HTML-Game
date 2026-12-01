#!/bin/sh
# Build the Flying Pigs CW Trainer for C64.
# Requires: ca65 / ld65 (cc65 suite) and c1541 (VICE).
# Produces: flying-pigs-cw-trainer.prg and flying-pigs-cw-trainer.d64
set -e
cd "$(dirname "$0")"
ca65 --cpu 6502 -o flying-pigs.o flying-pigs.asm
ld65 -C flying-pigs.cfg -o flying-pigs-cw-trainer.bin flying-pigs.o
# ld65 with this config omits the 2-byte PRG load header, so prepend
# the $0801 load address ourselves (the code is assembled for $0801).
python3 -c "import sys; d=open('flying-pigs-cw-trainer.bin','rb').read(); open('flying-pigs-cw-trainer.prg','wb').write(b'\\x01\\x08'+d)"
rm -f flying-pigs-cw-trainer.d64
c1541 -format "flying pigs,fp" d64 flying-pigs-cw-trainer.d64
c1541 -attach flying-pigs-cw-trainer.d64 \
      -write flying-pigs-cw-trainer.prg "flying pigs"
ls -l flying-pigs-cw-trainer.prg flying-pigs-cw-trainer.d64
c1541 -attach flying-pigs-cw-trainer.d64 -dir
