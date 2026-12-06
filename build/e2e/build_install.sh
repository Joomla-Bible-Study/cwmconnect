#!/bin/zsh
# Build the package and install it on the given test sites, as an update in place.
# Usage: build/e2e/build_install.sh <site-id>...
set -e
cd "${0:A:h}/../.."

prop() { grep -E "^builder\.$1\.$2[[:space:]]*=" build.properties | head -1 | cut -d= -f2- | sed 's/^[[:space:]]*//;s/[[:space:]]*$//'; }

for s in "$@"; do
  [[ $(prop $s role) == test ]] || { echo "$s is not a test site (builder.$s.role=test); refusing to install."; exit 1; }
done

zip=$(composer build 2>&1 | sed -n 's/^Package assembled: //p')
[[ -f $zip ]] || { echo "composer build made no package"; exit 1; }
echo "built ${zip:t}"

for s in "$@"; do
  dir=$(prop $s path)
  cp "$zip" "$dir/tmp/"
  (
    cd "$dir"
    ddev mutagen sync >/dev/null 2>&1 || true
    echo "$s: $(ddev exec php cli/joomla.php extension:install --path=tmp/${zip:t} 2>&1 | grep -E 'OK|ERROR' | head -1 | tr -s ' ')"
    rm -f "tmp/${zip:t}"
    ddev mutagen sync >/dev/null 2>&1 || true
  )
done
