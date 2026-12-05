#!/usr/bin/env python3
"""Builds the content style "Arbeitsblatt modern" from the ILIAS 10 basic style (vendor/ilias/Style/basic_style/style.zip).

Usage: python3 build_style.py <path to basic style.zip> <output folder> [buch|ilias]
  buch (default): body text in a book serif; ilias: body text in the font of the ILIAS skin.
Every build gets its own title with variant and time, so imported versions can be told apart in ILIAS.
ILIAS imports a style zip only by its export name "<time>__<installation>__sty_<id>.zip" with a top folder of
the same name (ilObjStyleSheetGUI::importStyleObject, ilImport::unzipFile); the script writes it so.
The result is imported in ILIAS: Administration > Layout and Styles > Content Styles > Import.
Only the classes the plugin uses are restyled; everything else stays as in the ILIAS standard style.
"""
import re, sys, zipfile, io, html, os, time

SRC, OUT = sys.argv[1], sys.argv[2]
VARIANT = sys.argv[3] if len(sys.argv) > 3 else 'buch'
assert VARIANT in ('buch', 'ilias'), 'variant must be buch or ilias'
TITLE = 'Arbeitsblatt %s – %s' % ('Buchschrift' if VARIANT == 'buch' else 'ILIAS-Schrift', time.strftime('%d.%m.%Y %H:%M'))
INK, MUTED, LINE = '#1A1A1A', '#4A4A47', '#E8E8E4'
# Headings, tables and labels keep the font of the ILIAS skin (Open Sans); body text is set in a book serif that every
# device has (Iowan Old Style / Charter on Apple, Sitka on Windows, Georgia everywhere), as in a novel.
SERIF = '"Iowan Old Style", "Sitka Text", Charter, "Bitstream Charter", Georgia, Cambria, serif'
BODY_SIZE = '1.1875rem'  # about 19px as in news articles; a serif needs a little more size than Open Sans
if VARIANT == 'ilias':
    SERIF, BODY_SIZE = 'inherit', '1.0625rem'

# The boxes keep everything of the ILIAS standard style (round symbol at the top, the hand of Interaction, padding):
# only frame, corners and background change. OVERRIDES are merged into the standard parameters of a class.
SOFT_BOX = {'border-style': 'none', 'border-width': '0', 'border-radius': '16px'}
OVERRIDES = {
    # links as in news articles: text colour with a thin grey underline
    **{('link', cls, 'a'): {'color': 'inherit', 'text-decoration': 'underline', 'text-decoration-thickness': '1px',
        'text-decoration-color': '#9A9A94', 'text-underline-offset': '4px'} for cls in ('IntLink', 'ExtLink', 'FileLink')},
    # every paragraph format for running text gets the same font and size; without one ILIAS shows its smaller default
    **{('text_block', cls, 'p'): {'font-family': SERIF, 'font-size': BODY_SIZE, 'line-height': '1.75'}
       for cls in ('List', 'Citation', 'Remark', 'Book', 'Verse', 'Numbers', 'Example', 'Additional', 'Mnemonic')},
    # a reading column as on news sites: about 70 characters a line instead of the full screen width
    ('page', 'Page', 'div'): {'max-width': '46rem', 'margin-left': 'auto', 'margin-right': 'auto'},
    ('section', 'Information', 'div'): {**SOFT_BOX, 'background-color': '#EEF4FF'},
    ('section', 'Mnemonic', 'div'): {**SOFT_BOX, 'background-color': '#FFF5D6'},
    # the standard style gives Example no top padding, so its symbol would cover the first line
    ('section', 'Example', 'div'): {**SOFT_BOX, 'background-color': '#F3EEFF', 'padding-top': '35px'},
    ('section', 'Attention', 'div'): {**SOFT_BOX, 'background-color': '#FFEDE7'},
    ('section', 'Excursus', 'div'): {**SOFT_BOX, 'background-color': '#F4F4F1'},
    ('section', 'Confirmation', 'div'): {**SOFT_BOX, 'background-color': '#E7F6EE'},
    ('section', 'Citation', 'div'): {**SOFT_BOX, 'background-color': '#F4F4F1'},
    ('section', 'AdvancedKnowledge', 'div'): {**SOFT_BOX, 'background-color': '#E6F5F7'},
    ('section', 'Remark', 'div'): {**SOFT_BOX, 'background-color': '#F4F4F1'},
    ('section', 'Literature', 'div'): {**SOFT_BOX, 'background-color': '#F4F4F1'},
    # plain boxes without a symbol get a colour too
    ('section', 'Block', 'div'): {**SOFT_BOX, 'background-color': '#FFF8E1', 'padding-top': '14px', 'padding-bottom': '14px',
        'padding-left': '24px', 'padding-right': '24px'},
    ('section', 'Special', 'div'): {**SOFT_BOX, 'background-color': '#FFEFF3'},
    ('section', 'Background', 'div'): {**SOFT_BOX, 'background-color': '#EEF2F7'},
    ('section', 'Link', 'div'): {**SOFT_BOX, 'background-color': '#EAF6F1'},
    # task card: always light blue (ILIAS otherwise highlights it only on mouse-over), light frame with a thicker lower edge, the hand symbol stays
    ('section', 'Interaction', 'div'): {'background-color': '#EDF2F9 !important', 'border-style': 'solid', 'border-width': '2px 2px 5px 2px',
        'border-color': LINE, 'border-radius': '16px'},
    ('section', 'Additional', 'div'): {'background-color': '#FFFFFF', 'border-style': 'dashed', 'border-width': '2px',
        'border-color': '#C9C9C3', 'border-radius': '16px'},
}

STYLES = {}  # (type, class, tag) -> {parameter: value}, replaces the standard parameters of the class
STYLES[('section', 'Interaction:hover', 'div')] = {'background-color': '#EDF2F9 !important'}
# Heading sizes in rem, i.e. measured against the body text (19px) and not against the smaller ILIAS default:
# clearly larger than the text, but semibold and with air above, so they look light.
STYLES[('page_title', 'PageTitle', 'h1')] = {'font-size': '2.375rem', 'font-weight': '600', 'line-height': '1.15',
    'letter-spacing': '-0.015em', 'margin-top': '16px', 'margin-bottom': '24px', 'padding-bottom': '0', 'border-style': 'none',
    'text-align': 'left', 'white-space': 'normal', 'color': INK}
STYLES[('heading1', 'Headline1', 'h1')] = {'font-size': '2rem', 'font-weight': '600', 'line-height': '1.2',
    'letter-spacing': '-0.01em', 'margin-top': '48px', 'margin-bottom': '16px', 'padding-top': '0', 'color': INK}
STYLES[('heading2', 'Headline2', 'h2')] = {'font-size': '1.625rem', 'font-weight': '600', 'line-height': '1.25',
    'letter-spacing': '-0.01em', 'margin-top': '40px', 'margin-bottom': '12px', 'color': INK}
STYLES[('heading3', 'Headline3', 'h3')] = {'font-size': '1.3125rem', 'font-weight': '600', 'line-height': '1.3',
    'margin-top': '28px', 'margin-bottom': '8px', 'color': INK}
STYLES[('text_block', 'Standard', 'p')] = {'font-family': SERIF, 'font-size': BODY_SIZE, 'color': '#222222',
    'margin-top': '14px', 'margin-bottom': '14px', 'line-height': '1.75', 'text-rendering': 'optimizeLegibility',
    'hyphens': 'manual'}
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
x = re.sub(r'(<Sty><Title>).*?(</Title><Description>).*?(</Description>)', r'\g<1>%s\g<2>ILIAS-Standardstil mit ruhigen, abgerundeten Kästen und klaren Überschriften.\g<3>' % TITLE, x, count=1)
x = re.sub(r'<ds:Rec Entity="sty_usage">.*?</ds:Rec>', '', x)

def key(rec):
    f = dict(re.findall(r'<(Tag|Class|Type|MqId)>(.*?)</\1>', rec))
    return (f.get('Type'), f.get('Class'), f.get('Tag')) if f.get('MqId') == '0' else None

recs = re.findall(r'<ds:Rec Entity="sty_parameter">.*?</ds:Rec>', x)
removed = 0
for rec in recs:
    if key(rec) in STYLES:
        x = x.replace(rec, '', 1); removed += 1
for k, pars in OVERRIDES.items():
    merged = {}
    for rec in recs:
        if key(rec) == k:
            f = dict(re.findall(r'<(Parameter|Value)>(.*?)</\1>', rec))
            merged.setdefault(f['Parameter'], html.unescape(f['Value']))
            x = x.replace(rec, '', 1)
    STYLES[k] = {**merged, **pars}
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
zout.close()
print('style', style_id, 'removed', removed, 'parameters, wrote', len(re.findall('sty_parameter', new)), 'to', OUT)
