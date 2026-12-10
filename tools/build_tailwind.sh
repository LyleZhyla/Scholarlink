#!/usr/bin/env bash
# Rebuilds assets/css/tailwind.min.css from all ScholarLink PHP/HTML/JS templates.
# Run this whenever you add brand-new Tailwind classes not already in tailwind.min.css.
set -euo pipefail
cd "$(dirname "$0")/.."
npx -y tailwindcss@3.4.17 -c tailwind.config.js -i assets/css/tailwind.input.css -o assets/css/tailwind.min.css --minify
ls -lh assets/css/tailwind.min.css
