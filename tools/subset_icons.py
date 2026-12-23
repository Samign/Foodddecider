"""
Builds src/assets/fonts/material-symbols-outlined.woff2: Google's Material Symbols Outlined icon font
cut down to the icons FoodDecider uses (about 50 KB instead of 4 MB).

To add an icon: put its name (from https://fonts.google.com/icons) in src/assets/fonts/icons.txt, then
    npm pack material-symbols && tar xzf material-symbols-*.tgz
    pip install fonttools brotli
    python tools/subset_icons.py package/material-symbols-outlined.woff2 \
        src/assets/fonts/material-symbols-outlined.woff2 src/assets/fonts/icons.txt
"""
import sys
from fontTools.ttLib import TTFont
from fontTools import subset

src, dst, names_file = sys.argv[1:4]
wanted = set(open(names_file).read().split())
f = TTFont(src)
order = set(f.getGlyphOrder())
missing = wanted - order
if missing:
    sys.exit(f"icons not in the font: {sorted(missing)}")

# 1. Keep only the ligatures that make the icons we use ("chef_hat" typed -> the chef hat glyph)
gsub = f['GSUB'].table
for lookup in gsub.LookupList.Lookup:
    for st in lookup.SubTable:
        real = st.ExtSubTable if lookup.LookupType == 7 else st
        if getattr(real, 'LookupType', None) == 4 or hasattr(real, 'ligatures'):
            real.ligatures = {first: [lig for lig in ligs if lig.LigGlyph in wanted]
                              for first, ligs in real.ligatures.items()}
            real.ligatures = {k: v for k, v in real.ligatures.items() if v}

# 2. Subset: the letters, digits and _ that spell the names, the icons and their filled versions
cmap = f.getBestCmap()
spell = {g for cp, g in cmap.items() if chr(cp).isalnum() or chr(cp) in '_ '}
keep = spell | wanted | {g + '.fill' for g in wanted if g + '.fill' in order}
opts = subset.Options()
opts.layout_features = ['*']
opts.glyph_names = True
opts.flavor = 'woff2'
opts.notdef_outline = True
opts.name_IDs = ['*']
opts.drop_tables = []
sub = subset.Subsetter(opts)
sub.populate(glyphs=sorted(keep))
sub.subset(f)
f.flavor = 'woff2'
f.save(dst)

# 3. Check: every wanted name still turns into its icon, and nothing else does
g = TTFont(dst)
ligs = {}
for lookup in g['GSUB'].table.LookupList.Lookup:
    for st in lookup.SubTable:
        real = st.ExtSubTable if lookup.LookupType == 7 else st
        for first, ls in getattr(real, 'ligatures', {}).items():
            for l in ls: ligs[l.LigGlyph] = [first] + l.Component
print("icons kept:", len(ligs), "missing:", sorted(wanted - set(ligs)), "axes:", [a.axisTag for a in g['fvar'].axes])
