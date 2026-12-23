"""Keep CoreDNS's hosts file in step with the DNS records on jadestone.

Runs octodns-sync every INTERVAL seconds. If anything goes wrong, the current
hosts file is left alone, so CoreDNS keeps answering from the last good copy.
"""
import os
import shutil
import signal
import subprocess
import sys
import time
from pathlib import Path

CONFIG = Path(os.environ.get("CONFIG_DIR", "/config"))
DATA = Path(os.environ.get("DATA_DIR", "/data"))
KEY_FILE = Path(os.environ.get("UNIFI_API_KEY_FILE", "/secret/unifi_api_key"))
INTERVAL = int(os.environ.get("INTERVAL", 900))
RETRY = int(os.environ.get("RETRY", 60))

HOSTS = DATA / "gordonclan.net.hosts"
STAGING = DATA / "staging"
VENV = DATA / "venv"
STAMP = VENV / "installed.txt"
ACCEPT = DATA / "accept-deletions"


def log(message):
    print(message, flush=True)


def run(*command, **extra_env):
    done = subprocess.run(
        [str(c) for c in command], env={**os.environ, **extra_env},
        stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, timeout=600,
    )
    if done.returncode:
        raise RuntimeError(f"{Path(command[0]).name} exited {done.returncode}:\n{done.stdout[-3000:]}")


def install():
    """Install octoDNS on the volume, so a restart doesn't need PyPI."""
    wanted = sys.version + (CONFIG / "requirements.txt").read_text()
    if STAMP.exists() and STAMP.read_text() == wanted:
        return
    log("installing octoDNS")
    run(sys.executable, "-m", "venv", "--clear", VENV)
    run(VENV / "bin/pip", "install", "--no-cache-dir", "-r", CONFIG / "requirements.txt")
    STAMP.write_text(wanted)


def entries(path):
    """The address/name lines of a hosts file."""
    if not path.exists():
        return set()
    lines = (line.strip() for line in path.read_text().splitlines())
    return {tuple(line.split()) for line in lines if line and not line.startswith("#")}


def sync():
    install()
    shutil.rmtree(STAGING, ignore_errors=True)
    run(
        VENV / "bin/octodns-sync", f"--config-file={CONFIG / 'octodns.yaml'}", "--doit",
        UNIFI_API_KEY=KEY_FILE.read_text().strip(), STAGING_DIR=str(STAGING), PYTHONPATH=str(CONFIG),
    )
    fresh = STAGING / HOSTS.name
    old, new = entries(HOSTS), entries(fresh)
    if not new:
        raise RuntimeError("jadestone returned no records; keeping the current list")

    old_names, new_names = {e[1] for e in old}, {e[1] for e in new}
    gone = old_names - new_names
    if len(old_names) >= 10 and len(gone) > 0.3 * len(old_names) and not ACCEPT.exists():
        raise RuntimeError(
            f"refusing to drop {len(gone)} of {len(old_names)} names: {', '.join(sorted(gone))}. "
            f"If that's right, create {ACCEPT} in this container."
        )
    if new != old:
        os.replace(fresh, HOSTS)  # atomic, so CoreDNS never reads half a file
        for ip, name in sorted(old - new, key=lambda e: e[1]):
            log(f"- {name} {ip}")
        for ip, name in sorted(new - old, key=lambda e: e[1]):
            log(f"+ {name} {ip}")
    ACCEPT.unlink(missing_ok=True)
    log(f"ok: {len(new_names)} names, {'updated' if new != old else 'no change'}")


def main():
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(0))
    while True:
        try:
            sync()
            wait = INTERVAL
        except Exception as error:  # keep going: the old list is still being served
            log(f"sync failed, keeping the current list: {error}")
            wait = RETRY
        time.sleep(wait)


if __name__ == "__main__":
    main()
