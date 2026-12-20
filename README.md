# Russell TRMNL Management

A small self-hosted admin site and [larapaper](https://github.com/usetrmnl/larapaper) recipes for a TRMNL e-ink display. Each plugin has its own menu in the admin:

- **Meal Plan**: daily meal plans built from a food library, with what was eaten logged each day.
- **Shopping list**: a shared list grouped by aisle, ticked off in the shop.
- **Family dinners**: the week's dinners, Monday to Sunday, with tonight highlighted.
- **Sun Tzu**: silly jokes credited to Sun Tzu (see [`sun-tzu/`](sun-tzu/)).

The Meal Plan was the first plugin, so the repository and container keep its name (`trmnl-meal-plan`).

Built for supporting a young person in eating-disorder recovery, so **calories are admin-only**: they are stored and totalled in the web admin, but the feed the display polls contains only meal names, times, food names and portions. Calories never reach larapaper or the device.

See [docs/plan-and-mockups.html](docs/plan-and-mockups.html) for the plan and e-ink/admin mockups.

## Meal Plan features

- Six meal slots: Breakfast, Snack 1, Lunch, Snack 2, Dinner, Snack 3 (names and times editable).
- Food library with name, default portion, calories and private notes.
- Templates: one day of meals each. Add foods per slot with a quantity (multiplies calories) and an optional portion override. Reorder, edit, duplicate.
- Schedule: a template per weekday, plus date overrides for holidays or changes from the dietitian.
- Each day keeps its own record. It starts as a copy of the scheduled template and can be changed without touching the template. Food names, portions and calories are copied in, so history keeps what was planned at the time.
  - A day that hasn't been changed or logged still follows the schedule: template, food and schedule edits apply to it. The first change or logged item detaches it ("changed"), and **Go back to the schedule** re-attaches it.
  - Log each food as **Eaten**, **Half** or **Skipped** (tap again to clear), and add **extras** that weren't in the plan.
  - Past dates are never filled in automatically. You can create one from a template to log it after the fact.
- History: planned vs eaten calories per day for 7, 14, 30 or 90 days, as a chart and a table, with an optional daily target (Meal Plan › Settings). Select any day to view or change it. Admin only.
- Per-plan or per-day encouraging note shown on the display.
- Local weather in the bottom bar (now, high/low, chance of rain) from Open-Meteo, no API key needed. Set the place in Meal Plan › Settings (default Gamlingay).
- Display highlights the current meal in reverse and marks the next one; past meals get a dashed border.
- Full, half-horizontal, half-vertical and quadrant layouts for larapaper mashups.
- Password-protected admin; the display feeds use a separate token you can rotate.

## Shopping list

- Add an item with an optional quantity and an aisle (Fruit & veg, Meat & fish, Dairy & eggs, Bakery, Cupboard, Frozen, Drinks, Household, Other). Leave the aisle on *auto* to reuse the aisle it went in last time.
- Tick items as you buy them. Ticked items leave the TRMNL straight away and stay greyed out in the admin until you press **Clear bought**, so a mistaken tick can be undone.
- **Buy again** offers recently cleared items as one-tap buttons.
- The screen shows only items still to buy, grouped by aisle in shop order, ending with "+ N more" if they don't all fit.
- Feed: `GET /api/shopping?token=…` returns `{title, count, rows: [{kind: "aisle"|"item", text, qty}]}`.

## Family dinners

- One dish and an optional note ("Dad cooking") per date. Browse weeks with ‹ ›; earlier weeks are kept.
- **Copy the week before into empty days**, and dish suggestions from everything planned before.
- The screen shows the current Monday-to-Sunday week with tonight in black. The quadrant layout shows tonight and tomorrow.
- Feed: `GET /api/dinners?token=…` returns `{title, week_label, days: [{dow, day, date, dish, note, state, is_today}], tonight, tomorrow, has_any}`.

## Layout

```
app/public/index.php   routes and pages
app/src/               database, display feed, helpers
trmnl/                 Meal Plan recipe (settings.yml + Liquid templates)
plugins/               Shopping list and Family dinners recipes, plus build.sh
dist/                  recipe ZIPs, ready to import into larapaper
sun-tzu/               Sun Tzu as a Service and its recipe
docs/                  plan and mockups
```

## Run it

With Docker Compose (create the external volumes once with `docker volume create mealplan_data` and `docker volume create meals_caddy_data`):

```bash
docker compose up -d --build
```

Or plain Docker, which is how it runs on the NAS. The app has no published port; the HTTPS front door owns port 4568, and both join larapaper's network so larapaper can reach the app by name:

```bash
docker build -t trmnl-meal-plan:latest .
docker run -d --name trmnl-meal-plan --restart unless-stopped \
  --network larapaper_default \
  -e TZ=Europe/London -e PUBLIC_URL=https://meals.local:4568 \
  -v mealplan_data:/data trmnl-meal-plan:latest

docker run -d --name meals-https --restart unless-stopped \
  --network larapaper_default -p 4568:4568 -p 4569:4569 \
  -v $PWD/deploy/https:/etc/caddy:ro -v $PWD/deploy/https/site:/srv:ro \
  -v meals_caddy_data:/data caddy:2.8.4-alpine
```

Open `https://meals.local:4568`, set the admin password, then add foods, build plans and set the schedule. Data lives in the `mealplan_data` volume (`/data/mealplan.sqlite`).

## HTTPS (home network only)

`deploy/https` runs [Caddy](https://caddyserver.com) as an HTTPS front door:

- `https://meals.local:4568` serves Russell TRMNL Management.
- `https://trmnl.local:4569` serves larapaper. Port 4567 stays plain HTTP because the TRMNL device talks to it directly. Larapaper needs `TRUSTED_PROXIES=172.18.0.0/16` in its environment so it builds `https://` links behind the proxy.

- Certificates come from Caddy's own local certificate authority (`tls internal`). Nothing is requested from the internet. The CA lives in the `meals_caddy_data` volume, so keep that volume or devices will need to trust a new CA.
- Plain `http://` on ports 4568 and 4569 redirects to `https://`.
- Each device trusts the CA once. Open `https://meals.local:4568/trust` (accept the one-time warning), download the certificate and follow the steps for that device. On iPhone you must also switch it on under Settings → General → About → Certificate Trust Settings.
- Edit `deploy/https/Caddyfile` to add names, then `docker restart meals-https`.

## Local names (home Wi-Fi only)

`deploy/local-names` is a tiny container that asks the NAS's own avahi-daemon to announce extra mDNS names, so devices on the home network can use:

- `https://meals.local:4568` for Russell TRMNL Management
- `https://trmnl.local:4569` for larapaper in a browser (`http://trmnl.local:4567` is the device port)

mDNS names only resolve on the local network; nothing is published to the internet. Change `NAMES` or `IP` to suit.

```bash
docker build -t nas-local-names:latest deploy/local-names
docker run -d --name nas-local-names --restart always \
  -e IP=192.168.1.139 -e NAMES="meals trmnl" \
  -v /run/dbus/system_bus_socket:/run/dbus/system_bus_socket nas-local-names:latest
```

To update after pulling changes, rebuild the image, remove the container and run it again. The volume keeps your data.

## Connect larapaper

1. In larapaper go to **Plugins → Import** (recipe ZIP) and upload `dist/meal-plan-recipe.zip`.
2. Open the new **Meal Plan** plugin and paste the display token into the *Display token* field. The polling URL with the token is shown under **Meal Plan › Settings**.
3. The polling URL is `http://trmnl-meal-plan/api/today?token={{ token }}`. That hostname works because both containers share the `larapaper_default` network. If you run it elsewhere, change it to `http://<server>:4568/api/today?token={{ token }}`.
4. Add the plugin to your device's playlist.
5. Do the same with `dist/shopping-list-recipe.zip` and `dist/family-dinners-recipe.zip` (run `plugins/build.sh` to rebuild them). They use the same token; their polling URLs are `/api/shopping` and `/api/dinners`.

Rebuild the ZIP after editing templates:

```bash
cd trmnl && zip -r ../dist/meal-plan-recipe.zip settings.yml *.liquid
```

## Instant screen updates (webhook)

With a plugin set to the **webhook** strategy in larapaper, the admin pushes its data to
`http://larapaper-app-1:8080/api/custom_plugins/<plugin uuid>`. Each plugin has its own webhook URL, set in its own menu (**Meal Plan › Settings**, **Shopping list** and **Family dinners**, under *Instant screen updates*). For the Meal Plan, pushes happen:

- straight after any save in the admin (foods, plans, schedule, settings), if what today's screen shows has changed,
- at each meal's start time and at midnight, so the Now/Next highlight moves on time (a scheduler in the container checks every minute),
- once an hour regardless, in case larapaper lost its data.

Larapaper clears its cached image when the data changes, so the TRMNL shows the update the next time it wakes. How soon that is depends on the device's refresh rate in larapaper (15 minutes by default). The payload is the same calorie-free data as the polling feed.

The shopping list and dinners are pushed on every change in the same way, and the dinners again at midnight so tonight moves on.

Leave the webhook URL empty to go back to polling (switch the plugin back to **polling** in larapaper too).
## Feed

`GET /api/today?token=…` (or `Authorization: Bearer …`) returns:

```json
{
  "title": "Meal Plan", "has_plan": true, "plan_name": "Weekend plan A",
  "note": "You're doing brilliantly.", "date_long": "Saturday 19 December",
  "current": { "label": "Lunch", "time": "12:30", "items": [ { "name": "Ham & cheese sandwich", "portion": "2 slices bread" } ] },
  "next": { "...": "..." },
  "meals": [ { "key": "breakfast", "label": "Breakfast", "time": "08:00", "state": "past", "is_now": false, "is_next": false, "items": [] } ]
}
```

The feed is built field by field from an allow-list in `app/src/display.php`, so new database columns can't leak into it.

## Also in this repo: Sun Tzu as a Service

[`sun-tzu/`](sun-tzu/) is a second, unrelated TRMNL plugin. It shows funny and nonsense quotes from free APIs, credited to "Sun Tzu, *The Art of War*", next to a portrait of Sun Tzu.
See [sun-tzu/README.md](sun-tzu/README.md).
