"""Install outside the web root. Cron: python3 pull_timeweb.py /path/to/fincalc"""
import fcntl
import hashlib
import json
import os
from pathlib import Path
import sys
import tempfile
from urllib.request import Request, urlopen

FILES = ("assets/fx_daily.json", "assets/macro_monthly.json", "inflation_ru_full_1991_2024.json")


def read(url):
    with urlopen(Request(url, headers={"User-Agent": "FinCalc-data-sync"}), timeout=30) as resp:
        data = resp.read(16000001)
        if len(data) > 16000000:
            raise ValueError("Unexpected response size")
        return data


def blob(data):
    return hashlib.sha1(b"blob %d\0" % len(data) + data).hexdigest()


def sync(root):
    tree = json.loads(read("https://api.github.com/repos/solovmm/fin_calc/git/trees/main?recursive=1"))
    entries = {item["path"]: item["sha"] for item in tree["tree"] if item["type"] == "blob"}
    pending = {}
    try:
        for rel in FILES:
            target = root / rel
            if target.is_symlink() or not target.is_file() or root not in target.resolve().parents:
                raise ValueError("Unexpected destination: " + rel)
            path = "data/" + target.name
            old = target.read_bytes()
            if blob(old) == entries[path]:
                continue
            data = read("https://raw.githubusercontent.com/solovmm/fin_calc/main/" + path + "?v=" + entries[path])
            if blob(data) != entries[path]:
                raise ValueError("GitHub checksum mismatch: " + rel)
            before, after = json.loads(old), json.loads(data)
            rows = after["series"]
            if not rows or len(rows) < len(before["series"]):
                raise ValueError("Truncated series: " + rel)
            if rel.startswith("assets/"):
                field = "date" if "fx_daily" in rel else "month"
                if rows[-1][field] < before["series"][-1][field]:
                    raise ValueError("Older series: " + rel)
            with tempfile.NamedTemporaryFile(dir=str(target.parent), delete=False) as out:
                pending[target] = out.name
                out.write(data)
                out.flush()
                os.fsync(out.fileno())
                os.fchmod(out.fileno(), 0o644)
        for target, temp in pending.items():
            os.replace(temp, str(target))
            print("Updated", target.name)
    finally:
        for temp in pending.values():
            if os.path.exists(temp):
                os.unlink(temp)


if __name__ == "__main__":
    with open(__file__, "rb") as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        sync(Path(sys.argv[1]).resolve())
