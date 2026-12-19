# Sun Tzu as a Service (TRMNL / larapaper plugin)

Made-up *Art of War* wisdom on the TRMNL, next to a portrait of Sun Tzu.

This revives Gabor Szathmari's 2015 April Fools' API,
[Sun Tzu as a Service](https://blog.gaborszathmari.me/sun-tzu-as-a-service-quote-generator/)
([gszathmari/suntzu-generator](https://github.com/gszathmari/suntzu-generator)).
The original server is gone, so `app/server.py` is a Python 3 rewrite that runs on the NAS. It uses a word-level
Markov chain trained on Lionel Giles' 1910 translation (public domain) to invent new quotes.
Lines that appear word-for-word in the real text are thrown away, so every quote is fake.

## API

| Endpoint | Returns |
| --- | --- |
| `GET /v1/getquote` | `{"quote", "author", "source", "timestamp"}`, quote ≤ 250 characters |
| `GET /v1/gettweet` | Same, quote ≤ 140 characters |
| `GET /healthcheck` | `OK` |
| `GET /portrait.png` | The 1-bit portrait (368×400) |

## Run (on the NAS)

```bash
docker build -t suntzu-api sun-tzu
docker run -d --name suntzu-api --restart unless-stopped --network larapaper_default suntzu-api
```

No port is published. larapaper reaches it as `http://suntzu-api:8080` on the `larapaper_default` network.

## Recipe

`trmnl/` contains the larapaper recipe, with full, half horizontal, half vertical and quadrant layouts.
The text shrinks to fit longer quotes. `./build.sh` embeds the portrait in `shared.liquid` (so
previews work in any browser) and writes `dist/sun-tzu-recipe.zip`. Import that zip in larapaper
under Plugins → Recipes. It polls `/v1/getquote` every 30 minutes.

## Credits

- Portrait: *Sun Wu* (吴司马孙武), unknown artist, public domain, via
  [Wikimedia Commons](https://commons.wikimedia.org/wiki/File:%E5%90%B4%E5%8F%B8%E9%A9%AC%E5%AD%99%E6%AD%A6.jpg).
  It is dithered to 1-bit at build time by `app/make_portrait.py`.
- Corpus: `app/data/artofwar.txt`, Giles translation, from the original suntzu-generator repo.
