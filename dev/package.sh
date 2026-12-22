#!/bin/sh
# Builds the release package from the last commit: build/opencallback-<version>.tar.gz, and the
# same file as build/opencallback.tar.gz (the name the "latest release" address uses).
# The package holds one folder, opencallback/, as FreePBX's Module Admin expects. Folders marked
# export-ignore in .gitattributes (dev/, tests/, .github/) are left out.
set -eu
cd "$(dirname "$0")/.."
version=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' module.xml | head -1)
[ -n "$version" ] || { echo "no <version> in module.xml" >&2; exit 1; }
if [ -n "$(git status --porcelain)" ]; then
    echo "note: uncommitted changes are NOT in the package (it is built from the last commit)" >&2
fi
mkdir -p build
out="build/opencallback-$version.tar.gz"
git archive --format=tar.gz --prefix=opencallback/ -o "$out" HEAD
cp "$out" build/opencallback.tar.gz

# The package must have what FreePBX needs and nothing that is only for development.
list=$(tar -tzf "$out")
for need in opencallback/module.xml opencallback/Opencallback.class.php opencallback/LICENSE opencallback/agi-bin/opencallback.agi; do
    printf '%s\n' "$list" | grep -qx "$need" || { echo "the package is missing $need" >&2; exit 1; }
done
if printf '%s\n' "$list" | grep -E '^opencallback/(dev|tests|build|\.github|\.git)(/|$)|\.env' >&2; then
    echo "the package holds files it should not (above)" >&2
    exit 1
fi
echo "$out ($(printf '%s\n' "$list" | grep -vc '/$') files)"
