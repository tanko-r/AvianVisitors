#!/usr/bin/env bash
# Run inside a disposable Debian container that has ffmpeg, with the
# repository at /source and AVIAN_LIVESTREAM_TEST=1 set explicitly:
#   docker run --rm -v "$PWD:/source:ro" -e AVIAN_LIVESTREAM_TEST=1 \
#     <debian-with-ffmpeg> bash /source/tests/smoke_livestream_timestamps.sh
#
# ffmpeg's ALSA input stamps audio with the wall clock. When the Pi (no RTC)
# steps its clock backwards, every later packet is rejected by the muxer and
# logged, about 42 lines per second, until the clock catches up. This runs the
# real livestream.sh with the microphone replaced by a source whose
# timestamps jump backwards and requires a clean, complete encode.

set -euo pipefail

fail() { echo "FAIL: $*" >&2; exit 1; }

[ -f /.dockerenv ] || fail "refusing livestream smoke outside a disposable container"
[ "${AVIAN_LIVESTREAM_TEST:-0}" = 1 ] \
  || fail "refusing livestream smoke without AVIAN_LIVESTREAM_TEST=1"
command -v ffmpeg >/dev/null || fail "ffmpeg is not installed"

real_ffmpeg=$(command -v ffmpeg)
test_bin=$(mktemp -d)
mkdir -p /etc/birdnet

cat >"$test_bin/pulseaudio" <<'EOF'
#!/bin/sh
exit 0
EOF

# Replace only the capture input and the Icecast destination; every other
# argument comes from livestream.sh unchanged.
cat >"$test_bin/ffmpeg" <<EOF
#!/usr/bin/env bash
source_graph='sine=f=440:sample_rate=48000:d=8,asetpts=if(gte(T\,4)\,PTS-3/TB\,PTS)'
args=()
input_seen=0
while [ "\$#" -gt 0 ]; do
  case "\$1" in
    -ac) if [ "\$input_seen" = 0 ]; then shift 2; continue; fi ;;
    -f) if [ "\${2:-}" = alsa ]; then
          args+=(-f lavfi -i "\$source_graph"); input_seen=1; shift 4; continue
        fi ;;
    -content_type) shift 2; continue ;;
    -re) shift; continue ;;
    icecast://*) args+=(-y "\$AVIAN_LIVESTREAM_OUT"); shift; continue ;;
  esac
  args+=("\$1"); shift
done
exec "$real_ffmpeg" "\${args[@]}"
EOF
chmod 0755 "$test_bin"/*

run_case() {
  local name=$1 freqshift=$2 log out
  log=$(mktemp)
  out=$(mktemp --suffix=.mp3)
  cat >/etc/birdnet/birdnet.conf <<EOF
REC_CARD=default
CHANNELS=1
ICE_PWD=test
LogLevel_LiveAudioStreamService=error
ACTIVATE_FREQSHIFT_IN_LIVESTREAM=$freqshift
FREQSHIFT_LO=6000
FREQSHIFT_HI=3000
EOF
  PATH="$test_bin:$PATH" AVIAN_LIVESTREAM_OUT="$out" \
    bash /source/scripts/livestream.sh >"$log" 2>&1 \
    || { cat "$log" >&2; fail "$name: livestream.sh failed"; }
  if grep -q 'non monotonically increasing dts' "$log"; then
    echo "$(grep -c 'non monotonically increasing dts' "$log") timestamp errors, e.g.:" >&2
    grep -m 2 'non monotonically increasing dts' "$log" >&2
    fail "$name: backwards capture timestamps reached the muxer"
  fi
  [ ! -s "$log" ] || { cat "$log" >&2; fail "$name: unexpected ffmpeg output"; }
  [ -s "$out" ] || fail "$name: no audio was encoded"
  echo "ok: $name"
}

run_case 'plain stream' false
run_case 'frequency-shifted stream' true
echo 'livestream timestamp smoke: ok'
