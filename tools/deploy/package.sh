#!/usr/bin/env bash
# Fail-closed runtime package. Do not deploy or delete poll storage.
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
target="${1:?Usage: bash tools/deploy/package.sh NEW_DIRECTORY}"
[[ ! -e "$target" ]] || { echo 'Target already exists.' >&2; exit 1; }

files=(
  public/.htaccess
  public/index.php
  public/robots.txt
  public/router.php
  public/sitemap.xml
  public/assets/app.js
  public/assets/apple-touch-icon.png
  public/assets/favicon-32.png
  public/assets/favicon.svg
  public/assets/icon-192.png
  public/assets/icon-512.png
  public/assets/logo.svg
  public/assets/poll.js
  public/assets/rank.js
  public/assets/share.png
  public/assets/styles.css
  public/assets/toolbox-easytimer.ico
  public/assets/toolbox-planning-poker.png
  src/database.php
  src/info.php
  src/store.php
)

# Every runtime file must be explicitly added to the approved inventory.
while IFS= read -r -d '' source; do
  relative="${source#"$root"/}"
  found=false
  for allowed in "${files[@]}"; do
    if [[ "$relative" == "$allowed" ]]; then found=true; break; fi
  done
  if [[ "$found" != true ]]; then
    echo "Unreviewed runtime file or symlink: $relative" >&2
    exit 1
  fi
done < <(find "$root/public" "$root/src" \( -type f -o -type l \) -print0)

for file in "${files[@]}"; do
  [[ -f "$root/$file" && ! -L "$root/$file" ]] || {
    echo "Missing or unsafe runtime file: $file" >&2; exit 1;
  }
done

mkdir -p "$target"
for file in "${files[@]}"; do
  mkdir -p "$target/$(dirname "$file")"
  cp -- "$root/$file" "$target/$file"
done
[[ "$(find "$target" -type f | wc -l | tr -d '[:space:]')" == "${#files[@]}" ]] || {
  echo 'Incorrect release inventory.' >&2; exit 1;
}
echo "Packaged ${#files[@]} runtime files. No var/, docs, tests or credentials."
