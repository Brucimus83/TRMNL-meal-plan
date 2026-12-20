#!/bin/sh
# Builds dist/shopping-list-recipe.zip and dist/family-dinners-recipe.zip for larapaper.
set -e
cd "$(dirname "$0")/.."
mkdir -p dist
for p in shopping-list family-dinners; do
  rm -f "dist/$p-recipe.zip"
  docker run --rm -v "$PWD/plugins/$p:/src:ro" -v "$PWD/dist:/out" -w /src alpine:3.20 sh -c \
    "apk add -q zip >/dev/null && zip -q -X /out/$p-recipe.zip settings.yml shared.liquid full.liquid half_horizontal.liquid half_vertical.liquid quadrant.liquid"
  echo "built dist/$p-recipe.zip"
done
