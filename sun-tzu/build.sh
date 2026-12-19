#!/bin/sh
# Builds trmnl/shared.liquid (portrait embedded) and dist/sun-tzu-recipe.zip.
# The portrait PNG is produced by the Docker build; extract it from the image.
set -e
cd "$(dirname "$0")"
mkdir -p dist
docker run --rm --entrypoint cat suntzu-api /app/data/portrait.png > dist/portrait.png
B64=$(base64 -w0 dist/portrait.png)
sed "s|{{PORTRAIT_BASE64}}|$B64|" trmnl/shared.src.liquid > trmnl/shared.liquid
rm -f dist/sun-tzu-recipe.zip
docker run --rm -v "$PWD/trmnl:/src:ro" -v "$PWD/dist:/out" -w /src alpine:3.20 sh -c \
  'apk add -q zip >/dev/null && zip -q -X /out/sun-tzu-recipe.zip settings.yml shared.liquid full.liquid half_horizontal.liquid half_vertical.liquid quadrant.liquid'
echo "built dist/sun-tzu-recipe.zip"
