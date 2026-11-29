#!/usr/bin/env python3
"""Run the owner-requested one-time reset on the saved RubenNET profile."""
from __future__ import annotations

import fcntl
import json
import os
from pathlib import Path
import stat
import subprocess
import sys
import tempfile
import uuid
from datetime import datetime, timezone

DIRECTORY = Path('/var/lib/avian-visitors/rubennet-reset')
STATE = DIRECTORY / 'state.json'
PROFILE = 'Don WiFi'
SSID = 'RubenNET'


def now() -> str:
    return datetime.now(timezone.utc).isoformat()


def command(*args: str) -> str:
    return subprocess.run(args, check=True, capture_output=True, text=True, timeout=15).stdout.strip()


def profile_identity() -> tuple[str, str]:
    result = command('nmcli', '-g', 'connection.uuid,802-11-wireless.ssid',
                     'connection', 'show', PROFILE).splitlines()
    if len(result) != 2 or result[1] != SSID:
        raise RuntimeError('Saved recipient Wi-Fi profile does not match')
    return str(uuid.UUID(result[0])), result[1]


def active_identity() -> tuple[str, str] | None:
    result = command('nmcli', '-g', 'GENERAL.STATE,GENERAL.CON-UUID',
                     'device', 'show', 'wlan0').splitlines()
    if len(result) != 2 or not result[0].startswith('100 ') or result[1] == '--':
        return None
    profile_uuid = str(uuid.UUID(result[1]))
    ssid = command('nmcli', '-g', '802-11-wireless.ssid', 'connection', 'show', profile_uuid)
    return profile_uuid, ssid


def write_state(path: Path, value: dict) -> None:
    fd, name = tempfile.mkstemp(prefix='.state-', dir=path.parent, text=True)
    try:
        os.fchmod(fd, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8') as out:
            json.dump(value, out, sort_keys=True)
            out.write('\n')
            out.flush()
            os.fsync(out.fileno())
        os.replace(name, path)
        directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
    finally:
        if os.path.exists(name):
            os.unlink(name)


def read_state(path: Path) -> dict:
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
    with os.fdopen(fd, 'r', encoding='utf-8') as src:
        info = os.fstat(src.fileno())
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                or stat.S_IMODE(info.st_mode) != 0o600 or info.st_nlink != 1
                or info.st_size > 4096):
            raise RuntimeError('Reset state has unsafe ownership or permissions')
        value = json.load(src)
    if (not isinstance(value, dict) or value.get('status') not in
            ('pending', 'started', 'complete', 'failed')
            or value.get('ssid') != SSID):
        raise RuntimeError('Reset state is invalid')
    uuid.UUID(value.get('profile_uuid', ''))
    return value


def process(path: Path, active, reset) -> str:
    """Run once; an interrupted or failed reset is never silently repeated."""
    state = read_state(path)
    if state['status'] != 'pending':
        return state['status']
    if active() != (state['profile_uuid'], state['ssid']):
        return 'pending'
    state.update(status='started', started_at=now())
    write_state(path, state)
    try:
        reset()
    except Exception:
        state.update(status='failed', finished_at=now())
        write_state(path, state)
        raise
    state.update(status='complete', finished_at=now())
    write_state(path, state)
    return 'complete'


def main() -> int:
    if os.geteuid() != 0:
        raise RuntimeError('Must run as root')
    DIRECTORY.mkdir(mode=0o700, exist_ok=True)
    info = DIRECTORY.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or stat.S_IMODE(info.st_mode) != 0o700:
        raise RuntimeError('Reset directory has unsafe ownership or permissions')
    lock_fd = os.open(DIRECTORY / 'lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    with os.fdopen(lock_fd, 'r+') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if sys.argv[1:] == ['--arm']:
            if STATE.exists() or STATE.is_symlink():
                raise RuntimeError('Reset is already armed or has a recorded result')
            identity = profile_identity()
            if active_identity() == identity:
                raise RuntimeError('Recipient Wi-Fi is already connected; not arming')
            write_state(STATE, {'status': 'pending', 'profile_uuid': identity[0],
                                'ssid': identity[1], 'armed_at': now()})
            print('One-time recipient Wi-Fi reset armed')
        elif sys.argv[1:] == ['--status']:
            print(read_state(STATE)['status'] if STATE.exists() else 'not armed')
        elif not sys.argv[1:]:
            if not STATE.exists():
                return 0
            result = process(STATE, active_identity,
                             lambda: subprocess.run(['/usr/local/sbin/avian-educators', 'clear-all'], check=True))
            if result != 'pending':
                print('Recipient Wi-Fi reset:', result)
        else:
            raise RuntimeError('Unsupported argument')
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as error:
        print('Recipient Wi-Fi reset error:', type(error).__name__, file=sys.stderr)
        sys.exit(1)
