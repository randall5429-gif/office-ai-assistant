"""
Rebuilds a PDF as a Word document that looks the same (D-037), so forms that only come as
PDF can be filled like Word forms. Needs Python 3 and PyMuPDF (pip install pymupdf).

    pdf-to-word.py build   IN.pdf OUT.docx [--remove E1,E2] [--adjust adjust.json]
        Writes OUT.docx and prints a JSON report: pages, tables, and the elements that can
        be left out (boxes and pictures, grouped when they repeat on several pages).
    pdf-to-word.py elements IN.pdf
        Only the elements that can be left out (quick, nothing is written).
    pdf-to-word.py compare IN.pdf REBUILT.pdf SIDE_BY_SIDE.pdf
        Compares the rebuilt PDF (Word's rendering of OUT.docx) with the original, page by
        page: a similarity score and text position offsets per font size (fed back to build
        as --adjust), and writes a PDF with each original page beside its rebuilt page.

How a page is rebuilt (every page is its own section, with the page's size):
  - tables (found from their ruling lines) become real Word tables, floating at their exact
    place, with exact column widths and row heights, merged cells, borders and shading;
  - other text becomes paragraphs in frames at their exact place, run by run with font,
    size, bold, italic and colour, so it stays text that can be edited and filled;
  - other boxes and lines become Word shapes; pictures, curves and anything else become
    pictures cut from the page with its text removed.
Nothing is read from or sent anywhere else.
"""

import io
import json
import math
import re
import sys
import zipfile
from xml.sax.saxutils import escape

import pymupdf

TWIP = 20          # twentieths of a point
EMU = 12700        # English metric units per point
RASTER_DPI = 200

# ----------------------------------------------------------------------------- helpers


def rgb_hex(color):
    """(r, g, b) floats, an int or None -> 'RRGGBB'."""
    if color is None:
        return None
    if isinstance(color, int):
        return '%06X' % color
    r, g, b = (list(color) + [0, 0, 0])[:3]
    return '%02X%02X%02X' % (round(r * 255), round(g * 255), round(b * 255))


def is_white(hexcolor):
    return hexcolor is not None and all(int(hexcolor[i:i + 2], 16) >= 250 for i in (0, 2, 4))


def font_family(name):
    """'ABCDEF+Arial-BoldMT' -> 'Arial'; 'MicrosoftSansSerif' -> 'Microsoft Sans Serif'."""
    name = re.sub(r'^[A-Z]{6}\+', '', name or '')
    name = re.split(r'[-,]', name)[0]
    name = re.sub(r'(PSMT|PS|MT)$', '', name)
    known = {'TimesNewRoman': 'Times New Roman', 'CourierNew': 'Courier New', 'MicrosoftSansSerif': 'Microsoft Sans Serif',
             'SegoeUI': 'Segoe UI', 'ArialNarrow': 'Arial Narrow', 'BookAntiqua': 'Book Antiqua', 'CenturyGothic': 'Century Gothic',
             'TrebuchetMS': 'Trebuchet MS', 'ComicSansMS': 'Comic Sans MS', 'Helvetica': 'Arial', 'Times': 'Times New Roman',
             'Courier': 'Courier New'}
    if name in known:
        return known[name]
    return re.sub(r'(?<=[a-z])(?=[A-Z])', ' ', name) or 'Arial'


def span_style(span):
    name = span.get('font', '')
    flags = span.get('flags', 0)
    bold = bool(flags & 16) or bool(re.search(r'bold|black|heavy|semibold', name, re.I))
    italic = bool(flags & 2) or bool(re.search(r'italic|oblique', name, re.I))
    return {'font': font_family(name), 'size': round(span['size'] * 2) / 2, 'bold': bold, 'italic': italic,
            'color': rgb_hex(span.get('color', 0)) or '000000'}


def overlap(a0, a1, b0, b1):
    return max(0.0, min(a1, b1) - max(a0, b0))


def inside(r, box, pad=1.0):
    return r[0] >= box[0] - pad and r[1] >= box[1] - pad and r[2] <= box[2] + pad and r[3] <= box[3] + pad


def center_in(r, box):
    cx, cy = (r[0] + r[2]) / 2, (r[1] + r[3]) / 2
    return box[0] <= cx <= box[2] and box[1] <= cy <= box[3]


def position_words(r, page):
    w, h = page.rect.width, page.rect.height
    cx, cy = (r[0] + r[2]) / 2 / w, (r[1] + r[3]) / 2 / h
    v = 'top' if cy < 0.33 else ('bottom' if cy > 0.67 else 'middle')
    hz = 'left' if cx < 0.33 else ('right' if cx > 0.67 else 'centre')
    return f'{v} {hz}'


# ----------------------------------------------------------------------------- reading a page


def segments(drawings):
    """Ruling lines: (x0, y0, x1, y1, width, colour) for lines, thin filled boxes and box edges."""
    out = []
    for d in drawings:
        stroke = rgb_hex(d.get('color'))
        fill = rgb_hex(d.get('fill'))
        width = d.get('width') or 0.75
        for item in d['items']:
            if item[0] == 'l':
                p, q = item[1], item[2]
                out.append((min(p.x, q.x), min(p.y, q.y), max(p.x, q.x), max(p.y, q.y), width, stroke or '000000'))
            elif item[0] == 're':
                r = item[1]
                if d['type'] in ('f', 'fs') and fill and not is_white(fill) and (r.height <= 2.0 or r.width <= 2.0):
                    out.append((r.x0, r.y0, r.x1, r.y1, max(min(r.height, r.width), 0.25), fill))
                if d['type'] in ('s', 'fs') and stroke:
                    out += [(r.x0, r.y0, r.x1, r.y0, width, stroke), (r.x0, r.y1, r.x1, r.y1, width, stroke),
                            (r.x0, r.y0, r.x0, r.y1, width, stroke), (r.x1, r.y0, r.x1, r.y1, width, stroke)]
    return out


def edge_border(segs, x0, y0, x1, y1):
    """A border along the edge (horizontal when y0 == y1) if ruling lines cover most of it."""
    horizontal = abs(y1 - y0) < 0.01
    length = (x1 - x0) if horizontal else (y1 - y0)
    if length <= 0:
        return None
    covered, best = 0.0, None
    for s in segs:
        sh = (s[3] - s[1]) <= (s[2] - s[0])
        if horizontal and sh and abs((s[1] + s[3]) / 2 - y0) <= max(1.6, s[4]):
            c = overlap(s[0], s[2], x0, x1)
        elif not horizontal and not sh and abs((s[0] + s[2]) / 2 - x0) <= max(1.6, s[4]):
            c = overlap(s[1], s[3], y0, y1)
        else:
            continue
        if c > 0:
            covered += c
            best = s if best is None or s[4] > best[4] else best
    return best if covered >= 0.7 * length else None


def cluster(values, tol=1.2):
    out = []
    for v in sorted(values):
        if out and abs(v - out[-1][-1]) <= tol:
            out[-1].append(v)
        else:
            out.append([v])
    return [sum(c) / len(c) for c in out]


def nearest(values, v):
    return min(range(len(values)), key=lambda i: abs(values[i] - v))


def read_tables(page, drawings):
    tables = []
    # Only ruling lines mark cells: lines, outlines and thin filled bars (Word prints borders
    # so). Shaded areas are left out, or each shaded line of text would become a row.
    page_area = page.rect.width * page.rect.height

    def ruling(d):
        if d['rect'].width * d['rect'].height >= 0.8 * page_area:
            return False  # a frame around the whole page is not a table
        if d['type'] in ('s', 'fs'):
            return True
        return all(i[0] == 'l' or (i[0] == 're' and (i[1].width <= 2.0 or i[1].height <= 2.0)) for i in d['items'])
    try:
        found = page.find_tables(strategy='lines', paths=[d for d in drawings if ruling(d)]).tables
    except Exception:
        found = []
    # A table that holds other tables found on the page is a frame around them: keep the inner ones.
    boxes = [tuple(t.bbox) for t in found]
    found = [t for t in found if not any(o != tuple(t.bbox) and inside(o, tuple(t.bbox), 1.0) for o in boxes)
             and (t.bbox[2] - t.bbox[0]) * (t.bbox[3] - t.bbox[1]) < 0.9 * page_area]
    segs = segments(drawings)
    fills = [(d['rect'], rgb_hex(d.get('fill'))) for d in drawings if d['type'] in ('f', 'fs') and d.get('fill') is not None]
    for t in found:
        cells = [c for c in t.cells if c]
        if len(cells) < 2:
            continue
        xs = cluster([c[0] for c in cells] + [c[2] for c in cells])
        ys = cluster([c[1] for c in cells] + [c[3] for c in cells])
        if len(xs) < 2 or len(ys) < 2:
            continue
        grid = {}
        for c in cells:
            c0, c1 = nearest(xs, c[0]), nearest(xs, c[2])
            r0, r1 = nearest(ys, c[1]), nearest(ys, c[3])
            if c1 <= c0 or r1 <= r0:
                continue
            box = (xs[c0], ys[r0], xs[c1], ys[r1])
            area = (box[2] - box[0]) * (box[3] - box[1])
            shade = None
            for r, f in fills:
                if f and not is_white(f) and r.width > 2 and r.height > 2:
                    if overlap(r.x0, r.x1, box[0], box[2]) * overlap(r.y0, r.y1, box[1], box[3]) >= 0.6 * area:
                        shade = f
            borders = {
                'top': edge_border(segs, box[0], box[1], box[2], box[1]),
                'bottom': edge_border(segs, box[0], box[3], box[2], box[3]),
                'left': edge_border(segs, box[0], box[1], box[0], box[3]),
                'right': edge_border(segs, box[2], box[1], box[2], box[3]),
            }
            grid[(r0, c0)] = {'r0': r0, 'r1': r1, 'c0': c0, 'c1': c1, 'box': box, 'shade': shade, 'borders': borders, 'lines': []}
        if grid:
            tables.append({'xs': xs, 'ys': ys, 'cells': grid, 'bbox': (xs[0], ys[0], xs[-1], ys[-1])})
    return tables


def text_lines(page):
    """Lines of text, each split into pieces where there is a wide gap, with their runs."""
    pieces = []
    for block in page.get_text('dict', flags=pymupdf.TEXT_PRESERVE_WHITESPACE)['blocks']:
        if block['type'] != 0:
            continue
        for line in block['lines']:
            if abs(line.get('dir', (1, 0))[1]) > 0.01:
                continue  # rotated text: left to the picture fallback
            current = None
            for span in line['spans']:
                text = span['text']
                if not text:
                    continue
                bbox = span['bbox']
                gap_limit = max(2.5, span['size'] * 0.9)
                if current is not None and (bbox[0] - current['bbox'][2]) > gap_limit and text.strip():
                    pieces.append(current)
                    current = None
                if not text.strip():
                    if current is not None:
                        current['runs'].append({'text': text, **span_style(span)})
                    continue
                if current is None:
                    current = {'bbox': list(bbox), 'runs': [], 'baseline': span['origin'][1]}
                current['runs'].append({'text': text, **span_style(span)})
                current['bbox'][0] = min(current['bbox'][0], bbox[0])
                current['bbox'][1] = min(current['bbox'][1], bbox[1])
                current['bbox'][2] = max(current['bbox'][2], bbox[2])
                current['bbox'][3] = max(current['bbox'][3], bbox[3])
            if current is not None:
                pieces.append(current)
    for p in pieces:  # trailing spaces carry no meaning on a page
        while p['runs'] and not p['runs'][-1]['text'].strip():
            p['runs'].pop()
        if p['runs']:
            p['runs'][-1]['text'] = p['runs'][-1]['text'].rstrip()
    return [p for p in pieces if p['runs']]


def read_page(page):
    drawings = page.get_drawings()
    tables = read_tables(page, drawings)
    pieces = text_lines(page)
    for p in pieces:
        for t in tables:
            for cell in t['cells'].values():
                if center_in(p['bbox'], cell['box']):
                    cell['lines'].append(p)
                    p['in_table'] = True
                    break
            if p.get('in_table'):
                break
    loose = []
    for d in drawings:
        r = d['rect']
        if any(inside((r.x0, r.y0, r.x1, r.y1), t['bbox'], 2.5) for t in tables):
            continue
        kinds = {i[0] for i in d['items']}
        loose.append({'rect': (r.x0, r.y0, r.x1, r.y1), 'type': d['type'], 'fill': rgb_hex(d.get('fill')),
                      'stroke': rgb_hex(d.get('color')), 'width': d.get('width') or 0.75,
                      'curved': bool(kinds - {'l', 're'}) or (kinds == {'l'} and len(d['items']) > 1 and not all(
                          abs(i[1].x - i[2].x) < 0.01 or abs(i[1].y - i[2].y) < 0.01 for i in d['items']))})
    images = []
    for block in page.get_text('dict')['blocks']:
        if block['type'] == 1:
            images.append(tuple(block['bbox']))
    return {'tables': tables, 'pieces': [p for p in pieces if not p.get('in_table')], 'drawings': loose, 'images': images}


def boxes_to_tables(info, drop):
    """Outlined boxes (a place to write on a form) become table cells, split by the lines
    drawn inside them, so they can be filled; their text goes into the cells."""
    loose = info['drawings']
    boxes = [d for d in loose if d['type'] in ('s', 'fs') and not d['curved'] and d['stroke']
             and (d['rect'][2] - d['rect'][0]) > 8 and (d['rect'][3] - d['rect'][1]) > 6
             and not any(inside(d['rect'], x, 1.5) for x in drop)]
    used = set()
    for box in boxes:
        b = box['rect']
        inner = [d for d in loose if d is not box and not d['curved'] and inside(d['rect'], b, 1.0)
                 and ((d['rect'][2] - d['rect'][0]) <= 2.0 or (d['rect'][3] - d['rect'][1]) <= 2.0)]
        xs = cluster([b[0], b[2]] + [(d['rect'][0] + d['rect'][2]) / 2 for d in inner
                                     if (d['rect'][2] - d['rect'][0]) <= 2.0 and (d['rect'][3] - d['rect'][1]) >= 0.6 * (b[3] - b[1])])
        ys = cluster([b[1], b[3]] + [(d['rect'][1] + d['rect'][3]) / 2 for d in inner
                                     if (d['rect'][3] - d['rect'][1]) <= 2.0 and (d['rect'][2] - d['rect'][0]) >= 0.6 * (b[2] - b[0])])
        w, c = box['width'], box['stroke']
        segs = [(b[0], b[1], b[2], b[1], w, c), (b[0], b[3], b[2], b[3], w, c), (b[0], b[1], b[0], b[3], w, c), (b[2], b[1], b[2], b[3], w, c)]
        for d in inner:
            r = d['rect']
            color = d['stroke'] or d['fill'] or '000000'
            segs.append((r[0], r[1], r[2], r[3], max(d['width'] if d['type'] == 's' else min(r[2] - r[0], r[3] - r[1]), 0.25), color))
        cells = {}
        for ri in range(len(ys) - 1):
            for ci in range(len(xs) - 1):
                cb = (xs[ci], ys[ri], xs[ci + 1], ys[ri + 1])
                cells[(ri, ci)] = {'r0': ri, 'r1': ri + 1, 'c0': ci, 'c1': ci + 1, 'box': cb,
                                   'shade': box['fill'] if box['type'] == 'fs' and box['fill'] and not is_white(box['fill']) else None,
                                   'borders': {'top': edge_border(segs, cb[0], cb[1], cb[2], cb[1]), 'bottom': edge_border(segs, cb[0], cb[3], cb[2], cb[3]),
                                               'left': edge_border(segs, cb[0], cb[1], cb[0], cb[3]), 'right': edge_border(segs, cb[2], cb[1], cb[2], cb[3])},
                                   'lines': []}
        for piece in info['pieces']:
            if piece.get('in_table'):
                continue
            for cell in cells.values():
                if center_in(piece['bbox'], cell['box']):
                    cell['lines'].append(piece)
                    piece['in_table'] = True
                    break
        info['tables'].append({'xs': xs, 'ys': ys, 'cells': cells, 'bbox': b})
        used.add(id(box))
        used.update(id(d) for d in inner)
    info['drawings'] = [d for d in loose if id(d) not in used]
    info['pieces'] = [p for p in info['pieces'] if not p.get('in_table')]


def removable(doc, pages):
    """Boxes and pictures someone may ask to leave out, grouped by colour and text across pages."""
    groups = {}
    for pno, (page, info) in enumerate(zip(doc, pages)):
        for d in info['drawings']:
            r = d['rect']
            area = (r[2] - r[0]) * (r[3] - r[1])
            if area < 150 or d['curved'] or (d['fill'] and is_white(d['fill']) and d['type'] == 'f'):
                continue
            text = ' '.join(''.join(run['text'] for run in p['runs']).strip() for p in info['pieces'] if inside(p['bbox'], r, 1.5)).strip()
            key = ('box', d['fill'], d['stroke'], text)
            groups.setdefault(key, []).append((pno, r, page))
        for r in info['images']:
            groups.setdefault(('picture', None, None, ''), []).append((pno, r, page))
    out = []
    for i, (key, hits) in enumerate(sorted(groups.items(), key=lambda kv: (kv[1][0][0], kv[1][0][1][1]))):
        kind, fill, stroke, text = key
        out.append({'id': f'E{i + 1}', 'kind': kind, 'pages': sorted({h[0] + 1 for h in hits}),
                    'where': position_words(hits[0][1], hits[0][2]), 'fill': fill, 'border': stroke, 'text': text[:120],
                    'rects': [(h[0], h[1]) for h in hits]})
    return out


# ----------------------------------------------------------------------------- writing Word XML

NS = ('xmlns:wpc="http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas" '
      'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
      'xmlns:o="urn:schemas-microsoft-com:office:office" '
      'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
      'xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math" '
      'xmlns:v="urn:schemas-microsoft-com:vml" '
      'xmlns:wp14="http://schemas.microsoft.com/office/word/2010/wordprocessingDrawing" '
      'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" '
      'xmlns:w10="urn:schemas-microsoft-com:office:word" '
      'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
      'xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" '
      'xmlns:wpg="http://schemas.microsoft.com/office/word/2010/wordprocessingGroup" '
      'xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape" '
      'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
      'xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" '
      'mc:Ignorable="w14 wp14"')


def tw(points):
    return str(int(round(points * TWIP)))


def emu(points):
    return str(int(round(points * EMU)))


def run_xml(run):
    props = (f'<w:rFonts w:ascii="{escape(run["font"])}" w:hAnsi="{escape(run["font"])}" w:cs="{escape(run["font"])}"/>'
             + ('<w:b/><w:bCs/>' if run['bold'] else '') + ('<w:i/><w:iCs/>' if run['italic'] else '')
             + (f'<w:color w:val="{run["color"]}"/>' if run['color'] != '000000' else '')
             + f'<w:sz w:val="{int(run["size"] * 2)}"/><w:szCs w:val="{int(run["size"] * 2)}"/>')
    return f'<w:r><w:rPr>{props}</w:rPr><w:t xml:space="preserve">{escape(run["text"])}</w:t></w:r>'


def line_height(piece):
    return max(piece['bbox'][3] - piece['bbox'][1], 4.0)


def frame_paragraph(piece, adjust):
    size = piece['runs'][0]['size']
    dx, dy = adjust.get(str(size), (0.0, 0.0))
    x = max(piece['bbox'][0] - dx, 0)
    y = max(piece['bbox'][1] - dy, 0)
    return ('<w:p><w:pPr>'
            f'<w:framePr w:wrap="around" w:hAnchor="page" w:vAnchor="page" w:x="{tw(x)}" w:y="{tw(y)}"/>'
            f'<w:spacing w:before="0" w:after="0" w:line="{tw(line_height(piece))}" w:lineRule="exact"/>'
            '<w:ind w:left="0" w:right="0"/></w:pPr>' + ''.join(run_xml(r) for r in piece['runs']) + '</w:p>')


def border_xml(side, seg):
    if not seg:
        return f'<w:{side} w:val="nil"/>'
    sz = max(2, min(96, int(round(seg[4] * 8))))
    return f'<w:{side} w:val="single" w:sz="{sz}" w:space="0" w:color="{seg[5]}"/>'


def cell_paragraphs(cell, adjust):
    # Pieces on the same line of a cell are one line (justified text spreads its words).
    lines = []
    for p in sorted(cell['lines'], key=lambda p: (p['bbox'][1], p['bbox'][0])):
        same = next((l for l in lines if abs(l['bbox'][1] - p['bbox'][1]) <= 1.5), None)
        if same is None:
            lines.append({'bbox': list(p['bbox']), 'runs': list(p['runs'])})
            continue
        first, second = (same, p) if same['bbox'][0] <= p['bbox'][0] else (p, same)
        runs = list(first['runs']) + [{**second['runs'][0], 'text': ' '}] + list(second['runs'])
        same['runs'] = runs
        same['bbox'] = [min(same['bbox'][0], p['bbox'][0]), min(same['bbox'][1], p['bbox'][1]),
                        max(same['bbox'][2], p['bbox'][2]), max(same['bbox'][3], p['bbox'][3])]
    lines.sort(key=lambda p: (p['bbox'][1], p['bbox'][0]))
    if not lines:
        return '<w:p><w:pPr><w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/></w:pPr></w:p>'
    box = cell['box']
    out = []
    previous_bottom = box[1]
    for n, p in enumerate(lines):
        size = p['runs'][0]['size']
        _, dy = adjust.get(str(size), (0.0, 0.0))
        # Lines packed closer than their letters' height keep the PDF's line pitch.
        height = line_height(p)
        if n + 1 < len(lines):
            pitch = lines[n + 1]['bbox'][1] - p['bbox'][1]
            if 0 < pitch < height:
                height = pitch
        before = max(p['bbox'][1] - dy - previous_bottom, 0)
        previous_bottom = p['bbox'][1] - dy + height
        left_gap, right_gap = p['bbox'][0] - box[0], box[2] - p['bbox'][2]
        if abs(left_gap - right_gap) <= 2.5 and left_gap > 4:
            jc, ind = 'center', ''
        elif right_gap < left_gap and right_gap <= 4 and left_gap > 6:
            jc, ind = 'right', f'<w:ind w:right="{tw(max(right_gap, 0))}"/>'
        else:
            jc, ind = 'left', f'<w:ind w:left="{tw(max(left_gap, 0))}"/>'
        out.append('<w:p><w:pPr>'
                   f'<w:spacing w:before="{tw(before)}" w:after="0" w:line="{tw(height)}" w:lineRule="exact"/>'
                   f'{ind}<w:jc w:val="{jc}"/></w:pPr>' + ''.join(run_xml(r) for r in p['runs']) + '</w:p>')
    return ''.join(out)


def table_xml(t, adjust):
    xs, ys = t['xs'], t['ys']
    widths = [xs[i + 1] - xs[i] for i in range(len(xs) - 1)]
    heights = [ys[i + 1] - ys[i] for i in range(len(ys) - 1)]
    covered = {}
    for cell in t['cells'].values():
        for r in range(cell['r0'], cell['r1']):
            for c in range(cell['c0'], cell['c1']):
                covered[(r, c)] = cell
    out = ['<w:tbl><w:tblPr>'
           f'<w:tblpPr w:leftFromText="0" w:rightFromText="0" w:topFromText="0" w:bottomFromText="0" w:vertAnchor="page" w:horzAnchor="page" w:tblpX="{tw(xs[0])}" w:tblpY="{tw(ys[0])}"/>'
           '<w:tblOverlap w:val="overlap"/>'
           f'<w:tblW w:w="{tw(xs[-1] - xs[0])}" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
           '<w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="0" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="0" w:type="dxa"/></w:tblCellMar>'
           '<w:tblLook w:val="0000"/></w:tblPr><w:tblGrid>' + ''.join(f'<w:gridCol w:w="{tw(w)}"/>' for w in widths) + '</w:tblGrid>']
    for r, height in enumerate(heights):
        out.append(f'<w:tr><w:trPr><w:cantSplit/><w:trHeight w:val="{tw(height)}" w:hRule="exact"/></w:trPr>')
        c = 0
        while c < len(widths):
            cell = covered.get((r, c))
            if cell is None:  # a hole in the grid: an empty cell without borders
                out.append(f'<w:tc><w:tcPr><w:tcW w:w="{tw(widths[c])}" w:type="dxa"/><w:tcBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/></w:tcBorders></w:tcPr><w:p/></w:tc>')
                c += 1
                continue
            span = cell['c1'] - cell['c0']
            first = r == cell['r0']
            merge = '' if cell['r1'] - cell['r0'] == 1 else ('<w:vMerge w:val="restart"/>' if first else '<w:vMerge/>')
            b = cell['borders']
            props = (f'<w:tcW w:w="{tw(sum(widths[cell["c0"]:cell["c1"]]))}" w:type="dxa"/>'
                     + (f'<w:gridSpan w:val="{span}"/>' if span > 1 else '') + merge
                     + '<w:tcBorders>' + border_xml('top', b['top']) + border_xml('left', b['left'])
                     + border_xml('bottom', b['bottom']) + border_xml('right', b['right']) + '</w:tcBorders>'
                     + (f'<w:shd w:val="clear" w:color="auto" w:fill="{cell["shade"]}"/>' if cell['shade'] else '')
                     + '<w:tcMar><w:top w:w="0" w:type="dxa"/><w:left w:w="0" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="0" w:type="dxa"/></w:tcMar>')
            content = cell_paragraphs(cell, adjust) if first else '<w:p/>'
            out.append(f'<w:tc><w:tcPr>{props}</w:tcPr>{content}</w:tc>')
            c += span
        out.append('</w:tr>')
    out.append('</w:tbl>')
    return ''.join(out)


class Shapes:
    def __init__(self):
        self.n = 0
        self.media = []  # (name, bytes)

    def anchor(self, r, graphic, behind=True):
        self.n += 1
        x, y, w, h = r[0], r[1], max(r[2] - r[0], 0.3), max(r[3] - r[1], 0.3)
        return ('<w:r><w:drawing>'
                f'<wp:anchor distT="0" distB="0" distL="0" distR="0" simplePos="0" relativeHeight="{1000 + self.n}" behindDoc="{1 if behind else 0}" locked="0" layoutInCell="1" allowOverlap="1">'
                '<wp:simplePos x="0" y="0"/>'
                f'<wp:positionH relativeFrom="page"><wp:posOffset>{emu(x)}</wp:posOffset></wp:positionH>'
                f'<wp:positionV relativeFrom="page"><wp:posOffset>{emu(y)}</wp:posOffset></wp:positionV>'
                f'<wp:extent cx="{emu(w)}" cy="{emu(h)}"/><wp:effectExtent l="0" t="0" r="0" b="0"/><wp:wrapNone/>'
                f'<wp:docPr id="{self.n}" name="Shape {self.n}"/><wp:cNvGraphicFramePr/>'
                f'<a:graphic>{graphic(w, h)}</a:graphic></wp:anchor></w:drawing></w:r>')

    def box(self, d):
        fill = d['fill'] if d['type'] in ('f', 'fs') and d['fill'] else None
        stroke = d['stroke'] if d['type'] in ('s', 'fs') and d['stroke'] else None

        def graphic(w, h):
            sp = (f'<a:xfrm><a:off x="0" y="0"/><a:ext cx="{emu(w)}" cy="{emu(h)}"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
                  + (f'<a:solidFill><a:srgbClr val="{fill}"/></a:solidFill>' if fill else '<a:noFill/>')
                  + (f'<a:ln w="{emu(d["width"])}"><a:solidFill><a:srgbClr val="{stroke}"/></a:solidFill></a:ln>' if stroke else '<a:ln><a:noFill/></a:ln>'))
            return ('<a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><wps:wsp><wps:cNvSpPr/>'
                    f'<wps:spPr>{sp}</wps:spPr><wps:bodyPr/></wps:wsp></a:graphicData>')
        return self.anchor(d['rect'], graphic)

    def line(self, seg):
        x0, y0, x1, y1, width, color = seg
        r = (x0, y0 - width / 2, x1, y0 + width / 2) if (x1 - x0) >= (y1 - y0) else (x0 - width / 2, y0, x0 + width / 2, y1)
        return self.box({'rect': r, 'type': 'f', 'fill': color, 'stroke': None, 'width': 0})

    def picture(self, r, png):
        self.media.append((f'image{len(self.media) + 1}.png', png))
        rid = f'rIdImg{len(self.media)}'

        def graphic(w, h):
            return ('<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'
                    f'<pic:nvPicPr><pic:cNvPr id="{self.n}" name="Picture {self.n}"/><pic:cNvPicPr/></pic:nvPicPr>'
                    f'<pic:blipFill><a:blip r:embed="{rid}"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
                    f'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="{emu(w)}" cy="{emu(h)}"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
                    '</pic:pic></a:graphicData>')
        return self.anchor(r, graphic)


def textless(doc, removed):
    """A copy of the PDF with its text taken out (and the left-out elements), for pictures."""
    copy = pymupdf.open()
    copy.insert_pdf(doc)
    for pno, page in enumerate(copy):
        page.add_redact_annot(page.rect)
        page.apply_redactions(images=pymupdf.PDF_REDACT_IMAGE_NONE, graphics=pymupdf.PDF_REDACT_LINE_ART_NONE)
        for r in removed.get(pno, []):
            page.add_redact_annot(pymupdf.Rect(r).irect, fill=(1, 1, 1))
        if removed.get(pno):
            page.apply_redactions(images=pymupdf.PDF_REDACT_IMAGE_PIXELS, graphics=pymupdf.PDF_REDACT_LINE_ART_REMOVE_IF_TOUCHED)
    return copy


def page_xml(page, info, shapes, plain, removed, adjust, last):
    w, h = page.rect.width, page.rect.height
    drop = removed.get(page.number, [])
    anchors = []
    for d in info['drawings']:
        r = d['rect']
        if any(inside(r, x, 1.5) for x in drop):
            continue
        if d['curved']:
            continue  # drawn as a picture below
        if d['type'] == 's' and (r[2] - r[0] <= 0.01 or r[3] - r[1] <= 0.01):
            anchors.append(shapes.line((r[0], r[1], r[2], r[3], d['width'], d['stroke'] or '000000')))
        elif d['type'] == 'f' and d['fill'] and is_white(d['fill']):
            continue  # white on white
        else:
            anchors.append(shapes.box(d))
    # Pictures, curves and anything drawn that is not a box or a line: cut from the text-less page.
    regions = [r for r in info['images']] + [d['rect'] for d in info['drawings'] if d['curved']]
    for r in merge_rects(regions):
        if any(inside(r, x, 1.5) for x in drop):
            continue
        clip = pymupdf.Rect(r) & plain[page.number].rect
        if clip.is_empty or clip.width < 1 or clip.height < 1:
            continue
        png = plain[page.number].get_pixmap(dpi=RASTER_DPI, clip=clip, alpha=False).tobytes('png')
        anchors.append(shapes.picture(tuple(clip), png))
    body = ['<w:p><w:pPr><w:spacing w:before="0" w:after="0" w:line="20" w:lineRule="exact"/></w:pPr>' + ''.join(anchors)
            + '<w:r><w:rPr><w:sz w:val="2"/></w:rPr><w:t xml:space="preserve"> </w:t></w:r></w:p>']
    for t in info['tables']:
        body.append(table_xml(t, adjust))
        body.append('<w:p><w:pPr><w:spacing w:before="0" w:after="0" w:line="20" w:lineRule="exact"/></w:pPr></w:p>')
    for p in sorted(info['pieces'], key=lambda p: (p['bbox'][1], p['bbox'][0])):
        if any(inside(p['bbox'], x, 1.5) for x in drop):
            continue
        body.append(frame_paragraph(p, adjust))
    orient = ' w:orient="landscape"' if w > h else ''
    sect = (f'<w:sectPr><w:pgSz w:w="{tw(w)}" w:h="{tw(h)}"{orient}/>'
            '<w:pgMar w:top="0" w:right="0" w:bottom="0" w:left="0" w:header="0" w:footer="0" w:gutter="0"/>'
            '<w:cols w:space="720"/><w:docGrid w:linePitch="360"/></w:sectPr>')
    if last:
        return ''.join(body), sect
    body.append(f'<w:p><w:pPr><w:spacing w:before="0" w:after="0" w:line="20" w:lineRule="exact"/>{sect}</w:pPr></w:p>')
    return ''.join(body), ''


def merge_rects(rects, pad=2.0):
    out = [list(r) for r in rects]
    changed = True
    while changed:
        changed = False
        for i in range(len(out)):
            for j in range(i + 1, len(out)):
                a, b = out[i], out[j]
                if a[0] - pad <= b[2] and b[0] - pad <= a[2] and a[1] - pad <= b[3] and b[1] - pad <= a[3]:
                    out[i] = [min(a[0], b[0]), min(a[1], b[1]), max(a[2], b[2]), max(a[3], b[3])]
                    out.pop(j)
                    changed = True
                    break
            if changed:
                break
    return [tuple(r) for r in out]


def docx(body, sect, media):
    files = {
        '[Content_Types].xml': ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                                '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                                '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                                '<Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/>'
                                '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                                '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
                                '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
                                '</Types>'),
        '_rels/.rels': ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
                        '</Relationships>'),
        'word/_rels/document.xml.rels': ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                                         '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                                         '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                                         '<Relationship Id="rIdSettings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
                                         + ''.join(f'<Relationship Id="rIdImg{i + 1}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/{name}"/>'
                                                   for i, (name, _) in enumerate(media)) + '</Relationships>'),
        'word/styles.xml': ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                            '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                            '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/><w:sz w:val="20"/></w:rPr></w:rPrDefault>'
                            '<w:pPrDefault><w:pPr><w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
                            '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'
                            '<w:style w:type="table" w:default="1" w:styleId="TableNormal"><w:name w:val="Normal Table"/><w:tblPr><w:tblInd w:w="0" w:type="dxa"/>'
                            '<w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="0" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="0" w:type="dxa"/></w:tblCellMar></w:tblPr></w:style>'
                            '</w:styles>'),
        'word/settings.xml': ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                              '<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                              '<w:defaultTabStop w:val="720"/><w:compat><w:doNotExpandShiftReturn/></w:compat></w:settings>'),
        'word/document.xml': (f'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document {NS}><w:body>{body}{sect}</w:body></w:document>'),
    }
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, 'w', zipfile.ZIP_DEFLATED) as z:
        for name, text in files.items():
            z.writestr(name, text)
        for name, data in media:
            z.writestr(f'word/media/{name}', data)
    return buf.getvalue()


# ----------------------------------------------------------------------------- commands


def build(src, out, remove_ids, adjust):
    doc = pymupdf.open(src)
    if doc.needs_pass:
        raise SystemExit(json.dumps({'ok': False, 'error': 'the PDF is password-protected'}))
    pages = [read_page(p) for p in doc]
    elements = removable(doc, pages)
    removed = {}
    for e in elements:
        if e['id'] in remove_ids:
            for pno, r in e['rects']:
                removed.setdefault(pno, []).append(r)
    for pno, info in enumerate(pages):
        boxes_to_tables(info, removed.get(pno, []))
    plain = textless(doc, removed)
    shapes = Shapes()
    body, sect = [], ''
    for i, (page, info) in enumerate(zip(doc, pages)):
        xml, last_sect = page_xml(page, info, shapes, plain, removed, adjust, i == doc.page_count - 1)
        body.append(xml)
        sect = last_sect or sect
    with open(out, 'wb') as f:
        f.write(docx(''.join(body), sect, shapes.media))
    scanned = [i + 1 for i, info in enumerate(pages) if not info['pieces'] and not any(t['cells'] for t in info['tables'])]
    return {'ok': True, 'pages': doc.page_count, 'tables': sum(len(p['tables']) for p in pages),
            'scanned_pages': scanned,
            'removed': sorted(remove_ids & {e['id'] for e in elements}),
            'mask': {str(pno): [list(r) for r in rects] for pno, rects in removed.items()},
            'elements': [{k: v for k, v in e.items() if k != 'rects'} for e in elements]}


def compare(src, rebuilt, side_by_side, mask=None):
    a, b = pymupdf.open(src), pymupdf.open(rebuilt)
    both = pymupdf.open()
    pages = []
    offsets = {}
    for i in range(a.page_count):
        pa = a[i]
        if i >= b.page_count:
            pages.append({'page': i + 1, 'similarity': 0.0, 'note': 'missing in the rebuilt document'})
            continue
        pb = b[i]
        size_ok = abs(pa.rect.width - pb.rect.width) < 2 and abs(pa.rect.height - pb.rect.height) < 2
        ia = pa.get_pixmap(dpi=40, colorspace=pymupdf.csGRAY, alpha=False)
        ib = pb.get_pixmap(dpi=40, colorspace=pymupdf.csGRAY, alpha=False)
        for r in (mask or {}).get(str(i), []):  # what was left out on purpose does not count
            box = (pymupdf.Rect(r) * (40 / 72)).irect
            for pix in (ia, ib):
                clip = box & pix.irect
                if not clip.is_empty:
                    pix.set_rect(clip, (255,))
        sim = 0.0
        if ia.width == ib.width and ia.height == ib.height:
            sa, sb = ia.samples, ib.samples
            diff = sum(abs(x - y) for x, y in zip(sa, sb)) / (len(sa) * 255)
            sim = round(1 - diff * 4, 3)  # small shifts count; 1.0 is identical
        # Where the same words landed, by font size (feeds --adjust).
        wb = {}
        for w in pb.get_text('words'):
            wb.setdefault(w[4], []).append(w)
        sizes = {}
        for block in pa.get_text('dict')['blocks']:
            for line in block.get('lines', []):
                for span in line['spans']:
                    for w in span['text'].split():
                        sizes.setdefault(w, span['size'])
        for w in pa.get_text('words'):
            cands = [c for c in wb.get(w[4], []) if abs(c[0] - w[0]) < 25 and abs(c[1] - w[1]) < 25]
            if len(w[4]) < 3 or not cands:
                continue
            c = min(cands, key=lambda c: abs(c[0] - w[0]) + abs(c[1] - w[1]))
            key = str(round(sizes.get(w[4], 0) * 2) / 2)
            offsets.setdefault(key, []).append((c[0] - w[0], c[1] - w[1]))
        # Side by side: the original on the left, the rebuilt page on the right.
        sheet = both.new_page(width=pa.rect.width * 2 + 30, height=max(pa.rect.height, pb.rect.height) + 24)
        sheet.insert_text((10, 16), 'Original PDF', fontsize=10, color=(0.8, 0.1, 0.1))
        sheet.insert_text((pa.rect.width + 30, 16), 'Rebuilt in Word', fontsize=10, color=(0.8, 0.1, 0.1))
        sheet.draw_rect(pymupdf.Rect(0, 24, pa.rect.width, 24 + pa.rect.height), color=(0.6, 0.6, 0.6), width=0.5)
        sheet.draw_rect(pymupdf.Rect(pa.rect.width + 30, 24, pa.rect.width * 2 + 30, 24 + pb.rect.height), color=(0.6, 0.6, 0.6), width=0.5)
        sheet.show_pdf_page(pymupdf.Rect(0, 24, pa.rect.width, 24 + pa.rect.height), a, i)
        sheet.show_pdf_page(pymupdf.Rect(pa.rect.width + 30, 24, pa.rect.width * 2 + 30, 24 + pb.rect.height), b, i)
        pages.append({'page': i + 1, 'similarity': sim, 'same_size': size_ok})

    def median(values):
        values = sorted(values)
        return values[len(values) // 2] if values else 0.0
    adjust = {k: (round(median([o[0] for o in v]), 2), round(median([o[1] for o in v]), 2)) for k, v in offsets.items() if len(v) >= 3}
    both.save(side_by_side, garbage=3, deflate=True)
    return {'ok': True, 'pages_original': a.page_count, 'pages_rebuilt': b.page_count, 'pages': pages,
            'similarity': round(min([p['similarity'] for p in pages] or [0]), 3), 'offsets': adjust}


def main(argv):
    # PyMuPDF prints hints on stdout; only the JSON result goes there.
    real_stdout, sys.stdout = sys.stdout, sys.stderr
    try:
        return run(argv, real_stdout)
    finally:
        sys.stdout = real_stdout


def run(argv, stdout):
    if len(argv) >= 3 and argv[1] == 'build':
        remove_ids, adjust = set(), {}
        if '--remove' in argv:
            remove_ids = {x.strip() for x in argv[argv.index('--remove') + 1].split(',') if x.strip()}
        if '--adjust' in argv:
            with open(argv[argv.index('--adjust') + 1], encoding='utf-8') as f:
                adjust = {k: tuple(v) for k, v in json.load(f).items()}
        result = build(argv[2], argv[3], remove_ids, adjust)
    elif len(argv) >= 3 and argv[1] == 'elements':
        doc = pymupdf.open(argv[2])
        elements = removable(doc, [read_page(p) for p in doc])
        result = {'ok': True, 'pages': doc.page_count, 'elements': [{k: v for k, v in e.items() if k != 'rects'} for e in elements]}
    elif len(argv) >= 5 and argv[1] == 'compare':
        mask = None
        if len(argv) >= 6:
            with open(argv[5], encoding='utf-8') as f:
                mask = json.load(f)
        result = compare(argv[2], argv[3], argv[4], mask)
    else:
        print(__doc__)
        return 2
    stdout.write(json.dumps(result))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
