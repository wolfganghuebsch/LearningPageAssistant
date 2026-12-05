#!/usr/bin/env python3
"""Builds the content style "Arbeitsblatt modern" from the ILIAS 10 basic style (vendor/ilias/Style/basic_style/style.zip).

Usage: python3 build_style.py <path to basic style.zip> <output folder>
ILIAS imports a style zip only by its export name "<time>__<installation>__sty_<id>.zip" with a top folder of
the same name (ilObjStyleSheetGUI::importStyleObject, ilImport::unzipFile); the script writes it so.
The result is imported in ILIAS: Administration > Layout and Styles > Content Styles > Import.
Only the classes the plugin uses are restyled; everything else stays as in the ILIAS standard style.
"""
import re, sys, zipfile, io, html, os, time

SRC, OUT = sys.argv[1], sys.argv[2]
TITLE = 'Arbeitsblatt modern'
INK, MUTED, LINE = '#1A1A1A', '#4A4A47', '#E8E8E4'
# Headings in the system's display font (Segoe UI on Windows, San Francisco on Apple), body text stays the ILIAS font.
DISPLAY = '"Segoe UI Variable Display", "Segoe UI", system-ui, -apple-system, "Helvetica Neue", Arial, sans-serif'

ICONS = {  # stroke icons (24x24), coloured per box
    'information': '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
    'mnemonic': '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2.1h5c0-.9.4-1.6 1-2.1A6 6 0 0 0 12 3z"/>',
    'example': '<path d="M4 19V5a2 2 0 0 1 2-2h12v18H6a2 2 0 0 1-2-2zM8 7h6"/>',
    'attention': '<path d="M12 3 2 20h20L12 3zM12 10v4M12 17h.01"/>',
    'excursus': '<circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2 5-5 2 2-5 5-2z"/>',
    'confirmation': '<path d="m5 12 5 5 9-10"/>',
    'citation': '<path d="M7 17c-2 0-3-1.5-3-3.5C4 10 6 7 9 6M17 17c-2 0-3-1.5-3-3.5 0-3.5 2-6.5 5-7.5"/>',
    'advknowledge': '<path d="M3 8l9-4 9 4-9 4-9-4zM7 10v5c0 1.5 2.5 3 5 3s5-1.5 5-3v-5"/>',
    'remark': '<path d="M4 5h16v11H9l-5 4V5z"/>',
    'literature': '<path d="M4 4h5v16H4zM10 4h5v16h-5zM16 5l4 1-3 14-4-1z"/>',
}

# box: (label, background, label colour, icon, extra parameters of the box)
BOXES = {
    'Information': ('Information', '#EEF4FF', '#1F4FB8', 'information', {}),
    'Mnemonic': ('Merksatz', '#FFF5D6', '#7A5200', 'mnemonic', {'font-size': '1.1em', 'font-weight': '600'}),
    'Example': ('Beispiel', '#F3EEFF', '#5B2DC2', 'example', {}),
    'Attention': ('Achtung', '#FFEDE7', '#A8321A', 'attention', {}),
    'Excursus': ('Exkurs', '#F4F4F1', '#55554F', 'excursus', {}),
    'Confirmation': ('Das nimmst du mit', '#E7F6EE', '#0E6B4E', 'confirmation', {}),
    'Citation': ('Zitat', '#F4F4F1', '#55554F', 'citation', {'font-style': 'italic'}),
    'AdvancedKnowledge': ('Vertiefung', '#E6F5F7', '#0B6470', 'advknowledge', {}),
    'Remark': ('Hinweis', '#F4F4F1', '#55554F', 'remark', {}),
    'Literature': ('Literatur', '#F4F4F1', '#55554F', 'literature', {}),
}

def label(text, colour, icon):
    return {'content': '"%s"' % text, 'display': 'block', 'position': 'absolute', 'top': '18px', 'left': '24px',
            'right': 'auto', 'width': 'auto', 'height': '20px', 'line-height': '20px', 'padding-left': '26px',
            'font-size': '13px', 'font-weight': '700', 'font-style': 'normal', 'letter-spacing': '0.06em',
            'text-transform': 'uppercase', 'color': colour, 'background-color': 'transparent',
            'background-image': icon, 'background-repeat': 'no-repeat', 'background-position': 'left center',
            'background-size': '18px 18px', 'border-style': 'none', 'border-width': '0', 'border-radius': '0'}

# The paragraphs inside a box keep their own margin (10px), so the box adds less padding at top and bottom.
BOX = {'position': 'relative', 'margin-top': '24px', 'margin-bottom': '24px', 'padding-top': '42px', 'padding-right': '24px',
       'padding-bottom': '10px', 'padding-left': '24px', 'border-style': 'none', 'border-width': '0', 'border-radius': '16px',
       'line-height': '1.6'}

STYLES = {}  # (type, class, tag) -> {parameter: value}
for cls, (text, bg, colour, icon, extra) in BOXES.items():
    STYLES[('section', cls, 'div')] = {**BOX, 'background-color': bg, 'background-image': 'none', **extra}
    STYLES[('section', cls + ':before', 'div')] = label(text, colour, 'lpa_%s.svg' % icon)
STYLES[('section', 'Interaction', 'div')] = {**BOX, 'padding-top': '6px', 'padding-right': '28px', 'padding-bottom': '14px',
    'padding-left': '28px', 'background-color': '#FFFFFF', 'background-image': 'none', 'border-style': 'solid',
    'border-width': '2px 2px 5px 2px', 'border-color': LINE, 'border-radius': '20px'}
STYLES[('section', 'Additional', 'div')] = {**BOX, 'padding-top': '44px', 'padding-right': '28px', 'padding-bottom': '14px',
    'padding-left': '28px', 'background-color': '#FFFFFF', 'background-image': 'none', 'border-style': 'dashed',
    'border-width': '2px', 'border-color': '#D6D6D1', 'border-radius': '20px'}
STYLES[('section', 'Additional:before', 'div')] = {'content': '"Zusatz"', 'display': 'block', 'position': 'absolute',
    'top': '20px', 'left': '28px', 'right': 'auto', 'width': 'auto', 'height': 'auto', 'padding': '4px 12px',
    'font-size': '13px', 'font-weight': '700', 'line-height': '20px', 'color': '#FFFFFF', 'background-color': INK,
    'background-image': 'none', 'border-style': 'none', 'border-width': '0', 'border-radius': '999px'}
# Open Sans of ILIAS looks clumsy in bold headings; Headline1 also stands inside boxes, so it stays moderate.
STYLES[('heading1', 'Headline1', 'h1')] = {'font-family': DISPLAY, 'font-size': '1.75em', 'font-weight': '700', 'line-height': '1.2',
    'letter-spacing': '-0.01em', 'margin-top': '24px', 'margin-bottom': '16px', 'padding-top': '0', 'color': INK}
STYLES[('page_title', 'PageTitle', 'h1')] = {'font-family': DISPLAY, 'font-size': '2.1em', 'font-weight': '700', 'line-height': '1.15',
    'letter-spacing': '-0.015em', 'margin-top': '16px', 'margin-bottom': '16px', 'padding-bottom': '0', 'border-style': 'none',
    'text-align': 'left', 'white-space': 'normal', 'color': INK}
STYLES[('heading2', 'Headline2', 'h2')] = {'font-family': DISPLAY, 'font-size': '1.35em', 'font-weight': '600', 'line-height': '1.25',
    'letter-spacing': '-0.005em', 'margin-top': '40px', 'margin-bottom': '12px', 'color': INK}
STYLES[('heading3', 'Headline3', 'h3')] = {'font-family': DISPLAY, 'font-size': '1.1em', 'font-weight': '600', 'line-height': '1.3',
    'margin-top': '24px', 'margin-bottom': '8px', 'color': INK}
STYLES[('text_block', 'Standard', 'p')] = {'margin-top': '10px', 'margin-bottom': '10px', 'line-height': '1.6'}
STYLES[('text_inline', 'Attention', 'span')] = {'color': '#0E7A5A', 'font-weight': '600'}
STYLES[('table', 'StandardTable', 'table')] = {'border-collapse': 'separate', 'border-spacing': '0', 'margin-top': '16px',
    'margin-bottom': '16px', 'background-color': '#FFFFFF', 'border-style': 'solid', 'border-width': '2px',
    'border-color': LINE, 'border-radius': '16px', 'overflow': 'hidden'}
STYLES[('table_cell', 'StandardHeader', 'td')] = {'background-color': '#F7F7F5', 'color': INK, 'font-weight': '700',
    'padding-top': '4px', 'padding-right': '8px', 'padding-bottom': '4px', 'padding-left': '8px', 'border-style': 'none none solid none',
    'border-width': '0 0 2px 0', 'border-color': LINE, 'text-align': 'left'}
for cell in ('StandardCell1', 'StandardCell2'):
    STYLES[('table_cell', cell, 'td')] = {'background-color': '#FFFFFF', 'font-weight': 'normal', 'padding-top': '4px',
        'padding-right': '8px', 'padding-bottom': '4px', 'padding-left': '8px', 'border-style': 'none none solid none',
        'border-width': '0 0 1px 0', 'border-color': '#EFEFEC'}
STYLES[('text_block', 'TableContent', 'p')] = {'line-height': '1.5', 'padding-top': '10px', 'padding-right': '10px',
    'padding-bottom': '10px', 'padding-left': '10px', 'margin-top': '0px', 'margin-bottom': '0px', 'margin-right': '0px',
    'margin-left': '0px'}

# parameters the ILIAS style editor offers as fields; everything else is stored as custom CSS
STANDARD = set('''font-size font-family font-style font-weight font-variant word-spacing letter-spacing text-decoration
text-transform color text-indent line-height vertical-align text-align white-space margin margin-top margin-right
margin-bottom margin-left padding padding-top padding-right padding-bottom padding-left border-width border-top-width
border-right-width border-bottom-width border-left-width border-color border-style background-color background-image
background-repeat background-position display position top bottom left right width height min-height min-width
max-width max-height overflow float clear list-style-type cursor border-collapse caption-side z-index opacity'''.split())

zin = zipfile.ZipFile(SRC)
names = zin.namelist()
xml_name = next(n for n in names if n.endswith('/export.xml'))
x = zin.read(xml_name).decode('utf-8')
style_id = re.search(r'<Sty><Title>.*?</Title><Description>.*?</Description><Id>(\d+)</Id>', x).group(1)
container = re.search(r'<StyleContainer>(.*?)</StyleContainer>', x).group(1)
x = re.sub(r'(<Sty><Title>).*?(</Title><Description>).*?(</Description>)', r'\g<1>%s\g<2>Ruhige Karten, viel Weißraum, klare Kästen für Arbeitsblätter.\g<3>' % TITLE, x, count=1)
x = re.sub(r'<ds:Rec Entity="sty_usage">.*?</ds:Rec>', '', x)

def key(rec):
    f = dict(re.findall(r'<(Tag|Class|Type|MqId)>(.*?)</\1>', rec))
    return (f.get('Type'), f.get('Class'), f.get('Tag')) if f.get('MqId') == '0' else None

recs = re.findall(r'<ds:Rec Entity="sty_parameter">.*?</ds:Rec>', x)
removed = 0
for rec in recs:
    if key(rec) in STYLES:
        x = x.replace(rec, '', 1); removed += 1
new = ''
for (typ, cls, tag), pars in STYLES.items():
    for par, val in pars.items():
        new += ('<ds:Rec Entity="sty_parameter"><StyParameter><StyleId>%s</StyleId><Tag>%s</Tag><Class>%s</Class>'
                '<Parameter>%s</Parameter><Value>%s</Value><Type>%s</Type><MqId>0</MqId><Custom>%d</Custom>'
                '</StyParameter></ds:Rec>') % (style_id, tag, cls, par, html.escape(val), typ, par not in STANDARD)
# characteristics: every class gets a record (Literature may be missing in older bases)
for (typ, cls, tag) in STYLES:
    if ':' not in cls and '<Type>%s</Type><Characteristic>%s</Characteristic>' % (typ, cls) not in x:
        new += ('<ds:Rec Entity="sty_char"><StyChar><StyleId>%s</StyleId><Type>%s</Type><Characteristic>%s</Characteristic>'
                '<Hide>0</Hide><OrderNr>0</OrderNr><Outdated>0</Outdated></StyChar></ds:Rec>') % (style_id, typ, cls)
first = x.index('<ds:Rec Entity="sty_parameter">')
x = x[:first] + new + x[first:]

base = '%d__0__sty_%s' % (int(time.time()), style_id)
OUT = os.path.join(OUT, base + '.zip')
top = names[0].split('/', 1)[0]
rename = lambda n: base + n[len(top):] if n.split('/', 1)[0] == top else n
zout = zipfile.ZipFile(OUT, 'w', zipfile.ZIP_DEFLATED)
for n in names:
    data = zin.read(n)
    if n == xml_name:
        data = x.encode('utf-8')
    elif n.endswith('manifest.xml'):
        data = re.sub(rb'Title="[^"]*"', ('Title="%s"' % TITLE).encode(), data)
    info = zin.getinfo(n); info.filename = rename(n)
    zout.writestr(info, data)
dsdir = next(n for n in names if n.endswith('/' + container.rsplit('/', 1)[-1] + '/'))
colours = {icon: colour for (_, _, colour, icon, _) in BOXES.values()}
for icon, paths in ICONS.items():
    svg = ('<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="%s" '
           'stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">%s</svg>') % (colours[icon], paths)
    zout.writestr(rename(dsdir) + 'lpa_%s.svg' % icon, svg)
zout.close()
print('style', style_id, 'removed', removed, 'parameters, wrote', len(re.findall('sty_parameter', new)), 'to', OUT)
