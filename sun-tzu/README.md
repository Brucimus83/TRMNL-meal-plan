# Sun Tzu as a Service (TRMNL / larapaper plugin)

Funny and nonsense lines on the TRMNL, next to a portrait of Sun Tzu, all solemnly attributed to
*Sun Tzu, The Art of War*.

Inspired by Gabor Szathmari's 2015 April Fools' API,
[Sun Tzu as a Service](https://blog.gaborszathmari.me/sun-tzu-as-a-service-quote-generator/).
The original server is gone, so `app/server.py` is a small self-hosted replacement that runs on the NAS.

## Where the quotes come from

On each request, the service picks one of these free, keyless APIs at random, from those switched on in the meals site (**Settings › Sun Tzu quotes**):

| Source | Example |
| --- | --- |
| [Advice Slip](https://api.adviceslip.com) | "When faced with a choice, do both." |
| [Corporate BS Generator](https://corporatebs-generator.sameerkumar.website) | "Holisticly communicate robust core competencies." |
| [icanhazdadjoke](https://icanhazdadjoke.com/api) | "Why can't a bicycle stand on its own? It's two-tired." |
| [JokeAPI](https://v2.jokeapi.dev) (Pun and Misc, safe mode) | "To whoever stole my copy of Microsoft Office, I will find you. You have my Word!" |
| [Tom's Shit Jokes](https://www.tomsshitjokes.com/wp-json/tsj/v1/random) (text only; rude, food, drink, health and people-group categories skipped, see `TSJ_SKIP`) | "My mate has started a business renting out revolving doors. He says the customers keep coming back." |

**Source switches.** The service reads `SOURCES_URL` (default `http://trmnl-meal-plan/api/suntzu-sources`, set in the Dockerfile) at most once a minute. If the meals app can't be reached it keeps the last list it got, or uses every source.

**Kitchen filter.** The display hangs in the family kitchen, so any line that mentions food, eating, weight, bodies,
alcohol, toilet humour or similar topics is rejected, and another is fetched (`BLOCKED` in `server.py`). If every API is down,
the service uses a short built-in list. Some APIs were left out on purpose because they return crude or grim lines:
kanye.rest, Ron Swanson quotes and uselessfacts.

## API

| Endpoint | Returns |
| --- | --- |
| `GET /v1/getquote` | `{"quote", "author": "Sun Tzu", "source": "The Art of War", "origin", "timestamp"}`, quote ≤ 250 characters |
| `GET /v1/gettweet` | Same, quote ≤ 140 characters |
| `?source=advice\|buzzwords\|dadjoke\|pun\|toms` | Optional: only use one source |
| `GET /healthcheck` | `OK` |
| `GET /portrait.png` | The 1-bit portrait (368×400) |

`origin` records the real source. The screen doesn't show it.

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
under Plugins → Recipes. It polls `/v1/getquote` every 30 minutes. It is on the OG Kitchen playlist.

## Credits

- Portrait: *Sun Wu* (吴司马孙武), unknown artist, public domain, via
  [Wikimedia Commons](https://commons.wikimedia.org/wiki/File:%E5%90%B4%E5%8F%B8%E9%A9%AC%E5%AD%99%E6%AD%A6.jpg).
  It is dithered to 1-bit at build time by `app/make_portrait.py`.
- Quotes: the APIs listed above, which belong to their authors.
