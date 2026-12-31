#!/usr/bin/env bash
# Runs inside the Android emulator job: install the APK, point the phone's
# 127.0.0.1:8010 at the runner's local API, run the Maestro flows, and keep
# the phone's crash log. Exit code: Maestro's, or 1 if the app crashed.
set -u
OUT="$1"; APK="$2"
mkdir -p "$OUT"
adb reverse tcp:8010 tcp:8010
# A slow emulator can show "System UI / Launcher isn't responding": hide
# those dialogs (an app crash is still caught from the log below) and give
# the phone a moment to settle after boot.
adb shell settings put global hide_error_dialogs 1 || true
sleep 20
adb shell am broadcast -a android.intent.action.CLOSE_SYSTEM_DIALOGS > /dev/null 2>&1 || true
adb install -r "$APK"
adb logcat -c
code=0
for flow in mobile/e2e/device/*.yaml; do
  n=$(basename "$flow" .yaml)
  "$HOME/.maestro/bin/maestro" test --format junit --output "$OUT/$n.xml" --test-output-dir "$OUT/$n" "$flow" > "$OUT/$n.log" 2>&1
  c=$?; echo "$n=$c" >> "$OUT/steps.txt"; tail -25 "$OUT/$n.log"
  if [ "$c" != 0 ]; then
    code=1
    echo "--- screen at failure (text on screen) ---"
    adb shell uiautomator dump /sdcard/ui.xml > /dev/null 2>&1 && adb shell cat /sdcard/ui.xml | tr '>' '\n' | grep -oE '(text|resource-id|content-desc)="[^"]+"' | head -60
    adb exec-out screencap -p > "$OUT/$n-failure.png" 2>/dev/null || true
    echo "--- app log (last lines) ---"
    adb logcat -d | grep -E "ReactNativeJS|AndroidRuntime|com.fyndmytrip" | tail -40
  fi
done
adb logcat -d > "$OUT/logcat.txt"
if grep -E "FATAL EXCEPTION|Unhandled JS Exception|ReactNativeJS.*TypeError|AndroidRuntime: Process: com.fyndmytrip" "$OUT/logcat.txt" > "$OUT/crash.txt"; then
  echo "--- crash log ---"; head -60 "$OUT/crash.txt"; code=1
fi
exit $code
