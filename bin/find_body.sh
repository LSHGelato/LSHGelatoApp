#!/usr/bin/env bash
# find-body.sh
set -Eeuo pipefail

ROOT="${1:-.}"

echo "🔎 Searching for <body> tags under: $ROOT"
echo "────────────────────────────────────────────"

# Find HTML-ish files, skip vendor-ish dirs, show 2 lines of context
find "$ROOT" \
  -type d \( -name .git -o -name vendor -o -name node_modules -o -name storage -o -name cache \) -prune -o \
  -type f \( -name '*.php' -o -name '*.phtml' -o -name '*.html' -o -name '*.htm' -o -name '*.twig' -o -name '*.blade.php' \) -print0 \
| xargs -0 grep -nHi -C2 '<body[[:space:]>]' || true

echo
echo "📄 Summary (files containing <body>):"
echo "─────────────────────────────────────"
find "$ROOT" \
  -type d \( -name .git -o -name vendor -o -name node_modules -o -name storage -o -name cache \) -prune -o \
  -type f \( -name '*.php' -o -name '*.phtml' -o -name '*.html' -o -name '*.htm' -o -name '*.twig' -o -name '*.blade.php' \) -print0 \
| xargs -0 grep -nHi '<body[[:space:]>]' \
| cut -d: -f1 | sort -u

echo
echo "🧭 Also checking for layout helpers (render() definitions/calls):"
echo "────────────────────────────────────────────────────────────────"
# Likely spots for the app layout/templating
find "$ROOT" \
  -type d \( -name .git -o -name vendor -o -name node_modules -o -name storage -o -name cache \) -prune -o \
  -type f -name '*.php' -print0 \
| xargs -0 grep -nHi -E 'function[[:space:]]+render\s*\(|[^[:alnum:]_]render\s*\(' || true

echo
echo "Tip: The SVG sprite belongs in the shared layout file that emits <body>."
