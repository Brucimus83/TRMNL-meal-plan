#!/usr/bin/env python3
"""Sun Tzu as a Service, revived.

Fetches a funny or nonsense line from one of several free, family-safe APIs
and attributes it, with a straight face, to Sun Tzu's The Art of War.
Anything about food, eating, weight or bodies is filtered out, because the
display hangs in the family kitchen.
"""
import json
import os
import random
import re
import time
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HERE = os.path.dirname(os.path.abspath(__file__))
PORTRAIT_FILE = os.path.join(HERE, "data", "portrait.png")
UA = "sun-tzu-as-a-service/3.0 (TRMNL plugin)"
TIMEOUT = 3

# Words that must never reach the kitchen screen. Matched as whole words,
# with optional plural/verb endings; stems ending in * match any ending.
BLOCKED = """
eat eats eating ate eaten eater food foods meal meals snack snacking hungry hunger starv* famish*
diet* calori* weight weigh weighs weighed fat fatter fattest skinny thin thinner obese* overweight
body bodies belly bellies stomach* tummy waist* thigh* mirror scale scales pound pounds kg lbs
gym workout exercis* fitness vomit* puk* binge* purg* anorex* bulimi*
breakfast brunch lunch dinner supper dessert desserts cook cooks cooking cooked chef chefs baker bakers bakery
restaurant* cafe menu kitchen fridge oven
cake cakes cookie cookies biscuit* bread toast sandwich* burger* pizza* fries chip chips crisps soup
egg eggs cheese* milk butter sugar* sweet sweets candy chocolate* pie pies pastr* donut* doughnut* muffin*
fruit* apple apples banana* orange oranges lemon* grape* berr* veg vegetable* potato* tomato* carrot* lettuce salad*
meat steak bacon ham sausage* chicken turkey fish beef pork noodle* pasta spaghetti rice cereal corn bean beans nut nuts peanut*
juice soda beer beers wine drunk vodka whisk* alcohol* booze bartender* pub pubs
fart* poo poos poop* toilet* loo loos wee pee* bum bums arse* butt butts crap* shit* piss* diarrh* constipat* turd*
sex* sexy porn* naked nude kill* murder* suicid* die died dead death drug* gun guns
"""
_parts = []
for w in BLOCKED.split():
    _parts.append(re.escape(w[:-1]) + r"\w*" if w.endswith("*") else re.escape(w) + r"(?:s|es|ed|ing)?")
BLOCK_RE = re.compile(r"\b(?:" + "|".join(_parts) + r")\b", re.I)

# Used only when every API is down or keeps returning blocked lines.
FALLBACK = [
    "Never trust a staircase. It is always up to something.",
    "The supreme art of war is to lose the remote control on purpose.",
    "If the meeting could have been an email, the meeting has already won.",
    "Always leave the house as if you have forgotten something. You have.",
    "Synergistically leverage cross-platform paradigms.",
    "A wise general does not reply all.",
    "Know your enemy, know yourself, and know where the charger is.",
    "Do not argue with a printer. It can sense fear.",
    "He who hesitates is probably waiting for the Wi-Fi.",
    "Never start a land war in the group chat.",
]


def _get(url):
    req = urllib.request.Request(url, headers={"User-Agent": UA, "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=TIMEOUT) as r:
        return json.loads(r.read().decode("utf-8"))


def advice():
    return _get("https://api.adviceslip.com/advice")["slip"]["advice"], "Advice Slip"


def buzzwords():
    phrase = _get("https://corporatebs-generator.sameerkumar.website/")["phrase"]
    phrase = phrase.strip().rstrip(".")
    return phrase[:1].upper() + phrase[1:].lower() + ".", "Corporate BS Generator"


def dad_joke():
    return _get("https://icanhazdadjoke.com/")["joke"], "icanhazdadjoke"


def pun():
    d = _get("https://v2.jokeapi.dev/joke/Pun,Misc?type=single&safe-mode")
    if d.get("error") or d.get("type") != "single":
        raise ValueError("no single joke")
    return d["joke"], "JokeAPI"


# Tom's Shit Jokes categories never used on the kitchen screen: crude, food and
# drink, bodies and health, and jokes about groups of people.
TSJ_SKIP = {
    "rude", "shit", "food", "drink", "beer", "wine", "bar", "medical", "hair",
    "fashion", "dating", "battle-of-the-sexes", "girls", "guys", "god", "irish",
    "long-jokes",
}


def toms_joke():
    d = _get("https://www.tomsshitjokes.com/wp-json/tsj/v1/random")
    if d.get("type") != "text" or d.get("category_slug") in TSJ_SKIP:
        raise ValueError("category or type not suitable")
    return d["full"].replace("\ufeff", ""), "Tom's Shit Jokes"


SOURCES = {"advice": advice, "buzzwords": buzzwords, "dadjoke": dad_joke, "pun": pun, "toms": toms_joke}


def clean(text):
    text = re.sub(r"\s+", " ", text.replace("’", "'").replace("‘", "'")).strip()
    return text


def acceptable(text, max_len):
    return 15 <= len(text) <= max_len and not BLOCK_RE.search(text)


# Sources switched on in the meals app's Settings. Cached for a minute; if the
# meals app can't be reached, the last list it gave (or all sources) is used.
SOURCES_URL = os.environ.get("SOURCES_URL", "")
_enabled = {"at": 0.0, "names": list(SOURCES)}


def enabled_sources():
    if SOURCES_URL and time.time() - _enabled["at"] > 60:
        _enabled["at"] = time.time()
        try:
            names = [n for n in _get(SOURCES_URL).get("sources", []) if n in SOURCES]
            if names:
                _enabled["names"] = names
        except Exception as e:
            print(f"sources: {e}", flush=True)
    return _enabled["names"]


def get_quote(max_len=250, only=None):
    names = [only] if only in SOURCES else enabled_sources()
    for _ in range(8):
        name = random.choice(names)
        try:
            text, origin = SOURCES[name]()
        except Exception as e:  # network error, bad JSON, API change
            print(f"{name}: {e}", flush=True)
            continue
        text = clean(text)
        if acceptable(text, max_len):
            return text, origin
    pool = [q for q in FALLBACK if len(q) <= max_len]
    return random.choice(pool), "built-in"


def response(max_len, only=None):
    quote, origin = get_quote(max_len, only)
    return {
        "quote": quote,
        "author": "Sun Tzu",
        "source": "The Art of War",
        "origin": origin,
        "timestamp": int(time.time()),
    }


class Handler(BaseHTTPRequestHandler):
    server_version = "SunTzuAsAService/3.0"

    def _send(self, status, body, ctype, cache="no-store"):
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Access-Control-Allow-Origin", "*")
        self.send_header("Cache-Control", cache)
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(body)

    def do_GET(self):
        path, _, query = self.path.partition("?")
        path = path.rstrip("/") or "/"
        params = dict(p.split("=", 1) for p in query.split("&") if "=" in p)
        if path == "/v1/getquote":
            body = json.dumps(response(250, params.get("source"))).encode()
            self._send(200, body, "application/json")
        elif path == "/v1/gettweet":
            body = json.dumps(response(140, params.get("source"))).encode()
            self._send(200, body, "application/json")
        elif path in ("/healthcheck", "/v1/healthcheck"):
            self._send(200, b"OK\n", "text/plain")
        elif path == "/portrait.png":
            with open(PORTRAIT_FILE, "rb") as f:
                self._send(200, f.read(), "image/png", "public, max-age=86400")
        else:
            self._send(404, b"Not found\n", "text/plain")

    do_HEAD = do_GET

    def log_message(self, fmt, *args):
        if os.environ.get("ACCESS_LOG"):
            super().log_message(fmt, *args)


if __name__ == "__main__":
    port = int(os.environ.get("PORT", "8080"))
    print(f"Sun Tzu as a Service on :{port} (sources: {', '.join(SOURCES)})", flush=True)
    ThreadingHTTPServer(("", port), Handler).serve_forever()
