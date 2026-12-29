#!/bin/bash
# Baut das .txz-Paket und traegt Version und SHA256 in die .plg ein
#
# Aufruf:  ./build.sh [version]
# Ohne Argument wird das aktuelle Datum als Version genutzt.

set -euo pipefail

NAME="unraid-power-monitor"
VERSION="${1:-$(date +%Y.%m.%d)}"
ROOT="$(cd "$(dirname "$0")" && pwd)"
SRC="$ROOT/source"
OUT="$ROOT/packages"
PLG="$ROOT/$NAME.plg"
# Slackware erwartet name-version-arch-build, sonst findet removepkg das Paket nicht wieder
PKG="$NAME-$VERSION-noarch-1.txz"

if [[ ! "$VERSION" =~ ^[0-9]{4}\.[0-9]{2}\.[0-9]{2}[a-z]?$ ]]; then
    echo "Ungueltige Version '$VERSION', erwartet wird JJJJ.MM.TT, bei mehreren am Tag mit Buchstabe (2026.08.15a)"
    exit 1
fi

echo "Pruefe Syntax ..."
find "$SRC" -type f | while read -r file; do
    php -l "$file" >/dev/null || { echo "Syntaxfehler in $file"; exit 1; }
done
python3 -c 'import ast, sys; ast.parse(open(sys.argv[1], encoding="utf-8").read())' "$ROOT/collector/fritzpower.py"

echo "Baue $PKG ..."
find "$SRC" -type d -exec chmod 755 {} +
find "$SRC" -type f -exec chmod 644 {} +

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# Alles gehoert root:root. Ohne diese Angabe landet der Besitzer des Repos im Paket, und das
# Entpacken als root ueberschreibt damit auch den Besitzer von /, /usr und /usr/local.
# Sortierung und feste Zeit sorgen dafuer, dass gleicher Inhalt die gleiche Pruefsumme ergibt.
(cd "$SRC" && find . | LC_ALL=C sort | sed '2,$s|^\./||') |
    tar -C "$SRC" --no-recursion -T - --owner=0 --group=0 --numeric-owner \
        --mtime="${VERSION:0:4}-${VERSION:5:2}-${VERSION:8:2} 00:00Z" -cJf "$TMP/$PKG"
SHA256="$(sha256sum "$TMP/$PKG" | cut -d' ' -f1)"

mkdir -p "$OUT"
rm -f "$OUT/$NAME-"*.txz
mv "$TMP/$PKG" "$OUT/"

set_entity() {
    sed -i "s|\(<!ENTITY $1 *\"\)[^\"]*|\1$2|" "$PLG"
    grep -q "<!ENTITY $1 *\"$2\"" "$PLG" || { echo "ENTITY $1 fehlt in $PLG"; exit 1; }
}
set_entity version "$VERSION"
set_entity sha256 "$SHA256"
sed -i "s|badge/version-[^-]*-blue|badge/version-$VERSION-blue|" "$ROOT/README.md"

grep -q "^###$VERSION\$" "$PLG" || echo "ACHTUNG: In <CHANGES> der .plg fehlt ein Eintrag fuer $VERSION"

echo ""
echo "Fertig."
echo "  Paket:   $OUT/$PKG ($(du -h "$OUT/$PKG" | cut -f1))"
echo "  Version: $VERSION"
echo "  SHA256:  $SHA256"
echo ""
echo "Naechste Schritte:"
echo "  git add -A && git commit -m \"Release $VERSION\" && git push"
echo "  Danach in Unraid unter Plugins nach Updates suchen."
