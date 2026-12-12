"""Ask Timeweb to pull the checked-out JSON using a short-lived GitHub identity."""
import hashlib
import json
import os
from pathlib import Path
import subprocess
import time
from urllib.error import HTTPError, URLError
from urllib.parse import quote
from urllib.request import Request, urlopen, HTTPRedirectHandler, build_opener

from verify_data import BASE, FILES

ENDPOINT = BASE + "fincalc-sync.php"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def publish():
    sha = subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip()
    files = {path: hashlib.sha256((Path("data") / Path(path).name).read_bytes()).hexdigest()
             for path in FILES}
    issuer = os.environ["ACTIONS_ID_TOKEN_REQUEST_URL"] + "&audience=" + quote(ENDPOINT, safe="")
    auth = {"Authorization": "Bearer " + os.environ["ACTIONS_ID_TOKEN_REQUEST_TOKEN"]}
    with urlopen(Request(issuer, headers=auth), timeout=15) as response:
        token = json.load(response)["value"]
    payload = json.dumps(dict(token=token, commit=sha, files=files)).encode()
    request = Request(ENDPOINT, data=payload, headers={"Content-Type": "application/json"})
    with build_opener(NoRedirect()).open(request, timeout=100) as response:
        result = json.load(response)
        if result.get("ok") is not True:
            raise RuntimeError("Unexpected deployment response")
        print("Timeweb updated", result["updated"])


if __name__ == "__main__":
    for attempt in range(3):
        try:
            publish()
            break
        except HTTPError as exc:
            print("Timeweb HTTP", exc.code)
            if exc.headers.get_content_type() == "application/json":
                print(json.load(exc).get("error", "unknown")[:90])
            if attempt == 2 or exc.code not in (409, 429, 500, 502, 503, 504):
                raise
        except URLError:
            if attempt == 2:
                raise
        time.sleep(8)
