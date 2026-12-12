"""Verify what visitors receive after a data deployment."""
import hashlib
import json
from pathlib import Path
import time
from urllib.request import urlopen

BASE = "https://notboringeconomy.ru/fincalc/"
FILES = ("assets/fx_daily.json", "assets/macro_monthly.json", "inflation_ru_full_1991_2024.json")


def verify(rel):
    expected = (Path(__file__).resolve().parents[1] / "data" / Path(rel).name).read_bytes()
    json.loads(expected)
    for attempt in range(3):
        try:
            with urlopen(f"{BASE}{rel}?verify={time.time_ns()}", timeout=40) as response:
                if response.read() != expected:
                    raise ValueError(f"{rel}: published file differs from checkout")
            print(rel, hashlib.sha256(expected).hexdigest())
            return
        except (OSError, ValueError):
            if attempt == 2:
                raise
            time.sleep(5)


if __name__ == "__main__":
    for path in FILES:
        verify(path)
